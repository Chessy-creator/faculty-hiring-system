<?php
// app/views/layouts/sidebar.php
if (!isAuthenticated()) return;

$currentUser = currentUser() ?? [];
$currentUri = $_SERVER['REQUEST_URI'] ?? '';
$initials = strtoupper(substr($currentUser['first_name'] ?? 'U', 0, 1) . substr($currentUser['last_name'] ?? 'S', 0, 1));
// The Developer overview is the Developer's dashboard, not a second navigation item.
$isDeveloperDashboard = hasRole('Developer');
$dashboardHref = BASE_URL . ($isDeveloperDashboard ? '/modules/module9-developer/dashboard.php' : '/public/index.php');
$dashboardActive = $isDeveloperDashboard
    ? (strpos($currentUri, '/module9-developer/dashboard') !== false)
    : (strpos($currentUri, '/public/index.php') !== false || $currentUri === '/' || substr($currentUri, -1) === '/');

if (!function_exists('isNavActive')) {
    function isNavActive($uriPattern, $currentUri) {
        return strpos($currentUri, $uriPattern) !== false ? 'active' : '';
    }
}
?>

<aside class="app-sidebar" id="appSidebar">
    <!-- Brand Header (Page 2) -->
    <div class="sidebar-brand">
        <div class="sidebar-brand-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 10v6M2 10l10-5 10 5-10 5z"></path>
                <path d="M6 12v5c3 3 9 3 12 0v-5"></path>
            </svg>
        </div>
        <div class="sidebar-brand-text">
            <span class="sidebar-brand-title">Faculty Hiring</span>
            <span class="sidebar-brand-sub">Institutional System</span>
        </div>
    </div>

    <!-- Navigation List with Icons -->
    <nav class="sidebar-nav">
        <div class="nav-category">General</div>
        <a href="<?= htmlspecialchars($dashboardHref, ENT_QUOTES, 'UTF-8') ?>" class="nav-item <?= $dashboardActive ? 'active' : '' ?>">
            <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect>
            </svg>
            <span>Dashboard</span>
        </a>

        <?php if (!hasRole('System Administrator', 'Developer','Seasoned Faculty')): ?>
        <a href="<?= BASE_URL ?>/modules/module6-monitoring/events-calendar.php" class="nav-item <?= isNavActive('/module6-monitoring/events-calendar', $currentUri) ?>">
            <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="5" width="18" height="16" rx="2"></rect><path d="M7 3v4M17 3v4M3 10h18"></path><path d="M8 14h3v3H8z"></path>
            </svg>
            <span>Events</span>
        </a>
        <?php endif; ?>

        <?php if (hasRole('HR', 'Human Resources', 'Program Head', 'Academic Head', 'School Administrator', 'SCHOOL_ADMIN')): ?>
        <a href="<?= BASE_URL ?>/modules/module8-admin/departments/organization.php" class="nav-item <?= isNavActive('/departments/organization.php', $currentUri) ?>">
            <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="9" y="2" width="6" height="5" rx="1"/><rect x="2" y="17" width="6" height="5" rx="1"/><rect x="9" y="17" width="6" height="5" rx="1"/><rect x="16" y="17" width="6" height="5" rx="1"/>
                <path d="M12 7v5M5 17v-5h14v5M12 12v5"/>
            </svg>
            <span>Hierarchy</span>
        </a>
        <?php endif; ?>

        <?php if (hasRole('HR', 'Human Resources', 'Program Head', 'Academic Head', 'School Administrator', 'SCHOOL_ADMIN')): ?>
        <a href="<?= BASE_URL ?>/modules/module8-admin/departments/academic-terms.php" class="nav-item <?= isNavActive('/departments/academic-terms.php', $currentUri) ?>">
            <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 10h18M8 15l2 2 5-5"/></svg>
            <span>Academic Terms</span>
        </a>
        <?php endif; ?>

        <?php if (hasRole('Seasoned Faculty')): ?>
        <a class="nav-item" href="<?= BASE_URL ?>/modules/module5-workflow/hiring-process.php">Assigned Teaching Demonstrations</a>
        <?php endif; ?>
        <!-- =====================================================
             SYSTEM ADMINISTRATOR
        ====================================================== -->
        <?php if (hasRole('System Administrator')): ?>
            <div class="nav-category">System Oversight</div>
            <a href="<?= BASE_URL ?>/modules/module8-admin/operations.php" class="nav-item <?= isNavActive('/module8-admin/operations.php', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Operations</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/module8-admin/security.php" class="nav-item <?= isNavActive('/module8-admin/security.php', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2 4 6v6c0 5 3.5 8 8 10 4.5-2 8-5 8-10V6z"/><path d="m9 12 2 2 4-4"/></svg><span>Security</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/module1-auth/audit-logs.php" class="nav-item <?= isNavActive('/module1-auth/audit-logs', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg><span>Audit Logs</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/module8-admin/incidents.php" class="nav-item <?= isNavActive('/module8-admin/incidents.php', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v16H4zM8 9h8M8 13h8M8 17h5"/></svg><span>Incidents</span>
            </a>
        <?php endif; ?>


        <!-- =====================================================
             DEVELOPER — separate from the local-only developer login
        ====================================================== -->
        <?php if (hasRole('Developer')): ?>
            <div class="nav-category">Diagnostics & Maintenance</div>
            <a href="<?= BASE_URL ?>/modules/module9-developer/diagnostics.php" class="nav-item <?= isNavActive('/module9-developer/diagnostics', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v16H4zM8 8h8M8 12h8M8 16h5"/></svg><span>Diagnostics</span></a>
            <a href="<?= BASE_URL ?>/modules/module9-developer/events.php" class="nav-item <?= isNavActive('/module9-developer/events', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3v12M12 19v2M4 21h16L12 3z"/></svg><span>Error Events</span></a>
            <a href="<?= BASE_URL ?>/modules/module9-developer/database.php" class="nav-item <?= isNavActive('/module9-developer/database', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="4" width="16" height="6" rx="2"/><rect x="4" y="14" width="16" height="6" rx="2"/><path d="M8 7h.01M8 17h.01"/></svg><span>Database</span></a>
            <a href="<?= BASE_URL ?>/modules/module9-developer/releases.php" class="nav-item <?= isNavActive('/module9-developer/releases', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 7h16M4 12h16M4 17h10"/></svg><span>Release History</span></a>
            <div class="nav-category">Testing Controls</div>
            <a href="<?= BASE_URL ?>/modules/module9-developer/workflow-testing.php" class="nav-item <?= isNavActive('/module9-developer/workflow-testing', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Workflow Testing</span></a>
            <a href="<?= BASE_URL ?>/modules/module9-developer/session-inactivity.php" class="nav-item <?= isNavActive('/module9-developer/session-inactivity', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z"/><path d="M12 8v4l3 2"/></svg><span>Session Inactivity</span></a>
            <a href="<?= BASE_URL ?>/modules/module9-developer/local-login-testing.php" class="nav-item <?= isNavActive('/module9-developer/local-login-testing', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg><span>Local Login</span></a>
        <?php endif; ?>

        <!-- =====================================================
             HR / HUMAN RESOURCES
        ====================================================== -->
        <?php if (hasRole('HR', 'Human Resources')): ?>
            <div class="nav-category">Staff Administration</div>
            <a href="<?= BASE_URL ?>/modules/module1-auth/users.php" class="nav-item <?= (strpos($currentUri, '/module1-auth/users') !== false || strpos($currentUri, '/module1-auth/user-create') !== false || strpos($currentUri, '/module1-auth/user-edit') !== false ? 'active' : '') ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M20 8v6M23 11h-6"/></svg>
                <span>Accounts</span>
            </a>
            <div class="nav-category">Communications & Intake</div>
            <a href="<?= BASE_URL ?>/communications/index.php" class="nav-item <?= (strpos(parse_url($currentUri, PHP_URL_PATH) ?: '', '/communications/index.php') !== false ? 'active' : '') ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 5h18v14H3zM3 6l9 8 9-8"/></svg><span>Communications</span></a>
            <a href="<?= BASE_URL ?>/communications/templates.php" class="nav-item <?= isNavActive('/communications/templates', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2h9l4 4v16H6zM9 11h7M9 15h7"/></svg><span>Templates</span></a>
            <a href="<?= BASE_URL ?>/outlook/index.php" class="nav-item <?= isNavActive('/outlook/', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"></rect><path d="m2 7 10 7 10-7"></path></svg><span>Outlook</span></a>

            <a href="<?= BASE_URL ?>/intake/index.php" class="nav-item <?= isNavActive('/intake/', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v16H4z"/><path d="M8 9h8M8 13h8M8 17h5"/></svg><span>Applicant Intake</span></a>
            <a href="<?= BASE_URL ?>/web-applications/index.php" class="nav-item <?= isNavActive('/web-applications/', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 4h18v16H3z"/><path d="M7 9h10M7 13h10M7 17h7"/></svg><span>Online Applications</span></a>

            <div class="nav-category">Applicants & Qualifications</div>

            <a href="<?= BASE_URL ?>/modules/module2-profile/applicants.php" class="nav-item <?= isNavActive('/module2-profile/applicants', $currentUri) || isNavActive('/module2-profile/applicant-view', $currentUri) ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle>
            </svg>
                <span>Applicants</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module2-profile/applicant-comparison.php" class="nav-item <?= isNavActive('/module2-profile/applicant-comparison', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="7" r="3.5"></circle><circle cx="17" cy="8" r="2.5"></circle><path d="M2.5 20v-1.5A4.5 4.5 0 0 1 7 14h4a4.5 4.5 0 0 1 4.5 4.5V20z"></path><path d="M16 14h1.5a4 4 0 0 1 4 4v2"></path>
            </svg>
                <span>Evidence Review</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module3-credentials/documents.php" class="nav-item <?= isNavActive('/module3-credentials', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline>
            </svg>
                <span>Credentials</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module4-assessment/assessment.php" class="nav-item <?= isNavActive('/module4-assessment', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>
            </svg>
                <span>Qualifications</span>
            </a>

            <div class="nav-category">Faculty & Staffing</div>

            <a href="<?= BASE_URL ?>/modules/module2-profile/faculty.php" class="nav-item <?= isNavActive('/module2-profile/faculty', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
            </svg>
                <span>Faculty Records</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/vacancy-monitor.php" class="nav-item <?= isNavActive('/positions/vacancy-monitor.php', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21V7l9-4 9 4v14"/><path d="M8 12h8M8 16h8"/></svg>
                <span>Vacancies</span>
            </a>

            <div class="nav-category">Evaluations & Workflow</div>

            <a href="<?= BASE_URL ?>/modules/module5-workflow/hiring-process.php" class="nav-item <?= isNavActive('/module5-workflow', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
            </svg>
                <span>Evaluations</span>
            </a>

            <div class="nav-category">Monitoring</div>

            <a href="<?= BASE_URL ?>/modules/module6-monitoring/hiring-monitor.php" class="nav-item <?= isNavActive('/module6-monitoring/hiring-monitor', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>
            </svg>
                <span>Hiring Monitor</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module6-monitoring/faculty-monitor.php" class="nav-item <?= isNavActive('/module6-monitoring/faculty-monitor', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"></path><circle cx="12" cy="12" r="3"></circle>
            </svg>
                <span>Faculty Monitor</span>
            </a>

            <div class="nav-category">Reports</div>

            <a href="<?= BASE_URL ?>/modules/module7-reports/index.php" class="nav-item <?= isNavActive('/module7-reports', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line>
            </svg>
                <span>Reports</span>
            </a>
        <?php endif; ?>


        <!-- =====================================================
             PROGRAM HEAD
        ====================================================== -->
        <?php if (hasRole('Program Head')): ?>
            <div class="nav-category">Departments & Staffing</div>

            <a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-list.php" class="nav-item <?= isNavActive('/module8-admin/departments/department-', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 21V7l9-4 9 4v14"></path><path d="M9 21v-6h6v6"></path><path d="M7 10h.01M12 10h.01M17 10h.01"></path>
            </svg>
                <span>Departments</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-list.php" class="nav-item <?= isNavActive('/module8-admin/subjects', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
            </svg>
                <span>Subjects</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-list.php" class="nav-item <?= isNavActive('/module8-admin/positions/position-', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="2" y="7" width="20" height="14" rx="2"></rect><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"></path>
            </svg>
                <span>Positions</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/vacancy-monitor.php" class="nav-item <?= isNavActive('/positions/vacancy-monitor.php', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21V7l9-4 9 4v14"/><path d="M8 12h8M8 16h8"/></svg>
                <span>Vacancies</span>
            </a>

            <div class="nav-category">Applicants & Qualifications</div>

            <a href="<?= BASE_URL ?>/modules/module2-profile/applicants.php" class="nav-item <?= (isNavActive('/module2-profile/applicants', $currentUri) || isNavActive('/module2-profile/applicant-view', $currentUri)) ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle>
            </svg>
                <span>Applicants</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module2-profile/applicant-comparison.php" class="nav-item <?= isNavActive('/module2-profile/applicant-comparison', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="7" r="3.5"></circle><circle cx="17" cy="8" r="2.5"></circle><path d="M2.5 20v-1.5A4.5 4.5 0 0 1 7 14h4a4.5 4.5 0 0 1 4.5 4.5V20z"></path><path d="M16 14h1.5a4 4 0 0 1 4 4v2"></path>
            </svg>
                <span>Evidence Review</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module3-credentials/documents.php" class="nav-item <?= isNavActive('/module3-credentials', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline>
            </svg>
                <span>Credentials</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module4-assessment/assessment.php" class="nav-item <?= isNavActive('/module4-assessment', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>
            </svg>
                <span>Qualifications</span>
            </a>

            <div class="nav-category">Evaluations & Workflow</div>

            <a href="<?= BASE_URL ?>/modules/module5-workflow/hiring-process.php" class="nav-item <?= isNavActive('/module5-workflow', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
            </svg>
                <span>Hiring Workflow</span>
            </a>

            <div class="nav-category">Monitoring & Reports</div>

            <a href="<?= BASE_URL ?>/modules/module6-monitoring/hiring-monitor.php" class="nav-item <?= isNavActive('/module6-monitoring/hiring-monitor', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>
            </svg>
                <span>Hiring Monitor</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module7-reports/index.php" class="nav-item <?= isNavActive('/module7-reports', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line>
            </svg>
                <span>Reports</span>
            </a>
        <?php endif; ?>


        <!-- =====================================================
             ACADEMIC HEAD
        ====================================================== -->
        <?php if (hasRole('Academic Head')): ?>
            <div class="nav-category">Communications</div>
            <a href="<?= BASE_URL ?>/communications/index.php" class="nav-item <?= (strpos(parse_url($currentUri, PHP_URL_PATH) ?: '', '/communications/index.php') !== false ? 'active' : '') ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 5h18v14H3zM3 6l9 8 9-8"/></svg><span>Communications</span></a>
            <a href="<?= BASE_URL ?>/communications/templates.php" class="nav-item <?= isNavActive('/communications/templates', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2h9l4 4v16H6zM9 11h7M9 15h7"/></svg><span>Templates</span></a>
            <div class="nav-category">Academic Standards</div>
            <a href="<?= BASE_URL ?>/modules/module8-admin/maq/maq-list.php" class="nav-item <?= isNavActive('/module8-admin/maq', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16v16H4zM7 9h10M7 14h10"/></svg><span>MAQ Standards</span></a>
            <a href="<?= BASE_URL ?>/modules/module8-admin/evaluation/rubric-list.php" class="nav-item <?= isNavActive('/module8-admin/evaluation', $currentUri) ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 3h14v18H5zM8 8h8M8 12h8M8 16h5"/></svg><span>Evaluation Tools &amp; Rubrics</span></a>
            <div class="nav-category">Departments & Staffing</div>

            <a href="<?= BASE_URL ?>/modules/module8-admin/departments/department-list.php" class="nav-item <?= isNavActive('/module8-admin/departments/department-', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 21V7l9-4 9 4v14"></path><path d="M9 21v-6h6v6"></path><path d="M7 10h.01M12 10h.01M17 10h.01"></path>
            </svg>
                <span>Departments</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module8-admin/subjects/subject-list.php" class="nav-item <?= isNavActive('/module8-admin/subjects', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
            </svg>
                <span>Subjects</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/position-list.php" class="nav-item <?= isNavActive('/module8-admin/positions/position-', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="2" y="7" width="20" height="14" rx="2"></rect><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"></path>
            </svg>
                <span>Positions</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/vacancy-monitor.php" class="nav-item <?= isNavActive('/positions/vacancy-monitor.php', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21V7l9-4 9 4v14"/><path d="M8 12h8M8 16h8"/></svg>
                <span>Vacancies</span>
            </a>

            <div class="nav-category">Applicants & Qualifications</div>

            <a href="<?= BASE_URL ?>/modules/module2-profile/applicants.php" class="nav-item <?= (isNavActive('/module2-profile/applicants', $currentUri) || isNavActive('/module2-profile/applicant-view', $currentUri)) ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle>
            </svg>
                <span>Applicants</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module2-profile/applicant-comparison.php" class="nav-item <?= isNavActive('/module2-profile/applicant-comparison', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="7" r="3.5"></circle><circle cx="17" cy="8" r="2.5"></circle><path d="M2.5 20v-1.5A4.5 4.5 0 0 1 7 14h4a4.5 4.5 0 0 1 4.5 4.5V20z"></path><path d="M16 14h1.5a4 4 0 0 1 4 4v2"></path>
            </svg>
                <span>Evidence Review</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module3-credentials/documents.php" class="nav-item <?= isNavActive('/module3-credentials', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline>
            </svg>
                <span>Credentials</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module4-assessment/assessment.php" class="nav-item <?= isNavActive('/module4-assessment', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>
            </svg>
                <span>Qualifications</span>
            </a>

            <div class="nav-category">Evaluations & Workflow</div>

            <a href="<?= BASE_URL ?>/modules/module5-workflow/hiring-process.php" class="nav-item <?= isNavActive('/module5-workflow', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
            </svg>
                <span>Academic Reviews</span>
            </a>

            <div class="nav-category">Monitoring & Reports</div>

            <a href="<?= BASE_URL ?>/modules/module6-monitoring/hiring-monitor.php" class="nav-item <?= isNavActive('/module6-monitoring/hiring-monitor', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>
            </svg>
                <span>Hiring Monitor</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module7-reports/index.php" class="nav-item <?= isNavActive('/module7-reports', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line>
            </svg>
                <span>Reports</span>
            </a>
        <?php endif; ?>


        <!-- =====================================================
             SCHOOL ADMINISTRATOR
        ====================================================== -->
        <?php if (hasRole('School Administrator', 'SCHOOL_ADMIN')): ?>
            <div class="nav-category">Applicants & Decisions</div>

            <a href="<?= BASE_URL ?>/modules/module2-profile/applicants.php" class="nav-item <?= (isNavActive('/module2-profile/applicants', $currentUri) || isNavActive('/module2-profile/applicant-view', $currentUri)) ? 'active' : '' ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle>
            </svg>
                <span>Applicants</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module2-profile/applicant-comparison.php" class="nav-item <?= isNavActive('/module2-profile/applicant-comparison', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="9" cy="7" r="3.5"></circle><circle cx="17" cy="8" r="2.5"></circle><path d="M2.5 20v-1.5A4.5 4.5 0 0 1 7 14h4a4.5 4.5 0 0 1 4.5 4.5V20z"></path><path d="M16 14h1.5a4 4 0 0 1 4 4v2"></path>
            </svg>
                <span>Evidence Review</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module3-credentials/documents.php" class="nav-item <?= isNavActive('/module3-credentials', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline>
            </svg>
                <span>Credentials</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module5-workflow/hiring-process.php" class="nav-item <?= isNavActive('/module5-workflow', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>
            </svg>
                <span>Final Approval</span>
            </a>

            <div class="nav-category">Staffing & Monitoring</div>

            <a href="<?= BASE_URL ?>/modules/module8-admin/positions/vacancy-monitor.php" class="nav-item <?= isNavActive('/positions/vacancy-monitor.php', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21V7l9-4 9 4v14"/><path d="M8 12h8M8 16h8"/></svg>
                <span>Vacancies</span>
            </a>

            <a href="<?= BASE_URL ?>/modules/module6-monitoring/hiring-monitor.php" class="nav-item <?= isNavActive('/module6-monitoring/hiring-monitor', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>
            </svg>
                <span>Process Monitor</span>
            </a>

            <div class="nav-category">Reports</div>

            <a href="<?= BASE_URL ?>/modules/module7-reports/index.php" class="nav-item <?= isNavActive('/module7-reports', $currentUri) ?>">
                <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line>
            </svg>
                <span>Reports</span>
            </a>
        <?php endif; ?>
    </nav>

    <!-- Bottom User Profile Card with Initials Avatar & Logout (Sample UI) -->
    <div class="sidebar-user-widget">
        <button type="button" class="sidebar-user-info fhs-sidebar-profile-trigger" data-fhs-profile-open aria-haspopup="dialog" aria-controls="fhsProfileDialog" title="Manage my profile">
            <span class="sidebar-user-avatar">
                <?= $initials ?>
            </span>
            <span class="sidebar-user-meta">
                <span class="sidebar-user-name"><?= sanitize(($currentUser['first_name'] ?? 'User') . ' ' . ($currentUser['last_name'] ?? '')) ?></span>
                <span class="sidebar-user-role"><?= sanitize($currentUser['role_name'] ?? 'Personnel') ?></span>
            </span>
        </button>
        <button type="button" class="sidebar-logout-btn" data-fhs-logout-open aria-haspopup="dialog" aria-controls="fhsLogoutDialog">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                <polyline points="16 17 21 12 16 7"></polyline>
                <line x1="21" y1="12" x2="9" y2="12"></line>
            </svg>
            <span>Logout</span>
        </button>
    </div>
</aside>