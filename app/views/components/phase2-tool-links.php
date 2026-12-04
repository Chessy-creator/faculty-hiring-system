<?php
require_once __DIR__.'/../../services/Phase2EvaluationTools.php';
if(!Phase2EvaluationTools::mayRead($db,(int)getCurrentUserId(),(int)$processId,$toolStage))return;
$phase2Tools=Phase2EvaluationTools::list($db,$toolStage);if(!$phase2Tools)return;
?><div class="m5-card"><h3 class="m5-card-title">Evaluation Tools</h3><p>Institutional reference documents (PDF or image).</p><?php foreach($phase2Tools as $tool):?><div class="m5-info-item"><span><?=htmlspecialchars($tool['title'])?></span> <a class="m5-btn m5-btn-secondary m5-btn-sm" href="<?=BASE_URL?>/modules/module8-admin/evaluation/tool-download.php?id=<?=(int)$tool['id']?>&amp;process_id=<?=(int)$processId?>">Download Tool</a></div><?php endforeach;?></div>
