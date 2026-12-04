<?php
require_once __DIR__ . '/../../../app/config/app.php';
require_once __DIR__ . '/../../../app/config/database.php';
require_once __DIR__ . '/../../../app/helpers/auth.php';
require_once __DIR__ . '/../../../app/middleware/RoleMiddleware.php';
require_once __DIR__ . '/../../../app/models/Department.php';

// Read-only academic hierarchy for recruitment and academic leadership roles only.
// Faculty profile access remains separately enforced by FacultyController.
RoleMiddleware::allow('HR', 'Human Resources', 'Program Head', 'Academic Head',
    'School Administrator', 'SCHOOL_ADMIN');

$db = Database::getConnection();
$viewerId = (int)(getCurrentUser()['id'] ?? 0);
$model = new Department($db);
// Always load all active academic departments, regardless of the signed-in role.
$departments = $model->getOrganizationHierarchy();
$academicHeads = $model->getAcademicHeads();
$schoolAdministrators = $model->getSchoolAdministrators();
$departmentCount = count($departments);
$facultyCount = array_sum(array_map(static fn(array $dept): int => count($dept['faculty']), $departments));
$assignedHeads = count(array_unique(array_filter(array_map(
    static fn(array $dept): int => ($dept['head_first_name'] ?? null) !== null ? (int)$dept['program_head_user_id'] : 0,
    $departments
))));

// Render only personnel names and positions, not applicant contact or private fields.
function organizationEscape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function organizationPersonName(array $person): string {
    return trim(implode(' ', array_filter([
        $person['title'] ?? '', $person['first_name'] ?? '', $person['middle_name'] ?? '',
        $person['last_name'] ?? '', $person['suffix'] ?? ''
    ], static fn($part): bool => trim((string)$part) !== '')));
}

$pageTitle = 'Organizational Hierarchy';
$extraCss = ['module8.css', 'organizational-hierarchy.css'];
require_once __DIR__ . '/../../../app/views/layouts/header.php';
require_once __DIR__ . '/../../../app/views/layouts/navbar.php';
?>
<div class="m8-layout">
    <?php require_once __DIR__ . '/../../../app/views/layouts/sidebar.php'; ?>
    <main class="m8-main-content">
        <div class="org-page" data-org-directory>
            <header class="m8-header org-page-header">
                <div>
                    <h1>Organizational Hierarchy</h1>
                    <p class="m8-subtitle">Explore the academic structure from School Administrator to faculty.</p>
                </div>
                <span class="org-read-only">Organization-wide · Read only</span>
            </header>

            <div class="org-overview" aria-label="Hierarchy overview">
                <div class="org-overview-item"><strong><?= $departmentCount ?></strong><span><?= $departmentCount === 1 ? 'Department' : 'Departments' ?></span></div>
                <div class="org-overview-item"><strong><?= $assignedHeads ?></strong><span><?= $assignedHeads === 1 ? 'Assigned Program Head' : 'Assigned Program Heads' ?></span></div>
                <div class="org-overview-item"><strong><?= $facultyCount ?></strong><span>Active Faculty</span></div>
            </div>

            <section class="org-chart" aria-label="Academic organizational chart">
                <?php if ($departmentCount > 0): ?>
                <div class="org-controls">
                    <label class="org-search-label" for="orgHierarchySearch">Search hierarchy</label>
                    <div class="org-control-row">
                        <input id="orgHierarchySearch" type="search" class="org-search" placeholder="Find a department, Program Head, or faculty member" autocomplete="off">
                        <button id="orgExpandAll" class="org-toggle" type="button">Expand all</button>
                    </div>
                    <p class="org-result-summary" id="orgResultSummary" aria-live="polite"><?= $departmentCount ?> <?= $departmentCount === 1 ? 'department' : 'departments' ?> · <?= $facultyCount ?> active <?= $facultyCount === 1 ? 'faculty member' : 'faculty members' ?></p>
                </div>
                <?php endif; ?>
                <div class="org-map-toolbar" role="toolbar" aria-label="Chart navigation controls">
                    <span class="org-map-help">Drag to move · Scroll to zoom</span>
                    <div class="org-map-actions">
                        <button class="org-map-button" type="button" id="orgZoomOut" aria-label="Zoom out" title="Zoom out">&minus;</button>
                        <output id="orgZoomValue" class="org-zoom-value" aria-live="off">100%</output>
                        <button class="org-map-button" type="button" id="orgZoomIn" aria-label="Zoom in" title="Zoom in">+</button>
                        <button class="org-map-button org-map-text-button" type="button" id="orgFit" title="Fit the chart in the available space">Fit to screen</button>
                        <button class="org-map-button org-map-text-button" type="button" id="orgReset" title="Center chart at actual size">Reset</button>
                    </div>
                </div>
                <div class="org-tree-viewport" role="region" aria-label="Interactive academic organization chart. Drag to move; use toolbar buttons or wheel to zoom." tabindex="0">
                    <div class="org-tree-stage">
                        <div class="org-tree-canvas">
                            <div class="org-leadership-stack">
                                <div class="org-leader-node org-school-node" data-org-school>
                                    <span class="org-leader-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="4" y="4" width="16" height="17" rx="2"/><path d="M9 21v-5h6v5M8 8h2M14 8h2M8 12h2M14 12h2"/></svg>
                                    </span>
                                    <span class="org-leader-label">School Administrator</span>
                                    <?php if ($schoolAdministrators): ?>
                                        <?php foreach ($schoolAdministrators as $leader): ?>
                                            <strong class="org-leader-name"><?= organizationEscape(organizationPersonName($leader)) ?></strong>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <span class="org-unassigned">No active account assigned</span>
                                    <?php endif; ?>
                                </div>
                                <div class="org-leadership-connector" aria-hidden="true"></div>
                                <div class="org-leader-node org-academic-node" data-org-academic>
                                    <span class="org-leader-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M2 10l10-5 10 5-10 5-10-5zM6 12v5c3 3 9 3 12 0v-5"/></svg>
                                    </span>
                                    <span class="org-leader-label">Academic Head</span>
                                    <?php if ($academicHeads): ?>
                                        <?php foreach ($academicHeads as $head): ?>
                                            <strong class="org-leader-name"><?= organizationEscape(organizationPersonName($head)) ?></strong>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <span class="org-unassigned">No active account assigned</span>
                                    <?php endif; ?>
                                </div>
                            </div>

                <?php if ($departmentCount > 0): ?>
                <div class="org-connector" aria-hidden="true"></div>
                <div class="org-branches">
                    <?php foreach ($departments as $department):
                        $faculty = $department['faculty'];
                        $headAssigned = ($department['head_first_name'] ?? null) !== null;
                        $headName = $headAssigned ? organizationPersonName(['first_name' => $department['head_first_name'], 'last_name' => $department['head_last_name']]) : 'Not assigned';
                        $isOpen = $departmentCount === 1;
                        // Only offer links for records the faculty controller already permits this user to open.
                        $canViewProfiles = hasRole('HR', 'Academic Head')
                            || (hasRole('Program Head') && (int)$department['program_head_user_id'] === $viewerId);
                    ?>
                    <section class="org-branch" data-org-department>
                        <div class="org-branch-heading" data-org-heading>
                            <h2><?= organizationEscape($department['name']) ?></h2>
                        </div>
                        <div class="org-head-node" data-org-heading>
                            <div class="org-node-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg>
                            </div>
                            <div class="org-head-copy"><span>Program Head</span><strong class="<?= $headAssigned ? '' : 'org-unassigned' ?>"><?= organizationEscape($headName) ?></strong></div>
                        </div>
                        <details class="org-faculty-group" <?= $isOpen ? 'open' : '' ?>>
                            <summary>Active Faculty <span class="org-faculty-count"><?= count($faculty) ?></span></summary>
                            <?php if ($faculty): ?>
                                <ul class="org-faculty-list">
                                    <?php foreach ($faculty as $member): ?>
                                    <li class="org-faculty-member" data-org-faculty>
                                        <div class="org-faculty-info">
                                            <strong><?= organizationEscape(organizationPersonName($member)) ?></strong>
                                            <span><?= organizationEscape($member['position_name']) ?></span>
                                        </div>
                                        <?php if ($canViewProfiles): ?>
                                        <a href="<?= BASE_URL ?>/modules/module2-profile/faculty-view.php?id=<?= (int)$member['faculty_id'] ?>" class="org-profile-link" aria-label="View faculty profile for <?= organizationEscape(organizationPersonName($member)) ?>">View</a>
                                        <?php endif; ?>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p class="org-empty-faculty">No active faculty recorded for this department.</p>
                            <?php endif; ?>
                        </details>
                    </section>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                        </div>
                    </div>
                </div>
                <p class="org-scroll-hint">Tip: drag the chart to navigate, use the mouse wheel or zoom controls to resize, and choose Fit to screen to see the full structure.</p>
                <?php if ($departmentCount > 0): ?>
                    <p class="org-no-results" id="orgNoResults" hidden>No matching departments or faculty. Try a different search.</p>
                <?php else: ?>
                    <div class="org-empty-directory">
                        <h2>No departments available</h2>
                        <p>There are currently no active departments in the system.</p>
                    </div>
                <?php endif; ?>
            </section>
            <p class="org-note">The hierarchy reflects current active departments and active faculty records. Changes to assignments appear after refreshing this page. Faculty without system records and inactive faculty are not shown.</p>
        </div>
    </main>
</div>
<script defer src="<?= BASE_URL ?>/public/assets/js/organizational-hierarchy.js"></script>
<?php require_once __DIR__ . '/../../../app/views/layouts/footer.php'; ?>
