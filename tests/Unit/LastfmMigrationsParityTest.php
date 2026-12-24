<?php

/**
 * Unit::LastfmMigrationsParityTest.
 *
 * Executable cross-repo DDL parity guard (S-19's claimed manual cross-check,
 * made permanent). Replays every migration the plugin ships through its real
 * `up()` against a recording connection, then compares the DDL the plugin
 * would actually issue with the host's EFFECTIVE shape for the same table:
 * the latest `CREATE TABLE` (phlix-server migration 089, the create
 * authority) as revised by the rostered late-ALTER mirror legs it carries
 * (`HOST_LATE_ALTERS` — migration 145's guarded MODIFY of `session_key`
 * today). Compared: shared column definitions, the primary key, shared
 * secondary-index shapes, and ENGINE/CHARSET/COLLATE.
 *
 * The two shapes do NOT agree on everything, and that is by decision:
 *  - the host create carries a `username` column and its index that the
 *    plugin retired from its own DDL (no live path populates them; host
 *    removal is a host-side change). Those ride an explicit allow-list —
 *    any NEW divergence, and any stale allow-list entry, fails here.
 *  - column COMMENTs are deliberately excluded from the comparison: the
 *    repo's American register ("authorized") and the host 089's British
 *    prose ("authorised") differ on purpose. LastfmMigrationRunnerTest
 *    pins the plugin side of that spelling separately.
 *
 * Discovery is glob-driven on both sides, so a future plugin table either
 * gains a host mirror (auto-compared) or must be registered in
 * NON_MIRRORED_TABLES with a reason; a host ALTER landing AFTER the create
 * authority fails loudly as "the host moved, re-anchor" UNLESS it is
 * registered in HOST_LATE_ALTERS with the exact column shapes it declares —
 * the roster both whitelists the file and pins its legs, and a stale entry
 * convicts when the host stops landing it.
 *
 * Parity-skip posture (declared, phlix-lastfm-040): on a plugin-only CI
 * checkout there is no phlix-server tree to read, and the host-read arms
 * honestly skip (same estate skip-discipline as
 * LastfmSignatureVectorsTest's host-twin arm). A plugin-only green run
 * therefore does NOT prove the host DDL still matches: a host-side rename
 * passes plugin CI silently until a job running from the estate checkout
 * notices — that venue is the enforcement point, and the value is local
 * and estate-wide runs.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\MigrationInterface;
use PHPUnit\Framework\TestCase;

#[CoversClass(LastfmMigrationRunner::class)]
#[CoversClass(CreateLastfmSessionsTable::class)]
#[CoversClass(CreateLastfmPlaybackStateTable::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmMigrationsParityTest extends TestCase
{
    /**
     * S-lastfm-012 / S-lastfm-010 / S-lastfm-006: every parity leg carries
     * a once-per-process static latch, and this guard exercises them
     * through the real runner — each test must start as a fresh worker
     * does, with the legs unlatched.
     */
    protected function setUp(): void
    {
        (new \ReflectionProperty(CreateLastfmSessionsTable::class, 'userIdParityDone'))
            ->setValue(null, false);
        (new \ReflectionProperty(CreateLastfmPlaybackStateTable::class, 'claimUpdatedAtParityDone'))
            ->setValue(null, false);
        (new \ReflectionProperty(CreateLastfmPlaybackStateTable::class, 'columnShapeParityDone'))
            ->setValue(null, false);
    }

    /**
     * Columns the host create carries that the plugin DDL does not.
     * Exact-set law: a new divergence fails, a stale entry fails.
     *
     * @var array<string, list<string>>
     */
    private const HOST_ONLY_COLUMNS = [
        'lastfm_sessions' => ['username'],
    ];

    /**
     * Secondary indexes the host create carries that the plugin DDL does not.
     *
     * @var array<string, list<string>>
     */
    private const HOST_ONLY_KEYS = [
        'lastfm_sessions' => ['idx_lastfm_sessions_username'],
    ];

    /**
     * Plugin tables intentionally without a host mirror. S-03 discharged
     * this roster duty: the playback start-state and scrobble-claim tables
     * are plugin-owned durable state with no server-side twin by design
     * (the host never reads or writes them).
     *
     * @var list<string>
     */
    private const NON_MIRRORED_TABLES = [
        // Durable per-(session,item) start offsets for cross-worker scrobble
        // measurement (phlix-lastfm-003) — plugin-only state, no host twin.
        'lastfm_playback_start',
        // Atomic INSERT IGNORE scrobble claims + durable retry queue
        // (phlix-lastfm-003/018/019) — plugin-only state, no host twin.
        'lastfm_scrobble_claim',
    ];

    /**
     * Host migrations that legally touch a mirrored table AFTER its create
     * authority, each with the exact column shapes its MODIFY legs declare.
     * Re-anchored at PLATE2-LASTFM-REANCHOR (2026-12-13): phlix-server
     * migration 145 (145_lastfm_sessions_session_key_width.sql) carries the
     * repo-side mirror of the owner's live VARCHAR(255) widening of
     * `session_key` — a 132-idiom guarded MODIFY whose ALTER leg rides a
     * quoted PREPARE string (its COMMENT doubled-quoted inside it); 023/089
     * bytes stay verbatim history. hostCreateFor() refuses to read a host
     * shape unless the discovered late ALTERs match this roster EXACTLY:
     * an unregistered late file convicts ("the host moved, re-anchor"), a
     * roster entry the host no longer lands convicts as stale, a rostered
     * number whose file basename moved convicts, and a MODIFY leg whose
     * shape disagrees with the declared definition convicts. The roster then
     * overlays the declared definitions onto the parsed create, so every
     * comparison below runs against the post-ALTER effective shape. Parser
     * domain: `MODIFY [COLUMN] `col` TYPE [NOT ]NULL` legs with no string
     * defaults; any other spelling fails loudly (unconsumed MODIFY keywords
     * are counted) rather than being silently skipped.
     *
     * @var array<string, array<int, array{file: string, columns: array<string, string>}>>
     */
    private const HOST_LATE_ALTERS = [
        'lastfm_sessions' => [
            145 => [
                'file' => '145_lastfm_sessions_session_key_width.sql',
                'columns' => [
                    'session_key' => 'varchar(255) not null',
                ],
            ],
        ],
    ];

    /**
     * Declared shape lags where the plugin DDL intentionally leads the host
     * repo's create file. Entry format is [plugin definition, host-file
     * definition]; any other difference between the two files still
     * convicts, and an entry goes stale-fail (the equality arm refuses a
     * declared-but-equal pair, and the consumed-vs-declared exact-set below
     * refuses leftovers) the moment the files agree — that conviction IS
     * the retirement ritual.
     *
     * The roster holds ONE pair. The single pair it ever held — `session_key`
     * [plugin 'varchar(255) not null', host 'varchar(64) not null'],
     * declared at PLATE2-LASTFM-CIPHER (968242e3) when the plugin DDL
     * followed the owner's live widening ahead of the server repo — retired
     * at PLATE2-LASTFM-REANCHOR (2026-12-13): phlix-server migration 145
     * landed the mirror, the equality arm convicted the leftover entry
     * exactly as designed, and the post-ALTER shape now rides HOST_LATE_ALTERS.
     *
     * S-lastfm-006 (finding phlix-lastfm-032) declares the NEW pair: the
     * plugin leads the host on the `session_key` COLLATION. The claim table
     * is plugin-owned, so the shape batch converges a legacy box from the
     * plugin side; `lastfm_sessions` is HOST-owned (089 create, 145 widen)
     * and a plugin-side MODIFY of its key collation would be exactly the
     * over-reach S-lastfm-012's ownership rule refuses — the host mirror
     * (a forward migration restating `COLLATE utf8mb4_bin` on the 145
     * shape) is the route, and it is a report for the owner, not this
     * plugin's to land. The lag entry is what keeps that intentional
     * divergence visible: the moment the host restates the collation the
     * equality arm convicts this entry and it retires per its ritual.
     *
     * @var array<string, array<string, array{plugin: string, host: string}>>
     */
    private const SHAPE_LAG = [
        'lastfm_sessions' => [
            'session_key' => [
                'plugin' => 'varchar(255) collate utf8mb4_bin not null',
                'host' => 'varchar(255) not null',
            ],
        ],
    ];

    private function serverMigrationsDir(): string
    {
        $dir = dirname(__DIR__, 3) . '/phlix-server/migrations';
        if (!is_dir($dir)) {
            $this->markTestSkipped('host checkout absent — plugin-only CI checkout');
        }

        return $dir;
    }

    public function testPluginMigrationReplayDiscoversMirroredTables(): void
    {
        $creates = $this->pluginCreates();

        self::assertArrayHasKey(
            'lastfm_sessions',
            $creates,
            'the plugin must still ship the host-mirrored lastfm_sessions DDL',
        );
    }

    public function testHostCreateAuthorityIsMigration089ForLastfmSessions(): void
    {
        $host = $this->hostCreateFor('lastfm_sessions');

        self::assertNotNull($host, 'the host must still create lastfm_sessions');
        self::assertSame(
            89,
            $host['number'],
            "the host create authority for lastfm_sessions moved to {$host['number']} — re-anchor this guard's expectations",
        );
        self::assertSame('089_lastfm_sessions_username_align.sql', basename($host['file']));
    }

    public function testHostLateAlterMirrorIsMigration145ForLastfmSessions(): void
    {
        $roster = self::HOST_LATE_ALTERS['lastfm_sessions'] ?? [];

        self::assertSame(
            [145],
            array_keys($roster),
            'the late-ALTER roster for lastfm_sessions moved — re-anchor it against the server chain',
        );
        self::assertSame(
            '145_lastfm_sessions_session_key_width.sql',
            $roster[145]['file'],
            'the rostered mirror file changed name — re-anchor this guard',
        );
        self::assertSame(
            ['session_key' => 'varchar(255) not null'],
            $roster[145]['columns'],
            'the declared post-ALTER shape is the 089-family mirror of the owner-widened live column',
        );

        $host = $this->hostCreateFor('lastfm_sessions');
        self::assertNotNull($host);
        self::assertSame(
            'varchar(255) not null',
            $host['parsed']['columns']['session_key'],
            'the host shape read by this guard must be the post-145 effective one',
        );
    }

    public function testSharedColumnDefinitionsAgreeWithHostCreate(): void
    {
        $consumedLag = [];
        foreach ($this->mirroredPairs() as $table => [$plugin, $host]) {
            $shared = array_intersect_key($plugin['columns'], $host['columns']);
            self::assertNotEmpty($shared, "no shared columns survived on $table");

            foreach ($shared as $column => $definition) {
                $hostDefinition = $host['columns'][$column];
                $declaredLag = self::SHAPE_LAG[$table][$column] ?? null;

                if ($definition === $hostDefinition) {
                    self::assertNull(
                        $declaredLag,
                        "SHAPE_LAG entry for `$column` of $table is stale — the two files now agree, retire the declared lag",
                    );
                    continue;
                }

                self::assertNotNull(
                    $declaredLag,
                    "column `$column` of $table diverged from the host create and is not a declared lag (comments excluded; everything else must agree)",
                );
                self::assertSame(
                    [$declaredLag['plugin'], $declaredLag['host']],
                    [$definition, $hostDefinition],
                    "column `$column` of $table drifted away from the EXACT declared lag pair — the widening leg or the mirror moved without re-declaring it",
                );
                $consumedLag[$table][] = $column;
            }
        }

        // Exact-set teeth: every declared lag must have been consumed by a
        // real column pair above; a lag entry for a vanished/diverged pair
        // convicts here.
        $declaredLag = [];
        foreach (self::SHAPE_LAG as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $declaredLag[$table][] = $column;
            }
        }
        foreach ($declaredLag as $table => $columns) {
            sort($columns);
            $actual = $consumedLag[$table] ?? [];
            sort($actual);
            self::assertSame(
                $columns,
                $actual,
                "declared SHAPE_LAG columns for $table were not exactly the consumed drift pair — lag roster drifted from the files it describes",
            );
        }
    }

    public function testDivergenceFromHostShapeIsExactlyTheDeclaredAllowList(): void
    {
        foreach ($this->mirroredPairs() as $table => [$plugin, $host]) {
            $allowedColumns = self::HOST_ONLY_COLUMNS[$table] ?? [];
            sort($allowedColumns);
            $hostOnlyColumns = array_keys(array_diff_key($host['columns'], $plugin['columns']));
            sort($hostOnlyColumns);
            self::assertSame(
                $allowedColumns,
                $hostOnlyColumns,
                "host-only columns of $table are not the declared allow-list — either a new divergence landed or an entry went stale",
            );

            $pluginOnlyColumns = array_keys(array_diff_key($plugin['columns'], $host['columns']));
            sort($pluginOnlyColumns);
            self::assertSame(
                [],
                $pluginOnlyColumns,
                "the plugin DDL carries columns the host create lacks on $table — the plugin follows the host shape, not the other way around",
            );

            $allowedKeys = self::HOST_ONLY_KEYS[$table] ?? [];
            sort($allowedKeys);
            $hostOnlyKeys = array_keys(array_diff_key($host['keys'], $plugin['keys']));
            sort($hostOnlyKeys);
            self::assertSame($allowedKeys, $hostOnlyKeys, "host-only indexes of $table are not the declared allow-list");

            $pluginOnlyKeys = array_keys(array_diff_key($plugin['keys'], $host['keys']));
            sort($pluginOnlyKeys);
            self::assertSame([], $pluginOnlyKeys, "the plugin DDL carries indexes the host create lacks on $table");
        }
    }

    public function testPrimaryKeyAndSharedIndexShapesAgree(): void
    {
        foreach ($this->mirroredPairs() as $table => [$plugin, $host]) {
            self::assertSame($host['primary'], $plugin['primary'], "PRIMARY KEY of $table diverged from the host create");

            foreach (array_intersect_key($plugin['keys'], $host['keys']) as $name => $columns) {
                self::assertSame(
                    $host['keys'][$name],
                    $columns,
                    "index `$name` of $table diverged from the host create",
                );
            }
        }
    }

    public function testTableStorageOptionsAgree(): void
    {
        foreach ($this->mirroredPairs() as $table => [$plugin, $host]) {
            foreach (['engine', 'charset', 'collate'] as $option) {
                self::assertArrayHasKey($option, $host['options'], "host create for $table does not declare $option");
                self::assertArrayHasKey($option, $plugin['options'], "plugin DDL for $table does not declare $option");
                self::assertSame(
                    $host['options'][$option],
                    $plugin['options'][$option],
                    "$option of $table diverged from the host create",
                );
            }
        }
    }

    public function testPluginShapeCarriesNoRetiredDisplayColumn(): void
    {
        $creates = $this->pluginCreates();
        $host = $this->hostCreateFor('lastfm_sessions');

        self::assertNotNull($host);
        self::assertArrayHasKey(
            'username',
            $host['parsed']['columns'],
            'the host still carries username on fresh creates — its removal is a host-side change, not this guard\'s to assume',
        );
        self::assertArrayNotHasKey(
            'username',
            $creates['lastfm_sessions']['columns'],
            'the retired display column must never return to the plugin DDL',
        );
        self::assertArrayNotHasKey(
            'idx_lastfm_sessions_username',
            $creates['lastfm_sessions']['keys'],
            'the retired display index must never return to the plugin DDL',
        );
    }

    public function testParityAlterRebuildsExactlyTheHostUserIdColumnDefinition(): void
    {
        $host = $this->hostCreateFor('lastfm_sessions');
        self::assertNotNull($host);

        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            if (preg_match('/SHOW\s+TABLES/i', $sql)) {
                return [['Tables_in_phlix' => 'lastfm_sessions']];
            }
            if (preg_match('/GET_LOCK/i', $sql)) {
                return [['GET_LOCK' => 1]]; // the parity locks are free.
            }
            if (preg_match('/information_schema\.STATISTICS/i', $sql)) {
                return [['n' => 1]]; // claim index present: this leg pins the user_id ALTER only.
            }
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                // S-lastfm-006: the plugin tables are canonical, so the
                // shape batch adds no ALTER — this pin sees the user_id
                // MODIFY alone.
                return $this->canonicalShapeRows();
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'char(36)']];
            }
            return [];
        });

        (new LastfmMigrationRunner($conn))->run();

        $alters = array_values(array_filter($queries, static fn (string $sql): bool => (bool) preg_match('/ALTER\s+TABLE/i', $sql)));
        self::assertCount(1, $alters, 'the CHAR(36) probe must issue exactly one parity ALTER');

        $normalized = $this->normalize($this->stripSqlComments($alters[0]));
        self::assertSame(
            1,
            preg_match('/^alter table lastfm_sessions modify ([a-z0-9_]+) (.+)$/', $normalized, $m),
            'unexpected parity ALTER shape: ' . $normalized,
        );

        self::assertSame(
            'user_id',
            $m[1],
            'the parity ALTER must revise the user_id column and nothing else',
        );
        self::assertSame(
            $host['parsed']['columns']['user_id'],
            $m[2],
            'the parity ALTER must rebuild user_id to exactly the host create definition',
        );
    }

    public function testEveryPluginTableHasAHostMirrorOrIsRegisteredUnmirrored(): void
    {
        // mirroredPairs() enforces the roster: an unregistered plugin table
        // without a host CREATE fails here with the S-03 routing note.
        $pairs = $this->mirroredPairs();

        self::assertArrayHasKey(
            'lastfm_sessions',
            $pairs,
            'the compared set must contain lastfm_sessions for as long as this plugin mirrors it',
        );
    }

    /**
     * S-lastfm-006, the fork-proof pin: the two plugin-owned tables are
     * not host-compared (NON_MIRRORED_TABLES), so nothing above would
     * notice if the fresh CREATE and the legacy repair drifted apart.
     * This does: every column the shape batch revises must rebuild to
     * EXACTLY the definition the shipped CREATE declares for it, clause
     * by clause. A widening, collation or epoch edit that lands in one
     * leg and not the other reddens here by name.
     */
    public function testShapeParityAlterRebuildsExactlyTheFreshCreateDefinitions(): void
    {
        $creates = $this->pluginCreates();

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
                return [['n' => 1]]; // the index leg stays dark; this pin is the shape batch's.
            }
            if (preg_match('/COLLATION_NAME/i', $sql)) {
                return []; // unreadable: the batch falls through to its FULL clause set.
            }
            if (preg_match('/information_schema/i', $sql)) {
                return [['COLUMN_TYPE' => 'varchar(36)']]; // sessions leg canonical: no host ALTER.
            }

            return [];
        });

        // The unreadable shape probe falls through to the full repair, so
        // every rostered clause is issued and every one is pinned below.
        (new LastfmMigrationRunner($conn))->run();

        $repaired = [];
        foreach ($queries as $sql) {
            if (!preg_match('/ALTER\s+TABLE/i', $sql) || str_contains($sql, 'ADD KEY') || str_contains($sql, 'lastfm_sessions')) {
                continue;
            }
            $flat = (string) preg_replace('/\s+/', ' ', $sql);
            self::assertSame(1, preg_match('/^ALTER TABLE `([a-z_]+)` (.+)$/', $flat, $m), 'unexpected shape ALTER shape: ' . $flat);
            foreach ($this->splitTopLevel($m[2]) as $clause) {
                self::assertSame(1, preg_match('/^MODIFY `([a-z_]+)` (.+)$/i', trim($clause), $c), 'unexpected MODIFY clause: ' . $clause);
                $repaired[$m[1] . '.' . $c[1]] = $this->normalize($c[2]);
            }
        }

        self::assertNotEmpty($repaired, 'the shape batch issued no ALTER — the premise of this pin is dead');

        foreach ($repaired as $key => $definition) {
            [$table, $column] = explode('.', $key);
            self::assertArrayHasKey($table, $creates, "the batch revises an unknown table $table");
            self::assertArrayHasKey(
                $column,
                $creates[$table]['columns'],
                "the batch revises $key, which the shipped CREATE does not declare — the roster and the DDL forked",
            );
            self::assertSame(
                $creates[$table]['columns'][$column],
                $definition,
                "the repair clause for $key is not the definition the fresh CREATE ships — legacy and fresh boxes would drift",
            );
        }
    }

    /**
     * The rows a CANONICAL box reports for the S-lastfm-006 shape probe.
     * A mock that answers the probe with these keeps the shape batch at
     * zero DDL, which lets the per-leg pins (the CHAR(36) user_id ALTER
     * above, the claim ADD KEY) keep counting exactly one ALTER.
     *
     * @return list<array<string, string|null>>
     */
    private static function canonicalShapeRows(): array
    {
        $start = CreateLastfmPlaybackStateTable::NAME_START;
        $claim = CreateLastfmPlaybackStateTable::NAME_CLAIM;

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
     * Replay every shipped migration's up() through a recording connection.
     *
     * @return array<string, array{table:string, columns:array<string,string>, primary:list<string>, keys:array<string,list<string>>, options:array<string,string>}> keyed by table name
     */
    private function pluginCreates(): array
    {
        $queries = [];
        $conn = $this->createMock(\Workerman\MySQL\Connection::class);
        $conn->method('query')->willReturnCallback(function (string $sql) use (&$queries): array {
            $queries[] = $sql;
            return [];
        });

        foreach ($this->pluginMigrationClasses() as $class) {
            $migration = new $class();
            self::assertInstanceOf(MigrationInterface::class, $migration);
            $migration->up($conn);
        }

        $creates = [];
        foreach ($queries as $sql) {
            if (preg_match('/CREATE\s+TABLE/i', $sql)) {
                $parsed = $this->parseCreate($sql);
                $creates[$parsed['table']] = $parsed;
            }
        }

        return $creates;
    }

    /**
     * @return list<class-string<MigrationInterface>>
     */
    private function pluginMigrationClasses(): array
    {
        $dir = dirname(__DIR__, 2) . '/src/Database/Migrations';
        $classes = [];
        foreach ((glob($dir . '/*.php') ?: []) as $file) {
            $fqcn = 'Phlix\\Plugins\\Scrobbler\\Lastfm\\Database\\Migrations\\' . basename($file, '.php');
            if (!class_exists($fqcn)) {
                continue; // the interface itself (and co-located non-classes)
            }

            $reflection = new \ReflectionClass($fqcn);
            if (!$reflection->implementsInterface(MigrationInterface::class)) {
                self::fail("$fqcn lives in the migrations directory but is not a MigrationInterface — re-anchor the replay roster");
            }
            $constructor = $reflection->getConstructor();
            if (!$reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
                self::fail("$fqcn cannot be replayed argless — the parity guard assumes constructor-free migrations");
            }
            /** @var class-string<MigrationInterface> $fqcn */
            $classes[] = $fqcn;
        }

        self::assertNotEmpty($classes, 'no migrations discovered under src/Database/Migrations');

        return $classes;
    }

    /**
     * Locate the host's latest CREATE for a table and prove nothing touched
     * it afterwards.
     *
     * @return ?array{file:string, number:int, parsed:array<string,mixed>}
     */
    private function hostCreateFor(string $table): ?array
    {
        $dir = $this->serverMigrationsDir();
        $files = array_merge(glob($dir . '/*.sql') ?: [], glob($dir . '/*.php') ?: []);

        $creates = [];
        $alters = [];
        foreach ($files as $file) {
            $base = basename($file);
            $text = $this->stripSqlComments((string) file_get_contents($file));
            $createCount = $this->countStatementsTargeting($text, '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $table);
            $alterCount = $this->countStatementsTargeting($text, '/ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?/i', $table);

            if (!preg_match('/^(\d+)/', $base, $n)) {
                if ($createCount > 0 || $alterCount > 0) {
                    self::fail("$base touches $table but is not number-prefixed — re-anchor host migration discovery");
                }
                continue;
            }
            $number = (int) $n[1];
            if ($createCount > 0) {
                $creates[$number][] = $file;
            }
            if ($alterCount > 0) {
                $alters[$number][] = $file;
            }
        }

        if ($creates === []) {
            return null;
        }

        $latest = max(array_keys($creates));
        if (count($creates[$latest]) > 1) {
            self::fail(
                'duplicate host create authority for ' . $table . ': '
                . implode(', ', array_map('basename', $creates[$latest])),
            );
        }

        $late = [];
        foreach ($alters as $number => $filesAtNumber) {
            if ($number > $latest) {
                $late[$number] = $filesAtNumber;
            }
        }

        $file = $creates[$latest][0];
        $parsed = $this->parseCreate((string) file_get_contents($file), $table);
        $roster = self::HOST_LATE_ALTERS[$table] ?? [];

        $moved = [];
        foreach ($late as $number => $filesAtNumber) {
            if (!isset($roster[$number])) {
                foreach ($filesAtNumber as $lateFile) {
                    $moved[] = basename($lateFile);
                }
                continue;
            }
            self::assertSame(
                [$roster[$number]['file']],
                array_map('basename', $filesAtNumber),
                "host late alter $number for $table is not the rostered file — re-anchor this guard",
            );
            $parsed = $this->applyLateAlterShapes($table, $filesAtNumber[0], $roster[$number]['columns'], $parsed);
        }
        self::assertSame(
            [],
            $moved,
            'the host schema moved: ' . implode(', ', $moved)
            . " alters $table after create authority $latest — re-anchor this guard against the new shape",
        );
        foreach ($roster as $number => $entry) {
            self::assertArrayHasKey(
                $number,
                $late,
                "HOST_LATE_ALTERS roster for $table is stale: {$entry['file']} no longer lands a late ALTER on the table — re-anchor this guard",
            );
        }

        return [
            'file' => $file,
            'number' => $latest,
            'parsed' => $parsed,
        ];
    }

    /**
     * Verify a rostered late-ALTER file really carries the declared MODIFY
     * legs and overlay the declared definitions onto the parsed create.
     *
     * @param array<string, string> $declared column => normalized definition
     * @param array<string, mixed>  $parsed   host create parse to revise
     *
     * @return array<string, mixed>
     */
    private function applyLateAlterShapes(string $table, string $file, array $declared, array $parsed): array
    {
        $clean = $this->stripSqlComments((string) file_get_contents($file));

        $legs = [];
        $matched = preg_match_all(
            '/ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?\s+MODIFY\s+(?:COLUMN\s+)?`?([A-Za-z0-9_]+)`?\s+([A-Za-z0-9_]+(?:\(\d+\))?)\s+(NOT\s+NULL|NULL)(?![A-Za-z0-9_(])/i',
            $clean,
            $matches,
            PREG_SET_ORDER
        );
        foreach ($matches as $leg) {
            if ($leg[1] !== $table) {
                self::fail(basename($file) . " carries a MODIFY for foreign table {$leg[1]} — the parity parser must be extended deliberately");
            }
            $legs[$leg[2]] = $this->normalize($leg[3] . ' ' . $leg[4]);
        }
        self::assertSame(
            substr_count(strtolower($clean), 'modify'),
            $matched,
            basename($file) . " carries MODIFY spellings the parity parser did not consume — extend it deliberately"
        );

        $declaredColumns = array_keys($declared);
        sort($declaredColumns);
        $legColumns = array_keys($legs);
        sort($legColumns);
        self::assertSame(
            $declaredColumns,
            $legColumns,
            basename($file) . ' revises a different column set than the roster declares — the mirror moved without re-declaring it'
        );

        foreach ($declared as $column => $definition) {
            self::assertSame(
                $definition,
                $legs[$column],
                basename($file) . " revises `$column` of $table with a shape other than the rostered one — the mirror moved without re-declaring it"
            );
            self::assertArrayHasKey(
                $column,
                $parsed['columns'],
                "late ALTER revises unknown column `$column` of $table — re-anchor the create authority"
            );
            $parsed['columns'][$column] = $definition;
        }

        return $parsed;
    }

    /**
     * Plugin table => [pluginParsed, hostParsed] for every mirrored table.
     * The roster check lives here: a plugin table with no host CREATE and
     * no NON_MIRRORED_TABLES registration fails loudly.
     *
     * @return array<string, array{0: array<string,mixed>, 1: array<string,mixed>}>
     */
    private function mirroredPairs(): array
    {
        $out = [];
        foreach ($this->pluginCreates() as $table => $parsed) {
            if (in_array($table, self::NON_MIRRORED_TABLES, true)) {
                continue;
            }

            $host = $this->hostCreateFor($table);
            self::assertNotNull(
                $host,
                "plugin table '$table' has no host CREATE mirror — add the host migration or register the table in NON_MIRRORED_TABLES with a reason (roster duty routed to S-03)",
            );

            $out[$table] = [$parsed, $host['parsed']];
        }

        return $out;
    }

    /**
     * @return array{table:string, columns:array<string,string>, primary:list<string>, keys:array<string,list<string>>, options:array<string,string>}
     */
    private function parseCreate(string $sql, ?string $expect = null): array
    {
        $clean = $this->stripSqlComments($sql);

        $matches = [];
        if (!preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?\s*\(/i', $clean, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            self::fail('no CREATE TABLE with a column list found in: ' . substr($clean, 0, 160));
        }

        $statement = null;
        foreach ($matches as $match) {
            if ($expect === null || $match[1][0] === $expect) {
                $statement = $match;
                break;
            }
        }
        if ($statement === null) {
            self::fail("no CREATE for expected table '$expect' found in DDL");
        }

        $table = $statement[1][0];
        $openPos = $statement[0][1] + strlen($statement[0][0]) - 1;
        $body = $this->parenBody($clean, $openPos);
        $tail = substr($clean, $openPos + strlen($body) + 2);
        $semi = strpos($tail, ';');
        if ($semi !== false) {
            $tail = substr($tail, 0, $semi);
        }

        $columns = [];
        $primary = [];
        $keys = [];
        foreach ($this->splitTopLevel($body) as $part) {
            $normalized = $this->normalize($part);
            if ($normalized === '') {
                continue;
            }

            if (preg_match('/^primary key\s*\((.*)\)$/', $normalized, $m)) {
                $primary = $this->columnList($m[1]);
            } elseif (preg_match('/^(?:unique\s+)?(?:key|index)\s+([a-z0-9_]+)\s*\((.*)\)$/', $normalized, $m)) {
                $keys[$m[1]] = $this->columnList($m[2]);
            } elseif (preg_match('/^(constraint|foreign\s+key|fulltext|spatial|check)\b/', $normalized)) {
                self::fail("unexpected DDL element '$normalized' — the parity parser must be extended deliberately");
            } else {
                $space = strpos($normalized, ' ');
                if ($space === false) {
                    self::fail("cannot classify DDL element '$normalized'");
                }
                $columns[substr($normalized, 0, $space)] = substr($normalized, $space + 1);
            }
        }

        $options = [];
        foreach (['engine', 'charset', 'collate'] as $option) {
            if (preg_match('/\b' . $option . '\s*=\s*([A-Za-z0-9_]+)/i', $tail, $m)) {
                $options[$option] = strtolower($m[1]);
            }
        }

        return ['table' => $table, 'columns' => $columns, 'primary' => $primary, 'keys' => $keys, 'options' => $options];
    }

    private function countStatementsTargeting(string $text, string $pattern, string $table): int
    {
        $names = [];
        if (!preg_match_all($pattern, $text, $names)) {
            return 0;
        }

        return count(array_filter($names[1], static fn (string $name): bool => $name === $table));
    }

    /**
     * Content between the '(' at $open and its matching ')'.
     */
    private function parenBody(string $sql, int $open): string
    {
        $depth = 0;
        $inString = false;
        for ($i = $open, $length = strlen($sql); $i < $length; $i++) {
            $char = $sql[$i];
            if ($inString) {
                if ($char === '\\') {
                    $i++;
                    continue;
                }
                if ($char === "'") {
                    $inString = false;
                }
                continue;
            }
            if ($char === "'") {
                $inString = true;
                continue;
            }
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($sql, $open + 1, $i - $open - 1);
                }
            }
        }

        self::fail('unbalanced parentheses in DDL: ' . substr($sql, $open, 160));
    }

    /**
     * Split a definition list at depth-0 commas (quote-aware).
     *
     * @return list<string>
     */
    private function splitTopLevel(string $list): array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;
        $inString = false;
        for ($i = 0, $length = strlen($list); $i < $length; $i++) {
            $char = $list[$i];
            if ($inString) {
                if ($char === '\\') {
                    $buffer .= $char . ($list[$i + 1] ?? '');
                    $i++;
                    continue;
                }
                if ($char === "'") {
                    $inString = false;
                }
                $buffer .= $char;
                continue;
            }
            if ($char === "'") {
                $inString = true;
                $buffer .= $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = trim($buffer);
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        if (trim($buffer) !== '') {
            $parts[] = trim($buffer);
        }

        return $parts;
    }

    /**
     * @return list<string>
     */
    private function columnList(string $raw): array
    {
        return array_values(array_map('trim', explode(',', $raw)));
    }

    /**
     * Remove column/table COMMENT clauses (their prose may contain parens)
     * and SQL/PHP/Shell line and block comments (089's header narrates DDL
     * keywords in prose; stripping keeps the scan honest).
     */
    private function stripSqlComments(string $sql): string
    {
        $sql = preg_replace("/COMMENT\\s+'(?:''|\\\\.|[^'\\\\])*'/i", ' ', $sql) ?? $sql;
        $sql = preg_replace('/--[^\n]*/', ' ', $sql) ?? $sql;
        $sql = preg_replace('/\/\*.*?\*\//s', ' ', $sql) ?? $sql;

        return $sql;
    }

    private function normalize(string $definition): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', str_replace('`', '', $definition)) ?? ''));
    }
}
