<?php
require_once __DIR__.'/../../../app/config/app.php';
require_once __DIR__.'/../../../app/config/database.php';
require_once __DIR__.'/../../../app/helpers/auth.php';
require_once __DIR__.'/../../../app/helpers/csrf.php';
require_once __DIR__.'/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__.'/../../../app/services/Phase2Rubrics.php';
require_once __DIR__.'/../../../app/services/Phase2EvaluationTools.php';
Phase2EvaluationTools::guardPage('rubric-list.php?type='.(($_GET['type']??'demo')==='interview'?'interview':'demo'));
RoleMiddleware::allow('Academic Head');
$db=Database::getConnection();$uid=(int)getCurrentUserId();
if(!Phase2Policy::can($db,$uid,'manage_tools')){http_response_code(403);exit('Evaluation tool management permission required.');}
$type=($_GET['type']??'demo')==='interview'?'interview':'demo';
$label=$type==='demo'?'Teaching Demonstration':'Interview Evaluation';
$sections=['active','drafts','editor','history','source'];
$requestedSection=$_GET['section']??'active';
$section=is_string($requestedSection)&&in_array($requestedSection,$sections,true)?$requestedSection:'active';
if(isset($_GET['draft']))$section='editor';
if(isset($_GET['version']))$section='history';
$rubricUrl=static fn($panel)=>'rubric-list.php?type='.$type.($panel==='active'?'':($panel==='editor'?'&section=editor':($panel==='drafts'?'#saved-drafts':'#rubric-history')));
if($_SERVER['REQUEST_METHOD']==='GET'&&$section==='source'){header('Location: tools.php?type='.$type.'&manage=1#source-tools',true,303);exit;}
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$base=Phase2Rubrics::state($db,$type);$current=Phase2Rubrics::current($db,$type,$base);
$sourceKey=max(0,(int)($_GET['draft']??0));$selectedSource=max(0,(int)($_GET['source']??0));
if($_SERVER['REQUEST_METHOD']==='GET'&&$selectedSource){header('Location: tools.php?type='.$type.'&extract='.$selectedSource.'#rubric-extract',true,303);exit;}
$viewRequested=isset($_GET['version']);$viewParam=$_GET['version']??'';
$viewId=$viewParam==='original'?0:(is_string($viewParam)&&ctype_digit($viewParam)?(int)$viewParam:-1);
$view=null;
if($viewRequested){
    if($viewParam==='original')$view=['id'=>0,'source_tool_id'=>null,'created_at'=>null,'rows'=>Phase2Rubrics::original($type)];
    elseif($viewId>0)$view=Phase2Rubrics::historyVersion($db,$type,$viewId);
}
$error=$viewRequested&&!$view?'The selected rubric version was not found.':null;
// Recover a pre-update session draft without overwriting a persistent one.
$legacy=$_SESSION['phase2_rubric_drafts'][$type]??null;
if(is_array($legacy)&&(int)($legacy['uid']??0)===$uid){
    $legacySource=(int)($legacy['source']??0);
    try{if(!Phase2Rubrics::draft($db,$type,$legacySource)){
        Phase2Rubrics::saveDraft($db,$uid,$type,$legacy);
        if(!isset($_GET['draft'])&&!$viewRequested&&!$selectedSource){$sourceKey=$legacySource;$section='editor';}
    }unset($_SESSION['phase2_rubric_drafts'][$type]);}
    catch(PDOException $e){throw $e;}
    catch(Throwable $e){$error='A previous session draft could not be recovered. '.$e->getMessage();}
}
$draft=Phase2Rubrics::draft($db,$type,$sourceKey);
if($sourceKey&&!$draft)$error='The selected draft is no longer available. Check the saved drafts and version history.';
if($_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrfToken($_POST['_csrf_token']??null);
    try{
        $action=$_POST['action']??'';
        $section=in_array($action,['tool_state','migrate_storage'],true)?'source':($action==='reactivate_version'?'history':'editor');
        if(in_array($action,['tool_state','migrate_storage'],true)){
            $toolId=max(0,(int)($_POST['tool_id']??0));
            $tool=Phase2EvaluationTools::metadata($db,$toolId);
            if(!$tool||($type==='demo')!==($tool['stage']==='teaching_demo'))throw new RuntimeException('Choose an evaluation tool for this rubric type.');
            if($action==='migrate_storage')Phase2EvaluationTools::migrateLegacy($db,$uid,$toolId);
            else Phase2EvaluationTools::change($db,$uid,$toolId,(string)($_POST['state']??''));
            $_SESSION['flash_success']=($_POST['state']??'')==='restore'?'Archived tool restored to Inactive. Activate it separately if needed. Electronic rubric versions are unchanged.':'Source evaluation tool updated. Electronic rubric versions are unchanged.';
            header('Location: tools.php?type='.$type.'&manage=1#source-tools',true,303);exit;
        }
        if($action==='reactivate_version'){
            if(empty($_POST['reviewed']))throw new RuntimeException('Confirm that the historical criteria and scoring rules have been reviewed.');
            $historicalId=filter_var($_POST['historical_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            $expectedBase=filter_var($_POST['base']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if($historicalId===false||$expectedBase===false)throw new RuntimeException('Invalid rubric version.');
            $version=Phase2Rubrics::reactivate($db,$uid,$type,$expectedBase,$historicalId);
            $_SESSION['flash_success']='Historical rubric restored as new active version #'.$version.'. Saved drafts and existing evaluations are unchanged.';
            header('Location: rubric-list.php?type='.$type.'&version='.$version.'#rubric-version',true,303);exit;
        }
        if(!in_array($action,['discard','activate','save_draft','rebase'],true))throw new RuntimeException('Invalid rubric action.');
        $sourceKey=max(0,(int)($_POST['source']??0));$token=(string)($_POST['draft_token']??'');
        $draft=Phase2Rubrics::draft($db,$type,$sourceKey);
        if(($draft['token']??'')!==$token)throw new RuntimeException('This draft changed elsewhere. Reopen it before making changes.');
        if($sourceKey&&!$draft)throw new RuntimeException('Open a saved draft before editing its extracted criteria.');
        if($action==='discard'){
            if(!$draft)throw new RuntimeException('No saved draft to discard.');
            Phase2Rubrics::discardDraft($db,$uid,$type,$sourceKey,$token);
            $_SESSION['flash_success']='Draft discarded. Active and historical rubrics are unchanged.';
            header('Location: rubric-list.php?type='.$type.'#saved-drafts',true,303);exit;
        }
        $rows=Phase2Rubrics::rows($_POST['rows']??[]);
        $editBase=$draft['base']??(int)($_POST['base']??-1);
        if($action==='rebase'){
            if(!$draft)throw new RuntimeException('Save a draft before updating its base version.');
            $editBase=Phase2Rubrics::state($db,$type);
        }
        $edited=['uid'=>$uid,'base'=>$editBase,'source'=>$sourceKey,'rows'=>$rows,'notes'=>$draft['notes']??[]];
        if($action==='activate'){
            if(empty($_POST['reviewed']))throw new RuntimeException('Confirm that the criteria and 1–5 scoring rules have been reviewed.');
            $version=Phase2Rubrics::activate($db,$uid,$type,$editBase,$rows,$sourceKey,$draft?$token:null);
            $_SESSION['flash_success']='Rubric version '.$version.' activated for future evaluations.';
            header('Location: rubric-list.php?type='.$type.'&version='.$version.'#rubric-version',true,303);exit;
        }
        Phase2Rubrics::saveDraft($db,$uid,$type,$edited,$token);
        $_SESSION['flash_success']=$action==='rebase'?'Draft updated to the current active version. Review it again before activation.':'Draft saved. Active criteria are unchanged.';
        header('Location: rubric-list.php?type='.$type.'&section=editor&draft='.$sourceKey.'#rubric-editor',true,303);exit;
    }catch(PDOException $e){Phase2EvaluationTools::redirectAfterDatabaseFailure($e,'rubric-list.php?type='.$type.(in_array($action??'',['tool_state','migrate_storage'],true)?'&section=source':(($action??'')==='reactivate_version'?'&section=history':'&section=editor&draft='.$sourceKey)));}
    catch(Throwable $e){error_log('Rubric management: '.get_class($e));$error=$e instanceof RuntimeException&&!($e instanceof PDOException)?$e->getMessage():'Unable to complete the rubric action. Check the migration and Gemini configuration if extracting.';}
}
$rows=$draft['rows']??$current;$editBase=$draft['base']??$base;$source=$draft['source']??0;
$savedDrafts=Phase2Rubrics::drafts($db,$type);
$versions=[];{$historyStmt=$db->prepare('SELECT id,source_tool_id,created_at FROM phase2_rubric_versions WHERE rubric_type=? ORDER BY id DESC');$historyStmt->execute([$type]);$versions=$historyStmt->fetchAll(PDO::FETCH_ASSOC);}
$pageTitle='Evaluation Tools & Rubrics';$extraCss=['module8.css','module5.css','demo-teaching-form.css','official-evaluations.css','evaluation-rubrics.css'];
include __DIR__.'/../../../app/views/layouts/header.php';include __DIR__.'/../../../app/views/layouts/navbar.php';include __DIR__.'/../../../app/views/layouts/sidebar.php';
?>
<main class="main-content m5-page-wrapper"><div class="container-fluid">
<div class="section-toolbar"><div><h2>Evaluation Tools &amp; Rubrics</h2><p>Manage the electronic criteria used by assigned evaluators and institutional PDF and image forms.</p></div><a class="m5-btn m5-btn-secondary" href="tools.php?type=<?=$h($type)?>">Uploaded Evaluation Tools</a></div>
<nav class="rubric-nav rubric-type-nav" aria-label="Evaluation type">
<?php foreach(['demo'=>'Teaching Demonstration','interview'=>'Interview Evaluation'] as $kind=>$kindLabel):?><a class="m5-btn <?=$kind===$type?'m5-btn-primary':'m5-btn-secondary'?>" href="rubric-list.php?type=<?=$kind?>" <?=$kind===$type?'aria-current="page"':''?>><?=$h($kindLabel)?></a><?php endforeach;?>
</nav>
<?php include __DIR__.'/../../../app/views/components/alerts.php';?>
<?php if($error):?><div class="m5-alert m5-alert-danger"><?=$h($error)?></div><?php endif;?>
<?php if($section!=='editor'&&!$view):?><div class="m5-card" id="active-rubric"><div class="m5-card-header rubric-preview-header"><div><h3 class="m5-card-title"><?=$h($label)?> — Active Rubric</h3><span class="m5-badge"><?=$base?'Version '.$base:'Original institutional rubric'?></span></div><a class="m5-btn m5-btn-secondary" href="rubric-list.php?type=<?=$h($type)?>&amp;section=editor#rubric-editor">Edit Rubric</a></div>
<p><?=count($current)?> active criteria · 1–5 rating · N/A excluded · equal weight.</p><p><?=$type==='interview'?'Shared by Program Head, Academic Head and School Administrator interviews.':'Demonstrations with already submitted panel evaluations retain their original criteria.'?></p>
<p class="rubric-preview-note">Read-only preview of the evaluation form used for future evaluations. Applicant information and scores are not editable here.</p>
<?php $previewRows=$current;$previewVersion=$base; include __DIR__.'/../../../app/views/components/rubric-form-preview.php';?>
</div><?php endif;?>
<?php if($section==='editor'):?><div class="m5-card" id="rubric-editor"><div class="m5-card-header rubric-preview-header"><div><h3 class="m5-card-title"><?=$draft?'Review Rubric Draft':'Edit Rubric Criteria'?></h3><span class="m5-badge"><?=$draft?($source?'Extracted draft #'.$source:'Saved manual draft').' · Based on '.($editBase?'version #'.$editBase:'original rubric'):($base?'Active version #'.$base:'Active original rubric')?></span></div><a class="m5-btn m5-btn-secondary" href="rubric-list.php?type=<?=$h($type)?>#active-rubric">Back to Active Rubric</a></div>
<div class="rubric-editor-body"><p>Changes do not affect the live form until you activate a new version. Add, edit or remove criteria as needed.</p><?php if($draft):?><p>You are editing a saved draft, not the active criteria. Use the <a href="<?=$h($rubricUrl('active'))?>" target="_blank" rel="noopener">Active Rubric</a> preview to compare in a separate tab.</p><?php else:?><p>The current active criteria are loaded as the starting point for a new draft.</p><?php endif;?>
<?php if($source):?><p>Source: <a href="tool-download.php?id=<?=(int)$source?>">Open original uploaded tool for verification</a> · Draft #<?=(int)$source?></p><?php endif;?>
<?php if($draft && $draft['notes']):?><div class="m5-alert m5-alert-secondary"><strong>AI extraction findings — verify against the source document</strong><?php foreach($draft['notes'] as $note):?><p><?=$h($note)?></p><?php endforeach;?><p>The system supports only the existing uniform 1–5 scoring scale. Do not activate an incompatible tool without adapting it to the approved scoring policy.</p></div><?php endif;?>
<?php if($editBase!==$base):?><div class="m5-alert m5-alert-danger">The active rubric changed after this draft was created. Review this draft against the current criteria and update its base version before activating.</div><?php endif;?>
<form class="m5-form" method="post" action="<?=$h($rubricUrl('editor'))?><?= $draft?'&amp;draft='.(int)$source:'' ?>" data-rubric-editor><input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="base" value="<?=(int)$editBase?>"><input type="hidden" name="source" value="<?=(int)$source?>"><input type="hidden" name="draft_token" value="<?=$h($draft['token']??'')?>">
<div class="table-responsive"><table class="m5-table rubric-edit-table"><thead><tr><th>Category</th><th>Criterion name</th><th>Guidelines (optional)</th><th>Action</th></tr></thead><tbody data-rubric-rows><?php foreach($rows as $i=>$r):?><tr><td><input class="m5-input" name="rows[<?=$i?>][category]" aria-label="Category" maxlength="150" value="<?=$h($r['category'])?>" required></td><td><input class="m5-input" name="rows[<?=$i?>][name]" aria-label="Criterion name" maxlength="150" value="<?=$h($r['name'])?>" required></td><td><textarea class="m5-input" name="rows[<?=$i?>][description]" aria-label="Guidelines" maxlength="500" rows="2"><?=$h($r['description'])?></textarea></td><td><button type="button" class="m5-btn m5-btn-secondary m5-btn-sm" data-remove-row>Remove</button></td></tr><?php endforeach;?></tbody></table></div>
<button type="button" class="m5-btn m5-btn-secondary" data-add-row>+ Add Criterion</button>
<label class="rubric-check"><input type="checkbox" name="reviewed" value="1"> I have verified all criteria, and approve the 1–5 rating scale, equal weights and N/A exclusion for this rubric.</label>
<div class="rubric-nav"><button class="m5-btn m5-btn-secondary" name="action" value="save_draft">Save Draft</button><?php if($draft&&$editBase!==$base):?><button class="m5-btn m5-btn-secondary" name="action" value="rebase">Update Draft to Current Version</button><?php endif;?><button class="m5-btn m5-btn-primary" name="action" value="activate" <?=$editBase!==$base?'disabled':''?>>Activate Rubric</button></div></form>
<?php if($draft):?><form method="post" action="<?=$h($rubricUrl('editor'))?>&amp;draft=<?=(int)$source?>" class="rubric-discard"><input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="source" value="<?=(int)$source?>"><input type="hidden" name="draft_token" value="<?=$h($draft['token'])?>"><button class="m5-btn m5-btn-secondary" name="action" value="discard">Discard Draft</button></form><?php endif;?></div></div><?php endif;?>
<?php if($view):?><div class="m5-card" id="rubric-version"><div class="m5-card-header"><h3 class="m5-card-title"><?=$viewId===0?'Original institutional rubric':'Rubric Version #'.(int)$view['id']?> — <?=(int)$view['id']===$base?'Active':'Historical'?></h3><a class="m5-btn m5-btn-secondary m5-btn-sm" href="<?=$h($rubricUrl('history'))?>">Back to Version History</a></div><p><?=$viewId===0?'Institutional baseline':'Activated '.$h($view['created_at'])?> · <?=count($view['rows'])?> criteria · Read-only.</p><?php if($view['source_tool_id']):?><p><a href="tool-download.php?id=<?=(int)$view['source_tool_id']?>">Download original evaluation tool</a></p><?php endif;?><?php $previewRows=$view['rows'];$previewVersion=$viewId; include __DIR__.'/../../../app/views/components/rubric-form-preview.php';?>
<?php if($viewId!==$base):?><form method="post" class="rubric-reactivate" action="rubric-list.php?type=<?=$h($type)?>&amp;section=history&amp;version=<?=$viewId===0?'original':$viewId?>"><input type="hidden" name="_csrf_token" value="<?=$h(csrfToken())?>"><input type="hidden" name="historical_id" value="<?=$viewId?>"><input type="hidden" name="base" value="<?=$base?>"><p>Reactivating creates a new version for future evaluations. Existing versions, evaluations and drafts remain unchanged.</p><label class="rubric-check"><input type="checkbox" name="reviewed" value="1" required> I have reviewed these criteria and approve the 1–5 rating scale, equal weights and N/A exclusion.</label><button class="m5-btn m5-btn-primary" name="action" value="reactivate_version">Reactivate as New Version</button></form><?php endif;?>
</div><?php endif;?>
<div class="m5-card" id="saved-drafts"><div class="m5-card-header"><h3 class="m5-card-title">Saved Rubric Drafts</h3></div><p>Extracted criteria are saved here automatically. Drafts do not change the active rubric.</p><div class="table-responsive"><table class="m5-table"><thead><tr><th>Source</th><th>Last saved</th><th class="rubric-actions-heading">Actions</th></tr></thead><tbody><?php foreach($savedDrafts as $d):?><tr><td><?=$h($d['title']??'Manual rubric')?></td><td><?=$h($d['updated_at'])?></td><td class="rubric-actions-cell"><div class="rubric-actions"><a class="m5-btn m5-btn-secondary m5-btn-sm" href="rubric-list.php?type=<?=$h($type)?>&amp;section=editor&amp;draft=<?=(int)$d['source_key']?>#rubric-editor">Edit Draft</a></div></td></tr><?php endforeach;?><?php if(!$savedDrafts):?><tr><td colspan="3">No saved rubric drafts.</td></tr><?php endif;?></tbody></table></div></div>
<div class="m5-card" id="rubric-history"><h3 class="m5-card-title">Rubric Version History</h3><div class="table-responsive"><table class="m5-table"><thead><tr><th>Version</th><th>Activated</th><th>Source</th><th>Status</th><th class="rubric-actions-heading">Actions</th></tr></thead><tbody><?php foreach($versions as $v):?><tr><td>#<?=(int)$v['id']?></td><td><?=$h($v['created_at'])?></td><td><?php if($v['source_tool_id']):?><a href="tool-download.php?id=<?=(int)$v['source_tool_id']?>">Uploaded Tool #<?=(int)$v['source_tool_id']?></a><?php else:?>Manual<?php endif;?></td><td><?=(int)$v['id']===$base?'Active':'Historical'?></td><td class="rubric-actions-cell"><div class="rubric-actions"><a class="m5-btn m5-btn-secondary m5-btn-sm" href="rubric-list.php?type=<?=$h($type)?>&amp;version=<?=(int)$v['id']?>#rubric-version">View Rubric</a><?php if((int)$v['id']!==$base):?><a class="m5-btn m5-btn-secondary m5-btn-sm" href="rubric-list.php?type=<?=$h($type)?>&amp;version=<?=(int)$v['id']?>#rubric-version">Reactivate</a><?php endif;?></div></td></tr><?php endforeach;?><tr><td>Original</td><td>Baseline</td><td>Institutional rubric</td><td><?=$base?'Historical':'Active'?></td><td class="rubric-actions-cell"><div class="rubric-actions"><a class="m5-btn m5-btn-secondary m5-btn-sm" href="rubric-list.php?type=<?=$h($type)?>&amp;version=original#rubric-version">View Rubric</a><?php if($base):?><a class="m5-btn m5-btn-secondary m5-btn-sm" href="rubric-list.php?type=<?=$h($type)?>&amp;version=original#rubric-version">Reactivate</a><?php endif;?></div></td></tr></tbody></table></div></div>
</div></main>
<script src="<?=BASE_URL?>/public/assets/js/evaluation-rubrics.js?v=phase2-drafts1" defer></script>
<?php include __DIR__.'/../../../app/views/layouts/footer.php';?>
