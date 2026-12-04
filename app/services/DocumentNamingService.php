<?php
/**
 * Display/download names for official applicant documents. Physical filenames,
 * original upload names and generated evaluation archive identities remain untouched.
 * Verified documents and received document-request attachments get a deterministic
 * name based on saved metadata; original sender names remain in the database.
 */
final class DocumentNamingService {
    private static function token(string $value, int $max = 48): string {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if ($ascii !== false) $value = $ascii;
        return strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $value) ?: '', 0, $max));
    }

    private static function code(array $document, array &$demoSlots): string {
        $type = strtolower(trim((string)$document['document_type']));
        if ($type === 'teaching demonstration evaluation') {
            // Number independently for each actual evaluator role and guest slots.
            // Retain the saved archive identity, not the evaluator's typed name.
            $guest = empty($document['uploaded_by']) && (
                !empty($document['guest_evaluator_name']) ||
                preg_match('/_guest(\d+)_evaluation\d+\.pdf$/i', (string)$document['original_filename'])
            );
            $prefix = $guest ? 'DEMO_GUEST' : match ((string)($document['evaluator_role'] ?? '')) {
                'Program Head' => 'DEMO_PH',
                'Academic Head' => 'DEMO_AH',
                'Seasoned Faculty' => 'DEMO_SF',
                default => 'DEMO_EVAL',
            };
            $identity = (string)(int)$document['uploaded_by'];
            if ($guest) {
                $identity = preg_match('/_guest(\d+)_evaluation\d+\.pdf$/i', (string)$document['original_filename'], $match)
                    ? $match[1] : 'document' . (int)$document['id'];
            }
            $scope = (int)$document['applicant_id'] . ':' . $prefix . ':';
            $key = $scope . $identity;
            if (!isset($demoSlots[$key])) {
                $slots = array_filter(array_keys($demoSlots), static fn($k) => str_starts_with($k, $scope));
                $demoSlots[$key] = count($slots) + 1;
            }
            return $prefix . $demoSlots[$key];
        }
        if ($type === 'interview evaluation') {
            $name = strtolower((string)$document['original_filename']);
            if (str_contains($name, 'program_head')) return 'INT_PH';
            if (str_contains($name, 'academic_head')) return 'INT_AH';
            if (str_contains($name, 'school_administrator') || str_contains($name, 'school_administration')) return 'INT_SA';
            return 'INT';
        }
        if ($type === 'hr examination evidence') return 'EXAM';
        return match ($type) {
            'resume', 'cv', 'cv/resume', 'curriculum vitae' => 'CV',
            'tor', 'transcript of records' => 'TOR',
            'license', 'professional license', 'prc', 'prc license' => 'PRC',
            'certificate', 'certification', 'employment certificate' => 'CERT',
            'diploma', 'diploma/degree', 'degree' => 'DIPLOMA',
            'pis', 'personnel information sheet', 'personnel information' => 'PIS',
            'training' => 'TRAINING',
            default => 'OTHER',
        };
    }

    /**
     * Decorate fetched rows using one batched lookup for stable per-type/date
     * sequence numbers. No new columns or database updates are required.
     */
    public static function decorate(PDO $db, array $rows): array {
        if (!$rows) return [];
        $applicants = array_values(array_unique(array_map(static fn($row) => (int)$row['applicant_id'], $rows)));
        $marks = implode(',', array_fill(0, count($applicants), '?'));
        $stmt = $db->prepare("SELECT d.id,d.applicant_id,d.document_type,d.original_filename,d.stored_filename,d.mime_type,
                d.verification_status,d.uploaded_by,d.guest_evaluator_name,d.created_at,a.first_name,a.last_name,
                evaluator_role.name AS evaluator_role,
                EXISTS(SELECT 1 FROM document_request_receipts receipt WHERE receipt.document_id=d.id) AS from_document_request,
                COALESCE(draft.received_at,d.created_at) AS naming_date
                FROM documents d
                JOIN applicants a ON a.id=d.applicant_id
                LEFT JOIN users evaluator ON evaluator.id=d.uploaded_by
                LEFT JOIN roles evaluator_role ON evaluator_role.id=evaluator.role_id
                LEFT JOIN intake_files intake ON intake.official_document_id=d.id
                LEFT JOIN intake_drafts draft ON draft.id=intake.draft_id
                WHERE d.applicant_id IN ($marks) ORDER BY d.id ASC");
        $stmt->execute($applicants);
        $counts = []; $demoSlots = []; $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $doc) {
            $id = (int)$doc['id'];
            $type = strtolower(trim((string)$doc['document_type']));
            $generated = in_array($type, ['pis', 'teaching demonstration evaluation', 'interview evaluation', 'hr examination evidence'], true);
            $code = self::code($doc, $demoSlots);
            $date = substr((string)$doc['naming_date'], 0, 10);
            $ymd = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? str_replace('-', '', $date) : '00000000';
            $key = (int)$doc['applicant_id'] . ':' . $code . ':' . $ymd;
            $seq = ($counts[$key] ?? 0) + 1;
            $counts[$key] = $seq;
            if (!$generated && $doc['verification_status'] !== 'verified' && !(int)$doc['from_document_request']) {
                $names[$id] = $doc['original_filename'];
                continue;
            }
            $last = self::token((string)$doc['last_name']) ?: 'APPLICANT';
            $first = self::token((string)$doc['first_name']) ?: (string)$doc['applicant_id'];
            $extension = strtolower(pathinfo((string)$doc['stored_filename'], PATHINFO_EXTENSION));
            // Historical exam evidence was stored without an extension.
            if ($type === 'hr examination evidence' && !preg_match('/^[a-z0-9]{1,8}$/', $extension)) {
                $extension = [
                    'application/pdf'=>'pdf','image/jpeg'=>'jpg',
                    'image/png'=>'png','image/webp'=>'webp'
                ][(string)$doc['mime_type']] ?? 'bin';
            }
            // The private stored name is authoritative for the actual file format.
            if (!preg_match('/^[a-z0-9]{1,8}$/', $extension)) $extension = 'bin';
            $names[$id] = $code . '_' . $last . '_' . $first . '_' . $ymd . '_' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT) . '.' . $extension;
        }
        foreach ($rows as &$row) {
            $row['display_filename'] = $names[(int)$row['id']] ?? $row['original_filename'];
        }
        unset($row);
        return $rows;
    }
}
