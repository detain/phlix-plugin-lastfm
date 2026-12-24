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
     * S-lastfm-012 / S-lastfm-010 / S-lastfm-006: every parity leg carries
     * a once-per-process static latch. Each test must see them unset —
     * exactly what a fresh worker sees — so the legs' queries stay
     * observable per scenario.
     */
    protected function setUp(): void
    {
        $this->resetParityLatch();
    }

    /**
     * S-lastfm-012/010/006 latch seam: settle every parity leg's
     * once-per-process static back to unset — what a fresh worker process
     * starts with.
     */
    private function resetParityLatch(): void
    {
        (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::class, 'userIdParityDone'))
            ->setValue(null, false);
        (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))
            ->setValue(null, false);
        (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'columnShapeParityDone'))
            ->setValue(null, false);
    }

    /**
     * The rows a CANONICAL box reports for the S-lastfm-006 shape probe —
     * the widened key, the BIGINT epochs and the binary key collation the
     * fresh CREATE now ships. A mock that answers the probe with these
     * keeps the shape leg at zero DDL, which is what lets the older
     * per-leg pins (the sessions CHAR(36) ALTER, the claim ADD KEY) keep
     * counting exactly one ALTER.
     *
     * @return list<array<string, string|null>>
     */
    private static function canonicalShapeRows(): array
    {
        $start = \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::NAME_START;
        $claim = \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::NAME_CLAIM;

        return [
            ['TABLE_NAME' => $start, 'COLUMN_NAME' => 'session_id', 'COLUMN_TYPE' => 'varchar(64)', 'COLLATION_NAME' => 'utf8mb4_bin'],
            ['TABLE_NAME' => $start, 'COLUMN_NAME' => 'started_at', 'COLUMN_TYPE' => 'bigint', 'COLLATION_NAME' => null],
            ['TABLE_NAME' => $claim, 'COLUMN_NAME' => 'session_id', 'COLUMN_TYPE' => 'varchar(64)', 'COLLATION_NAME' => 'utf8mb4_bin'],
            ['TABLE_NAME' => $claim, 'COLUMN_NAME' => 'session_key', 'COLUMN_TYPE' => 'varchar(255)', 'COLLATION_NAME' => 'utf8mb4_bin'],
            ['TABLE_NAME' => $claim, 'COLUMN_NAME' => 'scrobble_timestamp', 'COLUMN_TYPE' => 'bigint', 'COLLATION_NAME' => null],
            ['TABLE_NAME' => $claim, 'COLUMN_NAME' => 'not_before_at', 'COLUMN_TYPE' => 'bigint', 'COLLATION_NAME' => null],
        ];
    }

    /**
     * Legacy-box rows for the shape probe: the pre-S-lastfm-006 spelling —
     * the retired 64-char key, the signed-INT epochs, and every key column
     * still on the case-insensitive table default.
     *
     * @return list<array<string, string|null>>
     */
    private static function legacyShapeRows(): array
    {
        $start = \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::NAME_START;
        $claim = \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::NAME_CLAIM;

        return [
            ['TABLE_NAME' => $start, 'COLUMN_NAME' => 'session_id', 'COLUMN_TYPE' => 'varchar(64)', 'COLLATION_NAME' => 'utf8mb4_unicode_ci'],
            ['TABLE_NAME' => $start, 'COLUMN_NAME' => 'started_at', 'COLUMN_TYPE' => 'int', 'COLLATION_NAME' => null],
            ['TABLE_NAME' => $claim, 'COLUMN_NAME' => 'session_id', 'COLUMN_TYPE' => 'varchar(64)', 'COLLATION_NAME' => 'utf8mb4_unicode_ci'],
            ['TABLE_NAME' => $claim, 'COLUMN_NAME' => 'session_key', 'COLUMN_TYPE' => 'varchar(64)', 'COLLATION_NAME' => 'utf8mb4_unicode_ci'],
            ['TABLE_NAME' => $claim, 'COLUMN_NAME' => 'scrobble_timestamp', 'COLUMN_TYPE' => 'int', 'COLLATION_NAME' => null],
            ['TABLE_NAME' => $claim, 'COLUMN_NAME' => 'not_before_at', 'COLUMN_TYPE' => 'int', 'COLLATION_NAME' => null],
        ];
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows(); // S-lastfm-006: the box is already canonical.
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'a present table must mean zero CREATE reaches the server');
        self::assertSame([], $this->alterOf($queries), 'a canonical VARCHAR(36) column, a present claim index and canonical column shapes must mean zero ALTER');
        self::assertCount(12, $queries, 'read-only probes only: sessions SHOW, the sessions parity lock take, parity column probe, the parity lock release, the two playback-state SHOW probes, the claim-index parity lock take, its STATISTICS probe, its lock release, and the S-lastfm-006 shape batch (lock take, COLUMNS probe, lock release)');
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows(); // shapes canonical: only the CHAR(36) column repairs.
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows(); // shapes canonical in both runs.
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
            6,
            array_filter($queries, static fn (string $sql): bool => (bool) preg_match('/information_schema/i', $sql)),
            'both runs reached all three probes (sessions char(36) then varchar(36), claim STATISTICS both present, shape COLUMNS canonical both runs) and exactly one ALTER followed',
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows();
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'no CREATE when all three tables are proven present');
        self::assertSame([], $this->alterOf($queries), 'no ALTER when the sessions column, the claim index and the S-lastfm-006 column shapes already match');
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
     * queries. S-lastfm-006 adds the shape batch to the same law.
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows();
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
            3,
            count(array_filter($queries, static fn (string $sql): bool => (bool) preg_match('/GET_LOCK/i', $sql))),
            'all three parity locks are taken exactly once per process (sessions + claim index + column shape); later ensures short-circuit before them',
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows(); // S-lastfm-006: shapes canonical; only the CHAR(36) column races.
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows(); // column shapes canonical: only the index repairs.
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows();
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
     * only a positively-absent probe repairs. The S-lastfm-006 shape
     * batch deliberately takes the OPPOSITE fall-through (its MODIFY
     * re-issue is a no-op DDL), so this pin scopes to the ADD KEY
     * spelling the leg owns.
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
            array_values(array_filter($queries, static fn (string $sql): bool => (bool) preg_match('/ALTER\s+TABLE\s+`lastfm_scrobble_claim`\s+ADD\s+KEY/i', $sql))),
            'an unreadable STATISTICS shape must not fire a potentially-throwing ADD KEY',
        );
        self::assertTrue(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))->getValue(null),
            'the unreadable shape still settles the leg (the sweep is correct without the index, merely slower)',
        );
    }

    /**
     * S-lastfm-006 (findings phlix-lastfm-005 / -031 / -032), fresh-install
     * half: the shipped CREATEs themselves carry the canonical shape —
     * the BIGINT epoch columns (signed INT reaches 2038), the binary-safe
     * collation on the opaque PK anchors and the envelope-carrying
     * session_key, and the 255-char key width the cipher envelope needs.
     * Byte-pinned against the recorded DDL, the repo's fresh-shape idiom.
     */
    public function testFreshInstallDdlCarriesTheS006ColumnShapes(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        (new LastfmMigrationRunner($conn))->run();

        $ddl = $this->ddlOf($queries);
        $start = implode(' ', array_filter($ddl, static fn (string $sql): bool => str_contains($sql, '`lastfm_playback_start`')));
        $claim = implode(' ', array_filter($ddl, static fn (string $sql): bool => str_contains($sql, '`lastfm_scrobble_claim`')));
        self::assertNotSame('', $start);
        self::assertNotSame('', $claim);

        // lastfm-031: no signed-INT epoch column survives in the fresh DDL.
        self::assertSame(
            [],
            array_values(array_filter(
                $ddl,
                static fn (string $sql): bool => (bool) preg_match('/`(started_at|scrobble_timestamp|not_before_at)`\s+INT\b/i', $sql),
            )),
            'the epoch columns must ship BIGINT — INT is the 2038 ceiling the finding names',
        );
        self::assertMatchesRegularExpression('/`started_at` BIGINT NOT NULL DEFAULT 0/i', $start);
        self::assertMatchesRegularExpression('/`scrobble_timestamp` BIGINT NOT NULL DEFAULT 0/i', $claim);
        self::assertMatchesRegularExpression('/`not_before_at` BIGINT NOT NULL DEFAULT 0/i', $claim);

        // lastfm-032: the opaque key columns are byte-exact, not accent/case-folded.
        self::assertMatchesRegularExpression('/`session_id` VARCHAR\(64\) COLLATE utf8mb4_bin NOT NULL/i', $start, 'the start pair anchor must be binary-collated');
        self::assertMatchesRegularExpression('/`session_id` VARCHAR\(64\) COLLATE utf8mb4_bin NOT NULL/i', $claim, 'the claim pair anchor must be binary-collated');
        self::assertMatchesRegularExpression('/`session_key` VARCHAR\(255\) COLLATE utf8mb4_bin NOT NULL/i', $claim, 'the envelope carrier must be binary-collated at the 255 width');

        // lastfm-005: the claim key width carries the worst-case envelope.
        self::assertMatchesRegularExpression('/`session_key` VARCHAR\(255\)/i', $claim);
    }

    /**
     * S-lastfm-006, legacy half: a box created by the retired DDL — the
     * 64-char claim key, the INT epochs, every key column on the
     * case-insensitive table default. The one COLUMNS probe positively
     * reports the deviations and the batch repairs them as ONE grouped
     * ALTER per table (one metadata lock per table, not one per column),
     * each MODIFY rebuilding exactly the canonical clause.
     */
    public function testShapeParityLegRepairsALegacyBoxWithOneGroupedAlterPerTable(): void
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
                return [['n' => 1]]; // the index leg stays dark: this pin is the shape batch's.
            }
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::legacyShapeRows();
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }

            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'present tables mean zero CREATE');
        $alters = $this->alterOf($queries);
        self::assertCount(2, $alters, 'the deviations group into exactly one ALTER per affected table');

        $startAlter = $alters[0];
        $claimAlter = $alters[1];
        self::assertMatchesRegularExpression('/^ALTER TABLE `lastfm_playback_start` /', $startAlter);
        self::assertMatchesRegularExpression('/^ALTER TABLE `lastfm_scrobble_claim` /', $claimAlter);

        self::assertStringContainsString('MODIFY `session_id` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL', $startAlter);
        self::assertStringContainsString('MODIFY `started_at` BIGINT NOT NULL DEFAULT 0', $startAlter);
        self::assertSame(2, substr_count($startAlter, 'MODIFY'), 'the start table repairs exactly its two rostered columns, grouped');

        self::assertStringContainsString('MODIFY `session_id` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL', $claimAlter);
        self::assertStringContainsString('MODIFY `session_key` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL', $claimAlter, 'the truncation hazard cure: the lagged 64-char key widens to the envelope ceiling');
        self::assertStringContainsString('MODIFY `scrobble_timestamp` BIGINT NOT NULL DEFAULT 0', $claimAlter);
        self::assertStringContainsString('MODIFY `not_before_at` BIGINT NOT NULL DEFAULT 0', $claimAlter);
        self::assertSame(4, substr_count($claimAlter, 'MODIFY'), 'the claim table repairs exactly its four rostered columns, grouped');

        self::assertTrue(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'columnShapeParityDone'))->getValue(null),
            'a completed repair latches the batch for the rest of the process',
        );
    }

    /**
     * S-lastfm-006, partial-lag half: a box that already carries the
     * widened VARCHAR(255) key (fresh DDL era) and BIGINT epochs but the
     * case-insensitive collation on the two PK anchors — the roster must
     * issue ONLY the collation MODIFYs, never re-widen what is already
     * canonical.
     */
    public function testShapeParityLegRepairsOnlyTheColumnsThatActuallyDeviate(): void
    {
        $rows = array_map(
            static function (array $row): array {
                if (($row['COLUMN_NAME'] ?? '') === 'session_id') {
                    $row['COLLATION_NAME'] = 'utf8mb4_unicode_ci'; // the -032 defect alone.
                }

                return $row;
            },
            self::canonicalShapeRows(),
        );

        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries, $rows): array {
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return $rows;
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }

            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        $alters = $this->alterOf($queries);
        self::assertCount(2, $alters);
        foreach ($alters as $sql) {
            self::assertSame(1, substr_count($sql, 'MODIFY'), 'only the deviating session_id rides each ALTER: ' . $sql);
            self::assertStringContainsString('MODIFY `session_id` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL', $sql);
            self::assertStringNotContainsString('session_key', $sql, 'the already-widened key must not be re-ALTERed');
            self::assertStringNotContainsString('BIGINT', $sql, 'the already-widened epochs must not be re-ALTERed');
        }
    }

    /**
     * S-lastfm-006, MySQL-8 spelling arm: 8.x reports a bare `bigint`,
     * older spellings `bigint(20)` — both are the canonical widened
     * shape, and a probe that answers either must settle the leg at zero
     * DDL (a needless MODIFY would take a metadata lock on a healthy box).
     */
    public function testShapeParityLegAcceptsBothBigintSpellingsAsCanonical(): void
    {
        foreach (['bigint', 'bigint(20)'] as $spelling) {
            $rows = array_map(
                static function (array $row) use ($spelling): array {
                    if (in_array($row['COLUMN_NAME'] ?? '', ['started_at', 'scrobble_timestamp', 'not_before_at'], true)) {
                        $row['COLUMN_TYPE'] = $spelling;
                    }

                    return $row;
                },
                self::canonicalShapeRows(),
            );

            $queries = [];
            $conn = $this->createMock(\Workerman\MySQL\Connection::class);
            $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries, $rows): array {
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
                if (preg_match('/COLLATION_NAME/i', $sql)) {
                    return $rows;
                }
                if (preg_match('/information_schema/i', $sql)) {
                    return [['COLUMN_TYPE' => 'varchar(36)']];
                }

                return [];
            });

            (new LastfmMigrationRunner($conn))->run();

            self::assertSame([], $this->alterOf($queries), "COLUMN_TYPE '$spelling' is the canonical epoch shape and must draw zero ALTER");
            $this->resetParityLatch();
        }
    }

    /**
     * S-lastfm-006, fail-loud law: an unreadable shape probe falls
     * THROUGH to the full repair (a redundant MODIFY is a no-op DDL — the
     * sessions-user_id doctrine, not the ADD KEY one). On a box whose
     * tables are genuinely absent that is the loud ALTER failure the
     * seat demands over a silent INSERT IGNORE truncation; on a healthy
     * box it is at worst one wasted metadata lock.
     */
    public function testShapeParityLegFallsThroughToTheRepairOnAnUnreadableProbe(): void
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

        (new LastfmMigrationRunner($conn))->run();

        $shapeAlters = array_values(array_filter(
            $this->alterOf($queries),
            static fn (string $sql): bool => !str_contains($sql, 'ADD KEY'),
        ));
        self::assertCount(2, $shapeAlters, 'the unreadable probe falls through to one full-batch ALTER per plugin table — never a silent skip');
        self::assertStringContainsString('MODIFY `session_key` VARCHAR(255) COLLATE utf8mb4_bin NOT NULL', $shapeAlters[1]);
        self::assertTrue(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'columnShapeParityDone'))->getValue(null),
            'the issued repair settles the batch',
        );
    }

    /**
     * S-lastfm-006 cross-process law: the batch rides its OWN named lock.
     * A worker that cannot take it stands down un-latched — no probe, no
     * ALTER — and its next ensure retries and settles.
     */
    public function testShapeParityLegStandsDownUnlatchedWhenItsLockIsHeld(): void
    {
        $shapeLockName = 'phlix_lastfm_column_shape_parity';
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries, $shapeLockName): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'present']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return str_contains($sql, $shapeLockName) ? [['GET_LOCK' => 0]] : [['GET_LOCK' => 1]];
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]];
            }
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows();
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }

            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame(
            [],
            array_values(array_filter($queries, static fn (string $sql): bool => (bool) preg_match('/COLLATION_NAME|ALTER\s+TABLE/i', $sql))),
            'the losing worker stands down at its lock take: no shape probe, no ALTER',
        );
        self::assertFalse(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'columnShapeParityDone'))->getValue(null),
            'a stand-down leaves the batch unlatched so the next ensure retries it',
        );

        // The holder finished: the retry probes, confirms canonical, settles.
        $conn2 = $this->createMock(\Workerman\MySQL\Connection::class);
        $retry = [];
        $conn2->method('query')->willReturnCallback(function (string $sql) use (&$retry, $shapeLockName): array {
            $retry[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'present']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]]; // free now.
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]];
            }
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows();
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }

            return [];
        });

        (new LastfmMigrationRunner($conn2))->run();

        self::assertSame([], $this->alterOf($retry), 'the retry confirms the canonical shape and issues zero DDL');
        self::assertTrue(
            (new \ReflectionProperty(\Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::class, 'columnShapeParityDone'))->getValue(null),
            'the completed retry latches the batch for the rest of the process',
        );
    }

    /**
     * S-lastfm-006 latch law: after one completed evaluation the batch is
     * dark for the rest of the worker's life — a third GET_LOCK per
     * process at most, and the shape probe never re-runs inside a worker.
     */
    public function testShapeParityLegIsLatchedOncePerProcess(): void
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
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return self::canonicalShapeRows();
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }

            return [];
        });

        $shapeOf = static fn (array $log): array => array_values(array_filter(
            $log,
            static fn (string $sql): bool => (bool) preg_match('/COLLATION_NAME|ALTER TABLE/i', $sql),
        ));

        $runner = new LastfmMigrationRunner($conn);
        $runner->run();
        $firstRun = $shapeOf($queries);
        $runner->run();
        $runner->run();

        self::assertCount(1, $firstRun, 'the first ensure probes the shapes once and issues no ALTER (canonical box)');
        self::assertSame($firstRun, $shapeOf($queries), 'later ensures in the same process must add zero shape-batch queries');
    }
}
