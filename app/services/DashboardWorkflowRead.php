<?php
require_once __DIR__.'/../helpers/access.php';
require_once __DIR__.'/../services/ExamEvaluatorPolicy.php';
require_once __DIR__.'/../models/TeachingDemo.php';
require_once __DIR__.'/../services/GuestDemoPanel.php';
require_once __DIR__.'/../helpers/workflow_screening.php';
final class DashboardWorkflowRead {
    /** Assigned, unfinished evaluations, not necessarily due today. */
    public static function classify(PDO $db,array $rows,int $uid,bool $reviewAssignments=false): array {
        $personal=[]; $demoTasks=[]; $review=[];
        $exams=array_fill_keys(array_map('intval',array_column(ExamEvaluatorPolicy::pending($db,$uid),'id')),true);
        $canInterview=Phase2Policy::can($db,$uid,'initial_interview');
        $canManage=$reviewAssignments && Phase2Policy::can($db,$uid,'manage_panel');
        $demoModel=new TeachingDemo($db);
        $approvedExams=$reviewAssignments ? array_fill_keys(array_map('intval',$db->query('SELECT hiring_process_id FROM hr_examinations WHERE approved_at IS NOT NULL AND result IS NULL')->fetchAll(PDO::FETCH_COLUMN)),true) : []; 
        foreach($rows as $row){
            if(($row['application_status']??'')!=='active') continue;
            $id=(int)$row['id']; $stage=$row['current_stage'];
            if($stage==='hr_processing'){
                if(isset($exams[$id])) $personal[$id]=$row;
                if($reviewAssignments && isset($approvedExams[$id]) && !ExamEvaluatorPolicy::activeId($db,$id)) $review[$id]=$row;
            } elseif($stage==='teaching_demo'){
                $demo=$demoModel->getByProcessId($id);
                if(!$demo) continue; // HR has not established a demo yet.
                $demoId=(int)$demo['id'];
                $row['teaching_demo_status']=$demo['status'];
                $row['teaching_demo_scheduled_at']=$demo['scheduled_at'];
                if($demo['status']==='scheduled' && Phase2Policy::assigned($db,$demoId,$uid) && !$demoModel->getEvaluation($demoId,$uid)){
                    $personal[$id]=$row; $demoTasks[$id]=$row;
                }
                if($canManage && in_array($demo['status'],['scheduled','tentative'],true)){
                    $submitted=$demoModel->getProgramHeadEvaluations($demoId);
                    $done=array_fill_keys(array_map('intval',array_filter(array_column($submitted,'evaluator_id'),static fn($v)=>$v!==null)),true);
                    $capacity=0; $invalid=false;
                    foreach(Phase2Policy::members($db,$demoId) as $member){
                        $memberId=(int)$member['id'];
                        if(isset($done[$memberId]) || Phase2Policy::can($db,$memberId,'demo_evaluate')) $capacity++;
                        else $invalid=true;
                    }
                    foreach(GuestDemoPanel::slots($db,$demoId) as $guest){
                        if($guest['evaluation_id'] || !$guest['is_expired']) $capacity++;
                        else $invalid=true;
                    }
                    if($invalid || $capacity<Phase2Policy::count($db,$demoId)) $review[$id]=$row;
                }
            } elseif($stage==='program_head_initial_interview'){
                $assigned=(int)($row['program_head_interviewer_id']??0);
                if($assigned===$uid && $canInterview) $personal[$id]=$row;
                if($canManage && (!$assigned || !Phase2Policy::can($db,$assigned,'initial_interview'))) $review[$id]=$row;
            } elseif($stage==='academic_head_interview' && accessRole()==='academic head') {
                $personal[$id]=$row;
            }
        }
        return ['personal'=>$personal,'demo'=>$demoTasks,'review'=>$review];
    }
    public static function currentRows(array $rows): array {
        return array_values(array_filter($rows,static fn($r)=>in_array($r['current_stage'],['approved','denied','pull'],true) || ($r['current_stage']==='dormant' ? ($r['application_status']==='dormant' && empty($r['reactivated_application_id'])) : $r['application_status']==='active')));
    }
    /** Same read permissions as the hiring queue. Aggregates may use all rows separately. */
    public static function visibleRows(PDO $db,array $rows): array {
        // These rows originate from the canonical model's joined process query.
        // The existing institution-wide read roles need no per-record SQL roundtrip.
        if(!isAuthenticated()) return [];
        if(in_array(accessRole(),['hr','program head','academic head'],true)) return array_values($rows);
        return array_values(array_filter($rows,static fn($r)=>(in_array($r['current_stage'],['approved','denied','pull','dormant'],true) && canViewDossier($db,(int)$r['id'])) || canViewProcess($db,(int)$r['id'])));
    }
    /** Report incomplete imports; never create or guess a workflow from a profile. */
    public static function missingWorkflowCount(PDO $db): int {
        return (int)$db->query("SELECT COUNT(*) FROM applications a WHERE a.status='active' AND NOT EXISTS (SELECT 1 FROM hiring_processes hp WHERE hp.application_id=a.id)")->fetchColumn();
    }
    public static function stageRows(array $rows,string $stage): array {
        return array_values(array_filter($rows,static fn($r)=>$r['current_stage']===$stage));
    }
    public static function hrScheduling(PDO $db,array $rows): array {
        $scheduled=array_fill_keys(array_map('intval',$db->query('SELECT hiring_process_id FROM hr_examinations WHERE scheduled_at IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN)),true);
        return array_values(array_filter($rows,static fn($r)=>$r['current_stage']==='hr_processing' && $r['application_status']==='active' && !isset($scheduled[(int)$r['id']]) && workflowScreeningComplete($db,(int)$r['application_id'])));
    }
    public static function unfilledVacancies(PDO $db,?int $uid=null): int {
        $sql="SELECT COUNT(*) FROM recruitment_vacancies v JOIN positions p ON p.id=v.position_id AND p.is_active=1 JOIN department_subjects ds ON ds.id=v.subject_id AND ds.department_id=p.department_id AND ds.is_active=1 WHERE v.status IN ('open','in_progress') AND EXISTS (SELECT 1 FROM position_subjects ps WHERE ps.position_id=p.id AND ps.subject_id=ds.id) AND v.required_slots>(SELECT COUNT(DISTINCT fsa.faculty_id) FROM faculty_subject_assignments fsa JOIN faculty f ON f.id=fsa.faculty_id AND f.status='active' AND f.position_id=v.position_id WHERE fsa.subject_id=v.subject_id AND fsa.status='active')";
        if($uid!==null)$sql.=' AND EXISTS (SELECT 1 FROM departments d WHERE d.id=p.department_id AND d.program_head_user_id=?)';
        $q=$db->prepare($sql);$q->execute($uid===null?[]:[$uid]);return (int)$q->fetchColumn();
    }
}
