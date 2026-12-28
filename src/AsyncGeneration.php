<?php

/**
 * AsyncGeneration.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

/**
 * Generation tokens that turn an enqueued-but-unfired async submission into
 * a no-op once the listen it describes is dead (S-lastfm-017, findings
 * lastfm-018 / lastfm-036).
 *
 * The fire-and-forget seam ({@see LastfmPlugin::buildDeferredDispatch()})
 * hands a signed submission to the coroutine scheduler and returns. Between
 * that hand-off and the moment the coroutine actually runs, the world can
 * change underneath it — the plugin was disabled, or the user moved on to a
 * newer track. A token captured at enqueue time and re-checked at fire time
 * is what makes those two changes observable to code that no longer has a
 * caller on the stack; without it, a now-playing for a session that stopped
 * minutes ago still reaches Last.fm.
 *
 * Two independent streams, because the two invalidations are different laws
 * and must not shadow each other:
 *
 *  - {@see self::LIFECYCLE} is bumped by the plugin's teardown (disable, and
 *    a defensive re-enable) and gates EVERY leg: nothing this enable queued
 *    may post once the plugin is off. The plugin owns this stream.
 *  - {@see self::NOW_PLAYING} is bumped by the scrobbler each time it
 *    submits a now-playing, so a newer start invalidates the older queued
 *    one — a stale post must not overwrite the newer status on Last.fm. It
 *    gates the now-playing leg ONLY: a start does not supersede a scrobble
 *    of the listen that ended before it, and dropping those would lose real
 *    listens (the durable queue's replay law exists precisely to keep them).
 *    The scrobbler owns this stream.
 *
 * One shared counter for both laws would make every playback start silently
 * cancel the queued scrobbles of the tracks before it; a per-submission
 * object could not be reached by the teardown at all. Hence one object, two
 * named counters.
 *
 * Deliberately unsynchronized: a Workerman worker is single-threaded and the
 * only readers are the plugin and the scrobbler of one enable, so a plain
 * int per stream is the whole mechanism.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.3.0
 */
final class AsyncGeneration
{
    /**
     * Stream bumped by plugin teardown; gates every deferred leg.
     */
    public const LIFECYCLE = 'lifecycle';

    /**
     * Stream bumped by each now-playing submission; gates the now-playing leg.
     */
    public const NOW_PLAYING = 'now-playing';

    /**
     * One counter per stream. Streams start at 1, never 0, so 0 stays free as
     * the "no generation wired" marker at the call sites.
     *
     * @var array<string, int>
     */
    private array $values = [
        self::LIFECYCLE   => 1,
        self::NOW_PLAYING => 1,
    ];

    /**
     * The token a submission carries with it: the stream's value NOW, at
     * enqueue time. A stream name that has never been bumped answers 0 — no
     * live generation — and compares as never-stale while it stays unknown,
     * the non-destructive direction for a caller that forgot to name its
     * stream (the sanctioned names are the two constants above). The first
     * bump makes the stream real, and a 0 token then correctly reads as
     * predating it.
     */
    public function capture(string $stream): int
    {
        return $this->values[$stream] ?? 0;
    }

    /**
     * Invalidate everything captured under this stream's earlier tokens and
     * return the fresh value.
     */
    public function bump(string $stream): int
    {
        return $this->values[$stream] = ($this->values[$stream] ?? 0) + 1;
    }

    /**
     * Whether a captured token predates the stream's current generation —
     * i.e. whether the submission carrying it must not fire.
     */
    public function isStale(string $stream, int $token): bool
    {
        return $token !== ($this->values[$stream] ?? 0);
    }
}
