<?php
require_once __DIR__ . '/../../app/services/AuthService.php';
require_once __DIR__ . '/../../app/helpers/permissions.php';
$link=$_SESSION['ms_link']??null;
if (!is_array($link) || time()-($link['time']??0)>600) { unset($_SESSION['ms_link']); header('Location: '.BASE_URL.'/modules/module1-auth/login.php'); exit; }
if (empty($_SESSION['ms_link_csrf'])) $_SESSION['ms_link_csrf']=bin2hex(random_bytes(24));
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!hash_equals($_SESSION['ms_link_csrf'],(string)($_POST['csrf']??''))) $error='Invalid form submission.';
    elseif (++$_SESSION['ms_link']['attempts']>5) { unset($_SESSION['ms_link']); header('Location: '.BASE_URL.'/modules/module1-auth/login.php'); exit; }
    else {
        $model=new User(); $user=$model->findById((int)$link['uid']);
        if (!$user || !(bool)$user['is_active'] || $model->hasMicrosoftIdentity((int)$user['id'])) $error='Account is unavailable. Contact administrator.';
        elseif (!password_verify((string)($_POST['password']??''),$user['password_hash'])) $error='Incorrect FHS password.';
        else {
            try {
                $model->linkMicrosoftIdentity((int)$user['id'],$link['tenant'],$link['subject']);
                (new AuthService())->completeMicrosoftLogin($user);
                unset($_SESSION['ms_link_csrf']);
                header('Location: '.BASE_URL.'/public/index.php'); exit;
            } catch(Throwable $e) { error_log('SSO linking: '.$e->getMessage()); $error='Unable to link account. Contact administrator.'; }
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Link Microsoft Account - FHS</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/global.css"><link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/forms.css"><link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/components.css"><link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/module1.css"><link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/microsoft-sso.css"><link rel="stylesheet" href="<?= BASE_URL ?>/public/assets/css/form-validation.css?v=2">
<script src="<?= BASE_URL ?>/public/assets/js/form-validation.js?v=5" defer></script>
</head>
<body class="auth-page-body"><div class="auth-container"><h1 class="auth-brand-title">Faculty Hiring System</h1><div class="auth-card"><div class="auth-header"><h2>Confirm existing FHS account</h2><p>For your first Microsoft login only, enter your current Faculty Hiring System password to securely link the two accounts.</p></div>
<?php if($error!==''): ?><p role="alert"><?= htmlspecialchars($error,ENT_QUOTES,'UTF-8') ?></p><?php endif; ?>
<form method="post" class="auth-form"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ms_link_csrf'],ENT_QUOTES,'UTF-8') ?>"><div class="form-group"><label for="password">Current FHS password</label><div class="ms-password-field"><input class="form-control" type="password" name="password" id="password" required autocomplete="current-password"><button type="button" class="ms-password-toggle" data-toggle-password="password" aria-label="Show password" aria-pressed="false">Show</button></div></div><button class="auth-submit-btn" type="submit">Link and continue</button></form>
<p><a href="<?= BASE_URL ?>/modules/module1-auth/login.php">Cancel</a></p></div></div><script src="<?= BASE_URL ?>/public/assets/js/microsoft-sso.js"></script></body></html>
