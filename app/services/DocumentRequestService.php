<?php
/** HR document requests, matched Outlook attachments and verified replacement history.
 * Requires migration 20261121_document_requests.sql before deployment.
 */
require_once __DIR__.'/../config/database.php';
require_once __DIR__.'/CommunicationCenter.php';
final class DocumentRequestService {
    private PDO $db;
    private const MAX_ATTACHMENT = 2097152; // Existing Outlook attachment cache limit.
    private const MIME = [
        'pdf'=>['application/pdf'],
        'jpg'=>['image/jpeg'], 'jpeg'=>['image/jpeg'], 'png'=>['image/png'],
        'doc'=>['application/msword'],
        'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    ];
    public function __construct(?PDO $db=null) { $this->db=$db??Database::getConnection(); }
    public static function references(string $subject,string $body):array {
        preg_match_all('/\[?(FHDOC-[a-f0-9]{24})\]?/i', $subject."\n".$body, $m);
        return array_values(array_unique(array_map('strtoupper',$m[1])));
    }
    public function activeTemplate():?array {
        return CommunicationTemplatePolicy::active($this->db,CommunicationTemplatePolicy::DOCUMENT);
    }
    public function listRequests(string $scope,int $id):array {
        if(!in_array($scope,['intake','official'],true)||$id<=0)return [];
        $where=$scope==='intake'?'r.intake_id=?':'(r.applicant_id=? OR r.intake_id IN (SELECT id FROM intake_drafts WHERE official_applicant_id=?))';
        $q=$this->db->prepare("SELECT r.*,c.state communication_state,(SELECT COUNT(*) FROM document_request_receipts x WHERE x.request_id=r.id) received_count FROM document_requests r LEFT JOIN applicant_communications c ON c.id=r.communication_id WHERE $where ORDER BY r.id DESC LIMIT 100");
        $q->execute($scope==='intake'?[$id]:[$id,$id]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public function cancel(int $requestId,string $scope,int $scopeId,int $uid):void {
        if($uid<=0||$requestId<=0||$scopeId<=0)throw new RuntimeException('Invalid request.');
        if(!in_array($scope,['intake','official'],true))throw new RuntimeException('Invalid applicant area.');
        $where=$scope==='intake'?'intake_id=?':'(applicant_id=? OR intake_id IN (SELECT id FROM intake_drafts WHERE official_applicant_id=?))';
        $q=$this->db->prepare("UPDATE document_requests SET status='cancelled',updated_at=NOW() WHERE id=? AND $where AND status IN ('preparing','awaiting_reply','received')");
        $q->execute($scope==='intake'?[$requestId,$scopeId]:[$requestId,$scopeId,$scopeId]);
        if($q->rowCount()!==1)throw new RuntimeException('This request has already been completed or cancelled.');
        $this->db->prepare('INSERT INTO applicant_communication_audit(communication_id,actor_id,action,detail) SELECT communication_id,?,\'document_request_cancelled\',? FROM document_requests WHERE id=? AND communication_id IS NOT NULL')->execute([$uid,'Document request #'.$requestId.' cancelled by HR.',$requestId]);
    }
    public function createAndSend(string $scope,int $scopeId,string $requestedType,string $reason,int $replaces,int $uid):int {
        if(!in_array($scope,['intake','official'],true)||$scopeId<=0)throw new RuntimeException('Invalid applicant area.');
        $lockName='fh_docreq_'.hash('sha256',$scope.':'.$scopeId);
        $q=$this->db->prepare('SELECT GET_LOCK(?,10)');$q->execute([$lockName]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('A document request is being prepared for this applicant. Refresh to check its status.');
        try { return $this->createAndSendLocked($scope,$scopeId,$requestedType,$reason,$replaces,$uid); }
        finally { $q=$this->db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lockName]); }
    }
    private function createAndSendLocked(string $scope,int $scopeId,string $requestedType,string $reason,int $replaces,int $uid):int {
        if($uid<=0||$scopeId<=0||!in_array($scope,['intake','official'],true))throw new RuntimeException('An HR user and applicant are required.');
        $requestedType=trim($requestedType);$reason=trim($reason);
        if($requestedType===''||strlen($requestedType)>100)throw new RuntimeException('Select a document type.');
        if($reason===''||strlen($reason)>800)throw new RuntimeException('Explain what the applicant needs to provide (up to 800 characters).');
        $tpl=$this->activeTemplate();if(!$tpl)throw new RuntimeException('Activate the Additional Document Request template before sending. Import the document-request migration first.');
        $applicantId=null;$intakeId=null;$oldDoc=null;$oldFile=null;
        if($scope==='official') {
            $q=$this->db->prepare('SELECT id,email,CONCAT_WS(\' \',first_name,last_name) applicant_name FROM applicants WHERE id=?');$q->execute([$scopeId]);
            $person=$q->fetch(PDO::FETCH_ASSOC);if(!$person)throw new RuntimeException('Applicant not found.');
            $applicantId=$scopeId;
            if($replaces>0){
                $q=$this->db->prepare('SELECT id,document_type FROM documents WHERE id=? AND applicant_id=? AND archived_at IS NULL');$q->execute([$replaces,$scopeId]);
                $oldDoc=$q->fetch(PDO::FETCH_ASSOC);if(!$oldDoc)throw new RuntimeException('The document to replace is unavailable.');
                $requestedType=(string)$oldDoc['document_type'];
            }
        } else {
            $q=$this->db->prepare('SELECT id,sender_email email,sender_name applicant_name,source,status,official_applicant_id FROM intake_drafts WHERE id=?');$q->execute([$scopeId]);
            $person=$q->fetch(PDO::FETCH_ASSOC);
            if(!$person||($person['source']??'')!=='outlook'||in_array($person['status'],['Excluded','Reserved','Processed'],true))throw new RuntimeException('Document requests are available only during active Outlook Intake screening.');
            $intakeId=$scopeId;
            if($replaces>0){
                $q=$this->db->prepare("SELECT id,document_type FROM intake_files WHERE id=? AND draft_id=? AND status='stored' AND archived_at IS NULL");$q->execute([$replaces,$scopeId]);
                $oldFile=$q->fetch(PDO::FETCH_ASSOC);if(!$oldFile)throw new RuntimeException('The intake attachment to replace is unavailable.');
                if($oldFile['document_type']!=='other')$requestedType=(string)$oldFile['document_type'];
            }
        }
        $recipient=strtolower(trim((string)($person['email']??'')));
        if(!filter_var($recipient,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Applicant email is missing or invalid.');
        $col=$scope==='official'?'(applicant_id=? OR intake_id IN (SELECT id FROM intake_drafts WHERE official_applicant_id=?))':'intake_id=?';
        $q=$this->db->prepare("SELECT id FROM document_requests WHERE $col AND document_type=? AND status IN ('preparing','awaiting_reply','received') LIMIT 1");
        $q->execute($scope==='official'?[$scopeId,$scopeId,$requestedType]:[$scopeId,$requestedType]);if($q->fetchColumn())throw new RuntimeException('A document request of this type is already open for this applicant. Review its status first.');
        $reference='FHDOC-'.strtoupper(bin2hex(random_bytes(12)));
        $name=trim((string)($person['applicant_name']??''));if($name==='')$name='Applicant';
        $vars=['applicant_name'=>$name,'document_type'=>$requestedType,'reason'=>$reason,'reference'=>$reference];
        $center=new CommunicationCenter();
        $subject=$center->render((string)$tpl['subject'],$vars);
        $body=$center->render((string)$tpl['body'],$vars);
        if(!str_contains($subject,$reference))$subject.=' ['.$reference.']';
        if(!str_contains($body,$reference))$body.="\n\nDocument Request Reference: [".$reference."]";
        if($center->missing($subject,$body))throw new RuntimeException('The document request template has unsupported placeholders. Correct it in Email Templates.');
        if(strlen($subject)>900||strlen($body)>100000)throw new RuntimeException('The document request email is too long.');
        $this->db->prepare("INSERT INTO document_requests(reference,applicant_id,intake_id,recipient_email,document_type,reason,replace_document_id,replace_intake_file_id,created_by,status) VALUES(?,?,?,?,?,?,?,?,?,'preparing')")
            ->execute([$reference,$applicantId,$intakeId,$recipient,$requestedType,$reason,$oldDoc['id']??null,$oldFile['id']??null,$uid]);
        $requestId=(int)$this->db->lastInsertId();
        try {
            $commId=$center->prepare(['applicant_id'=>$applicantId,'intake_id'=>$intakeId,'template_id'=>(int)$tpl['id'],'subject'=>$subject,'body'=>$body,'event_key'=>'document-request-'.$requestId],$uid);
            $this->db->prepare('UPDATE document_requests SET communication_id=? WHERE id=?')->execute([$commId,$requestId]);
            // The send path itself serializes and deduplicates via CommunicationCenter.
            $center->approveAndSend($commId,$uid);
            $this->db->prepare("UPDATE document_requests SET status='awaiting_reply',updated_at=NOW() WHERE id=? AND status='preparing'")->execute([$requestId]);
            return $requestId;
        } catch(Throwable $e) {
            // Never retry an uncertain send automatically. Existing Outgoing History
            // tells HR whether Outlook accepted it. Preserve the request for audit.
            $this->db->prepare('UPDATE document_requests SET last_issue=?,updated_at=NOW() WHERE id=?')->execute([substr($e->getMessage(),0,500),$requestId]);
            throw $e;
        }
    }
    private function checkAttachment(array $attachment):?string {
        $name=(string)$attachment['filename'];$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if(!isset(self::MIME[$ext])||strlen($name)>250||preg_match('~[\\\\/\x00-\x1f\x7f]~',$name))return null;
        $bytes=$attachment['content']??null;
        if(!is_string($bytes)||strlen($bytes)<1||strlen($bytes)>self::MAX_ATTACHMENT||!(int)$attachment['stored'])return null;
        $finfo=new finfo(FILEINFO_MIME_TYPE);$mime=$finfo->buffer($bytes);
        if($ext==='docx' && $mime==='application/zip' && class_exists('ZipArchive')) {
            $temp=tempnam(sys_get_temp_dir(),'fhs_doc_');
            if($temp===false)return null;
            $valid=false;
            try {
                if(file_put_contents($temp,$bytes)===strlen($bytes)) {
                    $zip=new ZipArchive();
                    if($zip->open($temp)===true){
                        $valid=$zip->locateName('[Content_Types].xml')!==false && $zip->locateName('word/document.xml')!==false;
                        $zip->close();
                    }
                }
            } finally { @unlink($temp); }
            if($valid)$mime=self::MIME['docx'][0];
        }
        if(!in_array($mime,self::MIME[$ext],true))return null;
        if($ext==='pdf' && !str_starts_with($bytes,'%PDF-'))return null;
        return $mime;
    }
    /** Called by the existing Outlook sync AFTER cached attachments are available. */
    public function processInbox():array {
        // Recover a crash after Graph accepted the email but before status update.
        $this->db->exec("UPDATE document_requests r JOIN applicant_communications c ON c.id=r.communication_id SET r.status='awaiting_reply',r.updated_at=NOW() WHERE r.status='preparing' AND c.state='sent_to_graph'");
        $requests=$this->db->query("SELECT r.* FROM document_requests r JOIN applicant_communications c ON c.id=r.communication_id WHERE r.status IN ('awaiting_reply','received') AND c.state='sent_to_graph' ORDER BY r.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        $byRecipient=[];
        foreach($requests as $r)$byRecipient[strtolower((string)$r['recipient_email'])][(string)$r['reference']]=$r;
        $imported=0;$issues=0;
        if(!$byRecipient)return ['imported'=>0,'issues'=>0];
        // A single bounded query keeps activity-based synchronization inexpensive on
        // iFastNet; applicants with many requests are not fetched repeatedly.
        $mail=$this->db->query("SELECT m.id,m.sender,m.subject,m.body_text FROM outlook_messages m WHERE m.has_attachments=1 AND EXISTS (SELECT 1 FROM document_requests r WHERE LOWER(m.sender)=LOWER(r.recipient_email) AND r.status IN ('awaiting_reply','received')) ORDER BY m.id DESC LIMIT 700")->fetchAll(PDO::FETCH_ASSOC);
        foreach($mail as $m){
            $refs=self::references((string)$m['subject'],(string)$m['body_text']);
            if(count($refs)!==1)continue;
            $r=$byRecipient[strtolower((string)$m['sender'])][$refs[0]]??null;
            if(!$r)continue;
            $q2=$this->db->prepare('SELECT * FROM outlook_attachments WHERE message_id=? ORDER BY id');$q2->execute([(int)$m['id']]);
            $atts=$q2->fetchAll(PDO::FETCH_ASSOC);
            if(!$atts){$issues++;$this->issue((int)$r['id'],'The email references this request but has no cached attachment. Ask the applicant to resend a supported file.');continue;}
            foreach($atts as $a){
                $q3=$this->db->prepare('SELECT id FROM document_request_receipts WHERE outlook_attachment_id=?');$q3->execute([(int)$a['id']]);
                if($q3->fetchColumn())continue;
                $mime=$this->checkAttachment($a);
                if($mime===null){$issues++;$this->issue((int)$r['id'],'One or more attachments could not be imported. Supported: PDF, JPG, PNG, DOC, DOCX, up to 2 MB.');continue;}
                try {$this->importAttachment($r,$m,$a,$mime);$imported++;}
                catch(Throwable $e){$issues++;$this->issue((int)$r['id'],'Document import failed. HR may retry Outlook synchronization.');error_log('Document request attachment import: '.$e->getMessage());}
            }
        }
        return ['imported'=>$imported,'issues'=>$issues];
    }
    private function issue(int $requestId,string $message):void {
        $this->db->prepare('UPDATE document_requests SET last_issue=?,updated_at=NOW() WHERE id=?')->execute([$message,$requestId]);
    }
    private function importAttachment(array $request,array $message,array $a,string $mime):void {
        $rid=(int)$request['id'];$msgId=(int)$message['id'];$aid=(int)$a['id'];
        $bytes=$a['content'];$name=(string)$a['filename'];$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        $scopeId=(int)($request['applicant_id']?:$request['intake_id']);
        $official=(int)$request['applicant_id']>0;
        if(!$official){
            $q=$this->db->prepare('SELECT official_applicant_id FROM intake_drafts WHERE id=?');$q->execute([(int)$request['intake_id']]);
            $registered=(int)$q->fetchColumn();if($registered>0){$official=true;$scopeId=$registered;}
        }
        $folder=$official?('storage/documents/applicants/'.$scopeId):('storage/intake/'.$scopeId);
        $absolute=__DIR__.'/../../'.$folder;
        if(!is_dir($absolute)&&!mkdir($absolute,0750,true)&&!is_dir($absolute))throw new RuntimeException('Unable to create applicant folder.');
        $filename='doc_'.bin2hex(random_bytes(16)).'.'.$ext;
        $path=$absolute.'/'.$filename;
        if(file_put_contents($path,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('Attachment file write failed.');
        @chmod($path,0640);
        try {
            $this->db->beginTransaction();
            $guard=$this->db->prepare("SELECT status FROM document_requests WHERE id=? FOR UPDATE");$guard->execute([$rid]);
            if(!in_array($guard->fetchColumn(),['awaiting_reply','received'],true))throw new RuntimeException('Request is no longer open.');
            $q=$this->db->prepare('SELECT id FROM document_request_receipts WHERE outlook_attachment_id=?');$q->execute([$aid]);
            if($q->fetchColumn())throw new RuntimeException('Attachment was already imported.');
            $docId=null;$fileId=null;
            if($official){
                $q=$this->db->prepare("INSERT INTO documents(applicant_id,document_type,original_filename,stored_filename,file_path,mime_type,file_size,extraction_status,verification_status,uploaded_by) VALUES(?,?,?,?,?,?,?,'not_processed','unverified',NULL)");
                $q->execute([$scopeId,$request['document_type'],$name,$filename,$folder.'/'.$filename,$mime,strlen($bytes)]);
                $docId=(int)$this->db->lastInsertId();
            }else{
                $q=$this->db->prepare("INSERT INTO intake_files(draft_id,outlook_attachment_id,original_filename,mime_type,bytes,storage_path,sha256,status,document_type,verification_status) VALUES(?,?,?,?,?,?,?,'stored',?,'unverified')");
                $q->execute([(int)$request['intake_id'],$aid,$name,$mime,strlen($bytes),$folder.'/'.$filename,hash('sha256',$bytes),$request['document_type']]);
                $fileId=(int)$this->db->lastInsertId();
            }
            $q=$this->db->prepare('INSERT INTO document_request_receipts(request_id,outlook_message_id,outlook_attachment_id,document_id,intake_file_id) VALUES(?,?,?,?,?)');
            $q->execute([$rid,$msgId,$aid,$docId,$fileId]);
            $this->db->prepare("UPDATE document_requests SET status='received',received_at=COALESCE(received_at,NOW()),last_issue=NULL,updated_at=NOW() WHERE id=?")->execute([$rid]);
            if($request['intake_id']){
                $this->db->prepare("INSERT INTO intake_audit(draft_id,user_id,action,detail) VALUES(?,NULL,'document_received',?)")
                    ->execute([(int)$request['intake_id'],'Requested document received: '.$name.' ('.$request['reference'].')']);
            }
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();@unlink($path);throw $e;}
    }
    /** HR verifies a received replacement; archive the OLD record, never the received file. */
    public function completeForDocument(int $documentId,int $uid):void {
        $this->complete('document',$documentId,$uid);
    }
    public function completeForIntakeFile(int $intakeFileId,int $uid):void {
        $this->complete('intake',$intakeFileId,$uid);
    }
    private function complete(string $kind,int $newId,int $uid):void {
        if($newId<=0||$uid<=0)return;
        $col=$kind==='document'?'document_id':'intake_file_id';
        $q=$this->db->prepare("SELECT r.* FROM document_request_receipts x JOIN document_requests r ON r.id=x.request_id WHERE x.$col=? AND r.status IN ('received','completed') ORDER BY r.id DESC LIMIT 1");
        $q->execute([$newId]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!$r)return;
        $this->db->beginTransaction();try{
            $q=$this->db->prepare($kind==='document'?'SELECT verification_status,applicant_id FROM documents WHERE id=? FOR UPDATE':'SELECT verification_status,draft_id,official_document_id FROM intake_files WHERE id=? FOR UPDATE');
            $q->execute([$newId]);$verified=$q->fetch(PDO::FETCH_ASSOC);
            if(!$verified||$verified['verification_status']!=='verified'){$this->db->rollBack();return;}
            $oldDoc=(int)($r['replace_document_id']??0);$oldIntake=(int)($r['replace_intake_file_id']??0);
            if($oldIntake){
                $q=$this->db->prepare('SELECT official_document_id FROM intake_files WHERE id=? AND draft_id=? FOR UPDATE');$q->execute([$oldIntake,(int)$r['intake_id']]);
                $oldOfficial=(int)$q->fetchColumn();if($oldOfficial>0)$oldDoc=$oldOfficial;
                $this->db->prepare('UPDATE intake_files SET archived_at=COALESCE(archived_at,NOW()),replaced_by_file_id=? WHERE id=? AND draft_id=? AND archived_at IS NULL')
                    ->execute([$kind==='intake'?$newId:null,$oldIntake,(int)$r['intake_id']]);
                $this->db->prepare('UPDATE intake_qualifications SET verified=0 WHERE file_id=? AND draft_id=?')->execute([$oldIntake,(int)$r['intake_id']]);
            }
            if($oldDoc){
                $q=$this->db->prepare('SELECT applicant_id FROM documents WHERE id=? FOR UPDATE');$q->execute([$oldDoc]);$owner=(int)$q->fetchColumn();
                $newOwner=$kind==='document'?(int)$verified['applicant_id']:(int)$owner;
                if($owner>0&&$owner===$newOwner){
                    $this->db->prepare('UPDATE documents SET archived_at=COALESCE(archived_at,NOW()),replaced_by_document_id=? WHERE id=? AND archived_at IS NULL')
                        ->execute([$kind==='document'?$newId:null,$oldDoc]);
                    $this->db->prepare('UPDATE qualifications SET is_verified=0 WHERE source_document_id=?')->execute([$oldDoc]);
                }
            }
            $this->db->prepare("UPDATE document_requests SET status='completed',completed_at=COALESCE(completed_at,NOW()),updated_at=NOW() WHERE id=?")->execute([(int)$r['id']]);
            $this->db->prepare("INSERT INTO applicant_communication_audit(communication_id,actor_id,action,detail) VALUES(?,?,'document_request_completed',?)")
                ->execute([$r['communication_id'],$uid,'Verified replacement document #'.$newId.' for document request #'.$r['id']]);
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
}
