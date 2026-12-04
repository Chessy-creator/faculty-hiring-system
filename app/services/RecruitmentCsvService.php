<?php
/**
 * Readable, Excel-compatible CSV export for recruitment analytics.
 * CSV is a plain-text format: sections and table columns can be organized here,
 * but column widths, colors, and multiple sheets cannot be saved in CSV.
 */
final class RecruitmentCsvService
{
    private const LABELS = [
        'hr_processing' => 'Faculty Examination',
        'teaching_demo' => 'Teaching Demonstration',
        'program_head_initial_interview' => 'Program Head Interview',
        'program_head_review' => 'Program Head Review',
        'academic_head_interview' => 'Academic Head Interview',
        'academic_head_review' => 'Academic Head Review',
        'school_administration_interview' => 'School Administrator Interview',
        'admin_review' => 'School Administrator Review',
        'not_started' => 'Not Yet Started',
    ];

    /** Prepare a value for an Excel-compatible CSV cell (including formula injection defense). */
    private static function safe($value)
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        $text = (string)$value;
        // Preserve text; never let untrusted database labels execute as spreadsheet formulas.
        if (preg_match('/^\s*[=+\-@]/u', $text)) {
            $text = "'" . $text;
        }
        return $text;
    }

    /** Place columns at deliberate positions, leaving room for labels to remain readable. */
    private static function row($output, array $cells): void
    {
        if ($cells === []) {
            fputcsv($output, ['']);
            return;
        }
        $row = array_fill(0, max(array_keys($cells)) + 1, '');
        foreach ($cells as $column => $value) {
            $row[(int)$column] = self::safe($value);
        }
        // Disable the proprietary backslash escaping; double quotes are escaped as RFC 4180.
        fputcsv($output, $row, ',', '"', '');
    }

    private static function heading($output, string $title, array $columns): void
    {
        self::row($output, []);
        self::row($output, [0 => strtoupper($title)]);
        self::row($output, $columns);
    }

    private static function stageName(string $stage): string
    {
        return self::LABELS[$stage] ?? ucwords(str_replace('_', ' ', $stage));
    }

    /**
     * Returns CSV bytes so a focused test can validate the actual download content.
     * All analytics are already scoped to the requesting user's authorized departments.
     */
    public static function render(array $analytics, string $startDate, string $endDate, string $scope): string
    {
        $output = fopen('php://temp', 'w+');
        if ($output === false) {
            throw new RuntimeException('Unable to prepare recruitment CSV report.');
        }

        fwrite($output, "\xEF\xBB\xBF"); // Excel-compatible UTF-8.
        self::row($output, [0 => 'FACULTY HIRING - RECRUITMENT REPORT']);
        self::row($output, [0 => 'Reporting period', 3 => $startDate . ' to ' . $endDate]);
        self::row($output, [0 => 'Department scope', 3 => $scope]);

        $received = $analytics['received'];
        $registration = $analytics['registration'];
        $decisions = $analytics['completed_decisions'];
        $timing = $analytics['timing'];
        $registered = (int)$registration['registered'];

        self::heading($output, 'Report overview', [0 => 'Metric', 3 => 'Count']);
        foreach ([
            'Submissions received' => $received['total'],
            'Official registrations' => $registration['registered'],
            'Unique applicants' => $registration['unique_applicants'],
            'Hired (cohort)' => $registration['hired'],
            'Denied (cohort)' => $registration['rejected'],
            'Reserved (cohort)' => $registration['reserved'],
            'Withdrawn (cohort)' => $registration['withdrawn'],
            'Still in progress' => $registration['active'],
        ] as $name => $value) {
            self::row($output, [0 => $name, 3 => (int)$value]);
        }

        self::heading($output, 'Submission channels', [0 => 'Channel', 3 => 'Submissions']);
        foreach ([
            'Outlook intake' => $received['outlook'],
            'Online registration' => $received['web'],
            'Excluded submissions' => $received['excluded'],
        ] as $name => $value) {
            self::row($output, [0 => $name, 3 => (int)$value]);
        }

        self::heading($output, 'Registration cohort outcomes', [0 => 'Outcome', 3 => 'Applicants', 4 => 'Share (%)']);
        foreach ([
            'Hired' => 'hired', 'Denied' => 'rejected', 'Reserved' => 'reserved',
            'Withdrawn' => 'withdrawn', 'In progress' => 'active',
        ] as $name => $key) {
            $count = (int)$registration[$key];
            self::row($output, [0 => $name, 3 => $count, 4 => $registered > 0 ? round(100 * $count / $registered, 1) : '']);
        }

        self::heading($output, 'Decisions completed in period', [0 => 'Decision', 3 => 'Applicants']);
        foreach (['Hired' => 'hired', 'Denied' => 'rejected', 'Reserved' => 'reserved'] as $name => $key) {
            self::row($output, [0 => $name, 3 => (int)$decisions[$key]]);
        }

        self::heading($output, 'One-day recruitment timing', [0 => 'Measure', 3 => 'Value']);
        foreach ([
            'Completed decisions' => (int)$timing['completed'],
            'Measurable decisions' => (int)$timing['measurable'],
            'Within 24 hours' => (int)$timing['within_day'],
            'Duration unavailable' => (int)$timing['unmeasurable'],
            'Average hours' => $timing['average_hours'],
        ] as $name => $value) {
            self::row($output, [0 => $name, 3 => $value]);
        }
        $measurable = (int)$timing['measurable'];
        self::row($output, [0 => 'Within 24 hours (%)', 3 => $measurable > 0 ? round(100 * (int)$timing['within_day'] / $measurable, 1) : '']);

        self::heading($output, 'Recruitment trend', [0 => 'Period', 3 => 'Submissions', 4 => 'Registrations']);
        if (empty($analytics['trend'])) {
            self::row($output, [0 => 'No records']);
        }
        foreach ($analytics['trend'] as $record) {
            self::row($output, [0 => $record['label'] ?: $record['key'], 3 => (int)$record['received'], 4 => (int)$record['registered']]);
        }

        self::heading($output, 'Active recruitment pipeline', [0 => 'Current stage', 3 => 'Applicants']);
        if (empty($analytics['stages'])) {
            self::row($output, [0 => 'No active applicants']);
        }
        foreach ($analytics['stages'] as $record) {
            self::row($output, [0 => self::stageName((string)$record['stage']), 3 => (int)$record['total']]);
        }

        self::heading($output, 'Department outcomes', [
            0 => 'Department', 3 => 'Registered', 4 => 'Hired', 5 => 'Denied',
            6 => 'Reserved', 7 => 'Withdrawn', 8 => 'In progress',
        ]);
        foreach ($analytics['departments'] as $record) {
            self::row($output, [
                0 => $record['name'], 3 => (int)$record['registered'], 4 => (int)$record['hired'],
                5 => (int)$record['rejected'], 6 => (int)$record['reserved'],
                7 => (int)$record['withdrawn'], 8 => (int)$record['active'],
            ]);
        }
        if (empty($analytics['departments'])) {
            self::row($output, [0 => 'No records']);
        }

        self::heading($output, 'Position outcomes', [
            0 => 'Department', 3 => 'Position', 6 => 'Registered', 7 => 'Hired',
            8 => 'Denied', 9 => 'Reserved', 10 => 'Withdrawn', 11 => 'In progress',
        ]);
        foreach ($analytics['positions'] as $record) {
            self::row($output, [
                0 => $record['department'], 3 => $record['position'],
                6 => (int)$record['registered'], 7 => (int)$record['hired'],
                8 => (int)$record['rejected'], 9 => (int)$record['reserved'],
                10 => (int)$record['withdrawn'], 11 => (int)$record['active'],
            ]);
        }
        if (empty($analytics['positions'])) {
            self::row($output, [0 => 'No records']);
        }

        self::heading($output, 'Recorded stage assessments', [
            0 => 'Assessment stage', 3 => 'Forms', 4 => 'Positive', 5 => 'Negative', 6 => 'Other',
        ]);
        foreach ($analytics['stage_activity'] as $record) {
            self::row($output, [
                0 => $record['stage'], 3 => (int)$record['recorded'],
                4 => (int)$record['positive'], 5 => (int)$record['negative'], 6 => (int)$record['other'],
            ]);
        }
        if (empty($analytics['stage_activity'])) {
            self::row($output, [0 => 'No assessments recorded']);
        }

        self::row($output, []);
        self::row($output, [0 => 'REPORT DEFINITIONS']);
        self::row($output, [0 => 'Submissions are counted by received or submitted date.']);
        self::row($output, [0 => 'Cohort outcomes describe applications registered during the selected period.']);
        self::row($output, [0 => 'Completed decisions are counted by the date the decision was completed.']);
        self::row($output, [0 => 'Assessment results count recorded forms; demonstration evaluators may submit separate forms.']);
        self::row($output, [0 => 'Processing time excludes missing or zero-length timestamp intervals.']);

        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);
        if ($csv === false) {
            throw new RuntimeException('Unable to complete recruitment CSV report.');
        }
        return $csv;
    }

    public static function send(array $analytics, string $startDate, string $endDate, string $scope): void
    {
        $csv = self::render($analytics, $startDate, $endDate, $scope);
        header('Content-Type: text/csv; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="Recruitment_Report_' . $startDate . '_to_' . $endDate . '.csv"');
        echo $csv;
    }
}
