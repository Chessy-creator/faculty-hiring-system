<?php
/** HR-only endpoint shared by Intake and the official Credentials repository. */
require_once __DIR__.'/../../app/config/app.php';
require_once __DIR__.'/../../app/helpers/auth.php';
require_once __DIR__.'/../../app/helpers/csrf.php';
require_once __DIR__.'/../../app/middleware/RoleMiddleware.php';
require_once __DIR__.'/../../app/services/DocumentRequestService.php';
RoleMiddleware::allow('HR');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('Method not allowed.');}
verifyCsrfToken($_POST['_csrf']??null);
$scope=(string)($_POST['scope']??'');$scopeId=(int)($_POST['scope_id']??0);
if(!in_array($scope,['intake','official'],true)||$scopeId<=0){http_response_code(400);exit('Invalid applicant.');}
$redirect=$scope==='intake'
    ? BASE_URL.'/intake/index.php?id='.$scopeId.'#review-documents'
    : BASE_URL.'/modules/module3-credentials/applicant-repository.php?applicant_id='.$scopeId.'#document-requests';
try {
    $service=new DocumentRequestService();$uid=(int)getCurrentUserId();
    if($uid<=0)throw new RuntimeException('Authenticated HR user required.');
    if(($_POST['request_action']??'create')==='cancel') {
        $service->cancel((int)($_POST['request_id']??0),$scope,$scopeId,$uid);
        $message='Request cancelled in the system. Any email already sent through Outlook cannot be recalled.';
    } else {
        $number=$service->createAndSend($scope,$scopeId,(string)($_POST['document_type']??''),
            (string)($_POST['reason']??''),(int)($_POST['replace_id']??0),$uid);
        $message='Document request #'.$number.' was accepted by Outlook for sending. Delivery is not guaranteed.';
    }
    $_SESSION['document_request_flash'][$scope.':'.$scopeId]=['type'=>'success','message'=>$message];
    if($scope==='intake')$_SESSION['intake_review_feedback'][$scopeId]=['tab'=>'documents','notice'=>$message];
} catch(Throwable $e) {
    error_log('Document request action: '.$e->getMessage());
    $_SESSION['document_request_flash'][$scope.':'.$scopeId]=['type'=>'error','message'=>$e->getMessage()];
    if($scope==='intake')$_SESSION['intake_review_feedback'][$scopeId]=['tab'=>'documents','notice'=>'Review document request details below.'];
}
header('Location: '.$redirect,true,303);
exit;
