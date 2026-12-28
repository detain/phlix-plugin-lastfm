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
 *
 * @since 1.3.0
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
     * Attempts one claim may spend before it settles `terminal`.
     *
     * Mirrors {@see LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS} on purpose: the
     * row has ONE bounded life whether the wire rejects it (the drain's
     * transient leg) or the drain itself refuses it (a row it claims and
     * then declines to dispatch — see the refusal law on
     * {@see self::dueClaims()}). The equality is pinned in the
     * claim-atomicity suite so the two numbers cannot drift apart
     * (phlix-lastfm-009).
     */
    public const MAX_CLAIM_REFUSALS = 3;

    /**
     * Seconds a refused claim is handed back for.
     *
     * A refusal must move the row OUT of the due window, not leave it where
     * it was found: the drain admits one claim per event ordered by
     * `not_before_at`, so a row that is refused at its own maturity takes
     * that one slot on every event and nothing else in the durable queue
     * ever drains. The floor is wide because what a drain refuses is a
     * WIRING state (a truncated envelope, a `v1:` row met without its
     * cipher) — those heal on the order of a rebind or a restart, not of
     * one playback event.
     */
    public const REFUSAL_BACKOFF_SECONDS = 900;

    /**
     * The declared crash window: a `submitting` row whose `updated_at` is
     * older than this is a submission whose worker is GONE, and the drain
     * re-claims and replays it exactly like a `queued` one
     * (phlix-lastfm-020).
     *
     * Before this window existed, `dueClaims()` read `queued` only, so an
     * orphaned `submitting` row — a worker killed mid-request, or a verdict
     * write that failed while the store was unreachable — was neither
     * replayable nor clearable: `readClaimState` reported it to every
     * repeat stop as "an outstanding submission awaiting replay", which
     * suppressed the pair for the full 24 h TTL while nothing on any worker
     * still owed it an answer.
     *
     * The window must exceed the longest HONEST in-flight submission so a
     * live claim is never stolen: one playback event blocks at most
     * {@see LastfmScrobbler::EVENT_WALL_CLOCK_SECONDS} (17 s), and the
     * deferred seam clamps every await to its own budget — so 300 s sits an
     * order of magnitude above the worst case while returning a crashed
     * pair to the queue in minutes, not days. The replay is safe by the
     * queue's own law: the submit tuple persisted at claim time carries the
     * original timestamp, and Last.fm dedupes same-timestamp replays.
     */
    public const STALE_SUBMITTING_SECONDS = 300;

    /**
     * Upsert the durable resume offset for a pair and settle the verdicts a
     * new start supersedes — a new start is authoritative for the offset
     * (mirrors the in-process rule that {@see PlaybackStarted} clears the
     * dedupe flag), but the claims it supersedes are the SETTLED ones: an
     * implementation must leave a live `queued` retry and another worker's
     * in-flight `submitting` row standing, and may remove only `done` /
     * `terminal` verdicts and rows the TTL has already aged out
     * (phlix-lastfm-011). The MySQL store writes the offset and that
     * filtered delete as ONE transaction, so no reader can meet half of a
     * new start. Also attempts the opportunistic TTL sweep (the MySQL store
     * issues it at most once per worker per throttle window,
     * phlix-lastfm-010).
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
     * Backed by the pair primary key: exactly one caller among all
     * concurrent LIVE claims observes `true`. A row the TTL has already
     * aged out is not a live claim — it reads absent everywhere else in the
     * store, so an implementation must let a new submission overwrite it
     * rather than lose the listen to it until a sweep happens to run
     * (phlix-lastfm-034). The submit tuple is stored with the claim so a
     * later crash cannot lose it and any worker's drain can replay the SAME
     * timestamp (Last.fm's own dedupe makes replay idempotent).
     *
     * @param string|null $album Album name, or null when the item has none.
     *
     * @return bool True when this caller won the claim; false when a LIVE
     *               row already exists (another worker owns the submission).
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
     * wait until it is next eligible (seconds from the store's own now)
     * and the attempt count spent so far.
     *
     * The maturity is a DELAY, not an epoch, and that is load-bearing
     * (phlix-lastfm-014): the due test compares the column against the
     * DATABASE clock (`not_before_at <= UNIX_TIMESTAMP()`), so an
     * implementation must compute the maturity in that same domain —
     * server-side, e.g. `UNIX_TIMESTAMP() + N` — never from a PHP-side
     * `time() + N` stamp. Where the two clocks disagree (the estate's
     * recorded host case), a PHP-stamped retry is systematically late or
     * early by the skew: parked past its own backoff it strands (the row
     * is invisible to every drain until the skew elapses), and read
     * against a lagging PHP clock it early-fires. One domain, one truth.
     *
     * The write is predicated on the `submitting` state: a pair that
     * already settled carries someone else's verdict and is left alone
     * (phlix-lastfm-009), so a late answer can never re-open a `done`.
     */
    public function markQueued(string $sessionId, string $mediaItemId, int $attempts, int $notBeforeIn): void;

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
     * same listen.
     *
     * The due set spans BOTH in-flight states (phlix-lastfm-020): a
     * `submitting` row whose `updated_at` has passed
     * {@see self::STALE_SUBMITTING_SECONDS} is a claim whose worker died
     * before writing a verdict, and an implementation must re-claim and
     * replay it under the same flip law — otherwise the pair is neither
     * replayable nor clearable, and `readClaimState` keeps reporting the
     * dead row as an outstanding submission that suppresses every repeat
     * stop until the TTL. A `submitting` row YOUNGER than the window is a
     * live claim and must stay invisible here.
     *
     * A row the implementation claims and then declines to use is a
     * REFUSAL, and a refusal must cost the row something (phlix-lastfm-009
     * r1): it goes back to `queued` with one attempt spent and a maturity
     * at least {@see self::REFUSAL_BACKOFF_SECONDS} ahead, and once it has
     * spent {@see self::MAX_CLAIM_REFUSALS} it settles `terminal` instead.
     * Handing it back at the maturity it was found at is not neutral — the
     * drain admits the oldest-due rows per event in a bounded batch, so a
     * row refused at
     * its own maturity re-takes a head slot on every event forever, starving
     * the whole queue and never aging out (the refresh also keeps it inside
     * the TTL window it would otherwise escape through).
     *
     * @return list<array{session_id:string, media_item_id:string, user_id:string, session_key:string, track:string, artist:string, album:?string, timestamp:int, attempts:int}>
     */
    public function dueClaims(int $limit): array;

    /**
     * Drop a user's PENDING durable claims — called when their session is
     * purged as invalid: a dead credential's pending replays are dead
     * too (symmetric with the in-process queue drop).
     *
     * The settled verdicts are NOT part of that drop (phlix-lastfm-015): a
     * `done` row is the memory that a listen already reached Last.fm, and
     * purging the credential does not un-scrobble it. Deleting it lets the
     * identical listen re-submit after a reconnect with a fresh timestamp —
     * the duplicate shape Last.fm's own same-timestamp dedupe cannot catch.
     * An implementation keeps done/terminal rows to their TTL and removes
     * only what carried the now-useless key (plus anything already aged
     * out).
     */
    public function deleteClaimsForUser(string $userId): void;

    /**
     * Depth of the DUE set — rows a drain could actually hand out right
     * now, reported by the disable-path disposition log and the drain's
     * depth gauge (a durable queue survives the disable; an in-process
     * one does not).
     *
     * An implementation must apply {@see self::dueClaims()}'s own
     * predicate, not a bare state count (phlix-lastfm-033): rows still on
     * a backoff and rows the TTL has aged out are not pending work, and
     * the stale-`submitting` reclaim rows ARE (phlix-lastfm-020). A count
     * that drifts from the drain's reach overstates the queue to whoever
     * reads the gauge.
     */
    public function queuedClaimCount(): int;
}
