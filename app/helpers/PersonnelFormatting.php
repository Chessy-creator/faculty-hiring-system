<?php
/** Shared formatting for structured personnel information. Never use on raw
 * evidence, free-text remarks, credentials, identifiers or workflow codes. */
require_once __DIR__.'/form-options.php';
final class PersonnelFormatting {
    private const NAMES = ['first_name','middle_name','last_name','former_name','nickname','spouse_name','emergency_name','full_name','contact_name','guest_evaluator_name'];
    private const PLACES = ['address','address_line','barangay','city','province','country','permanent_address_line','permanent_barangay','permanent_city','permanent_province','permanent_country','birth_place','province_of_origin','spouse_work_address','emergency_address','nationality','additional_citizenship','religion','spouse_occupation','emergency_relationship','languages_spoken'];
    private const ACRONYMS = ['HR','IT','GE','THM','MAQ','PRC','PIS','STI','CHED','TESDA','DEPED','DOLE','DSWD','NCR','PH','USA','UK','UAE','SSS','TIN','HDMF','OFW','BSIT','BSCS','BSIS','BSED','BEED','BSBA','BSHM','BSTM','MBA','MIT','MSIT','MSc','PhD','EdD','ICT','SHS','JHS','SQL','PHP','HTML','CSS','API','AI','CPR','BLS','LET','LEPT','CPA','RN','LPT','NC','II','III','IV','VI','VII','VIII','IX','XI','XII'];
    private const PARTICLES = ['de','del','dela','la','las','los','da','das','do','dos','di','du','van','von','der','den','bin','al'];
    private const CONNECTORS = ['a','an','and','as','at','by','for','from','in','of','on','or','the','to','with'];
    private static function lower(string $v): string { return function_exists('mb_strtolower') ? mb_strtolower($v,'UTF-8') : strtolower($v); }
    private static function upper(string $v): string { return function_exists('mb_strtoupper') ? mb_strtoupper($v,'UTF-8') : strtoupper($v); }
    private static function title(string $word): string {
        if (!function_exists('mb_convert_case') && preg_match('/[^\x00-\x7f]/',$word)) return $word;
        return function_exists('mb_convert_case') ? mb_convert_case($word,MB_CASE_TITLE,'UTF-8') : ucfirst(strtolower($word));
    }
    private static function words(string $value,bool $name=false,bool $technical=false): string {
        // Preserve punctuation/spacing; do not attempt to rewrite arbitrary prose.
        $hasMixedWord = (bool)preg_match('/\p{Lu}[\p{L}\p{M}]*\p{Ll}|\p{Ll}[\p{L}\p{M}]*\p{Lu}/u',$value);
        $first=true;
        $acronyms=array_combine(array_map([self::class,'lower'],self::ACRONYMS),self::ACRONYMS);
        return preg_replace_callback('/[\p{L}\p{M}]+(?:[0-9]+[\p{L}\p{M}0-9]*)?/u',static function($m) use($name,$technical,$hasMixedWord,$acronyms,&$first) {
            $word=$m[0];$initial=$first;$first=false;$lower=self::lower($word);$upper=self::upper($word);
            if (preg_match('/\d/u',$word)) return $word;
            if (!$name && isset($acronyms[$lower])) return $acronyms[$lower];
            if ($word!==$lower && $word!==$upper) return $word; // McDonald, DeLaCruz, iPhone, etc.
            if ($name && in_array($lower,self::PARTICLES,true)) {
                if ($lower==='dela') {
                    if ($hasMixedWord && $word===$lower) return $lower;
                    return self::title($word);
                }
                if (!$initial || ($hasMixedWord && $word===$lower)) return $lower;
            }
            if (!$name && !$initial && in_array($lower,array_merge(self::PARTICLES,self::CONNECTORS),true)) return $lower;
            // Technical/credential names may contain institution-specific acronyms.
            if ($technical && $word===$upper && ($hasMixedWord || preg_match('/^\p{Lu}{1,3}$/u',$word))) return $word;
            if ($name && preg_match('/^mc\p{L}{2,}$/iu',$word) && function_exists('mb_substr')) return 'Mc'.self::title(mb_substr($word,2,null,'UTF-8'));
            if ($name && preg_match('/^mc[a-z]{2,}$/i',$word)) return 'Mc'.self::title(substr($word,2));
            return self::title($word);
        },$value) ?? $value;
    }
    public static function field(string $field,string $value): string {
        $value=trim($value);
        if ($value==='' || !preg_match('//u',$value)) return $value;
        if (in_array($field,self::NAMES,true)) return self::words($value,true);
        if ($field==='suffix') return match(self::lower($value)) {'jr','jr.'=>'Jr.','sr','sr.'=>'Sr.','ii','iii','iv','v','vi','vii','viii','ix','x'=>self::upper($value),default=>self::words($value,true)};
        $choices=match($field) {
            'gender','civil_status'=>fhsPersonnelChoices($field),
            'citizenship_status'=>['Filipino citizen','Dual citizen','Foreign national'],
            'work_authorization_status'=>['Not applicable','Citizen / no permit required','Permanent resident','Valid work permit / visa held','Work permit / visa required','Sponsorship required','Other / to be verified'],
            default=>[],
        };
        if ($choices) {foreach($choices as $choice)if(strcasecmp($choice,$value)===0)return $choice;return $value;}
        if (in_array($field,['email','official_email'],true)) return strtolower($value); // same policy as public registration
        if (in_array($field,self::PLACES,true)) return self::words($value);
        return $value;
    }
    public static function profile(array $data): array {
        foreach($data as $key=>$value) if(is_string($value) && (in_array($key,self::NAMES,true) || in_array($key,self::PLACES,true) || in_array($key,['suffix','gender','civil_status','citizenship_status','work_authorization_status','email','official_email'],true))) $data[$key]=self::field((string)$key,$value);
        return $data;
    }
    public static function qualification(string $value): string {
        // Already intentionally mixed-case or technical punctuation should be preserved.
        $value=trim($value);
        if (preg_match('/[+@#\/\\\\]|\p{Ll}[^\s]*\p{Lu}/u',$value)) return $value;
        return self::words($value,false,true);
    }
    public static function qualificationFields(array $data): array {
        foreach(['title','institution'] as $key)if(isset($data[$key])&&is_string($data[$key]))$data[$key]=self::qualification($data[$key]);
        return $data;
    }
}
