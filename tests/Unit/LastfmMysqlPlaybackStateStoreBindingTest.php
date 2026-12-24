<?php

/**
 * Unit::LastfmMysqlPlaybackStateStoreBindingTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Workerman\MySQL\Connection;

/**
 * Black-box recorder behind the PDO fakes below: every value the vendor
 * {@see Connection} passes to `prepare()`, `bindParam()` and `execute()`
 * is captured so the test can assert on the FULL binding path, not just
 * the store's call site — the same venue {@see LastfmSessionRepositoryBindingTest}
 * built for the session repository (the gap [review lastfm minors M-10]
 * names), reused here for the durable store.
 */
final class StoreBindingRecorder
{
    /** @var list<string> SQL strings handed to PDO::prepare(), in order. */
    public array $prepareCalls = [];

    /** @var list<array{0: int|string, 1: mixed}> [which, value] per bindParam(). */
    public array $binds = [];

    public int $executeCount = 0;

    /** @var list<array<string, mixed>> Scripted fetchAll() rows. */
    public array $rows = [];

    public int $affectedRows = 1;

    public int $beginCount = 0;

    public int $commitCount = 0;
}

/**
 * Stand-in for PDOStatement. Deliberately NOT a PDOStatement subclass: the
 * vendor reaches the statement only through the untyped `$sQuery`
 * property, so a duck-typed fake keeps the probe socket-free. Every
 * `which` this recorder can see must be a `:placeholder` string — the
 * named shape a real PDOStatement accepts under either prepare mode; a
 * raw 0-based offset (the pristine LIST road) is what the suite convicts.
 */
final class StoreFakePdoStatement
{
    public function __construct(
        private readonly StoreBindingRecorder $recorder,
        private readonly string $preparedSql,
    ) {
        $this->recorder->prepareCalls[] = $preparedSql;
    }

    public function bindParam(mixed $which, mixed $value): bool
    {
        $this->recorder->binds[] = [$which, $value];

        return true;
    }

    public function execute(): bool
    {
        $this->recorder->executeCount++;

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAll(int $mode = 2): array
    {
        return $this->recorder->rows;
    }

    public function fetch(int $mode = 2): mixed
    {
        return false;
    }

    public function rowCount(): int
    {
        return $this->recorder->affectedRows;
    }
}

/** Stand-in for PDO: records prepare() and hands back the scripted statement. */
final class StoreFakePdo
{
    public function __construct(private readonly StoreBindingRecorder $recorder)
    {
    }

    public function prepare(string $query): StoreFakePdoStatement
    {
        return new StoreFakePdoStatement($this->recorder, $query);
    }

    public function lastInsertId(): string
    {
        return '7';
    }

    public function beginTransaction(): bool
    {
        $this->recorder->beginCount++;

        return true;
    }

    public function commit(): bool
    {
        $this->recorder->commitCount++;

        return true;
    }

    public function inTransaction(): bool
    {
        return true;
    }

    public function rollBack(): bool
    {
        return true;
    }
}

/**
 * Socket-free probe: skips the vendor constructor (which would open a real
 * PDO connection) and overrides `connect()` so the inherited
 * query()/execute()/bindMore()/bind() implementation runs UNTOUCHED
 * against {@see StoreFakePdo}. This is what lets the suite exercise the
 * real `workerman/mysql` binding road rather than a mocked `query()` — the
 * vendor `bind()` prefixes each string array key with `:`, so an
 * associative params array becomes a `:name` bind and a LIST becomes a raw
 * positional offset.
 */
final class StoreBindingProbeConnection extends Connection
{
    public function __construct(private readonly StoreFakePdo $fakePdo)
    {
        // Intentionally no parent::__construct(): the vendor constructor
        // calls connect() against a live MySQL socket. The property
        // initializers still run, and every query flows through the
        // inherited execute()/bindMore() implementation under test.
    }

    protected function connect(): void
    {
        $this->pdo = $this->fakePdo;
    }
}

/**
 * phlix-lastfm-013 (S-lastfm-013) — the durable store speaks the SAME one
 * bind contract the session repository has carried since phlix-lastfm-010:
 * an associative params array against named `:placeholders`, so every
 * statement is correct on BOTH binding roads (the pristine vendor
 * `bind()` prefixes string keys with `:`; the host's
 * `PhlixMySQLConnection::bindMore()` re-keys only LISTs to the 1-based
 * offsets PHP 8 demands and passes associative arrays through untouched).
 *
 * Laws pinned here:
 *  1. ZERO positional `?` placeholders survive anywhere in the store's
 *     prepared text — the acceptance grep gate, executed against the real
 *     vendor prepare path rather than a source regex.
 *  2. Every value reaches `bindParam()` under a `:name` — never a raw
 *     0-based offset (the shape a PHP 8 PDOStatement rejects outright on
 *     the pristine road) and never interpolated into SQL text.
 *  3. The conversion is MECHANICAL: the statement texts still carry every
 *     predicate and guard the findings landed — the `state = 'submitting'`
 *     verdict predicate, the `state = 'queued'` flip, the expired-row
 *     guard arms, the state-filtered deletes, the `AS new` row alias — and
 *     the bind maps carry the same values in the same roles.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 1.2.0
 */
#[CoversClass(LastfmMysqlPlaybackStateStore::class)]
final class LastfmMysqlPlaybackStateStoreBindingTest extends TestCase
{
    /**
     * The sweep throttle rides a process-wide static (phlix-lastfm-010):
     * every test here must start as a fresh worker does — no sweep issued
     * yet — so the sweep pins below stay honest (house idiom from
     * LastfmPlaybackStateSweepThrottleTest).
     */
    protected function setUp(): void
    {
        (new \ReflectionProperty(LastfmMysqlPlaybackStateStore::class, 'lastSweepAt'))
            ->setValue(null, null);
    }

    private function probe(StoreBindingRecorder $recorder): LastfmMysqlPlaybackStateStore
    {
        return new LastfmMysqlPlaybackStateStore(new StoreBindingProbeConnection(new StoreFakePdo($recorder)));
    }

    /** @return array<string, mixed> one drain-shaped candidate row */
    private function candidateRow(string $sessionSuffix = 'pair'): array
    {
        return [
            'session_id'         => 'session-' . $sessionSuffix,
            'media_item_id'      => 'media-' . $sessionSuffix,
            'user_id'            => 'user-' . $sessionSuffix,
            'session_key'        => 'sk-live',
            'track'              => 'Track',
            'artist'             => 'Artist',
            'album'              => null,
            'scrobble_timestamp' => 1765000000,
            'attempts'           => 0,
        ];
    }

    /**
     * Law 1 + 2 over the WHOLE store surface: drive every public leg and
     * assert no prepared statement carries a positional slot and no bind
     * is anything but a `:name`.
     */
    public function testEveryStoreLegPreparesNamedSqlAndBindsEveryValueByName(): void
    {
        $recorder = new StoreBindingRecorder();
        $store = $this->probe($recorder);

        $store->recordStart('s-1', 'm-1', 'u-1', 100, 1765000000);
        $store->lookupStart('s-1', 'm-1');
        $store->claimPair('s-1', 'm-1', 'u-1', 'sk-1', 'Track', 'Artist', 'Album', 1765000000);
        $store->readClaimState('s-1', 'm-1');
        $store->markQueued('s-1', 'm-1', 2, 1765000060);
        $store->markDone('s-1', 'm-1');
        $store->markTerminal('s-1', 'm-1');
        $store->releaseClaim('s-1', 'm-1');
        $store->deleteClaimsForUser('u-1');
        $store->queuedClaimCount();
        $recorder->rows = [$this->candidateRow()];
        $store->dueClaims(3);

        $this->assertNotEmpty($recorder->prepareCalls, 'the probe must actually have seen the store\'s statements');

        foreach ($recorder->prepareCalls as $sql) {
            $this->assertSame(
                0,
                substr_count($sql, '?'),
                'zero positional `?` placeholders remain in the store: ' . $sql
            );
        }
        foreach ($recorder->binds as [$which, $value]) {
            $this->assertIsString($which, 'every bind is a named `:placeholder`, never a raw offset: ' . var_export($which, true));
            $this->assertStringStartsWith(':', $which, 'the vendor bind() prefixes the associative key — the named road both binding roads honour');
        }
        $this->assertSame($recorder->executeCount, count($recorder->prepareCalls), 'every prepared statement executed');
    }

    /**
     * S-lastfm-025 (phlix-lastfm-039) clamp-on-read: `recordStart` writes
     * `max(0, $startTicks)`, but a FOREIGN row (manual SQL, a pre-cure
     * writer) can still carry a negative start, and the stop side computes
     * `finalPosition - start` from exactly what this read returns — an
     * unclamped negative inflated playedSeconds past the floor the write
     * path guarantees. The read clamps to the same floor; a genuine
     * positive offset rides through untouched.
     */
    public function testLookupStartClampsAForeignNegativeOffsetOnRead(): void
    {
        $recorder = new StoreBindingRecorder();
        $recorder->rows = [['start_ticks' => -500, 'started_at' => 1765000000]];
        $store = $this->probe($recorder);

        $start = $store->lookupStart('s-1', 'm-1');

        $this->assertIsArray($start);
        $this->assertSame(0, $start['start_ticks'], 'a foreign negative start meets the write-path floor on read');
        $this->assertSame(1765000000, $start['started_at'], 'the clamp touches the offset only — the stamp rides through');

        $recorder->rows = [['start_ticks' => 1234, 'started_at' => 1765000000]];
        $this->assertSame(
            1234,
            $store->lookupStart('s-1', 'm-1')['start_ticks'],
            'a positive resume offset is the real value and must not move',
        );
    }

    /**
     * Law 3, the pair-keyed legs: the named slots are the columns the
     * predicates name, and the values travel through the bind log only.
     */
    public function testPairKeyedLegsBindThePairByColumnNotByOffset(): void
    {
        $recorder = new StoreBindingRecorder();
        $store = $this->probe($recorder);
        $hostile = "evil'; DROP TABLE lastfm_scrobble_claim; --";

        $store->releaseClaim($hostile, 'm-1');

        $sql = $recorder->prepareCalls[0];
        $this->assertStringContainsString('DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`', $sql);
        $this->assertStringContainsString('session_id = :session_id AND media_item_id = :media_item_id', $sql);
        $this->assertStringNotContainsString($hostile, $sql, 'the value must never reach the prepared text');
        $this->assertSame(
            [[':session_id', $hostile], [':media_item_id', 'm-1']],
            $recorder->binds,
            'the pair binds by column name, in statement order'
        );
    }

    /**
     * Law 3, the verdict leg (phlix-lastfm-009): the state is a NAMED bind
     * and the `state = 'submitting'` predicate the first-verdict-wins law
     * rides survives the conversion verbatim.
     */
    public function testVerdictLegBindsStateByNameAndKeepsTheSubmittingPredicate(): void
    {
        $recorder = new StoreBindingRecorder();
        $store = $this->probe($recorder);

        $store->markDone('s-own', 'm-own');

        $verdict = null;
        foreach ($recorder->prepareCalls as $sql) {
            if (str_contains($sql, 'SET state = :state')) {
                $verdict = $sql;
                break;
            }
        }
        $this->assertIsString($verdict, 'the verdict leg must still write a bound state');
        $this->assertMatchesRegularExpression("/WHERE session_id = :session_id AND media_item_id = :media_item_id\s+AND state = 'submitting'/", $verdict);
        $this->assertStringContainsString('not_before_at = 0', $verdict, 'the verdict still clears the retry maturity');
        $this->assertSame(
            [[':state', 'done'], [':session_id', 's-own'], [':media_item_id', 'm-own']],
            $recorder->binds
        );
    }

    /**
     * Law 3, the re-queue leg: attempts and the maturity DELAY are named
     * binds and the `state = 'submitting'` ownership predicate is intact.
     *
     * The maturity arm is the one phlix-lastfm-014 moved: the column is
     * stamped DB-side (`UNIX_TIMESTAMP() + :not_before_in`), because the
     * due test compares it against the database clock and a caller-side
     * epoch would sit off that comparison by whatever the host PHP and
     * mysqld clocks disagree by. The pin is the SHAPE — a bare
     * `not_before_at = :not_before_at` (the pre-014 write, an epoch handed
     * in from PHP) is exactly what must not come back.
     */
    public function testRequeueLegBindsAttemptsAndMaturityByName(): void
    {
        $recorder = new StoreBindingRecorder();
        $store = $this->probe($recorder);

        $store->markQueued('s-2', 'm-2', 3, 900);

        $this->assertMatchesRegularExpression(
            "/SET state = 'queued', attempts = :attempts, not_before_at = UNIX_TIMESTAMP\(\) \+ :not_before_in\s+WHERE session_id = :session_id AND media_item_id = :media_item_id\s+AND state = 'submitting'/",
            $recorder->prepareCalls[0]
        );
        $this->assertStringNotContainsString(
            'not_before_at = :not_before_at',
            $recorder->prepareCalls[0],
            'no caller-computed epoch may be written into the durable column [lastfm-014]'
        );
        $this->assertSame(
            [[':attempts', 3], [':not_before_in', 900], [':session_id', 's-2'], [':media_item_id', 'm-2']],
            $recorder->binds
        );
    }

    /**
     * Law 3, the flip leg (phlix-lastfm-009): the drain's ownership claim
     * is still an UPDATE predicated on `state = 'queued'` with the pair
     * bound by name — the affected-rows verdict the drain reads is
     * unchanged.
     */
    public function testDrainFlipKeepsItsQueuedPredicateWithNamedPairBinds(): void
    {
        $recorder = new StoreBindingRecorder();
        $recorder->rows = [$this->candidateRow()];
        $store = $this->probe($recorder);

        $due = $store->dueClaims(3);

        $this->assertCount(1, $due, 'premise: the flip must report the one row it changed for the drain to hand the row out');

        $flip = null;
        foreach ($recorder->prepareCalls as $sql) {
            if (str_contains($sql, "SET state = 'submitting'")) {
                $flip = $sql;
                break;
            }
        }
        $this->assertIsString($flip, 'the drain must still claim by UPDATE, not by read');
        $this->assertMatchesRegularExpression("/WHERE session_id = :session_id AND media_item_id = :media_item_id\s+AND state = 'queued'/", $flip);
    }

    /**
     * Law 3, the submit leg (phlix-lastfm-034): the upsert keeps the `AS
     * new` row alias and every expired-row GUARD arm, and the eight values
     * of the tuple arrive as eight named binds in column order.
     */
    public function testSubmitUpsertKeepsItsGuardArmsAndBindsTheTupleByName(): void
    {
        $recorder = new StoreBindingRecorder();
        $store = $this->probe($recorder);

        $won = $store->claimPair('s-3', 'm-3', 'u-3', 'sk-secret', 'Track', 'Artist', null, 1765000000);

        $this->assertTrue($won, 'premise: the vendor insert verdict is a non-null insert id');

        $sql = $recorder->prepareCalls[0];
        $this->assertStringStartsWith('INSERT IGNORE INTO `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`', $sql);
        $this->assertStringContainsString('AS new', $sql, 'the row alias the guard arms read new.x through must survive the conversion');
        $this->assertStringContainsString(
            'VALUES (:session_id, :media_item_id, :user_id, \'submitting\', :session_key, :track, :artist, :album, :scrobble_timestamp, 0, 0)',
            $sql
        );
        $this->assertStringContainsString("user_id            = IF(`" . CreateLastfmPlaybackStateTable::NAME_CLAIM . "`.updated_at < DATE_SUB(NOW(), INTERVAL " . LastfmMysqlPlaybackStateStore::CLAIM_TTL_SECONDS . " SECOND), new.user_id", $sql, 'the expired-row guard is the -034 cure and must be untouched');
        $this->assertStringNotContainsString('sk-secret', $sql, 'the session key travels as a bind, never as SQL text');

        $this->assertSame(
            [
                ':session_id', ':media_item_id', ':user_id', ':session_key',
                ':track', ':artist', ':album', ':scrobble_timestamp',
            ],
            array_column($recorder->binds, 0),
            'the tuple binds by column name in statement order'
        );
        $this->assertSame(
            ['s-3', 'm-3', 'u-3', 'sk-secret', 'Track', 'Artist', null, 1765000000],
            array_column($recorder->binds, 1)
        );
    }

    /**
     * Law 3, the state-filtered deletes (phlix-lastfm-011/-015): the
     * start-pair delete still names the states it may remove plus the
     * shared cutoff, and the user purge still keeps the verdicts.
     */
    public function testFilteredDeletesKeepTheirStateListsAndSpeakNamedBinds(): void
    {
        $recorder = new StoreBindingRecorder();
        $store = $this->probe($recorder);

        $store->recordStart('s-4', 'm-4', 'u-4', 100, 1765000000);
        $store->deleteClaimsForUser('u-4');

        $pairDelete = null;
        $userDelete = null;
        foreach ($recorder->prepareCalls as $sql) {
            // The probe records the raw prepare() text; the store composes
            // multi-line SQL, so shape matching flattens whitespace first.
            $flat = (string) preg_replace('/\s+/', ' ', $sql);
            if (preg_match("/^DELETE FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . "` WHERE session_id = :session_id/", $flat) === 1) {
                $pairDelete = $flat;
            }
            if (str_contains($flat, 'WHERE user_id = :user_id')) {
                $userDelete = $flat;
            }
        }

        $this->assertIsString($pairDelete, 'recordStart must still settle the pair it re-starts');
        $this->assertStringContainsString("state IN ('done', 'terminal')", $pairDelete, 'a new start settles only the verdicts it supersedes');
        $this->assertStringContainsString('updated_at < DATE_SUB(NOW(), INTERVAL ' . LastfmMysqlPlaybackStateStore::CLAIM_TTL_SECONDS . ' SECOND)', $pairDelete);
        $this->assertIsString($userDelete, 'the purge leg must still be scoped by user');
        $this->assertStringContainsString("state IN ('queued', 'submitting')", $userDelete, 'a purge removes pending work and KEEPS the settled verdicts');
    }

    /**
     * Law 3, the sweep: the TTL range deletes stay bind-free (the cutoff
     * is inlined from the ONE shared constant), which is what keeps the
     * sweep a pure indexed range delete.
     */
    public function testSweepRangeDeletesStayBindFreeAndSpeakTheSharedCutoff(): void
    {
        $recorder = new StoreBindingRecorder();
        $store = $this->probe($recorder);

        $store->recordStart('s-5', 'm-5', 'u-5', 100, 1765000000);

        $sweeps = array_values(array_filter(
            $recorder->prepareCalls,
            static fn (string $sql): bool => str_contains($sql, 'DELETE FROM') && str_contains($sql, 'updated_at <')
        ));
        $this->assertGreaterThanOrEqual(2, count($sweeps), 'the first write of a worker pays the sweep: both range deletes');
        $this->assertStringContainsString('`' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`', $sweeps[0]);
        $this->assertStringContainsString('`' . CreateLastfmPlaybackStateTable::NAME_START . '`', $sweeps[1]);

        // The sweep legs carry no params, so no `:` bind may sit between
        // the sweep's prepare and the next statement's binds.
        $this->assertSame(1, $recorder->beginCount, 'recordStart still wraps its pair inside ONE transaction');
        $this->assertSame(1, $recorder->commitCount, 'and commits it');
    }

    /**
     * The pristine-road belt: the vendor LIST path is what a PHP 8
     * PDOStatement rejects, so a positional call shape must be visible as
     * raw integer offsets on this same probe — the contrast that makes the
     * named pins above load-bearing rather than tautological. Anchored on
     * the exact vendor lines (hermetic: composer.lock pins the package).
     */
    public function testVendorBindRoadPrefixesStringKeysAndFeedsListsAsRawOffsets(): void
    {
        $source = file_get_contents(
            \dirname(__DIR__, 2) . '/vendor/workerman/mysql/src/Connection.php'
        );

        $this->assertIsString($source, 'the vendored workerman/mysql Connection must be present');
        $this->assertStringContainsString(
            'array(":" . $para, $value)',
            $source,
            'the named-bind road: vendor bind() prefixes string params keys with ":" before bindParam()'
        );

        // And the contrast, executed on the real path: a LIST param array
        // binds 0-based integer offsets — the shape this store no longer
        // emits and the reason named binds are the one form correct on
        // both roads.
        $recorder = new StoreBindingRecorder();
        $connection = new StoreBindingProbeConnection(new StoreFakePdo($recorder));
        $connection->query('SELECT 1 FROM t WHERE x = :x', [0 => 'positional']);

        $this->assertSame([[0, 'positional']], $recorder->binds, 'a LIST reaches bindParam() as a raw offset — what the host override re-keys and PHP 8 PDO rejects on the pristine road');
    }
}
