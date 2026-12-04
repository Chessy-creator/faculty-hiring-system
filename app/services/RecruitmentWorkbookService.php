<?php
/**
 * Standalone, read-only recruitment XLSX export.
 * Uses OOXML inline strings and a small ZIP fallback for shared hosts without ZipArchive.
 * No Composer dependency, macros, SQL writes or temporary public files.
 */
final class RecruitmentWorkbookService
{
    private static function xml(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value);
        return htmlspecialchars($clean ?? '', ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function col(int $number): string
    {
        $output = '';
        for ($i = $number + 1; $i > 0; $i = intdiv($i - 1, 26)) {
            $output = chr(65 + ($i - 1) % 26) . $output;
        }
        return $output;
    }

    private static function cell($value, int $column, int $row, int $style = 0): string
    {
        $ref = self::col($column) . $row;
        if ($value !== null && (is_int($value) || is_float($value)) && is_finite((float)$value)) {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
        }
        // All user-generated text is written as inline string, never executable Excel formulas.
        $text = (string)($value ?? '');
        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml($text) . '</t></is></c>';
    }

    private static function sheet(array $spec): string
    {
        $headings = $spec['headings'];
        $count = count($headings);
        $lastCol = self::col($count - 1);
        $rows = $spec['rows'];
        $lastRow = max(5, 4 + count($rows));
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $xml .= '<dimension ref="A1:' . $lastCol . $lastRow . '"/>';
        $xml .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        $xml .= '<sheetFormatPr defaultRowHeight="17"/>';
        $xml .= '<cols>';
        foreach ($spec['widths'] as $i => $width) {
            $n = $i + 1;
            $xml .= '<col min="' . $n . '" max="' . $n . '" width="' . max(12, min(80, $width)) . '" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>';
        $xml .= '<row r="1" ht="34" customHeight="1">' . self::cell($spec['name'], 0, 1, 1) . '</row>';
        $xml .= '<row r="2" ht="28" customHeight="1">' . self::cell($spec['subtitle'], 0, 2, 2) . '</row>';
        $xml .= '<row r="3" ht="9" customHeight="1"/>';
        $xml .= '<row r="4" ht="27" customHeight="1">';
        foreach ($headings as $i => $heading) {
            $xml .= self::cell($heading, $i, 4, 3);
        }
        $xml .= '</row>';
        foreach ($rows as $j => $row) {
            $line = $j + 5;
            $style = $j % 2 ? 4 : 5;
            $xml .= '<row r="' . $line . '" ht="22" customHeight="1">';
            for ($i = 0; $i < $count; $i++) {
                $value = $row[$i] ?? '';
                $xml .= self::cell($value, $i, $line, $style);
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData><mergeCells count="2"><mergeCell ref="A1:' . $lastCol . '1"/><mergeCell ref="A2:' . $lastCol . '2"/></mergeCells>';
        $xml .= '<autoFilter ref="A4:' . $lastCol . $lastRow . '"/>';
        $xml .= '<pageMargins left="0.25" right="0.25" top="0.55" bottom="0.55" header="0.2" footer="0.2"/>';
        $xml .= '</worksheet>';
        return $xml;
    }

    private static function package(array $entries): string
    {
        if (class_exists('ZipArchive')) {
            $temporary = tempnam(sys_get_temp_dir(), 'fh_report_');
            if ($temporary === false) {
                throw new RuntimeException('Cannot create report workbook.');
            }
            try {
                $zip = new ZipArchive();
                if ($zip->open($temporary, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                    throw new RuntimeException('Cannot open report workbook archive.');
                }
                foreach ($entries as $name => $bytes) {
                    if (!$zip->addFromString($name, $bytes)) {
                        $zip->close();
                        throw new RuntimeException('Cannot save report workbook sheet.');
                    }
                }
                if (!$zip->close()) {
                    throw new RuntimeException('Cannot finish report workbook.');
                }
                $bytes = file_get_contents($temporary);
                if ($bytes === false) {
                    throw new RuntimeException('Cannot read generated report.');
                }
                return $bytes;
            } finally {
                @unlink($temporary);
            }
        }
        // ZIP STORE method — supported without ZipArchive or Composer (as with PIS XLSX).
        $local = '';
        $central = '';
        $count = 0;
        foreach ($entries as $name => $data) {
            $offset = strlen($local);
            $size = strlen($data);
            $nameLength = strlen($name);
            $crc = (int)sprintf('%u', crc32($data));
            $local .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, $nameLength, 0) . $name . $data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $size, $size, $nameLength, 0, 0, 0, 0, 0, $offset) . $name;
            $count++;
        }
        return $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($local), 0);
    }

    private static function workbook(array $specs): string
    {
        $entries = [];
        $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $sheets = '';
        $relationships = '';
        foreach ($specs as $i => $spec) {
            $n = $i + 1;
            $entries['xl/worksheets/sheet' . $n . '.xml'] = self::sheet($spec);
            $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheets .= '<sheet name="' . self::xml($spec['name']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $relationships .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        }
        $styleId = count($specs) + 1;
        $relationships .= '<Relationship Id="rId' . $styleId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        $types .= '</Types>';
        $entries['[Content_Types].xml'] = $types;
        $entries['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
        $entries['xl/workbook.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets>' . $sheets . '</sheets></workbook>';
        $entries['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relationships . '</Relationships>';
        // Built-in styles only: no external fonts, VBA, formulas or remote connections.
        $entries['xl/styles.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="3"><font><sz val="11"/><name val="Aptos"/><color rgb="FF334155"/></font><font><b/><sz val="16"/><name val="Aptos Display"/><color rgb="FFFFFFFF"/></font><font><b/><sz val="11"/><name val="Aptos"/><color rgb="FFFFFFFF"/></font></fonts>'
            . '<fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF172C50"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FF2563EB"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF1F5FB"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="hair"><color rgb="FFE2E8F0"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="6">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFill="1" applyFont="1" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="4" borderId="0" xfId="0" applyFill="1" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFill="1" applyFont="1" applyAlignment="1"><alignment vertical="center" indent="1" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyAlignment="1"><alignment vertical="center" indent="1"/></xf>'
            . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
        return self::package($entries);
    }

    public static function build(array $analytics, string $startDate, string $endDate, string $scope): string
    {
        $subtitle = $startDate . ' to ' . $endDate . '   |   ' . $scope;
        $r = $analytics['registration'];
        $s = $analytics['received'];
        $d = $analytics['completed_decisions'];
        $t = $analytics['timing'];
        $ratio = static fn(int $value, int $total): string => $total > 0 ? number_format(100 * $value / $total, 1) . '%' : '—';
        $summary = [
            ['Reporting period', $startDate . ' to ' . $endDate, 'Dates use the recruitment system reporting timezone.'],
            ['Department scope', $scope, 'All figures respect the selected department and the signed-in user\'s assigned access.'],
            ['Submissions received', $s['total'], 'Outlook and submitted web intake records; not unique people.'],
            ['Outlook submissions', $s['outlook'], 'Received through the connected mailbox.'],
            ['Web submissions', $s['web'], 'Web registration submissions after final submission.'],
            ['Excluded submissions', $s['excluded'], 'Included in submissions received.'],
            ['Official registrations', $r['registered'], 'Applications officially registered during the selected period.'],
            ['Unique registered applicants', $r['unique_applicants'], 'Distinct applicants in the registration cohort.'],
            ['Cohort hired', $r['hired'], 'Current effective outcome of applications registered in period.'],
            ['Cohort denied', $r['rejected'], 'Current effective outcome.'],
            ['Cohort PULL / reserved', $r['reserved'], 'Current effective outcome.'],
            ['Cohort withdrawn', $r['withdrawn'], 'Current effective outcome.'],
            ['Cohort in progress', $r['active'], 'Current effective outcome.'],
            ['Cohort hired share', $ratio($r['hired'], $r['registered']), 'Hired among applications registered in period, not completed-decision conversion.'],
            ['Hired decisions completed', $d['hired'], 'Hiring workflows completed during the period, regardless of registration date.'],
            ['Denied decisions completed', $d['rejected'], 'Hiring workflows completed during the period.'],
            ['Reserved decisions completed', $d['reserved'], 'Hiring workflows completed during the period.'],
            ['Decisions with usable duration', $t['measurable'], 'Completed in period; timestamps differ by at least one second.'],
            ['Decisions completed within 24 hours', $t['within_day'], 'Of completed decisions with usable duration.'],
            ['Within-one-day rate', $ratio($t['within_day'], $t['measurable']), 'Denominator excludes zero-duration or missing timestamps.'],
            ['Average hours to decision', $t['average_hours'] === null ? '—' : $t['average_hours'], 'Mean for decisions completed in period with usable duration.'],
            ['Durations not measurable', $t['unmeasurable'], 'Includes zero-duration seeded/test history; these cannot substantiate a one-day result.'],
        ];
        $trend = [];
        foreach ($analytics['trend'] as $row) {
            $trend[] = [$row['label'], $row['received'], $row['registered']];
        }
        $departments = [];
        foreach ($analytics['departments'] as $row) {
            $departments[] = [$row['name'], $row['registered'], $row['hired'], $row['rejected'], $row['reserved'], $row['withdrawn'], $row['active'], $ratio($row['hired'], $row['registered'])];
        }
        $positions = [];
        foreach ($analytics['positions'] as $row) {
            $positions[] = [$row['department'], $row['position'], $row['registered'], $row['hired'], $row['rejected'], $row['reserved'], $row['withdrawn'], $row['active'], $ratio($row['hired'], $row['registered'])];
        }
        $assessments = [];
        foreach ($analytics['stage_activity'] as $row) {
            $assessments[] = [$row['stage'], $row['recorded'], $row['positive'], $row['negative'], $row['other']];
        }
        $pipeline = [];
        foreach ($analytics['stages'] as $row) {
            $pipeline[] = [ucwords(str_replace('_', ' ', $row['stage'])), (int)$row['total']];
        }
        return self::workbook([
            ['name' => 'Overview', 'subtitle' => $subtitle, 'headings' => ['Metric', 'Value', 'Definition / scope'], 'widths' => [38, 30, 78], 'rows' => $summary],
            ['name' => 'Recruitment Trend', 'subtitle' => $subtitle, 'headings' => ['Period', 'Submissions received', 'Official registrations'], 'widths' => [30, 27, 30], 'rows' => $trend],
            ['name' => 'Departments', 'subtitle' => $subtitle, 'headings' => ['Department', 'Registered', 'Hired', 'Denied', 'PULL / Reserved', 'Withdrawn', 'In progress', 'Hired share'], 'widths' => [32, 16, 16, 16, 21, 18, 19, 20], 'rows' => $departments],
            ['name' => 'Positions', 'subtitle' => $subtitle, 'headings' => ['Department', 'Position', 'Registered', 'Hired', 'Denied', 'PULL / Reserved', 'Withdrawn', 'In progress', 'Hired share'], 'widths' => [28, 35, 16, 14, 14, 22, 17, 19, 20], 'rows' => $positions],
            ['name' => 'Stage Assessments', 'subtitle' => $subtitle, 'headings' => ['Assessment (per form)', 'Recorded', 'Positive / passed', 'Negative / failed', 'Other / reserved'], 'widths' => [46, 17, 23, 23, 24], 'rows' => $assessments],
            ['name' => 'Active Pipeline', 'subtitle' => $subtitle, 'headings' => ['Current stage of period registrations', 'Applications in progress'], 'widths' => [50, 27], 'rows' => $pipeline],
        ]);
    }

    public static function send(array $analytics, string $startDate, string $endDate, string $scope): void
    {
        $bytes = self::build($analytics, $startDate, $endDate, $scope);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="Recruitment_Analytics_' . $startDate . '_to_' . $endDate . '.xlsx"');
        header('Content-Length: ' . strlen($bytes));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo $bytes;
    }
}
