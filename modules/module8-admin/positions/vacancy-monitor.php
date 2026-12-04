<?php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/helpers/access.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/services/VacancyStaffingRequestService.php';
require_once __DIR__ . '/../../../app/models/InternalNotification.php';
RoleMiddleware::allow('HR', 'Program Head', 'Academic Head', 'School Administrator');
$db = Database::getConnection();
$role = accessRole();
$canEdit = ($role === 'hr');
$isProgramHead = ($role === 'program head');
$canUseStaffingRequests = $canEdit || $isProgramHead;
$userId = getCurrentUserId() ?? 0;
if (empty($_SESSION['vacancy_csrf'])) $_SESSION['vacancy_csrf'] = bin2hex(random_bytes(24));
$error = ''; $success = '';
// Keep existing HR vacancy management functional even until this migration is imported.
$requestTableExists = (bool)$db->query("SHOW TABLES LIKE 'vacancy_staffing_requests'")->fetchColumn();
if (!$requestTableExists && $canUseStaffingRequests) {
    $error = 'Program Head staffing requests require the 20261110_vacancy_staffing_requests.sql migration. Existing HR vacancy management remains available.';
}

/** Notifications reuse the existing internal bell; never block a completed DB action. */
function vacancyNotify(PDO $db, array $recipients, string $type, int $requestId, string $title, string $message): void {
    try {
        $model = new InternalNotification($db);
        foreach (array_unique(array_map('intval', $recipients)) as $recipientId) {
            if ($recipientId <= 0) continue;
            $model->create([
                'recipient_user_id' => $recipientId,
                'application_id' => null,
                'hiring_process_id' => null,
                'source_workflow_action_id' => null,
                'notification_type' => $type,
                'title' => $title,
                'message' => $message,
                'target_url' => BASE_URL . '/modules/module8-admin/positions/vacancy-monitor.php',
                'notification_key' => $type . ':' . $requestId . ':' . $recipientId,
            ]);
        }
    } catch (Throwable $e) {
        error_log('Vacancy staffing notification: ' . $e->getMessage());
    }
}

$action = (string)($_POST['action'] ?? 'save_vacancy');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['submit_staffing_request','review_staffing_request'], true)) {
    if (!$canUseStaffingRequests || !$requestTableExists
        || !hash_equals((string)$_SESSION['vacancy_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Action not permitted, migration missing, or session expired.';
    } else {
        try {
            $service = new VacancyStaffingRequestService($db);
            if ($action === 'submit_staffing_request') {
                if (!$isProgramHead) throw new DomainException('Only assigned Program Heads can submit staffing requests.');
                // Read the selected position/subject pair from the submitted select itself.
                // Hidden IDs are populated by optional JS and may be empty when an old
                // cached script is loaded; the service still validates department access.
                $selectedPair = (string)($_POST['subject_pair'] ?? '');
                $pairParts = explode(':', $selectedPair);
                $positionId = count($pairParts) === 2 ? filter_var($pairParts[0], FILTER_VALIDATE_INT) : false;
                $subjectId = count($pairParts) === 2 ? filter_var($pairParts[1], FILTER_VALIDATE_INT) : false;
                if (!$positionId || !$subjectId) {
                    throw new DomainException('Select a valid position and subject from your department.');
                }
                $requestId = $service->submit(
                    (int)$positionId, (int)$subjectId,
                    (int)(filter_var($_POST['requested_slots'] ?? null, FILTER_VALIDATE_INT) ?: 0),
                    (string)($_POST['priority'] ?? ''),
                    trim((string)($_POST['reason'] ?? '')), $userId
                );
                $hrUsers = $db->query("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.name='HR'")->fetchAll(PDO::FETCH_COLUMN);
                vacancyNotify($db, $hrUsers, 'STAFFING_REQUEST_SUBMITTED', $requestId,
                    'Staffing request awaiting HR review', 'A Program Head submitted staffing request #' . $requestId . '. Open Vacancies to review.');
                header('Location: ' . BASE_URL . '/modules/module8-admin/positions/vacancy-monitor.php?submitted=1'); exit;
            }
            if (!$canEdit) throw new DomainException('Only HR can review staffing requests.');
            $result = $service->review((int)(filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT) ?: 0),
                (string)($_POST['decision'] ?? ''), trim((string)($_POST['review_note'] ?? '')), $userId);
            vacancyNotify($db, [(int)$result['requested_by']], 'STAFFING_REQUEST_REVIEWED', $result['request_id'],
                'Your staffing request was ' . ($result['decision'] === 'approve' ? 'approved' : 'rejected'),
                'HR has ' . ($result['decision'] === 'approve' ? 'approved' : 'rejected') . ' staffing request #' . $result['request_id'] . '. View Vacancies for the review details.');
            header('Location: ' . BASE_URL . '/modules/module8-admin/positions/vacancy-monitor.php?reviewed=1'); exit;
        } catch (DomainException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Vacancy staffing request action: ' . $e->getMessage());
            $error = 'Could not process the staffing request. Please try again or contact the system administrator.';
        }
    }
}

// Existing official-vacancy form: HR only, unchanged semantics.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_vacancy') {
    if (!$canEdit || !hash_equals($_SESSION['vacancy_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Action not permitted or session expired.';
    } else {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $position = filter_var($_POST['position_id'] ?? null, FILTER_VALIDATE_INT);
        $subject = filter_var($_POST['subject_id'] ?? null, FILTER_VALIDATE_INT);
        $slots = filter_var($_POST['required_slots'] ?? null, FILTER_VALIDATE_INT);
        $priority = (string)($_POST['priority'] ?? 'medium');
        $status = (string)($_POST['status'] ?? 'open');
        $notes = trim((string)($_POST['notes'] ?? ''));
        if (!$position || !$subject || !$slots || $slots > 999 || !in_array($priority, ['high','medium','low'],true) || !in_array($status,['open','in_progress','filled','on_hold'],true) || strlen($notes) > 3000) {
            $error = 'Please provide a valid position, subject, number of slots, priority and status.';
        } else {
            $valid = $db->prepare('SELECT 1 FROM position_subjects ps JOIN positions p ON p.id=ps.position_id AND p.is_active=1 JOIN department_subjects ds ON ds.id=ps.subject_id AND ds.department_id=p.department_id AND ds.is_active=1 WHERE ps.position_id=? AND ps.subject_id=? LIMIT 1');
            $valid->execute([$position,$subject]);
            if (!$valid->fetchColumn()) $error = 'Subject is not linked to the selected active position.';
            else {
                if ($id) {
                    $stmt=$db->prepare('UPDATE recruitment_vacancies SET position_id=?,subject_id=?,required_slots=?,priority=?,status=?,notes=? WHERE id=?');
                    $stmt->execute([$position,$subject,$slots,$priority,$status,$notes ?: null,$id]);
                } else {
                    $stmt=$db->prepare('INSERT INTO recruitment_vacancies (position_id,subject_id,required_slots,priority,status,notes,created_by) VALUES (?,?,?,?,?,?,?)');
                    $stmt->execute([$position,$subject,$slots,$priority,$status,$notes ?: null,$userId]);
                }
                header('Location: '.BASE_URL.'/modules/module8-admin/positions/vacancy-monitor.php?saved=1'); exit;
            }
        }
    }
}
if (isset($_GET['saved'])) $success='Vacancy saved.';
if (isset($_GET['submitted'])) $success='Staffing request sent to HR for review.';
if (isset($_GET['reviewed'])) $success='Staffing request reviewed. The Program Head has been notified.';
$choices=$db->query('SELECT p.department_id, p.id AS position_id, p.name AS position_name, ds.id AS subject_id, ds.subject_name, d.name AS department_name FROM position_subjects ps JOIN positions p ON p.id=ps.position_id AND p.is_active=1 JOIN departments d ON d.id=p.department_id JOIN department_subjects ds ON ds.id=ps.subject_id AND ds.department_id=p.department_id AND ds.is_active=1 ORDER BY d.name,p.name,ds.subject_name')->fetchAll();
$vacancies=$db->query("SELECT v.*,p.department_id,p.name AS position_name,d.name AS department_name,ds.subject_name,
 (SELECT COUNT(DISTINCT fsa.faculty_id) FROM faculty_subject_assignments fsa JOIN faculty f ON f.id=fsa.faculty_id AND f.status='active' AND f.position_id=v.position_id WHERE fsa.subject_id=v.subject_id AND fsa.status='active') AS assigned_faculty,
 (SELECT COUNT(*) FROM applications a WHERE a.vacancy_id=v.id AND a.status='active') AS vacancy_applicants
 FROM recruitment_vacancies v JOIN positions p ON p.id=v.position_id JOIN departments d ON d.id=p.department_id JOIN department_subjects ds ON ds.id=v.subject_id ORDER BY FIELD(v.status,'open','in_progress','on_hold','filled'),FIELD(v.priority,'high','medium','low'),v.created_at DESC")->fetchAll();
// Detect staffing gaps across every active position/subject pair, including pairs
// that have not yet been entered as formal staffing requests.
$coverage=$db->query("SELECT p.department_id,p.id AS position_id, p.name AS position_name, d.name AS department_name,
 ds.id AS subject_id, ds.subject_name,
 (SELECT COUNT(DISTINCT fsa.faculty_id) FROM faculty_subject_assignments fsa
  JOIN faculty f ON f.id=fsa.faculty_id AND f.status='active' AND f.position_id=p.id
  WHERE fsa.subject_id=ds.id AND fsa.status='active') AS assigned_faculty
 FROM position_subjects ps
 JOIN positions p ON p.id=ps.position_id AND p.is_active=1
 JOIN departments d ON d.id=p.department_id
 JOIN department_subjects ds ON ds.id=ps.subject_id AND ds.department_id=p.department_id AND ds.is_active=1
 GROUP BY p.id,ds.id,p.name,d.name,ds.subject_name
 ORDER BY d.name,p.name,ds.subject_name")->fetchAll(PDO::FETCH_ASSOC);
if (accessRole() === 'program head') {
    $allowed = assignedDepartmentIds($db);
    $scoped = static fn($row) => in_array((int)$row['department_id'], $allowed, true);
    $choices = array_values(array_filter($choices, $scoped));
    $vacancies = array_values(array_filter($vacancies, $scoped));
    $coverage = array_values(array_filter($coverage, $scoped));
}
$staffingRequests = [];
$pendingPairs = [];
$officialVacanciesByPair = [];
foreach ($vacancies as $vacancy) {
    $pairKey = (int)$vacancy['position_id'] . ':' . (int)$vacancy['subject_id'];
    $officialVacanciesByPair[$pairKey][] = $vacancy;
}
if ($requestTableExists && $canUseStaffingRequests) {
    $requestSql = "SELECT r.*, d.name AS department_name,
        p.name AS position_name, ds.subject_name,
        u.first_name AS requester_first, u.last_name AS requester_last,
        hr.first_name AS reviewer_first, hr.last_name AS reviewer_last,
        v.status AS official_vacancy_status, v.required_slots AS official_required_slots
        FROM vacancy_staffing_requests r
        JOIN departments d ON d.id=r.department_id
        JOIN positions p ON p.id=r.position_id
        JOIN department_subjects ds ON ds.id=r.subject_id
        JOIN users u ON u.id=r.requested_by
        LEFT JOIN users hr ON hr.id=r.reviewed_by
        LEFT JOIN recruitment_vacancies v ON v.id=r.vacancy_id";
    if ($isProgramHead) {
        $query = $db->prepare($requestSql . " WHERE d.program_head_user_id=?
            ORDER BY FIELD(r.status,'pending','approved','rejected'),r.created_at DESC,r.id DESC");
        $query->execute([$userId]);
    } else {
        $query = $db->query($requestSql . " ORDER BY FIELD(r.status,'pending','approved','rejected'),r.created_at DESC,r.id DESC");
    }
    $staffingRequests = $query->fetchAll(PDO::FETCH_ASSOC);
    foreach ($staffingRequests as $request) {
        if ($request['status'] === 'pending') {
            $pendingPairs[(int)$request['position_id'] . ':' . (int)$request['subject_id']] = true;
        }
    }
}
$requestsByPair=[];
foreach ($vacancies as $v) {
    $key=(int)$v['position_id'].':'.(int)$v['subject_id'];
    if (!isset($requestsByPair[$key])) $requestsByPair[$key]=[];
    $requestsByPair[$key][]=$v;
}
$potentialGaps=[];
$confirmedGaps=[];
$coveredPairs=0;
foreach ($coverage as $c) {
    $key=(int)$c['position_id'].':'.(int)$c['subject_id'];
    $assigned=(int)$c['assigned_faculty'];
    $requests=$requestsByPair[$key] ?? [];
    if ($requests) {
        $coveredPairs++;
        // One active request is enough to avoid mislabelling a confirmed staffing
        // requirement as an unreviewed potential vacancy.
        foreach ($requests as $v) {
            $shortfall=max(0,(int)$v['required_slots']-$assigned);
            if ($shortfall>0 && in_array($v['status'],['open','in_progress'],true)) {
                $confirmedGaps[]=['request'=>$v,'shortfall'=>$shortfall];
            }
        }
    } elseif ($assigned===0) {
        $potentialGaps[]=$c;
    }
}
$pendingStaffingRequests = array_values(array_filter($staffingRequests, static fn(array $request): bool => $request['status'] === 'pending'));
$reviewedStaffingRequests = array_values(array_filter($staffingRequests, static fn(array $request): bool => $request['status'] !== 'pending'));
$vacancyDepartments = [];
foreach ($vacancies as $vacancy) {
    $vacancyDepartments[(int)$vacancy['department_id']] = $vacancy['department_name'];
}
asort($vacancyDepartments, SORT_NATURAL | SORT_FLAG_CASE);
$pageTitle='Vacancy and Priority Monitoring';
require_once __DIR__.'/../../../app/views/layouts/header.php';
require_once __DIR__.'/../../../app/views/layouts/navbar.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module8.css">
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/vacancy-monitor.css">
<div class="m8-layout">
<?php require_once __DIR__.'/../../../app/views/layouts/sidebar.php'; ?>
<main class="m8-main-content vacancy-page">
    <div class="m8-header">
        <h1>Vacancy &amp; Priority Monitoring</h1>
        <p class="m8-subtitle">Staffing coverage, department requests, and HR-confirmed recruitment needs.</p>
    </div>
    <?php if ($error): ?><div class="m8-alert m8-alert-danger" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="m8-alert m8-alert-success" role="status"><?= htmlspecialchars($success) ?></div><?php endif; ?>

    <section class="vacancy-overview" aria-label="Staffing overview">
        <div class="vacancy-metric"><strong><?= count($potentialGaps) ?></strong><span>Potential gaps</span></div>
        <div class="vacancy-metric"><strong><?= count($confirmedGaps) ?></strong><span>Active vacancies with unfilled slots</span></div>
        <div class="vacancy-metric"><strong><?= count($coverage) ?></strong><span>Position / subject links checked</span></div>
        <?php if ($canUseStaffingRequests && $requestTableExists): ?>
        <div class="vacancy-metric"><strong><?= count($pendingStaffingRequests) ?></strong><span><?= $canEdit ? 'Requests awaiting HR review' : 'Department requests pending' ?></span></div>
        <?php endif; ?>
    </section>

    <?php if ($canUseStaffingRequests && $requestTableExists): ?>
    <section class="m8-card vacancy-section vacancy-request-section" id="staffing-review-section">
        <div class="vacancy-section-heading">
            <div>
                <h2><?= $canEdit ? 'Program Head staffing requests' : 'Department staffing requests' ?></h2>
                <p class="vacancy-help"><?= $canEdit ? 'Review department requests before opening or linking an official vacancy.' : 'Track the requests submitted for your department and their HR decisions.' ?></p>
            </div>
            <span class="vacancy-count-chip"><?= count($pendingStaffingRequests) ?> pending</span>
        </div>
        <?php if (!$pendingStaffingRequests): ?>
            <p class="vacancy-empty-state">No staffing requests are awaiting HR review.</p>
        <?php else: ?>
        <div class="vacancy-request-list">
            <?php foreach ($pendingStaffingRequests as $request): ?>
            <?php $key=(int)$request['position_id'].':'.(int)$request['subject_id']; ?>
            <article class="vacancy-request-item">
                <div class="vacancy-request-top">
                    <div class="vacancy-request-title">
                        <h3><?= htmlspecialchars($request['position_name'].' — '.$request['subject_name']) ?></h3>
                        <p><?= htmlspecialchars($request['department_name']) ?></p>
                    </div>
                    <div class="vacancy-request-badges">
                        <span class="vacancy-status vacancy-status-pending">Pending</span>
                        <span class="vacancy-tag vacancy-<?= htmlspecialchars($request['priority']) ?>"><?= htmlspecialchars(ucfirst($request['priority'])) ?> priority</span>
                    </div>
                </div>
                <div class="vacancy-request-details">
                    <div><span class="vacancy-data-label">Required slots</span><strong><?= (int)$request['requested_slots'] ?> total</strong></div>
                    <div><span class="vacancy-data-label">Requested by</span><strong><?= htmlspecialchars(trim($request['requester_first'].' '.$request['requester_last'])) ?></strong>
                        <small><?= htmlspecialchars(date('M d, Y · h:i A', strtotime($request['created_at']))) ?></small></div>
                    <div class="vacancy-reason"><span class="vacancy-data-label">Reason</span><p><?= nl2br(htmlspecialchars($request['reason'])) ?></p></div>
                </div>
                <?php if ($canEdit): ?>
                    <?php $existing = $officialVacanciesByPair[$key] ?? []; ?>
                    <?php if ($existing): ?>
                    <div class="vacancy-existing-info">
                        <strong>Existing official vacancy:</strong>
                        <?php foreach ($existing as $official): ?>
                            <span>#<?= (int)$official['id'] ?> · <?= (int)$official['required_slots'] ?> slots · <?= htmlspecialchars(str_replace('_', ' ', $official['status'])) ?></span>
                        <?php endforeach; ?>
                        <small>Approval requires an Open or In Progress vacancy with at least the requested total slots.</small>
                    </div>
                    <?php endif; ?>
                    <details class="vacancy-review-details" <?= ($_SERVER['REQUEST_METHOD']==='POST' && $action==='review_staffing_request' && $error && (int)($_POST['request_id'] ?? 0)===(int)$request['id']) ? 'open' : '' ?>>
                        <summary>Review request</summary>
                        <form method="post" class="vacancy-review-form">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['vacancy_csrf']) ?>">
                            <input type="hidden" name="action" value="review_staffing_request">
                            <input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">
                            <label for="vacancy-review-note-<?= (int)$request['id'] ?>">HR review note <span class="vacancy-optional">(optional for approval, required for rejection)</span></label>
                            <textarea id="vacancy-review-note-<?= (int)$request['id'] ?>" name="review_note" maxlength="3000" rows="2" placeholder="Explain the HR decision"><?= ($_SERVER['REQUEST_METHOD']==='POST' && $action==='review_staffing_request' && (int)($_POST['request_id'] ?? 0)===(int)$request['id']) ? htmlspecialchars((string)($_POST['review_note'] ?? '')) : '' ?></textarea>
                            <div class="vacancy-review-actions">
                                <button type="submit" name="decision" value="approve" class="m8-btn m8-btn-primary">Approve request</button>
                                <button type="submit" name="decision" value="reject" class="m8-btn m8-btn-secondary">Reject request</button>
                            </div>
                        </form>
                    </details>
                <?php endif; ?>
            </article>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($reviewedStaffingRequests): ?>
        <details class="vacancy-history">
            <summary>Reviewed requests <span class="vacancy-history-count"><?= count($reviewedStaffingRequests) ?></span></summary>
            <div class="vacancy-history-list">
                <?php foreach ($reviewedStaffingRequests as $request): ?>
                <article class="vacancy-history-item">
                    <div>
                        <h3><?= htmlspecialchars($request['position_name'].' — '.$request['subject_name']) ?></h3>
                        <small><?= htmlspecialchars($request['department_name']) ?> · <?= (int)$request['requested_slots'] ?> total slots · <?= htmlspecialchars(ucfirst($request['priority'])) ?> priority</small>
                        <small>Requested by <?= htmlspecialchars(trim($request['requester_first'].' '.$request['requester_last'])) ?> on <?= htmlspecialchars(date('M d, Y', strtotime($request['created_at']))) ?></small>
                        <small>Reason: <?= htmlspecialchars($request['reason']) ?></small>
                    </div>
                    <div class="vacancy-history-result">
                        <span class="vacancy-status vacancy-status-<?= htmlspecialchars($request['status']) ?>"><?= htmlspecialchars(ucfirst($request['status'])) ?></span>
                        <?php if ($request['vacancy_id']): ?><small>Official vacancy #<?= (int)$request['vacancy_id'] ?> · <?= htmlspecialchars(str_replace('_', ' ', $request['official_vacancy_status'] ?? '')) ?></small><?php endif; ?>
                        <?php if ($request['review_note']): ?><p><?= nl2br(htmlspecialchars($request['review_note'])) ?></p><?php endif; ?>
                        <?php if ($request['reviewed_at']): ?><small>Reviewed by <?= htmlspecialchars(trim(($request['reviewer_first'] ?? '').' '.($request['reviewer_last'] ?? ''))) ?> · <?= htmlspecialchars(date('M d, Y · h:i A', strtotime($request['reviewed_at']))) ?></small><?php endif; ?>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($isProgramHead && $requestTableExists): ?>
    <section class="m8-card vacancy-section vacancy-proposal-card" id="staffing-request-section">
        <h2>Request department staffing</h2>
        <p class="vacancy-help">Propose a staffing need to HR. Total required slots include existing assigned faculty.</p>
        <form method="post" id="staffing-request-form" class="vacancy-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['vacancy_csrf']) ?>">
            <input type="hidden" name="action" value="submit_staffing_request">
            <label>Position / subject
                <select name="subject_pair" id="staffing-pair" required><option value="">Select a position and subject in your department</option><?php foreach ($choices as $choice): ?><option value="<?= (int)$choice['position_id'] ?>:<?= (int)$choice['subject_id'] ?>"><?= htmlspecialchars($choice['position_name'].' — '.$choice['subject_name']) ?></option><?php endforeach; ?></select>
            </label>
            <input type="hidden" name="position_id" id="staffing-position">
            <input type="hidden" name="subject_id" id="staffing-subject">
            <label>Total required faculty slots <input type="number" name="requested_slots" min="1" max="999" value="1" required></label>
            <label>Priority <select name="priority"><option value="high">High</option><option value="medium" selected>Medium</option><option value="low">Low</option></select></label>
            <label class="vacancy-notes">Reason for staffing request <textarea name="reason" minlength="10" maxlength="2800" rows="3" required placeholder="Explain the staffing need"></textarea></label>
            <div class="vacancy-actions"><button type="submit" class="m8-btn m8-btn-primary">Submit to HR</button><button type="reset" class="m8-btn m8-btn-secondary">Clear</button></div>
        </form>
    </section>
    <?php endif; ?>

    <section class="m8-card vacancy-section vacancy-official-card" id="official-vacancies">
        <div class="vacancy-section-heading">
            <div>
                <h2>Official staffing vacancies</h2>
                <p class="vacancy-help">Recruitment requirements managed by HR. Faculty coverage is based on active subject assignments; vacancy status is set by HR.</p>
            </div>
            <?php if ($canEdit): ?><a href="#vacancy-editor" class="m8-btn m8-btn-primary vacancy-create">Create vacancy</a><?php endif; ?>
        </div>

        <?php if ($canEdit): ?>
        <details class="vacancy-editor" id="vacancy-editor" <?= ($_SERVER['REQUEST_METHOD']==='POST' && $action==='save_vacancy' && $error) ? 'open' : '' ?>>
            <summary><strong id="vacancy-editor-title">Create or update an official vacancy</strong><span>Expand to enter vacancy details</span></summary>
            <form method="post" id="vacancy-form" class="vacancy-form">
                <input type="hidden" name="action" value="save_vacancy">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['vacancy_csrf']) ?>">
                <input type="hidden" name="id" id="vacancy-id">
                <label>Position / subject
                    <select name="subject_pair" id="vacancy-pair" required><option value="">Select a linked position and subject</option><?php foreach ($choices as $choice): ?><option value="<?= (int)$choice['position_id'] ?>:<?= (int)$choice['subject_id'] ?>"><?= htmlspecialchars($choice['department_name'].' — '.$choice['position_name'].' — '.$choice['subject_name']) ?></option><?php endforeach; ?></select>
                </label>
                <input type="hidden" name="position_id" id="vacancy-position">
                <input type="hidden" name="subject_id" id="vacancy-subject">
                <label>Required slots <input type="number" name="required_slots" min="1" max="999" value="1" required></label>
                <label>Priority <select name="priority"><option value="high">High</option><option value="medium" selected>Medium</option><option value="low">Low</option></select></label>
                <label>Status <select name="status"><option value="open">Open</option><option value="in_progress">In progress</option><option value="on_hold">On hold</option><option value="filled">Filled</option></select></label>
                <label class="vacancy-notes">Notes <textarea name="notes" rows="2" maxlength="3000" placeholder="Reason, urgency, or staffing context"></textarea></label>
                <div class="vacancy-actions"><button type="submit" class="m8-btn m8-btn-primary" id="vacancy-save-button">Save vacancy</button><button type="reset" class="m8-btn m8-btn-secondary">Clear</button></div>
            </form>
        </details>
        <?php endif; ?>

        <?php if ($vacancies): ?>
        <div class="vacancy-filters" id="vacancy-filters" hidden aria-label="Filter official staffing vacancies">
            <label>Department
                <select id="vacancy-filter-department"><option value="">All departments</option><?php foreach ($vacancyDepartments as $deptId=>$deptName): ?><option value="<?= (int)$deptId ?>"><?= htmlspecialchars($deptName) ?></option><?php endforeach; ?></select>
            </label>
            <label>Status
                <select id="vacancy-filter-status"><option value="">All statuses</option><option value="open">Open</option><option value="in_progress">In progress</option><option value="on_hold">On hold</option><option value="filled">Filled</option></select>
            </label>
            <label>Priority
                <select id="vacancy-filter-priority"><option value="">All priorities</option><option value="high">High</option><option value="medium">Medium</option><option value="low">Low</option></select>
            </label>
            <label>Search
                <input type="search" id="vacancy-filter-search" placeholder="Position or subject">
            </label>
            <span class="vacancy-filter-count" id="vacancy-filter-count" role="status"></span>
        </div>
        <?php endif; ?>
        <div class="m8-table-wrapper">
            <table class="m8-table vacancy-requests-table">
                <thead><tr><th>Position / subject</th><th>Priority</th><th>Staffing coverage</th><th>Unfilled</th><th>Active applicants</th><th>Status</th><th>Notes</th><?php if ($canEdit): ?><th>Action</th><?php endif; ?></tr></thead>
                <tbody>
                <?php if (!$vacancies): ?><tr><td colspan="<?= $canEdit ? 8 : 7 ?>">No official staffing vacancies recorded.</td></tr><?php endif; ?>
                <?php foreach ($vacancies as $vacancy): ?>
                <?php
                    $slots = max(1, (int)$vacancy['required_slots']);
                    $assigned = (int)$vacancy['assigned_faculty'];
                    $covered = min($slots, $assigned);
                    $unfilled = max(0, $slots - $assigned);
                ?>
                <tr class="vacancy-filter-row"
                    data-department="<?= (int)$vacancy['department_id'] ?>"
                    data-status="<?= htmlspecialchars($vacancy['status']) ?>"
                    data-priority="<?= htmlspecialchars($vacancy['priority']) ?>"
                    data-search="<?= htmlspecialchars(strtolower($vacancy['department_name'].' '.$vacancy['position_name'].' '.$vacancy['subject_name']), ENT_QUOTES) ?>">
                    <td class="vacancy-subject-cell"><strong><?= htmlspecialchars($vacancy['position_name']) ?></strong><span><?= htmlspecialchars($vacancy['subject_name']) ?></span><small><?= htmlspecialchars($vacancy['department_name']) ?></small></td>
                    <td><span class="vacancy-tag vacancy-<?= htmlspecialchars($vacancy['priority']) ?>"><?= htmlspecialchars(ucfirst($vacancy['priority'])) ?></span></td>
                    <td class="vacancy-coverage-cell">
                        <div class="vacancy-coverage-label"><?= $assigned ?> of <?= $slots ?> assigned</div>
                        <progress value="<?= $covered ?>" max="<?= $slots ?>" aria-label="<?= $covered ?> of <?= $slots ?> faculty slots covered"><?= $covered ?>/<?= $slots ?></progress>
                    </td>
                    <td><span class="vacancy-unfilled <?= $unfilled === 0 ? 'vacancy-unfilled-zero' : '' ?>"><?= $unfilled === 0 ? 'Covered' : $unfilled.' open' ?></span></td>
                    <td><?= (int)$vacancy['vacancy_applicants'] ?></td>
                    <td><span class="vacancy-status vacancy-status-<?= htmlspecialchars($vacancy['status']) ?>"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $vacancy['status']))) ?></span></td>
                    <td class="vacancy-notes-cell">
                        <?php if (trim((string)($vacancy['notes'] ?? '')) !== ''): ?>
                            <details class="vacancy-notes-details"><summary>View notes</summary><p><?= nl2br(htmlspecialchars($vacancy['notes'])) ?></p></details>
                        <?php else: ?><span class="vacancy-muted">—</span><?php endif; ?>
                    </td>
                    <?php if ($canEdit): ?>
                    <td><button type="button" class="m8-btn-sm m8-btn-secondary vacancy-edit" data-id="<?= (int)$vacancy['id'] ?>" data-position="<?= (int)$vacancy['position_id'] ?>" data-subject="<?= (int)$vacancy['subject_id'] ?>" data-slots="<?= (int)$vacancy['required_slots'] ?>" data-priority="<?= htmlspecialchars($vacancy['priority'], ENT_QUOTES) ?>" data-status="<?= htmlspecialchars($vacancy['status'], ENT_QUOTES) ?>" data-notes="<?= htmlspecialchars($vacancy['notes'] ?? '', ENT_QUOTES) ?>">Edit</button></td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="vacancy-empty-state" id="vacancy-filter-empty" hidden>No vacancies match the selected filters.</p>
    </section>

    <section class="m8-card vacancy-section vacancy-gaps-card">
        <details class="vacancy-gaps-details" <?= $potentialGaps ? 'open' : '' ?>>
            <summary>Automatically detected potential staffing gaps <span class="vacancy-count-chip"><?= count($potentialGaps) ?></span></summary>
            <p class="vacancy-help">Active position/subject links with no assigned active faculty and no official vacancy. These are suggestions for review, not confirmed hiring requirements.</p>
            <div class="m8-table-wrapper">
                <table class="m8-table vacancy-gaps-table">
                    <thead><tr><th>Position / subject</th><th>Assigned faculty</th><th>Finding</th><?php if ($canEdit || $isProgramHead): ?><th>Action</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php if (!$potentialGaps): ?><tr><td colspan="<?= ($canEdit || $isProgramHead) ? 4 : 3 ?>">No unreviewed zero-assignment gaps found.</td></tr><?php endif; ?>
                    <?php foreach ($potentialGaps as $gap): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($gap['position_name']) ?></strong><span class="vacancy-subject-line"><?= htmlspecialchars($gap['subject_name']) ?></span><small><?= htmlspecialchars($gap['department_name']) ?></small></td>
                        <td>0</td><td><span class="vacancy-tag vacancy-medium">Potential gap</span></td>
                        <?php if ($canEdit): ?><td><button type="button" class="m8-btn-sm m8-btn-secondary vacancy-review" data-position="<?= (int)$gap['position_id'] ?>" data-subject="<?= (int)$gap['subject_id'] ?>">Review / create</button></td>
                        <?php elseif ($isProgramHead): ?><td><?php if (isset($pendingPairs[(int)$gap['position_id'].':'.(int)$gap['subject_id']])): ?>Awaiting HR review<?php elseif ($requestTableExists): ?><button type="button" class="m8-btn-sm m8-btn-secondary vacancy-propose" data-position="<?= (int)$gap['position_id'] ?>" data-subject="<?= (int)$gap['subject_id'] ?>">Request staffing</button><?php else: ?>Unavailable<?php endif; ?></td><?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    </section>
</main></div>
<script src="<?= BASE_URL ?>/public/assets/js/vacancy-monitor.js" defer></script>
<?php require_once __DIR__.'/../../../app/views/layouts/footer.php'; ?>
