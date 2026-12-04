<?php
require_once __DIR__.'/../../app/config/app.php';
require_once __DIR__.'/../../app/config/database.php';
require_once __DIR__.'/../../app/helpers/auth.php';
require_once __DIR__.'/../../app/middleware/RoleMiddleware.php';
require_once __DIR__.'/../../app/helpers/access.php';
RoleMiddleware::allow('HR','Program Head','Academic Head');
$db=Database::getConnection();
$id=(int)($_GET['id']??0);$process=(int)($_GET['process']??0);
requireRecordAccess(canViewProcess($db,$process));
$s=$db->prepare('SELECT e.*,a.applicant_id FROM hr_exam_evidence e JOIN hr_examinations x ON e.examination_id=x.id JOIN hiring_processes hp ON hp.id=x.hiring_process_id JOIN applications a ON a.id=hp.application_id WHERE e.id=? AND x.hiring_process_id=?');$s->execute([$id,$process]);$r=$s->fetch(PDO::FETCH_ASSOC);
if(!$r){http_response_code(404);exit('Evidence not found.');}
$storageName=(string)$r['storage_name'];
if($storageName===''||$storageName==='.'||$storageName==='..'||!preg_match('/\A[A-Za-z0-9._-]+\z/D',$storageName)){
 http_response_code(404);exit('File unavailable.');
}
$root=dirname(__DIR__,2);
$path=$root.'/storage/documents/applicants/'.(int)$r['applicant_id'].'/'.$storageName;
if(!is_file($path))$path=$root.'/storage/hr_exam_evidence/'.$storageName; // Older HR evidence remains accessible.
if(!is_file($path)||!is_readable($path)){http_response_code(404);exit('File unavailable.');}
header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');header('Content-Security-Policy: sandbox');
header('Content-Type: '.$r['media_type']);header('Content-Disposition: inline; filename="'.str_replace(['"',"\r","\n"],'', $r['original_name']).'"');header('Content-Length: '.filesize($path));readfile($path);
