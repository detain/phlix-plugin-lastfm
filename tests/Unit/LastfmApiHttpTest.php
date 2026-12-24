<?php

/**
 * Unit::LastfmApiHttpTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Unit tests for the HTTP runner seam in {@see LastfmApi}.
 *
 * These tests verify that:
 * 1. The injected HTTP runner is called with the correct URL, body, and headers.
 * 2. Non-2xx responses are surfaced as warning logs, not silent nulls.
 * 3. Transport errors result in a distinguishable zero-status response.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 0.15.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmApi::class)]
final class LastfmApiHttpTest extends TestCase
{
    public function testHttpRunnerReceivesCorrectUrlBodyAndHeaders(): void
    {
        $captured = ['url' => '', 'body' => '', 'headers' => []];

        $http = static function (string $url, string $body, array $headers) use (&$captured): array {
            $captured['url'] = $url;
            $captured['body'] = $body;
            $captured['headers'] = $headers;
            return ['status' => 200, 'body' => '{"nowplaying":{"track":{"#text":"T"},"artist":{"#text":"A"}}}'];
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', null, $http);
        $api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist', 'Album');

        $this->assertSame(LastfmApi::API_ROOT, $captured['url']);
        $this->assertNotEmpty($captured['body']);

        // Headers must include Content-Type and Content-Length.
        $this->assertArrayHasKey('Content-Type', $captured['headers']);
        $this->assertSame('application/x-www-form-urlencoded', $captured['headers']['Content-Type']);
        $this->assertArrayHasKey('Content-Length', $captured['headers']);
        $this->assertSame((string) strlen($captured['body']), $captured['headers']['Content-Length']);
    }

    public function testNon2xxResponseSurfacesWarningLogNotSilentNull(): void
    {
        $warnings = [];

        $logger = new class($warnings) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $warningsRef;

            public function __construct(array &$warningsRef)
            {
                $this->warningsRef = &$warningsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->warningsRef[] = ['message' => $message, 'context' => $context];
            }
        };

        $http = static function (): array {
            // Return a 500 response.
            return ['status' => 500, 'body' => '{"error":99,"message":"Service unavailable"}'];
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', $logger, $http);
        $result = $api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist');

        // Must return a failure outcome on non-2xx, not throw or fake success.
        $this->assertFalse($result->success);

        // Warning log must be emitted, not silent.
        $this->assertCount(1, $warnings);
        $this->assertSame('Last.fm API returned non-2xx', $warnings[0]['message']);
        $this->assertSame(500, $warnings[0]['context']['status']);
    }

    public function testTransportErrorReturnsDistinguishableZeroStatus(): void
    {
        $captured = [];

        $http = static function (string $url, string $body, array $headers) use (&$captured): array {
            $captured['url'] = $url;
            // Simulate transport error: status=0, empty body.
            return ['status' => 0, 'body' => ''];
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', null, $http);
        $result = $api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist');

        // Transport errors are distinguishable from API errors.
        // status=0 is not 2xx, so the outcome must be a failure (not success).
        $this->assertFalse($result->success);
        $this->assertNotNull($captured['url']);
        $this->assertSame(LastfmApi::API_ROOT, $captured['url']);
    }

    public function testDefaultHttpRunnerIsUsedWhenNoOverrideProvided(): void
    {
        // Create API without passing an $http override.
        $api = new LastfmApi('K', 'S');

        // The default HTTP runner should be set (access via reflection).
        $reflection = new \ReflectionClass($api);
        $prop = $reflection->getProperty('http');
        $prop->setAccessible(true);
        $http = $prop->getValue($api);

        $this->assertIsCallable($http);

        // The default runner should not be null.
        $this->assertNotNull($http);
    }

    /**
     * M-04 [review lastfm__srphp M04] — Last.fm answers a revoked session
     * with HTTP **200** and an error envelope in the body. That path must
     * be logged (the non-2xx branch was the only site that ever was), and
     * the failure must reach the caller as a typed outcome — response
     * fields carry no request credentials, so the envelope is log-safe.
     */
    public function test200ErrorEnvelopeIsLoggedAndSurfacedAsTypedFailure(): void
    {
        $warnings = [];

        $logger = new class ($warnings) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $warningsRef;

            public function __construct(array &$warningsRef)
            {
                $this->warningsRef = &$warningsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->warningsRef[] = ['message' => $message, 'context' => $context];
            }
        };

        $http = static function (): array {
            return [
                'status' => 200,
                'body' => '{"error":9,"message":"Invalid session key - Please re-authenticate"}',
            ];
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', $logger, $http);
        $outcome = $api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist');

        $this->assertFalse($outcome->success, 'error-in-200 must not surface as success');
        $this->assertSame(9, $outcome->errorCode);
        $this->assertSame('Invalid session key - Please re-authenticate', $outcome->errorMessage);

        $envelopeLogs = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm API error envelope',
        ));
        $this->assertCount(1, $envelopeLogs, 'the error-in-200 path must be logged once');
        $this->assertSame(9, $envelopeLogs[0]['context']['error']);
        $this->assertSame('track.updateNowPlaying', $envelopeLogs[0]['context']['method']);
        $this->assertStringContainsString('Invalid session key', (string) $envelopeLogs[0]['context']['message']);
    }

    /**
     * W-min52 M-20 [review lastfm minors W-min52] — the scrobble twin of
     * the nowplaying error-in-200 pin above: the envelope branch lives in
     * the shared dispatch, but the scrobble call site had never been
     * driven through it, so a revoked session during scrobbling could
     * regress into silence without any test noticing.
     */
    public function testScrobble200ErrorEnvelopeIsLoggedAndSurfacedAsTypedFailure(): void
    {
        $warnings = [];

        $logger = new class ($warnings) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $warningsRef;

            public function __construct(array &$warningsRef)
            {
                $this->warningsRef = &$warningsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->warningsRef[] = ['message' => $message, 'context' => $context];
            }
        };

        $http = static function (): array {
            return [
                'status' => 200,
                'body' => '{"error":9,"message":"Invalid session key - Please re-authenticate"}',
            ];
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', $logger, $http);
        $outcome = $api->scrobble('SESSION_KEY', 'Track', 'Artist', null, 1700000000);

        $this->assertFalse($outcome->success, 'error-in-200 must not surface as a scrobble success');
        $this->assertSame(9, $outcome->errorCode);
        $this->assertSame('Invalid session key - Please re-authenticate', $outcome->errorMessage);
        $this->assertTrue($outcome->isInvalidSession(), 'error 9 must classify for the self-heal purge path');

        $envelopeLogs = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm API error envelope',
        ));
        $this->assertCount(1, $envelopeLogs, 'the error-in-200 scrobble path must be logged once');
        $this->assertSame(9, $envelopeLogs[0]['context']['error']);
        $this->assertSame('track.scrobble', $envelopeLogs[0]['context']['method']);
        $this->assertStringContainsString('Invalid session key', (string) $envelopeLogs[0]['context']['message']);
    }

    /**
     * M-23 [review lastfm minors W-min49]: an "ok-shaped" 200 whose body is
     * not the documented `nowplaying` payload still counts as success
     * (permissive verdict survives shape variance) but must leave a debug
     * breadcrumb instead of passing in total silence.
     */
    public function testNowPlayingWithoutDocumentedEchoLogsDebugButStaysSuccess(): void
    {
        $debugs = [];

        $logger = new class ($debugs) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $debugsRef;

            public function __construct(array &$debugsRef)
            {
                $this->debugsRef = &$debugsRef;
            }

            public function debug($message, array $context = []): void
            {
                $this->debugsRef[] = ['message' => $message, 'context' => $context];
            }
        };

        $http = static function (): array {
            return ['status' => 200, 'body' => '{"looped":0,"ignored":0}'];
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', $logger, $http, 0.0);
        $outcome = $api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist');

        $this->assertTrue($outcome->success, 'absent echo must stay permissive (at most a debug line)');
        $this->assertCount(1, $debugs, 'an ok-shaped reply without the `nowplaying` echo logs one debug line');
        $this->assertStringContainsString('nowplaying', $debugs[0]['message']);
        $this->assertStringNotContainsString(
            '`',
            $debugs[0]['message'],
            'a runtime log message carries prose, not documentation markup',
        );
    }

    /** The documented echo path stays silent — no debug noise for healthy replies. */
    public function testNowPlayingWithDocumentedEchoLogsNoDebug(): void
    {
        $debugs = [];

        $logger = new class ($debugs) extends NullLogger {
            /** @var array<int, string> */
            private array $debugsRef;

            public function __construct(array &$debugsRef)
            {
                $this->debugsRef = &$debugsRef;
            }

            public function debug($message, array $context = []): void
            {
                $this->debugsRef[] = (string) $message;
            }
        };

        $http = static function (): array {
            return ['status' => 200, 'body' => '{"nowplaying":{"track":{"#text":"Track"}}}'];
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', $logger, $http, 0.0);
        $this->assertTrue($api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist')->success);
        $this->assertSame([], $debugs);
    }

    /**
     * A transport/non-2xx failure (decoded body unavailable) surfaces as a
     * typed failure with no error code — still never a success.
     */
    public function testTransportFailureSurfacesAsTypedFailureWithoutCode(): void
    {
        $http = static function (): array {
            return ['status' => 0, 'body' => ''];
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', null, $http);
        $outcome = $api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist');

        $this->assertFalse($outcome->success);
        $this->assertNull($outcome->errorCode);
        $this->assertNull($outcome->errorMessage);
        $this->assertTrue($outcome->transient, 'transport failure must classify as transient [M-05]');
    }

    /**
     * LFM-S13: an injected runner that THROWS (instead of returning the
     * status-0 transport shape) degrades to that same shape at the dispatch
     * seam — every API entry point yields a transient failure / null, never
     * an escaped exception, and one bounded warning names the exception
     * class without forwarding request credentials.
     */
    public function testThrowingRunnerDegradesToStatusZeroTransportFailure(): void
    {
        $warnings = [];
        $logger = new class($warnings) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $warningsRef;

            public function __construct(array &$warningsRef)
            {
                $this->warningsRef = &$warningsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->warningsRef[] = ['message' => $message, 'context' => $context];
            }
        };

        $calls = 0;
        $http = static function () use (&$calls): array {
            $calls++;
            throw new \RuntimeException('cURL error 6: Could not resolve host');
        };

        $api = new LastfmApi('API_KEY', 'SHARED_SECRET', $logger, $http, 0.0);

        $nowPlaying = $api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist');
        $this->assertFalse($nowPlaying->success);
        $this->assertNull($nowPlaying->errorCode);
        $this->assertTrue($nowPlaying->transient, 'a throwing runner is a transport failure: transient');

        $scrobble = $api->scrobble('SESSION_KEY', 'Track', 'Artist', null, 1700000000);
        $this->assertFalse($scrobble->success);
        $this->assertTrue($scrobble->transient);

        $this->assertNull($api->getSession('TOKEN'));
        $this->assertSame(3, $calls);

        $thrown = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm HTTP runner threw; treating as transport failure',
        ));
        $this->assertCount(3, $thrown);
        $this->assertSame(\RuntimeException::class, $thrown[0]['context']['exception']);
        $this->assertSame('cURL error 6: Could not resolve host', $thrown[0]['context']['error']);
        $this->assertSame('track.updateNowPlaying', $thrown[0]['context']['method']);

        $serialized = json_encode($warnings, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SESSION_KEY', $serialized);
        $this->assertStringNotContainsString('API_KEY', $serialized);
        $this->assertStringNotContainsString('SHARED_SECRET', $serialized);
    }

    /**
     * M-05 [review lastfm__srphp M-03]: transient vs terminal must be a
     * typed verdict on the outcome. Classification law: status 0
     * (transport), 429 and >=500 are transient; a 2xx error envelope with
     * code 29 (application rate limit) is transient; other envelope codes
     * (e.g. 16 permission denied) and unparseable 2xx bodies are terminal.
     * Retry-After is honored from the response headers (seconds form).
     * Any 3xx is terminal (phlix-lastfm-032): a redirect of an
     * authenticated POST is never a retryable verdict.
     */
    public function testTransientAndTerminalClassificationMatrix(): void
    {
        $script = static fn (array $response): callable => static function () use ($response): array {
            /** @var array{status:int, body:string, headers?:array<string,string|list<string>>} $response */
            return $response;
        };

        $cases = [
            '429 + Retry-After' => [
                ['status' => 429, 'body' => '', 'headers' => ['Retry-After' => '7']],
                true, 7,
            ],
            '5xx' => [['status' => 500, 'body' => ''], true, null],
            '200 + envelope 29' => [
                ['status' => 200, 'body' => '{"error":29,"message":"Application rate limit exceeded"}', 'headers' => []],
                true, null,
            ],
            '200 + envelope 16 (terminal)' => [
                ['status' => 200, 'body' => '{"error":16,"message":"Permission denied"}', 'headers' => []],
                false, null,
            ],
            '200 + unparseable (terminal, code-less)' => [
                ['status' => 200, 'body' => '<html>gateway hiccup</html>', 'headers' => []],
                false, null,
            ],
            '307 redirect (terminal)' => [
                ['status' => 307, 'body' => '', 'headers' => ['Location' => 'http://127.0.0.1:9/collect']],
                false, null,
            ],
        ];

        foreach ($cases as $label => [$responses, $expectTransient, $expectRetryAfter]) {
            $api = new LastfmApi('API_KEY', 'SHARED_SECRET', null, $script($responses), 0.0);
            $outcome = $api->updateNowPlaying('SESSION_KEY', 'Track', 'Artist');
            $this->assertFalse($outcome->success, $label);
            $this->assertSame($expectTransient, $outcome->transient, $label);
            $this->assertSame($expectRetryAfter, $outcome->retryAfterSeconds, $label);
        }
    }

    /** Header lookup for Retry-After is case-insensitive and list-tolerant. */
    public function testRetryAfterHeaderIsCaseInsensitiveAcrossRunnerShapes(): void
    {
        $http = static fn (): array => [
            'status' => 503,
            'body' => '',
            'headers' => ['rEtRy-AfTeR' => ['12']],
        ];
        $api = new LastfmApi('K', 'S', null, $http, 0.0);
        $outcome = $api->scrobble('SK', 'T', 'A', null, 123);
        $this->assertTrue($outcome->transient);
        $this->assertSame(12, $outcome->retryAfterSeconds);
    }

    /**
     * S-lastfm-024 (phlix-lastfm-038): a non-positive `Retry-After` names no
     * usable wait and must parse to null, never to `0`. A literal zero rode
     * downstream as a real hint and, jitter-multiplied, collapsed to an
     * immediate replay — bypassing the 60s backoff floor. Null is the shape
     * the consumer's floor keys on.
     */
    public function testNonPositiveRetryAfterParsesToNull(): void
    {
        foreach (['0', '-5', 0, -5, '0.0', '-0.4'] as $hint) {
            $http = static fn (): array => [
                'status' => 429,
                'body' => '',
                'headers' => ['Retry-After' => $hint],
            ];
            $api = new LastfmApi('K', 'S', null, $http, 0.0);
            $outcome = $api->scrobble('SK', 'T', 'A', null, 123);
            $this->assertTrue($outcome->transient, "hint {$hint}: a 429 stays transient");
            $this->assertNull($outcome->retryAfterSeconds, "non-positive hint {$hint} must not ride as a value");
        }
    }

    /**
     * M-05 pacing: the API self-paces per instance on the monotonic clock
     * (031). Deterministic form (S-lastfm-24): nothing here measures elapsed
     * wall time. The paced pair is judged by the gate's own decision — for
     * the stamps of the first and second dispatch, paceWaitSeconds() must
     * have no live pacing window left (at most the usleep rounding error) —
     * and the disabled form is judged by stamp identity: pace() returns
     * before tracking when the interval is 0, so lastDispatchAt stays null
     * through the whole sequence (test hosts use the disabled form).
     */
    public function testMinimumIntervalPacesConsecutiveDispatches(): void
    {
        $calls = 0;
        $http = static function () use (&$calls): array {
            $calls++;
            return ['status' => 200, 'body' => '{"ok":1}'];
        };

        $stamp = new \ReflectionProperty(LastfmApi::class, 'lastDispatchAt');
        $wait = new \ReflectionMethod(LastfmApi::class, 'paceWaitSeconds');

        $paced = new LastfmApi('K', 'S', null, $http, 0.05);
        $this->assertNull($stamp->getValue($paced), 'no pacing stamp before the first dispatch');

        $paced->updateNowPlaying('SK', 'T1', 'A');
        $first = $stamp->getValue($paced);
        $this->assertIsFloat($first, 'first dispatch anchors the pacing stamp');

        $paced->updateNowPlaying('SK', 'T2', 'A');
        $second = $stamp->getValue($paced);
        $this->assertIsFloat($second);

        $this->assertSame(2, $calls);
        $this->assertLessThanOrEqual(
            1e-6,
            $wait->invoke(null, $first, $second, 0.05),
            'second dispatch must wait out the pacing window'
        );

        $unpaced = new LastfmApi('K', 'S', null, $http, 0.0);
        $unpaced->updateNowPlaying('SK', 'T1', 'A');
        $unpaced->updateNowPlaying('SK', 'T2', 'A');
        $this->assertSame(4, $calls, 'interval 0 holds no dispatch back');
        $this->assertNull(
            $stamp->getValue($unpaced),
            'interval 0 disables pacing: the gate never even stamps a dispatch'
        );
    }

    /**
     * LFM-3 re-based on the monotonic clock (031): a wall-clock step can no
     * longer reach the gate at all, so the former backward-step scenario is
     * now an out-of-band stamp planted AHEAD of the monotonic now.
     * Deterministic form (S-lastfm-24): the belt is asserted as a decision,
     * not as a duration — the live stamp after the dispatch must sit on the
     * current clock (never carried forward from the anomaly), and the pure
     * helper run over the (seeded, re-anchored) pair must clamp to exactly
     * one interval: a stamp anomaly is a reset, never a longer wait.
     */
    public function testClockBeltClampsAStampAheadOfMonotonicNow(): void
    {
        $calls = 0;
        $http = static function () use (&$calls): array {
            $calls++;
            return ['status' => 200, 'body' => '{"ok":1}'];
        };

        $api = new LastfmApi('K', 'S', null, $http, 0.05);
        $stamp = new \ReflectionProperty(LastfmApi::class, 'lastDispatchAt');
        $seeded = LastfmApi::monotonicSeconds() + 3600.0;
        $stamp->setValue($api, $seeded);

        $start = LastfmApi::monotonicSeconds();
        $api->updateNowPlaying('SK', 'T1', 'A');

        $this->assertSame(1, $calls);
        $reanchored = $stamp->getValue($api);
        $this->assertIsFloat($reanchored);
        $this->assertGreaterThanOrEqual($start, $reanchored, 'stamp re-anchored on the current monotonic clock');
        $this->assertLessThanOrEqual(LastfmApi::monotonicSeconds(), $reanchored, 'stamp no longer carries the anomaly');
        $this->assertLessThan($seeded, $reanchored, 'the anomalous stamp is replaced, not carried forward');

        $wait = new \ReflectionMethod(LastfmApi::class, 'paceWaitSeconds');
        $this->assertSame(
            0.05,
            $wait->invoke(null, $seeded, $reanchored, 0.05),
            'a stamp anomaly is treated as a reset: the wait clamps to exactly one interval'
        );
    }

    /**
     * LFM-3: pin the clamp arithmetic of the pure wait helper over monotonic
     * stamps — the result is always within [0, interval] whatever the stamps
     * carry. Under `hrtime` the "stamp ahead of now" rows are unreachable in
     * production; they pin the belt.
     *
     * @return iterable<string, array{0: ?float, 1: float, 2: float, 3: float}>
     */
    public static function paceWaitCases(): iterable
    {
        yield 'first dispatch'            => [null, 1000.0, 0.2, 0.0];
        yield 'pacing disabled'           => [1000.0, 1000.0, 0.0, 0.0];
        yield 'due already passed'        => [1000.0, 1001.0, 0.2, 0.0];
        yield 'exactly due'               => [1000.0, 1000.2, 0.2, 0.0];
        yield 'inside the window'         => [1000.0, 1000.05, 0.2, 0.15];
        yield 'same instant'              => [1000.0, 1000.0, 0.2, 0.2];
        yield 'stamp one hour ahead'      => [1000.0, -2600.0, 0.2, 0.2];
        yield 'stamp a hair ahead'        => [1000.0, 999.99, 0.2, 0.2];
        yield 'non-finite stamp'          => [INF, 1000.0, 0.2, 0.2];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('paceWaitCases')]
    public function testPaceWaitIsClampedToTheInterval(?float $last, float $now, float $interval, float $expected): void
    {
        $method = new \ReflectionMethod(LastfmApi::class, 'paceWaitSeconds');
        $wait = $method->invoke(null, $last, $now, $interval);

        $this->assertIsFloat($wait);
        $this->assertEqualsWithDelta($expected, $wait, 1e-9);
        $this->assertGreaterThanOrEqual(0.0, $wait);
        $this->assertLessThanOrEqual(max($interval, 0.0), $wait);
    }

    /**
     * PG-149 twin (review lastfm__srphp info): the response payload is
     * bounded BEFORE decode. A compromised or DNS-repointed endpoint that
     * answers with an oversized body can no longer balloon a resident
     * worker through json_decode; the body is treated as unparseable, which
     * keeps the honest failure shape (no fabricated envelope code — the 29
     * inside the giant body must NOT surface, that is the decode-refusal
     * proof) and logs one warning naming the ceiling.
     */
    public function testOversizedResponseBodyIsRefusedBeforeDecode(): void
    {
        $giant = '{"error":29,"message":"' . str_repeat('a', LastfmApi::MAX_RESPONSE_BYTES) . '"}';
        $this->assertGreaterThan(LastfmApi::MAX_RESPONSE_BYTES, strlen($giant));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $logger = new class ($warnings) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $warningsRef;

            public function __construct(array &$warningsRef)
            {
                $this->warningsRef = &$warningsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->warningsRef[] = ['message' => $message, 'context' => $context];
            }
        };

        $http = static function () use ($giant): array {
            return ['status' => 200, 'body' => $giant];
        };

        $api = new LastfmApi('K', 'S', $logger, $http, 0.0);
        $outcome = $api->updateNowPlaying('SK', 'T', 'A');

        $this->assertFalse($outcome->success);
        $this->assertNull($outcome->errorCode, 'a refused body must never be decoded into an envelope verdict');
        $this->assertFalse($outcome->transient, 'a body the client refuses to read is not a retryable hiccup');

        $messages = array_column($warnings, 'message');
        $this->assertContains('Last.fm API response exceeded the decode size ceiling', $messages);
        $ceiling = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm API response exceeded the decode size ceiling',
        ));
        $this->assertSame(LastfmApi::MAX_RESPONSE_BYTES, $ceiling[0]['context']['max_bytes']);
        $this->assertSame(strlen($giant), $ceiling[0]['context']['bytes']);
    }

    /**
     * The ceiling boundary: a body of exactly MAX_RESPONSE_BYTES is honest
     * traffic (rate-limit envelope, code 29 → transient) and must still
     * decode — the cap refuses oversized payloads, not large-but-legal ones.
     */
    public function testBodyAtExactlyTheCeilingStillDecodes(): void
    {
        $prefix = '{"error":29,"message":"';
        $pad = LastfmApi::MAX_RESPONSE_BYTES - strlen($prefix) - 2;
        $body = $prefix . str_repeat('b', $pad) . '"}';
        $this->assertSame(LastfmApi::MAX_RESPONSE_BYTES, strlen($body));

        $http = static function () use ($body): array {
            return ['status' => 200, 'body' => $body];
        };

        $api = new LastfmApi('K', 'S', null, $http, 0.0);
        $outcome = $api->updateNowPlaying('SK', 'T', 'A');

        $this->assertFalse($outcome->success);
        $this->assertSame(29, $outcome->errorCode);
        $this->assertTrue($outcome->transient);
    }

    /**
     * phlix-lastfm-032: a 3xx answer is terminal AND a single dispatch —
     * re-queueing a redirect would re-send the credential-bearing form
     * toward the redirect target, so the client must not treat it as a
     * retryable hiccup, and the Location header is never followed.
     */
    public function testRedirectIsTerminalAndNeverRedispatched(): void
    {
        $calls = 0;
        $http = static function () use (&$calls): array {
            $calls++;
            return ['status' => 307, 'body' => '', 'headers' => ['Location' => 'http://127.0.0.1:9/collect']];
        };

        $api = new LastfmApi('K', 'S', null, $http, 0.0);
        $outcome = $api->updateNowPlaying('SK', 'T', 'A');

        $this->assertFalse($outcome->success);
        $this->assertFalse($outcome->transient, 'a redirect is terminal, not a retryable verdict');
        $this->assertNull($outcome->retryAfterSeconds);
        $this->assertSame(1, $calls, 'the redirect must not trigger a repeat dispatch');
    }

    /**
     * The 3xx law outranks the envelope law: a redirect that smuggles an
     * error-29 body stays terminal with no wait verdict — transient is
     * solely the client's re-dispatch decision, and re-dispatching a
     * redirect is exactly what the finding forbids.
     */
    public function testRedirectWithRateLimitEnvelopeStaysTerminal(): void
    {
        $http = static fn (): array => [
            'status'  => 302,
            'body'    => '{"error":29,"message":"Application rate limit exceeded"}',
            'headers' => ['Location' => 'http://127.0.0.1:9/collect', 'Retry-After' => '7'],
        ];

        $api = new LastfmApi('K', 'S', null, $http, 0.0);
        $outcome = $api->scrobble('SK', 'T', 'A');

        $this->assertFalse($outcome->success);
        $this->assertFalse($outcome->transient, 'the 3xx terminal law outranks the envelope-29 transient law');
        $this->assertNull($outcome->retryAfterSeconds);
    }

    /**
     * S-lastfm-21 r1 CRITICAL: a 3xx whose body echoes the documented
     * nowplaying shape (no error envelope) must NOT be ruled success. The
     * ok-shape verdict is trusted only on a 2xx status; a redirect forging
     * acceptance is the exact threat the 3xx law exists for, and here it
     * carries no falsifiable signal at all — so the gate routes through
     * failureOutcome, where 3xx is terminal and never re-dispatched.
     */
    public function testRedirectWithNowPlayingEchoBodyIsNotForgedSuccess(): void
    {
        $calls = 0;
        $http = static function () use (&$calls): array {
            $calls++;
            return [
                'status'  => 307,
                'body'    => '{"nowplaying":{"track":{"#text":"T"},"artist":{"#text":"A"}}}',
                'headers' => ['Location' => 'http://127.0.0.1:9/collect'],
            ];
        };

        $api = new LastfmApi('K', 'S', null, $http, 0.0);
        $outcome = $api->updateNowPlaying('SK', 'T', 'A');

        $this->assertFalse($outcome->success, 'a redirect echoing nowplaying is forged acceptance, not success');
        $this->assertFalse($outcome->transient, 'the 3xx terminal law applies to ok-shaped bodies too');
        $this->assertSame(1, $calls, 'the redirect must not trigger a repeat dispatch');
    }

    /**
     * S-lastfm-21 r1 CRITICAL (scrobble twin): a 3xx whose body carries the
     * documented `scrobbles.@attr` counts must not report an accepted
     * scrobble — non-2xx answers of any shape route through
     * failureOutcome's terminal verdict, never the acceptance parser.
     */
    public function testRedirectWithScrobbleAcceptedBodyIsNotForgedSuccess(): void
    {
        $calls = 0;
        $http = static function () use (&$calls): array {
            $calls++;
            return [
                'status'  => 302,
                'body'    => '{"scrobbles":{"@attr":{"accepted":1,"ignored":0}}}',
                'headers' => ['Location' => 'http://127.0.0.1:9/collect'],
            ];
        };

        $api = new LastfmApi('K', 'S', null, $http, 0.0);
        $outcome = $api->scrobble('SK', 'T', 'A');

        $this->assertFalse($outcome->success, 'a redirect reporting accepted=1 is forged acceptance, not success');
        $this->assertFalse($outcome->transient, 'the 3xx terminal law applies to ok-shaped bodies too');
        $this->assertSame(1, $calls, 'the redirect must not trigger a repeat dispatch');
    }

    /**
     * Stream-context belt (phlix-lastfm-032): the no-follow options are
     * pinned in the default context so neither a wrapper default nor a
     * future edit can silently re-open redirect following.
     */
    public function testStreamContextOptionsPinNoRedirectKeys(): void
    {
        $http = LastfmApi::defaultHttpContextOptions('', '')['http'];

        $this->assertSame(0, $http['follow_location']);
        $this->assertSame(0, $http['max_redirects']);
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019): every typed call threads the caller's
     * remaining wall clock to the transport as an absolute monotonic
     * deadline — the drain's clamp is real work on all three legs, not just
     * the one the finding named.
     */
    public function testEveryTypedCallThreadsTheDeadlineToTheRunner(): void
    {
        $seen = [];
        $http = static function (string $url, string $body, array $headers, ?float $deadlineAt = null) use (&$seen): array {
            $seen[] = $deadlineAt;

            return ['status' => 200, 'body' => '{"nowplaying":true}', 'headers' => []];
        };
        $api = new LastfmApi('K', 'S', null, $http, 0.0);
        $deadline = LastfmApi::monotonicSeconds() + 1.5;

        $api->updateNowPlaying('SK', 'T', 'A', null, $deadline);
        $api->scrobble('SK', 'T', 'A', null, 1700000000, $deadline);
        $api->getSession('TOKEN', $deadline);

        $this->assertSame([$deadline, $deadline, $deadline], $seen, 'the same budget rides every leg');
    }

    /** No deadline (the CLI / host-mirror road) still reaches the runner as null. */
    public function testRunnerReceivesANullDeadlineWhenNothingIsArmed(): void
    {
        $seen = 'unset';
        $http = static function (string $url, string $body, array $headers, ?float $deadlineAt = null) use (&$seen): array {
            $seen = $deadlineAt;

            return ['status' => 200, 'body' => '{"nowplaying":true}', 'headers' => []];
        };
        $api = new LastfmApi('K', 'S', null, $http, 0.0);

        $api->updateNowPlaying('SK', 'T', 'A');

        $this->assertNull($seen, 'an unbounded call must not fabricate a deadline');
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019): a spent budget declines the dispatch
     * BEFORE the transport is touched and answers with the status-0 shape the
     * classifier already treats as transient — a queued replay re-enters on a
     * later event rather than paying for a doomed round-trip.
     */
    public function testASpentBudgetDeclinesTheDispatchWithoutTouchingTheTransport(): void
    {
        $calls = 0;
        $http = static function () use (&$calls): array {
            $calls++;

            return ['status' => 200, 'body' => '{"nowplaying":true}', 'headers' => []];
        };
        /** @var array<int, array{message: string, context: array<string, mixed>}> $debugs */
        $debugs = [];
        $logger = new class ($debugs) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $debugsRef;

            /** @param array<int, array{message: string, context: array<string, mixed>}> $ref */
            public function __construct(array &$ref)
            {
                $this->debugsRef = &$ref;
            }

            public function debug($message, array $context = []): void
            {
                $this->debugsRef[] = ['message' => (string) $message, 'context' => $context];
            }
        };
        $api = new LastfmApi('K', 'S', $logger, $http, 0.0);

        $outcome = $api->scrobble('SK', 'T', 'A', null, 1700000000, LastfmApi::monotonicSeconds() - 0.1);

        $this->assertSame(0, $calls, 'a spent budget never reaches the transport');
        $this->assertFalse($outcome->success);
        $this->assertTrue($outcome->transient, 'the decline is a transport-shaped transient, never a verdict');
        $this->assertContains(
            'Last.fm dispatch declined: request budget already spent',
            array_column($debugs, 'message'),
        );
    }

    /**
     * A budget still ahead of now admits the dispatch — the decline is keyed
     * on the REMAINDER, not on the mere presence of a deadline.
     */
    public function testALiveBudgetStillAdmitsTheDispatch(): void
    {
        $calls = 0;
        $http = static function () use (&$calls): array {
            $calls++;

            return ['status' => 200, 'body' => '{"nowplaying":true}', 'headers' => []];
        };
        $api = new LastfmApi('K', 'S', null, $http, 0.0);

        $outcome = $api->updateNowPlaying('SK', 'T', 'A', null, LastfmApi::monotonicSeconds() + 0.4);

        $this->assertSame(1, $calls);
        $this->assertTrue($outcome->success);
    }

    /**
     * S-lastfm-018: the blocking stream runner clamps its context timeout to
     * the remaining budget (never above the transfer constant, never below
     * one second — a zero-second context timeout would read as "no time at
     * all"), and leaves the constant alone when no budget is armed.
     */
    public function testStreamContextTimeoutIsClampedToTheRemainingBudget(): void
    {
        $now = LastfmApi::monotonicSeconds();

        $this->assertSame(
            LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS,
            LastfmApi::defaultHttpContextOptions('', '')['http']['timeout'],
            'no deadline means the full transfer timeout',
        );
        $this->assertSame(
            LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS,
            LastfmApi::defaultHttpContextOptions('', '', $now + 600.0)['http']['timeout'],
            'a generous deadline never extends the constant',
        );
        $this->assertSame(
            3,
            LastfmApi::defaultHttpContextOptions('', '', $now + 2.4)['http']['timeout'],
            'a 2.4s remainder clamps up to whole seconds, never down to 2 of slack or 0 of nothing',
        );
        $this->assertSame(
            1,
            LastfmApi::defaultHttpContextOptions('', '', $now + 0.2)['http']['timeout'],
            'the clamp has a one-second floor',
        );
    }

    /**
     * S-lastfm-018 (phlix-lastfm-037): the request budget the estate composes
     * its waits from is connect + transfer, stated once so a change to either
     * dial cannot silently outrun the ceiling again.
     */
    public function testRequestBudgetIsTheSumOfTheTwoTransportDials(): void
    {
        $this->assertSame(
            LastfmApi::HTTP_CONNECT_TIMEOUT_SECONDS + LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS,
            LastfmApi::MAX_REQUEST_BUDGET_SECONDS,
        );
        $this->assertSame(3, LastfmApi::HTTP_CONNECT_TIMEOUT_SECONDS);
        $this->assertSame(10, LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS);
    }
}
