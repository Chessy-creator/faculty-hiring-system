<?php
require_once __DIR__.'/../app/config/app.php';
require_once __DIR__.'/../app/config/database.php';
require_once __DIR__.'/../app/helpers/csrf.php';
require_once __DIR__.'/../app/models/Workflow.php';
require_once __DIR__.'/../app/services/WorkflowService.php';
require_once __DIR__.'/../app/services/DemoTeachingRubric.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
$db=Database::getConnection();
$workflowService=new WorkflowService($db);
$scheduleBlock=null;
$guestMode=true;$slot=null;$error=null;$success=false;$confirmedName='';$nameProof='';$enteredName='';
$unavailable='This evaluation link is invalid, expired, all assigned guest evaluations are submitted, or the demonstration is no longer available. Contact the panel manager if needed.';
$demoId=filter_var($_GET['demo']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
$action=is_string($_POST['form_action']??null)?$_POST['form_action']:'';
if($_SERVER['REQUEST_METHOD']==='POST' && $action==='open'){
    verifyCsrfToken(is_string($_POST['_csrf_token']??null)?$_POST['_csrf_token']:null);
    $token=is_string($_POST['token']??null)?$_POST['token']:'';
    $slot=GuestDemoPanel::lookup($db,$token);
    if($slot){
        $_SESSION['guest_demo_tokens'][(int)$slot['demo_id']]=$token;
        header('Location: teaching-demo.php?demo='.(int)$slot['demo_id'],true,303);exit;
    }
    $error=$unavailable;
}
if($demoId){
    $token=$_SESSION['guest_demo_tokens'][$demoId]??'';
    $slot=is_string($token)?GuestDemoPanel::lookup($db,$token):null;
    if(!$slot || (int)$slot['demo_id']!==$demoId){$slot=null;unset($_SESSION['guest_demo_tokens'][$demoId]);$error=$unavailable;}
    if($slot)$scheduleBlock=$workflowService->demoScheduleBlockReason((int)$slot['hiring_process_id'],$slot['scheduled_at']??null);
    if($slot && $_SERVER['REQUEST_METHOD']==='POST' && in_array($action,['confirm_name','submit'],true)){
        verifyCsrfToken(is_string($_POST['_csrf_token']??null)?$_POST['_csrf_token']:null);
        $enteredName=is_string($_POST['guest_name']??null)?$_POST['guest_name']:'';
        try {
            if($scheduleBlock!==null)throw new RuntimeException($scheduleBlock);
            $name=GuestDemoPanel::validateName($enteredName);
            if(empty($_SESSION['guest_demo_name_secret']))$_SESSION['guest_demo_name_secret']=bin2hex(random_bytes(32));
            $expected=GuestDemoPanel::nameProof($token,$name,$_SESSION['guest_demo_name_secret']);
            if($action==='submit' && (!is_string($_POST['name_proof']??null) || !hash_equals($expected,$_POST['name_proof'])))throw new RuntimeException('Confirm your full name before completing the evaluation.');
            GuestDemoPanel::assertUnusedName($db,$demoId,$name);
            $confirmedName=$name;$nameProof=$expected;
            if($action==='submit'){
                $recommendation=is_string($_POST['recommendation']??null)?$_POST['recommendation']:'';
                $remarks=is_string($_POST['remarks']??null)?trim($_POST['remarks']):'';
                $scores=is_array($_POST['scores']??null)?$_POST['scores']:[];
                $result=$workflowService->submitGuestTeachingDemoEvaluation($token,$confirmedName,$scores,$recommendation,$remarks);
                if($result['success']){
                    // Do not consume the shared link or the browser session for remaining guests.
                    $_SESSION['guest_demo_submitted']=true;
                    header('Location: teaching-demo.php?submitted=1',true,303);exit;
                }
                $error=$result['message'];
                $slot=GuestDemoPanel::lookup($db,$token);
                if(!$slot)$error=$unavailable;
                else {
                    $scheduleBlock=$workflowService->demoScheduleBlockReason((int)$slot['hiring_process_id'],$slot['scheduled_at']??null);
                    if($scheduleBlock!==null)throw new RuntimeException($scheduleBlock);
                    GuestDemoPanel::assertUnusedName($db,$demoId,$confirmedName);
                }
            }
        } catch(RuntimeException $e){
            $confirmedName='';$nameProof='';
            $error=$e instanceof PDOException?'Evaluation unavailable. Please try again.':$e->getMessage();
        }
    }
}
if(isset($_GET['submitted']) && !empty($_SESSION['guest_demo_submitted'])){
    $success=true;unset($_SESSION['guest_demo_submitted']);
}
if($slot && $scheduleBlock===null){
    $process=(new Workflow($db))->getHiringProcessById((int)$slot['hiring_process_id']);
    $demoModel=new TeachingDemo($db);$demo=$demoModel->getByProcessId((int)$slot['hiring_process_id']);
    if(!$process || !$demo){$slot=null;$error=$unavailable;}
    else {$criteria=$demoModel->getActiveCriteria((int)$demo['id']);$criterionGroups=DemoTeachingRubric::grouped($criteria);}
}
$asset=htmlspecialchars(BASE_URL.'/public/assets/',ENT_QUOTES,'UTF-8');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Teaching Demo Evaluation | Faculty Hiring System</title>
<?php foreach(['module5.css','demo-teaching-form.css','evaluation-rubrics.css','extracted-inline.css','guest-demo.css','evaluation-decision.css','form-validation.css'] as $css): ?><link rel="stylesheet" href="<?=$asset?>css/<?=$css?>"><?php endforeach; ?>
<script defer src="<?=$asset?>js/form-validation.js?v=6"></script><script defer src="<?=$asset?>js/guest-demo.js"></script><script defer src="<?=$asset?>js/official-demo-progress.js"></script>
</head><body class="guest-demo-page"><main class="guest-demo-shell m5-page-wrapper">
<header class="guest-demo-brand"><strong class="m5-demo-sti-wordmark">STI</strong><div><h1>Faculty Hiring System</h1><p>STI College Marikina · Teaching Demo Evaluation</p></div></header>
<div class="m5-card"><h2>Teaching Demonstration Evaluation</h2>
<?php if($success): ?><div class="m5-alert m5-alert-success" role="status">Your evaluation has been submitted successfully. Thank you. You may close this page.</div>
<?php elseif($slot && $scheduleBlock!==null): ?>
    <div class="m5-alert m5-alert-secondary" role="status"><?=htmlspecialchars($scheduleBlock,ENT_QUOTES,'UTF-8')?></div>
    <?php $scheduledTime=strtotime((string)($slot['scheduled_at']??'')); if($scheduledTime!==false): ?>
        <p><strong>Scheduled demonstration:</strong> <?=htmlspecialchars(date('F j, Y · g:i A',$scheduledTime),ENT_QUOTES,'UTF-8')?> (Philippine time)</p>
    <?php endif; ?>
    <p>Return when the demonstration is available to complete your evaluation.</p>
    <a class="m5-btn m5-btn-primary" href="teaching-demo.php?demo=<?=$demoId?>">Check availability</a>
<?php elseif($slot): ?>
    <p>Confirm your full name to unlock the evaluation. No account is required. Submit only your own independent evaluation.</p>
    <?php if($error): ?><div class="m5-alert m5-alert-danger" role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></div><?php endif; ?>
    <?php if(!$criteria): ?><p>No active evaluation criteria are configured. Contact the panel manager.</p><?php else: ?>
        <?php if($confirmedName===''): ?>
            <form method="post" class="m5-form guest-name-confirm">
                <input type="hidden" name="form_action" value="confirm_name"><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken(),ENT_QUOTES,'UTF-8')?>">
                <label for="guest-evaluator-name">Evaluator's full name *</label>
                <input type="text" id="guest-evaluator-name" name="guest_name" class="m5-input" maxlength="190" autocomplete="name" required value="<?=htmlspecialchars($enteredName,ENT_QUOTES,'UTF-8')?>">
                <button type="submit" class="m5-btn m5-btn-primary">Proceed to evaluation</button>
            </form><p class="guest-lock-message">The evaluation form is locked until you confirm your full name.</p>
        <?php else: ?>
            <div class="guest-name-confirm"><strong>Evaluator: <?=htmlspecialchars($confirmedName,ENT_QUOTES,'UTF-8')?></strong><a href="teaching-demo.php?demo=<?=$demoId?>">Change name (clears ratings)</a></div>
        <?php endif; ?>
        <?php include __DIR__.'/../app/views/components/teaching-demo-form.php'; ?>
    <?php endif; ?>
<?php else: ?>
    <?php if($error): ?><p role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><?php else: ?><p>Open the complete evaluation link shared by your panel manager. If you have just opened a link, it will be checked automatically.</p><?php endif; ?>
    <form method="post" id="guest-link-open" hidden><input type="hidden" name="form_action" value="open"><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken(),ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="token" value=""></form>
    <noscript>Enable JavaScript to open your secure guest evaluation link.</noscript>
<?php endif; ?></div></main></body></html>
