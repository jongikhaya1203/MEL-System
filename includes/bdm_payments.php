<?php
/**
 * USAASA payment controls for bdm/payments.php.
 *
 *  - Payment holds: an installation with no STB serial, whose STB serial,
 *    beneficiary ID number or invoice number is on another installation too,
 *    or whose STB serial isn't on any procurement record, can't be approved for payment by the normal action. An admin can approve
 *    ticked held installations with "override", which needs a reason and
 *    records which holds were overridden.
 *  - Segregation of duties: whoever approved an installation for payment
 *    can't also mark it as paid.
 *  - History: every action is a row in bdm_payment_runs and every installation
 *    it moved a row in bdm_payment_events. Nothing is overwritten or deleted,
 *    so undoing a step leaves both the original step and the reversal on record.
 *  - Large actions on "everything matching the filters" are confirmed on the
 *    server by typing the number of installations (see bdm/payments.php).
 */
require_once __DIR__ . '/bdm_progress.php';

const PAY_STATUSES = [
    'pending' => ['Awaiting payment approval', 'badge-progress', '&#9203;'],
    'approved' => ['Approved for payment', 'badge-open', '&#10003;'],
    'paid' => ['Paid', 'badge-closed', '&#10003;&#10003;'],
];

/** Actions: key => [from status, to status, label, note required, admin only, ticked rows only]. */
const PAY_ACTIONS = [
    'approve' => ['pending', 'approved', 'Approve for payment', false, false, false],
    'paid' => ['approved', 'paid', 'Mark as paid', true, false, false],
    'undo_approve' => ['approved', 'pending', 'Undo approval', true, false, false],
    'undo_paid' => ['paid', 'approved', 'Undo paid', true, false, false],
    'approve_override' => ['pending', 'approved', 'Approve held (override)', true, true, true],
];

/** Shortest note accepted where one is required (a payment reference or a reason). */
const PAY_NOTE_MIN = 5;

/**
 * Payment holds: key => [label, SQL condition on bdm_installations alias i].
 * Duplicates are found across all installations (USAASA and Sentech, every
 * phase), the same checks as the Progress Report's duplicate checks.
 * Each condition is wrapped so a NULL key counts as "no hold", never NULL.
 */
function bdm_pay_holds(): array
{
    return [
        'no_serial' => ['No STB serial', 'i.serial_key IS NULL'],
        'dup_serial' => ['Duplicate STB serial', 'IFNULL(' . bdm_dup_condition('serial', 'i') . ', 0)'],
        'dup_id' => ['Duplicate ID number', 'IFNULL(' . bdm_dup_condition('id', 'i') . ', 0)'],
        'dup_invoice' => ['Duplicate invoice', 'IFNULL(' . bdm_dup_condition('invoice', 'i') . ', 0)'],
        // Reconciliation: the box must be on a procurement record (any phase, any supplier file).
        'not_procured' => ['STB serial not in procurement', 'i.serial_key IS NOT NULL AND NOT EXISTS (SELECT 1 FROM bdm_procurement p WHERE p.stb_key = i.serial_key)'],
    ];
}

/** SQL: 1 when the installation has any payment hold, else 0. */
function bdm_pay_hold_sql(): string
{
    return '(' . implode(' OR ', array_map(fn($h) => "($h[1])", bdm_pay_holds())) . ')';
}

/** SQL: comma-separated hold keys for the installation ('' when none). */
function bdm_pay_hold_reasons_sql(): string
{
    $parts = [];
    foreach (bdm_pay_holds() as $key => [, $cond]) {
        $parts[] = "IF($cond, '$key', NULL)";
    }
    return "COALESCE(CONCAT_WS(',', " . implode(', ', $parts) . "), '')";
}

/** Hold labels for a comma-separated list of hold keys. */
function bdm_pay_hold_labels(?string $keys): array
{
    $holds = bdm_pay_holds();
    return array_values(array_map(fn($k) => $holds[$k][0] ?? $k, array_filter(explode(',', (string)$keys))));
}

/** SQL: the extra condition an installation at the action's starting step must meet. */
function bdm_pay_action_condition(string $action, int $userId): string
{
    return match ($action) {
        'approve' => 'NOT ' . bdm_pay_hold_sql(),
        'approve_override' => bdm_pay_hold_sql(),
        // Segregation of duties: the approver can't mark their own approvals as paid.
        'paid' => "NOT (i.payment_approved_by <=> $userId)",
        default => '1',
    };
}

/**
 * What an action would do to the installations in scope, before doing it:
 * at_step (at the action's starting step), eligible (would actually change),
 * amount (their invoice total), held (at step but on hold), own (at step but
 * approved by this user, so they can't mark them paid).
 *
 * @param string $scopeSql condition on alias i (filters or ticked ids), with positional placeholders
 */
function bdm_pay_preview(PDO $pdo, string $action, string $scopeSql, array $params, int $userId): array
{
    $from = PAY_ACTIONS[$action][0];
    $extra = bdm_pay_action_condition($action, $userId);
    $hold = bdm_pay_hold_sql();
    $s = $pdo->prepare("SELECT COUNT(*) at_step,
                               COALESCE(SUM($extra), 0) eligible,
                               COALESCE(SUM(IF($extra, i.invoice_amount, 0)), 0) amount,
                               COALESCE(SUM($hold), 0) held,
                               COALESCE(SUM(i.payment_approved_by <=> $userId), 0) own
                        FROM bdm_installations i
                        WHERE i.agency = 'USAASA' AND i.payment_status = '$from' AND ($scopeSql)");
    $s->execute($params);
    $r = $s->fetch();
    return ['at_step' => (int)$r['at_step'], 'eligible' => (int)$r['eligible'], 'amount' => (float)$r['amount'],
        'held' => (int)$r['held'], 'own' => (int)$r['own']];
}

/**
 * Runs one payment action in a single transaction: records the run, records one
 * event per installation it moves, then moves exactly those installations.
 * Returns ['n' => installations moved, 'amount' => their invoice total, 'run_id' => id or null].
 */
function bdm_pay_run(PDO $pdo, string $action, string $scopeSql, array $params, int $userId, ?string $note, string $scopeLabel): array
{
    [$from, $to] = PAY_ACTIONS[$action];
    $extra = bdm_pay_action_condition($action, $userId);
    $reasons = $action === 'approve_override' ? bdm_pay_hold_reasons_sql() : 'NULL';
    $set = match ($action) {
        'approve', 'approve_override' => "i.payment_status = 'approved', i.payment_approved_by = $userId, i.payment_approved_at = NOW()",
        'paid' => "i.payment_status = 'paid', i.paid_by = $userId, i.paid_at = NOW()",
        'undo_approve' => "i.payment_status = 'pending', i.payment_approved_by = NULL, i.payment_approved_at = NULL",
        'undo_paid' => "i.payment_status = 'approved', i.paid_by = NULL, i.paid_at = NULL",
    };

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO bdm_payment_runs (action, scope, note, actor_id) VALUES (?, ?, ?, ?)')
            ->execute([$action, mb_substr($scopeLabel, 0, 400), $note, $userId]);
        $runId = (int)$pdo->lastInsertId();

        $ins = $pdo->prepare("INSERT INTO bdm_payment_events (run_id, installation_id, from_status, to_status, invoice_amount, hold_reasons)
                              SELECT $runId, i.id, '$from', '$to', i.invoice_amount, $reasons
                              FROM bdm_installations i
                              WHERE i.agency = 'USAASA' AND i.payment_status = '$from' AND ($scopeSql) AND $extra");
        $ins->execute($params);
        $n = $ins->rowCount();
        if ($n === 0) {
            $pdo->rollBack();
            return ['n' => 0, 'amount' => 0.0, 'run_id' => null];
        }

        // Move exactly the installations recorded above, and only if still at the starting step.
        $up = $pdo->prepare("UPDATE bdm_installations i JOIN bdm_payment_events e ON e.installation_id = i.id AND e.run_id = $runId
                             SET $set, i.payment_note = COALESCE(?, i.payment_note)
                             WHERE i.payment_status = '$from'");
        $up->execute([$note]);
        if ($up->rowCount() !== $n) {
            throw new RuntimeException('Some installations changed while this action was running. Nothing was changed; please try again.');
        }

        $amount = (float)$pdo->query("SELECT COALESCE(SUM(invoice_amount), 0) FROM bdm_payment_events WHERE run_id = $runId")->fetchColumn();
        $pdo->prepare('UPDATE bdm_payment_runs SET installations = ?, invoice_total = ? WHERE id = ?')->execute([$n, $amount, $runId]);
        $pdo->commit();
        return ['n' => $n, 'amount' => $amount, 'run_id' => $runId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** "R 1,234.50" */
function bdm_pay_money(float $amount): string
{
    return 'R ' . number_format($amount, 2);
}
