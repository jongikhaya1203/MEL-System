<?php
/** Pure functions — no database. */
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/bdm_progress.php';
require_once dirname(__DIR__) . '/includes/assets.php';
require_once dirname(__DIR__) . '/includes/privacy.php';
require_once dirname(__DIR__) . '/includes/backup.php';

// --- Registers -------------------------------------------------------------------------------------
test('risk rating follows the 3x3 likelihood x impact matrix', function () {
    assert_same('Low', compute_risk_rating('Low', 'Low'));
    assert_same('Medium', compute_risk_rating('Low', 'High'));
    assert_same('High', compute_risk_rating('Medium', 'High'));
    assert_same('Critical', compute_risk_rating('High', 'High'));
    assert_same('Medium', compute_risk_rating('nonsense', 'High'), 'unknown input falls back to Medium');
});

test('indicator progress works for increasing and decreasing targets', function () {
    assert_same(50.0, compute_indicator_progress(0, 100, 50));
    assert_same(50.0, compute_indicator_progress(100, 0, 50), 'decreasing target');
    assert_same(null, compute_indicator_progress(0, 100, null), 'no actual yet');
    assert_same(100.0, compute_indicator_progress(5, 5, 5), 'baseline = target, reached');
    assert_same(null, compute_indicator_progress(5, 5, 4), 'baseline = target, not reached');
});

test('SA ID numbers: checksum, date of birth, gender, citizenship', function () {
    $id = make_sa_id('800101', '5009', '0');
    $r = validate_sa_id_number($id);
    assert_same(true, $r['valid']);
    assert_same('1980-01-01', $r['dob']);
    assert_same('Male', $r['gender']);
    assert_same(true, $r['citizen']);
    $bad = substr($id, 0, 12) . (((int)$id[12] + 1) % 10);
    assert_same(false, validate_sa_id_number($bad)['valid'], 'wrong check digit');
    assert_same(false, validate_sa_id_number('12345')['valid'], 'too short');
    assert_same('Female', validate_sa_id_number(make_sa_id('950312', '0123'))['gender']);
});

// --- Imports ------------------------------------------------------------------------------------------
test('dates: Excel serials, day-first SA dates, ISO; impossible dates refused', function () {
    assert_same('2026-12-06', parse_import_date_or_serial('46362'));
    assert_same('2027-03-31', parse_import_date_or_serial('31/03/2027'));
    assert_same('2026-12-06', parse_import_date_or_serial('2026-12-06'));
    assert_same(null, parse_import_date_or_serial('2027-02-30'), 'no rolling over to March');
    assert_same(null, parse_import_date_or_serial('31/02/2027'));
});

test('CSV separator is detected: comma, semicolon (Excel on SA settings), tab', function () {
    $f = tempnam(sys_get_temp_dir(), 'csvt');
    foreach ([',' => "a,b,c\n1,2,3\n", ';' => "\xEF\xBB\xBFa;b;c\n1;\"2,5\";3\n", "\t" => "a\tb\tc\n1\t2\t3\n"] as $want => $body) {
        file_put_contents($f, $body);
        assert_same($want, csv_detect_delimiter($f), 'for ' . json_encode($body));
    }
    file_put_contents($f, "\"x;y;z\",b\n");
    assert_same(',', csv_detect_delimiter($f), 'separators inside quotes are ignored');
    unlink($f);
});

test('asset import finds the data sheet behind a PivotTable, and header rows below titles', function () {
    $pivot = [['Row Labels', 'Count of serial_number', 'Gauteng'], ['STB', 3, 3], ['Grand Total', 3, 3]];
    $data = [['product_sku', 'serial_number', 'condition', 'province', 'municipality', 'captured_by', 'date_captured'], ['SKU', 'SN1', 'New', 'Gauteng', 'Joburg', 'Jane', '2026-12-06']];
    $r = asset_import_pick_sheet(['Pivot' => $pivot, 'Data' => $data]);
    assert_same(['Data', 0, true], [$r['sheet'], $r['at'], $r['pivot']]);
    assert_true($r['score'] >= 3, 'snake_case headers match the template names');

    $titled = [['Stock take — Vhembe'], [], ['Product SKU', 'Serial Number', 'Condition', 'Province', 'Municipality', 'Captured By', 'Date Captured']];
    $r = asset_import_pick_sheet(['' => $titled]);
    assert_same(['', 2], [$r['sheet'], $r['at']]);

    $r = asset_import_pick_sheet(['Pivot' => $pivot]);
    assert_true($r['score'] < 3 && $r['pivot'], 'a pivot-only workbook has no usable header and is recognised as a pivot');
});

test('serial keys ignore case, spaces and punctuation; blanks and zeros are no key', function () {
    assert_same('STB0001', bdm_key_serial('stb-0001'));
    assert_same('STB0001', bdm_key_serial(' STB 0001 '));
    assert_same(null, bdm_key_serial('000000'));
    assert_same(null, bdm_key_serial('ab'));
    assert_same(null, bdm_key_serial(null));
});

// --- Privacy ------------------------------------------------------------------------------------------
test('personal numbers are masked to their last digits', function () {
    assert_same('•••••••••9082', pii_mask('8001015009082', 4));
    assert_same('•••••••123', pii_mask('0821234123', 3));
    assert_same('', pii_mask(null));
    assert_same('••', pii_mask('12', 4), 'short values are fully masked');
    $_GET = [];
    $_SESSION['user'] = ['id' => 1, 'role' => 'manager'];
    assert_same('•••••••••9082', pii_id('8001015009082'), 'masked unless revealed');
});

// --- Sign-in security ----------------------------------------------------------------------------------
test('TOTP codes match the RFC 6238 test vectors', function () {
    $secret = base32_encode('12345678901234567890');
    foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $t => $code) {
        assert_same($code, totp_code($secret, intdiv($t, 30)), "time $t");
    }
});

test('TOTP: current and adjacent codes accepted, used and stale codes refused', function () {
    $s = totp_new_secret();
    $now = 1700000000;
    $step = intdiv($now, 30);
    assert_same($step, totp_verify($s, totp_code($s, $step), null, $now));
    assert_same($step - 1, totp_verify($s, totp_code($s, $step - 1), null, $now), '30 s clock drift');
    assert_same(null, totp_verify($s, totp_code($s, $step), $step, $now), 'replay of the last used code');
    assert_same(null, totp_verify($s, totp_code($s, $step - 3), null, $now), '90 s old');
    assert_same(null, totp_verify($s, 'abcdef', null, $now));
    assert_same('hello world!', base32_decode(base32_encode('hello world!')));
});

test('recovery codes work once, in any case, with or without the dash', function () {
    [$plain, $hashes] = mfa_new_recovery_codes();
    assert_same(10, count(array_unique($plain)));
    $left = mfa_use_recovery_code(strtolower(str_replace('-', '', $plain[4])), $hashes);
    assert_same(9, count($left ?? []));
    assert_same(null, mfa_use_recovery_code($plain[4], $left), 'used code');
    assert_same(null, mfa_use_recovery_code('AAAAA-BBBBB', $hashes), 'unknown code');
});

test('two-step sign-in is required for admin, manager, approver (and their portal roles)', function () {
    foreach (['admin' => true, 'manager' => true, 'approver' => true, 'bdm_manager' => true, 'broadband_manager' => true,
                 'viewer' => false, 'field_worker' => false, 'bdm_user' => false] as $role => $want) {
        assert_same($want, mfa_required_for_role($role), $role);
    }
});

test('sessions end after the idle limit and after the absolute limit', function () {
    $now = time();
    $_SESSION = ['user' => ['id' => 1], 'last_activity' => $now - 60, 'login_at' => $now - 3600];
    assert_same(true, session_still_valid());
    $_SESSION = ['user' => ['id' => 1], 'last_activity' => $now - SESSION_IDLE_MINUTES * 60 - 1, 'login_at' => $now - 60];
    assert_same(false, @session_still_valid());
    assert_same(false, isset($_SESSION['user']), 'signed out');
    $_SESSION = ['user' => ['id' => 1], 'last_activity' => $now, 'login_at' => $now - SESSION_MAX_HOURS * 3600 - 1];
    assert_same(false, @session_still_valid());
});

// --- Backups --------------------------------------------------------------------------------------------
test('backup encryption round-trips at chunk boundaries and detects tampering', function () {
    $key = random_bytes(32);
    $dir = sys_get_temp_dir() . '/mel_enc_test_' . bin2hex(random_bytes(4));
    mkdir($dir);
    $read = function (string $p, string $k) { $s = ''; foreach (backup_dec_chunks($p, $k) as $c) { $s .= $c; } return $s; };
    try {
        foreach ([0, BACKUP_CHUNK, 2 * BACKUP_CHUNK + 7] as $size) {
            $data = $size ? random_bytes($size) : '';
            $w = new BackupEncWriter("$dir/f$size", $key);
            $w->write($data);
            $w->close();
            assert_same(true, $read("$dir/f$size", $key) === $data, "round trip $size bytes");
        }
        $f = "$dir/f" . (2 * BACKUP_CHUNK + 7);
        assert_throws(fn() => $read($f, random_bytes(32)), 'failed authentication', 'wrong key');
        $b = file_get_contents($f);
        $b[1500000] = chr(ord($b[1500000]) ^ 1);
        file_put_contents("$dir/t", $b);
        assert_throws(fn() => $read("$dir/t", $key), null, 'flipped bit');
        file_put_contents("$dir/c", substr(file_get_contents($f), 0, strlen(BACKUP_MAGIC) + 8 + 5 + 16 + BACKUP_CHUNK));
        assert_throws(fn() => $read("$dir/c", $key), 'incomplete', 'cut short after the first chunk');
    } finally {
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }
});
