<?php
class VirtualArrangement {
    private PDO $db;
    public function __construct(PDO $db) {$this->db=$db;}
    public function get(int $processId, string $stage): ?array {
        $q=$this->db->prepare('SELECT * FROM hiring_stage_arrangements WHERE hiring_process_id=? AND stage=?');
        $q->execute([$processId,$stage]);
        $record=$q->fetch(PDO::FETCH_ASSOC) ?: null;
        // Evaluation pages use this record to enforce scheduled-time access.
        // A proposed new date must not allow evaluation against the old time.
        if ($record) {
            require_once __DIR__.'/../services/StageRescheduleAutomationService.php';
            if (StageRescheduleAutomationService::pendingForStage($this->db,$processId,$stage)) {
                $record['scheduled_at']=null;
            }
        }
        return $record;
    }
    public function save(int $processId,string $stage,array $input,int $userId): void {
        $ownsTransaction=!$this->db->inTransaction();
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
        $gate=$this->db->prepare('SELECT hp.current_stage,a.status FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id WHERE hp.id=? FOR UPDATE');
        $gate->execute([$processId]);$state=$gate->fetch(PDO::FETCH_ASSOC);
        if (!$state || $state['status']!=='active' || in_array($state['current_stage'],['approved','denied','pull','dormant'],true)) throw new InvalidArgumentException('Closed hiring attempts cannot be rescheduled.');
        $check=$this->db->prepare("SELECT COUNT(*) FROM recruitment_invitation_confirmations WHERE hiring_process_id=? AND status='confirmed'");$check->execute([$processId]);if($check->fetchColumn()) throw new InvalidArgumentException('Confirmed itinerary is managed only by HR.');
        $allowed=['teaching_demo','program_head_initial_interview','academic_head_interview','school_administration_interview'];
        if(!in_array($stage,$allowed,true)) throw new InvalidArgumentException('Invalid hiring stage.');
        $mode=$input['arrangement_mode']??'';
        if(!in_array($mode,['onsite','virtual','hybrid'],true)) throw new InvalidArgumentException('Invalid arrangement.');
        $meeting=trim($input['meeting_url']??'');$recording=trim($input['recording_url']??'');
        foreach([$meeting,$recording] as $url) if($url && (!filter_var($url,FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($url,PHP_URL_SCHEME)??''),['https'],true))) throw new InvalidArgumentException('Links must use valid HTTPS URLs.');
        if($mode==='onsite' && $meeting!=='') throw new InvalidArgumentException('On-site arrangements cannot contain a meeting URL.');
        if($mode!=='onsite' && !$meeting) throw new InvalidArgumentException('A meeting URL is required for virtual or hybrid arrangements.');
        if($stage!=='teaching_demo' && $recording!=='') throw new InvalidArgumentException('Recording links are only supported for teaching demonstrations.');
        $date=trim($input['scheduled_at']??'');
        if($date!=='') { $dt=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$date);if(!$dt || $dt->format('Y-m-d\TH:i')!==$date) throw new InvalidArgumentException('Invalid schedule date/time.');$date=$dt->format('Y-m-d H:i:s');}else $date=null;
        $status=$input['arrangement_status']??'scheduled';
        if(!in_array($status,['scheduled','completed','cancelled'],true)) throw new InvalidArgumentException('Invalid status.');
        $q=$this->db->prepare('INSERT INTO hiring_stage_arrangements (hiring_process_id,stage,arrangement_mode,scheduled_at,venue,meeting_url,recording_url,instructions,arrangement_status,updated_by) VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE arrangement_mode=VALUES(arrangement_mode),scheduled_at=VALUES(scheduled_at),venue=VALUES(venue),meeting_url=VALUES(meeting_url),recording_url=VALUES(recording_url),instructions=VALUES(instructions),arrangement_status=VALUES(arrangement_status),updated_by=VALUES(updated_by)');
        $q->execute([$processId,$stage,$mode,$date,trim($input['venue']??''),$meeting?:null,$recording?:null,trim($input['arrangement_instructions']??''),$status,$userId]);
        if ($ownsTransaction) $this->db->commit();
        } catch (Throwable $e) { if ($ownsTransaction && $this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }
}
