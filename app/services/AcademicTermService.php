<?php
/** One institution-wide calendar, backed by existing department term rows.
 * Keep department term IDs stable: faculty teaching assignments reference them. */
final class AcademicTermService
{
    public static function terms(PDO $db): array
    {
        return $db->query("SELECT academic_year, term_name,
            MIN(start_date) AS start_date, MAX(end_date) AS end_date,
            COUNT(DISTINCT start_date) AS distinct_starts,
            COUNT(DISTINCT end_date) AS distinct_ends,
            COUNT(*) AS department_count,
            SUM(CASE WHEN start_date IS NOT NULL AND end_date IS NOT NULL THEN 1 ELSE 0 END) AS dated_count,
            SUM(CASE WHEN is_active=1 THEN 1 ELSE 0 END) AS active_count
            FROM academic_terms GROUP BY academic_year, term_name
            ORDER BY active_count DESC, academic_year DESC, start_date DESC, term_name DESC")->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function hasDateConflict(array $term): bool
    {
        return (int)$term['distinct_starts'] > 1 || (int)$term['distinct_ends'] > 1
            || ($term['start_date'] && $term['end_date'] && $term['start_date'] > $term['end_date']);
    }

    public static function lock(PDO $db): void
    {
        if ((int)$db->query("SELECT GET_LOCK(CONCAT('fhs-term:', LEFT(SHA2(DATABASE(),256),48)), 15)")->fetchColumn() !== 1) {
            throw new RuntimeException('Academic calendar is busy. Please retry.');
        }
    }

    public static function unlock(PDO $db): void
    {
        try { $db->query("SELECT RELEASE_LOCK(CONCAT('fhs-term:', LEFT(SHA2(DATABASE(),256),48)))"); }
        catch (Throwable $e) { error_log('Calendar lock release: '.$e->getMessage()); }
    }

    private static function validDate(string $value): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value && $value >= '1000-01-01';
    }

    /** The caller must authorize Academic Head and verify CSRF before calling. */
    public static function save(PDO $db, string $action, string $year, string $name, string $start, string $end, int $userId): void
    {
        if (!in_array($action, ['activate_term','save_term_dates'], true)) throw new DomainException('Unknown calendar action.');
        if (!preg_match('/^\d{4}-\d{4}$/D', $year) || (int)substr($year,0,4)<1000 || (int)substr($year,5)!==(int)substr($year,0,4)+1 || $name==='' || mb_strlen($name)>60) {
            throw new DomainException('Provide a valid academic year (e.g. 2026-2027) and term name.');
        }
        if (!self::validDate($start) || !self::validDate($end) || $start>$end) throw new DomainException('Enter valid semester start and end dates.');
        self::lock($db);
        try {
            $db->beginTransaction();
            // Lock all departments during synchronization. New departments use the same calendar lock.
            $departments = $db->query('SELECT id FROM departments ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
            if (!$departments) throw new DomainException('Create at least one department before managing academic terms.');
            $find = $db->prepare('SELECT COUNT(*) FROM academic_terms WHERE academic_year=? AND term_name=?');
            $find->execute([$year,$name]);
            if ($action==='save_term_dates' && !(int)$find->fetchColumn()) throw new DomainException('Academic term not found.');
            // Distinct terms must not overlap; date boundaries are inclusive.
            $overlap = $db->prepare('SELECT academic_year,term_name FROM academic_terms WHERE NOT (academic_year=? AND term_name=?) AND start_date IS NOT NULL AND end_date IS NOT NULL AND start_date<=? AND end_date>=? LIMIT 1');
            $overlap->execute([$year,$name,$end,$start]);
            if ($other=$overlap->fetch(PDO::FETCH_ASSOC)) throw new DomainException('Dates overlap '.$other['academic_year'].' · '.$other['term_name'].'.');
            if ($action==='activate_term') {
                $db->exec('UPDATE academic_terms SET is_active=0 WHERE is_active=1');
                $insert=$db->prepare('INSERT INTO academic_terms (department_id,academic_year,term_name,is_active,created_by,start_date,end_date) VALUES (?,?,?,1,?,?,?) ON DUPLICATE KEY UPDATE is_active=1,start_date=VALUES(start_date),end_date=VALUES(end_date)');
                foreach ($departments as $id) $insert->execute([(int)$id,$year,$name,$userId,$start,$end]);
            } else {
                // Historical edits update matching records only; no historical workloads are created or moved.
                $db->prepare('UPDATE academic_terms SET start_date=?,end_date=? WHERE academic_year=? AND term_name=?')->execute([$start,$end,$year,$name]);
                // A single active institutional term can safely be synchronized to missing departments.
                $active=$db->query('SELECT academic_year,term_name FROM academic_terms WHERE is_active=1 GROUP BY academic_year,term_name')->fetchAll(PDO::FETCH_ASSOC);
                if (count($active)===1 && strcasecmp($active[0]['academic_year'],$year)===0 && strcasecmp($active[0]['term_name'],$name)===0) {
                    $insert=$db->prepare('INSERT INTO academic_terms (department_id,academic_year,term_name,is_active,created_by,start_date,end_date) VALUES (?,?,?,1,?,?,?) ON DUPLICATE KEY UPDATE is_active=1,start_date=VALUES(start_date),end_date=VALUES(end_date)');
                    foreach ($departments as $id) $insert->execute([(int)$id,$year,$name,$userId,$start,$end]);
                }
            }
            $db->prepare('INSERT INTO audit_logs (user_id,action,table_name,description) VALUES (?,?,?,?)')->execute([$userId,$action==='activate_term'?'ACADEMIC_TERM_ACTIVATED':'ACADEMIC_TERM_DATES_UPDATED','academic_terms',"Institutional term {$year} · {$name}: {$start} to {$end}."]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        } finally { self::unlock($db); }
    }

    /** Called inside the department creation transaction with calendar lock held. */
    public static function inheritActiveTerm(PDO $db, int $departmentId): void
    {
        $active=array_values(array_filter(self::terms($db), static fn($t)=>(int)$t['active_count']>0));
        // Do not guess which term is intended when legacy departmental calendars disagree.
        if (count($active)!==1 || self::hasDateConflict($active[0])) return;
        $term=$active[0];
        $db->prepare('INSERT INTO academic_terms (department_id,academic_year,term_name,is_active,created_by,start_date,end_date) VALUES (?,?,?,1,NULL,?,?)')->execute([$departmentId,$term['academic_year'],$term['term_name'],$term['start_date'],$term['end_date']]);
    }
}
