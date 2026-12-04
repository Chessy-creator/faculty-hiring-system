<?php
require_once __DIR__.'/../../../app/config/app.php';require_once __DIR__.'/../../../app/config/database.php';require_once __DIR__.'/../../../app/helpers/auth.php';require_once __DIR__.'/../../../app/helpers/csrf.php';require_once __DIR__.'/../../../app/middleware/RoleMiddleware.php';require_once __DIR__.'/../../../app/services/Phase2EvaluationTools.php';
Phase2EvaluationTools::guardPage('tools.php?type='.(($_GET['type']??'demo')==='interview'?'interview':'demo'));
RoleMiddleware::allow('Academic Head');$db=Database::getConnection();$uid=(int)getCurrentUserId();if(!Phase2Policy::can($db,$uid,'manage_tools')){http_response_code(403);exit('Evaluation tool management permission required.');}
require_once __DIR__.'/../../../app/services/Phase2Rubrics.php';
$type=($_GET['type']??'demo')==='interview'?'interview':'demo';
$error=null;
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$extractId=max(0,(int)($_GET['extract']??0));
$manualText='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!$_POST&&!$_FILES&&(int)($_SERVER['CONTENT_LENGTH']??0)>0){
        $error='The upload exceeds the server request limit. Choose a smaller file.';
    }else{
    verifyCsrfToken($_POST['_csrf_token']??null);
    try{
        $action=$_POST['action']??'';
        if(in_array($action,['tool_state','migrate_storage'],true)){
            $toolId=max(0,(int)($_POST['tool_id']??0));
            $tool=Phase2EvaluationTools::metadata($db,$toolId);
            if(!$tool)throw new RuntimeException('Evaluation tool not found.');
            if($action==='migrate_storage')Phase2EvaluationTools::migrateLegacy($db,$uid,$toolId);
            else Phase2EvaluationTools::change($db,$uid,$toolId,(string)($_POST['state']??''));
            $_SESSION['flash_success']=($_POST['state']??'')==='restore'?'Archived tool restored to Inactive. Activate it separately if needed. Electronic rubrics are unchanged.':'Source evaluation tool updated. Electronic rubrics are unchanged.';
            header('Location: tools.php?type='.$type.'&manage=1#source-tools',true,303);exit;
        }elseif($action==='extract'){
            $extractId=max(0,(int)($_POST['source']??0));
            $manualText=(string)($_POST['pdf_text']??'');
            $tool=Phase2EvaluationTools::metadata($db,$extractId);
            if(!$tool||$tool['state']==='archived')throw new RuntimeException('Choose an available evaluation tool.');
            $type=$tool['stage']==='teaching_demo'?'demo':'interview';
            if(empty($_POST['blank_tool']))throw new RuntimeException('Confirm this is a blank evaluation tool before AI extraction.');
            if(Phase2Rubrics::draft($db,$type,$extractId))throw new RuntimeException('This tool already has a saved draft. Open it before making changes.');
            $draft=Phase2Rubrics::extractTool($db,$uid,$type,$extractId,$manualText);
            Phase2Rubrics::saveDraft($db,$uid,$type,$draft);
            $_SESSION['flash_success']='Rubric extracted and saved as a draft. Review every criterion before activation.';
            header('Location: rubric-list.php?type='.$type.'&draft='.$extractId.'#rubric-editor',true,303);exit;
        }elseif(in_array($action,['upload','upload_extract'],true)){
            if($action==='upload_extract'&&empty($_POST['blank_tool']))throw new RuntimeException('Confirm that this is a blank institutional evaluation tool.');
            $stage=(string)($_POST['stage']??'');$type=$stage==='teaching_demo'?'demo':'interview';
            $id=Phase2EvaluationTools::upload($db,$uid,$stage,(string)($_POST['title']??''),$_FILES['tool']??[],(int)($_POST['replace_id']??0));
            if($action==='upload_extract'){
                try{
                    $draft=Phase2Rubrics::extractTool($db,$uid,$type,$id,(string)($_POST['pdf_text']??''));
                    Phase2Rubrics::saveDraft($db,$uid,$type,$draft);
                    $_SESSION['flash_success']='Tool uploaded and rubric saved as a draft. Review it before activation.';
                    header('Location: rubric-list.php?type='.$type.'&draft='.$id.'#rubric-editor',true,303);exit;
                }catch(Throwable $e){
                    error_log('Evaluation rubric extraction: '.get_class($e));
                    if($e instanceof PDOException){$_SESSION['flash_error']='Evaluation tool uploaded successfully, but extraction could not finish. '.Phase2EvaluationTools::databaseMessage($e).' Use Extract Criteria to retry without uploading again.';header('Location: tools.php?type='.$type.'&extract='.$id.'#rubric-extract',true,303);exit;}
                    $_SESSION['flash_error']='Evaluation tool uploaded successfully, but AI extraction was unsuccessful. Open Extract Criteria to retry or paste the rubric text. '.($e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'');
                }
                header('Location: tools.php?type='.$type.'&extract='.$id.'#rubric-extract',true,303);exit;
            }
        }
        else throw new RuntimeException('Invalid tool action.');
        $_SESSION['flash_success']='Evaluation tool updated.';header('Location: tools.php?type='.$type);exit;
    }catch(PDOException $e){Phase2EvaluationTools::redirectAfterDatabaseFailure($e,'tools.php?type='.$type.(in_array($action??'',['tool_state','migrate_storage'],true)?'&manage=1#source-tools':($extractId?'&extract='.$extractId.'#rubric-extract':'')));}
    catch(Throwable $e){error_log('Evaluation tool: '.get_class($e));$error=$e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'The tool could not be saved. Check file size and try again.';}
    }
}
$tools=Phase2EvaluationTools::list($db);
$draftSources=[];foreach(Phase2Rubrics::drafts($db) as $d){if((int)$d['source_key'])$draftSources[(int)$d['source_key']]=true;}
$versionsByTool=[];foreach($db->query('SELECT source_tool_id,MAX(id) AS version_id FROM phase2_rubric_versions WHERE source_tool_id IS NOT NULL GROUP BY source_tool_id')->fetchAll(PDO::FETCH_ASSOC) as $v)$versionsByTool[(int)$v['source_tool_id']]=(int)$v['version_id'];
$replaceId=max(0,(int)($_GET['replace']??0));$replacement=null;
if($replaceId){foreach($tools as $t){if((int)$t['id']===$replaceId&&$t['state']!=='archived'){$replacement=$t;break;}}if(!$replacement)$error='The selected tool is unavailable for replacement.';else $type=$replacement['stage']==='teaching_demo'?'demo':'interview';}
$extractionTool=null;
if($extractId){
    foreach($tools as $candidate){if((int)$candidate['id']===$extractId&&$candidate['state']!=='archived'){$extractionTool=$candidate;break;}}
    if(!$extractionTool){$error=$error??'The selected evaluation tool is unavailable for extraction.';}
    else{
        $type=$extractionTool['stage']==='teaching_demo'?'demo':'interview';
        if(isset($draftSources[$extractId])){header('Location: rubric-list.php?type='.$type.'&draft='.$extractId.'#rubric-editor',true,303);exit;}
    }
}
$pageTitle='Evaluation Tools';$extraCss=['module8.css','module5.css','evaluation-rubrics.css'];include __DIR__.'/../../../app/views/layouts/header.php';include __DIR__.'/../../../app/views/layouts/navbar.php';include __DIR__.'/../../../app/views/layouts/sidebar.php';
?>
<main class="main-content m5-page-wrapper"><div class="container-fluid"><div class="section-toolbar"><div><h2>Evaluation Tools</h2><p>Upload institutional evaluation forms and extract their criteria for review.</p></div><a class="m5-btn m5-btn-secondary" href="rubric-list.php?type=<?=$type?>">Manage Rubrics</a></div><?php include __DIR__.'/../../../app/views/components/alerts.php';?><?php if($error):?><div class="m5-alert m5-alert-danger"><?=htmlspecialchars($error)?></div><?php endif;?>
<details class="m5-card" <?= $extractionTool?'':'open' ?>><summary><strong><?=$replacement?'Replace evaluation tool':'Upload evaluation tool'?></strong></summary><form class="m5-form" method="post" enctype="multipart/form-data" data-rubric-extract data-upload-form data-worker="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js"><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken(),ENT_QUOTES)?>"><div class="m5-form-group"><label class="m5-label" for="tool-title">Tool title</label><input class="m5-input" id="tool-title" name="title" maxlength="150" value="<?=htmlspecialchars($replacement['title']??'',ENT_QUOTES)?>" required></div><div class="m5-form-group"><label class="m5-label" for="tool-stage">Hiring stage</label><?php if($replacement):?><input class="m5-input" id="tool-stage" value="<?=htmlspecialchars(Phase2EvaluationTools::STAGES[$replacement['stage']],ENT_QUOTES)?>" readonly><input type="hidden" name="stage" value="<?=htmlspecialchars($replacement['stage'],ENT_QUOTES)?>"><input type="hidden" name="replace_id" value="<?=(int)$replacement['id']?>"><small>Replacing <?=htmlspecialchars($replacement['title'])?>. The previous file will be archived; existing rubric versions remain unchanged.</small><?php else:?><select class="m5-input" id="tool-stage" name="stage" required><?php foreach(Phase2EvaluationTools::STAGES as $key=>$label):?><option value="<?=htmlspecialchars($key)?>" <?=($type==='interview'&&$key==='program_head_initial_interview')?'selected':''?>><?=htmlspecialchars($label)?></option><?php endforeach;?></select><?php endif;?></div><div class="m5-form-group"><label class="m5-label" for="tool-file">PDF, JPG, JPEG or PNG (up to 5 MB)</label><input class="m5-input" type="file" name="tool" id="tool-file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><small>Scanned PDFs and images use browser OCR. Upload clear, upright forms. Server upload limits may be lower.</small></div><input type="hidden" name="pdf_text" value=""><label class="rubric-check"><input type="checkbox" name="blank_tool" value="1"> This is a blank institutional evaluation form. I authorize sending its extracted text to Gemini for rubric extraction.</label><div class="rubric-nav"><button type="submit" class="m5-btn m5-btn-secondary" name="action" value="upload"><?=$replacement?'Replace Tool Only':'Upload Tool Only'?></button><button type="submit" class="m5-btn m5-btn-primary" name="action" value="upload_extract"><?=$replacement?'Replace &amp; Extract Rubric':'Upload &amp; Extract Rubric'?></button><?php if($replacement):?><a class="m5-btn m5-btn-secondary" href="tools.php?type=<?=$type?>">Cancel Replacement</a><?php endif;?></div><p class="rubric-extract-status" role="status"></p></form></details>
<?php if($extractionTool):?><div class="m5-card" id="rubric-extract"><div class="m5-card-header"><h3 class="m5-card-title">Extract Criteria</h3><a class="m5-btn m5-btn-secondary m5-btn-sm" href="tools.php?type=<?=$type?>">Cancel</a></div>
<p><strong><?=htmlspecialchars($extractionTool['title'],ENT_QUOTES)?></strong> · <?=htmlspecialchars(Phase2EvaluationTools::STAGES[$extractionTool['stage']],ENT_QUOTES)?></p>
<form method="post" class="m5-form" data-rubric-extract data-worker="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js"><input type="hidden" name="_csrf_token" value="<?=htmlspecialchars(csrfToken(),ENT_QUOTES)?>"><input type="hidden" name="action" value="extract"><select hidden name="source" data-source-select><option selected value="<?=$extractId?>" data-url="tool-download.php?id=<?=$extractId?>" data-mime="<?=htmlspecialchars($extractionTool['mime'],ENT_QUOTES)?>">Selected tool</option></select>
<div class="m5-form-group"><label class="m5-label" for="pdf-text">Rubric text (optional manual fallback)</label><textarea class="m5-input" id="pdf-text" name="pdf_text" rows="3" maxlength="100000" placeholder="Paste text if PDF text extraction or image OCR is unsuccessful"><?=htmlspecialchars($manualText,ENT_QUOTES)?></textarea></div><label class="rubric-check"><input type="checkbox" name="blank_tool" value="1" required> This is a blank institutional tool, with no applicant records or completed evaluations. Only extracted text is sent to Gemini.</label><button class="m5-btn m5-btn-primary" type="submit">Extract with AI</button><p class="rubric-extract-status" role="status"></p></form></div><?php endif;?>
<div class="m5-card"><h3 class="m5-card-title">Uploaded Tools</h3><p>Review saved drafts and rubric versions in Manage Rubrics. Manage source file status below. Existing drafts must be reviewed or discarded before re-extracting.</p><div class="table-responsive"><table class="m5-table"><thead><tr><th>Title / File</th><th>Stage</th><th>File Status</th><th class="rubric-actions-heading">Actions</th></tr></thead><tbody><?php foreach($tools as $t):?><tr><td><strong><?=htmlspecialchars($t['title'])?></strong><div><?=htmlspecialchars($t['filename'])?></div><small><?=htmlspecialchars($t['created_at'])?></small></td><td><?=htmlspecialchars(Phase2EvaluationTools::STAGES[$t['stage']]??$t['stage'])?></td><td><?=htmlspecialchars(ucfirst($t['state']))?><?php if(isset($draftSources[(int)$t['id']])):?><div class="rubric-draft-label">Rubric draft saved</div><?php endif;?></td><td class="rubric-actions-cell"><div class="rubric-actions"><a class="m5-btn m5-btn-secondary m5-btn-sm" href="tool-download.php?id=<?=(int)$t['id']?>">Download</a><?php $toolType=$t['stage']==='teaching_demo'?'demo':'interview';$toolId=(int)$t['id'];$extractLabel=isset($versionsByTool[$toolId])||isset($draftSources[$toolId])?'Re-extract':'Extract Criteria';if($t['state']!=='archived'):?><?php if(isset($draftSources[$toolId])):?><button type="button" class="m5-btn m5-btn-secondary m5-btn-sm" disabled title="Review or discard the saved draft in Manage Rubrics before re-extracting."><?=$extractLabel?></button><?php else:?><a class="m5-btn m5-btn-secondary m5-btn-sm" href="tools.php?type=<?=$toolType?>&amp;extract=<?=$toolId?>#rubric-extract"><?=$extractLabel?></a><?php endif;?><?php endif;?></div></td></tr><?php endforeach;?><?php if(!$tools):?><tr><td colspan="4">No evaluation tools uploaded.</td></tr><?php endif;?></tbody></table></div></div>
<details class="m5-card rubric-source-details" id="source-tools" <?=isset($_GET['manage'])?'open':''?>> <summary><strong>Manage Source Files</strong></summary><div class="rubric-source-body">
<p>Manage the original uploaded files. Replacing, deactivating, archiving or restoring a source file does not change the active electronic rubric or historical evaluations. Restore returns an archived file to Inactive; activate it separately if needed.</p>
<div class="table-responsive"><table class="m5-table"><thead><tr><th>Source tool</th><th>Hiring stage</th><th>File status</th><th class="rubric-actions-heading">Actions</th></tr></thead><tbody>
<?php foreach($tools as $t):$toolId=(int)$t['id'];?><tr><td><strong><?=$h($t['title'])?></strong><div><?=$h($t['filename'])?></div></td><td><?=$h(Phase2EvaluationTools::STAGES[$t['stage']]??$t['stage'])?></td><td><?=$h(ucfirst($t['state']))?></td><td class="rubric-actions-cell"><div class="rubric-actions">
<?php if($t['state']!=='archived'):?><a class="m5-btn m5-btn-secondary m5-btn-sm" href="tools.php?type=<?=$t['stage']==='teaching_demo'?'demo':'interview'?>&amp;replace=<?=$toolId?>">Replace</a>
<form method="post" action="tools.php?type=<?=$h($type)?>&amp;manage=1#source-tools" class="rubric-action-form"><input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="tool_id" value="<?=$toolId?>"><input type="hidden" name="action" value="tool_state"><button class="m5-btn m5-btn-secondary m5-btn-sm" name="state" value="<?=$t['state']==='active'?'inactive':'active'?>"><?=$t['state']==='active'?'Deactivate':'Activate'?></button><button class="m5-btn m5-btn-secondary m5-btn-sm" name="state" value="archived">Archive</button></form><?php else:?><form method="post" action="tools.php?type=<?=$h($type)?>&amp;manage=1#source-tools" class="rubric-action-form"><input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="tool_id" value="<?=$toolId?>"><input type="hidden" name="action" value="tool_state"><button class="m5-btn m5-btn-secondary m5-btn-sm" name="state" value="restore">Restore</button></form><?php endif;?>
<?php if(empty($t['file_path'])):?><form method="post" action="tools.php?type=<?=$h($type)?>&amp;manage=1#source-tools" class="rubric-action-form"><input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="tool_id" value="<?=$toolId?>"><button class="m5-btn m5-btn-secondary m5-btn-sm" name="action" value="migrate_storage">Move to File Storage</button></form><?php endif;?>
</div></td></tr><?php endforeach;?><?php if(!$tools):?><tr><td colspan="4">No source evaluation tools uploaded.</td></tr><?php endif;?>
</tbody></table></div></div></details>
</div></main><script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" defer></script><script src="https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js" defer></script><script src="<?=BASE_URL?>/public/assets/js/evaluation-rubrics.js?v=phase2-drafts1" defer></script><?php include __DIR__.'/../../../app/views/layouts/footer.php';?>
