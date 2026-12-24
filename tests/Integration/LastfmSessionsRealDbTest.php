<?php

/**
 * Integration::LastfmSessionsRealDbTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Plugins\Scrobbler\Lastfm;

use PDO;
use PDOException;
use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Phlix\Shared\Security\SodiumTokenCipher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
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
 * MySQL 8.x.
 *
 * The row-alias `AS new` spelling is load-bearing — MySQL 8.0.20
 * deprecated `VALUES(col)` inside ON DUPLICATE KEY UPDATE (Warning 1287) —
 * and that deprecation is a TEXT-protocol observable: under the native
 * prepared-statement protocol the vendor Connection uses
 * (ATTR_EMULATE_PREPARES=false), the server refuses every
 * INSERT ... ON DUPLICATE KEY UPDATE at prepare time with Error 1295
 * regardless of spelling, and that 1295 is what the session condition list
 * structurally reports; mysqlnd then falls back to COM_QUERY, which is why
 * the statements still execute (the functional both-arms pin observes
 * exactly that). The vendor-path test therefore pins [1295] verbatim —
 * spelling-blind, honestly labelled, carrying no 1287 information — and the
 * convicting 1287 teeth live in the emulated-protocol arm, which replays
 * save()'s OWN captured statement text: the shipped row-alias must draw
 * zero conditions there while a VALUES()-spelled control draws the
 * deprecation (measured 2-vs-0 on MySQL 8.0.46). A silent regression to
 * the deprecated spelling reddens a named test; the control arm proves the
 * detection method itself is not vacuous.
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
#[CoversClass(LastfmMysqlPlaybackStateStore::class)]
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
        // S-lastfm-017 (verdict d23kc r1, info): the premise this gate protects
        // is "the server accepts the row-alias spelling", NOT "the server is
        // 8.x" — the estate already ships the tested predicate for the real
        // premise (UpsertSyntax::supportsAlias: >= 8.0.19, MariaDB excluded,
        // an unknown format assumed modern). The literal '8.' prefix test was a
        // stricter proxy that reddened a venue which provably supports the
        // syntax (measured on the live 9.7.4: the alias-form upsert executes
        // and re-executes). The loud-red law is unchanged for a family that
        // genuinely rejects the spelling — MariaDB and pre-8.0.19 MySQL still
        // fail here, never skip.
        if (!\Phlix\Shared\Database\UpsertSyntax::supportsAlias($version)) {
            self::fail(sprintf(
                'The row-alias upsert (INSERT ... AS new, MySQL 8.0.19+) requires a server that supports it; the configured server reports VERSION()=%s — provision a supporting MySQL venue instead of running this suite on a family that rejects the load-bearing spelling.',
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
     * its exact canonical shape (VARCHAR(36) user PK, VARCHAR(255) key —
     * the live host's owner-widened shape that carries a cipher envelope,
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
            ['COLUMN_NAME' => 'session_key', 'COLUMN_TYPE' => 'varchar(255)', 'IS_NULLABLE' => 'NO'],
            ['COLUMN_NAME' => 'connected_at', 'COLUMN_TYPE' => 'datetime', 'IS_NULLABLE' => 'NO'],
            ['COLUMN_NAME' => 'expires_at', 'COLUMN_TYPE' => 'datetime', 'IS_NULLABLE' => 'YES'],
        ], $columns, 'the live server must hold the final mirrored sessions shape — canonical VARCHAR(36) (parity probe answers its own skip-ALTER), owner-widened VARCHAR(255) key ceiling (live host ALTER 2026-12-12), reserved NULL expires_at');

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

        // phlix-lastfm-010: the TTL sweep deletes on updated_at, so BOTH
        // durable tables must ship a range-accessible index over it —
        // without one the sweep range-scans the hottest write table on
        // every pass. Pinned live, not just in the DDL text.
        foreach ([
            CreateLastfmPlaybackStateTable::NAME_START => 'idx_lastfm_playback_start_updated_at',
            CreateLastfmPlaybackStateTable::NAME_CLAIM => CreateLastfmPlaybackStateTable::CLAIM_UPDATED_AT_INDEX,
        ] as $table => $indexName) {
            $sweepIndex = self::db()->query("SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND INDEX_NAME = '$indexName'");
            self::assertIsArray($sweepIndex);
            self::assertSame(
                [['INDEX_NAME' => $indexName, 'COLUMN_NAME' => 'updated_at']],
                $sweepIndex,
                "$table must carry the named updated_at sweep index on the live server"
            );
        }

        $engines = self::db()->query('SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME');
        self::assertIsArray($engines);
        self::assertSame([
            ['TABLE_NAME' => CreateLastfmPlaybackStateTable::NAME_START, 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'],
            ['TABLE_NAME' => CreateLastfmPlaybackStateTable::NAME_CLAIM, 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'],
            ['TABLE_NAME' => 'lastfm_sessions', 'ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'],
        ], $engines, 'ENGINE=InnoDB + utf8mb4_unicode_ci must land as written on the real server (host 089 mirror pins)');

        // S-lastfm-006 (findings phlix-lastfm-005 / -031 / -032), fresh
        // half: the shape the CREATE declares must be the shape the ENGINE
        // holds — the BIGINT epochs, the 255-char envelope carrier, and
        // the binary collation on the opaque key columns. The table-level
        // collation above stays utf8mb4_unicode_ci BY DESIGN (it is the
        // host 089 mirror pin); only the rostered key columns override it.
        $shape = self::db()->query(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND ((TABLE_NAME = \'' . CreateLastfmPlaybackStateTable::NAME_START . '\' AND COLUMN_NAME IN (\'session_id\', \'started_at\'))
                  OR (TABLE_NAME = \'' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '\' AND COLUMN_NAME IN (\'session_id\', \'session_key\', \'scrobble_timestamp\', \'not_before_at\')))
              ORDER BY TABLE_NAME, COLUMN_NAME'
        );
        self::assertIsArray($shape);
        $shapeRows = [];
        foreach ($shape as $row) {
            $shapeRows[$row['TABLE_NAME'] . '.' . $row['COLUMN_NAME']] = [
                'type' => (string) $row['COLUMN_TYPE'],
                'collation' => $row['COLLATION_NAME'] === null ? null : (string) $row['COLLATION_NAME'],
            ];
        }
        self::assertSame([
            'type' => 'varchar(64)',
            'collation' => 'utf8mb4_bin',
        ], $shapeRows[CreateLastfmPlaybackStateTable::NAME_START . '.session_id'], 'the start pair anchor lands binary-collated [lastfm-032]');
        self::assertSame([
            'type' => 'bigint',
            'collation' => null,
        ], $shapeRows[CreateLastfmPlaybackStateTable::NAME_START . '.started_at'], 'started_at lands BIGINT — the signed-INT 2038 ceiling is gone [lastfm-031]');
        self::assertSame([
            'type' => 'varchar(64)',
            'collation' => 'utf8mb4_bin',
        ], $shapeRows[CreateLastfmPlaybackStateTable::NAME_CLAIM . '.session_id'], 'the claim pair anchor lands binary-collated [lastfm-032]');
        self::assertSame([
            'type' => 'varchar(255)',
            'collation' => 'utf8mb4_bin',
        ], $shapeRows[CreateLastfmPlaybackStateTable::NAME_CLAIM . '.session_key'], 'the envelope carrier lands at the 255 width, binary-collated [lastfm-005, -032]');
        self::assertSame([
            'type' => 'bigint',
            'collation' => null,
        ], $shapeRows[CreateLastfmPlaybackStateTable::NAME_CLAIM . '.scrobble_timestamp'], 'scrobble_timestamp lands BIGINT [lastfm-031]');
        self::assertSame([
            'type' => 'bigint',
            'collation' => null,
        ], $shapeRows[CreateLastfmPlaybackStateTable::NAME_CLAIM . '.not_before_at'], 'not_before_at lands BIGINT — the -014 DB-clock maturity stamp needs the headroom [lastfm-031]');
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
     * phlix-lastfm-010, executed live: a legacy box whose claim table
     * predates the sweep index. The table is lowered to the pre-index
     * shape (DROP INDEX), the once-per-process latch is reset to what a
     * fresh worker sees, and one ensure must bring the index back via the
     * guarded ADD KEY — the STATISTICS probe proves absent, so the ALTER
     * fires; a re-ensure afterwards is a proven no-op. This is the leg
     * that makes the sweep's "indexed range delete" docblock true on
     * every installed box, not only on fresh installs.
     */
    public function test_claim_index_parity_leg_repairs_a_legacy_box(): void
    {
        $this->ensureSchema();
        $claim = CreateLastfmPlaybackStateTable::NAME_CLAIM;
        $index = CreateLastfmPlaybackStateTable::CLAIM_UPDATED_AT_INDEX;

        self::db()->query("ALTER TABLE `$claim` DROP INDEX `$index`");
        self::assertSame(
            [],
            self::db()->query("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$claim' AND INDEX_NAME = '$index'"),
            'the legacy shape must be genuinely index-less before the repair'
        );

        try {
            // Fresh worker: both parity latches unset.
            (new \ReflectionProperty(CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))->setValue(null, false);
            (new \ReflectionProperty(CreateLastfmSessionsTable::class, 'userIdParityDone'))->setValue(null, false);

            $this->ensureSchema();

            self::assertSame(
                [['INDEX_NAME' => $index]],
                self::db()->query("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$claim' AND INDEX_NAME = '$index'"),
                'the parity leg must ADD the named sweep index on the live server'
            );

            // The repair is once-per-table: with the latch now set, a
            // re-ensure must leave the schema byte-identical (zero DDL).
            $before = $this->createTableSnapshots();
            $this->ensureSchema();
            self::assertSame($before, $this->createTableSnapshots(), 'the latched re-ensure must issue no further DDL against the repaired table');
        } finally {
            // Restore the fresh-install shape for whatever runs next in
            // the scratch DB (order-independence law).
            (new \ReflectionProperty(CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))->setValue(null, false);
        }
    }

    /**
     * S-lastfm-006 (findings phlix-lastfm-005 / -031 / -032), the aged-box
     * replay: a fresh-install schema is LOWERED to the retired shape —
     * the 64-char claim key, the signed-INT epochs, the case-insensitive
     * PK anchors — and one ensure of the shipped runner must bring every
     * rostered column back to the canonical shape on the live server,
     * with the queued row's data intact. Then the two functional
     * convictions the mocks can never carry:
     *
     *  - the -005 truncation hazard is CLOSED from the plugin side: after
     *    the repair a keyed enqueue round-trips the full `v1:` envelope
     *    byte-exact (the same write on the lagged column is what the
     *    sibling test measures chopping at 64);
     *  - the -032 collapse is CLOSED: two session_ids differing only by
     *    case are ONE PK row on the lowered unicode_ci shape (the second
     *    INSERT IGNORE is silently swallowed — the latent collision the
     *    finding names) and TWO rows after the batch converges the
     *    collation to utf8mb4_bin.
     *
     * The latched re-ensure afterwards is a proven no-op (SHOW CREATE
     * TABLE byte-identical), the same zero-DDL law the index leg pins.
     */
    public function test_shape_parity_batch_repairs_an_aged_box_on_the_live_server(): void
    {
        $this->ensureSchema();
        $start = CreateLastfmPlaybackStateTable::NAME_START;
        $claim = CreateLastfmPlaybackStateTable::NAME_CLAIM;

        self::db()->query("DELETE FROM `$claim`");
        self::db()->query("DELETE FROM `$start`");

        // Age the box: the retired pre-S-lastfm-006 spelling, live.
        self::db()->query("ALTER TABLE `$start` MODIFY `session_id` VARCHAR(64) NOT NULL, MODIFY `started_at` INT NOT NULL DEFAULT 0");
        self::db()->query("ALTER TABLE `$claim` MODIFY `session_id` VARCHAR(64) NOT NULL, MODIFY `session_key` VARCHAR(64) NOT NULL DEFAULT '', MODIFY `scrobble_timestamp` INT NOT NULL DEFAULT 0, MODIFY `not_before_at` INT NOT NULL DEFAULT 0");

        $lowered = self::db()->query(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (\'' . $start . '\', \'' . $claim . '\')
                AND COLUMN_NAME IN (\'session_id\', \'session_key\', \'started_at\', \'scrobble_timestamp\', \'not_before_at\')'
        );
        self::assertIsArray($lowered);
        foreach ($lowered as $row) {
            self::assertNotSame(
                'utf8mb4_bin',
                (string) ($row['COLLATION_NAME'] ?? ''),
                'premise: the aged box has no binary-collated key column left'
            );
        }

        // The -032 collapse, measured on the aged shape: case-distinct
        // session ids are ONE PK row under the case-insensitive collation.
        self::db()->query("INSERT IGNORE INTO `$claim` (session_id, media_item_id, user_id, state, session_key) VALUES ('shp006', 'm', 'u', 'queued', 'k1')");
        self::db()->query("INSERT IGNORE INTO `$claim` (session_id, media_item_id, user_id, state, session_key) VALUES ('SHP006', 'm', 'u', 'queued', 'k2')");
        $collapsed = self::db()->query("SELECT COUNT(*) AS n FROM `$claim` WHERE media_item_id = 'm'");
        self::assertIsArray($collapsed);
        self::assertSame(1, (int) $collapsed[0]['n'], 'premise: on the aged collation the case-distinct pair COLLAPSES into one PK row [lastfm-032]');
        self::db()->query("DELETE FROM `$claim`");

        try {
            // Fresh worker: every parity latch unset.
            (new \ReflectionProperty(CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))->setValue(null, false);
            (new \ReflectionProperty(CreateLastfmPlaybackStateTable::class, 'columnShapeParityDone'))->setValue(null, false);
            (new \ReflectionProperty(CreateLastfmSessionsTable::class, 'userIdParityDone'))->setValue(null, false);

            $this->ensureSchema();

            $repaired = self::db()->query(
                'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (\'' . $start . '\', \'' . $claim . '\')
                    AND COLUMN_NAME IN (\'session_id\', \'session_key\', \'started_at\', \'scrobble_timestamp\', \'not_before_at\')
                  ORDER BY TABLE_NAME, COLUMN_NAME'
            );
            self::assertIsArray($repaired);
            $byKey = [];
            foreach ($repaired as $row) {
                $byKey[$row['TABLE_NAME'] . '.' . $row['COLUMN_NAME']] = strtolower((string) $row['COLUMN_TYPE']) . '|' . strtolower((string) ($row['COLLATION_NAME'] ?? ''));
            }
            self::assertSame([
                $start . '.session_id' => 'varchar(64)|utf8mb4_bin',
                $start . '.started_at' => 'bigint|',
                $claim . '.not_before_at' => 'bigint|',
                $claim . '.scrobble_timestamp' => 'bigint|',
                $claim . '.session_id' => 'varchar(64)|utf8mb4_bin',
                $claim . '.session_key' => 'varchar(255)|utf8mb4_bin',
            ], $byKey, 'the batch must converge every rostered column of the aged box to the fresh shape on the live server [lastfm-005, -031, -032]');

            // The -032 collapse is gone: the same case-distinct pair is
            // now TWO rows.
            self::db()->query("INSERT IGNORE INTO `$claim` (session_id, media_item_id, user_id, state, session_key) VALUES ('shp006', 'm', 'u', 'queued', 'k1')");
            self::db()->query("INSERT IGNORE INTO `$claim` (session_id, media_item_id, user_id, state, session_key) VALUES ('SHP006', 'm', 'u', 'queued', 'k2')");
            $distinct = self::db()->query("SELECT COUNT(*) AS n FROM `$claim` WHERE media_item_id = 'm'");
            self::assertIsArray($distinct);
            self::assertSame(2, (int) $distinct[0]['n'], 'post-repair, byte-distinct keys hold distinct PK rows — the collapse window is closed [lastfm-032]');
            self::db()->query("DELETE FROM `$claim`");

            // The -005 hazard is closed from the plugin side: a keyed
            // enqueue on the REPAIRED column carries the full envelope.
            $cipher = SodiumTokenCipher::fromConfig(str_repeat('3', 64), null, new NullLogger());
            self::assertInstanceOf(SodiumTokenCipher::class, $cipher);
            $store = new LastfmMysqlPlaybackStateStore($this->storeConnection(), $cipher);
            $sid = 'shp006-' . bin2hex(random_bytes(4));
            $plain = str_repeat('k', 64);
            self::assertTrue($store->claimPair($sid, 'shp006-m', 'shp006-user', $plain, 'Track', 'Artist', null, 1765000000));
            $store->markQueued($sid, 'shp006-m', 1, 0);
            $stored = self::db()->query('SELECT session_key FROM `' . $claim . '` WHERE session_id = :s', ['s' => $sid]);
            self::assertIsArray($stored);
            $envelope = (string) $stored[0]['session_key'];
            self::assertGreaterThan(64, strlen($envelope), 'the envelope landed WHOLE on a box the batch repaired — no owner ALTER needed [lastfm-005]');
            self::assertSame($plain, $cipher->decrypt($envelope), 'byte-exact round trip through the repaired column');
            self::db()->query('DELETE FROM `' . $claim . '`');

            // Latched re-ensure: the repair is once-per-table, the next
            // ensure must leave the schema byte-identical.
            $before = $this->createTableSnapshots();
            $this->ensureSchema();
            self::assertSame($before, $this->createTableSnapshots(), 'the latched re-ensure issues no further DDL against the repaired shapes');
        } finally {
            (new \ReflectionProperty(CreateLastfmPlaybackStateTable::class, 'columnShapeParityDone'))->setValue(null, false);
            (new \ReflectionProperty(CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))->setValue(null, false);
            self::db()->query("DELETE FROM `$claim`");
            self::db()->query("DELETE FROM `$start`");
        }
    }

    /**
     * The S-lastfm-004 down() contract, executed live: the sessions
     * uninstall leg is a NO-OP (the table is host-owned — a plugin
     * uninstall must never destroy it or its rows), while the playback
     * leg drops exactly the two plugin-owned tables. A re-applied runner
     * recreates the full schema and the host-owned session row is still
     * there — untouched by both legs.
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
        self::assertSame(
            ['lastfm_sessions'],
            $this->showTables(),
            'the plugin uninstall legs may drop ONLY the plugin-owned tables — lastfm_sessions is host-owned and must survive both down() calls (S-lastfm-004, phlix-lastfm-028)'
        );
        self::assertIsArray(
            $repo->findByUserId($uid),
            'the host-owned table keeps its rows across the plugin down() legs — no plugin path drops it'
        );

        $this->ensureSchema();
        self::assertSame(self::sortedTables(), $this->showTables(), 'the runner must recreate the full schema after uninstall legs');
        // S-lastfm-017: the claim is about THIS test's row, so THIS test's row
        // is what gets counted. The pre-fix assertion counted the whole table
        // and expected exactly 1, which only held while the class never ran
        // (its setUpBeforeClass was the version-guard red); an earlier test in
        // the same scratch database legitimately leaves its own session row
        // behind, and the scratch DB is dropped per-class, not per-test. A
        // whole-table count here measures the suite's order, not the law.
        self::assertSame(
            1,
            $this->countSessionsFor($uid),
            'the session row outlives the playback-table drop — the host-owned data was never touched',
        );
    }

    /**
     * The reference save path, live, under the vendor's native protocol:
     * the row-alias upsert executes on both arms (fresh INSERT, then the
     * real duplicate-key UPDATE after the rotate) with named binds — the
     * key swap is the functional conviction a mock never could deliver
     * (reviewer MUTATION-A reddens this leg via server 1062). The condition
     * readout is pinned to EXACTLY the structural [1295]: MySQL's native
     * prepared-statement protocol refuses INSERT ... ON DUPLICATE KEY UPDATE
     * at prepare for EVERY spelling — the `AS new` row-alias form and the
     * deprecated VALUES() form alike (measured on 8.0.46 in review r1) — and
     * mysqlnd's COM_QUERY fallback is what actually persists the row. That
     * readout is therefore spelling-blind by physics; Warning 1287 is
     * convicted where it genuinely surfaces, in the emulated-protocol arm
     * below. (S-lastfm-12 r1: the former assertNotContains(1287) theater on
     * this path could never fire and hid nothing — replaced with the honest
     * full condition set.)
     */
    public function test_row_alias_upsert_executes_both_arms_under_the_native_protocol(): void
    {
        $this->ensureSchema();
        $repo = new LastfmSessionRepository(self::db());
        $uid = $this->uid('l12-odku');
        $first = $this->sessionKey('alpha');
        $rotated = $this->sessionKey('bravo');

        $repo->save($uid, $first);
        $codes = $this->warningCodes();
        self::assertSame(
            [1295],
            $codes,
            'the native protocol refuses every ODKU spelling at prepare — the vendor condition readout must be exactly the structural [1295] (mysqlnd COM_QUERY fallback still executed the statement; the row below is the proof). Live codes [' . implode(', ', $codes) . ']; Warning 1287 is convicted where it actually surfaces: the emulated-protocol arm'
        );
        $row = $repo->findByUserId($uid);
        self::assertIsArray($row, 'named-bind findByUserId must return the fresh row on a live server');
        self::assertSame($uid, $row['user_id']);
        self::assertSame($first, $row['session_key']);

        $repo->save($uid, $rotated);
        $codes = $this->warningCodes();
        self::assertSame(
            [1295],
            $codes,
            'the duplicate-key arm must land the same structural [1295] readout on the native protocol (spelling-blind). Live codes [' . implode(', ', $codes) . ']'
        );
        $row = $repo->findByUserId($uid);
        self::assertIsArray($row);
        self::assertSame($rotated, $row['session_key'], 'the duplicate-key arm must actually execute the row-alias UPDATE (key swap is the proof; mock pins never could be)');
    }

    /**
     * Where Warning 1287 actually lives (S-lastfm-12 r1 cure, MAJOR): the
     * deprecation surfaces only on the TEXT protocol — the native
     * prepared-statement protocol refuses ODKU outright for every spelling
     * (reviewer r1 measured: both forms draw Error 1295 at prepare, and
     * mysqlnd's COM_QUERY fallback executes them while SHOW WARNINGS sticks
     * at the structural [1295]). So the acceptance premise 'no Warning-1287
     * regression on the reference save path' is guarded where it is
     * observable: this arm replays save()'s OWN captured composed statement
     * (production text, not a hand-copy) through PDO with
     * ATTR_EMULATE_PREPARES=true against the same scratch schema. The
     * shipped row-alias must draw ZERO conditions on both arms; a VALUES()
     * control spelling must draw 1287 (measured warning_count=2 on 8.0.46).
     * A rewrite of save() to the deprecated spelling reddens THIS test by
     * name (reviewer MUTATION-B), and the control proves the detection is
     * non-vacuous in both directions.
     */
    public function test_emulated_protocol_arm_convicts_values_spelling_warning_1287_and_clears_the_shipped_row_alias(): void
    {
        $this->ensureSchema();

        // Capture the SHIPPED statement text + named bind map by pointing the
        // repository at a recording Connection (never contacts a server).
        $probe = new class extends Connection
        {
            public string $capturedSql = '';
            /** @var array<string,string> */
            public array $capturedParams = [];

            public function __construct()
            {
                // Deliberately skip the parent ctor: no PDO handle is ever
                // opened; this recorder only observes the composed call.
            }

            public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
            {
                $this->capturedSql = (string) $query;
                $this->capturedParams = is_array($params) ? $params : [];

                return [];
            }
        };

        (new LastfmSessionRepository($probe))->save($this->uid('l12-probe'), $this->sessionKey('probe'));

        self::assertNotSame('', $probe->capturedSql, 'the recorder arm failed to capture save()\'s composed statement — the replay premise is dead');
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $probe->capturedSql, 'capture premise — the recorded statement must be the upsert itself');
        self::assertStringContainsString('AS new', $probe->capturedSql, 'the shipped save() must emit the row-alias `AS new` spelling — a rewrite to VALUES() lands HERE as a named regression (S-lastfm-12 r1, reviewer MUTATION-B)');
        self::assertSame(['user_id', 'session_key'], array_keys($probe->capturedParams), 'the recorder must observe save()\'s named bind map — renamed/extra parameters demand a conscious update of this replay arm');

        $controlSql = str_replace(
            ['new.session_key', 'new.connected_at'],
            ['VALUES(session_key)', 'VALUES(connected_at)'],
            $probe->capturedSql
        );
        self::assertNotSame(
            $probe->capturedSql,
            $controlSql,
            'the control transform was a no-op — save() no longer carries the `new.` references the control rewrites, so the shipped spelling already regressed; this named guard convicted that too'
        );

        [$host, $port, $user, $password] = self::databaseConfig();
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, self::$scratchDb),
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => true,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );

        // SHIPPED arm: the production statement, both upsert arms, text
        // protocol — every condition-free. This is the pin with teeth.
        $uidShip = $this->uid('l12-emu-ship');
        $shipRotated = $this->sessionKey('ship2');
        foreach ([$this->sessionKey('ship'), $shipRotated] as $arm => $key) {
            $stmt = $pdo->prepare($probe->capturedSql);
            $stmt->bindValue(':user_id', $uidShip);
            $stmt->bindValue(':session_key', $key);
            $stmt->execute();
            self::assertSame(
                [],
                $this->warningCodesOn($pdo),
                sprintf('the shipped row-alias statement drew conditions on the text protocol (%s arm) — zero-warning is the load-bearing posture this arm exists for', $arm === 0 ? 'INSERT' : 'ON DUPLICATE KEY UPDATE')
            );
        }

        // CONTROL arm: the deprecated VALUES() spelling — must draw 1287.
        $uidCtl = $this->uid('l12-emu-ctl');
        $controlCodes = [];
        foreach ([$this->sessionKey('ctl'), $this->sessionKey('ctl2')] as $key) {
            $stmt = $pdo->prepare($controlSql);
            $stmt->bindValue(':user_id', $uidCtl);
            $stmt->bindValue(':session_key', $key);
            $stmt->execute();
            $controlCodes = $this->warningCodesOn($pdo);
        }
        self::assertGreaterThan(
            0,
            count($controlCodes),
            'the VALUES() control drew NO conditions on the text protocol — the detection method itself is broken, which would have made every 1287 pin vacuous (reviewer measured warning_count=2 for this spelling on MySQL 8.0.46)'
        );
        self::assertContains(
            1287,
            $controlCodes,
            'the deprecated VALUES() spelling must draw MySQL Warning 1287 on the text protocol — live codes [' . implode(', ', $controlCodes) . '] (positive control: the shipped arm above is clean, this one is not)'
        );

        // Functional sanity: the replayed statements really persisted through
        // the text protocol — read back over the vendor connection.
        $repo = new LastfmSessionRepository(self::db());
        $row = $repo->findByUserId($uidShip);
        self::assertIsArray($row, 'the emulated-arm replayed statement must have actually persisted through COM_QUERY');
        self::assertSame($shipRotated, $row['session_key'], 'the text-protocol upsert must have executed BOTH arms (rotate swap)');

        $repo->delete($uidShip);
        $repo->delete($uidCtl);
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
     * PLATE2-LASTFM-CIPHER: at-rest encryption executed on the live server.
     * The repository runs with a REAL SodiumTokenCipher (the shared v0.60.0
     * SSOT, same fromConfig key vocabulary the host delegation reads) and the
     * column now carries VARCHAR(255): the stored bytes must be the `v1:`
     * envelope LONGER than the retired 64-char ceiling (the widening is what
     * this arm executes — on the pre-ALTER shape this save died with 1406
     * data-too-long), the read path must hand back the plaintext, a legacy
     * plaintext row must still pass through untagged, an envelope written
     * under a foreign key must read as "not connected", and the keyed delete
     * must re-qualify through real ciphertext. Red-first: written and
     * executed against the VARCHAR(64) tree before the DDL leg landed.
     */
    public function test_cipher_wired_at_rest_round_trip_on_the_live_column(): void
    {
        $this->ensureSchema();

        $cipher = SodiumTokenCipher::fromConfig(str_repeat('3', 64), null, new NullLogger());
        self::assertInstanceOf(SodiumTokenCipher::class, $cipher, 'fromConfig must accept the pinned 64-hex key form on this venue (sodium ext)');
        $repo = new LastfmSessionRepository(self::db(), $cipher);

        $uid = $this->uid('pl2-atrest');
        $plain = $this->sessionKey('atrest');

        $repo->save($uid, $plain);

        $stored = self::db()->query(
            'SELECT session_key FROM lastfm_sessions WHERE user_id = :user_id',
            ['user_id' => $uid]
        );
        self::assertIsArray($stored);
        self::assertCount(1, $stored);
        $envelope = (string) $stored[0]['session_key'];
        self::assertStringStartsWith('v1:', $envelope, 'the COLUMN must hold the frozen envelope — plaintext at rest is the finding this leg closes');
        self::assertNotSame($plain, $envelope);
        self::assertGreaterThan(64, strlen($envelope), 'the envelope exceeds the retired 64-char ceiling — this arm only survives on the widened VARCHAR(255) column (pre-ALTER conviction: 1406 at save)');
        self::assertLessThanOrEqual(255, strlen($envelope), 'the envelope must sit inside the live host column width owner-ALTERed 2026-12-12');

        $row = $repo->findByUserId($uid);
        self::assertIsArray($row, 'the envelope written at rest must read back as a live session');
        self::assertSame($plain, $row['session_key'], 'the decrypted plaintext, never ciphertext, flows to callers');

        // Transitional coexistence: a cipher-less repository writes a legacy
        // plaintext row; the KEYED reader must still open it (untagged
        // pass-through, S-lastfm-18 law 2 executed against a real column).
        $legacyUid = $this->uid('pl2-legacy');
        $legacyPlain = $this->sessionKey('legacyrow');
        (new LastfmSessionRepository(self::db()))->save($legacyUid, $legacyPlain);
        $legacyRow = $repo->findByUserId($legacyUid);
        self::assertIsArray($legacyRow, 'the untagged pass-through must admit a plaintext row under a cipher — mixed-shape read, live server');
        self::assertSame($legacyPlain, $legacyRow['session_key'], 'the plaintext row reads unchanged through the cipher-equipped repository');

        // A foreign-key envelope is unreadable => "not connected", live.
        $rogueUid = $this->uid('pl2-rogue');
        $rogueCipher = SodiumTokenCipher::fromConfig(str_repeat('4', 64), null, new NullLogger());
        self::assertInstanceOf(SodiumTokenCipher::class, $rogueCipher);
        (new LastfmSessionRepository(self::db(), $rogueCipher))->save($rogueUid, $this->sessionKey('rogue'));
        self::assertNull($repo->findByUserId($rogueUid), 'an envelope that fails authentication reads as not-connected on the live path too (finding -043 posture)');

        // Keyed delete re-qualifies against the REAL stored envelope.
        $repo->delete($uid, 'wrong-' . $plain);
        self::assertIsArray($repo->findByUserId($uid), 'the 015 rotation guard survives contact with real ciphertext — a mismatched key no-ops');
        $repo->delete($uid, $plain);
        self::assertNull($repo->findByUserId($uid), 'the re-qualified keyed delete removes exactly the matching envelope row');

        $this->deleteSessionRowsByPrefix('pl2-');
    }

    /**
     * PLATE2-LASTFM-QUEUE: at-rest encryption executed on the live queue
     * column. The claim store runs with a REAL SodiumTokenCipher (the same
     * SSOT + key vocabulary as the sessions leg above) and the shipped DDL
     * now declares VARCHAR(255): the stored bytes must be the `v1:`
     * envelope LONGER than the retired 64-char ceiling, the drain must hand
     * back the OPENED plaintext (the scrobbler signs with it), a legacy
     * plaintext row written by a cipher-less store must still drain under
     * the keyed reader (drop-in upgrade), and both an envelope written under
     * a FOREIGN key and one met by a cipher-less reader must be refused
     * row-wise — never forwarded as ciphertext. Red-first: written and
     * executed against the VARCHAR(64) plaintext tree before this leg
     * landed (stored bytes were the key verbatim, so the envelope pins
     * convicted).
     *
     * Venue note, stated honestly: the store now binds by NAME — the
     * repo's one contract, the shape the sessions repository carries from
     * phlix-lastfm-010 and this store adopted in the phlix-lastfm-013
     * conversion — which the pristine vendor `bind()` path prefixes with
     * `:` and honours without any host repair. The driver below still
     * mirrors the host's `PhlixMySQLConnection` list re-keying (measured
     * 2026-12-12: raw 0-based LIST offsets are what a PHP 8 PDOStatement
     * rejects), so this suite keeps executing on the real deploy-time road
     * while the store's associative maps pass through it untouched.
     */
    public function test_queue_cipher_wired_at_rest_round_trip_on_the_live_column(): void
    {
        $this->ensureSchema();

        $cipher = SodiumTokenCipher::fromConfig(str_repeat('3', 64), null, new NullLogger());
        self::assertInstanceOf(SodiumTokenCipher::class, $cipher, 'fromConfig must accept the pinned 64-hex key form on this venue (sodium ext)');
        $store = new LastfmMysqlPlaybackStateStore($this->storeConnection(), $cipher);

        $sid = 'pl2q-' . bin2hex(random_bytes(4));
        $mid = 'pl2q-m';
        $uid = $this->uid('pl2q');
        $plain = str_repeat('k', 64); // the field cap: worst case the queue carries

        self::assertTrue($store->claimPair($sid, $mid, $uid, $plain, 'Track', 'Artist', null, 1765000000), 'the sole INSERT IGNORE winner claims the pair');
        $store->markQueued($sid, $mid, 1, 0);

        $stored = self::db()->query(
            'SELECT session_key FROM `lastfm_scrobble_claim` WHERE session_id = :s AND media_item_id = :m',
            ['s' => $sid, 'm' => $mid]
        );
        self::assertIsArray($stored);
        self::assertCount(1, $stored);
        $envelope = (string) $stored[0]['session_key'];
        self::assertStringStartsWith('v1:', $envelope, 'the COLUMN must hold the frozen envelope — plaintext at rest in the retry queue is the half-met gap this leg closes');
        self::assertNotSame($plain, $envelope);
        self::assertGreaterThan(64, strlen($envelope), 'the envelope exceeds the retired 64-char ceiling — the widened DDL is load-bearing');
        self::assertLessThanOrEqual(255, strlen($envelope), 'and sits inside the shipped VARCHAR(255) width');

        $due = $store->dueClaims(50);
        $mine = array_values(array_filter($due, static fn (array $job): bool => $job['session_id'] === $sid));
        self::assertCount(1, $mine, 'the queued row must drain under the keyed reader');
        self::assertSame($plain, $mine[0]['session_key'], 'the drain must hand plaintext to the signer, never ciphertext');

        // Transitional coexistence, LIVE: a cipher-less store writes a
        // legacy plaintext row; the KEYED reader still admits it.
        $legacySid = 'pl2q-legacy-' . bin2hex(random_bytes(4));
        $legacyPlain = 'sk-legacy-' . bin2hex(random_bytes(4));
        $plainStore = new LastfmMysqlPlaybackStateStore($this->storeConnection());
        self::assertTrue($plainStore->claimPair($legacySid, $mid, $uid, $legacyPlain, 'Track', 'Artist', null, 1765000000));
        $plainStore->markQueued($legacySid, $mid, 1, 0);
        $due = $store->dueClaims(50);
        $legacy = array_values(array_filter($due, static fn (array $job): bool => $job['session_id'] === $legacySid));
        self::assertCount(1, $legacy, 'the untagged pass-through must admit a plaintext queue row under a cipher — mixed-shape read, live column');
        self::assertSame($legacyPlain, $legacy[0]['session_key']);

        // CLAIM law, live column (phlix-lastfm-009): what dueClaims() handed
        // out it also TOOK. The drained rows sit `submitting` on the real
        // table, not `queued` — a second worker's drain cannot hand the same
        // listen to someone else, which is the whole point of the flip. This
        // is the live conviction the store docblock sends here.
        $stateAfterDrain = self::claimRowOf($legacySid, $mid);
        self::assertIsArray($stateAfterDrain);
        self::assertSame('submitting', $stateAfterDrain['state'], 'a row dueClaims() returned was claimed by it — the queue leg is flip-and-fetch on the live column too [lastfm-009]');

        // A foreign-key envelope is refused row-wise, live.
        $rogueCipher = SodiumTokenCipher::fromConfig(str_repeat('4', 64), null, new NullLogger());
        self::assertInstanceOf(SodiumTokenCipher::class, $rogueCipher);
        $rogueSid = 'pl2q-rogue-' . bin2hex(random_bytes(4));
        (new LastfmMysqlPlaybackStateStore($this->storeConnection(), $rogueCipher))->claimPair($rogueSid, $mid, $uid, 'sk-rogue-' . bin2hex(random_bytes(4)), 'Track', 'Artist', null, 1765000000);
        $store->markQueued($rogueSid, $mid, 1, 0);
        $beforeRefusal = time();
        $due = $store->dueClaims(50);
        self::assertSame([], array_filter($due, static fn (array $job): bool => $job['session_id'] === $rogueSid), 'an envelope that fails authentication must be skipped at the drain, never forwarded (finding -043 posture, live)');

        // A refusal COSTS the row (r1 major 1, live column): it goes back to
        // `queued` with an attempt spent and a maturity outside the due
        // window, so it yields the head of the queue instead of re-taking the
        // single drain slot on every event forever.
        $rogueRow = self::claimRowOf($rogueSid, $mid);
        self::assertIsArray($rogueRow);
        self::assertSame('queued', $rogueRow['state'], 'a refused strand is handed back to the queue, not left claimed');
        self::assertSame(2, (int) $rogueRow['attempts'], 'the refusal spent an attempt on the live column');
        self::assertGreaterThanOrEqual(
            $beforeRefusal + LastfmPlaybackStateStore::REFUSAL_BACKOFF_SECONDS,
            (int) $rogueRow['not_before_at'],
            'the refused row is parked out of the due window — a strand re-queued at its own maturity starves every claim behind it [lastfm-009 r1]',
        );

        // The cipher-less reader refuses every v1: row of ours while still
        // admitting the plaintext one (the mid-wiring-mismatch road). The
        // legacy row must be re-queued first: the keyed drain above TOOK it
        // (009), so `state = 'queued'` no longer describes it — pre-009 the
        // drain was a pure read and the row was still sitting there.
        $plainStore->markQueued($legacySid, $mid, 1, 0);
        $requeuedRow = self::claimRowOf($legacySid, $mid);
        self::assertIsArray($requeuedRow);
        self::assertSame('queued', $requeuedRow['state'], 'premise: the owning worker may hand its own claim back');
        $cipherlessDue = array_values(array_filter(
            $plainStore->dueClaims(50),
            static fn (array $job): bool => str_starts_with($job['session_id'], 'pl2q')
        ));
        $cipherlessIds = array_column($cipherlessDue, 'session_id');
        self::assertContains($legacySid, $cipherlessIds, 'a cipher-less drain admits a re-queued plaintext row under the claim law — the refusal is about the key shape, never the queue leg');
        self::assertNotContains($sid, $cipherlessIds, 'a v1: row met without its cipher must be refused, never leaked upstream');
        self::assertNotContains($rogueSid, $cipherlessIds, 'a strand parked behind its refusal backoff is not due, so the next drain admits someone else');

        self::db()->query('DELETE FROM `lastfm_scrobble_claim` WHERE session_id LIKE :p', ['p' => 'pl2q%']);
    }

    /**
     * SHAPE_LAG conviction (PLATE2-LASTFM-QUEUE): why the owner ALTER is
     * MANDATORY before keying a host whose table was created by the retired
     * DDL. Against the real column lowered to VARCHAR(64) — the exact
     * pre-widening shape — a keyed enqueue draws NO error: INSERT IGNORE
     * turns the data-too-long into a warning and MySQL silently truncates
     * the envelope (measured 2026-12-12: read-back strlen is 64, a chopped
     * ciphertext). The truncated row then fails authentication at every
     * drain until its refusal budget settles it terminal — the queued
     * scrobble is stranded without ever having leaked plaintext. Restoring
     * the 255 shape makes the same enqueue round-trip byte-exact. This leg
     * is the executable evidence behind the migration docblock hazard note
     * and the owner SQL in the register.
     */
    public function test_lagging_sixty_four_column_silently_truncates_the_envelope(): void
    {
        $this->ensureSchema();
        self::db()->query('DELETE FROM `lastfm_scrobble_claim`');

        $cipher = SodiumTokenCipher::fromConfig(str_repeat('3', 64), null, new NullLogger());
        self::assertInstanceOf(SodiumTokenCipher::class, $cipher);
        $store = new LastfmMysqlPlaybackStateStore($this->storeConnection(), $cipher);
        $plain = str_repeat('k', 64);
        $mid = 'pl2lag-m';

        try {
            self::db()->query('ALTER TABLE `lastfm_scrobble_claim` MODIFY `session_key` VARCHAR(64) NOT NULL DEFAULT \'\'');

            $sid = 'pl2lag-' . bin2hex(random_bytes(4));
            self::assertTrue($store->claimPair($sid, $mid, 'pl2lag-user', $plain, 'Track', 'Artist', null, 1765000000), 'the lagged INSERT IGNORE still reports a won claim — the hazard is precisely that it never fails');
            $store->markQueued($sid, $mid, 1, 0);

            $stored = self::db()->query('SELECT session_key FROM `lastfm_scrobble_claim` WHERE session_id = :s', ['s' => $sid]);
            self::assertIsArray($stored);
            $chopped = (string) $stored[0]['session_key'];
            self::assertStringStartsWith('v1:', $chopped);
            self::assertSame(64, strlen($chopped), 'the envelope was SILENTLY TRUNCATED to the lagged column width — conviction: on a pre-ALTER host a keyed enqueue destroys its own ciphertext');
            self::assertNull($cipher->decrypt($chopped), 'the chopped envelope fails authentication — the queued scrobble is stranded (never plaintext at rest, and never replayable until the refusal budget settles it terminal)');
            $due = $store->dueClaims(50);
            self::assertSame([], array_filter($due, static fn (array $job): bool => $job['session_id'] === $sid), 'the stranded row is refused at the drain, never forwarded as garbage ciphertext');

            self::db()->query('DELETE FROM `lastfm_scrobble_claim`');
        } finally {
            self::db()->query('ALTER TABLE `lastfm_scrobble_claim` MODIFY `session_key` VARCHAR(255) NOT NULL DEFAULT \'\'');
        }

        // Fidelity on the shipped shape: the same enqueue round-trips exact.
        $freshSid = 'pl2lag-ok-' . bin2hex(random_bytes(4));
        self::assertTrue($store->claimPair($freshSid, $mid, 'pl2lag-user', $plain, 'Track', 'Artist', null, 1765000000));
        $stored = self::db()->query('SELECT session_key FROM `lastfm_scrobble_claim` WHERE session_id = :s', ['s' => $freshSid]);
        self::assertIsArray($stored);
        $envelope = (string) $stored[0]['session_key'];
        self::assertGreaterThan(64, strlen($envelope), 'on the shipped width the FULL envelope lands (proven: 64-col measured truncates at 64, so this arm only passes on the widened shape)');
        self::assertSame($plain, $cipher->decrypt($envelope), 'byte-exact round trip through the real column');

        self::db()->query('DELETE FROM `lastfm_scrobble_claim` WHERE session_id LIKE :p', ['p' => 'pl2lag%']);
    }

    /**
     * S-lastfm-011 / -015 / -034: the claim-row lifecycle executed against
     * the real column, one method per finding so each convicts on its own.
     *
     * The unit venue mirrors MySQL's write semantics; these legs are where
     * those mirrors meet a server, because every one of the three findings
     * is a claim about what the ENGINE does with a filtered DELETE or a
     * guarded upsert. The -034 arm is the one a mock cannot carry honestly
     * at all: the verdict depends on MySQL counting a no-op `ON DUPLICATE
     * KEY UPDATE` as ZERO affected rows (which the vendor reports as null
     * and the store reads as a lost claim) and a real rewrite as TWO.
     *
     * The transaction half of -011 (the offset write and the filtered
     * delete are ONE window) is pinned on the statement/verb sequence in
     * the unit suite; a single connection cannot observe its own committed
     * window, so no live leg belongs to that half here.
     */
    public function test_a_new_start_spares_live_claims_and_settles_superseded_verdicts(): void
    {
        $this->ensureSchema();

        $store = new LastfmMysqlPlaybackStateStore($this->storeConnection());
        $mid = 'cl011-m';
        $user = $this->uid('cl011');

        try {
            // A live retry on a backoff: the row is the ONLY copy of that
            // listen's submit tuple, so the pair-keyed delete used to lose
            // the scrobble outright.
            self::assertTrue($store->claimPair('cl011-queued', $mid, $user, 'sk-queued', 'Queued Track', 'Artist', null, 1765000000));
            $store->markQueued('cl011-queued', $mid, 1, 6000);
            $store->recordStart('cl011-queued', $mid, $user, 100, time());

            $survivor = self::claimRowOf('cl011-queued', $mid);
            self::assertIsArray($survivor, 'a queued retry on a live backoff survives a new start on the real table [lastfm-011]');
            self::assertSame('queued', $survivor['state']);
            self::assertSame(1, (int) $survivor['attempts'], 'and its attempt history is not the new start\'s to reset');

            // The other live state is another worker's: clearing it makes
            // the pair claimable again while a submission is on the wire.
            self::assertTrue($store->claimPair('cl011-flight', $mid, $user, 'sk-flight', 'In Flight', 'Artist', null, 1765000000));
            $store->recordStart('cl011-flight', $mid, $user, 100, time());
            $inFlight = self::claimRowOf('cl011-flight', $mid);
            self::assertIsArray($inFlight, 'a claim another worker holds is not this event\'s to release [lastfm-011]');
            self::assertSame('submitting', $inFlight['state']);

            // What a new start DOES settle is the pair's superseded verdict.
            self::assertTrue($store->claimPair('cl011-done', $mid, $user, 'sk-done', 'Done Track', 'Artist', null, 1765000000));
            $store->markDone('cl011-done', $mid);
            $settled = self::claimRowOf('cl011-done', $mid);
            self::assertIsArray($settled, 'premise: the pair settled accepted');
            self::assertSame('done', $settled['state']);
            $store->recordStart('cl011-done', $mid, $user, 100, time());
            self::assertNull(self::claimRowOf('cl011-done', $mid), 'the superseded verdict is cleared, so the new listen is not held back by it [lastfm-011]');
            self::assertIsArray($store->lookupStart('cl011-done', $mid), 'and the offset for that same pair landed — both legs applied together');
        } finally {
            $this->dropLifecycleRows('cl011');
        }
    }

    public function test_a_session_purge_keeps_settled_verdicts_so_history_is_not_re_submitted(): void
    {
        $this->ensureSchema();

        $store = new LastfmMysqlPlaybackStateStore($this->storeConnection());
        $mid = 'cl015-m';
        $user = $this->uid('cl015');

        try {
            self::assertTrue($store->claimPair('cl015-pending', $mid, $user, 'sk-pending', 'Pending Track', 'Artist', null, 1765000000));
            $store->markQueued('cl015-pending', $mid, 1, 6000);
            self::assertTrue($store->claimPair('cl015-flight', $mid, $user, 'sk-flight', 'Flight Track', 'Artist', null, 1765000000));
            self::assertTrue($store->claimPair('cl015-kept', $mid, $user, 'sk-kept', 'Kept Track', 'Artist', null, 1765000000));
            $store->markDone('cl015-kept', $mid);
            self::assertTrue($store->claimPair('cl015-term', $mid, $user, 'sk-term', 'Term Track', 'Artist', null, 1765000000));
            $store->markTerminal('cl015-term', $mid);
            self::assertTrue($store->claimPair('cl015-other', $mid, $this->uid('cl015-keep'), 'sk-other', 'Other Track', 'Artist', null, 1765000000));

            $store->deleteClaimsForUser($user);

            self::assertNull(self::claimRowOf('cl015-pending', $mid), 'a doomed replay of a dead credential goes');
            self::assertNull(self::claimRowOf('cl015-flight', $mid), 'and so does an in-flight claim that can no longer be answered');
            $kept = self::claimRowOf('cl015-kept', $mid);
            self::assertIsArray($kept, 'the accepted verdict survives the purge — a dead session key does not un-scrobble a listen [lastfm-015]');
            self::assertSame('done', $kept['state']);
            $term = self::claimRowOf('cl015-term', $mid);
            self::assertIsArray($term, 'and the terminal verdict keeps its bounded life on the TTL');
            self::assertSame('terminal', $term['state']);
            self::assertNotNull(self::claimRowOf('cl015-other', $mid), 'premise: the purge is scoped to its user');

            // The acceptance question the finding is about: reconnect, play
            // the same thing, with a FRESH timestamp and a live key.
            $reconnected = $store->claimPair('cl015-kept', $mid, $user, $this->sessionKey('reconnected'), 'Kept Track', 'Artist', null, time());
            self::assertFalse($reconnected, 'post-reconnect the identical listen must NOT win a fresh claim — that is the duplicate-history window [lastfm-015]');
            $untouched = self::claimRowOf('cl015-kept', $mid);
            self::assertIsArray($untouched);
            self::assertSame('done', $untouched['state'], 'the verdict stands, unwritten by the lost claim');
            // claimRowOf() answers state/attempts/not_before_at only, so the
            // key needs its own read — this is the suite observing a column
            // the store never selected.
            $keyRows = self::db()->query(
                'SELECT session_key FROM `lastfm_scrobble_claim` WHERE session_id = :s AND media_item_id = :m',
                ['s' => 'cl015-kept', 'm' => $mid],
            );
            self::assertIsArray($keyRows);
            self::assertSame('sk-kept', (string) $keyRows[0]['session_key'], 'and the reconnected key never lands in a row that is not its to own');
        } finally {
            $this->dropLifecycleRows('cl015');
        }
    }

    public function test_an_expired_claim_row_is_overwritten_while_a_live_one_still_admits_one_winner(): void
    {
        $this->ensureSchema();

        $store = new LastfmMysqlPlaybackStateStore($this->storeConnection());
        $mid = 'cl034-m';
        $user = $this->uid('cl034');

        try {
            self::assertTrue($store->claimPair('cl034-pair', $mid, $user, 'sk-dead', 'Dead Track', 'Artist', null, 1765000000));
            $store->markDone('cl034-pair', $mid);
            self::db()->query(
                'UPDATE `lastfm_scrobble_claim` SET updated_at = DATE_SUB(NOW(), INTERVAL ' . (LastfmPlaybackStateStore::CLAIM_TTL_SECONDS + 600) . ' SECOND) WHERE session_id = :s',
                ['s' => 'cl034-pair'],
            );
            self::assertNull($store->readClaimState('cl034-pair', $mid), 'premise: every read already calls the aged row absent — that is the asymmetry the finding names');

            self::assertTrue(
                $store->claimPair('cl034-pair', $mid, $user, 'sk-alive', 'New Track', 'Artist', 'New Album', 1765000123),
                'a dead pair key must not swallow a new identical claim until a sweep happens to run [lastfm-034]',
            );
            $rewritten = self::db()->query(
                'SELECT state, session_key, track, scrobble_timestamp, attempts FROM `lastfm_scrobble_claim` WHERE session_id = :s',
                ['s' => 'cl034-pair'],
            );
            self::assertIsArray($rewritten);
            self::assertCount(1, $rewritten, 'the expired row was REWRITTEN, not added beside');
            self::assertSame('submitting', $rewritten[0]['state'], 'the new claim owns the pair');
            self::assertSame('sk-alive', $rewritten[0]['session_key'], 'with the new submit tuple');
            self::assertSame(1765000123, (int) $rewritten[0]['scrobble_timestamp']);
            self::assertSame(0, (int) $rewritten[0]['attempts'], 'and a whole attempt budget');
            self::assertSame('submitting', $store->readClaimState('cl034-pair', $mid), 'the rewrite took the row back inside the TTL window every read already uses');

            // The guard is what keeps the one-winner law rather than
            // replacing it: a LIVE duplicate is a no-op update, and MySQL
            // counts a no-op as zero affected rows — the vendor's null,
            // which the store reads as the lost claim it must be.
            self::assertFalse(
                $store->claimPair('cl034-pair', $mid, $user, 'sk-thief', 'Stolen', 'Artist', null, 1765000999),
                'a live pair still admits exactly one winner — the upsert completed the claim law, it did not replace it [lastfm-034]',
            );
            $stillMine = self::db()->query(
                'SELECT session_key, track FROM `lastfm_scrobble_claim` WHERE session_id = :s',
                ['s' => 'cl034-pair'],
            );
            self::assertIsArray($stillMine);
            self::assertSame('sk-alive', $stillMine[0]['session_key'], 'a lost claim rewrites NOTHING on the winner\'s row');
            self::assertSame('New Track', $stillMine[0]['track']);
        } finally {
            $this->dropLifecycleRows('cl034');
        }
    }

    /**
     * S-lastfm-014 / phlix-lastfm-014: ONE clock domain, executed against
     * a live server by FAKING the skew. MySQL's session `timestamp`
     * variable freezes NOW()/UNIX_TIMESTAMP() at any instant, so the
     * store's own connection can be made to run a mysqld clock hours away
     * from this PHP process's clock — the estate's recorded host case —
     * deterministically and without touching the server.
     *
     * Pre-fix, `markQueued()` wrote a PHP-computed epoch (`time() + N`)
     * into `not_before_at` while the due test compares that column
     * against the DATABASE clock (`not_before_at <= UNIX_TIMESTAMP()`):
     * under a mysqld 2 h AHEAD of PHP the row read as due 7200 s ago and
     * early-fired straight through its backoff on the next drain; under a
     * mysqld 2 h BEHIND it the row read as maturing 7200 s late —
     * stranded, invisible to every drain until the skew elapsed. The fix
     * composes the maturity server-side (`UNIX_TIMESTAMP() + :delay`)
     * from a caller-supplied DELAY, so the row matures exactly on the
     * clock the drain reads no matter what PHP's clock says. Both skew
     * directions run the shipped statements here.
     */
    public function test_clock_skew_between_php_and_mysqld_cannot_strand_or_early_fire_a_retry(): void
    {
        $this->ensureSchema();

        $mid = 'clk014-m';
        $user = $this->uid('clk014');
        $phpNow = time();
        $ahead = $phpNow + 7200;
        $behind = $phpNow - 7200;

        // The freeze is SESSION-scoped, so one connection carries both the
        // `SET TIMESTAMP` and the store whose statements must run under it.
        $conn = $this->storeConnection();
        $store = new LastfmMysqlPlaybackStateStore($conn);

        try {
            // Leg 1 — the early-fire shape: mysqld 2 h AHEAD of PHP.
            $conn->query('SET TIMESTAMP = ' . $ahead);
            self::assertTrue($store->claimPair('clk014-ahead', $mid, $user, 'sk-ahead', 'Ahead Track', 'Artist', null, 1765000000));
            $store->markQueued('clk014-ahead', $mid, 1, 60);

            $row = self::claimRowOf('clk014-ahead', $mid);
            self::assertIsArray($row);
            self::assertSame(
                $ahead + 60,
                (int) $row['not_before_at'],
                'the maturity is the DB clock plus the delay — a PHP-stamped epoch (time() + 60) is exactly the pre-014 skew this pin convicts [lastfm-014]',
            );

            // The due test runs on the same frozen clock: 60 s short of
            // maturity there, even though PHP time() says it is hours due.
            $due = array_values(array_filter(
                $store->dueClaims(50),
                static fn (array $job): bool => $job['session_id'] === 'clk014-ahead',
            ));
            self::assertCount(0, $due, 'a row parked 60 s out on the DB clock does not early-fire through its backoff because PHP disagrees by 2 h [lastfm-014]');

            $conn->query('SET TIMESTAMP = ' . ($ahead + 61));
            $due = array_values(array_filter(
                $store->dueClaims(50),
                static fn (array $job): bool => $job['session_id'] === 'clk014-ahead',
            ));
            self::assertCount(1, $due, 'the retry fires exactly once its DB-clock delay elapses — neither stretched by PHP being ahead nor skipped [lastfm-014]');

            // Leg 2 — the stranding shape: mysqld 2 h BEHIND PHP. Pre-fix
            // the PHP epoch parked this row 7200 s past its real maturity.
            $conn->query('SET TIMESTAMP = ' . $behind);
            self::assertTrue($store->claimPair('clk014-behind', $mid, $user, 'sk-behind', 'Behind Track', 'Artist', null, 1765000000));
            $store->markQueued('clk014-behind', $mid, 1, 60);

            $row = self::claimRowOf('clk014-behind', $mid);
            self::assertIsArray($row);
            self::assertSame(
                $behind + 60,
                (int) $row['not_before_at'],
                'the behind-skew leg stamps on the DB clock too — the row is NOT parked at time() + 60 while the drain compares against a clock 2 h younger [lastfm-014]',
            );

            $due = array_values(array_filter(
                $store->dueClaims(50),
                static fn (array $job): bool => $job['session_id'] === 'clk014-behind',
            ));
            self::assertCount(0, $due, 'premise: 60 s short of maturity on the DB clock');

            $conn->query('SET TIMESTAMP = ' . ($behind + 61));
            $due = array_values(array_filter(
                $store->dueClaims(50),
                static fn (array $job): bool => $job['session_id'] === 'clk014-behind',
            ));
            self::assertCount(1, $due, 'a host whose mysqld runs behind PHP drains the retry on the backoff it asked for — the stranding half of the finding is closed [lastfm-014]');
        } finally {
            $this->dropLifecycleRows('clk014');
        }
    }

    /**
     * S-lastfm-021 (finding phlix-lastfm-024): the drain's ORDER and the
     * TTL's invisibility, executed on the live server. The unit fake
     * mirrored neither (it sorted by attempt count and ignored the wall
     * clock outright), so the queue order shipped pinned only by
     * mock-text reads. Here the law is measured against MySQL itself:
     *
     *  - two matured queued rows with different maturities drain
     *    `not_before_at ASC` — the row parked FURTHER BACK (matured
     *    earlier) goes first;
     *  - an immature backoff row is invisible to the drain (maturity leg);
     *  - a row whose `updated_at` sits past the shared TTL cutoff is
     *    invisible to the drain AND to the depth gauge, while still being
     *    physically present — the drain's `updated_at >=` leg, not the
     *    throttled sweep, is what hides it (the warm-up drain below
     *    spends the per-worker sweep throttle first, so the sweep cannot
     *    delete the aged row out from under the premise).
     *
     * The maturity values are backdated with the suite's OWN writes
     * (named binds), the same observation leg the cl034 test uses for
     * `updated_at`; the rows themselves were created by the shipped
     * claimPair/markQueued statements.
     */
    public function test_the_live_drain_orders_by_maturity_and_hides_ttl_expired_rows(): void
    {
        $this->ensureSchema();

        $store = new LastfmMysqlPlaybackStateStore($this->storeConnection());
        $mid = 'drn021-m';
        $user = $this->uid('drn021');

        // Spend the per-worker sweep throttle BEFORE the expired row
        // exists, so every drain below reads it as still-present-but-
        // invisible rather than having deleted it.
        $store->dueClaims(50);

        try {
            $baseline = $store->queuedClaimCount();

            // Seed AND names are built so every no-ORDER-BY reading
            // disagrees with the expected drain order: the row that
            // matured LATER sorts FIRST by PK (session_id), so a bare
            // index scan hands out 'a-late' ahead of 'b-early' and
            // convicts this pin red. `not_before_at ASC` must win.
            self::assertTrue($store->claimPair('drn021-a-late', $mid, $user, 'sk-late', 'Late Track', 'Artist', null, 1765000000));
            $store->markQueued('drn021-a-late', $mid, 1, 0);
            self::db()->query('UPDATE `lastfm_scrobble_claim` SET not_before_at = UNIX_TIMESTAMP() - 60 WHERE session_id = :s', ['s' => 'drn021-a-late']);

            self::assertTrue($store->claimPair('drn021-b-early', $mid, $user, 'sk-early', 'Early Track', 'Artist', null, 1765000000));
            $store->markQueued('drn021-b-early', $mid, 1, 0);
            self::db()->query('UPDATE `lastfm_scrobble_claim` SET not_before_at = UNIX_TIMESTAMP() - 120 WHERE session_id = :s', ['s' => 'drn021-b-early']);

            // Immature: a 10-minute backoff from the shipped statement —
            // due to nobody until it matures.
            self::assertTrue($store->claimPair('drn021-soon', $mid, $user, 'sk-soon', 'Soon Track', 'Artist', null, 1765000000));
            $store->markQueued('drn021-soon', $mid, 1, 600);

            // Aged out: matured (`not_before_at` 0) but past the shared
            // cutoff — the ONLY leg that can hide it is `updated_at >=`.
            self::assertTrue($store->claimPair('drn021-aged', $mid, $user, 'sk-aged', 'Aged Track', 'Artist', null, 1765000000));
            $store->markQueued('drn021-aged', $mid, 1, 0);
            self::db()->query(
                'UPDATE `lastfm_scrobble_claim` SET updated_at = DATE_SUB(NOW(), INTERVAL ' . (LastfmPlaybackStateStore::CLAIM_TTL_SECONDS + 600) . ' SECOND) WHERE session_id = :s',
                ['s' => 'drn021-aged'],
            );

            self::assertSame(
                $baseline + 2,
                $store->queuedClaimCount(),
                'the gauge counts exactly the two matured live rows — neither the immature backoff nor the TTL-expired row is pending work [lastfm-024]',
            );

            $due = array_values(array_filter(
                $store->dueClaims(50),
                static fn (array $job): bool => str_starts_with($job['session_id'], 'drn021'),
            ));

            self::assertSame(
                ['drn021-b-early', 'drn021-a-late'],
                array_column($due, 'session_id'),
                'ORDER BY not_before_at ASC on the live server: the row that matured first drains first — against the PK order, which would hand out a-late ahead [lastfm-024]',
            );
            self::assertArrayNotHasKey('not_before_at', $due[0], 'the maturity drives the ORDER BY but leaves the returned tuple (phlix-lastfm-014)');
            self::assertSame('submitting', self::claimRowOf('drn021-b-early', $mid)['state'], 'what the drain handed out it owns — flip-and-fetch on the live column');

            $stillThere = self::db()->query(
                'SELECT COUNT(*) AS n FROM `lastfm_scrobble_claim` WHERE session_id = :s',
                ['s' => 'drn021-aged'],
            );
            self::assertIsArray($stillThere);
            self::assertSame(1, (int) $stillThere[0]['n'], 'premise: the drain hid the expired row without deleting it — that is the WHERE leg, not the sweep');

            self::assertSame($baseline, $store->queuedClaimCount(), 'after the drain the gauge is back to baseline: the two winners are owned, the immature and expired rows were never counted');
        } finally {
            $this->dropLifecycleRows('drn021');
        }
    }

    /**
     * S-lastfm-021 (finding phlix-lastfm-025): the flip's one-winner law
     * under REAL concurrency — a two-connection blocking probe, the
     * atomicity shape no recording mock can ever carry.
     *
     * Worker A drains inside an open transaction: its shipped flip UPDATE
     * takes the row's InnoDB exclusive lock and holds it uncommitted.
     * Worker B — a second connection, its own snapshot — runs the SAME
     * shipped drain: its candidate SELECT still reads `queued` (A has not
     * committed), and its flip UPDATE must BLOCK behind A's lock. With a
     * 2-second session lock-wait budget it errors 1205, which is the
     * proof the storage layer serialises the two claims — B never gets a
     * stale pre-image it could double-dispatch. After A commits, B's next
     * drain finds the row `submitting` and fresh: zero jobs for the pair,
     * exactly one owner on the table.
     */
    public function test_two_connections_cannot_both_win_one_due_claim(): void
    {
        $this->ensureSchema();

        $connA = $this->storeConnection();
        $connB = $this->storeConnection();
        $storeA = new LastfmMysqlPlaybackStateStore($connA);
        $storeB = new LastfmMysqlPlaybackStateStore($connB);
        $mid = 'atom021-m';
        $user = $this->uid('atom021');

        try {
            self::assertTrue($storeA->claimPair('atom021-pair', $mid, $user, 'sk-atom', 'Atom Track', 'Artist', null, 1765000000));
            $storeA->markQueued('atom021-pair', $mid, 1, 0);

            // A wins the row and holds the flip uncommitted.
            $connA->beginTrans();
            $won = array_values(array_filter(
                $storeA->dueClaims(50),
                static fn (array $job): bool => $job['session_id'] === 'atom021-pair',
            ));
            self::assertCount(1, $won, 'premise: worker A\'s drain found the matured row and flipped it (uncommitted)');

            // B's competing flip must block — a short session budget
            // turns the block into a fast, named verdict instead of a
            // 50-second stall.
            $connB->query('SET SESSION innodb_lock_wait_timeout = 2');
            $blocked = null;
            try {
                $storeB->dueClaims(50);
            } catch (PDOException $e) {
                $blocked = $e->getMessage();
            }
            self::assertIsString($blocked, 'worker B\'s competing flip on the same row blocks and dies on the lock wait — it never silently reads through A\'s uncommitted claim [lastfm-025]');
            self::assertStringContainsString('1205', $blocked, 'the block is the InnoDB lock-wait verdict (error 1205), the storage layer serialising the two claims');

            // A commits; the row is B's to lose.
            $connA->commitTrans();
            $lost = array_values(array_filter(
                $storeB->dueClaims(50),
                static fn (array $job): bool => $job['session_id'] === 'atom021-pair',
            ));
            self::assertCount(0, $lost, 'after A\'s commit the row is a fresh `submitting` claim — B\'s drain cannot take what another worker owns [lastfm-009 law, live]');

            $rows = self::db()->query(
                'SELECT state FROM `lastfm_scrobble_claim` WHERE session_id = :s AND media_item_id = :m',
                ['s' => 'atom021-pair', 'm' => $mid],
            );
            self::assertIsArray($rows);
            self::assertCount(1, $rows, 'one row');
            self::assertSame('submitting', $rows[0]['state'], 'and one owner: A\'s flip is the only verdict that landed');
        } finally {
            try {
                // Unwinds a dangling A transaction on a failure path (the
                // vendor method checks inTransaction() itself; the green
                // path committed above and this is a no-op). Teardown must
                // never mask the test result.
                $connA->rollBackTrans();
            } catch (Throwable) {
            }
            $this->dropLifecycleRows('atom021');
        }
    }

    /**
     * Row cleanup for the lifecycle legs: both durable tables, scoped
     * to the caller's session-id prefix.
     */
    private function dropLifecycleRows(string $prefix): void
    {
        self::db()->query('DELETE FROM `lastfm_scrobble_claim` WHERE session_id LIKE :p', ['p' => $prefix . '%']);
        self::db()->query('DELETE FROM `lastfm_playback_start` WHERE session_id LIKE :p', ['p' => $prefix . '%']);
    }

    /**
     * A store driver on the PRODUCTION connection shape: the pristine
     * vendor `workerman/mysql` Connection feeds positional LIST binds as
     * raw 0-based offsets that a PHP 8 PDOStatement rejects outright
     * (measured: ValueError at Connection.php bindParam); the host's
     * PhlixMySQLConnection subclasses the vendor class and repairs EXACTLY
     * that shape by re-keying lists to 1-based, passing everything else
     * through untouched. Production stores only ever meet that repaired
     * road, so the live pins here mirror it. Since the phlix-lastfm-013
     * conversion the store's SQL is named-bind like the session
     * repository's, so its associative maps take the pass-through arm of
     * this override — the re-keying arm stays as the faithful host mirror
     * for any LIST the suite itself might hand down.
     */
    private function storeConnection(): Connection
    {
        [$host, $port, $user, $password] = self::databaseConfig();

        return new class($host, $port, $user, $password, self::$scratchDb, 'utf8mb4') extends Connection
        {
            public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
            {
                if (is_array($params) && $params !== [] && array_keys($params) === range(0, count($params) - 1)) {
                    $params = array_combine(range(1, count($params)), array_values($params));
                }

                return parent::query($query, $params, $fetchmode);
            }
        };
    }

    /**
     * Read a claim row back off the REAL table — the state/attempts/
     * not_before_at triple the claim law writes. Named binds, the same
     * contract the store itself now carries (S-lastfm-013): this is the
     * suite's own observation of the column, not a statement the store
     * issues.
     *
     * @return array<string, mixed>|null
     */
    private static function claimRowOf(string $sessionId, string $mediaItemId): ?array
    {
        $rows = self::db()->query(
            'SELECT state, attempts, not_before_at FROM `lastfm_scrobble_claim` WHERE session_id = :s AND media_item_id = :m',
            ['s' => $sessionId, 'm' => $mediaItemId]
        );
        self::assertIsArray($rows, 'a SELECT against the live claim table must return a row list');

        return $rows[0] ?? null;
    }

    /**
     * Cleanup helper for rows created with uid() tags sharing a prefix.
     */
    private function deleteSessionRowsByPrefix(string $prefix): void
    {
        self::db()->query(
            'DELETE FROM lastfm_sessions WHERE user_id LIKE :prefix',
            ['prefix' => $prefix . '%']
        );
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

    /**
     * @return list<int> SHOW WARNINGS codes read on a raw PDO connection
     *                  (the text-protocol arm's condition readout).
     */
    private function warningCodesOn(PDO $pdo): array
    {
        $rows = $pdo->query('SHOW WARNINGS')->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn (array $row): int => (int) ($row['Code'] ?? 0),
            $rows
        );
    }

    /**
     * Rows this test's own user has in the host-owned table. Scoped by uid on
     * purpose (S-lastfm-017): the scratch database is per-class, so a
     * whole-table count measures how many tests ran before this one, never
     * whether the uninstall legs touched the row under test.
     */
    private function countSessionsFor(string $userId): int
    {
        $rows = self::db()->query(
            'SELECT COUNT(*) AS row_count FROM lastfm_sessions WHERE user_id = :uid',
            ['uid' => $userId]
        );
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
