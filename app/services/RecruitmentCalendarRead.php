<?php
require_once __DIR__.'/../helpers/access.php';
/** Shared, read-only calendar source for calendar and dashboard. */
final class RecruitmentCalendarRead {
 public static function rows(PDO $db,string $start,?string $end=null): array {
    $sql = "SELECT a.hiring_process_id, a.stage, a.scheduled_at, a.arrangement_mode,
                   a.venue, a.arrangement_status, p.first_name, p.last_name
            FROM hiring_stage_arrangements a
            JOIN hiring_processes hp ON hp.id = a.hiring_process_id
            JOIN applications ap ON ap.id = hp.application_id
            JOIN applicants p ON p.id = ap.applicant_id
            WHERE a.scheduled_at >= ? AND (? IS NULL OR a.scheduled_at < ?)
              AND a.arrangement_status = 'scheduled' AND ap.status='active' AND hp.current_stage NOT IN ('dormant','pending_resumption','denied','approved','pull')
            UNION ALL
            SELECT d.hiring_process_id, 'teaching_demo' AS stage, d.scheduled_at,
                   'onsite' AS arrangement_mode, NULL AS venue, d.status AS arrangement_status,
                   p.first_name, p.last_name
            FROM teaching_demos d
            JOIN hiring_processes hp ON hp.id = d.hiring_process_id
            JOIN applications ap ON ap.id = hp.application_id
            JOIN applicants p ON p.id = ap.applicant_id
            WHERE d.scheduled_at >= ? AND (? IS NULL OR d.scheduled_at < ?) AND d.status = 'scheduled' AND ap.status='active' AND hp.current_stage NOT IN ('dormant','pending_resumption','denied','approved','pull')
              AND NOT EXISTS (
                  SELECT 1 FROM hiring_stage_arrangements a
                  WHERE a.hiring_process_id = d.hiring_process_id AND a.stage = 'teaching_demo'
              )
            UNION ALL
            SELECT x.hiring_process_id, 'hr_examination' AS stage, x.scheduled_at,
                   'onsite' AS arrangement_mode, x.venue, 'scheduled' AS arrangement_status,
                   p.first_name,p.last_name
            FROM hr_examinations x
            JOIN hiring_processes hp ON hp.id=x.hiring_process_id
            JOIN applications ap ON ap.id=hp.application_id
            JOIN applicants p ON p.id=ap.applicant_id
            WHERE x.scheduled_at >= ? AND (? IS NULL OR x.scheduled_at < ?) AND x.result IS NULL AND hp.current_stage='hr_processing' AND ap.status='active' AND hp.current_stage NOT IN ('dormant','pending_resumption','denied','approved','pull')
              AND NOT EXISTS (SELECT 1 FROM hiring_stage_arrangements a WHERE a.hiring_process_id=x.hiring_process_id AND a.stage='hr_examination' AND a.arrangement_status='scheduled')
            ORDER BY scheduled_at, last_name, first_name";
    $q=$db->prepare($sql);
    $q->execute([$start,$end,$end,$start,$end,$end,$start,$end,$end]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if(accessRole()==='school administrator') $rows=array_values(array_filter($rows,static fn($row)=>canViewProcess($db,(int)$row['hiring_process_id'])));
    return $rows;
 }
}
