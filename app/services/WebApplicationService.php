<?php
/** Account-free faculty application preparation. Never exposes staff intake actions. */
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/IntakeVerificationService.php';
require_once __DIR__.'/ApplicantDuplicateService.php';
require_once __DIR__.'/../helpers/ApplicantNameReview.php';
require_once __DIR__.'/QualificationMatchingService.php';
require_once __DIR__.'/CommunicationCenter.php';
require_once __DIR__.'/IntakeDecisionAutomationService.php';
require_once __DIR__.'/OutlookMailboxService.php';

final class WebApplicationService {
 private PDO $db;
 private const MAX_DOCUMENT_BYTES=5242880;
 private const MAX_TOTAL_BYTES=20971520;
 private const MAX_DOCUMENT_COUNT=12;
 private const QUALIFICATION_CATEGORIES=['education','license','certification','training','teaching_experience','industry_experience','research','other'];
 // Employment identifiers and sensitive institutional/government fields are not requested publicly.
 public const PROFILE_GROUPS=[
  'Personal information'=>['first_name','middle_name','last_name','suffix','former_name','date_of_birth','birth_place','nationality','citizenship_status','additional_citizenship','work_authorization_status'],
  'Contact and address'=>['email','phone','secondary_phone','address_line','barangay','city','province','postal_code','country','permanent_address_line','permanent_barangay','permanent_city','permanent_province','permanent_postal_code','permanent_country'],
  'Education and professional background'=>['edu_1','edu_2','edu_3','edu_4','edu_5','edu_6','employment_1','employment_2','employment_3','employment_4','employment_5','employment_6','training_1','training_2','training_3','training_4','teaching_1','teaching_2','teaching_3','teaching_4','skills_primary','skills_secondary','languages_spoken'],
  'Other PIS details (optional)'=>['emergency_name','emergency_relationship','emergency_phone','reference_1','reference_2','reference_3']
 ];
 // Required only when the applicant requests email verification/final submission;
 // ordinary draft saves may remain incomplete.
 public const REQUIRED_REVIEW_FIELDS=[
  'date_of_birth'=>'Date of birth',
  'nationality'=>'Nationality',
  'citizenship_status'=>'Citizenship status',
  'work_authorization_status'=>'Work authorization status',
  'address_line'=>'Address line',
  'city'=>'City',
  'province'=>'Province / region',
  'country'=>'Country'
 ];
 private const EMERGENCY_CONTACT_FIELDS=['emergency_name','emergency_relationship','emergency_phone'];
 private function validateRequiredReviewFields(array $profile):void {
  $missing=[];
  foreach(self::REQUIRED_REVIEW_FIELDS as $key=>$label){
   if(trim((string)($profile[$key]??''))==='') $missing[]=$label;
  }
  $emergencyLabels=['emergency_name'=>'Emergency contact name','emergency_relationship'=>'Emergency contact relationship','emergency_phone'=>'Emergency contact phone'];
  $hasEmergencyContact=false;
  foreach(self::EMERGENCY_CONTACT_FIELDS as $key){
   if(trim((string)($profile[$key]??''))!==''){$hasEmergencyContact=true;break;}
  }
  if($hasEmergencyContact){
   foreach(self::EMERGENCY_CONTACT_FIELDS as $key){
    if(trim((string)($profile[$key]??''))==='') $missing[]=$emergencyLabels[$key];
   }
  }
  if($missing)throw new RuntimeException('Complete the required fields: '.implode('; ',$missing).'.');
 }
 public function __construct() {$this->db=Database::getConnection();}
 public static function publicFields():array {return array_values(array_unique(array_merge(...array_values(self::PROFILE_GROUPS))));}
 private function profileValues(array $post,array $existing=[]):array {
  $result=$existing;
  foreach(self::publicFields() as $key) {
   if(!array_key_exists($key,$post))continue;
   $raw=$post[$key];if(!is_scalar($raw))throw new RuntimeException('Invalid value for '.$key.'.');
   $value=trim((string)$raw);$limit=IntakeVerificationService::FIELDS[$key];
   if(mb_strlen($value,'UTF-8')>$limit)throw new RuntimeException('A field exceeds its permitted length: '.str_replace('_',' ',$key));
   $result[$key]=$value;
  }
  // Validate both initial entry and every subsequent PIS review/save.
  $publicValues=array_intersect_key($result,array_flip(self::publicFields()));
  $errors=fhsValidateContactFields($publicValues,true);
  if($errors)throw new RuntimeException(implode(' ', $errors));
  $result=PersonnelFormatting::profile(array_replace($result,$publicValues));
  if(!empty($result['email'])){$result['email']=strtolower(trim((string)$result['email']));if(strlen($result['email'])>150)throw new RuntimeException('Enter a valid email address.');}
  if(!empty($result['date_of_birth'])){
   $d=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$result['date_of_birth']);
   if(!$d||$d->format('Y-m-d')!==$result['date_of_birth']||$d>new DateTimeImmutable('today'))throw new RuntimeException('Enter a valid birth date.');
  }
  foreach(['citizenship_status'=>['','Filipino citizen','Dual citizen','Foreign national'], 'work_authorization_status'=>['','Not applicable','Citizen / no permit required','Permanent resident','Valid work permit / visa held','Work permit / visa required','Sponsorship required','Other / to be verified']] as $key=>$allowed){
   if(isset($result[$key])&&!in_array($result[$key],$allowed,true))throw new RuntimeException('Invalid '.$key.'.');
  }
  return $result;
 }
 private static function checkedDate($raw):?string {
  if(!is_scalar($raw))throw new RuntimeException('Invalid qualification date.');
  $date=trim((string)$raw);
  if($date==='')return null;
  $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
  if(!$d||$d->format('Y-m-d')!==$date)throw new RuntimeException('Enter a valid qualification date or leave it blank.');
  return $date;
 }
 private function essentials(array $p):void {
  $missing=[];foreach(['first_name'=>'First name','last_name'=>'Last name','email'=>'Personal email','phone'=>'Phone number'] as $key=>$label)if(trim((string)($p[$key]??''))==='')$missing[]=$label;
  if($missing)throw new RuntimeException('Complete the required fields: '.implode('; ',$missing).'.');
  if(!validateEmail($p['email']))throw new RuntimeException('Enter a valid applicant email.');
 }
 private function position(int $id):void {
  $q=$this->db->prepare('SELECT id FROM positions WHERE id=? AND is_active=1');$q->execute([$id]);
  if($id<=0||!$q->fetchColumn())throw new RuntimeException('Choose an active faculty position.');
 }
 public function positions():array {return (new IntakeVerificationService())->positions();}
 /** Privacy-limited pre-upload check. Returns no identity, channel or record IDs. */
 public function hasPriorApplication(array $post):bool {
  $this->limit('duplicate_check',30,60);
  $p=$this->profileValues($post);
  foreach(['first_name','last_name','email'] as $field){
   if(trim((string)($p[$field]??''))==='')return false;
  }
  $position=(int)($post['position_id']??0);
  if($position<=0)return false;
  // The public lookup does not create or update any draft, application, or email.
  require_once __DIR__.'/ApplicantDuplicateService.php';
  return (new ApplicantDuplicateService($this->db))->eligibility($p+['position_id'=>$position])['blocked'];
 }
 private function limit(string $action,int $maximum,int $intervalMinutes):void {
  // Do not trust X-Forwarded-For; database stores only an irreversible address digest.
  $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
  $ipHash=hash('sha256',$ip.'|fhs-web-application-rate');
  $q=$this->db->prepare('SELECT COUNT(*) FROM web_application_rate_events WHERE address_hash=? AND action=? AND created_at>=DATE_SUB(NOW(),INTERVAL ? MINUTE)');
  $q->execute([$ipHash,$action,$intervalMinutes]);
  if((int)$q->fetchColumn()>=$maximum)throw new RuntimeException('Too many attempts from this network. Try again later or apply through email.');
  $q=$this->db->prepare('INSERT INTO web_application_rate_events(address_hash,action) VALUES(?,?)');$q->execute([$ipHash,$action]);
 }
 /** Public uploads keep the original filename for audit, but file classification is
  * supplied separately. Internal storage and verified-document naming remain unchanged. */
 private static function uploadExtension(string $filename):string {
  if($filename===''||strlen($filename)>250||basename(str_replace('\\','/',$filename))!==$filename || !preg_match('//u',$filename))
   throw new RuntimeException('Invalid document filename (maximum 250 characters).');
  if(preg_match('/[\x00-\x1f\x7f]/', $filename) || trim(pathinfo($filename, PATHINFO_FILENAME))==='')
   throw new RuntimeException('Invalid document filename. Choose a normally named file.');
  $extension=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
  if(!in_array($extension,['pdf','jpg','jpeg','png','docx'],true))
   throw new RuntimeException('Unsupported document format: '.$filename.'. Use PDF, JPG, JPEG, PNG or DOCX.');
  return $extension;
 }
 private function uploadedFiles(array $upload,array $documentTypes,bool $requireMain=true):array {
  if(!isset($upload['name'])||!is_array($upload['name']))throw new RuntimeException('Upload your CV and TOR using the multiple-file field.');
  if(count($upload['name'])>self::MAX_DOCUMENT_COUNT)throw new RuntimeException('Upload at most 12 documents per application.');
  $result=[];$total=0;$kinds=[];$names=[];
  foreach($upload['name'] as $index=>$name){
   if(!is_int($index)||$index<0||$index>=self::MAX_DOCUMENT_COUNT)throw new RuntimeException('Invalid document upload field.');
   $error=(int)($upload['error'][$index]??UPLOAD_ERR_NO_FILE);
   if($error===UPLOAD_ERR_NO_FILE)continue;
   if($error!==UPLOAD_ERR_OK)throw new RuntimeException('A file could not be uploaded. Check the 5 MB file limit and the server upload limits.');
   if(!is_string($name))throw new RuntimeException('Invalid document filename.');
   $extension=self::uploadExtension($name);
   // Never infer a trusted document type from an arbitrary filename. An applicant
   // selects the type in the public interface; PHP validates that explicit value.
   $kind=$documentTypes[$index]??null;
   if(!is_string($kind)||!in_array($kind,['resume','tor','license','certificate','other'],true))
    throw new RuntimeException('Choose a document type for '.$name.' before processing.');
   $nameKey=mb_strtolower($name,'UTF-8');
   if(isset($names[$nameKey]))throw new RuntimeException('You selected the same filename more than once: '.$name.'. Remove the duplicate.');
   $names[$nameKey]=true;
   if(in_array($kind,['resume','tor','license'],true) && isset($kinds[$kind]))
    throw new RuntimeException('Only one CV, one TOR and one PRC license may be uploaded. Check the selected document types.');
   $kinds[$kind]=true;
   $size=(int)($upload['size'][$index]??0);$total+=$size;
   if($size<=0||$size>self::MAX_DOCUMENT_BYTES||$total>self::MAX_TOTAL_BYTES)
    throw new RuntimeException('Maximum is 5 MB per document and 20 MB total.');
   $temp=$upload['tmp_name'][$index]??'';
   if(!is_string($temp)||!is_uploaded_file($temp))throw new RuntimeException('Invalid document upload.');
   $mime=(new finfo(FILEINFO_MIME_TYPE))->file($temp);
   $magic=file_get_contents($temp,false,null,0,8);
   $ok=match($extension){
    'pdf'=>$mime==='application/pdf'&&str_starts_with((string)$magic,'%PDF-'),
    'jpg','jpeg'=>$mime==='image/jpeg'&&str_starts_with((string)$magic,"\xFF\xD8"),
    'png'=>$mime==='image/png'&&str_starts_with((string)$magic,"\x89PNG\r\n\x1A\n"),
    'docx'=>in_array($mime,['application/zip','application/octet-stream','application/vnd.openxmlformats-officedocument.wordprocessingml.document'],true)&&str_starts_with((string)$magic,'PK'),
    default=>false
   };
   if($ok && $extension==='docx'){
    if(!class_exists('ZipArchive'))throw new RuntimeException('This server cannot validate DOCX uploads. Save the document as a PDF and upload it instead.');
    $zip=new ZipArchive();
    if($zip->open($temp)!==true)throw new RuntimeException('The DOCX document could not be opened.');
    try {
     if($zip->numFiles<2 || $zip->numFiles>600 || $zip->locateName('[Content_Types].xml')===false || $zip->locateName('word/document.xml')===false)
      throw new RuntimeException('Invalid DOCX content. Please upload a standard Word document or PDF.');
     $uncompressed=0;
     for($i=0;$i<$zip->numFiles;$i++){
      $entry=$zip->statIndex($i);
      if(!$entry || $entry['size']>12582912)throw new RuntimeException('DOCX contains oversized content.');
      $uncompressed+=$entry['size'];
      if($uncompressed>31457280)throw new RuntimeException('DOCX expands beyond the permitted limit.');
     }
    }finally{$zip->close();}
   }
   if(!$ok)throw new RuntimeException('The uploaded file content does not match its extension: '.$name.'.');
   $result[]=['temp'=>$temp,'original'=>$name,'extension'=>$extension,'mime'=>$mime,'bytes'=>$size,'kind'=>$kind,'upload_field'=>$index];
  }
  if($requireMain){
   $missing=[];if(!isset($kinds['resume']))$missing[]='CV / Resume';if(!isset($kinds['tor']))$missing[]='Transcript of Records (TOR)';
   if($missing)throw new RuntimeException('Upload the required documents: '.implode('; ',$missing).'.');
  }
  return $result;
 }
 /** Text extracted in the browser is a token-saving hint, not verified evidence.
  * The PDF's SHA-256 must match the stored original. Never serve the sidecar publicly. */
 private function storePdfText(int $draftId,int $fileId,string $sha256,mixed $candidate):?string {
  if(!is_array($candidate))return null;
  $clientHash=$candidate['hash']??null;
  $text=$candidate['text']??null;
  if(!is_string($clientHash)||!hash_equals($sha256,strtolower($clientHash))||!is_string($text))return null;
  if(strlen($text)>85000||!mb_check_encoding($text,'UTF-8'))return null;
  $text=trim(str_replace("\0",'',str_replace("\r\n","\n",$text)));
  if(mb_strlen($text,'UTF-8')<120)return null;
  $text=mb_substr($text,0,60000,'UTF-8');
  $path=__DIR__.'/../../storage/intake/'.$draftId.'/web_text_'.$fileId.'_'.$sha256.'.txt';
  if(file_put_contents($path,$text,LOCK_EX)===false)throw new RuntimeException('Unable to save the locally extracted document text.');
  @chmod($path,0600);
  return $path;
 }

 /** A retry never replaces documents or erases applicant edits. The applicant
  * can optionally reselect the SAME PDF for local text-first extraction. */
 public function retryFailedFile(int $draftId,string $secret,int $fileId,array $sourcePdf=[],mixed $browserText=null):array {
  $this->ownDraft($draftId,$secret);
  $q=$this->db->prepare("SELECT id,original_filename,storage_path,sha256,extraction_status,status FROM intake_files WHERE id=? AND draft_id=?");
  $q->execute([$fileId,$draftId]);$file=$q->fetch(PDO::FETCH_ASSOC);
  if(!$file||$file['status']!=='stored'||$file['extraction_status']!=='failed')throw new RuntimeException('Only failed document analyses can be retried. Reload the page to see the latest status.');
  $path=realpath(__DIR__.'/../../'.(string)$file['storage_path']);
  $root=realpath(__DIR__.'/../../storage/intake/'.$draftId);
  if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||!is_readable($path))throw new RuntimeException('Your previously uploaded document could not be read.');
  $actualHash=hash_file('sha256',$path);
  if($actualHash!==(string)$file['sha256'])throw new RuntimeException('The stored document has changed. Please contact HR.');
  if(($sourcePdf['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
   if(!preg_match('/\.pdf$/i',(string)$file['original_filename']))throw new RuntimeException('Local text preparation is supported for PDF documents only.');
   $error=(int)$sourcePdf['error'];$tmp=(string)($sourcePdf['tmp_name']??'');
   if($error!==UPLOAD_ERR_OK||!is_uploaded_file($tmp)||(int)($sourcePdf['size']??0)>self::MAX_DOCUMENT_BYTES)throw new RuntimeException('Select your original PDF again, within the 5 MB upload limit.');
   if(hash_file('sha256',$tmp)!==$actualHash)throw new RuntimeException('The selected PDF does not match the document previously uploaded. Please select the original file.');
   $this->storePdfText($draftId,$fileId,$actualHash,$browserText);
  }
  $this->limit('analyze',30,60);
  return (new IntakeVerificationService())->analyze($draftId,0,true,true,$fileId);
 }

 /** Discard only an unfinished, session-owned web application. Official
  * submissions and Outlook intake records can never be cancelled here. */
 public function cancelUnsubmitted(int $draftId,string $secret):void {
  $draft=$this->ownDraft($draftId,$secret,false);
  if(!in_array($draft['status'],['preparing','awaiting_email'],true) ||
    !empty($draft['official_applicant_id']) || !empty($draft['official_application_id']))
   throw new RuntimeException('This application is already submitted and cannot be cancelled.');
  $storageRoot=realpath(__DIR__.'/../../storage/intake');
  $directory=$storageRoot ? realpath($storageRoot.DIRECTORY_SEPARATOR.$draftId) : false;
  $lock=null;
  if($directory && $storageRoot && str_starts_with($directory,$storageRoot.DIRECTORY_SEPARATOR)) {
   $lock=@fopen($directory.'/.analysis.lock','c');
   if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
    if($lock)fclose($lock);
    throw new RuntimeException('Document analysis is still running. Please retry cancellation once it finishes.');
   }
  }
  try {
   $this->db->beginTransaction();
   try {
    $q=$this->db->prepare("SELECT w.status,w.session_hash,d.official_applicant_id,d.official_application_id FROM web_application_submissions w JOIN intake_drafts d ON d.id=w.draft_id AND d.source='web' WHERE w.draft_id=? FOR UPDATE");
    $q->execute([$draftId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row || !hash_equals((string)$row['session_hash'],hash('sha256',$secret)) ||
      !in_array($row['status'],['preparing','awaiting_email'],true) ||
      !empty($row['official_applicant_id']) || !empty($row['official_application_id']))
     throw new RuntimeException('This application can no longer be cancelled.');
    // Intake qualifications have no cascading foreign key in the base schema.
    $this->db->prepare('DELETE FROM intake_qualifications WHERE draft_id=?')->execute([$draftId]);
    // Web submission, uploaded-file metadata and intake audit cascade from draft.
    $deleted=$this->db->prepare("DELETE FROM intake_drafts WHERE id=? AND source='web'");
    $deleted->execute([$draftId]);
    if($deleted->rowCount()!==1)throw new RuntimeException('Unable to cancel this application.');
    $this->db->commit();
   }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
  }finally{if($lock){flock($lock,LOCK_UN);fclose($lock);}}
  // File cleanup takes place only inside this dedicated draft's private folder.
  if($directory && $storageRoot && str_starts_with($directory,$storageRoot.DIRECTORY_SEPARATOR) && is_dir($directory)){
   foreach(new DirectoryIterator($directory) as $entry){
    if($entry->isDot())continue;
    if($entry->isFile() || $entry->isLink()) {
     if(!@unlink($entry->getPathname()))error_log('Web application cancellation could not remove a draft file.');
    }
   }
   if(!@rmdir($directory))error_log('Web application cancellation could not remove its draft folder.');
  }
 }

 public function begin(array $post,array $uploads,string $secret):int {
  if(!is_scalar($post['website']??'') || trim((string)($post['website']??''))!=='')throw new RuntimeException('Unable to accept this submission.');
  $this->limit('start',100,1440);$this->limit('start_burst',12,10);
  if(empty($post['acknowledge_preparation']))throw new RuntimeException('Acknowledge the recruitment and AI-assisted processing notice before uploading documents.');
  $p=$this->profileValues($post);$this->essentials($p);
  $position=(int)($post['position_id']??0);$this->position($position);
  $employment=(string)($post['employment_type']??'');if(!in_array($employment,['full_time','part_time'],true))throw new RuntimeException('Select an employment type.');
  (new ApplicantDuplicateService($this->db))->assertEligible($p+['position_id'=>$position],0,false,true);
  $documents=$this->uploadedFiles($uploads,is_array($post['document_types']??null)?$post['document_types']:[]);
  $written=[];$dir='';
  $this->db->beginTransaction();
  try {
   $q=$this->db->prepare("INSERT INTO intake_drafts(message_id,source,sender_email,sender_name,subject,received_at,status,classification,profile_json,position_id,employment_type) VALUES(NULL,'web',?,?,?,NOW(),'Processing','manual',?,?,?)");
   $q->execute([$p['email'],IntakeVerificationService::applicantName($p),'Online faculty application',json_encode($p,JSON_THROW_ON_ERROR),$position,$employment]);
   $draftId=(int)$this->db->lastInsertId();
   $reference='FHS-'.strtoupper(bin2hex(random_bytes(6)));
   $q=$this->db->prepare("INSERT INTO web_application_submissions(draft_id,session_hash,reference_code) VALUES(?,?,?)");
   $q->execute([$draftId,hash('sha256',$secret),$reference]);
   $dir=__DIR__.'/../../storage/intake/'.$draftId;
   if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Unable to create a secure document folder.');
   $q=$this->db->prepare("INSERT INTO intake_files(draft_id,outlook_attachment_id,original_filename,mime_type,bytes,storage_path,sha256,status,document_type,verification_status) VALUES(?,NULL,?,?,?,?,?,'stored',?,'unverified')");
   foreach($documents as $doc){
    $file='web_'.bin2hex(random_bytes(16)).'.'.$doc['extension'];$abs=$dir.'/'.$file;
    if(!move_uploaded_file($doc['temp'],$abs))throw new RuntimeException('Could not store an uploaded document.');
    $written[]=$abs;@chmod($abs,0600);
    $sha256=hash_file('sha256',$abs);
    $q->execute([$draftId,$doc['original'],$doc['mime'],$doc['bytes'],'storage/intake/'.$draftId.'/'.$file,$sha256,$doc['kind']]);
    if($doc['extension']==='pdf'){
     $textFile=$this->storePdfText($draftId,(int)$this->db->lastInsertId(),$sha256,$post['browser_text'][$doc['upload_field']]??null);
     if($textFile!==null)$written[]=$textFile;
    }
   }
   $this->db->prepare("INSERT INTO intake_audit(draft_id,user_id,action,detail) VALUES(?,NULL,'web_preparing','Applicant started an online application.')")->execute([$draftId]);
   $this->db->commit();return $draftId;
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();foreach($written as $f)@unlink($f);if($dir&&is_dir($dir))@rmdir($dir);throw $e;}
 }
 /** The unguessable session secret and draft ID together grant edit access before confirmation. */
 public function sessionDraft(int $draftId,string $secret):?array {
  if($draftId<=0||strlen($secret)<32)return null;
  $q=$this->db->prepare('SELECT w.*,d.sender_name,d.sender_email,d.profile_json,d.extracted_profile_json,d.position_id,d.employment_type,d.official_applicant_id,d.official_application_id FROM web_application_submissions w JOIN intake_drafts d ON d.id=w.draft_id AND d.source=\'web\' WHERE w.draft_id=?');
  $q->execute([$draftId]);$row=$q->fetch(PDO::FETCH_ASSOC);
  return $row&&hash_equals((string)$row['session_hash'],hash('sha256',$secret))?$row:null;
 }
 private function ownDraft(int $draftId,string $secret,bool $editable=true):array {
  $row=$this->sessionDraft($draftId,$secret);
  if(!$row)throw new RuntimeException('Your application session has expired. Start a new application or contact HR.');
  if($editable&&$row['status']!=='preparing')throw new RuntimeException('The application has been locked for email confirmation or submitted.');
  return $row;
 }
 public function files(int $draftId):array {
  $q=$this->db->prepare('SELECT id,original_filename,document_type,extraction_status,extraction_error,status FROM intake_files WHERE draft_id=? ORDER BY id');$q->execute([$draftId]);return $q->fetchAll(PDO::FETCH_ASSOC);
 }
 public function qualifications(int $draftId):array {return (new IntakeVerificationService())->qualifications($draftId);}
 public function preview(int $draftId):array {
  $d=$this->db->prepare('SELECT position_id FROM intake_drafts WHERE id=? AND source=\'web\'');$d->execute([$draftId]);$position=(int)$d->fetchColumn();
  $q=$this->db->prepare('SELECT category,title,institution,description,date_obtained,expiry_date FROM intake_qualifications WHERE draft_id=? AND applicant_confirmed=1');$q->execute([$draftId]);
  return (new QualificationMatchingService($this->db))->previewIntake($position,$q->fetchAll(PDO::FETCH_ASSOC));
 }
 public function saveReview(int $draftId,string $secret,array $post,bool $mustConfirm=false):void {
  $d=$this->ownDraft($draftId,$secret);
  $p=$this->profileValues($post,(array)(json_decode((string)$d['profile_json'],true)?:[]));$this->essentials($p);
  if($mustConfirm){
   $this->validateRequiredReviewFields($p);
   // Some legitimate names repeat words. Never delete them automatically: require
   // explicit applicant acknowledgement if the reviewed identity looks unusual.
   if(ApplicantNameReview::warning($p)!=='' && empty($post['confirm_unusual_name']))
    throw new RuntimeException('Check the first, middle and last names for duplicated words or job titles. Correct them in Personal information, or explicitly confirm that the unusual spelling is intentional.');
  }
  $position=(int)($post['position_id']??$d['position_id']);$this->position($position);
  $employment=(string)($post['employment_type']??$d['employment_type']);if(!in_array($employment,['full_time','part_time'],true))throw new RuntimeException('Select an employment type.');
  if($mustConfirm&&(empty($post['confirm_information'])||empty($post['privacy_acknowledged'])))throw new RuntimeException('Confirm the accuracy of your information and acknowledge the privacy notice.');
  $submitted=$post['qualifications']??[];if(!is_array($submitted))throw new RuntimeException('Invalid qualifications.');
  $qualifications=$this->qualifications($draftId);
  if(count($submitted)!==count($qualifications))throw new RuntimeException('Your extracted qualifications changed. Refresh and review them before saving.');
  if($mustConfirm && !$qualifications)throw new RuntimeException('Add at least one qualification from your documents before submitting.');
  $checked=$mustConfirm&&!empty($post['confirm_qualifications']);
  if($mustConfirm&&!$checked)throw new RuntimeException('Review and confirm your qualifications, including any manually entered items.');
  $this->db->beginTransaction();
  try {
   // Reject concurrent edits and mail-code changes while saving the submission.
   $q=$this->db->prepare('SELECT status FROM web_application_submissions WHERE draft_id=? FOR UPDATE');$q->execute([$draftId]);
   if($q->fetchColumn()!=='preparing')throw new RuntimeException('Your application is already locked for confirmation.');
   $q=$this->db->prepare('UPDATE intake_drafts SET profile_json=?,sender_name=?,sender_email=?,position_id=?,employment_type=? WHERE id=? AND source=\'web\'');
   $q->execute([json_encode($p,JSON_THROW_ON_ERROR),IntakeVerificationService::applicantName($p),$p['email'],$position,$employment,$draftId]);
   $update=$this->db->prepare('UPDATE intake_qualifications SET category=?,title=?,institution=?,description=?,date_obtained=?,expiry_date=?,applicant_confirmed=?,verified=0 WHERE id=? AND draft_id=?');
   foreach($qualifications as $item){
    $qid=(int)$item['id'];$fields=$submitted[(string)$qid]??null;
    if(!is_array($fields))throw new RuntimeException('Qualification details changed; refresh before saving.');
    $category=(string)($fields['category']??'');$title=PersonnelFormatting::qualification((string)($fields['title']??''));$institution=PersonnelFormatting::qualification((string)($fields['institution']??''));$description=trim((string)($fields['description']??''));
    if(!in_array($category,self::QUALIFICATION_CATEGORIES,true)||$title===''||mb_strlen($title)>255||mb_strlen($institution)>255||mb_strlen($description)>5000)throw new RuntimeException('Complete the qualification details within permitted limits.');
    $obtained=self::checkedDate($fields['date_obtained']??$item['date_obtained']??'');$expiry=self::checkedDate($fields['expiry_date']??$item['expiry_date']??'');
    $update->execute([$category,$title,$institution,$description,$obtained,$expiry,$checked?1:0,$qid,$draftId]);
   }
   $this->db->prepare("INSERT INTO intake_audit(draft_id,user_id,action,detail) VALUES(?,NULL,'web_review','Applicant saved the application details and evidence declarations.')")->execute([$draftId]);
   $this->db->commit();
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
 }
 /** Replacing a document invalidates only its own extracted evidence and cache. */
 public function replaceDocument(int $draftId,string $secret,int $fileId,array $file,mixed $browserText=null):void {
  $draft=$this->ownDraft($draftId,$secret);
  $q=$this->db->prepare("SELECT id,document_type,storage_path FROM intake_files WHERE id=? AND draft_id=? AND status='stored'");
  $q->execute([$fileId,$draftId]);$old=$q->fetch(PDO::FETCH_ASSOC);
  if(!$old)throw new RuntimeException('The chosen document could not be found.');
  $upload=['name'=>[0=>$file['name']??''],'error'=>[0=>$file['error']??UPLOAD_ERR_NO_FILE],
   'size'=>[0=>$file['size']??0],'tmp_name'=>[0=>$file['tmp_name']??'']];
  $documents=$this->uploadedFiles($upload,[0=>(string)$old['document_type']],false);
  if(count($documents)!==1)throw new RuntimeException('Choose a replacement document.');
  $doc=$documents[0];
  if($doc['kind']!==$old['document_type'])throw new RuntimeException('The replacement must keep the existing document type.');
  $dir=realpath(__DIR__.'/../../storage/intake/'.$draftId);
  if(!$dir)throw new RuntimeException('Application document storage unavailable.');
  $filename='web_'.bin2hex(random_bytes(16)).'.'.$doc['extension'];$target=$dir.'/'.$filename;
  if(!move_uploaded_file($doc['temp'],$target))throw new RuntimeException('Unable to store the replacement.');
  @chmod($target,0600);
  try {
   $this->db->beginTransaction();
   $q=$this->db->prepare("SELECT status FROM web_application_submissions WHERE draft_id=? FOR UPDATE");$q->execute([$draftId]);
   if($q->fetchColumn()!=='preparing')throw new RuntimeException('Application is locked for confirmation.');
   $this->db->prepare('DELETE FROM intake_qualifications WHERE draft_id=? AND file_id=?')->execute([$draftId,$fileId]);
   $this->db->prepare("UPDATE intake_files SET original_filename=?,mime_type=?,bytes=?,storage_path=?,sha256=?,document_type=?,extraction_hash=NULL,extraction_status='pending',extraction_error=NULL,extracted_json=NULL,verification_status='unverified' WHERE id=? AND draft_id=?")
    ->execute([$doc['original'],$doc['mime'],$doc['bytes'],'storage/intake/'.$draftId.'/'.$filename,hash_file('sha256',$target),$old['document_type'],$fileId,$draftId]);
   if($doc['extension']==='pdf'){
    $this->storePdfText($draftId,$fileId,hash_file('sha256',$target),$browserText);
   }
   $this->db->commit();
   // Remove stale browser-text hints for a replaced document. Never touch the
   // original file until the database change has committed.
   foreach(glob($dir.'/web_text_'.$fileId.'_*.txt')?:[] as $sidecar){
    if($sidecar!==$dir.'/web_text_'.$fileId.'_'.hash_file('sha256',$target).'.txt')@unlink($sidecar);
   }
   $oldPath=realpath(__DIR__.'/../../'.(string)$old['storage_path']);
   if($oldPath && str_starts_with($oldPath,$dir.DIRECTORY_SEPARATOR))@unlink($oldPath);
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();@unlink($target);throw $e;}
 }
 public function addQualification(int $draftId,string $secret,array $post):void {
  $this->ownDraft($draftId,$secret);
  $fileId=(int)($post['file_id']??0);$cat=(string)($post['category']??'');$title=PersonnelFormatting::qualification((string)($post['title']??''));
  if(!in_array($cat,self::QUALIFICATION_CATEGORIES,true)||$title===''||mb_strlen($title)>255)throw new RuntimeException('Select a category and enter a qualification title.');
  $institution=PersonnelFormatting::qualification((string)($post['institution']??''));$description=trim((string)($post['description']??''));
  if(mb_strlen($institution)>255||mb_strlen($description)>5000)throw new RuntimeException('Qualification text is too long.');
  $q=$this->db->prepare("SELECT id FROM intake_files WHERE id=? AND draft_id=? AND status='stored'");$q->execute([$fileId,$draftId]);if(!$q->fetchColumn())throw new RuntimeException('Choose one of your uploaded source documents.');
  $q=$this->db->prepare("INSERT IGNORE INTO intake_qualifications(draft_id,file_id,category,title,institution,description,date_obtained,expiry_date,entry_source,verified,applicant_confirmed) VALUES(?,?,?,?,?,?,?,?,'manual',0,0)");
  $q->execute([$draftId,$fileId,$cat,$title,$institution,$description,self::checkedDate($post['date_obtained']??''),self::checkedDate($post['expiry_date']??'')]);
  if($q->rowCount()===0)throw new RuntimeException('This qualification has already been added for that document.');
 }
 public function analyzeOne(int $draftId,string $secret):array {
  $this->ownDraft($draftId,$secret);$this->limit('analyze',30,60);
  // Existing extraction/cache/locking: one document per request on shared hosting.
  return (new IntakeVerificationService())->analyze($draftId,0,false,true);
 }
 public function requestCode(int $draftId,string $secret,?array $post=null):void {
  $d=$this->ownDraft($draftId,$secret,false);
  if($d['status']==='submitted')throw new RuntimeException('This application is already submitted.');
  if($d['status']==='preparing'){
   if($post===null)throw new RuntimeException('Review your application before requesting the code.');
   $this->saveReview($draftId,$secret,$post,true);
  }
  $d=$this->ownDraft($draftId,$secret,false);
  $p=(array)(json_decode((string)$d['profile_json'],true)?:[]);
  (new ApplicantDuplicateService($this->db))->assertEligible($p+['position_id'=>(int)$d['position_id']],$draftId,false,true);
  $last=$d['confirmation_sent_at']?strtotime((string)$d['confirmation_sent_at']):0;
  if($last&&time()-$last<90)throw new RuntimeException('A code was recently sent. Please check your email before requesting another.');
  $this->limit('code',60,60);
  $code=(string)random_int(100000,999999);
  $q=$this->db->prepare("UPDATE web_application_submissions SET status='awaiting_email',confirmation_hash=?,confirmation_sent_at=NOW(),confirmation_expires_at=DATE_ADD(NOW(),INTERVAL 10 MINUTE),confirmation_attempts=0 WHERE draft_id=? AND status IN ('preparing','awaiting_email')");
  $q->execute([password_hash($code,PASSWORD_DEFAULT),$draftId]);if($q->rowCount()!==1)throw new RuntimeException('The application state changed; refresh.');
  try {
   (new OutlookMailboxService())->sendAuthorizedMessage((string)$d['sender_email'],'Faculty Application — Email Verification Code',"Your Faculty Hiring System application verification code is: ".$code."\n\nThis code expires in 10 minutes. Do not share it.\nIf you did not start this application, ignore this message.");
  }catch(Throwable $e){
   // Never silently finalize an application for an unverified address.
   $this->db->prepare("UPDATE web_application_submissions SET status='preparing',confirmation_hash=NULL,confirmation_expires_at=NULL WHERE draft_id=? AND status='awaiting_email'")->execute([$draftId]);
   error_log('Web application verification delivery: '.$e->getMessage());
   throw new RuntimeException('Verification email could not be sent. Please retry later or submit through the existing HR application email.');
  }
 }
 public function changeBeforeVerification(int $draftId,string $secret):void {
  $d=$this->ownDraft($draftId,$secret,false);
  if($d['status']!=='awaiting_email')throw new RuntimeException('Only unsubmitted applications can be edited.');
  $this->db->prepare("UPDATE web_application_submissions SET status='preparing',confirmation_hash=NULL,confirmation_expires_at=NULL WHERE draft_id=? AND status='awaiting_email'")->execute([$draftId]);
 }
 public function confirmCode(int $draftId,string $secret,string $code):string {
  $this->limit('verify',100,60);
  $d=$this->ownDraft($draftId,$secret,false);
  if($d['status']==='submitted')return (string)$d['reference_code'];
  if($d['status']!=='awaiting_email')throw new RuntimeException('Request an email verification code first.');
  if(!preg_match('/^[0-9]{6}$/',$code))throw new RuntimeException('Enter the six-digit code.');
  $q=$this->db->prepare("UPDATE web_application_submissions SET confirmation_attempts=confirmation_attempts+1 WHERE draft_id=? AND status='awaiting_email' AND confirmation_attempts<8 AND confirmation_expires_at>NOW()");$q->execute([$draftId]);
  if($q->rowCount()!==1)throw new RuntimeException('The verification code expired or too many attempts were made. Request a new code.');
  if(!password_verify($code,(string)$d['confirmation_hash']))throw new RuntimeException('Incorrect verification code.');
  // This existing transaction creates the official applicant, application,
  // repository, unverified evidence and PIS. It deliberately does NOT create an
  // examination approval or send any invitation.
  $verification=new IntakeVerificationService();
  $applicantId=$verification->decide($draftId,'approve','Applicant-confirmed online registration',0);
  if(!$applicantId)throw new RuntimeException('Official registration did not complete.');
  $q=$this->db->prepare("UPDATE web_application_submissions SET status='submitted',confirmation_hash=NULL,confirmation_expires_at=NULL,submitted_at=COALESCE(submitted_at,NOW()) WHERE draft_id=? AND status='awaiting_email'");$q->execute([$draftId]);
  $this->notifyHr($draftId,$applicantId);
  return (string)$d['reference_code'];
 }
 private function notifyHr(int $draftId,int $applicantId):void {
  try {
   require_once __DIR__.'/../models/InternalNotification.php';
   $q=$this->db->prepare("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.name IN ('HR','Human Resources')");$q->execute();
   $app=$this->db->prepare('SELECT official_application_id FROM intake_drafts WHERE id=?');$app->execute([$draftId]);$application=(int)$app->fetchColumn();
   $model=new InternalNotification($this->db);
   foreach($q->fetchAll(PDO::FETCH_COLUMN) as $uid)$model->create([
    'recipient_user_id'=>(int)$uid,'application_id'=>$application,'hiring_process_id'=>null,'source_workflow_action_id'=>null,
    'notification_type'=>'WEB_APPLICATION_READY','title'=>'Online Application Ready for Screening',
    'message'=>'A completed online faculty application is ready for screening and invitation.',
    'target_url'=>BASE_URL.'/web-applications/index.php?draft='.$draftId,
    'notification_key'=>'WEB_APPLICATION_READY:'.$draftId.':'.$uid
   ]);
  }catch(Throwable $e){error_log('Web application HR notification: '.$e->getMessage());}
 }
 /** Unscreened submitted applications, independent of the queue's display limit. */
 public function pendingCount():int {
  return (int)$this->db->query("SELECT COUNT(*) FROM web_application_submissions w JOIN intake_drafts d ON d.id=w.draft_id WHERE w.status='submitted' AND w.review_status='ready'")->fetchColumn();
 }
 public function queue():array {
  // The official applicant profile is authoritative once registered. HR edits
  // must be reflected here without rewriting historical intake evidence.
  return $this->db->query("SELECT w.*,COALESCE(NULLIF(TRIM(CONCAT_WS(' ',a.first_name,NULLIF(a.middle_name,''),a.last_name,NULLIF(a.suffix,''))),''),d.sender_name) sender_name,d.sender_email,d.position_id,d.employment_type,d.official_applicant_id,d.official_application_id,p.name position_name,dep.name department_name FROM web_application_submissions w JOIN intake_drafts d ON d.id=w.draft_id LEFT JOIN applicants a ON a.id=d.official_applicant_id LEFT JOIN positions p ON p.id=d.position_id LEFT JOIN departments dep ON dep.id=p.department_id WHERE w.status='submitted' ORDER BY (w.review_status='ready') DESC,w.submitted_at DESC LIMIT 250")->fetchAll(PDO::FETCH_ASSOC);
 }
 public function details(int $draftId):?array {
  $q=$this->db->prepare("SELECT w.*,COALESCE(NULLIF(TRIM(CONCAT_WS(' ',a.first_name,NULLIF(a.middle_name,''),a.last_name,NULLIF(a.suffix,''))),''),d.sender_name) sender_name,d.sender_email,d.profile_json,d.extracted_profile_json,d.position_id,d.employment_type,d.official_applicant_id,d.official_application_id,d.applicant_confirmed_at,p.name position_name,dep.name department_name FROM web_application_submissions w JOIN intake_drafts d ON d.id=w.draft_id AND d.source='web' LEFT JOIN applicants a ON a.id=d.official_applicant_id LEFT JOIN positions p ON p.id=d.position_id LEFT JOIN departments dep ON dep.id=p.department_id WHERE w.draft_id=? AND w.status='submitted'");
  $q->execute([$draftId]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
 }
 public function history(int $draftId):array {
  $q=$this->db->prepare('SELECT a.action,a.detail,a.created_at,CONCAT_WS(" ",u.first_name,u.last_name) staff_name FROM intake_audit a LEFT JOIN users u ON u.id=a.user_id WHERE a.draft_id=? ORDER BY a.id DESC LIMIT 60');
  $q->execute([$draftId]);return $q->fetchAll(PDO::FETCH_ASSOC);
 }
 public function invitations():array {
  $automation=new IntakeDecisionAutomationService();$results=[];
  foreach(['approve','reserve','decline'] as $action){$results[$action]=$automation->templateFor($action);}
  return $results;
 }
 public function act(int $draftId,int $uid,array $post):string {
  if($uid<=0)throw new RuntimeException('Staff authorization required.');
  $action=(string)($post['action']??'');
  if(!in_array($action,['invite','reserve','decline','reopen'],true))throw new RuntimeException('Invalid screening action.');
  $row=$this->details($draftId);if(!$row)throw new RuntimeException('Completed online application not found.');
  if($action==='reopen'){
   if($row['review_status']!=='reserved')throw new RuntimeException('Only a reserved application can be reopened.');
   $this->db->beginTransaction();try{
    $this->db->prepare("UPDATE web_application_submissions SET review_status='ready',reviewed_by=?,reviewed_at=NOW(),review_note=NULL,communication_id=NULL WHERE draft_id=? AND review_status='reserved'")->execute([$uid,$draftId]);
    $this->db->prepare("UPDATE applications SET status='active' WHERE id=? AND status='pull'")->execute([(int)$row['official_application_id']]);
    $this->db->commit();return 'Reserved application reopened for screening.';
   }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
  }
  if($row['review_status']!=='ready')throw new RuntimeException('This screening decision is already finalized.');
  $communication=new CommunicationCenter();
  if($row['communication_id']){
   $q=$this->db->prepare('SELECT state FROM applicant_communications WHERE id=?');$q->execute([(int)$row['communication_id']]);
   if($q->fetchColumn()==='sent_to_graph' && $action==='invite'){
    $this->db->prepare("UPDATE web_application_submissions SET review_status='invited',reviewed_by=?,reviewed_at=NOW() WHERE draft_id=? AND review_status='ready'")->execute([$uid,$draftId]);
    return 'Invitation already accepted by Outlook; no duplicate was sent.';
   }
   throw new RuntimeException('A screening message has already been prepared. Review Communications history and its delivery status before retrying; no duplicate invitation will be created.');
  }
  $templates=$this->invitations();$templateAction=$action==='invite'?'approve':$action;
  $tpl=$templates[$templateAction];if(!$tpl)throw new RuntimeException('Activate an official '.$templateAction.' template before deciding.');
  $reason=trim((string)($post['reason']??''));
  if($action!=='invite'&&$reason==='')throw new RuntimeException('Provide the screening reason first.');
  $payload=['applicant_id'=>(int)$row['official_applicant_id'],'template_id'=>(int)$tpl['id'],
   'event_key'=>'web-screening-'.$draftId.'-'.$action,'requirements'=>$reason];
  if($action==='invite'){
   $payload['proposed_exam_at']=(string)($post['proposed_exam_at']??'');$payload['proposed_venue']=(string)($post['proposed_venue']??'');
   $p=$this->db->prepare('SELECT id FROM hiring_processes WHERE application_id=?');$p->execute([(int)$row['official_application_id']]);
   $payload['process_id']=(int)$p->fetchColumn();
   // Uses existing scheduling validation, active invitation guards and exam eligibility.
   (new SchedulingReplyService())->proposal($payload);
  }
  // Write the outbox record BEFORE sending, so network errors cannot cause an
  // accidental duplicate email when HR retries the action.
  $commId=$communication->prepare($payload,$uid);
  $q=$this->db->prepare('UPDATE web_application_submissions SET communication_id=? WHERE draft_id=? AND review_status=\'ready\' AND communication_id IS NULL');$q->execute([$commId,$draftId]);
  if($q->rowCount()!==1)throw new RuntimeException('This application was handled concurrently. Check Communications history before sending.');
  if($action==='invite'){
   $communication->approveAndSend($commId,$uid);
   $this->db->prepare("UPDATE web_application_submissions SET review_status='invited',reviewed_by=?,reviewed_at=NOW() WHERE draft_id=? AND review_status='ready'")->execute([$uid,$draftId]);
   return 'Outlook accepted the invitation. The applicant can now confirm the schedule by replying to the email.';
  }
  $this->db->beginTransaction();try {
   $new=$action==='reserve'?'reserved':'declined';$appStatus=$action==='reserve'?'pull':'rejected';
   $this->db->prepare('UPDATE web_application_submissions SET review_status=?,reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE draft_id=?')->execute([$new,$uid,mb_substr($reason,0,2000),$draftId]);
   $this->db->prepare('UPDATE applications SET status=? WHERE id=? AND status=\'active\'')->execute([$appStatus,(int)$row['official_application_id']]);
   $this->db->commit();
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
  $communication->approveAndSend($commId,$uid);
  return 'Screening decision saved. Outlook accepted the applicant notification.';
 }
}
