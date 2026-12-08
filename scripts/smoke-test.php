<?php
/**
 * Regression checks for the P0 security fixes and the basic routing.
 *
 * Runs against a server that is already running:
 *   php -S 127.0.0.1:8000 -t public            (with the environment you want to test)
 *   php scripts/smoke-test.php http://127.0.0.1:8000 [--origin=https://portal.example.test]
 *
 * --origin: an origin that the server is configured to allow via CORS_ALLOWED_ORIGINS.
 *           When given, the allowed-origin checks run. A different origin is always checked as denied.
 *
 * Login checks run only when TPT_SMOKE_EMAIL and TPT_SMOKE_PASSWORD are set. They make
 * two login requests (one valid, one wrong password). The login route is rate limited
 * per client IP (see todo.md, P0), so the window fills after about two or three runs.
 * On a test server, delete cache/ratelimit/ to reset it, or wait for the window to pass.
 * A 429 on a login check means the limit was hit, not that login is broken.
 *
 * Exit code: 0 when every check passes, 1 otherwise.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$base = rtrim($argv[1] ?? '', '/');
if ($base === '' || !filter_var($base, FILTER_VALIDATE_URL)) {
    fwrite(STDERR, "Usage: php scripts/smoke-test.php <base-url> [--origin=<allowed-origin>]\n");
    exit(2);
}

$allowedOrigin = null;
foreach (array_slice($argv, 2) as $arg) {
    if (strncmp($arg, '--origin=', 9) === 0) {
        $allowedOrigin = substr($arg, 9);
    }
}

/** @var array<int, array{name: string, ok: bool, detail: string}> */
$results = [];

/**
 * Send a request and return status, headers (lower-cased names) and body.
 *
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function smoke_request(string $method, string $url, array $headers = [], ?string $body = null, ?string $cookieJar = null): array
{
    $ch = curl_init($url);
    $responseHeaders = [];
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    if ($cookieJar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $cookieJar;
        $opts[CURLOPT_COOKIEFILE] = $cookieJar;
    }
    curl_setopt_array($ch, $opts);
    $out = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'headers' => $responseHeaders, 'body' => is_string($out) ? $out : ''];
}

/**
 * Record one check result.
 */
function smoke_check(array &$results, string $name, bool $ok, string $detail = ''): void
{
    $results[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
}

// --- Routing and error pages -------------------------------------------------
$r = smoke_request('GET', $base . '/health');
smoke_check($results, 'GET /health is 200', $r['status'] === 200, "got {$r['status']}");

$r = smoke_request('GET', $base . '/api/health');
smoke_check($results, 'GET /api/health is 200', $r['status'] === 200, "got {$r['status']}");

$r = smoke_request('GET', $base . '/no-such-page-' . bin2hex(random_bytes(4)));
smoke_check($results, 'unknown path is 404', $r['status'] === 404, "got {$r['status']}");

// --- Authentication gates ----------------------------------------------------
$jar = tempnam(sys_get_temp_dir(), 'smoke');

$r = smoke_request('GET', $base . '/dashboard', [], null, $jar);
smoke_check($results, 'anonymous /dashboard redirects', $r['status'] === 302, "got {$r['status']}");

$r = smoke_request('GET', $base . '/api/user/profile', ['Accept: application/json'], null, $jar);
smoke_check($results, 'anonymous /api/user/profile is 401', $r['status'] === 401, "got {$r['status']}");

// --- CSRF on unsafe requests -----------------------------------------------------
// Checked on logout: it has CSRF protection but no login rate limit. Checking login here
// would use up the login attempt budget (see the header).
$r = smoke_request('POST', $base . '/api/auth/logout', ['Content-Type: application/json'], '{}', $jar);
smoke_check($results, 'logout without CSRF token is 403', $r['status'] === 403, "got {$r['status']}");

$csrf = smoke_request('GET', $base . '/api/csrf', [], null, $jar);
$token = json_decode($csrf['body'], true)['csrf_token'] ?? '';
smoke_check($results, 'GET /api/csrf returns a token', $csrf['status'] === 200 && $token !== '', "got {$csrf['status']}");

// --- Password hash never returned --------------------------------------------
$loginEmail = getenv('TPT_SMOKE_EMAIL') ?: '';
$loginPassword = getenv('TPT_SMOKE_PASSWORD') ?: '';

/**
 * Value of a cookie in a Netscape-format cookie jar written by curl, or '' when absent.
 * HttpOnly cookies are written with a "#HttpOnly_" prefix on the domain field.
 */
function smoke_cookie_value(string $jarPath, string $name): string
{
    foreach (file($jarPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = str_replace('#HttpOnly_', '', $line);
        $fields = explode("\t", $line);
        if (count($fields) === 7 && $fields[5] === $name) {
            return $fields[6];
        }
    }
    return '';
}

if ($token !== '' && $loginEmail !== '' && $loginPassword !== '') {
    $sessionBefore = smoke_cookie_value($jar, 'TPT_GOV_SESSION');
    $body = json_encode(['email' => $loginEmail, 'password' => $loginPassword]);
    $ok = smoke_request('POST', $base . '/api/auth/login', ['Content-Type: application/json', "X-CSRF-Token: {$token}"], $body, $jar);
    smoke_check($results, 'valid login is 200', $ok['status'] === 200, "got {$ok['status']}");
    smoke_check($results, 'login response has no password hash', !str_contains($ok['body'], '$2y$') && !str_contains($ok['body'], 'password_hash'), '');
    $sessionAfter = smoke_cookie_value($jar, 'TPT_GOV_SESSION');
    smoke_check(
        $results,
        'login rotates the session ID (session fixation)',
        $sessionBefore !== '' && $sessionAfter !== '' && $sessionBefore !== $sessionAfter,
        'before: ' . ($sessionBefore !== '' ? 'set' : 'missing') . ', after: ' . ($sessionAfter !== '' ? 'set' : 'missing')
    );

    $admin = smoke_request('GET', $base . '/admin', [], null, $jar);
    smoke_check($results, 'valid login reaches /admin with admin role', $admin['status'] === 200, "got {$admin['status']}");

    $bad = json_encode(['email' => $loginEmail, 'password' => $loginPassword . '-wrong']);
    $wrong = smoke_request('POST', $base . '/api/auth/login', ['Content-Type: application/json', "X-CSRF-Token: {$token}"], $bad, $jar);
    smoke_check($results, 'wrong password is 401', $wrong['status'] === 401, "got {$wrong['status']}");
} else {
    smoke_check($results, 'login checks skipped (set TPT_SMOKE_EMAIL and TPT_SMOKE_PASSWORD)', true, 'skipped');
}

// --- CORS --------------------------------------------------------------------
$evil = smoke_request('GET', $base . '/api/health', ['Origin: https://evil.test']);
smoke_check($results, 'unlisted origin gets no Access-Control-Allow-Origin', !isset($evil['headers']['access-control-allow-origin']), 'header: ' . ($evil['headers']['access-control-allow-origin'] ?? 'none'));

$wild = smoke_request('GET', $base . '/api/health', ['Origin: *']);
smoke_check($results, 'wildcard origin is never echoed', ($wild['headers']['access-control-allow-origin'] ?? '') !== '*', '');

if ($allowedOrigin !== null) {
    $ok = smoke_request('GET', $base . '/api/health', ["Origin: {$allowedOrigin}"]);
    smoke_check($results, 'listed origin gets its own Access-Control-Allow-Origin', ($ok['headers']['access-control-allow-origin'] ?? '') === $allowedOrigin, 'header: ' . ($ok['headers']['access-control-allow-origin'] ?? 'none'));

    $pre = smoke_request('OPTIONS', $base . '/api/health', ["Origin: {$allowedOrigin}", 'Access-Control-Request-Method: POST']);
    smoke_check($results, 'preflight from listed origin is 204', $pre['status'] === 204, "got {$pre['status']}");
} else {
    smoke_check($results, 'listed-origin checks skipped (pass --origin=...)', true, 'skipped');
}

if ($jar !== false) {
    @unlink($jar);
}

// --- Report ------------------------------------------------------------------
$failed = 0;
foreach ($results as $check) {
    if (!$check['ok']) {
        $failed++;
    }
    $mark = $check['ok'] ? 'PASS' : 'FAIL';
    $detail = $check['detail'] !== '' ? "  ({$check['detail']})" : '';
    echo "[{$mark}] {$check['name']}{$detail}\n";
}
echo "\n" . (count($results) - $failed) . '/' . count($results) . " checks passed\n";

exit($failed === 0 ? 0 : 1);
