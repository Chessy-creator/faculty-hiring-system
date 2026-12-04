<?php
require_once __DIR__.'/Phase2Policy.php';
require_once __DIR__.'/ExamEvaluatorPolicy.php';
require_once __DIR__.'/RecruitmentSchedulePolicy.php';
/** Checks actual scheduled resources (room + shared evaluator), not the previous booking date. */
final class RecruitmentAvailabilityService {
    private PDO $db;
    private array $interviewerCache=[];
    private array $demoMemberCache=[];
    private array $examEvaluatorCache=[];
    public function __construct(PDO $db) {$this->db = $db;}

    /** Check a time against appointments for other applicants. No personal data is returned. */
    public function assertAvailable(string $at, string $venue, string $stage = 'hr_examination', int $process = 0, string $mode = 'onsite'): void {
        RecruitmentSchedulePolicy::assertValid($at);
        $dt = RecruitmentSchedulePolicy::parse($at);
        $at = $dt->format('Y-m-d H:i:s');
        $from = $dt->modify('-60 minutes')->format('Y-m-d H:i:s');
        $to = $dt->modify('+60 minutes')->format('Y-m-d H:i:s');
        $rows = $this->bookings($from, $to, $process);
        foreach ($rows as $booking) {
            if ($this->conflicts($stage, trim($venue), $mode, $process, $booking)) {
                throw new RuntimeException('That time slot is already occupied by a recruitment activity or required evaluator. Choose another available time.');
            }
        }
    }

    public function slots(string $day, string $venue, string $stage, int $process = 0, string $mode = 'onsite'): array {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('Asia/Manila'));
        if (!$date || $date->format('Y-m-d') !== $day) throw new RuntimeException('Invalid calendar date.');
        $rows = $this->bookings($date->modify('-1 day')->format('Y-m-d H:i:s'), $date->modify('+2 days')->format('Y-m-d H:i:s'), $process);
        return $this->slotsWithBookings($date, $venue, $stage, $process, $mode, $rows);
    }

    /** One query for a month's appointments; mark a day full only when no times remain. */
    public function month(string $ym, string $venue, string $stage, int $process = 0, string $mode = 'onsite'): array {
        $first=DateTimeImmutable::createFromFormat('!Y-m',$ym,new DateTimeZone('Asia/Manila'));
        if (!$first || $first->format('Y-m')!==$ym)throw new RuntimeException('Invalid calendar month.');
        $next=$first->modify('+1 month');
        $rows=$this->bookings($first->modify('-1 day')->format('Y-m-d H:i:s'),$next->modify('+1 day')->format('Y-m-d H:i:s'),$process);
        $full=[];
        for ($day=$first; $day<$next; $day=$day->modify('+1 day')) {
            $slots=$this->slotsWithBookings($day,$venue,$stage,$process,$mode,$rows);
            $full[$day->format('Y-m-d')] = !in_array(true,array_column($slots,'available'),true);
        }
        return $full;
    }

    private function slotsWithBookings(DateTimeImmutable $date, string $venue, string $stage, int $process, string $mode, array $rows): array {
        $slots=[];
        $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Manila'));
        for ($minutes=6*60; $minutes<=17*60; $minutes+=15) {
            $at=$date->modify('+'.$minutes.' minutes');
            $blocked=$at<=$now;
            if (!$blocked) foreach ($rows as $booking) {
                if (abs(strtotime($booking['scheduled_at'])-$at->getTimestamp())<3600 && $this->conflicts($stage,trim($venue),$mode,$process,$booking)) {$blocked=true;break;}
            }
            $slots[]=['time'=>$at->format('H:i'),'available'=>!$blocked];
        }
        return $slots;
    }

    private function bookings(string $from, string $to, int $process): array {
        $q = $this->db->prepare("SELECT x.hiring_process_id process_id, x.scheduled_at, x.venue, 'hr_examination' stage, 'onsite' arrangement_mode, hp.program_head_interviewer_id FROM hr_examinations x JOIN hiring_processes hp ON hp.id=x.hiring_process_id WHERE x.hiring_process_id<>? AND hp.current_stage='hr_processing' AND x.result IS NULL AND x.scheduled_at>? AND x.scheduled_at<? UNION ALL SELECT a.hiring_process_id, a.scheduled_at, a.venue, a.stage, a.arrangement_mode, hp.program_head_interviewer_id FROM hiring_stage_arrangements a JOIN hiring_processes hp ON hp.id=a.hiring_process_id WHERE a.hiring_process_id<>? AND a.arrangement_status='scheduled' AND a.scheduled_at>? AND a.scheduled_at<?");
        $q->execute([$process,$from,$to,$process,$from,$to]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Actual evaluator overlap; default/unknown interview and demo assignments are treated conservatively. */
    private function examSharesResource(string $stage,int $process,int $uid): bool {
        if (!$uid) return false;
        if ($stage==='hr_examination') { $other=$this->examEvaluator($process);return !$other || $other===$uid; }
        if ($stage==='program_head_initial_interview') {
            if (!array_key_exists($process,$this->interviewerCache)) {
                $q=$this->db->prepare('SELECT program_head_interviewer_id FROM hiring_processes WHERE id=?');$q->execute([$process]);$this->interviewerCache[$process]=(int)$q->fetchColumn();
            }
            return !$this->interviewerCache[$process] || $this->interviewerCache[$process]===$uid;
        }
        if ($stage==='teaching_demo') {
            if (!array_key_exists($process,$this->demoMemberCache)) {
                $q=$this->db->prepare('SELECT id FROM teaching_demos WHERE hiring_process_id=?');$q->execute([$process]);$demo=(int)$q->fetchColumn();
                $this->demoMemberCache[$process]=$demo?array_map('intval',array_column(Phase2Policy::members($this->db,$demo),'id')):null;
            }
            $members=$this->demoMemberCache[$process];
            return $members===null || in_array($uid,$members,true);
        }
        return false;
    }
    private function examEvaluator(int $process): int {
        if(!array_key_exists($process,$this->examEvaluatorCache))$this->examEvaluatorCache[$process]=ExamEvaluatorPolicy::activeId($this->db,$process);
        return $this->examEvaluatorCache[$process];
    }
    /** Review one applicant's existing examination without changing its time. */
    public function examEvaluatorConflicts(int $process): array {
        $uid=$this->examEvaluator($process);if(!$uid)return [];
        $q=$this->db->prepare("SELECT x.scheduled_at FROM hr_examinations x JOIN hiring_processes hp ON hp.id=x.hiring_process_id WHERE hp.id=? AND hp.current_stage='hr_processing' AND x.result IS NULL");$q->execute([$process]);$at=$q->fetchColumn();if(!$at)return [];
        $dt=RecruitmentSchedulePolicy::parse($at);if($dt->modify('+60 minutes')->getTimestamp()<=time())return [];
        $conflicts=[];
        foreach($this->bookings($dt->modify('-60 minutes')->format('Y-m-d H:i:s'),$dt->modify('+60 minutes')->format('Y-m-d H:i:s'),$process) as $booking){
            if($this->examSharesResource((string)$booking['stage'],(int)$booking['process_id'],$uid))$conflicts[]=['process_id'=>$process,'scheduled_at'=>$at,'other_process'=>(int)$booking['process_id'],'other_stage'=>$booking['stage'],'other_at'=>$booking['scheduled_at']];
        }
        return $conflicts;
    }
    private function conflicts(string $stage, string $venue, string $mode, int $process, array $booking): bool {
        $otherStage = (string)$booking['stage'];
        $otherMode = (string)$booking['arrangement_mode'];
        $otherVenue = trim((string)$booking['venue']);
        if ($stage==='hr_examination' || $otherStage==='hr_examination') {
            $examProcess=$stage==='hr_examination'?$process:(int)$booking['process_id'];
            $uid=$this->examEvaluator($examProcess);
            $checkStage=$stage==='hr_examination'?$otherStage:$stage;
            $checkProcess=$stage==='hr_examination'?(int)$booking['process_id']:$process;
            if (!$uid && in_array($checkStage,['hr_examination','teaching_demo','program_head_initial_interview'],true))return true;
            if ($this->examSharesResource($checkStage,$checkProcess,$uid)) return true;
        }
        // A room cannot host two simultaneous onsite/hybrid appointments.
        if ($venue!=='' && $otherVenue!=='' && $mode!=='virtual' && $otherMode!=='virtual' && strcasecmp($venue,$otherVenue)===0) return true;
        // The three-PH demonstration panel and the single AH/SA evaluator
        // cannot attend two interviews/demonstrations at the same time.
        if ($stage === $otherStage && in_array($stage,['teaching_demo','academic_head_interview','school_administration_interview'],true)) return true;
        // PH interviews are allocated to an individual interviewer when known.
        if ($stage==='program_head_initial_interview' && $otherStage===$stage) {
            if (!array_key_exists($process,$this->interviewerCache)) {
                $q=$this->db->prepare('SELECT program_head_interviewer_id FROM hiring_processes WHERE id=?');$q->execute([$process]);
                $this->interviewerCache[$process]=(int)$q->fetchColumn();
            }
            $assigned=$this->interviewerCache[$process];$other=(int)$booking['program_head_interviewer_id'];
            return !$assigned || !$other || $assigned===$other;
        }
        // Academic Heads may now serve on demo panels or substitute in initial interviews.
        if (($stage==='academic_head_interview' && in_array($otherStage,['teaching_demo','program_head_initial_interview'],true)) || ($otherStage==='academic_head_interview' && in_array($stage,['teaching_demo','program_head_initial_interview'],true))) {
            $otherProcess=(int)$booking['process_id'];
            $candidateProcess=$stage==='academic_head_interview'?$otherProcess:$process;
            $candidateStage=$stage==='academic_head_interview'?$otherStage:$stage;
            if ($candidateStage==='teaching_demo') {
                $q=$this->db->prepare('SELECT td.id FROM teaching_demos td WHERE td.hiring_process_id=?');$q->execute([$candidateProcess]);$demo=(int)$q->fetchColumn();
                if($demo)foreach(Phase2Policy::members($this->db,$demo) as $person)if($person['role_name']==='Academic Head')return true;
            } else {
                $q=$this->db->prepare('SELECT program_head_interviewer_id FROM hiring_processes WHERE id=?');$q->execute([$candidateProcess]);$interviewer=(int)$q->fetchColumn();if($interviewer&&Phase2Policy::role($this->db,$interviewer)==='Academic Head')return true;
            }
        }
        // The teaching panel may include the PH who interviews a candidate;
        // without stored individual panel assignments, block overlaps conservatively.
        if (($stage==='teaching_demo' && $otherStage==='program_head_initial_interview') || ($stage==='program_head_initial_interview' && $otherStage==='teaching_demo')) return true;
        return false;
    }
}
