<?php
require_once __DIR__ . '/../../app/config/app.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../app/controllers/ApplicantController.php';

$db = Database::getConnection();
$id = $_GET['id'] ?? null;
$controller = new ApplicantController($db);
$data = $controller->edit($id);

$applicant = $data['applicant'];
$errors = $data['errors'];

// Dynamic base path calculation for XAMPP subfolders
$basePath = str_replace($_SERVER['DOCUMENT_ROOT'], '', str_replace('\\', '/', dirname(__DIR__, 2)));

$pageTitle = "Edit Applicant - " . $applicant['full_name'];
include __DIR__ . '/../../app/views/layouts/header.php';
include __DIR__ . '/../../app/views/layouts/navbar.php';
include __DIR__ . '/../../app/views/layouts/sidebar.php';
?>

<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/extracted-inline.css?v=<?= time() ?>">
<link rel="stylesheet" href="<?= $basePath ?>/public/assets/css/module2.css">

<main class="main-content">
    <div class="container-fluid">
        <!-- Section Header -->
        <div class="section-toolbar">
            <div>
                <h2>Edit Applicant Details</h2>
                <p class="text-muted">Update profile information for <strong><?= htmlspecialchars($applicant['full_name']) ?></strong>.</p>
            </div>
            <a href="<?= $basePath ?>/modules/module2-profile/applicant-view.php?id=<?= $applicant['id'] ?>" class="btn btn-secondary">← Cancel & Return</a>
        </div>

        <!-- Error Banner -->
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger u-ex-0a6a1bc8a7">
                <ul class="u-ex-2b109586d3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- Edit Form -->
        <form method="POST" action="">
            <div class="profile-card">
                <div class="profile-card-header"><h4>Identity & Personal Details</h4></div>
                <div class="form-grid-3">
                    <div class="form-group"><label for="title">Title / Salutation</label><select id="title" name="title" class="form-control"><option value="">Select title</option><?php foreach (['Dr.','Prof.','Engr.','Arch.','Rev.','Mr.','Ms.','Mrs.'] as $v): ?><option value="<?= htmlspecialchars($v) ?>" <?= ($applicant['title'] ?? '') === $v ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label for="first_name">First Name *</label><input id="first_name" type="text" name="first_name" class="form-control" required maxlength="100" value="<?= htmlspecialchars($applicant['first_name']) ?>"></div>
                    <div class="form-group"><label for="middle_name">Middle Name</label><input id="middle_name" type="text" name="middle_name" class="form-control" maxlength="100" value="<?= htmlspecialchars($applicant['middle_name'] ?? '') ?>"></div>
                    <div class="form-group"><label for="last_name">Last Name *</label><input id="last_name" type="text" name="last_name" class="form-control" required maxlength="100" value="<?= htmlspecialchars($applicant['last_name']) ?>"></div>
                    <div class="form-group"><label for="suffix">Suffix</label><input id="suffix" type="text" name="suffix" class="form-control" maxlength="30" value="<?= htmlspecialchars($applicant['suffix'] ?? '') ?>"></div>
                    <div class="form-group"><label for="former_name">Former / Maiden Name</label><input id="former_name" type="text" name="former_name" class="form-control" maxlength="200" value="<?= htmlspecialchars($applicant['former_name'] ?? '') ?>"></div>
                    <div class="form-group"><label for="date_of_birth">Date of Birth</label><input id="date_of_birth" type="date" name="date_of_birth" class="form-control" max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($applicant['date_of_birth'] ?? '') ?>"></div>
                </div>
            </div>

            <div class="profile-card"><h4>Contact Information</h4><div class="form-grid-2">
                <div class="form-group"><label for="email">Personal Email Address</label><input id="email" type="email" name="email" class="form-control" maxlength="150" value="<?= htmlspecialchars($applicant['email'] ?? '') ?>"></div>
                <div class="form-group"><label for="phone">Primary Contact Number</label><input id="phone" type="tel" name="phone" class="form-control" maxlength="50" value="<?= htmlspecialchars($applicant['phone'] ?? '') ?>"></div>
                <div class="form-group"><label for="secondary_phone">Secondary / Landline Number</label><input id="secondary_phone" type="tel" name="secondary_phone" class="form-control" maxlength="50" value="<?= htmlspecialchars($applicant['secondary_phone'] ?? '') ?>"></div>
            </div></div>

            <div class="profile-card"><h4>Current Residential Address</h4><div class="form-grid-2">
                <div class="form-group"><label for="address_line">House / Unit / Street / Subdivision</label><input id="address_line" type="text" name="address_line" class="form-control" maxlength="255" value="<?= htmlspecialchars(($applicant['address_line'] ?? '') ?: ($applicant['address'] ?? '')) ?>"></div>
                <div class="form-group"><label for="barangay">Barangay / District</label><input id="barangay" type="text" name="barangay" class="form-control" maxlength="100" value="<?= htmlspecialchars($applicant['barangay'] ?? '') ?>"></div>
                <div class="form-group"><label for="city">City / Municipality</label><input id="city" type="text" name="city" class="form-control" maxlength="100" value="<?= htmlspecialchars($applicant['city'] ?? '') ?>"></div>
                <div class="form-group"><label for="province">Province / State</label><input id="province" type="text" name="province" class="form-control" maxlength="100" value="<?= htmlspecialchars($applicant['province'] ?? '') ?>"></div>
                <div class="form-group"><label for="postal_code">Postal Code</label><input id="postal_code" type="text" name="postal_code" class="form-control" maxlength="20" value="<?= htmlspecialchars($applicant['postal_code'] ?? '') ?>"></div>
                <div class="form-group"><label for="country">Country</label><input id="country" type="text" name="country" class="form-control" maxlength="100" value="<?= htmlspecialchars(($applicant['country'] ?? '') ?: 'Philippines') ?>"></div>
            </div></div>

            <div class="profile-card"><h4>Permanent Address</h4>
                <div class="form-group"><label class="u-ex-5e45e6a880"><input type="checkbox" id="permanent_same_as_current" name="permanent_same_as_current" value="1" <?= !empty($applicant['permanent_same_as_current']) ? 'checked' : '' ?>> Same as current residential address</label></div>
                <div id="permanent-address-fields" class="form-grid-2">
                    <div class="form-group"><label for="permanent_address_line">House / Unit / Street / Subdivision</label><input id="permanent_address_line" type="text" name="permanent_address_line" class="form-control" maxlength="255" value="<?= htmlspecialchars($applicant['permanent_address_line'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_barangay">Barangay / District</label><input id="permanent_barangay" type="text" name="permanent_barangay" class="form-control" maxlength="100" value="<?= htmlspecialchars($applicant['permanent_barangay'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_city">City / Municipality</label><input id="permanent_city" type="text" name="permanent_city" class="form-control" maxlength="100" value="<?= htmlspecialchars($applicant['permanent_city'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_province">Province / State</label><input id="permanent_province" type="text" name="permanent_province" class="form-control" maxlength="100" value="<?= htmlspecialchars($applicant['permanent_province'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_postal_code">Postal Code</label><input id="permanent_postal_code" type="text" name="permanent_postal_code" class="form-control" maxlength="20" value="<?= htmlspecialchars($applicant['permanent_postal_code'] ?? '') ?>"></div>
                    <div class="form-group"><label for="permanent_country">Country</label><input id="permanent_country" type="text" name="permanent_country" class="form-control" maxlength="100" value="<?= htmlspecialchars(($applicant['permanent_country'] ?? '') ?: 'Philippines') ?>"></div>
                </div>
            </div>

            <div class="profile-card"><h4>Citizenship & Work Eligibility</h4><div class="form-grid-3">
                <div class="form-group"><label for="nationality">Nationality</label><input id="nationality" type="text" name="nationality" class="form-control" maxlength="100" value="<?= htmlspecialchars($applicant['nationality'] ?? '') ?>"></div>
                <div class="form-group"><label for="citizenship_status">Citizenship Status</label><select id="citizenship_status" name="citizenship_status" class="form-control"><option value="">Select status</option><?php foreach (['Filipino citizen','Dual citizen','Foreign national'] as $v): ?><option value="<?= htmlspecialchars($v) ?>" <?= ($applicant['citizenship_status'] ?? '') === $v ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label for="additional_citizenship">Additional Citizenship(s)</label><input id="additional_citizenship" type="text" name="additional_citizenship" class="form-control" maxlength="255" value="<?= htmlspecialchars($applicant['additional_citizenship'] ?? '') ?>"></div>
                <div class="form-group"><label for="work_authorization_status">Work Authorization</label><select id="work_authorization_status" name="work_authorization_status" class="form-control"><option value="">Select status</option><?php foreach (['Not applicable','Citizen / no permit required','Permanent resident','Valid work permit / visa held','Work permit / visa required','Sponsorship required','Other / to be verified'] as $v): ?><option value="<?= htmlspecialchars($v) ?>" <?= ($applicant['work_authorization_status'] ?? '') === $v ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option><?php endforeach; ?></select></div>
            </div><p class="text-muted u-ex-412f5b7a34">Government identification and payroll identifiers are not stored in this registration section.</p></div>

            <!-- Bottom Action Toolbar -->
            <div class="u-ex-a6650407b1">
                <a href="<?= $basePath ?>/modules/module2-profile/applicant-view.php?id=<?= $applicant['id'] ?>" class="btn btn-secondary">Cancel</a>
                <button type="submit" class="btn btn-primary">Save Profile Changes</button>
            </div>
        </form>
    </div>
</main>

<script>
(function () {
    const toggle = document.getElementById('permanent_same_as_current');
    const fields = document.getElementById('permanent-address-fields');
    if (!toggle || !fields) return;
    const sync = () => {
        fields.classList.toggle('ex-display-none-force', toggle.checked);
        if (toggle.checked) {
            [['address_line','permanent_address_line'],['barangay','permanent_barangay'],['city','permanent_city'],['province','permanent_province'],['postal_code','permanent_postal_code'],['country','permanent_country']].forEach(([from,to]) => { const a=document.getElementById(from), b=document.getElementById(to); if(a&&b)b.value=a.value; });
        }
    };
    toggle.addEventListener('change', sync);
    ['address_line','barangay','city','province','postal_code','country'].forEach(id => { const el=document.getElementById(id); if(el) el.addEventListener('input', sync); });
    sync();
})();
</script>
<?php include __DIR__ . '/../../app/views/layouts/footer.php'; ?>