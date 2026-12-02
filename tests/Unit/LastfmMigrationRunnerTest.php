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
            2,
            $ddl,
            'run() should issue its migration each call while the pre-check reports the table absent',
        );
        foreach ($ddl as $sql) {
            self::assertMatchesRegularExpression(
                '/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`lastfm_sessions`/i',
                $sql,
                'migration must be idempotent (CREATE TABLE IF NOT EXISTS)',
            );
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
     * LFM-13 acceptance: when the table already exists (the host created
     * the mirrored shape), run() issues ZERO DDL — only the probe.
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
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        self::assertSame([], $this->ddlOf($queries), 'a present table must mean zero CREATE reaches the server');
        self::assertCount(1, $queries, 'only the SHOW TABLES probe is issued');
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

        self::assertCount(1, $this->ddlOf($queries), 'an unproven table still gets the idempotent CREATE');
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
        self::assertCount(1, $ddl, 'one migration is issued per run() when the probe reports the table absent');
        self::assertStringContainsString(
            'When the user authorized access',
            $ddl[0],
            'the connected_at comment must use the repo register (American "authorized")',
        );
        self::assertStringNotContainsString(
            'authorised',
            $ddl[0],
            'no British variant may ship into the fresh-install schema',
        );
    }
}
