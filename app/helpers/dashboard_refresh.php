<?php
/** Dashboard refresh is a read-only request to the same authenticated route. */
function dashboardFragmentRequested(): bool {
    header('Cache-Control: private, no-store, max-age=0');
    $fragment=($_SERVER['REQUEST_METHOD']??'GET')==='GET' && ($_GET['dashboard_fragment']??'')==='1';
    if($fragment){
        header('Content-Type: text/html; charset=UTF-8');
        header('X-FHS-Dashboard-Fragment: 1');
        // AuthMiddleware has already verified this request. Release the session lock
        // so polling cannot block notifications, Outlook sync, or other tabs.
        if(session_status()===PHP_SESSION_ACTIVE) session_write_close();
    }
    return $fragment;
}
