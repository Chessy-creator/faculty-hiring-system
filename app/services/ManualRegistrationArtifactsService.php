<?php
/** Reuses official PIS and document repository conventions for exceptional registrations. */
require_once __DIR__ . '/PisExcelService.php';
final class ManualRegistrationUploadException extends RuntimeException {}

final class ManualRegistrationArtifactsService {
    private PDO $db;
    private array $created = [];
    public const PIS_FIELDS = [
        'nickname'=>100, 'gender'=>40, 'civil_status'=>50, 'birth_place'=>160,
        'religion'=>80, 'languages_spoken'=>250, 'province_of_origin'=>100,
        'height_inches'=>15, 'weight_kilos'=>15, 'skills_primary'=>255,
        'skills_primary_years'=>20, 'skills_secondary'=>255, 'skills_secondary_years'=>20,
        'spouse_name'=>150, 'spouse_contact'=>50, 'spouse_occupation'=>160,
        'spouse_work_address'=>255, 'emergency_name'=>160, 'emergency_relationship'=>80,
        'emergency_address'=>255, 'emergency_phone'=>50, 'edu_1'=>500,'edu_2'=>500,
        'edu_3'=>500,'edu_4'=>500,'edu_5'=>500,'edu_6'=>500,
        'employment_1'=>500,'employment_2'=>500,'employment_3'=>500,
        'employment_4'=>500,'employment_5'=>500,'employment_6'=>500,
        'exam_1'=>255,'exam_2'=>255,'exam_3'=>255,'exam_4'=>255,
        'affiliation_1'=>255,'affiliation_2'=>255,'affiliation_3'=>255,'affiliation_4'=>255,
        'training_1'=>500,'training_2'=>500,'training_3'=>500,'training_4'=>500,'training_5'=>500,'training_6'=>500,
        'teaching_1'=>255,'teaching_2'=>255,'teaching_3'=>255,'teaching_4'=>255,
        'teaching_5'=>255,'teaching_6'=>255,'teaching_7'=>255,'teaching_8'=>255,
        'teaching_9'=>255,'teaching_10'=>255,'teaching_11'=>255,'teaching_12'=>255,
        'reference_1'=>500,'reference_2'=>500,'reference_3'=>500
    ];
    private const EXT_MIME = [
        'pdf'=>['application/pdf'],
        'jpg'=>['image/jpeg'], 'jpeg'=>['image/jpeg'], 'png'=>['image/png'],
        'txt'=>['text/plain'],
        'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'],
    ];
    public function __construct(PDO $db) {$this->db=$db;}
    public function profileFields(array $post): array {
        $result=[];
        foreach (self::PIS_FIELDS as $field=>$max) {
            $value=$post[$field]??'';
            $result[$field]=mb_substr(PersonnelFormatting::field($field,is_string($value)?$value:''),0,$max,'UTF-8');
        }
        return $result;
    }
    public const DOCUMENT_TYPES = [
        'resume'=>'Resume / CV', 'tor'=>'Transcript of Records', 'license'=>'PRC / License',
        'certificate'=>'Certificate', 'diploma'=>'Diploma', 'other'=>'Other supporting document',
    ];
    private const MAX_FILE_BYTES = 8 * 1024 * 1024;
    private const MAX_TOTAL_BYTES = 20 * 1024 * 1024;
    private const MAX_FILES = 12;
    private const POST_RESERVE = 256 * 1024;

    private static function iniBytes(string $key): int {
        $value = trim((string)ini_get($key));
        if (!preg_match('/^(-?\d+)\s*([KMG]?)$/i', $value, $m)) return 0;
        $n = (int)$m[1];
        if ($n <= 0) return $n;
        return (int)min(PHP_INT_MAX, $n * (1024 ** ([''=>0,'K'=>1,'M'=>2,'G'=>3][strtoupper($m[2])] ?? 0)));
    }
    public static function limits(): array {
        $post = self::iniBytes('post_max_size');
        $upload = self::iniBytes('upload_max_filesize');
        $total = $post > 0 ? min(self::MAX_TOTAL_BYTES, max(0, $post - self::POST_RESERVE)) : self::MAX_TOTAL_BYTES;
        $file = min(self::MAX_FILE_BYTES, max(0, $upload), $total);
        $count = min(self::MAX_FILES, max(0, (int)ini_get('max_file_uploads')));
        if (!filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN) || $file === 0 || $count === 0) {
            $file = $total = $count = 0;
        }
        return ['file'=>$file, 'total'=>$total, 'count'=>$count];
    }
    public static function requestTooLarge(): bool {
        $post = self::iniBytes('post_max_size');
        return $post > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $post;
    }
    public static function mbLabel(int $bytes): string {
        return rtrim(rtrim(number_format(floor($bytes / 1048576 * 100) / 100, 2, '.', ''), '0'), '.') . ' MB';
    }
    /** Validate the actual multipart upload before creating any database records. */
    public function validateFiles(array $files, array $post): array {
        $limits = self::limits();
        $expected = $post['manual_document_count'] ?? null;
        if (!is_string($expected) || !ctype_digit($expected) || strlen($expected)>3 || (int)$expected > $limits['count']) {
            throw new ManualRegistrationUploadException('Invalid document count. Reload the form and select the documents again.');
        }
        $expected = (int)$expected;
        $types = $post['manual_document_types'] ?? [];
        $upload = $files['manual_documents'] ?? [];
        if (!is_array($upload) || !is_array($types)) throw new ManualRegistrationUploadException('Invalid document upload.');
        $names = $upload['name'] ?? [];
        if (!is_array($names)) throw new ManualRegistrationUploadException('Invalid document upload.');
        foreach (['error','tmp_name','size'] as $field) {
            if ($names && (!isset($upload[$field]) || !is_array($upload[$field]) || array_keys($upload[$field]) !== array_keys($names))) {
                throw new ManualRegistrationUploadException('Incomplete document upload. Select the files again.');
            }
        }
        $result = []; $seen = []; $total = 0;
        foreach ($names as $index=>$name) {
            if (!is_int($index) || $index < 0 || $index >= self::MAX_FILES || !is_string($name)) throw new ManualRegistrationUploadException('Invalid document upload field.');
            $error = $upload['error'][$index];
            if ($error === UPLOAD_ERR_NO_FILE && $name === '' && $expected === 0) continue;
            if ($error !== UPLOAD_ERR_OK) {
                $reason = match ($error) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'exceeds the server file-size limit',
                    UPLOAD_ERR_PARTIAL => 'was only partially uploaded',
                    UPLOAD_ERR_NO_FILE => 'was not received',
                    UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'could not be written to temporary storage; contact the system administrator',
                    UPLOAD_ERR_EXTENSION => 'was blocked by the server upload configuration',
                    default => 'could not be uploaded',
                };
                throw new ManualRegistrationUploadException('Document '.($index+1).' '.$reason.'. Select the files again.');
            }
            if ($name === '' || strlen($name)>250 || !preg_match('//u',$name) || preg_match('~[\\\\/\x00-\x1f\x7f]~', $name) || trim(pathinfo($name, PATHINFO_FILENAME))==='') {
                throw new ManualRegistrationUploadException('Invalid document filename. Use a filename of at most 250 bytes.');
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!isset(self::EXT_MIME[$ext])) throw new ManualRegistrationUploadException('Unsupported format: '.$name.'. Use PDF, DOCX, TXT, JPG, JPEG or PNG.');
            $kind = $types[$index] ?? null;
            if (!is_string($kind) || !isset(self::DOCUMENT_TYPES[$kind])) throw new ManualRegistrationUploadException('Choose a document type for '.$name.'.');
            $key = function_exists('mb_strtolower') ? mb_strtolower($name,'UTF-8') : strtolower($name);
            if (isset($seen[$key])) throw new ManualRegistrationUploadException('Duplicate filename: '.$name.'. Remove the duplicate.');
            $seen[$key] = true;
            $temp = $upload['tmp_name'][$index];
            if (!is_string($temp) || !is_uploaded_file($temp)) throw new ManualRegistrationUploadException('Invalid uploaded document: '.$name.'.');
            $size = filesize($temp);
            if ($size === false || $size <= 0 || $size > $limits['file'] || $size !== $upload['size'][$index]) throw new ManualRegistrationUploadException($name.': invalid or oversized file (maximum '.self::mbLabel($limits['file']).').');
            $total += $size;
            if ($total > $limits['total']) throw new ManualRegistrationUploadException('Combined document size exceeds '.self::mbLabel($limits['total']).'.');
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temp);
            $magic = (string)file_get_contents($temp,false,null,0,8);
            $valid = match ($ext) {
                'pdf' => $mime === 'application/pdf' && str_starts_with($magic,'%PDF-'),
                'jpg','jpeg' => $mime === 'image/jpeg' && str_starts_with($magic,"\xFF\xD8"),
                'png' => $mime === 'image/png' && str_starts_with($magic,"\x89PNG\r\n\x1A\n"),
                'txt' => $mime === 'text/plain',
                'docx' => in_array($mime,['application/zip','application/octet-stream','application/vnd.openxmlformats-officedocument.wordprocessingml.document'],true) && str_starts_with($magic,'PK'),
                default => false,
            };
            if (!$valid) throw new ManualRegistrationUploadException('File content does not match its extension: '.$name.'.');
            if ($ext === 'docx') {
                // Use the same bounded archive validation as the online registration flow.
                if (!class_exists('ZipArchive')) throw new ManualRegistrationUploadException('This server cannot validate DOCX files. Save '.$name.' as PDF instead.');
                $zip = new ZipArchive();
                if ($zip->open($temp)!==true) throw new ManualRegistrationUploadException('Unable to open Word document: '.$name.'.');
                try {
                    if ($zip->numFiles<2 || $zip->numFiles>600 || $zip->locateName('[Content_Types].xml')===false || $zip->locateName('word/document.xml')===false) throw new ManualRegistrationUploadException('Invalid Word document: '.$name.'.');
                    $expanded=0;
                    for ($i=0;$i<$zip->numFiles;$i++) {
                        $entry=$zip->statIndex($i);
                        if (!$entry || $entry['size']>12582912 || ($expanded+=$entry['size'])>31457280) throw new ManualRegistrationUploadException('Word document contains oversized content: '.$name.'.');
                    }
                } finally { $zip->close(); }
                $mime='application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            }
            $result[]=['temp'=>$temp,'name'=>$name,'ext'=>$ext,'mime'=>$mime,'size'=>$size,'type'=>$kind];
        }
        if (count($result)!==$expected || count($types)!==$expected) throw new ManualRegistrationUploadException('Some selected documents or categories were not received. Reduce the number or size of files and select them again.');
        return $result;
    }
    public function save(int $applicantId,int $userId,array $profile,array $documents): void {
        $dir=__DIR__.'/../../storage/documents/applicants/'.$applicantId;
        if ((!is_dir($dir) && !@mkdir($dir,0750,true) && !is_dir($dir)) || !is_writable($dir)) throw new ManualRegistrationUploadException('Applicant document storage is unavailable. Contact the system administrator.');
        $insert=$this->db->prepare('INSERT INTO documents(applicant_id,document_type,original_filename,stored_filename,file_path,mime_type,file_size,extraction_status,verification_status,uploaded_by) VALUES(?,?,?,?,?,?,?,?,?,?)');
        foreach ($documents as $f) {
            $stored='doc_'.bin2hex(random_bytes(16)).'.'.$f['ext'];
            $path=$dir.'/'.$stored;
            if (!move_uploaded_file($f['temp'],$path)) throw new ManualRegistrationUploadException('Unable to store '.$f['name'].'. Contact the system administrator if the problem persists.');
            $this->created[]=$path;
            @chmod($path,0640);
            if (!$insert->execute([$applicantId,$f['type'],$f['name'],$stored,'storage/documents/applicants/'.$applicantId.'/'.$stored,$f['mime'],$f['size'],'not_processed','unverified',$userId])) throw new ManualRegistrationUploadException('Unable to record '.$f['name'].' in the document repository.');
        }
        $stored='pis_'.bin2hex(random_bytes(16)).'.xlsx';
        $path=$dir.'/'.$stored; $this->created[]=$path;
        (new PisExcelService())->generate($path,$profile,[]);
        @chmod($path,0640);
        if (!$insert->execute([$applicantId,'pis','Academic_Personnel_Information_Form_'.$applicantId.'.xlsx',$stored,'storage/documents/applicants/'.$applicantId.'/'.$stored,PisExcelService::MIME,filesize($path),'not_processed','verified',$userId])) throw new ManualRegistrationUploadException('Unable to record the generated Personnel Information Sheet.');
    }
    public function cleanup():void {foreach($this->created as $path) if(is_file($path) && !@unlink($path)) error_log('Manual registration rollback: unable to remove staged document.'); $this->created=[];}
    public function committed():void {$this->created=[];}
}
