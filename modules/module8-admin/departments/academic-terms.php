<?php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/helpers/csrf.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/services/AcademicTermService.php';

RoleMiddleware::allow('Academic Head', 'Program Head', 'HR', 'Human Resources', 'School Administrator', 'SCHOOL_ADMIN');
$db = Database::getConnection();
$canManage = hasRole('Academic Head');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) { http_response_code(403); exit('Only the Academic Head may manage academic terms.'); }
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    try {
        $field=static fn(string $key):string => is_string($_POST[$key]??null) ? trim($_POST[$key]) : '';
        $action=$field('action');
        AcademicTermService::save($db,$action,$field('academic_year'),$field('term_name'),$field('start_date'),$field('end_date'),(int)getCurrentUserId());
        $_SESSION['flash_success']=$action==='activate_term' ? 'Academic term activated across all departments.' : 'Semester dates saved for the institution.';
    } catch (Throwable $e) {
        if (!($e instanceof DomainException)) error_log('Academic term save: '.$e->getMessage());
        $_SESSION['flash_error']=$e instanceof DomainException ? $e->getMessage() : 'Unable to save the academic term. Please try again.';
    }
    header('Location: '.BASE_URL.'/modules/module8-admin/departments/academic-terms.php'); exit;
}
$terms=AcademicTermService::terms($db);
$departmentCount=(int)$db->query('SELECT COUNT(*) FROM departments')->fetchColumn();
$active=array_values(array_filter($terms,static fn($t)=>(int)$t['active_count']>0));
$current=count($active)===1 ? $active[0] : null;
$calendarReady=$current && (int)$current['active_count']===$departmentCount && (int)$current['dated_count']===$departmentCount && !AcademicTermService::hasDateConflict($current);
$h=static fn($v):string => htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$dateLabel=static fn($v):string => $v ? (new DateTimeImmutable($v))->format('M j, Y') : 'Not set';
$pageTitle='Academic Terms';
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/faculty-workload.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/academic-terms.css">
<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content fhs-academic-terms">
        <div class="m8-header">
            <h1>Academic Terms</h1>
            <p class="m8-subtitle">Institution-wide semester dates for faculty teaching loads and applicant reapplication eligibility.</p>
        </div>
        <?php foreach (['flash_success'=>'success','flash_error'=>'danger'] as $key=>$type): if (!empty($_SESSION[$key])): ?>
            <div class="alert alert-<?= $type ?>"><?= $h($_SESSION[$key]); unset($_SESSION[$key]); ?></div>
        <?php endif; endforeach; ?>
        <section class="m8-card fhs-load-section">
            <div class="fhs-load-heading"><div><h2 class="m8-section-title">Current Academic Term</h2><p class="m8-subtitle">Managed exclusively by the Academic Head.</p></div>
            <span class="m8-badge <?= $calendarReady?'m8-badge-success':'m8-badge-warning' ?>"><?= $calendarReady?'Active':'Needs attention' ?></span></div>
            <div class="fhs-term-current-grid">
                <div class="fhs-load-stat"><span>Academic term</span><strong><?= $current ? $h($current['academic_year'].' · '.$current['term_name']) : (count($active)>1?'Conflicting active terms':'No active term') ?></strong></div>
                <div class="fhs-load-stat"><span>Semester start</span><strong><?= $current&&!AcademicTermService::hasDateConflict($current) ? $h($dateLabel($current['start_date'])) : 'Not confirmed' ?></strong></div>
                <div class="fhs-load-stat"><span>Semester end</span><strong><?= $current&&!AcademicTermService::hasDateConflict($current) ? $h($dateLabel($current['end_date'])) : 'Not confirmed' ?></strong></div>
            </div>
            <?php if (!$calendarReady): ?>
                <p class="fhs-load-help"><?= $canManage ? 'Confirm the dates of the current term below. If departments have different active terms, activate the intended term to synchronize them.' : 'The Academic Head must confirm the institution’s calendar. Contact the Academic Head for corrections.' ?></p>
            <?php endif; ?>
        </section>
        <?php if ($canManage): ?>
        <section class="m8-card fhs-load-section">
            <details class="fhs-load-disclosure" <?= !$terms?'open':'' ?>>
                <summary>Create and activate academic term</summary>
                <div class="fhs-load-disclosure-body">
                    <p class="fhs-load-help">Activation changes the current workload term for all departments. Earlier teaching assignments and term records remain intact.</p>
                    <form method="post" class="m8-workload-form">
                        <input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>">
                        <label>Academic year <input class="form-control" name="academic_year" placeholder="2026-2027" pattern="[0-9]{4}-[0-9]{4}" maxlength="9" required></label>
                        <label>Term <input class="form-control" name="term_name" placeholder="2nd Semester" maxlength="60" required></label>
                        <label>Semester start <input class="form-control" name="start_date" type="date" required></label>
                        <label>Semester end <input class="form-control" name="end_date" type="date" required></label>
                        <button type="submit" name="action" value="activate_term" class="m8-btn m8-btn-primary">Activate Term</button>
                    </form>
                </div>
            </details>
        </section>
        <?php endif; ?>
        <section class="m8-card fhs-load-section">
            <div class="fhs-load-heading"><div><h2 class="m8-section-title">Term History</h2><p class="m8-subtitle">One record per institutional term. <?= $canManage?'Save dates without changing the active workload term.':'Dates are available for reference.' ?></p></div></div>
            <?php if (!$terms): ?><p class="fhs-load-help">No academic terms have been created.</p><?php endif; ?>
            <div class="fhs-term-history-list">
            <?php foreach($terms as $term):
                $conflict=AcademicTermService::hasDateConflict($term);
                $isCurrent=(int)$term['active_count']>0;
                $fullyActive=$isCurrent && count($active)===1 && (int)$term['active_count']===$departmentCount;
                $incomplete=(int)$term['dated_count']!==(int)$term['department_count'];
            ?>
                <article class="fhs-term-history-item">
                    <div class="fhs-term-history-heading">
                        <div><strong><?= $h($term['academic_year'].' · '.$term['term_name']) ?></strong>
                        <p class="m8-subtitle"><?= $conflict?'Conflicting legacy dates — confirmation required':$h($dateLabel($term['start_date']).' – '.$dateLabel($term['end_date'])) ?></p></div>
                        <div class="fhs-term-statuses">
                            <?php if ($isCurrent): ?><span class="m8-badge <?= $fullyActive?'m8-badge-success':'m8-badge-warning' ?>"><?= $fullyActive?'Active':'Partially active' ?></span><?php endif; ?>
                            <?php if ($conflict||$incomplete): ?><span class="m8-badge m8-badge-warning"><?= $conflict?'Date conflict':'Dates incomplete' ?></span><?php endif; ?>
                        </div>
                    </div>
                    <?php if ($canManage): ?>
                    <details class="fhs-load-disclosure" <?= $isCurrent&&($conflict||$incomplete||!$fullyActive)?'open':'' ?>>
                        <summary><?= $isCurrent?'Edit semester dates':'Manage term' ?></summary>
                        <div class="fhs-load-disclosure-body">
                            <form method="post" class="m8-workload-form">
                                <input type="hidden" name="_csrf_token" value="<?= $h(csrfToken()) ?>">
                                <input type="hidden" name="academic_year" value="<?= $h($term['academic_year']) ?>">
                                <input type="hidden" name="term_name" value="<?= $h($term['term_name']) ?>">
                                <label>Semester start <input class="form-control" name="start_date" type="date" value="<?= $h($conflict?'':$term['start_date']) ?>" required></label>
                                <label>Semester end <input class="form-control" name="end_date" type="date" value="<?= $h($conflict?'':$term['end_date']) ?>" required></label>
                                <button type="submit" name="action" value="save_term_dates" class="m8-btn m8-btn-primary">Save Dates</button>
                                <?php if (!$fullyActive): ?><button type="submit" name="action" value="activate_term" class="m8-btn m8-btn-secondary">Activate Term</button><?php endif; ?>
                            </form>
                        </div>
                    </details>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
    </main>
</div>
<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>
