<?php
/** Shared, capacity-limited invitation scoped to one teaching demonstration. */
final class GuestDemoPanel {
    public const MAX_GUESTS = 3;
    public static function slots(PDO $db,int $demoId): array {
        $q=$db->prepare('SELECT g.id,g.demo_id,g.created_by,l.token,l.expires_at,(l.expires_at<=?) AS is_expired,e.id AS evaluation_id,e.guest_evaluator_name FROM demo_guest_slots g JOIN demo_guest_links l ON l.demo_id=g.demo_id LEFT JOIN evaluations e ON e.guest_slot_id=g.id WHERE g.demo_id=? ORDER BY g.id');
        $q->execute([date('Y-m-d H:i:s'),$demoId]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function lookup(PDO $db,string $token): ?array {
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$token))return null;
        $q=$db->prepare("SELECT g.id,g.demo_id,g.created_by,td.hiring_process_id,td.scheduled_at FROM demo_guest_links l JOIN demo_guest_slots g ON g.demo_id=l.demo_id JOIN teaching_demos td ON td.id=g.demo_id JOIN hiring_processes hp ON hp.id=td.hiring_process_id JOIN applications a ON a.id=hp.application_id LEFT JOIN evaluations e ON e.guest_slot_id=g.id WHERE l.token=? AND l.expires_at>? AND e.id IS NULL AND td.status='scheduled' AND hp.current_stage='teaching_demo' AND a.status='active' ORDER BY g.id LIMIT 1");
        $q->execute([$token,date('Y-m-d H:i:s')]);return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    public static function validateName(string $name): string {
        $name=trim(preg_replace('/\s+/u',' ',$name) ?? '');
        if(!preg_match("/\A[\p{L}\p{M}][\p{L}\p{M} .’'\-]{1,189}\z/u",$name) || !preg_match('/\p{L}.* +\p{L}/u',$name))throw new RuntimeException('Enter your full name using letters, spaces, and normal name punctuation.');
        return $name;
    }
    public static function assertUnusedName(PDO $db,int $demoId,string $name): void {
        $q=$db->prepare('SELECT 1 FROM evaluations WHERE teaching_demo_id=? AND guest_evaluator_name=? LIMIT 1');
        $q->execute([$demoId,$name]);
        if($q->fetchColumn())throw new RuntimeException('An evaluation has already been submitted under this name. Contact the panel manager if you need assistance.');
    }
    /** Bind confirmed identity to this browser session and invitation, without reserving a slot. */
    public static function nameProof(string $token,string $name,string $sessionSecret): string {
        return hash_hmac('sha256',"guest-demo-name\0".$token."\0".$name,$sessionSecret);
    }
    /** Called inside the locked hiring-process transaction. Preserve every completed slot. */
    public static function save(PDO $db,int $demoId,int $uid,int $count,bool $renew): void {
        $rows=self::slots($db,$demoId);
        $completed=array_values(array_filter($rows,static fn($r)=>!empty($r['evaluation_id'])));
        $pending=array_values(array_filter($rows,static fn($r)=>empty($r['evaluation_id'])));
        if($count<count($completed))throw new RuntimeException('Submitted guest evaluations cannot be removed from the panel.');
        if($count>max(self::MAX_GUESTS,count($completed)))throw new RuntimeException('A maximum of 3 guest evaluators is allowed.');
        $needed=$count-count($completed);
        if($count===0){
            // No submitted guests remain, so removing the invitation also removes unused slots.
            $db->prepare('DELETE FROM demo_guest_links WHERE demo_id=?')->execute([$demoId]);return;
        }
        if(!$rows || ($needed>0 && ($renew || !$pending || (bool)$rows[0]['is_expired']))){
            $q=$db->prepare('SELECT scheduled_at FROM teaching_demos WHERE id=?');$q->execute([$demoId]);
            $scheduledAt=strtotime((string)$q->fetchColumn());
            $expiry=date('Y-m-d H:i:s',max(time(),$scheduledAt?:0)+7*86400);
            $db->prepare('INSERT INTO demo_guest_links(demo_id,token,expires_at,created_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE token=VALUES(token),expires_at=VALUES(expires_at),created_by=VALUES(created_by)')->execute([$demoId,bin2hex(random_bytes(32)),$expiry,$uid]);
        }
        $delete=$db->prepare('DELETE FROM demo_guest_slots WHERE id=? AND demo_id=?');
        foreach(array_slice($pending,$needed) as $row)$delete->execute([(int)$row['id'],$demoId]);
        $insert=$db->prepare('INSERT INTO demo_guest_slots(demo_id,created_by) VALUES(?,?)');
        for($i=count($pending);$i<$needed;$i++)$insert->execute([$demoId,$uid]);
    }
    public static function url(string $token): string {return BASE_URL.'/guest-access/teaching-demo.php#'.$token;}
}
