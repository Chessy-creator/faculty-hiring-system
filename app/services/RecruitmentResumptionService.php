<?php
require_once __DIR__.'/RecruitmentAvailabilityService.php';
require_once __DIR__.'/NotificationService.php';
/** Pending Resumption is a scheduling state, not an evaluation or a new application. */
final class RecruitmentResumptionService {
    public const STAGES=['hr_processing'=>'Faculty Examination','teaching_demo'=>'Teaching Demonstration','program_head_initial_interview'=>'Program Head Interview','academic_head_interview'=>'Academic Head Interview','school_administration_interview'=>'School Administrator Interview'];
    public static function resumeStage(PDO $db,int $process): string {
        $q=$db->prepare("SELECT from_stage FROM workflow_actions WHERE hiring_process_id=? AND action='APPLICANT_MARKED_DORMANT' ORDER BY id DESC LIMIT 1");$q->execute([$process]);
        $stage=(string)$q->fetchColumn();
        $stage=['program_head_review'=>'teaching_demo','academic_head_review'=>'academic_head_interview','admin_review'=>'school_administration_interview'][$stage]??$stage;
        if(!isset(self::STAGES[$stage]))throw new RuntimeException('No valid suspended stage is recorded. Review the historical workflow before reactivation.');
        return $stage;
    }
    public static function remaining(PDO $db,int $process): array {
        $stage=self::resumeStage($db,$process);$keys=array_keys(self::STAGES);
        $out=[];foreach(array_slice($keys,array_search($stage,$keys,true)) as $key){if(!Phase2Policy::skipped($db,$process,$key))$out[$key]=self::STAGES[$key];}
        if(!$out||array_key_first($out)!==$stage)throw new RuntimeException('Suspended stage is bypassed or invalid. Review the workflow history.');
        return $out;
    }
    public static function state(PDO $db,int $process,bool $lock=false): array {
        $q=$db->prepare('SELECT hp.*,a.status application_status,a.applicant_id,ap.email,ap.first_name,ap.last_name,p.name position_name FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id JOIN applicants ap ON ap.id=a.applicant_id JOIN positions p ON p.id=a.position_id WHERE hp.id=?'.($lock?' FOR UPDATE':''));$q->execute([$process]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||$row['current_stage']!=='pending_resumption'||$row['application_status']!=='active')throw new RuntimeException('Applicant is not awaiting resumption.');return $row;
    }
    public static function cycle(PDO $db,int $process): int {
        $q=$db->prepare("SELECT id FROM workflow_actions WHERE hiring_process_id=? AND action='HIRING_RESUMPTION_REQUESTED' ORDER BY id DESC LIMIT 1");$q->execute([$process]);$id=(int)$q->fetchColumn();if(!$id)throw new RuntimeException('No current resumption event exists.');return $id;
    }
    public static function latest(PDO $db,int $process): ?array {
        $prefix='resumption-'.$process.'-'.self::cycle($db,$process).'-';
        $q=$db->prepare("SELECT i.*,c.state communication_state,c.purpose,c.approved_by,c.created_by FROM recruitment_invitation_confirmations i JOIN applicant_communications c ON c.id=i.communication_id WHERE i.hiring_process_id=? AND c.purpose='recruitment_resumption' AND c.event_key LIKE ? ORDER BY i.id DESC LIMIT 1");$q->execute([$process,$prefix.'%']);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    /** Plan every remaining slot before changing anything. First slot must match the accepted reporting time. */
    public static function plan(PDO $db,int $process,string $when,string $venue): array {
        $remaining=self::remaining($db,$process);if(isset($remaining['hr_processing'])&&!ExamEvaluatorPolicy::activeId($db,$process))throw new RuntimeException('No active Faculty Examination evaluator is assigned. Review the IT Program Head account.');$cursor=RecruitmentSchedulePolicy::parse($when);$day=$cursor->format('Y-m-d');$available=new RecruitmentAvailabilityService($db);$plan=[];
        foreach($remaining as $stage=>$label){
            $resource=$stage==='hr_processing'?'hr_examination':$stage;$first=!$plan;$found=false;
            while($cursor->format('Y-m-d')===$day && $cursor->format('H:i')<='17:00'){
                $at=$cursor->format('Y-m-d H:i:s');
                try{$available->assertAvailable($at,$venue,$resource,$process);$found=true;break;}catch(RuntimeException $e){if($first)throw $e;}
                $cursor=$cursor->modify('+15 minutes');
            }
            if(!$found)throw new RuntimeException('Not all remaining activities fit on that day. Choose an earlier or different reporting time.');
            $plan[$stage]=$at;$cursor=$cursor->modify('+75 minutes');
        }
        return $plan;
    }
    /** Use the accepted invitation to reopen only unfinished appointments. Caller owns transaction. */
    public static function confirm(PDO $db,array $inv): array {
        $process=(int)$inv['hiring_process_id'];$hp=self::state($db,$process,true);$resume=self::resumeStage($db,$process);
        $latest=self::latest($db,$process);if(!$latest||(int)$latest['id']!==(int)$inv['id'])throw new RuntimeException('A newer resumption invitation exists.');
        $owner=(int)($latest['approved_by']?:$latest['created_by']);if(!$owner)throw new RuntimeException('No scheduling owner is recorded.');
        $venue=(string)$inv['proposed_venue'];$plan=self::plan($db,$process,(string)$inv['proposed_exam_at'],$venue);
        // Validate all targets before writes, protecting completed evidence even if old data is inconsistent.
        foreach($plan as $stage=>$when){
            if($stage==='hr_processing'){
                $q=$db->prepare('SELECT result,approved_at FROM hr_examinations WHERE hiring_process_id=? FOR UPDATE');$q->execute([$process]);$x=$q->fetch(PDO::FETCH_ASSOC);
                if(!$x||$x['result']!==null||!$x['approved_at'])throw new RuntimeException('The examination record is completed or missing. Review the suspended stage.');
            }else{
                $q=$db->prepare('SELECT arrangement_status FROM hiring_stage_arrangements WHERE hiring_process_id=? AND stage=? FOR UPDATE');$q->execute([$process,$stage]);if($q->fetchColumn()==='completed')throw new RuntimeException('A remaining stage is already completed. Review the workflow history.');
                if($stage==='teaching_demo'){$q=$db->prepare('SELECT status FROM teaching_demos WHERE hiring_process_id=? FOR UPDATE');$q->execute([$process]);if($q->fetchColumn()==='completed')throw new RuntimeException('The demonstration is already completed. Review the workflow history.');}
                else {$q=$db->prepare('SELECT COUNT(*) FROM interview_ratings WHERE hiring_process_id=? AND stage=?');$q->execute([$process,$stage]);if($q->fetchColumn())throw new RuntimeException('A remaining interview already has a result. Review the workflow history.');}
            }
        }
        foreach($plan as $stage=>$when){
            if($stage==='hr_processing'){
                $db->prepare('UPDATE hr_examinations SET scheduled_at=?,venue=?,updated_by=? WHERE hiring_process_id=? AND result IS NULL')->execute([$when,$venue,$owner,$process]);
                continue;
            }
            $q=$db->prepare('SELECT scheduled_at FROM hiring_stage_arrangements WHERE hiring_process_id=? AND stage=?');$q->execute([$process,$stage]);$old=$q->fetchColumn()?:null;
            $db->prepare("INSERT INTO hiring_stage_arrangements(hiring_process_id,stage,arrangement_mode,scheduled_at,venue,instructions,arrangement_status,updated_by) VALUES(?,?,'onsite',?,?,'Automatically allocated from applicant-confirmed one-day itinerary (resumption); subject to evaluation progression.','scheduled',?) ON DUPLICATE KEY UPDATE scheduled_at=VALUES(scheduled_at),venue=VALUES(venue),arrangement_mode='onsite',meeting_url=NULL,recording_url=NULL,instructions=VALUES(instructions),arrangement_status='scheduled',updated_by=VALUES(updated_by)")->execute([$process,$stage,$when,$venue,$owner]);
            $db->prepare('INSERT INTO recruitment_itinerary_history(hiring_process_id,stage,old_at,new_at,changed_by) VALUES(?,?,?,?,?)')->execute([$process,$stage,$old,$when,$owner]);
            if($stage==='teaching_demo'){
                $status=$resume==='teaching_demo'?'scheduled':'tentative';
                $db->prepare("INSERT INTO teaching_demos(hiring_process_id,scheduled_at,status,created_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE scheduled_at=VALUES(scheduled_at),status=VALUES(status)")->execute([$process,$when,$status,$owner]);
            }
        }
        $db->prepare('UPDATE hiring_processes SET current_stage=?,completed_at=NULL WHERE id=?')->execute([$resume,$process]);
        $db->prepare("INSERT INTO workflow_actions(hiring_process_id,performed_by,action,from_stage,to_stage,remarks) VALUES(?,?,'HIRING_RESUMED','pending_resumption',?,?)")->execute([$process,$owner,$resume,'Applicant confirmed invitation #'.$inv['id'].'. Remaining itinerary: '.json_encode($plan)]);
        $action=(int)$db->lastInsertId();
        return ['process'=>$hp,'stage'=>$resume,'action'=>$action,'owner'=>$owner];
    }
    public static function notify(PDO $db,array $result): void {
        $p=$result['process'];$stage=$result['stage'];$id=(int)$p['id'];$action=$result['action'];$n=new NotificationService($db);
        $title='Recruitment Resumed';$message='The applicant confirmed a new itinerary and will resume at '.self::STAGES[$stage].'.';
        $url=BASE_URL.'/modules/module5-workflow/hiring-process.php?stage='.$stage;
        $n->notifyRole('HR',$p,$action,'HIRING_RESUMED',$title,$message,$url);
        $role=match($stage){'hr_processing','teaching_demo','program_head_initial_interview'=>'Program Head','academic_head_interview'=>'Academic Head',default=>'School Administrator'};
        if($stage==='hr_processing')$n->notifyUsers([ExamEvaluatorPolicy::activeId($db,$id)],$p,$action,'HIRING_RESUMED',$title,$message,$url);
        elseif($stage==='program_head_initial_interview'&&!empty($p['program_head_interviewer_id']))$n->notifyUsers([(int)$p['program_head_interviewer_id']],$p,$action,'HIRING_RESUMED',$title,$message,$url);
        elseif($stage==='teaching_demo'){
            $q=$db->prepare('SELECT id FROM teaching_demos WHERE hiring_process_id=?');$q->execute([$id]);$demo=(int)$q->fetchColumn();
            $n->notifyUsers(array_map('intval',array_column(Phase2Policy::members($db,$demo),'id')),$p,$action,'HIRING_RESUMED',$title,$message,$url);
            $n->notifyRole('Academic Head',$p,$action,'HIRING_RESUMED',$title,$message,$url);
        }else $n->notifyRole($role,$p,$action,'HIRING_RESUMED',$title,$message,$url);
    }
}
