<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/helpers/form-options.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/controllers/ApplicantController.php';

$db = Database::getConnection();
$controller = new ApplicantController($db);
$data = $controller->create();

$errors = $data['errors'];
$positions = $data['positions'];
$uploadLimits = ManualRegistrationArtifactsService::limits();

$pageTitle = "Exceptional Manual Registration";
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';

// Calculate dynamic base path for XAMPP subfolders
$basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));
?>

<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/module2.css">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/manual-registration-upload.css?v=1">

<main class="main-content">
    <div class="container-fluid">
        <div class="section-toolbar">
            <div>
                <h2>Exceptional Manual Registration</h2>
                <p class="text-muted">For a walk-in applicant or Outlook interruption only. Standard registration is through Applicant Intake.</p>
            </div>
            <a href="<?= $basePath ?>/modules/module2-profile/applicants.php" class="btn btn-secondary">← Back to List</a>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger u-ex-bcc5cefda2">
                <ul class="u-ex-2b109586d3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="" enctype="multipart/form-data" id="manual-registration-form">
            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES) ?>">
            <div class="profile-card">
                <h4>Exception authorization</h4>
                <p class="text-muted">Restricted to authorized HR staff. This action is recorded in the audit log. Check Applicant Intake and existing applicants first.</p>
                <div class="form-group"><label for="fallback_reason">Reason for manual registration *</label>
                    <select id="fallback_reason" name="fallback_reason" class="form-control" required>
                        <option value="">-- Select exception --</option>
                        <?php foreach (['walk_in'=>'Walk-in applicant', 'outlook_unavailable'=>'Outlook service unavailable', 'other_exception'=>'Other exceptional circumstance'] as $key=>$label): ?>
                        <option value="<?= htmlspecialchars($key) ?>" <?= ($_POST['fallback_reason'] ?? '') === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="profile-card">
                <h4>1. Identity & Personal Details</h4>
                <p class="text-muted">Enter the applicant’s legal identity. Fields not required for initial screening may be left blank.</p>
                <div class="form-grid-3">
                    <div class="form-group"><label for="title">Title / Salutation</label><select id="title" name="title" class="form-control"><option value="">Select title</option><?php foreach (['Dr.','Prof.','Engr.','Arch.','Rev.','Mr.','Ms.','Mrs.'] as $v): ?><option value="<?= htmlspecialchars($v) ?>" <?= ($_POST['title'] ?? '') === $v ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="first_name">First Name *</label><input id="first_name" type="text" name="first_name" class="form-control" required maxlength="100" value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>"></div>
                    <div class="form-group"><label for="middle_name">Middle Name</label><input id="middle_name" type="text" name="middle_name" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['middle_name'] ?? '') ?>"></div>
                    <div class="form-group"><label for="last_name">Last Name *</label><input id="last_name" type="text" name="last_name" class="form-control" required maxlength="100" value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>"></div>
                    <div class="form-group"><label for="suffix">Suffix</label><input id="suffix" type="text" name="suffix" class="form-control" placeholder="Jr., III, etc." maxlength="30" value="<?= htmlspecialchars($_POST['suffix'] ?? '') ?>"></div>
                    <div class="form-group"><label for="former_name">Former / Maiden Name</label><input id="former_name" type="text" name="former_name" class="form-control" maxlength="200" value="<?= htmlspecialchars($_POST['former_name'] ?? '') ?>"></div>
                    <div class="form-group"><label for="date_of_birth">Date of Birth</label><input id="date_of_birth" type="date" name="date_of_birth" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($_POST['date_of_birth'] ?? '') ?>"></div>
                </div>
            </div>

            <div class="profile-card">
                <h4>2. Contact Information</h4>
                <div class="form-grid-2">
                    <div class="form-group"><label for="email">Personal Email Address</label><input id="email" type="email" name="email" required class="form-control" maxlength="150" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"></div>
                    <div class="form-group"><label for="phone">Primary Contact Number</label><input id="phone" type="tel" name="phone" class="form-control" maxlength="50" value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>"></div>
                    <div class="form-group"><label for="secondary_phone">Secondary / Landline Number</label><input id="secondary_phone" type="tel" name="secondary_phone" class="form-control" maxlength="50" value="<?= htmlspecialchars($_POST['secondary_phone'] ?? '') ?>"></div>
                </div>
            </div>

            <div class="profile-card">
                <h4>3. Current Residential Address</h4>
                <div class="form-grid-2">
                    <div class="form-group"><label for="address_line">House / Unit / Street / Subdivision</label><input id="address_line" type="text" name="address_line" class="form-control" maxlength="255" value="<?= htmlspecialchars($_POST['address_line'] ?? $_POST['address'] ?? '') ?>"></div>
                    <div class="form-group"><label for="barangay">Barangay / District</label><input id="barangay" type="text" name="barangay" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['barangay'] ?? '') ?>"></div>
                    <div class="form-group"><label for="city">City / Municipality</label><input id="city" type="text" name="city" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['city'] ?? '') ?>"></div>
                    <div class="form-group"><label for="province">Province / State</label><input id="province" type="text" name="province" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['province'] ?? '') ?>"></div>
                    <div class="form-group"><label for="postal_code">Postal Code</label><input id="postal_code" type="text" name="postal_code" class="form-control" maxlength="20" value="<?= htmlspecialchars($_POST['postal_code'] ?? '') ?>"></div>
                    <div class="form-group"><label for="country">Country</label><input id="country" type="text" name="country" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['country'] ?? 'Philippines') ?>"></div>
                </div>
            </div>

            <div class="profile-card">
                <h4>4. Permanent Address</h4>
                <div class="form-group"><label class="u-ex-5e45e6a880"><input type="checkbox" id="permanent_same_as_current" name="permanent_same_as_current" value="1" <?= !empty($_POST['permanent_same_as_current']) ? 'checked' : '' ?>> Same as current residential address</label></div>
                <div id="permanent-address-fields" class="form-grid-2">
                    <div class="form-group"><label for="permanent_address_line">House / Unit / Street / Subdivision</label><input id="permanent_address_line" type="text" name="permanent_address_line" class="form-control" maxlength="255" value="<?= htmlspecialchars($_POST['permanent_address_line'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_barangay">Barangay / District</label><input id="permanent_barangay" type="text" name="permanent_barangay" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['permanent_barangay'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_city">City / Municipality</label><input id="permanent_city" type="text" name="permanent_city" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['permanent_city'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_province">Province / State</label><input id="permanent_province" type="text" name="permanent_province" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['permanent_province'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_postal_code">Postal Code</label><input id="permanent_postal_code" type="text" name="permanent_postal_code" class="form-control" maxlength="20" value="<?= htmlspecialchars($_POST['permanent_postal_code'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_country">Country</label><input id="permanent_country" type="text" name="permanent_country" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['permanent_country'] ?? 'Philippines') ?>"></div>
                </div>
            </div>

            <div class="profile-card">
                <h4>5. Citizenship & Work Eligibility</h4>
                <div class="form-grid-3">
                    <div class="form-group"><label for="nationality">Nationality</label><input id="nationality" type="text" name="nationality" class="form-control" maxlength="100" value="<?= htmlspecialchars($_POST['nationality'] ?? '') ?>"></div>
                    <div class="form-group"><label for="citizenship_status">Citizenship Status</label><select id="citizenship_status" name="citizenship_status" class="form-control"><option value="">Select status</option><?php foreach (['Filipino citizen','Dual citizen','Foreign national'] as $v): ?><option value="<?= htmlspecialchars($v) ?>" <?= ($_POST['citizenship_status'] ?? '') === $v ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="additional_citizenship">Additional Citizenship(s)</label><input id="additional_citizenship" type="text" name="additional_citizenship" class="form-control" maxlength="255" value="<?= htmlspecialchars($_POST['additional_citizenship'] ?? '') ?>"></div>
                    <div class="form-group"><label for="work_authorization_status">Work Authorization</label><select id="work_authorization_status" name="work_authorization_status" class="form-control"><option value="">Select status</option><?php foreach (['Not applicable','Citizen / no permit required','Permanent resident','Valid work permit / visa held','Work permit / visa required','Sponsorship required','Other / to be verified'] as $v): ?><option value="<?= htmlspecialchars($v) ?>" <?= ($_POST['work_authorization_status'] ?? '') === $v ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option><?php endforeach; ?></select></div>
                </div>
                <p class="text-muted u-ex-412f5b7a34">Passport numbers, government identification numbers, and payroll identifiers are not collected in this initial registration form.</p>
            </div>

            <div class="profile-card">
                <h4>6. Target Faculty Position</h4>
                <p class="text-muted u-ex-fd36360b45">Associate this applicant with an open position to initiate their application profile.</p>
                
                <div class="form-group">
                    <label>Applied Position *</label>
                    <select name="position_id" class="form-control" required>
                        <option value="">-- Select Faculty Position --</option>
                        <?php foreach ($positions as $pos): ?>
                            <option value="<?= $pos['id'] ?>" <?= ($_POST['position_id'] ?? '') == $pos['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pos['department_name'] . ' — ' . $pos['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group u-ex-2239d6d55d">
                    <label for="employment_type">Employment Type *</label>
                    <select id="employment_type" name="employment_type" class="form-control" required>
                        <option value="">-- Select Employment Type --</option>
                        <option value="full_time" <?= ($_POST['employment_type'] ?? '') === 'full_time' ? 'selected' : '' ?>>Full-time</option>
                        <option value="part_time" <?= ($_POST['employment_type'] ?? '') === 'part_time' ? 'selected' : '' ?>>Part-time</option>
                    </select>
                    <small class="text-muted">This applies to the selected position application, not the applicant's entire profile.</small>
                </div>
            </div>

            <div class="profile-card">
                <h4>7. Personnel Information Sheet — Additional Details</h4>
                <p class="text-muted">Enter the available verified details. These populate the same three-sheet PIS workbook used in Outlook intake. Unfilled fields will show “Not provided”. Do not enter guessed information.</p>
                <?php foreach ([
                    'Personal and family'=>['nickname','gender','civil_status','birth_place','religion','languages_spoken','province_of_origin','height_inches','weight_kilos','spouse_name','spouse_contact','spouse_occupation','spouse_work_address'],
                    'Emergency contacts and skills'=>['emergency_name','emergency_relationship','emergency_address','emergency_phone','skills_primary','skills_primary_years','skills_secondary','skills_secondary_years'],
                    'Education and employment'=>['edu_1','edu_2','edu_3','edu_4','edu_5','edu_6','employment_1','employment_2','employment_3','employment_4','employment_5','employment_6'],
                    'Examinations, affiliations and training'=>['exam_1','exam_2','exam_3','exam_4','affiliation_1','affiliation_2','affiliation_3','affiliation_4','training_1','training_2','training_3','training_4','training_5','training_6'],
                    'Teaching and references'=>['teaching_1','teaching_2','teaching_3','teaching_4','teaching_5','teaching_6','teaching_7','teaching_8','teaching_9','teaching_10','teaching_11','teaching_12','reference_1','reference_2','reference_3']
                ] as $section=>$fields): ?>
                    <details class="manual-pis-group"><summary><?= htmlspecialchars($section) ?></summary>
                        <div class="form-grid-2">
                            <?php foreach ($fields as $field): ?>
                                <div class="form-group">
                                    <label for="<?= htmlspecialchars($field) ?>"><?= htmlspecialchars(ucwords(str_replace('_',' ',$field))) ?></label>
                                    <?php if ($choices = fhsPersonnelChoices($field)): ?>
                                        <select id="<?= htmlspecialchars($field) ?>" class="form-control" name="<?= htmlspecialchars($field) ?>"><?= fhsChoiceOptions(array_combine($choices,$choices), in_array($_POST[$field] ?? '',$choices,true) ? $_POST[$field] : '') ?></select>
                                    <?php else: ?>
                                    <input id="<?= htmlspecialchars($field) ?>" type="text" class="form-control" name="<?= htmlspecialchars($field) ?>" maxlength="<?= (int)ManualRegistrationArtifactsService::PIS_FIELDS[$field] ?>" value="<?= htmlspecialchars($_POST[$field] ?? '',ENT_QUOTES,'UTF-8') ?>">
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
            <div class="profile-card">
                <h4>8. Supporting Documents (Optional)</h4>
                <p class="text-muted">Upload available documents for HR verification. Automatic qualification extraction is not performed in exceptional registration.</p>
                <input type="hidden" name="manual_document_count" value="0" data-manual-document-count>
                <?php if ($uploadLimits['count'] > 0): ?>
                    <div class="manual-upload" data-manual-uploader data-max-file="<?= $uploadLimits['file'] ?>" data-max-total="<?= $uploadLimits['total'] ?>" data-max-count="<?= $uploadLimits['count'] ?>" data-document-types="<?= htmlspecialchars(json_encode(ManualRegistrationArtifactsService::DOCUMENT_TYPES), ENT_QUOTES, 'UTF-8') ?>">
                        <label class="web-app-dropzone" data-manual-dropzone for="manual-documents-picker">
                            <span class="web-app-dropzone-icon" aria-hidden="true">⇧</span>
                            <strong>Drag and drop documents here</strong>
                            <span>or <span class="web-app-browse-text">browse files</span> to choose multiple documents</span>
                            <small>PDF, DOCX, TXT, JPG, JPEG, PNG · Up to <?= ManualRegistrationArtifactsService::mbLabel($uploadLimits['file']) ?> per file</small>
                            <input id="manual-documents-picker" type="file" accept=".pdf,.docx,.txt,.jpg,.jpeg,.png" multiple disabled aria-describedby="manual-upload-status">
                        </label>
                        <input type="file" name="manual_documents[]" multiple hidden data-manual-document-input>
                        <div data-manual-files class="web-app-selected-files"><p class="web-app-file-empty">No documents selected. Supporting documents are optional.</p></div>
                        <p id="manual-upload-status" class="web-app-upload-status" role="status" aria-live="polite">Up to <?= $uploadLimits['count'] ?> files · <?= ManualRegistrationArtifactsService::mbLabel($uploadLimits['total']) ?> combined.</p>
                        <noscript><p class="text-muted">JavaScript is required for selecting documents. You can register without documents and upload them through the applicant repository afterwards.</p></noscript>
                    </div>
                    <?php if (!empty($errors) && (int)($_POST['manual_document_count'] ?? 0)>0): ?>
                        <p class="text-muted">For security, browsers cannot restore local files after a failed submission. Re-select your supporting documents before retrying.</p>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="text-muted">Document uploads are unavailable under the current server settings. You can register without supporting documents or contact the system administrator.</p>
                <?php endif; ?>
            </div>
            <div class="profile-card">
                <h4>9. Initial Applicant Instructions</h4>
                <p class="text-muted u-ex-fd36360b45">Use this field for the first applicant-facing email. Include the HR exam/checklist date, time, location, what to bring or prepare, and who to look for. Keep internal HR remarks out of this message.</p>
                <div class="form-group">
                    <label>Registration / HR Test Instructions</label>
                    <textarea name="registration_instructions" required class="form-control" rows="5" placeholder="Example: Please report to the HR Office on [date] at [time]. Bring [requirements]. Look for [name/office]."><?= htmlspecialchars($_POST['registration_instructions'] ?? '') ?></textarea>
                </div>
            </div>

            <div class="u-ex-649cce8881">
                <button type="submit" class="btn btn-primary btn-lg">Register Applicant & Create Application</button>
            </div>
        </form>
    </div>
</main>

<script src="<?= $basePath ?>/public/assets/js/manual-registration.js?v=2"></script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>