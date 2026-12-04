<?php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/helpers/csrf.php';
require_once __DIR__ . '/../../../app/services/FacultyWorkloadService.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';

RoleMiddleware::allow('Program Head', 'Academic Head');

$db = Database::getConnection();
$user = getCurrentUser() ?? [];
$role = strtolower(trim((string)($user['role_name'] ?? '')));
$departmentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$departmentId || $departmentId < 1) {
    http_response_code(400);
    exit('A valid department ID is required.');
}

$departmentStmt = $db->prepare("SELECT d.*, CONCAT(u.first_name, ' ', u.last_name) AS program_head_name
                                FROM departments d
                                LEFT JOIN users u ON u.id = d.program_head_user_id
                                WHERE d.id = :id LIMIT 1");
$departmentStmt->execute(['id' => $departmentId]);
$department = $departmentStmt->fetch(PDO::FETCH_ASSOC);
if (!$department) {
    http_response_code(404);
    exit('Department not found.');
}

// Program Heads may view people only in the department assigned to them.
if ($role === 'program head' && (int)($department['program_head_user_id'] ?? 0) !== (int)($user['id'] ?? 0)) {
    http_response_code(403);
    exit('You can only view applicants and faculty in your assigned department.');
}
$isAssignedProgramHead = $role === 'program head' && (int)($department['program_head_user_id'] ?? 0) === (int)($user['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    if (!$isAssignedProgramHead) {
        http_response_code(403);
        exit('Only the Program Head assigned to this department may manage its teaching subjects.');
    }
    $action = (string)($_POST['action'] ?? '');
    if (in_array($action, ['create_term','save_term_dates','activate_term'], true)) {
        http_response_code(403);
        exit('Academic terms are managed exclusively by the Academic Head.');
    }
    if (in_array($action, ['update_faculty_limit','assign_section','remove_section'], true)) {
        try {
            if ($action === 'update_faculty_limit') {
                $fid=(int)($_POST['faculty_id']??0);
                $raw=$_POST['max_teaching_units']??'';
                $units=FacultyWorkloadService::units($raw);
                if ($units===null || $units<=0) throw new DomainException('Enter a positive teaching-load limit in units.');
                $st=$db->prepare("SELECT f.id FROM faculty f JOIN positions p ON p.id=f.position_id WHERE f.id=? AND p.department_id=? AND f.status='active'");
                $st->execute([$fid,$departmentId]);
                if (!$st->fetchColumn()) throw new DomainException('Faculty not found in your department.');
                $db->beginTransaction();
                $db->prepare('SELECT id FROM faculty WHERE id=? FOR UPDATE')->execute([$fid]);
                $load=$db->prepare('SELECT MAX(total) FROM (SELECT SUM(assigned_units) AS total FROM faculty_teaching_assignments WHERE faculty_id=? GROUP BY academic_term_id) x');
                $load->execute([$fid]);
                if ((float)$load->fetchColumn()>$units) throw new DomainException('Limit cannot be below an existing term workload.');
                $db->prepare('UPDATE faculty SET max_teaching_units=? WHERE id=?')->execute([$units,$fid]);
                $db->commit();
                $_SESSION['flash_success']='Faculty teaching-load limit updated.';
            } elseif ($action === 'assign_section') {
                $tid=(int)($_POST['term_id']??0);
                $st=$db->prepare('SELECT id FROM academic_terms WHERE id=? AND department_id=? AND is_active=1');
                $st->execute([$tid,$departmentId]);
                if (!$st->fetchColumn()) throw new DomainException('Select the department’s active academic term.');
                FacultyWorkloadService::allocate($db,(int)($_POST['faculty_id']??0),(int)($_POST['subject_id']??0),$tid,(string)($_POST['section_name']??''),(int)$user['id']);
                $_SESSION['flash_success']='Teaching section assigned.';
            } else {
                $id=(int)($_POST['assignment_id']??0);
                $st=$db->prepare('DELETE fta FROM faculty_teaching_assignments fta JOIN academic_terms t ON t.id=fta.academic_term_id JOIN faculty f ON f.id=fta.faculty_id JOIN positions p ON p.id=f.position_id WHERE fta.id=? AND t.department_id=? AND p.department_id=? AND t.is_active=1');
                $st->execute([$id,$departmentId,$departmentId]);
                if (!$st->rowCount()) throw new DomainException('Current-term section assignment not found.');
                $_SESSION['flash_success']='Teaching section removed.';
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if (!($e instanceof DomainException)) error_log('Workload operation failed: '.$e->getMessage());
            $_SESSION['flash_error']=$e instanceof DomainException ? $e->getMessage() : 'Unable to save workload changes. Check that migration SQL has been imported.';
        }
        header('Location: '.BASE_URL.'/modules/module8-admin/departments/department-people.php?id='.$departmentId); exit;
    }
    if ($action === 'add_department_subject') {
        $subjectName = trim((string)($_POST['subject_name'] ?? ''));
        $subjectDescription = trim((string)($_POST['subject_description'] ?? ''));
        $creditUnits=FacultyWorkloadService::units($_POST['credit_units']??'');
        if ($subjectName === '' || mb_strlen($subjectName) > 255 || $creditUnits===null) {
            $_SESSION['flash_error'] = 'Enter a subject name up to 255 characters.';
        } else {
            try {
                $insertSubject = $db->prepare("INSERT INTO department_subjects (department_id, subject_name, description, credit_units, created_by) VALUES (:department_id, :subject_name, :description, :credit_units, :created_by)");
                $insertSubject->execute(['department_id' => $departmentId, 'subject_name' => $subjectName, 'description' => $subjectDescription !== '' ? $subjectDescription : null, 'credit_units'=>$creditUnits, 'created_by' => (int)$user['id']]);
                $newSubjectId = (int)$db->lastInsertId();
                $audit = $db->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id, description) VALUES (:user_id, 'DEPARTMENT_SUBJECT_CREATED', 'department_subjects', :record_id, :description)");
                $audit->execute(['user_id' => (int)$user['id'], 'record_id' => $newSubjectId, 'description' => 'Program Head added subject ' . $subjectName . ' to department #' . $departmentId . '.']);
                $_SESSION['flash_success'] = 'Department subject added.';
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') $_SESSION['flash_error'] = 'That subject already exists in this department.';
                else { error_log('Department subject insert failed: ' . $e->getMessage()); $_SESSION['flash_error'] = 'The subject could not be saved.'; }
            }
        }
        header('Location: ' . BASE_URL . '/modules/module8-admin/departments/department-people.php?id=' . $departmentId);
        exit;
    }
    if ($action === 'save_faculty_subjects') {
        $facultyId = filter_var($_POST['faculty_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        $facultyCheck = $db->prepare("SELECT f.id, f.position_id FROM faculty f JOIN positions p ON p.id = f.position_id WHERE f.id = :faculty_id AND p.department_id = :department_id AND f.status = 'active' LIMIT 1");
        $facultyCheck->execute(['faculty_id' => $facultyId, 'department_id' => $departmentId]);
        if (!($facultyRecord = $facultyCheck->fetch(PDO::FETCH_ASSOC))) {
            $_SESSION['flash_error'] = 'The selected active faculty member does not belong to this department.';
        } else {
            $selected = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['subject_ids'] ?? [])), static fn($id) => $id > 0)));
            $validIds = [];
            if ($selected) {
                $placeholders = implode(',', array_fill(0, count($selected), '?'));
                $validStmt = $db->prepare("SELECT ds.id FROM department_subjects ds JOIN position_subjects ps ON ps.subject_id = ds.id AND ps.position_id = ? WHERE ds.department_id = ? AND ds.is_active = 1 AND ds.id IN ($placeholders)");
                $validStmt->execute(array_merge([(int)$facultyRecord['position_id'], $departmentId], $selected));
                $validIds = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));
            }
            if (count($validIds) !== count($selected)) {
                $_SESSION['flash_error'] = 'One or more selected subjects are not linked to this faculty member’s position or are inactive.';
            } else {
                try {
                    $db->beginTransaction();
                    $deactivate = $db->prepare("UPDATE faculty_subject_assignments SET status = 'inactive' WHERE faculty_id = :faculty_id");
                    $deactivate->execute(['faculty_id' => $facultyId]);
                    $assign = $db->prepare("INSERT INTO faculty_subject_assignments (faculty_id, subject_id, assigned_by, status) VALUES (:faculty_id, :subject_id, :assigned_by, 'active') ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by), assigned_at = CURRENT_TIMESTAMP, status = 'active'");
                    foreach ($validIds as $subjectId) $assign->execute(['faculty_id' => $facultyId, 'subject_id' => $subjectId, 'assigned_by' => (int)$user['id']]);
                    $subjectNames = [];
                    if ($validIds) {
                        $namePlaceholders = implode(',', array_fill(0, count($validIds), '?'));
                        $nameStmt = $db->prepare("SELECT subject_name FROM department_subjects WHERE department_id = ? AND id IN ($namePlaceholders) ORDER BY subject_name");
                        $nameStmt->execute(array_merge([$departmentId], $validIds));
                        $subjectNames = $nameStmt->fetchAll(PDO::FETCH_COLUMN);
                    }
                    $audit = $db->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id, description) VALUES (:user_id, 'FACULTY_SUBJECTS_UPDATED', 'faculty', :record_id, :description)");
                    $audit->execute(['user_id' => (int)$user['id'], 'record_id' => $facultyId, 'description' => 'Program Head updated teaching subjects for faculty #' . $facultyId . ': ' . implode(', ', $subjectNames)]);
                    $db->commit();
                    $_SESSION['flash_success'] = 'Teaching subjects updated for the faculty member.';
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    error_log('Faculty subject assignment failed: ' . $e->getMessage());
                    $_SESSION['flash_error'] = 'The teaching subject assignments could not be saved.';
                }
            }
        }
        header('Location: ' . BASE_URL . '/modules/module8-admin/departments/department-people.php?id=' . $departmentId);
        exit;
    }
    http_response_code(400);
    exit('Unknown action.');
}

$termsStmt=$db->prepare('SELECT * FROM academic_terms WHERE department_id=? ORDER BY is_active DESC, academic_year DESC, id DESC');
$termsStmt->execute([$departmentId]);
$academicTerms=$termsStmt->fetchAll(PDO::FETCH_ASSOC);
$activeTerm=null;
foreach ($academicTerms as $term) { if ((int)$term['is_active']===1) { $activeTerm=$term; break; } }
$sectionAssignments=[];
$loadByFaculty=[];
if ($activeTerm) {
    $loads=$db->prepare('SELECT fta.*, ds.subject_name, a.first_name, a.last_name FROM faculty_teaching_assignments fta JOIN department_subjects ds ON ds.id=fta.subject_id JOIN faculty f ON f.id=fta.faculty_id JOIN positions p ON p.id=f.position_id JOIN applicants a ON a.id=f.applicant_id WHERE fta.academic_term_id=? AND p.department_id=? ORDER BY a.last_name, ds.subject_name,fta.section_name');
    $loads->execute([(int)$activeTerm['id'],$departmentId]);
    $sectionAssignments=$loads->fetchAll(PDO::FETCH_ASSOC);
    foreach ($sectionAssignments as $entry) $loadByFaculty[(int)$entry['faculty_id']]=($loadByFaculty[(int)$entry['faculty_id']]??0)+(float)$entry['assigned_units'];
}
$subjectStmt = $db->prepare("SELECT id, subject_name, description, credit_units FROM department_subjects WHERE department_id = :department_id AND is_active = 1 ORDER BY subject_name");
$subjectStmt->execute(['department_id' => $departmentId]);
$departmentSubjects = $subjectStmt->fetchAll(PDO::FETCH_ASSOC);

$positionStmt = $db->prepare("SELECT p.id, p.name, p.description, p.is_active
                              FROM positions p
                              WHERE p.department_id = :department_id
                              ORDER BY p.name ASC");
$positionStmt->execute(['department_id' => $departmentId]);
$positions = $positionStmt->fetchAll(PDO::FETCH_ASSOC);

$applicantStmt = $db->prepare("SELECT a.id AS applicant_id, a.title, a.first_name, a.middle_name, a.last_name, a.suffix,
                                      a.email, app.id AS application_id, app.status AS application_status,
                                      hp.current_stage, hp.started_at
                               FROM applications app
                               JOIN applicants a ON a.id = app.applicant_id
                               JOIN positions p ON p.id = app.position_id
                               LEFT JOIN hiring_processes hp ON hp.application_id = app.id
                               WHERE p.id = :position_id
                               ORDER BY app.applied_at DESC, a.last_name ASC, a.first_name ASC");
$facultyStmt = $db->prepare("SELECT f.id AS faculty_id, f.applicant_id, f.employment_date, f.max_teaching_units, f.status AS faculty_status,
                                    a.title, a.first_name, a.middle_name, a.last_name, a.suffix
                             FROM faculty f
                             JOIN applicants a ON a.id = f.applicant_id
                             WHERE f.position_id = :position_id
                             ORDER BY a.last_name ASC, a.first_name ASC");

$peopleByPosition = [];
foreach ($positions as $position) {
    $applicantStmt->execute(['position_id' => (int)$position['id']]);
    $applications = $applicantStmt->fetchAll(PDO::FETCH_ASSOC);
    $facultyStmt->execute(['position_id' => (int)$position['id']]);
    $faculty = $facultyStmt->fetchAll(PDO::FETCH_ASSOC);
    $linkedPositionSubjectsStmt = $db->prepare("SELECT ds.subject_name FROM position_subjects ps JOIN department_subjects ds ON ds.id = ps.subject_id JOIN positions p ON p.id = ps.position_id AND p.department_id = ds.department_id WHERE ps.position_id = :position_id AND ds.is_active = 1 ORDER BY ds.subject_name");
    $linkedPositionSubjectsStmt->execute(['position_id' => (int)$position['id']]);
    $linkedPositionSubjects = $linkedPositionSubjectsStmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($faculty as &$facultyMember) {
        $positionSubjectStmt = $db->prepare("SELECT ds.id, ds.subject_name, ds.credit_units FROM position_subjects ps JOIN department_subjects ds ON ds.id = ps.subject_id WHERE ps.position_id = :position_id AND ds.department_id = :department_id AND ds.is_active = 1 ORDER BY ds.subject_name");
        $positionSubjectStmt->execute(['position_id' => (int)$position['id'], 'department_id' => $departmentId]);
        $facultyMember['position_subject_options'] = $positionSubjectStmt->fetchAll(PDO::FETCH_ASSOC);
        $assignmentStmt = $db->prepare("SELECT dsa.subject_id, ds.subject_name FROM faculty_subject_assignments dsa JOIN department_subjects ds ON ds.id = dsa.subject_id WHERE dsa.faculty_id = :faculty_id AND dsa.status = 'active' AND ds.is_active = 1 ORDER BY ds.subject_name");
        $assignmentStmt->execute(['faculty_id' => (int)$facultyMember['faculty_id']]);
        $facultyMember['subject_assignments'] = $assignmentStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    unset($facultyMember);
    $peopleByPosition[(int)$position['id']] = ['applications' => $applications, 'faculty' => $faculty, 'subjects' => $linkedPositionSubjects];
}

// Group current-term sections with their faculty members for the workload-focused UI.
$sectionsByFaculty = [];
$totalAssignedUnits = 0.0;
foreach ($sectionAssignments as $entry) {
    $sectionsByFaculty[(int)$entry['faculty_id']][] = $entry;
    $totalAssignedUnits += (float)$entry['assigned_units'];
}
$facultyCount = 0;
$activeFacultyCount = 0;
foreach ($peopleByPosition as $group) {
    $facultyCount += count($group['faculty']);
    foreach ($group['faculty'] as $member) {
        if ($member['faculty_status'] === 'active') $activeFacultyCount++;
    }
}

function departmentPeopleName(array $person): string {
    return trim(implode(' ', array_filter([
        $person['title'] ?? null,
        $person['first_name'] ?? null,
        $person['middle_name'] ?? null,
        $person['last_name'] ?? null,
        $person['suffix'] ?? null,
    ], static fn($part) => trim((string)$part) !== '')));
}

$pageTitle = 'Department People - ' . $department['name'];
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/faculty-workload.css">
<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header m8-flex-between">
            <div>
                <h1><?= htmlspecialchars($department['name']) ?> — Positions &amp; People</h1>
                <p class="m8-subtitle">Program Head: <?= htmlspecialchars($department['program_head_name'] ?: 'Not assigned') ?></p>
            </div>
            <div class="m8-department-page-actions"><a href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-list.php?department_id=<?= (int)$departmentId ?>" class="m8-btn m8-btn-primary">View Subject List</a><a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-list.php" class="m8-btn m8-btn-secondary">Back to Departments</a></div>
        </div>
        <?php foreach (['flash_success' => 'success', 'flash_error' => 'danger'] as $flashKey => $flashType): if (!empty($_SESSION[$flashKey])): ?>
            <div class="alert alert-<?= $flashType ?> m8-department-flash"><?= htmlspecialchars((string)$_SESSION[$flashKey]); unset($_SESSION[$flashKey]); ?></div>
        <?php endif; endforeach; ?>

        <nav class="fhs-load-jump" aria-label="Department page sections">
            <a href="#academic-term">Academic Term</a>
            <a href="#faculty-loads">Faculty Teaching Loads</a>
            <a href="#teaching-subjects">Department Subjects</a>
            <a href="#positions-applicants">Positions &amp; Applicants</a>
        </nav>

        <section class="m8-card fhs-load-section" id="academic-term" aria-labelledby="fhs-term-heading">
            <div class="fhs-load-heading">
                <div>
                    <h2 id="fhs-term-heading" class="m8-section-title">Academic Term</h2>
                    <p class="m8-subtitle">Teaching loads are calculated for the current academic term.</p>
                </div>
                <span class="m8-badge <?= $activeTerm ? 'm8-badge-success' : 'm8-badge-warning' ?>"><?= $activeTerm ? 'Active term' : 'No active term' ?></span>
            </div>
            <p class="fhs-load-term-name"><strong><?= $activeTerm ? htmlspecialchars($activeTerm['academic_year'] . ' · ' . $activeTerm['term_name']) : 'No term configured' ?></strong></p>
            <div class="fhs-load-stats" aria-label="Department teaching load summary">
                <div class="fhs-load-stat"><span>Active faculty</span><strong><?= $activeFacultyCount ?></strong></div>
                <div class="fhs-load-stat"><span>Assigned sections</span><strong><?= count($sectionAssignments) ?></strong></div>
                <div class="fhs-load-stat"><span>Assigned units</span><strong><?= number_format($totalAssignedUnits, 2) ?></strong></div>
            </div>
            <?php if ($activeTerm): ?>
                <p class="fhs-load-help">Semester dates: <?= htmlspecialchars(($activeTerm['start_date']??'Not set').' to '.($activeTerm['end_date']??'Not set')) ?> · Managed by the Academic Head.</p>
            <?php endif; ?>
        </section>

        <section class="m8-card fhs-load-section" id="faculty-loads" aria-labelledby="fhs-faculty-heading">
            <div class="fhs-load-heading">
                <div>
                    <h2 id="fhs-faculty-heading" class="m8-section-title">Faculty Teaching Loads</h2>
                    <p class="m8-subtitle">Review each faculty member's sections and unit capacity before making changes.</p>
                </div>
                <span class="fhs-load-heading-count"><?= $facultyCount ?> faculty</span>
            </div>
            <?php if (!$facultyCount): ?>
                <p class="fhs-load-empty">No faculty members are assigned to this department's positions yet.</p>
            <?php else: ?>
                <div class="fhs-load-faculty-toolbar">
                    <label for="fhs-load-faculty-search">Search faculty</label>
                    <input type="search" class="form-control fhs-load-faculty-search" id="fhs-load-faculty-search" data-fhs-load-search placeholder="Search faculty name or position" autocomplete="off">
                    <span class="fhs-load-filter-count" data-fhs-load-count aria-live="polite"><?= $facultyCount ?> faculty shown</span>
                </div>
                <p class="fhs-load-empty fhs-load-search-empty" data-fhs-load-no-results hidden>No matching faculty members. Try another name or position.</p>
                <div class="fhs-load-faculty-list">
                    <?php foreach ($positions as $position): $group = $peopleByPosition[(int)$position['id']]; ?>
                        <?php foreach ($group['faculty'] as $faculty):
                            $fid = (int)$faculty['faculty_id'];
                            $used = (float)($loadByFaculty[$fid] ?? 0);
                            $limit = $faculty['max_teaching_units'] !== null ? (float)$faculty['max_teaching_units'] : null;
                            $remaining = $limit !== null ? max(0.0, $limit - $used) : null;
                            $atLimit = $limit !== null && $used >= $limit - 0.0001;
                            $memberSections = $sectionsByFaculty[$fid] ?? [];
                            $isActiveFaculty = $faculty['faculty_status'] === 'active';
                            $canManageFaculty = $isAssignedProgramHead && $isActiveFaculty;
                            $name = departmentPeopleName($faculty);
                            $isOverLimit = $limit !== null && $used > $limit + 0.0001;
                        ?>
                            <details class="fhs-load-faculty" id="faculty-<?= $fid ?>" data-fhs-load-faculty data-search="<?= htmlspecialchars($name . ' ' . $position['name'], ENT_QUOTES, 'UTF-8') ?>" aria-labelledby="faculty-name-<?= $fid ?>">
                                <summary class="fhs-load-faculty-summary">
                                    <span class="fhs-load-faculty-summary-top">
                                        <span class="fhs-load-faculty-identity">
                                            <span class="fhs-load-faculty-name" id="faculty-name-<?= $fid ?>"><?= htmlspecialchars($name) ?></span>
                                            <span class="fhs-load-faculty-subtitle"><?= htmlspecialchars($position['name']) ?> · <?= !empty($faculty['employment_date']) ? 'Employed ' . htmlspecialchars(date('M d, Y', strtotime($faculty['employment_date']))) : 'Employment date not provided' ?></span>
                                        </span>
                                        <span class="fhs-load-faculty-summary-meta">
                                            <span class="m8-badge <?= $isActiveFaculty ? 'm8-badge-success' : 'm8-badge-neutral' ?>"><?= htmlspecialchars(ucfirst((string)$faculty['faculty_status'])) ?></span>
                                            <span class="fhs-load-faculty-summary-stat"><?= count($memberSections) ?> <?= count($memberSections) === 1 ? 'section' : 'sections' ?></span>
                                            <strong class="fhs-load-faculty-summary-units"><?= number_format($used, 2) ?> / <?= $limit === null ? 'Not set' : number_format($limit, 2) ?> units</strong>
                                        </span>
                                    </span>
                                    <span class="fhs-load-faculty-summary-capacity">
                                        <?php if ($limit !== null && $limit > 0): ?>
                                            <progress class="fhs-load-progress <?= $isOverLimit ? 'fhs-load-progress-over' : ($atLimit ? 'fhs-load-progress-full' : '') ?>" value="<?= min($used, $limit) ?>" max="<?= $limit ?>" aria-label="Teaching units assigned for <?= htmlspecialchars($name) ?>"><?= number_format($used, 2) ?> / <?= number_format($limit, 2) ?></progress>
                                            <span class="fhs-load-capacity-note <?= $isOverLimit ? 'fhs-load-capacity-alert' : '' ?>"><?= $isOverLimit ? 'Over unit limit' : ($atLimit ? 'At unit limit' : number_format($remaining, 2) . ' units remaining') ?></span>
                                        <?php else: ?>
                                            <span class="fhs-load-capacity-note">Set a teaching-load limit before assigning sections.</span>
                                        <?php endif; ?>
                                    </span>
                                </summary>
                                <div class="fhs-load-faculty-body">
                                <div class="fhs-load-section-header">
                                    <h4>Assigned sections <span>(<?= count($memberSections) ?>)</span></h4>
                                </div>
                                <?php if (!$memberSections): ?>
                                    <p class="fhs-load-empty fhs-load-empty-inline"><?= $activeTerm ? 'No sections assigned for the active term.' : 'Activate an academic term to assign sections.' ?></p>
                                <?php else: ?>
                                    <div class="m8-table-wrapper fhs-load-table-wrapper">
                                        <table class="m8-table fhs-load-table">
                                            <thead><tr><th scope="col">Subject</th><th scope="col">Section</th><th scope="col">Units</th><?php if ($isAssignedProgramHead): ?><th scope="col">Action</th><?php endif; ?></tr></thead>
                                            <tbody>
                                                <?php foreach ($memberSections as $entry): ?>
                                                    <tr>
                                                        <td><?= htmlspecialchars($entry['subject_name']) ?></td>
                                                        <td><?= htmlspecialchars($entry['section_name']) ?></td>
                                                        <td><?= number_format((float)$entry['assigned_units'], 2) ?></td>
                                                        <?php if ($isAssignedProgramHead): ?>
                                                            <td><form method="post" data-confirm-section-removal data-subject="<?= htmlspecialchars($entry['subject_name'], ENT_QUOTES, 'UTF-8') ?>" data-section="<?= htmlspecialchars($entry['section_name'], ENT_QUOTES, 'UTF-8') ?>" data-faculty="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">
                                                                <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                                                                <input type="hidden" name="action" value="remove_section">
                                                                <input type="hidden" name="assignment_id" value="<?= (int)$entry['id'] ?>">
                                                                <button type="submit" class="m8-btn m8-btn-secondary m8-btn-sm">Remove</button>
                                                            </form></td>
                                                        <?php endif; ?>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                                <?php if ($canManageFaculty): ?>
                                    <div class="fhs-load-manage-grid">
                                        <?php if ($activeTerm && $limit !== null && $limit > $used + 0.0001 && !empty($faculty['position_subject_options'])): ?>
                                            <details class="fhs-load-disclosure fhs-load-assign">
                                                <summary>+ Assign Section</summary>
                                                <div class="fhs-load-disclosure-body">
                                                    <p class="fhs-load-help">Select a subject linked to this position. Its credit units will be added to this faculty member's current load.</p>
                                                    <form method="post" class="m8-workload-form">
                                                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                                                        <input type="hidden" name="action" value="assign_section">
                                                        <input type="hidden" name="faculty_id" value="<?= $fid ?>">
                                                        <input type="hidden" name="term_id" value="<?= (int)$activeTerm['id'] ?>">
                                                        <label>Subject
                                                            <select class="form-control" name="subject_id" required>
                                                                <option value="">Select subject</option>
                                                                <?php foreach ($faculty['position_subject_options'] as $option): ?>
                                                                    <option value="<?= (int)$option['id'] ?>"><?= htmlspecialchars($option['subject_name']) ?> (<?= number_format((float)$option['credit_units'], 2) ?> units)</option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </label>
                                                        <label>Section <input class="form-control" name="section_name" maxlength="80" placeholder="e.g. BSHM-1A" required></label>
                                                        <button type="submit" class="m8-btn m8-btn-primary">Save Section</button>
                                                    </form>
                                                </div>
                                            </details>
                                        <?php elseif ($activeTerm && $atLimit): ?>
                                            <p class="fhs-load-disabled-note">At unit limit. Remove a section or adjust the limit to assign more.</p>
                                        <?php elseif (!$activeTerm): ?>
                                            <p class="fhs-load-disabled-note">Activate a term before assigning sections.</p>
                                        <?php elseif ($limit === null): ?>
                                            <p class="fhs-load-disabled-note">Set a unit limit before assigning sections.</p>
                                        <?php else: ?>
                                            <p class="fhs-load-disabled-note">Link subjects to this position before assigning sections.</p>
                                        <?php endif; ?>
                                        <details class="fhs-load-disclosure">
                                            <summary>Manage Faculty</summary>
                                            <div class="fhs-load-disclosure-body">
                                                <h4 class="fhs-load-minor-heading">Teaching-load limit</h4>
                                                <form method="post" class="m8-workload-form">
                                                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                                                    <input type="hidden" name="action" value="update_faculty_limit">
                                                    <input type="hidden" name="faculty_id" value="<?= $fid ?>">
                                                    <label>Maximum units <input class="form-control" name="max_teaching_units" type="number" min="0.01" max="999.99" step="0.01" value="<?= htmlspecialchars((string)($faculty['max_teaching_units'] ?? '')) ?>" required></label>
                                                    <button type="submit" class="m8-btn m8-btn-secondary">Save Limit</button>
                                                </form>
                                                <h4 class="fhs-load-minor-heading">Subject coverage</h4>
                                                <p class="fhs-load-help">These subject associations support staffing coverage. Actual section assignments above are tracked separately.</p>
                                                <?php if (!empty($faculty['subject_assignments'])): ?>
                                                    <div class="m8-faculty-subject-badges">
                                                        <?php foreach ($faculty['subject_assignments'] as $assignedSubject): ?><span class="m8-badge m8-badge-success"><?= htmlspecialchars($assignedSubject['subject_name']) ?></span><?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>
                                                <form method="post" class="m8-faculty-subject-form">
                                                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                                                    <input type="hidden" name="action" value="save_faculty_subjects">
                                                    <input type="hidden" name="faculty_id" value="<?= $fid ?>">
                                                    <?php $currentSubjectIds = array_map('intval', array_column($faculty['subject_assignments'], 'subject_id')); ?>
                                                    <?php foreach ($faculty['position_subject_options'] as $subject): ?>
                                                        <label class="m8-faculty-subject-option"><input type="checkbox" name="subject_ids[]" value="<?= (int)$subject['id'] ?>" <?= in_array((int)$subject['id'], $currentSubjectIds, true) ? 'checked' : '' ?>> <?= htmlspecialchars($subject['subject_name']) ?></label>
                                                    <?php endforeach; ?>
                                                    <?php if (!$faculty['position_subject_options']): ?>
                                                        <p class="fhs-load-help">No subjects are linked to this position. Use Positions → Manage Subjects first.</p>
                                                    <?php else: ?>
                                                        <button type="submit" class="m8-btn m8-btn-primary m8-faculty-subject-save">Save Subject Coverage</button>
                                                    <?php endif; ?>
                                                </form>
                                            </div>
                                        </details>
                                    </div>
                                <?php else: ?>
                                    <?php if (!empty($faculty['subject_assignments'])): ?>
                                        <p class="fhs-load-coverage-label">Coverage subjects:</p>
                                        <div class="m8-faculty-subject-badges"><?php foreach ($faculty['subject_assignments'] as $assignedSubject): ?><span class="m8-badge m8-badge-success"><?= htmlspecialchars($assignedSubject['subject_name']) ?></span><?php endforeach; ?></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                                </div>
                            </details>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($activeTerm && $sectionAssignments): ?>
                <details class="fhs-load-disclosure fhs-load-overview">
                    <summary>View All Department Sections (<?= count($sectionAssignments) ?>)</summary>
                    <div class="fhs-load-disclosure-body">
                        <div class="m8-table-wrapper"><table class="m8-table fhs-load-table">
                            <thead><tr><th scope="col">Faculty</th><th scope="col">Subject</th><th scope="col">Section</th><th scope="col">Units</th></tr></thead>
                            <tbody><?php foreach ($sectionAssignments as $entry): ?><tr><td><a href="#faculty-<?= (int)$entry['faculty_id'] ?>"><?= htmlspecialchars($entry['first_name'] . ' ' . $entry['last_name']) ?></a></td><td><?= htmlspecialchars($entry['subject_name']) ?></td><td><?= htmlspecialchars($entry['section_name']) ?></td><td><?= number_format((float)$entry['assigned_units'], 2) ?></td></tr><?php endforeach; ?></tbody>
                        </table></div>
                    </div>
                </details>
            <?php endif; ?>
        </section>

        <section class="m8-card fhs-load-section" id="teaching-subjects" aria-labelledby="fhs-subjects-heading">
            <div class="fhs-load-heading">
                <div>
                    <h2 id="fhs-subjects-heading" class="m8-section-title">Department Teaching Subjects</h2>
                    <p class="m8-subtitle">This catalog is separate from the MAQ. Link eligible subjects under Positions → Manage Subjects.</p>
                </div>
                <span class="fhs-load-heading-count"><?= count($departmentSubjects) ?> subjects</span>
            </div>
            <?php if ($departmentSubjects): ?>
                <div class="m8-department-subject-badges fhs-load-subject-badges">
                    <?php foreach ($departmentSubjects as $subject): ?><span class="m8-badge m8-badge-success"><?= htmlspecialchars($subject['subject_name']) ?> (<?= number_format((float)$subject['credit_units'], 2) ?> units)</span><?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="fhs-load-empty">No subjects have been added to this department.</p>
            <?php endif; ?>
            <div class="fhs-load-section-links"><a href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-list.php?department_id=<?= (int)$departmentId ?>">View and edit subjects</a> <a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-list.php">Manage position subjects</a></div>
            <?php if ($isAssignedProgramHead): ?>
                <details class="fhs-load-disclosure fhs-load-add-subject">
                    <summary>+ Add Department Subject</summary>
                    <div class="fhs-load-disclosure-body">
                        <form method="post" class="m8-department-subject-form">
                            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                            <input type="hidden" name="action" value="add_department_subject">
                            <div><label for="subject_name">Subject name</label><input class="form-control" id="subject_name" name="subject_name" maxlength="255" required placeholder="e.g. Mobile Development"></div>
                            <div><label for="department_subject_units">Credit units</label><input class="form-control" id="department_subject_units" type="number" min="0" max="999.99" step="0.01" name="credit_units" placeholder="e.g. 3" required></div>
                            <div><label for="subject_description">Description (optional)</label><input class="form-control" id="subject_description" name="subject_description" placeholder="Optional notes"></div>
                            <div><button type="submit" class="m8-btn m8-btn-primary">Add Subject</button></div>
                        </form>
                    </div>
                </details>
            <?php endif; ?>
        </section>

        <section class="m8-card fhs-load-section" id="positions-applicants" aria-labelledby="fhs-positions-heading">
            <div class="fhs-load-heading">
                <div>
                    <h2 id="fhs-positions-heading" class="m8-section-title">Positions &amp; Applicants</h2>
                    <p class="m8-subtitle">Expand a position to review its eligible subjects, applicants, and faculty roster.</p>
                </div>
                <span class="fhs-load-heading-count"><?= count($positions) ?> positions</span>
            </div>
            <?php if (!$positions): ?>
                <p class="fhs-load-empty">No positions have been registered for this department.</p>
            <?php else: ?>
                <div class="fhs-load-position-list">
                    <?php foreach ($positions as $position): $group = $peopleByPosition[(int)$position['id']]; ?>
                        <details class="fhs-load-disclosure fhs-load-position">
                            <summary>
                                <span class="fhs-load-position-title"><?= htmlspecialchars($position['name']) ?></span>
                                <span class="fhs-load-position-counts"><?= count($group['applications']) ?> applicants · <?= count($group['faculty']) ?> faculty</span>
                                <span class="m8-badge <?= $position['is_active'] ? 'm8-badge-success' : 'm8-badge-neutral' ?>"><?= $position['is_active'] ? 'Active' : 'Inactive' ?></span>
                            </summary>
                            <div class="fhs-load-disclosure-body">
                                <?php if (!empty($position['description'])): ?><p class="m8-subtitle"><?= htmlspecialchars($position['description']) ?></p><?php endif; ?>
                                <div class="m8-position-linked-subjects"><strong>Position subjects:</strong>
                                    <?php if (!empty($group['subjects'])): ?>
                                        <?php foreach ($group['subjects'] as $linkedSubjectName): ?><span class="m8-badge m8-badge-info"><?= htmlspecialchars($linkedSubjectName) ?></span><?php endforeach; ?>
                                    <?php else: ?><span class="m8-subtitle">No linked subjects. Use Manage Subjects from Positions.</span><?php endif; ?>
                                </div>
                                <h3 class="fhs-load-minor-heading">Applicants / Applications (<?= count($group['applications']) ?>)</h3>
                                <div class="m8-table-wrapper"><table class="m8-table"><thead><tr><th scope="col">Applicant</th><th scope="col">Email</th><th scope="col">Application Status</th><th scope="col">Hiring Stage</th></tr></thead><tbody>
                                    <?php if (!$group['applications']): ?><tr><td colspan="4" class="m8-text-center">No applications for this position.</td></tr><?php else: foreach ($group['applications'] as $applicant): ?>
                                        <tr><td><strong><?= htmlspecialchars(departmentPeopleName($applicant)) ?></strong></td><td><?= htmlspecialchars($applicant['email'] ?: 'N/A') ?></td><td><?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string)($applicant['application_status'] ?: 'N/A')))) ?></td><td><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)($applicant['current_stage'] ?: 'Not started')))) ?></td></tr>
                                    <?php endforeach; endif; ?>
                                </tbody></table></div>
                                <h3 class="fhs-load-minor-heading">Faculty Members (<?= count($group['faculty']) ?>)</h3>
                                <?php if (!$group['faculty']): ?><p class="fhs-load-help">No faculty members assigned to this position.</p>
                                <?php else: ?><div class="fhs-load-roster">
                                    <?php foreach ($group['faculty'] as $faculty): ?><a href="#faculty-<?= (int)$faculty['faculty_id'] ?>"><?= htmlspecialchars(departmentPeopleName($faculty)) ?></a><?php endforeach; ?>
                                </div><?php endif; ?>
                            </div>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>
<script src="<?= BASE_URL ?>/public/assets/js/faculty-workload.js" defer></script>
<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>
