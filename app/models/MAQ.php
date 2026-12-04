<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Position.php';

class MAQ {
    private PDO $db;

    public function __construct(?PDO $db = null) {
        $this->db = $db ?? Database::getConnection();
    }

    public function getAllVersions(): array {
        $sql = "SELECT v.*, u.email AS creator_name,
                       COUNT(DISTINCT s.id) AS subject_count
                FROM maq_versions v
                LEFT JOIN users u ON v.created_by = u.id
                LEFT JOIN maq_subjects s ON v.id = s.maq_version_id
                GROUP BY v.id
                ORDER BY v.created_at DESC";
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getActiveVersion(): ?array {
        $stmt = $this->db->prepare("SELECT * FROM maq_versions WHERE status = 'active' ORDER BY id DESC LIMIT 1");
        $stmt->execute();
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    }

    public function getVersionById(int $id): ?array {
        $stmt = $this->db->prepare("SELECT * FROM maq_versions WHERE id = ?");
        $stmt->execute([$id]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        return $res ?: null;
    }

    public function createVersion(array $data, int $userId): int|false {
        $stmt = $this->db->prepare("INSERT INTO maq_versions (version_name, description, effective_date, status, created_by) VALUES (?, ?, ?, 'draft', ?)");
        try {
            $success = $stmt->execute([
                trim($data['version_name']),
                ($data['description'] ?? '') !== '' ? $data['description'] : null,
                !empty($data['effective_date']) ? $data['effective_date'] : null,
                $userId
            ]);
            return $success ? (int)$this->db->lastInsertId() : false;
        } catch (PDOException $e) {
            return false;
        }
    }

    public function updateVersion(int $id, array $data): bool {
        $stmt = $this->db->prepare("UPDATE maq_versions SET version_name = ?, description = ?, effective_date = ? WHERE id = ? AND status = 'draft'");
        try {
            return $stmt->execute([
                trim($data['version_name']),
                ($data['description'] ?? '') !== '' ? $data['description'] : null,
                !empty($data['effective_date']) ? $data['effective_date'] : null,
                $id
            ]);
        } catch (PDOException $e) {
            return false;
        }
    }

    public function activateVersion(int $id): bool {
        try {
            $this->db->beginTransaction();
            $target = $this->getVersionById($id);
            if (!$target) throw new RuntimeException('MAQ version not found.');

            $subjectCount = $this->countSubjects($id);
            if ($subjectCount < 1) throw new RuntimeException('Cannot activate a MAQ version without at least one subject/course.');

            $stmt1 = $this->db->prepare("UPDATE maq_versions SET status = 'archived' WHERE status = 'active' AND id <> ?");
            $stmt1->execute([$id]);
            $stmt2 = $this->db->prepare("UPDATE maq_versions SET status = 'active' WHERE id = ?");
            $stmt2->execute([$id]);
            if ($stmt2->rowCount() < 1 && $target['status'] !== 'active') {
                throw new RuntimeException('Unable to activate MAQ version.');
            }
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return false;
        }
    }

    public function updateStatus(int $id, string $status): bool {
        $allowed = ['draft', 'active', 'archived'];
        if (!in_array($status, $allowed, true)) return false;
        if ($status === 'active') return $this->activateVersion($id);

        $version = $this->getVersionById($id);
        if (!$version || ($status === 'draft' && $version['status'] !== 'draft')) return false;

        $stmt = $this->db->prepare("UPDATE maq_versions SET status = ? WHERE id = ?");
        return $stmt->execute([$status, $id]);
    }

    public function countSubjects(int $versionId, ?int $positionId = null): int {
        $sql = "SELECT COUNT(*) FROM maq_subjects WHERE maq_version_id = ?";
        $params = [$versionId];
        if ($positionId !== null && $positionId > 0) {
            $sql .= " AND position_id = ?";
            $params[] = $positionId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Returns the structured MAQ hierarchy:
     * subject -> qualification groups -> accepted qualification options,
     * plus subject-level required/preferred eligibility requirements.
     */
    public function getStructuredByVersion(int $versionId, ?int $positionId = null): array {
        $sql = "SELECT s.*, p.name AS position_name, d.name AS department_name
                FROM maq_subjects s
                JOIN positions p ON s.position_id = p.id
                JOIN departments d ON p.department_id = d.id
                WHERE s.maq_version_id = ?";
        $params = [$versionId];
        if ($positionId !== null && $positionId > 0) {
            $sql .= " AND s.position_id = ?";
            $params[] = $positionId;
        }
        $sql .= " ORDER BY d.name, p.name, s.subject_name, s.id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $subjects = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$subjects) return [];

        $subjectIds = array_map(static fn($row) => (int)$row['id'], $subjects);
        $placeholders = implode(',', array_fill(0, count($subjectIds), '?'));

        $stmt = $this->db->prepare("SELECT * FROM maq_qualification_groups WHERE maq_subject_id IN ($placeholders) ORDER BY group_name, id");
        $stmt->execute($subjectIds);
        $groups = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $groupIds = array_map(static fn($row) => (int)$row['id'], $groups);
        $optionsByGroup = [];
        if ($groupIds) {
            $ph = implode(',', array_fill(0, count($groupIds), '?'));
            $stmt = $this->db->prepare("SELECT * FROM maq_qualification_options WHERE maq_qualification_group_id IN ($ph) ORDER BY qualification_name, id");
            $stmt->execute($groupIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $option) {
                $optionsByGroup[(int)$option['maq_qualification_group_id']][] = $option;
            }
        }

        $requirementsBySubject = [];
        $stmt = $this->db->prepare("SELECT * FROM maq_eligibility_requirements WHERE maq_subject_id IN ($placeholders) ORDER BY requirement_type DESC, requirement, id");
        $stmt->execute($subjectIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $req) {
            $requirementsBySubject[(int)$req['maq_subject_id']][] = $req;
        }

        $groupsBySubject = [];
        foreach ($groups as $group) {
            $group['options'] = $optionsByGroup[(int)$group['id']] ?? [];
            $groupsBySubject[(int)$group['maq_subject_id']][] = $group;
        }

        foreach ($subjects as &$subject) {
            $subjectId = (int)$subject['id'];
            $subject['qualification_groups'] = $groupsBySubject[$subjectId] ?? [];
            $subject['eligibility_requirements'] = $requirementsBySubject[$subjectId] ?? [];
        }
        unset($subject);

        return $subjects;
    }

    public function addSubject(array $data): int|false {
        $versionId = (int)($data['maq_version_id'] ?? 0);
        $positionId = (int)($data['position_id'] ?? 0);
        $subjectName = trim((string)($data['subject_name'] ?? ''));
        if ($versionId <= 0 || $positionId <= 0 || $subjectName === '') return false;
        if (!$this->isDraftVersion($versionId) || !$this->positionExists($positionId)) return false;

        $startedTransaction = false;
        try {
            if (!$this->db->inTransaction()) { $this->db->beginTransaction(); $startedTransaction = true; }
            $stmt = $this->db->prepare("INSERT INTO maq_subjects (maq_version_id, position_id, subject_name) VALUES (?, ?, ?)");
            $stmt->execute([$versionId, $positionId, $subjectName]);
            $subjectId = (int)$this->db->lastInsertId();
            $this->ensureSubjectCriterion($subjectId, $versionId, $positionId, $subjectName);
            if ($startedTransaction) $this->db->commit();
            return $subjectId;
        } catch (Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) $this->db->rollBack();
            return false;
        }
    }

    public function deleteSubject(int $subjectId, int $versionId): bool {
        if (!$this->isDraftVersion($versionId)) return false;
        $startedTransaction = false;
        try {
            if (!$this->db->inTransaction()) { $this->db->beginTransaction(); $startedTransaction = true; }
            $stmt = $this->db->prepare("SELECT id FROM maq_subjects WHERE id = ? AND maq_version_id = ?");
            $stmt->execute([$subjectId, $versionId]);
            $subject = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$subject) throw new RuntimeException('Subject not found.');

            $stmt = $this->db->prepare("DELETE c FROM maq_criteria c JOIN maq_subjects s ON s.id = ? WHERE c.maq_version_id = ? AND c.position_id = s.position_id AND c.criterion = s.subject_name");
            $stmt->execute([$subjectId, $versionId]);

            $stmt = $this->db->prepare("DELETE FROM maq_subjects WHERE id = ? AND maq_version_id = ?");
            $stmt->execute([$subjectId, $versionId]);
            $deleted = $stmt->rowCount() > 0;
            if ($startedTransaction) $this->db->commit();
            return $deleted;
        } catch (Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) $this->db->rollBack();
            return false;
        }
    }

    public function addQualificationGroup(int $subjectId, string $groupName, ?string $groupCode = null): int|false {
        $groupName = trim($groupName);
        if ($subjectId <= 0 || $groupName === '') return false;
        if (!$this->subjectIsDraft($subjectId)) return false;
        $stmt = $this->db->prepare("INSERT INTO maq_qualification_groups (maq_subject_id, group_name, group_code) VALUES (?, ?, ?)");
        try {
            $stmt->execute([$subjectId, $groupName, ($groupCode !== null && trim($groupCode) !== '') ? trim($groupCode) : null]);
            return (int)$this->db->lastInsertId();
        } catch (PDOException $e) {
            return false;
        }
    }

    public function deleteQualificationGroup(int $groupId): bool {
        $stmt = $this->db->prepare("DELETE g FROM maq_qualification_groups g JOIN maq_subjects s ON s.id = g.maq_subject_id JOIN maq_versions v ON v.id = s.maq_version_id WHERE g.id = ? AND v.status = 'draft'");
        $stmt->execute([$groupId]);
        return $stmt->rowCount() > 0;
    }

    public function addQualificationOption(int $groupId, string $qualificationName): int|false {
        $qualificationName = trim($qualificationName);
        if ($groupId <= 0 || $qualificationName === '') return false;
        if (!$this->groupIsDraft($groupId)) return false;
        $existing = $this->db->prepare("SELECT id FROM maq_qualification_options WHERE maq_qualification_group_id = ? AND qualification_name = ? LIMIT 1");
        $existing->execute([$groupId, $qualificationName]);
        $existingId = $existing->fetchColumn();
        if ($existingId) return (int)$existingId;
        $stmt = $this->db->prepare("INSERT INTO maq_qualification_options (maq_qualification_group_id, qualification_name) VALUES (?, ?)");
        try {
            $stmt->execute([$groupId, $qualificationName]);
            return (int)$this->db->lastInsertId();
        } catch (PDOException $e) {
            return false;
        }
    }

    public function deleteQualificationOption(int $optionId): bool {
        $stmt = $this->db->prepare("DELETE o FROM maq_qualification_options o JOIN maq_qualification_groups g ON g.id = o.maq_qualification_group_id JOIN maq_subjects s ON s.id = g.maq_subject_id JOIN maq_versions v ON v.id = s.maq_version_id WHERE o.id = ? AND v.status = 'draft'");
        $stmt->execute([$optionId]);
        return $stmt->rowCount() > 0;
    }

    public function addEligibilityRequirement(int $subjectId, string $requirement, string $requirementType = 'required'): int|false {
        $requirement = trim($requirement);
        if ($subjectId <= 0 || $requirement === '' || !in_array($requirementType, ['required', 'preferred'], true)) return false;
        if (!$this->subjectIsDraft($subjectId)) return false;
        $existing = $this->db->prepare("SELECT id FROM maq_eligibility_requirements WHERE maq_subject_id = ? AND requirement = ? AND requirement_type = ? LIMIT 1");
        $existing->execute([$subjectId, $requirement, $requirementType]);
        $existingId = $existing->fetchColumn();
        if ($existingId) return (int)$existingId;
        $stmt = $this->db->prepare("INSERT INTO maq_eligibility_requirements (maq_subject_id, requirement, requirement_type) VALUES (?, ?, ?)");
        try {
            $stmt->execute([$subjectId, $requirement, $requirementType]);
            return (int)$this->db->lastInsertId();
        } catch (PDOException $e) {
            return false;
        }
    }

    public function deleteEligibilityRequirement(int $requirementId): bool {
        $stmt = $this->db->prepare("DELETE r FROM maq_eligibility_requirements r JOIN maq_subjects s ON s.id = r.maq_subject_id JOIN maq_versions v ON v.id = s.maq_version_id WHERE r.id = ? AND v.status = 'draft'");
        $stmt->execute([$requirementId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Compatibility access for V1 records/tools. Structured MAQ assessment uses
     * maq_subjects and its child tables as the authoritative V2 source.
     */
    public function getCriteriaByVersion(int $versionId, ?int $positionId = null): array {
        $sql = "SELECT c.*, p.name AS position_name, d.name AS department_name
                FROM maq_criteria c
                JOIN positions p ON c.position_id = p.id
                JOIN departments d ON p.department_id = d.id
                WHERE c.maq_version_id = ?";
        $params = [$versionId];
        if ($positionId !== null && $positionId > 0) {
            $sql .= " AND c.position_id = ?";
            $params[] = $positionId;
        }
        $sql .= " ORDER BY d.name, p.name, c.category, c.id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function addCriterion(array $data): int|false {
        // Retained for historical V1 compatibility/imports. New V2 UI writes
        // structured subjects instead of manually creating flat criteria.
        $versionId = (int)($data['maq_version_id'] ?? 0);
        $positionId = (int)($data['position_id'] ?? 0);
        $category = trim((string)($data['category'] ?? ''));
        $criterion = trim((string)($data['criterion'] ?? ''));
        $allowed = ['education','license','certification','training','teaching_experience','industry_experience','research','other'];
        if ($versionId <= 0 || $positionId <= 0 || $criterion === '' || !in_array($category, $allowed, true)) return false;
        if (!$this->isDraftVersion($versionId) || !$this->positionExists($positionId)) return false;
        $stmt = $this->db->prepare("INSERT INTO maq_criteria (maq_version_id, position_id, category, criterion, description, is_required) VALUES (?, ?, ?, ?, ?, ?)");
        try {
            $stmt->execute([$versionId, $positionId, $category, $criterion, ($data['description'] ?? '') !== '' ? $data['description'] : null, !empty($data['is_required']) ? 1 : 0]);
            return (int)$this->db->lastInsertId();
        } catch (PDOException $e) {
            return false;
        }
    }

    public function deleteCriterion(int $criterionId, int $versionId): bool {
        $stmt = $this->db->prepare("DELETE c FROM maq_criteria c INNER JOIN maq_versions v ON v.id = c.maq_version_id WHERE c.id = ? AND c.maq_version_id = ? AND v.status = 'draft'");
        $stmt->execute([$criterionId, $versionId]);
        return $stmt->rowCount() > 0;
    }

    public function importDraftVersion(array $versionData, int $userId, array $records, ?callable $saveOriginal = null): array|false {
        try {
            $this->db->beginTransaction();
            $versionId = $this->createVersion($versionData, $userId);
            if (!$versionId) throw new RuntimeException('Unable to create MAQ version.');

            $insertedSubjects = 0;
            $createdPositions = 0;
            $createdDepartmentSubjects = 0;
            $createdSubjectLinks = 0;
            $subjectMap = [];
            $positionModel = new Position($this->db);
            $createdPositionMap = [];
            $departmentCheck = $this->db->prepare('SELECT name, is_active FROM departments WHERE id = ?');
            $positionDepartment = $this->db->prepare('SELECT department_id FROM positions WHERE id = ?');
            $findDepartmentSubject = $this->db->prepare('SELECT id FROM department_subjects WHERE department_id = ? AND subject_name = ? LIMIT 1');
            $createDepartmentSubject = $this->db->prepare('INSERT INTO department_subjects (department_id, subject_name, credit_units, created_by) VALUES (?, ?, 0.00, ?)');
            $findPositionSubjectLink = $this->db->prepare('SELECT id FROM position_subjects WHERE position_id = ? AND subject_id = ? LIMIT 1');
            $createPositionSubjectLink = $this->db->prepare('INSERT INTO position_subjects (position_id, subject_id, created_by) VALUES (?, ?, ?)');
            $departmentSubjectIds = [];

            foreach ($records as $rec) {
                if (($rec['status'] ?? '') !== 'valid') throw new RuntimeException('Invalid import record detected.');
                $positionIds = array_values(array_unique(array_filter(array_map('intval', $rec['position_ids'] ?? []))));
                $pending = $rec['position_create'] ?? null;
                if (is_array($pending)) {
                    if ($positionIds) throw new RuntimeException('Conflicting position targets in import record.');
                    $departmentId = (int)($pending['department_id'] ?? 0);
                    $departmentName = trim((string)($pending['department_name'] ?? ''));
                    $positionName = trim((string)($pending['name'] ?? ''));
                    if ($departmentId <= 0 || $departmentName === '' || $positionName === '') {
                        throw new RuntimeException('Invalid pending position in import record.');
                    }
                    $key = $departmentId . '|' . strtolower($positionName);
                    if (!isset($createdPositionMap[$key])) {
                        // A department may be renamed, deactivated, or removed
                        // between the preview and final confirmation.
                        $departmentCheck->execute([$departmentId]);
                        $department = $departmentCheck->fetch(PDO::FETCH_ASSOC);
                        if (!$department || (int)$department['is_active'] !== 1 || strcasecmp(trim((string)$department['name']), $departmentName) !== 0) {
                            throw new RuntimeException('The MAQ department has changed. Re-upload and preview the workbook.');
                        }

                        $existing = $positionModel->findByDepartmentAndName($departmentId, $positionName);
                        if ($existing) {
                            $createdPositionMap[$key] = (int)$existing['id'];
                        } else {
                            $newId = $positionModel->create([
                                'department_id' => $departmentId,
                                'name' => $positionName,
                                'description' => null,
                                'is_active' => 1
                            ]);
                            if ($newId) {
                                $createdPositionMap[$key] = (int)$newId;
                                $createdPositions++;
                            } else {
                                // Another import may have created the same
                                // department/position pair concurrently.
                                $existing = $positionModel->findByDepartmentAndName($departmentId, $positionName);
                                if (!$existing) throw new RuntimeException('Unable to create imported faculty position.');
                                $createdPositionMap[$key] = (int)$existing['id'];
                            }
                        }
                    }
                    $positionIds = [$createdPositionMap[$key]];
                }
                if (!$positionIds) throw new RuntimeException('MAQ record has no resolved faculty position.');
                foreach ($positionIds as $positionId) {
                    $subjectKey = $positionId . '|' . strtolower(trim($rec['subject_name']));
                    if (!isset($subjectMap[$subjectKey])) {
                        $subjectId = $this->addSubject(['maq_version_id'=>$versionId,'position_id'=>$positionId,'subject_name'=>$rec['subject_name']]);
                        if (!$subjectId) throw new RuntimeException('Unable to save imported MAQ subject.');
                        $subjectMap[$subjectKey] = $subjectId;
                        $insertedSubjects++;

                        // MAQ subjects are used for qualification matching, while
                        // department_subjects + position_subjects feed the subject
                        // catalog, teaching demos, vacancies and faculty assignments.
                        // Create the missing catalog/link records atomically with
                        // the MAQ. Never modify an existing subject's details.
                        $positionDepartment->execute([$positionId]);
                        $departmentId = (int)$positionDepartment->fetchColumn();
                        if ($departmentId <= 0) throw new RuntimeException('Imported faculty position is missing its department.');
                        $subjectName = trim((string)$rec['subject_name']);
                        $catalogKey = $departmentId . '|' . strtolower($subjectName);
                        if (!isset($departmentSubjectIds[$catalogKey])) {
                            $findDepartmentSubject->execute([$departmentId, $subjectName]);
                            $departmentSubjectId = (int)$findDepartmentSubject->fetchColumn();
                            if ($departmentSubjectId <= 0) {
                                try {
                                    // The MAQ has no credit-unit data: leave units
                                    // unconfigured (0.00) for department review.
                                    $createDepartmentSubject->execute([$departmentId, $subjectName, $userId]);
                                    $departmentSubjectId = (int)$this->db->lastInsertId();
                                    $createdDepartmentSubjects++;
                                } catch (PDOException $e) {
                                    // Reuse a concurrent insert if another request
                                    // created this department+subject pair first.
                                    $findDepartmentSubject->execute([$departmentId, $subjectName]);
                                    $departmentSubjectId = (int)$findDepartmentSubject->fetchColumn();
                                    if ($departmentSubjectId <= 0) throw $e;
                                }
                            }
                            $departmentSubjectIds[$catalogKey] = $departmentSubjectId;
                        }
                        $departmentSubjectId = $departmentSubjectIds[$catalogKey];
                        $findPositionSubjectLink->execute([$positionId, $departmentSubjectId]);
                        if (!$findPositionSubjectLink->fetchColumn()) {
                            try {
                                $createPositionSubjectLink->execute([$positionId, $departmentSubjectId, $userId]);
                                $createdSubjectLinks++;
                            } catch (PDOException $e) {
                                $findPositionSubjectLink->execute([$positionId, $departmentSubjectId]);
                                if (!$findPositionSubjectLink->fetchColumn()) throw $e;
                            }
                        }
                    }
                    $subjectId = $subjectMap[$subjectKey];

                    if (trim((string)($rec['group_name'] ?? '')) !== '') {
                        $groupKey = $subjectId . '|' . strtolower(trim($rec['group_name']));
                        if (!isset($subjectMap[$groupKey])) {
                            $groupId = $this->addQualificationGroup($subjectId, $rec['group_name'], $rec['group_code'] ?? null);
                            if (!$groupId) throw new RuntimeException('Unable to save imported qualification group.');
                            $subjectMap[$groupKey] = $groupId;
                        }
                        if (trim((string)($rec['qualification_name'] ?? '')) !== '') {
                            if (!$this->addQualificationOption($subjectMap[$groupKey], $rec['qualification_name'])) {
                                throw new RuntimeException('Unable to save imported qualification option.');
                            }
                        }
                    }

                    if (trim((string)($rec['eligibility_requirement'] ?? '')) !== '') {
                        if (!$this->addEligibilityRequirement($subjectId, $rec['eligibility_requirement'], $rec['requirement_type'] ?? 'required')) {
                            throw new RuntimeException('Unable to save imported eligibility requirement.');
                        }
                    }
                }
            }

            if ($insertedSubjects < 1) throw new RuntimeException('Import contains no subjects/courses.');
            // Store the source workbook in the same DB transaction as its MAQ version.
            if ($saveOriginal !== null) $saveOriginal($versionId);
            $this->db->commit();
            return [
                'version_id' => $versionId,
                'inserted_count' => $insertedSubjects,
                'positions_created' => $createdPositions,
                'department_subjects_created' => $createdDepartmentSubjects,
                'position_subject_links_created' => $createdSubjectLinks
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return false;
        }
    }


    public function ensureCompatibilityCriteriaForVersion(int $versionId, ?int $positionId = null): void {
        $sql = "SELECT id, position_id, subject_name FROM maq_subjects WHERE maq_version_id = ?";
        $params = [$versionId];
        if ($positionId !== null && $positionId > 0) { $sql .= " AND position_id = ?"; $params[] = $positionId; }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $insert = $this->db->prepare("INSERT INTO maq_criteria (maq_version_id, position_id, category, criterion, description, is_required) VALUES (?, ?, 'education', ?, ?, 1)");
        $check = $this->db->prepare("SELECT id FROM maq_criteria WHERE maq_version_id = ? AND position_id = ? AND criterion = ? LIMIT 1");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $subject) {
            $check->execute([$versionId, (int)$subject['position_id'], $subject['subject_name']]);
            if (!$check->fetchColumn()) {
                $insert->execute([$versionId, (int)$subject['position_id'], $subject['subject_name'], 'Compatibility reference for structured MAQ subject #' . (int)$subject['id']]);
            }
        }
    }

    private function isDraftVersion(int $versionId): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM maq_versions WHERE id = ? AND status = 'draft'");
        $stmt->execute([$versionId]);
        return (bool)$stmt->fetchColumn();
    }

    private function subjectIsDraft(int $subjectId): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM maq_subjects s JOIN maq_versions v ON v.id = s.maq_version_id WHERE s.id = ? AND v.status = 'draft'");
        $stmt->execute([$subjectId]);
        return (bool)$stmt->fetchColumn();
    }

    private function groupIsDraft(int $groupId): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM maq_qualification_groups g JOIN maq_subjects s ON s.id = g.maq_subject_id JOIN maq_versions v ON v.id = s.maq_version_id WHERE g.id = ? AND v.status = 'draft'");
        $stmt->execute([$groupId]);
        return (bool)$stmt->fetchColumn();
    }

    private function positionExists(int $positionId): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM positions WHERE id = ?");
        $stmt->execute([$positionId]);
        return (bool)$stmt->fetchColumn();
    }

    private function ensureSubjectCriterion(int $subjectId, int $versionId, int $positionId, string $subjectName): void {
        $stmt = $this->db->prepare("SELECT id FROM maq_criteria WHERE maq_version_id = ? AND position_id = ? AND criterion = ? LIMIT 1");
        $stmt->execute([$versionId, $positionId, $subjectName]);
        if ($stmt->fetchColumn()) return;
        $stmt = $this->db->prepare("INSERT INTO maq_criteria (maq_version_id, position_id, category, criterion, description, is_required) VALUES (?, ?, 'education', ?, ?, 1)");
        $stmt->execute([$versionId, $positionId, $subjectName, 'Compatibility reference for structured MAQ subject #' . $subjectId]);
    }
}
