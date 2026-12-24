<?php

/**
 * Integration::LastfmRealItemRowScrobbleTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Plugins\Scrobbler\Lastfm {
    use PDO;
    use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\TestCase;
    use Phlix\Media\Library\ItemRepository;
    use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
    use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
    use Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome;
    use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin;
    use Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler;
    use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
    use Phlix\Plugins\Scrobbler\Lastfm\PlaybackTicks;
    use Phlix\Shared\Events\Playback\PlaybackStarted;
    use Phlix\Shared\Events\Playback\PlaybackStopped;
    use Psr\Container\ContainerInterface;
    use Psr\Log\NullLogger;
    use ReflectionMethod;
    use Throwable;
    use Workerman\MySQL\Connection;

    /**
     * Real-MySQL execution of the scrobble dispatch path against a REAL
     * host-shaped media_items row (finding lastfm-001, S-lastfm-001).
     *
     * The finding was that {@see LastfmPlugin}'s track resolver read
     * `$row['duration_ticks']` from `ItemRepository::findById()` — a
     * `SELECT * FROM media_items` — but media_items (phlix-server
     * migrations/001_initial_schema.sql:40-55, plus every later ADD COLUMN
     * leg) carries NO duration column and NO artist column, so duration
     * resolved to null for every real host row,
     * {@see LastfmScrobbler::meetsScrobbleRules()} refused the null, and
     * scrobbles never dispatched on a live host. The pre-fix unit fakes
     * hand-built the resolver's OUTPUT shape, which is exactly what hid it;
     * this suite closes the gap the way the seat's acceptance names — a pin
     * that rides the estate's real-MySQL venue (the same DB_* config and
     * guard doctrine as LastfmSessionsRealDbTest, whose mysql leg
     * S-lastfm-021 extends) and runs the REAL host repository code:
     *
     *  1. the media_items / libraries DDL is created verbatim from the
     *     server's 001_initial_schema.sql (parsed, not retyped — a drift in
     *     the host schema reddens this suite, not just the plugin);
     *  2. the schema census runs against the live server: media_items has
     *     no `duration_ticks` and no `artist` column — the two reads that
     *     made the pre-fix resolver dead on hosts;
     *  3. the plugin's REAL resolver (private resolveTrackResolver,
     *     reflection-invoked) runs over the REAL host repository class (the
     *     guarded census below is the faithful findById() shape; the plugin
     *     repo does not composer-require phlix-server, per its phpstan
     *     class.notFound baseline) against a scanner-shaped music row, and
     *     must yield the row's duration and artist;
     *  4. meetsScrobbleRules passes for the host-shaped 200s item, and a
     *     start/stop pair through the scrobbler — with the session read
     *     against the real lastfm_sessions table created by the plugin's
     *     own migration runner — dispatches exactly one scrobble carrying
     *     the row's artist.
     *
     * Estate doctrine (mirrors phlix-server `RequiresRealDatabase` /
     * `IntegrationDbGuard`): nothing listening on the configured host:port
     * is an honest skip naming the venue; anything past that point is a
     * premise this suite MUST execute — reachable-but-unusable is loud red,
     * never a green skip. Hygiene: one per-class scratch database
     * `phlix_exec_l001_*`, dropped after the class.
     *
     * @package Phlix\Tests\Integration\Plugins\Scrobbler\Lastfm
     */
    #[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin::class)]
    #[AllowMockObjectsWithoutExpectations]
    final class LastfmRealItemRowScrobbleTest extends TestCase
    {
        private static ?Connection $adminConnection = null;
        private static ?Connection $db = null;
        private static ?PDO $pdo = null;
        private static string $scratchDb = '';

        public static function setUpBeforeClass(): void
        {
            [$host, $port, $user, $password] = self::databaseConfig();

            // Estate doctrine: absent (nothing listening) is a venue skip
            // that names the missing DB honestly; anything past this point
            // is a premise this suite can execute and MUST.
            $probe = @fsockopen($host, $port, $errno, $errstr, 3.0);
            if ($probe === false) {
                self::markTestSkipped(sprintf(
                    'No MySQL on %s:%d — %s; this suite executes the scrobble dispatch path against a real host-shaped media_items row only on a live MySQL 8.x (estate boxes and any MySQL-provisioned run satisfy this)',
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

            self::$scratchDb = 'phlix_exec_l001_' . bin2hex(random_bytes(6));
            try {
                self::$adminConnection->query('CREATE DATABASE `' . self::$scratchDb . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                self::$db = new Connection($host, $port, $user, $password, self::$scratchDb, 'utf8mb4');
                self::$pdo = new PDO(
                    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, self::$scratchDb),
                    $user,
                    $password,
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        // The host's own posture for the repository path:
                        // workerman/mysql's vendor connect sets native
                        // prepares too (Connection::connect()).
                        PDO::ATTR_EMULATE_PREPARES => false,
                        PDO::ATTR_STRINGIFY_FETCHES => false,
                    ]
                );
                self::createHostTables();
                // The plugin's final schema on the same server — the
                // dispatch leg reads its session row through the REAL
                // LastfmSessionRepository, so lastfm_sessions must exist
                // before any per-test hygiene DELETE can run.
                (new LastfmMigrationRunner(self::$db))->run();
            } catch (Throwable $e) {
                self::dropScratchDatabase();
                throw $e;
            }
        }

        public static function tearDownAfterClass(): void
        {
            self::dropScratchDatabase();
            self::$pdo = null;
            self::$db = null;
            self::$adminConnection = null;
            self::$scratchDb = '';
        }

        protected function setUp(): void
        {
            // Scratch DB is per-class; clear only the rows this suite writes.
            self::$pdo?->exec('DELETE FROM media_items');
            self::$pdo?->exec('DELETE FROM lastfm_sessions');
        }

        /**
         * The two reads that made the pre-fix resolver dead on every real
         * host row: media_items carries neither `duration_ticks` nor an
         * `artist` column. Pinned against the LIVE server's information
         * schema — the claim is about the host's real table, so it must be
         * measured, not asserted from a file.
         */
        public function testMediaItemsCarriesNoDurationOrArtistColumnOnARealHost(): void
        {
            $columns = self::mediaItemColumns();

            self::assertNotEmpty($columns, 'the host-shaped media_items table must exist in the scratch venue');
            self::assertArrayNotHasKey(
                'duration_ticks',
                $columns,
                'duration_ticks exists only on playback_state/watch_history — the resolver read it '
                . 'from a media_items row, so it was always null and every scrobble was refused (finding lastfm-001)'
            );
            self::assertArrayNotHasKey(
                'artist',
                $columns,
                'media_items has no artist column — the resolver\'s top-level $row[\'artist\'] belt was '
                . 'never populated on a real row; artist lives in metadata_json only'
            );
            self::assertArrayHasKey('metadata_json', $columns, 'durations and artist live in metadata_json');
        }

        /**
         * The end-to-end dispatch pin: a REAL media_items row (scanner
         * metadata_json shape) resolved through the REAL host repository
         * class and the plugin's actual resolver must yield the row's
         * duration, pass meetsScrobbleRules, and carry a start/stop pair to
         * exactly one scrobble submission. Red on master: the resolver
         * yielded duration null for this row and the scrobble never fired.
         */
        public function testHostShapedItemRowResolvesAndDispatchesOneScrobble(): void
        {
            $meta = ['artist' => 'Host Artist', 'album' => 'Host Album', 'duration_seconds' => 200];
            $stmt = self::$pdo->prepare(
                'INSERT INTO media_items (id, library_id, name, type, path, metadata_json) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute(['media-l001', 'lib-1', 'Host Song', 'music', '/library/host-song.flac', json_encode($meta, JSON_THROW_ON_ERROR)]);

            // The plugin's REAL resolver seam over the REAL host repository
            // class (guarded census below: faithful findById() shape; the
            // plugin repo does not composer-require phlix-server).
            $repo = new ItemRepository(self::$pdo);
            $container = new class ($repo) implements ContainerInterface {
                public function __construct(private readonly ItemRepository $repo)
                {
                }

                public function get(string $id): mixed
                {
                    if ($id !== ItemRepository::class) {
                        throw new class ('not found') extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
                        };
                    }

                    return $this->repo;
                }

                public function has(string $id): bool
                {
                    return $id === ItemRepository::class;
                }
            };
            $method = new ReflectionMethod(LastfmPlugin::class, 'resolveTrackResolver');
            $resolveTrack = $method->invoke(new LastfmPlugin(), $container);

            $track = $resolveTrack('media-l001');
            self::assertIsArray($track, 'a real host row with artist + duration_seconds must resolve');
            self::assertSame('Host Song', $track['title']);
            self::assertSame('Host Artist', $track['artist']);
            self::assertSame(200, $track['duration_seconds'], 'the duration must come from metadata_json — not the non-existent duration_ticks column');

            // meetsScrobbleRules passes for the host-shaped 200s item.
            /** @var LastfmApi&\PHPUnit\Framework\MockObject\MockObject $api */
            $api = $this->createMock(LastfmApi::class);
            /** @var LastfmSessionRepository&\PHPUnit\Framework\MockObject\MockObject $sessions */
            $sessions = $this->createMock(LastfmSessionRepository::class);
            $scrobbler = new LastfmScrobbler($api, $sessions, $resolveTrack, new NullLogger());
            self::assertTrue(
                $scrobbler->meetsScrobbleRules($track['duration_seconds'], 101),
                'a host-shaped 200s item played 101s (>30s AND >50%) must pass the scrobble rules'
            );

            // Full dispatch leg: the session read runs against the REAL
            // lastfm_sessions table on this server (created by the plugin's
            // own migration runner in setUpBeforeClass), the API is the
            // seam mock, and the scrobble must reach it exactly once
            // carrying the row's artist.
            $insert = self::$pdo->prepare('INSERT INTO lastfm_sessions (user_id, session_key, connected_at) VALUES (?, ?, NOW())');
            $insert->execute(['u-l001', 'SK-L001']);

            $realSessions = new LastfmSessionRepository(self::$db);
            $liveApi = $this->createMock(LastfmApi::class);
            $liveApi->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
            $liveApi->expects(self::once())
                ->method('scrobble')
                ->with('SK-L001', 'Host Song', 'Host Artist', 'Host Album', self::isInt())
                ->willReturn(LastfmOutcome::success());

            $liveScrobbler = new LastfmScrobbler($liveApi, $realSessions, $resolveTrack, new NullLogger());
            $liveScrobbler->onPlaybackStarted(new PlaybackStarted('sess-l001', 'u-l001', 'media-l001', 'device', 0));
            $liveScrobbler->onPlaybackStopped(new PlaybackStopped('sess-l001', 'u-l001', 'media-l001', 'device', PlaybackTicks::fromSeconds(101), true));
        }

        /**
         * Parse the host's shipped media_items DDL (phlix-server
         * migrations/001_initial_schema.sql) and create the table verbatim
         * in the scratch venue, together with the libraries parent the FK
         * needs and one parent row. Parsing rather than retyping keeps this
         * pin honest against the host's real schema: a drift in the server
         * file reddens here, not a stale copy.
         */
        private static function createHostTables(): void
        {
            $serverMigrations = dirname(__DIR__, 3) . '/phlix-server/migrations/001_initial_schema.sql';
            if (!is_file($serverMigrations)) {
                self::fail(sprintf(
                    'the estate checkout must carry phlix-server/migrations/001_initial_schema.sql next to this plugin (%s) so the host DDL is created verbatim rather than retyped',
                    $serverMigrations
                ));
            }

            $sql = (string) file_get_contents($serverMigrations);
            // S-lastfm-017 (verdict d23kc r1, info): PARENT FIRST. The host's
            // media_items DDL carries FOREIGN KEY (library_id) REFERENCES
            // libraries(id), so creating the child before the parent errors
            // 1824 "Failed to open the referenced table 'libraries'" on any
            // venue with foreign_key_checks ON — which is the estate default
            // (measured: the live venue enforces FK checks). The order only
            // ever passed where FK checks were globally off.
            foreach (['libraries', 'media_items'] as $table) {
                if (preg_match('/CREATE TABLE IF NOT EXISTS ' . $table . ' \((.*?)\) ENGINE[^;]*;/s', $sql, $m) !== 1) {
                    self::fail("could not extract the $table DDL from 001_initial_schema.sql — the host schema file changed shape; update this extraction, do not retype the table");
                }
                self::$pdo->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (' . $m[1] . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            }

            // media_items.library_id FK-references libraries(id): one parent
            // row, inserted before any item this suite writes.
            self::$pdo->exec("INSERT INTO libraries (id, name, type, paths) VALUES ('lib-1', 'L001 scratch', 'music', '[]')");
        }

        /**
         * @return array<string, string> column name => data type, from the
         *                               live server's information schema.
         */
        private static function mediaItemColumns(): array
        {
            $stmt = self::$pdo->prepare(
                'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
            );
            $stmt->execute([self::$scratchDb, 'media_items']);
            $out = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $out[(string) $row['COLUMN_NAME']] = (string) $row['DATA_TYPE'];
            }

            return $out;
        }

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
                    // Scratch hygiene only: a failed drop must never
                    // convict (or excuse) a test verdict.
                }
            }
        }
    }
}

namespace Phlix\Media\Library {
    /**
     * Host-class census (S-lastfm-001): `Phlix\Media\Library\ItemRepository`
     * is the host's class and is deliberately NOT a composer dependency of
     * the plugin (phpstan.neon carries the matching class.notFound baseline
     * for src/LastfmPlugin.php) — in isolated plugin analysis it is
     * unresolvable, so the instanceof gate in resolveTrackResolver could
     * never pass and the resolver leg could never be tested. This guarded
     * declaration supplies the minimal faithful shape — the real class'
     * public findById(string): ?array contract (SELECT * FROM media_items +
     * hydrateItem()'s metadata decode, phlix-server
     * src/Media/Library/ItemRepository.php:327-345, :4114-4123, minus the
     * profile-tag filter, which is a null-profile no-op in any test venue) —
     * only when no autoloader can provide the host's own class (a plugin
     * suite run inside a full host install finds the REAL class here and
     * declares nothing). Kept non-final and signature-identical for that
     * reason.
     *
     * The same guarded census lives in
     * tests/Unit/LastfmPluginTrackResolverTest.php so each suite stands
     * alone; both declarations skip once the class exists, so a whole-suite
     * run (one PHP process, discovery loads every file) can never collide.
     */
    if (!class_exists(ItemRepository::class, true)) {
        class ItemRepository
        {
            public function __construct(private readonly \PDO $pdo)
            {
            }

            /** @return array<string, mixed>|null */
            public function findById(string $id): ?array
            {
                $stmt = $this->pdo->prepare('SELECT * FROM media_items WHERE id = ?');
                $stmt->execute([$id]);
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                if (!is_array($row)) {
                    return null;
                }
                $row['metadata_json'] = $row['metadata_json'] ?? '{}';
                if (is_string($row['metadata_json'])) {
                    $row['metadata'] = json_decode($row['metadata_json'], true) ?? [];
                } else {
                    $row['metadata'] = $row['metadata_json'];
                }

                return $row;
            }
        }
    }
}
