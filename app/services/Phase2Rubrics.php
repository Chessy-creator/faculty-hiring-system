<?php
require_once __DIR__.'/Phase2Policy.php';
require_once __DIR__.'/Phase2EvaluationTools.php';
require_once __DIR__.'/DemoTeachingRubric.php';
final class Phase2Rubrics {
    public const MAX_ROWS = 60;
    public static function state(PDO $db, string $type, bool $lock = false): int {
        if (!in_array($type,['demo','interview'],true)) throw new RuntimeException('Invalid rubric type.');
        $q=$db->prepare('SELECT version_id FROM phase2_rubric_state WHERE rubric_type=?'.($lock?' FOR UPDATE':''));
        $q->execute([$type]);$v=$q->fetchColumn();
        if($v===false)throw new RuntimeException('Import the Phase 2 evaluation rubric migration first.');
        return (int)$v;
    }
    public static function rows(array $rows): array {
        if(!$rows || count($rows)>self::MAX_ROWS)throw new RuntimeException('Enter 1–60 evaluation criteria.');
        $clean=[];$seen=[];
        foreach($rows as $row){
            if(!is_array($row))throw new RuntimeException('Invalid criterion.');
            $category=self::field($row['category']??'',150);$name=self::field($row['name']??'',150);$description=self::field($row['description']??'',500);
            if($category===''||$name==='')throw new RuntimeException('Every criterion needs a category and name.');
            $key=strtolower($category.'|'.$name);if(isset($seen[$key]))throw new RuntimeException('Duplicate criterion: '.$name);
            $seen[$key]=true;$clean[]=['category'=>$category,'name'=>$name,'description'=>$description];
        }
        return $clean;
    }
    private static function field($v,int $max): string {
        if(!is_string($v))throw new RuntimeException('Invalid criterion text.');
        $v=trim($v);$len=preg_match_all('/./us',$v);
        if($len===false||$len>$max)throw new RuntimeException('Criterion text exceeds the allowed length.');
        return $v;
    }
    public static function versionRows(PDO $db,int $id,bool $lock=false): array {
        $q=$db->prepare('SELECT criteria_json FROM phase2_rubric_versions WHERE id=?'.($lock?' FOR UPDATE':''));$q->execute([$id]);$json=$q->fetchColumn();
        if($json===false)throw new RuntimeException('Rubric version missing.');
        return self::rows(json_decode($json,true,512,JSON_THROW_ON_ERROR));
    }
    public static function current(PDO $db,string $type,int $version): array {
        if($version)return self::versionRows($db,$version);
        if($type==='interview'){
            require_once __DIR__.'/../models/InterviewRating.php';
            return array_map(static fn($r)=>['category'=>$r[0],'name'=>$r[1],'description'=>''],InterviewRating::CRITERIA);
        }
        $out=[];foreach(DemoTeachingRubric::grouped($db->query('SELECT * FROM evaluation_criteria WHERE is_active=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)) as $g){
            foreach($g['rows'] as $r)$out[]=['category'=>$g['label'],'name'=>$r['name'],'description'=>$r['description']??''];
        }return $out;
    }
    public static function extractTool(PDO $db,int $uid,string $type,int $source,string $text): array {
        if(!Phase2Policy::can($db,$uid,'manage_tools'))throw new RuntimeException('Evaluation tool management permission required.');
        if(!in_array($type,['demo','interview'],true))throw new RuntimeException('Invalid rubric type.');
        $tool=Phase2EvaluationTools::metadata($db,$source);
        if(!$tool||($type==='demo')!==($tool['stage']==='teaching_demo'))throw new RuntimeException('Choose a matching evaluation tool.');
        $base=self::state($db,$type);$path=null;$temporary=false;
        try{
            if(trim($text)===''&&$tool['mime']!=='application/pdf')throw new RuntimeException('No readable image text was found. Retry browser OCR or paste the rubric text manually.');
            if(trim($text)===''){
                [$path,$temporary]=Phase2EvaluationTools::readableFile($db,$tool);
            }
            require_once __DIR__.'/GeminiService.php';$ai=(new GeminiService())->extractEvaluationRubric($text,$type,$path);
            $rows=self::rows($ai['criteria']);$notes=[];
            foreach(['scale'=>'Detected scale','weights'=>'Detected weighting','notes'=>'AI observations'] as $key=>$label){$v=$ai[$key]??'Unknown';$notes[]=$label.': '.(is_string($v)?substr($v,0,1500):'Unknown');}
            return ['uid'=>$uid,'base'=>$base,'source'=>$source,'rows'=>$rows,'notes'=>$notes];
        }finally{if($temporary&&$path!==null&&is_file($path))@unlink($path);}
    }

    /** One institutional draft per uploaded tool (source 0 = manual draft). */
    public static function draft(PDO $db,string $type,int $source): ?array {
        $q=$db->prepare('SELECT * FROM phase2_rubric_drafts WHERE rubric_type=? AND source_key=?');
        $q->execute([$type,$source]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r)return null;
        return ['uid'=>(int)$r['updated_by'],'base'=>(int)$r['base_version_id'],'source'=>(int)$r['source_key'],
            'rows'=>self::rows(json_decode($r['criteria_json'],true,512,JSON_THROW_ON_ERROR)),
            'notes'=>json_decode($r['notes_json'],true,512,JSON_THROW_ON_ERROR),
            'token'=>$r['revision_token'],'updated_at'=>$r['updated_at']];
    }
    public static function drafts(PDO $db,?string $type=null): array {
        $sql='SELECT d.rubric_type,d.source_key,d.updated_at,t.title FROM phase2_rubric_drafts d LEFT JOIN phase2_evaluation_tools t ON t.id=d.source_key';
        $q=$db->prepare($sql.($type===null?'':' WHERE d.rubric_type=?').' ORDER BY d.updated_at DESC,d.source_key DESC');
        $q->execute($type===null?[]:[$type]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private static function validateDraftSource(PDO $db,string $type,int $source): void {
        if(!in_array($type,['demo','interview'],true)||$source<0)throw new RuntimeException('Invalid rubric draft.');
        if($source){$tool=Phase2EvaluationTools::metadata($db,$source);if(!$tool||($type==='demo')!==($tool['stage']==='teaching_demo'))throw new RuntimeException('The source tool does not match this rubric.');}
    }
    public static function saveDraft(PDO $db,int $uid,string $type,array $draft,string $expected=''): void {
        if(!Phase2Policy::can($db,$uid,'manage_tools'))throw new RuntimeException('Evaluation tool management permission required.');
        $source=(int)$draft['source'];self::validateDraftSource($db,$type,$source);
        $base=(int)$draft['base'];if($base<0)throw new RuntimeException('Invalid draft version.');
        $rows=json_encode(self::rows($draft['rows']),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $notes=json_encode($draft['notes']??[],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $token=bin2hex(random_bytes(16));
        if($expected===''){
            if(self::draft($db,$type,$source))throw new RuntimeException('A saved draft already exists. Open it before editing or discard it before re-extracting.');
            try{$db->prepare('INSERT INTO phase2_rubric_drafts(rubric_type,source_key,base_version_id,criteria_json,notes_json,revision_token,updated_by) VALUES(?,?,?,?,?,?,?)')->execute([$type,$source,$base,$rows,$notes,$token,$uid]);}
            catch(PDOException $e){if((int)($e->errorInfo[1]??0)===1062)throw new RuntimeException('A draft was saved elsewhere. Reopen it before editing.');throw $e;}
        }else{
            $q=$db->prepare('UPDATE phase2_rubric_drafts SET base_version_id=?,criteria_json=?,notes_json=?,revision_token=?,updated_by=? WHERE rubric_type=? AND source_key=? AND revision_token=?');
            $q->execute([$base,$rows,$notes,$token,$uid,$type,$source,$expected]);
            if($q->rowCount()!==1)throw new RuntimeException('This draft changed elsewhere. Reopen it before saving.');
        }
    }
    public static function discardDraft(PDO $db,int $uid,string $type,int $source,string $expected): void {
        if(!Phase2Policy::can($db,$uid,'manage_tools'))throw new RuntimeException('Evaluation tool management permission required.');
        self::validateDraftSource($db,$type,$source);
        $q=$db->prepare('DELETE FROM phase2_rubric_drafts WHERE rubric_type=? AND source_key=? AND revision_token=?');$q->execute([$type,$source,$expected]);
        if($q->rowCount()!==1)throw new RuntimeException('This draft changed elsewhere. Reopen it before discarding.');
    }
    public static function historyVersion(PDO $db,string $type,int $id): ?array {
        $q=$db->prepare('SELECT id,source_tool_id,created_at,criteria_json FROM phase2_rubric_versions WHERE rubric_type=? AND id=?');$q->execute([$type,$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r)return null;$r['rows']=self::rows(json_decode($r['criteria_json'],true,512,JSON_THROW_ON_ERROR));return $r;
    }

    /** Institutional baseline from the supplied pre-Phase-2 database; not the mutable active criteria. */
    public static function original(string $type): array {
        if($type==='interview'){
            require_once __DIR__.'/../models/InterviewRating.php';
            return array_map(static fn($r)=>['category'=>$r[0],'name'=>$r[1],'description'=>''],InterviewRating::CRITERIA);
        }
        if($type!=='demo')throw new RuntimeException('Invalid rubric type.');
        return [
            ['category'=>'I. Communication Skills','name'=>'Voice Projection (distance reached)','description'=>'Communication Skills'],
            ['category'=>'I. Communication Skills','name'=>'Voice Modulation (pleasantness of voice quality)','description'=>'Communication Skills'],
            ['category'=>'I. Communication Skills','name'=>'Diction / Pronunciation','description'=>'Communication Skills'],
            ['category'=>'I. Communication Skills','name'=>'Grammar / Syntax','description'=>'Communication Skills'],
            ['category'=>'I. Communication Skills','name'=>'Understandability','description'=>'Communication Skills'],
            ['category'=>'I. Communication Skills','name'=>'Penmanship / Legibility','description'=>'Communication Skills'],
            ['category'=>'I. Communication Skills','name'=>'Board Management','description'=>'Communication Skills'],
            ['category'=>'I. Communication Skills','name'=>'Use of visual aids and other teaching aids','description'=>'Communication Skills'],
            ['category'=>'I. Communication Skills','name'=>'Eye contact and rapport','description'=>'Communication Skills'],
            ['category'=>'II. Teaching Effectiveness','name'=>'Preparedness','description'=>'Teaching Effectiveness'],
            ['category'=>'II. Teaching Effectiveness','name'=>'Ability to present subject matter clearly and systematically','description'=>'Teaching Effectiveness'],
            ['category'=>'II. Teaching Effectiveness','name'=>'Ability to solicit and/or answer questions satisfactorily','description'=>'Teaching Effectiveness'],
            ['category'=>'II. Teaching Effectiveness','name'=>'Capability to relate subject matter to real life situations','description'=>'Teaching Effectiveness'],
            ['category'=>'II. Teaching Effectiveness','name'=>'Teaching methods and techniques','description'=>'Teaching Effectiveness'],
            ['category'=>'III.','name'=>'Physical appearance','description'=>'III. (unlabeled section on official form)'],
            ['category'=>'III.','name'=>'Behavior','description'=>'III. (unlabeled section on official form)'],
            ['category'=>'IV. Technical Competence','name'=>'Technical Competence','description'=>'Technical Competence'],
        ];
    }
    /** Reuse an immutable historical rubric as a new version. Never consume an unrelated draft. */
    public static function reactivate(PDO $db,int $uid,string $type,int $base,int $historicalId): int {
        if(!Phase2Policy::can($db,$uid,'manage_tools'))throw new RuntimeException('Evaluation tool management permission required.');
        if($historicalId<0||$historicalId===$base)throw new RuntimeException('Choose a historical rubric, not the active version.');
        $historical=$historicalId?self::historyVersion($db,$type,$historicalId):['rows'=>self::original($type),'source_tool_id'=>null];
        if(!$historical)throw new RuntimeException('The selected historical rubric was not found.');
        return self::activate($db,$uid,$type,$base,$historical['rows'],(int)($historical['source_tool_id']??0),null,$historicalId);
    }

    public static function activate(PDO $db,int $uid,string $type,int $base,array $rows,int $source=0,?string $draftToken=null,?int $reactivatedFrom=null): int {
        if(!Phase2Policy::can($db,$uid,'manage_tools'))throw new RuntimeException('Evaluation tool management permission required.');
        $rows=self::rows($rows);
        $db->beginTransaction();try{
            if(self::state($db,$type,true)!==$base)throw new RuntimeException('The active rubric changed. Reload the page before making changes.');
            if(!Phase2Policy::can($db,$uid,'manage_tools'))throw new RuntimeException('Evaluation tool management permission required.');
            if($source){$q=$db->prepare('SELECT stage FROM phase2_evaluation_tools WHERE id=?');$q->execute([$source]);$stage=$q->fetchColumn();if(!$stage||($type==='demo')!==($stage==='teaching_demo'))throw new RuntimeException('The source tool does not match this rubric.');}
            if($draftToken!==null){
                // Consume the reviewed draft atomically; rollback restores it if activation fails.
                self::discardDraft($db,$uid,$type,$source,$draftToken);
            }
            $q=$db->prepare('INSERT INTO phase2_rubric_versions(rubric_type,criteria_json,source_tool_id,activated_by) VALUES(?,?,?,?)');
            $q->execute([$type,json_encode($rows,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$source?:null,$uid]);$version=(int)$db->lastInsertId();
            if($type==='demo'){
                // New IDs for every revision; never edit/delete the historic criteria.
                $db->exec('UPDATE evaluation_criteria SET is_active=0 WHERE is_active=1');
                $q=$db->prepare('INSERT INTO evaluation_criteria(name,description,max_score,is_active) VALUES(?,?,5,1)');
                $g=$db->prepare('INSERT INTO phase2_demo_criterion_groups(criterion_id,category) VALUES(?,?)');
                foreach($rows as $row){$q->execute([$row['name'],$row['description']?:null]);$g->execute([(int)$db->lastInsertId(),$row['category']]);}
            }
            $db->prepare('UPDATE phase2_rubric_state SET version_id=? WHERE rubric_type=?')->execute([$version,$type]);
            $db->prepare('INSERT INTO audit_logs(user_id,action,table_name,record_id,description) VALUES(?,?,?,?,?)')->execute([$uid,$reactivatedFrom===null?'RUBRIC_ACTIVATED':'RUBRIC_REACTIVATED','phase2_rubric_versions',$version,ucfirst($type).' rubric: '.count($rows).' criteria; source '.($source?:'manual').($reactivatedFrom===null?'':'; restored from '.($reactivatedFrom?'version #'.$reactivatedFrom:'original institutional rubric'))]);
            $db->commit();return $version;
        }catch(Throwable $e){try{if($db->inTransaction())$db->rollBack();}catch(Throwable $ignored){error_log('Rubric transaction rollback unavailable after database failure.');}throw $e;}
    }
}
