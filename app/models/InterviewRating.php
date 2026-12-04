<?php
require_once __DIR__."/../services/Phase2Rubrics.php";
/** Institutional Interview Rating Form; shared by all three interview stages. */
final class InterviewRating {
    public const CRITERIA = [['Job Knowledge and Interest','Knowledgeability'],['Job Knowledge and Interest','Competence'],['Job Knowledge and Interest','Judgement'],['Job Knowledge and Interest','Analytical Ability'],['Job Knowledge and Interest','Motivation to get the job'],['Creativity','Imaginativeness'],['Creativity','Practicality'],['Creativity','Resourcefulness'],['Leadership Qualities','Planning'],['Leadership Qualities','Organizing'],['Leadership Qualities','Management Ability'],['Leadership Qualities','Group Sensitivity'],['Leadership Qualities','Organizational Sensitivity'],['Personality','Energy'],['Personality','Alertness'],['Personality','Integrity'],['Personality','Honesty'],['Personality','Self-Confidence'],['Personality','Decisiveness'],['Personality','Stress Tolerance'],['Personality','Initiative'],['Personality','Interpersonal Sensitivity'],['Communication Skills','Vocabulary'],['Communication Skills','Voice Projection'],['Communication Skills','Diction'],['Communication Skills','Self Expression'],['Appearance','Manner of Dressing'],['Appearance','Poise']];
    public static function active(PDO $db,bool $lock=false): array {
        $version=Phase2Rubrics::state($db,'interview',$lock);
        $rows=$version?Phase2Rubrics::versionRows($db,$version,$lock):Phase2Rubrics::current($db,'interview',0);
        return ['version'=>$version,'rows'=>$rows];
    }
    public static function saved(PDO $db,int $ratingId): array {
        $q=$db->prepare('SELECT version_id FROM phase2_interview_rubric_snapshots WHERE rating_id=?');$q->execute([$ratingId]);$version=(int)$q->fetchColumn();
        return ['version'=>$version,'rows'=>$version?Phase2Rubrics::versionRows($db,$version):Phase2Rubrics::current($db,'interview',0)];
    }
    public static function record(PDO $db, int $processId, string $stage, int $evaluatorId, array $scores, string $comments, string $recommendation, array $criterionComments = []): void {
        $rubric=self::active($db,true);$version=$rubric['version'];$rows=$rubric['rows'];
        if(!isset($scores['_version']) || !is_scalar($scores['_version']) || (string)$scores['_version']!==(string)$version)throw new RuntimeException('The interview rubric has changed. Reload the form and review the current criteria.');
        unset($scores['_version']);
        if (count($scores) !== count($rows)) throw new RuntimeException('Rate every interview criterion.');
        $total = 0; $applicable = 0; $normalized = [];
        foreach ($rows as $index => $item) {
            if (!array_key_exists($index, $scores)) throw new RuntimeException('All interview criteria must be rated.');
            if(!is_scalar($scores[$index]))throw new RuntimeException('Invalid interview rating.');
            $value = (string)$scores[$index];
            if ($value !== 'NA' && !in_array($value, ['1','2','3','4','5'], true)) throw new RuntimeException('Invalid interview rating.');
            $normalized[$index] = $value === 'NA' ? null : (int)$value;
            if ($normalized[$index] !== null) { $total += $normalized[$index]; $applicable++; }
        }
        if (!$applicable) throw new RuntimeException('At least one interview criterion must be applicable.');
        $stmt = $db->prepare('INSERT INTO interview_ratings (hiring_process_id, stage, evaluator_id, raw_score, applicable_count, percentage, comments, recommendation) VALUES (?,?,?,?,?,?,?,?)');
        $stmt->execute([$processId, $stage, $evaluatorId, $total, $applicable, round(($total / ($applicable * 5))*100,2), $comments, $recommendation]);
        $ratingId = (int)$db->lastInsertId();
        if($version)$db->prepare('INSERT INTO phase2_interview_rubric_snapshots(rating_id,version_id) VALUES(?,?)')->execute([$ratingId,$version]);
        $stmt = $db->prepare('INSERT INTO interview_rating_scores (rating_id, criterion_no, rating, `comment`) VALUES (?,?,?,?)');
        foreach ($normalized as $i => $value) {
            $given = $criterionComments[$i] ?? '';
            $comment = is_scalar($given) ? trim((string)$given) : '';
            $commentLength = function_exists('mb_strlen') ? mb_strlen($comment, 'UTF-8') : preg_match_all('/./us', $comment);
            if ($commentLength === false || $commentLength > 500) throw new RuntimeException('Each interviewer criterion comment must be 500 characters or fewer.');
            $stmt->execute([$ratingId, $i, $value, $comment !== '' ? $comment : null]);
        }
    }
}
