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
use Phlix\Shared\Security\SodiumTokenCipher;
use Phlix\Shared\Security\TokenCipherInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\AbstractLogger;
use ReflectionClass;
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
 * Key material is resolved by the SAME ladder the server's own cipher
 * delegation uses (phlix-server 65c17f7e6-era Trakt delegation:
 * `config/scrobblers/trakt.php` seeds `token_encryption_key` from
 * `TRAKT_TOKEN_ENCRYPTION_KEY`, `src/Server/Core/Application.php` reads the
 * file tier FIRST and falls back to the env, and
 * `src/Server/Http/Controllers/TraktOAuthController.php` builds the cipher
 * through `SodiumTokenCipher::fromConfig($key, null, $authLogger)` only when
 * that normalised key is non-null AND the shared class exists). The plugin
 * runs inside the server host process, so the same env is present at its
 * runtime; since S-lastfm-016 the plugin reads the file tier too — the old
 * env-only read was the silent-partial-activation gap finding lastfm-017
 * named. An un-wired cipher must still degrade to the byte-identical legacy
 * behavior, never to a boot crash — but no longer to silence: enable with
 * the durable store active and no cipher warns once, naming the arm.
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
 * S-lastfm-016 (finding lastfm-017) adds the file-first + loud legs:
 *  6. Resolution mirrors the host TraktOperatorConfig idiom FILE-FIRST,
 *     ENV-FALLBACK: a usable `token_encryption_key` in the host's
 *     config/scrobblers/trakt.php wires the cipher even with the env
 *     genuinely unset, the file tier BEATS a configured env value, and an
 *     empty-entry/dead file path still falls back to the env tier (the
 *     env-provisioned posture stays byte-identical — the shipped host
 *     file seeds that entry from the same env var at include time).
 *  7. An enable whose durable store reaches the scrobbler with NO cipher
 *     emits exactly ONE plugin-side operator warning naming the failed arm
 *     (unset / empty / unreadable / unusable / missing-class, plus
 *     connection-unbound / connection-foreign when a usable key resolved
 *     but the host MySQL binding could not take it — the store rests
 *     plaintext by that road too, round-1 minor finding); a keyed durable
 *     enable emits none, a cipher-less enable without a durable store
 *     stays quiet, and a foreign store passthrough stays quiet because
 *     this plugin cannot inspect its at-rest posture.
 *  8. The cipher verdict is resolved ONCE per enable — both wire legs and
 *     the posture warning share a single file include and a single
 *     fromConfig() billing (the shared unusable-key throttle must fire at
 *     most once per enable, never twice).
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

    /**
     * @var list<string> Temp cipher-config files created by the current test.
     */
    private array $tempConfigFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedKeyEnv = getenv(LastfmPlugin::CIPHER_KEY_ENV);
        $this->tempConfigFiles = [];
        unset($GLOBALS['__phlixLfmCipherIncludes']);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempConfigFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempConfigFiles = [];
        unset($GLOBALS['__phlixLfmCipherIncludes']);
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

    // ------------------------------------------------------------------
    // S-lastfm-016 (finding lastfm-017): file-first resolution + loud enable
    // ------------------------------------------------------------------

    /**
     * Law 6a: a usable token_encryption_key in the host's
     * config/scrobblers/trakt.php wires the cipher even when the env is
     * genuinely unset — the exact operator the old getenv-only read left
     * storing plaintext rows.
     */
    public function testFileTierWiresTheCipherWithTheEnvGenuinelyUnset(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV); // guarantee genuinely-unset

        $file = $this->writeCipherConfig(str_repeat('1', 64));

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessionsWithConfigFile($container, $logger, $file);

        self::assertInstanceOf(LastfmSessionRepository::class, $resolved);
        self::assertNotSame($legacy, $resolved, 'a file-provisioned key must rewire the sessions leg — the getenv-only read that missed it is finding lastfm-017');

        $cipher = (new ReflectionProperty(LastfmSessionRepository::class, 'cipher'))->getValue($resolved);
        self::assertInstanceOf(TokenCipherInterface::class, $cipher, 'the file tier must build the shared cipher');
        self::assertSame('file-tier-probe', $cipher->decrypt($cipher->encrypt('file-tier-probe')));
    }

    /**
     * Law 6b: precedence — the file tier BEATS a configured env value,
     * mirroring the host ladder's ORDER (Application.php reads the file
     * config first, getenv is the ?? fallback). Proven cryptographically:
     * an envelope from the wired cipher must open under the FILE key, and
     * a cipher built from the env key could not open it.
     */
    public function testFileTierBeatsAConfiguredEnvValue(): void
    {
        $fileKey = str_repeat('1', 64);
        $envKey = base64_encode(str_repeat("\x02", 32));
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . $envKey);

        $file = $this->writeCipherConfig($fileKey);

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessionsWithConfigFile($container, $logger, $file);

        $cipher = (new ReflectionProperty(LastfmSessionRepository::class, 'cipher'))->getValue($resolved);
        self::assertInstanceOf(TokenCipherInterface::class, $cipher);

        $fileCipher = SodiumTokenCipher::fromConfig($fileKey);
        self::assertNotNull($fileCipher);
        self::assertSame(
            'precedence-probe',
            $fileCipher->decrypt($cipher->encrypt('precedence-probe')),
            'the ladder must resolve the FILE key when both tiers carry material — env is the fallback, not the winner'
        );
    }

    /**
     * Law 6c: an empty file entry is "no usable file material", so the
     * env tier still resolves — the shipped host file seeds the entry
     * from the same env var (empty when unset), and env-provisioned
     * installs must keep working exactly as before. NOTE the deliberate
     * divergence this pins: the HOST's `$file ?? getenv()` leaves it
     * cipher-less on a present-but-empty entry (?? does not fall through
     * an existing empty string), while the plugin falls through to the
     * env tier — a strictly more-keyed posture on rows only this plugin
     * reads, so the ladder is file-first/env-fallback like the host's,
     * not literally statement for statement (round-1 info finding).
     */
    public function testEmptyFileEntryFallsBackToTheEnvTier(): void
    {
        $envKey = str_repeat('3', 64);
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . $envKey);

        $file = $this->writeCipherConfig('');

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessionsWithConfigFile($container, $logger, $file);

        $cipher = (new ReflectionProperty(LastfmSessionRepository::class, 'cipher'))->getValue($resolved);
        self::assertInstanceOf(TokenCipherInterface::class, $cipher, 'an empty file entry must fall through to the env tier');

        $envCipher = SodiumTokenCipher::fromConfig($envKey);
        self::assertNotNull($envCipher);
        self::assertSame('env-fallback-probe', $envCipher->decrypt($cipher->encrypt('env-fallback-probe')));
    }

    /**
     * Law 6d: a dead file path (bare estate checkout — no host root
     * above) falls back to the env tier, byte-identical to the pre-016
     * env-only posture.
     */
    public function testMissingFileFallsBackToTheEnvTier(): void
    {
        $envKey = str_repeat('4', 64);
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . $envKey);

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessionsWithConfigFile($container, $logger, $this->missingConfigPath());

        $cipher = (new ReflectionProperty(LastfmSessionRepository::class, 'cipher'))->getValue($resolved);
        self::assertInstanceOf(TokenCipherInterface::class, $cipher, 'a host with no readable config file must keep resolving from the env exactly as before');

        $envCipher = SodiumTokenCipher::fromConfig($envKey);
        self::assertNotNull($envCipher);
        self::assertSame('dead-path-probe', $envCipher->decrypt($cipher->encrypt('dead-path-probe')));
    }

    /**
     * Law 6e: a non-empty but unusable file value is that tier's answer —
     * it fails closed to the legacy instance (shared fromConfig rejects
     * it on its own throttle) rather than quietly trying further tiers
     * with a value the operator explicitly configured.
     */
    public function testUnusableFileValueFailsClosedWithoutRewiring(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV);

        $file = $this->writeCipherConfig('garbage-not-a-32-byte-key');

        $connection = $this->createMock(Connection::class);
        $legacy = new LastfmSessionRepository($connection);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => $legacy,
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();

        $resolved = $this->resolveSessionsWithConfigFile($container, $logger, $file);

        self::assertSame($legacy, $resolved, 'an unusable configured value must not rewire anything — cipher-less legacy is the fail-closed road');
        self::assertNotContains(Connection::class, $container->requested, 'with no openable cipher there is nothing to rebind — the Connection probe must not fire');
    }

    /**
     * Law 7a: enable with the durable store active and NO cipher emits
     * exactly ONE operator warning naming the unset arm — lastfm-017's
     * silent-partial-activation gap, closed. The enable itself still
     * succeeds (fail-closed posture unchanged).
     */
    public function testDurableEnableWithoutCipherWarnsOnceNamingTheUnsetArm(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV); // guarantee genuinely-unset

        [$plugin, $logger] = $this->enableDurableHost($this->missingConfigPath());

        $warnings = $this->durableCipherlessWarnings($logger);
        self::assertCount(1, $warnings, 'the plaintext-at-rest steady state must be loud exactly once per enable, never silent and never a flood');
        self::assertSame('warning', $warnings[0]['level']);
        self::assertStringContainsString('PLAINTEXT', $warnings[0]['message']);
        self::assertStringContainsString('is unset', $warnings[0]['message']);
        self::assertStringContainsString('config/scrobblers/trakt.php', $warnings[0]['message'], 'the line must name BOTH provisioning tiers the operator can act on');
        self::assertSame('unset', $warnings[0]['context']['cipher_arm'] ?? null);
        self::assertNotEmpty($plugin->subscribedEvents(), 'the warning is posture, not refusal — enable still wires the scrobbler');
    }

    /**
     * Law 7b: the empty arm is distinguished from unset — env present but
     * empty names itself in the log line.
     */
    public function testDurableEnableWithEmptyEnvWarnsNamingTheEmptyArm(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=');

        [, $logger] = $this->enableDurableHost($this->missingConfigPath());

        $warnings = $this->durableCipherlessWarnings($logger);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('set but empty', $warnings[0]['message']);
        self::assertSame('empty', $warnings[0]['context']['cipher_arm'] ?? null);
    }

    /**
     * Law 7c: the unusable arm is distinguished too — a configured value
     * the shared cipher rejects names the rejection (and the shared
     * throttle's own once-per-channel warning, not a per-leg duplicate).
     */
    public function testDurableEnableWithUnusableKeyWarnsNamingTheUnusableArm(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=not-a-32-byte-key');

        [, $logger] = $this->enableDurableHost($this->missingConfigPath());

        $warnings = $this->durableCipherlessWarnings($logger);
        self::assertCount(1, $warnings, 'both wire legs plus the posture check share ONE resolution — the plugin-side line fires once per enable');
        self::assertStringContainsString('rejected by the shared cipher', $warnings[0]['message']);
        self::assertSame('unusable', $warnings[0]['context']['cipher_arm'] ?? null);
    }

    /**
     * Law 7d: a keyed durable enable stays quiet — the warning is the
     * cipher-less posture's voice, not every enable's.
     */
    public function testKeyedDurableEnableEmitsNoCipherlessWarning(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('1', 64));

        [$plugin, $logger] = $this->enableDurableHost($this->missingConfigPath());

        self::assertSame([], $this->durableCipherlessWarnings($logger));
        self::assertNotEmpty($plugin->subscribedEvents());
    }

    /**
     * Law 7e: a cipher-less enable WITHOUT the durable store (process-
     * local mode — the store lookup failed) warns nothing: the finding
     * is specifically the durable plaintext-at-rest posture, and the
     * minimal-container path keeps its existing debug-only shape.
     */
    public function testCipherlessEnableWithoutDurableStoreStaysQuiet(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV); // guarantee genuinely-unset

        $connection = $this->createMock(Connection::class);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => new LastfmSessionRepository($connection),
            // Deliberately NO store binding.
        ]);
        $logger = new CipherWiringRecorderLogger();
        $plugin = new LastfmPlugin(null, $logger, $this->missingConfigPath());
        $plugin->configure(['enabled' => true, 'api_key' => 'API_KEY', 'shared_secret' => 'SECRET']);

        $plugin->onEnable($container);

        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        self::assertSame([], $warnings, 'no durable queue, no durable-plaintext warning — the process-local degrade keeps its debug-only breadcrumb');
    }

    /**
     * Law 8: the cipher verdict is resolved ONCE per enable — a counting
     * config file proves both wire legs and the posture check share a
     * single include (and therefore a single fromConfig() billing, so
     * the shared unusable-key throttle can never fire twice per enable).
     */
    public function testCipherResolutionIsBilledOncePerEnable(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV); // guarantee genuinely-unset

        $file = $this->writeCountingCipherConfig(str_repeat('1', 64));

        [$plugin, $logger] = $this->enableDurableHost($file);

        self::assertSame(
            1,
            $GLOBALS['__phlixLfmCipherIncludes'] ?? null,
            'sessions leg + store leg + posture check must share ONE memoized file resolution per enable'
        );
        self::assertSame([], $this->durableCipherlessWarnings($logger), 'the file-keyed enable must not warn about plaintext');
        self::assertNotEmpty($plugin->subscribedEvents());
    }

    /**
     * Law 7f: every cipher-less arm carries its own wording in the
     * operator line (acceptance: unset/empty/missing-class arms
     * distinguished, plus the unreadable arm round-1 asked for). Arms are
     * seeded through the memo seam so the missing-class wording —
     * unconstructible in a venue where the shared class loads — is pinned
     * too; the store-posture seam is seeded to 'resolution' because the
     * warning now gates on the STORE actually reaching the scrobbler
     * unkeyed, not on the ladder's verdict.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    #[DataProvider('cipherlessArmWordings')]
    public function testEachCipherlessArmIsNamedInItsOperatorWarning(string $arm, string $needle): void
    {
        $logger = new CipherWiringRecorderLogger();
        $plugin = new LastfmPlugin(null, $logger);
        (new ReflectionProperty(LastfmPlugin::class, 'cipherResolution'))->setValue($plugin, [null, $arm]);
        (new ReflectionProperty(LastfmPlugin::class, 'durableStoreUnkeyedArm'))->setValue($plugin, 'resolution');

        (new ReflectionMethod(LastfmPlugin::class, 'warnDurableCipherless'))->invoke($plugin);

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertStringContainsString($needle, $logger->records[0]['message'], "arm '$arm' must name itself in the log line");
        self::assertSame($arm, $logger->records[0]['context']['cipher_arm'] ?? null);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cipherlessArmWordings(): array
    {
        return [
            'unset' => ['unset', 'is unset'],
            'empty' => ['empty', 'set but empty'],
            'unreadable' => ['unreadable', 'NOT READABLE'],
            'missing-class' => ['missing-class', 'not loadable'],
            'unusable' => ['unusable', 'rejected by the shared cipher'],
            'connection-unbound' => ['connection-unbound', 'binds no Workerman MySQL Connection'],
            'connection-foreign' => ['connection-foreign', 'is not a Workerman MySQL Connection'],
        ];
    }

    /**
     * Law 7f-b: the unreadable arm must NOT be reported as "the tier
     * carries no token_encryption_key" — that was round-1's minor finding:
     * a permission problem on a file that does carry a key must name
     * itself, so the operator fixes permissions instead of hunting a
     * missing entry.
     */
    public function testUnreadableFileTierNamesThePermissionFailureNotAMissingEntry(): void
    {
        $file = $this->writeUnreadableCipherConfig(str_repeat('1', 64));
        if ($file === null) {
            self::markTestSkipped('this venue can read a 000-mode file (running as root); the unreadable arm is unconstructible here');
        }
        putenv(LastfmPlugin::CIPHER_KEY_ENV); // genuinely unset — the file tier is the only candidate

        [, $logger] = $this->enableDurableHost($file);

        $warnings = $this->durableCipherlessWarnings($logger);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('NOT READABLE', $warnings[0]['message']);
        self::assertStringNotContainsString(
            'carries no token_encryption_key',
            $warnings[0]['message'],
            'an unreadable file must never be reported as a file that carries no key — that is the misdiagnosis round-1 named'
        );
        self::assertSame('unreadable', $warnings[0]['context']['cipher_arm'] ?? null);
    }

    /**
     * Law 7f-c: an unreadable file tier DEGRADES, it does not fail closed —
     * a usable env value still keys the store up (and warns nothing). The
     * arm only surfaces when there is no other material.
     */
    public function testUnreadableFileTierStillFallsBackToTheEnvTier(): void
    {
        $file = $this->writeUnreadableCipherConfig(str_repeat('1', 64));
        if ($file === null) {
            self::markTestSkipped('this venue can read a 000-mode file (running as root); the unreadable arm is unconstructible here');
        }
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('7', 64));

        [$plugin, $logger] = $this->enableDurableHost($file);

        self::assertSame([], $this->durableCipherlessWarnings($logger), 'the env tier must rescue an unreadable file tier exactly as an absent one');
        self::assertNotEmpty($plugin->subscribedEvents());
    }

    /**
     * Law 7g (round-1 minor): the keyed-but-unbindable arm is LOUD. A
     * usable key resolved but the host binds no Connection, so the durable
     * store reaches the scrobbler cipher-less and rests the session key
     * plaintext — the same silent-partial-activation shape lastfm-017
     * names, reached by a different road. Previously a debug breadcrumb
     * only.
     */
    public function testKeyedDurableEnableWithoutConnectionBindingWarnsTheUnboundArm(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('1', 64));

        $connection = $this->createMock(Connection::class);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => new LastfmSessionRepository($connection),
            LastfmMysqlPlaybackStateStore::class => new LastfmMysqlPlaybackStateStore($connection),
            // Deliberately NO Connection::class binding.
        ]);
        $logger = new CipherWiringRecorderLogger();
        $plugin = new LastfmPlugin(null, $logger, $this->missingConfigPath());
        $plugin->configure(['enabled' => true, 'api_key' => 'API_KEY', 'shared_secret' => 'SECRET']);

        $plugin->onEnable($container);

        $warnings = $this->durableCipherlessWarnings($logger);
        self::assertCount(1, $warnings, 'a plaintext-resting durable store is loud on THIS arm too — exactly one plugin-side line');
        self::assertSame('connection-unbound', $warnings[0]['context']['cipher_arm'] ?? null);
        self::assertStringContainsString('binds no Workerman MySQL Connection', $warnings[0]['message']);
        self::assertNotEmpty($plugin->subscribedEvents(), 'the warning is posture, not refusal — enable still wires the scrobbler');
    }

    /**
     * Law 7h (round-1 minor): the foreign-Connection sibling of law 7g —
     * a usable key, a Connection binding that is not a Workerman MySQL
     * Connection, a durable store that stays cipher-less. Loud, once.
     */
    public function testKeyedDurableEnableWithForeignConnectionBindingWarnsTheForeignArm(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('1', 64));

        $connection = $this->createMock(Connection::class);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => new LastfmSessionRepository($connection),
            LastfmMysqlPlaybackStateStore::class => new LastfmMysqlPlaybackStateStore($connection),
            Connection::class => new \stdClass(),
        ]);
        $logger = new CipherWiringRecorderLogger();
        $plugin = new LastfmPlugin(null, $logger, $this->missingConfigPath());
        $plugin->configure(['enabled' => true, 'api_key' => 'API_KEY', 'shared_secret' => 'SECRET']);

        $plugin->onEnable($container);

        $warnings = $this->durableCipherlessWarnings($logger);
        self::assertCount(1, $warnings);
        self::assertSame('connection-foreign', $warnings[0]['context']['cipher_arm'] ?? null);
        self::assertStringContainsString('is not a Workerman MySQL Connection', $warnings[0]['message']);
    }

    /**
     * Law 7i: the foreign-store passthrough stays QUIET even under key
     * material — this plugin rewrites only what it owns and cannot inspect
     * another implementation's at-rest posture, so it must not cry
     * plaintext about a store it never touched (the store-posture gate
     * keeps the warning honest: it fires for what THIS plugin handed over
     * unkeyed, nothing else).
     */
    public function testKeyedEnableWithForeignStorePassthroughStaysQuiet(): void
    {
        putenv(LastfmPlugin::CIPHER_KEY_ENV . '=' . str_repeat('1', 64));

        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => new LastfmSessionRepository($this->createMock(Connection::class)),
            LastfmMysqlPlaybackStateStore::class => new PassivePlaybackStateStore(),
            Connection::class => $this->createMock(Connection::class),
        ]);
        $logger = new CipherWiringRecorderLogger();
        $plugin = new LastfmPlugin(null, $logger, $this->missingConfigPath());
        $plugin->configure(['enabled' => true, 'api_key' => 'API_KEY', 'shared_secret' => 'SECRET']);

        $plugin->onEnable($container);

        self::assertSame([], $this->durableCipherlessWarnings($logger), 'a passthrough store is not this plugin to report on');
    }

    /**
     * Law 6f (round-1 minor): the host-root probe is bounded AT the host
     * root. Both shipped install shapes are four components deep, so the
     * host root is candidate 4 for each — a cap of 5 would probe the
     * PARENT of the server root, the same off-by-one class the trakt
     * plugin documents as its dead path, where an unrelated ancestor's
     * config/scrobblers/trakt.php could key rows the host never agreed to
     * key.
     */
    public function testHostRootProbeIsBoundedToTheHostRootItself(): void
    {
        $cap = (new ReflectionClass(LastfmPlugin::class))->getConstant('HOST_CONFIG_MAX_UPLEVELS');
        self::assertSame(4, $cap, 'the ladder must stop at the deepest shape that can BE the host, not one level above it');

        $shapes = [
            'plugins-dir install' => '/srv/phlix/var/plugins/lastfm/src',
            'vendored install' => '/srv/phlix/vendor/detain/lastfm/src',
        ];
        foreach ($shapes as $shape => $srcDir) {
            self::assertSame(
                '/srv/phlix',
                dirname($srcDir, (int) $cap),
                $shape . ': the host root is candidate ' . $cap . ' up'
            );
            self::assertNotSame(
                '/srv/phlix',
                dirname($srcDir, (int) $cap + 1),
                $shape . ': one deeper is the PARENT of the host root — must never be probed'
            );
        }
    }

    /**
     * Drive the private sessions resolver with a forced file tier.
     */
    private function resolveSessionsWithConfigFile(ContainerInterface $container, CipherWiringRecorderLogger $logger, ?string $configFile): mixed
    {
        $plugin = new LastfmPlugin(null, $logger, $configFile);
        $method = new ReflectionMethod(LastfmPlugin::class, 'resolveSessions');

        return $method->invoke($plugin, $container);
    }

    /**
     * Full onEnable against a host that binds BOTH durable legs (session
     * repository + MySQL playback-state store + Connection) — the
     * durable-active posture the lastfm-017 warning gates on.
     *
     * @return array{0: LastfmPlugin, 1: CipherWiringRecorderLogger}
     */
    private function enableDurableHost(?string $configFile): array
    {
        $connection = $this->createMock(Connection::class);
        $container = new CipherWiringContainer([
            LastfmSessionRepository::class => new LastfmSessionRepository($connection),
            LastfmMysqlPlaybackStateStore::class => new LastfmMysqlPlaybackStateStore($connection),
            Connection::class => $connection,
        ]);
        $logger = new CipherWiringRecorderLogger();
        $plugin = new LastfmPlugin(null, $logger, $configFile);
        $plugin->configure(['enabled' => true, 'api_key' => 'API_KEY', 'shared_secret' => 'SECRET']);

        $plugin->onEnable($container);

        return [$plugin, $logger];
    }

    /**
     * The plugin-side durable-plaintext warning lines only — the shared
     * cipher's own throttle lines are another channel's and must not
     * skew the exactly-one count.
     *
     * @return list<array{level: mixed, message: string, context: array<string, mixed>}>
     */
    private function durableCipherlessWarnings(CipherWiringRecorderLogger $logger): array
    {
        return array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'durable playback state is active with NO token cipher'),
        ));
    }

    /**
     * Write a temp host-style cipher config carrying $key as its
     * token_encryption_key entry (empty string = the shipped file's
     * "env unset" value).
     */
    private function writeCipherConfig(string $key): string
    {
        $path = tempnam(sys_get_temp_dir(), 'phlix-lfm-cipher-');
        self::assertIsString($path);
        self::assertNotFalse(file_put_contents(
            $path,
            '<?php return [\'token_encryption_key\' => ' . var_export($key, true) . '];',
        ));
        $this->tempConfigFiles[] = $path;

        return $path;
    }

    /**
     * Like {@see self::writeCipherConfig()} but mode 000 — a host config
     * file that EXISTS and carries a key this process cannot read (the
     * permission-problem arm round-1's minor finding is about). Returns
     * null when the venue makes the file readable anyway (running as
     * root), so the caller can skip rather than pass vacuously.
     */
    private function writeUnreadableCipherConfig(string $key): ?string
    {
        $path = $this->writeCipherConfig($key);
        self::assertTrue(chmod($path, 0o000));

        return is_readable($path) ? null : $path;
    }

    /**
     * Like {@see self::writeCipherConfig()} but counts includes, proving
     * the per-enable memoization (law 8).
     */
    private function writeCountingCipherConfig(string $key): string
    {
        $path = tempnam(sys_get_temp_dir(), 'phlix-lfm-cipher-');
        self::assertIsString($path);
        self::assertNotFalse(file_put_contents(
            $path,
            '<?php $GLOBALS[\'__phlixLfmCipherIncludes\'] = ($GLOBALS[\'__phlixLfmCipherIncludes\'] ?? 0) + 1;'
                . ' return [\'token_encryption_key\' => ' . var_export($key, true) . '];',
        ));
        $this->tempConfigFiles[] = $path;

        return $path;
    }

    /**
     * A path guaranteed not to exist — forces the "no file tier" arm
     * deterministically instead of betting on the checkout's ancestors.
     */
    private function missingConfigPath(): string
    {
        return sys_get_temp_dir() . '/phlix-lfm-cipher-missing-' . bin2hex(random_bytes(6)) . '.php';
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

    public function markQueued(string $sessionId, string $mediaItemId, int $attempts, int $notBeforeIn): void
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
