<?php
require_once __DIR__ . "/../app/helpers/form-options.php";
require_once __DIR__ . '/../app/services/TechnicalHealthService.php';
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/helpers/auth.php';
require_once __DIR__.'/../app/helpers/csrf.php';
require_once __DIR__.'/../app/services/ApplicantIntakeService.php';
require_once __DIR__.'/../app/services/ApplicantDuplicateService.php';
require_once __DIR__.'/../app/services/IntakeVerificationService.php';
require_once __DIR__.'/../app/services/IntakeDecisionAutomationService.php';
require_once __DIR__.'/../app/services/OutlookActivitySyncService.php';
require_once __DIR__.'/../app/services/InvitationActionService.php';
checkRole(['HR','Human Resources']);
$intake=new ApplicantIntakeService();$verification=new IntakeVerificationService();$autoSync=new OutlookActivitySyncService();$decisionAutomation=new IntakeDecisionAutomationService();
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
// Present stored audit codes in HR-friendly language without changing their database values.
$activityLabel=static function (string $action):string {
 $labels=[
  'detected'=>'Application detected', 'classified'=>'Message classified as an application',
  'imported'=>'Attachments imported', 'updated'=>'Application updated',
  'profile_verified'=>'Applicant profile saved', 'document_reviewed'=>'Document reviewed',
  'qualification_reviewed'=>'Qualification reviewed', 'qualifications_bulk_reviewed'=>'Qualifications reviewed',
  'manual_qualification'=>'Qualification added manually', 'extracted'=>'Document analyzed',
  'extraction_partial'=>'Document analysis completed with issues',
  'automation_intent'=>'Notification prepared', 'automatic_notification'=>'Notification accepted for sending',
  'reservation_reopened'=>'Reserved application reopened', 'reserved'=>'Application reserved',
  'approved'=>'Application registered', 'declined'=>'Application declined',
  'request'=>'Additional information requested', 'document_received'=>'Requested document received', 'excluded'=>'Application excluded',
 ];
 $action=trim($action);
 return $labels[$action]??ucfirst(preg_replace('/[_-]+/', ' ', $action)??$action);
};
$activityDetail=static function (string $action,string $detail):string {
 $detail=trim($detail);
 if($action==='qualifications_bulk_reviewed'
    && preg_match('/^HR saved edits for (\d+) qualifications; confirmation action: (confirm_all|clear_all|keep)\.$/', $detail,$m)) {
  $summary='HR saved changes for '.$m[1].' qualifications';
  return $summary.($m[2]==='confirm_all'?' and confirmed all evidence.':($m[2]==='clear_all'?' and cleared all evidence confirmations.':'; existing evidence confirmations were preserved.'));
 }
 if($action==='document_reviewed'
    && preg_match('/^HR classified file #(\d+) as ([a-z_]+) \(([^)]+)\)\.?$/i',$detail,$m)) {
  $type=strtolower($m[2])==='tor'?'TOR':ucwords(str_replace('_',' ',strtolower($m[2])));
  return 'HR classified document #'.$m[1].' as '.$type.' ('.ucfirst(strtolower($m[3])).').';
 }
 if($action==='manual_qualification'
    && preg_match('/^HR recorded qualification from attachment #(\d+); evidence confirmation: (yes|pending)\.?$/i',$detail,$m)) {
  return 'HR added a qualification from document #'.$m[1].'; evidence '.(strtolower($m[2])==='yes'?'confirmed.':'awaiting confirmation.');
 }
 if($action==='automatic_notification'
    && preg_match('/^Microsoft Graph accepted ([a-z_]+) notification #(\d+); delivery not confirmed\.$/i',$detail,$m)) {
  $kind=['approve'=>'registration','reserve'=>'position-filled','decline'=>'screening outcome'][$m[1]]??str_replace('_',' ',$m[1]);
  return 'Outlook accepted the '.$kind.' notification (reference #'.$m[2].') for sending; delivery is not confirmed.';
 }
 if($action==='automation_intent') {
  $intent=json_decode($detail,true);
  if(is_array($intent)) {
   $kind=['approve'=>'registration','reserve'=>'position-filled','decline'=>'screening outcome'][(string)($intent['action']??'')]??'screening';
   $result='HR prepared '.$kind.' notification details.';
   if(!empty($intent['proposed_exam_at'])&&is_string($intent['proposed_exam_at']))$result.=' Proposed examination: '.str_replace('T',' ',$intent['proposed_exam_at']).'.';
   if(!empty($intent['proposed_venue'])&&is_string($intent['proposed_venue']))$result.=' Venue: '.$intent['proposed_venue'].'.';
   return $result;
  }
  return 'Notification details were prepared for review.';
 }
 if($action==='profile_verified'&&$detail==='HR saved editable profile and target position.')return 'HR saved the applicant profile and target position.';
 if($action==='detected'&&$detail==='Detected from synchronized Outlook message')return 'Application identified from a synchronized Outlook email.';
 if($action==='extracted'&&preg_match('/^Analyzed attachment #(\d+)$/',$detail,$m))return 'Analyzed document #'.$m[1].'.';
 if($action==='imported'&&preg_match('/^Stored (\d+) attachments; (\d+) unavailable or unsupported$/',$detail,$m))return 'Imported '.$m[1].' attachments; '.$m[2].' unavailable or unsupported.';
 if($action==='updated'&&str_starts_with($detail,'HR updated draft; status: '))return 'HR updated the application; status: '.substr($detail,26);
 return str_replace(['confirm_all','clear_all','sent_to_graph'],['confirm all','clear all','accepted for sending'],$detail);
};
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT)?:0;$notice='';$error='';
// Web registrations are not editable through the Outlook intake POST actions.
if ($_SERVER['REQUEST_METHOD']==='POST' && $id>0) {
 $selected=$intake->get($id);
 if ($selected && ($selected['source']??'outlook')!=='outlook') { http_response_code(403); exit('Online registrations must be reviewed through Online Applications.'); }
}

$feedbackTab=$id?'overview':'queue';
// Each successful draft action moves to the next relevant step. Errors stay
// beside the submitted form; no database status or screening rules change.
$reviewActionSections=[
 'update'=>'overview','save_profile'=>'personnel','qualifications_bulk'=>'qualifications',
 'qualification_review'=>'qualifications','qualification_manual'=>'qualifications',
 'file_review'=>'documents','import'=>'documents','analyze'=>'personnel',
 'reprocess'=>'personnel','approve'=>'decision','reserve'=>'decision',
 'decline'=>'decision','retry_notification'=>'decision',
];
$reviewNextSections=[
 'update'=>'personnel','save_profile'=>'qualifications','qualifications_bulk'=>'maq',
 'qualification_review'=>'qualifications','qualification_manual'=>'qualifications',
 'file_review'=>'documents','import'=>'documents','analyze'=>'personnel',
 'reprocess'=>'personnel','approve'=>'decision','reserve'=>'decision',
 'decline'=>'decision','retry_notification'=>'decision',
];
// A one-time feedback value survives the POST/Redirect/GET without changing
// application records. Keep separate drafts from sharing success messages.
if($_SERVER['REQUEST_METHOD']!=='POST' && $id && isset($_SESSION['intake_review_feedback'][$id])) {
 $feedback=$_SESSION['intake_review_feedback'][$id];
 unset($_SESSION['intake_review_feedback'][$id]);
 if(is_array($feedback) && in_array(($feedback['tab']??''),['overview','personnel','qualifications','maq','documents','activity','decision'],true)) {
  $feedbackTab=$feedback['tab'];
  $notice=(string)($feedback['notice']??'');
 }
}
$feedbackHtml=static function(string $section) use (&$notice,&$error,&$feedbackTab,$e):string {
 if($feedbackTab!==$section)return '';
 $result='';
 if($notice!=='')$result.='<p class="intake-success intake-local-feedback" data-intake-feedback role="status">'.$e($notice).'</p>';
 if($error!=='')$result.='<p class="intake-error intake-local-feedback" data-intake-feedback role="alert">'.$e($error).'</p>';
 return $result;
};
// This POST is initiated only by the opened draft's HR review page. It does
// not run during Outlook sync or on a normal visit with completed documents.
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='auto_analyze'){
 header('Content-Type: application/json; charset=UTF-8');
 try {
  verifyCsrfToken($_POST['_csrf_token']??null);
  if(!$id)throw new RuntimeException('An intake record is required.');
  $uid=(int)($_SESSION['user']['id']??0);
  session_write_close(); // Do not block other HR navigation during Gemini requests.
  $result=$verification->analyze($id,$uid,false,true);
  echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE);
 }catch(Throwable $ex){
  http_response_code(500);
  error_log('Intake automatic analysis error: '.$ex->getMessage());
  TechnicalHealthService::recordEvent('intake','INTAKE_ACTION_FAILED', $ex);
  echo json_encode(['error'=>'Automatic extraction could not complete. Review the document statuses and use the manual analysis controls.']);
 }
 exit;
}
// HR-initiated retry: one previously failed attachment per request, using the
// existing extraction service and its per-draft lock. Never re-import files or
// reprocess successful documents through this endpoint.
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='retry_failed_ai'){
 header('Content-Type: application/json; charset=UTF-8');
 header('Cache-Control: no-store, private');
 try {
  verifyCsrfToken($_POST['_csrf_token']??null);
  $fileId=filter_var($_POST['file_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$id || !$fileId)throw new InvalidArgumentException('Select a failed intake document to retry.');
  $eligible=false;
  foreach($intake->files($id) as $candidate){
   if((int)$candidate['id']===$fileId && ($candidate['status']??'')==='stored' && ($candidate['extraction_status']??'')==='failed'){$eligible=true;break;}
  }
  if(!$eligible)throw new InvalidArgumentException('This document is no longer awaiting a failed-analysis retry. Refresh the review.');
  $uid=(int)($_SESSION['user']['id']??0);
  session_write_close(); // Gemini can take time; leave other staff requests unblocked.
  $result=$verification->analyze($id,$uid,true,true,$fileId);
  if(empty($result['busy']) && (int)($result['processed']??0)===0 && empty($result['errors'])){
   $result['errors']=['The document was not reanalyzed. Review its status before retrying.'];
  }
  echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE);
 }catch(InvalidArgumentException $ex){
  http_response_code(409);
  echo json_encode(['error'=>$ex->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
 }catch(Throwable $ex){
  http_response_code(500);
  error_log('Intake failed-analysis retry error: '.$ex->getMessage());
  TechnicalHealthService::recordEvent('intake','INTAKE_ACTION_FAILED', $ex);
  echo json_encode(['error'=>'Unable to retry this document. Check the server log and try again.']);
 }
 exit;
}
// Manual retry notices stay on Documents, never redirect a successful retry
// to Overview merely because the existing auto-analysis result is successful.
if(($_GET['analysis']??'')==='retry_complete'){$notice='Failed AI analysis retried. Review the updated document statuses below.';$feedbackTab='documents';}
elseif(($_GET['analysis']??'')==='retry_partial'){$error='Some AI retries failed. Expand each failed document to review its saved error and retry again if appropriate.';$feedbackTab='documents';}
elseif(($_GET['analysis']??'')==='retry_fallback'){$notice='Failed AI analysis retried using a backup Gemini model. Review the updated documents.';$feedbackTab='documents';}
elseif(($_GET['analysis']??'')==='retry_partial_fallback'){$error='Some AI retries still failed after Gemini fallback. Review the document errors and retry later if appropriate.';$feedbackTab='documents';}
elseif(($_GET['analysis']??'')==='partial'){$error='Automatic extraction finished with errors. Review Documents and use Retry failed analysis if needed.';$feedbackTab='documents';}
elseif(($_GET['analysis']??'')==='complete'){$notice='Automatic document analysis completed for this applicant.';$feedbackTab='overview';}
elseif(($_GET['analysis']??'')==='fallback'){$notice='Document analysis completed using a backup Gemini model. Review extracted evidence before confirming.';$feedbackTab='overview';}
elseif(($_GET['analysis']??'')==='partial_fallback'){$error='Some documents need review. A backup Gemini model was used for available results; retry failed documents or enter verified evidence manually.';$feedbackTab='documents';}
try {
 if($_SERVER['REQUEST_METHOD']==='POST') {
  try {
  verifyCsrfToken($_POST['_csrf_token']??null);
  $action=(string)($_POST['action']??'');$uid=(int)($_SESSION['user']['id']??0);
  if($id && isset($reviewActionSections[$action]))$feedbackTab=$reviewActionSections[$action];
  if(in_array($action,['invitation_resend','invitation_propose','invitation_send_prepared'],true)) {
   $notice=(new InvitationActionService())->act($action,(int)($_POST['invitation_id']??0),$uid,$_POST);
  } elseif($action==='sync') {
   $run=$autoSync->runManual();
   if(!empty($run['busy'])) $notice='Outlook synchronization is already running. Refresh the intake queue shortly.';
   elseif(!empty($run['not_connected'])) throw new RuntimeException('Connect Outlook before synchronizing.');
   else { $s=$run['mailbox'];$n=$run['intake'];$notice="Synchronized {$s['new']} new emails; identified {$n['created']} application drafts."; }
  } elseif($action==='scan') {$n=$intake->scan();$notice="Created {$n['created']} drafts from cached emails; {$n['unclassified']} messages need manual classification.";}
  elseif($action==='classify') {$id=$intake->classify((int)($_POST['message_id']??0),$uid);$r=$intake->import($id,$uid);$notice='Message added to intake review; attachments imported.';}
  elseif($action==='exclude_message') {$id=$intake->classify((int)($_POST['message_id']??0),$uid,false);$intake->excludeIrrelevantMessage($id,$uid);$notice='Message excluded from intake.';}
  elseif($action==='import' && $id) {$r=$intake->import($id,$uid);$notice="{$r['stored']} attachments stored, {$r['issues']} issues; status: {$r['status']}.";}
  elseif($action==='save_profile' && $id) {$verification->save($id,$_POST,$uid);$notice='Personnel information saved. Continue reviewing Qualifications.';}
  elseif($action==='file_review' && $id) {$verification->fileUpdate($id,$_POST,$uid);$notice='Document review saved.';}
  elseif($action==='qualification_review' && $id) {$verification->saveQualification($id,$_POST,$uid);$notice='Qualification review saved.';}
  elseif($action==='qualifications_bulk' && $id) {$verification->saveQualificationsBulk($id,$_POST,$uid);$notice='Qualification changes and confirmations saved. Review the MAQ assessment.';}
  elseif($action==='qualification_manual' && $id) {$verification->addManualQualification($id,$_POST,$uid);$notice='Manual qualification recorded. Review its evidence before using Confirm all qualifications.';}
  elseif(in_array($action,['analyze','reprocess'],true) && $id) {$result=$verification->analyze($id,$uid,$action==='reprocess');$notice=$result['processed'].' files analyzed. '.(!empty($result['fallback_used'])?'Backup Gemini model used. ':'').implode('; ',$result['errors']);}
  elseif(in_array($action,['approve','reserve','decline'],true) && $id) {
   $notice=$decisionAutomation->execute($id,$action,trim((string)($_POST['decision_reason']??'')),$uid,$_POST);
  }
  elseif($action==='retry_notification' && $id) {
   $notice=$decisionAutomation->retryNotification($id,$uid);
  }
  elseif($action==='update' && $id) {$intake->update($id,$_POST,$uid);$notice='Overview saved. Continue with Personnel information.';}
  else throw new RuntimeException('Invalid action.');
  // Redirect only successful draft actions. This prevents a refresh from
  // resubmitting reviews or repeating final communication operations.
  if($id && $notice!=='' && isset($reviewNextSections[$action])) {
   $nextSection=$reviewNextSections[$action];
   if($action==='file_review') {
    // The document review has already committed. An optional completion
    // check must never turn a successful save into a reported failure.
    try {
     $updatedFiles=$intake->files($id);
     $stored=array_filter($updatedFiles,static fn($f)=>($f['status']??'')==='stored');
     $incomplete=array_filter($updatedFiles,static fn($f)=>($f['status']??'')!=='stored'||(($f['verification_status']??'unverified')!=='verified'));
     if($stored && !$incomplete) {
      $nextSection='activity';
      $notice='Document review saved. All attachments have been reviewed. Continue with Activity & history.';
     }
    }catch(Throwable $completionError){error_log('Intake document progress check: '.$completionError->getMessage());}
   }
   $_SESSION['intake_review_feedback'][$id]=['tab'=>$nextSection,'notice'=>$notice];
   $query=['id'=>$id];
   $source=(string)($_GET['source_file']??'');
   if(preg_match('/\A(?:[1-9][0-9]*|other)\z/',$source))$query['source_file']=$source;
   header('Location: index.php?'.http_build_query($query,'','&',PHP_QUERY_RFC3986).'#review-'.$nextSection,true,303);
   exit;
  }
  } catch(Throwable $actionError) { $error=$actionError->getMessage(); error_log('Applicant intake action: '.$error); TechnicalHealthService::recordEvent('intake', 'INTAKE_ACTION_FAILED', $actionError); }
 }
 // Classifying a queued message opens its new draft on this same request.
 // Keep its result visible in Overview rather than the queue-only message area.
 if($id && $feedbackTab==='queue')$feedbackTab='overview';
 $draft=$id?$intake->get($id):null;
 if($draft && ($draft['source']??'outlook')!=='outlook')throw new RuntimeException('This registration is available in Online Applications.');
 // Idempotent Outlook-only reconciliation, including files analyzed before
 // this update. Do not make the HR workspace unavailable if this check fails.
 if($draft && $_SERVER['REQUEST_METHOD']==='GET'){
  try { $verification->autoVerifyAnalyzedOutlookFiles($id); }
  catch(Throwable $verifyError) { error_log('Intake automatic document verification: '.$verifyError->getMessage()); }
 }
 $files=$draft?$intake->files($id):[];$history=$draft?$intake->history($id):[];
 $profile=$draft?$verification->profile($draft):[];$aiProfile=$draft?(array)(json_decode((string)($draft['extracted_profile_json']??''),true)?:[]):[];$qualifications=$draft?$verification->qualifications($id):[];$positions=$draft?$verification->positions():[];
 $maqPreview=$draft?$verification->previewMaq($id):null;
 $autoAnalysisPending=$draft?$verification->hasPendingAutomaticAnalysis($id):false;
 $retryableAiFiles=$draft?array_values(array_filter($files,static fn($f)=>($f['status']??'')==='stored' && ($f['extraction_status']??'')==='failed')):[];
 $failedAnalysisCount=count($retryableAiFiles);
 $rows=$intake->inbox(trim((string)($_GET['q']??'')),(string)($_GET['status']??''));$unknown=$id?[]:$intake->unknown();
 $invitationRows=$draft ? (!empty($draft['official_applicant_id']) ? (new SchedulingReplyService())->statusRows((int)$draft['official_applicant_id']) : []) : (new SchedulingReplyService())->statusRows();
 $queueStats=$draft?['needs_review'=>0,'processed'=>0]:$intake->queueStats();
 $latestDraftId=$draft?0:$intake->latestDraftId();
} catch(Throwable $ex) {$error=$ex->getMessage();error_log('Applicant intake error: '.$error); TechnicalHealthService::recordEvent('intake', 'INTAKE_PAGE_FAILED', $ex);$draft=null;$files=[];$history=[];$rows=[];$unknown=[];$profile=[];$aiProfile=[];$qualifications=[];$positions=[];$maqPreview=null;$autoAnalysisPending=false;$retryableAiFiles=[];$failedAnalysisCount=0;$invitationRows=[];$queueStats=['needs_review'=>0,'processed'=>0];$latestDraftId=0;}
// Live advisory matches are derived on each page load; never trust a cached
// duplicate_applicant_id after an applicant registers through another channel.
$duplicateMatches=[]; $eligibilityMessage=null;
try {
 $compareIds=$draft?[(int)$draft['id']]:array_column($rows,'id');
 $duplicateService=new ApplicantDuplicateService();
 $duplicateMatches=$duplicateService->forDraftIds($compareIds);
 if($draft&&!in_array($draft['status'],['Processed','Excluded','Reserved'],true)){
  $eligibilityProfile=$profile;
  if(empty($eligibilityProfile['email']))$eligibilityProfile['email']=$draft['sender_email'];
  $eligibilityMessage=$duplicateService->eligibility($eligibilityProfile+['position_id'=>(int)$draft['position_id'],'sender_email'=>$draft['sender_email']],(int)$draft['id'],true)['message'];
 }
}catch(Throwable $ex){error_log('Intake duplicate advisory unavailable: '.$ex->getMessage());}
$pageTitle='Applicant Intake';$extraCss=['outlook.css','intake.css','intake-workspace.css','intake-maq-detail.css','maq-reference.css','invitation-monitor.css'];
require_once __DIR__.'/../app/views/layouts/header.php';
require_once __DIR__.'/../app/views/layouts/navbar.php';
require_once __DIR__.'/../app/views/layouts/sidebar.php';
$isLocked=$draft?in_array($draft['status'],['Processed','Excluded','Reserved'],true):false;
if(!$draft)$feedbackTab='queue';
$pendingDocumentCount=$draft?count(array_filter($files,static fn($f)=>($f['status']??'')!=='stored'||($f['verification_status']??'unverified')!=='verified')):0;
$renderPostedProfile=($_SERVER['REQUEST_METHOD']==='POST' && $error!=='' && ($_POST['action']??'')==='save_profile');

$reviewFields=['first_name','middle_name','last_name','suffix','date_of_birth','email','phone','secondary_phone','address_line','barangay','city','province','postal_code','country','permanent_address_line','permanent_city','permanent_province','nickname','gender','civil_status','birth_place','edu_1'];
// Only display core identity/contact fields and concise AI-derived context. Detailed PIS entries remain
// in profile_json and are incorporated into the generated Excel file, not rendered in this review.
$reviewFields=array_values(array_filter($reviewFields,static fn($field)=>isset(IntakeVerificationService::FIELDS[$field])));
// Retain unsaved HR input after a validation error, without persisting it.
if($renderPostedProfile)foreach($reviewFields as $field){
 if(isset($_POST[$field]) && is_scalar($_POST[$field]))$profile[$field]=(string)$_POST[$field];
}
if($error!=='' && ($_POST['action']??'')==='qualifications_bulk' && isset($_POST['qualifications']) && is_array($_POST['qualifications'])) {
 foreach($qualifications as &$qualification){
  $submitted=$_POST['qualifications'][(int)$qualification['id']]??null;
  if(!is_array($submitted))continue;
  foreach(['category','title','institution','description'] as $field){
   if(isset($submitted[$field]) && is_scalar($submitted[$field]))$qualification[$field]=(string)$submitted[$field];
  }
 }
 unset($qualification);
}
$reviewLabels=['edu_1'=>'Education (first entry)'];
$decisionTemplates=[];$decisionMessage=null;$decisionAudit=null;$decisionIntent=null;$finalDecisionAction=null;
if($draft){
 foreach(['approve','reserve','decline'] as $candidate)$decisionTemplates[$candidate]=$decisionAutomation->templateFor($candidate);
 $finalDecisionAction=$draft['status']==='Processed'?'approve':($draft['status']==='Reserved'?'reserve':($draft['status']==='Excluded' && trim((string)$draft['decision_reason'])!==''?'decline':null));
 if($finalDecisionAction){
  $decisionMessage=$decisionAutomation->communication((int)$draft['id'],$finalDecisionAction);
  $decisionAudit=$decisionAutomation->decisionAudit((int)$draft['id'],$finalDecisionAction);
  if(!$decisionMessage)$decisionIntent=$decisionAutomation->notificationIntent((int)$draft['id'],$finalDecisionAction);
 }
}

$matchedRows=[];$missingRows=[];
if($maqPreview && empty($maqPreview['error']) && !empty($maqPreview['results'])) {
    foreach($maqPreview['results'] as $row){ if(($row['status']??'')==='matched'){$matchedRows[]=$row;} else {$missingRows[]=$row;} }
}
?>
<link rel="stylesheet" href="<?= $e(BASE_URL) ?>/public/assets/css/document-requests.css?v=1">
<main class="main-content"><section class="intake-page">
<div class="intake-page-header">
    <div>
        <h1>Applicant Intake</h1>
        <p>HR-only review of synchronized applications. Drafts remain separate from official applicant records until approved.</p>
    </div>
    <?php if($draft): ?><a class="intake-back-link" href="<?= $e(BASE_URL) ?>/communications/index.php?intake=<?= (int)$draft['id'] ?>">Communications / History</a><?php endif; ?>
    <?php if($draft): ?><a class="intake-back-link" href="index.php">&larr; Back to intake queue</a><?php endif; ?>
    <?php if(!$draft): ?><a class="intake-back-link" href="<?= $e(BASE_URL) ?>/modules/module2-profile/applicant-create.php">Exceptional manual registration</a><?php endif; ?>
</div>
<?php if(!$draft):?><?= $feedbackHtml('queue') ?><?php endif;?>

<?php if($draft):?>
<div class="intake-applicant-banner">
  <div><span class="intake-eyebrow">APPLICATION #<?= (int)$draft['id'] ?></span>
    <h2><?= $e(trim((string)($profile['first_name']??'').' '.(string)($profile['last_name']??'')) ?: ($draft['sender_name'] ?: $draft['sender_email'])) ?></h2>
    <p><?= $e($draft['subject'] ?: 'Applicant review') ?></p>
  </div>
  <div class="intake-banner-status"><span class="intake-status-pill"><?= $e($draft['status']) ?></span><span><?= count($qualifications) ?> qualifications · <?= count($files) ?> attachments</span></div>
</div>
<?php if($eligibilityMessage): ?><div class="app-duplicate-advisory" role="alert"><strong>Registration restricted</strong><p><?= $e($eligibilityMessage) ?></p></div><?php endif; ?>
<?php if(!empty($duplicateMatches[(int)$draft['id']])): ?>
<div class="app-duplicate-advisory" role="status">
 <strong>Potential duplicate applicant</strong>
 <p>This applicant may already have applied through another submission. Review the matching record before registering or sending an invitation. No records have been merged.</p>
 <ul><?php foreach($duplicateMatches[(int)$draft['id']] as $match):
  $matchLabel=$match['source']==='web'?'Online registration':($match['source']==='outlook'?'Outlook application':'Existing applicant record');
  $matchUrl=$match['source']==='web'?BASE_URL.'/web-applications/index.php?draft='.(int)$match['draft_id']:($match['source']==='outlook'?BASE_URL.'/intake/index.php?id='.(int)$match['draft_id']:''); ?>
  <li><?= $e($matchLabel) ?><?= $match['draft_id']?' #'.(int)$match['draft_id']:' #'.(int)$match['applicant_id'] ?> — <?= $e($match['reason']) ?><?= $matchUrl!==''?' · ':'' ?><?php if($matchUrl!==''):?><a href="<?= $e($matchUrl) ?>">Review record</a><?php endif;?></li>
 <?php endforeach;?></ul>
</div>
<?php endif; ?>
<?php if($failedAnalysisCount && !$autoAnalysisPending && !$isLocked): ?>
<p class="intake-warning" role="status"><?= (int)$failedAnalysisCount ?> document(s) need attention after AI extraction. Open Documents for details, retry failed analysis, or enter qualifications manually from the original evidence.</p>
<?php endif; ?>
<?php if($autoAnalysisPending || ($retryableAiFiles && !$isLocked)): ?>
<p class="intake-warning" id="intake-analysis-interrupted" role="alert" hidden></p>
<div class="intake-analysis-overlay" id="intake-auto-analysis" role="dialog" aria-modal="true"
     aria-labelledby="intake-analysis-title" aria-describedby="intake-analysis-description" tabindex="-1"
     <?= !$autoAnalysisPending?'hidden':'' ?> data-auto-start="<?= $autoAnalysisPending?'1':'0' ?>"
     data-draft-id="<?= (int)$draft['id'] ?>" data-csrf="<?= $e(csrfToken()) ?>">
  <div class="intake-analysis-dialog">
    <span class="intake-analysis-spinner" aria-hidden="true"></span>
    <span class="intake-analysis-eyebrow">APPLICANT INTAKE · DOCUMENT ANALYSIS</span>
    <h2 id="intake-analysis-title">Preparing applicant review</h2>
    <p id="intake-analysis-description">Gemini is extracting information and qualifications from this applicant's pending documents.</p>
    <div class="intake-analysis-progress" aria-hidden="true"><span></span></div>
    <p class="intake-analysis-status" id="intake-auto-analysis-message" role="status" aria-live="polite">Starting document analysis...</p>
    <p class="intake-analysis-note">The intake screen will become available when processing finishes. Please keep this tab open.</p>
    <button type="button" id="intake-analysis-finish" hidden>View updated documents</button>
    <noscript><p>JavaScript is required for automatic extraction. <a href="index.php">Return to the intake queue</a> and use the manual analysis controls.</p></noscript>
  </div>
</div>
<?php endif; ?>
<div class="intake-review-nav" role="tablist" aria-label="Applicant review sections" data-intake-feedback-section="<?= $e($feedbackTab) ?>">
  <button type="button" role="tab" class="intake-review-tab" id="intake-tab-overview" aria-controls="intake-panel-overview" aria-selected="true" data-intake-tab="overview">Overview</button>
  <button type="button" role="tab" class="intake-review-tab" id="intake-tab-personnel" aria-controls="intake-panel-personnel" aria-selected="false" data-intake-tab="personnel">Personnel information</button>
  <button type="button" role="tab" class="intake-review-tab" id="intake-tab-qualifications" aria-controls="intake-panel-qualifications" aria-selected="false" data-intake-tab="qualifications">Qualifications</button>
  <button type="button" role="tab" class="intake-review-tab" id="intake-tab-maq" aria-controls="intake-panel-maq" aria-selected="false" data-intake-tab="maq">MAQ assessment</button>
  <button type="button" role="tab" class="intake-review-tab" id="intake-tab-documents" aria-controls="intake-panel-documents" aria-selected="false" data-intake-tab="documents">Documents</button>
  <button type="button" role="tab" class="intake-review-tab" id="intake-tab-activity" aria-controls="intake-panel-activity" aria-selected="false" data-intake-tab="activity">Activity & history</button>
  <button type="button" role="tab" class="intake-review-tab" id="intake-tab-decision" aria-controls="intake-panel-decision" aria-selected="false" data-intake-tab="decision">Screening decision</button>
</div>
<div class="intake-review-content">
<div class="intake-review-panel" id="intake-panel-overview" role="tabpanel" aria-labelledby="intake-tab-overview" data-intake-panel="overview">
    <?= $feedbackHtml('overview') ?>
        <section class="intake-card">
            <div class="intake-card-header"><div><h2>Draft overview</h2><p>Review status, source details, and application contact information.</p></div></div>
            <div class="intake-overview-list">
                <div><span>Draft</span><strong>#<?= (int)$draft['id'] ?></strong></div>
                <div><span>Status</span><strong><?= $e($draft['status']) ?></strong></div>
                <div><span>Source message</span><strong>#<?= (int)$draft['message_id'] ?></strong></div>
                <div><span>Received</span><strong><?= $e($draft['received_at']) ?> UTC</strong></div>
                <div><span>Classification</span><strong><?= $e($draft['classification']) ?></strong></div>
                <div><span>Sender</span><strong><?= $e($draft['sender_email']) ?></strong></div>
            </div>
            <?php if($draft['last_error']):?><p class="intake-warning"><?= $e($draft['last_error']) ?></p><?php endif;?>
            <?php if(!$isLocked):?>
            <form method="post" class="intake-form intake-compact-form">
                <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>"><input type="hidden" name="action" value="update">
                <label class="intake-field"><span class="intake-label">Sender email</span><input name="sender_email" type="email" maxlength="320" value="<?= $e($feedbackTab==='overview' && $error && ($_POST['action']??'')==='update' ? ($_POST['sender_email']??'') : $draft['sender_email']) ?>"></label>
                <label class="intake-field"><span class="intake-label">Subject</span><input name="subject" maxlength="500" value="<?= $e($feedbackTab==='overview' && $error && ($_POST['action']??'')==='update' ? ($_POST['subject']??'') : $draft['subject']) ?>"></label>
                <div class="intake-form-actions"><button type="submit">Save review</button></div>
            </form>
            <?php endif;?>
        </section>

</div>
<div class="intake-review-panel" id="intake-panel-personnel" role="tabpanel" aria-labelledby="intake-tab-personnel" data-intake-panel="personnel">
    <?= $feedbackHtml('personnel') ?>
    <?php
    $applicantName=IntakeVerificationService::applicantName($profile);
    $displayApplicantName=$applicantName!==''?$applicantName:(string)($draft['sender_name']??'');
    ?>
    <?php if(!$isLocked):?>
    <form method="post" class="intake-form intake-profile-form" id="intake-profile-form">
        <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
        <input type="hidden" name="action" value="save_profile">
    <?php endif;?>
    <section class="intake-card intake-pis-card">
        <div class="intake-card-header">
            <div>
                <h2>Applicant PIS verification</h2>
                <p>Compare the extracted information against the applicant's documents. AI-extracted values are suggestions until reviewed by HR. The complete PIS is prepared as an Excel document after registration.</p>
            </div>
        </div>
        <?php if($failedAnalysisCount):?><p class="intake-info-note">Some document analysis failed. Missing values may become available after retrying extraction.</p><?php endif;?>
        <div class="intake-profile-grid">
        <?php foreach($reviewFields as $field):
            $max=IntakeVerificationService::FIELDS[$field];
            $rawValue=is_scalar($profile[$field]??null)?(string)$profile[$field]:'';
            $rawAiValue=is_scalar($aiProfile[$field]??null)?(string)$aiProfile[$field]:'';
            $value=IntakeVerificationService::formatPersonnelValue($field,$rawValue);
            $aiValue=IntakeVerificationService::formatPersonnelValue($field,$rawAiValue);
            if($value!=='' && $aiValue!=='' && $value===$aiValue){$origin='extracted';$originLabel='AI EXTRACTED';}
            elseif($aiValue!=='' ){$origin='edited';$originLabel='HR EDITED';}
            elseif($value!==''){$origin='entered';$originLabel='HR ENTERED';}
            else{$origin='missing';$originLabel=$autoAnalysisPending?'PENDING ANALYSIS':'NOT EXTRACTED';}
            $fieldLabel=$reviewLabels[$field]??ucwords(str_replace('_',' ',$field));
        ?>
            <?php if(!$isLocked):?>
            <label class="intake-field intake-pis-field">
                <span class="intake-label"><?= $e($fieldLabel) ?> <span class="intake-pis-indicator intake-pis-indicator--<?= $e($origin) ?>" data-intake-indicator="<?= $e($field) ?>"><?= $originLabel ?></span></span>
                <?php if ($choices = fhsPersonnelChoices($field)): ?>
                <select name="<?= $e($field) ?>"><?= fhsChoiceOptions(array_combine($choices,$choices),$value) ?></select>
                <?php else: ?>
                <input name="<?= $e($field) ?>" maxlength="<?= (int)$max ?>" value="<?= $e($value) ?>" <?= $field==='date_of_birth'?'type="date"':($field==='email'?'type="email"':(in_array($field,['phone','secondary_phone'],true)?'type="tel"':'type="text"')) ?> <?= $field==='date_of_birth'?'':($value===''?'placeholder="Not provided"':'') ?>>
                <?php endif; ?>
                <?php if($aiValue!=='' && $value!==$aiValue):?><small class="intake-field-note">Original AI extraction: <?= $e($rawAiValue) ?></small><?php endif;?>
            </label>
            <?php else:?>
            <div class="intake-readonly-item intake-pis-readonly">
                <span><?= $e($fieldLabel) ?> <span class="intake-pis-indicator intake-pis-indicator--<?= $e($origin) ?>"><?= $originLabel ?></span></span>
                <strong><?= $value!==''?$e($value):'Not provided' ?></strong>
            </div>
            <?php endif;?>
        <?php endforeach;?>
        </div>
    </section>
    <section class="intake-card intake-hr-review-card">
        <div class="intake-card-header">
            <div><h2>Application and HR review details</h2><p>Administrative screening details, separate from the Personnel Information Sheet.</p></div>
        </div>
        <?php if(!$isLocked):?>
        <div class="intake-profile-grid intake-profile-grid-meta">
            <label class="intake-field"><span class="intake-label">Applicant name</span><input type="text" value="<?= $e($displayApplicantName) ?>" data-intake-applicant-name data-existing-name="<?= $e($draft['sender_name']??'') ?>" readonly aria-describedby="intake-name-note"><small class="intake-field-note" id="intake-name-note">Automatically derived from the PIS first and last name.</small></label>
            <label class="intake-field"><span class="intake-label">Target position</span><select name="position_id"><option value="">Select position</option><?php foreach($positions as $pos):?><option value="<?= (int)$pos['id'] ?>" <?= (int)($renderPostedProfile?($_POST['position_id']??0):$draft['position_id'])===(int)$pos['id']?'selected':'' ?>><?= $e(($pos['department_name']??'').' — '.$pos['name']) ?></option><?php endforeach;?></select></label>
            <label class="intake-field"><span class="intake-label">Employment type</span><select name="employment_type"><option value="">Select</option><option value="full_time" <?= ($renderPostedProfile?($_POST['employment_type']??''):$draft['employment_type'])==='full_time'?'selected':'' ?>>Full-time</option><option value="part_time" <?= ($renderPostedProfile?($_POST['employment_type']??''):$draft['employment_type'])==='part_time'?'selected':'' ?>>Part-time</option></select></label>
            <label class="intake-field intake-field-span-2"><span class="intake-label">HR review notes</span><textarea name="review_notes" rows="4"><?= $e($renderPostedProfile?($_POST['review_notes']??''):$draft['review_notes']) ?></textarea></label>
        </div>
        <div class="intake-form-actions">
            <button type="submit">Save verified profile</button>
            <button type="submit" name="action" value="analyze">Analyze unprocessed documents</button>
            <button type="submit" name="action" value="reprocess">Retry failed analysis</button>
        </div>
        <?php else:?>
        <p class="intake-info-note">Verified profile locked after final decision. Applicant #<?= (int)$draft['official_applicant_id'] ?></p>
        <div class="intake-readonly-grid">
            <div class="intake-readonly-item"><span>Applicant name</span><strong><?= $e($displayApplicantName) ?></strong></div>
            <div class="intake-readonly-item"><span>Target position</span><strong><?php foreach($positions as $pos)if((int)$draft['position_id']===(int)$pos['id'])echo $e(($pos['department_name']??'').' — '.$pos['name']); ?></strong></div>
            <div class="intake-readonly-item"><span>Employment type</span><strong><?= $e(str_replace('_',' ',(string)($draft['employment_type']??''))) ?></strong></div>
            <div class="intake-readonly-item"><span>HR review notes</span><strong><?= $e($draft['review_notes']??'') ?></strong></div>
        </div>
        <?php endif;?>
    </section>
    <?php if(!$isLocked):?></form><?php endif;?>
</div>
<div class="intake-review-panel" id="intake-panel-qualifications" role="tabpanel" aria-labelledby="intake-tab-qualifications" data-intake-panel="qualifications">
    <?= $feedbackHtml('qualifications') ?>
        <?php
        // IntakeVerificationService already provides each qualification's source file_id.
        // Only stored PDFs belonging to the opened draft are offered for inline viewing.
        $intakeEvidenceFiles=[];$intakeEvidencePdfs=[];
        foreach($files as $sourceFile){
            if(($sourceFile['status']??'')!=='stored')continue;
            $sourceId=(int)$sourceFile['id'];
            $intakeEvidenceFiles[$sourceId]=$sourceFile;
            if(strtolower(pathinfo((string)$sourceFile['original_filename'],PATHINFO_EXTENSION))==='pdf'){
                $intakeEvidencePdfs[$sourceId]=$sourceFile;
            }
        }
        $initialSourceId=0;$otherSourceCount=0;
        foreach($qualifications as $qualification){
            $linkedId=(int)($qualification['file_id']??0);
            if(!isset($intakeEvidenceFiles[$linkedId])){$otherSourceCount++;continue;}
            if(!$initialSourceId)$initialSourceId=$linkedId;
        }
        if(!$initialSourceId && $intakeEvidenceFiles)$initialSourceId=(int)array_key_first($intakeEvidenceFiles);
        $initialSourceIsPdf=isset($intakeEvidencePdfs[$initialSourceId]);
        $initialSourceSelection=$initialSourceId?(string)$initialSourceId:($otherSourceCount?'other':'');
        ?>
        <section class="intake-card intake-evidence-workspace">
            <div class="intake-card-header">
                <div>
                    <h2>Extracted qualifications</h2>
                    <p>Extracted qualifications are saved automatically. Review the original documents, then confirm all qualifications together. Use Edit qualifications for corrections and Save all changes once.</p>
                </div>
            </div>
            <?php if(!$isLocked && $intakeEvidenceFiles): ?>
            <?php $manualFailed=$error!=='' && ($_POST['action']??'')==='qualification_manual'; ?>
            <details class="intake-manual-qualification" <?= $manualFailed?'open':'' ?>>
                <summary>Add qualification manually (AI unavailable)</summary>
                <form method="post" class="intake-form">
                    <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="qualification_manual">
                    <p>Use the original applicant document as evidence. Manual entries remain unconfirmed until HR reviews the qualifications and uses Confirm all qualifications.</p>
                    <div class="intake-qualification-grid">
                        <label class="intake-field"><span class="intake-label">Source document</span><select name="file_id" required><option value="">Select evidence</option><?php foreach($intakeEvidenceFiles as $sourceId=>$sourceFile):?><option value="<?= (int)$sourceId ?>" <?= $manualFailed && (int)($_POST['file_id']??0)===$sourceId?'selected':'' ?>><?= $e($sourceFile['original_filename']) ?></option><?php endforeach;?></select></label>
                        <label class="intake-field"><span class="intake-label">Category</span><select name="category" required><?php foreach(['education','license','certification','training','teaching_experience','industry_experience','research','other'] as $cat):?><option value="<?= $e($cat) ?>" <?= $manualFailed && ($_POST['category']??'')===$cat?'selected':'' ?>><?= $e(ucwords(str_replace('_',' ',$cat))) ?></option><?php endforeach;?></select></label>
                        <label class="intake-field"><span class="intake-label">Title</span><input name="title" maxlength="255" value="<?= $e($manualFailed?($_POST['title']??''):'') ?>" required></label>
                        <label class="intake-field"><span class="intake-label">Institution</span><input name="institution" maxlength="255" value="<?= $e($manualFailed?($_POST['institution']??''):'') ?>"></label>
                        <label class="intake-field intake-field-span-2"><span class="intake-label">Description (document facts only)</span><textarea name="description" rows="2" maxlength="5000"><?= $e($manualFailed?($_POST['description']??''):'') ?></textarea></label>
                    </div>
                    <div class="intake-form-actions"><button type="submit">Save manual qualification</button></div>
                </form>
            </details>
            <?php endif; ?>
            <div class="intake-evidence-layout" data-intake-evidence data-draft-id="<?= (int)$id ?>">
                <aside class="intake-evidence-pane" aria-label="Original applicant document">
                    <div class="intake-evidence-pane-header">
                        <h3>Original document</h3>
                        <p>Select a document to view only its extracted qualifications.</p>
                    </div>
                    <label class="intake-field intake-evidence-selector">
                        <span class="intake-label">Source document</span>
                        <select data-evidence-select aria-label="Choose a source document">
                            <option value="" <?= $initialSourceSelection===''?'selected':'' ?>>Choose a document</option>
                            <?php foreach($intakeEvidenceFiles as $sourceId=>$sourceFile):?>
                                <option value="<?= (int)$sourceId ?>" data-evidence-pdf="<?= isset($intakeEvidencePdfs[$sourceId])?'1':'0' ?>" <?= $sourceId===$initialSourceId?'selected':'' ?>><?= $e($sourceFile['original_filename']) ?></option>
                            <?php endforeach;?>
                            <?php if($otherSourceCount):?><option value="other" <?= $initialSourceSelection==='other'?'selected':'' ?>>Other / unavailable sources (<?= (int)$otherSourceCount ?>)</option><?php endif;?>
                        </select>
                    </label>
                    <p class="intake-evidence-count" data-evidence-count role="status" aria-live="polite"></p>
                    <div class="intake-evidence-viewer-toolbar">
                        <span data-evidence-status aria-live="polite"><?= $initialSourceId ? $e($intakeEvidenceFiles[$initialSourceId]['original_filename']) : 'No document selected' ?></span>
                        <a data-evidence-open href="<?= $initialSourceId ? 'download.php?draft='.(int)$id.'&amp;file='.$initialSourceId.'&amp;mode=view' : '#' ?>" target="_blank" rel="noopener noreferrer" <?= $initialSourceId?'':'hidden' ?>>Open original</a>
                    </div>
                    <div class="intake-evidence-preview">
                        <iframe data-evidence-frame title="Applicant supporting document PDF" loading="lazy" <?= $initialSourceIsPdf ? 'src="download.php?draft='.(int)$id.'&amp;file='.$initialSourceId.'&amp;mode=embed" data-current-file="'.$initialSourceId.'"' : 'hidden' ?>></iframe>
                        <p data-evidence-message class="intake-evidence-message" <?= $initialSourceIsPdf?'hidden':'' ?>>Select a source document to review its evidence.</p>
                    </div>
                    <p class="intake-evidence-footnote">The source link is read-only. Switching documents does not change or re-extract any saved qualifications.</p>
                </aside>
                <div class="intake-evidence-qualifications">
                    <form method="post" class="intake-qualifications-bulk-form" data-qualification-bulk data-qualification-restore-edit="<?= $error!=='' && ($_POST['action']??'')==='qualifications_bulk'?'1':'0' ?>">
                        <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                        <input type="hidden" name="action" value="qualifications_bulk">
                    <?php if($qualifications):
                        $confirmedQualificationCount=count(array_filter($qualifications,static fn($item)=>!empty($item['verified'])));
                        $qualificationCount=count($qualifications);
                        $allQualificationsConfirmed=$confirmedQualificationCount===$qualificationCount;
                        $attemptedConfirmation=($error!=='' && ($_POST['action']??'')==='qualifications_bulk')?(string)($_POST['verification_mode']??'keep'):'keep';
                        $displayConfirmed=$attemptedConfirmation==='confirm_all'?true:($attemptedConfirmation==='clear_all'?false:$allQualificationsConfirmed);
                    ?>
                    <div class="intake-qualification-confirm-all">
                        <input type="hidden" name="verification_mode" value="<?= $e($attemptedConfirmation) ?>" data-qualification-verification-mode>
                        <label class="intake-confirm-toggle">
                            <input type="checkbox" name="confirm_all" value="1" data-qualification-confirm-all data-partially-confirmed="<?= $attemptedConfirmation==='keep' && $confirmedQualificationCount>0&&!$allQualificationsConfirmed?'1':'0' ?>" <?= $displayConfirmed?'checked':'' ?> <?= $isLocked?'disabled':'' ?>>
                            <span>Confirm all qualifications</span>
                        </label>
                        <p data-qualification-confirm-status><?= (int)$confirmedQualificationCount ?> of <?= (int)$qualificationCount ?> qualifications currently confirmed. Review all supporting documents before confirming; this applies to every qualification, including those under other source documents.</p>
                    </div>
                    <?php endif; ?>
                    <?php if(!$qualifications):?><p class="intake-empty">No qualifications extracted yet. Run document analysis first.</p><?php endif;?>
                    <p class="intake-empty" data-evidence-empty hidden>No extracted qualifications are linked to this document.</p>
                    <div class="intake-qualification-stack">
            <?php foreach($qualifications as $q):
                $sourceId=(int)($q['file_id']??0);
                $sourceAvailable=isset($intakeEvidenceFiles[$sourceId]);
                $sourcePdf=isset($intakeEvidencePdfs[$sourceId]);
            ?>
                <article class="intake-qualification-card" data-evidence-qualification data-evidence-file="<?= $sourceId ?>" data-evidence-available="<?= $sourceAvailable?'1':'0' ?>" data-evidence-pdf="<?= $sourcePdf?'1':'0' ?>">
                    <div class="intake-qualification-header">
                        <div>
                            <span class="intake-pill"><?= $e(ucwords(str_replace('_',' ',$q['category'] ?: 'other'))) ?></span>
                            <h3><?= $e($q['title'] ?: 'Untitled qualification') ?></h3>
                            <p>Evidence: <?= $e($q['original_filename']??'Manual entry') ?><?= ($q['entry_source']??'ai')==='manual'?' (HR manual entry)':'' ?></p>
                        </div>
                    </div>
                    <div class="intake-qualification-grid">
                        <label class="intake-field"><span class="intake-label">Category</span><select name="qualifications[<?= (int)$q['id'] ?>][category]" data-qualification-edit-field disabled><?php foreach(['education','license','certification','training','teaching_experience','industry_experience','research','other'] as $cat):?><option value="<?= $e($cat) ?>" <?= $q['category']===$cat?'selected':'' ?>><?= $e(ucwords(str_replace('_',' ',$cat))) ?></option><?php endforeach;?></select></label>
                        <label class="intake-field"><span class="intake-label">Title</span><input name="qualifications[<?= (int)$q['id'] ?>][title]" value="<?= $e($q['title']) ?>" maxlength="255" data-qualification-edit-field readonly></label>
                        <label class="intake-field"><span class="intake-label">Institution</span><input name="qualifications[<?= (int)$q['id'] ?>][institution]" value="<?= $e($q['institution']) ?>" maxlength="255" data-qualification-edit-field readonly></label>
                        <label class="intake-field intake-field-span-2"><span class="intake-label">Description</span><textarea name="qualifications[<?= (int)$q['id'] ?>][description]" rows="3" maxlength="5000" data-qualification-edit-field readonly><?= $e($q['description']) ?></textarea></label>
                    </div>
                </article>
            <?php endforeach;?>
                    </div>
                    <?php if(!$isLocked && $qualifications): ?>
                        <div class="intake-qualification-bulk-actions">
                            <span class="intake-qualification-save-note" data-qualification-edit-status>Qualifications are saved. Review supporting documents, use Confirm all qualifications when ready, then save all changes.</span>
                            <div class="intake-qualification-bulk-buttons">
                                <button type="button" class="intake-button-secondary" data-qualification-edit>Edit qualifications</button>
                                <button type="submit" data-qualification-save>Save all changes</button>
                            </div>
                        </div>
                    <?php endif; ?>
                    </form>
                </div>
            </div>
        </section>
</div>
<div class="intake-review-panel" id="intake-panel-maq" role="tabpanel" aria-labelledby="intake-tab-maq" data-intake-panel="maq">
    <?= $feedbackHtml('maq') ?>
        <section class="intake-card intake-maq-card" aria-labelledby="intake-maq-heading">
            <div class="intake-card-header"><div><h2 id="intake-maq-heading">MAQ qualification assessment</h2><p>Advisory preview using the saved target position and HR-confirmed qualifications only.</p></div></div>
            <?php if($maqPreview && isset($maqPreview['error'])): ?>
                <p class="intake-warning"><?= $e($maqPreview['error']) ?></p>
            <?php elseif($maqPreview): ?>
                <div class="intake-maq-preview-label"><span class="intake-maq-tag intake-maq-tag-info">Advisory preview only</span><span class="intake-maq-version">Active MAQ: <?= $e($maqPreview['version_name']) ?></span></div>
                <?php if(!empty($maqPreview['maq_version_id'])): ?>
                <?php
                $maqRefQuery = ['version_id' => (int)$maqPreview['maq_version_id'], 'from' => 'intake', 'intake_id' => (int)$id];
                $maqSourceFile = $_GET['source_file'] ?? null;
                if (is_string($maqSourceFile) && preg_match('/\A(?:[1-9][0-9]*|other)\z/', $maqSourceFile)) {
                    $maqRefQuery['source_file'] = $maqSourceFile;
                }
                ?>
                <a class="maq-reference-link" href="<?= $e(BASE_URL) ?>/modules/module4-assessment/maq-reference.php?<?= $e(http_build_query($maqRefQuery, '', '&', PHP_QUERY_RFC3986)) ?>" target="_blank" rel="noopener noreferrer">&#128196; View MAQ reference &nearr;</a>
                <?php endif; ?>
                <div class="intake-maq-summary-grid intake-maq-summary-enhanced">
                    <div class="intake-maq-stat"><span>Matched subjects</span><strong><?= (int)$maqPreview['matched_count'] ?> / <?= (int)$maqPreview['required_count'] ?></strong></div>
                    <div class="intake-maq-stat"><span>Missing requirements</span><strong><?= count($missingRows) ?></strong></div>
                    <div class="intake-maq-stat"><span>HR-confirmed qualifications</span><strong><?= (int)$maqPreview['confirmed_qualifications'] ?></strong></div>
                </div>
                <?php if(!$maqPreview['confirmed_qualifications']): ?><p class="intake-warning">No qualifications have been confirmed by HR yet. Confirm and save evidence in Qualifications, then refresh to reassess.</p><?php endif; ?>
                <div class="intake-maq-panels">
                    <div class="intake-maq-panel">
                        <div class="intake-maq-panel-header"><h3>Matched requirements</h3><span><?= count($matchedRows) ?> matched</span></div>
                        <?php if(!$matchedRows):?><p class="intake-empty">No matched MAQ subject requirements found yet.</p><?php else: foreach($matchedRows as $r):?><div class="intake-maq-item"><strong><?= $e($r['subject']) ?></strong><p><?= $e($r['notes']) ?></p></div><?php endforeach; endif;?>
                    </div>
                    <div class="intake-maq-panel">
                        <div class="intake-maq-panel-header"><h3>Missing / gaps</h3><span><?= count($missingRows) ?> missing</span></div>
                        <?php if(!$missingRows):?><p class="intake-empty">No missing subject requirements identified from the current confirmed evidence.</p><?php else: foreach($missingRows as $r):?><div class="intake-maq-item"><strong><?= $e($r['subject']) ?></strong><p><?= $e($r['notes']) ?></p></div><?php endforeach; endif;?>
                    </div>
                </div>
                <section class="intake-maq-requirements" aria-labelledby="intake-maq-requirements-heading">
                    <div class="intake-maq-requirements-heading"><h3 id="intake-maq-requirements-heading">MAQ Requirement Structure</h3><p>Qualification options and groups are alternatives. Applicants do not need every listed qualification. Expand a subject to review supporting evidence, accepted alternatives and eligibility requirements.</p></div>
                    <?php foreach(($maqPreview['results']??[]) as $r): $structure=(array)($r['requirement_structure']??[]);$isMatch=($r['status']??'')==='matched'; ?>
                    <details class="intake-maq-subject" <?= count($maqPreview['results']??[])===1?'open':'' ?>>
                        <summary><span class="intake-maq-subject-title"><?= $e($r['subject']) ?></span><span class="intake-maq-tag <?= $isMatch?'intake-maq-tag-success':'intake-maq-tag-warning' ?>"><?= $isMatch?'Subject satisfied':'Not fully evidenced' ?></span><span class="intake-maq-expand-label">Details</span></summary>
                        <div class="intake-maq-subject-body">
                            <p class="intake-maq-subject-note"><?= $e($r['notes']??'') ?></p>
                            <?php if(!empty($structure['qualification_groups'])): ?>
                            <h4>Qualification groups / accepted alternatives</h4>
                            <div class="intake-maq-group-list">
                                <?php foreach($structure['qualification_groups'] as $group): ?>
                                <div class="intake-maq-group">
                                    <div class="intake-maq-group-head"><strong><?= $e($group['group_name']??'') ?></strong><?php if(!empty($group['group_code'])):?><small>(<?= $e($group['group_code']) ?>)</small><?php endif; ?><span class="intake-maq-tag <?= !empty($group['matched'])?'intake-maq-tag-success':'intake-maq-tag-muted' ?>"><?= !empty($group['matched'])?'Group satisfied':'Alternative group' ?></span></div>
                                    <ul class="intake-maq-options">
                                        <?php foreach(($group['options']??[]) as $option): ?>
                                        <li><div><span><?= $e($option['qualification_name']??'') ?></span><span class="intake-maq-tag <?= !empty($option['matched'])?'intake-maq-tag-success':'intake-maq-tag-muted' ?>"><?= !empty($option['matched'])?'Evidence matched':'Accepted alternative' ?></span></div><?php if(!empty($option['matched'])&&!empty($option['evidence'])):?><p>Evidence: <?= $e($option['evidence']) ?></p><?php endif; ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php else: ?><p class="intake-empty">No structured qualification groups available for this subject.</p><?php endif; ?>
                            <?php if(!empty($structure['eligibility_requirements'])): ?>
                            <h4>Eligibility / requirement context</h4>
                            <ul class="intake-maq-eligibility">
                                <?php foreach($structure['eligibility_requirements'] as $req): ?>
                                <li><span class="intake-maq-tag <?= ($req['requirement_type']??'')==='required'?'intake-maq-tag-warning':'intake-maq-tag-muted' ?>"><?= $e(ucfirst((string)($req['requirement_type']??'required'))) ?></span><span><?= $e($req['requirement']??'') ?></span><span class="intake-maq-tag <?= !empty($req['matched'])?'intake-maq-tag-success':'intake-maq-tag-muted' ?>"><?= !empty($req['matched'])?'Evidenced':'Not evidenced' ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                        </div>
                    </details>
                    <?php endforeach; ?>
                </section>
                <p class="intake-maq-note">Missing evidence is not proof that an applicant is unqualified. HR may request documents or continue reviewing; this preview never automatically declines an application.</p>
            <?php else: ?>
                <p class="intake-empty">Select and save an intended position first.</p>
            <?php endif; ?>
        </section>
        <div class="intake-step-actions"><button type="button" class="intake-step-continue" data-intake-continue="documents">Continue to Documents &rarr;</button></div>
</div>
<div class="intake-review-panel" id="intake-panel-documents" role="tabpanel" aria-labelledby="intake-tab-documents" data-intake-panel="documents">
    <?= $feedbackHtml('documents') ?>
        <section class="intake-card">
            <div class="intake-card-header">
                <div>
                    <h2>Attachments</h2>
                    <p>Imported applicant files, document typing, verification status, and secure viewing/downloading. Successfully analyzed Outlook documents are automatically marked Verified; HR must still confirm extracted qualifications and manually review requested replacements.</p>
                </div>
                <?php if(!$isLocked):?>
                    <div class="intake-attachment-actions">
                        <button type="button" data-intake-retry-ai
                                data-retry-files="<?= $e(implode(',',array_map(static fn($f)=>(int)$f['id'],$retryableAiFiles))) ?>"
                                <?= !$retryableAiFiles?'disabled title="No failed AI analyses to retry"':'' ?>>
                            Retry failed AI analysis (<?= count($retryableAiFiles) ?>)
                        </button>
                        <form method="post"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>"><button type="submit" name="action" value="import" class="intake-secondary-button">Import missing attachments</button></form>
                    </div>
                <?php endif;?>
            </div>
            <?php if(!$files):?><p class="intake-empty">No attachments imported yet. The message may not contain attachments.</p><?php else:?>
            <div class="intake-table intake-documents-table">
                <table>
                    <thead><tr><th>Original filename</th><th>Size</th><th>Status</th><th>Analysis / review</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php foreach($files as $f):
                        $fileId=(int)$f['id'];
                        $fileName=(string)$f['original_filename'];
                        $fileStatus=(string)($f['status']??'pending');
                        $analysisStatus=(string)($f['extraction_status']??'pending');
                        $verificationStatus=($f['verification_status']??'unverified')==='verified'?'verified':'unverified';
                        $documentType=(string)($f['document_type']??'other');
                        $failedFileReview=$error!=='' && ($_POST['action']??'')==='file_review' && (int)($_POST['file_id']??0)===$fileId;
                        $selectedDocumentType=$failedFileReview?(string)($_POST['document_type']??$documentType):$documentType;
                        $selectedVerificationStatus=$failedFileReview?(string)($_POST['verification_status']??$verificationStatus):$verificationStatus;
                        $analysisTone=$analysisStatus==='completed'?'positive':($analysisStatus==='failed'?'negative':'neutral');
                        $verificationTone=$verificationStatus==='verified'?'positive':'pending';
                        $documentReviewForm='intake-document-form-'.$fileId;
                        $documentDetailsId='intake-document-details-'.$fileId;
                        $canView=$fileStatus==='stored' && in_array(strtolower(pathinfo($fileName,PATHINFO_EXTENSION)),['pdf','jpg','jpeg','png'],true);
                    ?>
                    <tr class="intake-document-summary-row" data-intake-document-row>
                        <td>
                            <button type="button" class="intake-document-toggle" data-intake-document-toggle
                                    data-intake-document-name="<?= $e($fileName) ?>"
                                    aria-controls="<?= $documentDetailsId ?>" aria-expanded="false"
                                    aria-label="Show review details for <?= $e($fileName) ?>"
                                    data-intake-document-default-open="<?= (($_POST['action']??'')==='file_review' && (int)($_POST['file_id']??0)===$fileId)?'1':'0' ?>">
                                <span class="intake-document-chevron" aria-hidden="true"></span>
                                <span class="intake-document-filename"><?= $e($fileName) ?></span>
                            </button>
                        </td>
                        <td class="intake-document-size"><?= number_format((int)($f['bytes']??0)) ?> bytes</td>
                        <td><span class="intake-document-badge <?= $fileStatus==='stored'?'intake-document-badge--positive':'intake-document-badge--neutral' ?>"><?= $e(ucwords(str_replace('_',' ',$fileStatus))) ?></span></td>
                        <td>
                            <div class="intake-document-summary-badges">
                                <span class="intake-document-badge intake-document-badge--type"><?= $e(ucwords(str_replace('_',' ',$documentType))) ?></span>
                                <span class="intake-document-badge intake-document-badge--<?= $analysisTone ?>"><?= $e(ucwords(str_replace('_',' ',$analysisStatus))) ?></span>
                                <span class="intake-document-badge intake-document-badge--<?= $verificationTone ?>"><?= $e(ucwords(str_replace('_',' ',$verificationStatus))) ?></span>
                            </div>
                        </td>
                        <td>
                            <?php if($fileStatus==='stored'): ?>
                            <div class="intake-document-links">
                                <?php if($canView):?><a href="download.php?draft=<?= (int)$id ?>&amp;file=<?= $fileId ?>&amp;mode=view" target="_blank" rel="noopener noreferrer">View</a><?php endif;?>
                                <a href="download.php?draft=<?= (int)$id ?>&amp;file=<?= $fileId ?>">Download</a>
                            </div>
                            <?php else: ?><span class="intake-document-unavailable">Not available</span><?php endif; ?>
                        </td>
                    </tr>
                    <tr id="<?= $documentDetailsId ?>" class="intake-document-details-row" data-intake-document-detail hidden>
                        <td colspan="4">
                            <div class="intake-document-details-content">
                                <strong class="intake-document-details-heading">Document review details</strong>
                                <?php if(!$isLocked): ?>
                                    <form id="<?= $documentReviewForm ?>" method="post" class="intake-document-review-form">
                                        <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
                                        <input type="hidden" name="file_id" value="<?= $fileId ?>">
                                        <label class="intake-field"><span class="intake-label">Document type</span>
                                            <select name="document_type"><?php foreach(['resume','tor','license','certificate','diploma','other'] as $type):?><option value="<?= $e($type) ?>" <?= $selectedDocumentType===$type?'selected':'' ?>><?= $e(ucwords($type)) ?></option><?php endforeach;?></select>
                                        </label>
                                        <label class="intake-field"><span class="intake-label">Verification status</span>
                                            <select name="verification_status"><?php foreach(['unverified','verified'] as $vs):?><option value="<?= $e($vs) ?>" <?= $selectedVerificationStatus===$vs?'selected':'' ?>><?= $e(ucwords($vs)) ?></option><?php endforeach;?></select>
                                        </label>
                                    </form>
                                <?php else: ?>
                                    <div class="intake-document-readonly-fields">
                                        <div><span>Document type</span><strong><?= $e(ucwords(str_replace('_',' ',$documentType))) ?></strong></div>
                                        <div><span>Verification status</span><strong><?= $e(ucwords(str_replace('_',' ',$verificationStatus))) ?></strong></div>
                                    </div>
                                <?php endif; ?>
                                <?php if(!empty($f['error_message'])):?><p class="intake-file-error">Attachment issue: <?= $e($f['error_message']) ?></p><?php endif;?>
                                <?php if(!empty($f['extraction_error'])):?><p class="intake-file-error">Analysis issue: <?= $e($f['extraction_error']) ?></p><?php endif;?>
                            </div>
                        </td>
                        <td class="intake-document-save-cell">
                            <?php if(!$isLocked): ?><button type="submit" name="action" value="file_review" form="<?= $documentReviewForm ?>">Save</button><?php else: ?><span class="intake-document-unavailable">Read only</span><?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div><?php endif;?>
        </section>
        <?php
        $documentRequestScope='intake';$documentRequestScopeId=(int)$id;
        $documentRequestFiles=$files;$documentRequestCanEdit=!$isLocked;
        include __DIR__.'/../modules/module3-credentials/document-request-panel.php';
        $archivedIntakeFiles=$intake->archivedFiles((int)$id);
        ?>
        <?php if($archivedIntakeFiles): ?>
        <details class="document-request-archive"><summary>Archived / replaced attachments (<?= count($archivedIntakeFiles) ?>)</summary><ul>
        <?php foreach($archivedIntakeFiles as $af): ?><li><?= $e($af['original_filename']) ?> — <?= $e($af['archived_at']) ?> · <a href="download.php?draft=<?= (int)$id ?>&amp;file=<?= (int)$af['id'] ?>">Download original</a></li><?php endforeach; ?>
        </ul></details>
        <?php endif; ?>
        <section class="intake-card">
            <div class="intake-card-header"><div><h2>Original email body</h2><p>Message body preserved for context during HR review.</p></div></div>
            <pre class="intake-body"><?= $e($draft['body_text']) ?></pre>
        </section>
        <div class="intake-step-actions">
            <?php if($pendingDocumentCount): ?><p class="intake-step-warning"><?= (int)$pendingDocumentCount ?> attachment(s) are still unverified or unavailable. Review them before continuing where possible.</p><?php endif; ?>
            <button type="button" class="intake-step-continue" data-intake-continue="activity" data-intake-pending-documents="<?= (int)$pendingDocumentCount ?>">Continue to Activity &amp; history &rarr;</button>
        </div>
</div>
<div class="intake-review-panel" id="intake-panel-activity" role="tabpanel" aria-labelledby="intake-tab-activity" data-intake-panel="activity">
    <?= $feedbackHtml('activity') ?>
        <section class="intake-card">
            <div class="intake-card-header"><div><h2>Activity</h2><p>Audit trail of intake actions, verification updates, and final decisions.</p></div></div>
            <?php if(!$history):?><p class="intake-empty">No activity recorded yet.</p><?php else:?><div class="intake-timeline"><?php foreach($history as $h):?><div class="intake-timeline-item"><span class="intake-timeline-time"><?= $e($h['created_at']) ?></span><strong><?= $e($activityLabel((string)$h['action'])) ?></strong><p><?= $e($activityDetail((string)$h['action'],(string)$h['detail'])) ?></p></div><?php endforeach;?></div><?php endif;?>
        </section>
        <div class="intake-step-actions"><button type="button" class="intake-step-continue" data-intake-continue="decision">Continue to Screening decision &rarr;</button></div>
</div>
<div class="intake-review-panel" id="intake-panel-decision" role="tabpanel" aria-labelledby="intake-tab-decision" data-intake-panel="decision">
    <?= $feedbackHtml('decision') ?>
 <section class="intake-card">
  <div class="intake-card-header"><div><h2>HR screening decision &amp; automatic notification</h2>
   <p>Final step after reviewing personnel information, qualifications, MAQ, documents, and activity. Your authorized decision updates the intake and sends its active official template via the connected Outlook mailbox.</p></div></div>
  <?php if($finalDecisionAction): ?>
    <p class="intake-info-note">Screening is finalized. This intake is read-only; a screening decision cannot be submitted or changed again.</p>
    <div class="intake-decision-summary" aria-label="Recorded screening outcome">
      <div><span>HR screening decision</span><strong><?= $e(['approve'=>'Registered for recruitment','reserve'=>'Reserved — position filled','decline'=>'Declined screening'][$finalDecisionAction]) ?></strong></div>
      <div><span>Authorized by</span><strong><?= $e(trim((string)($decisionAudit['reviewer']??'')) ?: ($decisionAudit['username']??('HR user #'.(int)$draft['reviewed_by']))) ?></strong></div>
      <div><span>Decision recorded</span><strong><?= $e($decisionAudit['created_at']??'Not recorded') ?></strong></div>
      <div><span>Notification</span><strong><?= $e($decisionMessage ? (['sent_to_graph'=>'Accepted by Microsoft Graph','prepared'=>'Prepared — not yet sent','sending'=>'Sending — verify status','uncertain'=>'Uncertain — verify before retry','failed'=>'Failed — review required'][$decisionMessage['state']]??$decisionMessage['state']) : ($decisionIntent?'Pending preparation':'Not recorded from intake')) ?></strong></div>
    </div>
    <?php if(trim((string)($draft['decision_reason']??''))!==''): ?><p class="intake-info-note"><strong>HR remarks:</strong> <?= $e($draft['decision_reason']) ?></p><?php endif; ?>
    <?php if($finalDecisionAction==='approve'): ?><p class="intake-info-note">Official applicant #<?= (int)$draft['official_applicant_id'] ?> registered. Examination and itinerary confirmation still depend on the applicant accepting the invitation.</p><?php endif; ?>
  <?php if($finalDecisionAction==='reserve'): ?><p class="intake-info-note">Intake evidence retained without creating an official applicant or an examination schedule.</p><?php endif; ?>
    <?php if($decisionMessage): ?>
      <div class="intake-automation-state"><strong>Notification #<?= (int)$decisionMessage['id'] ?></strong><span>Recipient: <?= $e($decisionMessage['recipient']) ?></span><?php if($decisionMessage['sent_at']): ?><span>Outlook accepted at: <?= $e($decisionMessage['sent_at']) ?></span><?php endif; ?></div>
      <?php if($decisionMessage['state']==='prepared'): ?>
        <p class="intake-warning">The decision is saved, but the original notification is still prepared and unsent. Only this existing notification can be completed.</p>
        <form method="post" class="intake-form intake-compact-form"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>"><div class="intake-form-actions"><button name="action" value="retry_notification">Send pending notification</button></div></form>
      <?php elseif(in_array($decisionMessage['state'],['sending','uncertain','failed'],true)): ?>
        <p class="intake-warning">Notification delivery is uncertain. Check Communications and Outlook Sent Items before any separately authorized retry. This original message cannot be sent twice automatically.</p>
      <?php endif; ?>
    <?php elseif($decisionIntent): ?>
      <p class="intake-warning">The finalized decision has a recorded automatic-notification request, but email preparation did not complete. The original invitation details will be reused; registration and screening cannot be repeated.</p>
      <form method="post" class="intake-form intake-compact-form"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>"><div class="intake-form-actions"><button name="action" value="retry_notification">Recover pending notification</button></div></form>
    <?php else: ?>
      <p class="intake-info-note">No automated intake notification is recorded for this decision. It may have been finalized before the automation revision. Review Communications history for earlier correspondence; there is no new invitation action here.</p>
    <?php endif; ?>
  <?php elseif($isLocked): ?>
    <p class="intake-info-note">Decision: <?= $e($draft['status']) ?>. This intake is locked; no hiring registration will be created.</p>
  <?php else: ?>
    <p class="intake-info-note">Select the exact position and employment type in Personnel information first. Verify the current vacancy and subject requirements. MAQ remains an advisory assessment; HR authorizes the outcome.</p>
    <div class="intake-decision-selection" data-intake-decision-selection role="status" aria-live="polite" hidden>
      <span data-intake-decision-selection-text></span>
      <button type="button" class="intake-decision-change" data-intake-decision-change>Change decision</button>
    </div>
    <div class="intake-decision-options" data-intake-decision-options>
      <form method="post" class="intake-decision-choice intake-decision-form" data-intake-decision="approve"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
        <h3>Register &amp; invite</h3><p>Register the applicant, create the hiring process and PIS, and send the official one-day recruitment invitation. The applicant's reply is still required to confirm the itinerary.</p>
        <p class="intake-template-note"><?= $decisionTemplates['approve']?'Template: '.$e($decisionTemplates['approve']['name']):'No active recruitment invitation template. Activate one in Templates.' ?></p>
        <div class="intake-decision-fields"><input type="datetime-local" data-schedule-picker data-schedule-hide-help data-schedule-stage="hr_examination" name="proposed_exam_at" aria-label="Proposed examination date and start time" value="<?= $e($_POST['proposed_exam_at']??'') ?>" required><label class="intake-field"><span class="intake-label">Venue</span><input name="proposed_venue" maxlength="255" value="<?= $e($_POST['proposed_venue']??'HR Room') ?>" required></label></div>
        <button name="action" value="approve" <?= (!$decisionTemplates['approve']||$eligibilityMessage)?'disabled':'' ?>>Register applicant &amp; send invitation</button>
      </form>
      <form method="post" class="intake-decision-choice intake-decision-form" data-intake-decision="reserve"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
        <h3>Reserve — position filled</h3><p>Keep the intake and supporting evidence without registering or scheduling the applicant. Send the position-filled notification.</p>
        <p class="intake-template-note"><?= $decisionTemplates['reserve']?'Template: '.$e($decisionTemplates['reserve']['name']):'No active position-filled template. Activate one in Templates.' ?></p>
        <label class="intake-field"><span class="intake-label">Position-filled reason (HR record)</span><textarea name="decision_reason" rows="3" required><?= $e(($_POST['action']??'')==='reserve'?($_POST['decision_reason']??''):'') ?></textarea></label>
        <button name="action" value="reserve" <?= !$decisionTemplates['reserve']?'disabled':'' ?>>Reserve &amp; send notice</button>
      </form>
      <form method="post" class="intake-decision-choice intake-decision-form" data-intake-decision="decline"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
        <h3>Decline screening</h3><p>Record the screening rejection without creating an applicant or examination. Send the activated screening outcome template.</p>
        <p class="intake-template-note"><?= $decisionTemplates['decline']?'Template: '.$e($decisionTemplates['decline']['name']):'No active screening-decline template. Restore/activate the institutional template or create one in Templates.' ?></p>
        <label class="intake-field"><span class="intake-label">Reason for Rejection (HR record)</span><textarea name="decision_reason" rows="3" required><?= $e(($_POST['action']??'')==='decline'?($_POST['decision_reason']??''):'') ?></textarea></label>
        <button name="action" value="decline" <?= !$decisionTemplates['decline']?'disabled':'' ?>>Decline &amp; send outcome</button>
      </form>
    </div>
  <?php endif; ?>
  <p class="intake-decision-help"><a href="<?= $e(BASE_URL) ?>/communications/index.php?<?= $finalDecisionAction==='approve' && !empty($draft['official_applicant_id'])?'applicant='.(int)$draft['official_applicant_id']:'intake='.(int)$draft['id'] ?>&amp;view=outgoing">View outgoing history</a> · <a href="<?= $e(BASE_URL) ?>/communications/templates.php">Manage official templates</a><?php if($finalDecisionAction==='approve'): ?> · <a href="<?= $e(BASE_URL) ?>/intake/index.php?queue=invitations">Invitation follow-ups</a><?php endif; ?></p>
 </section>
</div>
</div>
<?php else:
// Keep the same backend queues; the page merely presents them in one workspace.
$invitationAttention=InvitationActionService::attentionCount($invitationRows);
$queueNames=['applications','invitations','unclassified'];
$requestedQueue=(string)($_GET['queue']??'');
$postedAction=(string)($_POST['action']??'');
if(in_array($requestedQueue,$queueNames,true))$activeQueue=$requestedQueue;
elseif(str_starts_with($postedAction,'invitation_'))$activeQueue='invitations';
elseif($postedAction==='exclude_message')$activeQueue='unclassified';
elseif(in_array($postedAction,['classify','scan','sync'],true))$activeQueue='applications';
else $activeQueue='applications';
?>
<section class="intake-queue-workspace" data-intake-queue-workspace data-invitation-attention="<?= $invitationAttention ?>"
 data-intake-queue-endpoint="<?= $e(BASE_URL) ?>/intake/queue-refresh.php" data-intake-latest-draft-id="<?= (int)$latestDraftId ?>" aria-label="Applicant Intake workspace">
 <div class="intake-queue-heading">
  <div><h2>Intake workspace</h2><p>Review applications, follow up on recruitment invitations, and classify unmatched correspondence in one place.</p></div>
  <details class="intake-mailbox-tools">
   <summary>Mailbox Tools</summary>
   <div class="intake-mailbox-body">
    <p>Sync checks the newest Outlook messages. Scan reviews up to 300 cached messages per run. Tracked invitation replies stay in correspondence history.</p>
    <form method="post" class="intake-actions">
     <input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>">
     <button name="action" value="sync">Sync Outlook &amp; detect applications</button>
     <button name="action" value="scan" class="intake-secondary-button">Scan cached emails</button>
    </form>
   </div>
  </details>
 </div>
 <div class="intake-queue-summary" aria-label="Intake overview">
  <div class="intake-summary-stat"><span>Applications needing review</span><strong data-intake-count="needs_review"><?= (int)($queueStats['needs_review']??0) ?></strong></div>
  <div class="intake-summary-stat"><span>Invitation follow-ups</span><strong><?= $invitationAttention ?></strong></div>
  <div class="intake-summary-stat"><span>Processed applications</span><strong data-intake-count="processed"><?= (int)($queueStats['processed']??0) ?></strong></div>
 </div>
 <nav class="intake-queue-tabs" role="tablist" aria-label="Intake queues">
  <a href="?queue=applications" role="tab" id="intake-queue-tab-applications" aria-controls="intake-queue-panel-applications" aria-selected="<?= $activeQueue==='applications'?'true':'false' ?>" tabindex="<?= $activeQueue==='applications'?'0':'-1' ?>" data-intake-queue-tab="applications">Applications <span data-intake-count="application_tab"><?= (int)($queueStats['needs_review']??0) ?> to review</span></a>
  <a href="?queue=invitations" role="tab" id="intake-queue-tab-invitations" aria-controls="intake-queue-panel-invitations" aria-selected="<?= $activeQueue==='invitations'?'true':'false' ?>" tabindex="<?= $activeQueue==='invitations'?'0':'-1' ?>" data-intake-queue-tab="invitations">Invitations <span><?= count($invitationRows) ?></span></a>
  <a href="?queue=unclassified" role="tab" id="intake-queue-tab-unclassified" aria-controls="intake-queue-panel-unclassified" aria-selected="<?= $activeQueue==='unclassified'?'true':'false' ?>" tabindex="<?= $activeQueue==='unclassified'?'0':'-1' ?>" data-intake-queue-tab="unclassified">Unclassified <span><?= count($unknown) ?></span></a>
 </nav>
 <div class="intake-queue-body">
  <section class="intake-queue-panel" id="intake-queue-panel-applications" role="tabpanel" aria-labelledby="intake-queue-tab-applications" data-intake-queue-panel="applications" <?= $activeQueue!=='applications'?'hidden':'' ?>>
   <div class="intake-queue-panel-heading"><div><h3>Applications</h3><p>Review synchronized application drafts before official registration.</p></div></div>
   <form method="get" action="index.php" class="intake-actions intake-queue-search-form">
    <input type="hidden" name="queue" value="applications">
    <label class="intake-queue-search-label"><span>Find application</span><input name="q" type="search" placeholder="Search sender, subject or name" value="<?= $e($_GET['q']??'') ?>"></label>
    <label class="intake-queue-filter-label"><span>Status</span><select name="status"><option value="">All statuses</option><?php foreach(ApplicantIntakeService::statuses() as $st):?><option value="<?= $e($st) ?>" <?= ($_GET['status']??'')===$st?'selected':'' ?>><?= $e($st) ?></option><?php endforeach;?></select></label>
    <button type="submit">Filter</button>
    <?php if(trim((string)($_GET['q']??''))!=='' || trim((string)($_GET['status']??''))!==''):?><a href="?queue=applications" class="intake-back-link">Clear</a><?php endif; ?>
   </form>
   <div class="intake-table"><table><thead><tr><th>Received (UTC)</th><th>Sender</th><th>Subject</th><th>Files</th><th>Status</th><th>Action</th></tr></thead><tbody data-intake-applications-body>
    <?php foreach($rows as $r):$recordLink='?id='.(int)$r['id'];?><tr class="intake-application-row" data-intake-application-row data-intake-id="<?= (int)$r['id'] ?>" data-intake-open-url="<?= $e($recordLink) ?>"><td><?= $e($r['received_at']) ?></td><td><a href="<?= $e($recordLink) ?>" class="intake-application-cell-link"><?= $e($r['sender_email']) ?></a><?php if(!empty($duplicateMatches[(int)$r['id']])): $firstMatch=$duplicateMatches[(int)$r['id']][0]; ?><span class="app-duplicate-tag" title="Review potential matching application">Potential duplicate · <?= $e($firstMatch['source']==='web'?'Online registration':($firstMatch['source']==='outlook'?'Outlook intake':'Applicant record')) ?></span><?php endif;?></td><td><a href="<?= $e($recordLink) ?>" class="intake-application-cell-link intake-application-subject"><?= $e($r['subject']?:'(no subject)') ?></a></td><td><?= (int)$r['file_count'] ?></td><td><span class="intake-queue-status"><?= $e($r['status']) ?></span></td><td><a class="intake-queue-link" href="<?= $e($recordLink) ?>"><?= in_array($r['status'],['Processed','Reserved','Excluded'],true)?'View':'Review' ?> application</a></td></tr><?php endforeach;?>
    <?php if(!$rows):?><tr><td colspan="6">No matching applications. Check the filters or sync Outlook to detect new submissions.</td></tr><?php endif; ?></tbody></table></div>
  </section>
  <section class="intake-queue-panel" id="intake-queue-panel-invitations" role="tabpanel" aria-labelledby="intake-queue-tab-invitations" data-intake-queue-panel="invitations" <?= $activeQueue!=='invitations'?'hidden':'' ?>>
   <div class="intake-queue-panel-heading"><div><h3>Recruitment invitations</h3><p>Use the suggested action to resend, clarify, or propose a new date. Confirmations continue automatically.</p></div></div>
   <?php $invitationSource='intake-workspace';require __DIR__.'/../app/views/components/invitation-monitor.php'; ?>
  </section>
  <section class="intake-queue-panel" id="intake-queue-panel-unclassified" role="tabpanel" aria-labelledby="intake-queue-tab-unclassified" data-intake-queue-panel="unclassified" <?= $activeQueue!=='unclassified'?'hidden':'' ?>>
   <div class="intake-queue-panel-heading"><div><h3>Unclassified correspondence</h3><p>Messages not identified as applications or already tracked invitation replies. Review each message before classifying it as a new application.</p></div></div>
   <div class="intake-queue-unclassified-tools"><label><span>Find message</span><input type="search" data-intake-unknown-search placeholder="Search sender or subject"></label><span><?= count($unknown) ?> messages displayed</span></div>
   <div class="intake-table"><table><thead><tr><th>Received (UTC)</th><th>Sender</th><th>Subject</th><th>Action</th></tr></thead><tbody>
    <?php foreach($unknown as $m):?><tr data-intake-unknown-row data-intake-unknown-key="<?= $e(strtolower((string)$m['sender'].' '.(string)$m['subject'])) ?>"><td><?= $e($m['received_at']) ?></td><td><?= $e($m['sender']) ?></td><td><?= $e($m['subject']) ?></td><td><form method="post" class="intake-inline-form"><input type="hidden" name="_csrf_token" value="<?= $e(csrfToken()) ?>"><input type="hidden" name="message_id" value="<?= (int)$m['id'] ?>"><button name="action" value="classify">Mark as application</button><button name="action" value="exclude_message" class="intake-secondary-button">Exclude</button></form></td></tr><?php endforeach; ?>
    <?php if(!$unknown):?><tr><td colspan="4">No unclassified synchronized messages.</td></tr><?php endif; ?>
    <tr data-intake-unknown-empty hidden><td colspan="4">No messages match the search.</td></tr>
   </tbody></table></div>
  </section>
 </div>
</section>
<?php endif;?></section></main>
<script src="<?= $e(BASE_URL) ?>/public/assets/js/document-requests.js?v=1" defer></script>
<script src="<?= $e(BASE_URL) ?>/public/assets/js/intake-workspace.js?v=4" defer></script>
<script src="<?= $e(BASE_URL) ?>/public/assets/js/invitation-monitor.js" defer></script>
<script src="<?= $e(BASE_URL) ?>/public/assets/js/intake-queue.js?v=6" defer></script>
<?php require_once __DIR__.'/../app/views/layouts/footer.php'; ?>
