<?php

/**
 * Unit::LastfmPluginCipherWiringTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Phlix\Shared\Security\TokenCipherInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\AbstractLogger;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\MySQL\Connection;

/**
 * PLATE2-LASTFM-CIPHER — the host cipher wiring at the plugin's bootstrap
 * seam. S-lastfm-18 landed the repository-side leg (the optional
 * TokenCipherInterface ctor); this suite pins the plugin-side half: when the
 * host process carries cipher key material, {@see LastfmPlugin} must resolve
 * the session repository WITH a live cipher, and when it does not, the
 * resolution must stay byte-identically cipher-less.
 *
 * Key material is read from the SAME environment variable the server's own
 * cipher delegation uses (phlix-server 65c17f7e6-era Trakt delegation:
 * `config/scrobblers/trakt.php` line 67 seeds `token_encryption_key` from
 * `TRAKT_TOKEN_ENCRYPTION_KEY`, `src/Server/Core/Application.php` lines
 * 5805-5806 normalise it to `?string`, and `src/Server/Http/Controllers/
 * TraktOAuthController.php` lines 153-160 build the cipher through
 * `SodiumTokenCipher::fromConfig($key, null, $authLogger)` only when that
 * normalised key is non-null AND the shared class exists). The plugin runs
 * inside the server host process, so the same environment is present at its
 * runtime; mirroring the env half of that seam exactly is the deliberate
 * subset — the file-config half is host-internal (the plugin never parses
 * `config/scrobblers/trakt.php`), and an un-wired cipher must degrade to the
 * byte-identical legacy behavior, never to a boot crash.
 *
 * Red-first laws pinned here:
 *  1. KEY PRESENT ⇒ the resolved repository carries a live
 *     {@see TokenCipherInterface} (reflection proof) bound to the container's
 *     own Connection — and every accepted key form (64-hex, base64, raw
 *     32-byte) wires identically, matching the shared SSOT's fromConfig
 *     vocabulary.
 *  2. NO KEY ⇒ the container's resolved instance is returned by IDENTITY —
 *     no rewrap, no Connection probe, no extra container traffic: the
 *     cipher-less path is unchanged, statement for statement.
 *  3. KEY PRESENT, NO CONNECTION BINDING ⇒ fail-closed back to the legacy
 *     instance with one debug breadcrumb — boot never crashes over cipher
 *     wiring.
 *  4. UNUSABLE KEY (fromConfig refuses) ⇒ same legacy instance, and the
 *     Connection probe is never even attempted.
 *  5. The env var name is the pinned literal 'TRAKT_TOKEN_ENCRYPTION_KEY'
 *     (the server's variable — shared key material, not a private fork).
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmPlugin::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmPluginCipherWiringTest extends TestCase
{
    /**
     * @var string|false|null Saved value of the key env around each test
     *                        (false = genuinely unset in the parent env).
     */
    private string|false|null $savedKeyEnv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedKeyEnv = getenv(LastfmPlugin::CIPHER_KEY_ENV);
    }

    protected function tearDown(): void
    {
        if ($this->savedKeyEnv === false) {
            putenv(LastfmPlugin::CIPHER_KEY_ENV);
        } elseif ($this->savedKeyEnv === null) {
            // setUp never ran (or was skipped): never touch the env blindly.
            parent::tearDown();
            return;
        } else {
            putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . $this->savedKeyEnv);
        }
        parent::tearDown();
    }

    /**
     * Law 1: with key material present the resolved repository must hold a
     * live cipher built from it — on the container's own Connection, so the
     * rebind swaps the storage leg and nothing else.
     *
     * @return void
     */
    #[DataProvider('acceptedKeyForms')]
    public function testKeyMaterialInEnvironmentWiresTheCipherIntoTheResolvedRepository(string $keyEnvValue): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . $keyEnvValue);

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessions($container, $logger);

        self::assertInstanceOf(LastfmSessionRepository::class, $resolved);
        self::assertNotSame($legacy, $resolved, 'a keyed host must rewire the session storage — the plaintext autowire cannot be the final instance');

        $cipher = (new ReflectionProperty(LastfmSessionRepository::class, 'cipher'))->getValue($resolved);
        self::assertInstanceOf(TokenCipherInterface::class, $cipher, 'the resolved repository must carry the shared cipher the key material built');

        $db = (new ReflectionProperty(LastfmSessionRepository::class, 'db'))->getValue($resolved);
        self::assertSame($connection, $db, 'the rewire must bind the container-issued Connection — cipher wiring swaps the crypto leg, never the storage handle');

        $roundTripped = $cipher->decrypt($cipher->encrypt('wiring-probe'));
        self::assertSame('wiring-probe', $roundTripped, 'the wired cipher must actually open its own envelopes under this key form');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function acceptedKeyForms(): array
    {
        return [
            '64-char hex' => [str_repeat('1', 64)],
            'base64 of 32 bytes' => [base64_encode(str_repeat("\x01", 32))],
            'raw 32-byte binary' => [str_repeat("\x01", 32)],
        ];
    }

    /**
     * Law 5: the pinned literal — this is the SERVER's cipher variable, and
     * the register records that sharing it (not inventing a lastfm-private
     * one) is the deliberate owner-proven posture.
     */
    public function testKeyMaterialEnvironmentVariableIsTheServerDelegationLiteral(): void
    {
        self::assertSame('TRAKT_TOKEN_ENCRYPTION_KEY', LastfmPlugin::CIPHER_KEY_ENV);
    }

    /**
     * Law 2: absent key material — the exact container instance comes back,
     * nothing else is requested, zero new log lines. Byte-identical legacy.
     */
    public function testAbsentKeyMaterialReturnsTheContainerInstanceByIdentity(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV); // guarantee genuinely-unset

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessions($container, $logger);

        self::assertSame($legacy, $resolved, 'without key material the resolver must be identity — no rewrap, cipher-less behavior unchanged statement for statement');
        self::assertSame(
            [LastfmSessionRepository::class],
            $container->requested,
            'the cipher-less path must not grow container traffic — the Connection probe only ever runs under configured key material'
        );
        self::assertSame([], $logger->records, 'a cipher-less resolution must log nothing new');
    }

    /**
     * Law 4: key material that the shared SSOT refuses (wrong shape/length)
     * normalises to "no cipher" — the legacy instance survives untouched and
     * the Connection probe is never attempted (fail-closed to legacy, the
     * server's posture when fromConfig answers null).
     */
    public function testUnusableKeyMaterialFailsClosedToTheLegacyInstance(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=not-a-32-byte-key');

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessions($container, $logger);

        self::assertSame($legacy, $resolved, 'an unusable configured key must not rewire anything — cipher-less legacy is the fail-closed road');
        self::assertNotContains(
            Connection::class,
            $container->requested,
            'with no openable cipher there is nothing to rebind — the Connection probe must not fire'
        );
    }

    /**
     * Law 3: a keyed host whose container binds no Connection fails closed
     * to the legacy instance with exactly one debug breadcrumb — the plugin
     * never crashes boot (nor the resolver) over cipher wiring.
     */
    public function testKeyMaterialWithoutConnectionBindingFailsClosedWithDebugBreadcrumb(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('1', 64));

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            // Deliberately NO Connection::class binding.
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessions($container, $logger);

        self::assertSame($legacy, $resolved, 'a keyed host that cannot supply a storage handle must degrade to the exact legacy instance, not throw');
        self::assertContains(Connection::class, $container->requested, 'this arm must have actually exercised the failed Connection lookup');
        $levels = array_column($logger->records, 'level');
        self::assertSame(
            ['debug'],
            $levels,
            'the decline is a debug breadcrumb, not an error — cipher absence is a legal steady state (finding phlix-lastfm-007 posture)'
        );
        self::assertStringContainsString('Connection', $logger->records[0]['message']);
    }

    /**
     * Drive the plugin's private bootstrap resolver directly — the seam
     * onEnable() feeds the scrobbler from.
     */
    private function resolveSessions(ContainerInterface $container, CipherWiringRecorderLogger $logger): mixed
    {
        $plugin = new LastfmPlugin(null, $logger);
        $method = new ReflectionMethod(LastfmPlugin::class, 'resolveSessions');

        return $method->invoke($plugin, $container);
    }

    /**
     * PLATE2-LASTFM-QUEUE law 1 (store leg): a keyed host must rewire the
     * playback-state store onto the cipher too — the sessions-column cure
     * left the scrobble retry queue persisting the SAME key in plaintext,
     * and that half-met posture is exactly what this leg closes. Same
     * fail-closed shape as the repository rebind: cipher is swapped in,
     * the container-issued storage handle is kept.
     */
    public function testKeyedHostRewiresThePlaybackStateStoreOntoTheCipher(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('1', 64));

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmMysqlPlaybackStateStore($connection);
        $container = new CipherWiringContainer([
            LastfmMysqlPlaybackStateStore::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolvePlaybackState($container, $logger);

        self::assertInstanceOf(LastfmMysqlPlaybackStateStore::class, $resolved);
        self::assertNotSame($legacy, $resolved, 'a keyed host must rewire the retry queue too — the plaintext autowire cannot be the final instance (half-met at-rest gap)');

        $cipher = (new ReflectionProperty(LastfmMysqlPlaybackStateStore::class, 'cipher'))->getValue($resolved);
        self::assertInstanceOf(TokenCipherInterface::class, $cipher, 'the resolved store must carry the shared cipher the key material built');

        $db = (new ReflectionProperty(LastfmMysqlPlaybackStateStore::class, 'db'))->getValue($resolved);
        self::assertSame($connection, $db, 'the rewire must bind the container-issued Connection — cipher wiring swaps the crypto leg, never the storage handle');
    }

    /**
     * PLATE2-LASTFM-QUEUE law 2 (store leg): absent key — the exact
     * container instance comes back by identity, no Connection probe,
     * zero new log lines. Byte-identical legacy queue behavior.
     */
    public function testAbsentKeyMaterialReturnsTheContainerStoreByIdentity(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV); // guarantee genuinely-unset

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmMysqlPlaybackStateStore($connection);
        $container = new CipherWiringContainer([
            LastfmMysqlPlaybackStateStore::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolvePlaybackState($container, $logger);

        self::assertSame($legacy, $resolved, 'without key material the store resolver must be identity — no rewrap, cipher-less queue unchanged statement for statement');
        self::assertSame(
            [LastfmMysqlPlaybackStateStore::class],
            $container->requested,
            'the cipher-less path must not grow container traffic — the Connection probe only ever runs under configured key material'
        );
        self::assertSame([], $logger->records, 'a cipher-less store resolution must log nothing new');
    }

    /**
     * PLATE2-LASTFM-QUEUE law 3 (store leg): a keyed host whose container
     * binds no Connection fails closed to the legacy store with exactly
     * one debug breadcrumb — boot never crashes over queue cipher wiring.
     */
    public function testKeyedStoreWithoutConnectionBindingFailsClosedWithDebugBreadcrumb(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('1', 64));

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmMysqlPlaybackStateStore($connection);
        $container = new CipherWiringContainer([
            LastfmMysqlPlaybackStateStore::class => $legacy,
            // Deliberately NO Connection::class binding.
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolvePlaybackState($container, $logger);

        self::assertSame($legacy, $resolved, 'a keyed host that cannot supply a storage handle must degrade the queue to the exact legacy instance, not throw');
        self::assertContains(Connection::class, $container->requested, 'this arm must have actually exercised the failed Connection lookup');
        $levels = array_column($logger->records, 'level');
        self::assertSame(['debug'], $levels, 'the decline is a debug breadcrumb, not an error — cipher absence is a legal steady state');
        self::assertStringContainsString('Connection', $logger->records[0]['message']);
    }

    /**
     * PLATE2-LASTFM-QUEUE law 4 (store leg): the rebind targets ONLY the
     * concrete MySQL store — a host that binds a foreign store
     * implementation at the same container id is handed back untouched,
     * even under key material (no constructor fork against a class whose
     * shape this plugin does not own).
     */
    public function testForeignStoreImplementationPassesThroughEvenWhenKeyed(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('1', 64));

        $foreign = new PassivePlaybackStateStore();
        $container = new CipherWiringContainer([
            LastfmMysqlPlaybackStateStore::class => $foreign,
            Connection::class => $this->createMock(Connection::class),
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolvePlaybackState($container, $logger);

        self::assertSame($foreign, $resolved, 'a foreign store must never be re-constructed over — passthrough is the whole contract');
        self::assertNotContains(Connection::class, $container->requested, 'passthrough must short-circuit BEFORE any cipher/container work');
        self::assertSame([], $logger->records);
    }

    /**
     * Drive the plugin's private playback-state resolver — the seam
     * onEnable() feeds the scrobbler's durable store from.
     */
    private function resolvePlaybackState(ContainerInterface $container, CipherWiringRecorderLogger $logger): mixed
    {
        $plugin = new LastfmPlugin(null, $logger);
        $method = new ReflectionMethod(LastfmPlugin::class, 'resolvePlaybackState');

        return $method->invoke($plugin, $container);
    }
}

/**
 * File-local foreign store for the passthrough law: implements the shared
 * contract without the MySQL class shape, proving the rebind arm only
 * ever touches what it owns (kept in-file so a --filter run of this file
 * alone stays self-contained, house idiom).
 */
final class PassivePlaybackStateStore implements \Phlix\Plugins\Scrobbler\Lastfm\LastfmPlaybackStateStore
{
    public function recordStart(string $sessionId, string $mediaItemId, string $userId, int $startTicks, int $startedAt): void
    {
    }

    public function lookupStart(string $sessionId, string $mediaItemId): ?array
    {
        return null;
    }

    public function claimPair(string $sessionId, string $mediaItemId, string $userId, string $sessionKey, string $track, string $artist, ?string $album, int $timestamp): bool
    {
        return false;
    }

    public function readClaimState(string $sessionId, string $mediaItemId): ?string
    {
        return null;
    }

    public function markQueued(string $sessionId, string $mediaItemId, int $attempts, int $notBeforeAt): void
    {
    }

    public function markDone(string $sessionId, string $mediaItemId): void
    {
    }

    public function markTerminal(string $sessionId, string $mediaItemId): void
    {
    }

    public function releaseClaim(string $sessionId, string $mediaItemId): void
    {
    }

    /** @return list<array{session_id:string, media_item_id:string, user_id:string, session_key:string, track:string, artist:string, album:?string, timestamp:int, attempts:int}> */
    public function dueClaims(int $limit): array
    {
        return [];
    }

    public function deleteClaimsForUser(string $userId): void
    {
    }

    public function queuedClaimCount(): int
    {
        return 0;
    }
}

/**
 * File-local PSR-11 double (the sibling suite's SimpleTestContainer lives in
 * LastfmPluginTest.php and is deliberately NOT reused: a --filter run of
 * this file alone must not depend on another file's class loading).
 */
final class CipherWiringContainer implements ContainerInterface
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

/**
 * PSR-3 recorder for the wiring arms: every record kept with level, message
 * and context so the log-shape laws ("exactly one debug", "log nothing new")
 * are asserted, not assumed.
 */
final class CipherWiringRecorderLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}
