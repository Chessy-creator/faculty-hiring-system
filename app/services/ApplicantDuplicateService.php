<?php
/** Shared identity matching and applicant eligibility across all registration channels. */
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/AcademicTermService.php';

final class ApplicantDuplicateService {
 private PDO $db;
 public function __construct(?PDO $db=null) {$this->db=$db??Database::getConnection();}

 private static function normalized(string $text):string {
  return preg_replace('/\s+/u',' ',mb_strtolower(trim($text),'UTF-8')) ?? '';
 }
 private static function email(mixed $value):string {
  $email=strtolower(trim(is_scalar($value)?(string)$value:''));
  return filter_var($email,FILTER_VALIDATE_EMAIL)?$email:'';
 }
 private static function phone(mixed $value):string {
  $digits=preg_replace('/\D+/','',is_scalar($value)?(string)$value:'');
  if(strlen($digits)===12 && str_starts_with($digits,'63'))$digits='0'.substr($digits,2);
  if(strlen($digits)===10 && str_starts_with($digits,'9'))$digits='0'.$digits;
  return strlen($digits)>=10 && strlen($digits)<=15 ? $digits : '';
 }
 private static function date(mixed $value):string {
  $date=is_scalar($value)?(string)$value:'';
  return preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)?$date:'';
 }
 private static function profile(mixed $json):array {
  if(!is_string($json)||$json==='')return [];
  $value=json_decode($json,true);
  return is_array($value)?$value:[];
 }
 private static function identity(array $row):array {
  $profile=self::profile($row['profile_json']??null);
  $extracted=self::profile($row['extracted_profile_json']??null);
  $emails=[];
  foreach([$row['sender_email']??null,$row['email']??null,$profile['email']??null,$extracted['email']??null] as $raw){
   $email=self::email($raw);if($email!=='')$emails[$email]=true;
  }
  $first='';$last='';
  foreach([$profile,$extracted,$row] as $source){
   if($first==='')$first=self::normalized((string)($source['first_name']??''));
   if($last==='')$last=self::normalized((string)($source['last_name']??''));
  }
  $phones=[];
  foreach([$profile['phone']??null,$extracted['phone']??null,$row['phone']??null] as $raw){
   $phone=self::phone($raw);if($phone!=='')$phones[$phone]=true;
  }
  $dates=[];
  foreach([$profile['date_of_birth']??null,$extracted['date_of_birth']??null,$row['date_of_birth']??null] as $raw){
   $date=self::date($raw);if($date!=='')$dates[$date]=true;
  }
  return ['emails'=>$emails,'first'=>$first,'last'=>$last,'phones'=>$phones,'dates'=>$dates,
   'position'=>(int)($row['position_id']??0),'official_id'=>(int)($row['official_applicant_id']??0),
   'source'=>(string)($row['source']??'new')];
 }
 private static function reason(array $a,array $b):?string {
  if(array_intersect_key($a['emails'],$b['emails']))return 'Matching email address';
  if($a['first']===''||$a['last']===''||$b['first']===''||$b['last']===''||
     $a['first']!==$b['first']||$a['last']!==$b['last'])return null;
  if(array_intersect_key($a['phones'],$b['phones']))return 'Matching name and phone number';
  if(array_intersect_key($a['dates'],$b['dates']))return 'Matching name and birth date';
  return null; // A name alone must never trigger a duplicate warning.
 }
 private static function samePosition(array $a,array $b):bool {
  return !$a['position']||!$b['position']||$a['position']===$b['position'];
 }
 private static function placeholders(int $count):string {return implode(',',array_fill(0,$count,'?'));}

 /** Return matches keyed by the supplied draft IDs. Re-evaluated on every HR page
  * load/queue refresh so warnings cannot become stale after new submissions. */
 public function forDraftIds(array $draftIds):array {
  $ids=array_values(array_unique(array_filter(array_map('intval',$draftIds),static fn($id)=>$id>0)));
  if(!$ids)return [];
  $results=[];
  foreach(array_chunk($ids,200) as $batch){
   $q=$this->db->prepare('SELECT id,source,status,sender_email,sender_name,profile_json,extracted_profile_json,position_id,official_applicant_id,official_application_id FROM intake_drafts WHERE id IN ('.self::placeholders(count($batch)).')');
   $q->execute($batch);
   $seeds=$q->fetchAll(PDO::FETCH_ASSOC);
   $results+=$this->find($seeds);
  }
  return $results;
 }
 /** Accept a not-yet-stored public applicant, return only a boolean to callers.
  * Do not disclose match details or even the source to an unverified visitor. */
 public function mightExist(array $details):bool {
  $identity=['id'=>0,'source'=>'new','sender_email'=>$details['email']??'',
   'profile_json'=>json_encode($details,JSON_THROW_ON_ERROR),
   'position_id'=>(int)($details['position_id']??0)];
  return !empty($this->find([$identity])[0]);
 }


 /** Serialize official registration, including first-time identities with no row to lock.
  * Acquire BEFORE starting a transaction and release AFTER commit/rollback. */
 public function lockRegistration():void {
  $q=$this->db->query("SELECT GET_LOCK(CONCAT('fhs4:', LEFT(SHA2(DATABASE(),256),48)), 15)");
  if((int)$q->fetchColumn()!==1)throw new RuntimeException('Registration is busy. Please retry shortly.');
 }
 public function unlockRegistration():void {
  try{$this->db->query("SELECT RELEASE_LOCK(CONCAT('fhs4:', LEFT(SHA2(DATABASE(),256),48)))");}catch(Throwable $e){error_log('Registration lock release: '.$e->getMessage());}
 }
 public const PUBLIC_BLOCK='This application cannot proceed at this time. An existing application or a reapplication restriction may apply. Please contact HR for assistance.';

 /** Calendar months, clamped to the last valid day of the target month. */
 public static function twoMonthExpiry(DateTimeImmutable $date):DateTimeImmutable {
  $month=$date->modify('first day of this month')->modify('+2 months');
  return $month->setDate((int)$month->format('Y'),(int)$month->format('m'),min((int)$date->format('d'),(int)$month->format('t')));
 }
 private function rejectionBlock(?string $rejectedAt):?string {
  if(!$rejectedAt)return 'The previous rejection date is missing. HR must review the rejection history before reapplication.';
  $now=new DateTimeImmutable((string)$this->db->query('SELECT NOW()')->fetchColumn());
  $rejected=new DateTimeImmutable($rejectedAt);
  $expiry=self::twoMonthExpiry($rejected);
  // Eligibility follows the institution's calendar, not the rejected position's department.
  $terms=AcademicTermService::terms($this->db);
  $day=$rejected->format('Y-m-d');$unknown=false;$laterTermStarted=false;$covered=false;$conflict=false;
  $activeGroups=0;
  foreach($terms as $term){
   $active=(int)$term['active_count']>0;
   if($active)$activeGroups++;
   if(!$term['start_date']||!$term['end_date']||(int)$term['dated_count']===0){if($active)$unknown=true;continue;}
   $contains=$term['start_date']<=$day && $day<=$term['end_date'];
   if(AcademicTermService::hasDateConflict($term)){
    if($contains || $active)$conflict=true;
    // Conflicting ranges are not authoritative, but retain their latest possible end.
    if($contains){$end=(new DateTimeImmutable($term['end_date']))->modify('+1 day');if($end>$expiry)$expiry=$end;}
    continue;
   }
   if($active&&$term['start_date']>$day&&$term['start_date']<=$now->format('Y-m-d'))$laterTermStarted=true;
   if($contains){
    $covered=true;
    $end=(new DateTimeImmutable($term['end_date']))->modify('+1 day');
    if($end>$expiry)$expiry=$end;
   }
  }
  if($now<$expiry)return 'A previous application was rejected. Reapplication is restricted until at least '.$expiry->format('M j, Y H:i').'.';
  if($conflict||(!$covered&&($unknown||!$laterTermStarted||$activeGroups!==1)))return 'The institutional semester dates for the previous rejection require confirmation by the Academic Head before reapplication.';
  return null;
 }

 /** Uncapped, position-independent eligibility; ignore the current draft and
  * processed drafts (official application is authoritative). For multiple
  * Outlook emails the oldest pending draft can be registered, not the later ones. */
 public function eligibility(array $details,int $draftId=0,bool $staffIntake=false):array {
  $seed=['id'=>$draftId,'source'=>'new','sender_email'=>$details['sender_email']??$details['email']??'',
   'profile_json'=>json_encode($details,JSON_THROW_ON_ERROR),'position_id'=>(int)($details['position_id']??0)];
  $matches=$this->find([$seed],true)[$draftId]??[];
  $officials=$matches['officials']??[];$drafts=$matches['drafts']??[];
  $ids=[];foreach($officials as $row)$ids[(int)$row['id']]=true;
  $block=null;
  if(count($ids)>1)$block='Multiple applicant profiles match these details. HR must resolve the identity before registration.';
  foreach($officials as $row){
   $status=$row['application_status']??'';
   if(in_array($status,['active','pull','hired'],true)||($status==='dormant'&&empty($row['successor_id']))) {
    $block='An ongoing, reserved, dormant or hired application already exists. Review the existing record instead of registering another application.';break;
   }
   if($status==='rejected')$block=$block??$this->rejectionBlock($row['screening_rejected_at']??$row['workflow_rejected_at']??null);
  }
  foreach($drafts as $row){
   if(!empty($row['official_application_id'])||$row['status']==='Processed')continue;
   if(in_array($row['status'],['Received','Processing','Needs Review','Needs Information','Reserved'],true)){
    if($staffIntake&&$row['source']==='outlook'&&(int)$row['id']>$draftId)continue;
    $block=$block??'An existing application is still awaiting screening or is reserved. Continue the original application.';
   }elseif($row['status']==='Excluded'&&(!empty($row['rejected_at'])||trim((string)($row['decision_reason']??''))!=='')){
    $block=$block??$this->rejectionBlock($row['rejected_at']??null);
   }
  }
  $id=count($ids)===1?(int)array_key_first($ids):0;
  if($id&&!$block){
   $row=$officials[0];
   if(self::email($row['email'])!==self::email($details['email']??'')||self::normalized($row['first_name'])!==self::normalized((string)($details['first_name']??''))||self::normalized($row['last_name'])!==self::normalized((string)($details['last_name']??'')))
    $block='Existing applicant identity differs. HR must verify the existing profile before reapplication.';
  }
  return ['blocked'=>$block!==null,'message'=>$block,'applicant_id'=>$id];
 }
 public function assertEligible(array $details,int $draftId=0,bool $staffIntake=false,bool $public=false):array {
  $result=$this->eligibility($details,$draftId,$staffIntake);
  if($result['blocked'])throw new RuntimeException($public?self::PUBLIC_BLOCK:$result['message']);
  return $result;
 }
 /** Preserve the profile; never silently merge changed or conflicting identities. */
 public function existingApplicant(array $details,array $result,bool $public=false):int {
  $id=(int)$result['applicant_id'];if(!$id)return 0;
  $q=$this->db->prepare('SELECT first_name,last_name,email FROM applicants WHERE id=? FOR UPDATE');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
  if(!$row||self::email($row['email'])!==self::email($details['email']??'')||self::normalized($row['first_name'])!==self::normalized((string)($details['first_name']??''))||self::normalized($row['last_name'])!==self::normalized((string)($details['last_name']??'')))
   throw new RuntimeException($public?self::PUBLIC_BLOCK:'Existing applicant identity differs. HR must verify and correct the existing profile before reapplication.');
  return $id;
 }
 /** Reuse Phase 3 attempt numbering and predecessor link for the same position. */
 public function insertApplication(int $applicantId,int $positionId,string $employment):int {
  $q=$this->db->prepare('SELECT id,attempt_number FROM applications WHERE applicant_id=? AND position_id=? ORDER BY attempt_number DESC,id DESC LIMIT 1 FOR UPDATE');
  $q->execute([$applicantId,$positionId]);$previous=$q->fetch(PDO::FETCH_ASSOC);
  $q=$this->db->prepare("INSERT INTO applications(applicant_id,position_id,employment_type,status,attempt_number,previous_application_id) VALUES(?,?,?,'active',?,?)");
  $q->execute([$applicantId,$positionId,$employment,$previous?(int)$previous['attempt_number']+1:1,$previous?(int)$previous['id']:null]);
  return (int)$this->db->lastInsertId();
 }

 private function find(array $seeds, bool $eligibility=false):array {
  $out=[];$identities=[];$emails=[];$lastNames=[];
  foreach($seeds as $row){
   $id=(int)$row['id'];$out[$id]=[];
   $identity=self::identity($row);$identities[$id]=$identity;
   foreach($identity['emails'] as $email=>$_)$emails[$email]=true;
   if($identity['first']!=='' && $identity['last']!=='')$lastNames[$identity['last']]=true;
  }
  if(!$emails && !$lastNames)return $out;
  $filters=[];$args=[];
  // Use safe JSON_VALUE extraction only on valid JSON. Both supported MySQL and
  // MariaDB builds have JSON_VALID / JSON_EXTRACT / JSON_UNQUOTE.
  if($emails){
   $values=array_keys($emails);$marks=self::placeholders(count($values));
   $filters[]='LOWER(TRIM(d.sender_email)) IN ('.$marks.')';array_push($args,...$values);
   foreach(['profile_json','extracted_profile_json'] as $column){
    $filters[]="LOWER(TRIM(CASE WHEN JSON_VALID(d.$column) THEN JSON_UNQUOTE(JSON_EXTRACT(d.$column,'$.email')) ELSE NULL END)) IN ($marks)";
    array_push($args,...$values);
   }
  }
  if($lastNames){
   $values=array_keys($lastNames);$marks=self::placeholders(count($values));
   foreach(['profile_json','extracted_profile_json'] as $column){
    $filters[]="LOWER(TRIM(CASE WHEN JSON_VALID(d.$column) THEN JSON_UNQUOTE(JSON_EXTRACT(d.$column,'$.last_name')) ELSE NULL END)) IN ($marks)";
    array_push($args,...$values);
   }
  }
  $sql="SELECT d.id,d.source,d.sender_email,d.sender_name,d.status,d.profile_json,d.extracted_profile_json,d.position_id,d.official_applicant_id,d.official_application_id,d.decision_reason,w.reference_code, (SELECT MAX(ia.created_at) FROM intake_audit ia WHERE ia.draft_id=d.id AND ia.action='decline') AS rejected_at FROM intake_drafts d LEFT JOIN web_application_submissions w ON w.draft_id=d.id WHERE (d.source='outlook' OR (d.source='web' AND w.status='submitted')) AND (".implode(' OR ',$filters).')';
  $q=$this->db->prepare($sql);$q->execute($args);
  $drafts=$q->fetchAll(PDO::FETCH_ASSOC);
  $officialFilters=[];$officialArgs=[];
  if($emails){$values=array_keys($emails);$officialFilters[]='LOWER(TRIM(a.email)) IN ('.self::placeholders(count($values)).')';array_push($officialArgs,...$values);}
  if($lastNames){$values=array_keys($lastNames);$officialFilters[]='LOWER(TRIM(a.last_name)) IN ('.self::placeholders(count($values)).')';array_push($officialArgs,...$values);}
  if($eligibility){
   $linkedIds=[];
   foreach($drafts as $candidate){
    $linked=(int)($candidate['official_applicant_id']??0);if(!$linked)continue;
    foreach($identities as $seed){if(self::reason($seed,self::identity($candidate))!==null){$linkedIds[$linked]=true;break;}}
   }
   if($linkedIds){$values=array_keys($linkedIds);$officialFilters[]='a.id IN ('.self::placeholders(count($values)).')';array_push($officialArgs,...$values);}
  }
  $sql="SELECT a.id,a.first_name,a.last_name,a.email,a.phone,a.date_of_birth,ap.id AS application_id,ap.position_id,ap.status AS application_status,ap.attempt_number,
   (SELECT MAX(COALESCE(hp.completed_at,(SELECT MAX(wa.created_at) FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.to_stage='denied'))) FROM hiring_processes hp WHERE hp.application_id=ap.id AND hp.current_stage='denied') AS workflow_rejected_at,
   (SELECT MAX(w.reviewed_at) FROM web_application_submissions w JOIN intake_drafts d ON d.id=w.draft_id WHERE d.official_application_id=ap.id AND w.review_status='declined') AS screening_rejected_at,
   (SELECT successor.id FROM applications successor WHERE successor.previous_application_id=ap.id LIMIT 1) AS successor_id
   FROM applicants a LEFT JOIN applications ap ON ap.applicant_id=a.id WHERE ".implode(' OR ',$officialFilters);
  $q=$this->db->prepare($sql);$q->execute($officialArgs);
  $officials=$q->fetchAll(PDO::FETCH_ASSOC);

  if($eligibility){
   foreach($identities as $id=>$seed){
    $out[$id]=['drafts'=>[],'officials'=>[]];
    foreach($drafts as $candidate){
     if((int)$candidate['id']===$id)continue;
     if(self::reason($seed,self::identity($candidate))!==null)$out[$id]['drafts'][]=$candidate;
    }
    $linked=[];
    foreach($out[$id]['drafts'] as $candidate){if(!empty($candidate['official_applicant_id']))$linked[(int)$candidate['official_applicant_id']]=true;}
    foreach($officials as $candidate){
     if(isset($linked[(int)$candidate['id']])||self::reason($seed,self::identity($candidate))!==null)$out[$id]['officials'][]=$candidate;
    }
   }
   return $out;
  }
  $draftIdentities=[];
  foreach($drafts as $candidate)$draftIdentities[(int)$candidate['id']]=self::identity($candidate);
  $officialIdentities=[];
  foreach($officials as $candidate)$officialIdentities[(int)$candidate['id']]=self::identity($candidate);
  foreach($identities as $id=>$seed){
   $matchedOfficialIds=[];
   foreach($drafts as $candidate){
    if((int)$candidate['id']===$id)continue;
    $other=$draftIdentities[(int)$candidate['id']];
    if(!self::samePosition($seed,$other))continue;
    $reason=self::reason($seed,$other);if($reason===null)continue;
    $applicantId=(int)$candidate['official_applicant_id'];
    if($applicantId>0)$matchedOfficialIds[$applicantId]=true;
    $out[$id][]=['source'=>$candidate['source'],'draft_id'=>(int)$candidate['id'],
     'applicant_id'=>$applicantId,'status'=>(string)$candidate['status'],
     'reference'=>(string)($candidate['reference_code']??''),'reason'=>$reason];
   }
   foreach($officials as $candidate){
    $applicantId=(int)$candidate['id'];
    if($applicantId===$seed['official_id'] || isset($matchedOfficialIds[$applicantId]))continue;
    $other=$officialIdentities[$applicantId];
    if(!self::samePosition($seed,$other))continue;
    $reason=self::reason($seed,$other);if($reason===null)continue;
    // An applicant with multiple applications can occur legitimately; show
    // only one official match for the same applicant on this draft.
    $matchedOfficialIds[$applicantId]=true;
    $out[$id][]=['source'=>'official','draft_id'=>0,'applicant_id'=>$applicantId,
     'status'=>(string)($candidate['application_status']??'registered'),'reference'=>'','reason'=>$reason];
   }
   // Show records from the other channel first, then existing applicant records.
   $priority=static function(array $match)use($seed):int {
    if($match['source']==='official')return 100;
    $otherChannel=$seed['source']!=='new' && $match['source']!==$seed['source'];
    return ($otherChannel?0:20)+($match['reason']==='Matching email address'?0:1);
   };
   usort($out[$id],static fn($a,$b)=>$priority($a)<=>$priority($b));
   $out[$id]=array_slice($out[$id],0,5);
  }
  return $out;
 }
}
