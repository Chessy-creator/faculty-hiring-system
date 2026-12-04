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
$userId = (int)($user['id'] ?? 0);
$subjectId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: (int)($_POST['subject_id'] ?? 0);

function loadManagedSubject(PDO $db, int $subjectId, string $role, int $userId): ?array
{
    $stmt = $db->prepare("SELECT ds.*, d.name AS department_name, d.program_head_user_id
                          FROM department_subjects ds JOIN departments d ON d.id = ds.department_id
                          WHERE ds.id = :id LIMIT 1");
    $stmt->execute(['id' => $subjectId]);
    $subject = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$subject) return null;
    if ($role === 'program head' && (int)($subject['program_head_user_id'] ?? 0) !== $userId) {
        http_response_code(403);
        exit('You can only manage subjects in your assigned department.');
    }
    return $subject;
}

$subject = loadManagedSubject($db, $subjectId, $role, $userId);
if (!$subject) {
    $_SESSION['flash_error'] = 'Subject not found.';
    header('Location: ' . BASE_URL . '/modules/module8-admin/subjects/subject-list.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    $action = (string)($_POST['action'] ?? 'save');
    try {
        if ($action === 'save') {
            $name = trim((string)($_POST['subject_name'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $creditUnits=FacultyWorkloadService::units($_POST['credit_units']??'');
            if ($name === '' || mb_strlen($name) > 255 || $creditUnits===null) {
                $_SESSION['flash_error'] = 'Subject name is required and must not exceed 255 characters.';
            } else {
                $update = $db->prepare('UPDATE department_subjects SET subject_name = :subject_name, description = :description, credit_units = :credit_units WHERE id = :id');
                $update->execute(['subject_name' => $name, 'description' => $description !== '' ? $description : null, 'credit_units' => $creditUnits, 'id' => $subjectId]);
                $audit = $db->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id, description) VALUES (:user_id, 'DEPARTMENT_SUBJECT_UPDATED', 'department_subjects', :record_id, :description)");
                $audit->execute(['user_id' => $userId, 'record_id' => $subjectId, 'description' => 'Updated subject details: ' . $subject['subject_name'] . ' → ' . $name]);
                $_SESSION['flash_success'] = 'Subject details updated successfully.';
            }
        } elseif ($action === 'toggle_status') {
            $newStatus = (int)$subject['is_active'] === 1 ? 0 : 1;
            $update = $db->prepare('UPDATE department_subjects SET is_active = :is_active WHERE id = :id');
            $update->execute(['is_active' => $newStatus, 'id' => $subjectId]);
            $audit = $db->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id, description) VALUES (:user_id, 'DEPARTMENT_SUBJECT_STATUS_CHANGED', 'department_subjects', :record_id, :description)");
            $audit->execute(['user_id' => $userId, 'record_id' => $subjectId, 'description' => 'Changed subject ' . $subject['subject_name'] . ' status to ' . ($newStatus ? 'active' : 'inactive')]);
            $_SESSION['flash_success'] = 'Subject status changed to ' . ($newStatus ? 'Active' : 'Inactive') . '.';
        }
    } catch (PDOException $e) {
        error_log('Subject update failed: ' . $e->getMessage());
        $_SESSION['flash_error'] = (string)$e->getCode() === '23000'
            ? 'A subject with that name already exists in this department.'
            : 'Could not save the subject. Please try again.';
    }
    header('Location: ' . BASE_URL . '/modules/module8-admin/subjects/subject-edit.php?id=' . $subjectId);
    exit;
}

$subject = loadManagedSubject($db, $subjectId, $role, $userId);
$positionsStmt = $db->prepare('SELECT p.id, p.name FROM position_subjects ps JOIN positions p ON p.id = ps.position_id JOIN department_subjects ds ON ds.id = ps.subject_id AND ds.department_id = p.department_id WHERE ps.subject_id = :subject_id ORDER BY p.name');
$positionsStmt->execute(['subject_id' => $subjectId]);
$positions = $positionsStmt->fetchAll(PDO::FETCH_ASSOC);
$facultyStmt = $db->prepare("SELECT f.id, CONCAT_WS(' ', a.first_name, a.middle_name, a.last_name) AS faculty_name, f.status AS faculty_status, fsa.status AS assignment_status
                             FROM faculty_subject_assignments fsa JOIN faculty f ON f.id = fsa.faculty_id
                             JOIN positions p ON p.id = f.position_id
                             JOIN department_subjects ds ON ds.id = fsa.subject_id AND ds.department_id = p.department_id
                             JOIN applicants a ON a.id = f.applicant_id
                             WHERE fsa.subject_id = :subject_id ORDER BY a.last_name, a.first_name");
$facultyStmt->execute(['subject_id' => $subjectId]);
$facultyAssignments = $facultyStmt->fetchAll(PDO::FETCH_ASSOC);
$demoStmt = $db->prepare('SELECT COUNT(*) FROM teaching_demos WHERE subject_id = :subject_id');
$demoStmt->execute(['subject_id' => $subjectId]);
$demoCount = (int)$demoStmt->fetchColumn();
$pageTitle = 'View / Edit Teaching Subject';
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/subject-catalog.css?v=20261110">
<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content m8-subjects-ui m8-subject-edit-ui">
        <div class="m8-header m8-flex-between m8-subject-page-header">
            <div>
                <h1><?= htmlspecialchars($subject['subject_name']) ?></h1>
                <p class="m8-subtitle"><?= htmlspecialchars($subject['department_name']) ?> · <?= number_format((float)$subject['credit_units'], 2) ?> units</p>
            </div>
            <a class="m8-btn m8-btn-secondary" href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-list.php?department_id=<?= (int)$subject['department_id'] ?>">Back to Subject Catalog</a>
        </div>
        <?php if (isset($_SESSION['flash_success'])): ?><div class="m8-alert m8-alert-success" role="status"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div><?php endif; ?>
        <?php if (isset($_SESSION['flash_error'])): ?><div class="m8-alert m8-alert-danger" role="alert"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div><?php endif; ?>

        <section class="m8-card m8-s-overview-card" aria-label="Subject overview">
            <div class="m8-s-overview-main">
                <div><span class="m8-s-eyebrow">Subject status</span>
                    <?php if ((int)$subject['is_active'] === 1): ?><span class="m8-badge m8-badge-success">Active</span><?php else: ?><span class="m8-badge m8-badge-danger">Inactive</span><?php endif; ?>
                </div>
                <div class="m8-s-overview-totals">
                    <div><strong><?= count($positions) ?></strong><span>Linked positions</span></div>
                    <div><strong><?= count($facultyAssignments) ?></strong><span>Faculty association records</span></div>
                    <div><strong><?= $demoCount ?></strong><span>Teaching demos</span></div>
                </div>
            </div>
            <p class="m8-subtitle m8-s-overview-note">Faculty associations indicate subject coverage; actual teaching loads are managed by section within the active academic term.</p>
        </section>

        <section class="m8-card m8-s-details-card">
            <div class="m8-s-section-heading"><div><h2>Subject Information</h2><p class="m8-subtitle">View the current details or open the controls when a change is needed.</p></div></div>
            <dl class="m8-s-info-list">
                <div><dt>Subject name</dt><dd><?= htmlspecialchars($subject['subject_name']) ?></dd></div>
                <div><dt>Credit units</dt><dd><?= number_format((float)$subject['credit_units'], 2) ?></dd></div>
                <div class="m8-s-info-description"><dt>Description</dt><dd><?= nl2br(htmlspecialchars(trim((string)($subject['description'] ?? '')) ?: 'No description provided.')) ?></dd></div>
            </dl>

            <details class="m8-s-disclosure m8-s-inset-disclosure">
                <summary><span class="m8-s-summary-title">Edit Subject Details</span><span class="m8-s-chevron" aria-hidden="true"></span></summary>
                <div class="m8-s-disclosure-body">
                    <form method="post" class="m8-subject-edit-form">
                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                        <input type="hidden" name="subject_id" value="<?= (int)$subjectId ?>">
                        <input type="hidden" name="action" value="save">
                        <div><label for="subject_name">Subject name *</label><input class="form-control" id="subject_name" name="subject_name" maxlength="255" required value="<?= htmlspecialchars($subject['subject_name']) ?>"></div>
                        <div><label for="credit_units">Credit units *</label><input class="form-control" id="credit_units" type="number" min="0" max="999.99" step="0.01" name="credit_units" value="<?= htmlspecialchars((string)$subject['credit_units']) ?>" required></div>
                        <div><label for="description">Description</label><textarea class="form-control" id="description" name="description" rows="4"><?= htmlspecialchars((string)($subject['description'] ?? '')) ?></textarea></div>
                        <div class="m8-subject-detail-actions"><button type="submit" class="m8-btn m8-btn-primary">Save Changes</button></div>
                    </form>
                </div>
            </details>
            <details class="m8-s-disclosure m8-s-inset-disclosure m8-s-status-disclosure">
                <summary><span class="m8-s-summary-title">Change Subject Status</span><span class="m8-s-chevron" aria-hidden="true"></span></summary>
                <div class="m8-s-disclosure-body m8-s-status-body">
                    <p class="m8-subtitle"><?= (int)$subject['is_active'] === 1 ? 'Inactive subjects remain in historical records but cannot be selected for new demos or assignments.' : 'Activating this subject makes it available for eligible new demos and assignments.' ?></p>
                    <form method="post" class="m8-subject-status-form" data-subject-status-confirm>
                        <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                        <input type="hidden" name="subject_id" value="<?= (int)$subjectId ?>">
                        <input type="hidden" name="action" value="toggle_status">
                        <button type="submit" class="m8-btn <?= (int)$subject['is_active'] === 1 ? 'm8-btn-danger' : 'm8-btn-primary' ?>"><?= (int)$subject['is_active'] === 1 ? 'Set Inactive' : 'Set Active' ?></button>
                    </form>
                </div>
            </details>
        </section>

        <details class="m8-card m8-s-disclosure m8-s-section-disclosure">
            <summary>
                <span class="m8-s-heading-stack"><strong>Linked Positions</strong><small><?= count($positions) ?> position<?= count($positions) === 1 ? '' : 's' ?> linked to this subject</small></span>
                <span class="m8-s-chevron" aria-hidden="true"></span>
            </summary>
            <div class="m8-s-disclosure-body">
                <?php if (!$positions): ?><p class="m8-subtitle">This subject is not linked to any positions yet. Use Positions → Manage Subjects to link it.</p>
                <?php else: ?><div class="m8-department-subject-badges"><?php foreach ($positions as $position): ?><span class="m8-badge m8-badge-info"><?= htmlspecialchars($position['name']) ?></span><?php endforeach; ?></div><?php endif; ?>
            </div>
        </details>

        <details class="m8-card m8-s-disclosure m8-s-section-disclosure" id="subject-faculty-coverage">
            <summary>
                <span class="m8-s-heading-stack"><strong>Faculty Coverage</strong><small><?= count($facultyAssignments) ?> association record<?= count($facultyAssignments) === 1 ? '' : 's' ?> · not current-term load assignments</small></span>
                <span class="m8-s-chevron" aria-hidden="true"></span>
            </summary>
            <div class="m8-s-disclosure-body">
                <p class="m8-subtitle m8-s-faculty-helper">Faculty associated with this subject, including inactive historical associations. Manage their actual teaching sections from the department's Teaching Loads area.</p>
                <?php if (!$facultyAssignments): ?>
                    <p class="m8-s-empty">No faculty associations recorded for this subject.</p>
                <?php else: ?>
                    <div class="m8-s-faculty-tools" data-faculty-tools>
                        <div><label for="faculty_coverage_q">Search faculty</label><input class="form-control" id="faculty_coverage_q" type="search" placeholder="Search by name" autocomplete="off" data-faculty-search></div>
                        <div><label for="faculty_coverage_status">Association status</label>
                            <select class="form-control" id="faculty_coverage_status" data-faculty-status>
                                <option value="all">All associations</option>
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                    <div class="m8-s-faculty-count" data-faculty-count role="status" aria-live="polite"><?= count($facultyAssignments) ?> association records</div>
                    <div class="m8-table-wrapper"><table class="m8-table m8-s-faculty-table">
                        <thead><tr><th>Faculty member</th><th>Faculty status</th><th>Association status</th></tr></thead><tbody>
                        <?php foreach ($facultyAssignments as $assignment): ?>
                            <?php $facultyName = trim((string)$assignment['faculty_name']) ?: 'Faculty #' . $assignment['id']; ?>
                            <tr data-faculty-row data-faculty-name="<?= htmlspecialchars($facultyName, ENT_QUOTES, 'UTF-8') ?>" data-faculty-association="<?= htmlspecialchars(strtolower((string)$assignment['assignment_status']), ENT_QUOTES, 'UTF-8') ?>">
                                <td><strong><?= htmlspecialchars($facultyName) ?></strong></td>
                                <td><?php if (strtolower((string)$assignment['faculty_status']) === 'active'): ?><span class="m8-badge m8-badge-success">Active</span><?php else: ?><span class="m8-badge m8-badge-neutral"><?= htmlspecialchars(ucfirst((string)$assignment['faculty_status'])) ?></span><?php endif; ?></td>
                                <td><?php if (strtolower((string)$assignment['assignment_status']) === 'active'): ?><span class="m8-badge m8-badge-success">Active</span><?php else: ?><span class="m8-badge m8-badge-neutral"><?= htmlspecialchars(ucfirst((string)$assignment['assignment_status'])) ?></span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody></table></div>
                    <p class="m8-s-empty" data-faculty-empty hidden>No faculty match your search or status filter.</p>
                <?php endif; ?>
            </div>
        </details>
    </main>
</div>
<script src="<?= BASE_URL ?>/public/assets/js/subject-catalog.js?v=20261110" defer></script>
<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>
