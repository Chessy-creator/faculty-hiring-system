<?php
/** Recruitment capabilities are role-bounded and evaluated from live account data. */
final class Phase2Policy {
    public const CAPS = ['demo_evaluate'=>'Evaluate teaching demo','initial_interview'=>'Conduct initial interview','manage_panel'=>'Manage demo panel / initial interviewer','bypass'=>'Bypass demo / initial interview','manage_tools'=>'Manage evaluation tools'];
    public const DEFAULTS = [
        'Program Head'=>['demo_evaluate'=>true,'initial_interview'=>true],
        'Academic Head'=>['demo_evaluate'=>true,'initial_interview'=>false,'manage_panel'=>true,'bypass'=>true,'manage_tools'=>true],
        'Seasoned Faculty'=>['demo_evaluate'=>false],
        'HR'=>['manage_panel'=>true],
    ];
    public const EDITABLE = ['Program Head'=>['demo_evaluate','initial_interview','manage_panel'], 'Academic Head'=>['demo_evaluate','initial_interview','manage_panel','bypass','manage_tools'], 'Seasoned Faculty'=>['demo_evaluate'], 'HR'=>['manage_panel']];
    public static function role(PDO $db,int $uid): string {
        $q=$db->prepare('SELECT r.name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.is_active=1');$q->execute([$uid]);return (string)$q->fetchColumn();
    }
    public static function can(PDO $db,int $uid,string $cap): bool {
        $role=self::role($db,$uid);if(!in_array($cap,self::EDITABLE[$role]??[],true))return false;
        $q=$db->prepare('SELECT allowed FROM phase2_permissions WHERE user_id=? AND role_name=? AND capability=?');$q->execute([$uid,$role,$cap]);$v=$q->fetchColumn();return $v===false ? (self::DEFAULTS[$role][$cap]??false) : (bool)$v;
    }
    public static function eligible(PDO $db,string $cap): array {
        $rows=$db->query('SELECT u.id,u.first_name,u.last_name,u.email,r.name role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 ORDER BY EXISTS(SELECT 1 FROM departments d WHERE d.program_head_user_id=u.id) DESC,u.id')->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows,fn($r)=>self::can($db,(int)$r['id'],$cap)));
    }
    public static function count(PDO $db,int $demo): int {
        $q=$db->prepare('SELECT required_count FROM phase2_demo_panels WHERE demo_id=?');$q->execute([$demo]);return (int)($q->fetchColumn()?:3);
    }
    public static function members(PDO $db,int $demo): array {
        $q=$db->prepare('SELECT u.id,u.first_name,u.last_name,u.email,r.name role_name FROM phase2_demo_members m JOIN users u ON u.id=m.user_id JOIN roles r ON r.id=u.role_id WHERE m.demo_id=? ORDER BY u.id');$q->execute([$demo]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if($rows)return $rows;
        $q=$db->prepare('SELECT 1 FROM phase2_demo_panels WHERE demo_id=?');$q->execute([$demo]);if($q->fetchColumn())return [];
        // Legacy/default panel: preserve submitted identities, then fill three slots with PHs.
        $q=$db->prepare('SELECT DISTINCT u.id,u.first_name,u.last_name,u.email,r.name role_name FROM evaluations e JOIN users u ON u.id=e.evaluator_id JOIN roles r ON r.id=u.role_id WHERE e.teaching_demo_id=? ORDER BY u.id');$q->execute([$demo]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $ids=array_map('intval',array_column($rows,'id'));
        foreach(self::eligible($db,'demo_evaluate') as $r){if(count($rows)>=3)break;if($r['role_name']==='Program Head'&&!in_array((int)$r['id'],$ids,true)){$rows[]=$r;$ids[]=(int)$r['id'];}}
        return $rows;
    }
    public static function assigned(PDO $db,int $demo,int $uid): bool {return self::can($db,$uid,'demo_evaluate')&&in_array($uid,array_map('intval',array_column(self::members($db,$demo),'id')),true);}
    public static function savePanel(PDO $db,int $demo,array $ids,int $required): void {
        $db->prepare('INSERT INTO phase2_demo_panels(demo_id,required_count) VALUES(?,?) ON DUPLICATE KEY UPDATE required_count=VALUES(required_count)')->execute([$demo,$required]);
        $db->prepare('DELETE FROM phase2_demo_members WHERE demo_id=?')->execute([$demo]);$q=$db->prepare('INSERT INTO phase2_demo_members(demo_id,user_id) VALUES(?,?)');foreach($ids as $id)$q->execute([$demo,$id]);
    }
    public static function skipped(PDO $db,int $process,string $stage): bool {
        $q=$db->prepare("SELECT 1 FROM workflow_actions WHERE hiring_process_id=? AND action='STAGE_BYPASSED' AND from_stage=? LIMIT 1");$q->execute([$process,$stage]);return (bool)$q->fetchColumn();
    }
    public static function bypassPath(string $from,string $to): array {
        $order=['teaching_demo','program_head_initial_interview','academic_head_interview'];$a=array_search($from,$order,true);$b=array_search($to,$order,true);
        return $a!==false&&$b!==false&&$a<$b?array_slice($order,$a,$b-$a):[];
    }
}
