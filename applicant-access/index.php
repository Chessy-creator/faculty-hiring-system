<?php
/** Public, account-free application registration; internal HR pages are never included. */
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/helpers/csrf.php';
require_once __DIR__.'/../app/services/WebApplicationService.php';
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self' https://cdnjs.cloudflare.com; worker-src 'self' blob: https://cdnjs.cloudflare.com; connect-src 'self' https://cdnjs.cloudflare.com; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
// Public analysis requests must never return PHP notices or HTML instead of JSON.
$isAnalysisAjax=$_SERVER['REQUEST_METHOD']==='POST' && (
 ($_POST['action']??'')==='analyze' || (($_POST['action']??'')==='retry_failed' && ($_POST['_ajax']??'')==='1')
);
if($isAnalysisAjax){
 define('FHS_WEB_PUBLIC_AI',true);
 ini_set('display_errors','0');ob_start();
}
try{$svc=new WebApplicationService();}
catch(Throwable $ex){
 if(!$isAnalysisAjax)throw $ex;
 error_log('Applicant analysis setup: '.$ex->getMessage());
 if(ob_get_length())ob_clean();
 header('Content-Type: application/json; charset=UTF-8');http_response_code(503);
 echo json_encode(['error'=>'The application service is unavailable. Please try again later.']);exit;
}
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$draftId=(int)($_SESSION['web_application_draft']??0);
$secret=(string)($_SESSION['web_application_secret']??'');
// Pre-upload advisory. Do not reveal other applicants' identities or channels.
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='duplicate_check'){
 header('Content-Type: application/json; charset=UTF-8');
 header('Cache-Control: no-store, private');
 try {
  $expected=(string)($_SESSION['_csrf_token']??'');
  $received=$_POST['_csrf_token']??null;
  if(!is_string($received)||$expected===''||!hash_equals($expected,$received)){
   http_response_code(403);throw new RuntimeException('Security token expired. Reload the page.');
  }
  echo json_encode(['possible_duplicate'=>$svc->hasPriorApplication($_POST)],JSON_THROW_ON_ERROR);
 }catch(Throwable $ex){
  error_log('Public duplicate check: '.$ex->getMessage());
  if(http_response_code()!==403)http_response_code(429);
  echo json_encode(['error'=>'The check is temporarily unavailable. You can continue your application or contact HR.']);
 }
 exit;
}
$draft=$draftId?$svc->sessionDraft($draftId,$secret):null;
if(!$draft){unset($_SESSION['web_application_draft'],$_SESSION['web_application_secret']);$draftId=0;}
$error='';$notice='';
if(isset($_GET['pdf_text_source'])){
 try{
  if(!$draft)throw new RuntimeException('Application session expired.');
  $path=$svc->pdfTextSource($draftId,$secret,(int)$_GET['pdf_text_source']);
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="application-document.pdf"');
  header('Content-Length: '.filesize($path));
  readfile($path);
 }catch(Throwable $ex){error_log('Applicant PDF preparation: '.$ex->getMessage());http_response_code(404);header('Content-Type: text/plain; charset=UTF-8');echo 'The saved PDF is unavailable.';}
 exit;
}
if($isAnalysisAjax){
 header('Content-Type: application/json; charset=UTF-8');
 try{
  // The standard form CSRF helper exits with plain text on failure. For AJAX,
  // validate here and return JSON instead so the client can recover safely.
  $expected=(string)($_SESSION['_csrf_token']??'');
  $received=$_POST['_csrf_token']??null;
  if(!is_string($received)||$received===''||$expected===''||!hash_equals($expected,$received)){
   http_response_code(403);
   throw new RuntimeException('Security token expired. Reload the page before retrying.');
  }
  if(!$draft){http_response_code(403);throw new RuntimeException('Your application session expired. Reload the page.');}
  // Release the browser session lock during slow Gemini requests.
  session_write_close();
  $result=($_POST['action']??'')==='retry_failed'
   ?$svc->retryFailedFile($draftId,$secret,(int)($_POST['file_id']??0),$_FILES['source_pdf']??[],$_POST['browser_text']??null)
   :$svc->analyzeOne($draftId,$secret);
  // Count actual failures so the browser never labels a failed retry as success.
  $errors=(array)($result['errors']??[]);
  $quotaLimited=(bool)array_filter($errors,static fn($e)=>is_string($e)&&preg_match('/(?:HTTP 429|rate.limit|quota|resource.exhausted)/i',$e));
  if(ob_get_length())ob_clean();
  echo json_encode(['processed'=>(int)($result['processed']??0),'pending'=>!empty($result['pending']),'busy'=>!empty($result['busy']),'errors'=>count($errors),'quota_limited'=>$quotaLimited],JSON_THROW_ON_ERROR);
 }catch(Throwable $ex){
  error_log('Applicant web analysis: '.$ex->getMessage());
  if(http_response_code()<400)http_response_code(422);
  if(ob_get_length())ob_clean();
  $message=http_response_code()===403?'Your session expired. Reload this page before retrying.':'Analysis could not be completed. Reload to check the document status, then retry if needed.';
  echo json_encode(['error'=>$message],JSON_THROW_ON_ERROR);
 }
 exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  // PHP may silently discard all form fields when the multipart request exceeds
  // post_max_size; report the actual constraint instead of a misleading CSRF error.
  $setting=trim((string)ini_get('post_max_size'));
  $requestBytes=(int)($_SERVER['CONTENT_LENGTH']??0);
  if($requestBytes>0 && preg_match('/^([0-9]+(?:\.[0-9]+)?)([KMG]?)$/i',$setting,$limitParts)){
   $multiplier=match(strtoupper($limitParts[2])){'G'=>1073741824,'M'=>1048576,'K'=>1024,default=>1};
   if($requestBytes>(float)$limitParts[1]*$multiplier)
    throw new RuntimeException('The selected documents exceed this server\'s PHP request limit ('.$setting.'). Select fewer files or contact HR to increase post_max_size.');
  }
  verifyCsrfToken($_POST['_csrf_token']??null);
  $action=(string)($_POST['action']??'');
  if($action==='start'){
   if($draft)throw new RuntimeException('Continue your current application first.');
   session_regenerate_id(true);
   $secret=bin2hex(random_bytes(32));
   $draftId=$svc->begin($_POST,$_FILES['documents']??[],$secret);
   $_SESSION['web_application_draft']=$draftId;$_SESSION['web_application_secret']=$secret;
   header('Location: '.BASE_URL.'/applicant-access/index.php');exit;
  }
  if(!$draft)throw new RuntimeException('Your application session expired. Please start again.');
  if($action==='cancel_unsubmitted'){
   $svc->cancelUnsubmitted($draftId,$secret);
   unset($_SESSION['web_application_draft'],$_SESSION['web_application_secret']);
   session_regenerate_id(true);
   header('Location: '.BASE_URL.'/applicant-access/index.php?cancelled=1');exit;
  }
  if($action==='save_review'){$svc->saveReview($draftId,$secret,$_POST);$notice='Your details and qualification edits were saved. Confirm them and verify your email to submit.';}
  elseif($action==='add_qualification'){$svc->addQualification($draftId,$secret,$_POST);$notice='Qualification added. Review and confirm all qualifications before submitting.';}
  elseif($action==='replace_document'){$svc->replaceDocument($draftId,$secret,(int)($_POST['file_id']??0),$_FILES['replacement']??[],$_POST['browser_text']??null);$notice='Document replaced. Its extracted evidence will be refreshed.';}
  elseif($action==='retry_failed_all'){
   // HTML fallback: one file per request to avoid shared-hosting timeouts.
   // The JavaScript enhancement processes the full failed set sequentially.
   $failed=array_values(array_filter($svc->files($draftId),static fn($f)=>($f['extraction_status']??'')==='failed'));
   if(!$failed)$notice='No failed analyses remain.';
   else {
    $result=$svc->retryFailedFile($draftId,$secret,(int)$failed[0]['id']);
    $notice=!empty($result['busy'])?'Another analysis is in progress. Try again shortly.':'One failed document was retried. Review the results, then retry any remaining failed analyses.';
   }
  }
  elseif($action==='retry_failed'){
   $result=$svc->retryFailedFile($draftId,$secret,(int)($_POST['file_id']??0));
   $notice=!empty($result['busy'])?'Another analysis is in progress. Please retry shortly.':(!empty($result['errors'])?'The analysis could not finish. You may retry later or enter information manually.':'Document analysis finished. Review the results before submitting.');
  }
  elseif($action==='request_code'){$svc->requestCode($draftId,$secret,$_POST);$notice='A six-digit verification code was requested. Please check your email.';}
  elseif($action==='resend_code'){$svc->requestCode($draftId,$secret);$notice='A new verification code was requested.';}
  elseif($action==='edit_again'){$svc->changeBeforeVerification($draftId,$secret);$notice='You may edit your application. A previous verification code will no longer work.';}
  elseif($action==='verify_code'){$svc->confirmCode($draftId,$secret,trim((string)($_POST['code']??'')));$notice='Application submitted successfully.';}
  elseif($action==='restart'){
   if($draft['status']!=='submitted')throw new RuntimeException('Complete your current application first.');
   unset($_SESSION['web_application_draft'],$_SESSION['web_application_secret']);
   header('Location: '.BASE_URL.'/applicant-access/index.php');exit;
  }else throw new RuntimeException('Unknown application action.');
  header('Location: '.BASE_URL.'/applicant-access/index.php?notice=1');exit;
 }catch(Throwable $ex){$error=($ex instanceof PDOException || $ex instanceof Error) ? 'The application could not be processed. Please retry or contact HR.' : $ex->getMessage();error_log('Applicant access action: '.$ex->getMessage());}
}
$draft=$draftId?$svc->sessionDraft($draftId,$secret):null;
$positions=$svc->positions();
$publicPotentialDuplicate=false;
if($draft && in_array($draft['status'],['preparing','awaiting_email'],true)){
 try {
  require_once __DIR__.'/../app/services/ApplicantDuplicateService.php';
  $publicProfile=(array)(json_decode((string)$draft['profile_json'],true)?:[]);
  $publicPotentialDuplicate=(new ApplicantDuplicateService())->eligibility($publicProfile+['position_id'=>(int)$draft['position_id']],$draftId)['blocked'];
 }catch(Throwable $ex){error_log('Applicant duplicate warning: '.$ex->getMessage());}
}
$profile=$draft?PersonnelFormatting::profile((array)(json_decode((string)$draft['profile_json'],true)?:[])):[];
$nameWarning=ApplicantNameReview::warning($profile);
$aiProfile=$draft?(array)(json_decode((string)$draft['extracted_profile_json'],true)?:[]):[];
$files=$draft?$svc->files($draftId):[];
$qualifications=$draft?$svc->qualifications($draftId):[];
$pending=$draft&&$draft['status']==='preparing'?(new IntakeVerificationService())->hasPendingAutomaticAnalysis($draftId):false;
$failedFileIds=array_values(array_map(static fn($file)=>(int)$file['id'],array_filter($files,static fn($file)=>($file['extraction_status']??'')==='failed')));
$failedCount=count($failedFileIds);
$completedCount=count(array_filter($files,static fn($file)=>($file['extraction_status']??'')==='completed'));
$pendingCount=count(array_filter($files,static fn($file)=>in_array(($file['extraction_status']??''),['pending','processing'],true)));
$labels=['edu_1'=>'Education 1 (school, course, year)','employment_1'=>'Employment 1 (employer, role, dates)','training_1'=>'Training 1 (title, provider, date)','teaching_1'=>'Teaching experience 1','skills_primary'=>'Primary skills','skills_secondary'=>'Secondary skills'];
$fieldLabel=static fn($k)=>$labels[$k]??ucwords(str_replace('_',' ',$k));
$fieldInput=static function(string $field,string $value) use ($h,$fieldLabel):string {
 $required=in_array($field,['first_name','last_name','email','phone'],true)||isset(WebApplicationService::REQUIRED_REVIEW_FIELDS[$field]);
 $mark=$required?' *':'';
 $requiredAttr=$required?' required':'';
 $label=$h($fieldLabel($field).$mark);$name=$h($field);$max=(int)IntakeVerificationService::FIELDS[$field];
 if($field==='citizenship_status'){$options=['','Filipino citizen','Dual citizen','Foreign national'];$markup='<select name="'.$name.'"'.$requiredAttr.'>';foreach($options as $option)$markup.='<option value="'.$h($option).'"'.($value===$option?' selected':'').'>'.$h($option?:'Choose one').'</option>';return '<label><span>'.$label.'</span>'.$markup.'</select></label>';}
 if($field==='work_authorization_status'){$options=['','Not applicable','Citizen / no permit required','Permanent resident','Valid work permit / visa held','Work permit / visa required','Sponsorship required','Other / to be verified'];$markup='<select name="'.$name.'"'.$requiredAttr.'>';foreach($options as $option)$markup.='<option value="'.$h($option).'"'.($value===$option?' selected':'').'>'.$h($option?:'Choose one').'</option>';return '<label><span>'.$label.'</span>'.$markup.'</select></label>';}
 $type=$field==='date_of_birth'?'date':($field==='email'?'email':(str_contains($field,'phone')?'tel':'text'));
 if(preg_match('/^(edu_|employment_|training_|teaching_|reference_)/',$field))return '<label class="wide"><span>'.$label.'</span><textarea name="'.$name.'" maxlength="'.$max.'" rows="2"'.$requiredAttr.'>'.$h($value).'</textarea></label>';
 $isMobile=in_array($field,['phone','emergency_phone'],true);
 $dateAttr=$field==='date_of_birth'?' max="'.date('Y-m-d').'"':'';
 $mobileAttr=$isMobile?' data-ph-mobile inputmode="numeric" pattern="(?:\+?63 ?|0)?9[0-9]{2} ?[0-9]{3} ?[0-9]{4}" title="Enter a Philippine mobile number, e.g. +63 923 443 4362" placeholder="+63 923 443 4362"':'';
 return '<label><span>'.$label.'</span><input type="'.$type.'" name="'.$name.'" maxlength="'.($isMobile?22:$max).'"'.$mobileAttr.$dateAttr.' value="'.$h($value).'"'.$requiredAttr.'></label>';
};
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Faculty Application | STI College Marikina</title>
<link rel="stylesheet" href="<?= $h(BASE_URL) ?>/public/assets/css/applicant-access.css?v=11">
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" defer></script>
<link rel="stylesheet" href="<?= $h(BASE_URL) ?>/public/assets/css/form-validation.css?v=2">
<script src="<?= $h(BASE_URL) ?>/public/assets/js/form-validation.js?v=5" defer></script>
<script src="<?= $h(BASE_URL) ?>/public/assets/js/personnel-formatting.js?v=1" defer></script>
<script src="<?= $h(BASE_URL) ?>/public/assets/js/applicant-access.js?v=20" defer></script></head>
<body class="web-application-public">
<header class="web-app-header"><div><a class="web-brand" href="<?= $h(BASE_URL) ?>/applicant-access/index.php">Faculty Application Portal</a><p>STI College Marikina · Online Faculty Application</p></div></header>
<main class="web-app-shell">
<div class="web-app-intro"><h1><?= !$draft?'Apply for a faculty position':($draft['status']==='submitted'?'Application successfully submitted':($draft['status']==='awaiting_email'?'Verify your email address':'Review and confirm your application')) ?></h1>
<p><?= !$draft?'Enter your details and upload your documents. The system will help extract information for your review. No account is required.':($draft['status']==='submitted'?'Your application is ready for HR screening. You will receive a separate invitation by email only if HR approves your application.':'You are responsible for reviewing and correcting the information before final submission. An application is not a hiring decision.') ?></p></div>
<?php if($error):?><div class="web-app-alert web-app-error" role="alert"><?= $h($error) ?></div><?php elseif(isset($_GET['cancelled'])):?><div class="web-app-alert web-app-success" role="status">Your unsubmitted application and its uploaded documents have been cancelled. You can start a new application below.</div><?php elseif($notice||isset($_GET['notice'])):?><div class="web-app-alert web-app-success" role="status"><?= $h($notice?:'Your changes have been saved.') ?></div><?php endif; ?>
<?php if(!$draft): ?>
<div class="web-app-progress"><span class="current">1. Details & documents</span><span>2. AI review & corrections</span><span>3. Email verification</span></div>
<form method="post" enctype="multipart/form-data" class="web-app-panel web-app-form" data-upload-form>
<input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><input type="hidden" name="action" value="start">
<div class="web-honeypot" aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div>
<h2>Application information</h2><p class="web-app-help">Complete the required fields. You can review additional PIS fields after document analysis.</p>
<p class="web-app-help">Enter your name as it appears on your records. Do not include the faculty position or job title in the name fields.</p>
<div class="web-app-grid"><label><span>First name *</span><input name="first_name" required maxlength="100" autocomplete="given-name" value="<?= $h($_POST['first_name']??'') ?>"></label><label><span>Middle name</span><input name="middle_name" maxlength="100" value="<?= $h($_POST['middle_name']??'') ?>"></label><label><span>Last name *</span><input name="last_name" required maxlength="100" autocomplete="family-name" value="<?= $h($_POST['last_name']??'') ?>"></label><label><span>Personal email *</span><input name="email" type="email" required maxlength="150" autocomplete="email" value="<?= $h($_POST['email']??'') ?>"></label><label><span>Phone number *</span><input name="phone" type="tel" required maxlength="16" inputmode="numeric" autocomplete="tel" data-ph-mobile pattern="(?:\+?63 ?|0)?9[0-9]{2} ?[0-9]{3} ?[0-9]{4}" title="Enter a Philippine mobile number, e.g. +63 923 443 4362" placeholder="+63 923 443 4362" value="<?= $h($_POST['phone']??'') ?>"></label><label><span>Faculty position *</span><select name="position_id" required><option value="">Select a position</option><?php foreach($positions as $position):?><option value="<?= (int)$position['id'] ?>" <?= (int)($_POST['position_id']??0)===(int)$position['id']?'selected':'' ?>><?= $h(($position['department_name']??'').' — '.$position['name']) ?></option><?php endforeach;?></select></label><label><span>Employment preference *</span><select name="employment_type" required><option value="">Select</option><option value="full_time" <?= ($_POST['employment_type']??'')==='full_time'?'selected':'' ?>>Full-time</option><option value="part_time" <?= ($_POST['employment_type']??'')==='part_time'?'selected':'' ?>>Part-time</option></select></label></div>
<div class="web-app-duplicate-warning" data-public-duplicate-warning role="status" aria-live="polite" hidden>
 <strong>Application eligibility restriction</strong>
 <p>An existing application or reapplication restriction may apply. You cannot submit another application at this time. Contact HR if you need assistance.</p>
</div>
<h2>Upload supporting documents</h2>
<p class="web-app-help">Add all documents at once or in batches. Your <strong>CV and TOR are required</strong>; PRC, certificates and other documents are optional. Documents are kept private and available only to authorized recruitment staff.</p>
<div class="web-app-upload-instructions" id="web-app-upload-instructions">
 <strong>Recommended filename format: FirstName_LastName_DOCUMENT_TYPE.extension</strong>
 <ul>
  <li><code>FirstName_LastName_CV.pdf</code> <span>— Resume / CV (required document)</span></li>
  <li><code>FirstName_LastName_TOR.pdf</code> <span>— Transcript of Records (required document)</span></li>
  <li><code>FirstName_LastName_PRC.pdf</code> <span>— PRC license (optional)</span></li>
  <li><code>FirstName_LastName_CERT_01.pdf</code> <span>— Certificate (CERT_02, CERT_03, etc.)</span></li>
  <li><code>FirstName_LastName_OTHER_01.pdf</code> <span>— Other document (OTHER_02, OTHER_03, etc.)</span></li>
 </ul>
 <p class="web-app-file-formats"><strong>Accepted:</strong> PDF (.pdf), JPEG (.jpg, .jpeg), PNG (.png), Word (.docx). <strong>Not accepted:</strong> legacy Word (.doc), Excel (.xls, .xlsx), TXT, HEIC, TIFF, ZIP/RAR, executable files or other formats. <strong>Limits:</strong> 5 MB per file, 20 MB combined, up to 12 files. A CV and TOR are required.</p>
 <div class="web-app-quality-note" role="note">
  <strong>Document readability reminder</strong>
  <p>Please upload clear, complete and properly oriented documents. Blurry, low-resolution, dark, or cropped images and scanned PDFs may cause Gemini AI to miss details or suggest incorrect information. Check that all text is readable.</p>
 </div>
</div>
<label class="web-app-dropzone" data-document-dropzone for="web-app-documents-input">
 <span class="web-app-dropzone-icon" aria-hidden="true">⇧</span>
 <strong>Drag and drop documents here</strong>
 <span>or <span class="web-app-browse-text">browse files</span> to choose multiple documents</span>
 <small>Accepted formats: PDF, JPG, JPEG, PNG, DOCX</small>
 <input id="web-app-documents-input" name="documents[]" data-validation-label="Supporting documents" type="file" accept=".pdf,.jpg,.jpeg,.png,.docx" multiple required aria-describedby="web-app-upload-instructions web-app-upload-status">
</label>
<div data-document-files class="web-app-selected-files" aria-live="polite"><p class="web-app-file-empty">No documents selected yet.</p></div>
<label class="web-app-check"><input type="checkbox" name="acknowledge_preparation" data-validation-label="Recruitment and AI processing acknowledgement" value="1" required> I understand my personal information and documents will be stored for faculty recruitment, and Gemini AI may analyze uploaded documents to suggest information for me to review. I will check and correct all suggestions before submission.</label>
<p id="web-app-upload-status" class="web-app-upload-status" role="status" aria-live="polite"></p>
<div class="web-app-actions"><button type="submit" class="web-app-btn-primary">Save and process documents</button></div></form>
<dialog class="web-app-quality-dialog" id="web-app-quality-dialog" aria-labelledby="web-app-quality-title" aria-describedby="web-app-quality-description">
 <div class="web-app-quality-dialog-content">
  <span class="web-app-quality-dialog-icon" aria-hidden="true">!</span>
  <h2 id="web-app-quality-title">Please check your document quality</h2>
  <p id="web-app-quality-description">Before processing, make sure every uploaded document is clear, complete, and easy to read. Blurry, low-resolution, dark, or cropped images and scanned PDFs can lead to missing or incorrect AI-extracted details.</p>
  <p class="web-app-quality-dialog-tip">You will still need to review and correct any AI-suggested information in the next step.</p>
  <div class="web-app-quality-dialog-actions">
   <button type="button" class="web-app-btn-secondary" data-quality-back>Go back and check files</button>
   <button type="button" class="web-app-btn-primary" data-quality-confirm>I have checked — continue</button>
  </div>
 </div>
</dialog>
<?php elseif($draft['status']==='submitted'): ?>
<section class="web-app-panel web-app-confirmed"><div class="web-app-complete-icon" aria-hidden="true">✓</div><h2>Thank you for your application</h2><p>Your application details, uploaded documents and qualifications have been saved for HR screening. There is no examination date yet.</p><p class="web-app-reference">Reference number: <strong><?= $h($draft['reference_code']) ?></strong></p><p>HR will decide whether to send an official recruitment invitation. Check your email for any instructions or schedule proposal. You do not need to submit again.</p><form method="post"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><button class="web-app-btn-secondary" name="action" value="restart">Start another application</button></form></section>
<?php elseif($draft['status']==='awaiting_email'): ?>
<div class="web-app-progress"><span>1. Details & documents</span><span>2. AI review & corrections</span><span class="current">3. Email verification</span></div>
<?php if($publicPotentialDuplicate):?><div class="web-app-duplicate-warning" role="status"><strong>Application eligibility restriction</strong><p>An existing application or reapplication restriction may apply. Contact HR for assistance before continuing.</p></div><?php endif;?>
<div class="web-app-stage-tools"><form method="post" data-cancel-application><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><button type="submit" name="action" value="cancel_unsubmitted" class="web-app-btn-secondary web-app-cancel-btn">Cancel application &amp; start over</button></form><span>Your unsubmitted details and uploads will be deleted if you cancel.</span></div>
<section class="web-app-panel"><h2>Confirm ownership of your email</h2><p>Enter the six-digit code requested for <strong><?= $h($draft['sender_email']) ?></strong>. Codes expire after 10 minutes.</p><form method="post" class="web-app-code-form"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><label><span>Verification code</span><input type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" name="code" autocomplete="one-time-code" required></label><button class="web-app-btn-primary" name="action" value="verify_code">Confirm and submit application</button></form>
<div class="web-app-actions"><form method="post"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><button class="web-app-btn-secondary" name="action" value="resend_code">Request another code</button></form><form method="post"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><button class="web-app-btn-secondary" name="action" value="edit_again">Edit my information</button></form></div></section>
<?php else: ?>
<div class="web-app-progress"><span>1. Details & documents</span><span class="current">2. AI review & corrections</span><span>3. Email verification</span></div>
<?php if($publicPotentialDuplicate):?><div class="web-app-duplicate-warning" role="status"><strong>Application eligibility restriction</strong><p>An existing application or reapplication restriction may apply. Contact HR for assistance before continuing.</p></div><?php endif;?>
<div class="web-app-stage-tools"><form method="post" data-cancel-application><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><button type="submit" name="action" value="cancel_unsubmitted" class="web-app-btn-secondary web-app-cancel-btn">Cancel application &amp; start over</button></form><span>Your unsubmitted details and uploads will be deleted if you cancel.</span></div>
<div class="web-app-summary"><strong>Application <?= $h($draft['reference_code']) ?></strong><span><?= $h($draft['sender_email']) ?></span></div>
<?php
$profileSections=[
 ['slug'=>'personal','title'=>'Personal information','fields'=>WebApplicationService::PROFILE_GROUPS['Personal information']],
 ['slug'=>'contact','title'=>'Contact and address','fields'=>WebApplicationService::PROFILE_GROUPS['Contact and address']],
 ['slug'=>'background','title'=>'Education and professional background','fields'=>WebApplicationService::PROFILE_GROUPS['Education and professional background']],
 ['slug'=>'other','title'=>'Other PIS details (optional)','fields'=>WebApplicationService::PROFILE_GROUPS['Other PIS details (optional)']],
];
$analysisMessage=$pending?'Automatic analysis is in progress. Keep this tab open until your documents finish processing.'
 :($failedCount>0?($failedCount===1?'1 document could not be analyzed.':' '.$failedCount.' documents could not be analyzed.').' Use Retry failed analyses to process only those files, or enter information manually.'
 :($completedCount>0?'Document analysis completed. Review the suggested information and qualifications below.':'No document analysis has completed yet. You may review and enter information manually.'));
?>
<div class="web-app-review-shell" data-review-shell>
<section class="web-app-panel web-app-review-summary">
 <div class="web-app-review-summary-grid">
  <div class="web-app-review-stat"><span>Application</span><strong><?= $h($draft['reference_code']) ?></strong></div>
  <div class="web-app-review-stat"><span>Email</span><strong><?= $h($draft['sender_email']) ?></strong></div>
  <div class="web-app-review-stat"><span>Uploaded documents</span><strong><?= count($files) ?></strong></div>
  <div class="web-app-review-stat"><span>Extracted qualifications</span><strong><?= count($qualifications) ?></strong></div>
 </div>
 <p class="web-app-review-summary-note">Review one section at a time using the tabs below. This keeps the applicant form shorter, cleaner, and easier to verify before final submission.</p>
</section>
<nav class="web-app-review-tabs" aria-label="Application review sections" role="tablist">
 <button type="button" class="web-app-review-tab" id="review-tab-documents" data-review-nav-target="documents" role="tab" aria-controls="review-documents" aria-selected="true">Documents</button>
 <button type="button" class="web-app-review-tab" id="review-tab-personal" data-review-nav-target="personal" role="tab" aria-controls="review-personal" aria-selected="false">Personal information</button>
 <button type="button" class="web-app-review-tab" id="review-tab-contact" data-review-nav-target="contact" role="tab" aria-controls="review-contact" aria-selected="false">Contact &amp; address</button>
 <button type="button" class="web-app-review-tab" id="review-tab-background" data-review-nav-target="background" role="tab" aria-controls="review-background" aria-selected="false">Background</button>
 <button type="button" class="web-app-review-tab" id="review-tab-other" data-review-nav-target="other" role="tab" aria-controls="review-other" aria-selected="false">Other details</button>
 <button type="button" class="web-app-review-tab" id="review-tab-qualifications" data-review-nav-target="qualifications" role="tab" aria-controls="review-qualifications" aria-selected="false">Qualifications</button>
 <button type="button" class="web-app-review-tab" id="review-tab-manual" data-review-nav-target="manual" role="tab" aria-controls="review-manual" aria-selected="false">Manual qualification</button>
 <button type="button" class="web-app-review-tab" id="review-tab-declaration" data-review-nav-target="declaration" role="tab" aria-controls="review-declaration" aria-selected="false">Declaration</button>
</nav>
<section class="web-app-panel web-app-review-section is-active" id="review-documents" data-review-section="documents" role="tabpanel" aria-labelledby="review-tab-documents">
 <div class="web-app-section-heading"><h2>Your uploaded documents</h2><p class="web-app-help">Gemini analyzes eligible documents to suggest PIS details and qualifications. Review all suggestions carefully. Failed analysis does not prevent manual entry. Replacement files can use any ordinary filename with a permitted extension. They keep the document type of the item being replaced.</p></div>
 <div id="web-app-ai-status" class="web-app-ai-status<?= !$pending && $failedCount>0?' is-error':'' ?>" data-analyze-url="<?= $h(BASE_URL) ?>/applicant-access/index.php" data-csrf="<?= $h(csrfToken()) ?>" data-pending="<?= $pending?'1':'0' ?>" data-total="<?= count($files) ?>" data-completed="<?= $completedCount ?>" data-failed="<?= $failedCount ?>" role="status" aria-live="polite"><?= $h(trim($analysisMessage)) ?></div>
 <?php if($failedCount>0): ?>
 <form method="post" class="web-app-retry-all" data-retry-all-form data-failed-ids="<?= $h(implode(',',$failedFileIds)) ?>" data-pdf-ids="<?= $h(implode(',',array_column(array_values(array_filter($files,static fn($f)=>(($f['extraction_status']??'')==='failed' && strtolower(pathinfo((string)$f['original_filename'],PATHINFO_EXTENSION))==='pdf'))),'id'))) ?>"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><button type="submit" name="action" value="retry_failed_all" class="web-app-btn-secondary" data-retry-all-button <?= $pending?'disabled title="Wait for the current automatic analysis to finish"':'' ?>>Retry failed analyses (<?= $failedCount ?>)</button><button type="button" class="web-app-btn-secondary" data-stop-retries hidden>Stop remaining retries</button><button type="button" class="web-app-btn-secondary" data-refresh-status>Refresh status</button><span class="web-app-retry-hint">Only failed documents will be retried. Completed analyses stay unchanged.</span></form>
 <?php endif; ?>
 <div class="web-app-documents"><?php foreach($files as $f):$state=(string)($f['extraction_status']??'pending');?><div class="web-app-document"><div class="web-app-doc-description"><strong><?= $h($f['original_filename']) ?></strong><small><?= $h(ucwords(str_replace('_',' ',(string)$f['document_type']))) ?> · <span class="web-app-extraction-state <?= $state==='completed'?'is-complete':($state==='failed'?'is-failed':'is-pending') ?>"><?= $h($state==='completed'?'Analysis completed':($state==='failed'?'Analysis failed':'Awaiting analysis')) ?></span></small><?php if($state==='failed'):?><span class="web-app-warning">This file could not be analyzed. Use the retry button above, or enter the missing qualifications manually.</span><?php endif;?></div>
 <div class="web-app-document-actions">
 <form method="post" enctype="multipart/form-data" class="web-app-replace" data-replace-form><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>"><label><span>Replace document</span><input type="file" name="replacement" accept=".pdf,.jpg,.jpeg,.png,.docx" required></label><button class="web-app-btn-secondary" name="action" value="replace_document">Replace</button></form>
 </div></div><?php endforeach;?></div>
 <div class="web-app-section-actions"><span class="web-app-section-note">You can replace or retry documents if needed, or continue without replacing any files.</span><button type="button" class="web-app-btn-secondary" data-review-next="personal">Continue to Personal information →</button></div>
</section>
<form method="post" class="web-app-form" id="web-app-review-form" novalidate data-qualification-count="<?= count($qualifications) ?>"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>">
<?php foreach($profileSections as $index=>$section):$group=$section['title'];$fields=$section['fields'];$slug=$section['slug']; ?>
<section class="web-app-panel web-app-review-section" id="review-<?= $h($slug) ?>" data-review-section="<?= $h($slug) ?>" role="tabpanel" aria-labelledby="review-tab-<?= $h($slug) ?>" hidden>
 <div class="web-app-section-heading"><h2><?= $h($group) ?></h2><p class="web-app-help"><?= $slug==='other'?'These details are optional. If you enter an emergency contact, complete their name, relationship and phone number. References may be left blank.':'Review and correct the AI-suggested information. Fields marked * are required; other fields may be left blank when not applicable.' ?></p></div>
 <div class="web-app-grid"><?php foreach($fields as $field):$value=(string)($profile[$field]??'');echo $fieldInput($field,$value);endforeach;?></div>
 <?php if($slug==='personal'):?>
 <p class="web-app-name-note">The first, middle and last names are taken from what you enter, not replaced by Gemini. Do not include the teaching position in any name field.</p>
 <div class="web-app-name-warning" data-name-review-warning role="status" <?= $nameWarning===''?'hidden':'' ?>>
  <strong>Please check your applicant name</strong>
  <p data-name-review-message><?= $h($nameWarning) ?></p>
  <label class="web-app-check"><input type="checkbox" name="confirm_unusual_name" data-validation-label="Unusual name confirmation" value="1" data-name-review-confirm> I checked these name fields against my records and confirm that this spelling is intentional.</label>
 </div>
 <div class="web-app-grid web-app-meta"><label><span>Faculty position *</span><select name="position_id" required><?php foreach($positions as $position):?><option value="<?= (int)$position['id'] ?>" <?= (int)$draft['position_id']===(int)$position['id']?'selected':'' ?>><?= $h(($position['department_name']??'').' — '.$position['name']) ?></option><?php endforeach;?></select></label><label><span>Employment preference *</span><select name="employment_type" required><option value="full_time" <?= $draft['employment_type']==='full_time'?'selected':'' ?>>Full-time</option><option value="part_time" <?= $draft['employment_type']==='part_time'?'selected':'' ?>>Part-time</option></select></label></div><?php endif; ?>
 <div class="web-app-section-actions"><?php if($slug==='personal'):?><button type="button" class="web-app-btn-secondary" data-review-prev="documents">← Back to Documents</button><?php elseif($slug==='contact'):?><button type="button" class="web-app-btn-secondary" data-review-prev="personal">← Back to Personal information</button><?php elseif($slug==='background'):?><button type="button" class="web-app-btn-secondary" data-review-prev="contact">← Back to Contact &amp; address</button><?php else:?><button type="button" class="web-app-btn-secondary" data-review-prev="background">← Back to Background</button><?php endif; ?><?php if($slug==='personal'):?><button type="button" class="web-app-btn-secondary" data-review-next="contact">Continue to Contact &amp; address →</button><?php elseif($slug==='contact'):?><button type="button" class="web-app-btn-secondary" data-review-next="background">Continue to Background →</button><?php elseif($slug==='background'):?><button type="button" class="web-app-btn-secondary" data-review-next="other">Continue to Other details →</button><?php else:?><button type="button" class="web-app-btn-secondary" data-review-next="qualifications">Continue to Qualifications →</button><?php endif; ?></div>
</section>
<?php endforeach; ?>
<section class="web-app-panel web-app-review-section" id="review-qualifications" data-review-section="qualifications" role="tabpanel" aria-labelledby="review-tab-qualifications" hidden>
 <div class="web-app-section-heading"><h2>Extracted qualifications</h2><p class="web-app-help">Compare these suggestions with the uploaded documents. You can correct titles, institutions and descriptions. Qualifying evidence will remain marked <strong>applicant-confirmed, not HR-verified</strong>.</p></div>
 <?php if(!$qualifications):?><p class="web-app-warning">No qualifications are recorded yet. If AI cannot extract them, use the manual entry section below. At least one qualification is required for submission.</p><?php endif;?>
 <?php foreach($qualifications as $qual):$qid=(int)$qual['id'];?><fieldset class="web-app-qualification"><legend>Qualification <?= $qid ?> — <?= $h($qual['original_filename']??'Applicant provided') ?></legend><div class="web-app-grid"><label><span>Category</span><select name="qualifications[<?= $qid ?>][category]" required><?php foreach(['education','license','certification','training','teaching_experience','industry_experience','research','other'] as $category):?><option value="<?= $category ?>" <?= $qual['category']===$category?'selected':'' ?>><?= $h(ucwords(str_replace('_',' ',$category))) ?></option><?php endforeach;?></select></label><label><span>Qualification / degree / license title</span><input name="qualifications[<?= $qid ?>][title]" required maxlength="255" value="<?= $h($qual['title']) ?>"></label><label><span>Institution / issuer</span><input name="qualifications[<?= $qid ?>][institution]" maxlength="255" value="<?= $h($qual['institution']) ?>"></label><label><span>Date obtained (optional)</span><input type="date" name="qualifications[<?= $qid ?>][date_obtained]" value="<?= $h($qual['date_obtained']??'') ?>"></label><label><span>Expiry date (optional)</span><input type="date" name="qualifications[<?= $qid ?>][expiry_date]" value="<?= $h($qual['expiry_date']??'') ?>"></label><label class="wide"><span>Description / relevant details</span><textarea rows="2" name="qualifications[<?= $qid ?>][description]" maxlength="5000"><?= $h($qual['description']) ?></textarea></label></div></fieldset><?php endforeach;?>
 <label class="web-app-check"><input type="checkbox" name="confirm_qualifications" data-validation-label="Qualification review confirmation" value="1" required> I reviewed all the qualifications above and confirm that they accurately reflect my submitted documents.</label>
 <div class="web-app-section-actions"><button type="button" class="web-app-btn-secondary" data-review-prev="other">← Back to Other details</button><button type="button" class="web-app-btn-secondary" data-review-next="manual">Continue to Manual qualification →</button></div>
</section>
<section class="web-app-panel web-app-review-section" id="review-declaration" data-review-section="declaration" role="tabpanel" aria-labelledby="review-tab-declaration" hidden>
 <div class="web-app-section-heading"><h2>Declaration and email verification</h2><p class="web-app-help">Your submission will be used by STI College Marikina's authorized recruitment staff for faculty application screening. Uploaded documents and personal information are stored by the Faculty Hiring System. Submission does not guarantee employment or an interview. The institution should confirm the official privacy notice and document-retention policy before public launch.</p></div>
 <label class="web-app-check"><input type="checkbox" name="confirm_information" data-validation-label="Information accuracy confirmation" value="1" required> I reviewed the information and confirm that it is accurate and complete to the best of my knowledge.</label>
 <label class="web-app-check"><input type="checkbox" name="privacy_acknowledged" data-validation-label="Privacy acknowledgement" value="1" required> I acknowledge that the information and documents will be used for processing my faculty application.</label>
 <div class="web-app-section-actions"><button type="button" class="web-app-btn-secondary" data-review-prev="manual">← Back to Manual qualification</button><div class="web-app-actions"><button class="web-app-btn-secondary" name="action" value="save_review" type="submit" formnovalidate>Save my edits</button><button class="web-app-btn-primary" name="action" value="request_code" type="submit">Verify email &amp; submit</button></div></div>
</section></form>
<section class="web-app-panel web-app-review-section" id="review-manual" data-review-section="manual" role="tabpanel" aria-labelledby="review-tab-manual" hidden>
 <div class="web-app-section-heading"><h2>Add a missing qualification manually</h2><p class="web-app-help">Use this when AI extraction missed evidence, or if the service is unavailable. Select its supporting document.</p></div>
 <form method="post" class="web-app-form"><input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>"><div class="web-app-grid"><label><span>Source document</span><select name="file_id" required><option value="">Select document</option><?php foreach($files as $f):?><option value="<?= (int)$f['id'] ?>"><?= $h($f['original_filename']) ?></option><?php endforeach;?></select></label><label><span>Qualification category</span><select name="category" required><?php foreach(['education','license','certification','training','teaching_experience','industry_experience','research','other'] as $category):?><option value="<?= $category ?>"><?= $h(ucwords(str_replace('_',' ',$category))) ?></option><?php endforeach;?></select></label><label><span>Title</span><input name="title" maxlength="255" required></label><label><span>Institution / issuer</span><input name="institution" maxlength="255"></label><label><span>Date obtained (optional)</span><input type="date" name="date_obtained"></label><label><span>Expiry date (optional)</span><input type="date" name="expiry_date"></label><label class="wide"><span>Description</span><textarea name="description" rows="2" maxlength="5000"></textarea></label></div><div class="web-app-section-actions"><button type="button" class="web-app-btn-secondary" data-review-prev="qualifications">← Back to Qualifications</button><div class="web-app-actions"><button class="web-app-btn-secondary" name="action" value="add_qualification">Add qualification</button><button type="button" class="web-app-btn-secondary" data-review-next="declaration">Continue to Declaration →</button></div></div></form>
</section>
</div>
<?php endif; ?>
<p class="web-app-footer-note">Existing email applications remain available as an alternative. Contact the HR department if the portal or email verification is unavailable.</p>
</main>
<!-- Same blocking document-analysis pattern used by HR Applicant Intake. -->
<div class="web-app-analysis-overlay" id="web-app-analysis-overlay" role="dialog" aria-modal="true"
     aria-labelledby="web-app-analysis-title" aria-describedby="web-app-analysis-description"
     tabindex="-1" hidden>
  <div class="web-app-analysis-dialog">
    <span class="web-app-analysis-spinner" aria-hidden="true"></span>
    <span class="web-app-analysis-eyebrow">FACULTY APPLICATION · DOCUMENT ANALYSIS</span>
    <h2 id="web-app-analysis-title">Preparing applicant review</h2>
    <p id="web-app-analysis-description">Gemini is extracting information and qualifications from your uploaded documents.</p>
    <div class="web-app-analysis-progress" aria-hidden="true"><span></span></div>
    <p class="web-app-analysis-status" id="web-app-analysis-message" role="status" aria-live="polite">Starting document analysis…</p>
    <p class="web-app-analysis-note">Please keep this tab open until processing finishes.</p>
    <button type="button" class="web-app-btn-secondary web-app-analysis-stop" data-web-analysis-stop hidden>Stop remaining retries</button>
  </div>
</div>
</body></html>
