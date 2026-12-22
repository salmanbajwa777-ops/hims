<?php
/**
 * Online payment screenshots + expense bills, with admin/manager approval.
 * Spec: docs/ONLINE_PAYMENT_PROOF_SPEC.md (locked 2026-12-20). Copies the
 * pharmacy's principle (spec 7 "Online sales" + "Online approve").
 *
 * THE ONLY CODE that reads or writes proof_images and online_payment_approvals.
 * Pages call these functions; none of them writes those tables itself.
 *
 * The rules, in one place:
 *   - One current picture per online payment / expense. A new one only after a
 *     rejection. Only the person who took the payment (posted the expense) adds it.
 *   - Payment: until the taker closes that business day; after a rejection also
 *     after the close. Expense: while it is PENDING. Never after 7 days.
 *   - The server re-checks the bytes: a real JPEG/PNG/WebP of at most 300 KB.
 *   - Approve ("I saw this money") is for payments only; expenses keep their
 *     own approval_status (decide_expense()). Nobody approves or rejects a
 *     picture of their own payment.
 *   - Every picture's bytes are deleted 7 days after upload (cron/proof_sweep.php),
 *     approved or not. The sha256 stays, so a reused picture is still caught.
 *   - NOTHING HERE MOVES MONEY OR EDITS A BILL. Review only.
 *
 * Every function tolerates the migration (sql/add_proof_images.sql) not having
 * run: proofs_ready() is false and callers render nothing.
 */

require_once __DIR__ . '/permissions.php';   // audit_log(), has_permission()
require_once __DIR__ . '/billing.php';       // business_day(), business_day_window(), day_closing()

const PROOF_MAX_BYTES = 307200;   // server limit; the browser shrinks to ~100 KB first
const PROOF_KEEP_DAYS = 7;        // owner D3: every picture kept 1 week from upload
const PROOF_WARN_DAYS = 5;        // from day 5: "deleted in 2 days"

/**
 * Payment streams switched on (owner D6). Step 1: Consultation + Procedure.
 * Step 2: ER + Short stay. Step 3: Dental, IPD advance, IPD bill. Each has its
 * entry in proof_payment_sql().
 */
const PROOF_PAYMENT_TYPES = ['bill', 'procedure_bill', 'er_bill', 'admission_bill',
                              'dental_payment', 'ipd_advance', 'ipd_bill'];

const PROOF_TYPE_LABEL = [
    'bill'           => 'Consultation',
    'procedure_bill' => 'Procedure',
    'er_bill'        => 'ER',
    'admission_bill' => 'Short stay',
    'dental_payment' => 'Dental',
    'ipd_advance'    => 'IPD advance',
    'ipd_bill'       => 'IPD bill',
    'expense'        => 'Expense',
];

/** True once sql/add_proof_images.sql has run. Cached per request. */
function proofs_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $pdo->query('SELECT 1 FROM proof_images LIMIT 0');
            $pdo->query('SELECT 1 FROM online_payment_approvals LIMIT 0');
            $ready = true;
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

function proof_is_type(string $type): bool
{
    return $type === 'expense' || in_array($type, PROOF_PAYMENT_TYPES, true);
}

/**
 * Oldest moment the approval lists and reminders look at: 7 days back, but never
 * before the feature went live (the proof_images table's creation time), so the
 * first week is not flooded with online payments taken before screenshots existed.
 */
function proof_since(PDO $pdo): string
{
    $since = date('Y-m-d H:i:s', strtotime('-' . PROOF_KEEP_DAYS . ' days'));
    $live = proof_live_since($pdo);
    return ($live !== null && $live > $since) ? $live : $since;
}

/**
 * When screenshots went live: the proof_images table's creation time, or null
 * if it cannot be read. Online payments taken before this never had a way to
 * carry a picture, so they are not "missing" one.
 */
function proof_live_since(PDO $pdo): ?string
{
    static $live = false;
    if ($live === false) {
        $live = null;
        try {
            $created = $pdo->query("SELECT CREATE_TIME FROM information_schema.tables
                                     WHERE table_schema = DATABASE() AND table_name = 'proof_images'")->fetchColumn();
            if ($created) { $live = (string) $created; }
        } catch (Throwable $e) { /* unknown: no cutoff */ }
    }
    return $live;
}

// ---------------------------------------------------------------------------
// Source rows: one normalised shape for every stream.
//   src_id, number, amount, method, taken_by, taker_name, taken_at, voided,
//   status, patient_name, mrn, detail
// Expenses add: no_bill, category, description, paid_to, expense_date.
// ---------------------------------------------------------------------------

/** SELECT for one payment stream. $where is appended; it may use alias x. */
function proof_payment_sql(string $type, ?PDO $pdo = null): ?string
{
    switch ($type) {
        case 'bill':
            return "SELECT * FROM (
                SELECT b.id AS src_id, b.invoice_number AS number, b.paid_amount AS amount,
                       b.payment_method AS method, COALESCE(b.paid_by_id, b.created_by_id) AS taken_by,
                       b.paid_at AS taken_at, (b.voided_at IS NOT NULL) AS voided, b.status,
                       p.name AS patient_name, p.mrn, d.name AS detail
                  FROM bills b
                  JOIN visits v   ON v.id = b.visit_id
                  JOIN patients p ON p.id = v.patient_id
                  JOIN users d    ON d.id = v.doctor_id) x";
        case 'procedure_bill':
            return "SELECT * FROM (
                SELECT pb.id AS src_id, pb.invoice_number AS number, pb.paid_amount AS amount,
                       pb.payment_method AS method, COALESCE(pb.paid_by_id, pb.created_by_id) AS taken_by,
                       pb.paid_at AS taken_at, (pb.voided_at IS NOT NULL) AS voided, pb.status,
                       p.name AS patient_name, p.mrn,
                       (SELECT GROUP_CONCAT(i.description ORDER BY i.id SEPARATOR ', ')
                          FROM procedure_bill_items i WHERE i.procedure_bill_id = pb.id) AS detail
                  FROM procedure_bills pb
                  JOIN patients p ON p.id = pb.patient_id) x";
        case 'er_bill':
            return "SELECT * FROM (
                SELECT eb.id AS src_id, eb.invoice_number AS number, eb.paid_amount AS amount,
                       eb.payment_method AS method, COALESCE(eb.paid_by_id, eb.created_by_id) AS taken_by,
                       eb.paid_at AS taken_at, (eb.voided_at IS NOT NULL) AS voided, eb.status,
                       p.name AS patient_name, p.mrn,
                       (SELECT GROUP_CONCAT(i.description ORDER BY i.id SEPARATOR ', ')
                          FROM er_bill_items i WHERE i.er_bill_id = eb.id) AS detail
                  FROM er_bills eb
                  JOIN patients p ON p.id = eb.patient_id) x";
        case 'admission_bill':
            // A part payment leaves the bill 'finalized' (write-off waiting), but the
            // money was taken: paid_at is stamped then, so it counts as paid here.
            return "SELECT * FROM (
                SELECT ab.id AS src_id, ab.invoice_number AS number, ab.paid_amount AS amount,
                       ab.payment_method AS method, COALESCE(ab.paid_by_id, ab.finalized_by_id) AS taken_by,
                       ab.paid_at AS taken_at, (ab.voided_at IS NOT NULL) AS voided,
                       CASE WHEN ab.status IN ('paid','finalized') AND ab.paid_at IS NOT NULL
                            THEN 'paid' ELSE ab.status END AS status,
                       p.name AS patient_name, p.mrn,
                       CONCAT('Short stay', COALESCE(CONCAT(' · ', COALESCE(du.name, a.admitting_doctor_manual)), '')) AS detail
                  FROM admission_bills ab
                  JOIN admissions a ON a.id = ab.admission_id
                  JOIN visits v     ON v.id = a.visit_id
                  JOIN patients p   ON p.id = v.patient_id
                  LEFT JOIN users du ON du.id = a.admitting_doctor_id) x";
        case 'dental_payment':
            return "SELECT * FROM (
                SELECT dp.id AS src_id, dp.receipt_number AS number, dp.amount,
                       dp.payment_method AS method, COALESCE(dp.paid_by_id, dp.created_by_id) AS taken_by,
                       dp.paid_at AS taken_at, (dp.voided_at IS NOT NULL OR dp.status = 'voided') AS voided, dp.status,
                       p.name AS patient_name, p.mrn, CONCAT('Dental · ', da.title) AS detail
                  FROM dental_procedure_payments dp
                  JOIN dental_procedure_accounts da ON da.id = dp.account_id
                  JOIN patients p ON p.id = da.patient_id) x";
        case 'ipd_advance':
            // Money in only: a REFUND row (advance handed back) never needs a screenshot.
            return "SELECT * FROM (
                SELECT ad.id AS src_id, ad.receipt_number AS number, ad.amount,
                       ad.payment_method AS method, COALESCE(ad.paid_by_id, ad.received_by_id) AS taken_by,
                       COALESCE(ad.paid_at, ad.created_at) AS taken_at, (ad.voided_at IS NOT NULL) AS voided,
                       IF(ad.direction = 'PAYMENT', 'paid', 'refund') AS status,
                       p.name AS patient_name, p.mrn,
                       CONCAT('IPD advance', COALESCE(CONCAT(' · ', ad.note), '')) AS detail
                  FROM ipd_advances ad
                  JOIN ipd_admissions ia ON ia.id = ad.admission_id
                  JOIN visits v   ON v.id = ia.visit_id
                  JOIN patients p ON p.id = v.patient_id) x";
        case 'ipd_bill':
            // paid_amount = money taken at discharge + advances applied. Only the
            // money taken at discharge is in this payment (each advance has its own
            // screenshot), so net advance_applied off, exactly as the cash tally does.
            $amt = ($pdo && column_exists($pdo, 'ipd_bills', 'advance_applied'))
                ? 'COALESCE(ib.paid_amount, 0) - COALESCE(ib.advance_applied, 0)'
                : 'ib.paid_amount';
            return "SELECT * FROM (
                SELECT ib.id AS src_id, ib.invoice_number AS number, $amt AS amount,
                       ib.payment_method AS method, COALESCE(ib.paid_by_id, ib.finalized_by_id) AS taken_by,
                       ib.paid_at AS taken_at, (ib.voided_at IS NOT NULL) AS voided, ib.status,
                       p.name AS patient_name, p.mrn, 'IPD final bill' AS detail
                  FROM ipd_bills ib
                  JOIN ipd_admissions ia ON ia.id = ib.admission_id
                  JOIN visits v   ON v.id = ia.visit_id
                  JOIN patients p ON p.id = v.patient_id) x";
    }
    return null;
}

const PROOF_EXPENSE_SQL = "SELECT * FROM (
    SELECT e.id AS src_id, e.expense_number AS number, e.amount, NULL AS method,
           e.posted_by_id AS taken_by, e.created_at AS taken_at, (e.voided_at IS NOT NULL) AS voided,
           e.approval_status AS status, NULL AS patient_name, NULL AS mrn, e.description AS detail,
           e.no_bill, ec.name AS category, e.description, e.paid_to, e.expense_date,
           e.approved_by_id, e.approved_at, e.rejection_reason
      FROM expenses e
      JOIN expense_categories ec ON ec.id = e.category_id) x";

/** Adds taker_name and type to fetched rows. */
function proof_decorate(PDO $pdo, string $type, array $rows): array
{
    if (!$rows) { return []; }
    $ids = array_values(array_unique(array_map(fn($r) => (int) $r['taken_by'], $rows)));
    $names = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT id, name FROM users WHERE id IN ($in)");
        $st->execute($ids);
        $names = array_column($st->fetchAll(), 'name', 'id');
    }
    foreach ($rows as &$r) {
        $r['type'] = $type;
        $r['taker_name'] = $names[(int) $r['taken_by']] ?? '—';
    }
    return $rows;
}

/** One source row by type + id, or null. */
function proof_source_row(PDO $pdo, string $type, int $id): ?array
{
    if (!proof_is_type($type) || $id <= 0) { return null; }
    $sql = $type === 'expense' ? PROOF_EXPENSE_SQL : proof_payment_sql($type, $pdo);
    $st = $pdo->prepare($sql . ' WHERE x.src_id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ? proof_decorate($pdo, $type, [$row])[0] : null;
}

/** A payment row that should carry a screenshot: paid online, not voided, money > 0. */
function proof_is_online_payment(array $src): bool
{
    return $src['type'] !== 'expense'
        && ($src['status'] ?? '') === 'paid'
        && !empty($src['method']) && $src['method'] !== 'cash'
        && empty($src['voided'])
        && (float) $src['amount'] > 0;
}

/** Online payments of the switched-on streams taken in [$from, $to). */
function proof_payments_between(PDO $pdo, string $from, string $to, ?int $takenBy = null): array
{
    $out = [];
    foreach (PROOF_PAYMENT_TYPES as $type) {
        $sql = proof_payment_sql($type, $pdo) . " WHERE x.status = 'paid' AND x.method IS NOT NULL AND x.method <> 'cash'
                   AND x.voided = 0 AND x.amount > 0 AND x.taken_at >= ? AND x.taken_at < ?";
        $args = [$from, $to];
        if ($takenBy !== null) { $sql .= ' AND x.taken_by = ?'; $args[] = $takenBy; }
        try {
            $st = $pdo->prepare($sql);
            $st->execute($args);
            $out = array_merge($out, proof_decorate($pdo, $type, $st->fetchAll()));
        } catch (Throwable $e) {
            error_log('[online_proofs] ' . $type . ': ' . $e->getMessage());
        }
    }
    usort($out, fn($a, $b) => strcmp((string) $a['taken_at'], (string) $b['taken_at']));
    return $out;
}

/** Expenses (not voided) matching $where (alias x), newest last. */
function proof_expenses_where(PDO $pdo, string $where, array $args): array
{
    try {
        $st = $pdo->prepare(PROOF_EXPENSE_SQL . ' WHERE x.voided = 0 AND ' . $where . ' ORDER BY x.taken_at');
        $st->execute($args);
        return proof_decorate($pdo, 'expense', $st->fetchAll());
    } catch (Throwable $e) {
        error_log('[online_proofs] expense: ' . $e->getMessage());
        return [];
    }
}

// ---------------------------------------------------------------------------
// Pictures + approvals attached to rows.
// ---------------------------------------------------------------------------

/**
 * Adds to each row:
 *   pic       current picture (no bytes) or null
 *   rejected  latest rejected picture (no bytes) or null — only when no current one
 *   rejected_count
 *   approval  current payment approval or null
 *   same      ['type','id','number','date'] of another row with the identical picture, or null
 *   age_days  whole days since the current picture was uploaded
 */
function proof_attach(PDO $pdo, array $rows): array
{
    if (!$rows || !proofs_ready($pdo)) { return $rows; }
    $byType = [];
    foreach ($rows as $r) { $byType[$r['type']][] = (int) $r['src_id']; }

    $pics = $apps = [];
    foreach ($byType as $type => $ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT id, source_type, source_id, mime, size_bytes, sha256, added_by, added_at,
                                    rejected_by, rejected_at, reject_note, delete_after, deleted_at
                               FROM proof_images WHERE source_type = ? AND source_id IN ($in) ORDER BY id");
        $st->execute(array_merge([$type], $ids));
        foreach ($st->fetchAll() as $p) { $pics[$type . ':' . $p['source_id']][] = $p; }
        if ($type !== 'expense') {
            $st = $pdo->prepare("SELECT a.*, u.name AS approver_name FROM online_payment_approvals a
                                   JOIN users u ON u.id = a.approved_by
                                  WHERE a.source_type = ? AND a.source_id IN ($in) AND a.undone_at IS NULL");
            $st->execute(array_merge([$type], $ids));
            foreach ($st->fetchAll() as $a) { $apps[$type . ':' . $a['source_id']] = $a; }
        }
    }

    // Same picture used on another row (any stream, any date, deleted bytes included).
    $currentIds = [];
    foreach ($pics as $list) {
        foreach ($list as $p) { if ($p['rejected_at'] === null) { $currentIds[] = (int) $p['id']; } }
    }
    $same = [];
    if ($currentIds) {
        $in = implode(',', array_fill(0, count($currentIds), '?'));
        $st = $pdo->prepare("SELECT a.id AS pic_id, b.source_type, b.source_id, b.added_at
                               FROM proof_images a
                               JOIN proof_images b ON b.sha256 = a.sha256
                                AND NOT (b.source_type = a.source_type AND b.source_id = a.source_id)
                              WHERE a.id IN ($in) ORDER BY b.id");
        $st->execute($currentIds);
        foreach ($st->fetchAll() as $s) {
            if (isset($same[$s['pic_id']])) { continue; }
            $other = proof_source_row($pdo, $s['source_type'], (int) $s['source_id']);
            $same[$s['pic_id']] = [
                'type' => $s['source_type'], 'id' => (int) $s['source_id'],
                'number' => $other['number'] ?? ('#' . $s['source_id']),
                'date' => $s['added_at'],
            ];
        }
    }

    foreach ($rows as &$r) {
        $k = $r['type'] . ':' . $r['src_id'];
        $list = $pics[$k] ?? [];
        $current = null; $rejected = null; $nRej = 0;
        foreach ($list as $p) {
            if ($p['rejected_at'] === null) { $current = $p; } else { $rejected = $p; $nRej++; }
        }
        $r['pic'] = $current;
        $r['rejected'] = $current ? null : $rejected;
        $r['rejected_count'] = $nRej;
        $r['approval'] = $apps[$k] ?? null;
        $r['same'] = $current ? ($same[(int) $current['id']] ?? null) : null;
        $r['age_days'] = $current ? (int) floor((time() - strtotime($current['added_at'])) / 86400) : null;
    }
    return $rows;
}

// ---------------------------------------------------------------------------
// Upload
// ---------------------------------------------------------------------------

/** The image MIME type of $bytes, or null if it is not an acceptable picture. */
function proof_image_mime(string $bytes): ?string
{
    if ($bytes === '' || strlen($bytes) > PROOF_MAX_BYTES) { return null; }
    $info = @getimagesizefromstring($bytes);
    if ($info === false) { return null; }
    $types = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
    return $types[$info[2]] ?? null;
}

/**
 * Why $userId may NOT add a picture to $src now, or null if they may.
 * $src comes from proof_source_row() and carries pic/rejected (proof_attach()).
 */
function proof_upload_block(PDO $pdo, array $src, int $userId): ?string
{
    if ((int) $src['taken_by'] !== $userId) {
        return 'Only the person who ' . ($src['type'] === 'expense' ? 'posted this expense' : 'took this payment') . ' can add its picture.';
    }
    if (!empty($src['voided'])) {
        return $src['number'] . ' is voided; it takes no picture.';
    }
    if (!empty($src['pic'])) {
        return $src['number'] . ' already has a picture; it cannot be changed.';
    }
    if (strtotime((string) $src['taken_at']) < strtotime('-' . PROOF_KEEP_DAYS . ' days')) {
        return $src['number'] . ' is more than ' . PROOF_KEEP_DAYS . ' days old; pictures can no longer be added.';
    }
    if ($src['type'] === 'expense') {
        if (($src['status'] ?? '') !== 'PENDING') {
            return $src['number'] . ' is already ' . strtolower((string) $src['status']) . '; its bill can no longer be added.';
        }
        return null;
    }
    if (!proof_is_online_payment($src)) {
        return 'Only online payments take a screenshot.';
    }
    if ((int) $src['rejected_count'] === 0) {
        $bizDate = business_day($pdo, (string) $src['taken_at']);
        try {
            if (day_closing($pdo, $bizDate, $userId)) {
                return 'You closed ' . date('d/m/Y', strtotime($bizDate)) . '; screenshots can no longer be added for that day.';
            }
        } catch (Throwable $e) { /* closings table absent: treat as open */ }
    }
    return null;
}

/**
 * Store a picture. Does NOT open a transaction, so expenses.php can call it
 * inside the expense posting. Returns the new picture id.
 */
function proof_insert(PDO $pdo, string $type, int $id, string $mime, string $bytes, int $userId): int
{
    $pdo->prepare('INSERT INTO proof_images
                       (source_type, source_id, mime, bytes, size_bytes, sha256, added_by, added_at, delete_after)
                   VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ' . PROOF_KEEP_DAYS . ' DAY))')
        ->execute([$type, $id, $mime, $bytes, strlen($bytes), hash('sha256', $bytes), $userId]);
    return (int) $pdo->lastInsertId();
}

/**
 * Staff adds a picture. Returns ['ok' => bool, 'message' => string, 'same' => ?string].
 * 'same' names another row that already used the identical picture (warning only).
 */
function proof_add(PDO $pdo, string $type, int $id, string $bytes, int $userId): array
{
    if (!proofs_ready($pdo)) {
        return ['ok' => false, 'message' => 'Screenshots are not set up yet (database update pending).', 'same' => null];
    }
    if (!proof_is_type($type)) {
        return ['ok' => false, 'message' => 'This payment does not take a screenshot yet.', 'same' => null];
    }
    $mime = proof_image_mime($bytes);
    if ($mime === null) {
        return ['ok' => false, 'message' => 'The picture must be a JPEG, PNG or WebP image of at most 300 KB.', 'same' => null];
    }
    try {
        $pdo->beginTransaction();
        // Serialise uploads for one row: lock its existing pictures (or the gap).
        $lk = $pdo->prepare('SELECT id FROM proof_images WHERE source_type = ? AND source_id = ? FOR UPDATE');
        $lk->execute([$type, $id]);

        $src = proof_source_row($pdo, $type, $id);
        if (!$src) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'That record was not found.', 'same' => null];
        }
        $src = proof_attach($pdo, [$src])[0];
        if (($why = proof_upload_block($pdo, $src, $userId)) !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => $why, 'same' => null];
        }
        $picId = proof_insert($pdo, $type, $id, $mime, $bytes, $userId);
        if ($type === 'expense') {
            $pdo->prepare('UPDATE expenses SET no_bill = 0 WHERE id = ?')->execute([$id]);
        }
        audit_log($pdo, 'proof_added', PROOF_TYPE_LABEL[$type] . " {$src['number']}: picture #$picId, " . strlen($bytes) . ' bytes', $userId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[online_proofs] add: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Could not save the picture. Please try again.', 'same' => null];
    }

    $row = proof_attach($pdo, [proof_source_row($pdo, $type, $id)])[0];
    $same = $row['same'] ? $row['same']['number'] : null;
    return ['ok' => true, 'message' => 'Picture saved.', 'same' => $same];
}

// ---------------------------------------------------------------------------
// Approver actions. Callers check the permission; these check the row rules.
// ---------------------------------------------------------------------------

/** Payment approval: "I saw this money in the bank app". */
function proof_approve(PDO $pdo, string $type, int $id, float $amount, int $userId): array
{
    if (!in_array($type, PROOF_PAYMENT_TYPES, true)) { return ['ok' => false, 'message' => 'Not an online payment.']; }
    if ($amount <= 0) { return ['ok' => false, 'message' => 'Type the amount you saw in the bank app (more than zero).']; }
    try {
        $pdo->beginTransaction();
        $lk = $pdo->prepare('SELECT id FROM online_payment_approvals WHERE source_type = ? AND source_id = ? FOR UPDATE');
        $lk->execute([$type, $id]);
        $src = proof_source_row($pdo, $type, $id);
        if (!$src || !proof_is_online_payment($src)) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'That online payment was not found, or it was voided.'];
        }
        if ((int) $src['taken_by'] === $userId) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => "You took {$src['number']} yourself — someone else must approve it."];
        }
        $cur = $pdo->prepare('SELECT 1 FROM online_payment_approvals WHERE source_type = ? AND source_id = ? AND undone_at IS NULL');
        $cur->execute([$type, $id]);
        if ($cur->fetchColumn()) {
            $pdo->rollBack();
            return ['ok' => true, 'message' => "{$src['number']} was already approved."];
        }
        $pdo->prepare('INSERT INTO online_payment_approvals (source_type, source_id, amount, approved_by, approved_at)
                       VALUES (?, ?, ?, ?, NOW())')->execute([$type, $id, round($amount, 2), $userId]);
        $diff = round($amount - (float) $src['amount'], 2);
        audit_log($pdo, 'online_payment_approved', "{$src['number']}: bill Rs {$src['amount']}, received Rs " . round($amount, 2)
            . ($diff != 0.0 ? " (difference Rs $diff)" : ''), $userId);
        $pdo->commit();
        return ['ok' => true, 'message' => "{$src['number']} approved."];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[online_proofs] approve: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Could not approve. Please try again.'];
    }
}

/** Undo an approval (typing mistake). Allowed any time; both stay on record. */
function proof_undo(PDO $pdo, int $approvalId, int $userId): array
{
    $st = $pdo->prepare('UPDATE online_payment_approvals SET undone_by = ?, undone_at = NOW(), undo_why = ?
                          WHERE id = ? AND undone_at IS NULL');
    $st->execute([$userId, 'undo', $approvalId]);
    if ($st->rowCount() === 0) { return ['ok' => false, 'message' => 'That approval was already undone.']; }
    audit_log($pdo, 'online_payment_approval_undone', "Approval #$approvalId undone", $userId);
    return ['ok' => true, 'message' => 'Approval undone.'];
}

/**
 * Reject the picture the approver looked at ($picId). The payment / expense does
 * not change. A payment approval is removed with it. The uploader is notified.
 */
function proof_reject(PDO $pdo, int $picId, int $userId, string $note): array
{
    $note = mb_substr(trim($note), 0, 255);
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT id, source_type, source_id, added_by, rejected_at FROM proof_images WHERE id = ? FOR UPDATE');
        $st->execute([$picId]);
        $pic = $st->fetch();
        if (!$pic || $pic['rejected_at'] !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'That picture was already rejected or replaced. Reload the page.'];
        }
        if ((int) $pic['added_by'] === $userId) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'You uploaded this picture — someone else must reject it.'];
        }
        $src = proof_source_row($pdo, $pic['source_type'], (int) $pic['source_id']);
        if (!$src || !empty($src['voided'])) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'That record is voided.'];
        }
        if ($pic['source_type'] === 'expense' && ($src['status'] ?? '') !== 'PENDING') {
            $pdo->rollBack();
            return ['ok' => false, 'message' => "{$src['number']} is already " . strtolower((string) $src['status']) . '; its bill picture can no longer be rejected.'];
        }
        $pdo->prepare('UPDATE proof_images SET rejected_by = ?, rejected_at = NOW(), reject_note = ? WHERE id = ?')
            ->execute([$userId, $note === '' ? null : $note, $picId]);
        if ($pic['source_type'] !== 'expense') {
            $pdo->prepare("UPDATE online_payment_approvals SET undone_by = ?, undone_at = NOW(), undo_why = 'rejected'
                            WHERE source_type = ? AND source_id = ? AND undone_at IS NULL")
                ->execute([$userId, $pic['source_type'], (int) $pic['source_id']]);
        }
        audit_log($pdo, 'proof_rejected', PROOF_TYPE_LABEL[$pic['source_type']] . " {$src['number']}: picture #$picId rejected"
            . ($note !== '' ? " — $note" : ''), $userId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[online_proofs] reject: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Could not reject. Please try again.'];
    }

    // Tell the uploader (best-effort, in-app bell).
    if (is_file(__DIR__ . '/notifications.php')) {
        require_once __DIR__ . '/notifications.php';
        try {
            if (notifications_ready($pdo)) {
                notify_users($pdo, [(int) $pic['added_by']], 'proof_rejected',
                    'Picture rejected: ' . $src['number'],
                    ($note !== '' ? $note . ' — ' : '') . 'Upload a new one from My uploads.',
                    'my_uploads.php', 'proof:' . $picId);
            }
        } catch (Throwable $e) { /* never block the reject */ }
    }
    return ['ok' => true, 'message' => "Picture of {$src['number']} rejected. The bill did not change."];
}

// ---------------------------------------------------------------------------
// Lists for pages, the dashboard and the cron.
// ---------------------------------------------------------------------------

/** Who may see this picture: its uploader, or an approver of that kind. */
function proof_can_view(array $pic): bool
{
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($uid > 0 && (int) $pic['added_by'] === $uid) { return true; }
    return $pic['source_type'] === 'expense'
        ? has_permission('FINANCIAL_APPROVE_EXPENSES')
        : has_permission('ONLINE_PAYMENT_APPROVE');
}

/**
 * Waiting for approval, for the banner / email:
 *   payments  online payments since proof_since() with no current approval
 *   expenses  PENDING expenses since proof_since()
 *   soon      pictures not yet approved/decided whose bytes go within 2 days
 * Each: ['n' => int, 'sum' => float]; plus 'oldest' (datetime|null) and
 * 'soon_rows' (list of ['number','type','added_at','amount']).
 */
function proof_waiting_summary(PDO $pdo): array
{
    $out = ['payments' => ['n' => 0, 'sum' => 0.0], 'expenses' => ['n' => 0, 'sum' => 0.0],
            'by_type' => [], 'soon' => 0, 'soon_rows' => [], 'oldest' => null];
    if (!proofs_ready($pdo)) { return $out; }
    $since = proof_since($pdo);
    $rows = proof_attach($pdo, array_merge(
        proof_payments_between($pdo, $since, date('Y-m-d H:i:s', strtotime('+1 day'))),
        proof_expenses_where($pdo, "x.status = 'PENDING' AND x.taken_at >= ?", [$since])
    ));
    $warnBefore = strtotime('-' . PROOF_WARN_DAYS . ' days');
    foreach ($rows as $r) {
        if ($r['type'] !== 'expense' && $r['approval']) { continue; }
        $k = $r['type'] === 'expense' ? 'expenses' : 'payments';
        $out[$k]['n']++;
        $out[$k]['sum'] += (float) $r['amount'];
        $lbl = PROOF_TYPE_LABEL[$r['type']];
        $out['by_type'][$lbl] = $out['by_type'][$lbl] ?? ['n' => 0, 'sum' => 0.0];
        $out['by_type'][$lbl]['n']++;
        $out['by_type'][$lbl]['sum'] += (float) $r['amount'];
        if ($out['oldest'] === null || $r['taken_at'] < $out['oldest']) { $out['oldest'] = $r['taken_at']; }
        if ($r['pic'] && $r['pic']['deleted_at'] === null && strtotime($r['pic']['added_at']) <= $warnBefore) {
            $out['soon']++;
            $out['soon_rows'][] = ['number' => $r['number'], 'type' => $lbl, 'added_at' => $r['pic']['added_at'], 'amount' => (float) $r['amount']];
        }
    }
    return $out;
}

/**
 * One user's rows for My uploads / day closing on business date $date:
 * their online payments and expenses that day, plus rejected pictures from any
 * day still inside the 7 days. Each row carries pic / rejected / approval.
 */
function proof_user_rows(PDO $pdo, int $userId, string $date): array
{
    if (!proofs_ready($pdo)) { return []; }
    [$from, $to] = business_day_window($pdo, $date);
    $rows = array_merge(
        proof_payments_between($pdo, $from, $to, $userId),
        proof_expenses_where($pdo, 'x.taken_by = ? AND x.expense_date = ?', [$userId, $date])
    );
    $rows = proof_attach($pdo, $rows);

    // Rejected and not replaced, on other days.
    $seen = [];
    foreach ($rows as $r) { $seen[$r['type'] . ':' . $r['src_id']] = true; }
    $st = $pdo->prepare('SELECT DISTINCT source_type, source_id FROM proof_images
                          WHERE added_by = ? AND rejected_at IS NOT NULL AND added_at >= ?');
    $st->execute([$userId, date('Y-m-d H:i:s', strtotime('-' . PROOF_KEEP_DAYS . ' days'))]);
    $extra = [];
    foreach ($st->fetchAll() as $k) {
        if (!proof_is_type($k['source_type']) || isset($seen[$k['source_type'] . ':' . $k['source_id']])) { continue; }
        $src = proof_source_row($pdo, $k['source_type'], (int) $k['source_id']);
        if ($src) { $extra[] = $src; }
    }
    foreach (proof_attach($pdo, $extra) as $r) {
        if (!$r['pic'] && $r['rejected']) { $rows[] = $r; }
    }
    usort($rows, fn($a, $b) => strcmp((string) $a['taken_at'], (string) $b['taken_at']));
    return $rows;
}

/** A row still needs its picture: no current one and (expense) not marked No bill. */
function proof_row_missing(array $r): bool
{
    if ($r['pic']) { return false; }
    if ($r['type'] === 'expense') { return empty($r['no_bill']) && ($r['status'] ?? '') === 'PENDING'; }
    return true;
}

/** Count of this user's rejected pictures waiting for a new one (sidebar / banner). */
function proof_rejected_waiting_count(PDO $pdo, int $userId): int
{
    if (!proofs_ready($pdo)) { return 0; }
    try {
        $st = $pdo->prepare('SELECT COUNT(DISTINCT r.source_type, r.source_id) FROM proof_images r
                              WHERE r.added_by = ? AND r.rejected_at IS NOT NULL AND r.added_at >= ?
                                AND NOT EXISTS (SELECT 1 FROM proof_images c
                                                 WHERE c.source_type = r.source_type AND c.source_id = r.source_id
                                                   AND c.rejected_at IS NULL)');
        $st->execute([$userId, date('Y-m-d H:i:s', strtotime('-' . PROOF_KEEP_DAYS . ' days'))]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Cron: clear the bytes of every picture past its 7 days. Returns how many. */
function proof_sweep(PDO $pdo): int
{
    if (!proofs_ready($pdo)) { return 0; }
    $ids = $pdo->query('SELECT id FROM proof_images WHERE deleted_at IS NULL AND delete_after <= NOW() ORDER BY id LIMIT 2000')
               ->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) { return 0; }
    $in = implode(',', array_map('intval', $ids));
    $n = $pdo->exec("UPDATE proof_images SET bytes = NULL, deleted_at = NOW() WHERE id IN ($in) AND deleted_at IS NULL");
    audit_log($pdo, 'proof_sweep', "Deleted $n picture(s) after " . PROOF_KEEP_DAYS . " days: #" . implode(', #', $ids), null);
    return (int) $n;
}

/**
 * Approval state of one cashier's shift (closing slip + admin_handovers.php),
 * read live. Same rows as day_cash_tally(): online payments in the business-day
 * window taken by $cashierId (before screenshots went live: only those given a
 * picture or approval since); counter expenses (CASH_COUNTER, not voided) posted
 * by them for $date. Returns null when the proof tables are missing.
 *   pay / exp: approved|waiting|rejected|missing => [count, rupees]
 *   pic_rej:   pending expenses counted as rejected because their bill picture was
 *   diff, diff_billed, diff_approved: payments approved at a different amount
 * Payments: approved = current approval; waiting = picture, no approval;
 * rejected = rejected picture not replaced; missing = no picture.
 * Expenses: APPROVED / REJECTED by status; PENDING with a rejected, unreplaced
 * bill = rejected; PENDING with a bill or "No bill" = waiting; else missing.
 */
function proof_closing_approvals(PDO $pdo, int $cashierId, string $date): ?array
{
    if (!proofs_ready($pdo)) { return null; }
    [$from, $to] = business_day_window($pdo, $date);
    // A payment taken before screenshots went live is left out unless it has
    // since been given a picture or an approval: it never could have had one, so
    // it is not "no picture" (live 2026-12-20: every older shift would otherwise
    // be red), but one that was uploaded or approved later is still counted.
    $live = proof_live_since($pdo);
    $payRows = array_values(array_filter(
        proof_attach($pdo, proof_payments_between($pdo, $from, $to, $cashierId)),
        fn($r) => $live === null || (string) $r['taken_at'] >= $live
                  || $r['pic'] || $r['rejected'] || $r['approval']
    ));
    $expRows = proof_attach($pdo, proof_expenses_where($pdo,
        "x.taken_by = ? AND x.expense_date = ? AND x.src_id IN (SELECT id FROM expenses WHERE source = 'CASH_COUNTER')",
        [$cashierId, $date]));
    $z = ['approved' => [0, 0.0], 'waiting' => [0, 0.0], 'rejected' => [0, 0.0], 'missing' => [0, 0.0]];
    $out = ['pay' => $z, 'exp' => $z, 'pic_rej' => 0, 'diff' => 0, 'diff_billed' => 0.0, 'diff_approved' => 0.0];
    foreach ($payRows as $r) {
        $a = (float) $r['amount'];
        if ($r['approval']) {
            $k = 'approved';
            if (abs((float) $r['approval']['amount'] - $a) >= 0.01) {
                $out['diff']++; $out['diff_billed'] += $a; $out['diff_approved'] += (float) $r['approval']['amount'];
            }
        } elseif ($r['pic'])     { $k = 'waiting'; }
        elseif ($r['rejected']) { $k = 'rejected'; }
        else                     { $k = 'missing'; }
        $out['pay'][$k][0]++; $out['pay'][$k][1] += $a;
    }
    foreach ($expRows as $r) {
        $a = (float) $r['amount'];
        $st = $r['status'] ?? '';
        if ($st === 'APPROVED')                     { $k = 'approved'; }
        elseif ($st === 'REJECTED')                 { $k = 'rejected'; }
        elseif (!$r['pic'] && $r['rejected'])       { $k = 'rejected'; $out['pic_rej']++; }
        elseif ($r['pic'] || !empty($r['no_bill'])) { $k = 'waiting'; }
        else                                        { $k = 'missing'; }
        $out['exp'][$k][0]++; $out['exp'][$k][1] += $a;
    }
    return $out;
}
