<?php
/** Generated evaluation records: stored in the existing private applicant document repository. */
require_once __DIR__ . '/../models/Document.php';
require_once __DIR__ . '/DocumentService.php';
require_once __DIR__ . '/../models/InterviewRating.php';
require_once __DIR__ . '/DemoTeachingRubric.php';
require_once __DIR__ . '/DemoTeachingPdfRenderer.php';
require_once __DIR__ . '/InterviewRatingPdfRenderer.php';
final class EvaluationDocumentService {
    private PDO $db;
    public function __construct(PDO $db) { $this->db=$db; }
    private static function clean(string $value): string {
        $value=preg_replace('/[\r\n\t]+/', ' ', $value);
        $value=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value) ?: $value;
        return preg_replace('/[^\x20-\x7E]/', '?', $value);
    }
    /** A dependency-free, paginated PDF of the saved, official rubric; compatible with shared hosting. */
    private function pdf(array $lines): string {
        $pages=[]; $current=[];
        foreach ($lines as $line) {
            $line=self::clean((string)$line);
            $wrapped=wordwrap($line, 94, "\n", true);
            foreach (explode("\n",$wrapped) as $part) {
                $current[]=$part;
                if (count($current)===58) { $pages[]=$current;$current=[]; }
            }
        }
        if($current || !$pages) $pages[]=$current;
        $objects=[];
        $add=static function(string $body)use(&$objects):int {$objects[]=$body;return count($objects);};
        $catalog=$add('');$pagesRef=$add('');$font=$add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>');$pageRefs=[];
        foreach($pages as $page){
            $commands="BT /F1 10 Tf 50 795 Td 14 TL\n";
            foreach($page as $line){$line=str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$line);$commands.='('.$line.") Tj T*\n";}
            $commands.="ET\n";
            $stream=$add('<< /Length '.strlen($commands).' >>'."\nstream\n".$commands.'endstream');
            $pageRefs[]=$add('<< /Type /Page /Parent '.$pagesRef.' 0 R /MediaBox [0 0 612 842] /Resources << /Font << /F1 '.$font.' 0 R >> >> /Contents '.$stream.' 0 R >>');
        }
        $objects[$catalog-1]='<< /Type /Catalog /Pages '.$pagesRef.' 0 R >>';
        $objects[$pagesRef-1]='<< /Type /Pages /Count '.count($pageRefs).' /Kids ['.implode(' ',array_map(static fn($n)=>$n.' 0 R',$pageRefs)).'] >>';
        $pdf="%PDF-1.4\n";$offsets=[0];foreach($objects as $i=>$body){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$body."\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";
        for($i=1;$i<count($offsets);$i++) $pdf.=sprintf('%010d 00000 n ', $offsets[$i])."\n";
        return $pdf.'trailer << /Size '.(count($objects)+1).' /Root '.$catalog." 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }
    private function context(int $processId): array {
        $stmt=$this->db->prepare('SELECT a.applicant_id, CONCAT(p.first_name," ",p.last_name) applicant_name, pos.name AS position_name FROM hiring_processes hp JOIN applications a ON a.id=hp.application_id JOIN applicants p ON p.id=a.applicant_id LEFT JOIN positions pos ON pos.id=a.position_id WHERE hp.id=?');
        $stmt->execute([$processId]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!$row) throw new RuntimeException('No applicant for evaluation.');return $row;
    }
    private function save(int $applicantId,?int $evaluatorId,string $kind,string $filename,array $lines,?string $generatedPdf=null,?string $guestName=null): void {
        $find=$this->db->prepare('SELECT id,file_path FROM documents WHERE applicant_id=? AND original_filename=? AND document_type=? LIMIT 1');
        $find->execute([$applicantId,$filename,$kind]);
        $existing=$find->fetch(PDO::FETCH_ASSOC);
        if($existing) {
            try {if(is_file((new DocumentService())->getAbsolutePath($existing['file_path']))) return;}catch(Throwable $ignored){}
            // Missing file can be recovered by deleting its stale metadata row first.
            $this->db->prepare('DELETE FROM documents WHERE id=?')->execute([(int)$existing['id']]);
        }
        $base=__DIR__.'/../../storage/documents/applicants/'.$applicantId.'/';
        if(!is_dir($base) && !mkdir($base,0750,true) && !is_dir($base)) throw new RuntimeException('Applicant folder is not writable.');
        $stored='eval_'.bin2hex(random_bytes(16)).'.pdf';$path=$base.$stored;
        $bytes=$generatedPdf ?? $this->pdf($lines);
        if(file_put_contents($path,$bytes,LOCK_EX)===false) throw new RuntimeException('PDF document could not be created.');
        @chmod($path,0640);
        try {
            (new Document($this->db))->create([
                'applicant_id'=>$applicantId,'document_type'=>$kind,'original_filename'=>$filename,
                'stored_filename'=>$stored,'file_path'=>'storage/documents/applicants/'.$applicantId.'/'.$stored,
                'mime_type'=>'application/pdf','file_size'=>strlen($bytes),'extraction_status'=>'not_processed',
                'verification_status'=>'verified','uploaded_by'=>$evaluatorId,'guest_evaluator_name'=>$guestName
            ]);
        } catch(Throwable $e){@unlink($path);throw $e;}
    }
    private function evaluator(int $userId): string {
        $stmt=$this->db->prepare('SELECT CONCAT(first_name," ",last_name) FROM users WHERE id=?');$stmt->execute([$userId]);return (string)($stmt->fetchColumn() ?: 'Unknown evaluator');
    }
    public function teachingDemo(int $evaluationId): void {
        $stmt=$this->db->prepare('SELECT e.*,td.hiring_process_id,td.scheduled_at,ds.subject_name FROM evaluations e JOIN teaching_demos td ON td.id=e.teaching_demo_id LEFT JOIN department_subjects ds ON ds.id=td.subject_id WHERE e.id=?');
        $stmt->execute([$evaluationId]);
        $e=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!$e) throw new RuntimeException('Evaluation missing.');
        $ctx=$this->context((int)$e['hiring_process_id']);
        $evaluator=$e['guest_evaluator_name'] ?: $this->evaluator((int)$e['evaluator_id']);
        // All saved criterion scores, including inactive historical criteria, are preserved.
        $q=$this->db->prepare('SELECT c.id,c.name,c.description,g.category AS rubric_category,s.score FROM evaluation_scores s JOIN evaluation_criteria c ON c.id=s.criterion_id LEFT JOIN phase2_demo_criterion_groups g ON g.criterion_id=c.id WHERE s.evaluation_id=? ORDER BY c.id');
        $q->execute([$evaluationId]);
        $groups=DemoTeachingRubric::grouped($q->fetchAll(PDO::FETCH_ASSOC));
        foreach ($groups as &$group) {
            foreach ($group['rows'] as &$row) {
                $row['score']=$row['score']===null ? null : (int)$row['score'];
            }
            unset($row);
        }
        unset($group);
        $recommendation=['recommended'=>'Highly Recommended','pending'=>'Conditionally Recommended','not_recommended'=>'Not Recommended'][(string)$e['recommendation']] ?? (string)$e['recommendation'];
        // Use the same institutional form renderer for default and imported rubrics,
        // and for registered and guest evaluators.
        $pdf=(new DemoTeachingPdfRenderer())->render([
            'applicant'=>$ctx['applicant_name'],
            'evaluator'=>$evaluator,
            'course'=>$e['subject_name'] ?: ($ctx['position_name'] ?? 'Not recorded'),
            'date'=>!empty($e['scheduled_at']) ? date('F j, Y',strtotime($e['scheduled_at'])) : 'Not recorded',
            'score'=>(float)$e['overall_score'],
            'recommendation'=>$recommendation,
            'comments'=>(string)($e['remarks'] ?? ''),
        ], $groups);
        $safe=preg_replace('/[^A-Za-z0-9_-]+/','_',trim($evaluator));
        $identity=$e['guest_slot_id'] ? 'guest'.$e['guest_slot_id'] : 'user'.$e['evaluator_id'];
        $prefix=$e['guest_slot_id'] ? 'Teaching_Demo_Guest_' : 'Teaching_Demo_Program_Head_';
        $this->save((int)$ctx['applicant_id'],$e['evaluator_id']===null ? null : (int)$e['evaluator_id'],'Teaching Demonstration Evaluation',$prefix.($e['guest_slot_id'] ? substr($safe,0,100) : $safe).'_'.$identity.'_evaluation'.$evaluationId.'.pdf',[], $pdf,$e['guest_evaluator_name']);
    }
    /** Generate the archived individual interview form from committed rating records. */
    public function interview(int $processId,string $stage): void {
        $q=$this->db->prepare('SELECT * FROM interview_ratings WHERE hiring_process_id=? AND stage=? ORDER BY id DESC LIMIT 1');
        $q->execute([$processId,$stage]);
        $r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r) throw new RuntimeException('Interview rating missing.');
        $ctx=$this->context($processId);
        $evaluator=$this->evaluator((int)$r['evaluator_id']);
        $titles=[
            'program_head_initial_interview'=>'Program Head Interview',
            'academic_head_interview'=>'Academic Head Interview',
            'school_administration_interview'=>'School Administrator Interview'
        ];
        $title=$titles[$stage] ?? $stage;
        $s=$this->db->prepare('SELECT criterion_no,rating,`comment` FROM interview_rating_scores WHERE rating_id=? ORDER BY criterion_no');
        $s->execute([(int)$r['id']]);
        $saved=[];
        foreach($s->fetchAll(PDO::FETCH_ASSOC) as $row)$saved[(int)$row['criterion_no']]=$row;
        $criteria=[];
        $rubric=InterviewRating::saved($this->db,(int)$r['id']);
        foreach($rubric['rows'] as $i=>$item){
            $score=$saved[$i]['rating']??null;
            $criteria[]=[
                'category'=>$item['category'], 'name'=>$item['name'], 'description'=>$item['description'],
                'rating'=>$score===null?null:(int)$score,
                'comment'=>(string)($saved[$i]['comment']??'')
            ];
        }
        // Use the agreed interview schedule, not the later PDF generation timestamp.
        $appointment=$this->db->prepare('SELECT scheduled_at FROM hiring_stage_arrangements WHERE hiring_process_id=? AND stage=? LIMIT 1');
        $appointment->execute([$processId,$stage]);
        $date=$appointment->fetchColumn();
        $pdf=$rubric['version'] ? null : (new InterviewRatingPdfRenderer())->render([
            'applicant'=>(string)$ctx['applicant_name'],
            'position'=>(string)($ctx['position_name']??''),
            'date'=>!empty($date)?date('F j, Y',strtotime((string)$date)):date('F j, Y',strtotime($r['created_at'])),
            'evaluator'=>$evaluator,
            'stage'=>$title,
            'raw'=>(int)$r['raw_score'],
            'max'=>(int)$r['applicable_count']*5,
            'percent'=>(float)$r['percentage'],
            'recommendation'=>(string)$r['recommendation'],
            'decision'=>$stage==='school_administration_interview'?(string)$r['recommendation']:'',
            'comments'=>(string)($r['comments']??'')
        ],$criteria);
        if($rubric['version']){
            $lines=['INTERVIEWER RATING FORM','Applicant: '.$ctx['applicant_name'],'Position: '.($ctx['position_name']??''),'Date: '.(!empty($date)?date('F j, Y',strtotime((string)$date)):date('F j, Y',strtotime($r['created_at']))),'Evaluator: '.$evaluator,'Stage: '.$title,'Rubric version: '.$rubric['version'],'Raw score: '.$r['raw_score'].' / '.((int)$r['applicable_count']*5),'Normalized score: '.$r['percentage'].' / 100','Recommendation / decision: '.$r['recommendation'],''];
            $cat=null;foreach($criteria as $entry){if($cat!==$entry['category']){$cat=$entry['category'];$lines[]='';$lines[]=$cat;}$lines[]='  '.$entry['name'].' — '.($entry['rating']===null?'N/A':$entry['rating'].' / 5');if($entry['description']!=='')$lines[]='    '.$entry['description'];if($entry['comment']!=='')$lines[]='    Comment: '.$entry['comment'];}
            $lines[]='';$lines[]='Interview remarks: '.($r['comments']??'');$pdf=$this->pdf($lines);
        }
        // Unchanged archive identity/type: preserves all existing historical PDFs.
        $filename=str_replace(' ','_',$title).'_rating'.$r['id'].'_user'.$r['evaluator_id'].'.pdf';
        $this->save((int)$ctx['applicant_id'],(int)$r['evaluator_id'],'Interview Evaluation',$filename,[],$pdf);
    }
}
