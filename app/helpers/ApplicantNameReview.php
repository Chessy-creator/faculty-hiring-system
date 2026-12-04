<?php
/** Detect unusual applicant name values without silently changing legal names. */
final class ApplicantNameReview {
 private static function tokens(string $value):array {
  return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim($value),'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
 }
 public static function warning(array $profile):string {
  $names=[];
  foreach(['first_name','middle_name','last_name'] as $field)$names[$field]=trim((string)($profile[$field]??''));
  // CV headers and faculty-position titles do not belong in identity fields.
  foreach($names as $value){
   if(preg_match('/(?:^|[^\p{L}])(?:instructor|lecturer|professor|faculty|position|department)(?:$|[^\p{L}])/iu',$value))
    return 'A name field appears to include a job title or position. Keep position details in the separate faculty-position field.';
  }
  $tokens=[];
  foreach($names as $field=>$value){
   $tokens[$field]=self::tokens($value);
   for($i=1;$i<count($tokens[$field]);$i++){
    if($tokens[$field][$i]===$tokens[$field][$i-1])return 'A word is repeated in the applicant name. Check the first, middle and last names.';
   }
  }
  foreach([['first_name','middle_name'],['middle_name','last_name'],['first_name','last_name']] as [$a,$b]){
   if($a==='first_name' && $b==='last_name' && $tokens['middle_name'])continue;
   if($tokens[$a] && $tokens[$b] && end($tokens[$a])===$tokens[$b][0])
    return 'A word is repeated across the applicant name fields. Check whether the first, middle and last names overlap.';
  }
  return '';
 }
}
