<?php

/**
 * Unit::LastfmBootSafetyTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionObject;

/**
 * Boot-safety consequence tests (the item-5c3 landmine).
 *
 * These assert the CONSEQUENCES of the onEnable/deferred-schema split:
 *  - onEnable() runs NO migrations and issues ZERO DB queries at boot.
 *  - the schema-ensure runs lazily on FIRST event and is idempotent
 *    (fires at most once across many events).
 *  - a scrobble drives the async workerman/http-client via the canonical
 *    cooperative-wait runner (not a blocking runner).
 *
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin::class)]
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmBootSafetyTest extends TestCase
{
    /**
     * onEnable() must NOT touch the migration runner and must NOT query the
     * database. If a future edit moves migrations back into onEnable, the
     * container will be asked for LastfmMigrationRunner and/or the session
     * connection will be queried — both are asserted here.
     */
    public function testOnEnableRunsNoMigrationsAndZeroDbIo(): void
    {
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        // Boot must issue ZERO DB queries.
        $conn->expects(self::never())->method('query');

        $sessions = new LastfmSessionRepository($conn);
        $container = new RecordingContainer([
            LastfmSessionRepository::class => $sessions,
        ]);

        $plugin = new LastfmPlugin();
        $plugin->configure([
            'enabled'       => true,
            'api_key'       => 'API_KEY',
            'shared_secret' => 'SECRET',
        ]);
        $plugin->onEnable($container);

        // The migration runner must never be requested from the container
        // during boot — migrations are now deferred to first event.
        self::assertNotContains(
            LastfmMigrationRunner::class,
            $container->requested,
            'onEnable() must not resolve the migration runner (no boot migrations)',
        );

        // Sanity: onEnable DID wire the scrobbler (so subscribedEvents works).
        self::assertNotEmpty($plugin->subscribedEvents());
    }

    /**
     * The deferred schema-ensure hook must fire lazily on the FIRST event,
     * and be idempotent: exactly one invocation across many events.
     */
    public function testSchemaEnsureRunsOnceAcrossManyEvents(): void
    {
        $calls = 0;
        $ensure = static function () use (&$calls): void {
            $calls++;
        };

        /** @var LastfmApi&\PHPUnit\Framework\MockObject\MockObject $api */
        $api = $this->createMock(LastfmApi::class);
        /** @var LastfmSessionRepository&\PHPUnit\Framework\MockObject\MockObject $sessions */
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->method('findByUserId')->willReturn(null);

        $scrobbler = new LastfmScrobbler(
            $api,
            $sessions,
            static fn (string $_id): ?array => null,
            null,
            $ensure,
        );

        // Before any event the hook has NOT run (deferred, not at construct).
        self::assertSame(0, $calls, 'schema-ensure must not run at construct/boot');

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', 1_000_000_000, false));
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u2', 'm2', 'd', 0));

        self::assertSame(1, $calls, 'schema-ensure must run exactly once (idempotent guard)');
    }

    /**
     * A scrobble drives the async workerman/http-client through the
     * cooperative-wait runner: the request fires with success/error
     * callbacks and the runner returns the response the client delivered.
     */
    public function testCooperativeRunnerDrivesAsyncClient(): void
    {
        $captured = ['method' => null, 'url' => null, 'data' => null];

        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->expects(self::once())
            ->method('request')
            ->willReturnCallback(function (string $url, array $options) use (&$captured) {
                $captured['method'] = $options['method'] ?? null;
                $captured['url']    = $url;
                $captured['data']   = $options['data'] ?? null;
                // Simulate the event loop delivering a successful response.
                ($options['success'])(new \Workerman\Http\Response(200, [], '{"status":"ok"}'));
                return null;
            });

        $runner = LastfmPlugin::buildCooperativeRunner($client);
        $result = $runner(
            LastfmApi::API_ROOT,
            'method=track.scrobble&artist=A&track=T',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
        );

        self::assertSame('POST', $captured['method'], 'runner must POST via the async client');
        self::assertSame(LastfmApi::API_ROOT, $captured['url']);
        self::assertSame('method=track.scrobble&artist=A&track=T', $captured['data']);
        self::assertSame(200, $result['status']);
        self::assertSame('{"status":"ok"}', $result['body']);
    }

    /**
     * The cooperative runner surfaces transport errors as a zero-status
     * result (never throws), so LastfmApi treats them like a network fail.
     */
    public function testCooperativeRunnerSurfacesErrorAsZeroStatus(): void
    {
        /** @var \Workerman\Http\Client&\PHPUnit\Framework\MockObject\MockObject $client */
        $client = $this->createMock(\Workerman\Http\Client::class);
        $client->method('request')->willReturnCallback(function (string $url, array $options) {
            ($options['error'])(new \RuntimeException('dns fail'));
            return null;
        });

        $runner = LastfmPlugin::buildCooperativeRunner($client);
        $result = $runner(LastfmApi::API_ROOT, 'body', []);

        self::assertSame(0, $result['status']);
        self::assertSame('', $result['body']);
    }

    /**
     * Manifest pin (phlix-lastfm-006 / S-lastfm-14): workerman/http-client is
     * a runtime require, NOT a dev-only nicety. Hosts install plugins with
     * `composer install --no-dev`, so while the package sat in require-dev
     * (or merely suggest) every production deploy fell to the blocking stream
     * fallback — the cooperative path was reached only by the undeclared
     * coincidence of the server root carrying the package itself. If the
     * dependency ever slides back out of `require`, this pin reddens before
     * a human has to re-read a docblock.
     */
    public function testAsyncHttpTransportIsARuntimeRequire(): void
    {
        $manifestPath = dirname(__DIR__, 2) . '/composer.json';
        self::assertFileExists($manifestPath);

        /** @var array{require?: array<string, string>, require-dev?: array<string, string>, suggest?: array<string, string>} $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey(
            'workerman/http-client',
            $manifest['require'] ?? [],
            'workerman/http-client must sit in require: a --no-dev host install must still get the async transport',
        );
        self::assertNotSame('', $manifest['require']['workerman/http-client'] ?? '');

        self::assertArrayNotHasKey(
            'workerman/http-client',
            $manifest['require-dev'] ?? [],
            'a duplicate require-dev declaration cannot rescue the --no-dev install and only invites drift',
        );

        // The suggest block was removed (phlix-lastfm-041 / S-lastfm-026):
        // suggesting a package the manifest already hard-requires is
        // contradictory orientation — a consumer cannot opt into what
        // install already gives it. The require pin above is the whole
        // declaration.
        self::assertArrayNotHasKey(
            'workerman/http-client',
            $manifest['suggest'] ?? [],
            'a hard-required package must not also sit in suggest',
        );
    }

    /**
     * README/Troubleshooting pin #1 (S-lastfm-15): the config-incomplete
     * silent-disable must log EXACTLY the line the README quotes — one
     * debug-level bail, nothing else — and must resolve nothing from the
     * container (the bail precedes every resolution, so a host with a broken
     * config still boots clean).
     *
     * @param array<string, mixed> $settings
     */
    #[DataProvider('unusableConfigSettings')]
    public function testUnusableConfigBailsWithTheDocumentedDebugLine(array $settings): void
    {
        $records = [];
        $logger = self::recordingLogger($records);
        $container = new RecordingContainer([]);

        $plugin = new LastfmPlugin(null, $logger);
        $plugin->configure($settings);
        $plugin->onEnable($container);

        self::assertSame(
            [['level' => 'debug', 'message' => 'Last.fm plugin not enabled: config incomplete or disabled']],
            array_map(
                static fn (array $r): array => ['level' => $r['level'], 'message' => $r['message']],
                $records,
            ),
            'the config bail must log exactly the README-quoted debug line, at debug, and nothing more',
        );
        self::assertSame(
            [],
            $container->requested,
            'the config bail precedes every container resolution (zero wiring attempted)',
        );
        self::assertSame([], $plugin->subscribedEvents(), 'a bailed enable subscribes nothing');
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unusableConfigSettings(): array
    {
        return [
            'master switch off'   => [['enabled' => false, 'api_key' => 'K', 'shared_secret' => 'S']],
            'empty api_key'       => [['enabled' => true, 'api_key' => '', 'shared_secret' => 'S']],
            'empty shared_secret' => [['enabled' => true, 'api_key' => 'K', 'shared_secret' => '']],
        ];
    }

    /**
     * README/Troubleshooting pin #2 (S-lastfm-15): with a usable config but
     * no LastfmSessionRepository binding, onEnable must emit the documented
     * debug lookup-failure followed by the warning the README quotes — at
     * WARNING level (it is a host-side wiring fault, not operator noise), and
     * again subscribe nothing.
     */
    public function testMissingSessionBindingBailsWithTheDocumentedWarning(): void
    {
        $records = [];
        $logger = self::recordingLogger($records);
        // Deliberately empty: container->get(LastfmSessionRepository) throws.
        $container = new RecordingContainer([]);

        $plugin = new LastfmPlugin(null, $logger);
        $plugin->configure(['enabled' => true, 'api_key' => 'K', 'shared_secret' => 'S']);
        $plugin->onEnable($container);

        self::assertContains(
            LastfmSessionRepository::class,
            $container->requested,
            'the binding bail path must have actually probed the container for the session repository',
        );

        $levels = array_column($records, 'level');
        self::assertSame(['debug', 'warning'], $levels, 'lookup failure is debug-breadcrumb, the bail itself is a warning');

        self::assertSame('Last.fm session repository lookup failed', $records[0]['message']);
        self::assertArrayHasKey(
            'error',
            $records[0]['context'],
            'the lookup breadcrumb must carry the underlying container error',
        );

        self::assertSame(
            'Last.fm plugin not enabled: session storage unavailable (no LastfmSessionRepository binding) — scrobbling stays off until the host provides it',
            $records[1]['message'],
            'the README quotes this sentence verbatim; do not reword it here without rewording it there',
        );
        self::assertSame([], $plugin->subscribedEvents(), 'a bailed enable subscribes nothing');
    }

    /**
     * README/src drift guard (S-lastfm-15 acceptance): every backtick-quoted
     * "Last.fm ..." log message in the README's Troubleshooting map must
     * exist verbatim somewhere under src/. The README's whole point is to
     * name each silent-disable state by its EXACT line — a reworded log call
     * would turn the map into a lie, and this test reddens first.
     */
    public function testTroubleshootingMapQuotesOnlyMessagesThatExistInSrc(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');

        $start = strpos($readme, '## Troubleshooting');
        self::assertNotFalse($start, 'README must carry the Troubleshooting section');
        $end = strpos($readme, "\n## ", $start + 1);
        self::assertNotFalse($end, 'the Troubleshooting section must be followed by another H2');
        $section = substr($readme, $start, $end - $start);

        preg_match_all('/`([^`]+)`/', $section, $matches);
        $quoted = array_values(array_filter(
            $matches[1],
            static fn (string $s): bool => str_starts_with($s, 'Last.fm '),
        ));

        self::assertGreaterThanOrEqual(
            8,
            count($quoted),
            'the map must quote every silent-disable line (this guard under-fires if the section shrinks)',
        );

        $srcRoot = dirname(__DIR__, 2) . '/src';
        $src = '';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $src .= (string) file_get_contents($file->getPathname());
            }
        }

        foreach ($quoted as $message) {
            self::assertStringContainsString(
                $message,
                $src,
                "README Troubleshooting quotes a log line that src/ never emits: {$message}",
            );
        }
    }

    /**
     * Level-capturing PSR-3 logger: records every message at debug, info,
     * warning and error with its level name, so the pins above can assert
     * BOTH the wording and the loudness the README documents (a bail moved
     * from warning to info would silence the operator's alarm).
     *
     * @param array<int, array{level: string, message: string, context: array<string, mixed>}> $records
     */
    private static function recordingLogger(array &$records): NullLogger
    {
        return new class ($records) extends NullLogger {
            /** @var array<int, array{level: string, message: string, context: array<string, mixed>}> */
            private array $recordsRef;

            public function __construct(array &$recordsRef)
            {
                $this->recordsRef = &$recordsRef;
            }

            public function debug($message, array $context = []): void
            {
                $this->recordsRef[] = ['level' => 'debug', 'message' => (string) $message, 'context' => $context];
            }

            public function info($message, array $context = []): void
            {
                $this->recordsRef[] = ['level' => 'info', 'message' => (string) $message, 'context' => $context];
            }

            public function warning($message, array $context = []): void
            {
                $this->recordsRef[] = ['level' => 'warning', 'message' => (string) $message, 'context' => $context];
            }

            public function error($message, array $context = []): void
            {
                $this->recordsRef[] = ['level' => 'error', 'message' => (string) $message, 'context' => $context];
            }
        };
    }
}

/**
 * Minimal PSR-11 container that records every id it is asked for, so tests
 * can assert which services onEnable resolves (and, crucially, which it
 * does NOT).
 */
final class RecordingContainer implements ContainerInterface
{
    /** @var list<string> */
    public array $requested = [];

    /** @param array<string, mixed> $services */
    public function __construct(private array $services)
    {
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
        return array_key_exists($id, $this->services);
    }
}
