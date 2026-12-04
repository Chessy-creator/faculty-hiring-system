<?php
require_once __DIR__.'/../../../app/config/app.php';require_once __DIR__.'/../../../app/config/database.php';require_once __DIR__.'/../../../app/helpers/auth.php';require_once __DIR__.'/../../../app/middleware/AuthMiddleware.php';require_once __DIR__.'/../../../app/services/Phase2EvaluationTools.php';
Phase2EvaluationTools::guardPage('tools.php',true);
AuthMiddleware::check();$db=Database::getConnection();$uid=(int)getCurrentUserId();$id=(int)($_GET['id']??0);$process=(int)($_GET['process_id']??0);
$tool=Phase2EvaluationTools::metadata($db,$id);
if(!$tool||(!Phase2Policy::can($db,$uid,'manage_tools')&&($tool['state']!=='active'||!Phase2EvaluationTools::mayRead($db,$uid,$process,$tool['stage'])))){http_response_code(404);exit('Evaluation tool not found.');}
if(!isset(Phase2EvaluationTools::MIME_EXTENSIONS[$tool['mime']])){http_response_code(404);exit;}
$path=null;$temporary=false;$handle=null;
try{
 [$path,$temporary]=Phase2EvaluationTools::readableFile($db,$tool);
 $handle=@fopen($path,'rb');if($handle===false)throw new RuntimeException('The evaluation tool is unavailable.');
 $size=fstat($handle)['size'];
 header('Content-Type: '.$tool['mime']);header('Content-Disposition: attachment; filename="'.preg_replace('/[^a-zA-Z0-9._-]/','_',$tool['filename']).'"');header('X-Content-Type-Options: nosniff');header('Cache-Control: private, no-store');header('Content-Length: '.$size);
 // The page guard uses buffering; release it before streaming a successfully opened file.
 if(ob_get_level()>0)ob_end_flush();fpassthru($handle);
} catch(RuntimeException $e){if($e instanceof PDOException)throw $e;http_response_code(404);echo 'Evaluation tool file unavailable. Contact the administrator if the file needs restoring.';}
finally{if(is_resource($handle))fclose($handle);if($temporary&&$path!==null)@unlink($path);}
exit;
