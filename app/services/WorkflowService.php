<?php
require_once __DIR__ . "/../models/InterviewRating.php";
require_once __DIR__ . "/EvaluationDocumentService.php";

require_once __DIR__ . '/../models/TeachingDemo.php';
require_once __DIR__ . '/GuestDemoPanel.php';
require_once __DIR__ . '/../models/Faculty.php';
require_once __DIR__ . '/WorkflowOutcomeNotificationService.php';
require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/ExamEvaluatorPolicy.php';
require_once __DIR__ . '/ApplicantDecisionPolicy.php';
require_once __DIR__ . '/VacancyAutoAssignmentService.php';
require_once __DIR__ . '/../helpers/workflow_screening.php';

class WorkflowService
{
    private PDO $db;
    private TeachingDemo $teachingDemoModel;
    private Faculty $facultyModel;
    private NotificationService $notificationService;

    private const STAGES = [
        // V2 stages
        'hr_processing',
        'teaching_demo',
        'program_head_initial_interview',
        'academic_head_interview',
        'school_administration_interview',
        'approved',
        'denied',
        'pull',
        // V1 stages retained so existing records remain readable.
        'program_head_review',
        'academic_head_review',
        'admin_review',
    ];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->teachingDemoModel = new TeachingDemo($db);
        $this->facultyModel = new Faculty($db);
        $this->notificationService = new NotificationService($db);
    }

    private function loadProcessForUpdate(int $processId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT hp.*, a.id AS application_id, a.applicant_id, a.position_id,
                   a.status AS application_status, app.email, d.id AS department_id
            FROM hiring_processes hp
            JOIN applications a ON hp.application_id = a.id
            JOIN applicants app ON a.applicant_id = app.id
            JOIN positions p ON p.id = a.position_id
            JOIN departments d ON d.id = p.department_id
            WHERE hp.id = :id
            FOR UPDATE
        ");
        $stmt->execute(['id' => $processId]);
        $process = $stmt->fetch(PDO::FETCH_ASSOC);
        return $process ?: null;
    }

    private function authorizedRole(int $userId, array $allowedRoles): bool
    {
        $stmt = $this->db->prepare("
            SELECT r.name
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE u.id = :id AND u.is_active = 1
            LIMIT 1
        ");
        $stmt->execute(['id' => $userId]);
        $role = $stmt->fetchColumn();
        return $role !== false && in_array($role, $allowedRoles, true);
    }

    /** Refuse evaluation submissions while an applicant is confirming a moved date. */
    private function ensureRescheduleResolved(int $processId, string $stage): void
    {
        require_once __DIR__.'/StageRescheduleAutomationService.php';
        if (StageRescheduleAutomationService::pendingForStage($this->db,$processId,$stage)) {
            throw new RuntimeException('This activity has a pending applicant schedule confirmation. Complete rescheduling before recording an evaluation.');
        }
    }

    /** Protect accepted one-day itineraries from an evaluation at an obsolete time. */
    private function ensureConfirmedStageTime(int $processId, string $stage): void
    {
        $q=$this->db->prepare("SELECT COUNT(*) FROM recruitment_invitation_confirmations WHERE hiring_process_id=? AND status='confirmed'");
        $q->execute([$processId]);
        if (!(int)$q->fetchColumn()) return; // Preserve legacy non-invitation workflows.
        $q=$this->db->prepare('SELECT scheduled_at,arrangement_status FROM hiring_stage_arrangements WHERE hiring_process_id=? AND stage=?');
        $q->execute([$processId,$stage]);$arrangement=$q->fetch(PDO::FETCH_ASSOC);
        if (!$arrangement || !$arrangement['scheduled_at'] || $arrangement['arrangement_status']!=='scheduled' || !fhsScheduledActivityTimeAllowed((string)$arrangement['scheduled_at'])) {
            throw new RuntimeException('Evaluation is unavailable until the confirmed or revised activity time.');
        }
    }

    /** All demo evaluators share the scheduled-time and rescheduling policy. */
    private function ensureDemoScheduleAvailable(int $processId, ?string $scheduledAt): void
    {
        $this->ensureRescheduleResolved($processId, 'teaching_demo');
        // Re-read the Developer switch before checking the schedule, including on POST.
        require_once __DIR__.'/WorkflowDatePolicy.php';
        WorkflowDatePolicy::state(true);
        if (!fhsScheduledActivityTimeAllowed($scheduledAt)) {
            throw new RuntimeException('Teaching demo evaluation becomes available at the scheduled demonstration date and time.');
        }
        // Confirmed itineraries must additionally match the existing arrangement gate.
        $this->ensureConfirmedStageTime($processId, 'teaching_demo');
    }

    /** Display the same gate used by the transactional submission path. Fail closed. */
    public function demoScheduleBlockReason(int $processId, ?string $scheduledAt): ?string
    {
        try {
            $this->ensureDemoScheduleAvailable($processId, $scheduledAt);
            return null;
        } catch (Throwable $e) {
            if ($e instanceof RuntimeException && !($e instanceof PDOException)) return $e->getMessage();
            error_log('Teaching demo schedule check: '.$e->getMessage());
            return 'The demonstration schedule could not be verified. Please try again later.';
        }
    }

    private function fail(string $message): array
    {
        return ['success' => false, 'message' => $message];
    }

    private function transition(array $process, string $expectedStage, string $targetStage): ?array
    {
        if ($process['current_stage'] !== $expectedStage || $process['application_status'] !== 'active') {
            return $this->fail(
                'Invalid workflow action. The application is currently at the ' .
                str_replace('_', ' ', $process['current_stage']) . ' stage.'
            );
        }

        if (!in_array($targetStage, self::STAGES, true)) {
            return $this->fail('Invalid workflow target stage.');
        }

        return null;
    }

    private function recordAction(
        int $processId,
        ?int $userId,
        string $action,
        string $fromStage,
        string $toStage,
        string $remarks,
        ?string $guestName = null
    ): int {
        $stmt = $this->db->prepare("
            INSERT INTO workflow_actions
                (hiring_process_id, performed_by, action, from_stage, to_stage, remarks, created_at, guest_evaluator_name)
            VALUES
                (:process_id, :user_id, :action, :from_stage, :to_stage, :remarks, NOW(), :guest_name)
        ");
        $stmt->execute([
            'process_id' => $processId,
            'user_id' => $userId,
            'action' => $action,
            'from_stage' => $fromStage,
            'to_stage' => $toStage,
            'remarks' => $remarks,
            'guest_name' => $guestName,
        ]);
        return (int)$this->db->lastInsertId();
    }

    private function recordAudit(
        ?int $userId,
        string $action,
        int $recordId,
        string $description,
        string $tableName = 'hiring_processes'
    ): void {
        $stmt = $this->db->prepare("
            INSERT INTO audit_logs
                (user_id, action, table_name, record_id, description, created_at)
            VALUES
                (:user_id, :action, :table_name, :record_id, :description, NOW())
        ");
        $stmt->execute([
            'user_id' => $userId,
            'action' => $action,
            'table_name' => $tableName,
            'record_id' => $recordId,
            'description' => $description,
        ]);
    }

    private function rejectUnauthorized(int $userId, string $role, int $processId): array
    {
        $this->recordAudit(
            $userId,
            'WORKFLOW_UNAUTHORIZED',
            $processId,
            "Unauthorized Module 5 workflow action attempted; required role: {$role}."
        );
        return $this->fail("Unauthorized workflow action. {$role} authorization is required.");
    }

    public function endorseFromHR(int $processId, int $userId, string $remarks = '', string $examResult = 'passed', string $applicantInstructions = '', bool $legacyEmail = false): array
    {
        if (!ExamEvaluatorPolicy::canEvaluate($this->db,$processId,$userId)) {
            return $this->rejectUnauthorized($userId, 'assigned examination Program Head', $processId);
        }
        $remarks=trim($remarks);
        if ($examResult==='failed' && $remarks==='') return $this->fail('Reason for Rejection is required for a failed examination.');
        if (!in_array($examResult, ['passed', 'failed'], true)) {
            return $this->fail('Invalid Faculty Examination result.');
        }

        try {
            $ownsTransaction = !$this->db->inTransaction();
            if ($ownsTransaction) { $this->db->beginTransaction(); }
            if (!ExamEvaluatorPolicy::canEvaluate($this->db,$processId,$userId,true)) throw new RuntimeException('Examination evaluator assignment changed.');
            $process = $this->loadProcessForUpdate($processId);

            if (!$process) {
                throw new RuntimeException('Hiring process record not found.');
            }
            // Prevent older HR workflow entry points from bypassing the recorded
            // physical examination or overriding HR's saved Pass/Fail decision.
            $examCheck = $this->db->prepare('SELECT result FROM hr_examinations WHERE hiring_process_id=?');
            $examCheck->execute([$processId]);
            if ($examCheck->fetchColumn() !== $examResult) {
                throw new RuntimeException('Record the matching Faculty Examination Pass/Fail result before completing the examination stage.');
            }

            $targetStage = $examResult === 'passed' ? 'teaching_demo' : 'denied';
            if ($error = $this->transition($process, 'hr_processing', $targetStage)) {
                throw new RuntimeException($error['message']);
            }

            $this->updateStage($processId, $targetStage, $examResult === 'failed');
            $action = $examResult === 'passed' ? 'HR_EXAM_CHECKLIST_PASSED' : 'HR_EXAM_CHECKLIST_FAILED';
            $actionId = $this->recordAction($processId, $userId, $action, $process['current_stage'], $targetStage, $remarks);
            if ($examResult === 'failed') {
                $this->notificationService->notifyAllRoles(
                    $process, $actionId,
                    'APPLICANT_DENIED_AT_HR_SCREENING',
                    'Applicant Failed Faculty Examination',
                    'An applicant did not pass the Faculty Examination and the hiring process has ended for this application.',
                    BASE_URL . '/modules/module2-profile/applicant-view.php?id=' . (int)$process['applicant_id']
                );
            }
            if ($examResult === 'passed') {
                $this->notificationService->notifyRole(
                    'Program Head', $process, $actionId,
                    'HR_ENDORSED_TO_TEACHING_DEMO',
                    'Applicant Ready for Teaching Demo',
                    'The assigned Program Head has completed the examination and endorsed an applicant to the Teaching Demo stage.',
                    BASE_URL . '/modules/module5-workflow/teaching-demo-evaluation.php?id=' . (int)$processId,
                    $userId
                );
            }
            if ($examResult === 'failed') {
                $stmt=$this->db->prepare("UPDATE applications SET status='rejected' WHERE id=:id");
                $stmt->execute(['id'=>$process['application_id']]);
                $this->cancelRemainingActivities($processId,$userId,'denied');
            }
            $this->recordAudit($userId, $examResult === 'passed' ? 'WORKFLOW_HR_EXAM_CHECKLIST_PASSED' : 'WORKFLOW_DENIED', $processId, $examResult === 'passed' ? 'The assigned Program Head marked the examination as passed; FCC remains outside the system.' : 'Applicant failed the Faculty Examination and was stopped before Teaching Demo.');

            if ($ownsTransaction) { $this->db->commit(); }
            return ['success' => true];
        } catch (PDOException $e) {
            if (($ownsTransaction ?? false) && $this->db->inTransaction()) { $this->db->rollBack(); }
            error_log('WorkflowService::endorseFromHR DB error: ' . $e->getMessage());
            return $this->fail('The examination endorsement could not be completed. Please try again.');
        } catch (RuntimeException $e) {
            if (($ownsTransaction ?? false) && $this->db->inTransaction()) { $this->db->rollBack(); }
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            if (($ownsTransaction ?? false) && $this->db->inTransaction()) { $this->db->rollBack(); }
            error_log('WorkflowService::endorseFromHR: ' . $e->getMessage());
            return $this->fail('The examination endorsement could not be completed. Please try again.');
        }
    }

    // Initial Teaching Demo scheduling and subject selection belong to HR's confirmed
    // recruitment itinerary. The former Program Head scheduling entry point is retired.

    public function submitTeachingDemoEvaluation(
        int $processId, int $userId, array $scores, string $recommendation,
        string $remarks = '', string $applicantInstructions = ''
    ): array {
        return $this->submitDemo($processId,$userId,null,null,$scores,$recommendation,$remarks);
    }

    public function submitGuestTeachingDemoEvaluation(string $token,string $name,array $scores,string $recommendation,string $remarks=''): array {
        try {
            $name=GuestDemoPanel::validateName($name);
            $slot=GuestDemoPanel::lookup($this->db,$token);
            if(!$slot)return $this->fail('This evaluation link is invalid, expired, or no longer available.');
            return $this->submitDemo((int)$slot['hiring_process_id'],null,$token,$name,$scores,$recommendation,$remarks);
        } catch(RuntimeException $e){return $this->fail($e instanceof PDOException ? 'Evaluation unavailable. Please try again.' : $e->getMessage());}
    }

    private function submitDemo(int $processId,?int $userId,?string $guestToken,?string $guestName,array $scores,string $recommendation,string $remarks): array {
        if ($guestToken===null && ($userId===null || !Phase2Policy::can($this->db,$userId,'demo_evaluate'))) return $this->fail('Teaching demonstration evaluation permission is required.');
        if(strlen($remarks)>60000)return $this->fail('Comments are too long.');

        $recommendationMap = [
            'Highly Recommended' => 'recommended',
            'Conditionally Recommended' => 'pending',
            'Not Recommended' => 'not_recommended',
            'recommended' => 'recommended',
            'pending' => 'pending',
            'not_recommended' => 'not_recommended',
        ];
        if (!isset($recommendationMap[$recommendation])) {
            return $this->fail('Invalid teaching demo recommendation.');
        }

        try {
            $this->db->beginTransaction();
            $process = $this->loadProcessForUpdate($processId);
            if (!$process) {
                throw new RuntimeException('Hiring process record not found.');
            }
            if ($error = $this->transition($process, 'teaching_demo', 'program_head_initial_interview')) {
                throw new RuntimeException($error['message']);
            }

            $demo = $this->teachingDemoModel->getByProcessId($processId);
            if (!$demo) {
                throw new RuntimeException('Teaching demo schedule was not found for this application.');
            }
            if ($demo['status'] !== 'scheduled') {
                throw new RuntimeException('The teaching demo is not accepting evaluations.');
            }
            $this->ensureDemoScheduleAvailable($processId, $demo['scheduled_at'] ?? null);
            $panelId=(int)$demo['id'];$guestSlot=null;
            if($guestToken!==null){
                // The process row is locked: reassignment, duplicate submits and completion serialize here.
                $guestSlot=GuestDemoPanel::lookup($this->db,$guestToken);
                if(!$guestSlot || (int)$guestSlot['demo_id']!==$panelId)throw new RuntimeException('This evaluation link is invalid, expired, or all guest slots have been filled.');
                GuestDemoPanel::assertUnusedName($this->db,$panelId,$guestName);
            } else {
                if (!Phase2Policy::assigned($this->db,$panelId,$userId)) throw new RuntimeException('You are not assigned to this demonstration panel.');
                $panelCheck=$this->db->prepare('SELECT 1 FROM phase2_demo_panels WHERE demo_id=?');$panelCheck->execute([$panelId]);
                if (!$panelCheck->fetchColumn()) Phase2Policy::savePanel($this->db,$panelId,array_map('intval',array_column(Phase2Policy::members($this->db,$panelId),'id')),3);
                if ($this->teachingDemoModel->getEvaluation($panelId,$userId)) throw new RuntimeException('You have already submitted an evaluation for this teaching demo.');
            }

            $criteria = $this->teachingDemoModel->getActiveCriteria((int)$demo['id'], true);
            $criteriaById = [];
            foreach ($criteria as $criterion) {
                $criteriaById[(int)$criterion['id']] = $criterion;
            }
            if (empty($criteriaById)) {
                throw new RuntimeException('No active teaching demo criteria are configured.');
            }

            $sum = 0.0; $applicable = 0; $normalizedScores = [];
            foreach ($criteriaById as $criterionId => $criterion) {
                if(!is_scalar($scores[$criterionId]??null))throw new RuntimeException('The teaching demo rubric may have changed. Reload and rate every criterion.');
                $value = (string)$scores[$criterionId];
                if ($value !== 'NA' && !in_array($value, ['1','2','3','4','5'], true)) {
                    throw new RuntimeException('Choose a 1–5 rating or N/A for each criterion.');
                }
                $normalizedScores[$criterionId] = $value === 'NA' ? null : (float)$value;
                if ($value !== 'NA') { $sum += (float)$value; $applicable++; }
            }
            if (!$applicable) throw new RuntimeException('At least one criterion must be applicable.');
            if (count($scores) !== count($criteriaById)) throw new RuntimeException('Invalid criteria submitted.');
            // Normalized to 100, so N/A does not penalize the applicant.
            $overallScore = round($sum / ($applicable * 5) * 100, 2);
            $requiredEvaluators = Phase2Policy::count($this->db,(int)$demo['id']);

            $evaluationId = $guestSlot
                ? $this->teachingDemoModel->saveGuestEvaluation($panelId,(int)$guestSlot['id'],$guestName,$overallScore,$recommendationMap[$recommendation],$remarks!==''?$remarks:null)
                : $this->teachingDemoModel->saveEvaluation($panelId,$userId,$overallScore,$recommendationMap[$recommendation],$remarks!==''?$remarks:null);
            foreach ($criteriaById as $criterionId => $criterion) {
                $this->teachingDemoModel->saveScore($evaluationId, $criterionId, $normalizedScores[$criterionId], null);
            }

            $submittedCount = $this->teachingDemoModel->countProgramHeadEvaluations((int)$demo['id']);
            $actorPrefix=$guestSlot ? 'Guest evaluator: '.$guestName.' | Slot: '.$guestSlot['id'].' | ' : '';
            $actionRemarks = $actorPrefix.'Recommendation: ' . $recommendation . ' | Individual score: ' . number_format($overallScore, 2) . ' | Evaluations submitted: ' . $submittedCount . '/' . $requiredEvaluators;
            if ($remarks !== '') {
                $actionRemarks .= ' | Remarks: ' . $remarks;
            }

            if ($submittedCount < $requiredEvaluators) {
                $actionId = $this->recordAction(
                    $processId, $userId, 'TEACHING_DEMO_EVALUATION_SUBMITTED',
                    $process['current_stage'], $process['current_stage'], $actionRemarks, $guestName
                );
                $this->recordAudit($userId, 'WORKFLOW_DEMO_EVALUATION_SUBMITTED', $processId,
                     $actorPrefix."Evaluator submitted an individual teaching demo evaluation ({$submittedCount}/{$requiredEvaluators}).");
                $this->notificationService->notifyUsers(array_merge(array_map('intval',array_column(Phase2Policy::members($this->db,$panelId),'id')),array_map('intval',array_column(GuestDemoPanel::slots($this->db,$panelId),'created_by'))), $process, $actionId,
                    'TEACHING_DEMO_EVALUATION_PROGRESS',
                    'Teaching Demo Evaluation Progress',
                    "An individual evaluation has been submitted. Current progress: {$submittedCount}/{$requiredEvaluators}. Please submit your own independent evaluation if you have not already done so.",
                    BASE_URL . '/modules/module5-workflow/teaching-demo-evaluation.php?id=' . (int)$processId,
                    $userId
                );
                $this->db->commit();
                $this->archiveDemoEvaluation($evaluationId);
                return [
                    'success' => true, 'evaluation_id' => $evaluationId,
                    'completed' => false, 'submitted_count' => $submittedCount,
                    'required_count' => $requiredEvaluators,
                    'message' => "Your evaluation was saved. Waiting for the other assigned evaluators ({$submittedCount}/{$requiredEvaluators} submitted)."
                ];
            }

            // The required distinct evaluator submissions close the shared demo.
            $this->teachingDemoModel->updateDemoStatus((int)$demo['id'], 'completed');
            $this->db->prepare("UPDATE hiring_stage_arrangements SET arrangement_status='completed',updated_by=COALESCE(?,updated_by) WHERE hiring_process_id=? AND stage='teaching_demo' AND arrangement_status='scheduled'")->execute([$userId,$processId]);
            $this->updateStage($processId, 'program_head_initial_interview');
            $actionId = $this->recordAction(
                $processId, $userId, 'TEACHING_DEMO_EVALUATIONS_CONSOLIDATED',
                $process['current_stage'], 'program_head_initial_interview', $actionRemarks, $guestName
            );
            $this->notificationService->notifyRole(
                'Program Head', $process, $actionId,
                'TEACHING_DEMO_EVALUATIONS_CONSOLIDATED',
                'Teaching Demo Evaluations Completed',
                'All required individual evaluations have been submitted. Consolidated results are now available for review and the initial interview can be assigned.',
                BASE_URL . '/modules/module5-workflow/program-head-interview.php?id=' . (int)$processId,
                $userId
            );
            $this->recordAudit($userId, 'WORKFLOW_DEMO_EVALUATIONS_CONSOLIDATED', $processId,
                $actorPrefix.'All required individual teaching demo evaluations were submitted; the workflow advanced to initial interview.');

            $this->db->commit();
            $this->archiveDemoEvaluation($evaluationId);
            return [
                'success' => true, 'evaluation_id' => $evaluationId,
                'completed' => true, 'submitted_count' => $submittedCount,
                'required_count' => $requiredEvaluators,
                'message' => 'All required evaluations are submitted. The consolidated results are ready and the Program Head Initial Interview stage has opened.'
            ];
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            error_log('WorkflowService::submitTeachingDemoEvaluation DB error: ' . $e->getMessage());
            return $this->fail('The teaching demo evaluation could not be saved. Please try again.');
        } catch (RuntimeException $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            return $this->fail($e->getMessage());
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            error_log('WorkflowService::submitTeachingDemoEvaluation: ' . $e->getMessage());
            return $this->fail('The teaching demo evaluation could not be saved. Please try again.');
        }
    }

    private function assertAcademicHeadAvailable(int $processId,string $stage,array $ids): void {
        $hasAcademicHead=false;foreach($ids as $id)if(Phase2Policy::role($this->db,(int)$id)==='Academic Head'){$hasAcademicHead=true;break;}
        if(!$hasAcademicHead)return;
        $q=$this->db->prepare('SELECT scheduled_at FROM hiring_stage_arrangements WHERE hiring_process_id=? AND stage=? AND arrangement_status=\'scheduled\'');$q->execute([$processId,$stage]);$at=$q->fetchColumn();if(!$at)return;
        $q=$this->db->prepare("SELECT 1 FROM hiring_stage_arrangements WHERE hiring_process_id<>? AND stage='academic_head_interview' AND arrangement_status='scheduled' AND scheduled_at>DATE_SUB(?,INTERVAL 60 MINUTE) AND scheduled_at<DATE_ADD(?,INTERVAL 60 MINUTE) LIMIT 1");$q->execute([$processId,$at,$at]);if($q->fetchColumn())throw new RuntimeException('An Academic Head interview overlaps this session. Choose another evaluator or coordinate a different schedule.');
    }

    public function configureDemoPanel(int $processId,int $uid,array $ids,string $reason,int $guestCount=0,bool $renewGuestLink=false): array {
        if (!Phase2Policy::can($this->db,$uid,'manage_panel')) return $this->fail('Panel management permission is required.');
        $ids=array_values(array_unique(array_map('intval',$ids)));$reason=trim($reason);
        $total=count($ids)+$guestCount;
        if ($guestCount<0) return $this->fail('Enter a whole number from 0 to 3 for guest evaluators.');
        if ($total<1 || $total>20 || $reason==='' || strlen($reason)>4000) return $this->fail('Select 1–20 total evaluators and provide a justification.');
        try {
            $this->db->beginTransaction();$process=$this->loadProcessForUpdate($processId);
            if (!$process || $process['current_stage']!=='teaching_demo' || $process['application_status']!=='active' || !Phase2Policy::can($this->db,$uid,'manage_panel')) throw new RuntimeException('Panel changes are only allowed at the teaching demo stage.');
            $demo=$this->teachingDemoModel->getByProcessId($processId);
            if (!$demo || !in_array($demo['status'],['scheduled','tentative'],true)) throw new RuntimeException('An active demo is required.');
            $demoId=(int)$demo['id'];$old=Phase2Policy::members($this->db,$demoId);
            $allSubmitted=$this->teachingDemoModel->getProgramHeadEvaluations($demoId);
            $submitted=array_map('intval',array_column(array_filter($allSubmitted,static fn($e)=>$e['evaluator_id']!==null),'evaluator_id'));
            $oldGuests=GuestDemoPanel::slots($this->db,$demoId);
            $completedGuests=count(array_filter($oldGuests,static fn($g)=>!empty($g['evaluation_id'])));
            if($guestCount>max(GuestDemoPanel::MAX_GUESTS,$completedGuests)) throw new RuntimeException('A maximum of 3 guest evaluators is allowed.');
            foreach($submitted as $id) if(!in_array($id,$ids,true)) throw new RuntimeException('Submitted evaluations cannot be removed from the panel.');
            foreach($ids as $id) if(!in_array($id,$submitted,true)&&!Phase2Policy::can($this->db,$id,'demo_evaluate')) throw new RuntimeException('Every pending evaluator must be active and authorized.');
            $this->assertAcademicHeadAvailable($processId,'teaching_demo',array_values(array_diff($ids,$submitted)));
            Phase2Policy::savePanel($this->db,$demoId,$ids,$total);
            GuestDemoPanel::save($this->db,$demoId,$uid,$guestCount,$renewGuestLink);
            $detail='Previous panel: '.implode(',',array_column($old,'id')).' | New panel: '.implode(',',$ids).' | Guest slots: '.count($oldGuests).' → '.$guestCount.' | Reason: '.$reason;
            $action=$this->recordAction($processId,$uid,'DEMO_PANEL_CHANGED','teaching_demo','teaching_demo',$detail);
            $this->recordAudit($uid,'DEMO_PANEL_CHANGED',$processId,$detail);
            $this->notificationService->notifyUsers(array_values(array_unique(array_merge($ids,array_map('intval',array_column($old,'id'))))),$process,$action,'DEMO_PANEL_CHANGED','Demo panel updated','The teaching demonstration panel has changed. Review your assignment. ',BASE_URL.'/modules/module5-workflow/teaching-demo-evaluation.php?id='.$processId,$uid);
            if(count($allSubmitted)===$total) {
                $this->ensureDemoScheduleAvailable($processId,$demo['scheduled_at'] ?? null);
                $this->teachingDemoModel->updateDemoStatus($demoId,'completed');$this->db->prepare("UPDATE hiring_stage_arrangements SET arrangement_status='completed',updated_by=? WHERE hiring_process_id=? AND stage='teaching_demo' AND arrangement_status='scheduled'")->execute([$uid,$processId]);$this->updateStage($processId,'program_head_initial_interview');
                $action=$this->recordAction($processId,$uid,'TEACHING_DEMO_EVALUATIONS_CONSOLIDATED','teaching_demo','program_head_initial_interview','All required evaluations are recorded after authorized panel adjustment.');
                $this->notificationService->notifyRole('Program Head',$process,$action,'TEACHING_DEMO_EVALUATIONS_CONSOLIDATED','Demo completed','The initial interview can now be assigned.',BASE_URL.'/modules/module5-workflow/program-head-interview.php?id='.$processId);
            }
            $this->db->commit();return ['success'=>true];
        } catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();if($e instanceof RuntimeException && !($e instanceof PDOException))return $this->fail($e->getMessage());error_log($e->getMessage());return $this->fail('Panel update could not be saved.');}
    }

    public function bypassStages(int $processId,int $uid,string $expected,string $destination,string $reason): array {
        if (!Phase2Policy::can($this->db,$uid,'bypass')) return $this->fail('Bypass permission is required.');
        $reason=trim($reason);if($reason===''||strlen($reason)>4000)return $this->fail('Provide a justification (up to 4000 bytes).');
        try {
            $this->db->beginTransaction();$process=$this->loadProcessForUpdate($processId);
            if(!$process||$process['current_stage']!==$expected||$process['application_status']!=='active'||!Phase2Policy::can($this->db,$uid,'bypass'))throw new RuntimeException('The application stage changed or is not active.');
            $stages=Phase2Policy::bypassPath($expected,$destination);if(!$stages)throw new RuntimeException('Only the demo and initial interview may be bypassed.');
            $q=$this->db->prepare("SELECT result FROM hr_examinations WHERE hiring_process_id=?");$q->execute([$processId]);if(!in_array(strtolower((string)$q->fetchColumn()),['passed','pass'],true))throw new RuntimeException('A passed HR examination is required.');
            $demo=$this->teachingDemoModel->getByProcessId($processId);
            if(in_array('teaching_demo',$stages,true)&&$demo){
                if($demo['status']==='completed')throw new RuntimeException('A completed demonstration cannot be bypassed.');
                foreach($this->teachingDemoModel->getProgramHeadEvaluations((int)$demo['id']) as $e)if($e['recommendation']==='not_recommended')throw new RuntimeException('An unfavorable recorded evaluation cannot be overridden by bypass.');
                $this->teachingDemoModel->updateDemoStatus((int)$demo['id'],'cancelled');
            }
            if(in_array('program_head_initial_interview',$stages,true)){
                $q=$this->db->prepare("SELECT 1 FROM interview_ratings WHERE hiring_process_id=? AND stage='program_head_initial_interview' LIMIT 1");$q->execute([$processId]);if($q->fetchColumn())throw new RuntimeException('An already evaluated interview cannot be bypassed.');
            }
            // Reject pending reschedule requests and cancel any pending proposal touching a skipped stage.
            $q=$this->db->prepare("SELECT n.id,n.request_id,n.plan_json,n.communication_id,r.stage FROM recruitment_reschedule_notifications n JOIN recruitment_reschedule_requests r ON r.id=n.request_id WHERE r.hiring_process_id=? AND n.state IN ('applied','awaiting_confirmation','unclear','alternative_requested','conflict') FOR UPDATE");$q->execute([$processId]);
            foreach($q->fetchAll(PDO::FETCH_ASSOC) as $n){$planned=array_column(json_decode($n['plan_json'],true)?:[],'stage');if(array_intersect($stages,array_merge([$n['stage']],$planned))){$this->db->prepare("UPDATE recruitment_reschedule_notifications SET state='cancelled' WHERE id=?")->execute([$n['id']]);$this->db->prepare("UPDATE applicant_communications SET state='failed',last_error='Stage bypassed; obsolete schedule notice cancelled.' WHERE event_key=? AND state='prepared'")->execute(['stage-reschedule-'.$n['request_id']]);$this->db->prepare("UPDATE recruitment_reschedule_requests SET status='rejected',reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status='pending'")->execute([$uid,$n['request_id']]);}}
            $order=['teaching_demo','program_head_initial_interview','academic_head_interview'];
            foreach($stages as $stage){
                $q=$this->db->prepare("INSERT INTO hiring_stage_arrangements(hiring_process_id,stage,arrangement_mode,arrangement_status,updated_by) VALUES(?,?,'onsite','cancelled',?) ON DUPLICATE KEY UPDATE arrangement_status='cancelled',updated_by=VALUES(updated_by)");$q->execute([$processId,$stage,$uid]);
                $this->db->prepare("UPDATE recruitment_reschedule_requests SET status='rejected',reviewed_by=?,reviewed_at=NOW() WHERE hiring_process_id=? AND stage=? AND status='pending'")->execute([$uid,$processId,$stage]);
                $next=$order[array_search($stage,$order,true)+1];$action=$this->recordAction($processId,$uid,'STAGE_BYPASSED',$stage,$next,$reason);
                $this->recordAudit($uid,'STAGE_BYPASSED',$processId,$stage.' → '.$next.' | '.$reason);
            }
            if(in_array('program_head_initial_interview',$stages,true))$this->db->prepare('UPDATE hiring_processes SET program_head_interviewer_id=NULL WHERE id=?')->execute([$processId]);
            $this->updateStage($processId,$destination);
            foreach(['HR','Program Head','Academic Head'] as $role)$this->notificationService->notifyRole($role,$process,$action,'STAGE_BYPASSED','Hiring stage bypassed','Authorized bypass: '.implode(', ',$stages).'. HR should review the itinerary and inform the applicant.',BASE_URL.'/modules/module5-workflow/hiring-process.php',$uid);
            if($demo&&in_array('teaching_demo',$stages,true))$this->notificationService->notifyUsers(array_map('intval',array_column(Phase2Policy::members($this->db,(int)$demo['id']),'id')),$process,$action,'STAGE_BYPASSED','Demo cancelled by bypass','This demonstration has been bypassed. No evaluation is required.',BASE_URL.'/modules/module5-workflow/hiring-process.php',$uid);
            $this->db->commit();return ['success'=>true];
        } catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();if($e instanceof RuntimeException&&!($e instanceof PDOException))return $this->fail($e->getMessage());error_log($e->getMessage());return $this->fail('Bypass could not be saved.');}
    }

    /** Assign or reassign the one Program Head who will conduct the initial interview. */
    public function assignProgramHeadInterviewer(int $processId, int $assignedBy, int $interviewerId): array
    {
        if (!Phase2Policy::can($this->db,$assignedBy,'manage_panel') && !($this->authorizedRole($assignedBy,['Program Head']) && Phase2Policy::can($this->db,$assignedBy,'initial_interview'))) return $this->fail('Interviewer assignment is not authorized.');
        if (!Phase2Policy::can($this->db,$interviewerId,'initial_interview')) return $this->fail('Select an active authorized interviewer.');
        try {
            $this->db->beginTransaction();
            $process = $this->loadProcessForUpdate($processId);
            if (!$process) { throw new RuntimeException('Hiring process record not found.'); }
            if ($process['current_stage'] !== 'program_head_initial_interview') {
                throw new RuntimeException('The interviewer can only be assigned during the Program Head Initial Interview stage.');
            }
            // Only the assigned department Program Head may choose the one interviewer.
            $departmentCheck = $this->db->prepare('SELECT 1 FROM applications a JOIN positions p ON p.id=a.position_id JOIN departments d ON d.id=p.department_id WHERE a.id=? AND d.program_head_user_id=? LIMIT 1');
            $departmentCheck->execute([(int)$process['application_id'], $assignedBy]);
            if (!$departmentCheck->fetchColumn() && !Phase2Policy::can($this->db,$assignedBy,'manage_panel')) throw new RuntimeException('Only authorized panel managers or the department Program Head can designate the interviewer.');
            $this->assertAcademicHeadAvailable($processId,'program_head_initial_interview',[$interviewerId]);
            $stmt = $this->db->prepare('UPDATE hiring_processes SET program_head_interviewer_id = :interviewer_id WHERE id = :id');
            $stmt->execute(['interviewer_id' => $interviewerId, 'id' => $processId]);
            $nameStmt = $this->db->prepare("SELECT CONCAT(first_name, ' ', last_name) FROM users WHERE id = :id");
            $nameStmt->execute(['id' => $interviewerId]);
            $interviewerName = (string)$nameStmt->fetchColumn();
            $actionId = $this->recordAction($processId, $assignedBy, 'PROGRAM_HEAD_INTERVIEWER_ASSIGNED',
                $process['current_stage'], $process['current_stage'], 'Designated interviewer: ' . $interviewerName . ' (User ID ' . $interviewerId . ').');
            $this->recordAudit($assignedBy, 'WORKFLOW_PROGRAM_HEAD_INTERVIEWER_ASSIGNED', $processId,
                'Program Head initial interviewer assigned or reassigned to ' . $interviewerName . '.');
            $this->notificationService->notifyUsers([$interviewerId],$process,$actionId,'INITIAL_INTERVIEW_ASSIGNED','Initial interview assigned','You have been designated to conduct the initial interview.',BASE_URL.'/modules/module5-workflow/program-head-interview.php?id='.$processId);
            $this->db->commit();
            return ['success' => true, 'interviewer_id' => $interviewerId, 'action_id' => $actionId];
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            error_log('WorkflowService::assignProgramHeadInterviewer DB error: ' . $e->getMessage());
            return $this->fail('The interviewer assignment could not be saved. Please try again.');
        } catch (RuntimeException $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            return $this->fail($e->getMessage());
        }
    }

    /** One source of truth for the Program Head interview form and its workflow outcome. */
    public const PROGRAM_HEAD_INTERVIEW_RECOMMENDATIONS = [
        'Recommended for Academic Head Interview' => 'endorse',
        'Recommended with Reservation' => 'endorse',
        'Not Recommended' => 'denied',
    ];

    public function submitProgramHeadInitialInterview(int $processId, int $userId, string $recommendation, string $remarks = '', array $interviewScores = [], array $interviewComments = []): array
    {
        if (!Phase2Policy::can($this->db,$userId,'initial_interview')) return $this->fail('Initial interview permission is required.');
        $remarks=trim($remarks);
        if ($remarks === '') {
            return $this->fail('Interview remarks or Reason for Rejection is required.');
        }
        $decision = self::PROGRAM_HEAD_INTERVIEW_RECOMMENDATIONS[$recommendation] ?? null;
        if ($decision === null) {
            return $this->fail('Select a valid Program Head interview recommendation.');
        }
        try {
            $this->db->beginTransaction();
            $process = $this->loadProcessForUpdate($processId);
            if (!$process) throw new RuntimeException('Hiring process record not found.');
            $this->ensureRescheduleResolved($processId, 'program_head_initial_interview');
            $this->ensureConfirmedStageTime($processId, 'program_head_initial_interview');
            if (empty($process['program_head_interviewer_id'])) {
                throw new RuntimeException('Please assign an authorized interviewer to conduct the initial interview before recording its outcome.');
            }
            if ((int)$process['program_head_interviewer_id'] !== $userId) {
                throw new RuntimeException('Only the designated authorized interviewer can submit this interview outcome.');
            }
            if (!Phase2Policy::can($this->db,$userId,'initial_interview')) throw new RuntimeException('Initial interview permission was revoked.');
            InterviewRating::record($this->db, $processId, 'program_head_initial_interview', $userId, $interviewScores, $remarks, $recommendation, $interviewComments);
            $target = $decision === 'denied' ? 'denied' : 'academic_head_interview';
            if ($error = $this->transition($process, 'program_head_initial_interview', $target)) {
                throw new RuntimeException($error['message']);
            }
            $this->updateStage($processId, $target, $decision === 'denied');
            if ($decision === 'denied') {
                $stmt=$this->db->prepare("UPDATE applications SET status='rejected' WHERE id=:id");
                $stmt->execute(['id'=>$process['application_id']]);
                $this->cancelRemainingActivities($processId,$userId,'denied');
            }
            $action = $decision === 'denied' ? 'PROGRAM_HEAD_INTERVIEW_DENIED' : 'PROGRAM_HEAD_INTERVIEW_COMPLETED';
            $actionId = $this->recordAction($processId, $userId, $action,
                $process['current_stage'], $target,
                'Recommendation: ' . $recommendation . ' | Remarks: ' . $remarks);
            if ($decision === 'denied') {
                $this->notificationService->notifyAllRoles(
                    $process, $actionId,
                    'PROGRAM_HEAD_DENIED_APPLICANT',
                    'Applicant Denied by Program Head',
                    'The Program Head denied an applicant during the initial interview stage. The hiring process has ended for this application.',
                    BASE_URL . '/modules/module2-profile/applicant-view.php?id=' . (int)$process['applicant_id']
                );
            } else {
                $this->notificationService->notifyRole(
                    'Academic Head', $process, $actionId,
                    'PROGRAM_HEAD_ENDORSED_TO_ACADEMIC_HEAD',
                    'Applicant Endorsed to Academic Head',
                    'The Program Head completed the initial interview and endorsed an applicant for Academic Head Interview.',
                    BASE_URL . '/modules/module5-workflow/academic-head-review.php?id=' . (int)$processId,
                    $userId
                );
            }
            if ($decision === 'denied') WorkflowOutcomeNotificationService::recordIntent($this->db, $processId, $userId, 'program_head_denied', $actionId);
            $this->recordAudit($userId,
                $decision === 'denied' ? 'WORKFLOW_DENIED' : 'WORKFLOW_PROGRAM_HEAD_INTERVIEW',
                $processId,
                $decision === 'denied' ? 'Program Head denied applicant after initial interview.' : 'Program Head completed initial interview and endorsed applicant to Academic Head.');
            $this->db->commit();
            $this->archiveInterviewEvaluation($processId, 'program_head_initial_interview');
            $warning = $decision === 'denied' ? $this->sendOutcomeNoticeSafely($processId, $userId) : null;
            return ['success'=>true, 'notification_warning'=>$warning];
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('WorkflowService::submitProgramHeadInitialInterview DB error: '.$e->getMessage());
            return $this->fail('The Program Head interview could not be saved. Please try again.');
        } catch (RuntimeException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->fail($e->getMessage());
        }
    }

    public function submitAcademicHeadInterview(int $processId, int $userId, string $recommendation, string $remarks = '', string $applicantInstructions = '', array $interviewScores = [], array $interviewComments = []): array
    {
        if (!$this->authorizedRole($userId, ['Academic Head'])) return $this->rejectUnauthorized($userId, 'Academic Head', $processId);
        $remarks=trim($remarks);
        if (!in_array($recommendation, ['Recommended for School Administration Interview', 'Recommended with Reservation', 'Not Recommended'], true) || $remarks === '') {
            return $this->fail('A valid Academic Head recommendation and remarks are required.');
        }
        try {
            $this->db->beginTransaction();
            $process=$this->loadProcessForUpdate($processId);
            if (!$process) throw new RuntimeException('Hiring process record not found.');
            $this->ensureRescheduleResolved($processId, 'academic_head_interview');
            $this->ensureConfirmedStageTime($processId, 'academic_head_interview');
            if ($process['application_status']!=='active' || !in_array($process['current_stage'], ['academic_head_interview','academic_head_review'], true)) throw new RuntimeException('Invalid workflow action. The application is not at the Academic Head Interview stage.');
            InterviewRating::record($this->db, $processId, 'academic_head_interview', $userId, $interviewScores, $remarks, $recommendation, $interviewComments);
            $endorsed = $recommendation !== 'Not Recommended';
            $nextStage = $endorsed ? 'school_administration_interview' : 'denied';
            $this->updateStage($processId, $nextStage, !$endorsed);
            if (!$endorsed) {
                $applicationUpdate = $this->db->prepare('UPDATE applications SET status = :status WHERE id = :id');
                $applicationUpdate->execute(['status' => 'rejected', 'id' => (int)$process['application_id']]);
                $this->cancelRemainingActivities($processId,$userId,'denied');
            }
            $actionId = $this->recordAction($processId,$userId,$endorsed ? 'ACADEMIC_HEAD_INTERVIEW_COMPLETED' : 'ACADEMIC_HEAD_NOT_RECOMMENDED', $process['current_stage'], $nextStage, 'Recommendation: '.$recommendation.' | Remarks: '.$remarks);
            if ($endorsed) {
                $this->notificationService->notifyRole('School Administrator', $process, $actionId,
                    'ACADEMIC_HEAD_ENDORSED_TO_SCHOOL_ADMINISTRATION', 'Applicant Endorsed to School Administration',
                    'The Academic Head completed the interview and endorsed an applicant for School Administration Interview.',
                    BASE_URL . '/modules/module5-workflow/admin-review.php?id=' . (int)$processId, $userId);
            } else {
                $this->notificationService->notifyRole('HR', $process, $actionId,
                    'ACADEMIC_HEAD_NOT_RECOMMENDED', 'Applicant Not Recommended by Academic Head',
                    'The applicant did not receive Academic Head endorsement. The official rejection email is handled automatically; review its status in Hiring Processes.',
                    BASE_URL . '/modules/module2-profile/applicant-view.php?id=' . (int)$process['applicant_id'], $userId);
            }
            if (!$endorsed) WorkflowOutcomeNotificationService::recordIntent($this->db, $processId, $userId, 'academic_head_denied', $actionId);
            $this->recordAudit($userId,'WORKFLOW_ACADEMIC_HEAD_INTERVIEW',$processId, $endorsed ? 'Academic Head endorsed applicant to School Administration.' : 'Academic Head recorded Not Recommended; applicant did not advance.');
            $this->db->commit();
            $this->archiveInterviewEvaluation($processId, 'academic_head_interview');
            $warning = !$endorsed ? $this->sendOutcomeNoticeSafely($processId, $userId) : null;
            return ['success'=>true, 'not_recommended' => !$endorsed, 'notification_warning'=>$warning];
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('WorkflowService::submitAcademicHeadInterview DB error: '.$e->getMessage());
            return $this->fail('The Academic Head interview could not be saved. Please try again.');
        } catch (RuntimeException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->fail($e->getMessage());
        }
    }

    public function submitAdminFinalDecision(int $processId, int $userId, string $decision, string $remarks = '', string $applicantInstructions = '', array $interviewScores = [], array $interviewComments = []): array
    {
        if (!$this->authorizedRole($userId, ['School Administrator'])) return $this->rejectUnauthorized($userId, 'School Administrator', $processId);
        if (!in_array($decision, ['approved','denied','pull'], true)) return $this->fail('Invalid final hiring decision.');
        $remarks=trim($remarks);
        if ($remarks === '') return $this->fail('Final decision remarks or Reason for Rejection is required.');
        try {
            $this->db->beginTransaction();
            $process=$this->loadProcessForUpdate($processId);
            if (!$process) throw new RuntimeException('Hiring process record not found.');
            $this->ensureRescheduleResolved($processId, 'school_administration_interview');
            $this->ensureConfirmedStageTime($processId, 'school_administration_interview');
            if ($process['application_status']!=='active' || !in_array($process['current_stage'], ['school_administration_interview','admin_review'], true)) throw new RuntimeException('Invalid workflow action. The application is not at the School Administration Interview stage.');
            // Resolve staffing linkage at the actual hiring decision. A single
            // valid vacancy is automatic; several must be chosen by HR first.
            $vacancyResolution = ['vacancy' => null, 'automatic' => false];
            if ($decision === 'approved') {
                $vacancyResolution = VacancyAutoAssignmentService::resolveOnApproval($this->db, (int)$process['application_id']);
            }
            $facultyId=null;
            if ($decision==='approved') {
                $facultyId=$this->facultyModel->createFromApplicantWithinTransaction((int)$process['applicant_id'],(int)$process['position_id'],date('Y-m-d'));
                if ($facultyId===null) throw new RuntimeException('Faculty conversion could not be completed because a faculty record already exists for this applicant.');
            }
            // The vacancy was validated (position, department, subject, remaining
            // slots) and locked before faculty conversion in this transaction.
            // HR still manages the vacancy's official open/filled status.
            if ($decision === 'approved' && $facultyId !== null && $vacancyResolution['vacancy'] !== null) {
                $subjectId = (int)$vacancyResolution['vacancy']['subject_id'];
                $assignStmt = $this->db->prepare("INSERT INTO faculty_subject_assignments
                    (faculty_id, subject_id, assigned_by, status, notes)
                    VALUES (:faculty_id, :subject_id, :assigned_by, 'active', :notes)
                    ON DUPLICATE KEY UPDATE status = 'active',
                        assigned_by = VALUES(assigned_by), notes = VALUES(notes)");
                $assignStmt->execute([
                    'faculty_id' => $facultyId,
                    'subject_id' => $subjectId,
                    'assigned_by' => $userId,
                    'notes' => 'Assigned through approved vacancy-linked hiring process #' . $processId,
                ]);
                if ($vacancyResolution['automatic']) {
                    $this->recordAudit($userId, 'APPLICATION_VACANCY_AUTO_LINKED', (int)$process['application_id'],
                        'Automatically linked application to the single eligible staffing vacancy #'
                        . (int)$vacancyResolution['vacancy']['id'], 'applications');
                }
            }
            InterviewRating::record($this->db, $processId, 'school_administration_interview', $userId, $interviewScores, $remarks, $decision, $interviewComments);
            $this->updateStage($processId,$decision,true);
            $applicationStatus=$decision==='approved'?'hired':($decision==='denied'?'rejected':'pull');
            $stmt=$this->db->prepare('UPDATE applications SET status=:status WHERE id=:id');
            $stmt->execute(['status'=>$applicationStatus,'id'=>$process['application_id']]);
            $actionMap=['approved'=>'SCHOOL_ADMIN_APPROVED','denied'=>'SCHOOL_ADMIN_DENIED','pull'=>'SCHOOL_ADMIN_PULL'];
            $auditMap=['approved'=>'WORKFLOW_APPROVED','denied'=>'WORKFLOW_DENIED','pull'=>'WORKFLOW_PULL'];
            $actionId = $this->recordAction($processId,$userId,$actionMap[$decision],$process['current_stage'],$decision,$remarks);
            if ($decision==='denied') $this->cancelRemainingActivities($processId,$userId,'denied');
            $this->notificationService->notifyAllRoles(
                $process, $actionId,
                'SCHOOL_ADMIN_FINAL_DECISION',
                $decision === 'approved' ? 'Applicant Approved' : ($decision === 'pull' ? 'Applicant Placed on PULL' : 'Applicant Denied'),
                $decision === 'approved'
                    ? 'The School Administrator approved an applicant and completed the hiring decision.'
                    : ($decision === 'pull'
                        ? 'The School Administrator placed an applicant on PULL/reserved status.'
                        : 'The School Administrator denied an applicant.'),
                BASE_URL . '/modules/module2-profile/applicant-view.php?id=' . (int)$process['applicant_id'],
                $userId
            );
            WorkflowOutcomeNotificationService::recordIntent($this->db, $processId, $userId, 'final_'.$decision, $actionId);
            $description=['approved'=>'School Administrator approved application and converted applicant to faculty.','denied'=>'School Administrator denied application.','pull'=>'School Administrator placed applicant on PULL/reserved status.'][$decision];
            $this->recordAudit($userId,$auditMap[$decision],$processId,$description);
            if ($facultyId!==null) $this->recordAudit($userId,'FACULTY_CREATED_FROM_HIRING',$facultyId,"Created faculty record from approved hiring process #{$processId}.",'faculty');
            $this->db->commit();
            $this->archiveInterviewEvaluation($processId, 'school_administration_interview');
            $warning = $this->sendOutcomeNoticeSafely($processId, $userId);
            return ['success'=>true,'faculty_id'=>$facultyId,'notification_warning'=>$warning];
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('WorkflowService::submitAdminFinalDecision DB error: '.$e->getMessage());
            return $this->fail('The final hiring decision could not be completed. Please try again.');
        } catch (RuntimeException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->fail($e->getMessage());
        }
    }

    /** Notification failure must never undo a committed grade or final decision. */
    /** Phase 3: close a live attempt without inventing evaluation results. */
    public function closeApplicantAttempt(int $processId, int $userId, string $expectedStage, string $mode, string $reason): array
    {
        $reason = trim($reason);
        if (!in_array($mode, ['reject','dormant'], true) || $reason === '' || strlen($reason) > 4000) {
            return $this->fail('Provide a proper justification (up to 4000 bytes).');
        }
        try {
            $this->db->beginTransaction();
            // Match examination assignment's mutex-before-process locking order.
            if ($expectedStage === 'hr_processing') ExamEvaluatorPolicy::lockAssignments($this->db);
            $process = $this->loadProcessForUpdate($processId);
            if (!$process || $process['application_status'] !== 'active' || $process['current_stage'] !== $expectedStage) {
                throw new RuntimeException('This application is no longer at the expected active stage. Refresh the workflow.');
            }
            if (!in_array($mode, ApplicantDecisionPolicy::modes($this->db,$process,$userId), true)) {
                throw new RuntimeException('You are not authorized to perform this applicant decision at the current stage.');
            }
            $actorRole = Phase2Policy::role($this->db,$userId);
            if ($mode==='dormant') {
                $q=$this->db->prepare("SELECT COUNT(*) FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id WHERE i.hiring_process_id=? AND i.status='proposed' AND c.state IN ('sending','uncertain')");$q->execute([$processId]);
                if ($q->fetchColumn()) throw new RuntimeException('Resolve the outstanding invitation delivery in Communications before suspending this attempt.');
            }
            $target = $mode === 'reject' ? 'denied' : 'dormant';
            $this->updateStage($processId,$target,true);
            $this->db->prepare('UPDATE applications SET status=? WHERE id=?')->execute([$mode==='reject'?'rejected':'dormant',$process['application_id']]);
            $action = $mode === 'reject' ? match($actorRole) {
                'Program Head'=>'PROGRAM_HEAD_DIRECT_REJECTION',
                'Academic Head'=>'ACADEMIC_HEAD_DIRECT_REJECTION',
                'School Administrator'=>'SCHOOL_ADMIN_DIRECT_REJECTION',
                default=>throw new RuntimeException('Direct rejection is not authorized.'),
            } : 'APPLICANT_MARKED_DORMANT';
            $fromStage=$expectedStage;
            if ($expectedStage==='pending_resumption') {
                require_once __DIR__.'/RecruitmentResumptionService.php';
                $fromStage=RecruitmentResumptionService::resumeStage($this->db,$processId);
            }
            $actionId=$this->recordAction($processId,$userId,$action,$fromStage,$target,$reason);
            $this->cancelRemainingActivities($processId,$userId,$target);
            if ($mode==='reject') {
                $this->notificationService->notifyAllRoles($process,$actionId,$action,'Applicant Rejected by '.$actorRole,'The '.$actorRole.' closed the hiring attempt. Review the internal workflow history for the recorded justification.',BASE_URL.'/modules/module2-profile/applicant-view.php?id='.(int)$process['applicant_id']);
                WorkflowOutcomeNotificationService::recordIntent($this->db,$processId,$userId,'direct_denied',$actionId);
            } elseif ($actorRole !== 'HR') {
                $this->notificationService->notifyRole('HR',$process,$actionId,'APPLICANT_MARKED_DORMANT','Applicant Marked Dormant','The '.$actorRole.' suspended the hiring attempt. HR may arrange resumption when the applicant returns. Review the workflow history for the justification.',BASE_URL.'/modules/module5-workflow/applicant-status.php?id='.$processId.'#workflow-applicant-decision');
            }
            $this->recordAudit($userId,$action,$processId,$mode==='reject'?'Direct rejection recorded.':'Applicant flagged dormant; previous evaluations retained.');
            $this->db->commit();
            return ['success'=>true,'notification_warning'=>$mode==='reject'?$this->sendOutcomeNoticeSafely($processId,$userId):null];
        } catch (PDOException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Phase 3 closure: '.$e->getMessage());
            return $this->fail('The hiring attempt could not be closed. No changes were saved.');
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->fail($e instanceof RuntimeException?$e->getMessage():'The hiring attempt could not be closed.');
        }
    }

    /** Cancel only uncompleted appointments; retain evaluated activities and historical records. */
    private function cancelRemainingActivities(int $processId,int $userId,string $target): void
    {
        $q=$this->db->prepare('SELECT scheduled_at FROM hr_examinations WHERE hiring_process_id=? AND result IS NULL AND scheduled_at IS NOT NULL');
        $q->execute([$processId]); $oldExam=$q->fetchColumn();
        if ($oldExam) {
            $this->db->prepare('UPDATE hr_examinations SET scheduled_at=NULL,updated_by=? WHERE hiring_process_id=? AND result IS NULL')->execute([$userId,$processId]);
            $this->recordAction($processId,$userId,'HR_EXAM_SCHEDULE_CANCELLED',$target,$target,'Cancelled uncompleted HR examination originally scheduled for '.$oldExam.'.');
        }
        $this->db->prepare("UPDATE teaching_demos SET status='cancelled' WHERE hiring_process_id=? AND status IN ('scheduled','tentative')")->execute([$processId]);
        $this->db->prepare("UPDATE hiring_stage_arrangements a SET a.arrangement_status='completed',a.updated_by=? WHERE a.hiring_process_id=? AND a.arrangement_status='scheduled' AND EXISTS (SELECT 1 FROM interview_ratings ir WHERE ir.hiring_process_id=a.hiring_process_id AND ir.stage=a.stage)")->execute([$userId,$processId]);
        $this->db->prepare("UPDATE hiring_stage_arrangements SET arrangement_status='cancelled',updated_by=? WHERE hiring_process_id=? AND arrangement_status='scheduled'")->execute([$userId,$processId]);
        $this->db->prepare("UPDATE applicant_communications c JOIN recruitment_invitation_confirmations i ON i.communication_id=c.id SET c.state='failed',c.last_error='Hiring attempt closed; obsolete invitation cancelled.' WHERE i.hiring_process_id=? AND c.state='prepared'")->execute([$processId]);
        $this->db->prepare("UPDATE recruitment_invitation_confirmations SET status='cancelled',reviewed_by=?,reviewed_at=NOW() WHERE hiring_process_id=? AND status IN ('proposed','awaiting_confirmation','confirmed','alternative_requested','unclear','conflict')")->execute([$userId,$processId]);
        $this->db->prepare("UPDATE applicant_communications c JOIN recruitment_reschedule_notifications n ON n.communication_id=c.id JOIN recruitment_reschedule_requests r ON r.id=n.request_id SET c.state='failed',c.last_error='Hiring attempt closed; obsolete reschedule notice cancelled.' WHERE r.hiring_process_id=? AND c.state='prepared'")->execute([$processId]);
        $this->db->prepare("UPDATE recruitment_reschedule_notifications n JOIN recruitment_reschedule_requests r ON r.id=n.request_id SET n.state='cancelled' WHERE r.hiring_process_id=? AND n.state IN ('applied','awaiting_confirmation','unclear','alternative_requested','conflict')")->execute([$processId]);
        $this->db->prepare("UPDATE recruitment_reschedule_requests SET status='rejected',reviewed_by=?,reviewed_at=NOW() WHERE hiring_process_id=? AND status='pending'")->execute([$userId,$processId]);
    }

    /** Reactivate the same attempt; evaluation stays locked until a fresh invitation is confirmed. */
    public function reactivateDormantApplicant(int $processId,int $userId,string $reason): array
    {
        $reason=trim($reason);
        if ($reason==='' || strlen($reason)>4000) return $this->fail('Provide a reactivation reason (up to 4000 bytes).');
        require_once __DIR__.'/ApplicantDuplicateService.php';
        require_once __DIR__.'/RecruitmentResumptionService.php';
        $eligibility=new ApplicantDuplicateService($this->db);$locked=false;
        try {
            $eligibility->lockRegistration();$locked=true;
            $this->db->beginTransaction();
            $process=$this->loadProcessForUpdate($processId);
            if (!$this->authorizedRole($userId,['HR']) || !$process || $process['application_status']!=='dormant' || $process['current_stage']!=='dormant') throw new RuntimeException('Only HR may reactivate a dormant applicant.');
            $q=$this->db->prepare('SELECT id FROM applications WHERE previous_application_id=?');$q->execute([$process['application_id']]);
            if ($q->fetchColumn()) throw new RuntimeException('This historical attempt has already been reactivated.');
            $q=$this->db->prepare("SELECT id FROM applications WHERE applicant_id=? AND status IN ('active','pull','hired') LIMIT 1 FOR UPDATE");$q->execute([$process['applicant_id']]);
            if ($q->fetchColumn()) throw new RuntimeException('This applicant already has an active, reserved or hired application.');
            $q=$this->db->prepare('SELECT is_active FROM positions WHERE id=?');$q->execute([$process['position_id']]);
            if (!(int)$q->fetchColumn()) throw new RuntimeException('The original position is no longer active. Review the position before reactivation.');
            $resume=RecruitmentResumptionService::resumeStage($this->db,$processId);
            if($resume==='hr_processing'){
                if(!workflowScreeningComplete($this->db,(int)$process['application_id']))throw new RuntimeException('Complete screening before reactivation.');
                $this->db->prepare('INSERT INTO hr_examinations (hiring_process_id,approval_by,approved_at,updated_by) VALUES(?,?,NOW(),?) ON DUPLICATE KEY UPDATE approval_by=IF(result IS NULL,COALESCE(approval_by,VALUES(approval_by)),approval_by),approved_at=IF(result IS NULL,COALESCE(approved_at,VALUES(approved_at)),approved_at)')->execute([$processId,$userId,$userId]);
            }
            $this->db->prepare("UPDATE hiring_processes SET current_stage='pending_resumption',completed_at=NULL WHERE id=?")->execute([$processId]);
            $this->db->prepare("UPDATE applications SET status='active' WHERE id=?")->execute([$process['application_id']]);
            $this->recordAction($processId,$userId,'HIRING_RESUMPTION_REQUESTED','dormant','pending_resumption','Resume at '.$resume.'. Reason: '.$reason);
            $this->recordAudit($userId,'HIRING_RESUMPTION_REQUESTED',$processId,'Existing hiring attempt reopened for scheduling.');
            $this->db->commit();
            return ['success'=>true,'process_id'=>$processId];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Hiring resumption: '.$e->getMessage());
            return $this->fail($e instanceof RuntimeException?$e->getMessage():'Unable to reactivate the hiring attempt. No changes were saved.');
        } finally { if($locked)$eligibility->unlockRegistration(); }
    }

    private function sendOutcomeNoticeSafely(int $processId, int $userId): ?string
    {
        try {
            (new WorkflowOutcomeNotificationService($this->db))->sendPending($processId, $userId);
            return null;
        } catch (Throwable $e) {
            error_log('Workflow outcome #'.$processId.' notice pending: '.$e->getMessage());
            return 'Hiring decision saved. Applicant notification needs attention: '.$e->getMessage();
        }
    }

    private function archiveDemoEvaluation(int $evaluationId): void {
        try { (new EvaluationDocumentService($this->db))->teachingDemo($evaluationId); }
        catch (Throwable $e) { error_log('Evaluation PDF archive failed for demo #'.$evaluationId.': '.$e->getMessage()); }
    }
    private function archiveInterviewEvaluation(int $processId, string $stage): void {
        try { (new EvaluationDocumentService($this->db))->interview($processId,$stage); }
        catch (Throwable $e) { error_log('Evaluation PDF archive failed for interview #'.$processId.' '.$stage.': '.$e->getMessage()); }
    }

    private function updateStage(int $processId, string $stage, bool $completed = false): void
    {
        $sql = "UPDATE hiring_processes SET current_stage = :stage";
        if ($completed) {
            $sql .= ", completed_at = NOW()";
        }
        $sql .= " WHERE id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['stage' => $stage, 'id' => $processId]);
    }
}
