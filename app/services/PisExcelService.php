<?php
require_once __DIR__.'/../helpers/PersonnelFormatting.php';
/** Generates the approved Academic Personnel Information Sheet from a read-only XLSX template. */
final class PisExcelService {
    public const MIME='application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private static function escape(string $value):string {
        // Excel inline text forbids several XML control characters.
        $value=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/','',$value);
        return htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8');
    }
    private static function rows(array $qualifications,string $category,int $limit):array {
        $out=[];
        foreach($qualifications as $q){
            $q=PersonnelFormatting::qualificationFields($q);
            if(!in_array((string)($q['category']??''), $category==='employment'?['teaching_experience','industry_experience']:[$category],true))continue;
            $text=implode(' | ',array_filter([trim((string)($q['title']??'')),trim((string)($q['institution']??'')),trim((string)($q['description']??'')),trim((string)($q['date_obtained']??''))],static fn($v)=>$v!==''));
            if($text!=='')$out[]=$text;
            if(count($out)>=$limit)break;
        }
        return $out;
    }
    /** Extension-free ZIP fallback for InfinityFree/XAMPP builds without ZipArchive. */
    private static function writeZipFallback(string $template,string $target,array $values):void {
        $bytes=file_get_contents($template);
        if($bytes===false)throw new RuntimeException('Cannot read PIS workbook template.');
        $length=strlen($bytes);$offset=0;$output='';$central='';$count=0;
        while($offset+30<=$length && substr($bytes,$offset,4)==="PK\x03\x04"){
            $h=unpack('vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed/vnameLength/vextraLength',substr($bytes,$offset+4,26));
            if(($h['flags'] & 8)!==0)throw new RuntimeException('Unsupported PIS ZIP data descriptor.');
            $name=substr($bytes,$offset+30,$h['nameLength']);
            $dataStart=$offset+30+$h['nameLength']+$h['extraLength'];
            if($dataStart+$h['compressed']>$length)throw new RuntimeException('Invalid PIS workbook archive.');
            $compressed=substr($bytes,$dataStart,$h['compressed']);
            if($h['method']===8)$data=gzinflate($compressed);
            elseif($h['method']===0)$data=$compressed;
            else throw new RuntimeException('Unsupported PIS ZIP compression.');
            if($data===false)throw new RuntimeException('Invalid PIS ZIP member.');
            if(preg_match('#^xl/worksheets/sheet[123]\.xml$#',$name)){
                $data=preg_replace_callback('/\{\{([a-z_0-9]+)\}\}/',static function($m)use($values){return self::escape(($values[$m[1]]??'')!==''?(string)$values[$m[1]]:'Not provided');},$data);
            }
            $nameLength=strlen($name);$size=strlen($data);$crc=(int)sprintf('%u',crc32($data));$localOffset=strlen($output);
            // Store method: no reliance on zlib to create XLSX documents.
            $output.=pack('VvvvvvVVVvv',0x04034b50,20,0,0,0,0,$crc,$size,$size,$nameLength,0).$name.$data;
            $central.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,0,0,0,$crc,$size,$size,$nameLength,0,0,0,0,0,$localOffset).$name;
            $count++;$offset=$dataStart+$h['compressed'];
        }
        if($count<8)throw new RuntimeException('Incomplete PIS workbook template.');
        $output.= $central.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,strlen($central),strlen($output),0);
        if(file_put_contents($target,$output,LOCK_EX)===false)throw new RuntimeException('Cannot write PIS workbook.');
    }
    public function generate(string $target,array $profile,array $qualifications):void {
        $template=__DIR__.'/../templates/academic_personnel_information_form.xlsx';
        if(!is_file($template))throw new RuntimeException('PIS workbook template missing.');
        $values=[];
        $profile=PersonnelFormatting::profile($profile);
        foreach($profile as $key=>$value)if(is_scalar($value))$values[$key]=trim((string)$value);
        $values['full_name']=trim(implode(' ',array_filter([$values['first_name']??'',$values['middle_name']??'',$values['last_name']??'',$values['suffix']??''])));
        foreach(['current'=>'','permanent'=>'permanent_'] as $kind=>$prefix){
            $parts=[];
            foreach(['address_line','barangay','city','province','country'] as $field)if(!empty($values[$prefix.$field]))$parts[]=$values[$prefix.$field];
            $values[$kind.'_address']=implode(', ',$parts);
        }
        if(!empty($values['permanent_same_as_current'])){$values['permanent_address']=$values['current_address'];$values['permanent_postal_code']=$values['postal_code']??'';}
        foreach(['education'=>6,'employment'=>6,'exam'=>4,'affiliation'=>4,'training'=>6,'teaching'=>12,'reference'=>3] as $type=>$count){
            $category=['employment'=>'employment','exam'=>'license','affiliation'=>'research','teaching'=>'teaching_experience','reference'=>'other'][$type]??$type;
            $entries=self::rows($qualifications,$category,$count);
            for($i=1;$i<=$count;$i++){
                $key=($type==='education'?'edu':$type).'_'.$i;
                if(empty($values[$key]))$values[$key]=$entries[$i-1]??'';
            }
        }
        $values['education_note']='Qualifications below are based on HR-confirmed records; incomplete details require applicant verification.';
        $values['declaration_text']='I certify that the information stated herein is true and complete to the best of my knowledge. Signature and date must be supplied by the applicant.';
        $values['signature_name']='';$values['signature_date']='';
        // Do not invent data. Every missing field is visibly flagged for HR/applicant completion.
        if(!class_exists('ZipArchive')){self::writeZipFallback($template,$target,$values);return;}
        $zip=new ZipArchive();
        if(!copy($template,$target))throw new RuntimeException('Cannot create PIS workbook.');
        if($zip->open($target)!==true){@unlink($target);throw new RuntimeException('Cannot open PIS workbook.');}
        try{
            for($i=1;$i<=3;$i++){
                $name='xl/worksheets/sheet'.$i.'.xml';$xml=$zip->getFromName($name);
                if($xml===false)throw new RuntimeException('PIS workbook has a missing worksheet.');
                $xml=preg_replace_callback('/\{\{([a-z_0-9]+)\}\}/',static function($m)use($values){return self::escape(($values[$m[1]]??'')!==''?(string)$values[$m[1]]:'Not provided');},$xml);
                if(!$zip->addFromString($name,$xml))throw new RuntimeException('Unable to write PIS worksheet.');
            }
        }catch(Throwable $e){$zip->close();@unlink($target);throw $e;}
        if(!$zip->close()){@unlink($target);throw new RuntimeException('Cannot finalize PIS workbook.');}
    }
}
