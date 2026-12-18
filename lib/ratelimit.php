<?php
declare(strict_types=1);

/**
 * Generic file-based rate limiting, keyed by an arbitrary string (usually a
 * client IP). One implementation shared by every consumer — a form module's
 * submission limit and an admin module's login limit must not drift apart.
 *
 * Callers that limit VISITORS pass client_bucket() (lib/request.php), not
 * client_ip(): an IPv6 visitor is counted per /64 network, because a single
 * subscriber controls a whole /64 and could otherwise rotate into a fresh
 * bucket on every request.
 *
 * State lives under _logs/ratelimit/<scope>/ as one small JSON file per key:
 *   { "count": <attempts in window>, "window_start": <unix ts> }
 *
 * No database, no cron: an expired window resets lazily on the next check,
 * and the files are tiny. _logs/ is bind-mounted, gitignored, and owned by
 * the PHP user (docker/entrypoint.sh).
 */

/**
 * Register an attempt for $key in $scope and report whether it is allowed.
 * A fixed window: at most $max_attempts per $window_seconds.
 *
 * The read, the increment and the write happen under one exclusive lock.
 * They used to be three separate steps, so a burst of parallel requests all
 * read the same count and all got through — 50 simultaneous admin logins
 * against a limit of 5.
 *
 * @return array{allowed:bool,remaining:int,retry_after:int,count:int,error:bool}
 */
function ratelimit_check(string $scope, string $key, int $max_attempts, int $window_seconds): array
{
    $now   = time();
    $state = ['count' => 0, 'window_start' => $now];

    $handle = @fopen(ratelimit_file($scope, $key), 'c+');
    if ($handle === false) {
        // Cannot record the attempt, so cannot limit it. Reported as an
        // ERROR, never as "limit reached": a storage fault is not abuse, and
        // a caller that counted it as one would escalate a disk problem into
        // permanent blocks of real visitors. Each caller decides: the admin
        // login refuses (an unlimited password guess is worse than a closed
        // door), a form lets the submission through.
        error_log("ratelimit: cannot open state for scope $scope — check that _logs/ is writable");
        return ['allowed' => false, 'remaining' => 0, 'retry_after' => 0, 'count' => 0, 'error' => true];
    }

    try {
        flock($handle, LOCK_EX);
        $raw     = stream_get_contents($handle);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($decoded) && isset($decoded['count'], $decoded['window_start'])) {
            $state = ['count' => (int) $decoded['count'], 'window_start' => (int) $decoded['window_start']];
        }

        // Window expired → start fresh.
        if ($now - $state['window_start'] >= $window_seconds) {
            $state = ['count' => 0, 'window_start' => $now];
        }
        $state['count']++;

        $json = json_encode($state);
        if ($json !== false) {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $json);
            fflush($handle);
        }
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    $allowed = $state['count'] <= $max_attempts;
    return [
        'allowed'     => $allowed,
        'remaining'   => max(0, $max_attempts - $state['count']),
        'retry_after' => $allowed ? 0 : max(0, $state['window_start'] + $window_seconds - $now),
        'count'       => $state['count'],
        'error'       => false,
    ];
}

/** Clear the counter for a key (e.g. after a successful login). */
function ratelimit_reset(string $scope, string $key): void
{
    $file = ratelimit_file($scope, $key);
    if (is_file($file)) {
        unlink($file);
    }
}

/** State file path for a scope + key. The key is hashed — never a filename. */
function ratelimit_file(string $scope, string $key): string
{
    // Scope is caller-supplied code, not user input, but sanitise anyway.
    $scope = preg_replace('/[^a-z0-9_-]/', '', strtolower($scope)) ?: 'default';
    $dir   = ROOT . "/_logs/ratelimit/$scope";
    // @ because two requests racing to create the directory make the loser
    // warn although nothing failed; a real failure is still caught by the
    // trailing is_dir() and logged.
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        error_log('ratelimit: could not create ' . $dir);
    }
    return $dir . '/' . md5($key) . '.json';
}
