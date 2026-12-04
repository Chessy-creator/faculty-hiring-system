<?php
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/../helpers/validation.php';
require_once __DIR__.'/TechnicalHealthService.php';
final class ApplicantIntakeService {
 private PDO $db;
 private const TYPES=['pdf','doc','docx','jpg','jpeg','png','txt','rtf','xls','xlsx'];
 // Processed invitation replies belong in Communications, not the application queue.
 // Unmatched email replies remain available for explicit HR classification.
 private const NOT_TRACKED_INVITATION_REPLY = 'NOT EXISTS (SELECT 1 FROM recruitment_invitation_replies rr WHERE rr.message_id=m.id) AND NOT EXISTS (SELECT 1 FROM recruitment_invitation_confirmations ic WHERE ic.last_reply_message_id=m.id) AND NOT EXISTS (SELECT 1 FROM document_request_receipts dr WHERE dr.outlook_message_id=m.id) AND NOT EXISTS (SELECT 1 FROM document_requests dr WHERE LOWER(dr.recipient_email)=LOWER(m.sender) AND dr.status IN (\'awaiting_reply\',\'received\',\'completed\') AND (m.subject LIKE CONCAT(\'%\',dr.reference,\'%\') OR m.body_text LIKE CONCAT(\'%\',dr.reference,\'%\')))';
 public function __construct() { $this->db=Database::getConnection(); }
 private function audit(int $id,string $action,string $detail='',?int $uid=null):void {
  $q=$this->db->prepare('INSERT INTO intake_audit(draft_id,user_id,action,detail) VALUES(?,?,?,?)');
  $q->execute([$id,$uid,$action,substr($detail,0,500)]);
 }
 private function notifyNewDraft(int $draftId, string $senderEmail, string $subject):void {
  try {
   require_once __DIR__.'/NotificationService.php';
   (new NotificationService($this->db))->notifyIntakeSubmission($draftId,$senderEmail,$subject);
  } catch(Throwable $e) {
   // Notification problems must not break Outlook sync or HR classification.
   error_log('Applicant intake notification failed: '.$e->getMessage());
  }
 }
 public function scan(?array $messageIds=null):array {
  // Existing synchronized messages only; never call Microsoft Graph independently.
  // Scheduled runs provide just-imported IDs, avoiding the old 300-message scan limit.
  if($messageIds===null) {
   $messages=$this->db->query('SELECT m.* FROM outlook_messages m LEFT JOIN intake_drafts d ON d.message_id=m.id WHERE d.id IS NULL AND '.self::NOT_TRACKED_INVITATION_REPLY.' ORDER BY m.id ASC LIMIT 300')->fetchAll();
  } else {
   $messages=[];
   $ids=array_values(array_unique(array_filter(array_map('intval',$messageIds),static fn($id)=>$id>0)));
   foreach(array_chunk($ids,200) as $batch) {
    $marks=implode(',',array_fill(0,count($batch),'?'));
    $q=$this->db->prepare('SELECT m.* FROM outlook_messages m LEFT JOIN intake_drafts d ON d.message_id=m.id WHERE d.id IS NULL AND '.self::NOT_TRACKED_INVITATION_REPLY.' AND m.id IN ('.$marks.') ORDER BY m.id ASC');
    $q->execute($batch);
    foreach($q->fetchAll() as $row)$messages[]=$row;
   }
  }
  $created=0;$uncertain=0;$imported=0;$failed=0;
  foreach($messages as $m) {
   $att=$this->db->prepare('SELECT filename FROM outlook_attachments WHERE message_id=?');$att->execute([$m['id']]);
   $names=array_column($att->fetchAll(),'filename');
   // Replies and forwards may contain an entire previous application/invitation in quoted text.
   $subject=trim((string)$m['subject']);
   if(preg_match('/^(re|fw|fwd)\s*:/i',$subject)){$uncertain++;continue;}
   $body=preg_split('/(?:\r?\n)\s*(?:On .{5,} wrote:|From:|-----Original Message-----)/i',(string)$m['body_text'],2)[0];
   $context=strtolower($subject.' '.substr($body,0,2500));
   $related=(bool)preg_match('/\b(apply|application|applicant|resume|résumé|curriculum vitae|cover letter|faculty position|teaching position|job opening|vacancy|hiring)\b/iu',$context);
   $docs=false;
   foreach($names as $n) if(preg_match('/\b(cv|resume|curriculum|tor|transcript|license|certificate|portfolio)\b/i',$n)) $docs=true;
   $likely=$related || $docs;
   // Unrelated messages remain visible for manual classification, without draft creation.
   if(!$likely) { $uncertain++;continue; }
   $q=$this->db->prepare("INSERT IGNORE INTO intake_drafts(message_id,sender_email,subject,body_text,received_at,classification) VALUES(?,?,?,?,?,'likely')");
   $q->execute([$m['id'],(string)$m['sender'],(string)$m['subject'],$m['body_text'],$m['received_at']]);
   if($q->rowCount()) { $created++;$id=(int)$this->db->lastInsertId();$this->audit($id,'detected','Detected from synchronized Outlook message');
    $this->notifyNewDraft($id,(string)$m['sender'],(string)$m['subject']);
    try {
    // Mailbox sync only detects applications and imports attachments. Gemini runs
    // when HR opens this particular draft, never during a mailbox scan.
    $this->import($id);$imported++;
   } catch(Throwable $e) {$failed++;$q=$this->db->prepare("UPDATE intake_drafts SET status='Needs Information',last_error=? WHERE id=?");$q->execute([substr($e->getMessage(),0,3000),$id]);error_log('Intake attachment import failed: '.$e->getMessage());TechnicalHealthService::recordEvent('intake','INTAKE_ACTION_FAILED',$e);} }
  }
  return ['created'=>$created,'unclassified'=>$uncertain,'batch'=>count($messages),'imported'=>$imported,'failed'=>$failed];
 }
 public function inbox(string $search='',string $status=''):array {
  $sql='SELECT d.*, (SELECT COUNT(*) FROM intake_files f WHERE f.draft_id=d.id AND f.archived_at IS NULL) file_count FROM intake_drafts d WHERE d.source=\'outlook\'';$args=[];
  if($status!=='' && in_array($status,self::statuses(),true)) {$sql.=' AND d.status=?';$args[]=$status;}
  if($search!=='') {$sql.=' AND (d.sender_email LIKE ? OR d.subject LIKE ? OR d.sender_name LIKE ?)';$term='%'.substr($search,0,150).'%';array_push($args,$term,$term,$term);}
  $sql.=' ORDER BY d.received_at DESC LIMIT 200';$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll();
 }
 /** Latest draft key for lightweight HR queue refresh notifications, independent of search filters. */
 public function latestDraftId():int {
  return (int)$this->db->query("SELECT COALESCE(MAX(id),0) FROM intake_drafts WHERE source='outlook'")->fetchColumn();
 }
 public static function statuses():array {return ['Received','Processing','Needs Review','Needs Information','Reserved','Processed','Excluded'];}
 /** Counts are independent of the current 200-draft search page. */
 public function queueStats():array {
  $counts=['needs_review'=>0,'processed'=>0];
  $q=$this->db->query("SELECT status,COUNT(*) total FROM intake_drafts WHERE source='outlook' GROUP BY status");
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
   if(in_array($row['status'],['Received','Needs Review','Needs Information'],true))$counts['needs_review']+=(int)$row['total'];
   if($row['status']==='Processed')$counts['processed']=(int)$row['total'];
  }
  return $counts;
 }
 public function unknown():array {
  return $this->db->query('SELECT m.id,m.sender,m.subject,m.received_at,m.has_attachments FROM outlook_messages m LEFT JOIN intake_drafts d ON d.message_id=m.id WHERE d.id IS NULL AND '.self::NOT_TRACKED_INVITATION_REPLY.' ORDER BY m.received_at DESC LIMIT 100')->fetchAll();
 }
 public function classify(int $messageId,int $uid,bool $notify=true):int {
  $q=$this->db->prepare('SELECT * FROM outlook_messages WHERE id=?');$q->execute([$messageId]);$m=$q->fetch();if(!$m)throw new RuntimeException('Message not found.');
  $q=$this->db->prepare("INSERT IGNORE INTO intake_drafts(message_id,sender_email,subject,body_text,received_at,classification) VALUES(?,?,?,?,?,'manual')");
  $q->execute([$messageId,$m['sender'],$m['subject'],$m['body_text'],$m['received_at']]);
  $created=$q->rowCount()>0;
  $q=$this->db->prepare('SELECT id FROM intake_drafts WHERE message_id=?');$q->execute([$messageId]);$id=(int)$q->fetchColumn();$this->audit($id,'classified','HR marked message as application',$uid);
  if($created && $notify)$this->notifyNewDraft($id,(string)$m['sender'],(string)$m['subject']);
  return $id;
 }
 public function get(int $id):?array {$q=$this->db->prepare('SELECT * FROM intake_drafts WHERE id=?');$q->execute([$id]);return $q->fetch()?:null;}
 public function files(int $id):array {$q=$this->db->prepare('SELECT * FROM intake_files WHERE draft_id=? AND archived_at IS NULL ORDER BY id');$q->execute([$id]);return $q->fetchAll();}
 public function archivedFiles(int $id):array {$q=$this->db->prepare('SELECT * FROM intake_files WHERE draft_id=? AND archived_at IS NOT NULL ORDER BY archived_at DESC');$q->execute([$id]);return $q->fetchAll();}
 public function history(int $id):array {$q=$this->db->prepare('SELECT * FROM intake_audit WHERE draft_id=? ORDER BY id DESC LIMIT 50');$q->execute([$id]);return $q->fetchAll();}
 public function duplicate(int $id):void {
  $d=$this->get($id);if(!$d)return;
  $email=trim($d['sender_email']);$match=null;
  if(filter_var($email,FILTER_VALIDATE_EMAIL)) {$q=$this->db->prepare('SELECT id FROM applicants WHERE LOWER(email)=LOWER(?) ORDER BY id LIMIT 1');$q->execute([$email]);$match=$q->fetchColumn()?:null;}
  $q=$this->db->prepare('UPDATE intake_drafts SET duplicate_applicant_id=?,duplicate_note=? WHERE id=?');$q->execute([$match,$match?'An existing applicant uses this email; HR verification required.':null,$id]);
 }
 public function import(int $id,?int $uid=null):array {
  $d=$this->get($id);if(!$d)throw new RuntimeException('Intake not found.');
  if(in_array($d['status'],['Excluded','Processed','Reserved'],true))throw new RuntimeException('Screening has been finalized. Attachments cannot be re-imported from Applicant Intake.');
  $q=$this->db->prepare("UPDATE intake_drafts SET status='Processing',attempts=attempts+1,last_error=NULL WHERE id=?");$q->execute([$id]);
  $this->duplicate($id);
  $q=$this->db->prepare('SELECT * FROM outlook_attachments WHERE message_id=?');$q->execute([$d['message_id']]);$attachments=$q->fetchAll();
  $total=0;$fail=0;$errors=[];
  $dir=__DIR__.'/../../storage/intake/'.$id;
  foreach($attachments as $a) {
   $aid=(int)$a['id'];$name=(string)$a['filename'];$size=(int)$a['bytes'];$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
   $status='not_cached';$err=null;$path=null;$hash=null;
   if(!in_array($ext,self::TYPES,true)) {$status='unsupported';$err='Unsupported file extension';}
   elseif(!$a['stored'] || $a['content']===null) {$err='Attachment unavailable in Phase 1 cache (2 MB limit or unsupported Graph attachment)';}
   elseif(strlen($a['content'])>2097152) {$err='Attachment exceeds current Phase 1 cache limit';}
   else {
    try {
     if(!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir))throw new RuntimeException('Cannot create intake folder');
     $safe=$aid.'-'.bin2hex(random_bytes(8)).'.'.$ext;
     $target=$dir.'/'.$safe;
     if(file_put_contents($target,$a['content'],LOCK_EX)!==strlen($a['content']))throw new RuntimeException('Incomplete attachment write');
     @chmod($target,0600);
     $path='storage/intake/'.$id.'/'.$safe;$hash=hash('sha256',$a['content']);$status='stored';
    } catch(Throwable $e) {$status='failed';$err='Storage failed: '.$e->getMessage();}
   }
   // Upsert preserves a previously stored file if later retries cannot retrieve the source.
   $q=$this->db->prepare('SELECT storage_path,status FROM intake_files WHERE draft_id=? AND outlook_attachment_id=?');$q->execute([$id,$aid]);$prior=$q->fetch();
   if($prior && $prior['status']==='stored' && is_file(__DIR__.'/../../'.$prior['storage_path'])) { if($path)@unlink(__DIR__.'/../../'.$path);$total++;continue; }
   $q=$this->db->prepare('INSERT INTO intake_files(draft_id,outlook_attachment_id,original_filename,mime_type,bytes,storage_path,sha256,status,error_message) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE original_filename=VALUES(original_filename),mime_type=VALUES(mime_type),bytes=VALUES(bytes),storage_path=VALUES(storage_path),sha256=VALUES(sha256),status=VALUES(status),error_message=VALUES(error_message)');
   $q->execute([$id,$aid,$name,$a['mime_type'],$size,$path,$hash,$status,$err]);
   if($status==='stored')$total++;else {$fail++;$errors[]=$name.': '.$err;}
  }
  $next=$fail?'Needs Information':'Needs Review';
  $q=$this->db->prepare('UPDATE intake_drafts SET status=?,last_error=? WHERE id=?');$q->execute([$next,$errors?substr(implode('; ',$errors),0,3000):null,$id]);
  $this->audit($id,'imported',"Stored {$total} attachments; {$fail} unavailable or unsupported",$uid);
  return ['stored'=>$total,'issues'=>$fail,'status'=>$next];
 }
 // Overview edits only contact/source information; status and exclusion are workflow outcomes.
 public function update(int $id,array $post,int $uid):void {
  $d=$this->get($id);if(!$d)throw new RuntimeException('Draft not found.');
  if(in_array($d['status'],['Processed','Excluded','Reserved'],true))throw new RuntimeException('Finalized or reserved drafts cannot be edited. Reopen a reservation using the screening decision control.');
  if(array_key_exists('status',$post) || array_key_exists('exclusion_reason',$post))throw new RuntimeException('Status and exclusion are managed by the intake workflow.');
  $email=trim((string)($post['sender_email']??$d['sender_email']));if($email!==''&&!validateEmail($email))throw new RuntimeException('Invalid email address.');
  $subject=substr(trim((string)($post['subject']??$d['subject'])),0,500);
  $q=$this->db->prepare("UPDATE intake_drafts SET sender_email=?,subject=?,reviewed_by=? WHERE id=? AND status NOT IN ('Processed','Excluded','Reserved')");
  $q->execute([substr($email,0,320),$subject,$uid,$id]);
  $this->duplicate($id);$this->audit($id,'updated','HR updated draft contact details; status: '.$d['status'],$uid);
 }
 // Non-applications are excluded through their dedicated HR action, not the Overview form.
 public function excludeIrrelevantMessage(int $id,int $uid):void {
  $d=$this->get($id);if(!$d)throw new RuntimeException('Draft not found.');
  if(in_array($d['status'],['Processed','Excluded','Reserved'],true))throw new RuntimeException('Finalized or reserved drafts cannot be edited.');
  $q=$this->db->prepare("UPDATE intake_drafts SET status='Excluded',exclusion_reason='HR classified as irrelevant correspondence',reviewed_by=? WHERE id=? AND status NOT IN ('Processed','Excluded','Reserved')");
  $q->execute([$uid,$id]);
  if($q->rowCount()!==1)throw new RuntimeException('Intake status changed. Refresh and try again.');
  $this->audit($id,'updated','HR excluded irrelevant correspondence; status: Excluded',$uid);
 }
}
