<?php
/**
 * Programme portal roles — BDM and Broadband accounts that see only their own
 * part of the system.
 *
 * How they work:
 *   - users.role stores the portal role (e.g. 'bdm_auditor').
 *   - At sign-in, login_user() puts the portal's BASE role in the session as
 *     'role' (e.g. indigent_capturer) and the portal role as 'portal_role'.
 *     Every existing require_role()/in_array($role, ...) check therefore keeps
 *     working unchanged: the base role decides what the user may DO on a page.
 *   - require_login() then limits WHERE they may go: only the paths in 'allow'
 *     (exact files, or 'dir/' for a whole folder). Anything else is refused,
 *     and the dashboard sends them to their 'home' page.
 *   - The sidebar (header.php) hides every link outside 'allow'.
 *
 * 'modules' is what the Users page and Access Review show for the role
 * (module key from access_matrix.php => access levels in plain words).
 */
function portal_roles(): array
{
    return [
        'bdm_user' => [
            'label' => 'BDM User', 'programme' => 'BDM', 'base' => 'indigent_capturer',
            'summary' => 'Captures beneficiary applications and views the beneficiary profiles.',
            'home' => '/indigent/list.php',
            'allow' => ['/indigent/form.php', '/indigent/save.php', '/indigent/list.php', '/indigent/view.php',
                        '/indigent/view_file.php', '/indigent/print.php'],
            'modules' => ['indigent' => ['View beneficiary profiles', 'Capture / edit beneficiary applications']],
        ],
        'bdm_auditor' => [
            'label' => 'BDM Auditor', 'programme' => 'BDM', 'base' => 'indigent_capturer',
            'summary' => 'Audits assets (scan serial, confirm location) and views the audit history.',
            'home' => '/bdm/asset_audit.php',
            'allow' => ['/bdm/asset_audit.php', '/bdm/asset_audits.php'],
            'modules' => ['bdm_assets' => ['Asset audit', 'Audit history']],
        ],
        'bdm_manager' => [
            'label' => 'BDM Manager', 'programme' => 'BDM', 'base' => 'manager',
            'summary' => 'Views the BDM AI Report and Progress Report, approves installation, procurement and issued-stock files, runs asset audits and manages beneficiary applications.',
            'home' => '/bdm/ai_reporting.php',
            'allow' => ['/bdm/ai_reporting.php', '/bdm/progress.php', '/bdm/progress_import.php', '/bdm/approvals.php', '/bdm/approval_batch.php', '/bdm/payments.php', '/bdm/approvals_compare.php',
                        '/bdm/procurement.php', '/bdm/procurement_batch.php', '/bdm/issued.php', '/bdm/issued_batch.php', '/bdm/reconciliation.php', '/bdm/serial.php', '/bdm/asset_audit.php', '/bdm/asset_audits.php', 'indigent/'],
            'modules' => [
                'bdm_ai_reporting' => ['View AI Report, export exception, cleansing and demographics data'],
                'bdm_progress' => ['View Progress Report and duplicate checks', 'Import beneficiary installations'],
                'bdm_approvals' => ['Import and check installation files', 'Approve or reject flagged rows'],
                'bdm_procurement' => ['Import and check procurement files', 'Approve or reject flagged rows'],
                'bdm_issued' => ['Import and check issued-stock files', 'Approve or reject flagged rows'],
                'bdm_reconciliation' => ['View reconciliation and export', 'Serial history (one box end to end)'],
                'bdm_assets' => ['Asset audit', 'Audit history'],
                'indigent' => ['View', 'Capture / edit', 'Bulk import, exception report and cleansing'],
            ],
        ],
        'broadband_manager' => [
            'label' => 'Broadband Manager', 'programme' => 'Broadband', 'base' => 'manager',
            'summary' => 'Manages the Broadband programme: rollout register and import, AI Report, installation companies, acceptance forms.',
            'home' => '/broadband/rollout_list.php',
            'allow' => ['sites/', 'broadband/'],
            'modules' => [
                'sites' => ['View site completions', 'Import / export', 'Complete / sign acceptance forms'],
                'broadband' => ['View', 'Register / import / edit new sites awaiting rollout', 'Complete / sign pre-assessment forms'],
                'broadband_ai_report' => ['View dashboard / export PDF & PowerPoint'],
                'broadband_setup' => ['Add / rename / deactivate installation companies'],
            ],
        ],
        'broadband_installer' => [
            'label' => 'Broadband Installer', 'programme' => 'Broadband', 'base' => 'field_worker',
            'summary' => 'Submits completed sites with proof of evidence, completes pre-assessment and acceptance forms.',
            'home' => '/sites/list.php',
            'allow' => ['sites/', 'broadband/'],
            'modules' => [
                'sites' => ['View', 'Submit a completed site (POE)', 'Complete / sign acceptance forms'],
                'broadband' => ['View', 'Complete / sign pre-assessment forms'],
            ],
        ],
        'broadband_verification' => [
            'label' => 'Broadband Verification', 'programme' => 'Broadband', 'base' => 'back_office',
            'summary' => 'Verifies submitted site completions and their proof of evidence, signs acceptance forms.',
            'home' => '/sites/list.php',
            'allow' => ['sites/', 'broadband/'],
            'modules' => [
                'sites' => ['View', 'Verify a submitted site', 'Complete / sign acceptance forms'],
                'broadband' => ['View', 'Complete / sign pre-assessment forms'],
            ],
        ],
    ];
}

function is_portal_role(string $role): bool
{
    return isset(portal_roles()[$role]);
}

/** The role whose permissions a portal role borrows; any other role is returned unchanged. */
function portal_base_role(string $role): string
{
    return portal_roles()[$role]['base'] ?? $role;
}

/** True if a portal role may open this app-relative path (e.g. /indigent/list.php). */
function portal_path_allowed(string $portalRole, string $relPath): bool
{
    $def = portal_roles()[$portalRole] ?? null;
    if (!$def) {
        return true;
    }
    // import_progress.php only ever returns the user's own import progress (see includes/import_progress.php).
    if (in_array($relPath, ['/change_password.php', '/logout.php', '/login.php', '/import_progress.php', '/account/mfa.php', '/mfa_verify.php'], true)) {
        return true;
    }
    $relPath = strtok($relPath, '?');
    foreach ($def['allow'] as $rule) {
        if (substr($rule, -1) === '/' ? strpos($relPath, '/' . $rule) === 0 : $relPath === $rule) {
            return true;
        }
    }
    return false;
}

/**
 * The sign-in options shown on the login page before credentials are asked
 * for. 'roles' lists which account roles may use the option.
 */
function login_portals(): array
{
    $portals = [];
    foreach (portal_roles() as $key => $def) {
        $portals[$key] = ['label' => $def['label'], 'programme' => $def['programme'], 'summary' => $def['summary'], 'roles' => [$key]];
    }
    $portals['staff'] = [
        'label' => 'MEL Staff / Administrator', 'programme' => 'USAASA MEL',
        'summary' => 'Administrators, managers, planners, reviewers, approvers and other MEL staff.',
        'roles' => ['admin', 'manager', 'viewer', 'field_worker', 'back_office', 'approver', 'indigent_capturer', 'planner'],
    ];
    return $portals;
}
