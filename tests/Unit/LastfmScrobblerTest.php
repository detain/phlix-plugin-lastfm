<?php

/**
 * Unit::LastfmScrobblerTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PDO;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmOutcome;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Phlix\Plugins\Scrobbler\Lastfm\LogSafety;
use Phlix\Plugins\Scrobbler\Lastfm\PlaybackTicks;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see LastfmScrobbler}.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 0.15.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmScrobblerTest extends TestCase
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

    public function testMeetsScrobbleRulesRejectsShortTracks(): void
    {
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);
        // 25-second track played 20 seconds — duration <= 30s gate fails first.
        $this->assertFalse($scrobbler->meetsScrobbleRules(25, 20));
        // Edge: exactly 30 also rejected (rule is "longer than 30").
        $this->assertFalse($scrobbler->meetsScrobbleRules(30, 16));
    }

    public function testMeetsScrobbleRulesRejectsLessThanHalfPlayed(): void
    {
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);
        // 120s track, played 30s = 25% — should reject.
        $this->assertFalse($scrobbler->meetsScrobbleRules(120, 30));
        // Exactly 50% — also rejected (rule is "more than 50%").
        $this->assertFalse($scrobbler->meetsScrobbleRules(120, 60));
    }

    public function testMeetsScrobbleRulesAcceptsWhenBothGatesPass(): void
    {
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);
        // 200s track, played 101s = 50.5% — should accept (>30s AND >50%).
        $this->assertTrue($scrobbler->meetsScrobbleRules(200, 101));
    }

    public function testMeetsScrobbleRulesRejectsUnknownDuration(): void
    {
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);
        $this->assertFalse($scrobbler->meetsScrobbleRules(null, 9999));
    }

    public function testOnPlaybackStartedFiresUpdateNowPlaying(): void
    {
        $this->sessions->method('findByUserId')->with('u1')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::once())
            ->method('updateNowPlaying')
            ->with('SK', 'Song', 'Artist', 'Album')
            ->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => 'Album', 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(
            new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0)
        );
    }

    public function testOnPlaybackStartedSkipsWhenNoSession(): void
    {
        $this->sessions->method('findByUserId')->willReturn(null);
        $this->api->expects(self::never())->method('updateNowPlaying');
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
    }

    public function testOnPlaybackStoppedScrobblesWhenRulesPass(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);

        $playedSeconds = 101; // > 50% of 200s
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::once())
            ->method('scrobble')
            ->with('SK', 'Song', 'Artist', null, self::isInt())
            ->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $event = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds($playedSeconds), true);
        $scrobbler->onPlaybackStopped($event);
    }

    public function testOnPlaybackStoppedSkipsWhenDurationUnknown(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => null,
        ]);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(100), false));
    }

    public function testOnPlaybackStoppedSkipsWhenUnderThreshold(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::never())->method('scrobble');

        // 200s track, played 30s = 15% — under 50% gate.
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(30), false));
    }

    public function testOnPlaybackStoppedSkipsWhenNoSession(): void
    {
        $this->sessions->method('findByUserId')->willReturn(null);
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));
    }

    /**
     * S-lastfm-001 (finding lastfm-001) — the dispatch pin that is red on
     * master: the resolver here is the plugin's REAL
     * {@see \Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin::resolveTrackResolver()}
     * seam fed a media_items row shaped exactly as the host's
     * `ItemRepository::findById()` returns it (metadata_json-hydrated, and
     * NO `duration_ticks` key, because media_items has no such column —
     * phlix-server migrations/001_initial_schema.sql). Every other stop test
     * in this file hand-builds the resolver's OUTPUT array, which is the
     * shape that hid the finding: on master the resolver read
     * `$row['duration_ticks']`, yielded duration null for every real host
     * row, and `meetsScrobbleRules` refused the null, so scrobbles never
     * dispatched on a live host. The row helper and resolver harness are the
     * ones in {@see LastfmPluginTrackResolverTest} (same idiom as
     * LastfmApiTest borrowing LastfmSignatureVectorsTest::VECTORS).
     */
    public function testHostShapedItemRowDispatchesScrobbleThroughTheRealResolver(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::once())
            ->method('scrobble')
            ->with('SK', 'Song', 'Artist', 'Album', self::isInt())
            ->willReturn(LastfmOutcome::success());

        $row = LastfmPluginTrackResolverTest::hostItemRow([
            'artist' => 'Artist', 'album' => 'Album', 'duration_seconds' => 200,
        ]);
        $scrobbler = $this->buildScrobbler(
            LastfmPluginTrackResolverTest::realResolver($this, $row)
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'media-1', 'd', 0));
        // 101 of 200 seconds played: >30s AND >50%, so the rules pass and the
        // scrobble must reach the API.
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'media-1', 'd', PlaybackTicks::fromSeconds(101), true));
    }

    /**
     * M-04 [review lastfm__srphp M04] — a failed API outcome must never be
     * silently discarded: the now-playing path logs a warning carrying the
     * typed error fields (response-side only; no credentials).
     */
    public function testOnPlaybackStartedLogsWarningWhenNowPlayingFails(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')
            ->willReturn(LastfmOutcome::failure(9, 'Invalid session key - Please re-authenticate'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $logger = $this->warningCollector($warnings);

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => 'Album', 'duration_seconds' => 200,
        ], $logger);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));

        // Under M-02 (later era than this test's birth), code 9 additionally
        // triggers the invalid-session purge warning — the failure line itself
        // must be present with its typed context.
        $this->assertCount(2, $warnings);
        $failure = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm now-playing update failed',
        ));
        $this->assertCount(1, $failure);
        $this->assertSame('u1', $failure[0]['context']['user_id']);
        $this->assertSame(9, $failure[0]['context']['error_code']);
        $this->assertStringContainsString('Invalid session key', (string) $failure[0]['context']['error_message']);
    }

    /**
     * M-04 [review lastfm__srphp M04] — scrobble-side twin: every failed
     * submission surfaces as a warning instead of vanishing.
     */
    public function testOnPlaybackStoppedLogsWarningWhenScrobbleFails(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('scrobble')->willReturn(LastfmOutcome::failure(16, 'Permission denied'));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $logger = $this->warningCollector($warnings);

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $logger);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertCount(1, $warnings);
        $this->assertSame('Last.fm scrobble submission failed', $warnings[0]['message']);
        $this->assertSame('u1', $warnings[0]['context']['user_id']);
        $this->assertSame(16, $warnings[0]['context']['error_code']);
    }

    /**
     * M-03 [review lastfm__srphp M03] end-to-end wire of the verdict: a
     * 200-but-ignored scrobble must surface through the M-04 failure log
     * carrying the per-scrobble ignore reason.
     */
    public function testOnPlaybackStoppedLogsIgnoreReasonForRefusedScrobble(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('scrobble')->willReturn(LastfmOutcome::scrobbleRejected(0, 1, 'banned'));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertCount(1, $warnings);
        $this->assertSame('Last.fm scrobble submission failed', $warnings[0]['message']);
        $this->assertSame(1, $warnings[0]['context']['ignored']);
        $this->assertSame('banned', $warnings[0]['context']['ignore_reason']);
    }

    /**
     * M-06 [review lastfm__srphp M06] — the host dispatches playback events
     * with no per-listener isolation (ListenerRegistry): a throw from this
     * plugin's hook escapes into the request/worker loop. A telemetry-grade
     * side effect must never break playback: repository/resolver/API throws
     * are swallowed at the handler boundary and leave one warning line.
     */
    public function testOnPlaybackStartedSwallowsThrowingRepositoryAndLogs(): void
    {
        $this->sessions->method('findByUserId')
            ->willThrowException(new \RuntimeException('SQLSTATE[HY000]: MySQL server has gone away'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null, $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));

        $this->assertCount(1, $warnings);
        $this->assertSame('Last.fm playback hook failed', $warnings[0]['message']);
        $this->assertSame('playback.started', $warnings[0]['context']['hook']);
        $this->assertSame('u1', $warnings[0]['context']['user_id']);
        $this->assertStringContainsString('gone away', (string) $warnings[0]['context']['error']);
    }

    /** M-06 twin: a throwing track resolver is contained on the stopped path. */
    public function testOnPlaybackStoppedSwallowsThrowingResolverAndLogs(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static function (string $_id): array {
            throw new \LogicException('resolver exploded');
        }, $this->warningCollector($warnings));

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertCount(1, $warnings);
        $this->assertSame('Last.fm playback hook failed', $warnings[0]['message']);
        $this->assertSame('playback.stopped', $warnings[0]['context']['hook']);
    }

    /** M-06 triple: an API transport throw is contained too. */
    public function testOnPlaybackStoppedSwallowsThrowingApiAndLogs(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('scrobble')->willThrowException(new \RuntimeException('curl error'));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertCount(1, $warnings);
        $this->assertSame('playback.stopped', $warnings[0]['context']['hook']);
    }

    /**
     * M-02 [review lastfm__secaudit M-1] — a stored session the API has
     * permanently rejected (invalid-session envelope codes) must self-heal:
     * the plugin deletes the row so credential replay stops and the host
     * UI (row existence == connected) shows the account disconnected.
     */
    public function testInvalidSessionCodePurgesStoredSessionAndWarns(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'DEAD', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::once())->method('delete')->with('u1', 'DEAD');
        $this->api->method('updateNowPlaying')
            ->willReturn(LastfmOutcome::failure(9, 'Invalid session key - Please re-authenticate'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));

        $messages = array_column($warnings, 'message');
        $this->assertContains('Last.fm now-playing update failed', $messages);
        $cleared = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => str_contains($w['message'], 'session cleared'),
        ));
        $this->assertCount(1, $cleared);
        $this->assertSame('u1', $cleared[0]['context']['user_id']);
    }

    /** Scrobble-path twin: code 88 (invalid session key) purges too. */
    public function testScrobbleInvalidSessionCodeAlsoPurges(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'DEAD', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::once())->method('delete')->with('u1', 'DEAD');
        $this->api->method('scrobble')->willReturn(LastfmOutcome::failure(88, 'Invalid session key'));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
    }

    /**
     * M-02 negative pin: a NON-session failure (16 = permission denied on
     * this method) must never purge a live session — one failing feature
     * is not a broken connection.
     */
    public function testNonSessionErrorCodeDoesNotPurge(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::never())->method('delete');
        $this->api->method('updateNowPlaying')
            ->willReturn(LastfmOutcome::failure(16, 'Permission denied'));

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));
    }

    /** M-02: cleanup failure is swallowed with its own warning, never thrown. */
    public function testInvalidSessionPurgeFailureIsLoggedNotThrown(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'DEAD', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->method('delete')->willThrowException(new \RuntimeException('DELETE failed'));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::failure(17, 'Login was required'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));

        $messages = array_column($warnings, 'message');
        $this->assertContains('Last.fm invalid-session cleanup failed', $messages);
    }

    /**
     * The typed facets themselves. invalid-session is a CLOSED set of
     * session-trust codes (9/88 invalid session key, 17 login required);
     * code 4 is NOT in it — phlix-lastfm-005: 4 is the legacy
     * input-stream/parameter-class rejection, and a broken shared_secret
     * makes Last.fm answer 4 for EVERY call while the stored key remains
     * valid. Purging on 4 destroys good credentials in an unbreakable
     * re-auth loop. Code 13 (INVALID_SIGNATURE) is a CONFIG fault: it is
     * never invalid-session, and it owns the isInvalidSignature facet.
     */
    public function testOutcomeInvalidSessionFacetClassification(): void
    {
        foreach ([9, 17, 88] as $code) {
            $this->assertTrue(
                LastfmOutcome::failure($code, 'x')->isInvalidSession(),
                "code {$code} must classify as invalid session",
            );
        }
        $this->assertFalse(
            LastfmOutcome::failure(4, 'x')->isInvalidSession(),
            'code 4 (legacy input/param rejection) must NEVER classify as invalid session — it is not a credential fault',
        );
        $this->assertFalse(LastfmOutcome::failure(16, 'x')->isInvalidSession());
        $this->assertFalse(LastfmOutcome::failure(8, 'x')->isInvalidSession());
        $this->assertFalse(LastfmOutcome::failure(13, 'x')->isInvalidSession());
        $this->assertFalse(LastfmOutcome::failure()->isInvalidSession());
        $this->assertFalse(LastfmOutcome::success()->isInvalidSession());

        $this->assertTrue(LastfmOutcome::failure(13, 'Invalid signature provided by client')->isInvalidSignature());
        foreach ([4, 9, 16, 88] as $code) {
            $this->assertFalse(
                LastfmOutcome::failure($code, 'x')->isInvalidSignature(),
                "code {$code} must not classify as invalid-signature",
            );
        }
        $this->assertFalse(LastfmOutcome::failure()->isInvalidSignature());
        $this->assertFalse(LastfmOutcome::success()->isInvalidSignature());
        $this->assertSame([9, 17, 88], LastfmOutcome::INVALID_SESSION_ERROR_CODES);
        $this->assertSame(13, LastfmOutcome::INVALID_SIGNATURE_ERROR_CODE);
    }

    /**
     * phlix-lastfm-005 acceptance: a code-4 rejection on the now-playing
     * path keeps the VALID stored session intact (no purge, no drop) and
     * still surfaces the ordinary failure warning — fixing the credential
     * is the operator's job, the plugin must not eat a good key.
     */
    public function testLegacyInputCodeFourKeepsValidSessionAndWarns(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::never())->method('delete');
        $this->api->method('updateNowPlaying')
            ->willReturn(LastfmOutcome::failure(4, 'Invalid input stream provided'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));

        $messages = array_column($warnings, 'message');
        $this->assertContains('Last.fm now-playing update failed', $messages);
        foreach ($warnings as $w) {
            $this->assertStringNotContainsString('session cleared', $w['message']);
        }
    }

    /**
     * phlix-lastfm-005 acceptance: code 13 yields a loud ERROR-level config
     * warning and ZERO credential deletion (reconnect cannot heal a config
     * fault), on both the live now-playing path and the drain path.
     */
    public function testInvalidSignatureCodeThirteenWarnsLoudlyAndNeverPurges(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::never())->method('delete');
        $this->api->method('updateNowPlaying')
            ->willReturn(LastfmOutcome::failure(13, 'Invalid signature provided by client'));

        /** @var array<int, array{level: string, message: string, context: array<string, mixed>}> $records */
        $records = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->levelCollector($records));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));

        $config = array_values(array_filter(
            $records,
            static fn (array $r): bool => str_contains($r['message'], 'INVALID_SIGNATURE'),
        ));
        $this->assertCount(1, $config);
        $this->assertSame('error', $config[0]['level'], 'config fault must outrank routine warning-level noise');
        $this->assertSame(13, $config[0]['context']['error_code']);
        $this->assertSame('now-playing', $config[0]['context']['hook']);
        $this->assertSame('u1', $config[0]['context']['user_id']);
        foreach ($records as $r) {
            $this->assertStringNotContainsString('session cleared', $r['message']);
        }
    }

    /**
     * phlix-lastfm-015 acceptance: the live now-playing path snapshots the
     * key it READ; if a reconnect rotates the credential during the API
     * round-trip, the purge guard sees stored != snapshot and the FRESH key
     * survives — and the very next event dispatches with it.
     */
    public function testRotatedFreshKeySurvivesStaleSnapshotRejection(): void
    {
        $reads = 0;
        $this->sessions->method('findByUserId')->willReturnCallback(
            static function () use (&$reads): ?array {
                $reads++;
                // read 1 (now-playing lookup): stale key. read 2 (purge
                // guard): user reconnected mid-round-trip — key rotated.
                // read 3+: the rotated row is the live truth from here on.
                return [
                    'user_id' => 'u1',
                    'session_key' => $reads >= 2 ? 'SK-FRESH' : 'SK-OLD',
                    'connected_at' => '2024-01-01 00:00:00',
                ];
            }
        );
        $this->sessions->expects(self::never())->method('delete');
        /** @var list<string> $usedKeys */
        $usedKeys = [];
        $this->api->method('updateNowPlaying')->willReturnCallback(
            static function (string $key) use (&$usedKeys): LastfmOutcome {
                $usedKeys[] = $key;
                return $key === 'SK-OLD'
                    ? LastfmOutcome::failure(9, 'Invalid session key - Please re-authenticate')
                    : LastfmOutcome::success();
            }
        );

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));
        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-2', 'device', 0));

        $this->assertSame(['SK-OLD', 'SK-FRESH'], $usedKeys, 'fresh key must be used on the next dispatch');
        $messages = array_column($warnings, 'message');
        $this->assertContains('Last.fm now-playing update failed', $messages);
        foreach ($warnings as $w) {
            $this->assertStringNotContainsString('session cleared', $w['message'], 'rotated credential must never be purged');
        }
    }

    /**
     * phlix-lastfm-014 acceptance: a mid-batch purge inside drainRetryQueue
     * must stop the swapped-out batch from dispatching doomed calls with
     * the just-deleted key. Two MATURE same-user jobs + a session-invalid
     * answer: the first drains (purges once); the second is dropped by the
     * guard WITHOUT an API call; the queue and pair markers end clean.
     */
    public function testMidBatchPurgeStopsDoomedSameUserDispatch(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::once())->method('delete')->with('u1', 'SK');
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        /** @var list<string> $dispatched */
        $dispatched = [];
        $this->api->expects(self::once())->method('scrobble')->willReturnCallback(
            static function (string $key, string $track) use (&$dispatched): LastfmOutcome {
                $dispatched[] = $track;
                return LastfmOutcome::failure(9, 'Invalid session key');
            }
        );

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $debugs */
        $debugs = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->dualCollector($warnings, $debugs));
        $firstJob = $this->queuedJob('First');
        $secondJob = $this->queuedJob('Second');
        $secondJob['media_item_id'] = 'm-two';
        $firstJob['pair_key'] = 's|m-one';
        $secondJob['pair_key'] = 's|m-two';
        $this->seedQueue($scrobbler, [$firstJob, $secondJob]);
        // Mirror the real enqueue contract: every queued job carries its
        // suppression marker (018 law — the marker must die WITH the job).
        (new \ReflectionProperty(LastfmScrobbler::class, 'queuedPairs'))
            ->setValue($scrobbler, ['s|m-one' => true, 's|m-two' => true]);

        // 9 seconds played of a 200s track: rules gate refuses the LIVE
        // scrobble, isolating the drain behaviour under test.
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(9), true));

        $this->assertSame(['First'], $dispatched, 'second same-user job must not burn a doomed call');
        $this->assertCount(0, $this->readQueue($scrobbler), 'doomed remainder is dropped, not re-queued');
        $markers = (new \ReflectionProperty(LastfmScrobbler::class, 'queuedPairs'))->getValue($scrobbler);
        $this->assertSame([], $markers, '018 law: markers must not outlive dropped jobs');
        $this->assertContains('Last.fm session cleared — the API rejected the stored session key; reconnect required', array_column($warnings, 'message'));
        $droppedDebug = array_values(array_filter(
            $debugs,
            static fn (array $d): bool => str_contains($d['message'], 'dropped: session purged mid-drain'),
        ));
        $this->assertCount(1, $droppedDebug);
        $this->assertSame('m-two', $droppedDebug[0]['context']['media_item_id'], 'the doomed second job is the one reported dropped');
    }

    /**
     * S-lastfm-025 (phlix-lastfm-039): the drain's swap-out made the whole
     * pending batch invisible to the class until the loop re-added each
     * job — a throw from one job's dispatch or settle destroyed the
     * swapped-out batch, INCLUDING the job that threw. Two mature jobs + a
     * scrobble that throws on the first: the unanswered tail (the thrower
     * and everything behind it) must ride back untouched — attempts,
     * maturity, markers — and the throw reaches the handler's containment
     * boundary exactly once.
     */
    public function testMidDrainThrowRequeuesSwappedOutJobsWithNoneLost(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::once())->method('scrobble')
            ->willThrowException(new \RuntimeException('runner exploded mid-drain'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings));
        $firstJob = $this->queuedJob('First');
        $secondJob = $this->queuedJob('Second');
        $secondJob['media_item_id'] = 'm-two';
        $firstJob['pair_key'] = 's|m-one';
        $secondJob['pair_key'] = 's|m-two';
        $this->seedQueue($scrobbler, [$firstJob, $secondJob]);
        (new \ReflectionProperty(LastfmScrobbler::class, 'queuedPairs'))
            ->setValue($scrobbler, ['s|m-one' => true, 's|m-two' => true]);

        // 9 seconds of a 200s track: the rules gate refuses the LIVE
        // scrobble, isolating the drain under test (same seam as the 014 pin).
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(9), true));

        $queue = $this->readQueue($scrobbler);
        $this->assertCount(2, $queue, 'a mid-drain throw must not destroy the swapped-out batch — none lost');
        $this->assertSame(['First', 'Second'], array_column($queue, 'track'), 'throwing job and tail ride back in order');
        $this->assertSame([1, 1], array_column($queue, 'attempts'), 'the thrower never reached a settle — attempts untouched');
        $markers = (new \ReflectionProperty(LastfmScrobbler::class, 'queuedPairs'))->getValue($scrobbler);
        $this->assertSame(['s|m-one' => true, 's|m-two' => true], $markers, 'markers ride back WITH their jobs');
        $this->assertSame(
            ['Last.fm playback hook failed'],
            array_column($warnings, 'message'),
            'the re-raised throw is contained at the handler boundary, logged once',
        );
        $this->assertStringContainsString(
            'runner exploded mid-drain',
            (string) $warnings[0]['context']['error'],
        );
    }

    /**
     * phlix-lastfm-014 durable twin: dueClaims fetches the whole batch
     * BEFORE the loop (it then flips only the rows it hands out, per 009),
     * so the same mid-batch guard must stop the durable drain from
     * re-dispatching a user's remaining claims after their session was
     * just purged (and their claims just wiped).
     */
    public function testDurableMidBatchPurgeSkipsRemainingClaims(): void
    {
        $this->stubConnectedSession();
        $this->sessions->expects(self::once())->method('delete')->with('u1', 'SK');
        $store = new InMemoryPlaybackStateStore();
        $store->claims = [
            's|m-one' => ['state' => 'queued', 'user_id' => 'u1', 'session_key' => 'SK', 'track' => 'First', 'artist' => 'Artist', 'album' => null, 'timestamp' => time() - 300, 'attempts' => 1, 'not_before_at' => 0],
            's|m-two' => ['state' => 'queued', 'user_id' => 'u1', 'session_key' => 'SK', 'track' => 'Second', 'artist' => 'Artist', 'album' => null, 'timestamp' => time() - 300, 'attempts' => 1, 'not_before_at' => 0],
        ];
        /** @var list<string> $dispatched */
        $dispatched = [];
        $this->api->expects(self::once())->method('scrobble')->willReturnCallback(
            static function (string $key, string $track) use (&$dispatched): LastfmOutcome {
                $dispatched[] = $track;
                return LastfmOutcome::failure(9, 'Invalid session key');
            }
        );

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(9), true));

        $this->assertSame(['First'], $dispatched, 'durable remainder must not dispatch doomed calls post-purge');
        $this->assertSame([], $store->claims, 'purge wipes the user claims; skipped job is already gone');
    }

    /**
     * M-05 [review lastfm__srphp M-03] + phlix-lastfm-018: a transient
     * scrobble failure queues the job in-process WITHOUT marking the pair
     * scrobbled — a queue marker blocks duplicate submissions only while
     * the entry lives. The drain's success marks the pair via the job's
     * pair_key, so the repeat stop after the drain stays silenced. Last.fm
     * dedups by timestamp so replay is safe. 033: after the hoist a
     * same-pair repeat stop returns BEFORE the replay leg, so the aged
     * job rides a different pair's stop instead.
     */
    public function testTransientScrobbleFailureIsQueuedAndDrainedOnNextEvent(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $transient = LastfmOutcome::failure(8, 'Operation failed', true, null);
        $this->api->expects(self::exactly(2))->method('scrobble')->willReturnOnConsecutiveCalls(
            $transient,                     // event 1 live attempt → queued (pair NOT marked)
            LastfmOutcome::success(),       // event 2 drain → accepted, pair marked done
        );

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop);
        $this->assertCount(1, $this->readQueue($scrobbler));
        $this->assertContains('Last.fm scrobble queued for retry', array_column($warnings, 'message'));
        $pairs = (new \ReflectionProperty(LastfmScrobbler::class, 'scrobbledPairs'))->getValue($scrobbler);
        $queued = (new \ReflectionProperty(LastfmScrobbler::class, 'queuedPairs'))->getValue($scrobbler);
        $this->assertArrayNotHasKey('s|m', $pairs, 'queueing must NOT mark the pair scrobbled (018)');
        $this->assertArrayHasKey('s|m', $queued, 'the live queue entry carries the duplicate guard');

        // 020: the first queueing is now floored at the default backoff (plus
        // jitter), so a same-test replay cannot wait in real time — age the
        // entry through the same reflection seam the seed helpers use.
        $aged = $this->readQueue($scrobbler);
        $aged[0]['not_before'] = 0.0;
        $this->seedQueue($scrobbler, $aged);

        // 033 hoist law: a same-pair repeat stop returns at the queued
        // marker BEFORE the replay leg, so the aged job rides the NEXT
        // stop on a DIFFERENT pair — here a fresh item the scrobble rules
        // themselves refuse (9s of 200s), which still passes the hoisted
        // check and drives the drain.
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm2', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm2', 'd', PlaybackTicks::fromSeconds(9), true));

        $this->assertCount(0, $this->readQueue($scrobbler), 'the different pair\'s stop consumed the aged job');
        $pairs = (new \ReflectionProperty(LastfmScrobbler::class, 'scrobbledPairs'))->getValue($scrobbler);
        $queued = (new \ReflectionProperty(LastfmScrobbler::class, 'queuedPairs'))->getValue($scrobbler);
        $this->assertArrayHasKey('s|m', $pairs, 'the drain success marks the pair');
        $this->assertSame([], $queued, 'the marker clears once the queue entry is spent');

        // A third stop on the ORIGINAL pair short-circuits on the hoisted
        // done verdict; exactly(2) dispatches is the proof nothing re-fired.
        $scrobbler->onPlaybackStopped($stop);
    }

    /**
     * phlix-lastfm-019: a terminal rejection (not transient, not
     * session-invalid) MARKS the pair — the dedupe key is what matters —
     * so repeat stops do not re-dispatch a doomed track. Exactly one
     * WARNING fires across the repeats; a new start re-arms.
     */
    public function testTerminalScrobbleFailureIsNotQueued(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willReturn(LastfmOutcome::failure(16, 'Permission denied'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop);
        $scrobbler->onPlaybackStopped($stop);

        $this->assertCount(0, $this->readQueue($scrobbler));
        $pairs = (new \ReflectionProperty(LastfmScrobbler::class, 'scrobbledPairs'))->getValue($scrobbler);
        $this->assertArrayHasKey('s|m', $pairs, 'a terminal rejection marks the pair (dedupe law)');
        $this->assertCount(1, array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm scrobble submission failed',
        )), 'repeat stops stay silenced — one WARNING total');
    }

    /** M-05: an immature job (Retry-After not elapsed yet) is skipped by the drain. */
    public function testImmatureQueuedJobIsNotDrainedEarly(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::once())->method('scrobble')
            ->willReturn(LastfmOutcome::failure(8, 'x', true, 600));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        // Queued with not_before ≈ now+600: the NEXT live attempt (none here)
        // and a further stop event must not touch it… event 1's own failure
        // IS the single call; a second event would be call 2 — assert queue
        // still holds the immature job instead:
        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue);
        $this->assertGreaterThan(LastfmApi::monotonicSeconds(), $queue[0]['not_before']);
    }

    /**
     * LFM-11: an absurd Retry-After (one year) on the LIVE attempt is not
     * honoured — past LastfmApi::MAX_RETRY_AFTER_SECONDS the queued job
     * falls back to the 60s default backoff.
     */
    public function testAbsurdRetryAfterOnLiveAttemptIsCappedToDefaultBackoff(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::once())->method('scrobble')
            ->willReturn(LastfmOutcome::failure(null, null, true, 31536000));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $before = LastfmApi::monotonicSeconds();
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $after = LastfmApi::monotonicSeconds();

        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue);
        $this->assertGreaterThanOrEqual($before + 60.0, $queue[0]['not_before']);
        // 020: the cap fallback is the default floor raised by the upward-only
        // jitter band — the name's "default backoff" now means the [60, 75]s window.
        $this->assertLessThanOrEqual(
            $after + LastfmScrobbler::DEFAULT_RETRY_BACKOFF_SECONDS * LastfmScrobbler::BACKOFF_JITTER_MAX_MULTIPLIER + 1.0,
            $queue[0]['not_before'],
        );
    }

    /**
     * LFM-11: the same ceiling guards the re-queue path of the drain.
     * 004: the drain runs behind the session gate, so the replaying stop
     * now belongs to a connected user.
     */
    public function testAbsurdRetryAfterOnReplayIsCappedToDefaultBackoff(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::once())->method('scrobble')
            ->willReturn(LastfmOutcome::failure(null, null, true, 31536000));

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);
        $this->seedQueue($scrobbler, [$this->queuedJob('Old', 1)]);

        $before = LastfmApi::monotonicSeconds();
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $after = LastfmApi::monotonicSeconds();

        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue);
        $this->assertSame(2, $queue[0]['attempts']);
        $this->assertGreaterThanOrEqual($before + 60.0, $queue[0]['not_before']);
        // 020: same upward-only jitter band as the live-path cap.
        $this->assertLessThanOrEqual(
            $after + LastfmScrobbler::DEFAULT_RETRY_BACKOFF_SECONDS * LastfmScrobbler::BACKOFF_JITTER_MAX_MULTIPLIER + 1.0,
            $queue[0]['not_before'],
        );
    }

    /**
     * LFM-11: a hint exactly AT the ceiling is still honoured — 020 clarifies
     * the ceiling is a floor: jitter may only raise it within the band.
     */
    public function testRetryAfterAtCeilingIsHonoured(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::once())->method('scrobble')
            ->willReturn(LastfmOutcome::failure(null, null, true, LastfmApi::MAX_RETRY_AFTER_SECONDS));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $before = LastfmApi::monotonicSeconds();
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $after = LastfmApi::monotonicSeconds();

        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue);
        $this->assertGreaterThanOrEqual($before + 3600.0, $queue[0]['not_before']);
        // 020: the honoured ceiling is a floor; the band tops at 3600 * 1.25.
        $this->assertLessThanOrEqual(
            $after + LastfmApi::MAX_RETRY_AFTER_SECONDS * LastfmScrobbler::BACKOFF_JITTER_MAX_MULTIPLIER + 1.0,
            $queue[0]['not_before'],
        );
    }

    /** M-05: after MAX_SCROBBLE_ATTEMPTS total tries a job is dropped with a warning. */
    public function testQueuedJobExhaustingAttemptsIsDroppedWithWarning(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('scrobble')
            ->willReturn(LastfmOutcome::failure(8, 'still down', true, null));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));
        $this->seedQueue($scrobbler, [$this->queuedJob('Old', LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS)]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertContains('Last.fm queued scrobble dropped after exhausting retries', array_column($warnings, 'message'));
        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue, 'only the fresh event-1 job remains');
        $this->assertSame('Song', $queue[0]['track']);
        $this->assertSame('m', $queue[0]['media_item_id'], 'queued job carries media_item_id');
        $dropped = array_values(array_filter($warnings, static fn (array $w): bool => $w['message'] === 'Last.fm queued scrobble dropped after exhausting retries'));
        $this->assertSame('m-old', $dropped[0]['context']['media_item_id']);
        $this->assertArrayNotHasKey('track', $dropped[0]['context']);
        $this->assertArrayNotHasKey('artist', $dropped[0]['context']);
    }

    /** M-05: the queue is bounded; overflow drops the OLDEST pending job, loudly. */
    public function testQueueOverflowDropsOldestWithWarning(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('scrobble')
            ->willReturn(LastfmOutcome::failure(8, 'x', true, null));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ], $this->warningCollector($warnings));
        $immature = LastfmApi::monotonicSeconds() + 600;
        $jobs = [];
        for ($i = 0; $i < LastfmScrobbler::MAX_RETRY_QUEUE_SIZE; $i++) {
            $jobs[] = $this->queuedJob('Track-' . $i, 1, $immature);
        }
        $this->seedQueue($scrobbler, $jobs);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertContains('Last.fm scrobble retry queue overflow — oldest submission dropped', array_column($warnings, 'message'));
        $queue = $this->readQueue($scrobbler);
        $this->assertCount(LastfmScrobbler::MAX_RETRY_QUEUE_SIZE, $queue);
        $this->assertSame('Track-1', $queue[0]['track'], 'oldest must be the one evicted');
        $this->assertSame('Song', $queue[LastfmScrobbler::MAX_RETRY_QUEUE_SIZE - 1]['track'], 'newest enqueued last');
        $markers = (new \ReflectionProperty(LastfmScrobbler::class, 'queuedPairs'))->getValue($scrobbler);
        $this->assertArrayHasKey('s|m', $markers, 'the kept live job keeps its duplicate marker');
    }

    /** M-05×M-02 interaction: purging an invalid session drops that user's queued jobs. */
    public function testInvalidSessionPurgeDropsQueuedJobsForThatUser(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::atLeastOnce())->method('delete')->with('u1', 'SK');
        $this->api->method('scrobble')->willReturn(LastfmOutcome::failure(88, 'Invalid session key', true, null));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $this->seedQueue($scrobbler, [
            $this->queuedJob('Queued-1'),
            $this->queuedJob('Other', 1, LastfmApi::monotonicSeconds() + 600, 'u2'),
        ]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue);
        $this->assertSame('u2', $queue[0]['user_id'], 'other users keep their queues');
    }

    /** LFM-1: a stale queued snapshot key (user reconnected) must NOT purge the fresh session. */
    public function testStaleSnapshotRejectionDoesNotPurgeRotatedSession(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK-NEW', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::never())->method('delete');
        $this->api->method('scrobble')->willReturnCallback(
            static fn (string $key) => $key === 'SK'
                ? LastfmOutcome::failure(9, 'Invalid session key', false, null)
                : LastfmOutcome::success(),
        );
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $this->seedQueue($scrobbler, [$this->queuedJob('Queued-1')]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertCount(0, $this->readQueue($scrobbler));
    }

    /** LFM-1: snapshot key equal to the stored key still purges (dead credential). */
    public function testMatchingSnapshotRejectionStillPurges(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->sessions->expects(self::atLeastOnce())->method('delete')->with('u1', 'SK');
        $this->api->method('scrobble')->willReturn(LastfmOutcome::failure(9, 'Invalid session key', false, null));
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);
        $this->seedQueue($scrobbler, [$this->queuedJob('Queued-1')]);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
    }

    /**
     * PG-150 twin (review lastfm__secaudit info): the host connection class
     * re-materializes bound values into exception text (emulated prepares),
     * so a hook-failure message forwarded into the log is BOUNDED at the
     * boundary — the diagnostic head survives for triage, an oversized
     * tail (whatever it carries) never reaches the log line.
     */
    public function testHookFailureExceptionTextIsBoundedInLogs(): void
    {
        $longMessage = 'SQLSTATE[HY000]: MySQL server has gone away — query was '
            . str_repeat('x-', 2048)
            . " sk=NEVER-LOG-THIS-TAIL";
        $this->sessions->method('findByUserId')->willThrowException(new \RuntimeException($longMessage));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null, $this->warningCollector($warnings));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));

        $this->assertCount(1, $warnings);
        $error = (string) $warnings[0]['context']['error'];
        $this->assertStringContainsString('gone away', $error, 'the diagnostic head survives the bound');
        $this->assertStringNotContainsString('NEVER-LOG-THIS-TAIL', $error);
        $this->assertLessThanOrEqual(
            LogSafety::MAX_EXCEPTION_MESSAGE_BYTES + LogSafety::MAX_MARKER_BYTES,
            strlen($error),
        );
        $this->assertStringContainsString('truncated', $error);
    }

    /**
     * @param list<array{user_id:string,media_item_id:string,session_key:string,track:string,artist:string,album:?string,timestamp:int,attempts:int,not_before:float,pair_key?:string}> $jobs
     */
    private function seedQueue(LastfmScrobbler $scrobbler, array $jobs): void
    {
        $property = new \ReflectionProperty(LastfmScrobbler::class, 'scrobbleRetryQueue');
        $property->setValue($scrobbler, $jobs);
    }

    /**
     * @return list<array{user_id:string,media_item_id:string,session_key:string,track:string,artist:string,album:?string,timestamp:int,attempts:int,not_before:float,pair_key?:string}>
     */
    private function readQueue(LastfmScrobbler $scrobbler): array
    {
        /** @var list<array{user_id:string,media_item_id:string,session_key:string,track:string,artist:string,album:?string,timestamp:int,attempts:int,not_before:float,pair_key?:string}> $queue */
        $queue = (new \ReflectionProperty(LastfmScrobbler::class, 'scrobbleRetryQueue'))->getValue($scrobbler);
        return $queue;
    }

    /**
     * @return array{user_id:string,media_item_id:string,session_key:string,track:string,artist:string,album:?string,timestamp:int,attempts:int,not_before:float,pair_key?:string}
     */
    private function queuedJob(string $track, int $attempts = 1, float $notBefore = 0.0, string $userId = 'u1'): array
    {
        return [
            'user_id' => $userId,
            'media_item_id' => 'm-old',
            'session_key' => 'SK',
            'track' => $track,
            'artist' => 'Artist',
            'album' => null,
            'timestamp' => time() - 300,
            'attempts' => $attempts,
            'not_before' => $notBefore,
        ];
    }

    /**
     * @param array<int, array{message: string, context: array<string, mixed>}> $warnings
     */
    private function warningCollector(array &$warnings): NullLogger
    {
        return new class ($warnings) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $warningsRef;

            public function __construct(array &$warningsRef)
            {
                $this->warningsRef = &$warningsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->warningsRef[] = ['message' => (string) $message, 'context' => $context];
            }
        };
    }

    /**
     * @param array<int, array{message: string, context: array<string, mixed>}> $debugs
     */
    private function debugCollector(array &$debugs): NullLogger
    {
        return new class ($debugs) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $debugsRef;

            public function __construct(array &$debugsRef)
            {
                $this->debugsRef = &$debugsRef;
            }

            public function debug($message, array $context = []): void
            {
                $this->debugsRef[] = ['message' => (string) $message, 'context' => $context];
            }
        };
    }

    /**
     * Level-capture collector: records every message at warning, error and
     * debug level with its PSR-3 level name (013/005 config-warning pins
     * must be able to prove ERROR-level loudness, not just presence).
     *
     * @param array<int, array{level: string, message: string, context: array<string, mixed>}> $records
     */
    private function levelCollector(array &$records): NullLogger
    {
        return new class ($records) extends NullLogger {
            /** @var array<int, array{level: string, message: string, context: array<string, mixed>}> */
            private array $recordsRef;

            public function __construct(array &$recordsRef)
            {
                $this->recordsRef = &$recordsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->recordsRef[] = ['level' => 'warning', 'message' => (string) $message, 'context' => $context];
            }

            public function error($message, array $context = []): void
            {
                $this->recordsRef[] = ['level' => 'error', 'message' => (string) $message, 'context' => $context];
            }

            public function debug($message, array $context = []): void
            {
                $this->recordsRef[] = ['level' => 'debug', 'message' => (string) $message, 'context' => $context];
            }
        };
    }

    /**
     * Warning + debug capture in one logger (014 guard: doomed-dispatch
     * drops are DEBUG lines while the purge itself is a WARNING).
     *
     * @param array<int, array{message: string, context: array<string, mixed>}> $warnings
     * @param array<int, array{message: string, context: array<string, mixed>}> $debugs
     */
    private function dualCollector(array &$warnings, array &$debugs): NullLogger
    {
        return new class ($warnings, $debugs) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $warningsRef;

            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $debugsRef;

            public function __construct(array &$warningsRef, array &$debugsRef)
            {
                $this->warningsRef = &$warningsRef;
                $this->debugsRef = &$debugsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->warningsRef[] = ['message' => (string) $message, 'context' => $context];
            }

            public function debug($message, array $context = []): void
            {
                $this->debugsRef[] = ['message' => (string) $message, 'context' => $context];
            }
        };
    }

    /**
     * @param callable(string): ?array{title: string, artist: string, album: ?string, duration_seconds: ?int} $resolveTrack
     * @param (callable(): void)|null $ensurer Deferred schema-ensure hook (LFM-13 tests).
     * @param (callable(array, callable): bool)|null $deferred Deferred dispatch seam (S-lastfm-04b tests).
     * @param ?\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration $generation S-lastfm-017 token bookkeeping.
     */
    private function buildScrobbler(
        callable $resolveTrack,
        ?\Psr\Log\LoggerInterface $logger = null,
        ?callable $ensurer = null,
        ?LastfmPlaybackStateStore $store = null,
        ?callable $deferred = null,
        ?\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration $generation = null,
    ): LastfmScrobbler {
        return new LastfmScrobbler($this->api, $this->sessions, $resolveTrack, $logger, $ensurer, $store, $deferred, $generation);
    }

    /**
     * LFM-13 + 026: the one-shot guard is set only after the ensure hook
     * SUCCEEDS, and a hook that throws additionally latches a not-ready
     * cooldown — the failure announces once (the throwing event's warning
     * line) and every later event inside the window drops WITHOUT
     * replaying the ensure or logging again. After the window lapses the
     * next event retries; once a retry succeeds, normal operation resumes
     * and the guard pins so later events stop calling the hook.
     */
    public function testThrowingSchemaEnsurerLatchesCooldownAndRetriesAfterWindow(): void
    {
        $this->sessions->method('findByUserId')->willReturn(null);

        $calls = 0;
        $ensurer = function () use (&$calls): void {
            $calls++;
            if ($calls === 1) {
                throw new \RuntimeException('migration runner exploded: MySQL server has gone away');
            }
        };

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $store = new InMemoryPlaybackStateStore();
        $scrobbler = $this->buildScrobbler(
            static fn (string $_id) => null,
            $this->warningCollector($warnings),
            $ensurer,
            $store,
        );

        $flag = new \ReflectionProperty(LastfmScrobbler::class, 'schemaEnsured');
        $latch = new \ReflectionProperty(LastfmScrobbler::class, 'schemaNotReadyUntil');

        // Event 1: the hook throws; the handler boundary contains it into
        // one warning line, the guard must STILL be false, and the failure
        // latches the documented not-ready window [026].
        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));
        self::assertSame(1, $calls, 'first event triggers the deferred ensure');
        self::assertFalse($flag->getValue($scrobbler), 'a failed ensure must not mark the schema ensured');
        self::assertCount(1, $warnings);
        self::assertSame('Last.fm playback hook failed', $warnings[0]['message']);
        self::assertStringContainsString('gone away', (string) $warnings[0]['context']['error']);
        self::assertGreaterThan(
            LastfmApi::monotonicSeconds(),
            (float) $latch->getValue($scrobbler),
            'the failure latches a not-ready verdict ahead of now [026]',
        );
        self::assertLessThanOrEqual(
            LastfmApi::monotonicSeconds() + LastfmScrobbler::SCHEMA_RETRY_BACKOFF_SECONDS,
            (float) $latch->getValue($scrobbler),
            'the latch is exactly one documented backoff window [026]',
        );

        // Events inside the window: no ensure replay, no durable row, no
        // second warning — the per-event DDL replay + log spam this step
        // exists to stop.
        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('sess', 'u1', 'media-1', 'd', PlaybackTicks::fromSeconds(101), true));
        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-2', 'device', 0));
        self::assertSame(1, $calls, 'events inside the cooldown window never replay the failed ensure');
        self::assertCount(1, $warnings, 'the failure announces once per latch window');
        self::assertSame([], $store->starts, 'a not-ready event drops before the durable leg');

        // Fake the window's lapse (pacing-test law: re-stamp the monotonic
        // property, never wall-sleep).
        $latch->setValue($scrobbler, LastfmApi::monotonicSeconds() - 1.0);

        // Event after the backoff: the retry succeeds, the guard pins, the
        // latch clears, and normal operation resumes — the durable start
        // row is written again [026 recovery pin].
        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-3', 'device', 0));
        self::assertSame(2, $calls, 'the first event after the window retries the ensure');
        self::assertTrue($flag->getValue($scrobbler), 'a successful ensure marks the guard');
        self::assertSame(0.0, $latch->getValue($scrobbler), 'a successful ensure clears the not-ready latch');
        self::assertArrayHasKey('sess|media-3', $store->starts, 'recovered: the durable leg runs normally');

        // Later events: the guard holds — the hook is never called again.
        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-4', 'device', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        self::assertSame(2, $calls, 'after success the hook runs at most once per instance');
        self::assertCount(1, $warnings, 'the retried event must not add another warning');
    }

    /**
     * 026 pacing-law seam: the latched not-ready verdict blocks a
     * re-attempt while now lies strictly BEFORE the latched instant; at
     * the instant itself the next event retries; the 0.0 no-failure
     * sentinel never blocks (never wall time).
     */
    public function testSchemaEnsureBlockedLawIsStrictlyBeforeTheLatchedInstant(): void
    {
        $law = new \ReflectionMethod(LastfmScrobbler::class, 'schemaEnsureBlocked');
        $this->assertTrue($law->invoke(null, 1002.0, 1001.9), 'a sub-second remainder still blocks the retry');
        $this->assertFalse($law->invoke(null, 1002.0, 1002.0), 'the latched instant itself admits the retry');
        $this->assertFalse($law->invoke(null, 1002.0, 1002.5), 'a past-due now admits the retry');
        $this->assertFalse($law->invoke(null, 0.0, 1002.0), 'the no-failure sentinel never blocks');
    }

    /**
     * LFM-13 twin pin: a successful first ensure never re-runs, and the
     * null-hook posture (schema managed elsewhere) marks ensured on the
     * spot without calling anything.
     */
    public function testSuccessfulSchemaEnsurerRunsExactlyOnce(): void
    {
        $this->sessions->method('findByUserId')->willReturn(null);
        $calls = 0;
        $scrobbler = $this->buildScrobbler(
            static fn (string $_id) => null,
            null,
            function () use (&$calls): void {
                $calls++;
            },
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('sess', 'u1', 'media-1', 'device', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        self::assertSame(1, $calls, 'the (idempotent) migration fires only on the first event');
        self::assertTrue((new \ReflectionProperty(LastfmScrobbler::class, 'schemaEnsured'))->getValue($scrobbler));
    }

    // ---------------------------------------------------------------
    // Durable-store mode (findings 003/018/019): cross-worker starts,
    // atomic claims, and drainable retry rows.
    // ---------------------------------------------------------------

    /** A store written by another worker lets this one measure honestly. */
    public function testCrossWorkerResumedAtNinetyRefusesInflatedCredit(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->starts['s|m'] = [
            'start_ticks' => PlaybackTicks::fromSeconds(180), 'started_at' => time() - 600, 'user_id' => 'u1',
        ];
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));

        $this->assertSame([], $store->claims, 'a refused stop never claims the pair');
    }

    /** The 60 % genuinely watched after a cross-worker 40 % resume scrobbles. */
    public function testCrossWorkerResumedAtFortyScrobblesTheWatchedPart(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->starts['s|m'] = [
            'start_ticks' => PlaybackTicks::fromSeconds(80), 'started_at' => time() - 600, 'user_id' => 'u1',
        ];
        $this->stubConnectedSession();

        $before = time();
        $captured = null;
        $this->api->expects(self::once())->method('scrobble')
            ->willReturnCallback(function (string $key, string $track, string $artist, ?string $album, ?int $ts) use (&$captured): LastfmOutcome {
                $captured = $ts;
                return LastfmOutcome::success();
            });

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(200), true));

        $this->assertIsInt($captured);
        $this->assertGreaterThanOrEqual($before - 125, $captured);
        $this->assertLessThanOrEqual(time() - 115, $captured);
        $this->assertSame('done', $store->readClaimState('s', 'm'));
    }

    /** PIN (a): two workers dispatching the same pair — exactly one submit. */
    public function testDoubleDispatchAcrossWorkersScrobblesOnce(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->recordStart('s', 'm', 'u1', 0, time() - 200);
        $this->stubConnectedSession();
        $this->api->expects(self::exactly(1))->method('scrobble')->willReturn(LastfmOutcome::success());

        $workerA = $this->buildScrobbler($this->track(200), null, null, $store);
        $workerB = $this->buildScrobbler($this->track(200), null, null, $store);
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $workerA->onPlaybackStopped($stop);
        $workerB->onPlaybackStopped($stop);

        $this->assertSame('done', $store->readClaimState('s', 'm'));
    }

    /** A pair another worker is submitting right now is left alone. */
    public function testLosingClaimSkipsSilently(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->recordStart('s', 'm', 'u1', 0, time() - 200);
        $store->claims['s|m'] = self::claimRow('submitting');
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertSame('submitting', $store->readClaimState('s', 'm'), 'the owning worker keeps its claim');
    }

    /** PIN (b) durable: transient queues WITHOUT marking; repeats wait for replay. */
    public function testDurableTransientQueuesWithoutMarkAndRepeatStopSkips(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $transient = LastfmOutcome::failure(8, 'Operation failed', true, 30);
        $this->api->expects(self::exactly(2))->method('scrobble')->willReturnOnConsecutiveCalls(
            $transient,
            LastfmOutcome::success(),
        );

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop);

        $this->assertSame('queued', $store->readClaimState('s', 'm'));
        $this->assertContains('Last.fm scrobble queued for retry', array_column($warnings, 'message'));
        $this->assertGreaterThanOrEqual(time() + 29, $store->claims['s|m']['not_before_at']);

        $scrobbler->onPlaybackStopped($stop);
        $this->assertSame(1, $store->claims['s|m']['attempts']);
        $this->assertSame('queued', $store->readClaimState('s', 'm'));

        // A fresh listen re-arms: the claim releases and the pair re-admits.
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped($stop);
        $this->assertSame('done', $store->readClaimState('s', 'm'));
    }

    /** PIN (c) durable: a terminal rejection marks the claim with one warning. */
    public function testDurableTerminalRejectionMarksClaimOnce(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willReturn(LastfmOutcome::failure(16, 'Permission denied'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop);
        $scrobbler->onPlaybackStopped($stop);

        $this->assertSame('terminal', $store->readClaimState('s', 'm'));
        $failures = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm scrobble submission failed',
        ));
        $this->assertCount(1, $failures);
    }

    /**
     * PIN (phlix-lastfm-020, terminal symmetry): when the API ACCEPTS but
     * the durable done-mark throws, the ROW is re-queued — the catch used
     * to fall back to `markPairScrobbled`, a map the durable head-gate
     * never reads, so the accepted listen just sat as a live `submitting`
     * row suppressing the pair for the full TTL with nothing owed it.
     *
     * The cure acts on the row: attempts pre-spent (the replay cannot
     * loop), a backoff maturity, and the next drain replays the SAME
     * persisted tuple — same timestamp, so Last.fm's own same-timestamp
     * dedupe makes the replay harmless — and the healthy verdict lands.
     */
    public function testAcceptedScrobbleWithFailingDoneMarkReQueuesTheRow(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->failDoneMark = true;
        $this->stubConnectedSession();
        /** @var list<array{0: string, 1: string, 2: int|null}> $seen */
        $seen = [];
        $this->api->expects(self::exactly(2))->method('scrobble')
            ->willReturnCallback(function (string $key, string $track, string $artist, ?string $album, ?int $timestamp) use (&$seen): LastfmOutcome {
                $seen[] = [$key, $track, $timestamp];
                return LastfmOutcome::success();
            });

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertSame('queued', $store->readClaimState('s', 'm'), 'a lost done-mark re-queues the row instead of leaving it submitting');
        $this->assertSame(LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS, $store->claims['s|m']['attempts'], 'attempts are pre-spent, so the replay cannot loop');
        $this->assertGreaterThanOrEqual(time() + 59, $store->claims['s|m']['not_before_at'], 'the re-queue waits out the retry floor like any other hand-back');
        $lost = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => str_starts_with($w['message'], 'Last.fm scrobble accepted but the durable done-mark failed'),
        ));
        $this->assertCount(1, $lost, 'the lost verdict is announced once');
        $this->assertSame('scrobble.mark-done', $lost[0]['context']['hook']);
        $this->assertSame('RuntimeException', $lost[0]['context']['exception']);
        $this->assertArrayNotHasKey('track', $lost[0]['context'], 'the privacy pins of every other failure line hold here too');
        $this->assertArrayNotHasKey('media_item_id', $lost[0]['context']);

        // The row is drainable by the next event: same persisted tuple on
        // the wire (dedupe-safe replay), and the healthy markDone settles it.
        $store->failDoneMark = false;
        $store->claims['s|m']['not_before_at'] = time() - 1;
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s2', 'u1', 'm2', 'd', PlaybackTicks::fromSeconds(10), true));

        $this->assertSame('done', $store->readClaimState('s', 'm'), 'the replay lands the verdict the lost one owed');
        $this->assertCount(2, $seen);
        $this->assertSame('SK', $seen[1][0], 'the replay signs with the tuple the claim persisted');
        $this->assertSame($seen[0][2], $seen[1][2], 'the replay carries the ORIGINAL timestamp — Last.fm dedupes the repeat harmlessly');
    }

    /**
     * PIN (phlix-lastfm-020, terminal symmetry): the same law on the
     * permanent-rejection side. The old catch marked the never-read
     * in-process map, so the pair re-submitted on every stop until the
     * TTL — the suppression the terminal verdict exists to buy was lost.
     * Re-queue the row instead; the drain replays it and the wire's own
     * verdict (rejected again → terminal, this time durably) settles it.
     */
    public function testPermanentRejectionWithFailingTerminalMarkReQueuesTheRow(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->failTerminalMark = true;
        $this->stubConnectedSession();
        $this->api->expects(self::exactly(2))->method('scrobble')
            ->willReturn(LastfmOutcome::failure(16, 'Permission denied'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop);

        $this->assertSame('queued', $store->readClaimState('s', 'm'), 'a lost terminal-mark re-queues the row — the durable head-gate reads the ROW, the map it used to buy suppressed nothing');
        $this->assertSame(LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS, $store->claims['s|m']['attempts'], 'attempts are pre-spent so the replay settles on its first answer either way');
        $lost = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => str_starts_with($w['message'], 'Last.fm scrobble terminal-mark failed'),
        ));
        $this->assertCount(1, $lost);
        $this->assertSame('scrobble.mark-terminal', $lost[0]['context']['hook']);
        $this->assertArrayNotHasKey('track', $lost[0]['context']);
        $this->assertArrayNotHasKey('media_item_id', $lost[0]['context']);

        // A repeat stop does NOT re-dispatch the pair: the queued row is
        // the head-gate, and it is not due yet.
        $scrobbler->onPlaybackStopped($stop);

        // Mature the row and the next event replays it: rejected again,
        // and this time the terminal verdict lands — with the 020 line
        // naming the verdict that closed it (a permanent rejection never
        // "exhausted retries"). The replay event is a stop on ANOTHER
        // pair: a stop whose own pair is durably queued returns at the
        // head-gate, before the drain ever runs.
        $store->failTerminalMark = false;
        $store->claims['s|m']['not_before_at'] = time() - 1;
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s2', 'u1', 'm2', 'd', PlaybackTicks::fromSeconds(10), true));

        $this->assertSame('terminal', $store->readClaimState('s', 'm'), 'the replay settles the verdict the lost one owed');
        $settled = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm queued scrobble permanently rejected — the row takes its terminal verdict',
        ));
        $this->assertCount(1, $settled);
        $this->assertSame('m', $settled[0]['context']['media_item_id']);
        $this->assertSame(LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS, $settled[0]['context']['attempts']);
        $this->assertArrayNotHasKey('track', $settled[0]['context']);
    }

    /** The durable queue is drainable by ANY worker holding the store. */
    public function testDurableDrainReplaysDueClaim(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s-old|m-old2'] = self::claimRow('queued', 'u1', 'SK', 'Old Song', 'Artist', 1, time() - 1);
        $this->stubConnectedSession();

        $seen = [];
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willReturnCallback(function (string $key, string $track) use (&$seen, $store): LastfmOutcome {
                $seen[] = [$key, $track];
                $store->markDone('s-old', 'm-old2');
                return LastfmOutcome::success();
            });

        // A FRESH scrobbler (new process) drains the durable row on its first event.
        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true));
        // (no start recorded for s|m: stop refuses before submitting — the drain already ran)

        $this->assertSame([['SK', 'Old Song']], $seen, 'drain replays the snapshot tuple');
        $this->assertSame('done', $store->readClaimState('s-old', 'm-old2'));
    }

    /** Durable replay exhaustion marks terminal and warns once (privacy ctx). */
    public function testDurableDrainExhaustsToTerminalWithWarning(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s-old|m-old2'] = self::claimRow('queued', 'u1', 'SK', 'Old Song', 'Artist', LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS, time() - 1);
        $this->stubConnectedSession();
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willReturn(LastfmOutcome::failure(8, 'still down', true, null));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true));

        $this->assertSame('terminal', $store->readClaimState('s-old', 'm-old2'));
        $drops = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm queued scrobble dropped after exhausting retries',
        ));
        $this->assertCount(1, $drops);
        $this->assertSame('m-old2', $drops[0]['context']['media_item_id']);
        $this->assertArrayNotHasKey('track', $drops[0]['context']);
    }

    /** Durable replay of a still-transient job re-queues with the next attempt. */
    public function testDurableDrainTransientReQueues(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s-old|m-old2'] = self::claimRow('queued', 'u1', 'SK', 'Old Song', 'Artist', 1, time() - 1);
        $this->stubConnectedSession();
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willReturn(LastfmOutcome::failure(8, 'still down', true, null));

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true));

        $this->assertSame('queued', $store->readClaimState('s-old', 'm-old2'));
        $this->assertSame(2, $store->claims['s-old|m-old2']['attempts']);
        $this->assertGreaterThanOrEqual(time() + 59, $store->claims['s-old|m-old2']['not_before_at']);
    }

    /**
     * r1 minor 2: a claim the drain TOOK and then failed to ANSWER is
     * handed back, not left `submitting`.
     *
     * After the 009 ownership flip an un-answered claim is not merely
     * pending — `dueClaims()` reads `queued` only, so a row abandoned in
     * `submitting` by a throw inside its own answer is lost until the TTL
     * deletes it, where pre-cure (a pure-read drain) a later stop event
     * replayed it. So the row's answer is a guarded leg of its own: the
     * throw spends an attempt and buys the backoff, exactly like the
     * transient wire failure above, and the drain stays healthy enough to
     * keep going (the outer "state store unavailable" line is the store
     * being unreachable, which this is not).
     */
    public function testDurableDrainHandBacksAClaimItsAnswerThrewOn(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s-old|m-old2'] = self::claimRow('queued', 'u1', 'SK', 'Old Song', 'Artist', 1, time() - 1);
        $this->stubConnectedSession();
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willThrowException(new \RuntimeException('signing exploded'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true));

        $this->assertSame('queued', $store->readClaimState('s-old', 'm-old2'), 'the claim this drain took but could not answer goes back to the queue — nothing ever re-claims a submitting row');
        $this->assertSame(2, $store->claims['s-old|m-old2']['attempts'], 'the unanswered attempt is spent, so a row that throws forever cannot hold the queue open');
        $this->assertGreaterThanOrEqual(time() + 59, $store->claims['s-old|m-old2']['not_before_at'], 'the hand-back respects the retry floor, not an immediate replay');

        $unanswered = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === "Last.fm durable claim unanswered by the drain — the row keeps its remaining attempts",
        ));
        $this->assertCount(1, $unanswered, 'the lost answer is announced once');
        $this->assertSame('queued', $unanswered[0]['context']['verdict']);
        $this->assertSame('RuntimeException', $unanswered[0]['context']['exception']);
        $this->assertSame('m-old2', $unanswered[0]['context']['media_item_id']);
        $this->assertArrayNotHasKey('track', $unanswered[0]['context'], 'the privacy pins of every other drain line hold here too');
        $this->assertNotContains(
            'Last.fm scrobble state store unavailable — falling back to in-process state',
            array_column($warnings, 'message'),
            'a per-row throw is not the store being down',
        );
    }

    /** The same throw leg settles the row `terminal` once its attempts are spent. */
    public function testDurableDrainSettlesAThrowingClaimTerminalWhenAttemptsAreSpent(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s-old|m-old2'] = self::claimRow(
            'queued',
            'u1',
            'SK',
            'Old Song',
            'Artist',
            LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS - 1,
            time() - 1,
        );
        $this->stubConnectedSession();
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willThrowException(new \RuntimeException('signing exploded'));

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true));

        $this->assertSame('terminal', $store->readClaimState('s-old', 'm-old2'), 'the last unanswered attempt closes the pair instead of re-queueing it');
        $unanswered = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => str_starts_with($w['message'], 'Last.fm durable claim unanswered by the drain'),
        ));
        $this->assertCount(1, $unanswered);
        $this->assertSame('terminal', $unanswered[0]['context']['verdict']);
    }

    /** Durable mode + unknown start: refuse, warn, and claim NOTHING. */
    public function testDurableUnknownStartRefusesWithoutClaiming(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('scrobble');

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertSame(
            ['Last.fm scrobble refused: start offset unknown — refusing to credit the full playhead'],
            array_column($warnings, 'message'),
        );
        $this->assertSame(101, $warnings[0]['context']['playhead_seconds']);
        $this->assertSame([], $store->claims);
    }

    /** onDisable's report: in-process depth plus durable depth (or null). */
    public function testPendingDispositions(): void
    {
        $legacy = $this->buildScrobbler($this->track(200));
        $this->seedQueue($legacy, [$this->queuedJob('Queued-1')]);
        $this->assertSame(['in_process' => 1, 'durable_queued' => null], $legacy->pendingDispositions());

        // The gauge counts the DUE set (phlix-lastfm-033): one mature row
        // is pending work; an immature backoff and a live in-flight claim
        // are not — no drain could hand either out.
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s-old|m-old2'] = self::claimRow('queued', 'u1', 'SK', 'Old Song', 'Artist', 1, time() - 1);
        $store->claims['s-imm|m-imm'] = self::claimRow('queued', 'u1', 'SK', 'Backed Off', 'Artist', 1, time() + 600);
        $store->claims['s-live|m-live'] = self::claimRow('submitting', 'u1', 'SK', 'In Flight', 'Artist', 1, 0);
        $durable = $this->buildScrobbler($this->track(200), null, null, $store);
        $this->assertSame(['in_process' => 0, 'durable_queued' => 1], $durable->pendingDispositions());
    }

    /** Purging a dead credential wipes its durable claims too. */
    public function testPurgeWipesDurableClaimsForUser(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->sessions->expects(self::once())->method('delete')->with('u1');
        $this->api->expects(self::exactly(2))->method('scrobble')->willReturnOnConsecutiveCalls(
            LastfmOutcome::failure(null, null, true, 30),
            LastfmOutcome::failure(9, 'Invalid session key'),
        );

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop); // transient -> durable queued
        $this->assertSame('queued', $store->readClaimState('s', 'm'));

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0)); // re-arm
        $scrobbler->onPlaybackStopped($stop); // invalid -> purge wipes claims

        $this->assertSame([], $store->claims, 'a purged user leaves no durable claims behind');
    }

    /**
     * r1 MINOR-3: the head-gate (readClaimState) and the atomic INSERT
     * IGNORE (claimPair) are independent layers. A genuine race has the
     * other worker's row NOT yet visible when this worker's head-gate
     * reads null, but already present by the time claimPair runs — so the
     * head-gate PASSES and only the claim-loss arm (:587) rejects. Isolates
     * that layer: strip it and this test submits (reddens).
     */
    public function testClaimLossAfterHeadGateSkipsWithConcurrentDebug(): void
    {
        $store = new InMemoryPlaybackStateStore();
        // Head-gate sees nothing (claims empty) → null → falls through.
        // claimPair then loses the race: forceClaimLoss returns false
        // without a row, exactly as a concurrent winner's INSERT IGNORE
        // would leave this worker's duplicate ignored.
        $store->forceClaimLoss = true;
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('scrobble');

        $debugs = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->debugCollector($debugs), null, $store);
        // A fresh in-process start so the unknown-start refusal never fires.
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertContains(
            'Last.fm scrobble skipped: pair claimed concurrently',
            array_column($debugs, 'message'),
            'the claim-loss arm (not the head-gate) must reject this submission',
        );
        $this->assertNull($store->readClaimState('s', 'm'));
    }

    /**
     * r1 MINOR-2: the operator-facing reconnect WARNING must survive a sick
     * durable store. When deleteClaimsForUser throws AFTER the warning
     * fired, both the 'session cleared' warning and the 'cleanup failed'
     * warning appear; the diagnostic is never swallowed.
     */
    public function testPurgeWarningSurvivesSickClaimWipe(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->failClaimWipe = true;
        $this->stubConnectedSession();
        $this->sessions->expects(self::once())->method('delete')->with('u1');
        $this->api->method('scrobble')->willReturn(LastfmOutcome::failure(9, 'Invalid session key'));

        $warnings = [];
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, $store);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $messages = array_column($warnings, 'message');
        $this->assertContains('Last.fm session cleared — the API rejected the stored session key; reconnect required', $messages);
        $this->assertContains('Last.fm invalid-session cleanup failed', $messages);
    }

    /**
     * 020: a transient WITHOUT Retry-After must not be re-attempted on the
     * very next stop — first queueing now takes the 60s default floor (times
     * the upward-only jitter band) instead of landing immediately due.
     */
    public function testTransientFailureWithoutRetryAfterFloorsFirstRequeueAtDefault(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willReturn(LastfmOutcome::failure(8, 'Operation failed', true, null));

        $scrobbler = $this->buildScrobbler($this->track(200));
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);

        $before = LastfmApi::monotonicSeconds();
        $scrobbler->onPlaybackStopped($stop);
        $after = LastfmApi::monotonicSeconds();

        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue, 'the floored delay keeps the job queued, not dropped');
        $this->assertGreaterThanOrEqual(
            $before + LastfmScrobbler::DEFAULT_RETRY_BACKOFF_SECONDS,
            $queue[0]['not_before'],
        );
        $this->assertLessThanOrEqual(
            $after + LastfmScrobbler::DEFAULT_RETRY_BACKOFF_SECONDS
                * LastfmScrobbler::BACKOFF_JITTER_MAX_MULTIPLIER + 1.0,
            $queue[0]['not_before'],
        );

        // The very next stop must NOT re-attempt: the entry is immature and
        // the queued-pair marker guards a live resubmission — exactly(1) pins it.
        $scrobbler->onPlaybackStopped($stop);
        $this->assertCount(1, $this->readQueue($scrobbler), 'immature entry survives an untimely drain');
    }

    /** 020: the durable queueing path takes the same floor (wall-clock rows). */
    public function testDurableTransientFailureWithoutRetryAfterFloorsFirstQueueAtDefault(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->api->expects(self::exactly(1))->method('scrobble')
            ->willReturn(LastfmOutcome::failure(8, 'Operation failed', true, null));

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertSame('queued', $store->readClaimState('s', 'm'));
        $this->assertGreaterThanOrEqual(time() + 60, $store->claims['s|m']['not_before_at']);
        $this->assertLessThanOrEqual(
            time() + (int) ceil(60 * LastfmScrobbler::BACKOFF_JITTER_MAX_MULTIPLIER) + 1,
            $store->claims['s|m']['not_before_at'],
        );
    }

    /**
     * 020: a brownout that lands BREAKER_FAILURE_THRESHOLD consecutive
     * transients opens the breaker. Under the 004 single-admission law the
     * streak accrues ONE wasted attempt per gated stop event (five gated
     * events trip it); stops then go silent — dispatch NOTHING, jobs stay
     * queued unmarked — until the cooldown lapses. A half-open trial runs
     * on the first event after expiry; a fresh threshold-length streak on
     * the still-down upstream re-opens it with its own announcement.
     */
    public function testConsecutiveTransientFailuresOpenBreakerAndSilenceStops(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $calls = 0;
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$_args) use (&$calls): LastfmOutcome {
                $calls++;

                return LastfmOutcome::failure(8, 'still down', true, null);
            },
        );

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null, $this->warningCollector($warnings));

        $jobs = [];
        for ($i = 1; $i <= LastfmScrobbler::BREAKER_FAILURE_THRESHOLD; $i++) {
            $jobs[] = $this->queuedJob('Track ' . $i, 1, 0.0, 'u' . $i);
        }
        $this->seedQueue($scrobbler, $jobs);
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);

        // One gated event admits one replay; five consecutive transients
        // (one per event) trip the breaker exactly once.
        for ($i = 0; $i < LastfmScrobbler::BREAKER_FAILURE_THRESHOLD; $i++) {
            $this->seedQueue($scrobbler, array_map(
                static function (array $job): array {
                    $job['not_before'] = 0.0;
                    $job['attempts'] = 1;

                    return $job;
                },
                $this->readQueue($scrobbler),
            ));
            $scrobbler->onPlaybackStopped($stop);
        }

        $this->assertSame(
            LastfmScrobbler::BREAKER_FAILURE_THRESHOLD,
            $calls,
            'each gated stop event admits exactly one replay',
        );
        $open = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => str_contains($w['message'], 'circuit breaker open'),
        ));
        $this->assertCount(1, $open, 'exactly one warning announces the opening');
        $this->assertSame(LastfmScrobbler::BREAKER_FAILURE_THRESHOLD, $open[0]['context']['failures']);
        $this->assertSame((int) LastfmScrobbler::BREAKER_COOLDOWN_SECONDS, $open[0]['context']['cooldown_seconds']);
        $this->assertArrayNotHasKey('session_key', $open[0]['context'], 'breaker telemetry carries no credentials');
        $this->assertCount(
            LastfmScrobbler::BREAKER_FAILURE_THRESHOLD,
            $this->readQueue($scrobbler),
            'the outage never consumes submissions',
        );

        // Age the entries and reset the budget: while the breaker is open,
        // a stop must be a pure no-op — the API sees nothing.
        $this->seedQueue($scrobbler, array_map(
            static function (array $job): array {
                $job['not_before'] = 0.0;
                $job['attempts'] = 1;

                return $job;
            },
            $this->readQueue($scrobbler),
        ));
        $scrobbler->onPlaybackStopped($stop);
        $this->assertSame(LastfmScrobbler::BREAKER_FAILURE_THRESHOLD, $calls, 'an open breaker dispatches nothing');

        // Cooldown lapse: the next stop gets the half-open trial...
        (new \ReflectionProperty(LastfmScrobbler::class, 'breakerOpenUntil'))
            ->setValue($scrobbler, LastfmApi::monotonicSeconds() - 1.0);
        $scrobbler->onPlaybackStopped($stop);
        $this->assertGreaterThan(LastfmScrobbler::BREAKER_FAILURE_THRESHOLD, $calls, 'expiry admits the half-open trial');

        // ...and a fresh threshold-length streak on the still-down upstream
        // re-opens it with its own announcement.
        for ($i = 0; $i < LastfmScrobbler::BREAKER_FAILURE_THRESHOLD; $i++) {
            $this->seedQueue($scrobbler, array_map(
                static function (array $job): array {
                    $job['not_before'] = 0.0;
                    $job['attempts'] = 1;

                    return $job;
                },
                $this->readQueue($scrobbler),
            ));
            $scrobbler->onPlaybackStopped($stop);
        }
        $open = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => str_contains($w['message'], 'circuit breaker open'),
        ));
        $this->assertCount(2, $open, 'a fresh streak re-opens the breaker after the trial');
    }

    /** 020 pacing twin: the breaker window law as a pure seam (never wall time). */
    public function testBreakerWindowLawIsHalfOpenTrialOnExpiry(): void
    {
        $law = new \ReflectionMethod(LastfmScrobbler::class, 'breakerBlocks');
        $this->assertTrue($law->invoke(null, 1300.0, 1000.0), 'mid-window blocks');
        $this->assertTrue($law->invoke(null, 1000.1, 1000.0), 'a sub-second remainder still blocks');
        $this->assertFalse($law->invoke(null, 1000.0, 1000.0), 'exact expiry admits the half-open trial');
        $this->assertFalse($law->invoke(null, 0.0, 1000.0), 'a closed breaker never blocks');
    }

    /**
     * The breaker counts CONSECUTIVE failures — a mid-streak success
     * resets it. 004: under single admission the streak builds across five
     * gated stop events, and the fifth dispatch succeeds — four failures
     * plus a success is not a consecutive five.
     */
    public function testAcceptedScrobbleResetsTheBreakerStreak(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::exactly(5))->method('scrobble')->willReturnOnConsecutiveCalls(
            LastfmOutcome::failure(8, 'down', true, null),
            LastfmOutcome::failure(8, 'down', true, null),
            LastfmOutcome::failure(8, 'down', true, null),
            LastfmOutcome::failure(8, 'down', true, null),
            LastfmOutcome::success(),
        );

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null, $this->warningCollector($warnings));
        $this->seedQueue($scrobbler, [
            $this->queuedJob('T1', 1, 0.0, 'u1'),
            $this->queuedJob('T2', 1, 0.0, 'u2'),
            $this->queuedJob('T3', 1, 0.0, 'u3'),
            $this->queuedJob('T4', 1, 0.0, 'u4'),
            $this->queuedJob('T5', 1, 0.0, 'u5'),
        ]);

        // Head rotation: each gated event admits the next undispatched job
        // (re-queued failures land immaturity at the tail and never reach
        // the head within five events), so the success is the fifth call.
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        for ($i = 0; $i < LastfmScrobbler::BREAKER_FAILURE_THRESHOLD; $i++) {
            $scrobbler->onPlaybackStopped($stop);
        }

        $this->assertSame([], array_filter(
            $warnings,
            static fn (array $w): bool => str_contains($w['message'], 'circuit breaker open'),
        ), 'four failures plus a success is not a consecutive five');
        $this->assertSame(
            0.0,
            (new \ReflectionProperty(LastfmScrobbler::class, 'breakerOpenUntil'))->getValue($scrobbler),
        );
        $this->assertSame(
            0,
            (new \ReflectionProperty(LastfmScrobbler::class, 'consecutiveTransientFailures'))->getValue($scrobbler),
        );
    }

    /** 020: the jitter factor stays inside the documented band — and actually varies. */
    public function testBackoffJitterFactorStaysWithinDocumentedBandAndVaries(): void
    {
        $draw = new \ReflectionMethod(LastfmScrobbler::class, 'backoffJitterFactor');
        $samples = [];
        for ($i = 0; $i < 300; $i++) {
            $factor = $draw->invoke(null);
            $this->assertGreaterThanOrEqual(1.0, $factor);
            $this->assertLessThanOrEqual(LastfmScrobbler::BACKOFF_JITTER_MAX_MULTIPLIER, $factor);
            $samples[sprintf('%.4f', $factor)] = true;
        }
        $this->assertGreaterThan(200, count($samples), 'jitter must de-synchronise the fleet, not stand still');
    }

    /**
     * Jitter is upward-only: a server-sent Retry-After is a floor, never
     * cut. 004: the three queued jobs are dispatched head-first over three
     * gated stop events — each carries its own band window.
     */
    public function testRetryAfterHintIsNeverShortenedByJitter(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::exactly(3))->method('scrobble')
            ->willReturn(LastfmOutcome::failure(8, 'rate limited', true, 600));

        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);
        $this->seedQueue($scrobbler, [
            $this->queuedJob('T1', 1, 0.0, 'u1'),
            $this->queuedJob('T2', 1, 0.0, 'u2'),
            $this->queuedJob('T3', 1, 0.0, 'u3'),
        ]);

        /** @var list<array{0: float, 1: float}> $bands */
        $bands = [];
        for ($i = 0; $i < 3; $i++) {
            $before = LastfmApi::monotonicSeconds();
            $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
            $bands[] = [$before, LastfmApi::monotonicSeconds()];
        }

        // Head rotation with tail re-queue preserves the seed order in the
        // final queue, so job k's maturity comes from event k's band.
        $queue = $this->readQueue($scrobbler);
        $this->assertCount(3, $queue);
        $this->assertSame(['T1', 'T2', 'T3'], array_column($queue, 'track'));
        foreach ($queue as $index => $job) {
            $this->assertGreaterThanOrEqual(
                $bands[$index][0] + 600.0,
                $job['not_before'],
                'the 600s hint is a floor',
            );
            $this->assertLessThanOrEqual(
                $bands[$index][1] + 600.0 * LastfmScrobbler::BACKOFF_JITTER_MAX_MULTIPLIER + 1.0,
                $job['not_before'],
            );
        }
    }

    /**
     * 021 pacing twin of the breaker-window law: the total-time drain
     * deadline as a PURE seam — the window is spent when the monotonic
     * now REACHES the armed instant; the 0.0 sentinel never reads as
     * spent (never wall time).
     */
    public function testDrainDeadlineLawIsSpentOnReachingTheArmedInstant(): void
    {
        $law = new \ReflectionMethod(LastfmScrobbler::class, 'drainDeadlineReached');
        $this->assertTrue($law->invoke(null, 1002.0, 1002.0), 'the armed instant itself spends the window');
        $this->assertTrue($law->invoke(null, 1002.0, 1002.5), 'a past-due now spends the window');
        $this->assertFalse($law->invoke(null, 1002.0, 1001.9), 'a sub-second remainder still admits');
        $this->assertFalse($law->invoke(null, 0.0, 1002.0), 'the unarmed sentinel never stops the drain');
    }

    /**
     * COUNT budget (in-process): one gated stop event admits at most
     * MAX_DRAIN_PER_EVENT replays; the untouched tail past the cap waits
     * for a later event with attempts AND maturity intact — budget
     * pressure alone must never burn retry allowance. The ceiling-1 era
     * (004) ended with S-lastfm-019/020 (phlix-lastfm-035): one admission
     * per event let a sparse-stop host lose backlog to the durable TTL
     * un-replayed, so the count bound is a batch now; the twin time
     * window is still armed by the drain entry (belt pinned here, 021).
     */
    public function testOneStopEventDispatchesAtMostTheCountBudgetInProcess(): void
    {
        // Mirrors public const MAX_DRAIN_PER_EVENT — the cap this pin
        // holds, read from the class so the two cannot drift.
        $budget = LastfmScrobbler::MAX_DRAIN_PER_EVENT;
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        /** @var LastfmScrobbler|null $scrobbler */
        $scrobbler = null;
        $calls = 0;
        $dispatched = null;
        /** Deadline as armed by the drain entry, captured from inside the dispatch. */
        $armed = 0.0;
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$args) use (&$calls, &$dispatched, &$armed, &$scrobbler): LastfmOutcome {
                $calls++;
                $dispatched = (string) $args[1];
                if ($scrobbler instanceof LastfmScrobbler) {
                    $armed = (new \ReflectionProperty(LastfmScrobbler::class, 'drainDeadlineAt'))
                        ->getValue($scrobbler);
                }

                return LastfmOutcome::success();
            },
        );
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);

        $jobs = [];
        for ($i = 1; $i <= $budget + 2; $i++) {
            $jobs[] = $this->queuedJob('Track ' . $i);
        }
        $this->seedQueue($scrobbler, $jobs);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertSame($budget, $calls, 'one stop event admits exactly the batch — no more');
        $this->assertSame('Track ' . $budget, $dispatched, 'the last admitted replay is the batch tail');
        $afterDrain = LastfmApi::monotonicSeconds();
        $this->assertGreaterThan(
            $afterDrain,
            $armed,
            'the drain armed a deadline still ahead of now — arming is load-bearing [021 belt]',
        );
        $this->assertLessThanOrEqual(
            $afterDrain + LastfmScrobbler::MAX_DRAIN_SECONDS,
            $armed,
            'the armed deadline was composed from MAX_DRAIN_SECONDS, not an arbitrary value [021 belt]',
        );
        $queue = $this->readQueue($scrobbler);
        $this->assertSame(
            ['Track ' . ($budget + 1), 'Track ' . ($budget + 2)],
            array_column($queue, 'track'),
            'the consumed head is gone; the untouched tail past the cap waits for a later event',
        );
        foreach ($queue as $job) {
            $this->assertSame(1, $job['attempts'], 'an over-budget requeue never burns an attempt');
            $this->assertSame(0.0, $job['not_before'], 'an over-budget requeue preserves maturity');
        }
    }

    /**
     * 021 TOTAL-TIME budget (in-process, fake clock per the pacing law):
     * under the 004 single-admission count bound the deadline never binds
     * ALONE — the belt still has to ARM (convicted via the captured
     * window), and the admission clause stays wired for any future count
     * relaxation. Jobs 2..5 stay queued with attempts AND maturity
     * untouched. The callback FIRST reads the deadline value the drain
     * entry itself armed — convicting the arming line, not just the
     * admission check (r1-021) — and pokes in a deadline derived from that
     * armed value; the poke lands because each drain entry re-arms.
     */
    public function testInProcessDrainStopsAdmittingOnceTheTimeBudgetIsSpent(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        /** @var LastfmScrobbler|null $scrobbler */
        $scrobbler = null;
        $calls = 0;
        $poked = false;
        /** Deadline as armed by the drain entry, captured before the poke. */
        $armed = 0.0;
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$_args) use (&$calls, &$poked, &$armed, &$scrobbler): LastfmOutcome {
                $calls++;
                if (!$poked && $scrobbler instanceof LastfmScrobbler) {
                    $poked = true;
                    $armed = (new \ReflectionProperty(LastfmScrobbler::class, 'drainDeadlineAt'))
                        ->getValue($scrobbler);
                    (new \ReflectionProperty(LastfmScrobbler::class, 'drainDeadlineAt'))
                        ->setValue($scrobbler, $armed - LastfmScrobbler::MAX_DRAIN_SECONDS - 1.0);
                }

                return LastfmOutcome::success();
            },
        );
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);

        $this->seedQueue($scrobbler, [
            $this->queuedJob('Track 1'),
            $this->queuedJob('Track 2'),
            $this->queuedJob('Track 3'),
            $this->queuedJob('Track 4'),
            $this->queuedJob('Track 5'),
        ]);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertTrue($poked, 'the fake clock was advanced from inside the first dispatch');
        // r1-021 arming conviction: the window bound is real only because
        // the drain ENTRY composed it. Strip the arm line and $armed stays
        // at the unarmed 0.0 sentinel, so this future-deadline pin reddens.
        $afterDrain = LastfmApi::monotonicSeconds();
        $this->assertGreaterThan(
            $afterDrain,
            $armed,
            'the in-process drain armed a deadline still ahead of now — arming is load-bearing [021]',
        );
        $this->assertLessThanOrEqual(
            $afterDrain + LastfmScrobbler::MAX_DRAIN_SECONDS,
            $armed,
            'the armed deadline was composed from MAX_DRAIN_SECONDS, not an arbitrary value [021]',
        );
        $this->assertSame(1, $calls, 'one admitted replay per event — nothing after the in-flight job runs');
        $queue = $this->readQueue($scrobbler);
        $this->assertSame(
            ['Track 2', 'Track 3', 'Track 4', 'Track 5'],
            array_column($queue, 'track'),
            'everything after the in-flight job requeues untouched',
        );
        foreach ($queue as $job) {
            $this->assertSame(1, $job['attempts']);
            $this->assertSame(0.0, $job['not_before'], 'over-budget requeue preserves maturity');
        }
    }

    /**
     * COUNT budget (durable): dueClaims is fetched with the per-event cap
     * (the batch of 020 — phlix-lastfm-035 retired the ceiling-1 era), so
     * a gated event replays at most that many claims; the excess past the
     * cap simply never leaves 'queued' (dueClaims hands out only what it
     * flipped, and the cap bounds the hand-out).
     */
    public function testDurableDrainAdmitsAtMostTheCountBudget(): void
    {
        // Two rows past the batch, so the cap is what binds (the time
        // window never closes in a fake-clock drain). The cap this pin
        // holds is public const MAX_DRAIN_PER_EVENT.
        $budget = LastfmScrobbler::MAX_DRAIN_PER_EVENT;
        $store = new InMemoryPlaybackStateStore();
        for ($i = 1; $i <= $budget + 2; $i++) {
            $store->claims['s-old' . $i . '|m-old' . $i] = self::claimRow('queued', 'u1', 'SK', 'Old Song ' . $i, 'Artist', 1, time() - 1);
        }
        $this->stubConnectedSession();
        $calls = 0;
        $dispatched = [];
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$args) use (&$calls, &$dispatched): LastfmOutcome {
                $calls++;
                $dispatched[] = (string) $args[1];

                return LastfmOutcome::success();
            },
        );

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true));

        $this->assertSame($budget, $calls, 'the batch fetch is the cap — one event replays at most the batch');
        $this->assertSame('Old Song 1', $dispatched[0], 'the earliest due claim leads the batch');
        for ($i = 1; $i <= $budget; $i++) {
            $this->assertSame('done', $store->readClaimState('s-old' . $i, 'm-old' . $i), 'the whole batch was admitted and settled');
        }
        for ($i = $budget + 1; $i <= $budget + 2; $i++) {
            $this->assertSame('queued', $store->readClaimState('s-old' . $i, 'm-old' . $i), 'the excess was never flipped, so it stays due');
            $this->assertSame(1, $store->claims['s-old' . $i . '|m-old' . $i]['attempts']);
        }
    }

    /**
     * 021 TOTAL-TIME budget (durable, fake clock): under the 004 single-
     * admission cap the COUNT bound closes the loop first, so the pin here
     * is the belt's arming — the drain ENTRY composes a MAX_DRAIN_SECONDS
     * window before admitting (convicted by the captured value, r1-021) —
     * while the abandoned remainder stays 'queued' for later events. The
     * callback reads the deadline the durable drain ENTRY armed before
     * poking it.
     */
    public function testDurableDrainStopsAdmittingOnceTheTimeBudgetIsSpent(): void
    {
        $store = new InMemoryPlaybackStateStore();
        for ($i = 1; $i <= 6; $i++) {
            $store->claims['s-old' . $i . '|m-old' . $i] = self::claimRow('queued', 'u1', 'SK', 'Old Song ' . $i, 'Artist', 1, time() - 1);
        }
        $this->stubConnectedSession();
        /** @var LastfmScrobbler|null $scrobbler */
        $scrobbler = null;
        $calls = 0;
        $poked = false;
        /** Deadline as armed by the drain entry, captured before the poke. */
        $armed = 0.0;
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$_args) use (&$calls, &$poked, &$armed, &$scrobbler): LastfmOutcome {
                $calls++;
                if (!$poked && $scrobbler instanceof LastfmScrobbler) {
                    $poked = true;
                    $armed = (new \ReflectionProperty(LastfmScrobbler::class, 'drainDeadlineAt'))
                        ->getValue($scrobbler);
                    (new \ReflectionProperty(LastfmScrobbler::class, 'drainDeadlineAt'))
                        ->setValue($scrobbler, $armed - LastfmScrobbler::MAX_DRAIN_SECONDS - 1.0);
                }

                return LastfmOutcome::success();
            },
        );

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true));

        $this->assertTrue($poked, 'the fake clock was advanced from inside the first dispatch');
        $afterDrain = LastfmApi::monotonicSeconds();
        $this->assertGreaterThan(
            $afterDrain,
            $armed,
            'the durable drain armed a deadline still ahead of now — arming is load-bearing [021]',
        );
        $this->assertLessThanOrEqual(
            $afterDrain + LastfmScrobbler::MAX_DRAIN_SECONDS,
            $armed,
            'the armed deadline was composed from MAX_DRAIN_SECONDS, not an arbitrary value [021]',
        );
        $this->assertSame(1, $calls, 'one admitted replay per event — nothing beyond the in-flight claim runs');
        $this->assertSame('done', $store->readClaimState('s-old1', 'm-old1'));
        for ($i = 2; $i <= 6; $i++) {
            $this->assertSame('queued', $store->readClaimState('s-old' . $i, 'm-old' . $i), 'the rows the drain handed out but will not dispatch are HANDED BACK to the queue, cost-free (phlix-lastfm-020) — never left `submitting` for the reclaim window');
            $this->assertSame(1, $store->claims['s-old' . $i . '|m-old' . $i]['attempts'], 'an over-budget skip is not a failure: the hand-back spends nothing');
        }
        // With the batch fetch of 020 the loop DOES reach a second deadline
        // check, so this scenario now convicts the stop announcement AND
        // the hand-back leg the ceiling-1 era left unreachable.
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019) pacing twin of the 021 deadline seam:
     * the stop event's WALL-CLOCK budget is spent once the monotonic now
     * REACHES the armed instant; the 0.0 unarmed sentinel never reads as
     * spent (never wall time). This is the seam the live scrobble and the
     * now-playing leg key their skip on.
     */
    public function testEventBudgetSpentLawIsSpentOnReachingTheArmedInstant(): void
    {
        $law = new \ReflectionMethod(LastfmScrobbler::class, 'eventBudgetSpent');
        $this->assertTrue($law->invoke(null, 1002.0, 1002.0), 'the armed instant itself spends the budget');
        $this->assertTrue($law->invoke(null, 1002.0, 1009.5), 'a past-due now spends the budget');
        $this->assertFalse($law->invoke(null, 1002.0, 1001.9), 'a sub-second remainder still admits');
        $this->assertFalse($law->invoke(null, 0.0, 1002.0), 'the unarmed sentinel never spends the budget');
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019), criterion 2: MAX_DRAIN_SECONDS is a
     * GLOBAL WALL CLOCK across the drain's in-flight await, not merely a gate
     * on admission. Captured from inside the scripted scrobble call: the drain
     * replay's sixth argument is an absolute monotonic instant bounded by the
     * 2-second window itself — so a brownout upstream that would have held the
     * stop callback for a full 10-second timeout is clamped to the window the
     * event declared.
     */
    public function testDrainReplayCarriesTheRemainingEventBudgetAsADeadline(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $seen = [];
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$args) use (&$seen): LastfmOutcome {
                $seen[] = $args[5] ?? 'MISSING';

                return LastfmOutcome::success();
            },
        );
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => null);
        $this->seedQueue($scrobbler, [$this->queuedJob('Track 1')]);

        $before = LastfmApi::monotonicSeconds();
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $after = LastfmApi::monotonicSeconds();

        $this->assertCount(1, $seen, 'the drain admitted its one replay');
        $this->assertIsFloat($seen[0], 'the drain hands the transport an absolute monotonic deadline');
        $this->assertGreaterThan($before, $seen[0], 'the deadline is still in the future at dispatch');
        $this->assertLessThanOrEqual(
            $after + LastfmScrobbler::MAX_DRAIN_SECONDS,
            $seen[0],
            'the replay await is clamped to MAX_DRAIN_SECONDS itself — the window is a wall '
            . 'clock over the in-flight request, not just a gate on admission [018]',
        );
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019), the other half of the same law: the
     * LIVE submission is bounded by the wider event clock, and that clock is
     * composed so a full request still fits inside it. Clamping this leg to
     * MAX_DRAIN_SECONDS would truncate the one request whose loss is a lost
     * listen, so the pin here is that the deadline the live scrobble carries
     * leaves at least one whole request budget of room.
     */
    public function testLiveScrobbleCarriesAFullRequestAllowanceInsideTheEventClock(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $seen = [];
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$args) use (&$seen): LastfmOutcome {
                $seen[] = $args[5] ?? 'MISSING';

                return LastfmOutcome::success();
            },
        );
        $scrobbler = $this->buildScrobbler(static fn (string $_id) => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200,
        ]);

        // The stop handler scrobbles only what a recorded start makes legible.
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));

        $before = LastfmApi::monotonicSeconds();
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $after = LastfmApi::monotonicSeconds();

        $this->assertCount(1, $seen, 'the live submission dispatched');
        $this->assertIsFloat($seen[0], 'the live leg hands the transport an absolute deadline');
        $this->assertGreaterThanOrEqual(
            $before + LastfmApi::MAX_REQUEST_BUDGET_SECONDS,
            $seen[0],
            'the event clock leaves a whole request budget for the live scrobble — a clamp '
            . 'that cut it short would spend an attempt on every slow upstream [018]',
        );
        $this->assertLessThanOrEqual(
            $after + LastfmScrobbler::EVENT_WALL_CLOCK_SECONDS,
            $seen[0],
            'and it is still bounded by the composed event clock, not open-ended',
        );
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019): with the async transport live the
     * drain's replay is HANDED TO THE DISPATCH SEAM instead of awaiting a
     * full request inline on the event-loop callback — the clause of the
     * finding the pre-018 code failed ("degraded and drain paths await HTTP
     * inline on event-loop callbacks"). The submission carries the same
     * wall-clock deadline the inline call would have.
     */
    public function testDrainReplayDefersThroughTheSeamWhenTheTransportIsLive(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::never())->method('scrobble');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        $scrobbler = $this->buildScrobbler(
            static fn (string $_id) => null,
            null,
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );
        $this->seedQueue($scrobbler, [$this->queuedJob('Track 1')]);

        $before = LastfmApi::monotonicSeconds();
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $scrobbles = $this->scrobbleOnly($submissions);
        $this->assertCount(1, $scrobbles, 'the queued replay reached the coroutine seam, not the inline call');
        $this->assertSame('Track 1', $scrobbles[0]['track']);
        $this->assertIsFloat($scrobbles[0]['deadline_at'], 'the deferred leg is clamped by the same wall clock');
        $this->assertGreaterThan($before, (float) $scrobbles[0]['deadline_at']);

        // The verdict still lands through the shared table.
        ($completes[0])(null, LastfmOutcome::success());
        $this->assertSame([], $this->readQueue($scrobbler), 'an answered replay leaves nothing queued');
    }

    /**
     * S-lastfm-018: a drain replay its generation token dropped never
     * happened — the job rides back with attempts AND maturity untouched and
     * the breaker takes no credit (the declined-spawn law, one step later).
     */
    public function testDroppedDrainReplayRidesBackUntouchedWithNoBreakerCredit(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $debugs */
        $debugs = [];
        $scrobbler = $this->buildScrobbler(
            static fn (string $_id) => null,
            $this->dualCollector($warnings, $debugs),
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );
        $this->seedQueue($scrobbler, [$this->queuedJob('Track 1', 2, 123.0, 'u1')]);

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        ($completes[0])(new \Phlix\Plugins\Scrobbler\Lastfm\AsyncTaskDropped('scrobble'), null);

        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue, 'a dropped replay is not a failed scrobble — the job survives');
        $this->assertSame(2, $queue[0]['attempts'], 'a drop spends no attempt');
        $this->assertSame(123.0, $queue[0]['not_before'], 'a drop preserves maturity');
        $this->assertSame([], $warnings, 'a drop earns no warning line');
        $this->assertContains(
            'Last.fm queued scrobble dropped by generation before dispatch — requeued untouched',
            array_column($debugs, 'message'),
        );

        $breaker = new \ReflectionProperty(LastfmScrobbler::class, 'consecutiveTransientFailures');
        $this->assertSame(0, $breaker->getValue($scrobbler), 'a drop credits neither the streak nor the breaker');
    }

    /**
     * S-lastfm-018: a deferred replay that reports no outcome is the
     * transport arm — it settles as the loudest transient, spending one
     * attempt and re-queueing under the default backoff, exactly what the
     * status-0 shape produced inline.
     */
    public function testUnansweredDrainReplaySettlesAsATransientRequeue(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(
            static fn (string $_id) => null,
            $this->warningCollector($warnings),
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );
        $this->seedQueue($scrobbler, [$this->queuedJob('Track 1')]);

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $before = LastfmApi::monotonicSeconds();
        ($completes[0])(new \RuntimeException('transport died mid-coroutine'), null);

        $queue = $this->readQueue($scrobbler);
        $this->assertCount(1, $queue, 'the unanswered replay is re-queued, not lost');
        $this->assertSame(2, $queue[0]['attempts'], 'the transport arm spends one attempt');
        $this->assertGreaterThanOrEqual(
            $before + LastfmScrobbler::DEFAULT_RETRY_BACKOFF_SECONDS,
            $queue[0]['not_before'],
            'the transport arm re-queues under the backoff floor',
        );
        $this->assertContains('Last.fm queued scrobble attempt failed', array_column($warnings, 'message'));
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019) — the fake-clock cap the acceptance
     * names: once the drain's await has spent the stop event's wall clock,
     * the LIVE scrobble is declined instead of starting a second full-budget
     * request on the same callback. Blocking time is budget + margin, never
     * budget + one request per leg. The durable claim this event already won
     * is handed back first, so the listen re-admits rather than idling out
     * under the store TTL.
     */
    public function testSpentEventBudgetDeclinesTheLiveScrobbleAndHandsBackTheClaim(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s-old1|m-old1'] = self::claimRow('queued', 'u1', 'SK', 'Old Song 1', 'Artist', 1, time() - 1);
        $this->stubConnectedSession();

        /** @var LastfmScrobbler|null $scrobbler */
        $scrobbler = null;
        $calls = 0;
        $poked = false;
        $armed = 0.0;
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$_args) use (&$calls, &$poked, &$armed, &$scrobbler): LastfmOutcome {
                $calls++;
                if (!$poked && $scrobbler instanceof LastfmScrobbler) {
                    $poked = true;
                    $budget = new \ReflectionProperty(LastfmScrobbler::class, 'eventBudgetUntil');
                    $armed = (float) $budget->getValue($scrobbler);
                    // Fake the clock forward past the window, exactly as the
                    // 021/022 pacing pins do — the drain's request consumed
                    // the event's whole composed wall clock.
                    $budget->setValue($scrobbler, $armed - LastfmScrobbler::EVENT_WALL_CLOCK_SECONDS - 1.0);
                }

                return LastfmOutcome::success();
            },
        );

        $scrobbler = $this->buildScrobbler($this->track(200), null, null, $store);
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertTrue($poked, 'the fake clock was advanced from inside the drain dispatch');
        $this->assertGreaterThan(
            LastfmApi::monotonicSeconds(),
            $armed,
            'the stop handler armed a budget still ahead of now — arming is load-bearing [018]',
        );
        $this->assertLessThanOrEqual(
            LastfmApi::monotonicSeconds() + LastfmScrobbler::EVENT_WALL_CLOCK_SECONDS,
            $armed,
            'the armed budget was composed from EVENT_WALL_CLOCK_SECONDS, not an arbitrary window [018]',
        );
        $this->assertSame(1, $calls, "the drain's request is the event's last await — the live leg never starts");
        $this->assertNull($store->readClaimState('s', 'm'), 'the claim the event won is handed back, not left submitting');
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019): "now-playing skipped once budget
     * spent". The generation bump BEFORE the check is what makes the skip
     * safe — an older enqueued status is already convicted — so the newest
     * listen's profile line is dropped rather than parking the start
     * callback on a fresh 13-second request.
     */
    public function testNowPlayingIsSkippedOnceTheEventBudgetIsSpent(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->expects(self::never())->method('updateNowPlaying');

        /** @var LastfmScrobbler|null $scrobbler */
        $scrobbler = null;
        $poked = false;
        // The resolver runs after the budget is armed and before the
        // now-playing leg, so it is the pacing-test door for the fake clock.
        $resolve = static function (string $_id) use (&$poked, &$scrobbler): array {
            if (!$poked && $scrobbler instanceof LastfmScrobbler) {
                $poked = true;
                $budget = new \ReflectionProperty(LastfmScrobbler::class, 'eventBudgetUntil');
                $budget->setValue($scrobbler, (float) $budget->getValue($scrobbler) - LastfmScrobbler::EVENT_WALL_CLOCK_SECONDS - 1.0);
            }

            return ['title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200];
        };

        /** @var array<int, array{message: string, context: array<string, mixed>}> $debugs */
        $debugs = [];
        $scrobbler = $this->buildScrobbler($resolve, $this->debugCollector($debugs));
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));

        $this->assertTrue($poked, 'the fake clock was advanced from inside the start handler');
        $this->assertContains('Last.fm now-playing skipped: event budget spent', array_column($debugs, 'message'));

        $generation = new \ReflectionProperty(LastfmScrobbler::class, 'asyncGeneration');
        $this->assertNull($generation->getValue($scrobbler), 'this venue carries no generation object');
    }

    /**
     * 004/022: an unconnected user's stop pays AT MOST one session read
     * per negative-cache window and admits NO replay — foreign users'
     * queued jobs must not ride an ineligible user's event.
     */
    public function testUnconnectedStopReadsSessionOnceAndDrainsNothing(): void
    {
        $this->sessions->expects(self::exactly(1))->method('findByUserId')->willReturn(null);
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler = $this->buildScrobbler($this->track(200));
        $this->seedQueue($scrobbler, [
            $this->queuedJob('Other 1', 1, 0.0, 'u2'),
            $this->queuedJob('Other 2', 1, 0.0, 'u3'),
        ]);

        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop);
        // Second event inside the same window: the memo short-circuits the
        // SELECT entirely (022) and still admits nothing (004).
        $scrobbler->onPlaybackStopped($stop);

        $this->assertCount(2, $this->readQueue($scrobbler), 'the gated drain never ran — foreign jobs stay queued');
    }

    /**
     * 022: the negative session memo self-heals the connected flip — once
     * the window lapses, the next event re-reads the store and the now
     * eligible stop pays for its own replay leg. Fake-clock expiry per the
     * pacing law (the property is a monotonic stamp).
     */
    public function testConnectedFlipSelfHealsAfterNegativeWindowLapse(): void
    {
        $connected = ['user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00'];
        $this->sessions->method('findByUserId')->willReturnOnConsecutiveCalls(null, $connected);

        $scrobbler = $this->buildScrobbler($this->track(200));
        $this->seedQueue($scrobbler, [$this->queuedJob('Other', 1, 0.0, 'u2')]);

        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop); // unconnected → memoized

        // Fake the window's lapse, then the user connects in the store.
        $negative = (new \ReflectionProperty(LastfmScrobbler::class, 'negativeSessionsUntil'))->getValue($scrobbler);
        $this->assertArrayHasKey('u1', $negative, 'the miss memoized the absence');
        (new \ReflectionProperty(LastfmScrobbler::class, 'negativeSessionsUntil'))
            ->setValue($scrobbler, ['u1' => $negative['u1'] - LastfmScrobbler::NEGATIVE_SESSION_CACHE_SECONDS - 1.0]);

        $calls = 0;
        $this->api->method('scrobble')->willReturnCallback(
            static function (...$_args) use (&$calls): LastfmOutcome {
                $calls++;

                return LastfmOutcome::success();
            },
        );
        $scrobbler->onPlaybackStopped($stop); // lapsed window → re-read → connected → gated drain runs
        $this->assertSame(1, $calls, 'the flip self-heals and the eligible stop admits its one replay');
        $this->assertCount(0, $this->readQueue($scrobbler), 'the replay consumed the queue entry');
    }

    /**
     * 033: once a pair has its verdict, a repeat stop short-circuits on
     * the HOISTED check — it pays neither the session SELECT nor a track
     * resolve. 022: the memoized track is shared by start and stop.
     */
    public function testRepeatStopAfterVerdictTouchesNeitherSessionNorResolver(): void
    {
        $reads = 0;
        $this->sessions->method('findByUserId')->willReturnCallback(
            static function (string $_id) use (&$reads): array {
                $reads++;

                return ['user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00'];
            },
        );
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        $resolves = 0;
        $resolve = static function (string $_id) use (&$resolves): array {
            $resolves++;

            return ['title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200];
        };

        $scrobbler = $this->buildScrobbler($resolve);
        $this->api->expects(self::exactly(2))->method('scrobble')->willReturnOnConsecutiveCalls(
            LastfmOutcome::failure(8, 'Operation failed', true, null), // live attempt → queued (no pair mark)
            LastfmOutcome::success(),                                  // a later event's drain → accepted
        );

        $start = new PlaybackStarted('s', 'u1', 'm', 'd', 0);
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStarted($start);
        $scrobbler->onPlaybackStopped($stop);

        // The replay rides a DIFFERENT pair's stop (033 hoist law).
        $aged = $this->readQueue($scrobbler);
        $aged[0]['not_before'] = 0.0;
        $this->seedQueue($scrobbler, $aged);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm2', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm2', 'd', PlaybackTicks::fromSeconds(9), true));

        // From here the 's|m' pair carries its DONE verdict: a repeat stop
        // is answered by the hoisted check alone.
        $readsAt = $reads;
        $resolvesAt = $resolves;
        $scrobbler->onPlaybackStopped($stop);

        $this->assertSame($readsAt, $reads, 'the decided repeat stop pays NO session read (033/022)');
        $this->assertSame($resolvesAt, $resolves, 'the decided repeat stop pays NO track resolve (033/022)');
        $this->assertSame(2, $resolves, 'start+stop of one item share ONE resolve (track memo, 022)');
        $this->assertSame(4, $reads, 'the four gated events each paid one read; the decided repeat paid none');
    }

    /**
     * 033 (durable form): a decided claim short-circuits BEFORE the
     * session read — findByUserId and the resolver are never touched, and
     * the claim-state read is the dedupe check itself.
     */
    public function testDurableRepeatStopSkipsBeforeSessionRead(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s|m'] = self::claimRow('done');
        $this->sessions->expects(self::never())->method('findByUserId');

        $resolves = 0;
        $resolve = static function (string $_id) use (&$resolves): ?array {
            $resolves++;

            return null;
        };

        $scrobbler = $this->buildScrobbler($resolve, null, null, $store);
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $this->assertSame(0, $resolves, 'the hoisted verdict short-circuits before the resolver');
    }

    /**
     * 033 (durable, queued form): an outstanding claim is a hoisted verdict
     * too — the repeat stop pays no session SELECT, no resolve, no
     * dispatch.
     */
    public function testDurableQueuedRepeatStopSkipsBeforeSessionRead(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims['s|m'] = self::claimRow('queued');
        $this->sessions->expects(self::never())->method('findByUserId');

        $resolves = 0;
        $resolve = static function (string $_id) use (&$resolves): ?array {
            $resolves++;

            return null;
        };

        $scrobbler = $this->buildScrobbler($resolve, null, null, $store);
        $this->api->expects(self::never())->method('scrobble');

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $this->assertSame(0, $resolves, 'the hoisted verdict short-circuits before the resolver');
    }

    /**
     * 033 (in-process, queued form): the outstanding-submission marker is
     * a hoisted verdict — the repeat stop pays neither the session read
     * nor a track resolve.
     */
    public function testQueuedMarkerRepeatStopSkipsBeforeSessionRead(): void
    {
        $resolves = 0;
        $resolve = static function (string $_id) use (&$resolves): ?array {
            $resolves++;

            return null;
        };

        $scrobbler = $this->buildScrobbler($resolve);
        $this->sessions->expects(self::never())->method('findByUserId');
        $this->api->expects(self::never())->method('scrobble');

        (new \ReflectionProperty(LastfmScrobbler::class, 'queuedPairs'))
            ->setValue($scrobbler, ['s|m' => true]);

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $this->assertSame(0, $resolves, 'the marker verdict short-circuits before the resolver');
    }

    /**
     * 022 NOTE: an invalid-session purge clears the negative memo — the
     * next event must read the store fresh, never a pre-purge 'absent'
     * stamp. Driven through the purge seam itself; the rotation-race guard
     * inside it stays cache-bypassing by law (raw findByUserId).
     */
    public function testInvalidSessionPurgeClearsTheNegativeMemo(): void
    {
        $this->sessions->method('findByUserId')->willReturn(null);
        $this->sessions->expects(self::once())->method('delete')->with('u1', 'SK');

        $scrobbler = $this->buildScrobbler($this->track(200));
        // A remembered absence for the user exists pre-purge.
        (new \ReflectionProperty(LastfmScrobbler::class, 'negativeSessionsUntil'))
            ->setValue($scrobbler, ['u1' => LastfmApi::monotonicSeconds() + LastfmScrobbler::NEGATIVE_SESSION_CACHE_SECONDS]);

        $purge = new \ReflectionMethod(LastfmScrobbler::class, 'purgeSessionIfInvalid');
        $this->assertTrue(
            $purge->invoke($scrobbler, LastfmOutcome::failure(9, 'Invalid session key'), 'u1', 'SK'),
            'the purge reports the removal it performed',
        );
        $this->assertSame(
            [],
            (new \ReflectionProperty(LastfmScrobbler::class, 'negativeSessionsUntil'))->getValue($scrobbler),
            '022: the invalidation door clears the memo for the purged user',
        );
    }

    /** 022 pacing twin: the negative memo as a PURE seam (never wall time). */
    public function testNegativeSessionCacheLawExpiresAtTheStamp(): void
    {
        $law = new \ReflectionMethod(LastfmScrobbler::class, 'negativeSessionCached');
        $this->assertTrue($law->invoke(null, 1002.0, 1001.9), 'a sub-second remainder still memoizes the absence');
        $this->assertFalse($law->invoke(null, 1002.0, 1002.0), 'the stamp itself expires the memo');
        $this->assertFalse($law->invoke(null, 1002.0, 1002.5), 'a past-due stamp admits a fresh read');
        $this->assertFalse($law->invoke(null, null, 1002.0), 'no memoized absence never blocks the read');
    }

    /**
     * 022 LRU teeth: a resolve miss caches NOTHING — an item not yet
     * ingested must resolve again once it arrives, and only the positive
     * answer memoizes from then on.
     */
    public function testNullTrackLookupIsNotMemoized(): void
    {
        $this->stubConnectedSession();

        $resolves = 0;
        $ingested = ['now' => false];
        $resolve = static function (string $_id) use (&$resolves, &$ingested): ?array {
            $resolves++;
            if (!$ingested['now']) {
                return null;
            }

            return ['title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200];
        };

        $scrobbler = $this->buildScrobbler($resolve);
        $start = new PlaybackStarted('s', 'u1', 'm', 'd', 0);

        $scrobbler->onPlaybackStarted($start); // miss → nothing memoized
        $scrobbler->onPlaybackStarted($start); // pays the resolver AGAIN
        $this->assertSame(2, $resolves, 'a null resolve is never memoized');

        $ingested['now'] = true;
        $scrobbler->onPlaybackStarted($start); // resolves once (ingested)...
        $scrobbler->onPlaybackStarted($start); // ...and the positive answer memoizes
        $this->assertSame(3, $resolves, 'the positive resolve is reused after ingestion');
    }

    /**
     * 022: the track memo is bounded at MAX_TRACK_CACHE and LRU-touched —
     * a hit moves its row to the young end, so eviction drops the
     * least-recently-resolved item, not the most-recently-played one.
     */
    public function testTrackMemoIsBoundedWithLruTouch(): void
    {
        $this->stubConnectedSession();

        /** @var array<string, int> $resolves */
        $resolves = [];
        $resolve = static function (string $id) use (&$resolves): array {
            $resolves[$id] = ($resolves[$id] ?? 0) + 1;

            return ['title' => $id, 'artist' => 'Artist', 'album' => null, 'duration_seconds' => 200];
        };

        $scrobbler = $this->buildScrobbler($resolve);
        $cap = LastfmScrobbler::MAX_TRACK_CACHE;

        for ($n = 1; $n <= $cap; $n++) { // fill: i1 is the oldest row
            $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'i' . $n, 'd', 0));
        }
        $this->assertCount($cap, $resolves, 'the fill paid exactly one resolve per item');

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'i1', 'd', 0)); // touch → young end
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'i' . ($cap + 1), 'd', 0)); // overflow

        $before = $resolves;
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'i1', 'd', 0)); // survived (was touched)
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'i2', 'd', 0)); // evicted (true LRU head)
        $this->assertSame($before['i1'], $resolves['i1'], 'the touched row survived eviction');
        $this->assertSame(($before['i2'] ?? 0) + 1, $resolves['i2'], 'the least-recently-used row was evicted');
    }

    /**
     * Seam factory for the S-lastfm-04b tests: records every submission,
     * exposes the completion hooks, and accepts only the named methods
     * (anything else declines so the handler falls back to inline dispatch
     * with the unconstrained api mock answering it).
     *
     * @param array<int, array<string, mixed>> $submissions
     * @param array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes
     *
     * @return (callable(array, callable): bool)
     */
    private function deferredSeam(array &$submissions, array &$completes, string ...$accept): callable
    {
        return static function (array $submission, callable $complete) use (&$submissions, &$completes, $accept): bool {
            $submissions[] = $submission;

            if (!in_array($submission['method'], $accept, true)) {
                return false;
            }

            $completes[] = $complete;

            return true;
        };
    }

    /**
     * @param array<int, array<string, mixed>> $submissions
     *
     * @return array<int, array<string, mixed>>
     */
    private function scrobbleOnly(array $submissions): array
    {
        return array_values(array_filter(
            $submissions,
            static fn (array $s): bool => $s['method'] === 'scrobble',
        ));
    }

    /** phlix-lastfm-004 leg 1: an accepted submission means ZERO inline dispatch on the request. */
    public function testDeferredAcceptedHandlerReturnsWithoutAwaitingVerdict(): void
    {
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('scrobble');
        $this->api->expects(self::never())->method('updateNowPlaying');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            null,
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'scrobble', 'now-playing'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertCount(2, $submissions);
        $this->assertSame('now-playing', $submissions[0]['method']);
        $this->assertSame('scrobble', $submissions[1]['method']);
        $this->assertSame('SK', $submissions[1]['session_key']);
        $this->assertSame('Song', $submissions[1]['track']);
        $this->assertSame('Artist', $submissions[1]['artist']);
        $this->assertIsInt($submissions[1]['timestamp']);
        $this->assertCount(2, $completes);
    }

    /** Durable: deferred success settles onto the claim row like an inline verdict. */
    public function testDeferredCompletionSuccessMarksDurableClaim(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::never())->method('scrobble');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            null,
            null,
            $store,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $this->assertSame('submitting', $store->readClaimState('s', 'm'));

        ($completes[0])(null, LastfmOutcome::success());
        $this->assertSame('done', $store->readClaimState('s', 'm'));

        // Repeat stop after the verdict: hoisted durable skip, no re-dispatch.
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $this->assertCount(1, $this->scrobbleOnly($submissions));
    }

    /** Durable: a deferred transient queues exactly like the inline table, attempts=1. */
    public function testDeferredCompletionTransientQueuesDurable(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->warningCollector($warnings),
            null,
            $store,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        ($completes[0])(null, LastfmOutcome::failure(8, 'Operation failed', true, 30));

        $this->assertSame('queued', $store->readClaimState('s', 'm'));
        $this->assertSame(1, $store->claims['s|m']['attempts']);
        $this->assertGreaterThanOrEqual(time() + 29, $store->claims['s|m']['not_before_at']);
        $this->assertContains('Last.fm scrobble queued for retry', array_column($warnings, 'message'));

        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        $this->assertCount(1, $this->scrobbleOnly($submissions));
    }

    /** Durable: the deferred invalid-session arm purges through the snapshot key. */
    public function testDeferredCompletionInvalidSessionPurgesSnapshot(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->sessions->expects(self::once())->method('delete')->with('u1', 'SK');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            null,
            null,
            $store,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));
        ($completes[0])(null, LastfmOutcome::failure(9, 'Invalid session key - Please re-authenticate'));
    }

    /** Durable: the transport-error arm releases the claim and NEVER rethrows into a handler that already returned. */
    public function testDeferredTransportErrorReleasesClaim(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::never())->method('scrobble');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->warningCollector($warnings),
            null,
            $store,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        ($completes[0])(new \RuntimeException('boom'), null);

        $this->assertNull($store->readClaimState('s', 'm'));
        $this->assertArrayNotHasKey('s|m', $store->claims);
        $this->assertContains('Last.fm deferred scrobble transport failed', array_column($warnings, 'message'));
    }

    /** In-process: a repeat stop while a deferred submission is in flight rides the marker (zero re-dispatch). */
    public function testInFlightDeferredMarkerSuppressesRepeatStop(): void
    {
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $debugs */
        $debugs = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->debugCollector($debugs),
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop);
        $scrobbler->onPlaybackStopped($stop);

        $this->assertCount(1, $this->scrobbleOnly($submissions));
        $this->assertContains('Last.fm scrobble skipped: deferred submission awaits its verdict', array_column($debugs, 'message'));

        ($completes[0])(null, LastfmOutcome::success());

        // After the success verdict the pair is marked; a third stop skips
        // through the already-scrobbled arm, never re-dispatching.
        $scrobbler->onPlaybackStopped($stop);
        $this->assertCount(1, $this->scrobbleOnly($submissions));
        $this->assertContains('Last.fm scrobble skipped: pair already scrobbled', array_column($debugs, 'message'));
    }

    /** In-process: a deferred transient feeds the same queue marker the inline table uses. */
    public function testDeferredInProcessTransientQueuesWithMarker(): void
    {
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->warningCollector($warnings),
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStopped($stop);
        ($completes[0])(null, LastfmOutcome::failure(8, 'Operation failed', true, 30));

        $queued = array_values(array_filter(
            $warnings,
            static fn (array $w): bool => $w['message'] === 'Last.fm scrobble queued for retry',
        ));
        $this->assertCount(1, $queued);
        $this->assertSame(1, $queued[0]['context']['queue_size']);

        // queuedPairs now suppresses the repeat stop; the in-flight marker
        // was cleared by the settled verdict.
        $scrobbler->onPlaybackStopped($stop);
        $this->assertCount(1, $this->scrobbleOnly($submissions));
    }

    /** Supersede law: a new start drops the marker; the stale verdict is discarded, not remembered. */
    public function testSupersededDeferredVerdictIsDiscarded(): void
    {
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $debugs */
        $debugs = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->debugCollector($debugs),
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped($stop);

        // A fresh listen re-arms before the first verdict lands.
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped($stop);
        $this->assertCount(2, $this->scrobbleOnly($submissions));

        ($completes[0])(null, LastfmOutcome::success());
        $this->assertContains(
            'Last.fm deferred scrobble verdict discarded: submission superseded',
            array_column($debugs, 'message'),
        );

        // The stale success must NOT have entered dedupe memory: the second
        // submission is still live and settles normally.
        ($completes[1])(null, LastfmOutcome::success());
        $scrobbler->onPlaybackStopped($stop);
        $this->assertCount(2, $this->scrobbleOnly($submissions));
    }

    /**
     * S-lastfm-017 (lastfm-036 supersession leg): every now-playing
     * submission advances the NOW_PLAYING generation BEFORE the hand-off, so
     * the token the seam captures for the newer status is the fresh one and an
     * older enqueued status is stale against it. The lifecycle stream must NOT
     * move here — a start is not a teardown.
     */
    public function testNowPlayingSubmissionBumpsTheSupersessionGeneration(): void
    {
        $this->stubConnectedSession();

        $gen = new \Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration();
        $before = $gen->capture(\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration::NOW_PLAYING);
        $lifecycleBefore = $gen->capture(\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration::LIFECYCLE);

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            null,
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'now-playing'),
            $gen,
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));

        self::assertCount(1, $submissions);
        self::assertTrue(
            $gen->isStale(\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration::NOW_PLAYING, $before),
            'the status queued before this start must be superseded',
        );
        self::assertFalse(
            $gen->isStale(\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration::LIFECYCLE, $lifecycleBefore),
            'a start is not a teardown — the lifecycle stream rides untouched',
        );

        // The token the seam captured at hand-off (after the bump) is current,
        // so the newest status can never be dropped by its own submission.
        $current = $gen->capture(\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration::NOW_PLAYING);
        self::assertFalse($gen->isStale(\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration::NOW_PLAYING, $current));
    }

    /**
     * S-lastfm-017: a deferred scrobble whose generation token dropped it
     * BEFORE dispatch settles like a declined spawn, never like a transport
     * failure — claim released (the pair re-admits), NO breaker credit, and a
     * debug line rather than a warning.
     */
    public function testDroppedDeferredScrobbleReleasesClaimWithoutBreakerCredit(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('scrobble');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $debugs */
        $debugs = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->dualCollector($warnings, $debugs),
            null,
            $store,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        self::assertSame('submitting', $store->readClaimState('s', 'm'), 'the accepted hand-off leaves the row claimed');

        ($completes[0])(new \Phlix\Plugins\Scrobbler\Lastfm\AsyncTaskDropped('scrobble', 'lifecycle'), null);

        self::assertNull($store->readClaimState('s', 'm'), 'a drop returns the row to the queue, not to a dead claim');
        self::assertSame([], $warnings, 'a deliberate drop is not a transport failure — no warning arm');
        self::assertContains(
            'Last.fm deferred scrobble dropped by generation before dispatch',
            array_column($debugs, 'message'),
        );
        self::assertSame(
            0,
            (new \ReflectionProperty(LastfmScrobbler::class, 'consecutiveTransientFailures'))->getValue($scrobbler),
            'a drop earns no breaker credit',
        );
    }

    /**
     * S-lastfm-017, in-process arm: the drop clears the in-flight marker, so
     * the very next stop re-admits the pair — a dropped listen is not lost the
     * way a false "already scrobbled" verdict would lose it.
     */
    public function testDroppedDeferredScrobbleClearsTheInFlightMarker(): void
    {
        $this->stubConnectedSession();

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            null,
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'scrobble'),
        );

        $stop = new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true);
        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped($stop);
        self::assertCount(1, $this->scrobbleOnly($submissions));

        // A repeat stop while in flight rides the marker.
        $scrobbler->onPlaybackStopped($stop);
        self::assertCount(1, $this->scrobbleOnly($submissions));

        ($completes[0])(new \Phlix\Plugins\Scrobbler\Lastfm\AsyncTaskDropped('scrobble', 'lifecycle'), null);

        // After the drop the pair re-admits: nothing was posted, so the listen
        // is still owed.
        $scrobbler->onPlaybackStopped($stop);
        self::assertCount(2, $this->scrobbleOnly($submissions));
    }

    /**
     * S-lastfm-017, now-playing arm: a dropped status is not a failed update —
     * no warning line, and above all no session purge (nothing reached
     * Last.fm, so nothing could have answered invalid-session).
     */
    public function testDroppedDeferredNowPlayingWarnsNothingAndPurgesNothing(): void
    {
        $this->stubConnectedSession();
        $this->sessions->expects(self::never())->method('delete');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $debugs */
        $debugs = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->dualCollector($warnings, $debugs),
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'now-playing'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));

        ($completes[0])(new \Phlix\Plugins\Scrobbler\Lastfm\AsyncTaskDropped('now-playing', 'now-playing'), null);

        self::assertSame([], $warnings);
        self::assertContains(
            'Last.fm now-playing deferred submission dropped by generation',
            array_column($debugs, 'message'),
        );
    }

    /** Seam decline is a scheduling fact, not a failure: silent fallback to inline dispatch. */
    public function testSeamDeclineFallsBackToInlineDispatch(): void
    {
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::once())
            ->method('scrobble')
            ->with('SK', 'Song', 'Artist', null, self::isInt())
            ->willReturn(LastfmOutcome::success());

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $declines */
        $declines = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        // Accepts nothing — every method declines.
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->warningCollector($warnings),
            null,
            null,
            $this->deferredSeam($submissions, $declines, 'no-such-method'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertCount(2, $submissions);
        $this->assertSame([], $warnings);
    }

    /** A throwing seam warns once and keeps the submission (inline), never drops it. */
    public function testThrowingSeamWarnsAndFallsBackInline(): void
    {
        $this->stubConnectedSession();
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
        $this->api->expects(self::once())->method('scrobble')->willReturn(LastfmOutcome::success());

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $seam = static function (array $submission, callable $complete): bool {
            if ($submission['method'] === 'scrobble') {
                throw new \RuntimeException('seam exploded');
            }

            return false;
        };
        $scrobbler = $this->buildScrobbler($this->track(200), $this->warningCollector($warnings), null, null, $seam);

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(101), true));

        $this->assertContains(
            'Last.fm deferred dispatch seam failed — submitting inline instead',
            array_column($warnings, 'message'),
        );
    }

    /** Now-playing: accepted submission awaits its verdict off-path; a stale-session completion purges. */
    public function testNowPlayingDeferredCompletionPurgesStaleSession(): void
    {
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('updateNowPlaying');
        $this->sessions->expects(self::once())->method('delete')->with('u1', 'SK');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            null,
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'now-playing'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));

        $this->assertCount(1, $submissions);
        $this->assertNull($submissions[0]['timestamp']);

        ($completes[0])(null, LastfmOutcome::failure(17, 'Invalid session'));
    }

    /** Now-playing transport error: warning only — ephemeral, never retried, no breaker credit. */
    public function testNowPlayingDeferredTransportErrorWarnsEphemeral(): void
    {
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('updateNowPlaying');

        /** @var array<int, array<string, mixed>> $submissions */
        $submissions = [];
        /** @var array<int, callable(?\Throwable, ?LastfmOutcome): void> $completes */
        $completes = [];
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            $this->warningCollector($warnings),
            null,
            null,
            $this->deferredSeam($submissions, $completes, 'now-playing'),
        );

        $scrobbler->onPlaybackStarted(new PlaybackStarted('s', 'u1', 'm', 'd', 0));
        ($completes[0])(new \RuntimeException('boom'), null);

        $this->assertContains('Last.fm now-playing deferred transport failed', array_column($warnings, 'message'));

        // No session purge and no scrobble-path queueing from a now-playing error.
        $this->sessions->expects(self::never())->method('delete');
        $this->assertNotContains(
            'Last.fm scrobble queued for retry',
            array_column($warnings, 'message'),
        );
    }

    /**
     * phlix-lastfm-016, the signing leg: a corrupt/overlong `session_key`
     * column value that reaches the durable drain is stopped at the store's
     * session-field boundary, so the ONLY signer in the replay path —
     * LastfmApi::scrobble() — is never called with it. Driven through the
     * real MySQL store over a recording connection: the in-memory fake
     * hands back whatever it was given, so it cannot convict this road.
     */
    public function testDurableDrainNeverSignsAnOverlongColumnKey(): void
    {
        $this->stubConnectedSession();
        $this->api->expects(self::never())->method('scrobble');

        $overCap = str_repeat('k', LastfmApi::MAX_SESSION_FIELD_BYTES + 1);
        $db = new class ($overCap) extends Connection {
            /** @var list<array{0: string, 1: list<mixed>}> */
            public array $statements = [];

            public function __construct(private readonly string $storedKey)
            {
                // Deliberately skip the parent ctor: no PDO handle is ever
                // opened; this recorder only observes the store's statements.
            }

            public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
            {
                $sql = (string) $query;
                $this->statements[] = [$sql, is_array($params) ? $params : []];
                if (!str_contains($sql, 'SELECT')) {
                    // vendor workerman/mysql answers a write with the
                    // affected-row COUNT, and the drain's ownership flip
                    // (phlix-lastfm-009) reads that count as its verdict.
                    // The premise here is the ordinary road — one due row,
                    // found and claimed by this worker — so every write
                    // reports the one row it changed.
                    return 1;
                }

                return [[
                    'session_id'         => 's-corrupt',
                    'media_item_id'      => 'm-corrupt',
                    'user_id'            => 'u1',
                    'session_key'        => $this->storedKey,
                    'track'              => 'Never Signed',
                    'artist'             => 'Artist',
                    'album'              => null,
                    'scrobble_timestamp' => 1765000000,
                    'attempts'           => 1,
                    'not_before_at'      => 0,
                ]];
            }
        };

        $scrobbler = $this->buildScrobbler(
            $this->track(200),
            null,
            null,
            new LastfmMysqlPlaybackStateStore($db),
        );
        $scrobbler->onPlaybackStopped(new PlaybackStopped('s', 'u1', 'm', 'd', PlaybackTicks::fromSeconds(10), true));

        $terminal = array_values(array_filter(
            $db->statements,
            static fn (array $call): bool => str_contains($call[0], 'SET state = :state') && ($call[1]['state'] ?? null) === 'terminal',
        ));
        $this->assertCount(1, $terminal, 'the refused row took its terminal verdict at the store, once');
        $this->assertSame(['s-corrupt', 'm-corrupt'], [$terminal[0][1]['session_id'] ?? null, $terminal[0][1]['media_item_id'] ?? null]);
    }

    /**
     * phlix-lastfm-024 pin 1: the fake drains in the PRODUCTION order.
     * The MySQL candidate read is `ORDER BY not_before_at ASC` — the row
     * whose backoff matured first goes first, whatever its attempt count
     * says. The fake used to usort by `attempts`, which inverted that: a
     * green unit run here pinned a queue order no shipped store has ever
     * had. The seed is built so the two orders disagree — the row that
     * matured first is the one with MORE attempts, so an attempts-sort
     * would hand out 'late' ahead of 'early' and convict this pin red.
     */
    public function testFakeDrainsByMaturityNotAttemptCount(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims = [
            's|late' => self::claimRow('queued', 'u1', 'SK', 'Late', 'Artist', 1, time() - 60),
            's|early' => self::claimRow('queued', 'u1', 'SK', 'Early', 'Artist', 5, time() - 120),
        ];

        $due = $store->dueClaims(10);

        $this->assertSame(
            ['early', 'late'],
            array_column($due, 'media_item_id'),
            'the drain order is not_before_at ASC like the shipped store — attempt count is not an ORDER BY column',
        );
        $this->assertArrayNotHasKey('not_before_at', $due[0], 'the maturity rides the drain\'s ORDER BY, not the returned tuple (phlix-lastfm-014)');
    }

    /**
     * phlix-lastfm-024 pin 2: the fake enforces the TTL. Every
     * production read carries the shared cutoff
     * (`updated_at >= DATE_SUB(NOW(), INTERVAL CLAIM_TTL_SECONDS SECOND)`),
     * so a row the TTL aged out is invisible to the drain and to the
     * depth gauge alike. The fake used to deny the wall clock any part in
     * its reads and hand expired rows out as pending work — the
     * inverse of the shipped contract. The row STAYS in the array:
     * production TTL law is read-invisibility, and the bounding sweep is
     * a separate throttled leg (phlix-lastfm-010), not the drain.
     */
    public function testFakeHidesClaimsTheTtlAgedOut(): void
    {
        $store = new InMemoryPlaybackStateStore();
        $store->claims = [
            's|aged' => self::claimRow('queued', 'u1', 'SK', 'Aged', 'Artist', 1, 0),
        ];
        $store->claims['s|aged']['updated_at'] = time() - LastfmPlaybackStateStore::CLAIM_TTL_SECONDS - 60;

        $this->assertSame([], $store->dueClaims(10), 'a claim past the TTL is not due work — the drain must not hand it out');
        $this->assertSame(0, $store->queuedClaimCount(), 'and the depth gauge must not count it either: one predicate, two readers (phlix-lastfm-033)');
        $this->assertArrayHasKey('s|aged', $store->claims, 'premise: the row is still THERE — TTL law is read-invisibility, not the sweep\'s delete');
    }

    /** @return callable(string): ?array<string, mixed> */
    private function track(int $duration): callable
    {
        return static fn (string $_id): array => [
            'title' => 'Song', 'artist' => 'Artist', 'album' => null, 'duration_seconds' => $duration,
        ];
    }

    private function stubConnectedSession(): void
    {
        $this->sessions->method('findByUserId')->willReturn([
            'user_id' => 'u1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00',
        ]);
        $this->api->method('updateNowPlaying')->willReturn(LastfmOutcome::success());
    }

    /** @return array<string, mixed> */
    private static function claimRow(
        string $state,
        string $userId = 'u1',
        string $sessionKey = 'SK',
        string $track = 'Song',
        string $artist = 'Artist',
        int $attempts = 0,
        int $notBeforeAt = 0,
    ): array {
        return [
            'state' => $state,
            'user_id' => $userId,
            'session_key' => $sessionKey,
            'track' => $track,
            'artist' => $artist,
            'album' => null,
            'timestamp' => time() - 300,
            'attempts' => $attempts,
            'not_before_at' => $notBeforeAt,
            // Fresh by default: the stale-`submitting` reclaim window
            // (phlix-lastfm-020) ages on this column, and a seeded row is
            // a live claim unless a scenario backdates it.
            'updated_at' => time(),
        ];
    }
}

/**
 * Array-backed {@see LastfmPlaybackStateStore} for unit venues: same
 * INSERT-IGNORE claim semantics as the MySQL store AND the same due
 * contract (phlix-lastfm-024): maturity (`not_before_at`), the shared
 * TTL cutoff that ages a row out of every read, the `queued`-plus-
 * stale-`submitting` due set, and the `not_before_at ASC` drain order.
 * The fake used to sort by attempt count and to ignore the TTL outright,
 * which pinned the inverse of the shipped durable contract in the venue
 * CI actually runs; the wall clock is part of what it mirrors now, and
 * the two pins at the end of the scrobbler class convict that mirror.
 */
final class InMemoryPlaybackStateStore implements LastfmPlaybackStateStore
{
    /** @var array<string, array{start_ticks:int, started_at:int, user_id:string}> */
    public array $starts = [];

    /** @var array<string, array<string, mixed>> */
    public array $claims = [];

    /** Race-mode knob: claimPair loses the INSERT IGNORE without leaving a row. */
    public bool $forceClaimLoss = false;

    /** Sick-store knob: deleteClaimsForUser throws instead of wiping. */
    public bool $failClaimWipe = false;

    /** Symmetry knob (phlix-lastfm-020): markDone throws as if the verdict write were lost. */
    public bool $failDoneMark = false;

    /** Symmetry knob (phlix-lastfm-020): markTerminal throws as if the verdict write were lost. */
    public bool $failTerminalMark = false;

    public function recordStart(string $sessionId, string $mediaItemId, string $userId, int $startTicks, int $startedAt): void
    {
        $key = $sessionId . '|' . $mediaItemId;
        unset($this->claims[$key]);
        $this->starts[$key] = ['start_ticks' => $startTicks, 'started_at' => $startedAt, 'user_id' => $userId];
    }

    public function lookupStart(string $sessionId, string $mediaItemId): ?array
    {
        $row = $this->starts[$sessionId . '|' . $mediaItemId] ?? null;
        if ($row === null) {
            return null;
        }
        return ['start_ticks' => (int) $row['start_ticks'], 'started_at' => (int) $row['started_at']];
    }

    public function claimPair(
        string $sessionId,
        string $mediaItemId,
        string $userId,
        string $sessionKey,
        string $track,
        string $artist,
        ?string $album,
        int $timestamp,
    ): bool {
        $key = $sessionId . '|' . $mediaItemId;
        if ($this->forceClaimLoss) {
            return false;
        }
        if (isset($this->claims[$key])) {
            return false;
        }
        $this->claims[$key] = [
            'state' => 'submitting',
            'user_id' => $userId,
            'session_key' => $sessionKey,
            'track' => $track,
            'artist' => $artist,
            'album' => $album,
            'timestamp' => $timestamp,
            'attempts' => 0,
            'not_before_at' => 0,
            'updated_at' => time(),
        ];
        return true;
    }

    public function readClaimState(string $sessionId, string $mediaItemId): ?string
    {
        $state = $this->claims[$sessionId . '|' . $mediaItemId]['state'] ?? null;
        return is_string($state) ? $state : null;
    }

    public function markQueued(string $sessionId, string $mediaItemId, int $attempts, int $notBeforeIn): void
    {
        $key = $sessionId . '|' . $mediaItemId;
        // Predicated like the MySQL store (phlix-lastfm-009): only a claim
        // this worker holds goes back to the queue, so a late verdict on a
        // settled pair is a no-op rather than an inversion.
        if (($this->claims[$key]['state'] ?? null) !== 'submitting') {
            return;
        }
        $this->claims[$key]['state'] = 'queued';
        $this->claims[$key]['attempts'] = $attempts;
        // The maturity is a DELAY stamped by the STORE, not an epoch handed
        // in by the caller (phlix-lastfm-014): the MySQL write composes
        // `UNIX_TIMESTAMP() + :not_before_in`, so this venue's clock — which
        // the due test below reads too — does the addition. Every state
        // write refreshes `updated_at` exactly like the MySQL column's
        // ON UPDATE CURRENT_TIMESTAMP, which is what makes the
        // stale-`submitting` crash window age from the LAST write
        // (phlix-lastfm-020).
        $this->claims[$key]['not_before_at'] = time() + max(0, $notBeforeIn);
        $this->claims[$key]['updated_at'] = time();
    }

    public function markDone(string $sessionId, string $mediaItemId): void
    {
        if ($this->failDoneMark) {
            throw new \RuntimeException('done-mark is down');
        }
        $this->setState($sessionId, $mediaItemId, 'done');
    }

    public function markTerminal(string $sessionId, string $mediaItemId): void
    {
        if ($this->failTerminalMark) {
            throw new \RuntimeException('terminal-mark is down');
        }
        $this->setState($sessionId, $mediaItemId, 'terminal');
    }

    public function releaseClaim(string $sessionId, string $mediaItemId): void
    {
        unset($this->claims[$sessionId . '|' . $mediaItemId]);
    }

    public function dueClaims(int $limit): array
    {
        $rows = [];
        foreach ($this->claims as $key => $claim) {
            if ($claim['not_before_at'] > time()) {
                continue;
            }
            // The shared TTL cutoff, mirrored (phlix-lastfm-024): the
            // MySQL drain carries `updated_at >= DATE_SUB(NOW(), INTERVAL
            // CLAIM_TTL_SECONDS SECOND)`, so a row the TTL made stale is
            // invisible to every read — this venue must not hand out work
            // production would never dispatch.
            if ((int) ($claim['updated_at'] ?? time()) < time() - LastfmPlaybackStateStore::CLAIM_TTL_SECONDS) {
                continue;
            }
            // Mirror of the production due set (phlix-lastfm-020): `queued`
            // PLUS a `submitting` row past the declared crash window — a
            // claim whose worker is gone. A fresh `submitting` row is a
            // live claim and stays invisible.
            $stale = ($claim['state'] ?? '') === 'submitting'
                && (int) ($claim['updated_at'] ?? time()) < time() - LastfmPlaybackStateStore::STALE_SUBMITTING_SECONDS;
            if (($claim['state'] ?? '') !== 'queued' && !$stale) {
                continue;
            }
            [$sessionId, $mediaItemId] = explode('|', $key, 2);
            $rows[] = [
                'session_id' => $sessionId,
                'media_item_id' => $mediaItemId,
                'user_id' => $claim['user_id'],
                'session_key' => $claim['session_key'],
                'track' => $claim['track'],
                'artist' => $claim['artist'],
                'album' => $claim['album'],
                'timestamp' => $claim['timestamp'],
                'attempts' => $claim['attempts'],
                // Carried for the ORDER BY below only; stripped before the
                // rows leave, exactly like the MySQL drain keeps
                // `not_before_at` out of the returned tuple.
                'not_before_at' => (int) $claim['not_before_at'],
            ];
        }
        // The production queue order (phlix-lastfm-024): the candidate read
        // is `ORDER BY not_before_at ASC` — the row whose backoff matures
        // FIRST drains first. The usort this replaces ordered by attempt
        // count, which is not a column in any production ORDER BY: a
        // green unit run here pinned the inverse of the shipped contract.
        // `not_before_at` is the ONLY key, matching the shipped ORDER BY
        // exactly; PHP 8's usort is stable, so rows that matured together
        // keep insertion order rather than taking an invented tiebreak.
        usort($rows, static fn (array $a, array $b): int => $a['not_before_at'] <=> $b['not_before_at']);
        $rows = array_slice($rows, 0, $limit);
        foreach ($rows as $index => $job) {
            unset($rows[$index]['not_before_at']);
        }
        // Flip-and-fetch, exactly like the MySQL store (phlix-lastfm-009):
        // what this method returns it has taken ownership of, so a verdict
        // written after the flip lands on a claim nobody else can touch.
        // The flip refreshes `updated_at` (the MySQL column's
        // ON UPDATE CURRENT_TIMESTAMP, phlix-lastfm-020), which is what
        // puts a reclaimed stale row back under a live claim's protection.
        foreach ($rows as $job) {
            $this->claims[$job['session_id'] . '|' . $job['media_item_id']]['state'] = 'submitting';
            $this->claims[$job['session_id'] . '|' . $job['media_item_id']]['updated_at'] = time();
        }

        return $rows;
    }

    public function deleteClaimsForUser(string $userId): void
    {
        if ($this->failClaimWipe) {
            throw new \RuntimeException('durable claims wipe is down');
        }
        foreach ($this->claims as $key => $claim) {
            if ($claim['user_id'] === $userId) {
                unset($this->claims[$key]);
            }
        }
    }

    public function queuedClaimCount(): int
    {
        // Mirrors the production due predicate (phlix-lastfm-033/-020):
        // the gauge counts what the drain could actually hand out —
        // matured `queued` rows plus stale-`submitting` reclaim rows,
        // never an immature backoff or a live claim. The TTL cutoff rides
        // along too (phlix-lastfm-024): the MySQL COUNT carries the same
        // `updated_at >=` shared-cutoff leg as the drain, so a row the
        // TTL made invisible is not pending work here either.
        $n = 0;
        foreach ($this->claims as $claim) {
            if ($claim['not_before_at'] > time()) {
                continue;
            }
            if ((int) ($claim['updated_at'] ?? time()) < time() - LastfmPlaybackStateStore::CLAIM_TTL_SECONDS) {
                continue;
            }
            $stale = ($claim['state'] ?? '') === 'submitting'
                && (int) ($claim['updated_at'] ?? time()) < time() - LastfmPlaybackStateStore::STALE_SUBMITTING_SECONDS;
            if (($claim['state'] ?? '') === 'queued' || $stale) {
                $n++;
            }
        }
        return $n;
    }

    /** Test convenience: attempts recorded on a stored claim. */
    public function calls(string $pairKey): ?int
    {
        $attempts = $this->claims[$pairKey]['attempts'] ?? null;
        return is_int($attempts) ? $attempts : null;
    }

    private function setState(string $sessionId, string $mediaItemId, string $state): void
    {
        $key = $sessionId . '|' . $mediaItemId;
        // Verdicts land on a claim the writer owns (phlix-lastfm-009): a
        // pair already settled is left at its first verdict, so a late
        // answer cannot invert it.
        if (($this->claims[$key]['state'] ?? null) !== 'submitting') {
            return;
        }
        $this->claims[$key]['state'] = $state;
        $this->claims[$key]['not_before_at'] = 0;
        // Verdict writes age the row afresh, like the MySQL column
        // (phlix-lastfm-020).
        $this->claims[$key]['updated_at'] = time();
    }
}
