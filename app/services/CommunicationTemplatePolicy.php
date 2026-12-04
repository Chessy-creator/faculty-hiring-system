<?php
/** Stable assignments for official correspondence. Names and codes are display/history only. */
final class CommunicationTemplatePolicy {
    public const CUSTOM = 'custom';
    public const INVITATION = 'invitation';
    public const EXAM_FAILURE = 'exam_failure';
    public const RESUMPTION = 'recruitment_resumption';
    public const VACANCY = 'vacancy_filled';
    public const SCREENING = 'screening_rejection';
    public const DOCUMENT = 'document_request';
    public const SAME_DAY = 'stage_reschedule_notice';
    public const NEW_DATE = 'stage_reschedule_proposal';

    public static function catalog(): array {
        $person=['applicant_name','position'];
        $schedule=array_merge($person,['schedule','venue']);
        $reschedule=array_merge($schedule,['stage','old_schedule','new_schedule','reason']);
        return [
            self::CUSTOM=>['label'=>'Custom / Manual Correspondence','group'=>'General','fields'=>array_merge($schedule,['requirements']),'required'=>[]],
            self::INVITATION=>['label'=>'Initial Recruitment Invitation','group'=>'Screening & Recruitment','fields'=>array_merge($schedule,['requirements']),'required'=>['schedule','venue']],
            self::SCREENING=>['label'=>'Screening Rejection','group'=>'Screening & Recruitment','fields'=>array_merge($person,['requirements']),'required'=>[]],
            'workflow_direct_denied'=>['label'=>'Direct Applicant Rejection','group'=>'Evaluation Outcomes','fields'=>$person,'required'=>[]],
            'workflow_hr_direct_denied'=>['label'=>'Direct HR Rejection','group'=>'Screening & Recruitment','fields'=>$person,'required'=>[]],
            self::VACANCY=>['label'=>'Position Filled Notification','group'=>'Screening & Recruitment','fields'=>array_merge($person,['requirements']),'required'=>[]],
            self::RESUMPTION=>['label'=>'Recruitment Resumption','group'=>'Screening & Recruitment','fields'=>$schedule,'required'=>['schedule','venue']],
            self::EXAM_FAILURE=>['label'=>'Examination Failure','group'=>'Evaluation Outcomes','fields'=>$person,'required'=>[]],
            'workflow_program_head_denied'=>['label'=>'Program Head Rejection','group'=>'Evaluation Outcomes','fields'=>$person,'required'=>[]],
            'workflow_academic_head_denied'=>['label'=>'Academic Head Rejection','group'=>'Evaluation Outcomes','fields'=>$person,'required'=>[]],
            'workflow_final_approved'=>['label'=>'Final Hiring Approval','group'=>'Evaluation Outcomes','fields'=>$person,'required'=>[]],
            'workflow_final_denied'=>['label'=>'Final Hiring Rejection','group'=>'Evaluation Outcomes','fields'=>$person,'required'=>[]],
            'workflow_final_reserved'=>['label'=>'PULL / Reserved Notification','group'=>'Evaluation Outcomes','fields'=>$person,'required'=>[]],
            self::SAME_DAY=>['label'=>'Same-Day Rescheduling','group'=>'Scheduling & Documents','fields'=>$reschedule,'required'=>['schedule']],
            self::NEW_DATE=>['label'=>'New-Date Confirmation','group'=>'Scheduling & Documents','fields'=>$reschedule,'required'=>['schedule']],
            self::DOCUMENT=>['label'=>'Additional Document Request','group'=>'Scheduling & Documents','fields'=>['applicant_name','document_type','reason','reference'],'required'=>['document_type']],
        ];
    }
    public static function fields(): array {
        return [
            'applicant_name'=>['label'=>'Applicant Name','sample'=>'Juan Dela Cruz'],
            'position'=>['label'=>'Faculty Position','sample'=>'Instructor I'],
            'schedule'=>['label'=>'Recruitment Schedule','sample'=>'December 30, 2026 at 6:30 AM'],
            'venue'=>['label'=>'Venue','sample'=>'HR Room'],
            'requirements'=>['label'=>'Requirements / Instructions','sample'=>'Please bring your valid ID.'],
            'stage'=>['label'=>'Affected Hiring Stage','sample'=>'Faculty Examination'],
            'old_schedule'=>['label'=>'Previous Schedule','sample'=>'December 30, 2026 at 6:30 AM'],
            'new_schedule'=>['label'=>'Revised Schedule','sample'=>'January 4, 2027 at 8:00 AM'],
            'reason'=>['label'=>'Reason (visible to recipient)','sample'=>'A schedule adjustment is necessary.'],
            'document_type'=>['label'=>'Requested Document','sample'=>'Transcript of Records'],
            'reference'=>['label'=>'Document Request Reference','sample'=>'FHDOC-SAMPLE-REFERENCE'],
        ];
    }
    public static function assignment(?array $template): string {
        $key=(string)($template['purpose']??self::CUSTOM);
        return isset(self::catalog()[$key])?$key:self::CUSTOM;
    }
    public static function label(?array $template): string {return self::catalog()[self::assignment($template)]['label'];}
    public static function is(?array $template,string $purpose):bool {return $template!==null && self::assignment($template)===$purpose;}
    public static function automated(string $purpose):bool {return $purpose!==self::CUSTOM && isset(self::catalog()[$purpose]);}
    public static function screeningPurpose(string $action):string {
        return ['approve'=>self::INVITATION,'reserve'=>self::VACANCY,'decline'=>self::SCREENING][$action]??throw new InvalidArgumentException('Unsupported screening action.');
    }
    /** Fail closed on ambiguous selection. Migration and serialized mutations ensure one active row. */
    public static function active(PDO $db,string $purpose):?array {
        if(!self::automated($purpose))throw new InvalidArgumentException('Invalid automated template assignment.');
        $q=$db->prepare('SELECT * FROM communication_templates WHERE purpose=? AND active=1 AND archived=0 ORDER BY id LIMIT 2');
        $q->execute([$purpose]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1)throw new RuntimeException('Multiple active templates for '.self::catalog()[$purpose]['label'].'. Review template assignments before continuing.');
        return $rows[0]??null;
    }
    public static function validate(string $purpose,string $subject,string $body):void {
        $catalog=self::catalog();if(!isset($catalog[$purpose]))throw new RuntimeException('Select a valid template assignment.');
        if(trim($subject)===''||trim($body)===''||strlen($subject)>900||strlen($body)>100000)throw new RuntimeException('Enter a valid subject and message.');
        $text=$subject."\n".$body;
        preg_match_all('/\{\{([a-z_]+)\}\}/',$text,$matches);
        $rest=preg_replace('/\{\{[a-z_]+\}\}/','',$text);
        if(str_contains($rest,'{{')||str_contains($rest,'}}'))throw new RuntimeException('A placeholder is malformed. Use the insertion buttons.');
        $unknown=array_diff($matches[1],$catalog[$purpose]['fields']);
        if($unknown)throw new RuntimeException('Unsupported information for this assignment: '.implode(', ',array_unique($unknown)).'.');
        foreach($catalog[$purpose]['required'] as $key){if(!str_contains($body,'{{'.$key.'}}'))throw new RuntimeException(self::fields()[$key]['label'].' must appear in the message. Use its insertion button.');}
    }
    /** Manual composer cannot supply tracking references or stage-change context. */
    public static function composerAvailable(array $template):bool {
        return !in_array(self::assignment($template),[self::RESUMPTION,self::DOCUMENT,self::SAME_DAY,self::NEW_DATE],true);
    }
}
