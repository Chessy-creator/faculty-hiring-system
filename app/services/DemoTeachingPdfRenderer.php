<?php
/**
 * Paginated, dependency-free rendering of FSD-2003-004's Demo Teaching Form layout.
 * The institutional EVAL/TEMP final rating is deliberately not inferred from the
 * application's normalized 0-100 indicator.
 */
final class DemoTeachingPdfRenderer
{
    private const PAGE_W = 595.28;
    private const PAGE_H = 841.89;
    private array $commands = [];

    private static function ascii(string $value): string
    {
        $text = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $text = ($text !== false ? $text : $value);
        return preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    }

    private static function esc(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::ascii($text));
    }

    private function line(float $x1, float $y1, float $x2, float $y2, float $thickness = .5): void
    {
        $this->commands[] = sprintf('%.2F w %.2F %.2F m %.2F %.2F l S', $thickness, $x1, self::PAGE_H - $y1, $x2, self::PAGE_H - $y2);
    }

    private function rect(float $x, float $y, float $w, float $h, bool $fill = false): void
    {
        $this->commands[] = sprintf('%.2F %.2F %.2F %.2F re %s', $x, self::PAGE_H - $y - $h, $w, $h, $fill ? 'f' : 'S');
    }

    private function grey(float $value): void { $this->commands[] = sprintf('%.3F g', $value); }
    private function stroke(float $value): void { $this->commands[] = sprintf('%.3F G', $value); }

    private function text(float $x, float $y, string $str, float $size = 9, bool $bold = false): void
    {
        $font = $bold ? 'F2' : 'F1';
        $this->commands[] = sprintf('BT /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET', $font, $size, $x, self::PAGE_H - $y, self::esc($str));
    }

    /** Word-wrap for fixed-width Helvetica to keep evaluator remarks inside their boxes. */
    private function wrapped(string $str, int $chars): array
    {
        $output = [];
        foreach (preg_split('/\R/u', $str) ?: [''] as $paragraph) {
            foreach (explode("\n", wordwrap(self::ascii($paragraph), $chars, "\n", true)) as $segment) {
                $output[] = $segment;
            }
        }
        return $output;
    }

    private function labelValue(float $x, float $y, string $label, string $value, int $limit): void
    {
        $this->text($x, $y, $label, 8.2);
        $value = self::ascii($value);
        $parts = explode("\n", wordwrap($value, $limit, "\n", true));
        if (count($parts) <= 1) {
            $this->text($x + 117, $y, $parts[0] ?? '', 8.3, true);
            return;
        }
        $last = implode(' ', array_slice($parts, 1));
        if (strlen($last) > $limit) $last = substr($last, 0, $limit - 3) . '...';
        $this->text($x + 117, $y - 4, $parts[0], 7.6, true);
        $this->text($x + 117, $y + 6, $last, 7.6, true);
    }

    /**
     * @param array $data applicant, evaluator, course, date, score, recommendation, comments
     * @param array $groups Ordered groups: [['label'=>'I. Communication Skills','rows'=>[['name'=>'...', 'score'=>5|null], ...]], ...]
     */
    public function render(array $data, array $groups): string
    {
        $this->commands = [];
        $this->grey(0); $this->stroke(.30);
        $this->commands[] = '0.12 0.34 0.65 rg';
        $this->text(37, 42, 'STI', 26, true);
        $this->grey(0);
        $this->text(210, 39, 'DEMO TEACHING FORM', 16, true);
        $this->text(439, 50, 'FSD-2003-004', 7);

        // Printed form's identity block. No false signature or EVAL/TEMP rating.
        $this->rect(35, 58, 525, 107);
        $this->line(298, 58, 298, 165);
        $this->labelValue(44, 79, 'Name of Applicant:', (string)($data['applicant'] ?? ''), 26);
        $this->labelValue(44, 104, 'Course/Description:', (string)($data['course'] ?? ''), 25);
        $this->labelValue(44, 129, 'STI School:', 'MARIKINA', 25);
        $this->labelValue(44, 154, 'Date of Demo:', (string)($data['date'] ?? ''), 25);
        $this->labelValue(307, 79, 'Name of Evaluator:', (string)($data['evaluator'] ?? ''), 23);
        $this->labelValue(307, 117, 'Signature:', '________________________', 24);
        $this->labelValue(307, 154, 'Final Rating:', 'See EVAL/TEMP note', 24);

        // Official rating scale and instruction block.
        $this->grey(.89); $this->rect(35, 174, 525, 16, true); $this->grey(0);
        $this->rect(35, 174, 525, 86);
        $this->text(230, 185, 'Criteria for Rating', 9, true);
        $this->line(35, 190, 560, 190);
        $this->text(43, 202, '5 = Excellent', 8);
        $this->text(218, 202, '4 = Exceeds Requirements', 8);
        $this->text(415, 202, '3 = Meets requirements', 8);
        $this->text(43, 214, '2 = Meets minimum requirements sometimes', 7.6);
        $this->text(294, 214, '1 = Does not meet requirements', 7.6);
        $this->text(496, 214, 'N/A', 8);
        $this->line(35, 218, 560, 218);
        $this->text(43, 230, 'IMPORTANT: Do not rate criteria that were not manifested; use N/A.', 7.8, true);
        $this->text(43, 241, 'Scores are inputs to the institutional EVAL/TEMP worksheet (FTA Form 97-04).', 7.8);
        $this->text(43, 252, 'In the printed matrix, a blank rating cell row denotes N/A.', 7.8);

        // Exact paper-style criterion structure, with 5/4/3/2/1/N/A columns.
        $x = 35; $right = 560; $split = 382; $colW = ($right - $split) / 6;
        $y = 269; $headH = 31; $groupH = 15; $rowH = 18;
        $pages = [];
        $footer = function () use ($data): void {
            $this->text(36, 827, 'FSD-2003-004 Faculty Recruitment - Demo Teaching Form', 7.3);
            $this->text(305, 827, 'System score: ' . number_format((float)($data['score'] ?? 0), 2) . '/100 (not EVAL/TEMP final rating)', 7.0);
        };
        $nextPage = function () use (&$pages, &$y, $data, $footer): void {
            $footer();
            $pages[] = $this->commands;
            $this->commands = [];
            $this->grey(0); $this->stroke(.30);
            $this->text(36, 43, 'STI - DEMO TEACHING FORM (CONTINUED)', 15, true);
            $this->text(36, 65, 'Applicant: ' . (string)($data['applicant'] ?? ''), 9);
            $this->text(36, 80, 'Evaluator: ' . (string)($data['evaluator'] ?? ''), 9);
            $this->line(36, 92, 560, 92);
            $y = 102;
        };
        $tableHeader = function () use (&$y, $x, $right, $split, $colW, $headH): void {
            $this->rect($x, $y, $right - $x, $headH);
            $this->line($split, $y, $split, $y + $headH);
            $this->text(122, $y + 21, 'EVALUATION CRITERIA', 11, true);
            $this->text(416, $y + 12, 'RATE (please check)', 8.7, true);
            $this->line($split, $y + 16, $right, $y + 16);
            foreach ([5, 4, 3, 2, 1, 'N/A'] as $i => $n) {
                $this->text($split + $i * $colW + ($n === 'N/A' ? 7 : 12), $y + 28, (string)$n, 8.6, true);
                if ($i) $this->line($split + $i * $colW, $y + 16, $split + $i * $colW, $y + $headH);
            }
            $y += $headH;
        };
        $groupHeader = function (string $label) use (&$y, $x, $right, $groupH): void {
            $lines = $this->wrapped($label, 94);
            $h = max($groupH, count($lines) * 11 + 4);
            $this->grey(.81); $this->rect($x, $y, $right - $x, $h, true); $this->grey(0);
            $this->rect($x, $y, $right - $x, $h);
            foreach ($lines as $i => $line) $this->text($x + 8, $y + 11 + 11 * $i, $line, 8.6, true);
            $y += $h;
        };
        $tableHeader();
        foreach ($groups as $group) {
            $label = (string)$group['label'];
            $groupHeight = max($groupH, count($this->wrapped($label, 94)) * 11 + 4);
            if ($y + $groupHeight + $rowH > 805) { $nextPage(); $tableHeader(); }
            $groupHeader($label);
            foreach ($group['rows'] as $row) {
                // Keep custom criteria and meaningful descriptions without repeating the section title.
                $lines = $this->wrapped((string)$row['name'], 65);
                $description = trim((string)($row['description'] ?? ''));
                $shortLabel = preg_replace('/^[IVXLCDM]+\.\s*/i', '', $label);
                if (!empty($row['rubric_category']) && $description !== '' &&
                    strcasecmp($description, $label) !== 0 && strcasecmp($description, $shortLabel) !== 0 &&
                    !($label === 'III.' && $description === 'III. (unlabeled section on official form)')) {
                    $lines = array_merge($lines, $this->wrapped($description, 65));
                }
                // Paginate unusually long imported criteria; mark the rating only once.
                $chunks = array_chunk($lines, 40);
                foreach ($chunks as $part => $chunk) {
                    $h = max($rowH, count($chunk) * 10 + 8);
                    if ($y + $h > 805) { $nextPage(); $tableHeader(); $groupHeader($label . ' (continued)'); }
                    $this->rect($x, $y, $right - $x, $h);
                    $this->line($split, $y, $split, $y + $h);
                    for ($i = 1; $i < 6; $i++) $this->line($split + $i * $colW, $y, $split + $i * $colW, $y + $h);
                    foreach ($chunk as $i => $line) $this->text($x + 8, $y + 12.5 + 10 * $i, $line, 8.25);
                    if ($part === 0 && $row['score'] !== null && in_array((int)$row['score'], [1, 2, 3, 4, 5], true)) {
                        $idx = 5 - (int)$row['score'];
                        $this->text($split + $idx * $colW + 11.5, $y + 12.5, 'X', 9.5, true);
                    }
                    $y += $h;
                }
            }
        }

        if ($y + 114 > 805) $nextPage();
        $y += 9;
        $this->rect($x, $y, 525, 65);
        $this->text($x + 8, $y + 14, "EVALUATOR'S COMMENTS:", 9.3, true);
        $commentLines = $this->wrapped((string)($data['comments'] ?? ''), 110);
        foreach (array_slice($commentLines, 0, 3) as $i => $line) {
            $this->text($x + 9, $y + 28 + $i * 11, $line, 8.1);
        }
        if (count($commentLines) > 3) $this->text($x + 9, $y + 60, '(continued on following page)', 7.5, true);
        $y += 69;
        $this->rect($x, $y, 525, 36);
        $this->text($x + 8, $y + 13, 'RECOMMENDATIONS:', 9.3, true);
        $this->text($x + 10, $y + 27, (string)($data['recommendation'] ?? 'Not specified'), 9);

        $footer();
        $pages[] = $this->commands;
        $overflow = array_slice($commentLines, 3);
        $pageNum = count($pages) + 1;
        while ($overflow) {
            $this->commands = [];
            $this->stroke(.3);
            $this->text(36, 43, 'STI - DEMO TEACHING FORM', 15, true);
            $this->text(36, 65, 'EVALUATOR COMMENTS (CONTINUED)', 10, true);
            $this->text(36, 84, 'Applicant: ' . (string)($data['applicant'] ?? ''), 9);
            $this->text(36, 99, 'Evaluator: ' . (string)($data['evaluator'] ?? ''), 9);
            $this->line(36, 111, 560, 111);
            foreach (array_splice($overflow, 0, 50) as $i => $line) {
                $this->text(38, 133 + $i * 12.3, $line, 8.6);
            }
            $this->text(36, 819, 'FSD-2003-004 - Additional evaluator comments', 7.6);
            $this->text(512, 819, 'Page ' . $pageNum++, 7.6);
            $pages[] = $this->commands;
        }
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
        ];
        $pageRefs = [];
        foreach ($pages as $i => $commands) {
            $streamId = 5 + $i * 2;
            $pageId = 6 + $i * 2;
            $content = "0.3 G\n" . implode("\n", $commands) . "\n";
            $objects[$streamId] = '<< /Length ' . strlen($content) . ' >>' . "\nstream\n" . $content . 'endstream';
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $streamId . ' 0 R >>';
            $pageRefs[] = $pageId . ' 0 R';
        }
        $objects[2] = '<< /Type /Pages /Count ' . count($pages) . ' /Kids [' . implode(' ', $pageRefs) . '] >>';
        ksort($objects, SORT_NUMERIC);
        $pdf = "%PDF-1.4\n"; $offsets = [0];
        foreach ($objects as $n => $v) {
            $offsets[$n] = strlen($pdf);
            $pdf .= "$n 0 obj\n$v\nendobj\n";
        }
        $startXref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($n = 1; $n <= count($objects); $n++) $pdf .= sprintf('%010d 00000 n ', $offsets[$n]) . "\n";
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$startXref\n%%EOF\n";

    }
}
