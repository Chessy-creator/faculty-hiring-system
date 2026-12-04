<?php

class DocumentService {
    private string $uploadBaseDir;
    private const MAX_FILE_SIZE = 10485760; // 10 MB

    private array $allowedMimeTypes = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'application/msword' => ['doc'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx']
    ];

    public function __construct() {
        $this->uploadBaseDir = __DIR__ . '/../../storage/documents/applicants/';
        if (!is_dir($this->uploadBaseDir) && !mkdir($this->uploadBaseDir, 0750, true) && !is_dir($this->uploadBaseDir)) {
            throw new RuntimeException('Document storage directory is unavailable.');
        }
    }

    public function uploadFile(array $file, int $applicantId): array {
        if ($applicantId <= 0) {
            throw new InvalidArgumentException('Invalid applicant selected.');
        }

        if (!isset($file['error'], $file['tmp_name'], $file['name'], $file['size'])) {
            throw new InvalidArgumentException('Invalid upload payload.');
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('File upload failed with error code: ' . (int)$file['error']);
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('The uploaded file could not be validated.');
        }

        if ((int)$file['size'] <= 0 || (int)$file['size'] > self::MAX_FILE_SIZE) {
            throw new RuntimeException('File size must be greater than 0 and no more than 10 MB.');
        }

        $originalName = basename((string)$file['name']);
        if ($originalName === '' || strlen($originalName) > 255 || preg_match('~[\\\\/\x00-\x1F\x7F]~', $originalName)) {
            throw new RuntimeException('Invalid filename.');
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($extension === '') {
            throw new RuntimeException('The uploaded file must have a valid extension.');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            throw new RuntimeException('Unable to inspect uploaded file type.');
        }
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!isset($this->allowedMimeTypes[$mimeType]) || !in_array($extension, $this->allowedMimeTypes[$mimeType], true)) {
            throw new RuntimeException('Invalid file type. Allowed formats are PDF, PNG, JPG/JPEG, DOC, and DOCX.');
        }

        $applicantDir = $this->uploadBaseDir . $applicantId . DIRECTORY_SEPARATOR;
        if (!is_dir($applicantDir) && !mkdir($applicantDir, 0750, true) && !is_dir($applicantDir)) {
            throw new RuntimeException('Unable to create applicant document storage directory.');
        }

        try {
            $randomName = bin2hex(random_bytes(16));
        } catch (Throwable $e) {
            throw new RuntimeException('Unable to generate a secure storage filename.');
        }

        $storedFilename = 'doc_' . $randomName . '.' . $extension;
        $targetPath = $applicantDir . $storedFilename;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            throw new RuntimeException('Failed to move uploaded file to target directory.');
        }

        @chmod($targetPath, 0640);

        return [
            'original_filename' => $originalName,
            'stored_filename'   => $storedFilename,
            'file_path'         => 'storage/documents/applicants/' . $applicantId . '/' . $storedFilename,
            'mime_type'         => $mimeType,
            'file_size'         => (int)$file['size']
        ];
    }

    public function getAbsolutePath(string $relativePath, bool $allowLegacyExamEvidence = false): string {
        $base = realpath(__DIR__ . '/../../storage/documents');
        if ($base === false) {
            throw new RuntimeException('Document storage is unavailable.');
        }

        $candidate = realpath(__DIR__ . '/../../' . ltrim($relativePath, '/\\'));
        if ($candidate !== false && str_starts_with($candidate, $base . DIRECTORY_SEPARATOR)) {
            return $candidate;
        }
        // Old HR evidence was saved outside the applicant folders. Only read-only
        // repository views of the explicit HR evidence type may use that location.
        if ($allowLegacyExamEvidence && preg_match('~\Astorage/hr_exam_evidence/[A-Za-z0-9._-]+\z~D', $relativePath)) {
            $legacyBase = realpath(__DIR__ . '/../../storage/hr_exam_evidence');
            if ($candidate !== false && $legacyBase !== false && str_starts_with($candidate, $legacyBase . DIRECTORY_SEPARATOR)) {
                return $candidate;
            }
        }
        throw new RuntimeException('Invalid document storage path.');
    }

    public function deleteStoredFile(string $relativePath): bool {
        try {
            $path = $this->getAbsolutePath($relativePath);
        } catch (Throwable $e) {
            return false;
        }

        return is_file($path) ? @unlink($path) : true;
    }
}
