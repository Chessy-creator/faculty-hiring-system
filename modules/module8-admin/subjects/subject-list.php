<?php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/helpers/access.php';
require_once __DIR__ . '/../../../app/helpers/csrf.php';
require_once __DIR__ . '/../../../app/services/FacultyWorkloadService.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';

RoleMiddleware::allow('Program Head', 'Academic Head');

$db = Database::getConnection();
$user = getCurrentUser() ?? [];
$role = strtolower(trim((string)($user['role_name'] ?? '')));
$userId = (int)($user['id'] ?? 0);

// Program Heads are scoped to their assigned department. Other authorized roles
// may browse/manage the catalog across departments, but each subject remains scoped
// to the department_id stored on its own department_subjects row.
$assignedDepartmentIds = $role === 'program head' ? assignedDepartmentIds($db, $userId) : [];
$departmentId = filter_var($_GET['department_id'] ?? null, FILTER_VALIDATE_INT);
if (!$departmentId || $departmentId < 1) $departmentId = null;
if ($role === 'program head' && $departmentId !== null && !in_array((int)$departmentId, $assignedDepartmentIds, true)) {
    http_response_code(403);
    exit('You can only view subjects for your assigned departments. Contact the Academic Head if your department assignment is incorrect.');
}
$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = (string)($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'active', 'inactive'], true)) $statusFilter = 'all';

$departmentSql = 'SELECT id, name FROM departments';
$departmentParams = [];
if ($role === 'program head') {
    $departmentSql .= ' WHERE program_head_user_id = :assigned_user_id';
    $departmentParams['assigned_user_id'] = $userId;
}
$departmentSql .= ' ORDER BY name ASC';
$departmentStmt = $db->prepare($departmentSql);
$departmentStmt->execute($departmentParams);
$departments = $departmentStmt->fetchAll(PDO::FETCH_ASSOC);
$allowedDepartmentIds = array_map(static fn($row) => (int)$row['id'], $departments);

if ($role === 'program head') {
    $departmentId = $departmentId ?? ($allowedDepartmentIds[0] ?? 0);
} elseif ($departmentId !== null && !in_array((int)$departmentId, $allowedDepartmentIds, true)) {
    // Reject invalid department filters instead of silently showing the global catalog.
    $departmentId = 0;
}

$hasPositionSubjects = false;
try {
    $tableCheck = $db->query("SHOW TABLES LIKE 'position_subjects'");
    $hasPositionSubjects = (bool)$tableCheck->fetchColumn();
} catch (Throwable $e) {
    $hasPositionSubjects = false;
}

// Restore catalog-level subject creation. Program Heads can only add to their
// assigned department; Academic Heads may select a department.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'add_department_subject') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    $targetDepartmentId = filter_var($_POST['department_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
    $subjectName = trim((string)($_POST['subject_name'] ?? ''));
    $subjectDescription = trim((string)($_POST['description'] ?? ''));
    $creditUnits=FacultyWorkloadService::units($_POST['credit_units']??'');
    if ($role === 'program head' && $targetDepartmentId < 1) $targetDepartmentId = $departmentId ?: 0;
    if ($targetDepartmentId < 1 || !in_array($targetDepartmentId, $allowedDepartmentIds, true)) {
        $_SESSION['flash_error'] = 'Select a department you are allowed to manage.';
    } elseif ($subjectName === '' || mb_strlen($subjectName) > 255 || $creditUnits===null) {
        $_SESSION['flash_error'] = 'Enter a subject name up to 255 characters.';
    } else {
        try {
            $insertSubject = $db->prepare('INSERT INTO department_subjects (department_id, subject_name, description, credit_units, created_by) VALUES (:department_id, :subject_name, :description, :credit_units, :created_by)');
            $insertSubject->execute(['department_id' => $targetDepartmentId, 'subject_name' => $subjectName, 'description' => $subjectDescription !== '' ? $subjectDescription : null, 'credit_units'=>$creditUnits, 'created_by' => $userId]);
            $newSubjectId = (int)$db->lastInsertId();
            $audit = $db->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id, description) VALUES (:user_id, 'DEPARTMENT_SUBJECT_CREATED', 'department_subjects', :record_id, :description)");
            $audit->execute(['user_id' => $userId, 'record_id' => $newSubjectId, 'description' => 'Added subject ' . $subjectName . ' to department #' . $targetDepartmentId . '.']);
            $_SESSION['flash_success'] = 'Subject added to the selected department.';
            header('Location: ' . BASE_URL . '/modules/module8-admin/subjects/subject-list.php?department_id=' . $targetDepartmentId);
            exit;
        } catch (PDOException $e) {
            error_log('Department subject insert failed: ' . $e->getMessage());
            $_SESSION['flash_error'] = (string)$e->getCode() === '23000' ? 'That subject already exists in this department.' : 'The subject could not be saved.';
        }
    }
    header('Location: ' . BASE_URL . '/modules/module8-admin/subjects/subject-list.php' . ($targetDepartmentId > 0 ? '?department_id=' . $targetDepartmentId : ''));
    exit;
}

$where = [];
$params = [];
if ($role === 'program head' && !$assignedDepartmentIds) {
    $where[] = '1 = 0';
} elseif ($departmentId !== null) {
    $where[] = 'ds.department_id = :department_id';
    $params['department_id'] = (int)$departmentId;
}
if ($search !== '') {
    $where[] = '(ds.subject_name LIKE :search_name OR ds.description LIKE :search_description OR d.name LIKE :search_department)';
    $like = '%' . $search . '%';
    $params['search_name'] = $like;
    $params['search_description'] = $like;
    $params['search_department'] = $like;
}
if ($statusFilter === 'active') $where[] = 'ds.is_active = 1';
if ($statusFilter === 'inactive') $where[] = 'ds.is_active = 0';

$linkedPositionsExpression = $hasPositionSubjects
    ? "(SELECT GROUP_CONCAT(p.name ORDER BY p.name SEPARATOR ', ') FROM position_subjects ps JOIN positions p ON p.id = ps.position_id AND p.department_id = ds.department_id WHERE ps.subject_id = ds.id)"
    : 'NULL';
$sql = "SELECT ds.id, ds.subject_name, ds.description, ds.credit_units, ds.is_active, ds.created_at,
               d.id AS department_id, d.name AS department_name,
               (SELECT COUNT(DISTINCT fsa.faculty_id)
                  FROM faculty_subject_assignments fsa
                  JOIN faculty f ON f.id = fsa.faculty_id AND f.status = 'active'
                  JOIN positions fp ON fp.id = f.position_id AND fp.department_id = ds.department_id
                 WHERE fsa.subject_id = ds.id AND fsa.status = 'active') AS assigned_faculty_count,
               (SELECT COUNT(*) FROM teaching_demos td
                  JOIN hiring_processes thp ON thp.id = td.hiring_process_id
                  JOIN applications tapp ON tapp.id = thp.application_id
                  JOIN positions tp ON tp.id = tapp.position_id AND tp.department_id = ds.department_id
                 WHERE td.subject_id = ds.id) AS teaching_demo_count,
               $linkedPositionsExpression AS linked_positions
        FROM department_subjects ds
        JOIN departments d ON d.id = ds.department_id";
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY d.name ASC, ds.is_active DESC, ds.subject_name ASC';
$subjectStmt = $db->prepare($sql);
$subjectStmt->execute($params);
$subjects = $subjectStmt->fetchAll(PDO::FETCH_ASSOC);

$totalSubjects = count($subjects);
$activeCount = count(array_filter($subjects, static fn($s) => (int)$s['is_active'] === 1));
$inactiveCount = $totalSubjects - $activeCount;
$pageTitle = 'Department Teaching Subjects';
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/subject-catalog.css?v=20261110">
<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content m8-subjects-ui">
        <div class="m8-header m8-flex-between m8-subject-page-header">
            <div>
                <h1>Department Teaching Subjects</h1>
                <p class="m8-subtitle">Manage department subjects for teaching demos and faculty assignments. This catalog is separate from MAQ qualification matching.</p>
            </div>
            <a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-list.php" class="m8-btn m8-btn-secondary">Back to Departments</a>
        </div>

        <?php if (isset($_SESSION['flash_success'])): ?><div class="m8-alert m8-alert-success" role="status"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div><?php endif; ?>
        <?php if (isset($_SESSION['flash_error'])): ?><div class="m8-alert m8-alert-danger" role="alert"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div><?php endif; ?>
        <?php if (!$hasPositionSubjects): ?><div class="m8-alert m8-alert-danger"><strong>Position–subject setup is incomplete.</strong> Back up the database and apply <code>database/migrations/2026_10_17_position_subject_relationships.sql</code> before using linked-position features.</div><?php endif; ?>

        <section class="m8-card m8-s-catalog-toolbar" aria-label="Subject catalog overview">
            <div class="m8-s-summary" aria-label="Subject totals for current filters">
                <div class="m8-s-summary-item"><span class="m8-s-summary-number"><?= $totalSubjects ?></span><span class="m8-s-summary-label">Subjects shown</span></div>
                <div class="m8-s-summary-item"><span class="m8-s-summary-number"><?= $activeCount ?></span><span class="m8-s-summary-label">Active</span></div>
                <div class="m8-s-summary-item"><span class="m8-s-summary-number"><?= $inactiveCount ?></span><span class="m8-s-summary-label">Inactive</span></div>
            </div>
            <details class="m8-s-disclosure m8-s-add-subject">
                <summary><span class="m8-s-summary-title">+ Add Subject</span><span class="m8-s-chevron" aria-hidden="true"></span></summary>
                <div class="m8-s-disclosure-body">
                    <p class="m8-subtitle">A new subject belongs to one department only.</p>
                    <form method="post" class="m8-department-subject-form">
                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                        <input type="hidden" name="action" value="add_department_subject">
                        <?php if ($role === 'program head'): ?>
                            <div><label for="ph_subject_department">Department *</label><select class="form-control" id="ph_subject_department" name="department_id" required><?php foreach ($departments as $dept): ?><option value="<?= (int)$dept['id'] ?>" <?= (int)$departmentId === (int)$dept['id'] ? 'selected' : '' ?>><?= htmlspecialchars($dept['name']) ?></option><?php endforeach; ?></select></div>
                        <?php else: ?>
                            <div><label for="new_subject_department_id">Department *</label><select class="form-control" id="new_subject_department_id" name="department_id" required><option value="">Select department</option><?php foreach ($departments as $dept): ?><option value="<?= (int)$dept['id'] ?>" <?= $departmentId !== null && (int)$departmentId === (int)$dept['id'] ? 'selected' : '' ?>><?= htmlspecialchars($dept['name']) ?></option><?php endforeach; ?></select></div>
                        <?php endif; ?>
                        <div><label for="new_subject_name">Subject name *</label><input class="form-control" id="new_subject_name" name="subject_name" maxlength="255" required placeholder="e.g. Mobile Development"></div>
                        <div><label for="new_subject_units">Credit units *</label><input class="form-control" id="new_subject_units" name="credit_units" type="number" min="0" max="999.99" step="0.01" value="0" required></div>
                        <div><label for="new_subject_description">Description (optional)</label><input class="form-control" id="new_subject_description" name="description" placeholder="Optional notes"></div>
                        <div class="m8-s-form-action"><button type="submit" class="m8-btn m8-btn-primary" <?= $role === 'program head' && !$assignedDepartmentIds ? 'disabled' : '' ?>>Save Subject</button></div>
                    </form>
                </div>
            </details>
        </section>

        <section class="m8-card m8-s-filter-card" aria-label="Subject filters">
            <form method="get" class="m8-subject-filter-form">
                <?php if ($role !== 'program head'): ?>
                    <div>
                        <label for="department_id">Department</label>
                        <select class="form-control" id="department_id" name="department_id">
                            <option value="">All departments</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?= (int)$dept['id'] ?>" <?= (int)$departmentId === (int)$dept['id'] ? 'selected' : '' ?>><?= htmlspecialchars($dept['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php else: ?>
                    <input type="hidden" name="department_id" value="<?= (int)$departmentId ?>">
                <?php endif; ?>
                <div>
                    <label for="q">Search subjects</label>
                    <input class="form-control" id="q" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Subject, description, department">
                </div>
                <div>
                    <label for="status">Status</label>
                    <select class="form-control" id="status" name="status">
                        <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All statuses</option>
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
                <div class="m8-subject-filter-actions">
                    <button type="submit" class="m8-btn m8-btn-primary">Apply Filters</button>
                    <a href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-list.php<?= $departmentId !== null && $departmentId > 0 ? '?department_id=' . (int)$departmentId : '' ?>" class="m8-btn m8-btn-secondary">Clear</a>
                </div>
            </form>
        </section>

        <section class="m8-card m8-s-catalog-card">
            <div class="m8-s-section-heading">
                <div>
                    <h2>Subject Catalog</h2>
                    <p class="m8-subtitle">Faculty coverage is a subject association, not the number of current-term teaching sections.</p>
                </div>
                <span class="m8-badge m8-badge-info"><?= $totalSubjects ?> result<?= $totalSubjects === 1 ? '' : 's' ?></span>
            </div>
            <div class="m8-s-catalog-table-wrapper">
                <table class="m8-table m8-s-catalog-table">
                    <thead><tr><th>Subject</th><th>Department &amp; positions</th><th>Faculty coverage</th><th>Teaching demos</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (!$subjects): ?>
                        <tr><td colspan="5" class="m8-text-center m8-s-empty">No subjects match these filters. Try clearing the filters, or add a subject to this department.</td></tr>
                    <?php else: foreach ($subjects as $subject): ?>
                        <tr>
                            <td class="m8-s-subject-cell">
                                <a class="m8-s-subject-name" href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-edit.php?id=<?= (int)$subject['id'] ?>"><?= htmlspecialchars($subject['subject_name']) ?></a>
                                <p class="m8-s-subject-description"><?= nl2br(htmlspecialchars(trim((string)($subject['description'] ?? '')) ?: 'No description provided.')) ?></p>
                                <div class="m8-s-meta">
                                    <span class="m8-s-units"><?= number_format((float)$subject['credit_units'], 2) ?> units</span>
                                    <?php if ((int)$subject['is_active'] === 1): ?><span class="m8-badge m8-badge-success">Active</span><?php else: ?><span class="m8-badge m8-badge-danger">Inactive</span><?php endif; ?>
                                </div>
                            </td>
                            <td><span class="m8-s-secondary-strong"><?= htmlspecialchars($subject['department_name']) ?></span>
                                <span class="m8-s-position-line"><?= $hasPositionSubjects ? htmlspecialchars(trim((string)($subject['linked_positions'] ?? '')) ?: 'No positions linked') : 'Migration required' ?></span>
                            </td>
                            <td><span class="m8-s-count"><?= (int)$subject['assigned_faculty_count'] ?></span><span class="m8-s-mobile-label"> faculty</span></td>
                            <td><span class="m8-s-count"><?= (int)$subject['teaching_demo_count'] ?></span><span class="m8-s-mobile-label"> demos</span></td>
                            <td><div class="m8-s-row-actions">
                                <a class="m8-btn-sm m8-btn-primary" href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-edit.php?id=<?= (int)$subject['id'] ?>">View / Edit</a>
                                <a class="m8-s-subtle-link" href="<?= BASE_URL ?>/modules/module8-admin/departments/department-people.php?id=<?= (int)$subject['department_id'] ?>">View Department</a>
                            </div></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</div>
<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>
