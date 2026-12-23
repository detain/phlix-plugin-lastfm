<?php

/**
 * LastfmPlaybackStateStore.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

/**
 * Durable playback/scrobble state shared by every worker.
 *
 * The scrobbler's in-process maps (start offsets, dedupe flags, retry
 * queue) are per-worker by construction: with the host's ~14-worker
 * fan-out a start recorded on worker A is invisible to a stop landing
 * on worker B. This store is the cross-worker truth for exactly the
 * three facts that must survive the worker boundary:
 *
 *  - where a (session, item) pair STARTED (resume offset), so a stop
 *    measures watched time instead of falling back to the full playhead;
 *  - whether a pair's scrobble was already claimed/accepted/rejected,
 *    atomically (INSERT IGNORE-style) so two workers never submit the
 *    same pair concurrently, and the verdict survives a restart;
 *  - the submit tuple of a transiently-failed scrobble, so ANY worker's
 *    next event can replay it (a queue stranded on a dead worker is
 *    replaced by a durable row).
 *
 * Rows carry a time-to-live instead of needing a sweeper: every read
 * ignores rows older than {@see self::CLAIM_TTL_SECONDS} and writes
 * opportunistically delete expired rows — throttled per worker to at
 * most one sweep per {@see LastfmMysqlPlaybackStateStore::SWEEP_THROTTLE_SECONDS}
 * window by the MySQL implementation — so tables stay bounded
 * without a cron. Expired simply means "unknown" again — the scrobbler
 * re-applies its conservative fallback (measure from zero is never
 * assumed; an unknown start that would inflate the verdict is refused).
 */
interface LastfmPlaybackStateStore
{
    /**
     * Age after which durable state rows are ignored and swept. A full
     * playback session is minutes; a day is orders of magnitude of
     * safety margin while keeping the tables small.
     */
    public const CLAIM_TTL_SECONDS = 86400;

    /**
     * Upsert the durable resume offset for a pair and release any prior
     * claim — a new start is authoritative (mirrors the in-process
     * rule that {@see PlaybackStarted} clears the dedupe flag). Also
     * attempts the opportunistic TTL sweep (the MySQL store issues it at
     * most once per worker per throttle window, phlix-lastfm-010).
     */
    public function recordStart(string $sessionId, string $mediaItemId, string $userId, int $startTicks, int $startedAt): void;

    /**
     * The durable start row for a pair, or null when none is known.
     *
     * @return array{start_ticks:int, started_at:int}|null
     */
    public function lookupStart(string $sessionId, string $mediaItemId): ?array;

    /**
     * Atomically take ownership of a pair's scrobble submission.
     *
     * Backed by INSERT IGNORE on the pair primary key: exactly one
     * caller among all concurrent workers observes `true`. The submit
     * tuple is stored with the claim so a later crash cannot lose it
     * and any worker's drain can replay the SAME timestamp (Last.fm's
     * own dedupe makes replay idempotent).
     *
     * @param string|null $album Album name, or null when the item has none.
     *
     * @return bool True when this caller won the claim; false when a row
     *               already exists (another worker owns the submission).
     */
    public function claimPair(string $sessionId, string $mediaItemId, string $userId, string $sessionKey, string $track, string $artist, ?string $album, int $timestamp): bool;

    /**
     * The pair's current claim verdict, or null when no live claim exists.
     *
     * @return string|null One of 'submitting', 'queued', 'done', 'terminal' (see the implementing store for the literals).
     */
    public function readClaimState(string $sessionId, string $mediaItemId): ?string;

    /**
     * Move a claim this worker holds into the durable retry set with the
     * next eligible moment (epoch seconds) and the attempt count spent so
     * far.
     *
     * The write is predicated on the `submitting` state: a pair that
     * already settled carries someone else's verdict and is left alone
     * (phlix-lastfm-009), so a late answer can never re-open a `done`.
     */
    public function markQueued(string $sessionId, string $mediaItemId, int $attempts, int $notBeforeAt): void;

    /**
     * Mark the pair's scrobble accepted — the cross-worker dedupe verdict.
     *
     * Written only onto a claim the caller owns (`submitting`), so the
     * first settled verdict is the last word (phlix-lastfm-009).
     */
    public function markDone(string $sessionId, string $mediaItemId): void;

    /**
     * Mark the pair's scrobble terminally rejected (or exhausted after
     * retries) — repeats must not re-dispatch a doomed track, but the
     * verdict ages out via the TTL so a genuinely changed situation
     * (fixed metadata, new session) can scrobble later.
     *
     * Predicated on `submitting` like every other verdict
     * (phlix-lastfm-009).
     */
    public function markTerminal(string $sessionId, string $mediaItemId): void;

    /**
     * Release a pair's claim when the submission did not complete (the API
     * call itself threw): the pair must be re-admittable at the next stop
     * event instead of waiting out the TTL.
     */
    public function releaseClaim(string $sessionId, string $mediaItemId): void;

    /**
     * Due queued submissions, oldest first, capped — CLAIMED, not merely
     * read.
     *
     * An implementation must hand back only rows this call took ownership
     * of (the MySQL store flips `queued`→`submitting` per row and keeps the
     * ones whose UPDATE affected a row, phlix-lastfm-009): a drain that
     * dispatches what a plain SELECT returned lets two workers sign the
     * same listen. Rows the implementation declines to use come back to
     * `queued` with the maturity they were found at, so a strand stays
     * re-claimable.
     *
     * @return list<array{session_id:string, media_item_id:string, user_id:string, session_key:string, track:string, artist:string, album:?string, timestamp:int, attempts:int}>
     */
    public function dueClaims(int $limit): array;

    /**
     * Drop ALL durable claims for a user — called when their session is
     * purged as invalid: a dead credential's pending replays are dead
     * too (symmetric with the in-process queue drop).
     */
    public function deleteClaimsForUser(string $userId): void;

    /**
     * Count of live queued rows — reported by the disable-path
     * disposition log (a durable queue survives the disable; an
     * in-process one does not).
     */
    public function queuedClaimCount(): int;
}
