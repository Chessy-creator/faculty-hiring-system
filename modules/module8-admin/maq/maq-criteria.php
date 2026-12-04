<?php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/helpers/csrf.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/MAQ.php';
require_once __DIR__ . '/../../../app/models/Position.php';
require_once __DIR__ . '/../../../app/models/AuditLog.php';

RoleMiddleware::allow('Academic Head');

$maqModel = new MAQ();
$positionModel = new Position();
$auditModel = new AuditLog();
$versionId = (int)($_GET['version_id'] ?? 0);
$version = $maqModel->getVersionById($versionId);
if (!$version) {
    $_SESSION['flash_error'] = 'MAQ version not found.';
    header('Location: ' . BASE_URL . '/modules/module8-admin/maq/maq-list.php'); exit;
}

$positions = $positionModel->getAll();
$selectedPosition = isset($_GET['position_id']) ? (int)$_GET['position_id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf'] ?? null);
    if ($version['status'] !== 'draft') {
        $_SESSION['flash_error'] = 'Published or archived MAQ versions are locked.';
    } else {
        $action = $_POST['action'] ?? '';
        $ok = false; $message = '';
        if ($action === 'add_subject') {
            $subjectId = $maqModel->addSubject(['maq_version_id'=>$versionId,'position_id'=>(int)($_POST['position_id'] ?? 0),'subject_name'=>trim($_POST['subject_name'] ?? '')]);
            $ok = $subjectId !== false; $message = $ok ? 'Subject/course added.' : 'Subject/course could not be added. Check the position and duplicate name.';
            if ($ok) $auditModel->log($_SESSION['user']['id'],'ADD_MAQ_SUBJECT','maq_subjects',(int)$subjectId,"Added structured MAQ subject to version {$versionId}");
        } elseif ($action === 'delete_subject') {
            $subjectId=(int)($_POST['subject_id'] ?? 0); $ok=$maqModel->deleteSubject($subjectId,$versionId); $message=$ok?'Subject/course removed.':'Subject/course could not be removed.';
            if ($ok) $auditModel->log($_SESSION['user']['id'],'DELETE_MAQ_SUBJECT','maq_subjects',$subjectId,"Deleted structured MAQ subject from version {$versionId}");
        } elseif ($action === 'add_group') {
            $groupId=$maqModel->addQualificationGroup((int)($_POST['subject_id'] ?? 0),trim($_POST['group_name'] ?? ''),trim($_POST['group_code'] ?? '') ?: null); $ok=$groupId!==false; $message=$ok?'Qualification group added.':'Qualification group could not be added.';
        } elseif ($action === 'delete_group') {
            $groupId=(int)($_POST['group_id'] ?? 0); $ok=$maqModel->deleteQualificationGroup($groupId); $message=$ok?'Qualification group removed.':'Qualification group could not be removed.';
        } elseif ($action === 'add_option') {
            $optionId=$maqModel->addQualificationOption((int)($_POST['group_id'] ?? 0),trim($_POST['qualification_name'] ?? '')); $ok=$optionId!==false; $message=$ok?'Accepted qualification added.':'Accepted qualification could not be added.';
        } elseif ($action === 'delete_option') {
            $optionId=(int)($_POST['option_id'] ?? 0); $ok=$maqModel->deleteQualificationOption($optionId); $message=$ok?'Accepted qualification removed.':'Accepted qualification could not be removed.';
        } elseif ($action === 'add_eligibility') {
            $reqId=$maqModel->addEligibilityRequirement((int)($_POST['subject_id'] ?? 0),trim($_POST['requirement'] ?? ''),$_POST['requirement_type'] ?? 'required'); $ok=$reqId!==false; $message=$ok?'Eligibility requirement added.':'Eligibility requirement could not be added.';
        } elseif ($action === 'delete_eligibility') {
            $reqId=(int)($_POST['requirement_id'] ?? 0); $ok=$maqModel->deleteEligibilityRequirement($reqId); $message=$ok?'Eligibility requirement removed.':'Eligibility requirement could not be removed.';
        }
        $_SESSION[$ok?'flash_success':'flash_error']=$message;
    }
    header('Location: ' . BASE_URL . "/modules/module8-admin/maq/maq-criteria.php?version_id={$versionId}" . ($selectedPosition ? "&position_id={$selectedPosition}" : '')); exit;
}

$subjects = $maqModel->getStructuredByVersion($versionId, $selectedPosition);
$pageTitle = "Structured MAQ - Academic Oversight";
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<div class="m8-layout">
<?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
<main class="m8-main-content">
    <div class="m8-header m8-flex-between">
        <div><h1>Structured MAQ: <?= htmlspecialchars($version['version_name']) ?></h1><p class="m8-subtitle">Course/Subject → Qualification Group → Accepted Qualification → Eligibility &nbsp;|&nbsp; Status: <strong><?= strtoupper(htmlspecialchars($version['status'])) ?></strong></p></div>
        <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-list.php" class="m8-btn m8-btn-secondary">&larr; Back to Versions</a>
    </div>
    <?php foreach (['flash_success'=>'m8-alert-success','flash_error'=>'m8-alert-danger'] as $key=>$class): if(isset($_SESSION[$key])): ?><div class="m8-alert <?= $class ?>"><?= htmlspecialchars($_SESSION[$key]); unset($_SESSION[$key]); ?></div><?php endif; endforeach; ?>

    <?php if ($version['status'] === 'draft'): ?>
    <div class="m8-card m8-form-container m8-mb-1">
        <h3>Add Subject / Course</h3>
        <form method="POST">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="action" value="add_subject">
            <div class="m8-grid-2">
                <div class="m8-form-group"><label>Position *</label><select name="position_id" class="m8-input" required><?php foreach($positions as $p): ?><option value="<?= $p['id'] ?>" <?= $selectedPosition===$p['id']?'selected':'' ?>><?= htmlspecialchars($p['department_name'].' - '.$p['name']) ?></option><?php endforeach; ?></select></div>
                <div class="m8-form-group"><label>Subject / Course *</label><input class="m8-input" name="subject_name" required placeholder="e.g., Understanding the Self"></div>
            </div>
            <button class="m8-btn m8-btn-primary">+ Add Subject / Course</button>
        </form>
    </div>
    <?php else: ?><div class="m8-alert m8-alert-info">This MAQ version is locked. Its structured requirements remain unchanged for historical assessment integrity.</div><?php endif; ?>

    <div class="m8-card">
        <div class="m8-flex-between m8-mb-1"><h3>Configured Subjects / Courses</h3><form method="GET" class="m8-filter-form"><input type="hidden" name="version_id" value="<?= $versionId ?>"><select name="position_id" onchange="this.form.submit()" class="m8-input-sm"><option value="">-- All Positions --</option><?php foreach($positions as $p): ?><option value="<?= $p['id'] ?>" <?= $selectedPosition===$p['id']?'selected':'' ?>><?= htmlspecialchars($p['name']) ?></option><?php endforeach; ?></select></form></div>
        <?php if (!$subjects): ?><p class="m8-text-center">No structured subjects configured yet.</p><?php endif; ?>
        <?php foreach($subjects as $subject): ?>
        <div class="m8-card u-ex-df6dacbb4a">
            <div class="m8-flex-between">
                <div><h3 class="u-ex-c81ce4b250"><?= htmlspecialchars($subject['subject_name']) ?></h3><div class="text-muted"><?= htmlspecialchars($subject['department_name'].' - '.$subject['position_name']) ?></div></div>
                <?php if($version['status']==='draft'): ?><form method="POST" onsubmit="return confirm('Remove this subject and its structured requirements?');"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="action" value="delete_subject"><input type="hidden" name="subject_id" value="<?= $subject['id'] ?>"><button class="m8-btn-sm m8-btn-danger">Delete Subject</button></form><?php endif; ?>
            </div>

            <div class="u-ex-86de7ac63a"><strong>Qualification Groups / Professions</strong>
            <?php foreach($subject['qualification_groups'] as $group): ?>
                <div class="u-ex-63a01b6f10">
                    <div class="m8-flex-between"><div><strong><?= htmlspecialchars($group['group_name']) ?></strong><?php if($group['group_code']): ?> <span class="m8-badge m8-badge-neutral"><?= htmlspecialchars($group['group_code']) ?></span><?php endif; ?></div><?php if($version['status']==='draft'): ?><form method="POST"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="action" value="delete_group"><input type="hidden" name="group_id" value="<?= $group['id'] ?>"><button class="m8-btn-sm m8-btn-danger">Delete Group</button></form><?php endif; ?></div>
                    <div class="u-ex-6b4b69f47d"><small><strong>Accepted qualifications:</strong></small><ul class="u-ex-5038b3f322"><?php foreach($group['options'] as $option): ?><li><?= htmlspecialchars($option['qualification_name']) ?> <?php if($version['status']==='draft'): ?><form method="POST" class="u-ex-cccfa4560d"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="action" value="delete_option"><input type="hidden" name="option_id" value="<?= $option['id'] ?>"><button class="m8-btn-sm m8-btn-danger" type="submit">×</button></form><?php endif; ?></li><?php endforeach; ?><?php if(!$group['options']): ?><li class="text-muted">No accepted qualification options yet.</li><?php endif; ?></ul></div>
                    <?php if($version['status']==='draft'): ?><form method="POST" class="m8-grid-2"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="action" value="add_option"><input type="hidden" name="group_id" value="<?= $group['id'] ?>"><input class="m8-input" name="qualification_name" placeholder="e.g., AB/BS Psychology" required><button class="m8-btn m8-btn-secondary" type="submit">+ Add Accepted Qualification</button></form><?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if($version['status']==='draft'): ?><form method="POST" class="m8-grid-2 u-ex-d2c171b18b"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="action" value="add_group"><input type="hidden" name="subject_id" value="<?= $subject['id'] ?>"><input class="m8-input" name="group_name" placeholder="e.g., Psychology" required><input class="m8-input" name="group_code" placeholder="Code (optional)"><button class="m8-btn m8-btn-secondary" type="submit">+ Add Qualification Group</button></form><?php endif; ?>
            </div>

            <div class="u-ex-86de7ac63a"><strong>Eligibility / Requirements</strong>
                <ul class="u-ex-3de8d7abad"><?php foreach($subject['eligibility_requirements'] as $req): ?><li><span class="m8-badge <?= $req['requirement_type']==='required'?'m8-badge-danger':'m8-badge-warning' ?>"><?= strtoupper($req['requirement_type']) ?></span> <?= htmlspecialchars($req['requirement']) ?> <?php if($version['status']==='draft'): ?><form method="POST" class="u-ex-cccfa4560d"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="action" value="delete_eligibility"><input type="hidden" name="requirement_id" value="<?= $req['id'] ?>"><button class="m8-btn-sm m8-btn-danger">×</button></form><?php endif; ?></li><?php endforeach; ?><?php if(!$subject['eligibility_requirements']): ?><li class="text-muted">No eligibility requirement configured.</li><?php endif; ?></ul>
                <?php if($version['status']==='draft'): ?><form method="POST" class="m8-grid-2"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken()) ?>"><input type="hidden" name="action" value="add_eligibility"><input type="hidden" name="subject_id" value="<?= $subject['id'] ?>"><input class="m8-input" name="requirement" placeholder="e.g., College graduate / Preferably LET passer" required><select class="m8-input" name="requirement_type"><option value="required">Required</option><option value="preferred">Preferred</option></select><button class="m8-btn m8-btn-secondary" type="submit">+ Add Eligibility</button></form><?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</main></div>
<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>
