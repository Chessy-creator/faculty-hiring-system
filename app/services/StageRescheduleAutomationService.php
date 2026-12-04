<?php
/**
 * Role-authorized itinerary changes. Same-day adjustments apply immediately;
 * moves to a different calendar date are proposals until the applicant confirms
 * using a reply reference. The existing Graph outbox handles all messages.
 * Requires migrations/20261104_stage_reschedule_automation.sql.
 */
require_once __DIR__.'/RecruitmentItineraryService.php';
require_once __DIR__.'/Phase2Policy.php';
require_once __DIR__.'/TeachingDemoRescheduleGuard.php';
require_once __DIR__.'/RecruitmentAvailabilityService.php';
require_once __DIR__.'/CommunicationCenter.php';
require_once __DIR__.'/ExamEvaluatorPolicy.php';

final class StageRescheduleAutomationService {
    private PDO $db;
    private RecruitmentItineraryService $itinerary;
    private CommunicationCenter $communications;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->itinerary = new RecruitmentItineraryService($db);
        $this->communications = new CommunicationCenter();
    }

    public const EXAM_STAGE = 'hr_examination';

    public function labels(): array {
        return [self::EXAM_STAGE=>'Faculty Examination'] + $this->itinerary->labels();
    }

    private function stageKey(string $current): string {
        return $current==='hr_processing'?self::EXAM_STAGE:$current;
    }

    /** The examination remains in its original table; expose the shared itinerary shape. */
    public function arrangement(int $process,string $stage): ?array {
        if ($stage!==self::EXAM_STAGE)return $this->itinerary->stage($process,$stage);
        $q=$this->db->prepare("SELECT x.scheduled_at,x.venue,x.result,x.approved_at,hp.current_stage,a.status application_status FROM hr_examinations x JOIN hiring_processes hp ON hp.id=x.hiring_process_id JOIN applications a ON a.id=hp.application_id WHERE x.hiring_process_id=?");
        $q->execute([$process]);$x=$q->fetch(PDO::FETCH_ASSOC);
        if (!$x)return null;
        return $x+['arrangement_status'=>$x['result']!==null?'completed':($x['current_stage']==='hr_processing' && $x['application_status']==='active' && $x['approved_at'] && $x['scheduled_at']?'scheduled':'cancelled'),'arrangement_mode'=>'onsite','meeting_url'=>null];
    }

    public function legacyExamRevisionPending(int $process): bool {
        $q=$this->db->prepare('SELECT status FROM recruitment_invitation_confirmations WHERE hiring_process_id=? ORDER BY id DESC LIMIT 1');$q->execute([$process]);
        $status=$q->fetchColumn();
        return $status!==false && $status!=='confirmed';
    }

    private function roles(): array {
        return [self::EXAM_STAGE=>'Program Head','teaching_demo'=>'Program Head', 'program_head_initial_interview'=>'Program Head',
            'academic_head_interview'=>'Academic Head', 'school_administration_interview'=>'School Administrator'];
    }

    private function actorRole(int $uid): string {
        $q=$this->db->prepare('SELECT r.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.is_active=1');
        $q->execute([$uid]);return (string)($q->fetchColumn() ?: '');
    }

    /** Only the currently assigned evaluator may initiate an active-stage change. */
    public function mayReschedule(int $process, string $stage, int $uid): bool {
        if ($process<1 || $uid<1 || !isset($this->labels()[$stage])) return false;
        $q=$this->db->prepare('SELECT hp.current_stage,hp.program_head_interviewer_id,a.status AS application_status FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id WHERE hp.id=?');
        $q->execute([$process]);$hp=$q->fetch(PDO::FETCH_ASSOC);
        if (!$hp || $hp['application_status']!=='active' || $this->stageKey($hp['current_stage'])!==$stage) return false;
        if (Phase2Policy::skipped($this->db,$process,$stage)) return false;
        $appointment=$this->arrangement($process,$stage);
        if (!$appointment || $appointment['arrangement_status']!=='scheduled' || empty($appointment['scheduled_at'])) return false;
        if (!$this->itinerary->invitation($process)) return false;
        if ($stage===self::EXAM_STAGE) {
            return ExamEvaluatorPolicy::canEvaluate($this->db,$process,$uid) && !$this->legacyExamRevisionPending($process);
        }
        $role=$this->actorRole($uid);
        if ($stage==='teaching_demo') {
            // Panel management alone does not confer scheduling authority.
            if (!in_array($role,['Program Head','Academic Head'],true)) return false;
            $q=$this->db->prepare('SELECT id FROM teaching_demos WHERE hiring_process_id=? LIMIT 1');
            $q->execute([$process]);$demo=(int)$q->fetchColumn();
            return $demo>0 && Phase2Policy::assigned($this->db,$demo,$uid)
                && TeachingDemoRescheduleGuard::lockReason($this->db,$process)===null;
        }
        if ($stage==='program_head_initial_interview') {
            return (int)$hp['program_head_interviewer_id']===$uid && Phase2Policy::can($this->db,$uid,'initial_interview');
        }
        return ($this->roles()[$stage]??null)===$role;
    }

    /** Recovery is not a new reschedule: preserve HR's existing notice recovery
     * and the original requester's ability to deliver an already applied change.
     * Outstanding proposals must still satisfy the live stage/assignment policy. */
    public function maySendNotice(array $notice,int $uid): bool {
        $process=(int)($notice['hiring_process_id']??0);
        $stage=(string)($notice['stage']??'');
        $requester=(int)($notice['requested_by']??0);
        $state=(string)($notice['state']??'');
        if (!$process || !$uid || !isset($this->labels()[$stage]) || !in_array($state,['applied','awaiting_confirmation','unclear'],true) || Phase2Policy::skipped($this->db,$process,$stage)) return false;
        if ($state!=='applied' && !$this->mayReschedule($process,$stage,$requester)) return false;
        if ($stage===self::EXAM_STAGE) return ExamEvaluatorPolicy::canEvaluate($this->db,$process,$uid);
        $role=$this->actorRole($uid);
        if ($role==='HR') return true;
        if ($requester!==$uid) return false;
        if ($stage==='teaching_demo') return in_array($role,['Program Head','Academic Head'],true) && Phase2Policy::can($this->db,$uid,'demo_evaluate');
        if ($stage==='program_head_initial_interview') return Phase2Policy::can($this->db,$uid,'initial_interview');
        return ($this->roles()[$stage]??null)===$role;
    }

    public function latest(int $process, ?string $stage=null): ?array {
        $sql='SELECT n.*,r.hiring_process_id,r.stage,r.reason,r.proposed_at,r.requested_by,c.state AS communication_state,c.sent_at,c.last_error FROM recruitment_reschedule_notifications n JOIN recruitment_reschedule_requests r ON r.id=n.request_id LEFT JOIN applicant_communications c ON c.id=n.communication_id WHERE r.hiring_process_id=?';
        $args=[$process];
        if ($stage!==null){$sql.=' AND r.stage=?';$args[]=$stage;}
        $sql.=' ORDER BY n.id DESC LIMIT 1';$q=$this->db->prepare($sql);$q->execute($args);
        return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }

    public static function pendingForStage(PDO $db,int $process,string $stage): bool {
        $q=$db->prepare("SELECT n.plan_json FROM recruitment_reschedule_notifications n JOIN recruitment_reschedule_requests r ON r.id=n.request_id WHERE r.hiring_process_id=? AND n.state IN ('awaiting_confirmation','unclear')");
        $q->execute([$process]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            foreach ((json_decode((string)$json,true)?:[]) as $item) {
                if (($item['stage']??'')===$stage) return true;
            }
        }
        return false;
    }

    private function templateFor(bool $requiresConfirmation): array {
        $purpose=$requiresConfirmation?'stage_reschedule_proposal':'stage_reschedule_notice';
        $tpl=CommunicationTemplatePolicy::active($this->db,$purpose);
        if (!$tpl)throw new RuntimeException('Activate a '.$purpose.' email template in Templates before changing the itinerary.');
        if (!str_contains((string)$tpl['body'],'{{schedule}}')) throw new RuntimeException('The rescheduling template must contain {{schedule}}.');
        $allowed=['applicant_name','position','schedule','venue','reason','stage','old_schedule','new_schedule'];
        foreach ($this->communications->missing((string)$tpl['subject'],(string)$tpl['body']) as $var) {
            if (!in_array($var,$allowed,true))throw new RuntimeException('Unsupported template placeholder {{'.$var.'}}.');
        }
        return $tpl;
    }

    private function activityDate(string $date): string {return date('F j, Y g:i A',strtotime($date));}

    /** Compute the minimal forward shift, preserving 75-minute handoffs and prior evaluations. */
    private function plan(int $process,string $stage,string $date): array {
        $labels=$this->labels();$order=array_keys($labels);$idx=array_search($stage,$order,true);
        $arr=[];
        $inv=$this->itinerary->invitation($process);$resumed=($inv['invitation_purpose']??'')==='recruitment_resumption';
        foreach ($order as $name) {
            if(Phase2Policy::skipped($this->db,$process,$name))continue;
            $row=$this->arrangement($process,$name);
            if (!$row || !$row['scheduled_at']) {
                // Legacy/exceptional later-stage workflows did not require an exam time.
                if ($name===self::EXAM_STAGE && $stage!==self::EXAM_STAGE)continue;
                if (array_search($name,$order,true)<=$idx && (!$resumed || $name===$stage))throw new RuntimeException('Required activity is not allocated. Contact HR.');
                continue;
            }
            $arr[$name]=$row;
        }
        $target=$arr[$stage]??null;
        if (!$target || $target['arrangement_status']!=='scheduled')throw new RuntimeException('Only an active scheduled activity can be changed.');
        if ($date===$target['scheduled_at'])throw new RuntimeException('Choose a different scheduled time.');
        RecruitmentSchedulePolicy::assertValid($date);
        $plan=[];$previous=$date;
        foreach ($order as $i=>$name) {
            if ($i<$idx || !isset($arr[$name]))continue;
            $r=$arr[$name];
            if ($r['arrangement_status']!=='scheduled')throw new RuntimeException('A later completed or cancelled stage cannot be shifted.');
            $new=$name===$stage?$date:$r['scheduled_at'];
            if ($name!==$stage && strtotime($new)<strtotime($previous)+75*60) {
                $new=date('Y-m-d H:i:s',strtotime($previous)+75*60);
            }
            $previous=$new;
            if ($new!==$r['scheduled_at']) {
                $plan[]=['stage'=>$name,'old_at'=>$r['scheduled_at'],'new_at'=>$new,
                    'venue'=>$r['venue']??'','mode'=>$r['arrangement_mode']??'onsite',
                    'meeting_url'=>$r['meeting_url']??''];
            }
        }
        if (!$plan)throw new RuntimeException('No schedule change is necessary.');
        $this->validatePlan($process,$plan,$arr);
        return $plan;
    }

    private function validatePlan(int $process,array $plan,?array $arrangements=null): void {
        $labels=$this->labels();$arrangements=$arrangements??[];
        if (!$arrangements){foreach (array_keys($labels) as $stage)$arrangements[$stage]=$this->arrangement($process,$stage);}
        $proposed=[];foreach ($plan as $item)$proposed[$item['stage']]=$item;
        // Re-check when an applicant accepts a previously proposed new date:
        // evaluations may have begun after the original proposal was sent.
        if (isset($proposed['teaching_demo'])) TeachingDemoRescheduleGuard::assertUnlocked($this->db,$process);
        $last=null;
        foreach (array_keys($labels) as $stage){
            if(Phase2Policy::skipped($this->db,$process,$stage)){if(isset($proposed[$stage]))throw new RuntimeException('A bypassed stage cannot be rescheduled.');continue;}
            $r=$arrangements[$stage]??null;
            if (!$r || empty($r['scheduled_at'])) {
                if (isset($proposed[$stage]))throw new RuntimeException('A proposed activity no longer has a schedule.');
                continue;
            }
            $when=$proposed[$stage]['new_at']??$r['scheduled_at'];
            if (isset($proposed[$stage])) {
                if ($r['arrangement_status']!=='scheduled' || $r['scheduled_at']!==$proposed[$stage]['old_at']) throw new RuntimeException('Itinerary changed since the proposal. Please review before retrying.');
                RecruitmentSchedulePolicy::assertValid($when);
                if ($stage===self::EXAM_STAGE && !ExamEvaluatorPolicy::activeId($this->db,$process))throw new RuntimeException('No active examination evaluator is assigned.');
                $availability = new RecruitmentAvailabilityService($this->db);
                $availability->assertAvailable($when, (string)($r['venue']??''), $stage, $process, (string)($r['arrangement_mode']??'onsite'));
            }
            if ($last && strtotime($when)<strtotime((string)$last)+75*60)throw new RuntimeException('Stage order conflict. A recruitment activity must follow the previous stage.');
            $last=$when;
        }
    }

    private function applyPlan(int $process,array $plan,int $uid,int $requestId): void {
        foreach ($plan as $item){
            if ($item['stage']==='teaching_demo') TeachingDemoRescheduleGuard::assertUnlocked($this->db,$process);
            if ($item['stage']===self::EXAM_STAGE) {
                $q=$this->db->prepare("UPDATE hr_examinations SET scheduled_at=?,updated_by=? WHERE hiring_process_id=? AND approved_at IS NOT NULL AND result IS NULL AND scheduled_at=?");
                $q->execute([$item['new_at'],$uid,$process,$item['old_at']]);
            } else {
                $q=$this->db->prepare("UPDATE hiring_stage_arrangements SET scheduled_at=?,updated_by=? WHERE hiring_process_id=? AND stage=? AND arrangement_status='scheduled' AND scheduled_at=?");
                $q->execute([$item['new_at'],$uid,$process,$item['stage'],$item['old_at']]);
            }
            if ($q->rowCount()!==1)throw new RuntimeException('Stage schedule was modified concurrently. No change was saved.');
            if ($item['stage']==='teaching_demo'){
                $q=$this->db->prepare("UPDATE teaching_demos SET scheduled_at=? WHERE hiring_process_id=? AND status IN ('tentative','scheduled')");
                $q->execute([$item['new_at'],$process]);
                if ($q->rowCount()!==1)throw new RuntimeException('Teaching demonstration is no longer eligible for rescheduling.');
            }
            $q=$this->db->prepare('INSERT INTO recruitment_itinerary_history(hiring_process_id,stage,old_at,new_at,changed_by,request_id) VALUES(?,?,?,?,?,?)');
            $q->execute([$process,$item['stage'],$item['old_at'],$item['new_at'],$uid,$requestId]);
        }
        $q=$this->db->prepare('INSERT INTO workflow_actions(hiring_process_id,performed_by,action,from_stage,to_stage,remarks) VALUES(?,? ,"DIRECT_STAGE_RESCHEDULE",NULL,NULL,?)');
        $q->execute([$process,$uid,'Updated '.count($plan).' itinerary activity/activities from role-authorized request #'.$requestId]);
    }

    public function reschedule(int $process,string $stage,int $uid,string $input,string $reason): array {
        $reason=trim($reason);
        if ($reason==='' || mb_strlen($reason)>2000)throw new RuntimeException('Enter a reason (maximum 2000 characters).');
        if (preg_match('/\{\{[a-z_]+\}\}/i',$reason))throw new RuntimeException('The reason cannot contain email-template placeholders.');
        if (!$this->mayReschedule($process,$stage,$uid))throw new RuntimeException('Your role is not authorized to change this active activity.');
        $when=$this->itinerary->parse($input);
        if (!$this->itinerary->invitation($process))throw new RuntimeException('The applicant must have an accepted original invitation.');
        $this->db->beginTransaction();
        try {
            if ($stage===self::EXAM_STAGE)ExamEvaluatorPolicy::lockAssignments($this->db);
            $q=$this->db->prepare('SELECT id,current_stage FROM hiring_processes WHERE id=? FOR UPDATE');$q->execute([$process]);$hp=$q->fetch(PDO::FETCH_ASSOC);
            if (!$hp || !$this->mayReschedule($process,$stage,$uid))throw new RuntimeException('Stage has already advanced or your access changed.');
            $q=$this->db->prepare("SELECT n.state,c.state communication_state FROM recruitment_reschedule_notifications n JOIN recruitment_reschedule_requests r ON r.id=n.request_id LEFT JOIN applicant_communications c ON c.id=n.communication_id WHERE r.hiring_process_id=? ORDER BY n.id DESC LIMIT 1");
            $q->execute([$process]);$previous=$q->fetch(PDO::FETCH_ASSOC);
            if ($previous && (in_array($previous['state'],['awaiting_confirmation','unclear'],true)
                || ($previous['state']==='applied' && (!$previous['communication_state'] || in_array($previous['communication_state'],['prepared','sending','uncertain'],true))))) {
                throw new RuntimeException('An earlier schedule change still needs an applicant reply or notification review. Resolve it before making another change.');
            }
            $plan=$this->plan($process,$stage,$when);
            $crossDay=false;
            foreach ($plan as $item){if (substr($item['old_at'],0,10)!==substr($item['new_at'],0,10))$crossDay=true;}
            $this->templateFor($crossDay); // Validate before committing the decision.
            $q=$this->db->prepare("INSERT INTO recruitment_reschedule_requests(hiring_process_id,stage,proposed_at,reason,requested_by,status,reviewed_by,reviewed_at) VALUES(?,?,?,?,?, ?,?,?)");
            $q->execute([$process,$stage,$when,$reason,$uid,$crossDay?'pending':'approved',$crossDay?null:$uid,$crossDay?null:date('Y-m-d H:i:s')]);
            $requestId=(int)$this->db->lastInsertId();
            $token=bin2hex(random_bytes(16));
            $q=$this->db->prepare('INSERT INTO recruitment_reschedule_notifications(request_id,plan_json,reply_token,state) VALUES(?,?,?,?)');
            $q->execute([$requestId,json_encode($plan,JSON_THROW_ON_ERROR),$token,$crossDay?'awaiting_confirmation':'applied']);
            if (!$crossDay)$this->applyPlan($process,$plan,$uid,$requestId);
            $this->db->commit();
            return ['request_id'=>$requestId,'confirmation_required'=>$crossDay];
        }catch(Throwable $e){if ($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    private function outgoing(int $request): ?array {
        $q=$this->db->prepare('SELECT id,state FROM applicant_communications WHERE event_key=? LIMIT 1');
        $q->execute(['stage-reschedule-'.$request]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }

    public function sendPending(int $request,int $uid): string {
        $q=$this->db->prepare('SELECT r.*,n.plan_json,n.state,n.reply_token,n.communication_id,a.applicant_id,p.name AS position_name FROM recruitment_reschedule_requests r JOIN recruitment_reschedule_notifications n ON n.request_id=r.id JOIN hiring_processes hp ON hp.id=r.hiring_process_id JOIN applications a ON a.id=hp.application_id JOIN positions p ON p.id=a.position_id WHERE r.id=?');
        $q->execute([$request]);$rec=$q->fetch(PDO::FETCH_ASSOC);
        if (!$rec)throw new RuntimeException('Schedule notification not found.');
        if (!$this->maySendNotice($rec,$uid))throw new RuntimeException('Only an authorized evaluator or HR may send an eligible schedule notification.');
        $existing=$this->outgoing($request);
        if (!$existing){
            $cross=$rec['state']!=='applied';$tpl=$this->templateFor($cross);
            $plan=json_decode((string)$rec['plan_json'],true);
            if (!is_array($plan)||!$plan)throw new RuntimeException('Schedule plan is missing.');
            $labels=$this->labels();$lines=[];
            foreach ($plan as $item){
                $line=$labels[$item['stage']].': '.$this->activityDate($item['old_at']).' -> '.$this->activityDate($item['new_at']);
                $line.=' | '.ucfirst($item['mode']??'onsite');
                if (trim((string)($item['venue']??''))!=='')$line.=' | Venue: '.$item['venue'];
                if (trim((string)($item['meeting_url']??''))!=='')$line.=' | Meeting: '.$item['meeting_url'];
                $lines[]=$line;
            }
            $summary=implode("\n",$lines);
            $venue=$plan[0]['venue']??'';
            $vars=['schedule'=>$summary,'old_schedule'=>$this->activityDate($plan[0]['old_at']),
                'new_schedule'=>$this->activityDate($plan[0]['new_at']),
                'stage'=>$labels[$rec['stage']]??$rec['stage'],'venue'=>$venue,'reason'=>$rec['reason']];
            $subject=strtr((string)$tpl['subject'],array_combine(array_map(static fn($key)=>'{{'.$key.'}}',array_keys($vars)),array_values($vars)));
            $body=strtr((string)$tpl['body'],array_combine(array_map(static fn($key)=>'{{'.$key.'}}',array_keys($vars)),array_values($vars)));
            if ($cross)$body.="\n\nPlease include this reference in your reply: [FHR-".$rec['reply_token'].']';
            try {$cid=$this->communications->prepare(['applicant_id'=>(int)$rec['applicant_id'],'template_id'=>(int)$tpl['id'],
                'event_key'=>'stage-reschedule-'.$request,'subject'=>$subject,'body'=>$body,
                'position'=>(string)$rec['position_name']],$uid);
            }catch(Throwable $e){$found=$this->outgoing($request);if (!$found)throw $e;$cid=(int)$found['id'];}
            $q=$this->db->prepare('UPDATE recruitment_reschedule_notifications SET communication_id=? WHERE request_id=? AND communication_id IS NULL');$q->execute([$cid,$request]);
            $existing=$this->outgoing($request);
        }
        if (!$existing)throw new RuntimeException('Unable to verify the outgoing communication.');
        if ($existing['state']==='sent_to_graph')return 'Outlook has already accepted this rescheduling notification. No duplicate was sent.';
        if ($existing['state']!=='prepared')throw new RuntimeException('Outgoing notice is '.$existing['state'].'. Review Outlook Sent Items before retrying; no duplicate was sent.');
        $this->communications->approveAndSend((int)$existing['id'],$uid);
        return 'Microsoft Graph accepted the '.($rec['state']==='applied'?'schedule-change notice':'new-date proposal').' (delivery is not guaranteed).';
    }

    public function processInbox(): int {
        require_once __DIR__.'/SchedulingReplyService.php';
        $sql="SELECT m.id,m.body_text,m.received_at,n.id AS notice_id,r.stage,c.recipient,n.reply_token FROM outlook_messages m JOIN recruitment_reschedule_notifications n ON m.body_text LIKE CONCAT('%[FHR-',n.reply_token,']%') JOIN recruitment_reschedule_requests r ON r.id=n.request_id JOIN applicant_communications c ON c.id=n.communication_id WHERE n.state IN ('awaiting_confirmation','unclear') AND c.state='sent_to_graph' AND LOWER(m.sender)=LOWER(c.recipient) AND m.received_at>=DATE_SUB(c.sent_at, INTERVAL 14 HOUR) AND NOT EXISTS (SELECT 1 FROM recruitment_reschedule_replies rr WHERE rr.message_id=m.id) ORDER BY m.id LIMIT 100";
        $rows=$this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);$count=0;
        foreach ($rows as $m){
            try {
                $this->db->beginTransaction();
                if ($m['stage']===self::EXAM_STAGE)ExamEvaluatorPolicy::lockAssignments($this->db);
                $q=$this->db->prepare('SELECT n.*,r.hiring_process_id,r.stage,r.requested_by FROM recruitment_reschedule_notifications n JOIN recruitment_reschedule_requests r ON r.id=n.request_id WHERE n.id=? FOR UPDATE');
                $q->execute([$m['notice_id']]);$n=$q->fetch(PDO::FETCH_ASSOC);
                if (!$n || !in_array($n['state'],['awaiting_confirmation','unclear'],true)){$this->db->rollBack();continue;}
                $text=preg_replace('/\[FHR-[a-f0-9]{32}\]/i','',(string)$m['body_text']);
                // HTML-to-text mailbox imports can remove the newline before the
                // quoted original email. Never classify quoted proposal wording.
                $replyOnly=preg_split('/\bOn\s+(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)\b.{0,200}?\bwrote:|-----Original Message-----|\bFrom:\s*[^\r\n]{3,200}/is',(string)$text,2)[0]??(string)$text;
                $classification=(new SchedulingReplyService())->classify($replyOnly);
                $status=match($classification){'accepted'=>'confirmed','alternative_requested'=>'alternative_requested','declined'=>'declined',default=>'unclear'};
                if ($status==='confirmed'){
                    $this->db->exec('SAVEPOINT stage_reschedule_apply');
                    $lock=$this->db->prepare('SELECT current_stage FROM hiring_processes WHERE id=? FOR UPDATE');$lock->execute([$n['hiring_process_id']]);$hp=$lock->fetch(PDO::FETCH_ASSOC);
                    $plan=json_decode((string)$n['plan_json'],true);
                    try {
                        if (!$hp || !is_array($plan)||!$plan)throw new RuntimeException('The hiring process is no longer available.');
                        if (!$this->mayReschedule((int)$n['hiring_process_id'],$n['stage'],(int)$n['requested_by'])) throw new RuntimeException('The proposal no longer matches the active stage or authorized evaluator.');
                        $this->validatePlan((int)$n['hiring_process_id'],$plan);
                        $this->applyPlan((int)$n['hiring_process_id'],$plan,(int)$n['requested_by'],(int)$n['request_id']);
                        $q=$this->db->prepare("UPDATE recruitment_reschedule_requests SET status='approved',reviewed_at=NOW() WHERE id=? AND status='pending'");$q->execute([$n['request_id']]);
                        $this->db->exec('RELEASE SAVEPOINT stage_reschedule_apply');
                    }catch(Throwable $e){
                        // Applying multiple downstream stages must be all-or-nothing.
                        $this->db->exec('ROLLBACK TO SAVEPOINT stage_reschedule_apply');
                        $this->db->exec('RELEASE SAVEPOINT stage_reschedule_apply');
                        $status='conflict';error_log('Reschedule acceptance requires review: '.$e->getMessage());
                    }
                }
                if (in_array($status,['declined','alternative_requested','conflict'],true)){
                    $q=$this->db->prepare("UPDATE recruitment_reschedule_requests SET status='rejected',reviewed_at=NOW() WHERE id=? AND status='pending'");$q->execute([$n['request_id']]);
                }
                $q=$this->db->prepare('INSERT IGNORE INTO recruitment_reschedule_replies(notification_id,message_id,interpretation,received_at,excerpt) VALUES(?,?,?,?,?)');
                $q->execute([$n['id'],$m['id'],$classification,$m['received_at'],mb_substr(trim($text),0,1000)]);
                if ($q->rowCount()!==1){$this->db->rollBack();continue;}
                $q=$this->db->prepare('UPDATE recruitment_reschedule_notifications SET state=?,last_reply_message_id=?,reply_excerpt=?,updated_at=NOW() WHERE id=?');
                $q->execute([$status,$m['id'],mb_substr(trim($text),0,1000),$n['id']]);
                $this->db->commit();$count++;
            }catch(Throwable $e){if ($this->db->inTransaction())$this->db->rollBack();error_log('Reschedule reply processing #'.$m['id'].': '.$e->getMessage());}
        }
        return $count;
    }
}
