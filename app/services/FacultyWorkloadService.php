<?php
/** Term-based teaching loads; deliberately independent of legacy subject eligibility. */
class FacultyWorkloadService
{
    public static function units($value): ?float
    {
        if (!is_scalar($value) || !preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', trim((string)$value))) return null;
        $number = (float)$value;
        return $number >= 0 && $number <= 999.99 ? $number : null;
    }

    public static function allocate(PDO $db, int $facultyId, int $subjectId, int $termId, string $section, int $userId): void
    {
        $section = trim($section);
        if ($section === '' || mb_strlen($section) > 80) throw new DomainException('Enter a section name (up to 80 characters).');
        $db->beginTransaction();
        try {
            // Lock the faculty row: serializes concurrent allocations for the same faculty.
            $faculty = $db->prepare("SELECT f.id, f.position_id, f.status, f.max_teaching_units, p.department_id FROM faculty f JOIN positions p ON p.id=f.position_id WHERE f.id=? FOR UPDATE");
            $faculty->execute([$facultyId]);
            $f = $faculty->fetch(PDO::FETCH_ASSOC);
            if (!$f || $f['status'] !== 'active') throw new DomainException('Select an active faculty member.');
            if ($f['max_teaching_units'] === null) throw new DomainException('Set the faculty teaching-load limit before assigning sections.');
            $target = $db->prepare("SELECT ds.credit_units, ds.is_active, t.department_id, t.is_active AS term_active FROM department_subjects ds JOIN academic_terms t ON t.id=? AND t.department_id=ds.department_id JOIN position_subjects ps ON ps.subject_id=ds.id AND ps.position_id=? WHERE ds.id=?");
            $target->execute([$termId, (int)$f['position_id'], $subjectId]);
            $s = $target->fetch(PDO::FETCH_ASSOC);
            if (!$s || (int)$s['department_id'] !== (int)$f['department_id'] || !(int)$s['is_active'] || !(int)$s['term_active']) throw new DomainException('Select an eligible active subject in the department’s active term.');
            $units = (float)$s['credit_units'];
            if ($units <= 0) throw new DomainException('Set the subject’s credit units before assigning it.');
            $total = $db->prepare('SELECT COALESCE(SUM(assigned_units),0) FROM faculty_teaching_assignments WHERE faculty_id=? AND academic_term_id=?');
            $total->execute([$facultyId, $termId]);
            if ((float)$total->fetchColumn() + $units > (float)$f['max_teaching_units'] + 0.0001) throw new DomainException('Teaching load exceeded: this section would exceed the faculty member’s unit limit.');
            $add = $db->prepare('INSERT INTO faculty_teaching_assignments (faculty_id,subject_id,academic_term_id,section_name,assigned_units,assigned_by) VALUES (?,?,?,?,?,?)');
            $add->execute([$facultyId,$subjectId,$termId,$section,$units,$userId]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($e instanceof PDOException && $e->getCode() === '23000') throw new DomainException('That subject and section already has an assigned faculty member.');
            throw $e;
        }
    }
}
