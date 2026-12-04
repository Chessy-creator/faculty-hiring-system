<?php

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../models/InternalNotification.php';
require_once __DIR__ . '/../helpers/auth.php';
require_once __DIR__ . '/../helpers/access.php';
require_once __DIR__.'/Phase2Policy.php';
require_once __DIR__.'/ExamEvaluatorPolicy.php';

class NotificationService
{
    private PDO $db;
    private InternalNotification $model;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->model = new InternalNotification($db);
    }

    /**
     * Create one notification for every active user in the target role.
     * Role targeting is used because the current schema does not define a
     * separate workflow-assignment table.
     */
    public function notifyRole(
        string $roleName,
        array $process,
        int $sourceWorkflowActionId,
        string $type,
        string $title,
        string $message,
        string $targetUrl,
        ?int $excludeUserId = null
    ): int {
        $stmt = $this->db->prepare("
            SELECT u.id
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE u.is_active = 1 AND r.name = :role
            ORDER BY u.id ASC
        ");
        $stmt->execute(['role' => $roleName]);
        $users = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        $created = 0;
        foreach ($users as $recipientId) {
            $recipientId = (int)$recipientId;
            if ($excludeUserId !== null && $recipientId === $excludeUserId) {
                continue;
            }

            try {
                $id = $this->model->create([
                    'recipient_user_id' => $recipientId,
                    'application_id' => isset($process['application_id']) ? (int)$process['application_id'] : null,
                    'hiring_process_id' => isset($process['id']) ? (int)$process['id'] : null,
                    'source_workflow_action_id' => $sourceWorkflowActionId,
                    'notification_type' => $type,
                    'title' => $title,
                    'message' => $message,
                    'target_url' => $targetUrl,
                    'notification_key' => $type . ':' . $sourceWorkflowActionId . ':' . $recipientId,
                ]);
                if ($id !== null) {
                    $created++;
                }
            } catch (PDOException $e) {
                // Internal notifications must not prevent a valid workflow action from being saved.
                error_log('NotificationService::notifyRole failed: ' . $e->getMessage());
            }
        }

        return $created;
    }

    /** Notify explicitly assigned personnel rather than an entire role. */
    public function notifyUsers(array $ids,array $process,int $action,string $type,string $title,string $message,string $url,?int $exclude=null): int {
        $created=0;
        foreach(array_unique($ids) as $id){$id=(int)$id;if($id===$exclude || !Phase2Policy::role($this->db,$id))continue;
            try {$created+=(int)($this->model->create(['recipient_user_id'=>$id,'application_id'=>(int)$process['application_id'],'hiring_process_id'=>(int)$process['id'],'source_workflow_action_id'=>$action,'notification_type'=>$type,'title'=>$title,'message'=>$message,'target_url'=>$url,'notification_key'=>$type.':'.$action.':'.$id])!==null);}
            catch(PDOException $e){error_log('Assigned notification failed: '.$e->getMessage());}
        }return $created;
    }

    /**
     * Create a system-wide notification for every active user, regardless of role.
     * Use only for terminal outcomes or genuinely system-wide announcements.
     */
    public function notifyAllRoles(
        array $process,
        int $sourceWorkflowActionId,
        string $type,
        string $title,
        string $message,
        string $targetUrl,
        ?int $excludeUserId = null
    ): int {
        try {
            $stmt = $this->db->query("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.name<>'Seasoned Faculty' ORDER BY u.id");
            $users = $stmt ? ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) : [];
        } catch (PDOException $e) {
            error_log('NotificationService::notifyAllRoles recipient lookup failed: ' . $e->getMessage());
            return 0;
        }

        $created = 0;
        foreach ($users as $recipientId) {
            $recipientId = (int)$recipientId;
            if ($excludeUserId !== null && $recipientId === $excludeUserId) {
                continue;
            }

            try {
                $id = $this->model->create([
                    'recipient_user_id' => $recipientId,
                    'application_id' => isset($process['application_id']) ? (int)$process['application_id'] : null,
                    'hiring_process_id' => isset($process['id']) ? (int)$process['id'] : null,
                    'source_workflow_action_id' => $sourceWorkflowActionId,
                    'notification_type' => $type,
                    'title' => $title,
                    'message' => $message,
                    'target_url' => $targetUrl,
                    'notification_key' => $type . ':' . $sourceWorkflowActionId . ':' . $recipientId,
                ]);
                if ($id !== null) {
                    $created++;
                }
            } catch (PDOException $e) {
                // Notifications must not block a valid workflow action.
                error_log('NotificationService::notifyAllRoles failed: ' . $e->getMessage());
            }
        }

        return $created;
    }

    /**
     * Alert active HR accounts when an Outlook message becomes a new intake draft.
     * Intake drafts are not official applications or workflow processes yet, so
     * the optional workflow foreign keys remain NULL.
     */
    public function notifyIntakeSubmission(int $draftId, string $senderEmail, string $subject): int
    {
        if ($draftId <= 0) {
            return 0;
        }

        $stmt = $this->db->prepare("
            SELECT u.id
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE u.is_active = 1 AND r.name = :role
            ORDER BY u.id ASC
        ");
        $stmt->execute(['role' => 'HR']);
        $recipients = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        $senderEmail = trim(preg_replace('/[\r\n\t]+/', ' ', $senderEmail) ?? $senderEmail);
        $subject = trim(preg_replace('/[\r\n\t]+/', ' ', $subject) ?? $subject);
        $message = 'A new application from ' . ($senderEmail !== '' ? $senderEmail : 'an unknown sender')
            . ' was added to Applicant Intake.'
            . ($subject !== '' ? ' Subject: ' . $subject : '');

        $created = 0;
        foreach ($recipients as $recipientId) {
            $recipientId = (int)$recipientId;
            try {
                $id = $this->model->create([
                    'recipient_user_id' => $recipientId,
                    'application_id' => null,
                    'hiring_process_id' => null,
                    'source_workflow_action_id' => null,
                    'notification_type' => 'NEW_APPLICANT_INTAKE',
                    'title' => 'New Applicant Intake Submission',
                    'message' => $message,
                    'target_url' => BASE_URL . '/intake/index.php',
                    // Existing unique key prevents repeated alerts on re-scans.
                    'notification_key' => 'NEW_APPLICANT_INTAKE:' . $draftId . ':' . $recipientId,
                ]);
                if ($id !== null) {
                    $created++;
                }
            } catch (PDOException $e) {
                // An internal alert must never prevent application intake.
                error_log('NotificationService::notifyIntakeSubmission failed: ' . $e->getMessage());
            }
        }
        return $created;
    }

    public function getUnreadCount(int $userId): int
    {
        try {
            return $this->model->getUnreadCount($userId);
        } catch (PDOException $e) {
            error_log('NotificationService::getUnreadCount failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * One canonical destination for every applicant workflow notification.
     * A stage screen is opened only for the role currently responsible for it;
     * all other authorized recipients see the applicant's main profile/history.
     * This works for older notifications too because the stage is read live.
     */
    public static function workflowDestination(int $processId, int $applicantId, string $stage, string $role): string
    {
        $role = strtolower(trim($role));
        $pages = [
            'hr' => ['hr_processing' => 'hr-review.php','pending_resumption'=>'applicant-status.php'],
            'program head' => [
                'hr_processing' => 'hr-review.php',
                'program_head_review' => 'teaching-demo-evaluation.php',
                'teaching_demo' => 'teaching-demo-evaluation.php',
                'program_head_initial_interview' => 'program-head-interview.php',
            ],
            'academic head' => [
                'hr_processing' => 'hr-review.php',
                'academic_head_review' => 'academic-head-review.php',
                'academic_head_interview' => 'academic-head-review.php',
            ],
            'school administrator' => [
                'school_administration_interview' => 'admin-review.php',
            ],
        ];
        $page = $pages[$role][$stage] ?? null;
        if ($page !== null) {
            return BASE_URL . '/modules/module5-workflow/' . $page . '?id=' . $processId;
        }
        return BASE_URL . '/modules/module2-profile/applicant-view.php?id=' . $applicantId;
    }

    /** Do not follow arbitrary redirects from a URL or a stored notification. */
    private static function localTarget(string $target): ?string
    {
        if ($target === '' || preg_match('/[\x00-\x1F\x7F]/', $target)) return null;
        return str_starts_with($target, BASE_URL . '/') ? $target : null;
    }

    /**
     * Resolve recipients' workflow links at display/click time instead of
     * trusting URLs saved at the time of the original workflow action.
     * Batch-load process stages to avoid repeated lookups in the bell menu.
     */
    private function resolveTargets(array $notifications): array
    {
        if (!$notifications) return $notifications;
        $processIds = [];
        foreach ($notifications as $notification) {
            $id = (int)($notification['hiring_process_id'] ?? 0);
            if ($id > 0) $processIds[$id] = $id;
        }
        $processes = [];
        if ($processIds) {
            $placeholders = implode(',', array_fill(0, count($processIds), '?'));
            $stmt = $this->db->prepare("
                SELECT hp.id, hp.current_stage, a.applicant_id
                FROM hiring_processes hp
                JOIN applications a ON a.id = hp.application_id
                WHERE hp.id IN ($placeholders)
            ");
            $stmt->execute(array_values($processIds));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $processes[(int)$row['id']] = $row;
            }
        }

        $role = accessRole();
        $processPermissions = [];
        $applicantPermissions = [];
        foreach ($notifications as &$notification) {
            if (($notification['notification_type'] ?? '') === 'NEW_APPLICANT_INTAKE') {
                $notification['target_url'] = hasRole('HR') ? BASE_URL . '/intake/index.php' : null;
                continue;
            }
            $processId = (int)($notification['hiring_process_id'] ?? 0);
            if ($processId <= 0) {
                // Preserve unrelated vacancy and online-registration links.
                $notification['target_url'] = self::localTarget((string)($notification['target_url'] ?? ''));
                continue;
            }
            $process = $processes[$processId] ?? null;
            if ($process === null) {
                $notification['target_url'] = null;
                continue;
            }
            if ($role==='seasoned faculty') { $notification['target_url']=canViewProcess($this->db,$processId)?BASE_URL.'/modules/module5-workflow/teaching-demo-evaluation.php?id='.$processId:BASE_URL.'/modules/module5-workflow/hiring-process.php'; continue; }
            if (in_array($role,['academic head','hr'],true) && in_array($process['current_stage'],['teaching_demo','program_head_initial_interview'],true)) { $page=$process['current_stage']==='teaching_demo'?'teaching-demo-evaluation.php':'program-head-interview.php';$notification['target_url']=BASE_URL.'/modules/module5-workflow/'.$page.'?id='.$processId;continue; }
            $applicantId = (int)$process['applicant_id'];
            if (!array_key_exists($applicantId, $applicantPermissions)) {
                $applicantPermissions[$applicantId] = canViewApplicant($this->db, $applicantId);
            }
            if (!$applicantPermissions[$applicantId]) {
                $notification['target_url'] = null;
                continue;
            }
            $target = self::workflowDestination(
                $processId, $applicantId, (string)$process['current_stage'], $role
            );
            if (str_contains($target, '/module5-workflow/')) {
                if (!array_key_exists($processId, $processPermissions)) {
                    $processPermissions[$processId] = canViewProcess($this->db, $processId);
                }
                if (!$processPermissions[$processId]) {
                    $target = BASE_URL . '/modules/module2-profile/applicant-view.php?id=' . $applicantId;
                }
            }
            if ($process['current_stage']==='dormant' && ($notification['notification_type']??'')==='APPLICANT_MARKED_DORMANT' && $role==='hr') $target=BASE_URL.'/modules/module5-workflow/applicant-status.php?id='.$processId.'#workflow-applicant-decision';
            if ($process['current_stage']==='hr_processing' && ($notification['notification_type']??'')==='FACULTY_EXAM_ASSIGNED' && $role==='program head' && ExamEvaluatorPolicy::canEvaluate($this->db,$processId,(int)getCurrentUserId())) $target=BASE_URL.'/modules/module5-workflow/hr-review.php?id='.$processId.'#workflow-exam';
            if ($process['current_stage']==='hr_processing' && ($notification['notification_type']??'')==='FACULTY_EXAM_RESCHEDULE_REQUESTED' && $role==='hr') $target=BASE_URL.'/modules/module5-workflow/hr-review.php?id='.$processId.'#workflow-schedule';
            if ($process['current_stage']==='hr_processing' && ($notification['notification_type']??'')==='FACULTY_EXAM_SCHEDULE_CONFLICT' && $role==='program head' && ExamEvaluatorPolicy::canEvaluate($this->db,$processId,(int)getCurrentUserId())) $target=BASE_URL.'/modules/module5-workflow/hr-review.php?id='.$processId.'#workflow-schedule';
            $notification['target_url'] = $target;
        }
        unset($notification);
        return $notifications;
    }

    /** Resolve an individual notification from the database, not from a URL parameter. */
    public function getDestinationForNotification(int $notificationId, int $userId): ?string
    {
        $notification = $this->model->findForUser($notificationId, $userId);
        if ($notification === null) return null;
        $resolved = $this->resolveTargets([$notification]);
        return $resolved[0]['target_url'] ?? null;
    }

    public function getRecentForUser(int $userId, int $limit = 8): array
    {
        try {
            return $this->resolveTargets($this->model->getRecentForUser($userId, $limit));
        } catch (PDOException $e) {
            error_log('NotificationService::getRecentForUser failed: ' . $e->getMessage());
            return [];
        }
    }

    public function getForUser(int $userId, int $limit = 50): array
    {
        return $this->resolveTargets($this->model->getForUser($userId, $limit));
    }

    public function markRead(int $notificationId, int $userId): bool
    {
        return $this->model->markRead($notificationId, $userId);
    }

    public function markAllRead(int $userId): void
    {
        $this->model->markAllRead($userId);
    }
}
