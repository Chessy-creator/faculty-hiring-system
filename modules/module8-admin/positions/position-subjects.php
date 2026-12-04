<?php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/helpers/csrf.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';

RoleMiddleware::allow('Program Head', 'Academic Head');
$db = Database::getConnection();
$user = getCurrentUser() ?? [];
$role = strtolower(trim((string)($user['role_name'] ?? '')));
$userId = (int)($user['id'] ?? 0);
$positionId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;

$positionStmt = $db->prepare("SELECT p.id, p.name, p.department_id, p.is_active, d.name AS department_name, d.program_head_user_id
                              FROM positions p JOIN departments d ON d.id = p.department_id WHERE p.id = :id LIMIT 1");
$positionStmt->execute(['id' => $positionId]);
$position = $positionStmt->fetch(PDO::FETCH_ASSOC);
if (!$position) {
    $_SESSION['flash_error'] = 'Position not found.';
    header('Location: ' . BASE_URL . '/modules/module8-admin/positions/position-list.php');
    exit;
}
if ($role === 'program head' && (int)($position['program_head_user_id'] ?? 0) !== $userId) {
    http_response_code(403);
    exit('You can only manage subjects for positions in your assigned department.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken($_POST['_csrf_token'] ?? null);
    $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['subject_ids'] ?? [])), static fn($id) => $id > 0)));
    $validIds = [];
    if ($selectedIds) {
        $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
        $validStmt = $db->prepare("SELECT id FROM department_subjects WHERE department_id = ? AND is_active = 1 AND id IN ($placeholders)");
        $validStmt->execute(array_merge([(int)$position['department_id']], $selectedIds));
        $validIds = array_map('intval', $validStmt->fetchAll(PDO::FETCH_COLUMN));
    }
    if (count($validIds) !== count($selectedIds)) {
        $_SESSION['flash_error'] = 'One or more selected subjects are inactive or do not belong to this position’s department.';
    } else {
        try {
            $db->beginTransaction();
            $delete = $db->prepare('DELETE FROM position_subjects WHERE position_id = :position_id');
            $delete->execute(['position_id' => $positionId]);
            $insert = $db->prepare('INSERT INTO position_subjects (position_id, subject_id, created_by) VALUES (:position_id, :subject_id, :created_by)');
            foreach ($validIds as $subjectId) {
                $insert->execute(['position_id' => $positionId, 'subject_id' => $subjectId, 'created_by' => $userId]);
            }
            $subjectNames = [];
            if ($validIds) {
                $namePlaceholders = implode(',', array_fill(0, count($validIds), '?'));
                $nameStmt = $db->prepare("SELECT subject_name FROM department_subjects WHERE id IN ($namePlaceholders) ORDER BY subject_name");
                $nameStmt->execute($validIds);
                $subjectNames = $nameStmt->fetchAll(PDO::FETCH_COLUMN);
            }
            $audit = $db->prepare("INSERT INTO audit_logs (user_id, action, table_name, record_id, description) VALUES (:user_id, 'POSITION_SUBJECTS_UPDATED', 'positions', :record_id, :description)");
            $audit->execute(['user_id' => $userId, 'record_id' => $positionId, 'description' => 'Updated subjects for position ' . $position['name'] . ': ' . implode(', ', $subjectNames)]);
            $db->commit();
            $_SESSION['flash_success'] = 'Subjects linked to the position successfully.';
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Position subject relationship save failed: ' . $e->getMessage());
            $_SESSION['flash_error'] = 'Could not save the position subject links.';
        }
    }
    header('Location: ' . BASE_URL . '/modules/module8-admin/positions/position-subjects.php?id=' . $positionId);
    exit;
}

$subjectStmt = $db->prepare("SELECT ds.id, ds.subject_name, ds.description, ds.is_active,
                                    EXISTS(SELECT 1 FROM position_subjects ps WHERE ps.position_id = :position_id AND ps.subject_id = ds.id) AS is_linked
                             FROM department_subjects ds
                             WHERE ds.department_id = :department_id
                             ORDER BY ds.is_active DESC, ds.subject_name ASC");
$subjectStmt->execute(['position_id' => $positionId, 'department_id' => (int)$position['department_id']]);
$subjects = $subjectStmt->fetchAll(PDO::FETCH_ASSOC);
$linkedCount = count(array_filter($subjects, static fn($subject) => (int)$subject['is_linked'] === 1));
$pageTitle = 'Manage Position Subjects';
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="m8-header m8-flex-between">
            <div>
                <h1>Subjects for <?= htmlspecialchars($position['name']) ?></h1>
                <p class="m8-subtitle"><?= htmlspecialchars($position['department_name']) ?></p>
            </div>
            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-list.php" class="m8-btn m8-btn-secondary">Back to Positions</a>
        </div>
        <?php if (isset($_SESSION['flash_success'])): ?><div class="m8-alert m8-alert-success"><?= htmlspecialchars($_SESSION['flash_success']); unset($_SESSION['flash_success']); ?></div><?php endif; ?>
        <?php if (isset($_SESSION['flash_error'])): ?><div class="m8-alert m8-alert-danger"><?= htmlspecialchars($_SESSION['flash_error']); unset($_SESSION['flash_error']); ?></div><?php endif; ?>
        <section class="m8-card">
            <h2 class="m8-subject-catalog-title">Position-to-Subject Relationship</h2>
            <p class="m8-subtitle m8-position-subject-intro">Select every active subject that this position is expected to teach. These links determine the subjects available for this position’s teaching demos and faculty teaching assignments. This does not change MAQ qualification matching.</p>
            <p><span class="m8-badge m8-badge-info"><?= $linkedCount ?> linked subject<?= $linkedCount === 1 ? '' : 's' ?></span></p>
            <?php if (!$subjects): ?>
                <div class="m8-alert m8-alert-secondary">No subjects exist for this department yet. Add department subjects from Departments → View People first.</div>
            <?php else: ?>
                <form method="post">
                    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <div class="m8-position-subject-list">
                        <?php foreach ($subjects as $subject): ?>
                            <label class="m8-position-subject-option<?= (int)$subject['is_active'] !== 1 ? ' is-inactive' : '' ?>">
                                <input type="checkbox" name="subject_ids[]" value="<?= (int)$subject['id'] ?>" <?= (int)$subject['is_linked'] === 1 ? 'checked' : '' ?> <?= (int)$subject['is_active'] !== 1 ? 'disabled' : '' ?>>
                                <span class="m8-position-subject-copy"><strong><?= htmlspecialchars($subject['subject_name']) ?></strong><?php if (trim((string)($subject['description'] ?? '')) !== ''): ?><small><?= htmlspecialchars($subject['description']) ?></small><?php endif; ?></span>
                                <?php if ((int)$subject['is_active'] !== 1): ?><span class="m8-badge m8-badge-danger">Inactive</span><?php elseif ((int)$subject['is_linked'] === 1): ?><span class="m8-badge m8-badge-success">Linked</span><?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="m8-form-actions">
                        <button type="submit" class="m8-btn m8-btn-primary">Save Subject Links</button>
                        <a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-list.php" class="m8-btn m8-btn-secondary">Cancel</a>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    </main>
</div>
<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>
