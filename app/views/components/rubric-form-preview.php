<?php
/** Read-only institutional rating matrix. No applicant data, submission form or named inputs. */
$previewEsc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$previewInterview=$type==='interview';
$previewParts=[
    'Job Knowledge and Interest'=>['Part 1','A. JOB KNOWLEDGE AND INTEREST'],
    'Creativity'=>['Part 1','B. CREATIVITY'],
    'Leadership Qualities'=>['Part 1','C. LEADERSHIP QUALITIES'],
    'Personality'=>['Part 2','A. PERSONALITY'],
    'Communication Skills'=>['Part 2','B. COMMUNICATION SKILLS'],
    'Appearance'=>['Part 2','C. APPEARANCE'],
];
?>
<div class="rubric-form-preview" aria-label="Read-only evaluation form preview">
<?php if($previewInterview):?>
<section class="official-rating official-interview-paper" aria-label="Interview rating form preview">
<div class="official-interview-heading"><h4>INTERVIEWER RATING FORM</h4><p>Institutional interview rating matrix · Individual evaluator's record</p></div>
<div class="official-interview-details"><?php foreach(['Name of Applicant','Position Applying For','Date of Interview','Authorized Interviewer'] as $field):?><div><small><?=$previewEsc($field)?></small><strong>—</strong></div><?php endforeach;?></div>
<p class="official-rating-note">Select one score per criterion: 5 = highest, 1 = lowest. N/A is excluded from the normalized score. An optional comment can be added for each criterion.</p>
<div class="official-interview-table-scroll" tabindex="0" role="region" aria-label="Interview rating matrix">
<table class="official-interview-table"><thead><tr><th scope="col">ASPECTS</th><?php foreach(['5','4','3','2','1','N/A'] as $score):?><th scope="col" class="official-interview-number"><?=$score?></th><?php endforeach;?><th scope="col" class="official-interview-comments">INTERVIEWER'S COMMENT (Optional)</th></tr></thead><tbody>
<?php $previewLastPart=null;$previewLastCategory=null;foreach($previewRows as $entry):
    [$part,$category]=$previewVersion?['Evaluation Criteria',$entry['category']]:($previewParts[$entry['category']]??['Part 2',strtoupper($entry['category'])]);?>
<?php if($previewLastPart!==$part):$previewLastPart=$part;?><tr class="official-interview-part"><th colspan="8" scope="colgroup"><?=$previewEsc($part)?></th></tr><?php endif;?>
<?php if($previewLastCategory!==$entry['category']):$previewLastCategory=$entry['category'];?><tr class="official-interview-category"><th colspan="8" scope="colgroup"><?=$previewEsc($category)?></th></tr><?php endif;?>
<tr><th scope="row" class="official-interview-aspect"><?=$previewEsc($entry['name'])?><?php if($entry['description']!==''):?><small class="rubric-criterion-description"><?=$previewEsc($entry['description'])?></small><?php endif;?></th>
<?php foreach(['5','4','3','2','1','N/A'] as $score):?><td class="official-interview-select"><label><input type="radio" disabled aria-label="<?=$previewEsc($entry['name'].': '.$score)?>"></label></td><?php endforeach;?>
<td class="official-interview-comment-cell"><input class="m5-input" type="text" disabled placeholder="Optional observation" aria-label="<?=$previewEsc('Comment for '.$entry['name'])?>"></td></tr>
<?php endforeach;?></tbody></table></div>
<p class="official-rating-note"><?=count($previewRows)?> criteria · Maximum raw score: <?=count($previewRows)*5?> when all apply. The final score over 100 is calculated automatically. Overall remarks and the role-specific recommendation/decision appear below the live interview form.</p>
</section>
<?php else:?>
<div class="m5-demo-paper-header"><div class="m5-demo-paper-title"><strong class="m5-demo-sti-wordmark">STI</strong><div><h3>DEMO TEACHING FORM</h3><small>FSD-2003-004 · Faculty Recruitment</small></div></div><div class="m5-demo-paper-details">
<?php foreach(['Name of Applicant'=>'—','Name of Evaluator'=>'—','Course / Description'=>'—','Signature'=>'Not collected electronically','STI School'=>'MARIKINA','Final Rating'=>'Computed through institutional EVAL/TEMP','Date of Demo'=>'—'] as $field=>$value):?><div><span><?=$previewEsc($field)?></span><strong><?=$previewEsc($value)?></strong></div><?php endforeach;?></div></div>
<div class="m5-demo-rating-guide"><strong>Criteria for Rating</strong><div class="m5-demo-rating-guide-grid"><span><b>5</b> Excellent</span><span><b>4</b> Exceeds requirements</span><span><b>3</b> Meets requirements most of the time</span><span><b>2</b> Meets minimum requirements sometimes</span><span><b>1</b> Does not meet requirements</span><span><b>N/A</b> Not applicable</span></div><p><strong>IMPORTANT:</strong> Do not rate a criterion that was not demonstrated; select N/A instead. The official form leaves the rating cells blank for N/A. Criteria ratings are inputs to the institutional EVAL/TEMP worksheet; the system's normalized score is not its official final rating.</p></div>
<div class="m5-demo-form-table-scroll" tabindex="0" role="region" aria-label="Teaching demonstration rating matrix"><table class="m5-demo-form-table"><thead><tr><th scope="col">EVALUATION CRITERIA</th><?php foreach(['5','4','3','2','1','N/A'] as $score):?><th scope="col"><?=$score?></th><?php endforeach;?></tr></thead>
<?php $previewLastCategory=null;foreach($previewRows as $entry):?>
<?php if($previewLastCategory!==$entry['category']):if($previewLastCategory!==null):?></tbody><?php endif;$previewLastCategory=$entry['category'];?><tbody><tr class="m5-demo-group"><th scope="rowgroup" colspan="7"><?=$previewEsc($entry['category'])?></th></tr><?php endif;?>
<tr class="m5-demo-criterion-row"><th scope="row"><?=$previewEsc($entry['name'])?><?php if($previewVersion&&$entry['description']!==''):?><small class="rubric-criterion-description"><?=$previewEsc($entry['description'])?></small><?php endif;?></th><?php foreach(['5','4','3','2','1','N/A'] as $score):?><td><label class="m5-demo-rate-choice"><input type="radio" disabled aria-label="<?=$previewEsc($entry['name'].': '.$score)?>"><span aria-hidden="true"></span></label></td><?php endforeach;?></tr>
<?php endforeach;if($previewLastCategory!==null):?></tbody><?php endif;?></table></div>
<div class="rubric-preview-feedback"><h4>Evaluator's Comments &amp; Recommendations</h4><label>Recommendations <select class="m5-input" disabled><option>Highly Recommended</option><option>Conditionally Recommended</option><option>Not Recommended</option></select></label><label>Evaluator's Comments <textarea class="m5-input" rows="2" disabled placeholder="Evaluator observations"></textarea></label></div>
<?php endif;?>
</div>
