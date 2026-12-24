<?php

/**
 * LastfmPlugin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

use Phlix\Media\Library\ItemRepository;
use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Phlix\Shared\Security\TokenCipherInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;

/**
 * Plugin entry class for the Last.fm scrobble integration.
 *
 * Implements the standard Phlix plugin {@see LifecycleInterface}: on
 * `enable` it resolves dependencies from the container, builds a
 * {@see LastfmScrobbler}, and exposes it via
 * {@see self::subscribedEvents()} for the PSR-14 dispatcher to wire up.
 *
 * On `disable` the scrobbler is released so the next enable rebuilds it.
 *
 * Session keys are stored at rest through {@see LastfmSessionRepository},
 * and the durable retry queue persists the same secret through
 * {@see LastfmMysqlPlaybackStateStore}. When the host carries cipher key
 * material — resolved FILE-FIRST from the host's
 * `config/scrobblers/trakt.php` with a {@see self::CIPHER_KEY_ENV} fallback
 * (S-lastfm-016 / finding lastfm-017: the old getenv-only read left
 * operators who provisioned the file with cipher-less plugin rows) —
 * {@see self::resolveSessions()} rebinds the container-resolved repository
 * and {@see self::resolvePlaybackState()} rebinds the container-resolved
 * store onto the shared SSOT sodium cipher, so new writes land as `v1:`
 * envelopes in the owner-widened VARCHAR(255) columns on both tables.
 * Fail-closed posture: absent or unusable key material leaves the
 * repository exactly in its cipher-less compatible mode (byte-identical
 * legacy plaintext-at-rest writes; `v1:` rows refused loudly on read), and
 * the rebind never queries, never throws, and never crashes boot — the WIRE
 * step's zero-query law holds on every path. The file tier is the ONE
 * sanctioned exception to this plugin's boot I/O law
 * (`.claude/rules/plugin-lifecycle.md:20-22`: never read `config/` paths in
 * `onBoot()`/`onEnable()`, `onEnable()` performs zero I/O): it is a local
 * include of a host-owned config file — the same trust surface the server's
 * own wiring reads — never DB, never network, memoized to one read per
 * enable. S-lastfm-016 chose the file-first arm of its acceptance, which is
 * why the law is restated here and on every docblock below that used to say
 * "zero I/O"; the amendment that names the exception on the rule file's own
 * face belongs to the driver as its own step (round-1 verdict, major
 * finding) and is NOT silently rewritten here. The cipher-less steady state is loud,
 * never silent: an enable whose durable store reaches the scrobbler with no
 * cipher emits exactly one plugin-side operator warning naming the arm
 * (unset / empty / unreadable / missing-class, plus connection-unbound /
 * connection-foreign when a key resolved but no host MySQL binding could
 * take it). On the unusable-value arm the shared
 * {@see \Phlix\Shared\Security\SodiumTokenCipher::fromConfig()} throttle
 * adds its own once-per-channel line, so the operator sees two there and
 * "exactly one" is the plugin-side count the tests pin.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.1.0
 */
final class LastfmPlugin implements LifecycleInterface, ConfigurableInterface
{
    public const PLUGIN_TYPE = 'scrobbler';
    public const PLUGIN_NAME = 'lastfm';

    /**
     * The manifest `name` this plugin is registered under in the host's
     * `plugins` table — the key the enable-time orphan leg reads
     * `installed_at` by (S-lastfm-004 r1). `PLUGIN_NAME` is the lifecycle
     * name the host hands back and is NOT this key: the row is keyed by
     * plugin.json's `name`, which is the package name.
     */
    public const HOST_ROW_NAME = 'phlix-plugin-lastfm';

    /**
     * Env var carrying the token-encryption key material — the FALLBACK
     * tier of the resolution ladder. The primary tier is the host's file
     * config: {@see self::resolveTokenCipher()} now mirrors the server's
     * own file-first/env-fallback ladder (phlix-server
     * src/Server/Core/Application.php resolves `token_encryption_key` out
     * of TraktOperatorConfig::load(config/scrobblers/trakt.php) and falls
     * back to getenv(); the shipped file seeds the entry from
     * `TRAKT_TOKEN_ENCRYPTION_KEY` at include time, so the env tier stays
     * byte-identical for operators who provisioned via the environment,
     * while operators who hardcoded the file literal — invisible to the
     * old getenv-only read, finding lastfm-017 — now reach this plugin
     * too). One deliberate divergence from the host: a present-but-empty
     * file entry falls through to the env tier here, where the host's
     * `$file ?? getenv()` leaves it cipher-less — pinned by
     * testEmptyFileEntryFallsBackToTheEnvTier; env-provisioned installs
     * resolve identically either way. Decision recorded here per
     * S-lastfm-016; the README leg folds into S-lastfm-007. Sharing one
     * key across the scrobbler token stores is the server's chosen
     * posture; a LASTFM-specific var would be an owner decision, not a
     * silent drift made here. Unset/empty/unreadable (or an unusable
     * value, which shared fromConfig() maps to null with one operator
     * warning on its throttle) keeps the repository in its cipher-less
     * compatible mode — byte-identical legacy plaintext-at-rest behavior,
     * `v1:` envelope reads refused loudly by the repository, boot never
     * crashes — but is no longer SILENT: an enable whose durable store
     * reaches the scrobbler without a cipher warns once, naming the arm
     * ({@see self::warnDurableCipherless()}).
     */
    public const CIPHER_KEY_ENV = 'TRAKT_TOKEN_ENCRYPTION_KEY';

    /**
     * Host file tier of the token key, relative to the host project root —
     * the same `config/scrobblers/trakt.php` the server's own trakt wiring
     * includes ({@see self::resolveTokenCipher()}).
     */
    private const HOST_CIPHER_CONFIG = 'config/scrobblers/trakt.php';

    /**
     * How many directories above (and including) this file's directory the
     * host-root probe walks. Both shipped install shapes put the host root
     * FOUR candidates up — plugins-dir (<srv>/var/plugins/<pkg>/src) and
     * vendored (<srv>/vendor/detain/<pkg>/src) are each four components
     * deep — so the cap is 4: candidate 5 would be the PARENT of the
     * server root, the same off-by-one class the trakt plugin documents as
     * its dead path (phlix-plugin-trakt src/TraktPlugin.php, the fixed
     * dirname() trap). The ladder still probes every level rather than
     * betting on one depth, but it stops at the deepest shape that can
     * actually BE the host — a nearer ancestor carrying the file always
     * wins, and a fifth level could resolve an unrelated parent tree's
     * config/scrobblers/trakt.php and envelope rows the host never agreed
     * to key.
     */
    private const HOST_CONFIG_MAX_UPLEVELS = 4;

    private ?LastfmScrobbler $scrobbler = null;
    private LoggerInterface $logger;
    private LastfmConfig $config;

    /**
     * Set once by {@see self::createAsyncHttpRunner()} when the async
     * http-client transport was actually built (workerman/http-client
     * present). The fire-and-forget seam of phlix-lastfm-004 is wired only
     * for such hosts: without an event-loop transport there is nothing to
     * defer onto, and the scrobbler correctly keeps dispatching inline.
     */
    private bool $asyncTransportLive = false;

    /**
     * S-lastfm-017 (findings lastfm-018 / lastfm-036): the generation-token
     * bookkeeping every async leg of this enable is stamped against. Lives
     * for the plugin object (NOT per-enable) so a token captured before a
     * teardown stays comparable after it — the whole mechanism is that the
     * counter outlives the enable that raised it. See
     * {@see AsyncGeneration} for the two-stream law.
     */
    private AsyncGeneration $asyncGeneration;

    /**
     * The {@see \Workerman\Http\Client} this enable constructed, kept as a
     * field so {@see self::onDisable()} can actually close it. Before
     * S-lastfm-017 the client was reachable only from the runner closure, so
     * a disable→enable cycle orphaned the previous client, its connection
     * pool and the pool's 1-second connection-check timer (lastfm-018).
     * Null whenever no async transport was built (fallback arm, or no
     * enable at all).
     */
    private ?\Workerman\Http\Client $asyncClient = null;

    /**
     * Forces the host config file path for the file tier of
     * {@see self::resolveTokenCipher()}; null (the production default,
     * also what PSR-11 autowiring passes) keeps discovery to the upward
     * walk from this file's directory. Same optional-scalar seam shape
     * as the trakt plugin's loadConfig($configFile).
     */
    private ?string $cipherConfigFile = null;

    /**
     * Memoized per-enable cipher verdict: the resolved cipher (or null)
     * plus the arm that produced it. Reset at the top of every
     * {@see self::onEnable()} so both wire legs and the enable-time posture
     * warning share exactly one file read and at most one shared
     * fromConfig() call — the unusable-key warning rides the shared
     * throttle and must be billed once per enable, never twice.
     *
     * @var array{0: ?TokenCipherInterface, 1: string}|null
     */
    private ?array $cipherResolution = null;

    /**
     * Why the durable playback-state store reached the scrobbler WITHOUT a
     * cipher this enable, or null when it did not (keyed rebind, foreign
     * passthrough, or no durable store at all). Set only by
     * {@see self::wireStoreTokenCipher()} — the lastfm-017 posture warning
     * gates on THIS (the store actually handed over carrying no cipher),
     * not on the ladder returning null, so the keyed-but-unbindable
     * {@see Connection} arms are loud too instead of riding a debug
     * breadcrumb. Arms: `'resolution'` (no usable key material — the
     * wording comes from {@see self::cipherResolution()}),
     * `'connection-unbound'` / `'connection-foreign'` (a usable key
     * resolved but the host's MySQL binding could not take it). Reset at
     * the top of every {@see self::onEnable()}.
     */
    private ?string $durableStoreUnkeyedArm = null;

    /**
     * The constructor MUST stay autowirable — the host loader instantiates the
     * entry class through its PSR-11 container, which cannot build a
     * {@see LastfmConfig} (its `apiKey`/`sharedSecret` are required, un-guessable
     * values). So the config defaults to an empty/disabled one here and the real
     * settings arrive via {@see self::configure()} before `onEnable()`.
     *
     * @param LastfmConfig|null    $config           Optional pre-built config (tests inject one).
     * @param LoggerInterface|null $logger           Optional PSR-3 logger.
     * @param string|null          $cipherConfigFile Optional forced host cipher-config
     *                                               path (S-lastfm-016 test seam; null
     *                                               keeps production discovery).
     */
    public function __construct(
        ?LastfmConfig $config = null,
        ?LoggerInterface $logger = null,
        ?string $cipherConfigFile = null,
    ) {
        $this->config = $config ?? LastfmConfig::fromArray([]);
        $this->logger = $logger ?? new NullLogger();
        $this->cipherConfigFile = $cipherConfigFile;
        // S-lastfm-017: constructed once for the object's life, never
        // re-created per enable — a token captured before a teardown must
        // stay comparable against it afterwards (see $asyncGeneration).
        $this->asyncGeneration = new AsyncGeneration();
    }

    /**
     * Receive the plugin's persisted settings from the host.
     *
     * Called once by the loader between construction and {@see self::onEnable()},
     * so `onEnable()` sees the configured `api_key`/`shared_secret`/etc.
     *
     * @param array<string, mixed> $settings Persisted settings (the manifest's
     *        `settings` key-set: `enabled`, `api_key`, `shared_secret`).
     */
    public function configure(array $settings): void
    {
        $this->config = LastfmConfig::fromArray($settings);
    }

    /**
     * WIRE step (boot-safe): construct + subscribe ONLY. NO migrations, NO
     * DB queries, NO network — this runs across every worker at boot and
     * MUST never block or throw: a stall or fatal here takes down every
     * worker on the host.
     *
     * Resolution graph (all lazy/construct-only):
     *   - {@see LastfmApi} (constructed inline from config + async runner)
     *   - {@see LastfmSessionRepository} (resolved from container — the
     *     container just *constructs* it; no query is issued here. When
     *     the cipher ladder ({@see self::resolveTokenCipher()}: host file
     *     tier, else {@see self::CIPHER_KEY_ENV}) yields a usable key the
     *     repository is re-constructed with the shared SSOT cipher over
     *     the host's Connection binding — still construct-only, still
     *     zero queries; see {@see self::resolveSessions()})
     *   - track-resolver callable (a closure over `ItemRepository`; the
     *     `findById` lookup is deferred until an event fires)
     *   - deferred schema-ensure hook (see {@see self::makeSchemaEnsurer()})
     *     — the DB migration runs lazily on the FIRST playback event, not
     *     here at boot.
     *
     * Throws nothing — when config is unusable the plugin simply records
     * a debug log line and bails. The loader treats that as a no-op
     * enable and skips listener registration.
     */
    public function onEnable(ContainerInterface $container): void
    {
        if (!$this->config->isUsable()) {
            $this->logger->debug('Last.fm plugin not enabled: config incomplete or disabled');
            return;
        }

        // S-lastfm-016: one cipher resolution per enable — the file read
        // and the shared fromConfig() call are billed once across both wire
        // legs and the enable-time posture warning below. The durable
        // store's unkeyed-arm flag rides the same per-enable reset.
        $this->cipherResolution = null;
        $this->durableStoreUnkeyedArm = null;

        $sessions = $this->resolveSessions($container);
        if ($sessions === null) {
            $this->logger->warning('Last.fm plugin not enabled: session storage unavailable (no LastfmSessionRepository binding) — scrobbling stays off until the host provides it');
            return;
        }
        $resolveTrack = $this->resolveTrackResolver($container);

        $httpRunner = $this->createAsyncHttpRunner();

        $api = new LastfmApi(
            $this->config->apiKey,
            $this->config->sharedSecret,
            $this->logger,
            $httpRunner
        );

        // Fire-and-forget seam (phlix-lastfm-004): only when the async
        // transport is live AND this build's Swoole exposes a spawn
        // primitive does the scrobbler hand submissions to the scheduler;
        // otherwise it dispatches inline exactly as before. The transport
        // became a runtime require estate-wide (phlix-lastfm-006), so the
        // async arm — not the inline one — is the production default.
        $deferredDispatch = self::buildDeferredDispatch(
            $api,
            $this->asyncTransportLive ? self::coroutineSpawn() : null,
            $this->asyncGeneration,
        );
        // Boot-safe split: hand the scrobbler a DEFERRED, idempotent
        // schema-ensure hook instead of running migrations here. The
        // migration fires lazily on the first playback event this worker
        // actually processes — never across ~14 workers at boot.
        //
        // The durable playback-state store (starts + atomic claims shared
        // across workers) is resolved the same lazy way: constructing it
        // performs zero I/O. The MySQL store's required constructor
        // parameter is the host-bound Workerman MySQL Connection (the
        // cipher seam is optional/defaulted, which PHP-DI autowiring
        // skips), so container autowiring resolves it wherever that
        // binding exists — durable mode goes live at deploy, and its two
        // tables are created by the same deferred schema-ensure that
        // lazily created lastfm_sessions. Only hosts without a bound
        // Connection (minimal or test containers) fall back to the
        // scrobbler's honest process-local mode.
        $playbackState = $this->resolvePlaybackState($container);

        // lastfm-017: the durable queue persists the session key, so a
        // cipher-less enable on a durable host stores it plaintext at
        // rest. That steady state stays legal but is no longer silent —
        // exactly one plugin-side operator warning, naming the failed arm.
        // The gate is the STORE's posture (set by wireStoreTokenCipher),
        // not the ladder's verdict, so a keyed host whose Connection
        // binding is missing or foreign — where the store also rests
        // plaintext — is loud too (round-1 minor finding).
        $this->warnDurableCipherless();

        $this->scrobbler = new LastfmScrobbler(
            $api,
            $sessions,
            $resolveTrack,
            $this->logger,
            $this->makeSchemaEnsurer($container, $playbackState),
            $playbackState,
            $deferredDispatch,
            $this->asyncGeneration,
        );

        $this->logger->info('Last.fm plugin enabled');
    }

    /**
     * Release the in-memory scrobbler so the next enable rebuilds it.
     *
     * Data lifecycle, kept explicit: disabling drops NOTHING. Session
     * rows are removed per-user by disconnect (the scrobbler calls
     * {@see LastfmSessionRepository::delete()}), and whole-table removal
     * belongs to the host's uninstall rollback — which today performs
     * zero table handling and invokes no migration down() at all
     * (finding phlix-lastfm-003, stated honestly per S-lastfm-004). The
     * plugin's own uninstall legs exist for that future wiring:
     * {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::down()}
     * drops the two plugin-owned tables, while
     * {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::down()}
     * is a deliberate no-op because `lastfm_sessions` is host-owned.
     * Plugin runtime never drops either table: the host mirrors the
     * sessions shape, and enable/disable toggles must not destroy
     * members' session keys. The durable rows a reinstall inherits in
     * the meantime are detected at the deferred schema-ensure — kept +
     * warned by default, deleted only behind the `cleanup_orphan_state`
     * opt-in (see {@see self::handleOrphanDurableState()}).
     *
     * Pending scrobbles get a disposition line (018): durable queued rows
     * survive for any worker's next drain; in-process queue entries die
     * with the object — the count is logged so the loss is loud, never
     * silent.
     *
     * Teardown (S-lastfm-017, lastfm-018) does three more things, in this
     * order, BEFORE the disposition log so a throwing leg cannot strand the
     * others:
     *  1. bumps the LIFECYCLE generation, which drops every enqueued-but-
     *     unfired deferred submission (now-playing AND scrobble) at its fire
     *     time — a stopped session never posts after this point;
     *  2. closes the async HTTP client and clears the field, releasing the
     *     pool and its 1-second check timer so a disable→enable cycle cannot
     *     leak a client per enable (clause 4 of the seat's acceptance);
     *  3. resets {@see self::$asyncTransportLive} to false, so the flag
     *     again means what its docblock says — "the transport THIS enable
     *     built" — and a later enable without an async arm wires a purely
     *     inline scrobbler instead of a stale-truthy seam.
     *
     * The client close is best-effort and contained: a pool whose
     * connections are mid-teardown must not abort the rest of onDisable, and
     * nothing a disable does is allowed to throw across the host's lifecycle
     * boundary.
     */
    public function onDisable(): void
    {
        // 1. Invalidate every enqueued-but-unfired deferred submission of
        //    this enable before anything else reads the transport state.
        $this->asyncGeneration->bump(AsyncGeneration::LIFECYCLE);

        // 2. Tear the client down — capture-then-null so a re-entrant or
        //    double disable can never close the same client twice.
        $client = $this->asyncClient;
        $this->asyncClient = null;
        if ($client !== null) {
            try {
                self::closeAsyncClient($client);
            } catch (\Throwable $t) {
                $this->logger->debug('Last.fm async HTTP client close failed', [
                    'error' => LogSafety::boundedMessage($t),
                ]);
            }
        }

        // 3. The transport died with the client it rode.
        $this->asyncTransportLive = false;

        $scrobbler = $this->scrobbler;
        $this->scrobbler = null;
        if ($scrobbler === null) {
            return;
        }
        try {
            $dispositions = $scrobbler->pendingDispositions();
            $this->logger->info('Last.fm plugin disabled — pending scrobble state', [
                'in_process_queued' => $dispositions['in_process'],
                'durable_queued'    => $dispositions['durable_queued'],
            ]);
        } catch (\Throwable $t) {
            $this->logger->debug('Last.fm pending-scrobble disposition log failed', [
                'error' => LogSafety::boundedMessage($t),
            ]);
        }
    }

    /**
     * Close a {@see \Workerman\Http\Client} and every pooled connection it
     * holds — the teardown the vendor package never exposes as one call.
     *
     * Three resources outlive the object if this is skipped, and one of them
     * is worse than a leak:
     *
     *  - the pool's 1-second `Timer::add` connection-check timer (started on
     *    the first fetch, keyed by the pool). It is deleted FIRST of the
     *    connection legs, so it can never tick against half-dead state;
     *  - the idle + using connection maps, whose sockets stay open against
     *    api.audioscrobbler.com for the keepalive window;
     *  - the client's per-address REQUEST QUEUE — the re-dispatch edge. The
     *    client registers `process()` as the pool's `idle` listener, and
     *    `recycle()` emits `idle`; an unexpected close routes through
     *    Request::onUnexpectClose → the request's error arm →
     *    recycleConnectionFromRequest → recycle(). So naively closing a
     *    connection can make the vendor dispatch the NEXT queued POST — a
     *    credential-bearing request fired after disable, exactly what
     *    lastfm-018 is about. Teardown therefore (a) removes every listener on
     *    the pool, cutting the recycle→process edge outright, then (b) settles
     *    every queued task's own error callback and empties the queue, so a
     *    task that never got a socket reports its failure instead of
     *    silently waiting out the caller's rendezvous ceiling.
     *
     * Settling through the error callback is the vendor's own coroutine-mode
     * shape (`Client::deferError` calls it directly when `is_coroutine` is
     * set, deferring a Timer add otherwise — and this teardown is deleting
     * timers, not adding them). The awaiting runner sees its zero-status
     * transport arm, which is the truth: the POST did not go out. In durable
     * mode that releases the claim, so the listen re-admits on the next
     * event; the pair is never marked scrobbled by a request that was never
     * made.
     *
     * Static analysis cannot see the vendor's protected shape (this package
     * must load without it changing), so every hop is type-guarded and the
     * whole leg degrades to a debug line rather than throwing out of a
     * disable.
     *
     * @internal Exposed for the S-lastfm-017 teardown pins; not a public API.
     */
    public static function closeAsyncClient(\Workerman\Http\Client $client): void
    {
        $poolProp = new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool');
        $pool = $poolProp->getValue($client);
        if (!$pool instanceof \Workerman\Http\ConnectionPool) {
            // A vendor build whose pool is absent or of another shape has
            // nothing this routine can close; the client object itself dies
            // with the field reset in onDisable().
            return;
        }

        // (a) Cut the recycle -> process re-dispatch edge before touching a
        // single socket. Every listener goes, not just `idle`: this client is
        // being discarded, so no pool event of any kind may reach it again —
        // and the vendor's own signature types the name parameter as null,
        // which is the all-listeners form.
        $pool->removeAllListeners();

        // (b) Settle and drop everything still queued behind a socket.
        $queueProp = new \ReflectionProperty(\Workerman\Http\Client::class, 'queue');
        /** @var array<string, list<array{url: string, address: string, options: array<string, mixed>}>> $queue */
        $queue = $queueProp->getValue($client);
        $queueProp->setValue($client, []);
        $abandoned = new \RuntimeException('Last.fm async HTTP client closed by plugin disable before dispatch');
        foreach ($queue as $tasks) {
            foreach ($tasks as $task) {
                $error = $task['options']['error'] ?? null;
                if (is_callable($error)) {
                    try {
                        $error($abandoned);
                    } catch (\Throwable) {
                        // A completion hook's own defect must not strand the
                        // rest of the teardown; the task is dropped either way.
                    }
                }
            }
        }

        $timerProp = new \ReflectionProperty($pool, 'timer');
        $timerId = $timerProp->getValue($pool);
        if (is_int($timerId) && $timerId !== 0) {
            \Workerman\Timer::del($timerId);
            $timerProp->setValue($pool, 0);
        }

        foreach (['idle', 'using'] as $bucketName) {
            $bucketProp = new \ReflectionProperty($pool, $bucketName);
            /** @var array<string, array<int, \Workerman\Connection\AsyncTcpConnection>> $bucket */
            $bucket = $bucketProp->getValue($pool);
            foreach ($bucket as $address => $connections) {
                foreach ($connections as $connection) {
                    try {
                        $connection->close();
                    } catch (\Throwable) {
                        // A socket already dead is exactly what a teardown
                        // expects; the address is dropped from the bucket
                        // either way, so nothing leaks onward.
                    }
                }
                unset($bucket[$address]);
            }
            $bucketProp->setValue($pool, $bucket);
        }
    }

    /**
     * Subscriptions returned to the loader:
     *  - `PlaybackStarted::class` → `LastfmScrobbler::onPlaybackStarted`
     *  - `PlaybackStopped::class` → `LastfmScrobbler::onPlaybackStopped`
     *
     * Returns an empty array when the plugin failed to enable, ensuring
     * the loader subscribes nothing.
     *
     * Request-path posture (004): the host dispatches these synchronously
     * inside the playback request. A stop event therefore performs no
     * session SELECT or track resolve for a pair with an already-decided
     * verdict, and its replay leg runs only after the session gate admits
     * the event's own user — admitting at most one queued submission under
     * the count + total-time drain windows. The shipped S-lastfm-04b leg
     * closes the finding: where the async transport is live and a
     * coroutine scheduler is reachable, the submission itself is handed
     * off (fire-and-forget) and no verdict is awaited on the request at
     * all — the completion callback settles it under the same queueing,
     * breaker and purge laws. On hosts without that transport (only a
     * stripped or partially-deployed install, since phlix-lastfm-006 made
     * the package a runtime require) submissions stay inline on the
     * worker, bounded by the pacing floor.
     *
     * @return array<class-string, callable>
     */
    public function subscribedEvents(): array
    {
        if ($this->scrobbler === null) {
            return [];
        }
        $scrobbler = $this->scrobbler;
        return [
            PlaybackStarted::class => static function (PlaybackStarted $event) use ($scrobbler): void {
                $scrobbler->onPlaybackStarted($event);
            },
            PlaybackStopped::class => static function (PlaybackStopped $event) use ($scrobbler): void {
                $scrobbler->onPlaybackStopped($event);
            },
        ];
    }

    /**
     * @return string The plugin type ('scrobbler').
     */
    public function getPluginType(): string
    {
        return self::PLUGIN_TYPE;
    }

    /**
     * @return string The plugin name ('lastfm').
     */
    public function getPluginName(): string
    {
        return self::PLUGIN_NAME;
    }

    /**
     * Resolve the durable {@see LastfmPlaybackStateStore} from the
     * container, or null when no MySQL connection can back it.
     *
     * Boot-safe by construction: resolving the store hands over a live
     * `Connection` reference but issues ZERO queries — the schema-ensure
     * hook (deferred to the first event, see
     * {@see self::makeSchemaEnsurer()}) creates the playback-state tables
     * before the store's first write. The concrete MySQL store's required
     * constructor parameter is the host-bound {@see Connection} and its
     * cipher seam is optional (defaulted, so PHP-DI skips it), hence
     * autowiring resolves it wherever a connection binding exists (the
     * production container does) — durable mode needs NO explicit
     * registration and activates at deploy. Where the host also carries
     * cipher key material ({@see self::CIPHER_KEY_ENV}) the store is
     * rebinded so the retry queue envelopes its session key exactly like
     * the sessions table does; every degradation path keeps the
     * container-resolved, cipher-less store byte-identical. Only hosts
     * without that binding (minimal or test containers) degrade to the
     * plugin's honest process-local mode rather than refusing to enable:
     * scrobbling keeps working exactly as it did before durable state
     * existed.
     */
    private function resolvePlaybackState(ContainerInterface $container): ?LastfmPlaybackStateStore
    {
        try {
            $store = $container->get(LastfmMysqlPlaybackStateStore::class);
        } catch (\Throwable $e) {
            $this->logger->debug('Last.fm playback state store unavailable — using in-process state', [
                'error' => LogSafety::boundedMessage($e),
            ]);
            return null;
        }

        if (!$store instanceof LastfmPlaybackStateStore) {
            return null;
        }

        return $this->wireStoreTokenCipher($container, $store);
    }

    /**
     * Rebind a resolved playback-state store onto the host cipher when one
     * is configured, else hand it back untouched — the queue half of the
     * at-rest story PLATE2-LASTFM-CIPHER left half-met (the retry queue
     * persisted the SAME session key the sessions table had just started
     * enveloping).
     *
     * Fail-closed by construction, mirroring {@see self::wireTokenCipher()}
     * statement for statement: a foreign store implementation bound at the
     * concrete class id passes through untouched (this plugin only rewrites
     * what it owns, and its cipher posture is unverifiable — the posture
     * warning stays silent for it); no key material short-circuits to the
     * cipher-less store WITHOUT touching the container again (the
     * boot-safety pins on container traffic hold on that path); a keyed
     * host whose {@see Connection} binding is missing or foreign degrades
     * back to the cipher-less store with a debug breadcrumb AND records the
     * arm on {@see self::$durableStoreUnkeyedArm}, because that store then
     * rests the session key plaintext exactly like the no-key arms do —
     * lastfm-017's family, reached by a different road (round-1 minor
     * finding). Construct-only on all paths — the WIRE step's zero-query
     * law holds; the one sanctioned boot-I/O exception is the file tier of
     * {@see self::resolveTokenCipher()} (a local include of a host-owned
     * config file; see the class docblock and the amendment note against
     * `.claude/rules/plugin-lifecycle.md:20-22`).
     */
    private function wireStoreTokenCipher(ContainerInterface $container, LastfmPlaybackStateStore $store): LastfmPlaybackStateStore
    {
        if (!$store instanceof LastfmMysqlPlaybackStateStore) {
            return $store;
        }

        $cipher = $this->resolveTokenCipher();
        if ($cipher === null) {
            $this->durableStoreUnkeyedArm = 'resolution';

            return $store;
        }

        try {
            $db = $container->get(Connection::class);
        } catch (\Throwable $e) {
            $this->durableStoreUnkeyedArm = 'connection-unbound';
            $this->logger->debug('Last.fm playback state cipher wiring skipped: no Connection binding for a keyed rebind — the scrobble queue stays cipher-less', [
                'error' => LogSafety::boundedMessage($e),
            ]);
            return $store;
        }

        if (!$db instanceof Connection) {
            $this->durableStoreUnkeyedArm = 'connection-foreign';
            $this->logger->debug('Last.fm playback state cipher wiring skipped: Connection binding is not a Workerman MySQL Connection — the scrobble queue stays cipher-less');

            return $store;
        }

        return new LastfmMysqlPlaybackStateStore($db, $cipher);
    }

    /**
     * Resolve a {@see LastfmSessionRepository} from the container, or
     * null if the binding is missing. When the host carries cipher key
     * material (file-first: the host's config/scrobblers/trakt.php, else
     * {@see self::CIPHER_KEY_ENV} — usable key) the repository is
     * re-constructed over the host's {@see Connection} binding with the
     * shared SSOT cipher so session keys are wrapped at rest; every
     * degradation path keeps the container-resolved, cipher-less
     * repository (byte-identical legacy behavior). Construct-only on all
     * paths — the WIRE step's zero-query law holds; the file tier is the
     * one sanctioned boot-I/O exception (local include of a host-owned
     * config file, never DB or network; see the class docblock and the
     * amendment note against `.claude/rules/plugin-lifecycle.md:20-22`).
     */
    private function resolveSessions(ContainerInterface $container): ?LastfmSessionRepository
    {
        try {
            $sessions = $container->get(LastfmSessionRepository::class);
        } catch (\Throwable $e) {
            $this->logger->debug('Last.fm session repository lookup failed', [
                'error' => LogSafety::boundedMessage($e),
            ]);
            return null;
        }
        if (!$sessions instanceof LastfmSessionRepository) {
            return null;
        }

        return $this->wireTokenCipher($container, $sessions);
    }

    /**
     * Rebind a resolved repository onto the host cipher when one is
     * configured, else hand it back untouched.
     *
     * Fail-closed by construction: no key material (or an unusable value,
     * which shared {@see \Phlix\Shared\Security\SodiumTokenCipher::fromConfig()}
     * maps to null with one operator warning through the injected logger)
     * short-circuits to the cipher-less repository WITHOUT touching the
     * container again — the boot-safety pins on container traffic hold on
     * that path. With a usable key, a missing or foreign {@see Connection}
     * binding degrades back to the cipher-less repository with a single
     * debug line; nothing here queries, throws, or crashes boot.
     */
    private function wireTokenCipher(ContainerInterface $container, LastfmSessionRepository $sessions): LastfmSessionRepository
    {
        $cipher = $this->resolveTokenCipher();
        if ($cipher === null) {
            return $sessions;
        }

        try {
            $db = $container->get(Connection::class);
        } catch (\Throwable $e) {
            $this->logger->debug('Last.fm session repository cipher wiring skipped: no Connection binding for a keyed rebind — sessions stay cipher-less', [
                'error' => LogSafety::boundedMessage($e),
            ]);
            return $sessions;
        }

        if (!$db instanceof Connection) {
            $this->logger->debug('Last.fm session repository cipher wiring skipped: Connection binding is not a Workerman MySQL Connection — sessions stay cipher-less');
            return $sessions;
        }

        return new LastfmSessionRepository($db, $cipher);
    }

    /**
     * Build the shared SSOT cipher from the host's key material —
     * file-first, env-fallback, mirroring the server's delegation idiom
     * (phlix-server src/Server/Core/Application.php resolves
     * `token_encryption_key` out of TraktOperatorConfig::load()
     * (config/scrobblers/trakt.php) and falls back to getenv(); the
     * shipped file seeds that entry from TRAKT_TOKEN_ENCRYPTION_KEY at
     * include time, so env-provisioned installs resolve byte-identically
     * while file-literal operators — invisible to the old getenv-only
     * read, finding lastfm-017 — are reached too). S-lastfm-016 recorded
     * the file-first decision; the README leg folds into S-lastfm-007.
     * Empty/unset material normalizes to null at the CALLER, the
     * class_exists guard keeps hosts without the shared security
     * component cipher-less rather than fatal, and fromConfig() itself
     * never throws — an unusable key value warns once through the shared
     * throttle and returns null. Memoized per enable
     * ({@see self::$cipherResolution}) so both wire legs and the
     * enable-time posture warning share one resolution. The file tier's
     * include is the ONE sanctioned exception to this plugin's boot I/O
     * law (`.claude/rules/plugin-lifecycle.md:20-22`): a local read of a
     * host-owned config file — the same trust surface the server itself
     * includes — never DB, never network; see the class docblock for the
     * S-lastfm-016 decision record and the booked rule-file amendment.
     */
    private function resolveTokenCipher(): ?TokenCipherInterface
    {
        return $this->cipherResolution()[0];
    }

    /**
     * The memoized cipher verdict: the cipher (or null) plus the arm
     * that produced it, for the log line. Arms:
     *  - `keyed`          — cipher built from the file tier;
     *  - `keyed-env`      — cipher built from the env fallback tier;
     *  - `unset`          — env genuinely unset and no usable file value;
     *  - `empty`          — env present but empty and no usable file value;
     *  - `unreadable`     — the host file tier exists but this process
     *                       cannot read it (permission problem on a file
     *                       that may well carry a key — round-1 minor
     *                       finding: name the real failure, not "carries
     *                       no token_encryption_key");
     *  - `missing-class`  — the shared cipher class is not loadable here;
     *  - `unusable`       — fromConfig() rejected the configured value
     *                       (the shared class warned once on its throttle).
     *
     * @return array{0: ?TokenCipherInterface, 1: string}
     */
    private function cipherResolution(): array
    {
        if ($this->cipherResolution !== null) {
            return $this->cipherResolution;
        }

        [$fileKey, $fileUnreadable] = $this->readHostFileTier();
        $envRaw = getenv(self::CIPHER_KEY_ENV);

        if ($fileKey !== null) {
            $key = $fileKey;
            $keyedArm = 'keyed';
        } elseif (is_string($envRaw) && $envRaw !== '') {
            $key = $envRaw;
            $keyedArm = 'keyed-env';
        } else {
            $key = null;
            // No material anywhere: name WHY — a found-but-unreadable
            // file outranks the env distinction (the operator's real
            // failure), else "never set it" vs "set it to the empty
            // string" for the log line.
            $keyedArm = $fileUnreadable ? 'unreadable' : ($envRaw === false ? 'unset' : 'empty');
        }

        if ($key === null) {
            return $this->cipherResolution = [null, $keyedArm];
        }

        if (!class_exists(\Phlix\Shared\Security\SodiumTokenCipher::class)) {
            return $this->cipherResolution = [null, 'missing-class'];
        }

        $cipher = \Phlix\Shared\Security\SodiumTokenCipher::fromConfig($key, null, $this->logger);

        return $this->cipherResolution = [$cipher, $cipher !== null ? $keyedArm : 'unusable'];
    }

    /**
     * Loud, once-per-enable operator notice that the durable retry queue
     * was handed to the scrobbler WITHOUT a cipher, so the session key it
     * persists rests in plaintext. Legal steady state (the estate accepts
     * plaintext at rest — INTEG-010), silent-partial-activation is not
     * (finding lastfm-017). The gate is {@see self::$durableStoreUnkeyedArm}
     * — the STORE's actual posture — not the ladder's verdict: a keyed
     * host whose Connection binding is missing or foreign degrades the
     * durable store to cipher-less too, and that arm rests plaintext just
     * the same (round-1 minor finding). Names the failed arm so the
     * operator learns WHAT to fix. No-op when the store carries a cipher,
     * when no durable store is active, or when the store is a foreign
     * implementation whose posture this plugin cannot inspect. On the
     * unusable arm the shared cipher's own throttle adds a second
     * once-per-channel line — "exactly one" is the plugin-side count.
     */
    private function warnDurableCipherless(): void
    {
        $arm = match ($this->durableStoreUnkeyedArm) {
            'connection-unbound' => 'connection-unbound',
            'connection-foreign' => 'connection-foreign',
            'resolution'         => $this->cipherResolution()[1],
            default              => null,
        };
        if ($arm === null) {
            return;
        }

        $armReason = match ($arm) {
            'empty'              => self::CIPHER_KEY_ENV . ' is set but empty and the host ' . self::HOST_CIPHER_CONFIG . ' tier carries no token_encryption_key',
            'unreadable'         => 'the host ' . self::HOST_CIPHER_CONFIG . ' file exists but is NOT READABLE by this process, so its token_encryption_key entry could not be read (fix the permissions, or set ' . self::CIPHER_KEY_ENV . ')',
            'missing-class'      => 'the shared cipher class ' . \Phlix\Shared\Security\SodiumTokenCipher::class . ' is not loadable in this host',
            'unusable'           => 'the configured key was rejected by the shared cipher (it warned once on its own throttle)',
            'connection-unbound' => 'a usable key resolved but the host binds no Workerman MySQL Connection, so the durable store could not be rebound onto the cipher',
            'connection-foreign' => 'a usable key resolved but the host Connection binding is not a Workerman MySQL Connection, so the durable store could not be rebound onto the cipher',
            default              => 'no key material: ' . self::CIPHER_KEY_ENV . ' is unset and the host ' . self::HOST_CIPHER_CONFIG . ' tier carries no token_encryption_key',
        };

        $this->logger->warning(
            'Last.fm durable playback state is active with NO token cipher — session keys persist PLAINTEXT at rest: '
            . $armReason
            . '. Set ' . self::CIPHER_KEY_ENV . ' or the token_encryption_key entry in the host '
            . self::HOST_CIPHER_CONFIG . ' to envelope them.',
            ['cipher_arm' => $arm]
        );
    }

    /**
     * Read the `token_encryption_key` entry from the host's
     * config/scrobblers/trakt.php — the file tier of the ladder. Returns
     * [value-or-null, found-but-unreadable]: the non-empty string value,
     * or null with false for an absent file / absent-or-empty entry /
     * non-array return, or null with TRUE when the file exists but this
     * process cannot read it — `is_readable` is checked BEFORE the include
     * so a permission problem neither emits a PHP warning in the boot path
     * nor gets misreported to the operator as "the tier carries no
     * token_encryption_key" (round-1 minor finding). The include is a
     * local config read of a host-owned file — the one sanctioned boot-I/O
     * exception (see the class docblock and the amendment note against
     * `.claude/rules/plugin-lifecycle.md:20-22`), the same trust surface
     * the server's own wiring includes, never DB or network, and a throw
     * degrades to the env tier rather than crashing the WIRE step.
     *
     * @return array{0: ?string, 1: bool}
     */
    private function readHostFileTier(): array
    {
        $file = $this->cipherConfigFile ?? $this->discoverHostCipherConfig();
        if ($file === null || !is_file($file)) {
            return [null, false];
        }

        if (!is_readable($file)) {
            return [null, true];
        }

        try {
            /** @var mixed $loaded */
            $loaded = include $file;
        } catch (\Throwable) {
            return [null, false];
        }

        if (!is_array($loaded)) {
            return [null, false];
        }

        $raw = $loaded['token_encryption_key'] ?? null;

        return [is_string($raw) && $raw !== '' ? $raw : null, false];
    }

    /**
     * Locate the host's trakt operator-config file by walking up from
     * this file's directory: both shipped install shapes — the plugins-dir
     * install (<srv>/var/plugins/<pkg>/src) and the vendored install
     * (<srv>/vendor/detain/<pkg>/src) — are four components deep, so the
     * host root is candidate 4 for each; the walk still probes every level
     * nearest-first, bounded by {@see self::HOST_CONFIG_MAX_UPLEVELS},
     * because the shipped trakt plugin's documented fixed-depth dead-path
     * trap is the reason to ladder at all rather than bet on one depth —
     * and the reason the cap stops AT the host root instead of one level
     * above it (an unrelated parent tree's config file must never key
     * these rows). In a bare estate checkout (no host root above) nothing
     * matches and the tier is simply absent — env-only resolution, as
     * before.
     */
    private function discoverHostCipherConfig(): ?string
    {
        for ($up = 1; $up <= self::HOST_CONFIG_MAX_UPLEVELS; $up++) {
            $candidate = dirname(__DIR__, $up) . '/' . self::HOST_CIPHER_CONFIG;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Build a DEFERRED, idempotent schema-ensure hook.
     *
     * The returned closure is handed to the {@see LastfmScrobbler}, which
     * invokes it (guarded until it succeeds once) on the FIRST playback
     * event it processes — NOT at boot/enable. This is the boot-safety
     * split: migrations can no longer run in `onEnable()` — the charter
     * (`.claude/rules/plugin-lifecycle.md:20-22`) forbids file-based
     * config reads and I/O there, and S-lastfm-016's file-first cipher
     * tier is the ONE sanctioned exception to it (a local include of a
     * host-owned config file, never DB, never network, never a query; see
     * the class docblock). The rule-file amendment naming that exception
     * on the charter's own face is booked as its own step, not silently
     * rewritten here.
     *
     * When invoked, the closure resolves a {@see LastfmMigrationRunner}
     * from the container and calls {@see LastfmMigrationRunner::run()}. The
     * migration itself is `CREATE TABLE IF NOT EXISTS` behind a SHOW TABLES
     * pre-check, so it is safe to call repeatedly (idempotent) and safe
     * under the concurrent workers that each ensure on their own first
     * event. If the runner is not registered (e.g. test environments) the
     * hook is a silent no-op — that is the "schema managed elsewhere"
     * verdict, so it counts as ensured.
     *
     * Failure posture (LFM-13): a runner/container throw is logged for
     * context and RE-THROWN. Swallowing it here would let the scrobbler
     * mark the schema ensured after a failed run — every later DB access
     * would then hit the missing table with the one-shot guard already
     * pinned. Re-throwing keeps the guard unset and lets the scrobbler
     * latch its not-ready cooldown (lastfm-026), so the retry waits out the
     * backoff window instead of replaying per event; the throw is contained
     * by the scrobbler's handler boundary, so the worst case is one dropped
     * event plus its warning line.
     *
     * S-lastfm-004 (finding phlix-lastfm-003): once the ensure has
     * succeeded — the tables provably exist — the closure runs the
     * enable-time orphan leg over the durable store handed in. The host's
     * uninstall performs zero table handling (no down() is ever invoked),
     * so a reinstall can inherit the previous install's playback-state
     * rows, whose stale `done`/`terminal` verdicts silently suppress new
     * identical listens until the 24 h TTL sweep. Detection warns by
     * default; rows are deleted ONLY behind the explicit
     * `cleanup_orphan_state` opt-in (see
     * {@see self::handleOrphanDurableState()}). It rides the ensure leg
     * rather than `onEnable()` itself because that is where the repo's
     * boot-safety law permits a query, and it is contained: an orphan-leg
     * throw never unwinds a succeeded schema ensure.
     *
     * @param (LastfmPlaybackStateStore|null) $playbackState the durable
     *        store resolved by {@see self::resolvePlaybackState()}, or
     *        null when this host runs process-local.
     *
     * @return callable(): void
     */
    private function makeSchemaEnsurer(ContainerInterface $container, ?LastfmPlaybackStateStore $playbackState): callable
    {
        $logger = $this->logger;
        $handleOrphans = function () use ($playbackState): void {
            $this->handleOrphanDurableState($playbackState);
        };

        return static function () use ($container, $logger, $handleOrphans): void {
            if (!$container->has(LastfmMigrationRunner::class)) {
                $logger->debug('Last.fm migration runner not registered in container, skipping');

                // No runner means "schema managed elsewhere" — the tables
                // are already the host's business, so the orphan leg still
                // runs (it needs only the store, not the runner).
                $handleOrphans();

                return;
            }
            try {
                /** @var LastfmMigrationRunner $runner */
                $runner = $container->get(LastfmMigrationRunner::class);
                $runner->run();
            } catch (\Throwable $e) {
                $logger->warning(
                    'Last.fm migration runner failed — schema ensure stays pending for the next event',
                    ['error' => LogSafety::boundedMessage($e)]
                );
                throw $e;
            }
            $handleOrphans();
            $logger->debug('Last.fm migrations completed (deferred, first-use)');
        };
    }

    /**
     * Enable-time orphan leg (S-lastfm-004, finding phlix-lastfm-003).
     *
     * The migration `down()` legs cannot be relied on for cleanup: the
     * host's uninstall path does zero table handling and never invokes
     * them, and the sessions `down()` is deliberately a no-op because
     * `lastfm_sessions` is host-owned (see
     * {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::down()}).
     * A box that uninstalled and reinstalled this plugin therefore wakes
     * up holding the previous install's `lastfm_playback_start` /
     * `lastfm_scrobble_claim` rows. That is not merely untidy: a stale
     * `done` or `terminal` verdict on a (session, item) pair makes the
     * scrobbler refuse the identical listen, and the refusal is silent —
     * it clears only when the 24 h TTL ages the row out.
     *
     * Posture, per the acceptance rule: default KEEP + warn. The warning
     * names both row counts and the opt-in that would clear them, so the
     * operator sees the condition instead of its symptom. Only when
     * `cleanup_orphan_state` is explicitly true does this delete, and
     * what it deletes is the plugin's OWN two tables and nothing else —
     * never `lastfm_sessions`.
     *
     * "From a previous install" is a COMPARISON, not a count (S-lastfm-004
     * r1, critical 1 + major 1): the leg first reads the host's
     * `plugins.installed_at` for this manifest as the install floor
     * ({@see LastfmMysqlPlaybackStateStore::installFloorAt()}), and only
     * rows provably stamped below that floor AND still able to bite a new
     * listen are counted ({@see LastfmMysqlPlaybackStateStore::orphanDurableStateCounts()})
     * and removed ({@see LastfmMysqlPlaybackStateStore::clearOrphanDurableState()}).
     * A normal restart of an active box therefore counts 0 and stays
     * silent instead of logging a false diagnosis, and the opt-in can no
     * longer cost a live box its pending retry queue or its in-window
     * resume offsets — the states the r1 verdict named as the damage. When
     * no provable floor exists (no host `plugins` row, an unreadable
     * answer, a floor the DB cannot place in its own past) the leg stands
     * DOWN at debug level: an undiagnosable box is not an orphaned box, and
     * guessing here is what deletes live rows.
     *
     * Contained by design: this leg is housekeeping on top of a
     * succeeded schema ensure, so a throw here is logged and swallowed
     * rather than re-thrown — re-throwing would reset the scrobbler's
     * one-shot guard and replay the DDL legs on the next event. The
     * cleanup itself is transactional inside the store, so a throw from it
     * means nothing was removed; the containment line says so instead of
     * the pre-r1 wording that could be false on a half-applied delete.
     */
    private function handleOrphanDurableState(?LastfmPlaybackStateStore $store): void
    {
        if (!$store instanceof LastfmMysqlPlaybackStateStore) {
            // Process-local hosts keep no durable rows, and a foreign
            // store implementation has no orphan vocabulary this plugin
            // owns. Nothing to detect, nothing to delete.
            return;
        }

        try {
            $installFloor = $store->installFloorAt(self::HOST_ROW_NAME);
            if ($installFloor === null) {
                $this->logger->debug('Last.fm orphan-state leg stood down — no host install marker to compare durable rows against', [
                    'plugin_row' => self::HOST_ROW_NAME,
                ]);

                return;
            }

            $counts = $store->orphanDurableStateCounts($installFloor);
            $orphanRows = $counts['claim'] + $counts['start'];
            if ($orphanRows === 0) {
                return;
            }

            if (!$this->config->cleanupOrphanState) {
                $this->logger->warning('Last.fm durable playback state from a previous install detected — rows kept (set cleanup_orphan_state=true to delete them; stale verdicts suppress identical listens until the 24h TTL)', [
                    'claim_rows'    => $counts['claim'],
                    'start_rows'    => $counts['start'],
                    'install_floor' => $installFloor,
                ]);

                return;
            }

            $deleted = $store->clearOrphanDurableState($installFloor);
            $this->logger->warning('Last.fm cleared durable playback state left by a previous install (cleanup_orphan_state opt-in)', [
                'rows_deleted'   => $deleted['claim'] + $deleted['start'],
                'claims_deleted' => $deleted['claim'],
                'starts_deleted' => $deleted['start'],
                'claim_rows'     => $counts['claim'],
                'start_rows'     => $counts['start'],
                'install_floor'  => $installFloor,
            ]);
        } catch (\Throwable $t) {
            $this->logger->warning('Last.fm orphan-state leg failed — no orphan cleanup committed (the cleanup leg is transactional, so a throw rolls it back; verify the row counts if the error names a rollback failure)', [
                'error' => LogSafety::boundedMessage($t),
            ]);
        }
    }

    /**
     * Build the track-metadata resolver. We deliberately do not require
     * a hard dependency on `ItemRepository` so plugin tests can stub it.
     *
     * Duration and artist are sourced from `metadata_json` (finding
     * lastfm-001, S-lastfm-001): the host resolves tracks through
     * `ItemRepository::findById()`, which is `SELECT * FROM media_items`
     * hydrated by `hydrateItem()` (phlix-server
     * src/Media/Library/ItemRepository.php:327-345, :4114-4123) — and the
     * media_items table (phlix-server migrations/001_initial_schema.sql:40-55
     * plus every later ADD COLUMN leg) carries NO duration column and NO
     * artist column. `duration_ticks` exists only on playback_state /
     * watch_history, so the pre-fix read of `$row['duration_ticks']` was
     * always null on a real host row → `meetsScrobbleRules` refused the
     * null → scrobbles never dispatched; the adjacent `$row['artist']`
     * belt was never populated either. Durations live in metadata_json
     * under the ingestor's key: `duration_seconds` (MediaScanner probe
     * arm), `duration_secs` (AudioScanner music arm, float-valued) or
     * `duration_ms` (audiobook ingest). They are mapped through the
     * package's single unit naming ({@see PlaybackTicks}): seconds are
     * converted to ticks and back via {@see PlaybackTicks::fromSeconds()}
     * / {@see PlaybackTicks::toSeconds()}, so a float-seconds value
     * truncates toward zero exactly like a tick count and a future
     * contract change stays one file. An unparsed / absent / non-numeric /
     * non-positive duration stays null — the honest "unknown" arm the
     * scrobbler refuses, never an invented length.
     *
     * @return callable(string): ?array{title: string, artist: string, album: ?string, duration_seconds: ?int}
     */
    private function resolveTrackResolver(ContainerInterface $container): callable
    {
        try {
            /** @var mixed $repoRaw */
            $repoRaw = $container->get(ItemRepository::class);
        } catch (\Throwable) {
            $repoRaw = null;
        }
        if ($repoRaw instanceof ItemRepository === false) {
            return static fn (string $_id) => null;
        }
        $repo = $repoRaw;
        return static function (string $mediaItemId) use ($repo): ?array {
            $row = $repo->findById($mediaItemId);
            if ($row === null) {
                return null;
            }
            /** @var array<string, mixed> $meta */
            $meta = is_array($row['metadata'] ?? null) ? $row['metadata'] : [];
            if ($meta === [] && is_string($row['metadata_json'] ?? null)) {
                // Defensive leg: the host always hands over hydrateItem()'s
                // decoded `metadata`, but the seat's acceptance names
                // metadata_json as the source — a raw SELECT * row must map
                // through the JSON column too rather than resolve to null.
                /** @var mixed $decoded */
                $decoded = json_decode($row['metadata_json'], true);
                $meta = is_array($decoded) ? $decoded : [];
            }
            $title = is_string($row['name'] ?? null) ? $row['name'] : null;
            // metadata_json only: media_items has no `artist` column, so the
            // old top-level belt was dead code (finding lastfm-001).
            $artist = is_string($meta['artist'] ?? null) ? $meta['artist'] : null;
            if ($title === null || $artist === null) {
                return null;
            }
            $durationTicks = self::metadataDurationTicks($meta);
            $album = is_string($meta['album'] ?? null) ? $meta['album'] : null;
            return [
                'title'            => $title,
                'artist'           => $artist,
                'album'            => $album,
                'duration_seconds' => $durationTicks === null ? null : PlaybackTicks::toSeconds($durationTicks),
            ];
        };
    }

    /**
     * The item's duration from metadata_json, expressed in host ticks
     * ({@see PlaybackTicks}), or null when the ingestors never recorded one.
     *
     * Key order is the ingestors' precedence: `duration_seconds`
     * (MediaScanner probe + re-probe legs) before `duration_secs`
     * (AudioScanner, float-valued) before `duration_ms` (audiobook
     * chapters). Numeric values count; non-numeric or non-positive values
     * fall through to the next key and then to null, because an unknown
     * duration is the arm {@see LastfmScrobbler::meetsScrobbleRules()}
     * refuses — a guessed one would write false history.
     *
     * @param array<string, mixed> $meta
     */
    private static function metadataDurationTicks(array $meta): ?int
    {
        $seconds = null;
        foreach (['duration_seconds', 'duration_secs'] as $key) {
            $raw = $meta[$key] ?? null;
            if (is_numeric($raw) && (float) $raw > 0) {
                $seconds = (float) $raw;
                break;
            }
        }
        if ($seconds === null) {
            $ms = $meta['duration_ms'] ?? null;
            if (is_numeric($ms) && (float) $ms > 0) {
                $seconds = ((float) $ms) / 1000.0;
            }
        }
        if ($seconds === null) {
            return null;
        }
        if ($seconds > (PHP_INT_MAX / PlaybackTicks::TICKS_PER_SECOND)) {
            // Absurdly large value (e.g. a scientific-notation string the
            // cast would wrap): refuse rather than overflow into a wrong
            // positive duration.
            return null;
        }

        // Whole seconds, truncated toward zero — the same conservative
        // direction PlaybackTicks::toSeconds() documents for ticks, so a
        // float-seconds ingestor value never rounds up into an extra
        // played second.
        return PlaybackTicks::fromSeconds((int) $seconds);
    }

    /**
     * Cooperative-wait ceiling (seconds) for the async rendezvous.
     *
     * S-lastfm-018 (phlix-lastfm-037): this MUST be at least one FULL
     * request budget — connect + transfer timeout — plus a margin, and it is
     * now COMPOSED from the transport's own constants so it can never drift
     * below them the way the old hand-written `12.0` did (12 < 3 + 10 = 13,
     * so a single hung request could make the bounded wait resolve as a
     * synthetic transport failure while the request was still live, letting
     * a late verdict race the fallback). The margin absorbs scheduler
     * jitter around the pop.
     */
    private const HTTP_MAX_WAIT_SECONDS = LastfmApi::MAX_REQUEST_BUDGET_SECONDS + 2.0;

    /**
     * Memoized per-class coroutine-context probes (phlix-lastfm-035) — see
     * {@see self::coroutineContextProbe()}.
     *
     * @var array<string, callable(): bool>
     */
    private static array $coroutineProbes = [];

    /**
     * Memoized push/pop ReflectionMethod pair for the coroutine channel
     * rendezvous, keyed by channel class (phlix-lastfm-035) — see
     * {@see self::defaultRendezvous()}.
     *
     * @var array<string, array{0: \ReflectionMethod, 1: \ReflectionMethod}>
     */
    private static array $channelMethods = [];

    /**
     * Build the HTTP runner the scrobbler dispatches through.
     *
     * workerman/http-client is a RUNTIME require as of phlix-lastfm-006
     * (S-lastfm-14): hosts install plugins with `composer install --no-dev`,
     * so while the package sat in require-dev the production path was
     * silently the blocking stream runner below. With the promotion, every
     * spec-compliant install gets the cooperative path.
     *
     * The class_exists() belt stays as defense-in-depth: a stripped or
     * partially-deployed autoload must still fail soft to a working
     * transport rather than fatal the worker at enable.
     *
     * TLS verification is EXPLICITLY strict — {@see self::asyncClientOptions()}
     * replaces the vendor's insecure default context; see the reasoning
     * pinned there and in the tests.
     *
     * No-cooperative-context posture (a documented degraded arm, never the
     * production default): {@see self::contextGatedRunner()} re-probes the
     * coroutine context per dispatch — the memoized probe re-reads the
     * answer every call (phlix-lastfm-035), so a drain whose execution
     * crosses a coroutine boundary routes each subsequent scrobble freshly
     * — and sends each one to the async rendezvous runner or the blocking
     * stream runner. A strict "refuse to dispatch and leave it queued" rule
     * was considered for this arm and rejected: the gate cannot tell whether
     * Swoole's runtime hooks are active, and without that capability probe a
     * refusal would drop deliverable scrobbles to protect a worker that may
     * not be obstructed at all. Revisit only if the host exposes a
     * hook-support flag. What bounds the degraded arm is the machinery that
     * shipped alongside it: the durable cross-worker queue
     * (phlix-lastfm-003), the gated single-replay drain with per-event and
     * total-time budgets (phlix-lastfm-004), and the drain deadline — which
     * S-lastfm-018 (phlix-lastfm-019) strengthened from a pure
     * dispatch-ADMISSION bound into a wall clock that also clamps the
     * replay's in-flight await: each drain dispatch carries the remaining
     * window as an absolute deadline, a runner whose wait would overrun it
     * is clamped to the remainder, and a dispatch that finds the budget
     * already spent is declined outright rather than entered. The stop
     * event's other legs run under the wider
     * `LastfmScrobbler::EVENT_WALL_CLOCK_SECONDS` armed at handler entry, so
     * the window bounds the replay without ever truncating the user's own
     * submission. The window therefore bounds
     * the stop event's actual blocking time, not merely how many replays it
     * admits; the drain re-reads the stored session key
     * through the rotation-race guard, so a key rotated mid-queue is
     * honoured at the row delete instead of scrobling against a dead
     * session.
     *
     * @return callable(string $url, string $body, array<string, string> $headers, ?float $deadlineAt): array{status: int, body: string, headers: array<array-key, mixed>}
     */
    private function createAsyncHttpRunner(): callable
    {
        if (!class_exists(\Workerman\Http\Client::class)) {
            $this->logger->warning('Last.fm async HTTP client unresolvable (workerman/http-client is a runtime require — check for a stripped or partial install) — using blocking stream fallback');
            return LastfmApi::defaultHttp();
        }

        // phlix-lastfm-001: a Swoole build that exposes NEITHER coroutine-
        // entry API (no inCoroutine, no getCid) makes the context
        // permanently undetectable — every scrobble will take the blocking
        // stream fallback. That is a loud enable-time condition, stated
        // once here, never a silent per-dispatch exception.
        if (self::coroutineEntryApiShape('Swoole\\Coroutine') === 'none') {
            $this->logger->warning('Last.fm: Swoole is loaded but exposes neither Coroutine::inCoroutine nor Coroutine::getCid — coroutine context is undetectable, scrobbles will use the blocking stream fallback');
        }

        /** @var \Workerman\Http\Client $client */
        $client = new \Workerman\Http\Client(self::asyncClientOptions());

        // S-lastfm-017: keep the client as a field, not only as a capture of
        // the runner closure — onDisable() has to reach it to close the pool
        // and delete the pool's check timer (lastfm-018's leak leg).
        $this->asyncClient = $client;

        // The cooperative rendezvous only parks safely inside a coroutine:
        // outside one, the channel pop blocks the whole worker instead of
        // yielding. Outside a coroutine the blocking stream runner is the
        // only honest choice — the gate routes accordingly and warns once.
        // Record that a scheduler-backed transport exists — the fire-and-
        // forget seam (phlix-lastfm-004) is wired only on such hosts.
        $this->asyncTransportLive = true;

        // S-lastfm-017 belt: an enable invalidates anything an earlier enable
        // still has queued. onDisable() already bumps this, but a host that
        // re-enables without a disable (a failed enable, a reload path) must
        // not inherit the previous generation's pending posts either — the
        // tokens the new scrobbler stamps are taken AFTER this bump, so this
        // enable's own submissions are never stale against it.
        $this->asyncGeneration->bump(AsyncGeneration::LIFECYCLE);

        return self::contextGatedRunner(
            self::buildCooperativeRunner($client, self::HTTP_MAX_WAIT_SECONDS, null, $this->logger),
            LastfmApi::defaultHttp(),
            static fn (): bool => self::cooperativeContextAvailable(),
            $this->logger,
        );
    }

    /**
     * The options handed to the {@see \Workerman\Http\Client} constructor —
     * the ONLY place this package configures that client.
     *
     * The strict `context.ssl` subtree is load-bearing. The pinned vendor
     * (workerman/http-client v3.1.3) builds its DEFAULT context as
     * `verify_peer=false, verify_peer_name=false, allow_self_signed=true`
     * (ConnectionPool::create()), and it merges `options['context']` on top
     * with a plain `array_merge` — which REPLACES the whole `ssl` subtree
     * rather than patching keys into it. So every setting that must hold has
     * to be stated here, `peer_name` included (the hostname the vendor would
     * auto-extract dies with the discarded default subtree). Without this
     * the production path POSTs `api_key`, the long-lived per-user `sk` and
     * `api_sig` over a connection any self-signed certificate can
     * terminate — a network-position attacker harvests Last.fm credentials
     * at will.
     *
     * The `allow_redirects => false` posture (S-lastfm-005, finding
     * lastfm-004) is parity with the stream path's explicit disable
     * ({@see LastfmApi::defaultHttpContextOptions()}: `follow_location=0`
     * with `max_redirects=0` as the redundant belt): Last.fm does not
     * redirect authenticated POSTs, so any 3xx means a repointed or hostile
     * endpoint trying to bounce the credential-bearing form onto another
     * origin — the 3xx law (phlix-lastfm-032) rules every redirect terminal,
     * and a client that silently FOLLOWED one would re-dispatch exactly the
     * POST the verdict forbids re-sending. The pinned vendor follows up to 5
     * redirects by default (Request::$options) and its follow decision
     * (Request::redirect) reads this key from the PER-REQUEST options —
     * constructor options reach only the ConnectionPool — so the posture is
     * DECLARED here and {@see self::buildCooperativeRunner()} MIRRORS it
     * onto every dispatch; both copies are pinned by tests. `false` starves
     * the vendor's check: its max lookup indexes into the bool (evaluates
     * null), so a redirect count of 1 already exceeds it and the 3xx
     * surfaces verbatim to the outcome parser, where the terminal law
     * classifies it.
     *
     * @return array{timeout: int, connect_timeout: int, allow_redirects: false, context: array{ssl: array{verify_peer: bool, verify_peer_name: bool, allow_self_signed: bool, peer_name: string}}}
     */
    public static function asyncClientOptions(): array
    {
        return [
            // 3-second connect timeout, 10-second transfer timeout — keeps
            // things snappy, and now stated through the shared constants
            // (S-lastfm-018) so the cooperative wait ceiling above can be
            // composed from them instead of a hand-copied number.
            'timeout'         => LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS,
            'connect_timeout' => LastfmApi::HTTP_CONNECT_TIMEOUT_SECONDS,
            // Never follow 3xx — the reasoning is pinned in the docblock
            // above and in the tests; the stream twin lives in
            // LastfmApi::defaultHttpContextOptions().
            'allow_redirects' => false,
            'context'         => [
                'ssl' => [
                    'verify_peer'       => true,
                    'verify_peer_name'  => true,
                    'allow_self_signed' => false,
                    // Same source of truth as the dialed endpoint, so the
                    // verified identity can never drift from the URL.
                    'peer_name'         => LastfmApi::API_HOST,
                ],
            ],
        ];
    }

    /**
     * Whether a Swoole coroutine context is active for the CURRENT call.
     *
     * Resolved dynamically (no static Swoole references): this plugin must
     * load — and analyze — on deployments without the swoole extension.
     */
    public static function cooperativeContextAvailable(): bool
    {
        return (self::coroutineContextProbe('Swoole\\Coroutine'))();
    }

    /**
     * Which coroutine-entry API a loaded class exposes (phlix-lastfm-001):
     * `absent` (class not loaded at all), `inCoroutine` (Swoole <= 5's
     * dedicated predicate), `getCid` (Swoole >= 6, where inCoroutine was
     * REMOVED and the live coroutine id is the supported entry check), or
     * `none` (loaded but exposing neither — no reliable verdict possible).
     *
     * Declared with a plain string parameter on purpose: every guard the
     * probes run below must be evaluated against an opaque value, so the
     * existence verdicts stay genuinely unknown to static analysis in BOTH
     * venues this file must clear — CI (no swoole reflection) and estate
     * hosts (swoole loaded). Callers pass the literal class name.
     */
    public static function coroutineEntryApiShape(string $class): string
    {
        if (!class_exists($class)) {
            return 'absent';
        }

        if (method_exists($class, 'inCoroutine')) {
            return 'inCoroutine';
        }

        if (method_exists($class, 'getCid')) {
            return 'getCid';
        }

        return 'none';
    }

    /**
     * Memoized per-class "am I inside a coroutine right now?" probe.
     *
     * phlix-lastfm-001 (CRITICAL): the probe used to guard only
     * class_exists() and then reflect `Coroutine::inCoroutine` — an API
     * Swoole 6.x REMOVED. On every Swoole-6 host (the entire estate) that
     * raised ReflectionException per dispatch, swallowed by
     * LastfmApi::dispatch, silently degrading every scrobble to a status-0
     * transport failure. Resolving the entry API through
     * {@see self::coroutineEntryApiShape()} first turns the crash into a
     * guarded probe; a build exposing NEITHER API conservatively answers
     * false (never throws) so dispatch routes through the blocking fallback
     * the gate warns about, and createAsyncHttpRunner() announces that
     * shape once at enable time.
     *
     * phlix-lastfm-035: only the HOW (the ReflectionMethod behind each
     * shape) is memoized per class; the answer is re-read on every call, so
     * the probe stays per-call honest. Exposed as a seam so the contract is
     * pinned on class stubs without the extension (phlix-lastfm-009).
     *
     * Reflection form (not literal static calls): swoole is optional at
     * runtime and absent from static-analysis venues without its stubs.
     */
    public static function coroutineContextProbe(string $class): callable
    {
        $cached = self::$coroutineProbes[$class] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $shape = self::coroutineEntryApiShape($class);

        if ($shape === 'inCoroutine') {
            // Swoole <= 5: the dedicated predicate.
            $inCoroutine = new \ReflectionMethod($class, 'inCoroutine');

            return self::$coroutineProbes[$class] = static fn (): bool => $inCoroutine->invoke(null) === true;
        }

        if ($shape === 'getCid') {
            // Swoole >= 6: inCoroutine is gone. The coroutine id answers
            // >= 0 inside a coroutine and -1 outside one (measured on the
            // estate's Swoole 6.3.0: first live cid is 1).
            $getCid = new \ReflectionMethod($class, 'getCid');

            return self::$coroutineProbes[$class] = static function () use ($getCid): bool {
                $cid = $getCid->invoke(null);

                return is_int($cid) && $cid >= 0;
            };
        }

        // 'absent' (no swoole venue) or 'none' (Swoole build with no known
        // entry API): assume no coroutine context. Conservative false (the
        // gate warns once and falls back) beats a per-dispatch exception.
        return self::$coroutineProbes[$class] = static fn (): bool => false;
    }

    /**
     * Pick the async (in-coroutine) runner or the blocking stream fallback,
     * warning exactly once when dispatch ever lands outside a coroutine.
     *
     * Extracted as a public static seam so the gating and the one-shot
     * notice are unit-testable without any event loop at all.
     *
     * @param callable(string, string, array<string, string>, ?float): array{status: int, body: string, headers: array<array-key, mixed>} $async
     * @param callable(string, string, array<string, string>, ?float): array{status: int, body: string, headers: array<array-key, mixed>} $blocking
     * @param callable(): bool $contextProbe
     */
    public static function contextGatedRunner(
        callable $async,
        callable $blocking,
        callable $contextProbe,
        LoggerInterface $logger,
    ): callable {
        $notified = false;

        return static function (string $url, string $body, array $headers, ?float $deadlineAt = null) use ($async, $blocking, $contextProbe, $logger, &$notified): array {
            if ($contextProbe()) {
                return $async($url, $body, $headers, $deadlineAt);
            }

            if (!$notified) {
                $notified = true;
                $logger->warning('Last.fm async HTTP dispatched outside a coroutine context — using blocking stream fallback');
            }

            return $blocking($url, $body, $headers, $deadlineAt);
        };
    }

    /**
     * Wrap a {@see \Workerman\Http\Client} in the canonical Phlix
     * cooperative-wait runner.
     *
     * The request is fired with `success`/`error` callbacks (async, does
     * NOT block the event loop), then the caller parks on a one-slot
     * rendezvous — under Swoole hooks the pop yields to the scheduler so
     * other connections keep progressing while this scrobble's response
     * arrives. This replaces the previous 1 ms `usleep` polling wall: an
     * unhooked spin (or a Channel touch outside a coroutine) starves the
     * ENTIRE worker, so production dispatch reaches this runner only
     * through {@see self::contextGatedRunner()}.
     *
     * The rendezvous is injectable so the mechanics are unit-testable
     * without the swoole extension (absent from CI). The default factory
     * builds a `Swoole\Coroutine\Channel(1)` when a coroutine context is
     * live and, outside one, a non-spinning synchronous holder that fails
     * fast: an unsettled await never fabricates success — it yields the
     * same zero-status transport shape a wait timeout does.
     *
     * S-lastfm-018 (phlix-lastfm-019): the runner takes the drain's optional
     * absolute monotonic deadline as its fourth parameter and clamps the
     * rendezvous wait to `min($maxWaitSeconds, deadline - now)` — the
     * ceiling is an upper bound on one request, the deadline is the caller's
     * remaining wall-clock budget, and the smaller of the two is what the
     * await may park for. A deadline already spent is NOT re-checked here:
     * {@see LastfmApi::dispatch()} declines the dispatch before it reaches a
     * runner, so the clamp only ever sees a positive remainder.
     *
     * Extracted (and non-private) so it can be unit-tested against a
     * client double without an event loop or a live network.
     *
     * @param callable(float): array{0: callable(): void, 1: callable(): bool}|null $rendezvousFactory
     * @param LoggerInterface|null $logger records the transport Throwable behind a zero-status outcome (phlix-lastfm-030); null keeps the silent test venue behavior
     *
     * @return callable(string $url, string $body, array<string, string> $headers, ?float $deadlineAt): array{status: int, body: string, headers: array<array-key, mixed>}
     */
    public static function buildCooperativeRunner(
        \Workerman\Http\Client $client,
        float $maxWaitSeconds = self::HTTP_MAX_WAIT_SECONDS,
        ?callable $rendezvousFactory = null,
        ?LoggerInterface $logger = null,
    ): callable {
        $rendezvousFactory ??= static fn (float $timeout): array => self::defaultRendezvous($timeout);

        return static function (string $url, string $body, array $headers, ?float $deadlineAt = null) use ($client, $maxWaitSeconds, $rendezvousFactory, $logger): array {
            /** @var array{status: int, body: string, headers: array<array-key, mixed>} $captured */
            $captured = ['status' => 0, 'body' => '', 'headers' => []];

            // Wall-clock clamp: never park longer than the caller's budget.
            $waitSeconds = $maxWaitSeconds;
            if ($deadlineAt !== null) {
                $remaining = $deadlineAt - LastfmApi::monotonicSeconds();
                if ($remaining < $waitSeconds) {
                    $waitSeconds = $remaining;
                }
            }
            [$signal, $await] = $rendezvousFactory($waitSeconds);

            // success and error must never both feed a capacity-1 rendezvous.
            $signaled = false;
            $notify = static function () use (&$signaled, $signal): void {
                if ($signaled) {
                    return;
                }
                $signaled = true;
                $signal();
            };

            try {
                $client->request($url, [
                    'method'  => 'POST',
                    'data'    => $body,
                    'headers' => $headers,
                    // S-lastfm-005: mirror of asyncClientOptions()' posture
                    // (parity with the stream path's explicit disable —
                    // LastfmApi::defaultHttpContextOptions' follow_location=0
                    // / max_redirects=0 belt). The vendor's follow decision
                    // reads the PER-REQUEST options, so the disable only
                    // bites when it rides here; a 3xx then surfaces
                    // verbatim to the outcome parser, where the 3xx terminal
                    // law (phlix-lastfm-032) classifies it.
                    'allow_redirects' => false,
                    'success' => static function ($response) use (&$captured, $notify): void {
                        if ($response instanceof \Workerman\Http\Response) {
                            $captured['status']  = $response->getStatusCode();
                            $captured['body']    = (string) $response->getBody();
                            $captured['headers'] = $response->getHeaders();
                        }
                        $notify();
                    },
                    'error'   => static function (\Throwable $error) use ($notify, $url, $logger): void {
                        // Transport/DNS error — leave status 0 so the caller
                        // treats it the same as a network-level failure.
                        // phlix-lastfm-030: the cause rides into the log
                        // next to the zero-status outcome (bounded message,
                        // same discipline as LastfmApi::dispatch) instead
                        // of being swallowed namelessly with the callback.
                        $logger?->warning('Last.fm async HTTP transport failed', [
                            'exception' => get_class($error),
                            'error'     => LogSafety::boundedMessage($error),
                            'url'       => $url,
                        ]);
                        $notify();
                    },
                ]);
            } catch (\Throwable) {
                // Synchronous throw (bad address, etc.) — zero-status failure.
                return ['status' => 0, 'body' => '', 'headers' => []];
            }

            if ($await() !== true) {
                // Waited out the ceiling with no response — indistinguishable
                // from a transport failure, so it is reported as one (a zero
                // status classifies the outcome as transient downstream).
                return ['status' => 0, 'body' => '', 'headers' => []];
            }

            return $captured;
        };
    }

    /**
     * Default rendezvous pair: Channel(1) inside a live coroutine, a
     * fail-fast synchronous holder outside one. Swoole classes resolve
     * dynamically so this file analyzes without swoole stubs.
     *
     * @return array{0: callable(): void, 1: callable(): bool}
     */
    private static function defaultRendezvous(float $timeout): array
    {
        if (self::cooperativeContextAvailable()) {
            $channelClass = 'Swoole\\Coroutine\\Channel';
            $channel = new $channelClass(1);

            // Reflection form (not literal static calls): the Channel class
            // is invisible to static analysis here (swoole optional), and
            // push/pop are guaranteed present whenever the coroutine-context
            // probe passed above. The Method pair is memoized per class
            // (phlix-lastfm-035) and bound per rendezvous via invoke(), so
            // no scrobble rebuilds reflection.
            [$pushMethod, $popMethod] = self::$channelMethods[$channelClass] ??= [
                new \ReflectionMethod($channelClass, 'push'),
                new \ReflectionMethod($channelClass, 'pop'),
            ];

            return [
                static function () use ($pushMethod, $channel): void {
                    $pushMethod->invoke($channel, true);
                },
                static function () use ($popMethod, $channel, $timeout): bool {
                    return $popMethod->invoke($channel, $timeout) === true;
                },
            ];
        }

        $settled = false;

        return [
            static function () use (&$settled): void {
                $settled = true;
            },
            static function () use (&$settled): bool {
                return $settled;
            },
        ];
    }

    /**
     * Fire-and-forget spawn seam (phlix-lastfm-004): a callable that hands
     * $task to the live Swoole coroutine scheduler and reports whether it
     * was accepted, or null when this runtime cannot host deferred
     * dispatch at all (no Swoole, or a build without `Coroutine::create` —
     * the scrobbler then stays fully inline, the honest degradation
     * phlix-lastfm-006 documents; S-lastfm-14 owns the runtime-require
     * flip).
     *
     * Reflection form (not literal static calls), same discipline as
     * {@see self::coroutineContextProbe()} and
     * {@see self::defaultRendezvous()}: swoole is optional at runtime and
     * absent from static-analysis venues without its stubs. `create` is
     * the one spawn primitive present on every supported Swoole line
     * (<= 5 legacy and 6.x alike). The returned callable re-checks
     * cooperativeContextAvailable() at every call — the scheduler must
     * actually be entered before a coroutine is spawned — and a rejected
     * spawn (false) routes the submission to the scrobbler's inline
     * fallback, never dropping it.
     */
    public static function coroutineSpawn(string $spawnClass = 'Swoole\\Coroutine'): ?callable
    {
        // Probed through an opaque string parameter (same discipline as
        // coroutineEntryApiShape): a hard-coded class literal in the guard
        // would be pre-resolved by static analysis, and a missing-extension
        // runtime would then differ from the analyzer's proof.
        if (!class_exists($spawnClass) || !method_exists($spawnClass, 'create')) {
            return null;
        }

        $create = new \ReflectionMethod($spawnClass, 'create');

        return static function (callable $task) use ($create): bool {
            if (!self::cooperativeContextAvailable()) {
                return false;
            }

            try {
                $cid = $create->invoke(null, $task);
            } catch (\Throwable) {
                return false;
            }

            return is_int($cid) && $cid >= 0;
        };
    }

    /**
     * Build the deferred-dispatch seam handed to the scrobbler
     * (phlix-lastfm-004 leg 1).
     *
     * The seam accepts a submission, wraps it as a task on the SAME typed
     * LastfmApi calls the inline path makes — the signature stays inside
     * LastfmApi (phlix-lastfm-029's no-public-signing-oracle law), and the
     * API's cooperative runner parks the coroutine on its rendezvous
     * exactly as today, just no longer on the request — and reports TRUE
     * only once the spawn accepted the task. $complete then fires exactly
     * once from the coroutine's resume point: (null, outcome) on a
     * classified response, (throwable, null) if the task itself threw
     * (dispatch normally classifies instead of throwing; the belt still
     * settles the verdict so no claim or in-flight marker outlives its
     * submission). A refused spawn (false) sends the handler to its inline
     * fallback — declining to schedule is not a transport failure and
     * earns no breaker credit.
     *
     * S-lastfm-017 adds a third arm INSIDE the accepted task: when the
     * generation token the seam captured at hand-off is stale by the time the
     * coroutine runs (the plugin was disabled, or a newer start superseded
     * this now-playing), nothing is dispatched and the hook settles with
     * {@see AsyncTaskDropped} and a null outcome. That type is how the
     * handlers tell a deliberate drop apart from a real transport failure —
     * the same "declining is not a failure" law, applied one step later in
     * time. A submission already in flight when the generation moved is NOT
     * recalled: its verdict lands exactly as before (the law
     * {@see LastfmScrobbler::completeDeferredScrobble()} documents), which is
     * why the gate sits at the request call and not around the rendezvous.
     *
     * S-lastfm-018 (phlix-lastfm-019): the submission's optional
     * `deadline_at` rides through the coroutine into the typed API call, so
     * the deferred leg is clamped by the SAME wall-clock budget the inline
     * leg carries. Deferring the await moves it off the event-loop callback;
     * it does not buy the request extra time.
     *
     * @param (callable(callable): bool)|null $spawn
     * @param AsyncGeneration|null $generation S-lastfm-017 token bookkeeping;
     *        null (the bare test venue) disables the staleness gate entirely.
     *
     * @return (callable(
     *     array{method: string, session_key: string, track: string, artist: string, album: ?string, timestamp: ?int, deadline_at?: ?float},
     *     callable(?\Throwable, ?LastfmOutcome): void
     * ): bool)|null
     */
    public static function buildDeferredDispatch(LastfmApi $api, ?callable $spawn, ?AsyncGeneration $generation = null): ?callable
    {
        if ($spawn === null) {
            return null;
        }

        return static function (array $submission, callable $complete) use ($api, $spawn, $generation): bool {
            $method = (string) ($submission['method'] ?? '');

            // Tokens are captured HERE — at hand-off, after the caller's own
            // supersession bump — never at task-build time. A now-playing
            // therefore carries both streams (its own supersession law and
            // the plugin's lifecycle law) while a scrobble carries only the
            // lifecycle one: a start must not cancel the queued scrobble of
            // the listen that ended before it.
            $tokens = $generation === null ? [] : [
                AsyncGeneration::LIFECYCLE => $generation->capture(AsyncGeneration::LIFECYCLE),
            ];
            if ($generation !== null && $method === 'now-playing') {
                $tokens[AsyncGeneration::NOW_PLAYING] = $generation->capture(AsyncGeneration::NOW_PLAYING);
            }

            $task = static function () use ($api, $submission, $complete, $generation, $method, $tokens): void {
                // Generation gate (S-lastfm-017): the plugin was disabled, or
                // a newer start superseded this status, between hand-off and
                // the coroutine actually running. Drop it WITHOUT dispatching
                // and settle the verdict through the drop type — the handlers
                // treat it as "never happened", not as a transport failure.
                if ($generation !== null) {
                    foreach ($tokens as $stream => $token) {
                        if ($generation->isStale($stream, $token)) {
                            self::completeQuietly($complete, new AsyncTaskDropped($method, $stream), null);

                            return;
                        }
                    }
                }

                try {
                    // S-lastfm-018 (phlix-lastfm-019): the event's remaining
                    // wall-clock budget rides through the coroutine to the API
                    // call, so the deferred leg is clamped by the same deadline
                    // the inline one carries — the await parks in a coroutine,
                    // but it parks for no longer than the event can pay for.
                    $deadlineAt = isset($submission['deadline_at'])
                        ? (float) $submission['deadline_at']
                        : null;

                    $outcome = $submission['method'] === 'scrobble'
                        ? $api->scrobble(
                            $submission['session_key'],
                            $submission['track'],
                            $submission['artist'],
                            $submission['album'],
                            $submission['timestamp'],
                            $deadlineAt,
                        )
                        : $api->updateNowPlaying(
                            $submission['session_key'],
                            $submission['track'],
                            $submission['artist'],
                            $submission['album'],
                            $deadlineAt,
                        );

                    self::completeQuietly($complete, null, $outcome);
                } catch (\Throwable $t) {
                    self::completeQuietly($complete, $t, null);
                }
            };

            try {
                return $spawn($task) === true;
            } catch (\Throwable) {
                return false;
            }
        };
    }

    /**
     * Invoke a completion hook without letting its own failures escape the
     * coroutine that exists only to carry the verdict; every branch the
     * hook reaches logs its own containment (mark/queue warnings, the
     * releaseClaim try/catch), and a defect there must not kill the loop.
     */
    private static function completeQuietly(callable $complete, ?\Throwable $t, ?LastfmOutcome $outcome): void
    {
        try {
            $complete($t, $outcome);
        } catch (\Throwable) {
            // Swallowed by design — see docblock. The scrobbler's durable
            // claim row ages out under the store TTL, same pre-existing
            // crash-window law as any lost verdict (phlix-lastfm-003).
        }
    }
}
