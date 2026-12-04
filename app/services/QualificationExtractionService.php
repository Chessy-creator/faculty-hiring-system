<?php

require_once __DIR__ . '/GeminiService.php';
require_once __DIR__ . '/TechnicalHealthService.php';
require_once __DIR__ . '/DocumentService.php';
require_once __DIR__ . '/../models/Document.php';
require_once __DIR__ . '/../models/Qualification.php';
require_once __DIR__ . '/../helpers/document-purpose.php';

class QualificationExtractionService {
    private GeminiService $geminiService;
    private DocumentService $documentService;
    private Document $documentModel;
    private Qualification $qualificationModel;

    public function __construct(PDO $db) {
        $this->geminiService = new GeminiService();
        $this->documentService = new DocumentService();
        $this->documentModel = new Document($db);
        $this->qualificationModel = new Qualification($db);
    }

    private const CACHE_VERSION = 'v5-native-pdf-fallback';

    public function processDocument(int $documentId, ?string $browserExtractedText = null): array {
        $doc = $this->documentModel->findById($documentId);
        if (!$doc) {
            throw new Exception("Document record not found.");
        }

        if (isNonQualificationDocumentType($doc['document_type'] ?? '')) {
            throw new InvalidArgumentException('Qualification extraction is not available for generated institutional records.');
        }

        $this->documentModel->updateExtractionStatus($documentId, 'processing');

        try {
            $absolutePath = $this->documentService->getAbsolutePath($doc['file_path']);
            $documentType = $doc['document_type'] ?? '';

            // Reuse a successful extraction for the same document instead of
            // charging Gemini again when extraction is triggered repeatedly.
            $browserExtractedText = is_string($browserExtractedText) ? trim($browserExtractedText) : null;
            if ($browserExtractedText === '') {
                $browserExtractedText = null;
            }
            if ($browserExtractedText !== null && function_exists('mb_substr')) {
                $browserExtractedText = mb_substr($browserExtractedText, 0, 60000, 'UTF-8');
            } elseif ($browserExtractedText !== null) {
                $browserExtractedText = substr($browserExtractedText, 0, 60000);
            }

            $legacyCacheKey = $this->buildCacheKey($absolutePath, $documentType);
            $cacheKey = $browserExtractedText !== null
                ? $this->buildCacheKey($absolutePath, $documentType, $browserExtractedText)
                : $legacyCacheKey;
            $extracted = $this->loadExtractionCache($cacheKey);

            // Preserve previously successful cache entries so enabling browser
            // extraction does not force another Gemini call for known documents.
            if ($extracted === null && $browserExtractedText !== null) {
                $extracted = $this->loadExtractionCache($legacyCacheKey);
                if ($extracted !== null) {
                    $this->saveExtractionCache($cacheKey, $extracted);
                }
            }

            if ($extracted === null) {
                $lock = $this->acquireExtractionLock($cacheKey);
                try {
                    // Another request may have completed the extraction while
                    // this request was waiting for the lock. Re-check the cache.
                    $extracted = $this->loadExtractionCache($cacheKey);
                    if ($extracted === null && $browserExtractedText !== null) {
                        $extracted = $this->loadExtractionCache($legacyCacheKey);
                        if ($extracted !== null) {
                            $this->saveExtractionCache($cacheKey, $extracted);
                        }
                    }

                    if ($extracted === null) {
                        $extracted = $this->geminiService->extractQualifications(
                            $absolutePath,
                            $doc['mime_type'] ?? 'application/pdf',
                            $documentType,
                            $browserExtractedText
                        );
                        // Empty results are not cached: transient/model-format failures
                        // must not permanently suppress a later retry.
                        if ($extracted !== []) {
                            $this->saveExtractionCache($cacheKey, $extracted);
                        }
                    }
                } finally {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }

            // Flag potential duplicates against existing applicant qualifications
            $flaggedQualifications = $this->detectDuplicates($doc['applicant_id'], $extracted);

            $this->documentModel->updateExtractionStatus(
                $documentId,
                $flaggedQualifications === [] ? 'failed' : 'completed'
            );
            return $flaggedQualifications;

        } catch (Exception $e) {
            TechnicalHealthService::recordEvent('qualification', 'QUALIFICATION_EXTRACTION_FAILED', $e);
            $this->documentModel->updateExtractionStatus($documentId, 'failed');
            throw $e;
        }
    }

    private function buildCacheKey(string $filePath, string $documentType, ?string $browserExtractedText = null): string {
        $fileHash = hash_file('sha256', $filePath);
        if ($fileHash === false) {
            throw new RuntimeException('Unable to fingerprint document for extraction.');
        }

        $base = self::CACHE_VERSION . '|' . $documentType . '|' . $fileHash;
        if ($browserExtractedText === null) {
            // Keep the original cache key for backward compatibility.
            return hash('sha256', $base);
        }

        return hash('sha256', 'v6-browser-pdf-text-ocr|' . $base . '|' . hash('sha256', $browserExtractedText));
    }

    private function getCacheDirectory(): string {
        $directory = __DIR__ . '/../../storage/cache/qualification-extraction';
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create extraction cache directory.');
        }
        return $directory;
    }

    private function getCachePath(string $cacheKey): string {
        return $this->getCacheDirectory() . DIRECTORY_SEPARATOR . $cacheKey . '.json';
    }

    private function loadExtractionCache(string $cacheKey): ?array {
        $cachePath = $this->getCachePath($cacheKey);
        if (!is_file($cachePath)) {
            return null;
        }

        $contents = @file_get_contents($cachePath);
        if ($contents === false || trim($contents) === '') {
            return null;
        }

        $data = json_decode($contents, true);
        // Empty cached results are treated as misses so old failures can retry.
        return is_array($data) && $data !== [] ? $data : null;
    }

    private function saveExtractionCache(string $cacheKey, array $extracted): void {
        $cachePath = $this->getCachePath($cacheKey);
        $temporaryPath = $cachePath . '.tmp.' . bin2hex(random_bytes(6));
        $json = json_encode($extracted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false || @file_put_contents($temporaryPath, $json, LOCK_EX) === false) {
            @unlink($temporaryPath);
            return;
        }

        @chmod($temporaryPath, 0640);
        if (!@rename($temporaryPath, $cachePath)) {
            @unlink($temporaryPath);
        }
    }

    private function acquireExtractionLock(string $cacheKey) {
        $lockPath = $this->getCachePath($cacheKey) . '.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to lock document extraction.');
        }

        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new RuntimeException('Unable to lock document extraction.');
        }

        return $lock;
    }

    /**
     * Compare extracted items against existing applicant records in DB
     */
    private function detectDuplicates(int $applicantId, array $extractedItems): array {
        $existingQuals = $this->qualificationModel->findByApplicantId($applicantId);

        foreach ($extractedItems as &$item) {
            $item['is_duplicate'] = false;
            $item['duplicate_match'] = '';

            $itemTitle = strtolower(trim($item['title'] ?? ''));
            $itemCat   = $item['category'] ?? '';

            foreach ($existingQuals as $existing) {
                $existingTitle = strtolower(trim($existing['title'] ?? ''));
                $existingCat   = $existing['category'] ?? '';

                // Calculate string similarity percentage
                similar_text($itemTitle, $existingTitle, $similarityPercent);

                // Flag if same category AND title similarity is >= 75%
                if ($itemCat === $existingCat && $similarityPercent >= 75) {
                    $item['is_duplicate'] = true;
                    $item['duplicate_match'] = $existing['title'] . ($existing['institution'] ? " ({$existing['institution']})" : '');
                    break;
                }
            }
        }

        return $extractedItems;
    }
}