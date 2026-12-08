<?php
/**
 * Regression tests for the P0 security fixes in todo.md that had no unit coverage:
 * trusted-proxy handling of client IP and HTTPS detection, and rate limiting
 * against spoofed forwarding headers.
 *
 * Session ID rotation on login is checked over HTTP in scripts/smoke-test.php. PHP cannot
 * start a cookie session inside the PHPUnit process, because the runner has already sent output.
 */

namespace TPT\Tests\Unit\Core;

use Core\Middleware\RateLimitMiddleware;
use Core\Request;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\CapturingResponse;

class SecurityRegressionTest extends TestCase
{
    private const PROXY = '10.20.30.40';

    /** @var array<string, mixed> */
    private array $savedServer = [];

    private string $savedErrorLog = '';

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        putenv('TRUSTED_PROXIES=' . self::PROXY);
        // the middleware logs each violation with error_log; keep that out of test output
        $this->savedErrorLog = ini_get('error_log') ?: '';
        ini_set('error_log', sys_get_temp_dir() . '/tpt-security-tests.log');
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        putenv('TRUSTED_PROXIES');
        ini_set('error_log', $this->savedErrorLog);
    }

    /**
     * @param array<string, string> $server
     */
    private function requestWith(array $server): Request
    {
        $_SERVER = array_merge(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'], $server);
        return new Request();
    }

    // --- HTTPS detection -------------------------------------------------

    public function testDirectHttpsIsSecure(): void
    {
        $this->assertTrue(Request::detectSecure(['HTTPS' => 'on', 'REMOTE_ADDR' => '198.51.100.7']));
    }

    public function testPlainHttpIsNotSecure(): void
    {
        $this->assertFalse(Request::detectSecure(['REMOTE_ADDR' => '198.51.100.7']));
    }

    public function testUntrustedClientCannotClaimHttpsWithHeader(): void
    {
        $this->assertFalse(Request::detectSecure([
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
    }

    public function testTrustedProxyForwardingHttpsIsSecure(): void
    {
        $this->assertTrue(Request::detectSecure([
            'REMOTE_ADDR' => self::PROXY,
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));
    }

    public function testTrustedProxyForwardingHttpIsNotSecure(): void
    {
        $this->assertFalse(Request::detectSecure([
            'REMOTE_ADDR' => self::PROXY,
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]));
    }

    // --- client IP -------------------------------------------------------

    public function testUntrustedPeerIgnoresForwardedFor(): void
    {
        $request = $this->requestWith([
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
        ]);
        $this->assertSame('198.51.100.7', $request->getClientIp());
    }

    public function testTrustedProxyUsesRightmostUntrustedAddress(): void
    {
        // The leftmost entry is client-supplied; the rightmost non-proxy entry was added by our proxy.
        $request = $this->requestWith([
            'REMOTE_ADDR' => self::PROXY,
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.50',
        ]);
        $this->assertSame('203.0.113.50', $request->getClientIp());
    }

    public function testTrustedProxyCannotBeSpoofedThroughInjectedLeftmostEntry(): void
    {
        $request = $this->requestWith([
            'REMOTE_ADDR' => self::PROXY,
            'HTTP_X_FORWARDED_FOR' => '8.8.8.8, 203.0.113.50',
        ]);
        $this->assertNotSame('8.8.8.8', $request->getClientIp());
    }

    public function testInvalidForwardedAddressFallsBackToPeer(): void
    {
        $request = $this->requestWith([
            'REMOTE_ADDR' => self::PROXY,
            'HTTP_X_FORWARDED_FOR' => 'not-an-ip',
        ]);
        $this->assertSame(self::PROXY, $request->getClientIp());
    }

    // --- rate limiting ---------------------------------------------------

    /**
     * Five login attempts are allowed per 15 minutes; the sixth gets 429.
     * Each test uses a fresh client address, because counters persist on disk.
     */
    public function testSixthLoginFromOneAddressIsRateLimited(): void
    {
        $ip = $this->uniqueClientIp();
        $statuses = [];

        for ($i = 0; $i < 6; $i++) {
            $statuses[] = $this->attemptLogin(['REMOTE_ADDR' => $ip]);
        }

        $this->assertSame([200, 200, 200, 200, 200, 429], $statuses);
    }

    /**
     * Rotating a spoofed X-Forwarded-For value from an untrusted peer must not reset the counter.
     */
    public function testRotatingSpoofedForwardedForDoesNotBypassRateLimit(): void
    {
        $peer = $this->uniqueClientIp();
        $last = null;

        for ($i = 0; $i < 6; $i++) {
            $last = $this->attemptLogin([
                'REMOTE_ADDR' => $peer,
                'HTTP_X_FORWARDED_FOR' => '192.0.2.' . (($i % 250) + 1),
            ]);
        }

        $this->assertSame(429, $last);
    }

    /**
     * Runs the middleware the way Application::executeMiddleware does: the
     * middleware either calls $next (request continues) or sends its own response.
     *
     * @param array<string, string> $server
     * @return int the HTTP status the request ended with
     */
    private function attemptLogin(array $server): int
    {
        $request = $this->requestWith(array_merge([
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/api/auth/login',
        ], $server));
        $response = new CapturingResponse();
        $proceeded = false;

        (new RateLimitMiddleware())->handle($request, $response, function () use (&$proceeded) {
            $proceeded = true;
        });

        return $proceeded ? 200 : $response->getStatusCode();
    }

    private function uniqueClientIp(): string
    {
        // 198.18.0.0/15 is reserved for benchmarking, so it never belongs to a real client
        return sprintf('198.18.%d.%d', random_int(0, 255), random_int(1, 254));
    }
}
