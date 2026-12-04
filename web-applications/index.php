<?php
/** HR-only queue for fully prepared, applicant-confirmed web applications. */
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/helpers/auth.php';
require_once __DIR__.'/../app/helpers/csrf.php';
require_once __DIR__.'/../app/services/WebApplicationService.php';
require_once __DIR__.'/../app/services/ApplicantDuplicateService.php';
require_once __DIR__.'/../app/services/InvitationActionService.php';
checkRole(['HR','Human Resources']);
$svc=new WebApplicationService();
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$uid=(int)($_SESSION['user']['id']??0);
$draftId=(int)($_GET['draft']??0);$error='';$notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  verifyCsrfToken($_POST['_csrf_token']??null);
  if(!$draftId)throw new RuntimeException('Select a completed application first.');
   $postAction=(string)($_POST['action']??'');
   if(in_array($postAction,['invitation_resend','invitation_propose','invitation_send_prepared'],true)){
    // A monitor action may only operate on an invitation for this exact
    // registered application, never on a different process for the same person.
    $selected=$svc->details($draftId);
    if(!$selected)throw new RuntimeException('Completed online application not found.');
    if(!in_array($selected['review_status'],['invited','ready'],true) ||
       ($selected['review_status']==='ready' && empty($selected['communication_id']))){
     throw new RuntimeException('This application has no active invitation follow-up.');
    }
    $invitationId=(int)($_POST['invitation_id']??0);
    $db=Database::getConnection();
    $processQuery=$db->prepare('SELECT id FROM hiring_processes WHERE application_id=?');
    $processQuery->execute([(int)$selected['official_application_id']]);
    $processIds=array_map('intval',$processQuery->fetchAll(PDO::FETCH_COLUMN));
    $permitted=false;
    foreach((new SchedulingReplyService())->statusRows((int)$selected['official_applicant_id']) as $invitation){
     if((int)$invitation['id']===$invitationId && in_array((int)$invitation['hiring_process_id'],$processIds,true)){$permitted=true;break;}
    }
    if(!$permitted)throw new RuntimeException('This invitation does not belong to the selected online application. Refresh the page.');
    $notice=(new InvitationActionService())->act($postAction,$invitationId,$uid,$_POST);
    // A previously prepared invitation may have failed before the web-specific
    // status was finalized. Only mark it invited after Outlook accepted it.
    if($postAction==='invitation_send_prepared'){
     $q=$db->prepare("UPDATE web_application_submissions w JOIN applicant_communications c ON c.id=w.communication_id SET w.review_status='invited',w.reviewed_by=?,w.reviewed_at=COALESCE(w.reviewed_at,NOW()) WHERE w.draft_id=? AND w.review_status='ready' AND c.id=? AND c.applicant_id=? AND c.state='sent_to_graph'");
     $q->execute([$uid,$draftId,(int)$selected['communication_id'],(int)$selected['official_applicant_id']]);
    }
   }else{
    $notice=$svc->act($draftId,$uid,$_POST);
   }
 }catch(Throwable $ex){$error=$ex->getMessage();error_log('Web application HR decision: '.$ex->getMessage());}
}
try{$queue=$svc->queue();$draft=$draftId?$svc->details($draftId):null;$files=$draft?$svc->files($draftId):[];$qualifications=$draft?$svc->qualifications($draftId):[];$maq=$draft?$svc->preview($draftId):null;$templates=$draft?$svc->invitations():[];$activity=$draft?$svc->history($draftId):[];}
catch(Throwable $ex){$error=$ex->getMessage();$queue=[];$draft=null;$files=[];$qualifications=[];$maq=null;$templates=[];$activity=[];}
// Read-only decision details and the same invitation rows used by Applicant Intake.
$decisionReviewer='Not recorded';$decisionMessage=null;$invitationRows=[];
if($draft){
 try{
  $db=Database::getConnection();
  if(!empty($draft['reviewed_by'])){
   $q=$db->prepare('SELECT TRIM(CONCAT_WS(" ",first_name,last_name)) AS staff_name,username FROM users WHERE id=?');
   $q->execute([(int)$draft['reviewed_by']]);$staff=$q->fetch(PDO::FETCH_ASSOC);
   if($staff)$decisionReviewer=trim((string)($staff['staff_name']??'')) ?: (string)$staff['username'];
  }
  if(!empty($draft['communication_id'])){
   $q=$db->prepare('SELECT id,recipient,state,sent_at FROM applicant_communications WHERE id=? AND applicant_id=?');
   $q->execute([(int)$draft['communication_id'],(int)$draft['official_applicant_id']]);
   $decisionMessage=$q->fetch(PDO::FETCH_ASSOC)?:null;
  }
  if($draft['review_status']==='invited' || ($draft['review_status']==='ready' && !empty($draft['communication_id']))){
   $processQuery=$db->prepare('SELECT id FROM hiring_processes WHERE application_id=?');
   $processQuery->execute([(int)$draft['official_application_id']]);
   $processIds=array_map('intval',$processQuery->fetchAll(PDO::FETCH_COLUMN));
   $invitationRows=array_values(array_filter((new SchedulingReplyService())->statusRows((int)$draft['official_applicant_id']),
     static fn($iv)=>in_array((int)$iv['hiring_process_id'],$processIds,true)));
  }
 }catch(Throwable $ex){error_log('Online application decision overview: '.$ex->getMessage());}
}
$duplicateMatches=[];
try {
 $compareIds=$draft?[(int)$draft['draft_id']]:array_column($queue,'draft_id');
 $duplicateMatches=(new ApplicantDuplicateService())->forDraftIds($compareIds);
}catch(Throwable $ex){error_log('Online applications duplicate advisory unavailable: '.$ex->getMessage());}
$profile=$draft?PersonnelFormatting::profile((array)(json_decode((string)$draft['profile_json'],true)?:[])):[];
$submittedAi=$draft?(array)(json_decode((string)$draft['extracted_profile_json'],true)?:[]):[];
$stateLabels=['ready'=>'Ready for HR screening','invited'=>'Invitation sent','reserved'=>'Reserved / position filled','declined'=>'Declined'];
$reviewSections=['overview'=>'Overview','personnel'=>'Personnel information','qualifications'=>'Qualifications','maq'=>'MAQ assessment','documents'=>'Documents','activity'=>'Activity & history','decision'=>'Screening decision'];
$activeSection=(string)($_GET['section']??'overview');
if(!isset($reviewSections[$activeSection]))$activeSection='overview';
if($_SERVER['REQUEST_METHOD']==='POST' && $draftId)$activeSection='decision';
$pageTitle='Online Applications';$extraCss=['intake.css','intake-workspace.css','intake-maq-detail.css','web-applications.css'];
require_once __DIR__.'/../app/views/layouts/header.php';
require_once __DIR__.'/../app/views/layouts/navbar.php';
require_once __DIR__.'/../app/views/layouts/sidebar.php';
?>
<main class="main-content"><div class="intake-page web-hr-screen">
<header class="intake-page-header web-hr-heading"><div><span class="web-hr-eyebrow">APPLICANT-OPERATED REGISTRATION</span><h1>Online Applications</h1><p>Applicant-confirmed submissions are already registered. Review them and decide whether to invite, reserve or decline. Outlook email submissions remain in Applicant Intake.</p></div></header>
<?php if(!$draft): ?><?php if($error):?><p class="web-hr-error" role="alert"><?= $h($error) ?></p><?php elseif($notice):?><p class="web-hr-notice" role="status"><?= $h($notice) ?></p><?php endif;?><?php endif;?>
<?php if(!$draft):?>
<section class="web-hr-card"><div class="web-hr-card-top"><h2>Submitted online applications</h2><span><?= count($queue) ?> recent records</span></div>
<?php if(!$queue):?><p>No completed web applications yet. Applicants may use the public form or continue submitting by email.</p><?php else: ?><div class="web-hr-table-wrap"><table class="web-hr-table"><thead><tr><th>Reference / submitted</th><th>Applicant</th><th>Position</th><th>HR screening</th><th></th></tr></thead><tbody><?php foreach($queue as $r):?><tr><td><strong><?= $h($r['reference_code']) ?></strong><small><?= $h($r['submitted_at']??'') ?></small></td><td><strong><?= $h($r['sender_name']) ?></strong><small><?= $h($r['sender_email']) ?></small><?php if(!empty($duplicateMatches[(int)$r['draft_id']])): $firstMatch=$duplicateMatches[(int)$r['draft_id']][0]; ?><span class="app-duplicate-tag" title="Review potential matching application">Potential duplicate · <?= $h($firstMatch['source']==='outlook'?'Outlook intake':($firstMatch['source']==='web'?'Online registration':'Applicant record')) ?></span><?php endif;?></td><td><?= $h(($r['department_name']??'').' · '.($r['position_name']??'')) ?></td><td><span class="web-hr-pill web-hr-<?= $h($r['review_status']) ?>"><?= $h($stateLabels[$r['review_status']]??$r['review_status']) ?></span></td><td><a class="web-hr-link" href="?draft=<?= (int)$r['draft_id'] ?>">View &amp; screen</a></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section>
<?php else: ?>
<div class="intake-applicant-banner web-hr-banner"><div><a class="web-hr-back" href="index.php">← All online applications</a><span class="intake-eyebrow">ONLINE APPLICATION #<?= (int)$draft['official_application_id'] ?></span><h2><?= $h($draft['sender_name']) ?></h2><p><?= $h($draft['reference_code']) ?> · <?= $h($draft['sender_email']) ?></p></div><div class="intake-banner-status web-hr-banner-status"><span class="intake-status-pill web-hr-pill web-hr-<?= $h($draft['review_status']) ?>"><?= $h($stateLabels[$draft['review_status']]??'') ?></span><span><?= count($qualifications) ?> qualifications · <?= count($files) ?> attachments</span></div></div>
<?php if(!empty($duplicateMatches[(int)$draftId])): ?>
<div class="app-duplicate-advisory" role="status">
 <strong>Potential duplicate applicant</strong>
 <p>This applicant may have already submitted an Outlook application or another registration. Check the matching record before sending a recruitment invitation. No records have been merged.</p>
 <ul><?php foreach($duplicateMatches[(int)$draftId] as $match):
  $matchLabel=$match['source']==='outlook'?'Outlook application':($match['source']==='web'?'Online registration':'Existing applicant record');
  $matchUrl=$match['source']==='outlook'?BASE_URL.'/intake/index.php?id='.(int)$match['draft_id']:($match['source']==='web'?BASE_URL.'/web-applications/index.php?draft='.(int)$match['draft_id']:''); ?>
  <li><?= $h($matchLabel) ?><?= $match['draft_id']?' #'.(int)$match['draft_id']:' #'.(int)$match['applicant_id'] ?> — <?= $h($match['reason']) ?><?= $matchUrl!==''?' · ':'' ?><?php if($matchUrl!==''):?><a href="<?= $h($matchUrl) ?>">Review record</a><?php endif;?></li>
 <?php endforeach;?></ul>
</div>
<?php endif; ?>
<nav class="intake-review-nav" role="tablist" aria-label="Online application review sections" data-web-review-nav>
<?php foreach($reviewSections as $sectionKey=>$sectionLabel): ?>
<a role="tab" class="intake-review-tab" href="?draft=<?= (int)$draftId ?>&amp;section=<?= $h($sectionKey) ?>" id="web-tab-<?= $h($sectionKey) ?>" aria-controls="web-panel-<?= $h($sectionKey) ?>" aria-selected="<?= $activeSection===$sectionKey?'true':'false' ?>" tabindex="0" data-web-tab="<?= $h($sectionKey) ?>"><?= $h($sectionLabel) ?></a>
<?php endforeach; ?>
</nav>
<div class="intake-review-content" data-web-review-content>
<div class="intake-review-panel web-hr-review-panel" id="web-panel-overview" role="tabpanel" aria-labelledby="web-tab-overview" data-web-panel="overview" <?= $activeSection==='overview'?'':'hidden' ?>>
<section class="intake-card">
<div class="intake-card-header"><div><h2>Application overview</h2><p>The applicant completed data entry and confirmed the submitted information. HR can proceed with screening without repeating intake preparation.</p></div></div>
<div class="intake-overview-list">
<div><span>Application</span><strong>#<?= (int)$draft['official_application_id'] ?></strong></div>
<div><span>Status</span><strong><?= $h($stateLabels[$draft['review_status']]??$draft['review_status']) ?></strong></div>
<div><span>Source</span><strong>Online registration</strong></div>
<div><span>Submitted</span><strong><?= $h($draft['submitted_at']) ?></strong></div>
<div><span>Position</span><strong><?= $h($draft['position_name']??'Not specified') ?></strong></div>
<div><span>Email</span><strong><?= $h($draft['sender_email']) ?></strong></div>
</div>
</section>
<p class="intake-info-note">The applicant confirmed the submitted details. This is not independent HR evidence verification. The official records and PIS were prepared automatically; <strong>no examination schedule was created by the applicant.</strong></p>

<div class="web-hr-panel-next"><a class="web-hr-link web-hr-continue" href="?draft=<?= (int)$draftId ?>&amp;section=personnel" data-web-next="personnel">Continue to Personnel information &rarr;</a></div>
</div>
<div class="intake-review-panel web-hr-review-panel" id="web-panel-personnel" role="tabpanel" aria-labelledby="web-tab-personnel" data-web-panel="personnel" <?= $activeSection==='personnel'?'':'hidden' ?>>
<section class="intake-card intake-pis-card">
<div class="intake-card-header"><div><h2>Applicant PIS information</h2><p>Applicant-reviewed PIS values are shown below. Missing optional details remain visible; HR may correct official records when necessary.</p></div><a class="web-hr-link" href="<?= $h(BASE_URL) ?>/modules/module2-profile/applicant-edit.php?id=<?= (int)$draft['official_applicant_id'] ?>">Edit applicant information</a></div>
<?php foreach(WebApplicationService::PROFILE_GROUPS as $group=>$fields): ?>
<details class="web-hr-pis-group" <?= $group==='Personal information'||$group==='Contact and address'?'open':'' ?>>
<summary><?= $h($group) ?></summary><div class="intake-profile-grid">
<?php foreach($fields as $field):
  $raw=$profile[$field]??'';$rawAi=$submittedAi[$field]??'';
  $value=is_scalar($raw)?trim((string)$raw):'';
  $aiValue=is_scalar($rawAi)?trim((string)$rawAi):'';
  if($value==='' ){$origin='missing';$originLabel='NOT PROVIDED';}
  elseif($aiValue!=='' && $aiValue===$value){$origin='extracted';$originLabel='AI EXTRACTED';}
  elseif($aiValue!==''){$origin='edited';$originLabel='APPLICANT EDITED';}
  else{$origin='entered';$originLabel='APPLICANT ENTERED';}
?>
<div class="intake-readonly-item intake-pis-readonly">
<span><?= $h(ucwords(str_replace('_',' ',$field))) ?> <span class="intake-pis-indicator intake-pis-indicator--<?= $origin ?>"><?= $originLabel ?></span></span>
<strong><?= $value!==''?$h($value):'NOT PROVIDED' ?></strong>
</div>
<?php endforeach; ?>
</div></details>
<?php endforeach; ?>
</section>
<section class="intake-card intake-hr-review-card">
<div class="intake-card-header"><div><h2>Application and HR review details</h2><p>The application selections are separate from PIS fields, just like the existing Applicant Intake.</p></div></div>
<div class="intake-overview-list">
<div><span>Applicant</span><strong><?= $h($draft['sender_name']) ?></strong></div>
<div><span>Position</span><strong><?= $h($draft['position_name']??'Not specified') ?></strong></div>
<div><span>Department</span><strong><?= $h($draft['department_name']??'Not specified') ?></strong></div>
<div><span>Employment type</span><strong><?= $h(ucwords(str_replace('_',' ',(string)($draft['employment_type']??'')))) ?></strong></div>
<div><span>Email</span><strong><?= $h($draft['sender_email']) ?></strong></div>
<div><span>Review responsibility</span><strong>HR screening</strong></div>
</div></section>
<div class="web-hr-panel-next"><a class="web-hr-link web-hr-continue" href="?draft=<?= (int)$draftId ?>&amp;section=qualifications" data-web-next="qualifications">Continue to Qualifications &rarr;</a></div>
</div>
<div class="intake-review-panel web-hr-review-panel" id="web-panel-qualifications" role="tabpanel" aria-labelledby="web-tab-qualifications" data-web-panel="qualifications" <?= $activeSection==='qualifications'?'':'hidden' ?>>
<?php
$evidenceFiles=[]; $evidencePdfs=[];
foreach($files as $f){
  if(($f['status']??'')!=='stored')continue;
  $fid=(int)$f['id'];$evidenceFiles[$fid]=$f;
  if(strtolower(pathinfo((string)$f['original_filename'],PATHINFO_EXTENSION))==='pdf')$evidencePdfs[$fid]=true;
}
$firstEvidenceId=$evidenceFiles?(int)array_key_first($evidenceFiles):0;
$firstEvidencePdf=isset($evidencePdfs[$firstEvidenceId]);
?>
<section class="intake-card intake-evidence-workspace">
<div class="intake-card-header"><div><h2>Applicant-confirmed qualifications</h2><p>Review qualifications alongside their source documents, as in Applicant Intake. Applicant confirmation is not equivalent to HR verification.</p></div><a class="web-hr-link" href="<?= $h(BASE_URL) ?>/modules/module4-assessment/qualification-match.php?application_id=<?= (int)$draft['official_application_id'] ?>">Open qualifications / MAQ</a></div>
<?php if(!$qualifications): ?><p class="intake-warning">No qualification evidence is listed. Investigate before inviting.</p><?php endif; ?>
<div class="intake-evidence-layout" data-web-evidence>
<aside class="intake-evidence-pane" aria-label="Original applicant document">
<div class="intake-evidence-pane-header"><h3>Original document</h3><p>Select a source document to see its qualifications and open the original evidence.</p></div>
<label class="intake-field intake-evidence-selector"><span class="intake-label">Source document</span>
<select data-web-evidence-select>
<?php if(!$evidenceFiles): ?><option value="all">No stored documents</option><?php endif; ?>
<?php foreach($evidenceFiles as $fileId=>$f): ?>
<option value="<?= (int)$fileId ?>" data-web-pdf="<?= isset($evidencePdfs[$fileId])?'1':'0' ?>" <?= $fileId===$firstEvidenceId?'selected':'' ?>><?= $h($f['original_filename']) ?></option>
<?php endforeach; ?>
<?php if($qualifications): ?><option value="other">Other / unspecified sources</option><?php endif; ?>
</select></label>
<p class="intake-evidence-count" data-web-evidence-count role="status" aria-live="polite"></p>
<div class="intake-evidence-viewer-toolbar"><span data-web-evidence-filename><?= $firstEvidenceId?$h($evidenceFiles[$firstEvidenceId]['original_filename']):'No document selected' ?></span>
<a data-web-evidence-open href="<?= $firstEvidenceId ? $h(BASE_URL).'/intake/download.php?draft='.(int)$draftId.'&amp;file='.$firstEvidenceId.'&amp;mode=view' : '#' ?>" target="_blank" rel="noopener noreferrer" <?= $firstEvidenceId?'':'hidden' ?>>Open original</a></div>
<div class="intake-evidence-preview">
<iframe data-web-evidence-frame title="Applicant supporting PDF" loading="lazy" <?= $firstEvidencePdf?'src="'.$h(BASE_URL).'/intake/download.php?draft='.(int)$draftId.'&amp;file='.$firstEvidenceId.'&amp;mode=embed"':'hidden' ?>></iframe>
<p class="intake-evidence-message" data-web-evidence-message <?= $firstEvidencePdf?'hidden':'' ?>>Select a PDF document for inline preview, or use Open original.</p>
</div>
<p class="intake-evidence-footnote">Viewing a document does not rerun AI extraction or change confirmed qualifications.</p>
</aside>
<div class="intake-evidence-qualifications">
<div class="intake-qualification-confirm-all web-hr-confirmation-note"><strong>Applicant-confirmed evidence</strong><p>Reviewed by the applicant; not independently verified by HR.</p></div>
<p class="intake-empty" data-web-evidence-empty hidden>No qualifications are linked to this document.</p>
<div class="intake-qualification-stack">
<?php foreach($qualifications as $q): $sourceId=(int)($q['file_id']??0); ?>
<article class="intake-qualification-card web-hr-evidence-qualification" data-web-qualification-file="<?= isset($evidenceFiles[$sourceId])?$sourceId:'other' ?>">
<div class="intake-qualification-header"><div><span class="intake-pill"><?= $h(ucwords(str_replace('_',' ',(string)($q['category']??'other')))) ?></span><h3><?= $h($q['title']??'Untitled qualification') ?></h3><p>Evidence: <?= $h($q['original_filename']??'Not linked to a stored document') ?></p></div>
<span class="intake-document-badge <?= !empty($q['applicant_confirmed'])?'intake-document-badge--positive':'intake-document-badge--pending' ?>"><?= !empty($q['applicant_confirmed'])?'Applicant confirmed':'Needs review' ?></span></div>
<div class="intake-qualification-grid web-hr-readonly-qualification">
<label class="intake-field"><span class="intake-label">Category</span><select disabled aria-label="Qualification category"><option><?= $h(ucwords(str_replace('_',' ',(string)($q['category']??'other')))) ?></option></select></label>
<label class="intake-field"><span class="intake-label">Title</span><input type="text" value="<?= $h($q['title']??'') ?>" readonly></label>
<label class="intake-field"><span class="intake-label">Institution</span><input type="text" value="<?= $h($q['institution']??'') ?>" placeholder="Not provided" readonly></label>
<?php if(!empty($q['date_obtained'])): ?><label class="intake-field"><span class="intake-label">Date obtained</span><input type="text" value="<?= $h($q['date_obtained']) ?>" readonly></label><?php endif; ?>
<?php if(!empty($q['expiry_date'])): ?><label class="intake-field"><span class="intake-label">Expiry date</span><input type="text" value="<?= $h($q['expiry_date']) ?>" readonly></label><?php endif; ?>
<label class="intake-field intake-field-span-2"><span class="intake-label">Description</span><textarea rows="3" readonly placeholder="Not provided"><?= $h($q['description']??'') ?></textarea></label>
</div></article>
<?php endforeach; ?>
</div></div></div></section>
<div class="web-hr-panel-next"><a class="web-hr-link web-hr-continue" href="?draft=<?= (int)$draftId ?>&amp;section=maq" data-web-next="maq">Continue to MAQ assessment &rarr;</a></div>
</div>
<div class="intake-review-panel web-hr-review-panel" id="web-panel-maq" role="tabpanel" aria-labelledby="web-tab-maq" data-web-panel="maq" <?= $activeSection==='maq'?'':'hidden' ?>>
<section class="intake-card">
<div class="intake-card-header"><div><h2>Provisional MAQ assessment</h2><p>The existing matching service evaluates applicant-confirmed evidence. This preview is not an official eligibility decision.</p></div></div>
<?php if(!$maq || !empty($maq['error'])): ?>
<p class="intake-warning"><?= $h($maq['error']??'MAQ preview is unavailable.') ?></p>
<?php else:
$matchedRows=array_values(array_filter((array)($maq['results']??[]),static fn($r)=>($r['status']??'')==='matched'));
$missingRows=array_values(array_filter((array)($maq['results']??[]),static fn($r)=>($r['status']??'')!=='matched'));
?>
<div class="intake-maq-summary-grid">
<div class="intake-maq-stat"><span>Subjects assessed</span><strong><?= (int)($maq['required_count']??0) ?></strong></div>
<div class="intake-maq-stat"><span>Evidence matched</span><strong><?= (int)($maq['matched_count']??0) ?></strong></div>
<div class="intake-maq-stat"><span>Needs further review</span><strong><?= count($missingRows) ?></strong></div>
</div>
<div class="intake-maq-panels">
<div class="intake-maq-panel"><div class="intake-maq-panel-header"><h3>Matched subject requirements</h3><span><?= count($matchedRows) ?> matched</span></div>
<?php if(!$matchedRows): ?><p class="intake-empty">No matched subjects identified.</p><?php endif; ?>
<?php foreach($matchedRows as $r): ?><div class="intake-maq-item"><strong><?= $h($r['subject']??'Subject') ?></strong><p><?= $h($r['notes']??'') ?></p></div><?php endforeach; ?>
</div>
<div class="intake-maq-panel"><div class="intake-maq-panel-header"><h3>Missing / gaps</h3><span><?= count($missingRows) ?> to review</span></div>
<?php if(!$missingRows): ?><p class="intake-empty">No gaps identified from currently submitted evidence.</p><?php endif; ?>
<?php foreach($missingRows as $r): ?><div class="intake-maq-item"><strong><?= $h($r['subject']??'Subject') ?></strong><p><?= $h($r['notes']??'') ?></p></div><?php endforeach; ?>
</div></div>
<?php if(!empty($maq['results'])): ?>
<section class="intake-maq-requirements"><div class="intake-maq-requirements-heading"><h3>MAQ Requirement Structure</h3><p>Expand a subject to review accepted alternatives and supporting evidence.</p></div>
<?php foreach($maq['results'] as $r): $structure=(array)($r['requirement_structure']??[]); ?>
<details class="intake-maq-subject"><summary><span class="intake-maq-subject-title"><?= $h($r['subject']??'Subject') ?></span><span class="intake-maq-tag <?= ($r['status']??'')==='matched'?'intake-maq-tag-success':'intake-maq-tag-warning' ?>"><?= ($r['status']??'')==='matched'?'Evidence matched':'Needs review' ?></span><span class="intake-maq-expand-label">Details</span></summary>
<div class="intake-maq-subject-body"><p class="intake-maq-subject-note"><?= $h($r['notes']??'') ?></p>
<?php if(!empty($structure['qualification_groups'])): ?><h4>Qualification groups / accepted alternatives</h4><div class="intake-maq-group-list">
<?php foreach($structure['qualification_groups'] as $group): ?><div class="intake-maq-group"><div class="intake-maq-group-head"><strong><?= $h($group['group_name']??'') ?></strong><span class="intake-maq-tag <?= !empty($group['matched'])?'intake-maq-tag-success':'intake-maq-tag-muted' ?>"><?= !empty($group['matched'])?'Group satisfied':'Alternative group' ?></span></div><ul class="intake-maq-options">
<?php foreach(($group['options']??[]) as $option): ?><li><div><span><?= $h($option['qualification_name']??'') ?></span><span class="intake-maq-tag <?= !empty($option['matched'])?'intake-maq-tag-success':'intake-maq-tag-muted' ?>"><?= !empty($option['matched'])?'Evidence matched':'Accepted alternative' ?></span></div><?php if(!empty($option['evidence'])): ?><p><?= $h($option['evidence']) ?></p><?php endif; ?></li><?php endforeach; ?>
</ul></div><?php endforeach; ?></div><?php endif; ?>
<?php if(!empty($structure['eligibility_requirements'])): ?><h4>Eligibility / requirement context</h4><ul class="intake-maq-eligibility"><?php foreach($structure['eligibility_requirements'] as $req): ?><li><span class="intake-maq-tag <?= ($req['requirement_type']??'')==='required'?'intake-maq-tag-warning':'intake-maq-tag-muted' ?>"><?= $h(ucfirst((string)($req['requirement_type']??'required'))) ?></span><span><?= $h($req['requirement']??'') ?></span><span class="intake-maq-tag <?= !empty($req['matched'])?'intake-maq-tag-success':'intake-maq-tag-muted' ?>"><?= !empty($req['matched'])?'Evidenced':'Not evidenced' ?></span></li><?php endforeach; ?></ul><?php endif; ?>
</div></details>
<?php endforeach; ?></section>
<?php endif; ?>
<p class="intake-maq-note">Missing evidence is not proof of ineligibility. HR makes the screening decision.</p>
<?php endif; ?>
</section>
<div class="web-hr-panel-next"><a class="web-hr-link web-hr-continue" href="?draft=<?= (int)$draftId ?>&amp;section=documents" data-web-next="documents">Continue to Documents &rarr;</a></div>
</div>
<div class="intake-review-panel web-hr-review-panel" id="web-panel-documents" role="tabpanel" aria-labelledby="web-tab-documents" data-web-panel="documents" <?= $activeSection==='documents'?'':'hidden' ?>>
<section class="intake-card">
<div class="intake-card-header"><div><h2>Attachments</h2><p>Documents were uploaded by the applicant and stored in the official repository. Expand a row to view its status and source evidence.</p></div><a class="web-hr-link" href="<?= $h(BASE_URL) ?>/modules/module3-credentials/applicant-repository.php?applicant_id=<?= (int)$draft['official_applicant_id'] ?>">Documents &amp; PIS repository</a></div>
<?php if(!$files): ?><p class="intake-empty">No documents are stored for this application.</p><?php else: ?>
<div class="intake-table intake-documents-table web-hr-documents-table"><table><thead><tr><th>Original filename</th><th>Type</th><th>Status</th><th>Analysis / applicant review</th><th>Action</th></tr></thead><tbody>
<?php foreach($files as $f):
$fileId=(int)$f['id'];$fileStatus=(string)($f['status']??'pending');$analysisStatus=(string)($f['extraction_status']??'pending');$detailId='web-document-details-'.$fileId;
$analysisTone=$analysisStatus==='completed'?'positive':($analysisStatus==='failed'?'negative':'pending');
?>
<tr class="intake-document-summary-row" data-web-document-row><td><button type="button" class="intake-document-toggle" data-web-document-toggle aria-controls="<?= $detailId ?>" aria-expanded="false"><span class="intake-document-chevron" aria-hidden="true"></span><span class="intake-document-filename"><?= $h($f['original_filename']) ?></span></button></td>
<td><span class="intake-document-badge intake-document-badge--type"><?= $h(ucwords(str_replace('_',' ',(string)($f['document_type']??'other')))) ?></span></td>
<td><span class="intake-document-badge <?= $fileStatus==='stored'?'intake-document-badge--positive':'intake-document-badge--pending' ?>"><?= $h(ucfirst($fileStatus)) ?></span></td>
<td><div class="intake-document-summary-badges"><span class="intake-document-badge intake-document-badge--<?= $analysisTone ?>"><?= $h(ucfirst($analysisStatus)) ?></span><span class="intake-document-badge intake-document-badge--pending">Applicant supplied</span></div></td>
<td class="intake-document-links"><div class="web-hr-document-actions"><a href="<?= $h(BASE_URL) ?>/intake/download.php?draft=<?= (int)$draftId ?>&amp;file=<?= $fileId ?>&amp;mode=view" target="_blank" rel="noopener noreferrer">View</a> <a href="<?= $h(BASE_URL) ?>/intake/download.php?draft=<?= (int)$draftId ?>&amp;file=<?= $fileId ?>">Download</a></div></td></tr>
<tr id="<?= $detailId ?>" class="intake-document-details-row" hidden><td colspan="5"><div class="intake-document-details-content"><strong class="intake-document-details-heading">Document details</strong><div class="intake-document-readonly-fields"><div><span>Document type</span><strong><?= $h(ucwords(str_replace('_',' ',(string)($f['document_type']??'other')))) ?></strong></div><div><span>Extraction status</span><strong><?= $h(ucfirst($analysisStatus)) ?></strong></div><div><span>Applicant supplied</span><strong>Yes — submitted online</strong></div><div><span>HR verification</span><strong>Not automatically verified</strong></div></div></div></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?>
</section>
<div class="web-hr-panel-next"><a class="web-hr-link web-hr-continue" href="?draft=<?= (int)$draftId ?>&amp;section=activity" data-web-next="activity">Continue to Activity & history &rarr;</a></div>
</div>
<div class="intake-review-panel web-hr-review-panel" id="web-panel-activity" role="tabpanel" aria-labelledby="web-tab-activity" data-web-panel="activity" <?= $activeSection==='activity'?'':'hidden' ?>>
<section class="intake-card">
<div class="intake-card-header"><div><h2>Activity & history</h2><p>Submission, extraction, and registration events are distinct from official HR verification.</p></div></div>
<?php if(!$activity): ?><p class="intake-empty">No recorded activity yet.</p><?php else: ?><div class="intake-timeline">
<?php foreach($activity as $event): ?><div class="intake-timeline-item"><span class="intake-timeline-time"><?= $h($event['created_at']??'') ?></span><strong><?= $h(ucwords(str_replace('_',' ',(string)($event['action']??'')))) ?></strong><p><?= $h($event['detail']??'') ?></p></div><?php endforeach; ?>
</div><?php endif; ?></section>
<div class="web-hr-panel-next"><a class="web-hr-link web-hr-continue" href="?draft=<?= (int)$draftId ?>&amp;section=decision" data-web-next="decision">Continue to Screening decision &rarr;</a></div>
</div>
<div class="intake-review-panel web-hr-review-panel" id="web-panel-decision" role="tabpanel" aria-labelledby="web-tab-decision" data-web-panel="decision" <?= $activeSection==='decision'?'':'hidden' ?>>
<?php if($error):?><p class="web-hr-error" role="alert"><?= $h($error) ?></p><?php elseif($notice):?><p class="web-hr-notice" role="status"><?= $h($notice) ?></p><?php endif; ?>
<section class="intake-card">
 <div class="intake-card-header"><div><h2>HR screening decision &amp; automatic notification</h2><p>Final step after reviewing personnel information, qualifications, MAQ, documents, and activity. HR's screening decision uses the active official template and existing Outlook communications.</p></div></div>
 <?php if(in_array($draft['review_status'],['invited','reserved','declined'],true)): ?>
  <p class="intake-info-note">Screening is recorded. This completed online registration cannot be registered or screened again.</p>
  <div class="intake-decision-summary" aria-label="Recorded screening outcome">
   <div><span>HR screening decision</span><strong><?= $h(['invited'=>'Approved — invitation sent','reserved'=>'Reserved — position filled','declined'=>'Declined screening'][$draft['review_status']]) ?></strong></div>
   <div><span>Authorized by</span><strong><?= $h($decisionReviewer) ?></strong></div>
   <div><span>Decision recorded</span><strong><?= $h($draft['reviewed_at']??'Not recorded') ?></strong></div>
   <div><span>Notification</span><strong><?= $h($decisionMessage ? (['sent_to_graph'=>'Accepted by Microsoft Graph','prepared'=>'Prepared — not yet sent','sending'=>'Sending — verify status','uncertain'=>'Uncertain — verify before retry','failed'=>'Failed — review required'][$decisionMessage['state']]??$decisionMessage['state']) : 'Not recorded') ?></strong></div>
  </div>
  <?php if(trim((string)($draft['review_note']??''))!==''): ?><p class="intake-info-note"><strong>HR remarks:</strong> <?= $h($draft['review_note']) ?></p><?php endif; ?>
  <?php if($draft['review_status']==='invited'): ?>
   <p class="intake-info-note">Official applicant #<?= (int)$draft['official_applicant_id'] ?> was registered through the online form. Examination and itinerary confirmation still depend on the applicant accepting the invitation.</p>
   <?php if(!$invitationRows): ?>
    <p class="intake-warning">No current invitation tracking record is available for this application. Review the existing outgoing communication history before any follow-up.</p>
   <?php endif; ?>
  <?php elseif($draft['review_status']==='reserved'): ?>
   <p class="intake-info-note">The application remains reserved; its official applicant record and submitted evidence are retained.</p>
   <form method="post" class="intake-form intake-compact-form"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><button type="submit" name="action" value="reopen" class="web-hr-secondary">Reopen for screening</button></form>
  <?php else: ?>
   <p class="intake-info-note">The applicant's screening outcome is recorded as declined. Submitted evidence remains available in the official record.</p>
  <?php endif; ?>
  <?php if($decisionMessage && in_array($decisionMessage['state'],['prepared','sending','uncertain','failed'],true)): ?>
   <p class="intake-warning">The original notification has not been confirmed as accepted by Outlook. Check Communications before any retry; do not create another screening decision.</p>
  <?php endif; ?>
 <?php elseif(!empty($draft['communication_id'])): ?>
  <p class="intake-warning">An official invitation is already prepared for this applicant. Review the existing message and its delivery status rather than creating another invitation.</p>
  <?php // Keep recovery of a prepared, unsent web invitation without the full monitoring panel.
  foreach($invitationRows as $pendingInvitation):
   if(InvitationActionService::describe($pendingInvitation)['action']!=='send_prepared')continue; ?>
   <form method="post" class="intake-form intake-compact-form">
    <input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>">
    <input type="hidden" name="invitation_id" value="<?= (int)$pendingInvitation['id'] ?>">
    <button type="submit" name="action" value="invitation_send_prepared" class="web-hr-secondary">Send prepared invitation</button>
   </form>
  <?php endforeach; ?>
 <?php else: ?>
  <p class="intake-info-note">This applicant completed online registration. No new applicant record is needed. Select an HR screening outcome below.</p>
  <div class="intake-decision-options web-hr-decisions" data-web-decisions>
   <article class="intake-decision-choice web-hr-decision"><h3>Approve &amp; Invite</h3><p>Use the existing recruitment invitation and applicant email confirmation process; no second registration is created.</p>
    <p class="intake-template-note"><?= $templates['approve']?'Template: '.$h($templates['approve']['name']):'No active recruitment invitation template. Activate one in Templates.' ?></p>
    <form method="post" class="intake-decision-form"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>">
     <div class="intake-decision-fields"><input type="datetime-local" data-schedule-picker data-schedule-hide-help data-schedule-stage="hr_examination" name="proposed_exam_at" aria-label="Proposed examination date and start time" required><label class="intake-field"><span class="intake-label">Venue</span><input type="text" name="proposed_venue" maxlength="255" value="HR Room" required></label></div>
     <button name="action" value="invite" class="web-hr-primary" <?= !$templates['approve']?'disabled':'' ?>>Approve &amp; Send Invitation</button>
    </form>
   </article>
   <article class="intake-decision-choice web-hr-decision" data-web-decision="reserve"><h3>Reserve — position filled</h3><p>Keep the official application and supporting evidence for future consideration. This is not a decline.</p>
    <p class="intake-template-note"><?= $templates['reserve']?'Template: '.$h($templates['reserve']['name']):'No active position-filled template. Activate one in Templates.' ?></p>
    <form method="post" class="intake-decision-form"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>">
     <label class="intake-field"><span class="intake-label">Position-filled reason (HR record)</span><textarea name="reason" rows="3" maxlength="2000" required></textarea></label>
     <button name="action" value="reserve" class="web-hr-secondary" <?= !$templates['reserve']?'disabled':'' ?>>Reserve &amp; Send Notice</button>
    </form>
   </article>
   <article class="intake-decision-choice web-hr-decision" data-web-decision="decline"><h3>Decline screening</h3><p>Record a screening decline and send the institutional outcome notice.</p>
    <p class="intake-template-note"><?= $templates['decline']?'Template: '.$h($templates['decline']['name']):'No active screening-decline template. Activate one in Templates.' ?></p>
    <form method="post" class="intake-decision-form"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>">
     <label class="intake-field"><span class="intake-label">Decline reason (HR record)</span><textarea name="reason" rows="3" maxlength="2000" required></textarea></label>
     <button name="action" value="decline" class="web-hr-danger" <?= !$templates['decline']?'disabled':'' ?>>Decline &amp; Send Outcome</button>
    </form>
   </article>
  </div>
 <?php endif; ?>
 <p class="intake-decision-help"><a href="<?= $h(BASE_URL) ?>/communications/index.php?applicant=<?= (int)$draft['official_applicant_id'] ?>&amp;view=outgoing">View outgoing history</a> · <a href="<?= $h(BASE_URL) ?>/communications/templates.php">Manage official templates</a><?php if($draft['review_status']==='invited' || !empty($draft['communication_id'])): ?> · <a href="<?= $h(BASE_URL) ?>/intake/index.php?queue=invitations">Invitation follow-ups</a><?php endif; ?></p>
</section>
</div><!-- screening decision panel -->
</div><!-- review panels -->
<?php endif; ?>
</div></main>
<script src="<?= $h(BASE_URL) ?>/public/assets/js/web-applications.js?v=4" defer></script>
<?php require_once __DIR__.'/../app/views/layouts/footer.php'; ?>
