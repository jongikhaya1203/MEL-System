<?php
/**
 * Time-based one-time passwords (RFC 6238, HMAC-SHA1, 6 digits, 30-second
 * steps) — what Microsoft Authenticator, Google Authenticator and similar apps
 * generate. No external library.
 */

const TOTP_DIGITS = 6;
const TOTP_PERIOD = 30;

function base32_encode(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bytes) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function base32_decode(string $text): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $text = strtoupper(preg_replace('/[\s=-]/', '', $text));
    $bits = '';
    foreach (str_split($text) as $c) {
        $v = strpos($alphabet, $c);
        if ($v === false) {
            return '';
        }
        $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

/** A new random secret, base32 (160 bits, as RFC 4226 recommends). */
function totp_new_secret(): string
{
    return base32_encode(random_bytes(20));
}

/** The code for a time step. */
function totp_code(string $secretBase32, int $step): string
{
    $key = base32_decode($secretBase32);
    $hash = hash_hmac('sha1', pack('J', $step), $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string)($value % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

/**
 * Checks a code against the current step ±1 (allows ~30s of clock drift).
 * Returns the matching step, or null. A step at or before $lastStep is refused,
 * so a code that was already used can't be replayed.
 */
function totp_verify(string $secretBase32, string $code, ?int $lastStep = null, ?int $now = null): ?int
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== TOTP_DIGITS) {
        return null;
    }
    $current = intdiv($now ?? time(), TOTP_PERIOD);
    foreach ([0, -1, 1] as $d) {
        $step = $current + $d;
        if ($lastStep !== null && $step <= $lastStep) {
            continue;
        }
        if (hash_equals(totp_code($secretBase32, $step), $code)) {
            return $step;
        }
    }
    return null;
}

/** otpauth:// URI for the authenticator app's QR code. */
function totp_uri(string $secretBase32, string $account, string $issuer): string
{
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?' . http_build_query(['secret' => $secretBase32, 'issuer' => $issuer,
        'algorithm' => 'SHA1', 'digits' => TOTP_DIGITS, 'period' => TOTP_PERIOD], '', '&', PHP_QUERY_RFC3986);
}

/** Ten one-time recovery codes: [plain codes to show once, hashes to store]. */
function mfa_new_recovery_codes(): array
{
    $plain = [];
    for ($i = 0; $i < 10; $i++) {
        $c = strtoupper(bin2hex(random_bytes(5)));
        $plain[] = substr($c, 0, 5) . '-' . substr($c, 5);
    }
    return [$plain, array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $plain)];
}

/** Uses up a recovery code: returns the remaining hashes, or null if the code doesn't match any. */
function mfa_use_recovery_code(string $code, array $hashes): ?array
{
    $code = strtoupper(trim($code));
    if (strlen(str_replace('-', '', $code)) === 10 && !str_contains($code, '-')) {
        $code = substr($code, 0, 5) . '-' . substr($code, 5);
    }
    foreach ($hashes as $i => $h) {
        if (password_verify($code, $h)) {
            unset($hashes[$i]);
            return array_values($hashes);
        }
    }
    return null;
}
