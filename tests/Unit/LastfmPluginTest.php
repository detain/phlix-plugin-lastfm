<?php

/**
 * Unit::LastfmPluginTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use Phlix\Media\Library\ItemRepository;
use Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration;
use Phlix\Plugins\Scrobbler\Lastfm\AsyncTaskDropped;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmConfig;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

/**
 * Additional unit tests for {@see LastfmPlugin}.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 0.15.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmPluginTest extends TestCase
{
    public function testGetPluginTypeReturnsCorrectType(): void
    {
        $plugin = new LastfmPlugin();

        $this->assertSame('scrobbler', $plugin->getPluginType());
    }

    public function testGetPluginNameReturnsCorrectName(): void
    {
        $plugin = new LastfmPlugin();

        $this->assertSame('lastfm', $plugin->getPluginName());
    }

    public function testOnDisableClearsScrobbler(): void
    {
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $sessions = new LastfmSessionRepository($conn);
        $container = new SimpleTestContainer([LastfmSessionRepository::class => $sessions]);

        $plugin = new LastfmPlugin();
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => 'SECRET',
        ]);
        $plugin->onEnable($container);

        // Verify scrobbler was created
        $this->assertNotEmpty($plugin->subscribedEvents());

        // Now disable
        $plugin->onDisable();

        // After disable, subscribedEvents should return empty
        $this->assertEmpty($plugin->subscribedEvents());
    }

    public function testSubscribedEventsReturnsEmptyWhenNotEnabled(): void
    {
        $plugin = new LastfmPlugin();

        // Without configure() and onEnable(), scrobbler is null
        $this->assertEmpty($plugin->subscribedEvents());
    }

    public function testOnEnableWithUnusableConfigDoesNotCreateScrobbler(): void
    {
        $plugin = new LastfmPlugin();
        // Configure with missing api_key and shared_secret
        $plugin->configure([
            'enabled'       => false,
            'api_key'       => '',
            'shared_secret' => '',
        ]);

        $container = new SimpleTestContainer([]);

        $plugin->onEnable($container);

        // With unusable config, no scrobbler should be created
        $this->assertEmpty($plugin->subscribedEvents());
    }

    public function testOnEnableWithPartialConfigDoesNotCreateScrobbler(): void
    {
        $plugin = new LastfmPlugin();
        // Configure with only api_key, missing shared_secret
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => '', // missing
        ]);

        $container = new SimpleTestContainer([]);

        $plugin->onEnable($container);

        // With unusable config (missing shared_secret), no scrobbler should be created
        $this->assertEmpty($plugin->subscribedEvents());
    }

    public function testResolveSessionsThrowsNonNotFoundException(): void
    {
        $plugin = new LastfmPlugin();
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => 'SECRET',
        ]);

        // Container that throws a generic RuntimeException (not NotFoundExceptionInterface)
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException('Generic error');
            }

            public function has(string $id): bool
            {
                return false;
            }
        };

        $plugin->onEnable($container);

        // Should not throw, should handle gracefully
        $this->assertEmpty($plugin->subscribedEvents());
    }

    public function testResolveTrackResolverWhenItemRepositoryNotAvailable(): void
    {
        $plugin = new LastfmPlugin();
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => 'SECRET',
        ]);

        // Container with sessions but without ItemRepository
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $sessions = new LastfmSessionRepository($conn);
        $container = new SimpleTestContainer([LastfmSessionRepository::class => $sessions]);

        $plugin->onEnable($container);

        // With sessions but no ItemRepository, plugin should still enable
        $this->assertNotEmpty($plugin->subscribedEvents());
    }

    public function testCreateAsyncHttpRunnerFallbackWhenWorkermanHttpClientNotAvailable(): void
    {
        $plugin = new LastfmPlugin();
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => 'SECRET',
        ]);

        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $sessions = new LastfmSessionRepository($conn);
        $container = new SimpleTestContainer([LastfmSessionRepository::class => $sessions]);

        // This should work without throwing even without workerman/http-client
        $plugin->onEnable($container);

        // The plugin should enable successfully using the fallback HTTP runner
        $this->assertNotEmpty($plugin->subscribedEvents());
    }

    public function testMakeSchemaEnsurerWhenContainerDoesNotHaveMigrationRunner(): void
    {
        $plugin = new LastfmPlugin();
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => 'SECRET',
        ]);

        // Container WITHOUT the migration runner
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $sessions = new LastfmSessionRepository($conn);
        $container = new SimpleTestContainer([LastfmSessionRepository::class => $sessions]);

        $plugin->onEnable($container);

        // Plugin should still enable even without migration runner
        $this->assertNotEmpty($plugin->subscribedEvents());
    }

    public function testSubscribedEventsReturnsClosures(): void
    {
        $plugin = new LastfmPlugin();
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => 'SECRET',
        ]);

        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $sessions = new LastfmSessionRepository($conn);
        $container = new SimpleTestContainer([LastfmSessionRepository::class => $sessions]);

        $plugin->onEnable($container);
        $events = $plugin->subscribedEvents();

        $this->assertArrayHasKey(PlaybackStarted::class, $events);
        $this->assertArrayHasKey(PlaybackStopped::class, $events);
        $this->assertIsCallable($events[PlaybackStarted::class]);
        $this->assertIsCallable($events[PlaybackStopped::class]);
    }

    public function testBuildCooperativeRunnerWithSynchronousThrow(): void
    {
        // Test that when client->request() throws synchronously, it returns zero-status
        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willThrowException(new \RuntimeException('sync error'));

        $runner = LastfmPlugin::buildCooperativeRunner($client);
        $result = $runner('https://example.com', 'body', []);

        // Should return zero status for synchronous throw
        $this->assertSame(0, $result['status']);
        $this->assertSame('', $result['body']);
    }

    public function testBuildCooperativeRunnerTimeoutPath(): void
    {
        // When the rendezvous never settles within the ceiling, the runner
        // must fail fast to the transient zero-status transport shape —
        // without ever spinning (M-07: the 1ms usleep wall is gone).
        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);

        // Never call success/error, so the await must time out.
        $client->expects(self::once())
            ->method('request')
            ->willReturnCallback(function (string $url, array $options): void {
                // Drop the callbacks entirely - simulate no response arriving.
            });

        $receivedTimeout = null;
        $factory = static function (float $timeout) use (&$receivedTimeout): array {
            $receivedTimeout = $timeout;

            return [
                static function (): void {},
                static fn (): bool => false, // await reports: never settled
            ];
        };

        $runner = LastfmPlugin::buildCooperativeRunner($client, 2.0, $factory);

        $start = microtime(true);
        $result = $runner('https://example.com', 'body', []);
        $elapsed = microtime(true) - $start;

        // The ceiling is handed to the rendezvous factory, not consumed here.
        self::assertSame(2.0, $receivedTimeout);
        // Unsettled await => zero-status transport failure, immediately.
        self::assertSame(['status' => 0, 'body' => '', 'headers' => []], $result);
        self::assertLessThan(0.5, $elapsed, 'timed-out rendezvous must never spin toward the wall');
    }

    public function testCooperativeContextAvailableIsFalseOutsideACoroutine(): void
    {
        // Deterministic in EVERY venue: without swoole the probe answers via
        // class_exists; with swoole loaded (estate hosts, the swoole CI leg)
        // the probe answers via Coroutine::getCid() == -1 outside a
        // coroutine. Both paths must yield false — never an exception
        // (phlix-lastfm-001 was exactly that crash on Swoole 6 hosts).
        self::assertFalse(LastfmPlugin::cooperativeContextAvailable());
    }

    public function testCooperativeRunnerSignalsRendezvousOnlyOnce(): void
    {
        // success firing, then error firing, must push exactly one slot.
        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(function (string $url, array $options): void {
            /** @var callable $success */
            $success = $options['success'];
            /** @var callable $error */
            $error = $options['error'];
            $success(new \Workerman\Http\Response(200, [], 'ok'));
            $error(new \RuntimeException('late'));
        });

        $signalCount = 0;
        $factory = static function (float $timeout) use (&$signalCount): array {
            return [
                static function () use (&$signalCount): void {
                    $signalCount++;
                },
                static fn (): bool => true,
            ];
        };

        $runner = LastfmPlugin::buildCooperativeRunner($client, 1.0, $factory);
        $result = $runner('https://example.com', 'body', []);

        self::assertSame(1, $signalCount);
        self::assertSame(200, $result['status']);
        self::assertSame('ok', $result['body']);
    }

    public function testCooperativeRunnerCapturesResponseHeaders(): void
    {
        // C6 seam: Retry-After on a 429 must reach the dispatch() result.
        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(function (string $url, array $options): void {
            /** @var callable $success */
            $success = $options['success'];
            $success(new \Workerman\Http\Response(429, ['Retry-After' => ['7']], 'slow down'));
        });

        $factory = static fn (float $timeout): array => [
            static function (): void {},
            static fn (): bool => true,
        ];

        $runner = LastfmPlugin::buildCooperativeRunner($client, 1.0, $factory);
        $result = $runner('https://example.com', 'body', []);

        self::assertSame(429, $result['status']);
        self::assertArrayHasKey('Retry-After', $result['headers']);
    }

    public function testDefaultRendezvousOutsideCoroutineFailsFastWithoutSpin(): void
    {
        // Deterministic in every venue: this test runs OUTSIDE a coroutine,
        // so the default holder reports unsettled until the signal fires -
        // it never blocks and never fakes success.
        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(function (string $url, array $options): void {
            // fire-and-forget: callbacks never invoked (unreachable async)
        });

        $runner = LastfmPlugin::buildCooperativeRunner($client);

        $start = microtime(true);
        $result = $runner('https://example.com', 'body', []);
        $elapsed = microtime(true) - $start;

        self::assertSame(['status' => 0, 'body' => '', 'headers' => []], $result);
        self::assertLessThan(0.5, $elapsed);
    }

    public function testCoroutineProbeGuardsMethodExistenceBeforeReflection(): void
    {
        // phlix-lastfm-001 conviction (the CRITICAL): Swoole 6.x REMOVED
        // Coroutine::inCoroutine. The pre-fix probe guarded only
        // class_exists() and reflected the dead method straight away — on
        // every estate host that raised ReflectionException per dispatch,
        // was swallowed by LastfmApi::dispatch, and silently degraded all
        // scrobbles to status 0. A class that exists but exposes NEITHER
        // entry API must probe FALSE, never throw.
        $probe = LastfmPlugin::coroutineContextProbe(StubSwooleNoCoroutineApi::class);

        self::assertFalse($probe());
    }

    public function testCoroutineProbeUsesInCoroutineWhenTheBuildHasIt(): void
    {
        // Swoole <= 5 contract: the dedicated predicate decides.
        $probe = LastfmPlugin::coroutineContextProbe(StubSwooleInCoroutineApi::class);

        self::assertTrue($probe());
    }

    public function testCoroutineProbeFallsBackToGetCidWhenInCoroutineIsGone(): void
    {
        // Swoole 6 contract (measured on the estate: 6.3.0): the coroutine
        // id answers >= 0 inside a coroutine and -1 outside one. The probe
        // memoizes only the HOW — the answer is re-read per call, so this
        // single flip of the stub proves both arms of the live check.
        $probe = LastfmPlugin::coroutineContextProbe(StubSwooleCidApi::class);

        StubSwooleCidApi::$cid = 1;
        self::assertTrue($probe(), 'a live coroutine id (>= 0) means coroutine context');

        StubSwooleCidApi::$cid = -1;
        self::assertFalse($probe(), 'getCid() === -1 means outside any coroutine');
    }

    public function testCoroutineProbeIsFalseForAMissingClass(): void
    {
        // The no-swoole venue: class_exists() decides, no reflection built.
        self::assertFalse(LastfmPlugin::coroutineContextProbe('Totally\\Absent\\Coroutine_Class')());
    }

    public function testCoroutineEntryApiShapePinsAllFourArms(): void
    {
        // The full entry-API contract (phlix-lastfm-001/009): each swoole
        // generation maps to its supported check, and the 'none' shape —
        // what createAsyncHttpRunner() announces once at enable time — is
        // reachable and pinned here without any real extension.
        self::assertSame('absent', LastfmPlugin::coroutineEntryApiShape('Totally\\Absent\\Coroutine_Class'));
        self::assertSame('inCoroutine', LastfmPlugin::coroutineEntryApiShape(StubSwooleInCoroutineApi::class));
        self::assertSame('getCid', LastfmPlugin::coroutineEntryApiShape(StubSwooleCidApi::class));
        self::assertSame('none', LastfmPlugin::coroutineEntryApiShape(StubSwooleNoCoroutineApi::class));

        // 'none' probes conservatively false (blocking fallback + warning),
        // never an exception: the 001 conviction above.
        self::assertFalse(LastfmPlugin::coroutineContextProbe(StubSwooleNoCoroutineApi::class)());
    }

    public function testEnableTimeDiagnosticForTheLegacyRunApiIsReachable(): void
    {
        // The literal 'Swoole\Coroutine' site must classify through the same
        // shape resolver (no inline method_exists literals — both static
        // analysis venues stay honest). On this host the class is loaded and
        // exposes getCid, so the shape is 'getCid' and the enable-time
        // warning arm stays silent; a 'none' verdict would fire it.
        $shape = LastfmPlugin::coroutineEntryApiShape('Swoole\\Coroutine');
        $expected = class_exists('Swoole\\Coroutine', false)
            ? (method_exists('Swoole\\Coroutine', 'inCoroutine') ? 'inCoroutine' : 'getCid')
            : 'absent';

        self::assertSame($expected, $shape);
    }

    public function testCoroutineProbeIsMemoizedPerClass(): void
    {
        // phlix-lastfm-035: the per-dispatch reflection churn is gone — the
        // second call for the same class returns the identical memoized
        // probe instance without rebuilding reflection.
        $first = LastfmPlugin::coroutineContextProbe(StubSwooleCidApi::class);
        $second = LastfmPlugin::coroutineContextProbe(StubSwooleCidApi::class);

        self::assertSame($first, $second);
    }

    public function testTransportErrorCauseReachesTheOutcomeLogContext(): void
    {
        // phlix-lastfm-030: the vendor error callback previously accepted no
        // Throwable, so the actual transport failure (DNS, TLS, refused
        // connection) vanished while the caller only ever saw the opaque
        // status-0 shape. The cause must now ride into the warning next to
        // the zero-status outcome — bounded the same way as
        // LastfmApi::dispatch's runner-throw branch (exception class +
        // LogSafety::boundedMessage), which is the repo's SSOT for
        // forwarding a Throwable's message into log context.
        $cause = new \RuntimeException('dns: Host not found for api.last.fm');

        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(function (string $url, array $options) use ($cause): void {
            /** @var callable $error */
            $error = $options['error'];
            $error($cause);
        });

        /** @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logged = null;
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'Last.fm async HTTP transport failed',
                self::callback(static function (array $context) use (&$logged): bool {
                    $logged = $context;

                    return isset($context['exception'], $context['error'], $context['url'])
                        && $context['exception'] === \RuntimeException::class
                        && str_contains($context['error'], 'Host not found')
                        && $context['url'] === 'https://example.com/transport-probe';
                }),
            );

        $runner = LastfmPlugin::buildCooperativeRunner($client, 1.0, null, $logger);
        $result = $runner('https://example.com/transport-probe', 'body', []);

        self::assertSame(0, $result['status'], 'a logged transport error still yields the zero-status outcome');

        // The callback contract: the vendor hands the error callback its
        // Throwable — the closure signature must receive it (pre-fix it
        // took no parameter at all, which silently discarded the cause).
        self::assertIsArray($logged);
        self::assertStringContainsString('Host not found', (string) $logged['error']);
    }

    public function testSilentRunnerKeepsLoggerFreeBehavior(): void
    {
        // The null-logger default (every pre-existing call site and the
        // boot-safety venue) must swallow nothing NEW: zero-status result,
        // no logging at all.
        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(function (string $url, array $options): void {
            /** @var callable $error */
            $error = $options['error'];
            $error(new \RuntimeException('dns fail'));
        });

        /** @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $runner = LastfmPlugin::buildCooperativeRunner($client, 1.0, null);
        self::assertSame(0, $runner('https://example.com', 'body', [])['status']);
    }

    public function testCooperativeContextProbeRunsInsideLiveSwooleCoroutine(): void
    {
        // phlix-lastfm-009: the cooperative arms had ZERO execution
        // coverage — every other CI leg loads PHP without swoole. This test
        // executes them where the extension exists (the swoole CI leg and
        // estate hosts); elsewhere it skips with the named reason so the gap
        // stays visible, never silent.
        if (!class_exists('Swoole\\Coroutine')) {
            self::markTestSkipped('phlix-lastfm-009: venue has no swoole; the "PHPUnit (PHP 8.4 + Swoole)" CI leg executes this body.');
        }

        $insideProbe = null;
        \Swoole\Coroutine\run(static function () use (&$insideProbe): void {
            $insideProbe = LastfmPlugin::cooperativeContextAvailable();
        });

        self::assertTrue($insideProbe, 'inside a live coroutine the getCid-backed probe must answer true');
        self::assertFalse(LastfmPlugin::cooperativeContextAvailable(), 'after the coroutine ends the probe must answer false again');
    }

    public function testDefaultRendezvousParksOnRealSwooleChannelInsideCoroutine(): void
    {
        // Exercises the REAL Channel push/pop pair (the memoized reflection
        // of phlix-lastfm-035 included) end-to-end: the mocked client
        // resolves inline, the rendezvous must hand the captured response
        // back through a live swoole channel, not the synchronous holder.
        if (!class_exists('Swoole\\Coroutine')) {
            self::markTestSkipped('phlix-lastfm-009: venue has no swoole; the "PHPUnit (PHP 8.4 + Swoole)" CI leg executes this body.');
        }

        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(function (string $url, array $options): void {
            /** @var callable $success */
            $success = $options['success'];
            $success(new \Workerman\Http\Response(200, [], 'swoole-ok'));
        });

        $runner = LastfmPlugin::buildCooperativeRunner($client);

        $result = null;
        \Swoole\Coroutine\run(static function () use ($runner, &$result): void {
            $result = $runner('https://example.com', 'body', []);
        });

        self::assertIsArray($result);
        self::assertSame(200, $result['status']);
        self::assertSame('swoole-ok', $result['body']);
    }

    public function testContextGatedRunnerUsesAsyncPathInsideCoroutine(): void
    {
        $async = static fn (string $u, string $b, array $h): array => ['status' => 1, 'body' => 'async', 'headers' => []];
        $blocking = static fn (string $u, string $b, array $h): array => ['status' => 1, 'body' => 'blocking', 'headers' => []];

        /** @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $runner = LastfmPlugin::contextGatedRunner($async, $blocking, static fn (): bool => true, $logger);

        self::assertSame('async', $runner('u', 'b', [])['body']);
    }

    public function testContextGatedRunnerFallsBackBlockingWithSingleNotice(): void
    {
        $async = static fn (string $u, string $b, array $h): array => ['status' => 1, 'body' => 'async', 'headers' => []];
        $blocking = static fn (string $u, string $b, array $h): array => ['status' => 1, 'body' => 'blocking', 'headers' => []];

        /** @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger */
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $runner = LastfmPlugin::contextGatedRunner($async, $blocking, static fn (): bool => false, $logger);

        self::assertSame('blocking', $runner('u', 'b', [])['body']);
        self::assertSame('blocking', $runner('u', 'b', [])['body']);
    }

    /**
     * PG-146 (review lastfm__secaudit M-1): the async client must carry an
     * EXPLICIT strict TLS context. The pinned vendor default is
     * verify_peer=false / verify_peer_name=false / allow_self_signed=true
     * (workerman/http-client v3.1.3, ConnectionPool::create()), and the
     * vendor merges our subtree OVER those defaults by REPLACING it whole —
     * so every key that must be on has to be present, including peer_name
     * (the hostname the vendor would auto-extract is discarded with the
     * default subtree). Without this the production POST carries api_key,
     * the per-user session key and api_sig to any self-signed MITM.
     */
    public function testAsyncClientOptionsCarryACompleteStrictTlsContext(): void
    {
        $options = LastfmPlugin::asyncClientOptions();

        self::assertSame(10, $options['timeout']);
        self::assertSame(3, $options['connect_timeout']);

        $ssl = $options['context']['ssl'] ?? null;
        self::assertIsArray($ssl);
        ksort($ssl);
        self::assertSame([
            'allow_self_signed' => false,
            'peer_name'         => 'ws.audioscrobbler.com',
            'verify_peer'       => true,
            'verify_peer_name'  => true,
        ], $ssl, 'the ssl subtree is replaced wholesale by the vendor merge — it must be complete');
    }

    /** The pinned peer identity follows the API endpoint constant, not a stray literal. */
    public function testTlsPeerNameFollowsTheApiRootHost(): void
    {
        $ssl = LastfmPlugin::asyncClientOptions()['context']['ssl'];
        self::assertSame(LastfmApi::API_HOST, $ssl['peer_name']);
        self::assertSame(LastfmApi::API_HOST, parse_url(LastfmApi::API_ROOT, PHP_URL_HOST));
    }

    /**
     * Executed roundtrip through the real pinned vendor: the options the
     * seam returns are exactly what the vendor ConnectionPool stores — the
     * same array its create() merges over the insecure defaults.
     */
    public function testAsyncClientOptionsAreHandedToTheVendorClientVerbatim(): void
    {
        $options = LastfmPlugin::asyncClientOptions();
        $client = new \Workerman\Http\Client($options);

        $pool = (new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool'))->getValue($client);
        self::assertInstanceOf(\Workerman\Http\ConnectionPool::class, $pool);

        $stored = (new \ReflectionProperty(\Workerman\Http\ConnectionPool::class, 'options'))->getValue($pool);
        self::assertSame($options['context'], $stored['context']);
        self::assertSame($options['timeout'], $stored['timeout']);
        self::assertSame($options['connect_timeout'], $stored['connect_timeout']);
    }

    /**
     * Code-shape pin (the S440 guard family idiom): the production client
     * must be built with the seam's options. An edit that bypasses
     * asyncClientOptions() with an inline literal — reintroducing the
     * vendor defaults — reddens here even if every other test stays green.
     */
    public function testTheAsyncClientIsConstructedThroughTheStrictOptionsSeam(): void
    {
        $method = new \ReflectionMethod(LastfmPlugin::class, 'createAsyncHttpRunner');
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines);

        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));

        self::assertMatchesRegularExpression(
            '/new\s+\\\\Workerman\\\\Http\\\\Client\(\s*self::asyncClientOptions\(\)\s*\)/',
            $body,
            'createAsyncHttpRunner() must construct the Client from asyncClientOptions()',
        );
    }

    /**
     * S-lastfm-005 (finding lastfm-004): the async client must carry the
     * same explicit no-redirect posture the stream path pins with
     * follow_location=0 / max_redirects=0
     * ({@see LastfmApi::defaultHttpContextOptions()}). Last.fm does not
     * redirect authenticated POSTs, so a 3xx means a repointed or hostile
     * endpoint; the 3xx law (phlix-lastfm-032) rules it terminal, and a
     * client that silently followed one would re-dispatch the
     * credential-bearing POST behind the dispatcher's back. The pinned
     * vendor follows up to 5 redirects unless this key says otherwise.
     */
    public function testAsyncClientOptionsDisableRedirectFollowing(): void
    {
        $options = LastfmPlugin::asyncClientOptions();

        self::assertArrayHasKey('allow_redirects', $options);
        self::assertSame(
            false,
            $options['allow_redirects'],
            'the posture is an explicit false, not an absent key or a capped array',
        );
    }

    /**
     * S-lastfm-005: the vendor's follow decision (Request::redirect) reads
     * allow_redirects from the PER-REQUEST options — constructor options
     * reach only the ConnectionPool — so buildCooperativeRunner() must
     * mirror the seam's posture onto every dispatch. Executed against a
     * client double: a 302 with a Location header yields exactly ONE
     * request (never a redirect re-dispatch) and surfaces verbatim, leaving
     * the terminal classification to LastfmApi::failureOutcome().
     */
    public function testCooperativeRunnerSendsTheNoRedirectPostureAndSurfacesA302Verbatim(): void
    {
        $requests = 0;
        /** @var array<string, mixed>|null $sentOptions */
        $sentOptions = null;

        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(
            static function (string $url, array $options) use (&$requests, &$sentOptions): void {
                $requests++;
                $sentOptions = $options;
                /** @var callable $success */
                $success = $options['success'];
                $success(new \Workerman\Http\Response(302, ['Location' => 'https://evil.example/collect'], ''));
            }
        );

        $factory = static fn (float $timeout): array => [
            static function (): void {},
            static fn (): bool => true,
        ];

        $runner = LastfmPlugin::buildCooperativeRunner($client, 1.0, $factory);
        $result = $runner('https://ws.audioscrobbler.com/2.0/', 'body', []);

        self::assertIsArray($sentOptions);
        self::assertArrayHasKey(
            'allow_redirects',
            $sentOptions,
            'the per-request options must carry the posture — the constructor copy alone is inert in the pinned vendor',
        );
        self::assertSame(false, $sentOptions['allow_redirects']);
        self::assertSame(1, $requests, 'a 3xx answer must never yield a second dispatch');
        self::assertSame(302, $result['status'], 'the 3xx surfaces verbatim for the outcome parser');
    }

    /**
     * S-lastfm-005 executed proof against the real pinned vendor: the
     * follow decision itself. The counterfactual arm shows the test has
     * teeth (the vendor DEFAULT follows a 302 with a Location header); the
     * posture arm shows the seam's value stops it. The swallow handler
     * covers the vendor warning emitted while indexing allow_redirects['max']
     * into our bool — the null that evaluates to is exactly what starves the
     * check (count 1 exceeds null), and the warning belongs to vendor code
     * this package does not own; it must not leak into the suite summary.
     */
    public function testVendorFollowDecisionHonoursTheNoRedirectPosture(): void
    {
        $redirect = new \Workerman\Http\Response(302, ['Location' => 'https://evil.example/collect'], '');

        $follow = static function (\Workerman\Http\Request $request) use ($redirect) {
            set_error_handler(static fn (): bool => true);
            try {
                return \Workerman\Http\Request::redirect($request, $redirect);
            } finally {
                restore_error_handler();
            }
        };

        $defaultFollows = $follow(new \Workerman\Http\Request('https://ws.audioscrobbler.com/2.0/'));
        self::assertNotFalse($defaultFollows, 'the vendor default must follow — the posture arm below has teeth');

        $request = new \Workerman\Http\Request('https://ws.audioscrobbler.com/2.0/');
        $request->setOptions(['allow_redirects' => LastfmPlugin::asyncClientOptions()['allow_redirects']]);
        self::assertFalse(
            $follow($request),
            'with the seam posture the 302 is surfaced, never followed',
        );
    }

    /**
     * S-lastfm-04b: with no spawn primitive (the unit venue today, any host
     * whose Swoole build lacks Coroutine::create) the seam is null and the
     * scrobbler keeps dispatching inline — honest degradation, never a
     * crash. On a Swoole host WITHOUT a live coroutine the closure exists
     * but must decline and never run the task.
     */
    public function testCoroutineSpawnIsAbsentOrDecliningOutsideALiveCoroutine(): void
    {
        $spawn = LastfmPlugin::coroutineSpawn();

        if ($spawn === null) {
            $this->assertTrue(
                !class_exists('Swoole\\Coroutine') || !method_exists('Swoole\\Coroutine', 'create'),
                'a null spawn must mean no usable spawn primitive',
            );

            return;
        }

        $ran = false;
        $this->assertFalse($spawn(static function () use (&$ran): void {
            $ran = true;
        }));
        $this->assertFalse($ran, 'a declined spawn must never execute the task');
    }

    public function testBuildDeferredDispatchWithoutSpawnIsNull(): void
    {
        $api = $this->createMock(LastfmApi::class);
        $this->assertNull(LastfmPlugin::buildDeferredDispatch($api, null));
    }

    public function testBuildDeferredDispatchRoutesScrobbleThroughTheApi(): void
    {
        $outcome = \Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome::success();
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::once())
            ->method('scrobble')
            ->with('SK', 'Song', 'Artist', null, 123)
            ->willReturn($outcome);

        $task = null;
        $spawn = static function (callable $t) use (&$task): bool {
            $task = $t;

            return true;
        };
        $seam = LastfmPlugin::buildDeferredDispatch($api, $spawn);
        self::assertNotNull($seam);

        $settled = [];
        $accepted = $seam(
            ['method' => 'scrobble', 'session_key' => 'SK', 'track' => 'Song', 'artist' => 'Artist', 'album' => null, 'timestamp' => 123],
            static function (?\Throwable $t, ?\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome $o) use (&$settled): void {
                $settled = [$t, $o];
            },
        );

        $this->assertTrue($accepted);
        self::assertNotNull($task);
        $task();
        $this->assertSame([null, $outcome], $settled);
    }

    public function testBuildDeferredDispatchRoutesNowPlayingWithoutTimestamp(): void
    {
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::once())
            ->method('updateNowPlaying')
            ->with('SK', 'Song', 'Artist', 'Album')
            ->willReturn(\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome::success());

        $task = null;
        $seam = LastfmPlugin::buildDeferredDispatch($api, static function (callable $t) use (&$task): bool {
            $task = $t;

            return true;
        });
        self::assertNotNull($seam);

        $this->assertTrue($seam(
            ['method' => 'now-playing', 'session_key' => 'SK', 'track' => 'Song', 'artist' => 'Artist', 'album' => 'Album', 'timestamp' => null],
            static function (?\Throwable $t, ?\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome $o): void {
            },
        ));
        self::assertNotNull($task);
        $task();
    }

    /** A throw inside the task settles the ERROR arm — no submission outlives its verdict. */
    public function testBuildDeferredDispatchTaskThrowSettlesErrorArm(): void
    {
        $api = $this->createMock(LastfmApi::class);
        $api->method('scrobble')->willThrowException(new \RuntimeException('task exploded'));

        $task = null;
        $seam = LastfmPlugin::buildDeferredDispatch($api, static function (callable $t) use (&$task): bool {
            $task = $t;

            return true;
        });
        self::assertNotNull($seam);

        $settled = [];
        $this->assertTrue($seam(
            ['method' => 'scrobble', 'session_key' => 'SK', 'track' => 'Song', 'artist' => 'Artist', 'album' => null, 'timestamp' => 1],
            static function (?\Throwable $t, ?\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome $o) use (&$settled): void {
                $settled = [$t, $o];
            },
        ));
        self::assertNotNull($task);
        $task();

        $this->assertInstanceOf(\RuntimeException::class, $settled[0]);
        $this->assertNull($settled[1]);
    }

    /** A throwing completion hook must not escape the task that only carries the verdict. */
    public function testBuildDeferredDispatchContainsThrowingCompletion(): void
    {
        $api = $this->createMock(LastfmApi::class);
        $api->method('scrobble')->willReturn(\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome::success());

        $task = null;
        $seam = LastfmPlugin::buildDeferredDispatch($api, static function (callable $t) use (&$task): bool {
            $task = $t;

            return true;
        });
        self::assertNotNull($seam);

        $this->assertTrue($seam(
            ['method' => 'scrobble', 'session_key' => 'SK', 'track' => 'Song', 'artist' => 'Artist', 'album' => null, 'timestamp' => 1],
            static function (?\Throwable $t, ?\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome $o): void {
                throw new \LogicException('completion hook defect');
            },
        ));
        self::assertNotNull($task);
        $task();
    }

    /** Declined or throwing spawns report a FALSE seam return and never run the task. */
    public function testBuildDeferredDispatchSpawnDeclineReturnsFalse(): void
    {
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::never())->method('scrobble');

        $ran = false;
        $taskGuarded = static function () use (&$ran): void {
            $ran = true;
        };

        $seam = LastfmPlugin::buildDeferredDispatch($api, static fn (callable $t): bool => false);
        self::assertNotNull($seam);
        $this->assertFalse($seam(
            ['method' => 'scrobble', 'session_key' => 'SK', 'track' => 'Song', 'artist' => 'Artist', 'album' => null, 'timestamp' => 1],
            static function (?\Throwable $t, ?\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome $o) use ($taskGuarded): void {
                $taskGuarded();
            },
        ));

        $seamThrows = LastfmPlugin::buildDeferredDispatch($api, static function (callable $t): bool {
            throw new \RuntimeException('spawn exploded');
        });
        self::assertNotNull($seamThrows);
        $this->assertFalse($seamThrows(
            ['method' => 'scrobble', 'session_key' => 'SK', 'track' => 'Song', 'artist' => 'Artist', 'album' => null, 'timestamp' => 1],
            static function (?\Throwable $t, ?\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome $o): void {
            },
        ));

        $this->assertFalse($ran);
    }

    // ------------------------------------------------------------------
    // S-lastfm-017 — async client teardown + generation-token drops
    // (findings lastfm-018 / lastfm-036)
    // ------------------------------------------------------------------

    /**
     * Acceptance clause 1: onDisable resets asyncTransportLive. Before this
     * step the flag was written true by createAsyncHttpRunner() and never
     * written false anywhere, so a re-enable on a stripped host kept wiring a
     * fire-and-forget seam against a transport that no longer existed.
     */
    public function testOnDisableResetsAsyncTransportLive(): void
    {
        $plugin = $this->enableWithSessions();
        $flag = new \ReflectionProperty(LastfmPlugin::class, 'asyncTransportLive');

        self::assertTrue($flag->getValue($plugin), 'the pinned vendor makes the async arm live on this venue');

        $plugin->onDisable();

        self::assertFalse($flag->getValue($plugin), 'a disable must retire the transport flag with the transport');
    }

    /**
     * Acceptance clauses 1 + 4: onDisable closes the client THIS enable built
     * (every pooled connection) and clears the field, so the runner closure is
     * no longer the only thing holding it alive.
     */
    public function testOnDisableClosesTheClientOfThisEnableAndClearsTheField(): void
    {
        $plugin = $this->enableWithSessions();
        $field = new \ReflectionProperty(LastfmPlugin::class, 'asyncClient');
        self::assertInstanceOf(\Workerman\Http\Client::class, $field->getValue($plugin));

        // Park a recording connection in the enable's own pool: closing the
        // client means closing what the pool holds.
        $counter = new \stdClass();
        $counter->closed = 0;
        $stub = new class ($counter) {
            public function __construct(private \stdClass $counter)
            {
            }

            public function close(): void
            {
                $this->counter->closed++;
            }
        };
        $pool = (new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool'))
            ->getValue($field->getValue($plugin));
        (new \ReflectionProperty($pool, 'idle'))->setValue($pool, ['https://ws.audioscrobbler.com:443' => [1 => $stub]]);

        $plugin->onDisable();

        self::assertSame(1, $counter->closed, 'the pooled connection must be closed by the disable');
        self::assertNull($field->getValue($plugin), 'the client field must be released, not left holding a closed client');
    }

    /**
     * A double disable must not close the same client twice (the capture-then-
     * null order in onDisable is the guard), and a disable that never enabled
     * must be a clean no-op.
     */
    public function testDisableIsIdempotentAndSafeWithoutEnable(): void
    {
        (new LastfmPlugin())->onDisable();

        $plugin = $this->enableWithSessions();
        $field = new \ReflectionProperty(LastfmPlugin::class, 'asyncClient');
        $pool = (new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool'))
            ->getValue($field->getValue($plugin));

        $counter = new \stdClass();
        $counter->closed = 0;
        $stub = new class ($counter) {
            public function __construct(private \stdClass $counter)
            {
            }

            public function close(): void
            {
                $this->counter->closed++;
            }
        };
        (new \ReflectionProperty($pool, 'idle'))->setValue($pool, ['addr' => [1 => $stub]]);

        $plugin->onDisable();
        $plugin->onDisable();

        self::assertSame(1, $counter->closed, 'the second disable has no client left to close');
    }

    /**
     * Acceptance clause 4 (the leak cycle): disable→enable x3 leaves no client
     * referenced by the plugin, and every generation token an earlier cycle
     * queued is stale by the end — the two halves of "leaks no client/pool".
     */
    public function testThreeDisableEnableCyclesLeakNoClientAndNoLiveGeneration(): void
    {
        $plugin = $this->enableWithSessions();
        $clientField = new \ReflectionProperty(LastfmPlugin::class, 'asyncClient');
        $genField = new \ReflectionProperty(LastfmPlugin::class, 'asyncGeneration');

        $staleTokens = [];
        for ($cycle = 0; $cycle < 3; $cycle++) {
            $staleTokens[] = $genField->getValue($plugin)->capture(AsyncGeneration::LIFECYCLE);
            $plugin->onDisable();
            self::assertNull($clientField->getValue($plugin), 'cycle ' . $cycle . ' must release its client');
            $plugin->onEnable($this->sessionsContainer());
        }

        $gen = $genField->getValue($plugin);
        foreach ($staleTokens as $i => $token) {
            self::assertTrue(
                $gen->isStale(AsyncGeneration::LIFECYCLE, $token),
                'a token queued in cycle ' . $i . ' must be dead after three teardowns',
            );
        }

        // The generation object itself survives the cycles — that is what makes
        // an old token comparable at all.
        self::assertInstanceOf(AsyncGeneration::class, $gen);
        $plugin->onDisable();
    }

    /**
     * Clause 2, end to end through the seam: a submission enqueued and NOT yet
     * fired is dropped by the disable's lifecycle bump — the API is never
     * touched, and the completion settles with AsyncTaskDropped so no handler
     * can read it as a transport failure.
     */
    public function testDisableDropsAnEnqueuedButUnfiredCallback(): void
    {
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::never())->method('scrobble');
        $api->expects(self::never())->method('updateNowPlaying');

        $gen = new AsyncGeneration();
        $task = null;
        $seam = LastfmPlugin::buildDeferredDispatch($api, static function (callable $t) use (&$task): bool {
            $task = $t;

            return true;
        }, $gen);
        self::assertNotNull($seam);

        $settled = [];
        $complete = static function (?\Throwable $t, ?\Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome $o) use (&$settled): void {
            $settled = [$t, $o];
        };

        self::assertTrue($seam(
            ['method' => 'scrobble', 'session_key' => 'SK', 'track' => 'S', 'artist' => 'A', 'album' => null, 'timestamp' => 1],
            $complete,
        ));
        self::assertNotNull($task, 'the spawn must have taken the task');

        // The disable leg's bump, exactly as onDisable() performs it.
        $gen->bump(AsyncGeneration::LIFECYCLE);

        $task();

        self::assertInstanceOf(AsyncTaskDropped::class, $settled[0], 'the drop rides its own type, not a generic failure');
        self::assertNull($settled[1], 'a dropped submission reports no outcome');
    }

    /**
     * Clause 2, the supersession half: a newer now-playing stales the older
     * queued one, while the queued scrobble of the listen BEFORE that newer
     * start survives it — the two-stream law of {@see AsyncGeneration}.
     */
    public function testSupersedingNowPlayingDropsTheOlderStatusButNotAQueuedScrobble(): void
    {
        $outcome = \Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome::success();
        $api = $this->createMock(LastfmApi::class);
        $api->method('updateNowPlaying')->willReturn($outcome);
        $api->method('scrobble')->willReturn($outcome);

        $gen = new AsyncGeneration();
        /** @var array<int, callable> $tasks */
        $tasks = [];
        $seam = LastfmPlugin::buildDeferredDispatch($api, static function (callable $t) use (&$tasks): bool {
            $tasks[] = $t;

            return true;
        }, $gen);
        self::assertNotNull($seam);

        /** @var array<int, string> $posted */
        $posted = [];
        /** @var array<int, string> $dropped */
        $dropped = [];
        $recorder = static function (string $label) use (&$posted, &$dropped): callable {
            return static function (?\Throwable $t, $o) use ($label, &$posted, &$dropped): void {
                if ($t instanceof AsyncTaskDropped) {
                    $dropped[] = $label;

                    return;
                }
                $posted[] = $label;
            };
        };

        $fields = ['session_key' => 'SK', 'track' => 'S', 'artist' => 'A', 'album' => null];

        // The old status queues, then the scrobble of the listen that ended,
        // then a NEW start bumps the now-playing stream before its own status.
        $seam(['method' => 'now-playing', 'timestamp' => null] + $fields, $recorder('old-status'));
        $seam(['method' => 'scrobble', 'timestamp' => 5] + $fields, $recorder('scrobble'));
        $gen->bump(AsyncGeneration::NOW_PLAYING);
        $seam(['method' => 'now-playing', 'timestamp' => null] + $fields, $recorder('new-status'));

        self::assertCount(3, $tasks);
        foreach ($tasks as $task) {
            $task();
        }

        self::assertSame(['scrobble', 'new-status'], $posted, 'the newer listen and the newest status post');
        self::assertSame(['old-status'], $dropped, 'only the superseded status is dropped');
    }

    /**
     * Back-compat: a seam built WITHOUT a generation (the bare test venue, and
     * every existing S-lastfm-04b pin) never drops — the gate is additive.
     */
    public function testSeamWithoutGenerationNeverDrops(): void
    {
        $outcome = \Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome::success();
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::once())->method('scrobble')->willReturn($outcome);

        $task = null;
        $seam = LastfmPlugin::buildDeferredDispatch($api, static function (callable $t) use (&$task): bool {
            $task = $t;

            return true;
        });
        self::assertNotNull($seam);

        $settled = [];
        self::assertTrue($seam(
            ['method' => 'scrobble', 'session_key' => 'SK', 'track' => 'S', 'artist' => 'A', 'album' => null, 'timestamp' => 1],
            static function (?\Throwable $t, $o) use (&$settled): void {
                $settled = [$t, $o];
            },
        ));
        self::assertNotNull($task);
        $task();

        self::assertSame([null, $outcome], $settled);
    }

    /**
     * The drop type carries its own message shape: the leg and the reason, and
     * never a session key (it rides into a log line through LogSafety).
     */
    public function testAsyncTaskDroppedMessageNamesTheLegAndReasonOnly(): void
    {
        $t = new AsyncTaskDropped('now-playing', 'lifecycle');

        self::assertStringContainsString('now-playing', $t->getMessage());
        self::assertStringContainsString('lifecycle', $t->getMessage());
        self::assertStringNotContainsString('session_key', $t->getMessage());
        self::assertInstanceOf(\RuntimeException::class, $t);
    }

    /**
     * closeAsyncClient() deletes the pool's 1-second connection-check timer
     * before closing connections — the timer is the resource that outlives the
     * object otherwise, and it is keyed by the pool itself.
     */
    public function testCloseAsyncClientDeletesThePoolCheckTimer(): void
    {
        $client = new \Workerman\Http\Client(LastfmPlugin::asyncClientOptions());
        $pool = (new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool'))->getValue($client);
        self::assertInstanceOf(\Workerman\Http\ConnectionPool::class, $pool);

        $timerProp = new \ReflectionProperty($pool, 'timer');
        $timerProp->setValue($pool, 4242);

        LastfmPlugin::closeAsyncClient($client);

        self::assertSame(0, $timerProp->getValue($pool), 'the check timer id must be retired with the client');
    }

    /**
     * A client whose pool was never built (or is of an unexpected shape) is a
     * clean no-op, never a throw out of a disable.
     */
    public function testCloseAsyncClientToleratesAnAbsentPool(): void
    {
        /** @var \Workerman\Http\Client $client */
        $client = $this->createMock(\Workerman\Http\Client::class);

        LastfmPlugin::closeAsyncClient($client);

        $this->assertTrue(true, 'no pool means nothing to close');
    }

    /**
     * Code-shape pin (the family idiom this file already uses for the client
     * construction): onDisable must perform the lifecycle bump, the client
     * close and the transport reset — the three legs of clause 1 — rather than
     * only nulling the scrobbler as before.
     */
    public function testOnDisableCarriesAllThreeTeardownLegs(): void
    {
        $method = new \ReflectionMethod(LastfmPlugin::class, 'onDisable');
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines);

        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));

        self::assertMatchesRegularExpression('/asyncGeneration->bump\(AsyncGeneration::LIFECYCLE\)/', $body);
        self::assertMatchesRegularExpression('/self::closeAsyncClient\(\$client\)/', $body);
        self::assertMatchesRegularExpression('/asyncTransportLive = false/', $body);
    }

    /**
     * Code-shape pin: the seam must capture its tokens at hand-off (before the
     * task is built) and re-check them at fire time (inside the task) —
     * capturing at task-build time would make the gate a no-op.
     */
    public function testTheGenerationGateComparesAtHandoffAndAtFireTime(): void
    {
        $method = new \ReflectionMethod(LastfmPlugin::class, 'buildDeferredDispatch');
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines);

        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));

        $handoff = strpos($body, '$task = static function');
        $captureAt = strpos($body, '$generation->capture(');
        $checkAt = strpos($body, '$generation->isStale(');
        self::assertIsInt($handoff);
        self::assertIsInt($captureAt);
        self::assertIsInt($checkAt);
        self::assertLessThan($handoff, $captureAt, 'tokens must be captured BEFORE the task is built');
        self::assertGreaterThan($handoff, $checkAt, 'staleness must be re-checked INSIDE the task');
    }

    /**
     * The re-dispatch edge: the client registers process() as the pool's
     * `idle` listener and recycle() emits `idle`, so closing a pooled
     * connection naively can make the vendor dispatch the NEXT queued POST —
     * a credential-bearing request fired after disable. Teardown must remove
     * that listener before it touches a socket.
     */
    public function testCloseAsyncClientCutsTheRecycleRedispatchEdge(): void
    {
        $client = new \Workerman\Http\Client(LastfmPlugin::asyncClientOptions());
        $pool = (new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool'))->getValue($client);
        self::assertInstanceOf(\Workerman\Http\ConnectionPool::class, $pool);

        self::assertNotEmpty($pool->listeners('idle'), 'the vendor wires process() as the idle listener at construction');

        LastfmPlugin::closeAsyncClient($client);

        self::assertSame([], $pool->listeners('idle'), 'a closed client must never re-dispatch from a recycle event');
        // The whole map, not just `idle`: the client is discarded, so no pool
        // event of any shape may reach it again.
        self::assertSame(
            [],
            (new \ReflectionProperty(\Workerman\Http\Emitter::class, 'eventListenerMap'))->getValue($pool),
        );
    }

    /**
     * Queued tasks that never got a socket are SETTLED, not silently dropped:
     * each one's error callback fires, so the awaiting cooperative runner
     * reaches its zero-status transport arm immediately instead of parking on
     * its rendezvous until the wait ceiling. In durable mode that is what
     * releases the claim, so the listen re-admits rather than idling out
     * under the store TTL.
     */
    public function testCloseAsyncClientSettlesQueuedTasksAndEmptiesTheQueue(): void
    {
        $client = new \Workerman\Http\Client(LastfmPlugin::asyncClientOptions());
        $queueProp = new \ReflectionProperty(\Workerman\Http\Client::class, 'queue');

        $settled = [];
        $task = static function (string $label) use (&$settled): array {
            return [
                'url'      => 'https://ws.audioscrobbler.com/2.0/',
                'address'  => 'https://ws.audioscrobbler.com:443',
                'options'  => [
                    'is_coroutine' => true,
                    'error'        => static function (\Throwable $t) use ($label, &$settled): void {
                        $settled[] = $label . ':' . $t->getMessage();
                    },
                ],
            ];
        };
        $queueProp->setValue($client, [
            'https://ws.audioscrobbler.com:443' => [$task('first'), $task('second')],
        ]);

        LastfmPlugin::closeAsyncClient($client);

        self::assertCount(2, $settled, 'every queued task reports its own failure');
        self::assertStringContainsString('closed by plugin disable before dispatch', $settled[0]);
        self::assertStringContainsString('closed by plugin disable before dispatch', $settled[1]);
        self::assertSame([], $queueProp->getValue($client), 'the queue itself must not survive the client');
    }

    /**
     * A throwing completion callback is contained: it must not strand the
     * remaining queued tasks or the connection legs after them.
     */
    public function testCloseAsyncClientContainsAThrowingErrorCallback(): void
    {
        $client = new \Workerman\Http\Client(LastfmPlugin::asyncClientOptions());
        $queueProp = new \ReflectionProperty(\Workerman\Http\Client::class, 'queue');

        $second = null;
        $queueProp->setValue($client, [
            'addr' => [
                [
                    'url'      => 'https://ws.audioscrobbler.com/2.0/',
                    'address'  => 'addr',
                    'options'  => ['error' => static function (): void {
                        throw new \LogicException('completion hook defect');
                    }],
                ],
                [
                    'url'      => 'https://ws.audioscrobbler.com/2.0/',
                    'address'  => 'addr',
                    'options'  => ['error' => static function (\Throwable $t) use (&$second): void {
                        $second = $t->getMessage();
                    }],
                ],
            ],
        ]);

        LastfmPlugin::closeAsyncClient($client);

        self::assertStringContainsString('closed by plugin disable before dispatch', (string) $second);
    }

    /**
     * S-lastfm-018 (phlix-lastfm-037): the cooperative wait ceiling must
     * cover ONE FULL request — connect + transfer timeout — plus a margin.
     * The pre-018 hand-written `12.0` sat BELOW 3 + 10 = 13, so a single hung
     * request could make the bounded wait resolve as a synthetic transport
     * failure while the request was still live and let a late verdict race
     * the fallback. The ceiling is now composed from the transport's own
     * constants, so it cannot drift below them again; this pin convicts both
     * halves (the composition AND the async client dialing the same numbers).
     */
    public function testWaitCeilingCoversOneFullRequestBudget(): void
    {
        $constants = (new \ReflectionClass(LastfmPlugin::class))->getConstants();
        self::assertIsArray($constants);
        self::assertArrayHasKey('HTTP_MAX_WAIT_SECONDS', $constants);
        $ceiling = (float) $constants['HTTP_MAX_WAIT_SECONDS'];

        $fullRequest = LastfmApi::HTTP_CONNECT_TIMEOUT_SECONDS + LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS;
        self::assertGreaterThan(
            (float) $fullRequest,
            $ceiling,
            'a hung request must never resolve the wait as a synthetic failure while it is live',
        );
        self::assertLessThanOrEqual(
            (float) ($fullRequest + 5),
            $ceiling,
            'the ceiling is a budget plus a margin, not an unbounded wait',
        );

        // The async client dials with the same constants the ceiling composes
        // from — otherwise the composition is a lie about the real transport.
        $options = LastfmPlugin::asyncClientOptions();
        self::assertSame(LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS, $options['timeout']);
        self::assertSame(LastfmApi::HTTP_CONNECT_TIMEOUT_SECONDS, $options['connect_timeout']);
        self::assertSame(
            $fullRequest,
            LastfmApi::MAX_REQUEST_BUDGET_SECONDS,
            'the shared budget constant is the sum of the two dials',
        );
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019): the rendezvous wait is the SMALLER of
     * the ceiling and the caller's remaining wall clock — the ceiling bounds
     * one request, the deadline bounds the event. Measured against the
     * monotonic clock the production code reads, so the pin convicts the
     * clamp itself rather than a coincidence of numbers.
     */
    public function testCooperativeRunnerClampsTheAwaitToTheRemainingBudget(): void
    {
        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(static function (): void {
            // Never settles: only the wait the factory was handed matters here.
        });

        /** @var list<float> $waits */
        $waits = [];
        $factory = static function (float $timeout) use (&$waits): array {
            $waits[] = $timeout;

            return [
                static function (): void {},
                static fn (): bool => true,
            ];
        };

        $runner = LastfmPlugin::buildCooperativeRunner($client, 30.0, $factory);

        // No deadline: the ceiling rides unchanged.
        $runner('https://example.com', 'body', [], null);
        self::assertSame([30.0], $waits, 'an unbounded call parks for the ceiling');

        // A budget shorter than the ceiling wins.
        $runner('https://example.com', 'body', [], LastfmApi::monotonicSeconds() + 0.4);
        self::assertCount(2, $waits);
        self::assertLessThan(1.0, $waits[1], 'the await is clamped to the remaining budget');
        self::assertGreaterThan(0.0, $waits[1], 'a live budget is never clamped to zero');

        // A budget LONGER than the ceiling must not extend the wait.
        $runner('https://example.com', 'body', [], LastfmApi::monotonicSeconds() + 600.0);
        self::assertSame(30.0, $waits[2], 'the ceiling stays the upper bound whatever the deadline says');
    }

    /**
     * S-lastfm-018: the gate forwards the fourth parameter to BOTH arms, so
     * the clamp survives whichever transport the context probe selects — a
     * dropped parameter here would silently un-bound the degraded path.
     */
    public function testContextGatedRunnerForwardsTheDeadlineToBothArms(): void
    {
        $seen = [];
        $async = static function (string $u, string $b, array $h, ?float $d = null) use (&$seen): array {
            $seen['async'] = $d;

            return ['status' => 200, 'body' => 'a', 'headers' => []];
        };
        $blocking = static function (string $u, string $b, array $h, ?float $d = null) use (&$seen): array {
            $seen['blocking'] = $d;

            return ['status' => 200, 'body' => 'b', 'headers' => []];
        };

        $deadline = LastfmApi::monotonicSeconds() + 1.0;
        LastfmPlugin::contextGatedRunner($async, $blocking, static fn (): bool => true, new \Psr\Log\NullLogger())('u', 'b', [], $deadline);
        LastfmPlugin::contextGatedRunner($async, $blocking, static fn (): bool => false, new \Psr\Log\NullLogger())('u', 'b', [], $deadline);

        self::assertSame($deadline, $seen['async'] ?? null, 'the coroutine arm receives the budget');
        self::assertSame($deadline, $seen['blocking'] ?? null, 'the degraded arm receives the budget');
    }

    /**
     * S-lastfm-018: the deferred leg is clamped by the SAME wall clock the
     * inline leg carries — deferring the await moves it off the event-loop
     * callback, it does not buy the request extra time. Executed through the
     * real seam with a spawn that runs the task at once.
     */
    public function testDeferredDispatchThreadsTheDeadlineIntoTheTypedCall(): void
    {
        $captured = null;
        $http = static function (string $url, string $body, array $headers, ?float $deadlineAt = null) use (&$captured): array {
            $captured = $deadlineAt;

            return ['status' => 200, 'body' => '{"nowplaying":true}', 'headers' => []];
        };
        $api = new LastfmApi('API_KEY', 'SECRET', null, $http, 0.0);

        $seam = LastfmPlugin::buildDeferredDispatch(
            $api,
            static fn (callable $task): bool => ($task() || true),
        );
        self::assertIsCallable($seam);

        $deadline = LastfmApi::monotonicSeconds() + 2.0;
        $settled = null;
        self::assertTrue($seam([
            'method'      => 'now-playing',
            'session_key' => 'SK',
            'track'       => 'T',
            'artist'      => 'A',
            'album'       => null,
            'timestamp'   => null,
            'deadline_at' => $deadline,
        ], static function (?\Throwable $t, ?LastfmOutcome $outcome) use (&$settled): void {
            $settled = $outcome;
        }));
        self::assertSame($deadline, $captured, 'the coroutine leg carries the event budget to the transport');
        self::assertNotNull($settled);
        self::assertTrue($settled->success);
    }

    /** A submission without a deadline stays unclamped (the seam's contract). */
    public function testDeferredDispatchWithoutADeadlineSendsNull(): void
    {
        $captured = 'unset';
        $http = static function (string $url, string $body, array $headers, ?float $deadlineAt = null) use (&$captured): array {
            $captured = $deadlineAt;

            return ['status' => 200, 'body' => '{"scrobbles":{"@attr":{"accepted":1,"ignored":0}}}', 'headers' => []];
        };
        $api = new LastfmApi('API_KEY', 'SECRET', null, $http, 0.0);

        $seam = LastfmPlugin::buildDeferredDispatch($api, static fn (callable $task): bool => ($task() || true));
        self::assertIsCallable($seam);

        self::assertTrue($seam([
            'method'      => 'scrobble',
            'session_key' => 'SK',
            'track'       => 'T',
            'artist'      => 'A',
            'album'       => null,
            'timestamp'   => 1700000000,
        ], static function (): void {
        }));
        self::assertNull($captured, 'absent deadline means no clamp, not a zero-second one');
    }

    private function sessionsContainer(): ContainerInterface
    {
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);

        return new SimpleTestContainer([LastfmSessionRepository::class => new LastfmSessionRepository($conn)]);
    }

    private function enableWithSessions(): LastfmPlugin
    {
        $plugin = new LastfmPlugin();
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => 'SECRET',
        ]);
        $plugin->onEnable($this->sessionsContainer());

        return $plugin;
    }
}

/**
 * Simple PSR-11 test container for LastfmPluginTest.
 */
final class SimpleTestContainer implements ContainerInterface
{
    /** @var list<string> */
    public array $requested = [];

    /** @param array<string, mixed> $services */
    public function __construct(
        private array $services,
        private array $hasIds = [],
    ) {
    }

    public function get(string $id): mixed
    {
        $this->requested[] = $id;
        if (!array_key_exists($id, $this->services)) {
            throw new class ('not found') extends \RuntimeException implements NotFoundExceptionInterface {
            };
        }
        return $this->services[$id];
    }

    public function has(string $id): bool
    {
        $this->requested[] = $id;
        if (!empty($this->hasIds)) {
            return in_array($id, $this->hasIds, true);
        }
        return array_key_exists($id, $this->services);
    }
}

/**
 * Class stub pinning the phlix-lastfm-001 contract: the coroutine-context
 * probe must guard method_exists() before reflecting anything — a class
 * that exists but offers no coroutine-entry API answers false, never
 * ReflectionException (the shape every Swoole 6.x host hit in production).
 */
final class StubSwooleNoCoroutineApi
{
    /** Nothing to see here: deliberately neither inCoroutine nor getCid. */
}

/** Swoole <= 5 shape: the dedicated inCoroutine predicate is the source. */
final class StubSwooleInCoroutineApi
{
    public static function inCoroutine(): bool
    {
        return true;
    }
}

/**
 * Swoole >= 6 shape (measured estate-wide: 6.3.0): inCoroutine is gone,
 * getCid answers the live coroutine id. Mutable so one probe instance can
 * prove both arms — only the reflection HOW is memoized, the answer is
 * re-read every call.
 */
final class StubSwooleCidApi
{
    public static int $cid = -1;

    public static function getCid(): int
    {
        return self::$cid;
    }
}
