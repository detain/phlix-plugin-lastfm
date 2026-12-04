<?php

/**
 * Integration::LastfmSessionsRealDbTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Plugins\Scrobbler\Lastfm;

use PDOException;
use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * Real-MySQL execution of the FINAL plugin schema and the session
 * reference path (finding phlix-lastfm-012, S-lastfm-12).
 *
 * Every DB claim in this repo was previously pinned through recording
 * mocks: the migration DDL, the S-11 named binds, and the row-alias
 * upsert in {@see LastfmSessionRepository::save()} had NEVER met a live
 * server. That is exactly the gap this suite closes — it executes the
 * final migration set (S-19 down() contract included), the PDO named-bind
 * path, and the reference save→find→delete round-trip against a real
 * MySQL 8.x, and it proves the save path stays clean of the VALUES()
 * deprecation Warning 1287 (the reason the row-alias `AS new` spelling is
 * load-bearing: MySQL 8.0.20 deprecated `VALUES(col)` inside ON DUPLICATE
 * KEY UPDATE, and a silent regression to that spelling — or to a server
 * that rejects the row-alias form — would otherwise never be caught).
 *
 * Estate doctrine (mirrors phlix-server `RequiresRealDatabase` /
 * `IntegrationDbGuard` support classes; they live in the server repo, so
 * the guard is inlined here — this file is the suite's only real-DB
 * consumer and the step's Files constraint names this file alone):
 *  - nothing listening on the configured host:port -> the class skips
 *    with a message naming the absent premise honestly (plugin-only CI
 *    checkouts take exactly this road — the bare `vendor/bin/phpunit`
 *    default invocation includes this suite);
 *  - reachable but unusable (auth fails, wrong server family, scratch DB
 *    cannot be created) -> LOUD RED. A wrong venue is a broken premise
 *    to fix, never a green skip to hide behind (S126 lineage).
 *
 * Hygiene: one per-class scratch database `phlix_exec_l12_*` (distinct,
 * greppable prefix) created via `CREATE DATABASE` and dropped in
 * `tearDownAfterClass`; the suite NEVER touches any database outside its
 * own scratch, and every leg is order-independent: each test ensures the
 * schema itself (the runner's SHOW TABLES pre-check makes re-ensure a
 * proven no-op, which test 2 pins in its own right).
 *
 * @package Phlix\Tests\Integration\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmMigrationRunner::class)]
#[CoversClass(CreateLastfmSessionsTable::class)]
#[CoversClass(CreateLastfmPlaybackStateTable::class)]
#[CoversClass(LastfmSessionRepository::class)]
final class LastfmSessionsRealDbTest extends TestCase
{
    /** @var list<string> Every table the final migration set creates. */
    private const TABLES = [
        CreateLastfmPlaybackStateTable::NAME_START,
        CreateLastfmPlaybackStateTable::NAME_CLAIM,
        'lastfm_sessions',
    ];

    private static ?Connection $adminConnection = null;
    private static ?Connection $db = null;
    private static string $scratchDb = '';

    public static function setUpBeforeClass(): void
    {
        [$host, $port, $user, $password] = self::databaseConfig();

        // Estate doctrine: absent (nothing listening) is a venue skip that
        // names the missing DB honestly; anything past this point is a
        // premise this suite can execute and MUST.
        $probe = @fsockopen($host, $port, $errno, $errstr, 3.0);
        if ($probe === false) {
            self::markTestSkipped(sprintf(
                'No MySQL on %s:%d — %s; this suite executes the final migration set, the S-11 named binds and the row-alias upsert only against a live MySQL 8.x (estate boxes and any MySQL-provisioned run satisfy this)',
                $host,
                $port,
                trim((string) $errstr) !== '' ? (string) $errstr : 'connection refused / not listening'
            ));
        }
        fclose($probe);

        try {
            self::$adminConnection = new Connection($host, $port, $user, $password, 'information_schema', 'utf8mb4');
        } catch (PDOException $e) {
            // Reachable-but-unusable: loud red, never a skip (S126 law —
            // a try/catch must not launder a broken premise green).
            self::fail(sprintf(
                'MySQL on %s:%d is reachable but unusable for integration: %s — provision the estate MySQL 8.x venue (or export DB_HOST/DB_PORT/DB_USER/DB_PASSWORD for this run); refusing to fake a green skip.',
                $host,
                $port,
                $e->getMessage()
            ));
        }

        $rows = self::$adminConnection->query('SELECT VERSION()');
        $version = is_array($rows) && $rows !== [] ? (string) reset($rows[0]) : '';
        if (!str_starts_with($version, '8.')) {
            self::fail(sprintf(
                'The row-alias upsert (INSERT ... AS new, MySQL 8.0.19+) requires a MySQL 8.x server; the configured server reports VERSION()=%s — provision the estate MySQL 8.x venue instead of running this suite on a family that rejects the load-bearing spelling.',
                $version !== '' ? $version : '<unreadable>'
            ));
        }

        self::$scratchDb = 'phlix_exec_l12_' . bin2hex(random_bytes(6));
        try {
            self::$adminConnection->query('CREATE DATABASE `' . self::$scratchDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            self::$db = new Connection($host, $port, $user, $password, self::$scratchDb, 'utf8mb4');
        } catch (Throwable $e) {
            self::dropScratchDatabase();
            throw $e;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::dropScratchDatabase();
        self::$db = null;
        self::$adminConnection = null;
        self::$scratchDb = '';
    }

    /**
     * Migration applies clean on MySQL 8.x: the final schema lands with
     * its exact canonical shape (VARCHAR(36) user PK, VARCHAR(64) key,
     * reserved-NULL expires_at, both engine/collation pins, PK/index sets).
     */
    public function test_migration_runner_creates_the_final_schema_from_an_empty_database(): void
    {
        self::assertSame([], $this->showTables(), 'scratch database must start empty — suite hygiene premise');

        $this->ensureSchema();

        self::assertSame(self::sortedTables(), $this->showTables(), 'one run() must create exactly the three shipped tables');

        $columns = self::db()->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lastfm_sessions' ORDER BY ORDINAL_POSITION");
        self::assertIsArray($columns);
        self::assertSame([
            ['COLUMN_NAME' => 'user_id', 'COLUMN_TYPE' => 'varchar(36)', 'IS_NULLABLE' => 'NO'],
            ['COLUMN_NAME' => 'session_key', 'COLUMN_TYPE' => 'varchar(64)', 'IS_NULLABLE' => 'NO'],
            ['COLUMN_NAME' => 'connected_at', 'COLUMN_TYPE' => 'datetime', 'IS_NULLABLE' => 'NO'],
            ['COLUMN_NAME' => 'expires_at', 'COLUMN_TYPE' => 'datetime', 'IS_NULLABLE' => 'YES'],
        ], $columns, 'the live server must hold the final mirrored sessions shape — canonical VARCHAR(36) (parity probe answers its own skip-ALTER), host 089 key ceiling, reserved NULL expires_at');

        $primary = self::db()->query("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lastfm_sessions' AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION");
        self::assertIsArray($primary);
        self::assertSame([['COLUMN_NAME' => 'user_id']], $primary, 'one session per user: the user_id PK is what makes the upsert arm fire');

        // Explicit sort order: under a case-insensitive collation ORDER BY
        // INDEX_NAME ranks idx_* before PRIMARY, so the test owns its order.
        $indexes = self::db()->query("SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lastfm_sessions' ORDER BY COLUMN_NAME, INDEX_NAME, SEQ_IN_INDEX");
        self::assertIsArray($indexes);
        $indexPairs = [];
        foreach ($indexes as $row) {
            $indexPairs[] = [(string) $row['INDEX_NAME'], (string) $row['COLUMN_NAME']];
        }
        sort($indexPairs);
        self::assertSame([
            ['PRIMARY', 'user_id'],
            ['idx_lastfm_sessions_connected_at', 'connected_at'],
        ], $indexPairs, 'the connected_at secondary index must exist by name on the live server');

        foreach ([CreateLastfmPlaybackStateTable::NAME_START, CreateLastfmPlaybackStateTable::NAME_CLAIM] as $table) {
            $pk = self::db()->query("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION");
            self::assertIsArray($pk);
            self::assertSame(
                [['COLUMN_NAME' => 'session_id'], ['COLUMN_NAME' => 'media_item_id']],
                $pk,
                "pair key (session_id, media_item_id) is the atomic dedupe anchor of $table"
            );
        }

        $engines = self::db()->query('SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME');
        self::assertIsArray($engines);
        self::assertSame([
            ['TABLE_NAME' => CreateLastfmPlaybackStateTable::NAME_START, 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'],
            ['TABLE_NAME' => CreateLastfmPlaybackStateTable::NAME_CLAIM, 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'],
            ['TABLE_NAME' => 'lastfm_sessions', 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'],
        ], $engines, 'ENGINE=InnoDB + utf8mb4_unicode_ci must land as written on the real server (host 089 mirror pins)');
    }

    /**
     * Replay safety on a live server: a second run() against the present
     * schema issues ZERO effective DDL (SHOW CREATE TABLE byte-identical
     * through the re-ensure) and destroys no rows — the exact ~14-worker
     * deferred-ensure pattern from the runner docblock.
     */
    public function test_second_run_is_a_no_op_against_a_present_schema(): void
    {
        $this->ensureSchema();
        $before = $this->createTableSnapshots();

        $repo = new LastfmSessionRepository(self::db());
        $uid = $this->uid('l12-replay');
        $key = $this->sessionKey('replay');
        $repo->save($uid, $key);

        $this->ensureSchema();

        self::assertSame($before, $this->createTableSnapshots(), 'a present schema must survive re-ensure with zero effective DDL (SHOW TABLES pre-check + replay-safe parity probe, executed live)');

        $row = $repo->findByUserId($uid);
        self::assertIsArray($row, 'seeded row must survive the second ensure');
        self::assertSame($key, $row['session_key']);
    }

    /**
     * The S-19 down() contract, executed live: the uninstall legs drop
     * every table the runner creates, the data goes with them, and a
     * re-applied runner recreates the schema from scratch.
     */
    public function test_down_drops_the_schema_and_a_reapplied_runner_recreates_it(): void
    {
        $this->ensureSchema();
        $repo = new LastfmSessionRepository(self::db());
        $uid = $this->uid('l12-down');
        $key = $this->sessionKey('down');
        $repo->save($uid, $key);
        self::assertIsArray($repo->findByUserId($uid), 'row must exist before the uninstall legs');

        (new CreateLastfmSessionsTable())->down(self::db());
        (new CreateLastfmPlaybackStateTable())->down(self::db());
        self::assertSame([], $this->showTables(), 'down() must drop every table the final set creates — S-19 uninstall contract executed against a live server');

        $this->ensureSchema();
        self::assertSame(self::sortedTables(), $this->showTables(), 'the runner must recreate the full schema after uninstall legs');
        self::assertNull($repo->findByUserId($uid), 'a DROP is real, not stale metadata: the old row must be gone');
        self::assertSame(0, $this->countSessions(), 'recreated lastfm_sessions must be empty — data does not survive the drop');
    }

    /**
     * The reference save path, live: the row-alias upsert executes on both
     * arms (fresh INSERT, then the real duplicate-key UPDATE after the
     * rotate) with named binds over PDO prepared statements, and neither
     * arm ever emits MySQL Warning 1287 — the deprecation that the VALUES()
     * spelling draws and the `AS new` form avoids.
     */
    public function test_reference_save_path_executes_row_alias_upsert_without_1287(): void
    {
        $this->ensureSchema();
        $repo = new LastfmSessionRepository(self::db());
        $uid = $this->uid('l12-odku');
        $first = $this->sessionKey('alpha');
        $rotated = $this->sessionKey('bravo');

        $repo->save($uid, $first);
        $codes = $this->warningCodes();
        self::assertNotContains(
            1287,
            $codes,
            'Warning 1287 (VALUES() deprecation) fired on the INSERT arm — live codes [' . implode(', ', $codes) . ']; the row-alias form is the load-bearing spelling this pin guards'
        );
        $row = $repo->findByUserId($uid);
        self::assertIsArray($row, 'named-bind findByUserId must return the fresh row on a live server');
        self::assertSame($uid, $row['user_id']);
        self::assertSame($first, $row['session_key']);

        $repo->save($uid, $rotated);
        $codes = $this->warningCodes();
        self::assertNotContains(
            1287,
            $codes,
            'Warning 1287 fired on the ON DUPLICATE KEY UPDATE arm — live codes [' . implode(', ', $codes) . ']'
        );
        $row = $repo->findByUserId($uid);
        self::assertIsArray($row);
        self::assertSame($rotated, $row['session_key'], 'the duplicate-key arm must actually execute the row-alias UPDATE (key swap is the proof; mock pins never could be)');
    }

    /**
     * save→find→delete round-trip proven on a live server, covering BOTH
     * delete arms (phlix-lastfm-015): the key-qualified arm no-ops against
     * a stale credential while the rotated live one survives; the
     * unconditional arm removes by user_id.
     */
    public function test_save_find_delete_round_trip_covers_both_delete_arms(): void
    {
        $this->ensureSchema();
        $repo = new LastfmSessionRepository(self::db());
        $uid = $this->uid('l12-crud');
        $first = $this->sessionKey('one');

        $repo->save($uid, $first);
        $row = $repo->findByUserId($uid);
        self::assertIsArray($row);
        self::assertSame($uid, $row['user_id']);
        self::assertSame($first, $row['session_key']);
        self::assertArrayHasKey('connected_at', $row);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['connected_at'], 'NOW() must land as a DATETIME the read path accepts');

        self::assertNull($repo->findByUserId($this->uid('l12-never')), 'unknown user reads null through the named-bind path');

        $live = $this->sessionKey('two');
        $repo->save($uid, $live);

        $repo->delete($uid, $first);
        $row = $repo->findByUserId($uid);
        self::assertIsArray($row, 'a stale-key-qualified delete must no-op — the rotated live credential survives (phlix-lastfm-015)');
        self::assertSame($live, $row['session_key']);

        $repo->delete($uid, $live);
        self::assertNull($repo->findByUserId($uid), 'the key-qualified arm removes the matching row');

        $third = $this->sessionKey('three');
        $repo->save($uid, $third);
        self::assertIsArray($repo->findByUserId($uid));
        $repo->delete($uid);
        self::assertNull($repo->findByUserId($uid), 'the unconditional arm removes by user_id');
    }

    /**
     * The S-20 user-link posture, executed live: zero foreign keys on any
     * of the three tables (both information_schema views), and the store
     * accepts + returns an orphan row although this scratch schema holds
     * no users table at all — the database enforces nothing; lifecycle is
     * owned by the two delete code paths. A bolted-on FK would fork the
     * host-pinned mirror AND redden this leg.
     */
    public function test_user_link_declares_no_foreign_keys_and_tolerates_orphan_rows(): void
    {
        $this->ensureSchema();

        $tableList = "'" . implode("', '", self::TABLES) . "'";

        $fks = self::db()->query("SELECT CONSTRAINT_NAME, TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ($tableList)");
        self::assertIsArray($fks);
        self::assertSame([], $fks, 'S-20: user_id carries NO database-enforced foreign key — the host 023/089 mirrors declare none and a plugin-side bolt would fork the parity-pinned schema');

        $refs = self::db()->query("SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($tableList) AND REFERENCED_TABLE_NAME IS NOT NULL");
        self::assertIsArray($refs);
        self::assertSame([], $refs, 'no key-column usage may reference another table — the whole trio is FK-free by decision');

        $repo = new LastfmSessionRepository(self::db());
        $orphan = $this->uid('l12-orphan');
        $key = $this->sessionKey('orphan');
        $repo->save($orphan, $key);
        $row = $repo->findByUserId($orphan);
        self::assertIsArray($row, 'the store must accept an orphan user_id although this scratch schema contains NO users table at all — DB-enforced existence is not part of the posture');
        self::assertSame($key, $row['session_key']);

        $repo->delete($orphan);
        self::assertNull($repo->findByUserId($orphan), 'the orphan is inert and removable by both delete paths — host-side sweep owns any leftovers this leaves behind');
    }

    /**
     * @return array{0:string,1:int,2:string,3:string} host, port, user, password
     */
    private static function databaseConfig(): array
    {
        $host = getenv('DB_HOST');
        $port = getenv('DB_PORT');
        $user = getenv('DB_USER');
        $password = getenv('DB_PASSWORD');

        return [
            is_string($host) && $host !== '' ? $host : '127.0.0.1',
            is_string($port) && $port !== '' ? (int) $port : 3306,
            is_string($user) && $user !== '' ? $user : 'root',
            is_string($password) ? $password : '',
        ];
    }

    private static function dropScratchDatabase(): void
    {
        if (self::$adminConnection instanceof Connection && self::$scratchDb !== '') {
            try {
                self::$adminConnection->query('DROP DATABASE IF EXISTS `' . self::$scratchDb . '`');
            } catch (Throwable) {
                // Teardown must never mask the test result; the scratch
                // prefix keeps a leaked DB greppable for the hygiene pass.
            }
        }
    }

    private static function db(): Connection
    {
        if (!(self::$db instanceof Connection)) {
            self::fail('integration connection vanished mid-run — setUpBeforeClass premise is broken');
        }

        return self::$db;
    }

    private function ensureSchema(): void
    {
        (new LastfmMigrationRunner(self::db()))->run();
    }

    /**
     * @return list<string> Every table in the scratch database, sorted.
     */
    private function showTables(): array
    {
        $rows = self::db()->query('SHOW TABLES');
        self::assertIsArray($rows, 'SHOW TABLES must return a row list on a live server');
        $names = [];
        foreach ($rows as $row) {
            $names[] = (string) reset($row);
        }
        sort($names);

        return $names;
    }

    /**
     * @return array<string,string> Table => SHOW CREATE TABLE text (structural snapshot).
     */
    private function createTableSnapshots(): array
    {
        $snapshots = [];
        foreach (self::TABLES as $table) {
            $rows = self::db()->query("SHOW CREATE TABLE `$table`");
            self::assertIsArray($rows, "SHOW CREATE TABLE $table must return its row on a live server");
            self::assertNotEmpty($rows, "SHOW CREATE TABLE $table came back empty");
            $snapshots[$table] = (string) reset($rows[0]);
        }

        return $snapshots;
    }

    /**
     * @return list<int> Warning codes from SHOW WARNINGS on the working connection.
     */
    private function warningCodes(): array
    {
        $rows = self::db()->query('SHOW WARNINGS');
        self::assertIsArray($rows);

        return array_map(
            static fn (array $row): int => (int) ($row['Code'] ?? 0),
            $rows
        );
    }

    private function countSessions(): int
    {
        $rows = self::db()->query('SELECT COUNT(*) AS row_count FROM lastfm_sessions');
        self::assertIsArray($rows);
        self::assertNotEmpty($rows);

        return (int) reset($rows[0]);
    }

    /**
     * A distinct, schema-safe user id (the column is VARCHAR(36)).
     */
    private function uid(string $tag): string
    {
        return $tag . '-' . bin2hex(random_bytes(4));
    }

    /**
     * A well-formed session key: printable, control/format-free, inside
     * the shared byte ceiling of LastfmApi::normalizeSessionField().
     */
    private function sessionKey(string $tag): string
    {
        return 'sk-' . $tag . '-' . bin2hex(random_bytes(6));
    }

    /**
     * @return list<string> TABLES, sorted — the expected SHOW TABLES result.
     */
    private static function sortedTables(): array
    {
        $names = self::TABLES;
        sort($names);

        return $names;
    }
}
