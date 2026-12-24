<?php

/**
 * Unit::LastfmOrphanDurableStateTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PDO;
use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmConfig;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Workerman\MySQL\Connection;

/**
 * S-lastfm-004 (findings phlix-lastfm-003, phlix-lastfm-028) — the
 * enable-time orphan leg.
 *
 * The host's uninstall performs zero table handling, so a box that
 * uninstalled and reinstalled this plugin wakes up holding the previous
 * install's durable playback-state rows. Those rows are not inert: a
 * stale `done`/`terminal` verdict makes the scrobbler refuse the
 * identical listen, silently, until the 24 h TTL ages it out.
 *
 * The acceptance rule this file pins is a posture, not just a mechanism:
 *  - law 1: DEFAULT KEEP + WARN. Detection alone must never delete, and
 *    the warning must name the counts so the operator sees the condition
 *    instead of its symptom.
 *  - law 2: rows are deleted ONLY behind the explicit
 *    `cleanup_orphan_state` opt-in, and the two deletes are ONE
 *    transaction — an operator commanding a cleanup gets all of it or none
 *    of it, never a claim table emptied against a start table still
 *    standing.
 *  - law 3: the leg is scoped to the plugin's OWN two tables — the
 *    host-owned `lastfm_sessions` is never named (the same ownership rule
 *    the down() docblocks carry).
 *  - law 4: a clean box is silent — no warning, no delete.
 *  - law 5: the leg is contained. A throw inside it is logged and
 *    swallowed, because re-throwing would reset the scrobbler's one-shot
 *    schema guard and replay the DDL legs on the next event.
 *  - law 6 (r1 critical 1): the cleanup is SCOPED. "Orphan" means a row
 *    this install provably cannot own (stamped before the host's
 *    `plugins.installed_at` for this plugin) AND that can still bite a new
 *    listen. A `queued`/`submitting` row is undelivered work that survives
 *    restarts by contract, and a start row inside the read window may
 *    belong to a play that straddled the reinstall — neither is ever
 *    counted or removed, and no statement is ever WHERE-less.
 *  - law 7 (r1 major 1): a normal restart of an ACTIVE box is silent. Rows
 *    the current install wrote sit above the floor, so the census answers
 *    0 and the leg neither warns nor deletes — the pre-r1 code logged
 *    "from a previous install" on every restart, and that false diagnosis
 *    was the operator's cue to flip the knob law 6 exists to make safe.
 *  - law 8 (r1 critical 1, fail-closed arm): with no usable install marker
 *    the leg stands DOWN before the census — an undiagnosable box is not
 *    an orphaned box, and guessing is what deletes live rows.
 *
 * The venue is the deferred schema-ensure closure itself (reflected out
 * of the plugin), driven through a container with no migration runner —
 * the repo's "schema managed elsewhere" arm, which is precisely where an
 * orphan census is legal to run. The connection models ROWS (a state and
 * an age per pair) rather than canned counts: a count-shaped venue cannot
 * tell an orphan from a live row, and that is exactly how the r1 critical
 * shipped green — the leg's own tests agreed with it because both treated
 * "rows exist" as "orphans exist".
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmPlugin::class)]
#[CoversClass(LastfmMysqlPlaybackStateStore::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmOrphanDurableStateTest extends TestCase
{
    /** Seconds before now the box's CURRENT install began (the floor). */
    private const FLOOR_AGE = 60;

    /**
     * Law 1: genuine orphans found, opt-in NOT set — the rows are KEPT and
     * one warning names both counts and the knob that would clear them.
     */
    public function testOrphansAreKeptAndWarnedWithoutTheOptIn(): void
    {
        $db = $this->venue();
        // A previous install's settled verdicts, inside the TTL window —
        // the rows that really do suppress a new identical listen.
        $db->claims['s-a|m-a'] = ['state' => 'done', 'age' => 7200];
        $db->claims['s-b|m-b'] = ['state' => 'terminal', 'age' => 7200];
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: false);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame(
            [],
            $db->deletes(),
            'detection alone never deletes — the default posture is keep + warn [lastfm-003]',
        );
        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        $this->assertCount(1, $warnings, 'exactly one operator warning on an orphaned box');
        $this->assertStringContainsString('previous install', $warnings[0]['message']);
        $this->assertStringContainsString('cleanup_orphan_state', $warnings[0]['message'], 'the warning names the opt-in that would clear the rows');
        $this->assertSame(2, $warnings[0]['context']['claim_rows'] ?? null, 'the claim count is stated, not hand-waved');
        $this->assertSame(0, $warnings[0]['context']['start_rows'] ?? null, 'and so is the start count');
    }

    /**
     * Law 2 + law 3 + law 6: opt-in SET — the plugin deletes exactly the
     * orphan rows it counted, through predicated statements only. No
     * statement names the host-owned sessions table, and no statement is
     * WHERE-less.
     */
    public function testTheOptInDeletesOnlyTheOrphanRowsOfThePluginOwnedTables(): void
    {
        $db = $this->venue();
        $db->claims['s-orphan|m-orphan'] = ['state' => 'done', 'age' => 7200];
        $db->starts['s-old|m-old'] = ['age' => LastfmPlaybackStateStore::CLAIM_TTL_SECONDS + 600];
        // Live state the opt-in must survive: this install's own verdict,
        // and a previous install's undelivered retry.
        $db->claims['s-mine|m-mine'] = ['state' => 'done', 'age' => 10];
        $db->claims['s-queue|m-queue'] = ['state' => 'queued', 'age' => 7200];
        $db->starts['s-live|m-live'] = ['age' => 7200];
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $deletes = $db->deletes();
        $this->assertCount(2, $deletes, 'one scoped delete per plugin-owned table');
        foreach ($deletes as $sql) {
            $this->assertStringContainsString('WHERE', $sql, 'the cleanup is never a WHERE-less table wipe [r1 critical 1]');
            $this->assertStringContainsString(':install_floor', $sql, 'and it always names the install floor it scoped itself to');
        }
        $this->assertStringContainsString(CreateLastfmPlaybackStateTable::NAME_CLAIM, $deletes[0]);
        $this->assertStringContainsString("state IN ('done', 'terminal')", $deletes[0], 'the claim delete names the states that can suppress a listen — never the retry queue');
        $this->assertStringContainsString(CreateLastfmPlaybackStateTable::NAME_START, $deletes[1]);
        $this->assertSame(
            ['s-mine|m-mine', 's-queue|m-queue'],
            array_keys($db->claims),
            'this install\'s verdicts and the durable retry queue both survive the opt-in cleanup [r1 critical 1]',
        );
        $this->assertSame(
            ['s-live|m-live'],
            array_keys($db->starts),
            'a resume offset inside the read window survives — a play may straddle the reinstall [r1 critical 1]',
        );

        foreach ($db->statements as $sql) {
            $this->assertStringNotContainsString('lastfm_sessions', $sql, 'the host-owned table is out of scope for a plugin cleanup [lastfm-028]');
        }

        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        $this->assertCount(1, $warnings, 'the cleanup is loud about what it did');
        $this->assertStringContainsString('cleanup_orphan_state', $warnings[0]['message']);
        $this->assertSame(2, $warnings[0]['context']['rows_deleted'] ?? null, 'the deleted-row count is reported');
        $this->assertSame(1, $warnings[0]['context']['claims_deleted'] ?? null, 'per table, so the operator can reconcile it');
        $this->assertSame(1, $warnings[0]['context']['starts_deleted'] ?? null, 'per table, so the operator can reconcile it');
    }

    /**
     * Law 2's transaction half: the two deletes are one command. A cleanup
     * that half-applies (claim rows gone, start rows standing) is the state
     * the r1 containment finding describes, so the leg opens and commits
     * through the host's own verbs.
     */
    public function testTheOptInCleanupIsOneTransaction(): void
    {
        $db = $this->venue();
        $db->claims['s-orphan|m-orphan'] = ['state' => 'done', 'age' => 7200];
        $plugin = $this->plugin(new OrphanRecorderLogger(), cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame(
            ['begin', 'commit'],
            $db->transactionLegs(),
            'the cleanup legs are bracketed by the host transaction verbs [r1 minor 3]',
        );
    }

    /**
     * Law 2's rollback half: a delete that throws inside the cleanup leaves
     * the rows standing — the leg is all-or-nothing, so the containment
     * line that says "no orphan cleanup committed" is true on the very path
     * the r1 finding called a lie.
     */
    public function testAThrowingCleanupLegRollsBackAndNeverHalfApplies(): void
    {
        $db = $this->venue();
        $db->claims['s-orphan|m-orphan'] = ['state' => 'done', 'age' => 7200];
        $db->starts['s-old|m-old'] = ['age' => LastfmPlaybackStateStore::CLAIM_TTL_SECONDS + 600];
        $db->failOnStartDelete = true;
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame(
            ['begin', 'rollback'],
            $db->transactionLegs(),
            'the second statement failed, so the first is rolled back rather than committed',
        );
        $this->assertCount(1, $db->claims, 'the claim row the first delete had already taken is back');
        $this->assertCount(1, $db->starts, 'and the start row it never reached still stands');
        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        $this->assertNotCount(0, $warnings, 'the failed leg is logged');
        $this->assertStringContainsString('orphan-state leg failed', $warnings[0]['message']);
    }

    /**
     * Law 4: a clean box is silent — no warning, no delete. The leg must
     * cost an ordinary enable nothing it did not need.
     */
    public function testACleanBoxLogsNothingAndDeletesNothing(): void
    {
        $db = $this->venue();
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame([], $db->deletes(), 'nothing to clean means no DELETE at all, even with the opt-in set');
        $this->assertSame([], array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning')), 'a healthy enable draws no warning');
    }

    /**
     * Law 7 (r1 major 1): the restart of an ACTIVE box is silent. Every row
     * here is the current install's own — a live retry queue, an in-flight
     * submission, fresh verdicts and resume offsets — which is exactly the
     * state the pre-r1 leg diagnosed as "from a previous install" on every
     * restart and, behind the opt-in, wiped.
     */
    public function testARestartWithOnlyThisInstallsRowsIsSilent(): void
    {
        $db = $this->venue();
        $db->claims['s-1|m-1'] = ['state' => 'queued', 'age' => 30];
        $db->claims['s-2|m-2'] = ['state' => 'submitting', 'age' => 30];
        $db->claims['s-3|m-3'] = ['state' => 'done', 'age' => 30];
        $db->claims['s-4|m-4'] = ['state' => 'terminal', 'age' => 30];
        $db->starts['s-1|m-1'] = ['age' => 30];
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame([], $db->deletes(), 'a restart of an active box deletes nothing, even with the opt-in set [r1 major 1]');
        $this->assertSame(
            ['s-1|m-1', 's-2|m-2', 's-3|m-3', 's-4|m-4'],
            array_keys($db->claims),
            'every live row of this install stands untouched',
        );
        $this->assertSame(
            [],
            array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning')),
            'and the operator is not told a lie about a previous install',
        );
    }

    /**
     * Law 6\'s other half: rows below the floor that CANNOT bite a new
     * listen are not orphans either. An expired verdict is invisible to
     * every read (the TTL sweep owns it), and a live retry row is undelivered
     * work — so a box whose only pre-floor rows are those stays silent.
     */
    public function testPreFloorRowsThatCannotBiteAListenAreNotOrphans(): void
    {
        $db = $this->venue();
        // Aged out of the read window: no read sees it, so it suppresses nothing.
        $db->claims['s-expired|m-expired'] = ['state' => 'done', 'age' => LastfmPlaybackStateStore::CLAIM_TTL_SECONDS + 600];
        // Below the floor but a live retry: undelivered work, not a verdict.
        $db->claims['s-queue|m-queue'] = ['state' => 'queued', 'age' => 7200];
        $db->claims['s-flight|m-flight'] = ['state' => 'submitting', 'age' => 7200];
        // Below the floor but inside the read window: may be a straddling play.
        $db->starts['s-live|m-live'] = ['age' => 7200];
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame([], $db->deletes(), 'nothing here suppresses a new identical listen, so nothing is an orphan [r1 critical 1]');
        $this->assertCount(3, $db->claims, 'the queue, the in-flight row and the expired verdict all stand');
        $this->assertCount(1, $db->starts, 'and so does the in-window resume offset');
        $this->assertSame(
            [],
            array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning')),
        );
    }

    /**
     * Law 8 (r1 critical 1, fail-closed arm): no host install marker means
     * no comparison, and the leg stands down BEFORE the census — it must
     * not fall back to counting every row, which is the pre-r1 damage.
     */
    public function testWithoutAnInstallMarkerTheLegStandsDownBeforeTheCensus(): void
    {
        $db = $this->venue();
        $db->installFloorAge = null;
        $db->claims['s-1|m-1'] = ['state' => 'done', 'age' => 7200];
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame([], $db->deletes(), 'a box it cannot date is a box it must not delete');
        $this->assertCount(1, $db->claims, 'the marker read is two COUNTs short of a wipe');
        $census = array_values(array_filter($db->statements, static fn (string $sql): bool => str_contains($sql, 'COUNT(*)')));
        $this->assertSame([], $census, 'the census never runs without a floor to compare against');
        $this->assertSame(
            [],
            array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning')),
            'and no warning claims a diagnosis the leg could not make',
        );
    }

    /**
     * Law 8\'s clock-disagreement arm: a floor the database cannot place in
     * its own past is not an install marker, it is a disagreement about
     * time — and comparing live rows against it is how this install\'s own
     * queue gets deleted. The store refuses such a floor.
     */
    public function testAFloorTheDatabaseCannotPlaceInItsPastIsRefused(): void
    {
        $db = $this->venue();
        $db->claims['s-1|m-1'] = ['state' => 'done', 'age' => 7200];
        // A stamp ahead of NOW(): the venue answers the floor read with it.
        $db->installFloorAge = -3600;
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame([], $db->deletes(), 'an out-of-place floor stands the whole leg down [r1 critical 1]');
        $this->assertCount(1, $db->claims, 'and the rows it might have misdated are untouched');
    }

    /**
     * Law 5: the leg is contained. A census that throws must not escape the
     * ensure — an escaped throw would reset the scrobbler's one-shot schema
     * guard and replay the DDL legs on every following event.
     */
    public function testAFailingOrphanLegNeverUnwindsASucceededSchemaEnsure(): void
    {
        $db = $this->venue();
        $db->claims['s-1|m-1'] = ['state' => 'done', 'age' => 7200];
        $db->failOnCensus = true;
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame([], $db->deletes(), 'a box it cannot read is a box it must not delete');
        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        $this->assertNotCount(0, $warnings, 'the failed leg is logged, never swallowed in silence');
        $this->assertStringContainsString('orphan-state leg failed', $warnings[0]['message']);
        $this->assertStringNotContainsString(
            'left untouched',
            $warnings[0]['message'],
            'r1 minor 3: the containment line may not assert nothing happened — it names the transactional rollback instead',
        );
    }

    /**
     * A process-local host (no durable store at all) has nothing to
     * detect: the leg stands down without issuing a single query.
     *
     * Non-vacuous by construction (r1 minor 4): the SAME venue is first
     * driven through a store the leg does act on, proving this connection
     * records statements when queried — so the zero asserted below is a
     * silence, not an unused object.
     */
    public function testAHostWithNoDurableStoreRunsNoOrphanQueries(): void
    {
        $db = $this->venue();
        $db->claims['s-1|m-1'] = ['state' => 'done', 'age' => 7200];

        $control = new OrphanRecorderLogger();
        $this->ensureClosure($this->plugin($control, cleanupOptIn: true), new LastfmMysqlPlaybackStateStore($db))();
        $this->assertNotSame([], $db->statements, 'the venue records statements when a store is present — the control that makes the silence below meaningful');
        $this->assertNotSame([], $db->deletes(), 'and the same venue does delete for a store that can diagnose an orphan');

        $db->statements = [];
        $db->deleteStatements = [];
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $ensure = $this->ensureClosure($plugin, null);
        $ensure();

        $this->assertSame([], $db->statements, 'the no-store arm issues zero queries');
        $this->assertSame(
            [],
            array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning')),
            'and logs no orphan warning — there is no durable vocabulary to speak',
        );
    }

    /**
     * Build a plugin configured for a usable enable, with or without the
     * opt-in flag.
     */
    private function plugin(\Psr\Log\LoggerInterface $logger, bool $cleanupOptIn): LastfmPlugin
    {
        $plugin = new LastfmPlugin(
            LastfmConfig::fromArray([
                'enabled'              => true,
                'api_key'              => 'API_KEY',
                'shared_secret'        => 'SECRET',
                'cleanup_orphan_state' => $cleanupOptIn,
            ]),
            $logger,
        );

        return $plugin;
    }

    /** A box whose current install began {@see self::FLOOR_AGE} seconds ago and which holds no rows. */
    private function venue(): OrphanVenueConnection
    {
        return new OrphanVenueConnection(installFloorAge: self::FLOOR_AGE);
    }

    /**
     * Reflect the deferred ensure closure out of the plugin and run it
     * against a container with no migration runner registered — the
     * "schema managed elsewhere" arm, where the orphan leg still runs.
     */
    private function runDeferredEnsure(LastfmPlugin $plugin, Connection $db): void
    {
        $store = new LastfmMysqlPlaybackStateStore($db);
        $ensure = $this->ensureClosure($plugin, $store);
        $ensure();
    }

    /**
     * @return callable(): void
     */
    private function ensureClosure(LastfmPlugin $plugin, ?LastfmMysqlPlaybackStateStore $store): callable
    {
        $method = new \ReflectionMethod($plugin, 'makeSchemaEnsurer');
        $method->setAccessible(true);

        /** @var callable(): void $ensure */
        $ensure = $method->invoke($plugin, new NoRunnerContainer(), $store);

        return $ensure;
    }
}

/**
 * Container that registers no migration runner: the closure takes the
 * "schema managed elsewhere" branch, which is the arm the orphan leg
 * rides in this venue.
 */
final class NoRunnerContainer implements ContainerInterface
{
    public function get(string $id): mixed
    {
        throw new class ('not bound') extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
        };
    }

    public function has(string $id): bool
    {
        return $id !== LastfmMigrationRunner::class;
    }
}

/**
 * Census-and-cleanup venue over MODELLED ROWS: two pair-keyed tables whose
 * rows carry a state and an age in seconds, plus the host's install floor
 * for this plugin. Every answer is computed from those rows against the
 * predicate the store actually composed, so the venue can tell an orphan
 * from a live row — a venue that returned canned counts could not, and
 * that is how the r1 critical escaped this file the first time.
 *
 * Writes are applied to the row maps and counted, exactly as MySQL answers
 * a DELETE with its affected-row count.
 */
final class OrphanVenueConnection extends Connection
{
    /** @var list<string> every statement, whitespace-normalised */
    public array $statements = [];

    /** @var list<string> every DELETE, in arrival order */
    public array $deleteStatements = [];

    /** @var list<string> the transaction verbs, in arrival order */
    public array $transJournal = [];

    /** @var array<string, array{state: string, age: int}> pair-keyed claim rows */
    public array $claims = [];

    /** @var array<string, array{age: int}> pair-keyed start rows */
    public array $starts = [];

    /** Seconds before now the CURRENT install began; null = no host `plugins` row. */
    public ?int $installFloorAge;

    /** Throw from the census SELECTs (a box the leg cannot read). */
    public bool $failOnCensus = false;

    /** Throw from the start table's delete (a cleanup that cannot finish). */
    public bool $failOnStartDelete = false;

    /** @var array{claims: array<string, array{state: string, age: int}>, starts: array<string, array{age: int}>}|null rows as they stood at BEGIN */
    private ?array $snapshot = null;

    public function __construct(?int $installFloorAge = 60)
    {
        $this->installFloorAge = $installFloorAge;
        // Deliberately skip the parent ctor: no PDO handle is ever opened.
    }

    /** @return list<string> */
    public function deletes(): array
    {
        return $this->deleteStatements;
    }

    /** @return list<string> */
    public function transactionLegs(): array
    {
        return $this->transJournal;
    }

    public function beginTrans(): bool
    {
        $this->transJournal[] = 'begin';
        $this->snapshot = ['claims' => $this->claims, 'starts' => $this->starts];

        return true;
    }

    public function commitTrans(): bool
    {
        $this->transJournal[] = 'commit';
        $this->snapshot = null;

        return true;
    }

    public function rollBackTrans(): bool
    {
        $this->transJournal[] = 'rollback';
        if (is_array($this->snapshot)) {
            $this->claims = $this->snapshot['claims'];
            $this->starts = $this->snapshot['starts'];
        }
        $this->snapshot = null;

        return true;
    }

    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim((string) $query));
        $this->statements[] = $sql;

        $binds = is_array($params) ? $params : [];

        if (str_starts_with($sql, 'DELETE')) {
            $this->deleteStatements[] = $sql;

            return $this->answerDelete($sql, $binds);
        }

        if (str_starts_with($sql, 'SELECT')) {
            return $this->answerSelect($sql, $binds);
        }

        return [];
    }

    /**
     * @param array<string, mixed> $binds
     *
     * @return list<array<string, mixed>>|int
     */
    private function answerSelect(string $sql, array $binds): array
    {
        if (str_contains($sql, 'FROM `plugins`')) {
            if ($this->installFloorAge === null) {
                return [];
            }

            return [[
                'install_floor' => gmdate('Y-m-d H:i:s', time() - $this->installFloorAge),
                'db_now'        => gmdate('Y-m-d H:i:s'),
            ]];
        }

        if (preg_match('/^SELECT COUNT\(\*\) AS n FROM `([^`]+)`/', $sql, $m) === 1) {
            if ($this->failOnCensus) {
                throw new \RuntimeException('census denied');
            }

            return [['n' => count($this->orphanRows($m[1], $sql, $binds))]];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $binds
     */
    private function answerDelete(string $sql, array $binds): int
    {
        if (preg_match('/^DELETE FROM `([^`]+)`/', $sql, $m) !== 1) {
            return 0;
        }

        $table = $m[1];
        if ($table === CreateLastfmPlaybackStateTable::NAME_START && $this->failOnStartDelete) {
            throw new \RuntimeException('start delete denied');
        }

        $victims = $this->orphanRows($table, $sql, $binds);

        if ($table === CreateLastfmPlaybackStateTable::NAME_CLAIM) {
            foreach (array_keys($victims) as $key) {
                unset($this->claims[$key]);
            }
        } elseif ($table === CreateLastfmPlaybackStateTable::NAME_START) {
            foreach (array_keys($victims) as $key) {
                unset($this->starts[$key]);
            }
        }

        return count($victims);
    }

    /**
     * The rows the statement's own predicate selects, read out of its text:
     * the install-floor bind, the named state list (claim table only) and
     * the TTL cutoff it names for `updated_at`. Age is the venue's
     * stand-in for `updated_at`: a bigger age is an older row.
     *
     * @param array<string, mixed> $binds
     *
     * @return array<string, array{state?: string, age: int}>
     */
    private function orphanRows(string $table, string $sql, array $binds): array
    {
        $floor = $binds['install_floor'] ?? null;
        if (!is_string($floor) || $floor === '') {
            // A census with no floor bind is the pre-r1 WHERE-less count.
            // This venue models no rows for it on purpose: the shape the r1
            // findings convicted must not find an eager answer here.
            return [];
        }
        $floorAge = time() - $this->epochOf($floor);

        $ttl = $this->ttlSeconds($sql);
        $states = $this->namedStates($sql);
        $rows = $table === CreateLastfmPlaybackStateTable::NAME_CLAIM
            ? $this->claims
            : ($table === CreateLastfmPlaybackStateTable::NAME_START ? $this->starts : []);

        $kept = [];
        foreach ($rows as $key => $row) {
            $age = (int) $row['age'];

            // `updated_at < :install_floor` — older than the current install.
            if ($age <= $floorAge) {
                continue;
            }

            if ($table === CreateLastfmPlaybackStateTable::NAME_CLAIM) {
                // The claim leg names its states and stays inside the TTL
                // window: only a settled verdict a read can still see bites.
                if ($states !== [] && !in_array((string) ($row['state'] ?? ''), $states, true)) {
                    continue;
                }
                if ($ttl !== null && $age >= $ttl) {
                    continue;
                }
            } elseif ($table === CreateLastfmPlaybackStateTable::NAME_START) {
                // The start leg is the complement: only an offset the read
                // window has already aged out is an orphan.
                if ($ttl !== null && $age < $ttl) {
                    continue;
                }
            }

            $kept[$key] = $row;
        }

        return $kept;
    }

    /** The naive DATETIME the venue minted, read back as an epoch (UTC axis). */
    private function epochOf(string $stamp): int
    {
        $epoch = strtotime($stamp . ' UTC');

        return $epoch === false ? 0 : $epoch;
    }

    /** The interval the statement ages `updated_at` against, or null when it names none. */
    private function ttlSeconds(string $sql): ?int
    {
        if (preg_match('/updated_at\s*(?:<|>=)\s*DATE_SUB\(NOW\(\), INTERVAL (\d+) SECOND\)/', $sql, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * The states a census or delete names — `state IN ('done', 'terminal')`.
     *
     * @return list<string>
     */
    private function namedStates(string $sql): array
    {
        if (preg_match("/state IN \((.*?)\)/s", $sql, $matches) !== 1) {
            return [];
        }
        $states = [];
        foreach (explode(',', $matches[1]) as $literal) {
            $states[] = trim($literal, " '");
        }

        return $states;
    }
}

/**
 * PSR-3 recorder: every line kept as {level, message, context} so a law
 * about LOUDNESS can count warnings rather than read a transcript.
 */
final class OrphanRecorderLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level'   => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
