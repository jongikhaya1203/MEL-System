<?php
/**
 * Data-change audit trail: who created, changed or deleted which record, when,
 * from which page, and the old and new value of every changed field.
 *
 * Recorded by MySQL triggers on each audited table, not by the pages, so every
 * write is captured (all ~100 existing write paths, future code, and SQL run by
 * hand) and no page can forget to log. The triggers write to data_audit_log,
 * which has its own triggers refusing UPDATE and DELETE, so the log is
 * append-only for the application.
 *
 * Who and where come from session variables set on each connection:
 *   @audit_ip, @audit_request  config/db.php (every request and CLI script)
 *   @audit_user_id             require_login() in includes/auth.php
 *   @audit_bulk                import_begin() and the BDM purge: while set, the
 *                              high-volume tables ('bulk' below) are not logged
 *                              row by row; the import or purge itself is
 *                              recorded in import_log.
 *
 * Triggers are generated from the tables' current columns, so they must be
 * rebuilt after schema.sql adds columns: deploy/apply_schema.php does this, and
 * a super admin can do it from Admin > Audit Trail (which also flags triggers
 * that are missing or out of date).
 */

/**
 * Audited tables => options:
 *   'bulk'    skip while @audit_bulk is set (imports and purges of many thousands of rows)
 *   'only'    log updates only, and only these columns
 *   'when'    extra condition (on OLD/NEW) for logging an update
 *   'exclude' columns never logged (large or derived)
 * Not audited: staging/import tables, caches, logs, and append-only history
 * tables that are already their own audit trail (deadline revisions, payment events).
 */
function audit_tables(): array
{
    // BDM file rows: log a person's approve/reject decision on a flagged row (and its reversal), not the import itself.
    $decision = ['only' => ['decision', 'decision_note', 'decided_by'],
        'when' => "NOT (OLD.decision <=> NEW.decision) AND (NEW.decision IN ('approved','rejected') OR OLD.decision IN ('approved','rejected'))"];
    return [
        'projects' => [],
        'findings_register' => [],
        'risks' => [],
        'indicators' => [],
        'indicator_actuals' => [],
        'installer_allocations' => [],
        'allocation_progress_updates' => [],
        'sites' => [],
        'site_poe_documents' => [],
        'site_acceptance_forms' => [],
        'site_pre_assessments' => [],
        'broadband_rollout_sites' => [],
        'broadband_installation_companies' => [],
        'indigent_applications' => ['bulk' => true, 'exclude' => ['source_row']],
        'assets' => ['bulk' => true],
        'asset_types' => [],
        'asset_products' => [],
        'asset_locations' => [],
        'asset_audits' => [],
        'dt_projects' => [],
        'dt_deliverables' => [],
        'dt_documents' => [],
        'dt_signoffs' => [],
        'dt_workflow_steps' => [],
        'dt_governance_bodies' => [],
        'dt_governance_members' => [],
        'cms_pages' => [],
        'site_settings' => [],
        'notification_rules' => [],
        'users' => ['exclude' => ['last_login_at', 'failed_login_attempts', 'mfa_last_step']],
        'user_module_denials' => [],
        'ad_settings' => [],
        'ad_group_mappings' => [],
        'bdm_approval_rows' => $decision,
        'bdm_procurement_rows' => $decision,
        'bdm_issued_rows' => $decision,
    ];
}

/** Human-readable names for the audited tables. */
function audit_table_label(string $table): string
{
    static $labels = [
        'findings_register' => 'Findings & lessons', 'risks' => 'Risks', 'indicators' => 'Indicators', 'indicator_actuals' => 'Indicator actuals',
        'installer_allocations' => 'Planning allocations', 'allocation_progress_updates' => 'Allocation progress', 'sites' => 'Site completions',
        'site_poe_documents' => 'Site POE documents', 'site_acceptance_forms' => 'Acceptance forms', 'site_pre_assessments' => 'Pre-assessments',
        'broadband_rollout_sites' => 'Broadband rollout sites', 'broadband_installation_companies' => 'Installation companies',
        'indigent_applications' => 'Indigent applications', 'assets' => 'Assets', 'asset_types' => 'Asset types', 'asset_products' => 'Asset products',
        'asset_locations' => 'Asset locations', 'asset_audits' => 'Asset audits', 'dt_projects' => 'DT projects', 'dt_deliverables' => 'DT deliverables',
        'dt_documents' => 'DT documents', 'dt_signoffs' => 'DT sign-offs', 'dt_workflow_steps' => 'DT workflow steps', 'dt_governance_bodies' => 'Governance bodies',
        'dt_governance_members' => 'Governance members', 'cms_pages' => 'CMS pages', 'site_settings' => 'Site settings', 'notification_rules' => 'Notification rules',
        'users' => 'Users', 'user_module_denials' => 'Module access denials', 'ad_settings' => 'Directory (AD) settings', 'ad_group_mappings' => 'AD group mappings',
        'bdm_approval_rows' => 'BDM approvals file rows', 'bdm_procurement_rows' => 'BDM procurement file rows', 'bdm_issued_rows' => 'BDM issued-stock file rows',
        'projects' => 'Projects',
    ];
    return $labels[$table] ?? $table;
}

/** Columns whose values are never written to the log (only that they changed). */
function audit_is_redacted(string $column): bool
{
    return $column === 'password_hash' || str_ends_with($column, '_password') || in_array($column, ['mfa_secret', 'mfa_recovery_codes'], true);
}

/** The generated trigger bodies for one table: trigger name => [event, body]. Empty if the table doesn't exist. */
function audit_trigger_defs(PDO $pdo, string $table, array $opt): array
{
    $s = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
    $s->execute([$table]);
    $cols = $s->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!$cols) {
        return [];
    }
    $s = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX");
    $s->execute([$table]);
    $pk = $s->fetchAll(PDO::FETCH_COLUMN);

    $exclude = array_merge(['updated_at'], $opt['exclude'] ?? []);
    $logged = array_filter(array_keys($cols), fn($c) => !in_array($c, $exclude, true));
    $value = function (string $row, string $c) use ($cols): string {
        if (audit_is_redacted($c)) {
            return "IF($row.`$c` IS NULL, NULL, '[redacted]')";
        }
        if (in_array($cols[$c], ['blob', 'mediumblob', 'longblob', 'binary', 'varbinary'], true)) {
            return "IF($row.`$c` IS NULL, NULL, '[binary]')";
        }
        return "$row.`$c`";
    };
    $key = fn(string $row) => $pk ? 'CONCAT_WS(\'/\', ' . implode(', ', array_map(fn($c) => "$row.`$c`", $pk)) . ')' : 'NULL';
    $bulk = !empty($opt['bulk']) ? '@audit_bulk IS NULL' : '1';
    $insert = fn(string $action, string $row, string $changes) =>
        "INSERT INTO data_audit_log (table_name, record_id, action, changes, user_id, ip_address, request) VALUES ("
        . $pdo->quote($table) . ", {$key($row)}, '$action', $changes, @audit_user_id, @audit_ip, @audit_request);";
    $snapshot = fn(string $row) => 'JSON_OBJECT(' . implode(', ', array_map(fn($c) => $pdo->quote($c) . ', ' . $value($row, $c), $logged)) . ')';

    $updCols = isset($opt['only']) ? array_values(array_intersect($opt['only'], $logged)) : $logged;
    $diff = implode(",\n        ", array_map(fn($c) => "IF(OLD.`$c` <=> NEW.`$c`, NULL, CONCAT(JSON_QUOTE(" . $pdo->quote($c) . "), ':', JSON_ARRAY({$value('OLD', $c)}, {$value('NEW', $c)})))", $updCols));
    $updWhen = $bulk . (isset($opt['when']) ? ' AND ' . $opt['when'] : '');

    $defs = [
        "audit_{$table}_upd" => ['UPDATE', "BEGIN\n  DECLARE v_changes MEDIUMTEXT;\n  IF $updWhen THEN\n    SET v_changes = CONCAT_WS(',',\n        $diff);\n"
            . "    IF v_changes <> '' THEN\n      " . $insert('update', 'NEW', "CONCAT('{', v_changes, '}')") . "\n    END IF;\n  END IF;\nEND"],
    ];
    if (!isset($opt['only'])) {
        $defs["audit_{$table}_ins"] = ['INSERT', "BEGIN\n  IF $bulk THEN\n    " . $insert('insert', 'NEW', $snapshot('NEW')) . "\n  END IF;\nEND"];
        $defs["audit_{$table}_del"] = ['DELETE', "BEGIN\n  IF $bulk THEN\n    " . $insert('delete', 'OLD', $snapshot('OLD')) . "\n  END IF;\nEND"];
    }
    return $defs;
}

/**
 * Triggers that keep the logs append-only: name => [table, event, body].
 * One narrow exception: POPIA erasure (indigent_anonymise() in includes/privacy.php)
 * may replace an entry's `changes` with an "erased" marker while @audit_erase is
 * set — every other column, and any delete, is still refused.
 */
function audit_guard_defs(): array
{
    $deny = fn(string $t) => "BEGIN\n  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$t is append-only';\nEND";
    $eraseOnly = "BEGIN\n  IF @audit_erase IS NULL OR NOT (OLD.id <=> NEW.id AND OLD.table_name <=> NEW.table_name AND OLD.record_id <=> NEW.record_id"
        . " AND OLD.action <=> NEW.action AND OLD.user_id <=> NEW.user_id AND OLD.ip_address <=> NEW.ip_address AND OLD.request <=> NEW.request"
        . " AND OLD.created_at <=> NEW.created_at) THEN\n    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'data_audit_log is append-only';\n  END IF;\nEND";
    return [
        'audit_log_no_update' => ['data_audit_log', 'UPDATE', $eraseOnly],
        'audit_log_no_delete' => ['data_audit_log', 'DELETE', $deny('data_audit_log')],
        'audit_pii_no_update' => ['pii_access_log', 'UPDATE', $deny('pii_access_log')],
        'audit_pii_no_delete' => ['pii_access_log', 'DELETE', $deny('pii_access_log')],
    ];
}

/** Every trigger the audit trail needs: name => [table, event, body, timing]. */
function audit_all_defs(PDO $pdo): array
{
    $all = [];
    foreach (audit_tables() as $table => $opt) {
        foreach (audit_trigger_defs($pdo, $table, $opt) as $name => [$event, $body]) {
            $all[$name] = [$table, $event, $body, 'AFTER'];
        }
    }
    foreach (audit_guard_defs() as $name => [$table, $event, $body]) {
        $all[$name] = [$table, $event, $body, 'BEFORE'];
    }
    return $all;
}

/**
 * ['ok' => bool|null, 'expected' => n, 'missing' => [names], 'stale' => [names]] — compares installed
 * triggers with the generated ones. 'ok' is null when this connection can't see triggers (the
 * application's least-privilege account has no TRIGGER right, by design): only
 * deploy/apply_schema.php, run with an administrator account, can check and install them then.
 */
function audit_trigger_status(PDO $pdo): array
{
    require_once __DIR__ . '/db_privileges.php';
    $want = audit_all_defs($pdo);
    if (!db_can_manage_triggers($pdo)) {
        return ['ok' => null, 'expected' => count($want), 'missing' => [], 'stale' => []];
    }
    $have = $pdo->query("SELECT TRIGGER_NAME, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'audit\\_%'")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $missing = $stale = [];
    foreach ($want as $name => [, , $body]) {
        if (!isset($have[$name])) {
            $missing[] = $name;
        } elseif (trim($have[$name]) !== trim($body)) {
            $stale[] = $name;
        }
    }
    return ['ok' => !$missing && !$stale, 'expected' => count($want), 'missing' => $missing, 'stale' => $stale];
}

/** Creates or replaces every audit trigger. Returns the number installed. */
function audit_install_triggers(PDO $pdo): int
{
    $n = 0;
    foreach (audit_all_defs($pdo) as $name => [$table, $event, $body, $timing]) {
        $pdo->exec("DROP TRIGGER IF EXISTS `$name`");
        $pdo->exec("CREATE TRIGGER `$name` $timing $event ON `$table` FOR EACH ROW $body");
        $n++;
    }
    return $n;
}

/** Decodes a log row's changes: ['update' => [col => [old, new]]] or ['insert'|'delete' => [col => value]]. */
function audit_changes(?string $json): array
{
    $d = json_decode((string)$json, true);
    return is_array($d) ? $d : [];
}
