<?php
/** Authoritative role/record scopes. Do not rely on sidebar visibility or session department_id. */
require_once __DIR__ . '/permissions.php';
require_once __DIR__.'/../services/Phase2Policy.php';

function accessRole(): string {
    return normalizeRoleName($_SESSION['user']['role_name'] ?? '');
}

function assignedDepartmentIds(PDO $db, ?int $userId = null): array {
    $userId ??= (int)($_SESSION['user']['id'] ?? 0);
    if ($userId <= 0) return [];
    $stmt = $db->prepare('SELECT id FROM departments WHERE program_head_user_id = ?');
    $stmt->execute([$userId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function canAccessDepartment(PDO $db, int $departmentId): bool {
    if ($departmentId <= 0 || !isAuthenticated()) return false;
    if (in_array(accessRole(), ['hr', 'academic head', 'school administrator'], true)) return true;
    if (accessRole() !== 'program head') return false;
    $stmt = $db->prepare('SELECT 1 FROM departments WHERE id = ? AND program_head_user_id = ?');
    $stmt->execute([$departmentId, (int)$_SESSION['user']['id']]);
    return (bool)$stmt->fetchColumn();
}

/** Viewing recruitment records is institution-wide for Program Heads.
 * Department ownership remains a separate permission for managing
 * departmental positions, faculty, subjects and owned workflow actions.
 * The optional argument is retained for existing callers.
 */
function canViewProcess(PDO $db, int $processId, bool $sharedDemo = true): bool {
    if ($processId <= 0 || !isAuthenticated()) return false;
    if (in_array(accessRole(), ['hr', 'academic head'], true)) return true;
    if (accessRole()==='seasoned faculty') {
        $q=$db->prepare("SELECT td.id FROM teaching_demos td JOIN hiring_processes hp ON hp.id=td.hiring_process_id WHERE hp.id=? AND hp.current_stage='teaching_demo' AND td.status IN ('scheduled','tentative')");$q->execute([$processId]);$demo=(int)$q->fetchColumn();return $demo>0 && Phase2Policy::assigned($db,$demo,(int)$_SESSION['user']['id']);
    }
    $stmt = $db->prepare("SELECT hp.current_stage, hp.program_head_interviewer_id, p.department_id,
        EXISTS (SELECT 1 FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id AND wa.action IN
        ('SCHOOL_ADMIN_APPROVED','SCHOOL_ADMIN_DENIED','SCHOOL_ADMIN_PULL','SCHOOL_ADMIN_DIRECT_REJECTION')) AS school_reviewed
        FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id
        JOIN positions p ON p.id=a.position_id WHERE hp.id = ?");
    $stmt->execute([$processId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    if (accessRole() === 'school administrator') {
        return in_array($row['current_stage'], ['school_administration_interview','approved','pull'], true)
            || (bool)$row['school_reviewed'];
    }
    return accessRole() === 'program head';
}

/** Read-only dossier access for recruitment decision makers.
 * Do not use this permission for workflow pages, submissions or scheduling.
 */
function canViewDossier(PDO $db, int $processId): bool {
    if ($processId <= 0 || !isAuthenticated()) return false;
    $role = accessRole();
    if (!in_array($role, ['hr', 'program head', 'academic head', 'school administrator'], true)) return false;

    $stmt = $db->prepare('SELECT current_stage FROM hiring_processes WHERE id = ?');
    $stmt->execute([$processId]);
    $stage = $stmt->fetchColumn();
    if ($stage === false) return false;

    // Closed or suspended records are reviewable regardless of which stage ended the attempt.
    if (in_array($stage, ['approved', 'denied', 'pull', 'dormant'], true)) return true;

    // Preserve existing scope for active hiring processes.
    return canViewProcess($db, $processId);
}

function canViewApplication(PDO $db, int $applicationId): bool {
    if ($applicationId <= 0 || !isAuthenticated() || accessRole()==='seasoned faculty') return false;
    if (in_array(accessRole(), ['hr','academic head'], true)) return true;
    if (accessRole() === 'program head') {
        $stmt = $db->prepare('SELECT 1 FROM applications WHERE id=?');
        $stmt->execute([$applicationId]);
        return (bool)$stmt->fetchColumn();
    }
    $stmt = $db->prepare('SELECT hp.id FROM hiring_processes hp WHERE hp.application_id=?');
    $stmt->execute([$applicationId]);
    $processId = $stmt->fetchColumn();
    return $processId ? canViewProcess($db, (int)$processId) : false;
}

function canViewApplicant(PDO $db, int $applicantId): bool {
    if ($applicantId <= 0 || !isAuthenticated() || accessRole()==='seasoned faculty') return false;
    // Applicant profiles are viewable institution-wide by recruitment decision makers,
    // including School Administrator, regardless of the applicant's workflow stage.
    // This does not grant permission to edit applicants or manage earlier workflow stages.
    if (in_array(accessRole(), ['hr','academic head','school administrator'], true)) return true;
    if (accessRole() === 'program head') {
        $stmt = $db->prepare('SELECT 1 FROM applicants WHERE id=?');
        $stmt->execute([$applicantId]);
        return (bool)$stmt->fetchColumn();
    }
    $stmt = $db->prepare('SELECT id FROM applications WHERE applicant_id=?');
    $stmt->execute([$applicantId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $applicationId) {
        if (canViewApplication($db,(int)$applicationId)) return true;
    }
    return false;
}

/** Faculty roster/profile access remains department-owned for Program Heads. */
function canViewFaculty(PDO $db, int $facultyId): bool {
    if ($facultyId <= 0 || !isAuthenticated()) return false;
    if (in_array(accessRole(), ['hr','academic head','school administrator'], true)) return true;
    if (accessRole() !== 'program head') return false;
    $stmt = $db->prepare('SELECT p.department_id FROM faculty f JOIN positions p ON p.id=f.position_id WHERE f.id=?');
    $stmt->execute([$facultyId]);
    return canAccessDepartment($db,(int)$stmt->fetchColumn());
}

/** Owner-only workflow management, distinct from institution-wide viewing. */
function canManageDepartmentProcess(PDO $db, int $processId): bool {
    if ($processId <= 0 || !isAuthenticated() || accessRole() !== 'program head') return false;
    $stmt = $db->prepare('SELECT p.department_id FROM hiring_processes hp
        JOIN applications a ON a.id = hp.application_id
        JOIN positions p ON p.id = a.position_id WHERE hp.id = ?');
    $stmt->execute([$processId]);
    return canAccessDepartment($db, (int)$stmt->fetchColumn());
}

function requireRecordAccess(bool $granted): void {
    if (!$granted) { http_response_code(404); exit('Record not found.'); }
}
