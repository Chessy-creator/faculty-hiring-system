<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../helpers/form-options.php';
require_once __DIR__.'/../helpers/PersonnelFormatting.php';
require_once __DIR__.'/../helpers/validation.php';
require_once __DIR__.'/../models/Applicant.php';
require_once __DIR__.'/GeminiService.php';
require_once __DIR__.'/QualificationMatchingService.php';
require_once __DIR__.'/PisExcelService.php';
final class IntakeVerificationService {
 private PDO $db;
 public const FIELDS=['title'=>30,'first_name'=>100,'middle_name'=>100,'last_name'=>100,'suffix'=>30,'former_name'=>200,'date_of_birth'=>10,'nationality'=>100,'citizenship_status'=>50,'additional_citizenship'=>255,'work_authorization_status'=>100,'email'=>150,'phone'=>50,'secondary_phone'=>50,'address_line'=>255,'barangay'=>100,'city'=>100,'province'=>100,'postal_code'=>20,'country'=>100,'permanent_address_line'=>255,'permanent_barangay'=>100,'permanent_city'=>100,'permanent_province'=>100,'permanent_postal_code'=>20,'permanent_country'=>100,'permanent_same_as_current'=>1,'nickname'=>100,'date_hired'=>20,'employee_number'=>60,'tin_number'=>35,'sss_number'=>35,'hdmf_number'=>35,'philhealth_number'=>35,'work_phone'=>50,'official_email'=>150,'gender'=>40,'civil_status'=>50,'religion'=>80,'birth_place'=>160,'height_inches'=>15,'weight_kilos'=>15,'province_of_origin'=>100,'languages_spoken'=>250,'spouse_name'=>150,'spouse_contact'=>50,'spouse_occupation'=>160,'spouse_work_address'=>255,'emergency_name'=>160,'emergency_relationship'=>80,'emergency_address'=>255,'emergency_phone'=>50,'skills_primary'=>255,'skills_primary_years'=>20,'skills_secondary'=>255,'skills_secondary_years'=>20,'dependent_1'=>255,'dependent_2'=>255,'dependent_3'=>255,'dependent_4'=>255,'edu_1'=>500,'edu_2'=>500,'edu_3'=>500,'edu_4'=>500,'edu_5'=>500,'edu_6'=>500,'employment_1'=>500,'employment_2'=>500,'employment_3'=>500,'employment_4'=>500,'employment_5'=>500,'employment_6'=>500,'exam_1'=>255,'exam_2'=>255,'exam_3'=>255,'exam_4'=>255,'affiliation_1'=>255,'affiliation_2'=>255,'affiliation_3'=>255,'affiliation_4'=>255,'training_1'=>500,'training_2'=>500,'training_3'=>500,'training_4'=>500,'training_5'=>500,'training_6'=>500,'teaching_1'=>255,'teaching_2'=>255,'teaching_3'=>255,'teaching_4'=>255,'teaching_5'=>255,'teaching_6'=>255,'teaching_7'=>255,'teaching_8'=>255,'teaching_9'=>255,'teaching_10'=>255,'teaching_11'=>255,'teaching_12'=>255,'reference_1'=>500,'reference_2'=>500,'reference_3'=>500];
 private const TYPES=['resume','tor','license','certificate','diploma','other'];
 public function __construct(){$this->db=Database::getConnection();}
 private function audit(int $id,int $uid,string $action,string $detail):void {$q=$this->db->prepare('INSERT INTO intake_audit(draft_id,user_id,action,detail) VALUES(?,?,?,?)');$q->execute([$id,$uid>0?$uid:null,$action,substr($detail,0,500)]);}
 public function profile(array $draft):array {return PersonnelFormatting::profile((array)(json_decode((string)($draft['profile_json']??''),true)?:[]));}
 /** Format structured PIS values using the same policy as official registration. */
 public static function formatPersonnelValue(string $field,string $value):string {
  return PersonnelFormatting::field($field,$value);
 }
 /** Do not replace an existing sender identity with an incomplete extracted name. */
 public static function applicantName(array $profile):string {
  $first=self::formatPersonnelValue('first_name',(string)($profile['first_name']??''));
  $last=self::formatPersonnelValue('last_name',(string)($profile['last_name']??''));
  if($first===''||$last==='')return '';
  $parts=[];
  foreach(['first_name','middle_name','last_name','suffix'] as $field){
   $value=self::formatPersonnelValue($field,(string)($profile[$field]??''));
   if($value!=='')$parts[]=$value;
  }
  return mb_substr(implode(' ',$parts),0,250,'UTF-8');
 }
 public function qualifications(int $id):array {$q=$this->db->prepare('SELECT q.*,f.original_filename FROM intake_qualifications q LEFT JOIN intake_files f ON f.id=q.file_id WHERE q.draft_id=? ORDER BY q.id');$q->execute([$id]);return array_map([PersonnelFormatting::class,'qualificationFields'],$q->fetchAll());}
 public function positions():array {return (new Applicant($this->db))->getActivePositions();}
 public function previewMaq(int $draftId):array {
  $d=$this->draft($draftId);
  $stmt=$this->db->prepare('SELECT category,title,institution,description,date_obtained,expiry_date FROM intake_qualifications WHERE draft_id=? AND verified=1 ORDER BY id');
  $stmt->execute([$draftId]);
  $quals=$stmt->fetchAll(PDO::FETCH_ASSOC);
  $result=(new QualificationMatchingService($this->db))->previewIntake((int)$d['position_id'],$quals);
  $result['confirmed_qualifications']=count($quals);
  return $result;
 }

 private function draft(int $id,bool $lock=false):array {$q=$this->db->prepare('SELECT * FROM intake_drafts WHERE id=?'.($lock?' FOR UPDATE':''));$q->execute([$id]);return $q->fetch()?:throw new RuntimeException('Draft not found.');}
 private function editable(array $d):void {if(in_array($d['status'],['Processed','Excluded','Reserved'],true))throw new RuntimeException('This decision is final or reserved. Reopen a reservation before editing.');}
 private function clean(array $input):array {
  $v=[];foreach(self::FIELDS as $k=>$max) {$raw=$input[$k]??'';$v[$k]=$k==='permanent_same_as_current'?(!empty($raw)?1:0):mb_substr(trim(is_scalar($raw)?(string)$raw:''),0,$max,'UTF-8');}
  $v=PersonnelFormatting::profile($v);
  if($v['date_of_birth']!=='' && (!preg_match('/^\d{4}-\d\d-\d\d$/',$v['date_of_birth']) || !DateTimeImmutable::createFromFormat('!Y-m-d',$v['date_of_birth'])))throw new RuntimeException('Invalid birth date.');
  if($v['email']!==''&&!validateEmail($v['email']))throw new RuntimeException('Invalid applicant email.');
  foreach(['citizenship_status'=>['','Filipino citizen','Dual citizen','Foreign national'], 'work_authorization_status'=>['','Not applicable','Citizen / no permit required','Permanent resident','Valid work permit / visa held','Work permit / visa required','Sponsorship required','Other / to be verified']] as $field=>$choices)if(!in_array($v[$field],$choices,true))$v[$field]='';
  return $v;
 }
 public function save(int $id,array $post,int $uid):void {
  $d=$this->draft($id);$this->editable($d);
  $submitted=array_intersect_key($post,self::FIELDS);
  $existingProfile=$this->profile($d);
  foreach(['gender','civil_status'] as $field){
   if(array_key_exists($field,$submitted) && !fhsChoiceAllowed($submitted[$field],fhsPersonnelChoices($field),(string)($existingProfile[$field]??''),true))
    throw new RuntimeException('Select a valid '.str_replace('_',' ',$field).'.');
  }
  // Normalize submitted structured personnel fields; keep raw extraction evidence and free-text content unchanged.
  foreach($submitted as $field=>$raw){
   if(is_scalar($raw))$submitted[$field]=self::formatPersonnelValue($field,(string)$raw);
  }
  $errors=fhsValidateContactFields($submitted);
  if($errors)throw new RuntimeException(implode(' ', $errors));
  $profile=$this->clean(array_merge($this->profile($d),$submitted));
  $position=(int)($post['position_id']??0);$type=(string)($post['employment_type']??'');
  if($type!==''&&!in_array($type,['full_time','part_time'],true))throw new RuntimeException('Invalid employment type.');
  $q=$this->db->prepare('UPDATE intake_drafts SET profile_json=?,position_id=?,employment_type=?,sender_name=?,review_notes=?,reviewed_by=? WHERE id=?');
  $applicantName=self::applicantName($profile);
  if($applicantName==='')$applicantName=(string)($d['sender_name']??'');
  $q->execute([json_encode($profile),$position?:null,$type?:null,$applicantName,substr((string)($post['review_notes']??$d['review_notes']??''),0,10000),$uid,$id]);
  $this->audit($id,$uid,'profile_verified','HR saved editable profile and target position.');
 }
 public function fileUpdate(int $id,array $post,int $uid):void {
  $this->editable($this->draft($id));$fid=(int)($post['file_id']??0);$type=(string)($post['document_type']??'other');$status=(string)($post['verification_status']??'unverified');
  if(!in_array($type,self::TYPES,true)||!in_array($status,['unverified','verified'],true))throw new RuntimeException('Invalid document classification.');
  $q=$this->db->prepare('UPDATE intake_files SET document_type=?,verification_status=? WHERE id=? AND draft_id=? AND archived_at IS NULL');$q->execute([$type,$status,$fid,$id]);
  if($status==='verified'){require_once __DIR__.'/DocumentRequestService.php';(new DocumentRequestService($this->db))->completeForIntakeFile($fid,$uid);}
  $this->audit($id,$uid,'document_reviewed','HR classified file #'.$fid.' as '.$type.' ('.$status.')');
 }
 public function saveQualification(int $id,array $post,int $uid):void {
  $this->editable($this->draft($id));$qid=(int)($post['qualification_id']??0);
  $category=(string)($post['category']??'other');$categories=['education','license','certification','training','teaching_experience','industry_experience','research','other'];
  if(!in_array($category,$categories,true))throw new RuntimeException('Invalid category.');
  $title=mb_substr(PersonnelFormatting::qualification((string)($post['title']??'')),0,255,'UTF-8');if($title==='')throw new RuntimeException('Qualification title required.');
  $q=$this->db->prepare('UPDATE intake_qualifications SET category=?,title=?,institution=?,description=?,verified=? WHERE id=? AND draft_id=?');
  $q->execute([$category,$title,mb_substr(PersonnelFormatting::qualification((string)($post['institution']??'')),0,255,'UTF-8'),substr((string)($post['description']??''),0,5000),!empty($post['verified'])?1:0,$qid,$id]);
  $this->audit($id,$uid,'qualification_reviewed','HR reviewed qualification #'.$qid);
 }
 /** Save all current qualification edits and evidence confirmations atomically.
  * The entire set is submitted, including qualifications hidden by the source viewer.
  * A stale or incomplete set must not silently erase verification decisions.
  */
 public function saveQualificationsBulk(int $id,array $post,int $uid):void {
  $submitted=$post['qualifications']??null;
  if(!is_array($submitted)||!$submitted)throw new RuntimeException('No qualifications were submitted. Refresh the page and retry.');
  $categories=['education','license','certification','training','teaching_experience','industry_experience','research','other'];
  $verificationMode=(string)($post['verification_mode']??'keep');
  if(!in_array($verificationMode,['keep','confirm_all','clear_all'],true))throw new RuntimeException('Invalid qualification confirmation action.');
  // The checkbox is also understood without JavaScript. Explicit clear-all
  // requires a user interaction, never the absence of a POST checkbox.
  if($verificationMode==='keep' && !empty($post['confirm_all']))$verificationMode='confirm_all';
  $this->db->beginTransaction();
  try {
   $this->editable($this->draft($id,true));
   $query=$this->db->prepare('SELECT id,verified FROM intake_qualifications WHERE draft_id=? ORDER BY id FOR UPDATE');
   $query->execute([$id]);
   $existingVerification=[];
   foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row){
    $existingVerification[(int)$row['id']]=(int)$row['verified'];
   }
   $ids=array_keys($existingVerification);
   if(count($ids)!==count($submitted))throw new RuntimeException('The qualification list changed. Refresh before saving to avoid losing changes.');
   $update=$this->db->prepare('UPDATE intake_qualifications SET category=?,title=?,institution=?,description=?,verified=? WHERE id=? AND draft_id=?');
   foreach($ids as $qid){
    $fields=$submitted[(string)$qid]??null;
    if(!is_array($fields))throw new RuntimeException('The qualification list changed. Refresh before saving.');
    foreach(['category','title','institution','description'] as $key){
     if(!array_key_exists($key,$fields)||!is_string($fields[$key]))throw new RuntimeException('Incomplete qualification data. Refresh before saving.');
    }
    $category=$fields['category'];
    if(!in_array($category,$categories,true))throw new RuntimeException('Invalid qualification category.');
    $title=PersonnelFormatting::qualification($fields['title']);
    if($title===''||mb_strlen($title,'UTF-8')>255)throw new RuntimeException('Qualification titles are required and must be at most 255 characters.');
    $institution=PersonnelFormatting::qualification($fields['institution']);
    $description=trim($fields['description']);
    if(mb_strlen($institution,'UTF-8')>255||mb_strlen($description,'UTF-8')>5000)throw new RuntimeException('Qualification text exceeds the permitted length.');
    $confirmed=$verificationMode==='confirm_all'?1:($verificationMode==='clear_all'?0:$existingVerification[$qid]);
    $update->execute([$category,$title,$institution,$description,$confirmed,$qid,$id]);
   }
   $this->audit($id,$uid,'qualifications_bulk_reviewed','HR saved edits for '.count($ids).' qualifications; confirmation action: '.$verificationMode.'.');
   $this->db->commit();
  } catch(Throwable $error) {
   if($this->db->inTransaction())$this->db->rollBack();
   throw $error;
  }
 }
 /** HR can record evidence while AI is unavailable; MAQ still uses only confirmed items. */
 public function addManualQualification(int $id,array $post,int $uid):void {
  $this->editable($this->draft($id));
  $fileId=(int)($post['file_id']??0);
  $category=(string)($post['category']??'');
  $categories=['education','license','certification','training','teaching_experience','industry_experience','research','other'];
  if(!in_array($category,$categories,true))throw new RuntimeException('Select a valid qualification category.');
  $title=mb_substr(PersonnelFormatting::qualification((string)($post['title']??'')),0,255,'UTF-8');
  if($title==='')throw new RuntimeException('Enter a qualification title.');
  $q=$this->db->prepare("SELECT id FROM intake_files WHERE id=? AND draft_id=? AND status='stored' AND archived_at IS NULL");
  $q->execute([$fileId,$id]);
  if(!$q->fetchColumn())throw new RuntimeException('Choose a stored source document for this qualification.');
  $q=$this->db->prepare('INSERT IGNORE INTO intake_qualifications(draft_id,file_id,category,title,institution,description,verified,entry_source) VALUES(?,?,?,?,?,?,?,?)');
  $q->execute([$id,$fileId,$category,$title,mb_substr(PersonnelFormatting::qualification((string)($post['institution']??'')),0,255,'UTF-8'),mb_substr(trim((string)($post['description']??'')),0,5000,'UTF-8'),!empty($post['verified'])?1:0,'manual']);
  if($q->rowCount()===0)throw new RuntimeException('This qualification is already recorded for the selected document. Review its existing entry.');
  $this->audit($id,$uid,'manual_qualification','HR recorded qualification from attachment #'.$fileId.'; evidence confirmation: '.(!empty($post['verified'])?'yes':'pending'));
 }

 /** Merge AI-provided PIS data without overwriting fields already reviewed by HR. */
 private function mergeExtractedProfile(int $id,array $profile):void {
  if(!$profile)return;
  $draft=$this->draft($id);
  $current=$this->profile($draft);
  $extracted=(array)(json_decode((string)($draft['extracted_profile_json']??''),true)?:[]);
  $webIdentity=($draft['source']??'outlook')==='web';
  foreach($profile as $k=>$value)if(isset(self::FIELDS[$k]) && is_string($value) && $value!==''){
   $extracted[$k]=$value;
   // Online applicants entered these identity fields themselves before upload.
   // Even a blank middle name/suffix is intentional until the applicant edits it;
   // retain Gemini's guesses as suggestions, but never merge them into web names.
   // "title" is not an editable identity field in either intake review.
   // An AI guess such as "Instructor II - Web Systems" is a position, not a
   // personal honorific; retain it in extracted_profile_json for HR reference
   // but never merge it into the official applicant profile.
   if($k==='title' || ($webIdentity && in_array($k,['first_name','middle_name','last_name','suffix'],true)))continue;
   if(empty($current[$k]))$current[$k]=PersonnelFormatting::field($k,$value);
  }
  $q=$this->db->prepare('UPDATE intake_drafts SET profile_json=?,extracted_profile_json=? WHERE id=?');
  $q->execute([json_encode($current),json_encode($extracted),$id]);
 }

 /** Only the opened draft's eligible, unprocessed or changed files trigger automatic AI. */
 public function hasPendingAutomaticAnalysis(int $id):bool {
  $draft=$this->draft($id);
  if(in_array($draft['status'],['Processed','Excluded','Reserved'],true))return false;
  $q=$this->db->prepare("SELECT * FROM intake_files WHERE draft_id=? AND status='stored' AND archived_at IS NULL ORDER BY id");
  $q->execute([$id]);
  $root=realpath(__DIR__.'/../../storage/intake/'.$id);
  if(!$root)return false;
  foreach($q->fetchAll() as $file){
   $ext=strtolower(pathinfo((string)$file['original_filename'],PATHINFO_EXTENSION));
   if(!in_array($ext,['pdf','docx','txt','jpg','jpeg','png'],true))continue;
   $path=realpath(__DIR__.'/../../'.(string)$file['storage_path']);
   if(!$path||strpos($path,$root.DIRECTORY_SEPARATOR)!==0||!is_readable($path))continue;
   $hash=hash_file('sha256',$path);
   if($file['extraction_hash']===$hash && in_array($file['extraction_status'],['completed','failed'],true))continue;
   return true;
  }
  return false;
 }

 /**
  * Outlook intake: accept normally received documents once their current bytes
  * have been analyzed successfully. This is document-receipt verification only;
  * extracted qualifications still require explicit HR confirmation for MAQ.
  *
  * Keep manual HR decisions authoritative. Files HR explicitly reviewed and
  * replacement documents received through Document Requests must never be
  * silently accepted (or cause existing evidence to be archived).
  */
 public function autoVerifyAnalyzedOutlookFiles(int $id):int {
  $draft=$this->draft($id);
  if(($draft['source']??'outlook')!=='outlook' || in_array($draft['status'],['Processed','Excluded','Reserved'],true))return 0;
  $root=realpath(__DIR__.'/../../storage/intake/'.$id);
  if(!$root)return 0;
  $q=$this->db->prepare("SELECT f.id,f.storage_path,f.extraction_hash FROM intake_files f
   WHERE f.draft_id=? AND f.status='stored' AND f.archived_at IS NULL
   AND f.verification_status='unverified' AND f.extraction_status='completed'
   AND f.document_type IN ('resume','tor','license','certificate','diploma')
   AND f.extraction_hash IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM document_request_receipts r WHERE r.intake_file_id=f.id)
   AND NOT EXISTS (SELECT 1 FROM intake_audit a WHERE a.draft_id=f.draft_id
    AND a.action='document_reviewed'
    AND a.detail LIKE CONCAT('HR classified file #',f.id,' as %'))
   ORDER BY f.id");
  $q->execute([$id]);
  $update=$this->db->prepare("UPDATE intake_files f SET f.verification_status='verified'
   WHERE f.id=? AND f.draft_id=? AND f.status='stored' AND f.archived_at IS NULL
   AND f.verification_status='unverified' AND f.extraction_status='completed'
   AND f.extraction_hash=?
   AND NOT EXISTS (SELECT 1 FROM document_request_receipts r WHERE r.intake_file_id=f.id)
   AND NOT EXISTS (SELECT 1 FROM intake_audit a WHERE a.draft_id=f.draft_id
    AND a.action='document_reviewed'
    AND a.detail LIKE CONCAT('HR classified file #',f.id,' as %'))");
  $verified=0;
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $file){
   $path=realpath(__DIR__.'/../../'.(string)$file['storage_path']);
   if(!$path || !str_starts_with($path,$root.DIRECTORY_SEPARATOR) || !is_readable($path))continue;
   $currentHash=hash_file('sha256',$path);
   if(!is_string($currentHash) || !hash_equals((string)$file['extraction_hash'],$currentHash))continue;
   // Updating the status and recording why it changed are one operation.
   $this->db->beginTransaction();
   try {
    $update->execute([(int)$file['id'],$id,(string)$file['extraction_hash']]);
    if($update->rowCount()===1){
     $this->audit($id,0,'auto_document_verified','Document #'.(int)$file['id'].' accepted automatically after successful analysis; qualification evidence still requires HR confirmation.');
     $verified++;
    }
    $this->db->commit();
   } catch(Throwable $verifyError){
    if($this->db->inTransaction())$this->db->rollBack();
    throw $verifyError;
   }
  }
  return $verified;
 }

 /** Applicant-prepared text is supplementary. Only the current PDF hash is accepted,
  * and only for web submissions. Outlook intake remains unchanged. */
 private function webPdfText(int $draftId,int $fileId,string $hash):?string {
  $path=__DIR__.'/../../storage/intake/'.$draftId.'/web_text_'.$fileId.'_'.$hash.'.txt';
  if(!is_file($path)||!is_readable($path)||filesize($path)>85000)return null;
  $text=file_get_contents($path);
  return is_string($text) && mb_strlen(trim($text),'UTF-8')>=120 ? trim($text) : null;
 }

 /** $automatic limits work to one file per HTTP request for shared hosting.
  * Optional $onlyFileId allows a public applicant to retry one failed file
  * without reprocessing already-successful cached attachments. */
 public function analyze(int $id,int $uid,bool $retry=false,bool $automatic=false,?int $onlyFileId=null):array {
  $d=$this->draft($id);$this->editable($d);
  $q=$this->db->prepare("SELECT * FROM intake_files WHERE draft_id=? AND status='stored' AND archived_at IS NULL ORDER BY id");$q->execute([$id]);$files=$q->fetchAll();
  if(!$files)return ['processed'=>0,'errors'=>$automatic?[]:['No stored intake documents found. Check the applicant attachments.'],'busy'=>false,'pending'=>false];

  // PHP file locks work on both Windows XAMPP and shared Linux hosting; the lock
  // is per draft, so two HR tabs cannot simultaneously charge Gemini for a file.
  $root=realpath(__DIR__.'/../../storage/intake/'.$id);
  if(!$root)throw new RuntimeException('Intake attachment folder is unavailable.');
  $lock=@fopen($root.'/.analysis.lock','c');
  if(!$lock)throw new RuntimeException('Unable to lock this intake for AI analysis.');
  if(!flock($lock,LOCK_EX|LOCK_NB)){
   fclose($lock);
   return ['processed'=>0,'errors'=>[],'busy'=>true,'pending'=>true];
  }
  try {
   // Recheck after acquiring the lock; another request may have just finished.
   if($automatic && !$retry && !$this->hasPendingAutomaticAnalysis($id))return ['processed'=>0,'errors'=>[],'busy'=>false,'pending'=>false];
   $q->execute([$id]);$files=$q->fetchAll();
   $processed=0;$errors=[];$skipped=[];$gemini=null;$fallbackUsed=false;
   $hasResume=false;
   foreach($files as $candidate){
    if(($candidate['document_type']??'')==='resume'||preg_match('/resume|cv|curriculum/i',(string)$candidate['original_filename'])){$hasResume=true;break;}
   }
   $profileCandidateUsed=false;
   foreach($files as $file){
    $idFile=(int)$file['id'];
    if($onlyFileId!==null && $idFile!==$onlyFileId)continue;
    if($onlyFileId!==null && $retry && $file['extraction_status']!=='failed')continue;
    $path=realpath(__DIR__.'/../../'.(string)$file['storage_path']);
    if(!$path||strpos($path,$root.DIRECTORY_SEPARATOR)!==0){$errors[]='Missing or invalid file #'.$idFile;continue;}
    $hash=hash_file('sha256',$path);
    if(!$retry && $file['extraction_hash']===$hash && $file['extraction_status']==='completed')continue;
    // Never automatically retry an unchanged failure on every page opening.
    // The existing manual Analyze / Retry buttons retain their normal behavior.
    if($automatic && !$retry && $file['extraction_hash']===$hash && $file['extraction_status']==='failed')continue;
    $ext=strtolower(pathinfo((string)$file['original_filename'],PATHINFO_EXTENSION));
    if(!in_array($ext,['pdf','docx','txt','jpg','jpeg','png'],true)){$skipped[]=$file['original_filename'].': unsupported file type';continue;}
    $mime=['pdf'=>'application/pdf','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','txt'=>'text/plain','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png'][$ext];
    $browserText=(($d['source']??'outlook')==='web' && $ext==='pdf')?$this->webPdfText($id,$idFile,$hash):null;
    $type=$file['document_type'];
    if($type==='other'){
     $name=$file['original_filename'];
     if(preg_match('/resume|cv|curriculum/i',$name))$type='resume';
     elseif(preg_match('/transcript|tor/i',$name))$type='tor';
     elseif(preg_match('/license|prc/i',$name))$type='license';
     elseif(preg_match('/diploma/i',$name))$type='diploma';
     else $type='other';
    }
    // Keep the existing single unnamed-resume fallback, including across the
    // separate requests used by automatic one-document-at-a-time extraction.
    $fallbackResume=false;
    if(in_array($type,['other','certificate'],true) && !$hasResume && !$profileCandidateUsed && !preg_match('/transcript|tor|license|prc|diploma|certificate|certification/i',(string)$file['original_filename'])){
     $type='resume';$profileCandidateUsed=true;$fallbackResume=true;
    }
    try {
     $completed=($file['extraction_status']==='completed' && $file['extraction_hash']===$hash);
     if($completed && $type!=='resume'){$skipped[]=$file['original_filename'].': completed qualification document (not a resume)';continue;}
     // Instantiate Gemini only when a document really needs processing.
     if($gemini===null){
      $gemini=new GeminiService();
      // Earlier Gemini cooldown logic could skip every configured model after
      // a recent 503. A manual HR retry must actually contact the API again.
      if($retry)$gemini->allowImmediateRetry();
     }
     $profile=[];
     $items=[];
     $profileFailed=false;
     $analysisType=$type;
     $previous=(array)(json_decode((string)($file['extracted_json']??''),true)?:[]);
     $sameFailedFile=$file['extraction_hash']===$hash && $file['extraction_status']==='failed';
     $priorProfile=$sameFailedFile?(array)($previous['profile']??[]):[];
     $priorQualifications=$sameFailedFile && !empty($previous['qualifications_complete']) && ($previous['document_type']??'')===$type
       ?(array)($previous['qualifications']??[]):null;
     $detectedType=null;
     if($type==='resume' && !$completed && $priorQualifications!==null){
      // A previous attempt already obtained qualifications. Retry only its missing PIS.
      $items=$priorQualifications;
      if($priorProfile){$profile=$priorProfile;}
      else try {$profile=$gemini->extractApplicantProfile($path,$mime,$browserText);}
      catch(Throwable $profileError){$profileFailed=true;$errors[]=$file['original_filename'].': PIS extraction: '.$profileError->getMessage();}
     }elseif($type==='resume' && !$completed && $priorProfile){
      // Previously extracted PIS data is retained even when qualifications failed.
      $profile=$priorProfile;
      $extracted=$gemini->extractIntakeQualifications($path,$mime,$type,$browserText);
      $items=$extracted['qualifications'];$detectedType=$extracted['document_type'];
     }elseif($type==='resume' && !$completed){
      try {
       // One request extracts both PIS fields and qualifications for this resume.
       $combined=$gemini->extractApplicantResume($path,$mime,$browserText);
       $profile=$combined['profile'];
       $items=$combined['qualifications'];
       $detectedType=$combined['document_type'];
      }catch(GeminiCombinedExtractionFallbackException $combinedError){
       // Preserve the original extraction behavior when the model cannot return
       // a valid combined result; do not retry transient API failures this way.
       try {$profile=$gemini->extractApplicantProfile($path,$mime,$browserText);}
       catch(Throwable $profileError){
        $profileFailed=true;
        $errors[]=$file['original_filename'].': PIS extraction: '.$profileError->getMessage();
       }
       $items=$gemini->extractQualifications($path,$mime,$type,$browserText);
      }
     }else{
      if($type==='resume'){
       try {$profile=$gemini->extractApplicantProfile($path,$mime,$browserText);}
       catch(Throwable $profileError){
        $profileFailed=true;
        $errors[]=$file['original_filename'].': PIS extraction: '.$profileError->getMessage();
       }
      }
      if($completed && !$profile){$skipped[]=$file['original_filename'].': no PIS information extracted';continue;}
      if($completed){
       $items=[];
      }else{
       $extracted=$gemini->extractIntakeQualifications($path,$mime,$type,$browserText);
       $items=$extracted['qualifications'];
       $detectedType=$extracted['document_type'];
      }
     }
     // HR-verified classifications remain authoritative. An uncertain model
     // result leaves the filename/rule-based type unchanged for HR review.
     if(($file['verification_status']??'unverified')!=='verified' && $detectedType!==null && ($detectedType!=='other' || $type==='other' || $fallbackResume)){
      $type=$detectedType;
     }
     if($type==='resume'){
      $hasResume=true;
      // A falsely named TOR/PRC that is actually a CV still needs its PIS
      // data. This is an exceptional PIS extraction, not a classification call.
      if($analysisType!=='resume' && !$profile && !$completed){
       try {$profile=$gemini->extractApplicantProfile($path,$mime,$browserText);}
       catch(Throwable $profileError){$profileFailed=true;$errors[]=$file['original_filename'].': PIS extraction: '.$profileError->getMessage();}
      }
     }else{
      $profile=[]; // Never populate applicant PIS using a TOR/PRC/certificate.
     }
     $this->db->beginTransaction();
     $this->mergeExtractedProfile($id,$profile);
     if(!$completed){
      $u=$this->db->prepare("DELETE FROM intake_qualifications WHERE file_id=? AND draft_id=? AND verified=0 AND entry_source='ai'");$u->execute([$idFile,$id]);
      $insert=$this->db->prepare('INSERT IGNORE INTO intake_qualifications(draft_id,file_id,category,title,institution,description,date_obtained,expiry_date) VALUES(?,?,?,?,?,?,?,?)');
      foreach($items as $item){
       if(empty($item['title'])||!in_array($item['category']??'', ['education','license','certification','training','teaching_experience','industry_experience','research','other'],true))continue;
       $date=static fn($v)=>is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)?$v:null;
       $insert->execute([$id,$idFile,$item['category'],mb_substr($item['title'],0,255),mb_substr((string)($item['institution']??''),0,255),$item['description']??'', $date($item['date_obtained']??null),$date($item['expiry_date']??null)]);
      }
     }
     if($completed){
      $previous=(array)(json_decode((string)($file['extracted_json']??''),true)?:[]);
      $previous['profile']=array_merge((array)($previous['profile']??[]),$profile);
      $u=$this->db->prepare('UPDATE intake_files SET extracted_json=? WHERE id=?');$u->execute([json_encode($previous),$idFile]);
     }else{
      $status=$profileFailed?'failed':'completed';
      $errorText=$profileFailed?'PIS extraction unavailable; qualifications preserved. Retry PIS or verify manually.':null;
      $u=$this->db->prepare('UPDATE intake_files SET document_type=?,extraction_hash=?,extraction_status=?,extracted_json=?,extraction_error=? WHERE id=? AND draft_id=?');
      $u->execute([$type,$hash,$status,json_encode(['profile'=>$profile,'qualifications'=>$items,'detected_document_type'=>$detectedType,'document_type'=>$analysisType,'qualifications_complete'=>true]),$errorText,$idFile,$id]);
     }
     $this->db->commit();
     if(!$profileFailed)$processed++;
     $this->audit($id,$uid,$profileFailed?'extraction_partial':'extracted','Analyzed attachment #'.$idFile);
     if($gemini->consumeFallbackUsed())$fallbackUsed=true;
    }catch(Throwable $e){
     if($this->db->inTransaction())$this->db->rollBack();
     $errors[]=$file['original_filename'].': '.$e->getMessage();
     // A PIS extraction may succeed while the qualification request fails.
     // Retain it for HR review and skip re-extracting it on the next attempt.
     if(!empty($profile) && $type==='resume'){
      try {
       $this->db->beginTransaction();
       $this->mergeExtractedProfile($id,$profile);
       $prior=$file['extraction_hash']===$hash
         ?(array)(json_decode((string)($file['extracted_json']??''),true)?:[]):[];
       $prior['profile']=array_merge((array)($prior['profile']??[]),$profile);
       $u=$this->db->prepare('UPDATE intake_files SET extracted_json=? WHERE id=? AND draft_id=?');
       $u->execute([json_encode($prior),$idFile,$id]);
       $this->db->commit();
      }catch(Throwable $saveError){if($this->db->inTransaction())$this->db->rollBack();}
     }
     if($file['extraction_hash']!==$hash && empty($profile)){
      // A changed file must not inherit stale successful extraction data.
      $this->db->prepare('UPDATE intake_files SET extracted_json=NULL WHERE id=? AND draft_id=?')->execute([$idFile,$id]);
     }
     $u=$this->db->prepare("UPDATE intake_files SET extraction_hash=?,extraction_status='failed',extraction_error=? WHERE id=? AND draft_id=?");
     $u->execute([$hash,substr($e->getMessage(),0,500),$idFile,$id]);
     if($gemini!==null && $gemini->consumeFallbackUsed())$fallbackUsed=true;
    }
    if($automatic)break;
   }
   if(!$automatic && $processed===0 && !$errors){$errors[]='No eligible documents processed. '.implode('; ',array_slice($skipped,0,4));}
   return ['processed'=>$processed,'errors'=>$errors,'fallback_used'=>$fallbackUsed,'busy'=>false,'pending'=>$automatic?$this->hasPendingAutomaticAnalysis($id):false];
  }finally{
   flock($lock,LOCK_UN);fclose($lock);
  }
 }
 /** Optional automated notification intent is committed with the HR decision itself. */
 private function recordAutomationIntent(int $id,int $uid,?array $intent):void {
  if($intent===null)return;
  $details=json_encode($intent,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if(strlen($details)>500)throw new RuntimeException('Notification context is too long. Shorten the proposed venue.');
  $this->audit($id,$uid,'automation_intent',$details);
 }
 public function decide(int $id,string $action,string $reason,int $uid,?array $notificationIntent=null):?int {
  if(!in_array($action,['approve','request','decline','reserve','reopen'],true))throw new RuntimeException('Invalid decision.');
  require_once __DIR__.'/ApplicantDuplicateService.php';
  $eligibility=new ApplicantDuplicateService($this->db);
  $copiedDocuments=[];
  $eligibility->lockRegistration();
  try {
   $this->db->beginTransaction();
   $d=$this->draft($id,true);
   $isWeb=($d['source']??'outlook')==='web';
   if($isWeb && ($action!=='approve' || $uid!==0))throw new RuntimeException('Web registration is handled only through applicant confirmation.');
   if(!$isWeb && $uid<=0)throw new RuntimeException('Staff approval is required.');
   if($d['status']==='Processed' && $action==='approve' && $d['official_applicant_id']){$this->db->commit();return (int)$d['official_applicant_id'];}
   if($action==='reopen') {
    if($d['status']!=='Reserved')throw new RuntimeException('Only reserved applications can be reopened.');
    $q=$this->db->prepare("UPDATE intake_drafts SET status='Needs Review',decision_reason=NULL,reviewed_by=? WHERE id=? AND status='Reserved'");
    $q->execute([$uid,$id]);
    $this->audit($id,$uid,'reservation_reopened','HR reopened reserved intake for vacancy reassessment.');
    $this->db->commit();return null;
   }
   $this->editable($d);
   if($action==='reserve') {
    if(trim($reason)==='')throw new RuntimeException('Provide a reason for reserving this application, including the unavailable position or vacancy.');
    if((int)($d['position_id']??0)<=0)throw new RuntimeException('Select and save the applicant target position before reserving.');
    if(!empty($d['official_applicant_id'])||!empty($d['official_application_id']))throw new RuntimeException('An officially registered application cannot be returned to intake reservation.');
    $q=$this->db->prepare("UPDATE intake_drafts SET status='Reserved',decision_reason=?,reviewed_by=? WHERE id=?");
    $q->execute([$reason,$uid,$id]);
    $this->audit($id,$uid,'reserved','Position unavailable; no official registration or examination scheduling. '.substr($reason,0,390));
    $this->recordAutomationIntent($id,$uid,$notificationIntent);
    $this->db->commit();return null;
   }
   if($action!=='approve') {
    if(trim($reason)==='')throw new RuntimeException('Enter the missing requirements or decline reason.');
    $status=$action==='request'?'Needs Information':'Excluded';
    $q=$this->db->prepare('UPDATE intake_drafts SET status=?,decision_reason=?,exclusion_reason=?,reviewed_by=? WHERE id=?');$q->execute([$status,$reason,$action==='decline'?$reason:null,$uid,$id]);
    $this->audit($id,$uid,$action,$reason);
    if($action==='decline')$this->recordAutomationIntent($id,$uid,$notificationIntent);
    $this->db->commit();return null;
   }
   $p=$this->clean($this->profile($d));
   $reviewed=array_intersect_key($p,array_flip(['first_name','middle_name','last_name','nickname','email','phone','secondary_phone']));
   $errors=fhsValidateContactFields($reviewed);
   if($errors)throw new RuntimeException(implode(' ', $errors));
   $p=array_replace($p,$reviewed);
   // Neither Online Registration nor Outlook Intake exposes a verified
   // personal honorific field. Do not register Gemini's inferred faculty
   // position (e.g., "Instructor II - Web Systems") as the applicant title.
   // This also protects drafts extracted before the merge safeguard above.
   $p['title']='';
   if($p['first_name']===''||$p['last_name']==='')throw new RuntimeException('Verify first and last names before approval.');
   $position=(int)$d['position_id'];$employment=(string)$d['employment_type'];
   if($position<=0||!in_array($employment,['full_time','part_time'],true))throw new RuntimeException('Select position and employment type.');
   $q=$this->db->prepare("SELECT id FROM positions WHERE id=? AND is_active=1");$q->execute([$position]);if(!$q->fetchColumn())throw new RuntimeException('Position not active.');
   if($p['email']==='')throw new RuntimeException('Verify an email address before approval to avoid duplicate profiles.');
   $result=$eligibility->assertEligible($p+['position_id'=>$position,'sender_email'=>$d['sender_email']],$id,!$isWeb,$isWeb);
   $applicantId=$eligibility->existingApplicant($p,$result,$isWeb);
   if(!$applicantId){$p['address']=trim(implode(', ',array_filter([$p['address_line'],$p['barangay'],$p['city'],$p['province']])));$p['created_by']=$isWeb?null:$uid;$applicantId=(new Applicant($this->db))->create($p);}
   $application=$eligibility->insertApplication($applicantId,$position,$employment);
   $q=$this->db->prepare("INSERT INTO hiring_processes(application_id,current_stage) VALUES(?,'hr_processing')");$q->execute([$application]);
   require_once __DIR__.'/ExamInvitationEligibilityService.php';
   if(!$isWeb)ExamInvitationEligibilityService::ensure($this->db,(int)$this->db->lastInsertId(),$uid);
   $q=$this->db->prepare("SELECT * FROM intake_files WHERE draft_id=? AND status='stored' AND archived_at IS NULL");$q->execute([$id]);
   foreach($q->fetchAll() as $f){
    if($f['official_document_id'])continue;
    $relative=(string)$f['storage_path'];$abs=realpath(__DIR__.'/../../'.$relative);$root=realpath(__DIR__.'/../../storage/intake/'.$id);
    if(!$abs||!$root||strpos($abs,$root.DIRECTORY_SEPARATOR)!==0)throw new RuntimeException('Attachment is missing: '.$f['original_filename']);
    // Official document modules only accept files under storage/documents.
    // Copy instead of move so the original intake evidence remains available for audit.
    $officialDir=__DIR__.'/../../storage/documents/applicants/'.$applicantId;
    if(!is_dir($officialDir) && !mkdir($officialDir,0750,true) && !is_dir($officialDir))throw new RuntimeException('Cannot create official document directory.');
    $extension=strtolower(pathinfo((string)$f['original_filename'],PATHINFO_EXTENSION));
    if(!preg_match('/^[a-z0-9]{1,8}$/',$extension))throw new RuntimeException('Invalid source document extension.');
    $officialName='doc_'.bin2hex(random_bytes(16)).'.'.$extension;
    $officialAbs=$officialDir.'/'.$officialName;
    $copiedDocuments[]=$officialAbs; // Clean up if any subsequent database operation fails.
    if(!copy($abs,$officialAbs))throw new RuntimeException('Cannot copy attachment to official storage.');
    @chmod($officialAbs,0640);
    if(hash_file('sha256',$abs)!==hash_file('sha256',$officialAbs))throw new RuntimeException('Official document copy failed integrity verification.');
    $officialRelative='storage/documents/applicants/'.$applicantId.'/'.$officialName;
    $ins=$this->db->prepare('INSERT INTO documents(applicant_id,document_type,original_filename,stored_filename,file_path,mime_type,file_size,extraction_status,verification_status,uploaded_by) VALUES(?,?,?,?,?,?,?,?,?,?)');
    $ins->execute([$applicantId,$f['document_type'],$f['original_filename'],$officialName,$officialRelative,$f['mime_type'],$f['bytes'],$f['extraction_status']==='completed'?'completed':'not_processed',$isWeb?'unverified':(($f['verification_status']??'unverified')==='verified'?'verified':'unverified'),$isWeb?null:$uid]);
    $docId=(int)$this->db->lastInsertId();$u=$this->db->prepare('UPDATE intake_files SET official_document_id=? WHERE id=?');$u->execute([$docId,$f['id']]);
   }
   // Intake qualifications retain their original intake file ID. Resolve the
   // corresponding permanent document ID after attachments have been copied.
   // Do not infer sources from titles or document categories.
   $q=$this->db->prepare('SELECT iq.*, f.official_document_id AS source_document_id FROM intake_qualifications iq LEFT JOIN intake_files f ON f.id=iq.file_id AND f.draft_id=iq.draft_id WHERE iq.draft_id=? AND '.($isWeb?'iq.applicant_confirmed=1':'iq.verified=1').' ORDER BY iq.id');
   $q->execute([$id]);
   $insertQualification=$this->db->prepare('INSERT INTO qualifications(applicant_id,source_document_id,category,title,institution,description,date_obtained,expiry_date,is_verified) VALUES(?,?,?,?,?,?,?,?,?)');
   $saveQualificationId=$this->db->prepare('UPDATE intake_qualifications SET official_qualification_id=? WHERE id=? AND draft_id=?');
   $linkExistingQualification=$this->db->prepare('UPDATE qualifications SET source_document_id=? WHERE id=? AND applicant_id=? AND source_document_id IS NULL');
   foreach($q->fetchAll() as $v){
    $sourceDocumentId=!empty($v['source_document_id'])?(int)$v['source_document_id']:null;
    if(!empty($v['official_qualification_id'])){
     // Idempotent repair for a previously registered qualification.
     if($sourceDocumentId!==null)$linkExistingQualification->execute([$sourceDocumentId,(int)$v['official_qualification_id'],$applicantId]);
     continue;
    }
    $v=PersonnelFormatting::qualificationFields($v);
    $insertQualification->execute([$applicantId,$sourceDocumentId,$v['category'],$v['title'],$v['institution'],$v['description'],$v['date_obtained'],$v['expiry_date'],$isWeb?0:1]);
    $saveQualificationId->execute([(int)$this->db->lastInsertId(),$v['id'],$id]);
   }
   // Generated PIS lives in the same document repository as transferred intake attachments.
   // It is created inside this registration transaction, and removed if registration rolls back.
   $q=$this->db->prepare('SELECT category,title,institution,description,date_obtained FROM intake_qualifications WHERE draft_id=? AND '.($isWeb?'applicant_confirmed=1':'verified=1').' ORDER BY id');
   $q->execute([$id]);$pisQualifications=$q->fetchAll(PDO::FETCH_ASSOC);
   $pisDir=__DIR__.'/../../storage/documents/applicants/'.$applicantId;
   if(!is_dir($pisDir) && !mkdir($pisDir,0750,true) && !is_dir($pisDir))throw new RuntimeException('Cannot create applicant PIS directory.');
   $pisFilename='pis_'.bin2hex(random_bytes(16)).'.xlsx';$pisAbsolute=$pisDir.'/'.$pisFilename;
   $copiedDocuments[]=$pisAbsolute;
   (new PisExcelService())->generate($pisAbsolute,$p,$pisQualifications);
   @chmod($pisAbsolute,0640);
   $pisOriginal='Academic_Personnel_Information_Form_'.$applicantId.'.xlsx';
   $insertPis=$this->db->prepare('INSERT INTO documents(applicant_id,document_type,original_filename,stored_filename,file_path,mime_type,file_size,extraction_status,verification_status,uploaded_by) VALUES(?,?,?,?,?,?,?,?,?,?)');
   $insertPis->execute([$applicantId,'pis',$pisOriginal,$pisFilename,'storage/documents/applicants/'.$applicantId.'/'.$pisFilename,PisExcelService::MIME,filesize($pisAbsolute),'not_processed',$isWeb?'unverified':'verified',$isWeb?null:$uid]);
   $q=$this->db->prepare("UPDATE intake_drafts SET status='Processed',official_applicant_id=?,official_application_id=?,decision_reason=?,reviewed_by=?,applicant_confirmed_at=IF(?=1,NOW(),applicant_confirmed_at),profile_json=?,sender_name=? WHERE id=?");$q->execute([$applicantId,$application,$reason?:null,$isWeb?null:$uid,$isWeb?1:0,json_encode($p,JSON_THROW_ON_ERROR),self::applicantName($p),$id]);
   $this->audit($id,$uid,$isWeb?'web_registered':'approved','Registered applicant #'.$applicantId.' and application #'.$application.'; communications handled separately.');
   $this->recordAutomationIntent($id,$uid,$notificationIntent);
   $this->db->commit();return $applicantId;
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();foreach($copiedDocuments as $copiedPath){if(is_file($copiedPath))@unlink($copiedPath);}throw $e;}finally{$eligibility->unlockRegistration();}
 }
}
