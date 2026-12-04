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
     * @param \Workerman\MySQL\Connection&\PHPUnit\Framework\MockObject\MockObject $conn
     * @param array<int, string> $queries
     */
    private function recorder($conn, array &$queries): void
    {
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries) {
            $queries[] = $sql;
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
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'a present table must mean zero CREATE reaches the server');
        self::assertSame([], $this->alterOf($queries), 'a canonical VARCHAR(36) column must mean zero ALTER');
        self::assertCount(4, $queries, 'read-only probes only: sessions SHOW, parity info probe, and the two playback-state SHOW probes');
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
     * run repairs the column, the second run's probe reads VARCHAR(36)
     * and the ALTER never fires twice.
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
        $runner->run();

        self::assertCount(1, $this->alterOf($queries), 'the parity ALTER fires at most once per table');
    }

    /**
     * down() is the uninstall leg: replay-safe DROP TABLE IF EXISTS, and
     * a double call is safe (the IF EXISTS spelling guarantees).
     */
    public function testDownDropsTableIdempotently(): void
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->recorder($conn, $queries);

        $migration = new \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable();
        $migration->down($conn);
        $migration->down($conn);

        self::assertSame(
            ['DROP TABLE IF EXISTS `lastfm_sessions`', 'DROP TABLE IF EXISTS `lastfm_sessions`'],
            $queries,
            'down() must issue only the replay-safe drop',
        );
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
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']];
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'no CREATE when all three tables are proven present');
        self::assertSame([], $this->alterOf($queries), 'no ALTER when the sessions column already matches');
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
}
