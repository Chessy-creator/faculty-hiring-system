<?php
// app/views/components/alerts.php
$flashTypes = [
    'flash_success' => 'alert-success',
    'flash_error'   => 'alert-danger',
    'flash_warning' => 'alert-warning',
    'flash_info'    => 'alert-info'
];

foreach ($flashTypes as $key => $class) {
    if (!empty($_SESSION[$key])) {
        echo '<div class="alert ' . $class . ' alert-dismissible">';
        echo htmlspecialchars($_SESSION[$key], ENT_QUOTES, 'UTF-8');
        echo '<button type="button" class="alert-close" onclick="this.parentElement.remove()">&times;</button>';
        echo '</div>';
        unset($_SESSION[$key]);
    }
}