<?php

/**
 * Unit::AsyncGenerationTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration;

/**
 * S-lastfm-017 (findings lastfm-018 / lastfm-036): the token primitive behind
 * "an enqueued-but-unfired callback is a no-op after disable or after a
 * superseding start". The two-stream law is the load-bearing part — one
 * shared counter would make every playback start silently cancel the queued
 * scrobbles of the listens before it.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\AsyncGeneration::class)]
final class AsyncGenerationTest extends TestCase
{
    public function testAFreshTokenIsNeverStale(): void
    {
        $gen = new AsyncGeneration();
        $token = $gen->capture(AsyncGeneration::LIFECYCLE);

        self::assertFalse($gen->isStale(AsyncGeneration::LIFECYCLE, $token));
    }

    public function testBumpStalesEveryTokenCapturedBeforeIt(): void
    {
        $gen = new AsyncGeneration();
        $before = $gen->capture(AsyncGeneration::LIFECYCLE);

        $after = $gen->bump(AsyncGeneration::LIFECYCLE);

        self::assertTrue($gen->isStale(AsyncGeneration::LIFECYCLE, $before), 'the teardown must stale what it preceded');
        self::assertFalse($gen->isStale(AsyncGeneration::LIFECYCLE, $after), 'the bump must return the fresh, live value');
        self::assertSame($after, $gen->capture(AsyncGeneration::LIFECYCLE));
    }

    /**
     * The two-stream law: a superseding now-playing must not reach into the
     * scrobble leg's validity, and vice versa.
     */
    public function testTheStreamsAreIndependent(): void
    {
        $gen = new AsyncGeneration();
        $lifecycle = $gen->capture(AsyncGeneration::LIFECYCLE);
        $nowPlaying = $gen->capture(AsyncGeneration::NOW_PLAYING);

        $gen->bump(AsyncGeneration::NOW_PLAYING);

        self::assertFalse($gen->isStale(AsyncGeneration::LIFECYCLE, $lifecycle), 'a newer start must not cancel a queued scrobble of the listen before it');
        self::assertTrue($gen->isStale(AsyncGeneration::NOW_PLAYING, $nowPlaying), 'a newer start must supersede the older status');

        $gen->bump(AsyncGeneration::LIFECYCLE);

        self::assertTrue($gen->isStale(AsyncGeneration::LIFECYCLE, $lifecycle));
        self::assertTrue($gen->isStale(AsyncGeneration::NOW_PLAYING, $nowPlaying), 'a disable drops everything');
    }

    /**
     * Streams start at 1, never 0: 0 stays free as the "no generation wired"
     * marker the call sites use, so a real token can never collide with it.
     */
    public function testStreamValuesNeverCollideWithTheZeroMarker(): void
    {
        $gen = new AsyncGeneration();

        self::assertNotSame(0, $gen->capture(AsyncGeneration::LIFECYCLE));
        self::assertNotSame(0, $gen->capture(AsyncGeneration::NOW_PLAYING));
    }

    /**
     * A stream name nobody has bumped answers 0 and reads as never-stale — the
     * non-destructive direction for a caller that forgot to name itself
     * (dropping a deliverable listen is the worse failure, the same posture
     * the degraded no-coroutine arm documents). Naming a stream and bumping it
     * makes it real, and a 0 token then correctly predates it.
     */
    public function testAnUnbumpedStreamIsNeverStaleAndABumpedOneBecomesReal(): void
    {
        $gen = new AsyncGeneration();

        self::assertSame(0, $gen->capture('nonsense'));
        self::assertFalse($gen->isStale('nonsense', 0), 'an unknown stream cannot stale its own 0');

        self::assertSame(1, $gen->bump('nonsense'));
        self::assertTrue($gen->isStale('nonsense', 0), 'once the stream exists, the absent-generation marker 0 predates it');
        self::assertFalse($gen->isStale('nonsense', $gen->capture('nonsense')));
    }

    public function testBumpsAreMonotonicAcrossManyCycles(): void
    {
        $gen = new AsyncGeneration();
        $seen = [];

        for ($i = 0; $i < 5; $i++) {
            $seen[] = $gen->bump(AsyncGeneration::LIFECYCLE);
        }

        self::assertSame($seen, range(min($seen), min($seen) + 4), 'a disable->enable cycle must never reuse a generation another cycle queued against');
    }
}
