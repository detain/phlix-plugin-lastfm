<?php

/**
 * Unit::LastfmScrobblerEdgeCasesTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Phlix\Plugins\Scrobbler\Lastfm\PlaybackTicks;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Edge case tests for {@see LastfmScrobbler}.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 0.15.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmScrobblerEdgeCasesTest extends TestCase
{
    /** @var LastfmApi&\PHPUnit\Framework\MockObject\MockObject */
    private LastfmApi $api;

    /** @var LastfmSessionRepository&\PHPUnit\Framework\MockObject\MockObject */
    private LastfmSessionRepository $sessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = $this->createMock(LastfmApi::class);
        $this->sessions = $this->createMock(LastfmSessionRepository::class);
    }

    /**
     * Test that onPlaybackStarted skips when session exists but track is not found.
     * Exercises the null-track guard in LastfmScrobbler::handlePlaybackStarted().
     */
    public function testOnPlaybackStartedSkipsWhenTrackNotFound(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        // Track resolver returns null (track not found in library)
        $this->api->expects(self::never())->method('updateNowPlaying');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);

        $scrobbler->onPlaybackStarted(
            new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0)
        );
    }

    /**
     * Test that onPlaybackStopped skips when session exists but track is not found.
     * Exercises the null-track guard in LastfmScrobbler::handlePlaybackStopped().
     */
    public function testOnPlaybackStoppedSkipsWhenTrackNotFound(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        // Track resolver returns null (track not found in library)
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);

        $scrobbler->onPlaybackStopped(
            new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true)
        );
    }

    /**
     * Test that onPlaybackStarted skips when session exists but track has no artist.
     * Exercises the null title/artist guard in LastfmScrobbler::handlePlaybackStarted().
     */
    public function testOnPlaybackStartedSkipsWhenTrackHasNoArtist(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        // Track resolver returns track without artist
        $this->api->expects(self::never())->method('updateNowPlaying');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => null, 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(
            new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0)
        );
    }

    /**
     * Test that onPlaybackStarted skips when session exists but track has no title.
     */
    public function testOnPlaybackStartedSkipsWhenTrackHasNoTitle(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        // Track resolver returns track without title
        $this->api->expects(self::never())->method('updateNowPlaying');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => null, 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(
            new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0)
        );
    }

    /**
     * The scrobble timestamp marks when LISTENING happened, measured from the
     * cached start offset (60s), not from zero: a stop at 170s watched 110s,
     * so the submitted timestamp sits at (now - 110).
     */
    public function testScrobbleTimestampSubtractsTheStartOffset(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        $capturedTimestamp = null;
        $this->api->expects(self::once())
            ->method('scrobble')
            ->willReturnCallback(function (string $sk, string $track, string $artist, ?string $album, ?int $timestamp) use (&$capturedTimestamp) {
                $capturedTimestamp = $timestamp;
                return LastfmOutcome::success();
            });

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $beforeTime = time();
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(60)));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(170), false));
        $afterTime = time();

        $watchedSeconds = 110;
        $this->assertGreaterThanOrEqual($beforeTime - $watchedSeconds, $capturedTimestamp);
        $this->assertLessThanOrEqual($afterTime - $watchedSeconds, $capturedTimestamp);
    }

    /**
     * The false-positive the start-offset cure kills: a session resumed at
     * 75 % of a 200s track and stopped at the end advanced the playhead past
     * the half-way line after only 50 seconds of listening. The old proxy
     * scrobbled; the remembered offset must refuse.
     */
    public function testResumedSessionIsMeasuredByWatchedTimeNotPlayhead(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(150)));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));
    }

    /**
     * reachedEnd is deliberately NOT consulted: it states the host's
     * item-consumment verdict (>= 90 % watched across history), not this
     * session's listening time — treating it as a pass would re-admit the
     * resume-then-finish false scrobble above. Pinned by refusal despite
     * the flag being true.
     */
    public function testReachedEndDoesNotExemptTheWatchedTimeRule(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(190)));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));
    }

    /**
     * Findings 034/003 law: a stop whose start this process never saw and
     * no durable store holds must NOT measure from position zero — the
     * full playhead would credit the unplayed beginning, the exact false
     * verdict the rules exist to prevent. The conservative answer is a
     * refusal plus ONE warning (a durable store supersedes this for the
     * cross-worker case).
     */
    public function testUnknownStartRefusesInflatedCredit(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::never())->method('scrobble');

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), false));

        $this->assertSame(
            ['Last.fm scrobble refused: start offset unknown — refusing to credit the full playhead'],
            array_column($warnings, 'message'),
        );
        $this->assertSame(101, $warnings[0]['context']['playhead_seconds']);
        $this->assertSame('m', $warnings[0]['context']['media_item_id']);
    }

    /**
     * The offset is remembered per (sessionId, mediaItemId) pair: a stop for
     * a DIFFERENT item must not inherit another item's start position, and
     * the tracked pair keeps its own (10s watched → refusal).
     */
    public function testStartOffsetIsKeyedBySessionAndItem(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess-A', 'u1', 'media-X', 'd', PlaybackTicks::fromSeconds(150)));
        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess-A', 'u1', 'media-Y', 'd', 0));
        // Item Y started at 0 → 101 s watched → scrobble; its own key, not X's offset.
        $scrobbler->onPlaybackStopped(new PlaybackStopped('sess-A', 'u1', 'media-Y', 'd', PlaybackTicks::fromSeconds(101), false));
        // Item X keeps its own offset → 10 s watched → refusal.
        $scrobbler->onPlaybackStopped(new PlaybackStopped('sess-A', 'u1', 'media-X', 'd', PlaybackTicks::fromSeconds(160), false));
    }

    /**
     * A second stop for the same pair (the host can fire stopped more than
     * once per session, e.g. markAsWatched and a later clearProgress) keeps
     * measuring from the remembered start instead of silently reverting to
     * the zero fallback — the entry is retained, not consumed.
     */
    public function testRepeatedStopsKeepMeasuringFromTheRememberedStart(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(150)));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(160), false));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));

        $this->assertCount(1, $this->readStartCache($scrobbler), 'the pair stays tracked for repeat stops');
    }

    /**
     * LFM-2: a repeated stop for the same (session, item) after a successful
     * scrobble submits nothing; a new start for the pair re-arms it.
     */
    public function testRepeatedStopAfterSuccessDoesNotScrobbleTwiceAndNewStartRearms(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::exactly(2))->method('scrobble')->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(150), false));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(150), false));
    }

    /**
     * Finding 018: a TRANSIENT live failure queues the submission WITHOUT
     * marking the pair — the duplicate marker suppresses repeat stops only
     * while the queue entry lives, and a lost entry re-admits instead of
     * leaving the pair silenced forever.
     */
    public function testTransientFailureQueuesWithoutMarkingAndRepeatStopDoesNotResubmit(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::once())->method('scrobble')
            ->willReturn(LastfmOutcome::failure(null, null, true, 30));

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(150), false));

        $queue = $this->readProperty($scrobbler, 'scrobbleRetryQueue');
        $this->assertCount(1, $queue, 'enqueued once');
        $this->assertSame('s|m', $queue[0]['pair_key'] ?? null, 'the job carries its pair key');
        $this->assertArrayNotHasKey('s|m', $this->readProperty($scrobbler, 'scrobbledPairs'), '018: queueing does NOT mark the pair');
        $this->assertArrayHasKey('s|m', $this->readProperty($scrobbler, 'queuedPairs'), 'a live entry holds a duplicate marker');

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));

        $this->assertCount(1, $this->readProperty($scrobbler, 'scrobbleRetryQueue'), 'repeat stop does not re-enqueue');
        $this->assertArrayNotHasKey('s|m', $this->readProperty($scrobbler, 'scrobbledPairs'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function readProperty(LastfmScrobbler $scrobbler, string $name): array
    {
        /** @var array<array-key, mixed> $value */
        $value = (new \ReflectionProperty(LastfmScrobbler::class, $name))->getValue($scrobbler);
        return $value;
    }

    /**
     * A rewound stop (final position before the remembered start — client
     * quirk or clock weirdness) clamps to zero watched time instead of
     * producing a negative duration or a bogus back-dated timestamp.
     */
    public function testBackwardStopClampsToZeroWatchedTime(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(100)));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(40), false));
    }

    /**
     * The start cache is bounded: past the ceiling the entry used least
     * recently is evicted. A stopped pair whose start was evicted is an
     * UNKNOWN start — under the conservative law it is refused with a
     * warning rather than zero-credited, while a still-cached pair keeps
     * its 150 s offset (50 s watched → quiet rule refusal).
     */
    public function testStartCacheIsBoundedAndEvictsOldest(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::never())->method('scrobble');

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $pairs = LastfmScrobbler::MAX_START_CACHE + 1;
        for ($i = 0; $i < $pairs; $i++) {
            $scrobbler->onPlaybackStarted(new PlaybackStarted('sess-' . $i, 'u1', 'm', 'd', PlaybackTicks::fromSeconds(150)));
        }
        $this->assertCount(LastfmScrobbler::MAX_START_CACHE, $this->readStartCache($scrobbler), 'the ceiling holds');

        // sess-0's offset was evicted: stop@200 s of a 200 s track would
        // zero-credit the whole playhead — refused loudly instead.
        $scrobbler->onPlaybackStopped(new PlaybackStopped('sess-0', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));
        // sess-1 keeps its 150 s offset: 50 s watched of 200 s — quiet refusal.
        $scrobbler->onPlaybackStopped(new PlaybackStopped('sess-1', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));

        $this->assertSame(
            ['Last.fm scrobble refused: start offset unknown — refusing to credit the full playhead'],
            array_column($warnings, 'message'),
        );
    }

    /**
     * @return array<string, int>
     */
    private function readStartCache(LastfmScrobbler $scrobbler): array
    {
        /** @var array<string, int> $cache */
        $cache = (new \ReflectionProperty(LastfmScrobbler::class, 'startPositions'))->getValue($scrobbler);
        return $cache;
    }

    /**
     * Test that meetsScrobbleRules returns false when duration is 0.
     */
    public function testMeetsScrobbleRulesRejectsZeroDuration(): void
    {
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);

        // 0 duration should be rejected (unknown duration path)
        $this->assertFalse($scrobbler->meetsScrobbleRules(0, 30));
    }

    /**
     * Test that meetsScrobbleRules returns false when duration is negative.
     */
    public function testMeetsScrobbleRulesRejectsNegativeDuration(): void
    {
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);

        // Negative duration should be rejected
        $this->assertFalse($scrobbler->meetsScrobbleRules(-10, 30));
    }

    /**
     * @param callable(string): ?array{title: string, artist: string, album: ?string, duration_seconds: ?int} $resolveTrack
     */
    private function buildScrobbler(callable $resolveTrack, ?LoggerInterface $logger = null): LastfmScrobbler
    {
        return new LastfmScrobbler($this->api, $this->sessions, $resolveTrack, $logger);
    }

    /**
     * A PSR logger that records every warning into the given array.
     *
     * @param array<int, array{message: string, context: array<string, mixed>}> $warnings
     */
    private function warningCollector(array &$warnings): NullLogger
    {
        return new class ($warnings) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            public array $sink;

            /** @param array<int, array{message: string, context: array<string, mixed>}> $sink */
            public function __construct(array &$sink)
            {
                $this->sink = &$sink;
            }

            public function warning($message, array $context = []): void
            {
                $this->sink[] = ['message' => (string) $message, 'context' => $context];
            }
        };
    }
}
