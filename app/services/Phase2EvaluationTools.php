<?php
require_once __DIR__.'/Phase2Policy.php';
final class Phase2EvaluationTools {
 public const MAX_BYTES=5*1024*1024;
 private const STORAGE='storage/documents/evaluation-tools/';
 private const CHUNK_BYTES=32768;
 private static function directoryName(string $stage):string {
  if(!isset(self::STAGES[$stage]))throw new RuntimeException('Invalid evaluation tool stage.');
  return $stage==='teaching_demo'?'teaching-demo':'interview';
 }
 private static function root():string {return dirname(__DIR__,2).DIRECTORY_SEPARATOR;}
 private static function samePath(string $a,string $b):bool {return PHP_OS_FAMILY==='Windows'?strcasecmp($a,$b)===0:$a===$b;}
 private static function directory(string $stage,bool $create=false):string {
  $documents=realpath(self::root().'storage/documents');
  if($documents===false||!is_dir($documents))throw new RuntimeException('Document storage is unavailable.');
  $base=$documents.DIRECTORY_SEPARATOR.'evaluation-tools';
  if(is_link($base)||(file_exists($base)&&!self::samePath((string)realpath($base),$base)))throw new RuntimeException('Invalid evaluation tool storage directory.');
  $dir=$base.DIRECTORY_SEPARATOR.self::directoryName($stage);
  if($create&&!is_dir($dir)&&!@mkdir($dir,0750,true)&&!is_dir($dir))throw new RuntimeException('Unable to create evaluation tool storage. Check folder permissions.');
  $resolved=realpath($dir);
  if($resolved===false||!self::samePath($resolved,$dir)||!self::samePath((string)realpath($base),$base))throw new RuntimeException('Evaluation tool storage is unavailable or invalid.');
  return $resolved;
 }
 private static function newLocation(string $stage,string $mime):array {
  $dir=self::directory($stage,true);
  $ext=self::MIME_EXTENSIONS[$mime][0]??null;if($ext===null)throw new RuntimeException('Invalid evaluation tool format.');
  $name=bin2hex(random_bytes(24)).'.'.$ext;
  return [self::STORAGE.self::directoryName($stage).'/'.$name,$dir.DIRECTORY_SEPARATOR.$name];
 }
 /** Only files in the expected protected directory, with generated filenames, may be served. */
 public static function resolveFile(array $tool):string {
  $stage=(string)($tool['stage']??'');$mime=(string)($tool['mime']??'');$relative=(string)($tool['file_path']??'');
  $ext=self::MIME_EXTENSIONS[$mime][0]??null;$prefix=self::STORAGE.self::directoryName($stage).'/';
  if($ext===null||!preg_match('~\A'.preg_quote($prefix,'~').'[a-f0-9]{48}\.'.preg_quote($ext,'~').'\z~D',$relative))throw new RuntimeException('Invalid evaluation tool storage path.');
  $dir=self::directory($stage);$expected=$dir.DIRECTORY_SEPARATOR.basename($relative);$path=realpath($expected);
  if($path===false||!self::samePath($path,$expected)||!is_file($path)||!is_readable($path))throw new RuntimeException('The evaluation tool file is missing or unreadable. Restore it from a file backup.');
  $size=filesize($path);if($size===false||$size<1||$size!==(int)($tool['file_size']??0))throw new RuntimeException('The evaluation tool file size does not match its record. Restore the original file.');
  return $path;
 }
 public static function metadata(PDO $db,int $id):?array {
  $q=$db->prepare('SELECT id,stage,title,filename,mime,state,file_path,file_size,OCTET_LENGTH(content) AS legacy_size FROM phase2_evaluation_tools WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();return $row?:null;
 }
 /** Legacy files remain readable in bounded chunks until explicitly moved to filesystem storage. */
 private static function copyLegacy(PDO $db,array $tool,string $destination):void {
  $size=(int)($tool['legacy_size']??0);if($size<1||$size>self::MAX_BYTES)throw new RuntimeException('The legacy evaluation tool is missing or exceeds the supported file size.');
  $out=@fopen($destination,'wb');if($out===false)throw new RuntimeException('Unable to write evaluation tool storage.');
  try{
   $q=$db->prepare('SELECT SUBSTRING(content,?,?) FROM phase2_evaluation_tools WHERE id=?');
   for($offset=1;$offset<=$size;$offset+=self::CHUNK_BYTES){
    $length=min(self::CHUNK_BYTES,$size-$offset+1);$q->bindValue(1,$offset,PDO::PARAM_INT);$q->bindValue(2,$length,PDO::PARAM_INT);$q->bindValue(3,(int)$tool['id'],PDO::PARAM_INT);$q->execute();$chunk=$q->fetchColumn();$q->closeCursor();
    if(!is_string($chunk)||strlen($chunk)!==$length||fwrite($out,$chunk)!==$length)throw new RuntimeException('Unable to copy the complete legacy evaluation tool. Retry the action.');
   }
   if(!fflush($out))throw new RuntimeException('Unable to save the evaluation tool file.');
  }finally{fclose($out);}
  clearstatcache(true,$destination);
  if(filesize($destination)!==$size)throw new RuntimeException('Evaluation tool copy verification failed.');
  [$mime,,$verifiedSize]=self::inspectFile($destination,(string)$tool['filename']);
  if($mime!==$tool['mime']||$verifiedSize!==$size)throw new RuntimeException('The legacy evaluation tool failed file validation.');
 }
 /** Caller must remove only the returned temporary copy, never the permanent file. */
 public static function readableFile(PDO $db,array $tool):array {
  if(!empty($tool['file_path']))return [self::resolveFile($tool),false];
  $tmp=null;$db->beginTransaction();try{
   $q=$db->prepare('SELECT id,stage,title,filename,mime,file_path,file_size,OCTET_LENGTH(content) AS legacy_size FROM phase2_evaluation_tools WHERE id=? FOR UPDATE');$q->execute([(int)$tool['id']]);$fresh=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
   if(!$fresh)throw new RuntimeException('The source evaluation tool is unavailable.');
   if(!empty($fresh['file_path'])){$path=self::resolveFile($fresh);$db->commit();return [$path,false];}
   $dir=self::directory((string)$fresh['stage'],true);$tmp=@tempnam($dir,'legacy-');
   if($tmp===false||!self::samePath((string)realpath(dirname($tmp)),$dir))throw new RuntimeException('Unable to prepare legacy evaluation tool.');
   self::copyLegacy($db,$fresh,$tmp);$db->commit();return [$tmp,true];
  }catch(Throwable $e){self::rollbackQuietly($db);if(is_string($tmp))@unlink($tmp);throw $e;}
 }
 public static function migrateLegacy(PDO $db,int $uid,int $id):void {
  if(!Phase2Policy::can($db,$uid,'manage_tools'))throw new RuntimeException('Evaluation tool management permission required.');
  $path=null;$committing=false;$db->beginTransaction();try{
   $q=$db->prepare('SELECT id,stage,title,filename,mime,file_path,file_size,OCTET_LENGTH(content) AS legacy_size FROM phase2_evaluation_tools WHERE id=? FOR UPDATE');$q->execute([$id]);$tool=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
   if(!$tool)throw new RuntimeException('Evaluation tool not found.');
   if(!empty($tool['file_path'])){self::resolveFile($tool);$db->commit();return;}
   [$relative,$path]=self::newLocation($tool['stage'],$tool['mime']);
   self::copyLegacy($db,$tool,$path);
   $db->prepare('UPDATE phase2_evaluation_tools SET file_path=?,file_size=?,content=NULL WHERE id=?')->execute([$relative,(int)$tool['legacy_size'],$id]);
   self::audit($db,$uid,$id,'EVALUATION_TOOL_STORAGE_MIGRATED','Moved existing tool to protected document storage.');$committing=true;$db->commit();
  }catch(Throwable $e){self::rollbackQuietly($db);if(!$committing&&$path!==null&&is_file($path))@unlink($path);throw $e;}
 }
 public static function databaseMessage(PDOException $e):string {
  $code=(int)($e->errorInfo[1]??$e->getCode());
  error_log('Evaluation tools database failure (driver code '.$code.').');
  if(in_array($code,[1153,2020],true))return 'The database rejected a large request. Contact the system administrator and check Uploaded Tools before retrying.';
  if(in_array($code,[2006,2013,2055],true))return 'The database connection was interrupted. Check that MySQL is running. Check Uploaded Tools before retrying; the previous action may already have been saved.';
  return 'The database could not complete the evaluation tool action. Check the database connection and Phase 2 migrations before retrying.';
 }
 // Never replay a write after a disconnect: even a lost COMMIT response may mean it succeeded.
 public static function rollbackQuietly(PDO $db):void {
  try{if($db->inTransaction())$db->rollBack();}catch(Throwable $ignored){error_log('Evaluation tool transaction rollback unavailable after database failure.');}
 }
 public static function redirectAfterDatabaseFailure(PDOException $e,string $returnPage):void {
  $_SESSION['flash_error']=self::databaseMessage($e);
  header('Location: '.$returnPage,true,303);exit;
 }
 // Scoped to evaluation pages. A GET failure must not retry the failed query or expose SQL/paths.
 public static function guardPage(string $returnPage,bool $download=false):void {
  $level=ob_get_level();ob_start();
  set_exception_handler(static function(Throwable $e)use($returnPage,$download,$level):void{
   while(ob_get_level()>$level)ob_end_clean();
   $message=$e instanceof PDOException?self::databaseMessage($e):'The evaluation service is temporarily unavailable. Check the database connection and try again.';
   if(!($e instanceof PDOException))error_log('Evaluation page failure: '.get_class($e));
   if(!$download&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    $_SESSION['flash_error']=$message.' Check the current records before resubmitting.';
    header('Location: '.$returnPage,true,303);return;
   }
   http_response_code(503);header('Cache-Control: no-store');
   if($download){header('Content-Type: text/plain; charset=UTF-8');echo $message;return;}
   header('Content-Type: text/html; charset=UTF-8');
   $h=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES,'UTF-8');
   echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Evaluation service unavailable</title><main><h1>Evaluation service unavailable</h1><p>'.$h($message).'</p><p><a href="'.$h($returnPage).'">Reload evaluation page</a></p></main></html>';
  });
 }
 public const MIME_EXTENSIONS=['application/pdf'=>['pdf'],'image/jpeg'=>['jpg','jpeg'],'image/png'=>['png']];
 public const STAGES=['teaching_demo'=>'Teaching Demonstration','program_head_initial_interview'=>'Program Head Interview','academic_head_interview'=>'Academic Head Interview','school_administration_interview'=>'School Administrator Interview'];
 public static function list(PDO $db,?string $stage=null):array {
  $sql='SELECT id,stage,title,filename,mime,state,created_by,created_at,file_path,file_size FROM phase2_evaluation_tools';$args=[];
  if($stage!==null){$sql.=" WHERE stage=? AND state='active'";$args[]=$stage;}$q=$db->prepare($sql.' ORDER BY created_at DESC,id DESC');$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
 }
 public static function mayRead(PDO $db,int $uid,int $process,string $stage):bool {
  if(!isset(self::STAGES[$stage]))return false;
  if(Phase2Policy::can($db,$uid,'manage_tools'))return true;
  $q=$db->prepare('SELECT current_stage,program_head_interviewer_id FROM hiring_processes WHERE id=?');$q->execute([$process]);$hp=$q->fetch(PDO::FETCH_ASSOC);if(!$hp||$hp['current_stage']!==$stage)return false;
  $role=Phase2Policy::role($db,$uid);
  if($stage==='teaching_demo'){$q=$db->prepare('SELECT id FROM teaching_demos WHERE hiring_process_id=?');$q->execute([$process]);$demo=(int)$q->fetchColumn();return $demo>0&&Phase2Policy::assigned($db,$demo,$uid);}
  if($stage==='program_head_initial_interview')return (int)$hp['program_head_interviewer_id']===$uid&&Phase2Policy::can($db,$uid,'initial_interview');
  return ($stage==='academic_head_interview'&&$role==='Academic Head')||($stage==='school_administration_interview'&&$role==='School Administrator');
 }
 public static function upload(PDO $db,int $uid,string $stage,string $title,array $file,int $replace=0):int {
  if(!Phase2Policy::can($db,$uid,'manage_tools'))throw new RuntimeException('Evaluation tool management permission required.');
  $title=trim($title);if(!isset(self::STAGES[$stage])||$title===''||strlen($title)>150)throw new RuntimeException('Choose a valid stage and enter a tool title.');
  $error=$file['error']??UPLOAD_ERR_NO_FILE;
  if(in_array($error,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true))throw new RuntimeException('The file exceeds the server upload limit. Choose a smaller file.');
  if($error!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']??''))throw new RuntimeException('Select a PDF, JPG, JPEG or PNG file to upload.');
  [$mime,$filename,$size]=self::inspectFile($file['tmp_name'],(string)$file['name']);
  [$relative,$path]=self::newLocation($stage,$mime);
  $committing=false;$db->beginTransaction();try{
   if($replace){$q=$db->prepare("SELECT stage,state FROM phase2_evaluation_tools WHERE id=? FOR UPDATE");$q->execute([$replace]);$old=$q->fetch(PDO::FETCH_ASSOC);if(!$old||$old['stage']!==$stage||$old['state']==='archived')throw new RuntimeException('Select a non-archived tool in the same stage to replace.');$db->prepare("UPDATE phase2_evaluation_tools SET state='archived' WHERE id=?")->execute([$replace]);}
   if(!move_uploaded_file($file['tmp_name'],$path))throw new RuntimeException('Unable to save the evaluation tool. Check storage permissions.');
   $q=$db->prepare('INSERT INTO phase2_evaluation_tools(stage,title,filename,mime,file_path,file_size,created_by) VALUES(?,?,?,?,?,?,?)');$q->execute([$stage,$title,$filename,$mime,$relative,$size,$uid]);$id=(int)$db->lastInsertId();
   self::audit($db,$uid,$id,$replace?'EVALUATION_TOOL_REPLACED':'EVALUATION_TOOL_UPLOADED',$title.($replace?' | Previous tool #'.$replace:''));$committing=true;$db->commit();return $id;
  }catch(Throwable $e){self::rollbackQuietly($db);if(!$committing&&is_file($path))@unlink($path);throw $e;}
 }
 /** Validate actual content, extension and resource limits before storage. */
 public static function inspectFile(string $path,string $originalName):array {
  $size=filesize($path);if(!$size||$size>self::MAX_BYTES)throw new RuntimeException('Evaluation tools must be 5 MB or smaller.');
  $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
  $extension=strtolower(pathinfo($originalName,PATHINFO_EXTENSION));
  if(!isset(self::MIME_EXTENSIONS[$mime])||!in_array($extension,self::MIME_EXTENSIONS[$mime],true))throw new RuntimeException('Only valid PDF, JPG, JPEG and PNG files are accepted.');
  if(!is_readable($path))throw new RuntimeException('Unable to read the uploaded file.');
  if($mime==='application/pdf'){
   if(file_get_contents($path,false,null,0,5)!=='%PDF-')throw new RuntimeException('Invalid PDF file.');
  }else{
   $info=@getimagesize($path);if(!$info||($info['mime']??'')!==$mime||$info[0]<1||$info[1]<1)throw new RuntimeException('Invalid image file.');
   if($info[0]>12000||$info[1]>12000||$info[0]*$info[1]>40000000)throw new RuntimeException('Image dimensions are too large. Resize the image and try again.');
  }
  $filename=preg_replace('/[^a-zA-Z0-9._-]/','_',basename(str_replace('\\','/',$originalName)))?:'evaluation-tool';
  $stem=substr(pathinfo($filename,PATHINFO_FILENAME),0,180);if(trim($stem,'._-')==='')$stem='evaluation-tool';
  return [$mime,$stem.'.'.$extension,$size];
 }
 public static function change(PDO $db,int $uid,int $id,string $state):void {
  if(!Phase2Policy::can($db,$uid,'manage_tools')||!in_array($state,['active','inactive','archived','restore'],true))throw new RuntimeException('Invalid tool action.');
  $db->beginTransaction();try{
   $q=$db->prepare('SELECT id,stage,mime,state,file_path,file_size,OCTET_LENGTH(content) AS legacy_size FROM phase2_evaluation_tools WHERE id=? FOR UPDATE');$q->execute([$id]);$tool=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
   if(!$tool)throw new RuntimeException('Evaluation tool not found.');
   $old=$tool['state'];$next=self::nextState($old,$state);
   if($state==='restore'){
    if(!empty($tool['file_path']))self::resolveFile($tool);
    elseif((int)$tool['legacy_size']<1)throw new RuntimeException('The archived source file is missing. Restore it from backup first.');
   }
   $q=$db->prepare('UPDATE phase2_evaluation_tools SET state=? WHERE id=? AND state=?');$q->execute([$next,$id,$old]);
   if($q->rowCount()!==1)throw new RuntimeException('The tool status changed. Reload and try again.');
   self::audit($db,$uid,$id,$state==='restore'?'EVALUATION_TOOL_RESTORED':'EVALUATION_TOOL_STATUS',$old.' -> '.$next);$db->commit();
  }catch(Throwable $e){self::rollbackQuietly($db);throw $e;}
 }
 /** Restoring is explicit and never automatically activates a source file. */
 public static function nextState(string $old,string $action):string {
  if(!in_array($old,['active','inactive','archived'],true))throw new RuntimeException('Invalid current tool status.');
  if($action==='restore'&&$old==='archived')return 'inactive';
  if($old!=='archived'&&in_array($action,['active','inactive','archived'],true)&&$old!==$action)return $action;
  throw new RuntimeException('This tool status transition is not allowed. Reload the page before retrying.');
 }
 private static function audit(PDO $db,int $uid,int $id,string $action,string $details):void {$db->prepare('INSERT INTO audit_logs(user_id,action,table_name,record_id,description) VALUES(?,?,?,?,?)')->execute([$uid,$action,'phase2_evaluation_tools',$id,$details]);}
}
