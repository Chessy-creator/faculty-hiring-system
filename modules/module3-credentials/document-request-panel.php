<?php
/** Shared UI for Outlook Intake and official Credentials (included inside the page, never routed directly). */
if(!isset($documentRequestScope,$documentRequestScopeId,$documentRequestFiles))return;
require_once __DIR__.'/../../app/services/DocumentRequestService.php';
require_once __DIR__.'/../../app/helpers/csrf.php';
$drEsc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$drScope=(string)$documentRequestScope;$drScopeId=(int)$documentRequestScopeId;
$drService=new DocumentRequestService();
$drRows=$drService->listRequests($drScope,$drScopeId);
$drModalId='request-document-modal-'.$drScope.'-'.$drScopeId;
$drCanEdit=(bool)($documentRequestCanEdit??false);
$drOptions=$drScope==='intake'?
    ['resume'=>'Resume / CV','tor'=>'Transcript of Records','license'=>'PRC / Professional License','certificate'=>'Certificate','diploma'=>'Diploma','other'=>'Other Document']:
    ['CV/Resume'=>'Resume / CV','Transcript of Records'=>'Transcript of Records','Diploma/Degree'=>'Diploma / Degree','Professional License'=>'PRC / Professional License','Certificate'=>'Certificate','Employment Certificate'=>'Certificate of Employment','Research/Publication'=>'Research / Publication','Other'=>'Other Document'];
foreach($documentRequestFiles as $doc){
    $t=(string)($doc['document_type']??'');
    if($t!==''&&!isset($drOptions[$t]))$drOptions[$t]=$t;
}
$drFlash=$_SESSION['document_request_flash'][$drScope.':'.$drScopeId]??null;
unset($_SESSION['document_request_flash'][$drScope.':'.$drScopeId]);
$drEndpoint=BASE_URL.'/modules/module3-credentials/document-request-action.php';
?>
<section id="document-requests" class="document-request-section" aria-label="Document requests">
    <div class="document-request-heading">
        <h3>Document Requests</h3>
        <?php if($drCanEdit && empty($documentRequestHeaderButton)): ?>
            <button type="button" class="m3-btn m3-btn-sm m3-btn-outline document-request-button" data-request-open="<?= $drEsc($drModalId) ?>">✉ Request Document</button>
        <?php endif; ?>
    </div>
    <p class="document-request-help">Request a missing or updated file from the applicant. Outlook replies with a matching request reference are imported here as Unverified. Older files are archived only after HR verifies the replacement.</p>
    <?php if(is_array($drFlash)): ?>
        <p class="document-request-flash <?= ($drFlash['type']??'')==='error'?'document-request-flash--error':'' ?>" role="status"><?= $drEsc($drFlash['message']??'') ?></p>
    <?php endif; ?>
    <?php if(!$drRows): ?>
        <p class="document-request-help">No document requests have been sent for this applicant.</p>
    <?php else: ?>
        <div class="intake-table">
            <table class="document-request-table">
                <thead><tr><th>Requested file</th><th>Reason</th><th>Status</th><th>Received</th><th>Action</th></tr></thead>
                <tbody>
                    <?php foreach($drRows as $dr): ?>
                        <tr>
                            <td><strong><?= $drEsc($dr['document_type']) ?></strong><small class="document-request-issue"><?= $drEsc($dr['reference']) ?></small></td>
                            <td><?= $drEsc($dr['reason']) ?></td>
                            <td><span class="document-request-status"><?= $drEsc(str_replace('_',' ',(string)$dr['status'])) ?></span>
                                <?php if($dr['status']==='preparing'): ?><small class="document-request-issue">Check Outgoing History if sending was interrupted. Do not send a duplicate request.</small><?php endif; ?>
                                <?php if(!empty($dr['last_issue'])): ?><small class="document-request-issue"><?= $drEsc($dr['last_issue']) ?></small><?php endif; ?>
                            </td>
                            <td><?= (int)$dr['received_count'] ?> file(s)</td>
                            <td>
                                <?php if($drCanEdit&&in_array($dr['status'],['preparing','awaiting_reply','received'],true)): ?>
                                    <form method="post" action="<?= $drEsc($drEndpoint) ?>">
                                        <input type="hidden" name="_csrf" value="<?= $drEsc(csrfToken()) ?>">
                                        <input type="hidden" name="scope" value="<?= $drEsc($drScope) ?>">
                                        <input type="hidden" name="scope_id" value="<?= $drScopeId ?>">
                                        <input type="hidden" name="request_id" value="<?= (int)$dr['id'] ?>">
                                        <button class="m3-btn m3-btn-sm m3-btn-outline" name="request_action" value="cancel" type="submit">Cancel request</button>
                                    </form>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php if($drCanEdit): ?>
<dialog id="<?= $drEsc($drModalId) ?>" class="document-request-dialog" aria-labelledby="document-request-title-<?= $drEsc($drScope) ?>">
    <div class="document-request-dialog-body">
        <h3 id="document-request-title-<?= $drEsc($drScope) ?>">Request Document</h3>
        <p>The official email template will be used and sent through Outlook after HR submits this request.</p>
        <form method="post" action="<?= $drEsc($drEndpoint) ?>">
            <input type="hidden" name="_csrf" value="<?= $drEsc(csrfToken()) ?>">
            <input type="hidden" name="scope" value="<?= $drEsc($drScope) ?>">
            <input type="hidden" name="scope_id" value="<?= $drScopeId ?>">
            <label for="dr-type-<?= $drEsc($drScope) ?>">Document required</label>
            <select name="document_type" id="dr-type-<?= $drEsc($drScope) ?>" required>
                <option value="">Choose a document type</option>
                <?php foreach($drOptions as $key=>$label): ?><option value="<?= $drEsc($key) ?>"><?= $drEsc($label) ?></option><?php endforeach; ?>
            </select>
            <label for="dr-replace-<?= $drEsc($drScope) ?>">Replace an existing document? (optional)</label>
            <select name="replace_id" id="dr-replace-<?= $drEsc($drScope) ?>" data-request-replace>
                <option value="0">No — request a missing or additional document</option>
                <?php foreach($documentRequestFiles as $doc): if(($drScope==='intake'&&($doc['status']??'')!=='stored'))continue; ?>
                    <option value="<?= (int)$doc['id'] ?>" data-type="<?= $drEsc($doc['document_type']??'') ?>"><?= $drEsc($doc['original_filename']??$doc['display_filename']??'Document #'.$doc['id']) ?></option>
                <?php endforeach; ?>
            </select>
            <label for="dr-reason-<?= $drEsc($drScope) ?>">Reason / instructions for applicant</label>
            <textarea name="reason" id="dr-reason-<?= $drEsc($drScope) ?>" maxlength="800" required placeholder="For example: Please provide a clearer scan of your Transcript of Records."></textarea>
            <p class="document-request-help">Accepted reply attachments: PDF, JPG, PNG, DOC, DOCX; 2 MB maximum per file (current Outlook cache limit).</p>
            <div class="document-request-actions">
                <button type="button" class="m3-btn m3-btn-outline" data-request-close>Cancel</button>
                <button type="submit" name="request_action" value="create" class="m3-btn m3-btn-primary">Send Document Request</button>
            </div>
        </form>
    </div>
</dialog>
<?php endif; ?>
