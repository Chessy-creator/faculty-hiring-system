<?php
/** Document classifications used for qualification extraction and manual source mapping. */
function isNonQualificationDocumentType(?string $documentType): bool {
    return in_array(strtolower(trim((string)$documentType)), [
        'pis',
        'personnel information sheet',
        'teaching demonstration evaluation',
        'interview evaluation',
        'hr examination evidence',
    ], true);
}
function isHRExaminationEvidenceType(?string $documentType): bool {
    return strtolower(trim((string)$documentType)) === 'hr examination evidence';
}
function isEvaluationDocumentType(?string $documentType): bool {
    return in_array(strtolower(trim((string)$documentType)), [
        'teaching demonstration evaluation', 'interview evaluation'
    ], true);
}
