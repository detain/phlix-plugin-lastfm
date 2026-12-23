<?php

/**
 * Unit::LastfmPluginTrackResolverTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm {
    use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Phlix\Media\Library\ItemRepository;
    use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin;
    use Psr\Container\ContainerInterface;
    use Psr\Container\NotFoundExceptionInterface;
    use ReflectionMethod;

    /**
     * Pins the track resolver of {@see LastfmPlugin} against the REAL
     * media_items row shape (finding lastfm-001, S-lastfm-001).
     *
     * The host's `ItemRepository::findById()` runs `SELECT * FROM
     * media_items` (phlix-server src/Media/Library/ItemRepository.php) and
     * hydrates `metadata_json` into a decoded `metadata` key. The media_items
     * table (phlix-server migrations/001_initial_schema.sql) carries NO
     * duration column and NO artist column — `duration_ticks` lives only on
     * playback_state/watch_history. The pre-S-lastfm-001 resolver read
     * `$row['duration_ticks']` and fell back to `$row['artist']`, so on every
     * real host row duration resolved to null, `meetsScrobbleRules` refused
     * the null, and scrobbles never dispatched — while unit fakes that
     * hand-built the resolver's OUTPUT shape hid the breakage. These tests
     * fake the ROW shape instead, produced by the same helper the scrobbler
     * dispatch pin uses, and are red on master by construction.
     *
     * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
     */
    #[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin::class)]
    #[AllowMockObjectsWithoutExpectations]
    final class LastfmPluginTrackResolverTest extends TestCase
    {
        /**
         * A media_items row exactly as the host's ItemRepository::findById()
         * returns it: the 001_initial_schema columns (id, library_id,
         * parent_id, name, type, path, metadata_json, created_at,
         * updated_at) plus hydrateItem()'s decoded `metadata` key — and no
         * duration_ticks, because the column does not exist on media_items.
         *
         * @param array<string, mixed> $meta
         * @return array<string, mixed>
         */
        public static function hostItemRow(array $meta): array
        {
            return [
                'id' => 'media-1',
                'library_id' => 'lib-1',
                'parent_id' => null,
                'name' => 'Song',
                'type' => 'music',
                'path' => '/library/music/song.flac',
                'metadata_json' => json_encode($meta, JSON_THROW_ON_ERROR),
                'metadata' => $meta,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
            ];
        }

        /**
         * Build the plugin's REAL track resolver (the private
         * resolveTrackResolver seam) over an ItemRepository fake that
         * answers findById() with the given host-shaped row.
         *
         * @param array<string, mixed>|null $row
         */
        public static function realResolver(TestCase $test, ?array $row): callable
        {
            $repo = $test->createMock(ItemRepository::class);
            $repo->method('findById')->willReturn($row);
            $container = new class ($repo) implements ContainerInterface {
                public function __construct(private readonly ItemRepository $repo)
                {
                }

                public function get(string $id): mixed
                {
                    if ($id !== ItemRepository::class) {
                        throw new class ('not found') extends \RuntimeException implements NotFoundExceptionInterface {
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

            return $method->invoke(new LastfmPlugin(), $container);
        }

        /**
         * The three duration keys the host's ingestors actually write into
         * metadata_json, plus the precedence arm. MediaScanner's probe
         * writes `duration_seconds`; AudioScanner writes `duration_secs`
         * (as a float via toFloat); audiobook ingest carries
         * `duration_ms`.
         *
         * @return array<string, array{0: array<string, mixed>, 1: int}>
         */
        public static function hostDurationKeysProvider(): array
        {
            return [
                'duration_seconds (MediaScanner probe arm)' => [
                    ['artist' => 'Artist', 'album' => 'Album', 'duration_seconds' => 200],
                    200,
                ],
                'duration_secs (AudioScanner music arm, int)' => [
                    ['artist' => 'Artist', 'duration_secs' => 245],
                    245,
                ],
                'duration_secs (AudioScanner writes floats)' => [
                    ['artist' => 'Artist', 'duration_secs' => 245.7],
                    245,
                ],
                'duration_ms (audiobook ingest arm)' => [
                    ['artist' => 'Artist', 'duration_ms' => 200000],
                    200,
                ],
                'duration_seconds wins over later keys' => [
                    ['artist' => 'Artist', 'duration_seconds' => 200, 'duration_ms' => 999000],
                    200,
                ],
            ];
        }

        #[DataProvider('hostDurationKeysProvider')]
        public function testResolverSourcesDurationFromMetadataJson(array $meta, int $expectedSeconds): void
        {
            $resolveTrack = self::realResolver($this, self::hostItemRow($meta));

            $track = $resolveTrack('media-1');

            $this->assertIsArray($track, 'a host-shaped row with artist + a duration key must resolve');
            $this->assertSame('Song', $track['title']);
            $this->assertSame('Artist', $track['artist']);
            $this->assertSame(
                $expectedSeconds,
                $track['duration_seconds'],
                'duration must be sourced from metadata_json via the PlaybackTicks unit — '
                . 'the old $row[\'duration_ticks\'] read names a column media_items does not '
                . 'have, so it was always null on real hosts (finding lastfm-001)'
            );
        }

        public function testResolverHasNoTopLevelArtistColumnBelt(): void
        {
            // media_items has no `artist` column (the 001 schema census in
            // the Integration suite pins this against a live MySQL) — the
            // pre-S-lastfm-001 `$row['artist']` fallback was therefore never
            // populated on a real host row. Artist comes from metadata_json
            // ONLY: a row carrying a top-level artist key but no
            // metadata.artist must resolve to nothing, never scrobble a
            // ghost artist. On master this is RED: the belt made exactly
            // this row resolve.
            $row = self::hostItemRow(['album' => 'Album', 'duration_seconds' => 200]);
            $row['artist'] = 'Ghost Artist';

            $resolveTrack = self::realResolver($this, $row);

            $this->assertNull($resolveTrack('media-1'));
        }

        public function testResolverDecodesRawMetadataJsonWhenRowIsUnhydrated(): void
        {
            // Defensive leg: the host always hands the plugin the hydrated
            // row (hydrateItem adds `metadata`), but the seat's acceptance
            // names metadata_json as the source, so a raw SELECT * row must
            // map through the JSON column too rather than resolve to null.
            $row = self::hostItemRow(['artist' => 'Artist', 'duration_seconds' => 200]);
            unset($row['metadata']);

            $resolveTrack = self::realResolver($this, $row);

            $track = $resolveTrack('media-1');

            $this->assertIsArray($track);
            $this->assertSame(200, $track['duration_seconds']);
        }

        public function testResolverKeepsDurationNullWhenMetadataCarriesNoDurationKey(): void
        {
            // Honest-zero posture: an item the ingestors never probed stays
            // duration-null (meetsScrobbleRules refuses it) — the fix
            // sources duration from metadata, it does not invent one.
            $resolveTrack = self::realResolver($this, self::hostItemRow(['artist' => 'Artist', 'album' => 'Album']));

            $track = $resolveTrack('media-1');

            $this->assertIsArray($track);
            $this->assertNull($track['duration_seconds']);
        }

        public function testResolverReturnsNullForUnknownItem(): void
        {
            $resolveTrack = self::realResolver($this, null);

            $this->assertNull($resolveTrack('media-1'));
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
     * never pass and the resolver leg could never be unit-tested. This
     * guarded declaration supplies the minimal faithful shape — the real
     * class' public findById(string): ?array contract (SELECT * FROM
     * media_items + hydrateItem()'s metadata decode, phlix-server
     * src/Media/Library/ItemRepository.php:327-345, :4114-4123, minus the
     * profile-tag filter, which is a null-profile no-op in any test venue) —
     * only when no autoloader can provide the host's own class (a plugin
     * suite run inside a full host install finds the REAL class here and
     * declares nothing; the fake's findById is overridden by the test mock
     * either way). Kept non-final and signature-identical for that reason.
     *
     * The byte-identical declaration lives in
     * tests/Integration/LastfmRealItemRowScrobbleTest.php so each suite
     * stands alone; both declarations skip once the class exists, so a
     * whole-suite run (one PHP process, discovery loads every file) can
     * never collide.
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
