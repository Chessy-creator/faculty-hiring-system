<?php
/** Logical categories only: existing physical file paths and document types stay unchanged. */
function repositoryCategories(): array {
    return [
        'resume' => 'CV / Resume',
        'academic' => 'Academic Records',
        'license' => 'PRC / Professional Licenses',
        'certificate' => 'Certifications',
        'pis' => 'Personnel Information Sheet',
        'hr_exam' => 'Faculty Examination Evidence',
        'teaching_demo' => 'Teaching Demonstration Evaluations',
        'interview' => 'Interview Evaluations',
        'other' => 'Other Documents',
    ];
}
function repositoryCategory(string $type): string {
    $key = strtolower(trim($type));
    if ($key==='teaching demonstration evaluation') return 'teaching_demo';
    if ($key==='hr examination evidence') return 'hr_exam';
    if ($key==='interview evaluation') return 'interview';
    if (in_array($key, ['resume','cv/resume','cv','curriculum vitae'],true)) return 'resume';
    if (in_array($key, ['tor','transcript of records','diploma/degree','diploma','degree'],true)) return 'academic';
    if (in_array($key, ['license','professional license','prc','prc license'],true)) return 'license';
    if (strpos($key,'certif')!==false || strpos($key,'training')!==false) return 'certificate';
    if (in_array($key, ['personnel information sheet','pis','personnel information'],true)) return 'pis';
    return 'other';
}
