<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/MAQ.php';

/**
 * Deterministic V2 MAQ matcher.
 *
 * The institutional MAQ hierarchy is authoritative:
 * Subject/Course -> Qualification Group -> Accepted Qualification Option -> Eligibility.
 * AI extraction may populate qualification records, but this service makes no AI decision.
 */
class QualificationMatchingService {
    private PDO $db;

    private array $stopWords = [
        'and','or','the','in','of','for','with','a','an','at','by','to','on','is','must','have','be',
        'least','from','than','mandatory','proven','record','accredited','required','prior','relevant',
        'field','minimum','degree','active','professional','published','paper','papers','experience',
        'graduate','graduated','passer','passing'
    ];

    public function __construct(?PDO $db = null) {
        $this->db = $db ?? Database::getConnection();
    }

    public function evaluateApplication($arg1, $arg2 = null, $arg3 = null): array {
        if ($arg1 instanceof PDO) {
            $this->db = $arg1;
            $applicationId = (int)$arg2;
            $maqVersionId = $arg3 !== null ? (int)$arg3 : null;
        } else {
            $applicationId = (int)$arg1;
            $maqVersionId = $arg2 !== null ? (int)$arg2 : null;
        }

        $stmt = $this->db->prepare("SELECT position_id FROM applications WHERE id = :id");
        $stmt->execute([':id' => $applicationId]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$app) return ['error' => 'Application record not found.'];

        if ($maqVersionId === null || $maqVersionId <= 0) {
            $stmt = $this->db->prepare("SELECT mv.id
                FROM maq_versions mv
                JOIN maq_subjects ms ON ms.maq_version_id = mv.id
                WHERE mv.status = 'active' AND ms.position_id = :position_id
                ORDER BY mv.id DESC LIMIT 1");
            $stmt->execute([':position_id' => $app['position_id']]);
            $maqVersionId = (int)($stmt->fetchColumn() ?: 0);
        }

        if ($maqVersionId <= 0) return ['error' => 'No active structured MAQ version was found for the applied position.'];
        return $this->evaluate($applicationId, $maqVersionId);
    }

    public function evaluate(int $applicationId, int $maqVersionId): array {
        $stmtApp = $this->db->prepare("SELECT app.*, a.first_name, a.middle_name, a.last_name,
                   p.name AS position_name, d.name AS department_name,
                   mv.version_name, mv.status AS maq_status
            FROM applications app
            JOIN applicants a ON app.applicant_id = a.id
            JOIN positions p ON app.position_id = p.id
            JOIN departments d ON p.department_id = d.id
            JOIN maq_versions mv ON mv.id = :version_id
            WHERE app.id = :app_id");
        $stmtApp->execute([':app_id' => $applicationId, ':version_id' => $maqVersionId]);
        $application = $stmtApp->fetch(PDO::FETCH_ASSOC);
        if (!$application) return ['error' => 'Application or MAQ version record not found.'];

        // Keep the legacy assessment_results foreign key usable without making
        // the old flat criterion model authoritative. These are compatibility
        // pointers generated from the structured subject records.
        (new MAQ($this->db))->ensureCompatibilityCriteriaForVersion($maqVersionId, (int)$application['position_id']);

        $subjects = $this->getStructuredSubjects($maqVersionId, (int)$application['position_id']);
        if (!$subjects) return ['error' => 'No structured MAQ subjects are configured for this position in the selected MAQ version.'];

        $stmtQual = $this->db->prepare("SELECT * FROM qualifications WHERE applicant_id = :applicant_id ORDER BY id ASC");
        $stmtQual->execute([':applicant_id' => $application['applicant_id']]);
        $qualifications = $stmtQual->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        $matchedCount = 0;
        $requiredCount = count($subjects);

        foreach ($subjects as $subject) {
            $match = $this->evaluateSubject($subject, $qualifications);
            if ($match['is_matched']) $matchedCount++;

            $results[] = [
                'id' => (int)$subject['id'],
                'maq_subject_id' => (int)$subject['id'],
                'maq_criterion_id' => (int)($subject['legacy_criterion_id'] ?? 0),
                'category' => 'subject',
                'criterion' => $subject['subject_name'],
                'description' => $this->subjectSummary($subject),
                'is_required' => true,
                'status' => $match['is_matched'] ? 'matched' : 'missing',
                'notes' => $match['notes'],
                'explanation' => $match['notes'],
                'qualification_groups' => $subject['qualification_groups'],
                'eligibility_requirements' => $subject['eligibility_requirements'],
                'requirement_structure' => $match['requirement_structure'] ?? []
            ];
        }

        $alignmentPercentage = $requiredCount > 0 ? round(($matchedCount / $requiredCount) * 100, 2) : 0.00;
        $fullName = trim($application['first_name'] . ' ' . ($application['middle_name'] ? $application['middle_name'] . ' ' : '') . $application['last_name']);
        $applicantData = [
            'id' => (int)$application['applicant_id'],
            'first_name' => $application['first_name'],
            'middle_name' => $application['middle_name'],
            'last_name' => $application['last_name'],
            'name' => trim($application['first_name'] . ' ' . $application['last_name']),
            'full_name' => $fullName,
            'position_name' => $application['position_name'],
            'department_name' => $application['department_name']
        ];

        return [
            'application_id' => $applicationId,
            'maq_version_id' => $maqVersionId,
            'maq_version_name' => $application['version_name'],
            'maq_status' => $application['maq_status'],
            'applicant' => $applicantData,
            'applicant_name' => $fullName,
            'position_name' => $application['position_name'],
            'applied_position' => $application['position_name'],
            'matched_count' => $matchedCount,
            'required_count' => $requiredCount,
            'alignment_percentage' => $alignmentPercentage,
            'details' => $results,
            'criteria' => $results,
            'results' => $results,
            'breakdown' => $results
        ];
    }

    /**
     * Advisory preview for an unregistered intake draft. Reuses evaluateSubject()
     * and the exact structured MAQ rules used by official assessments.
     * Reads HR-confirmed qualifications only; creates no official records.
     */
    public function previewIntake(int $positionId, array $qualifications): array {
        if ($positionId <= 0) return ['error' => 'Select and save an intended position first.'];
        $stmt = $this->db->prepare("SELECT mv.id, mv.version_name FROM maq_versions mv
            JOIN maq_subjects ms ON ms.maq_version_id = mv.id
            WHERE mv.status = 'active' AND ms.position_id = ?
            ORDER BY mv.id DESC LIMIT 1");
        $stmt->execute([$positionId]);
        $version = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$version) return ['error' => 'No active structured MAQ is available for this position.'];
        $subjects = $this->getStructuredSubjects((int)$version['id'], $positionId);
        if (!$subjects) return ['error' => 'No structured MAQ subjects are configured for this position.'];
        $results = []; $matched = 0;
        foreach ($subjects as $subject) {
            $evaluation = $this->evaluateSubject($subject, $qualifications);
            if ($evaluation['is_matched']) $matched++;
            $results[] = [
                'subject' => $subject['subject_name'],
                'status' => $evaluation['is_matched'] ? 'matched' : 'missing',
                'notes' => $evaluation['notes'],
                'requirement_structure' => $evaluation['requirement_structure'] ?? []
            ];
        }
        return [
            'maq_version_id' => (int)$version['id'],
            'version_name' => $version['version_name'],
            'matched_count' => $matched,
            'required_count' => count($subjects),
            'results' => $results
        ];
    }

    /**
     * Read-only MAQ structure for displaying previously saved assessments.
     * Does not re-evaluate applicant qualifications or modify stored findings.
     */
    public function getRequirementStructureForVersion(int $applicationId, int $versionId): array {
        $stmt = $this->db->prepare('SELECT position_id FROM applications WHERE id = :id');
        $stmt->execute([':id' => $applicationId]);
        $positionId = (int)($stmt->fetchColumn() ?: 0);
        if ($positionId <= 0 || $versionId <= 0) return [];

        $result = [];
        foreach ($this->getStructuredSubjects($versionId, $positionId) as $subject) {
            $groups = [];
            foreach (($subject['qualification_groups'] ?? []) as $group) {
                $options = [];
                foreach (($group['options'] ?? []) as $option) {
                    $options[] = [
                        'qualification_name' => $option['qualification_name'],
                        'matched' => false,
                        'evidence' => null
                    ];
                }
                $groups[] = [
                    'group_name' => $group['group_name'],
                    'group_code' => $group['group_code'] ?? null,
                    'matched' => false,
                    'options' => $options
                ];
            }
            $requirements = [];
            foreach (($subject['eligibility_requirements'] ?? []) as $req) {
                $requirements[] = [
                    'requirement' => $req['requirement'],
                    'requirement_type' => $req['requirement_type'],
                    'matched' => null
                ];
            }
            $result[mb_strtolower(trim((string)$subject['subject_name']))] = [
                'qualification_groups' => $groups,
                'eligibility_requirements' => $requirements
            ];
        }
        return $result;
    }

    private function getStructuredSubjects(int $versionId, int $positionId): array {
        $stmt = $this->db->prepare("SELECT s.*, c.id AS legacy_criterion_id
            FROM maq_subjects s
            LEFT JOIN maq_criteria c
              ON c.maq_version_id = s.maq_version_id
             AND c.position_id = s.position_id
             AND c.criterion = s.subject_name
            WHERE s.maq_version_id = :version_id AND s.position_id = :position_id
            ORDER BY s.id ASC");
        $stmt->execute([':version_id'=>$versionId, ':position_id'=>$positionId]);
        $subjects = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$subjects) return [];

        $subjectIds = array_map(static fn($s)=>(int)$s['id'], $subjects);
        $ph = implode(',', array_fill(0, count($subjectIds), '?'));

        $stmt = $this->db->prepare("SELECT * FROM maq_qualification_groups WHERE maq_subject_id IN ($ph) ORDER BY id ASC");
        $stmt->execute($subjectIds);
        $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $groupIds = array_map(static fn($g)=>(int)$g['id'], $groups);

        $optionsByGroup = [];
        if ($groupIds) {
            $gph = implode(',', array_fill(0, count($groupIds), '?'));
            $stmt = $this->db->prepare("SELECT * FROM maq_qualification_options WHERE maq_qualification_group_id IN ($gph) ORDER BY id ASC");
            $stmt->execute($groupIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $optionsByGroup[(int)$row['maq_qualification_group_id']][] = $row;
        }

        $requirementsBySubject = [];
        $stmt = $this->db->prepare("SELECT * FROM maq_eligibility_requirements WHERE maq_subject_id IN ($ph) ORDER BY id ASC");
        $stmt->execute($subjectIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $requirementsBySubject[(int)$row['maq_subject_id']][] = $row;

        $groupsBySubject = [];
        foreach ($groups as $group) {
            $group['options'] = $optionsByGroup[(int)$group['id']] ?? [];
            $groupsBySubject[(int)$group['maq_subject_id']][] = $group;
        }
        foreach ($subjects as &$subject) {
            $subject['qualification_groups'] = $groupsBySubject[(int)$subject['id']] ?? [];
            $subject['eligibility_requirements'] = $requirementsBySubject[(int)$subject['id']] ?? [];
        }
        unset($subject);
        return $subjects;
    }

    private function evaluateSubject(array $subject, array $qualifications): array {
        $groups = $subject['qualification_groups'] ?? [];
        $eligibilityRequirements = $subject['eligibility_requirements'] ?? [];
        if (!$groups) {
            return ['is_matched'=>false, 'notes'=>'No accepted qualification group is configured for this subject.', 'requirement_structure'=>[]];
        }

        // Qualification groups/options are alternatives in the institutional MAQ.
        // The applicant does not need every listed degree; one evidenced option
        // in an accepted group satisfies the subject-level qualification.
        $groupEvaluations = [];
        $matchedGroup = null;
        $matchedOption = null;
        $matchedEvidence = null;
        foreach ($groups as $group) {
            $optionRows = [];
            $groupMatch = null;

            // Qualification options within a group are alternatives. Find the first
            // evidenced option, then expose only that option as applicant evidence.
            foreach (($group['options'] ?? []) as $option) {
                if ($matchedOption !== null || $groupMatch !== null) {
                    continue;
                }
                foreach ($qualifications as $qualification) {
                    if ($this->qualificationMatchesOption($qualification, $option['qualification_name'])) {
                        $groupMatch = [
                            'option' => $option,
                            'evidence' => trim(($qualification['title'] ?? '') . ' ' . ($qualification['description'] ?? ''))
                        ];
                        break;
                    }
                }
            }

            if ($groupMatch !== null && $matchedOption === null) {
                $matchedGroup = $group;
                $matchedOption = $groupMatch['option'];
                $matchedEvidence = $groupMatch['evidence'];
            }

            $groupIsMatched = $matchedGroup !== null && (int)$matchedGroup['id'] === (int)$group['id'];
            foreach (($group['options'] ?? []) as $option) {
                $isSelectedEvidence = $groupIsMatched && (int)$option['id'] === (int)$matchedOption['id'];
                $optionRows[] = [
                    'qualification_name' => $option['qualification_name'],
                    'matched' => $isSelectedEvidence,
                    'evidence' => $isSelectedEvidence ? $matchedEvidence : null
                ];
            }

            $groupEvaluations[] = [
                'group_name' => $group['group_name'],
                'group_code' => $group['group_code'] ?? null,
                'options' => $optionRows,
                'matched' => $groupIsMatched
            ];
        }

        $eligibilityEvaluations = [];
        $requiredGaps = [];
        $preferredGaps = [];
        foreach ($eligibilityRequirements as $req) {
            $matched = $this->eligibilityMatches($req['requirement'], $qualifications);
            $eligibilityEvaluations[] = [
                'requirement' => $req['requirement'],
                'requirement_type' => $req['requirement_type'],
                'matched' => $matched,
                'contextual' => $this->isContextualEligibilityRequirement($req['requirement'])
            ];
            if (!$matched) {
                if ($req['requirement_type'] === 'required') $requiredGaps[] = $req['requirement'];
                else $preferredGaps[] = $req['requirement'];
            }
        }

        $structure = [
            'qualification_groups' => $groupEvaluations,
            'eligibility_requirements' => $eligibilityEvaluations,
            'matched_group' => $matchedGroup['group_name'] ?? null,
            'matched_option' => $matchedOption['qualification_name'] ?? null,
            'matched_evidence' => $matchedEvidence
        ];

        if (!$matchedOption) {
            return ['is_matched'=>false, 'notes'=>'No applicant qualification matched any accepted qualification option for this subject.', 'requirement_structure'=>$structure];
        }

        $note = 'Matched qualification group: "' . $matchedGroup['group_name'] . '"; accepted option: "' . $matchedOption['qualification_name'] . '".';
        if ($matchedEvidence) $note .= ' Applicant evidence: "' . $matchedEvidence . '".';
        if ($requiredGaps) {
            $note .= ' Required eligibility gap(s): ' . implode('; ', $requiredGaps) . '.';
            if ($preferredGaps) $note .= ' Preferred eligibility not evidenced: ' . implode('; ', $preferredGaps) . '.';
            return ['is_matched'=>false, 'notes'=>$note, 'requirement_structure'=>$structure];
        }
        if ($preferredGaps) $note .= ' Preferred eligibility not evidenced: ' . implode('; ', $preferredGaps) . '; this does not block the subject match.';
        return ['is_matched'=>true, 'notes'=>$note, 'requirement_structure'=>$structure];
    }

    private function qualificationMatchesOption(array $qualification, string $option): bool {
        if ($this->isExpired($qualification) && strtolower((string)$qualification['category']) === 'license') return false;
        $candidateTitle = trim((string)($qualification['title'] ?? ''));
        $candidateDescription = trim((string)($qualification['description'] ?? ''));
        $target = $this->normalizeQualificationText($option);

        // For degree/education alternatives, the recorded qualification title is
        // the authoritative evidence. Do not let descriptive text (for example,
        // a school/department name or an extraction note mentioning another
        // degree) turn BSIT into BSCS, BSIS, etc. Descriptions remain useful for
        // non-degree qualification types.
        $isEducation = strtolower((string)($qualification['category'] ?? '')) === 'education';
        $isDegreeOption = (bool)preg_match('/\b(?:bachelor|master|doctor|bs|ba|ms|ma|bsc|bscs|bsis|bsit|bscpe|act)\b/i', $option);
        $candidateRaw = ($isEducation && $isDegreeOption)
            ? $candidateTitle
            : trim($candidateTitle . ' ' . $candidateDescription);
        $candidate = $this->normalizeQualificationText($candidateRaw);

        // MAQ options may include a parenthetical abbreviation/alias, e.g.
        // "BA in Communication (BACOMM)". The parenthetical alias is useful
        // for display but should not make the otherwise identical degree fail
        // matching.
        $targetWithoutAliases = trim(preg_replace('/\([^)]*\)/', ' ', $target));
        if ($targetWithoutAliases !== '') $target = trim(preg_replace('/\s+/', ' ', $targetWithoutAliases));
        if ($candidate === '' || $target === '') return false;

        if ($isDegreeOption) {
            // Degree alternatives must not be matched by partial token overlap.
            // BSIT, BSIS and BSCS share the generic "BS" token, but they are
            // distinct qualifications. Accept only an exact normalized degree
            // title or a matching degree acronym.
            $candidateDegree = trim(preg_replace('/\([^)]*\)/', ' ', $candidate));
            $candidateDegree = trim(preg_replace('/\s+/', ' ', $candidateDegree));
            if ($candidateDegree === $target || str_contains($candidateDegree, $target) || str_contains($target, $candidateDegree)) return true;
            $targetAliases = [];
            if (preg_match_all('/\(([A-Za-z0-9]{2,10})\)/', $option, $aliasMatches)) {
                $targetAliases = array_map('strtolower', $aliasMatches[1]);
            }
            foreach ($this->qualificationAcronyms($candidateRaw) as $acronym) {
                if ($this->acronymMatchesTarget($acronym, $target) || in_array(strtolower($acronym), $targetAliases, true)) return true;
            }
            return false;
        }

        if (str_contains($candidate, $target) || str_contains($target, $candidate)) return true;

        $targetTokens = $this->tokens($target);
        $candidateTokens = $this->tokens($candidate);
        if (!$targetTokens || !$candidateTokens) return false;
        $intersection = array_intersect($targetTokens, $candidateTokens);
        if (count($intersection) >= max(1, (int)ceil(count($targetTokens) * 0.5))) return true;

        // Handle common degree abbreviations when the applicant's extracted
        // title is written in full, e.g. "Bachelor of Science in Accountancy"
        // versus MAQ option "BSA".
        foreach ($this->qualificationAcronyms($candidateRaw) as $acronym) {
            if ($this->acronymMatchesTarget($acronym, $target)) return true;
        }
        return false;
    }

    private function qualificationAcronyms(string $text): array {
        $clean = strtolower(trim(preg_replace('/\([^)]*\)/', ' ', $text)));
        $degreeType = null;
        if (preg_match('/\bbachelor\s+of\s+science\b/', $clean)) $degreeType = 'BS';
        elseif (preg_match('/\bbachelor\s+of\s+arts\b/', $clean)) $degreeType = 'BA';
        elseif (preg_match('/\bmaster\s+of\s+science\b/', $clean)) $degreeType = 'MS';
        elseif (preg_match('/\bmaster\s+of\s+arts\b/', $clean)) $degreeType = 'MA';
        if ($degreeType === null) return [];

        $field = preg_replace('/\b(bachelor|master)\s+of\s+(science|arts)\b/i', ' ', $clean);
        $field = preg_replace('/\b(in|the|of|and|for)\b/', ' ', $field);
        $field = preg_replace('/[^a-z\s]/', ' ', $field);
        $words = preg_split('/\s+/', trim($field)) ?: [];
        $words = array_values(array_filter($words, static fn($w) => $w !== ''));
        if (!$words) return [];

        $letters = '';
        foreach ($words as $word) $letters .= strtoupper(substr($word, 0, 1));
        $acronyms = [$degreeType . $letters];
        if (count($words) === 1) {
            $word = strtoupper($words[0]);
            $acronyms[] = $degreeType . $word;
            if (strlen($word) >= 3) $acronyms[] = $degreeType . substr($word, 0, 3);
        }
        return array_values(array_unique($acronyms));
    }

    private function acronymMatchesTarget(string $acronym, string $target): bool {
        $acronym = strtolower($acronym);
        $targetCompact = preg_replace('/[^a-z0-9]/', '', strtolower($target));
        if ($acronym === '' || $targetCompact === '') return false;
        return $acronym === $targetCompact || str_contains($targetCompact, $acronym);
    }

    private function eligibilityMatches(string $requirement, array $qualifications): bool {
        $req = $this->normalizeQualificationText($requirement);
        if ($req === '') return true;

        // Some MAQ eligibility notes are contextual descriptions of the
        // accepted qualification itself (for example, "Relevant bachelor's
        // degree" or "Bachelor's degree in a relevant field"). They are
        // not separate credentials that should be searched for literally in
        // the applicant's text. The accepted qualification option has already
        // been matched before this method is called, so these contextual rules
        // must not turn a valid subject match into a false negative.
        if ($this->isContextualEligibilityRequirement($req)) return true;

        if (str_contains($req, 'let') || str_contains($req, 'licensed professional teacher')) {
            foreach ($qualifications as $q) {
                if (strtolower((string)$q['category']) === 'license' && !$this->isExpired($q)) {
                    $text = $this->normalizeQualificationText(($q['title'] ?? '') . ' ' . ($q['description'] ?? ''));
                    if (str_contains($text, 'let') || str_contains($text, 'licensed professional teacher') || str_contains($text, 'teacher')) return true;
                }
            }
            return false;
        }

        if (str_contains($req, 'college graduate')) {
            foreach ($qualifications as $q) if (strtolower((string)$q['category']) === 'education') return true;
            return false;
        }

        foreach ($qualifications as $q) {
            if ($this->textMatchesRequirement(($q['title'] ?? '') . ' ' . ($q['description'] ?? ''), $req)) return true;
        }
        return false;
    }

    private function isContextualEligibilityRequirement(string $requirement): bool {
        $req = $this->normalizeQualificationText($requirement);

        // Generic wording that describes relevance rather than a distinct
        // credential. These requirements are satisfied by the accepted
        // qualification option selected in evaluateSubject().
        $contextualPatterns = [
            '/\brelevant\b.*\b(degree|field|qualification|academic|credential)\b/',
            '/\b(degree|qualification|academic|credential)\b.*\brelevant\b/',
            '/\brelated\b.*\b(degree|field|qualification|academic|credential)\b/',
            '/\b(degree|qualification|academic|credential)\b.*\brelated\b/'
        ];

        foreach ($contextualPatterns as $pattern) {
            if (preg_match($pattern, $req)) return true;
        }

        // Phrases such as "may be considered" or "may be accepted"
        // describe non-blocking flexibility, even if the source workbook did
        // not explicitly label them as Preferred.
        if (preg_match('/\bmay\s+be\s+(considered|accepted|acceptable)\b/', $req)) return true;
        if (preg_match('/\b(preferred|preferably|optional|advantageous|an advantage)\b/', $req)) return true;

        return false;
    }

    private function textMatchesRequirement(string $candidate, string $requirement): bool {
        $candidate = $this->normalizeQualificationText($candidate);
        $requirement = $this->normalizeQualificationText($requirement);
        if ($candidate === '' || $requirement === '') return false;
        if (str_contains($candidate, $requirement) || str_contains($requirement, $candidate)) return true;
        $tokens = $this->tokens($requirement);
        if (!$tokens) return false;
        return count(array_intersect($tokens, $this->tokens($candidate))) >= max(1, (int)ceil(count($tokens) * 0.5));
    }

    private function subjectSummary(array $subject): string {
        $groups = [];
        foreach (($subject['qualification_groups'] ?? []) as $group) {
            $options = array_map(static fn($o) => $o['qualification_name'], $group['options'] ?? []);
            $groups[] = $group['group_name'] . ($options ? ': ' . implode(', ', $options) : '');
        }
        $reqs = [];
        foreach (($subject['eligibility_requirements'] ?? []) as $req) {
            $reqs[] = ucfirst($req['requirement_type']) . ': ' . $req['requirement'];
        }
        return trim('Qualifications: ' . implode(' | ', $groups) . ($reqs ? ' — Eligibility: ' . implode('; ', $reqs) : ''));
    }

    private function normalizeQualificationText(string $text): string {
        $text = strtolower($text);
        $replacements = [
            'bachelor of science' => 'bs',
            'bachelor of arts' => 'ba',
            'master of science' => 'ms',
            'master of arts' => 'ma',
            'doctor of philosophy' => 'phd',
            'bachelor of secondary education' => 'bse',
            'bachelor of elementary education' => 'bee',
            'mathematics' => 'math',
            'mathematical' => 'math',
            '&' => ' and ',
            '/' => ' ',
            '-' => ' '
        ];
        $text = str_replace(array_keys($replacements), array_values($replacements), $text);
        return trim(preg_replace('/\s+/', ' ', $text));
    }

    private function tokens(string $text): array {
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $text));
        $words = preg_split('/\s+/', trim($clean)) ?: [];
        $tokens = [];
        foreach ($words as $word) {
            if ($word === '' || in_array($word, $this->stopWords, true) || strlen($word) < 2) continue;
            $word = $this->stemWord($word);
            if ($word !== '') $tokens[] = $word;
        }
        return array_values(array_unique($tokens));
    }

    private function stemWord(string $word): string {
        $word = strtolower($word);
        $word = preg_replace('/ies$/', 'y', $word);
        return preg_replace('/(ing|ed|es|s)$/', '', $word);
    }

    private function isExpired(array $qualification): bool {
        return !empty($qualification['expiry_date']) && $qualification['expiry_date'] < date('Y-m-d');
    }
}
