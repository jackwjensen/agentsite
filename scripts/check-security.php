<?php
declare(strict_types=1);

/**
 * Security regression checks — objective, like every other CI gate here:
 * each one answers "can a visitor do this?", never "is this the house style?".
 * Runs identically locally (`php scripts/check-security.php`) and in CI.
 * Exit 0 = clean, 1 = problems (one per line).
 *
 * Module code is loaded from its SOURCE under modules/<name>/root/, so the
 * checks hold whether or not a module is installed in this copy.
 *
 * Each check exists because the hole it guards was real (security scan of
 * 2026-12-18). Keep the check when you change the code it guards.
 */

define('ROOT', dirname(__DIR__));

require ROOT . '/lib/config.php';
require ROOT . '/lib/request.php';

$problems = [];
$fail = static function (string $check, string $what) use (&$problems): void {
    $problems[] = "$check: $what";
};

// ── SMTP: no visitor input can end the DATA block or add a header ────────
require ROOT . '/modules/contact-form/root/lib/mailer.php';

$hostile = [
    "subject\r\n.\r\nMAIL FROM:<a@b.test>\r\nRCPT TO:<c@d.test>",
    "subject\r.\r\nRCPT TO:<c@d.test>",
    "subject\n.\nRCPT TO:<c@d.test>",
    "subject\r\nBcc: c@d.test",
];
foreach ($hostile as $i => $input) {
    $payload = smtp_data_payload([
        'to' => 'owner@example.test', 'from' => 'site@example.test', 'from_name' => "Site\r\nBcc: x@y.test",
        'reply_to' => 'visitor@example.test', 'subject' => $input,
        'body' => "Subject: $input\nMessage:\n$input\n.\n\r.\r\nend",
    ]);
    // A line consisting of a single "." ends DATA. Any line break counts,
    // because some servers honour bare CR or bare LF as one.
    $lines = preg_split('/\r\n|\r|\n/', $payload);
    $dots  = array_keys($lines, '.', true);
    if ($dots !== [count($lines) - 1]) {
        $fail('smtp', "hostile input #$i produces an end-of-data line before the end of the payload");
    }
    if (preg_match('/(?<!\r)\n|\r(?!\n)/', $payload) === 1) {
        $fail('smtp', "hostile input #$i leaves a bare CR or LF in the payload");
    }
    [$head] = explode("\r\n\r\n", $payload, 2);
    if (preg_match('/^Bcc:/mi', $head) === 1) {
        $fail('smtp', "hostile input #$i injects a header");
    }
}

// ── Errors are logged, never displayed ───────────────────────────────────
// The base image has no php.ini, and PHP's built-in default prints every
// warning — server paths included — into the page.
$dockerfile = (string) file_get_contents(ROOT . '/Dockerfile');
foreach (['php.ini-production', "'display_errors = Off'", "'log_errors = On'"] as $needle) {
    if (!str_contains($dockerfile, $needle)) {
        $fail('errors', "Dockerfile no longer contains $needle");
    }
}

// ── Array-valued parameters read as absent ───────────────────────────────
if (request_string(['cat' => ['x']], 'cat') !== '' || request_string(['a' => 'b'], 'a') !== 'b') {
    $fail('input', 'request_string() lets a non-string value through');
}
foreach (glob(ROOT . '/{templates,modules/*/root/templates,modules/*/root/lib}/{*,*/*,*/*/*}.php', GLOB_BRACE) ?: [] as $file) {
    // A cast of a raw request value is the warning (or TypeError) the helper
    // exists to prevent.
    if (preg_match('/\(string\)\s*\(?\s*\$_(GET|POST|REQUEST|COOKIE)\[/', (string) file_get_contents($file)) === 1) {
        $fail('input', substr($file, strlen(ROOT) + 1) . ' casts a raw request value — use request_string()');
    }
}

// ── Absolute URLs never take an unknown Host header ──────────────────────
require ROOT . '/lib/seo.php';
$configured = rtrim((string) cfg('site.url'), '/');
$host_cases = [
    'attacker.test'                                 => $configured,
    'attacker.test:8080'                            => $configured,
    'localhost:8080'                                => 'http://localhost:8080',
    (string) parse_url($configured, PHP_URL_HOST)   => $configured,
];
foreach ($host_cases as $host => $expected) {
    $_SERVER['HTTP_HOST'] = $host;
    if (site_url() !== $expected) {
        $fail('host', "Host: $host gives " . site_url() . ", expected $expected");
    }
}
// Through a proxy (X-Forwarded-For present) a loopback Host is a visitor's
// invention, not development.
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
if (site_url() !== $configured) {
    $fail('host', 'Host: localhost through a proxy gives ' . site_url() . ", expected $configured");
}
unset($_SERVER['HTTP_HOST'], $_SERVER['HTTP_X_FORWARDED_FOR']);

// X-Forwarded-Proto counts only from a declared hop.
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
if (request_is_https()) {
    $fail('proto', 'X-Forwarded-Proto from an undeclared address is believed');
}
$_SERVER['REMOTE_ADDR'] = '172.18.0.1';
if (!request_is_https()) {
    $fail('proto', 'X-Forwarded-Proto from a declared proxy is ignored');
}
unset($_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['REMOTE_ADDR']);

// ── Rate limits count an IPv6 visitor per /64 ────────────────────────────
$bucket_cases = [
    '2001:db8:1:2:aaaa::1'      => '2001:db8:1:2::/64',
    '2001:db8:1:2:ffff:1:2:3'   => '2001:db8:1:2::/64',
    '::ffff:198.51.100.9'       => '198.51.100.9',
    '198.51.100.9'              => '198.51.100.9',
    REQUEST_UNKNOWN_IP          => REQUEST_UNKNOWN_IP,
];
foreach ($bucket_cases as $ip => $expected) {
    if (request_address_bucket((string) $ip) !== $expected) {
        $fail('bucket', "$ip goes to bucket " . request_address_bucket((string) $ip) . ", expected $expected");
    }
}

// ── A parallel burst cannot exceed a limit ───────────────────────────────
// 20 processes hit one key with a limit of 5 at the same moment. Before the
// lock covered read-increment-write, most of them read the same count.
$scope    = 'check-security-' . bin2hex(random_bytes(4));
// Warnings go to stderr: two children racing to create the scope directory
// may warn, and only the 1/0 on stdout is the answer.
$child    = 'ini_set("display_errors", "stderr"); define("ROOT", ' . var_export(ROOT, true) . '); require ROOT . "/lib/ratelimit.php";'
          . ' echo ratelimit_check(' . var_export($scope, true) . ', "k", 5, 60)["allowed"] ? "1" : "0";';
$procs    = [];
for ($i = 0; $i < 20; $i++) {
    $procs[] = proc_open([PHP_BINARY, '-r', $child], [1 => ['pipe', 'w']], $pipes_out);
    $pipes[] = $pipes_out[1];
}
$allowed = 0;
foreach ($procs as $i => $proc) {
    $allowed += (int) stream_get_contents($pipes[$i]);
    fclose($pipes[$i]);
    proc_close($proc);
}
if ($allowed !== 5) {
    $fail('ratelimit', "a burst of 20 parallel attempts against a limit of 5 let $allowed through");
}
array_map('unlink', glob(ROOT . "/_logs/ratelimit/$scope/*") ?: []);
@rmdir(ROOT . "/_logs/ratelimit/$scope");

// ── APP_DEBUG=false means off ────────────────────────────────────────────
foreach (['false' => false, 'off' => false, '0' => false, '' => false, 'true' => true, '1' => true] as $setting => $expected) {
    putenv("APP_DEBUG=$setting");
    if (app_debug() !== $expected) {
        $fail('debug', "APP_DEBUG=$setting reads as " . (app_debug() ? 'on' : 'off'));
    }
}
putenv('APP_DEBUG');
foreach (glob(ROOT . '/{templates,modules/*/root/templates,modules/*/root/lib}/{*,*/*,*/*/*}.php', GLOB_BRACE) ?: [] as $file) {
    if (str_contains((string) file_get_contents($file), "getenv('APP_DEBUG')")) {
        $fail('debug', substr($file, strlen(ROOT) + 1) . " tests getenv('APP_DEBUG') directly — use app_debug()");
    }
}

// ── Newsletter: old unsubscribe links work; exports are not formulas ─────
require ROOT . '/modules/newsletter/root/lib/newsletter.php';
$sign = static function (string $purpose, string $email, int $ts): string {
    return $ts . '.' . hash_hmac('sha256', "$purpose|$email|$ts", newsletter_secret());
};
$month_ago = time() - 30 * 86400;
if (!newsletter_token_valid('a@example.test', 'unsubscribe', $sign('unsubscribe', 'a@example.test', $month_ago))) {
    $fail('newsletter', 'a month-old unsubscribe link is refused');
}
if (newsletter_token_valid('a@example.test', 'confirm', $sign('confirm', 'a@example.test', $month_ago))) {
    $fail('newsletter', 'a month-old confirmation link is accepted');
}
foreach (['=1+1@example.test', '+x@example.test', '-x@example.test', '@x'] as $cell) {
    if (newsletter_csv_cell($cell) === $cell) {
        $fail('newsletter', "export cell '$cell' is left as a formula");
    }
}

// ── A post is reached by its whole slug only ─────────────────────────────
require_once ROOT . '/lib/images.php';
require_once ROOT . '/lib/content.php';
foreach (glob(ROOT . '/content/*/posts/*.md') ?: [] as $file) {
    $lang = basename(dirname($file, 2));
    $slug = (string) preg_replace('/^\d{4}-\d{2}-\d{2}-/', '', basename($file, '.md'));
    if (post_file($slug, $lang) !== $file) {
        $fail('slug', "$lang/$slug does not resolve to its own file");
    }
    // The tail of a slug may only resolve to a post whose WHOLE slug it is.
    $tail  = substr($slug, (int) strpos($slug, '-') + 1);
    $found = post_file($tail, $lang);
    if ($tail !== $slug && $found !== null
        && preg_match('/^\d{4}-\d{2}-\d{2}-' . preg_quote($tail, '/') . '\.md$/', basename($found)) !== 1) {
        $fail('slug', "$lang: the tail '$tail' of '$slug' resolves to " . basename($found));
    }
}

if ($problems !== []) {
    foreach ($problems as $problem) {
        echo $problem, "\n";
    }
    exit(1);
}
echo "Security checks passed.\n";
