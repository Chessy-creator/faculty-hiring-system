<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Position.php';

/**
 * Imports the structured MAQ format.
 *
 * Supports both:
 * 1) the existing flat row format for backward compatibility; and
 * 2) the institutional matrix/catalog format where context is followed by
 *    Academic Area -> Qualification Groups -> Group Codes -> vertical options.
 *
 * The matrix parser translates the visual hierarchy into the existing V2
 * structured MAQ records. It intentionally does not store purely visual
 * academic-area headings because the current schema has no academic-area
 * entity and the existing qualification-matching flow does not require one.
 */
class MaqExcelImportService {
    private PDO $db;
    private Position $positionModel;

    private array $headerAliases = [
        'position' => ['position', 'position name', 'faculty position', 'rank', 'title'],
        'subject_name' => ['subject', 'subject name', 'course', 'course name', 'subject/course', 'course/subject'],
        'group_name' => ['qualification group', 'profession', 'qualification/profession', 'qualification cluster', 'cluster'],
        'group_code' => ['group code', 'qualification code', 'code'],
        'qualification_name' => ['qualification', 'specific qualification', 'qualification option', 'accepted qualification', 'degree', 'major', 'qualification name'],
        'eligibility_requirement' => ['eligibility', 'eligibility requirement', 'requirement', 'eligibility/requirement'],
        'requirement_type' => ['eligibility type', 'requirement type', 'type', 'required/preferred'],
        'academic_area' => ['academic area / department', 'academic area', 'department']
    ];

    public function __construct(?PDO $db = null) {
        $this->db = $db ?? Database::getConnection();
        $this->positionModel = new Position($this->db);
    }

    public function parseAndValidate(string $filePath, string $originalFilename): array {
        $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        $rows = $ext === 'csv'
            ? $this->parseCsv($filePath)
            : ($ext === 'xlsx' ? $this->parseXlsx($filePath) : []);

        if (!$rows) {
            return ['error' => 'The uploaded file is empty, unreadable, or uses an unsupported format.'];
        }

        // Positions are unique per department. Resolve workbook departments first
        // so a missing position can be proposed for creation without changing DB.
        $departmentMap = [];
        $departments = $this->db->query('SELECT id, name, is_active FROM departments')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($departments as $department) {
            $departmentMap[$this->normalizeText((string)$department['name'])] = $department;
        }

        $positionMap = [];
        foreach ($this->positionModel->getAll() as $pos) {
            $key = $this->normalizeText($pos['name']);
            $positionMap[$key][] = [
                'id' => (int)$pos['id'],
                'department_id' => (int)($pos['department_id'] ?? 0),
                'department_name' => trim((string)($pos['department_name'] ?? '')),
                'is_active' => (int)($pos['is_active'] ?? 0)
            ];
        }

        // Prefer the matrix parser when the workbook has the institutional
        // context + academic-area + group-code hierarchy.
        if ($ext === 'xlsx' && $this->looksLikeMatrixFormat($rows)) {
            $matrix = $this->parseMatrixRecords($rows, $positionMap, $departmentMap);
            if ($matrix['detected']) {
                return $matrix;
            }
        }

        // Existing flat importer behavior remains available for older files.
        return $this->parseFlatRows($rows, $positionMap, $departmentMap);
    }

    private function parseFlatRows(array $rows, array $positionMap, array $departmentMap): array {
        if (count($rows) < 2) {
            return ['error' => 'The uploaded file must contain a header row and at least one data row.'];
        }

        $headers = array_shift($rows);
        $columnIndex = $this->mapHeaders($headers);
        foreach (['position','subject_name','group_name','qualification_name'] as $required) {
            if ($columnIndex[$required] === null) {
                return ['error' => 'Missing required columns. Required: Position, Subject/Course, Qualification Group, and Qualification.'];
            }
        }

        $records = [];
        $hasErrors = false;
        $rowNumber = 2;
        foreach ($rows as $row) {
            if (empty(array_filter($row, static fn($v) => trim((string)$v) !== ''))) {
                $rowNumber++;
                continue;
            }

            $position = trim((string)($row[$columnIndex['position']] ?? ''));
            $subject = trim((string)($row[$columnIndex['subject_name']] ?? ''));
            $group = trim((string)($row[$columnIndex['group_name']] ?? ''));
            $qualification = trim((string)($row[$columnIndex['qualification_name']] ?? ''));
            $groupCode = $columnIndex['group_code'] !== null ? trim((string)($row[$columnIndex['group_code']] ?? '')) : '';
            $eligibility = $columnIndex['eligibility_requirement'] !== null ? trim((string)($row[$columnIndex['eligibility_requirement']] ?? '')) : '';
            $typeRaw = $columnIndex['requirement_type'] !== null ? trim((string)($row[$columnIndex['requirement_type']] ?? 'required')) : 'required';
            $type = $this->normalizeRequirementType($typeRaw);

            $errors = [];
            $academicArea = $columnIndex['academic_area'] !== null ? trim((string)($row[$columnIndex['academic_area']] ?? '')) : '';
            $positionResolution = $this->resolvePositionIds($position, $academicArea, $positionMap, $departmentMap);
            $positionIds = $positionResolution['ids'];
            if ($positionResolution['error'] !== null) $errors[] = $positionResolution['error'];
            if ($subject === '') $errors[] = 'Subject/Course is required.';
            if ($group === '') $errors[] = 'Qualification Group is required.';
            if ($qualification === '') $errors[] = 'Qualification is required.';
            if ($eligibility !== '' && $type === null) $errors[] = "Invalid Eligibility Type '{$typeRaw}'. Use Required or Preferred.";

            $hasErrors = $hasErrors || !empty($errors);
            $records[] = [
                'row_number' => $rowNumber,
                'position_ids' => $positionIds,
                'position_create' => $positionResolution['position_create'],
                'position_inactive' => $positionResolution['position_inactive'],
                'position' => $position,
                'subject_name' => $subject,
                'group_name' => $group,
                'group_code' => $groupCode !== '' ? $groupCode : null,
                'qualification_name' => $qualification,
                'eligibility_requirement' => $eligibility,
                'requirement_type' => $type ?? 'required',
                'academic_area' => $academicArea !== '' ? $academicArea : null,
                'status' => empty($errors) ? 'valid' : 'invalid',
                'errors' => $errors
            ];
            $rowNumber++;
        }

        return ['has_errors'=>$hasErrors, 'records'=>$records, 'total_rows'=>count($records)];
    }

    private function looksLikeMatrixFormat(array $rows): bool {
        foreach ($rows as $row) {
            $values = array_values(array_filter(array_map(fn($v) => trim((string)$v), $row), fn($v) => $v !== ''));
            $normalized = array_map([$this, 'normalizeText'], $values);
            if (in_array('position', $normalized, true) &&
                (in_array('subject/course', $normalized, true) || in_array('subject', $normalized, true) || in_array('course', $normalized, true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Parses the matrix workbook without flattening it first.
     * A context row starts a logical record. The following matrix area is
     * associated with that context until the next context row.
     */
    private function parseMatrixRecords(array $rows, array $positionMap, array $departmentMap): array {
        $records = [];
        $hasErrors = false;
        $detected = false;
        $currentContext = null;
        $contextualEligibility = [];
        $rowCount = count($rows);

        for ($i = 0; $i < $rowCount; $i++) {
            $row = $rows[$i] ?? [];
            $nonEmpty = $this->nonEmptyCells($row);
            if (!$nonEmpty) continue;

            if ($this->isContextRow($row)) {
                $detected = true;
                $currentContext = $this->extractContext($row);
                $contextualEligibility = [];

                // The following contextual line may contain explicit
                // "Eligibility:" information. It is separate from the
                // related qualification summary in the header.
                if (isset($rows[$i + 1]) && $this->isContextNoteRow($rows[$i + 1])) {
                    $contextualEligibility = $this->extractEligibilityNotes($rows[$i + 1]);
                }
                continue;
            }

            if ($currentContext === null) continue;
            if ($this->isContextNoteRow($row)) continue;

            // An academic-area row is the visual parent of one or more
            // qualification groups. We only need it to establish hierarchy;
            // the existing DB stores the group under the subject.
            if (!$this->isMatrixAreaStart($rows, $i)) continue;
            $academicArea = trim((string)($nonEmpty[0]['value'] ?? ''));

            $groupHeaderRow = $rows[$i + 1] ?? [];
            if (!$this->hasPotentialGroupHeaders($groupHeaderRow)) continue;

            $codeRow = $rows[$i + 2] ?? [];
            $hasCodeRow = $this->hasGroupCodes($codeRow);
            $optionStart = $i + ($hasCodeRow ? 3 : 2);
            $groups = $this->extractMatrixGroups($groupHeaderRow, $codeRow, $hasCodeRow);
            if (!$groups) continue;

            // Consume vertically listed options until the matrix block ends.
            $blockEnd = $optionStart;
            for ($r = $optionStart; $r < $rowCount; $r++) {
                $candidate = $rows[$r] ?? [];
                if (!$this->nonEmptyCells($candidate)) break;
                if ($this->isContextRow($candidate) || $this->isMatrixAreaStart($rows, $r)) break;
                $blockEnd = $r + 1;

                foreach ($groups as $group) {
                    $qualification = $this->cellValueAt($candidate, $group['column']);
                    if ($qualification === '') continue;
                    if ($this->looksLikeNoise($qualification)) continue;

                    $record = $this->buildMatrixRecord(
                        $currentContext,
                        trim((string)($currentContext['academic_area'] ?? '')) !== ''
                            ? trim((string)$currentContext['academic_area'])
                            : $academicArea,
                        $group,
                        $qualification,
                        $positionMap,
                        $departmentMap,
                        $contextualEligibility,
                        $r + 1
                    );
                    $records[] = $record;
                    if ($record['status'] !== 'valid') $hasErrors = true;
                }
            }

            // Skip the rows belonging to this matrix block. This prevents a
            // one-cell academic-area row from being mistaken for another block.
            if ($blockEnd > $i) $i = $blockEnd - 1;
        }

        if (!$detected) return ['detected'=>false];
        if (!$records) {
            return [
                'detected' => true,
                'has_errors' => true,
                'records' => [],
                'total_rows' => 0,
                'error' => 'The MAQ matrix structure was detected, but no qualification options could be read. Check the academic-area, group-code, and qualification rows.'
            ];
        }

        return ['detected'=>true, 'has_errors'=>$hasErrors, 'records'=>$records, 'total_rows'=>count($records)];
    }

    private function buildMatrixRecord(array $context, string $academicArea, array $group, string $qualification, array $positionMap, array $departmentMap, array $contextualEligibility, int $rowNumber): array {
        $position = trim((string)($context['position'] ?? ''));
        $subject = trim((string)($context['subject_name'] ?? ''));
        $groupName = trim((string)($group['name'] ?? ''));
        $groupCode = trim((string)($group['code'] ?? ''));
        $positionResolution = $this->resolvePositionIds($position, $academicArea, $positionMap, $departmentMap);
        $positionIds = $positionResolution['ids'];

        $errors = [];
        if ($positionResolution['error'] !== null) $errors[] = $positionResolution['error'];
        if ($subject === '') $errors[] = 'Subject/Course is required in the MAQ context.';
        if ($groupName === '') $errors[] = 'Qualification Group is required.';
        if ($qualification === '') $errors[] = 'Qualification is required.';

        // The contextual eligibility note is carried on each record so the
        // existing importer/model can create the subject-level requirement.
        $eligibility = $contextualEligibility['requirement'] ?? '';
        $requirementType = $contextualEligibility['type'] ?? 'required';

        return [
            'row_number' => $rowNumber,
            'position_ids' => $positionIds,
            'position_create' => $positionResolution['position_create'],
            'position_inactive' => $positionResolution['position_inactive'],
            'position' => $position,
            'subject_name' => $subject,
            'group_name' => $groupName,
            'group_code' => $groupCode !== '' ? $groupCode : null,
            'qualification_name' => $qualification,
            'eligibility_requirement' => $eligibility,
            'requirement_type' => $requirementType,
            'academic_area' => $academicArea,
            'status' => empty($errors) ? 'valid' : 'invalid',
            'errors' => $errors
        ];
    }

    private function extractContext(array $row): array {
        $cells = $this->nonEmptyCells($row);
        $context = ['position'=>'', 'subject_name'=>'', 'academic_area'=>'', 'related_qualification'=>''];
        foreach ($cells as $idx => $cell) {
            $label = $this->normalizeText($cell['value']);
            $next = $cells[$idx + 1]['value'] ?? '';
            if ($label === 'position') $context['position'] = trim((string)$next);
            elseif (in_array($label, ['subject/course','subject','course','course/subject'], true)) $context['subject_name'] = trim((string)$next);
            elseif (in_array($label, ['academic area / department','academic area','department'], true)) $context['academic_area'] = trim((string)$next);
            elseif (str_contains($label, 'related qualification')) $context['related_qualification'] = trim((string)$next);
        }
        return $context;
    }

    private function extractEligibilityNotes(array $row): array {
        $text = trim(implode(' ', array_map(fn($c) => $c['value'], $this->nonEmptyCells($row))));
        $requirement = '';
        $type = 'required';
        if (preg_match('/eligibility\s*:\s*(.+)$/i', $text, $m)) {
            $requirement = trim($m[1]);
            if (preg_match('/\bprefer(?:ably|red)?\b/i', $requirement)) $type = 'preferred';
        }
        return ['requirement'=>$requirement, 'type'=>$type];
    }

    private function isContextNoteRow(array $row): bool {
        $text = strtolower(trim(implode(' ', array_map(fn($c) => $c['value'], $this->nonEmptyCells($row)))));
        return str_contains($text, 'eligibility:') || str_contains($text, 'subject category:');
    }

    private function isContextRow(array $row): bool {
        $labels = array_map(fn($c) => $this->normalizeText($c['value']), $this->nonEmptyCells($row));
        return in_array('position', $labels, true) && (
            in_array('subject/course', $labels, true) ||
            in_array('subject', $labels, true) ||
            in_array('course', $labels, true)
        );
    }

    private function isMatrixAreaStart(array $rows, int $rowIndex): bool {
        $row = $rows[$rowIndex] ?? [];
        if (!$this->isAcademicAreaRow($row)) return false;
        $groupHeaderRow = $rows[$rowIndex + 1] ?? [];
        if (!$this->hasPotentialGroupHeaders($groupHeaderRow)) return false;
        $codeRow = $rows[$rowIndex + 2] ?? [];
        return $this->hasGroupCodes($codeRow);
    }

    private function isAcademicAreaRow(array $row): bool {
        $cells = $this->nonEmptyCells($row);
        if (count($cells) !== 1) return false;
        $value = trim((string)$cells[0]['value']);
        if ($value === '' || $this->looksLikeNoise($value)) return false;
        $n = $this->normalizeText($value);
        return !in_array($n, ['position','subject/course','academic area / department'], true) &&
               !preg_match('/^aq-[a-z0-9_-]+$/i', $value);
    }

    private function hasPotentialGroupHeaders(array $row): bool {
        $cells = $this->nonEmptyCells($row);
        if (count($cells) < 1) return false;
        foreach ($cells as $cell) {
            if (preg_match('/^aq-[a-z0-9_-]+$/i', trim((string)$cell['value']))) return false;
        }
        return true;
    }

    private function hasGroupCodes(array $row): bool {
        foreach ($this->nonEmptyCells($row) as $cell) {
            if (preg_match('/^aq-[a-z0-9_-]+$/i', trim((string)$cell['value']))) return true;
        }
        return false;
    }

    private function extractMatrixGroups(array $headerRow, array $codeRow, bool $hasCodeRow): array {
        $headers = $this->nonEmptyCells($headerRow);
        $groups = [];
        foreach ($headers as $idx => $header) {
            $name = trim((string)$header['value']);
            if ($name === '' || $this->looksLikeNoise($name)) continue;
            $code = '';
            if ($hasCodeRow) {
                // The code is normally in the same leftmost column as the
                // merged group header. Fall back to the next code cell only
                // when the workbook has a slightly different merge layout.
                $code = trim((string)$this->cellValueAt($codeRow, $header['column']));
                if (!preg_match('/^aq-[a-z0-9_-]+$/i', $code)) {
                    foreach ($this->nonEmptyCells($codeRow) as $codeCell) {
                        if (preg_match('/^aq-[a-z0-9_-]+$/i', $codeCell['value'])) {
                            $code = trim($codeCell['value']);
                            break;
                        }
                    }
                }
            }
            $groups[] = ['name'=>$name, 'code'=>$code, 'column'=>$header['column']];
        }
        return $groups;
    }

    private function looksLikeNoise(string $value): bool {
        $v = strtolower(trim($value));
        return $v === '' || in_array($v, ['test maq', 'test data', 'for parser development only'], true) || str_starts_with($v, 'warning:');
    }

    private function nonEmptyCells(array $row): array {
        $out = [];
        foreach ($row as $column => $value) {
            $value = trim((string)$value);
            if ($value !== '') $out[] = ['column'=>(int)$column, 'value'=>$value];
        }
        return $out;
    }

    private function cellValueAt(array $row, int $column): string {
        return trim((string)($row[$column] ?? ''));
    }

    private function mapHeaders(array $headers): array {
        $index = array_fill_keys(array_keys($this->headerAliases), null);
        foreach ($headers as $i => $header) {
            $clean = $this->normalizeText((string)$header);
            foreach ($this->headerAliases as $key => $aliases) {
                if (in_array($clean, array_map([$this, 'normalizeText'], $aliases), true)) $index[$key] = $i;
            }
        }
        return $index;
    }

    /**
     * Resolve by the department named in the workbook, never by title alone
     * when department context is available. Missing positions are previewed
     * as pending creations; no records are inserted during validation.
     *
     * Legacy flat files without a department can reuse an unambiguous
     * existing position, but must specify a department to create a new one.
     */
    private function resolvePositionIds(string $position, string $academicArea, array $positionMap, array $departmentMap): array {
        $position = trim($position);
        $area = $this->normalizeText($academicArea);
        $candidates = $positionMap[$this->normalizeText($position)] ?? [];
        $result = ['ids' => [], 'position_create' => null, 'position_inactive' => false, 'error' => null];

        if ($position === '') {
            $result['error'] = 'Position is required.';
            return $result;
        }
        $positionLength = function_exists('mb_strlen')
            ? mb_strlen($position, 'UTF-8')
            : (function_exists('iconv_strlen') ? iconv_strlen($position, 'UTF-8') : strlen($position));
        if ($positionLength === false || $positionLength > 150) {
            $result['error'] = 'Position name must not exceed 150 characters.';
            return $result;
        }

        if ($area !== '') {
            $department = $departmentMap[$area] ?? null;
            if ($department === null) {
                $result['error'] = "Academic Area / Department '{$academicArea}' does not exist. Create the department before importing.";
                return $result;
            }

            $departmentId = (int)$department['id'];
            $matches = array_values(array_filter($candidates, static function (array $candidate) use ($departmentId): bool {
                return (int)$candidate['department_id'] === $departmentId;
            }));
            if (count($matches) > 1) {
                $result['error'] = "Position '{$position}' is ambiguous in department '{$academicArea}'.";
                return $result;
            }
            if ($matches) {
                $result['ids'] = [(int)$matches[0]['id']];
                $result['position_inactive'] = (int)$matches[0]['is_active'] !== 1;
                return $result;
            }
            if ((int)$department['is_active'] !== 1) {
                $result['error'] = "Department '{$academicArea}' is inactive. Activate it before importing new positions.";
                return $result;
            }

            $result['position_create'] = [
                'department_id' => $departmentId,
                'department_name' => trim((string)$department['name']),
                'name' => preg_replace('/\s+/u', ' ', $position) ?: $position
            ];
            return $result;
        }

        if (count($candidates) === 1) {
            $result['ids'] = [(int)$candidates[0]['id']];
            $result['position_inactive'] = (int)$candidates[0]['is_active'] !== 1;
            return $result;
        }
        if (!$candidates) {
            $result['error'] = "Position '{$position}' does not exist. Supply Academic Area / Department to create it automatically.";
            return $result;
        }
        $result['error'] = "Position '{$position}' exists in multiple departments. Specify Academic Area / Department to identify the correct position.";
        return $result;
    }

    private function normalizeRequirementType(string $value): ?string {
        $value = strtolower(trim($value));
        if ($value === '' || in_array($value, ['required','mandatory','yes','1','true'], true)) return 'required';
        if (in_array($value, ['preferred','preferably','optional','no','0','false'], true)) return 'preferred';
        return null;
    }

    private function normalizeText(string $value): string {
        $value = preg_replace('/^\xEF\xBB\xBF/', '', trim($value));
        $value = preg_replace('/\s+/', ' ', $value);
        return strtolower($value);
    }

    private function parseCsv(string $filePath): array {
        $rows = [];
        if (($handle = fopen($filePath, 'r')) !== false) {
            while (($data = fgetcsv($handle, 0, ',')) !== false) $rows[] = $data;
            fclose($handle);
        }
        return $rows;
    }

    /**
     * Reads XLSX worksheet data without requiring the PHP ZipArchive extension.
     * This also keeps the existing custom XML parser approach, while adding a
     * pure-PHP ZIP fallback so .xlsx imports do not fail with "ZipArchive not found".
     */
    private function parseXlsx(string $filePath): array {
        $sharedXml = $this->readZipEntry($filePath, 'xl/sharedStrings.xml');
        $sheetXml = $this->readZipEntry($filePath, 'xl/worksheets/sheet1.xml');
        if ($sheetXml === null) return [];

        // Use lightweight XML extraction instead of SimpleXML/DOM so the
        // importer also works on PHP installations where those extensions are
        // not enabled. XLSX worksheet XML is regular enough for this focused
        // extraction: rows contain cells, cells carry an address/type, and
        // string content is stored in <v> or <t> nodes.
        $sharedStrings = [];
        if ($sharedXml !== null) {
            if (preg_match_all('~<si\b[^>]*>(.*?)</si>~s', $sharedXml, $items)) {
                foreach ($items[1] as $itemXml) {
                    $text = '';
                    if (preg_match_all('~<t\b[^>]*>(.*?)</t>~s', $itemXml, $texts)) {
                        foreach ($texts[1] as $part) $text .= html_entity_decode($part, ENT_QUOTES | ENT_XML1, 'UTF-8');
                    }
                    $sharedStrings[] = $text;
                }
            }
        }

        $rows = [];
        if (!preg_match_all('~<row\b[^>]*>(.*?)</row>~s', $sheetXml, $rowMatches)) return [];
        foreach ($rowMatches[1] as $rowXml) {
            $rowData = [];
            if (preg_match_all('~<c\b([^>]*)>(.*?)</c>~s', $rowXml, $cellMatches, PREG_SET_ORDER)) {
                foreach ($cellMatches as $match) {
                    $attributes = $this->parseXmlAttributes($match[1]);
                    $cellXml = $match[2];
                    $ref = $attributes['r'] ?? '';
                    $col = preg_replace('/[0-9]/', '', $ref);
                    if ($col === '') continue;
                    $idx = $this->columnLetterToIndex($col);
                    $type = $attributes['t'] ?? '';
                    $value = '';
                    if ($type === 's') {
                        if (preg_match('~<v\b[^>]*>(.*?)</v>~s', $cellXml, $vm)) {
                            $value = $sharedStrings[(int)$vm[1]] ?? '';
                        }
                    } elseif ($type === 'inlineStr') {
                        if (preg_match_all('~<t\b[^>]*>(.*?)</t>~s', $cellXml, $texts)) {
                            foreach ($texts[1] as $part) $value .= html_entity_decode($part, ENT_QUOTES | ENT_XML1, 'UTF-8');
                        }
                    } else {
                        if (preg_match('~<v\b[^>]*>(.*?)</v>~s', $cellXml, $vm)) {
                            $value = html_entity_decode($vm[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                        }
                    }
                    $rowData[$idx] = $value;
                }
            }
            if ($rowData) {
                $max = max(array_keys($rowData));
                $normalized = array_fill(0, $max + 1, '');
                foreach ($rowData as $idx => $value) $normalized[$idx] = $value;
                $rows[] = $normalized;
            } else {
                $rows[] = [];
            }
        }
        return $rows;
    }

    private function parseXmlAttributes(string $attributeText): array {
        $attributes = [];
        if (preg_match_all("/([A-Za-z_][A-Za-z0-9_.:-]*)\s*=\s*\"([^\"]*)\"/", $attributeText, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) $attributes[$match[1]] = html_entity_decode($match[2], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        return $attributes;
    }

    private function readZipEntry(string $filePath, string $entryName): ?string {
        // Prefer ZipArchive when available, but never require it.
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($filePath) === true) {
                $data = $zip->getFromName($entryName);
                $zip->close();
                return $data === false ? null : $data;
            }
        }

        $data = @file_get_contents($filePath);
        if ($data === false) return null;
        $eocd = strrpos($data, "\x50\x4b\x05\x06");
        if ($eocd === false) return null;

        $centralSize = unpack('V', substr($data, $eocd + 12, 4))[1] ?? 0;
        $centralOffset = unpack('V', substr($data, $eocd + 16, 4))[1] ?? 0;
        $pos = $centralOffset;
        $end = $centralOffset + $centralSize;

        while ($pos < $end && substr($data, $pos, 4) === "\x50\x4b\x01\x02") {
            $method = unpack('v', substr($data, $pos + 10, 2))[1] ?? 0;
            $compressedSize = unpack('V', substr($data, $pos + 20, 4))[1] ?? 0;
            $filenameLength = unpack('v', substr($data, $pos + 28, 2))[1] ?? 0;
            $extraLength = unpack('v', substr($data, $pos + 30, 2))[1] ?? 0;
            $commentLength = unpack('v', substr($data, $pos + 32, 2))[1] ?? 0;
            $localOffset = unpack('V', substr($data, $pos + 42, 4))[1] ?? 0;
            $name = substr($data, $pos + 46, $filenameLength);

            if ($name === $entryName) {
                if (substr($data, $localOffset, 4) !== "\x50\x4b\x03\x04") return null;
                $localNameLength = unpack('v', substr($data, $localOffset + 26, 2))[1] ?? 0;
                $localExtraLength = unpack('v', substr($data, $localOffset + 28, 2))[1] ?? 0;
                $contentOffset = $localOffset + 30 + $localNameLength + $localExtraLength;
                $compressed = substr($data, $contentOffset, $compressedSize);
                if ($method === 0) return $compressed;
                if ($method === 8) {
                    $inflated = @gzinflate($compressed);
                    return $inflated === false ? null : $inflated;
                }
                return null;
            }

            $pos += 46 + $filenameLength + $extraLength + $commentLength;
        }
        return null;
    }

    private function columnLetterToIndex(string $letter): int {
        $letter = strtoupper($letter);
        $index = 0;
        for ($i = 0, $len = strlen($letter); $i < $len; $i++) {
            $index = $index * 26 + ord($letter[$i]) - 64;
        }
        return $index - 1;
    }
}
