<?php

/**
 * Unit::LastfmMigrationRunnerTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
use PHPUnit\Framework\TestCase;

/**
 * Consequence tests for {@see LastfmMigrationRunner}.
 *
 * The deferred schema-ensure may run on the first event in each of ~14
 * workers, so the migration MUST be idempotent: a `SHOW TABLES` pre-check
 * keeps a present table at ZERO DDL, and `CREATE TABLE IF NOT EXISTS`
 * backstops the racing/unreadable shapes, so calling run() twice is safe.
 *
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner::class)]
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmMigrationRunnerTest extends TestCase
{
    /**
     * S-lastfm-012 / S-lastfm-010: both parity legs carry once-per-process
     * static latches. Every test must see them unset — exactly what a
     * fresh worker sees — so the legs' queries stay observable per
     * scenario.
     */
    protected function setUp(): void
    {
        $this->resetParityLatch();
    }

    /**
     * S-lastfm-012/010 latch seam: settle both parity legs' once-per-process
     * statics back to unset — what a fresh worker process starts with.
     */
    private function resetParityLatch(): void
    {
        (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::class, 'userIdParityDone'))
            ->setValue(null, false);
        (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))
            ->setValue(null, false);
    }

    /**
     * @param \Workerman\MySQL\Connection&\PHPUnit\Framework\MockObject\MockObject $conn
     * @param array<int, string> $queries
     */
    private function recorder($conn, array &$queries): void
    {
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries) {
            $queries[] = $sql;
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]]; // the parity locks are free: take them.
            }
            return [];
        });
    }

    /**
     * @param array<int, string> $queries
     * @return array<int, string> Only the CREATE TABLE statements issued.
     */
    private function ddlOf(array $queries): array
    {
        return array_values(array_filter(
            $queries,
            static fn (string $sql): bool => (bool) preg_match('/CREATE\s+TABLE/i', $sql),
        ));
    }

    /**
     * @param array<int, string> $queries
     * @return array<int, string> Only the ALTER TABLE statements issued.
     */
    private function alterOf(array $queries): array
    {
        return array_values(array_filter(
            $queries,
            static fn (string $sql): bool => (bool) preg_match('/ALTER\s+TABLE/i', $sql),
        ));
    }

    public function testMigrationIsIdempotentCreateTableIfNotExists(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        // SHOW TABLES answers [] on every call → table never "proven
        // present" → each run() falls through to the idempotent CREATE.
        $this->recorder($conn, $queries);

        $runner = new LastfmMigrationRunner($conn);

        // Safe to call twice — the second call must not throw.
        $runner->run();
        $runner->run();

        $ddl = $this->ddlOf($queries);
        self::assertCount(
            6,
            $ddl,
            'run() should issue BOTH migrations each call while the pre-checks report the tables absent (three tables x two runs)',
        );
        foreach ($ddl as $sql) {
            self::assertMatchesRegularExpression(
                '/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`(lastfm_sessions|lastfm_playback_start|lastfm_scrobble_claim)`/i',
                $sql,
                'migrations must be idempotent (CREATE TABLE IF NOT EXISTS)',
            );
        }
        foreach (['lastfm_sessions', 'lastfm_playback_start', 'lastfm_scrobble_claim'] as $table) {
            self::assertCount(2, array_values(array_filter(
                $ddl,
                static fn (string $q): bool => (bool) preg_match('/`' . $table . '`/i', $q),
            )), $table . ' is created once per run()');
        }
    }

    /** LFM-13 belt: every run() starts with the cheap SHOW TABLES probe. */
    public function testRunProbesWithShowTablesBeforeAnyDdl(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        (new LastfmMigrationRunner($conn))->run();

        self::assertNotEmpty($queries, 'run() must issue at least the pre-check query');
        self::assertMatchesRegularExpression(
            '/^SHOW\s+TABLES\s+LIKE\s+.lastfm_sessions.$/i',
            trim($queries[0]),
            'the first statement must be the SHOW TABLES existence probe',
        );
    }

    /**
     * LFM-13 acceptance: when the table already exists in the canonical
     * shape (the host created the mirrored table), run() issues ZERO DDL
     * — the existence probe plus the parity column-type probe, nothing else.
     */
    public function testPreCheckIssuesNoDdlWhenTableAlreadyExists(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'lastfm_sessions']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]]; // the claim TTL-sweep index is present.
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'a present table must mean zero CREATE reaches the server');
        self::assertSame([], $this->alterOf($queries), 'a canonical VARCHAR(36) column and a present claim index must mean zero ALTER');
        self::assertCount(9, $queries, 'read-only probes only: sessions SHOW, the sessions parity lock take, parity column probe, the parity lock release, the two playback-state SHOW probes, the claim-index parity lock take, its STATISTICS probe, and its lock release');
    }

    /**
     * LFM-13 backstop honesty: an unreadable pre-check shape (a non-array
     * driver return) must NOT skip the still-idempotent CREATE — the probe
     * optimises, IF NOT EXISTS guarantees.
     */
    public function testUnexpectedProbeShapeFallsThroughToCreate(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries) {
            $queries[] = $sql;
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return 0; // e.g. a driver returning an affected-rows int
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertCount(3, $this->ddlOf($queries), 'unproven tables still get the idempotent CREATEs (sessions + both playback-state legs)');
    }

    /**
     * Fresh-install truth: the `connected_at` column COMMENT ships in the
     * repo's American register ("authorized"), matching README.md. Existing
     * tables keep whatever comment they were created with — CREATE TABLE IF
     * NOT EXISTS never revises a present table — so this pins new ones.
     */
    public function testFreshInstallDdlCommentSpellsAuthorizedInAmericanRegister(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        (new LastfmMigrationRunner($conn))->run();

        $ddl = $this->ddlOf($queries);
        self::assertCount(3, $ddl, 'three CREATEs per fresh run(): sessions + playback start + scrobble claim');
        $sessions = '';
        foreach ($ddl as $sql) {
            if (str_contains($sql, '`lastfm_sessions`')) {
                $sessions = $sql;
            }
        }
        self::assertNotSame('', $sessions, 'the sessions CREATE must be among the fresh-install DDL');
        self::assertStringContainsString(
            'When the user authorized access',
            $sessions,
            'the connected_at comment must use the repo register (American "authorized")',
        );
        self::assertStringNotContainsString(
            'authorised',
            implode(' ', $ddl),
            'no British variant may ship into the fresh-install schema',
        );
    }

    /**
     * 023-era host table: the parity leg sees CHAR(36) and issues the
     * one-shot MODIFY to the canonical VARCHAR(36) shape (zero CREATEs).
     */
    public function testParityLegAltersCharColumnHostTable(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'lastfm_sessions']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]]; // claim index present: only the CHAR(36) column repairs.
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'char(36)']];
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'a present table must mean zero CREATE reaches the server');
        $alters = $this->alterOf($queries);
        self::assertCount(1, $alters, 'the CHAR(36) column gets exactly one parity ALTER');
        self::assertMatchesRegularExpression(
            '/ALTER\s+TABLE\s+`lastfm_sessions`\s+MODIFY\s+`user_id`\s+VARCHAR\(36\)/i',
            $alters[0],
        );
    }

    /**
     * Replay safety across repeated first-event ensures: once the first
     * run repairs the column, the ALTER never fires twice — the second
     * run's ensure short-circuits on the S-lastfm-012 static latch (and
     * even with the latch unset, the probe would read VARCHAR(36) and
     * skip).
     */
    public function testParityAlterNeverDoubleRunsAcrossRepeatedEnsure(): void
    {
        $queries = [];
        $repaired = false;
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries, &$repaired): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'lastfm_sessions']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]]; // claim index present in both runs.
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => $repaired ? 'varchar(36)' : 'char(36)']];
            }
            if (preg_match('/ALTER\s+TABLE/i', $sql)) {
                $repaired = true;
            }
            return [];
        });

        $runner = new LastfmMigrationRunner($conn);
        $runner->run();
        // Fresh-process simulation: the next worker starts unlatched, so
        // this run must skip on the repaired probe, not on the latch.
        $this->resetParityLatch();
        $runner->run();

        $alters = $this->alterOf($queries);
        self::assertCount(1, $alters, 'the parity ALTER fires at most once per table');
        self::assertCount(
            4,
            array_filter($queries, static fn (string $sql): bool => (bool) preg_match('/information_schema/i', $sql)),
            'both runs reached both probes (sessions char(36) then varchar(36), claim STATISTICS both present) and exactly one ALTER followed',
        );
    }

    /**
     * S-lastfm-004 (finding phlix-lastfm-028): the sessions table is
     * HOST-owned (server migration 089 origin, legacy host writers), so
     * the plugin's uninstall leg for it must issue ZERO queries — no
     * `DROP TABLE lastfm_sessions` anywhere. A future host that wires
     * uninstall to the migration legs must not find non-plugin data
     * destroyed by this plugin. RED on the pre-cure down() (which issued
     * the drop twice).
     */
    public function testSessionsDownNeverDropsTheHostOwnedTable(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        $migration = new \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable();

        // Record the CREATE leg FIRST so the DROP guard below has statements
        // to walk. Asserting the guard over a set already proven empty makes
        // it unable to fail — the r1 review convicted exactly that, and the
        // shape is still worth pinning: a `DROP TABLE lastfm_sessions` may
        // not appear anywhere in this migration's output, up or down.
        $migration->up($conn);
        $afterUp = $queries;
        self::assertNotSame([], $afterUp, 'the venue recorded the up() leg, so the guard below is not walking an empty list');
        foreach ($afterUp as $sql) {
            self::assertStringNotContainsString('DROP TABLE', $sql, 'the create leg references no DROP either');
        }

        $migration->down($conn);
        $migration->down($conn);

        self::assertSame($afterUp, $queries, 'down() is a documented no-op on the host-owned table — it must issue zero queries');
        foreach ($queries as $sql) {
            self::assertStringNotContainsString('DROP TABLE', $sql, 'the sessions uninstall leg must never reference a DROP');
        }
    }

    /** The fresh-install DDL must not carry the retired display column or its index. */
    public function testFreshInstallDdlOmitsRetiredDisplayColumn(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        (new LastfmMigrationRunner($conn))->run();

        $ddl = $this->ddlOf($queries);
        self::assertNotCount(0, $ddl);
        foreach ($ddl as $sql) {
            self::assertStringNotContainsString('username', $sql);
            self::assertStringNotContainsString('idx_lastfm_sessions_username', $sql);
        }
    }

    /**
     * S-03 legs: a fresh install creates BOTH plugin-owned playback tables
     * behind the SHOW pre-check, in the replay-safe IF NOT EXISTS spelling.
     */
    public function testPlaybackStateLegsCreateBothPluginTablesBehindShowGates(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        (new LastfmMigrationRunner($conn))->run();

        $ddl = $this->ddlOf($queries);
        $start = array_values(array_filter(
            $ddl,
            static fn (string $sql): bool => (bool) preg_match('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`lastfm_playback_start`/i', $sql),
        ));
        $claim = array_values(array_filter(
            $ddl,
            static fn (string $sql): bool => (bool) preg_match('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`lastfm_scrobble_claim`/i', $sql),
        ));
        self::assertCount(1, $start, 'the start-state table ships behind the SHOW pre-check');
        self::assertCount(1, $claim, 'the claim table ships behind the SHOW pre-check');
    }

    /** When every table is already present, run() touches no DDL at all. */
    public function testPlaybackStateLegsIssueNoDdlWhenAllTablesPresent(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(static function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'anything']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]];
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'no CREATE when all three tables are proven present');
        self::assertSame([], $this->alterOf($queries), 'no ALTER when the sessions column and the claim index already match');
    }

    /** down() for the playback duo is the uninstall leg: replay-safe drops only. */
    public function testPlaybackStateDownDropsBothPluginTablesIdempotently(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        $migration = new \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable();
        $migration->down($conn);
        $migration->down($conn);

        self::assertSame(
            [
                'DROP TABLE IF EXISTS `lastfm_playback_start`',
                'DROP TABLE IF EXISTS `lastfm_scrobble_claim`',
                'DROP TABLE IF EXISTS `lastfm_playback_start`',
                'DROP TABLE IF EXISTS `lastfm_scrobble_claim`',
            ],
            $queries,
            'down() must issue only the replay-safe drops, in create order',
        );
    }

    /**
     * S-lastfm-012: the whole parity leg rides a once-per-process static
     * latch. After the first completed evaluation the leg is dark for the
     * rest of the worker's life — no lock take, no probe, no release —
     * so repeated schema-ensures inside one worker cost zero parity
     * queries.
     */
    public function testParityLegIsLatchedOncePerProcess(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'lastfm_sessions']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]];
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }
            return [];
        });

        $parityOf = static fn (array $log): array => array_values(array_filter(
            $log,
            static fn (string $sql): bool => (bool) preg_match('/GET_LOCK|RELEASE_LOCK|information_schema|ALTER\s+TABLE/i', $sql),
        ));

        $runner = new LastfmMigrationRunner($conn);
        $runner->run();
        $firstRunParity = $parityOf($queries);
        $runner->run();
        $runner->run();

        self::assertSame(
            2,
            count(array_filter($queries, static fn (string $sql): bool => (bool) preg_match('/GET_LOCK/i', $sql))),
            'both parity locks are taken exactly once per process (sessions + claim index); later ensures short-circuit before them',
        );
        self::assertSame(
            $firstRunParity,
            $parityOf($queries),
            'the second and third run() must add zero parity queries (only the SHOW probes)',
        );
    }

    /**
     * S-lastfm-012 acceptance: concurrent first-ensures. Two fresh worker
     * processes (latch reset between them) both face a CHAR(36) table;
     * the second one's GET_LOCK times out against the live holder, so it
     * stands down WITHOUT latching and its next ensure retries the leg,
     * finds the repaired column and settles. Across the whole
     * interleaving the ALTER is attempted exactly once, and the winner's
     * leg is bracketed by the named lock take and release.
     */
    public function testConcurrentFirstEnsuresIssueExactlyOneAlterAttempt(): void
    {
        $columnType = 'char(36)';
        $lockHeld = false;
        $alterAttempts = 0;

        // One shared fake server; two connections race against it.
        $server = static function (string $sql) use (&$columnType, &$lockHeld, &$alterAttempts): array {
            if (preg_match('/GET_LOCK/i', $sql)) {
                if ($lockHeld) {
                    return [['GET_LOCK' => 0]]; // wait timed out: someone else holds it.
                }
                $lockHeld = true;

                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/RELEASE_LOCK/i', $sql)) {
                $lockHeld = false;

                return [['RELEASE_LOCK' => 1]];
            }
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'lastfm_sessions']];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]]; // claim index present: this race is the sessions column's.
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => $columnType]];
            }
            if (preg_match('/ALTER\s+TABLE/i', $sql)) {
                $alterAttempts++;
                $columnType = 'varchar(36)';
            }

            return [];
        };

        $recorder = function (array &$log) use ($server): \Workerman\MySQL\Connection {
            $conn = $this->createMock(\Workerman\MySQL\Connection::class);
            $conn->method('query')->willReturnCallback(static function (string $sql) use (&$log, $server): array {
                $log[] = $sql;

                return $server($sql);
            });

            return $conn;
        };

        // Worker A: wins the lock, repairs, latches.
        $queriesA = [];
        (new LastfmMigrationRunner($recorder($queriesA)))->run();
        self::assertSame(1, $alterAttempts, 'the lock winner attempts the ALTER exactly once');
        self::assertFalse($lockHeld, 'the winner must release the named lock even on the ALTER path');

        $indexOf = static fn (array $log, string $pattern): int => (int) key(array_filter($log, static fn (string $sql): bool => (bool) preg_match($pattern, $sql)));
        $take = $indexOf($queriesA, '/GET_LOCK/i');
        $alter = $indexOf($queriesA, '/ALTER\s+TABLE/i');
        $release = $indexOf($queriesA, '/RELEASE_LOCK/i');
        self::assertLessThan($alter, $take, 'the ALTER must run behind the named lock');
        self::assertLessThan($release, $alter, 'the named lock must be released after the ALTER');

        // Worker B: fresh process, but A's repair window is still live —
        // force the contention shape (lock held) for B's first ensure.
        $this->resetParityLatch();
        $lockHeld = true;
        $queriesB = [];
        (new LastfmMigrationRunner($recorder($queriesB)))->run();
        self::assertSame(1, $alterAttempts, 'the losing worker never touches the ALTER — exactly one attempt across both workers');
        self::assertSame(
            [],
            array_values(array_filter($queriesB, static fn (string $sql): bool => (bool) preg_match('/information_schema|ALTER\s+TABLE/i', $sql))),
            'the loser stands down at the lock take: its first ensure issues no probe and no ALTER',
        );
        self::assertFalse(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::class, 'userIdParityDone'))->getValue(null),
            'a stand-down must leave the latch UNSET so the next ensure retries the leg',
        );

        // Worker B's next ensure: the holder finished, the column is
        // repaired — B probes, confirms varchar(36), and settles.
        $lockHeld = false;
        (new LastfmMigrationRunner($recorder($queriesB)))->run();
        self::assertSame(1, $alterAttempts, 'the retry confirms the repaired shape; still exactly one ALTER attempt');
        self::assertTrue(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::class, 'userIdParityDone'))->getValue(null),
            'the completed retry must latch the leg for the rest of the process',
        );
    }

    /**
     * S-lastfm-010: the fresh-install claim DDL must ship the TTL-sweep
     * range index — the sweep's DELETE targets updated_at, and without
     * the index it range-scans the hottest write table on every pass.
     */
    public function testFreshInstallClaimDdlCarriesTtlSweepIndex(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        (new LastfmMigrationRunner($conn))->run();

        $claim = array_values(array_filter(
            $this->ddlOf($queries),
            static fn (string $sql): bool => (bool) preg_match('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`lastfm_scrobble_claim`/i', $sql),
        ));
        self::assertCount(1, $claim);
        self::assertMatchesRegularExpression(
            '/KEY\s+`idx_claim_updated_at`\s+\(`updated_at`\)/i',
            $claim[0],
            'the claim CREATE must declare the named TTL-sweep index',
        );
    }

    /**
     * S-lastfm-010: a legacy box whose claim table predates the index.
     * The STATISTICS probe positively reports the index absent and the
     * parity leg issues exactly one ADD KEY — the shape the CREATE now
     * ships for fresh installs.
     */
    public function testClaimIndexParityLegAltersWhenIndexProvenAbsent(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'present']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 0]]; // legacy box: the index is proven absent.
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }

            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'present tables mean zero CREATE');
        $alters = $this->alterOf($queries);
        self::assertCount(1, $alters, 'the proven-absent index gets exactly one parity ALTER');
        self::assertMatchesRegularExpression(
            '/ALTER\s+TABLE\s+`lastfm_scrobble_claim`\s+ADD\s+KEY\s+`idx_claim_updated_at`\s+\(`updated_at`\)/i',
            $alters[0],
            'the repair must add the named index over updated_at — nothing else',
        );
    }

    /**
     * S-lastfm-010: the claim-index leg is latched once per process like
     * the sessions leg — after one completed evaluation (here: the probe
     * positively reports the index present) later ensures short-circuit
     * at zero parity queries, so a ~14-worker fleet's repeated ensures
     * never re-probe it inside one worker.
     */
    public function testClaimIndexParityLegIsLatchedOncePerProcess(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'present']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]];
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }

            return [];
        });

        $statisticsOf = static fn (array $log): array => array_values(array_filter(
            $log,
            static fn (string $sql): bool => (bool) preg_match('/information_schema\.STATISTICS|ALTER\s+TABLE/i', $sql),
        ));

        $runner = new LastfmMigrationRunner($conn);
        $runner->run();
        $firstRun = $statisticsOf($queries);
        $runner->run();
        $runner->run();

        self::assertCount(1, $firstRun, 'the first ensure probes once and issues no ALTER (index present)');
        self::assertSame(
            $firstRun,
            $statisticsOf($queries),
            'later ensures in the same process must add zero claim-index queries',
        );
        self::assertTrue(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))->getValue(null),
            'the completed evaluation must latch the leg for the rest of the process',
        );
    }

    /**
     * S-lastfm-010 replay-safety law, stated honestly: unlike the
     * sessions MODIFY (a no-op DDL when already canonical), a redundant
     * ADD KEY is MySQL error 1061 — so an UNREADABLE probe shape settles
     * the leg at zero DDL instead of gambling on a throwing ALTER, and
     * only a positively-absent probe repairs.
     */
    public function testClaimIndexUnreadableProbeSettlesWithoutAlter(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]];
            }

            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame(
            [],
            array_values(array_filter($queries, static fn (string $sql): bool => (bool) preg_match('/ALTER\s+TABLE\s+`lastfm_scrobble_claim`/i', $sql))),
            'an unreadable STATISTICS shape must not fire a potentially-throwing ADD KEY',
        );
        self::assertTrue(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))->getValue(null),
            'the unreadable shape still settles the leg (the sweep is correct without the index, merely slower)',
        );
    }
}
