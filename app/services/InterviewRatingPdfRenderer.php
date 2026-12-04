<?php
/**
 * Dependency-free A4 rendering of the institutional Interviewer Rating Form.
 * For personal Microsoft accounts/XAMPP/InfinityFree, no font or composer dependency.
 * Does not fabricate handwritten signatures or a second interviewer.
 */
final class InterviewRatingPdfRenderer
{
    private const W = 595.28;
    private const H = 841.89;
    private array $commands = [];

    private static function clean(string $value): string {
        $text = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        return preg_replace('/[^\x20-\x7E]/', '?', $text !== false ? $text : $value) ?? '';
    }
    private static function escaped(string $value): string {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::clean($value));
    }
    private function text(float $x, float $y, string $value, float $size = 8, bool $bold = false): void {
        $this->commands[] = sprintf('BT /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET', $bold ? 'F2' : 'F1', $size, $x, self::H - $y, self::escaped($value));
    }
    private function line(float $x1, float $y1, float $x2, float $y2, float $width = .5): void {
        $this->commands[] = sprintf('%.2F w %.2F %.2F m %.2F %.2F l S', $width, $x1, self::H-$y1, $x2, self::H-$y2);
    }
    private function rect(float $x, float $y, float $width, float $height, bool $fill = false): void {
        $this->commands[] = sprintf('%.2F %.2F %.2F %.2F re %s', $x, self::H-$y-$height, $width, $height, $fill ? 'f' : 'S');
    }
    private function grey(float $shade): void { $this->commands[] = sprintf('%.3F g', $shade); }
    private function splitLines(string $value, int $max): array {
        $lines = [];
        foreach (preg_split('/\R/u', $value) ?: [''] as $line) {
            foreach (explode("\n", wordwrap(self::clean($line), $max, "\n", true)) as $piece) $lines[] = $piece;
        }
        return $lines;
    }
    private function short(string $value, int $max): string {
        $clean = self::clean($value);
        return strlen($clean) > $max ? substr($clean, 0, $max-3) . '...' : $clean;
    }
    /** @param array $data Applicant/evaluator/stage/date/score metadata and recommendation. */
    public function render(array $data, array $criteria): string
    {
        $this->commands=[];
        $this->grey(0);
        $this->rect(32, 31, 531, 779);
        $this->text(196, 54, 'INTERVIEWER RATING FORM', 16, true);
        $this->text(42, 74, 'Name of Applicant:', 8.4);
        $this->text(130, 74, $this->short((string)($data['applicant']??''), 41), 8.4, true);
        $this->text(42, 94, 'Position Applying for:', 8.4);
        $this->text(141, 94, $this->short((string)($data['position']??''), 38), 8.3, true);
        $this->text(42, 114, 'Date of Interview:', 8.4);
        $this->text(130, 114, (string)($data['date']??'Not recorded'), 8.4, true);
        $this->text(340, 74, 'Signature: _____________________', 8.2);
        $this->text(340, 94, '1st Interviewer:', 8.2);
        $this->text(420, 94, $this->short((string)($data['evaluator']??''), 26), 8.0, true);
        $this->text(340, 114, '2nd Interviewer: __________________', 8.2);
        $this->line(32, 127, 563, 127);
        $this->text(43, 141, (string)($data['stage']??''), 8.2, true);
        $this->text(355, 141, 'RATING: Please check one 5  4  3  2  1', 8.1);
        $x=32.0; $labelEnd=218.0; $rateWidth=23.0; $commentsX=333.0; $right=563.0;
        $y=150.0;
        $this->grey(.88); $this->rect($x,$y,$right-$x,27,true); $this->grey(0);
        $this->rect($x,$y,$right-$x,27);
        $this->text($x+10,$y+18,'ASPECTS',9.5,true);
        foreach ([5,4,3,2,1] as $index=>$score) {
            $this->line($labelEnd+$index*$rateWidth,$y,$labelEnd+$index*$rateWidth,$y+27);
            $this->text($labelEnd+$index*$rateWidth+9,$y+18,(string)$score,8.7,true);
        }
        $this->line($commentsX,$y,$commentsX,$y+27);
        $this->text(392,$y+18,"INTERVIEWER'S COMMENT",8.4,true);
        $y+=27;
        $parts=['Job Knowledge and Interest'=>'Part 1', 'Creativity'=>'Part 1', 'Leadership Qualities'=>'Part 1', 'Personality'=>'Part 2', 'Communication Skills'=>'Part 2', 'Appearance'=>'Part 2'];
        $labels=['Job Knowledge and Interest'=>'A. JOB KNOWLEDGE AND INTEREST', 'Creativity'=>'B. CREATIVITY', 'Leadership Qualities'=>'C. LEADERSHIP QUALITIES', 'Personality'=>'A. PERSONALITY', 'Communication Skills'=>'B. COMMUNICATION SKILLS', 'Appearance'=>'C. APPEARANCE'];
        $prevPart=''; $prevCategory=''; $fullComments=[];
        foreach ($criteria as $i=>$entry) {
            $cat=(string)$entry['category'];
            $part=$parts[$cat]??'Part 2';
            if($part!==$prevPart){
                $this->grey(.90);$this->rect($x,$y,$right-$x,13,true);$this->grey(0);$this->rect($x,$y,$right-$x,13);
                $this->text($x+8,$y+10,$part,8.2,true);$y+=13;$prevPart=$part;
            }
            if($cat!==$prevCategory){
                $this->grey(.17);$this->rect($x,$y,$right-$x,13,true);$this->grey(1);
                $this->text($x+8,$y+10,$labels[$cat]??strtoupper($cat),8.0,true);$this->grey(0);
                $y+=13;$prevCategory=$cat;
            }
            $rowH=14.2;
            $this->rect($x,$y,$right-$x,$rowH);
            $this->line($labelEnd,$y,$labelEnd,$y+$rowH);
            for($j=1;$j<5;$j++)$this->line($labelEnd+$j*$rateWidth,$y,$labelEnd+$j*$rateWidth,$y+$rowH);
            $this->line($commentsX,$y,$commentsX,$y+$rowH);
            $this->text($x+7,$y+10.1,$this->short((string)$entry['name'],38),7.6);
            if(isset($entry['rating']) && in_array((int)$entry['rating'],[1,2,3,4,5],true)){
                $this->text($labelEnd+(5-(int)$entry['rating'])*$rateWidth+8,$y+10.1,'X',8.6,true);
            } elseif($entry['rating'] === null) {
                $this->text($commentsX-18,$y+10.1,'N/A',6.0);
            }
            $comment=(string)($entry['comment']??'');
            if($comment!==''){
                $this->text($commentsX+6,$y+10.1,$this->short($comment,53),7.1);
                if(strlen(self::clean($comment))>53) $fullComments[]=['name'=>$entry['name'],'comment'=>$comment];
            }
            $y+=$rowH;
        }
        $y+=9;
        $this->rect($x,$y,$right-$x,111);
        $this->grey(.90);$this->rect($x,$y,531,17,true);$this->grey(0);
        $this->text($x+8,$y+12,"PART 3. INTERVIEWER'S FINAL ASSESSMENT AND RECOMMENDATIONS",8.6,true);
        $this->text($x+8,$y+31,'Recommended for Hiring:',8.2);
        // Only the final authorized School Administrator decision may determine a hiring Yes/No.
        $yes=(string)($data['decision']??'')==='approved';
        $no=(string)($data['decision']??'')==='denied';
        $this->rect(161,$y+22,12,12); if($yes)$this->text(164,$y+31,'X',9,true);
        $this->text(179,$y+31,'YES',8.1,true);
        $this->rect(216,$y+22,12,12); if($no)$this->text(219,$y+31,'X',9,true);
        $this->text(234,$y+31,'NO',8.1,true);
        $this->text(329,$y+31,'Raw score: '.(int)($data['raw']??0).' / '.(int)($data['max']??140),8.1);
        $this->text(329,$y+46,'Score over 100 (base 0): '.number_format((float)($data['percent']??0),2),8.1,true);
        $this->text($x+8,$y+60,'Recorded recommendation / decision:',8.0);
        $this->text($x+166,$y+60,$this->short((string)($data['recommendation']??''),59),8,true);
        $this->text($x+8,$y+77,'Reasons / Interviewer comments:',8.2,true);
        $remarks=$this->splitLines((string)($data['comments']??''),98);
        foreach(array_slice($remarks,0,2) as $n=>$line) $this->text($x+9,$y+89+$n*10,$line,7.6);
        $this->text(39,822,'Institutional Interviewer Rating Form - system generated record. Signature not provided.',7.0);
        $this->text(39,832,'N/A is excluded from system-normalized score; unrecorded second interviewer is left blank.',6.7);
        $pages=[$this->commands];
        $appendix=[];
        foreach($fullComments as $entry)$appendix[]=$entry['name'].': '.$entry['comment'];
        if(count($remarks)>2)$appendix[]='Additional general comments: '.implode(' ',array_slice($remarks,2));
        if($appendix){
            $this->commands=[];
            $this->text(35,47,'INTERVIEWER RATING FORM - COMMENTS CONTINUED',12,true);
            $this->text(35,65,'Applicant: '.$this->short((string)($data['applicant']??''),63),8.6);
            $this->text(35,79,'Evaluator: '.$this->short((string)($data['evaluator']??''),60),8.6);
            $this->line(35,91,560,91);
            $at=111;
            foreach($appendix as $line){
                foreach($this->splitLines($line,111) as $part){
                    if($at>786){$pages[]=$this->commands;$this->commands=[];$this->text(35,48,'INTERVIEWER COMMENTS - CONTINUED',11,true);$at=75;}
                    $this->text(39,$at,$part,8.5);$at+=13;
                }
                $at+=7;
            }
            $pages[]=$this->commands;
        }
        return $this->pdf($pages);
    }
    private function pdf(array $pages): string {
        $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',4=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>'];
        $refs=[];
        foreach($pages as $i=>$commands){
            $contentId=5+2*$i; $pageId=6+2*$i;
            $stream="0.35 G\n".implode("\n",$commands)."\n";
            $objects[$contentId]='<< /Length '.strlen($stream).' >>' . "\nstream\n".$stream.'endstream';
            $objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $refs[]=$pageId.' 0 R';
        }
        $objects[2]='<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ',$refs).'] >>';
        ksort($objects,SORT_NUMERIC);
        $out="%PDF-1.4\n";$offsets=[0];
        foreach($objects as $id=>$body){$offsets[$id]=strlen($out);$out.=$id." 0 obj\n".$body."\nendobj\n";}
        $xref=strlen($out);$out.="xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";
        for($i=1;$i<=count($objects);$i++)$out.=sprintf('%010d 00000 n ',$offsets[$i])."\n";
        return $out.'trailer << /Size '.(count($objects)+1).' /Root 1 0 R >>'."\nstartxref\n".$xref."\n%%EOF\n";
    }
}
