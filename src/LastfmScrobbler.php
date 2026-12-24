<?php

/**
 * LastfmScrobbler.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * PSR-14 listener that fans Phlix playback events out to Last.fm.
 *
 * On `phlix.playback.started` the listener calls
 * {@see LastfmApi::updateNowPlaying()} so the user's Last.fm profile shows
 * what they are listening to in real time.
 *
 * On `phlix.playback.stopped` the listener applies the official Last.fm
 * scrobble rules:
 *
 *  - the track must be longer than 30 seconds, AND
 *  - the user must have listened to more than 50% of it.
 *
 * Only when both gates pass is {@see LastfmApi::scrobble()} invoked.
 *
 * "Listened" is MEASURED, not assumed: the initial `positionTicks` each
 * `phlix.playback.started` carries is remembered per (sessionId,
 * mediaItemId) and subtracted from the stop event's final position, so a
 * session resumed at 75 % is charged the quarter it actually played. One
 * approximation remains, deliberate: within one remembered session a scrub
 * forward still counts as listening (the event contract carries no progress
 * stream to do better). A stop whose start this process never saw (worker
 * restart, plugin enabled mid-track, or start-cache eviction) no longer
 * measures from position zero: when the zero-assumed measure WOULD satisfy
 * the rules the listener REFUSES the scrobble with one warning — a false
 * credit of the unplayed beginning is exactly the verdict the rules exist
 * to prevent, so silence beats inflation. `reachedEnd` is deliberately NOT
 * consulted: it states the host's item-consumption verdict (>= 90 % across
 * history), not this session's listening time — passing on it would
 * re-admit exactly the resume-then-finish false scrobble the rule exists to
 * refuse.
 *
 * When a {@see LastfmPlaybackStateStore} is wired (host container), the
 * start offsets and the per-pair submission verdicts live THERE — durable,
 * shared across the ~14 resident workers, and surviving restarts: a start
 * recorded on worker A is measured correctly on worker B, and the
 * INSERT IGNORE claim on (sessionId, mediaItemId) makes the dedupe atomic
 * across workers. Durable mode also persists the retry queue (queued rows
 * are drainable by ANY worker — the queue can no longer strand on a dying
 * one). With no store the listener keeps the original process-local
 * semantics (maps + in-memory queue); the cross-worker gaps remain honest
 * degradations covered by the conservative unknown-start refusal above.
 *
 * Verdict law in both modes: a pair is marked only when the submission
 * SUCCEEDED or was TERMINALLY rejected (a repeat stop must not re-dispatch
 * a doomed track); a transient failure QUEUES the pair without marking it,
 * and losing a queued entry (overflow, exhaustion) re-admits the pair to a
 * later stop instead of suppressing it forever. A new
 * {@see PlaybackStarted} re-arms the pair either way.
 *
 * Outage law (020): the first re-queue respects the same backoff floor as
 * every later one — a 429 that names no Retry-After is never re-tried on
 * the very next stop event — and every computed delay carries upward-only
 * jitter within the documented band, so workers recovering from one brown-
 * out de-synchronise instead of re-arriving on identical boundaries. After
 * {@see self::BREAKER_FAILURE_THRESHOLD} consecutive transient scrobble
 * failures a per-process circuit breaker suspends ALL scrobble dispatch
 * (drain replays and live attempts alike) for
 * {@see self::BREAKER_COOLDOWN_SECONDS}; the gate touches no queue entry
 * and marks no pair, so everything in flight simply waits for the window.
 *
 * Drain budget law (021, tightened by 004, made a WALL CLOCK by 018, batched
 * again by 019/020): the replay portion of a stop event runs only AFTER the
 * session gate (an unconnected user's stop pays for nobody else's retries)
 * and under TWIN budgets — at most {@see self::MAX_DRAIN_PER_EVENT} dispatch
 * (the ceiling-1 era of 004 ended with 020: one admission per event made a
 * sparse-stop host lose durable backlog to the 24 h TTL un-replayed,
 * phlix-lastfm-035) and at most {@see self::MAX_DRAIN_SECONDS} of monotonic
 * time, whichever bound is hit first. Once the window is spent the drain
 * admits nothing further: in-process jobs stay queued with their attempts
 * untouched and durable rows handed out past the window are handed BACK
 * cost-free — no attempt spent, maturity reset to due-now on the store's
 * clock (phlix-lastfm-020; the write is markQueued(..., 0), and the -014
 * one-clock-domain law forbids echoing the found epoch back), so a
 * stopped drain leaves nothing stranded in `submitting`. Since S-lastfm-018 that
 * window is no longer merely an admission gate: a REPLAY await is clamped to
 * it (the drain leg's `$deadlineAt` is the tighter of this window and the
 * event clock, {@see self::dispatchDeadline()}), so a slow upstream can no
 * longer add a full 10-second timeout to the stop event behind a window that
 * said two. The event as a whole runs under ONE wall clock
 * ({@see self::EVENT_WALL_CLOCK_SECONDS}) armed at handler entry: every
 * INLINE dispatch carries an absolute monotonic deadline
 * ({@see LastfmApi::scrobble()}'s `$deadlineAt`), the transport clamps its own
 * wait to the remainder, and {@see LastfmApi::dispatch()} declines a leg that
 * finds its clock spent — so the event can no longer pay for "the window plus
 * however long each admitted request felt like taking". Where the async
 * transport is live the in-process replay is additionally handed to the
 * dispatch seam, so it is awaited in a coroutine rather than on the request
 * path at all. A slow-failing upstream can therefore never wedge the event
 * worker beyond that stated clock; a batch-POST drain (the finding's literal ask) was
 * rejected because per-item `ignored` verdicts break the one-outcome-per-job
 * retry and backoff state machine built in S-03, whose durable queue also
 * removes the pressure that motivated batching.
 *
 * Request-path economy law (004/022/033): the stop handler pays the
 * cheapest verdict FIRST — the pair dedupe rides on the in-process marker
 * maps or the durable claim row and runs before any session lookup or
 * track resolution, so a repeat stop for a decided (or still-outstanding)
 * pair returns on a single state check instead of ~4 DB round-trips
 * (033). The session read is memoized NEGATIVELY for
 * {@see self::NEGATIVE_SESSION_CACHE_SECONDS} (022): an unconnected user
 * costs at most one SELECT per window, and a mid-window "connect" flip
 * self-heals on the next event after expiry — a purge deletes through the
 * same door and clears the entry immediately. Positive results are never
 * cached (a rotated key must stay visible to the rotation-race guard,
 * which reads raw by law). Track metadata resolves through a bounded LRU
 * memo shared by the start and stop paths (022). Honest cost of hoisting
 * the verdict: a same-pair repeat stop now returns BEFORE the gated
 * replay, deferring other users' queued submissions to the next event
 * that passes the dedupe — accepted deliberately: 033's cheap early
 * return outranks one event's replay share, and the durable queue (S-03)
 * keeps nothing waiting on this path. The off-request-path leg is SHIPPED
 * (S-lastfm-04b): when the plugin wires a deferred dispatch seam (async
 * transport live AND a coroutine scheduler to hand the request to), the
 * scrobble/now-playing submission is fired through it and the event handler
 * returns WITHOUT awaiting the verdict — the completion callback applies the
 * exact same verdict table, queueing, breaker and purge laws off-path.
 * Without a seam, or when scheduling declines (no coroutine context), the
 * handler performs the inline submission as before: honest degradation,
 * never a lost submission.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.1.0
 */
class LastfmScrobbler
{
    /** Minimum track duration (seconds) before a scrobble is eligible. */
    public const MIN_DURATION_SECONDS = 30;

    /** Minimum fraction of the track that must be played. */
    public const MIN_PLAYED_FRACTION = 0.5;

    /**
     * Ceiling of the in-process start-offset cache. Entries are LRU: every
     * stop lookup re-inserts the pair at the young end, so eviction past
     * the ceiling (array_shift) drops the LEAST-recently-measured pair. An
     * evicted pair is indistinguishable from a never-started one at stop
     * time — it hits the conservative unknown-start refusal, never a
     * false-zero credit.
     */
    public const MAX_START_CACHE = 256;

    /**
     * Where each playback session STARTED, keyed `sessionId|mediaItemId`,
     * valued the initial `positionTicks` of {@see PlaybackStarted}.
     * In-process LRU cache: a restart (or eviction) loses it — with a
     * wired {@see LastfmPlaybackStateStore} the durable row is consulted
     * on lookup miss, otherwise the documented unknown-start refusal
     * applies. A repeat {@see PlaybackStopped} for the same pair keeps
     * measuring from it — the host can end a session more than once
     * (markAsWatched, a later clearProgress) — and a new start overwrites.
     *
     * @var array<string, int>
     */
    private array $startPositions = [];

    /**
     * Pairs (`sessionId|mediaItemId`) whose scrobble SUCCEEDED or was
     * TERMINALLY rejected — a repeat stop for the same pair must not submit
     * twice, and a rejected track must not re-dispatch forever (019). NOT
     * set by a transient queue hand-off (018): see
     * {@see self::$queuedPairs}. LRU-touched on verdict lookup; a new
     * {@see PlaybackStarted} for the pair clears it (a new start is
     * authoritative).
     *
     * @var array<string, true>
     */
    private array $scrobbledPairs = [];

    /**
     * Pairs (`sessionId|mediaItemId`) handed to the in-process retry queue
     * without completion — a repeat stop must not enqueue a duplicate
     * submission, but this is NOT a permanent verdict: every path that
     * LOSES the queue entry without a verdict (drain success marks first,
     * transient-exhausted drop, overflow eviction, session purge) clears
     * the marker, so the next stop re-admits the pair honestly. A drained
     * job that earns a PERMANENT rejection keeps its suppression instead
     * (phlix-lastfm-020): the marker hands over to the terminal map, the
     * in-process twin of the durable drain's `markTerminal`.
     * Durable mode has no marker — the claim row carries the same role
     * atomically across workers.
     *
     * @var array<string, true>
     */
    private array $queuedPairs = [];

    /**
     * Pairs with a DEFERRED (fire-and-forget) submission handed to the
     * dispatch seam and no verdict yet (`sessionId|mediaItemId` =>
     * submission token). Process-local only — durable mode carries the same
     * role through the claim row's `submitting` state, so the map stays
     * empty there. A repeat stop skips the pair while its submission is
     * in flight; every settled or superseded verdict drops the marker:
     * a new start re-arms (033's "start supersedes verdicts" law), and a
     * late completion whose token no longer matches is DISCARDED rather
     * than applied — writing a stale verdict into dedupe memory would
     * falsely suppress the fresher listen that replaced it (the same
     * reasoning covers the rare LRU eviction of an in-flight marker: the
     * network attempt already happened, and losing only its local record
     * is the safe side of the false-dedupe/false-resubmit trade).
     *
     * @var array<string, int>
     */
    private array $inFlightDeferred = [];

    /** Monotonic token source for {@see self::$inFlightDeferred}. */
    private int $deferredSubmissionSequence = 0;

    /**
     * Bound of the in-process transient scrobble retry queue. Overflow
     * drops the OLDEST pending submission (with a warning) — a bounded
     * memory ceiling beats unbounded growth during a long Last.fm outage.
     */
    public const MAX_RETRY_QUEUE_SIZE = 50;

    /**
     * Total attempts per scrobble (the live one that queued it plus
     * replays). Scrobble timestamps are explicit and Last.fm dedups, so
     * late replay is safe; after the cap the job is dropped with a warning.
     */
    public const MAX_SCROBBLE_ATTEMPTS = 3;

    /**
     * Replay COUNT budget per stop event. The ceiling-1 era (004) ended
     * with S-lastfm-019/020: a single admission made the durable queue
     * drain one row per stop, so a host with a real backlog and sparse
     * stops lost rows to the 24 h TTL un-replayed (phlix-lastfm-035).
     * The bound is now a BATCH the time window actually fits: the drain
     * fetches at most this many due claims and admits no further dispatch
     * once {@see self::MAX_DRAIN_SECONDS} is spent, so a stop event pays
     * for a bounded queue in bounded time — min(batch, budget-fitting)
     * replays, never an unbounded burst. Eight is the documented cap
     * decision: at the 2 s window and the post-018 clamped await it is
     * unreachable in an honest drain (each admitted replay costs real
     * seconds), so it bounds the fetch and the row-strand surface while
     * the wall clock does the actual admitting.
     */
    public const MAX_DRAIN_PER_EVENT = 8;

    /**
     * Total-time budget for the drain portion of ONE stop event, in seconds
     * measured on the monotonic clock ({@see LastfmApi::monotonicSeconds()},
     * the same hrtime seam as queue maturity and the breaker window, so a
     * wall-clock step can neither cut the window short nor stretch it).
     * The count budget (004's one admission, batched to
     * {@see self::MAX_DRAIN_PER_EVENT} by 020) caps how much work an event
     * admits; this caps how long even an admitted replay chain may
     * take: during a slow-timeout brownout sequential requests (the host
     * HTTP timeout is 10 s each) would otherwise wedge the resident worker
     * per stop event. Since S-lastfm-018 this window is enforced ACROSS THE
     * REPLAY AWAIT as well as at admission — a drain dispatch carries it as
     * its `$deadlineAt` and the transport clamps its timeout to the remainder
     * — while the event's own submission is bounded by the wider
     * {@see self::EVENT_WALL_CLOCK_SECONDS} that takes this constant as its
     * base. Clamping the live scrobble to 2 s was rejected: that is the one
     * request whose truncation costs a listen the user just earned, and a
     * 2 s await against a 13 s request budget ({@see
     * LastfmApi::MAX_REQUEST_BUDGET_SECONDS}) would spend an attempt on every
     * slow-but-answering upstream until the listen was lost to
     * {@see self::MAX_SCROBBLE_ATTEMPTS}. A replay cut by this window is a
     * different trade: it re-queues with backoff and answers on a later event.
     */
    public const MAX_DRAIN_SECONDS = 2.0;

    /**
     * Slack the event wall clock adds on top of its request allowances
     * (S-lastfm-018): scheduler jitter around a rendezvous pop plus the
     * one-second granularity the stream clamp rounds up to.
     */
    public const EVENT_WALL_CLOCK_MARGIN_SECONDS = 2.0;

    /**
     * The GLOBAL WALL CLOCK of one playback event, in seconds
     * (S-lastfm-018, phlix-lastfm-019).
     *
     * Before 018 the stop event's bound was a COUNT: {@see self::MAX_DRAIN_SECONDS}
     * decided which replays were ADMITTED and said nothing about how long an
     * admitted await could take, so the narrative "the drain deadline stops
     * further dispatch" bounded dispatch count while the actual blocking time
     * was one full request per leg (the finding's ~2×10 s per stop). 018
     * makes the bound a wall clock: every INLINE dispatch of the handler
     * carries an absolute `$deadlineAt`, the transport clamps its own wait to
     * the remainder, and a leg that finds its clock spent is declined rather
     * than entered.
     *
     * The clock is composed, not asserted: the drain window plus ONE honest
     * request allowance plus {@see self::EVENT_WALL_CLOCK_MARGIN_SECONDS}.
     * Those are the legs a single event can actually run — a stop event's
     * replay share is a BATCH bounded by {@see self::MAX_DRAIN_SECONDS}
     * itself, however many admissions fit inside it (020), plus its own
     * submission, and a start event holds only its now-playing
     * post. A bound smaller than one full request would truncate the live
     * scrobble and lose the listen; a bound of two full requests (as an earlier
     * draft of this step had it) would be 30 s against a pre-fix worst case of
     * ~26 s and tighten nothing. This composition cuts the replay's share from
     * 13 s to 2 s and caps the event at 17 s.
     */
    public const EVENT_WALL_CLOCK_SECONDS = self::MAX_DRAIN_SECONDS
        + LastfmApi::MAX_REQUEST_BUDGET_SECONDS
        + self::EVENT_WALL_CLOCK_MARGIN_SECONDS;

    /**
     * Floor applied to EVERY re-queue — including the first one (020) —
     * when the server sent no Retry-After, and to any queued job whose
     * Retry-After exceeds {@see LastfmApi::MAX_RETRY_AFTER_SECONDS}.
     * Public: the floor is part of the documented dispatch-pace law.
     */
    public const DEFAULT_RETRY_BACKOFF_SECONDS = 60.0;

    /**
     * Consecutive transient scrobble outcomes (live or drained, either
     * queue mode; an accepted or terminal answer resets the streak) that
     * open the per-process circuit breaker. Under the 004 single-admission
     * drain a brownout costs one wasted attempt per gated stop event, so
     * the fifth consecutive failure arrives as five gated events (or any
     * live/drain mix) — while an unprotected drain would spend the whole
     * queued backlog against the shared api_key on a single event.
     */
    public const BREAKER_FAILURE_THRESHOLD = 5;

    /**
     * How long an opened breaker suspends scrobble dispatch, in seconds
     * measured on the monotonic clock. On expiry the next stop event is a
     * HALF-OPEN trial: dispatch re-admits with a fresh streak and the
     * window re-opens if it fails N times again.
     */
    public const BREAKER_COOLDOWN_SECONDS = 300.0;

    /**
     * Upper bound of the uniform multiplicative jitter applied to every
     * computed re-queue delay; the factor is drawn from
     * [1.0, {@see self::BACKOFF_JITTER_MAX_MULTIPLIER}]. Waits only GROW,
     * so a server-supplied Retry-After stays honoured and the floor is
     * never undercut.
     */
    public const BACKOFF_JITTER_MAX_MULTIPLIER = 1.25;

    /**
     * How long an OBSERVED-ABSENT session lookup answers from cache (022).
     * Every playback event used to pay a `findByUserId` SELECT even for
     * users who never connected; within this window their absence is
     * answered from memory. The cache is negative-only: positives always
     * read fresh, so a key rotation stays visible to the rotation-race
     * guard. A "connect" flip made mid-window therefore self-heals on the
     * first event after expiry — worst case the
     * NEGATIVE_SESSION_CACHE_SECONDS window — and any session purge
     * clears the entry immediately (the invalidation door of 022's NOTE).
     * Measured on the monotonic clock, the same seam as maturity/breaker.
     */
    public const NEGATIVE_SESSION_CACHE_SECONDS = 60.0;

    /**
     * Ceiling of the negative session cache, LRU-evicted past the cap
     * (same shape as {@see self::MAX_START_CACHE}): the entry map can only
     * grow with distinct user ids, so a multi-tenant host stays bounded.
     */
    public const MAX_NEGATIVE_SESSION_CACHE = 256;

    /**
     * Ceiling of the track-metadata memo (022). The host resolver hits
     * `ItemRepository::findById` — a media_items SELECT plus tag queries —
     * on EVERY start and stop for the same item; the memo collapses that
     * to one resolve per item until eviction. Only SUCCESSFUL resolutions
     * are memoized (an item ingested after a miss must resolve normally),
     * and a metadata edit becoming visible within one eviction cycle is
     * accepted — scrobbles dedupe by timestamp, so a stale title costs at
     * most one cosmetic retry window.
     */
    public const MAX_TRACK_CACHE = 128;

    /**
     * Cooldown a FAILED deferred schema-ensure latches for (026). Under a
     * persistent DDL denial every playback event used to re-run the whole
     * SHOW TABLES + CREATE replay and log another warning; now the failure
     * caches a not-ready verdict for this many monotonic seconds, announced
     * exactly once per window. Public: the failure-posture interval is part
     * of the documented law.
     */
    public const SCHEMA_RETRY_BACKOFF_SECONDS = 300.0;

    /**
     * Pending scrobbles whose live attempt hit a TRANSIENT failure.
     * In-process mode only (a wired store persists queue rows durably via
     * {@see self::drainDurableClaims()}): a restart loses these (each
     * eventual drop is at least loud in logs, and the pair re-admits —
     * queueing never marked it). `not_before` is in monotonic seconds
     * ({@see LastfmApi::monotonicSeconds()}) — the same clock drain
     * maturity is measured against, so a wall-clock step can neither
     * release immature jobs early nor freeze due ones (031). `pair_key`
     * ties the job back to its dedupe marker for the loss paths.
     *
     * @var list<array{user_id:string,media_item_id:string,session_key:string,track:string,artist:string,album:?string,timestamp:int,attempts:int,not_before:float,pair_key?:string}>
     */
    private array $scrobbleRetryQueue = [];

    /**
     * Consecutive transient scrobble outcomes feeding the circuit breaker
     * (020). Process-local by design: every worker stops hammering with
     * its own window, and durable rows simply wait for the first worker
     * whose breaker is closed.
     */
    private int $consecutiveTransientFailures = 0;

    /**
     * Monotonic instant ({@see LastfmApi::monotonicSeconds()}) until which
     * scrobble dispatch is suspended; 0.0 = closed. Same clock as the
     * queue maturity (031): a wall-clock step can neither end the window
     * early nor freeze it shut.
     */
    private float $breakerOpenUntil = 0.0;

    /**
     * Monotonic instant ({@see LastfmApi::monotonicSeconds()}) at which the
     * CURRENT stop event's drain has spent its total-time budget (021).
     * Re-armed at each drain entry and read before every dispatch; the 0.0
     * value is an unarmed sentinel (structurally never reached mid-drain).
     * Pure-seam tests observe the deadline with fake clock values and the
     * loop integration fakes it by re-stamping this property from within the
     * scripted API callback — the pacing-test law, never wall time.
     */
    private float $drainDeadlineAt = 0.0;

    /**
     * Global wall-clock budget for the CURRENT playback event (S-lastfm-018,
     * phlix-lastfm-019): the monotonic instant
     * ({@see LastfmApi::monotonicSeconds()}) by which every INLINE await of
     * the handler — the drain replay AND the live submission AND the
     * now-playing status — must have its answer, armed once at handler entry
     * as `now + EVENT_WALL_CLOCK_SECONDS`. The 021 deadline above bounded only
     * which dispatches were ADMITTED; this one rides every dispatch as its
     * `$deadlineAt`, so the transport clamps each await to the remainder and
     * {@see LastfmApi::dispatch()} declines anything attempted after the
     * clock is gone. The event's blocking time is therefore capped by a
     * composed, stated wall clock — not by "the admission window plus whatever
     * each in-flight request wanted to take", and not by a clamp so small it
     * truncates honest work either. The 0.0 value is the unarmed
     * sentinel (a fresh worker before its first event): an unarmed budget
     * places no deadline and skips nothing. Pure-seam tests fake the clock by
     * re-stamping this property from inside the scripted API callback — the
     * pacing-test law, never wall time.
     */
    private float $eventBudgetUntil = 0.0;

    /**
     * Users whose session read returned null inside the negative-cache
     * window (022): `user_id` => monotonic instant
     * ({@see LastfmApi::monotonicSeconds()}) until which the absence is
     * served from memory. LRU: a re-null re-inserts at the young end,
     * eviction past {@see self::MAX_NEGATIVE_SESSION_CACHE} drops the
     * absence; any non-null read and any purge delete drop the entry.
     * Pure-seam tests fake the clock by re-stamping this property.
     *
     * @var array<string, float>
     */
    private array $negativeSessionsUntil = [];

    /**
     * Track metadata memo (022): `mediaItemId` => the resolver's successful
     * row, LRU-touched on every hit, capped at {@see self::MAX_TRACK_CACHE}
     * (eviction drops the least-recently-used item). Null resolutions are
     * NOT memoized — a later-ingested item must resolve normally.
     *
     * @var array<string, array{title: string|null, artist: string|null, album: ?string, duration_seconds: ?int}>
     */
    private array $trackMemo = [];

    private LoggerInterface $logger;

    /**
     * Track metadata resolver — the host wires this with an
     * `ItemRepository`-backed callable that takes a media-item UUID and
     * returns the lookup data the scrobbler needs.
     *
     * @var (callable(string $mediaItemId): ?array{
     *     title: string|null, artist: string|null, album: ?string, duration_seconds: ?int
     * })
     */
    private $resolveTrack;

    /**
     * Deferred, idempotent schema-ensure hook — runs the plugin's DB
     * migrations lazily on **first actual event**, NOT at boot/enable.
     *
     * This is the boot-safety split: {@see LastfmPlugin::onEnable()} does
     * zero I/O (no migrations, no queries, no network); the first playback
     * event that reaches this scrobbler triggers `CREATE TABLE IF NOT
     * EXISTS` at most once per instance via {@see self::ensureSchema()} —
     * a failed attempt latches a not-ready cooldown (026) so a persistent
     * DDL denial is never replayed per event.
     *
     * @var (callable(): void)|null
     */
    private $ensureSchema;

    /** One-shot guard: the deferred schema-ensure runs again only until it succeeds once. */
    private bool $schemaEnsured = false;

    /**
     * Monotonic instant ({@see LastfmApi::monotonicSeconds()}) until which a
     * FAILED schema-ensure is latched as a not-ready verdict (026); 0.0 =
     * no failure latched. While the window is live the handlers drop events
     * without touching the database — no DDL replay, no warning — and the
     * first event at or after the instant retries. A successful ensure
     * clears it. Pure-seam tests fake the clock by re-stamping this
     * property (the pacing law, never wall time).
     */
    private float $schemaNotReadyUntil = 0.0;

    /**
     * Durable playback-state store (cross-worker starts + atomic claims),
     * or null for the original process-local semantics. Every store call
     * site is failure-contained: a dead store degrades the EVENT to
     * in-process behavior, never a crash and never a false submit.
     */
    private ?LastfmPlaybackStateStore $state;

    /**
     * Deferred (fire-and-forget) dispatch seam, phlix-lastfm-004's final
     * leg: hands a signed submission to the plugin's async transport and
     * returns immediately, calling the completion hook with the eventual
     * verdict instead of the handler waiting for one.
     *
     * Contract — `callable(array $submission, callable(?\Throwable,
     * ?LastfmOutcome): void $complete): bool`. The submission array is
     * `array{method: 'scrobble'|'now-playing', session_key: string,
     * track: string, artist: string, album: ?string, timestamp: ?int,
     * deadline_at?: ?float}` — `deadline_at` (S-lastfm-018) is the event's
     * absolute monotonic wall-clock budget the transport must clamp its
     * await to; absent/null means no clamp.
     * TRUE means the seam took ownership: `$complete` will fire exactly
     * once — with the transport error and a null outcome when the request
     * itself failed, with (null, outcome) when Last.fm answered (the
     * outcome table is the single verdict path either way), or with an
     * {@see AsyncTaskDropped} and a null outcome when a generation token
     * cancelled the submission before it fired (S-lastfm-017: nothing was
     * dispatched, so no handler may treat that as a transport failure).
     * FALSE (or a
     * throw) means nothing was scheduled and the handler falls through to
     * the inline submission. Null seam (host without async transport,
     * tests) keeps every dispatch inline — the pre-04b behavior.
     *
     * @var (callable(array{method: string, session_key: string, track: string, artist: string, album: ?string, timestamp: ?int, deadline_at?: ?float}, callable(?\Throwable, ?LastfmOutcome): void): bool)|null
     */
    private $deferredDispatch;

    /**
     * S-lastfm-017 (lastfm-036's supersession leg): the shared generation
     * bookkeeping the dispatch seam stamps its tokens against. This class
     * owns exactly one stream of it — {@see AsyncGeneration::NOW_PLAYING},
     * bumped at every now-playing submission so an enqueued-but-unfired
     * status of an older start can never overwrite the newer one. The
     * lifecycle stream belongs to the plugin (its teardown drops everything),
     * and the seam — not this class — does the comparing; here the object is
     * only a counter to advance. Null on hosts/tests without the async arm,
     * where the bump is a no-op because nothing is ever enqueued.
     */
    private ?AsyncGeneration $asyncGeneration;

    /**
     * @param LastfmApi               $api          Last.fm HTTP client.
     * @param LastfmSessionRepository $sessions     Per-user session-key store.
     * @param callable(string): ?array{
     *     title: string|null, artist: string|null, album: ?string, duration_seconds: ?int
     * } $resolveTrack Resolver that maps a `mediaItemId` to track metadata.
     * @param LoggerInterface|null    $logger       Optional PSR-3 logger.
     * @param (callable(): void)|null $ensureSchema Deferred, idempotent
     *        schema-ensure hook invoked lazily on the first event (see
     *        {@see self::$ensureSchema}). Null = schema managed elsewhere.
     * @param LastfmPlaybackStateStore|null $state  Durable start/claim
     *        store; null = process-local mode (tests, minimal hosts).
     * @param (callable(array{method: string, session_key: string, track: string, artist: string, album: ?string, timestamp: ?int, deadline_at?: ?float}, callable(?\Throwable, ?LastfmOutcome): void): bool)|null $deferredDispatch
     *        Fire-and-forget dispatch seam (004); null keeps every
     *        submission inline on the request path.
     * @param AsyncGeneration|null $asyncGeneration S-lastfm-017 generation
     *        bookkeeping shared with the dispatch seam; null (tests, hosts
     *        without the async arm) makes the supersession bump a no-op.
     */
    public function __construct(
        private readonly LastfmApi $api,
        private readonly LastfmSessionRepository $sessions,
        callable $resolveTrack,
        ?LoggerInterface $logger = null,
        ?callable $ensureSchema = null,
        ?LastfmPlaybackStateStore $state = null,
        ?callable $deferredDispatch = null,
        ?AsyncGeneration $asyncGeneration = null,
    ) {
        $this->resolveTrack = $resolveTrack;
        $this->logger = $logger ?? new NullLogger();
        $this->ensureSchema = $ensureSchema;
        $this->state = $state;
        $this->deferredDispatch = $deferredDispatch;
        $this->asyncGeneration = $asyncGeneration;
    }

    /**
     * Run the deferred schema-ensure hook once, on first SUCCESS — and
     * latch a not-ready cooldown when it fails (026).
     *
     * Called at the top of each event handler BEFORE any DB access. The
     * one-shot guard ({@see self::$schemaEnsured}) makes repeated calls a
     * no-op, so a busy worker triggers the (idempotent) migration only on
     * the first playback event it processes — never at boot, never per
     * event.
     *
     * TRUE means the schema is ready for this event (already ensured,
     * ensured now, or managed elsewhere) and the handler proceeds. FALSE
     * means a not-ready verdict is cached: the handler must drop the event
     * without touching the database.
     *
     * The guard is set only after the hook returns: a hook that throws
     * (e.g. the migration runner hitting a persistent DDL denial) leaves
     * the flag false instead of permanently pinning an un-migrated schema.
     * The failure is NOT retried per event, though — under a persistent
     * denial every start/stop used to replay the whole SHOW TABLES + CREATE
     * leg and log another warning. Now the throw also latches
     * {@see self::$schemaNotReadyUntil} one backoff window ahead: events
     * inside the window take the FALSE path (no DDL, no log line), and the
     * first event at or after the instant attempts again — the warning
     * announces once per window and recovery needs no restart. The throw
     * itself is contained by the handler boundary
     * ({@see self::onPlaybackStarted()} / {@see self::onPlaybackStopped()})
     * — the failed event is dropped with its warning, never a crash, never
     * a silent "ensured" lie.
     */
    private function ensureSchema(): bool
    {
        if ($this->schemaEnsured) {
            return true;
        }
        $now = LastfmApi::monotonicSeconds();
        if (self::schemaEnsureBlocked($this->schemaNotReadyUntil, $now)) {
            return false;
        }
        try {
            if ($this->ensureSchema !== null) {
                ($this->ensureSchema)();
            }
        } catch (\Throwable $t) {
            $this->schemaNotReadyUntil = $now + self::SCHEMA_RETRY_BACKOFF_SECONDS;
            throw $t;
        }
        $this->schemaNotReadyUntil = 0.0;
        $this->schemaEnsured = true;
        return true;
    }

    /**
     * Pure cooldown-window seam (026), twin of {@see self::breakerBlocks()}
     * and {@see self::negativeSessionCached()}: the latched not-ready
     * verdict blocks a re-attempt while $now lies strictly BEFORE
     * $notReadyUntil; at the instant itself the next event retries. 0.0 is
     * the no-failure sentinel and never blocks.
     */
    private static function schemaEnsureBlocked(float $notReadyUntil, float $now): bool
    {
        return $notReadyUntil > 0.0 && $now < $notReadyUntil;
    }

    /**
     * Pure-seam negative-cache law (022): an absence observed until
     * `$expiresAt` still answers at any instant strictly BEFORE it, and
     * stops answering AT the expiry instant — the connected-user flip
     * self-heals inside the documented window, never past it.
     */
    private static function negativeSessionCached(?float $expiresAt, float $now): bool
    {
        return $expiresAt !== null && $now < $expiresAt;
    }

    /**
     * Session read for the event paths (022): the raw
     * {@see LastfmSessionRepository::findByUserId()} behind a negative-only
     * memo. A null answer is remembered for
     * {@see self::NEGATIVE_SESSION_CACHE_SECONDS} so unconnected users cost
     * at most one SELECT per window (both the now-playing path and the
     * stop handler's eligibility gate ride on it — the drain and the live
     * submission hang off the same gate); a non-null answer is returned
     * UNcached and also drops any stale negative entry, which is how a
     * mid-window "connect" flips back to live reads after at most the TTL.
     * Purges clear the entry directly (see {@see self::$negativeSessionsUntil}).
     *
     * @return array{user_id: string, session_key: string, connected_at: string}|null
     */
    private function sessionFor(string $userId): ?array
    {
        $now = LastfmApi::monotonicSeconds();
        if (self::negativeSessionCached($this->negativeSessionsUntil[$userId] ?? null, $now)) {
            return null;
        }

        $session = $this->sessions->findByUserId($userId);
        unset($this->negativeSessionsUntil[$userId]);
        if ($session === null) {
            $this->negativeSessionsUntil[$userId] = $now + self::NEGATIVE_SESSION_CACHE_SECONDS;
            while (count($this->negativeSessionsUntil) > self::MAX_NEGATIVE_SESSION_CACHE) {
                array_shift($this->negativeSessionsUntil);
            }
        }
        return $session;
    }

    /**
     * Track metadata through the bounded LRU memo (022): the host resolver
     * runs `ItemRepository::findById` — one media_items SELECT plus tag
     * queries — and both playback events ask per pair; the memo collapses
     * repeated lookups of the same item to one resolve. Misses cache
     * nothing (a not-yet-ingested item must resolve when it arrives);
     * hits re-insert at the young end so eviction drops the
     * least-recently-played row.
     *
     * @return array{title: string|null, artist: string|null, album: ?string, duration_seconds: ?int}|null
     */
    private function lookupTrack(string $mediaItemId): ?array
    {
        if (array_key_exists($mediaItemId, $this->trackMemo)) {
            $row = $this->trackMemo[$mediaItemId];
            unset($this->trackMemo[$mediaItemId]);
            $this->trackMemo[$mediaItemId] = $row;
            return $row;
        }

        $track = ($this->resolveTrack)($mediaItemId);
        if ($track !== null) {
            $this->trackMemo[$mediaItemId] = $track;
            while (count($this->trackMemo) > self::MAX_TRACK_CACHE) {
                array_shift($this->trackMemo);
            }
        }
        return $track;
    }

    /**
     * Handle `phlix.playback.started` — sends Now Playing if the user has
     * a Last.fm session.
     *
     * The entire body runs inside a
     * `Throwable` boundary. The host event dispatcher (ListenerRegistry)
     * invokes each listener WITHOUT isolation, so an escaped throw here —
     * a dropped MySQL connection under workerman's persistent connections,
     * a resolver explosion, a transport failure — would break the user's
     * playback request over a fire-and-forget telemetry side effect. All
     * failures degrade to one warning line and the event is dropped.
     */
    public function onPlaybackStarted(PlaybackStarted $event): void
    {
        try {
            $this->handlePlaybackStarted($event);
        } catch (\Throwable $t) {
            $this->logHookFailure('playback.started', $event->userId, $t);
        }
    }

    private function handlePlaybackStarted(PlaybackStarted $event): void
    {
        // S-lastfm-018 (phlix-lastfm-019): every playback handler runs under
        // ONE wall-clock budget, armed before anything can await, so the
        // now-playing leg below can be declined once it is spent rather than
        // parking the event-loop callback on a fresh 13-second request. The
        // window is the composed clock, so an honest status post still fits it.
        $this->eventBudgetUntil = LastfmApi::monotonicSeconds() + self::EVENT_WALL_CLOCK_SECONDS;

        // Recorded BEFORE any gate: the offset matters at stop time even for
        // a user who connects Last.fm (or resolves metadata) only later.
        $this->recordStartOffset($event);
        if (!$this->ensureSchema()) {
            // Cached not-ready verdict (026): the offset above stays
            // recorded for a later stop to measure, but the durable row and
            // the session read would only replay the known failure.
            return;
        }
        // Durable start row after the ensure (the table must exist to be
        // written). A store miss degrades THIS event to in-process state —
        // a stop that cannot find the start either way hits the
        // conservative refusal, never a false credit.
        if ($this->state !== null) {
            try {
                $this->state->recordStart(
                    $event->sessionId,
                    $event->mediaItemId,
                    $event->userId,
                    max(0, $event->positionTicks),
                    time(),
                );
            } catch (\Throwable $t) {
                $this->logger->warning('Last.fm scrobble state store unavailable — falling back to in-process state', [
                    'hook'      => 'playback.started',
                    'user_id'   => $event->userId,
                    'exception' => get_class($t),
                    'error'     => LogSafety::boundedMessage($t),
                ]);
            }
        }
        $session = $this->sessionFor($event->userId);
        if ($session === null) {
            return;
        }
        $track = $this->lookupTrack($event->mediaItemId);
        if ($track === null) {
            return;
        }
        $title = is_string($track['title'] ?? null) ? $track['title'] : null;
        $artist = is_string($track['artist'] ?? null) ? $track['artist'] : null;
        if ($title === null || $artist === null) {
            return;
        }
        $album = is_string($track['album'] ?? null) ? $track['album'] : null;
        // S-lastfm-017 (lastfm-036's supersession leg): advance the
        // now-playing generation BEFORE handing this status off, so the token
        // the seam captures at hand-off is the fresh one and any older
        // enqueued-but-unfired status of this user is stale against it. A
        // stale now-playing can therefore never land after the newer one and
        // overwrite it on Last.fm. Bumping on the inline arm too costs
        // nothing and keeps the law one-line: the newest start always owns
        // the status.
        $this->asyncGeneration?->bump(AsyncGeneration::NOW_PLAYING);
        // S-lastfm-018 (phlix-lastfm-019): the bump above already convicted
        // any older enqueued status, so an event whose wall-clock budget is
        // spent can skip its OWN post without leaving a stale one to land
        // later. "Now playing" is ephemeral and never retried by law, so the
        // skip costs one profile line and buys the handler its bound back.
        if (self::eventBudgetSpent($this->eventBudgetUntil, LastfmApi::monotonicSeconds())) {
            $this->logger->debug('Last.fm now-playing skipped: event budget spent', [
                'user_id'        => $event->userId,
                'budget_seconds' => self::EVENT_WALL_CLOCK_SECONDS,
            ]);

            return;
        }
        $nowPlayingDeadlineAt = $this->dispatchDeadline();
        // Fire-and-forget leg (004): when a seam is wired it takes the
        // submission and completes off-path; otherwise the inline call
        // below runs exactly as it always did.
        if ($this->attemptDeferred([
            'method'      => 'now-playing',
            'session_key' => (string) $session['session_key'],
            'track'       => $title,
            'artist'      => $artist,
            'album'       => $album,
            'timestamp'   => null,
            'deadline_at' => $nowPlayingDeadlineAt,
        ], function (?\Throwable $t, ?LastfmOutcome $outcome) use ($event, $session): void {
            if ($t instanceof AsyncTaskDropped) {
                // Dropped by its generation token before the request was
                // made (a disable, or a newer start superseded it): nothing
                // reached Last.fm, so this is not a failed update. One debug
                // line — no warning, no invalid-signature config nag, and
                // above all no session purge, which a null-outcome transport
                // arm must never trigger either.
                $this->logger->debug('Last.fm now-playing deferred submission dropped by generation', [
                    'user_id' => $event->userId,
                    'reason'  => LogSafety::boundedMessage($t),
                ]);

                return;
            }
            if ($outcome === null) {
                // Deferred transport failure: one log line, ephemeral
                // state abandoned — the same not-retried law as any
                // now-playing failure, and the scrobble-only breaker
                // stays untouched by design.
                $this->logger->warning('Last.fm now-playing deferred transport failed', [
                    'user_id'   => $event->userId,
                    'exception' => $t !== null ? get_class($t) : 'unknown',
                    'error'     => $t !== null ? LogSafety::boundedMessage($t) : 'no outcome reported',
                ]);
                return;
            }
            $this->applyNowPlayingVerdict($outcome, (string) $event->userId, (string) $session['session_key']);
        })) {
            return;
        }
        $outcome = $this->api->updateNowPlaying(
            $session['session_key'],
            $title,
            $artist,
            $album,
            $nowPlayingDeadlineAt,
        );
        $this->applyNowPlayingVerdict($outcome, (string) $event->userId, (string) $session['session_key']);
    }

    /**
     * Apply a now-playing verdict — the post-dispatch block of
     * {@see self::handlePlaybackStarted()}, shared by the inline
     * submission and the deferred completion callback (004). The bool
     * verdict used to be discarded — a rejected now-playing update
     * vanished without a trace. Every failure now leaves a log line
     * (typed outcome context is response-side only: no credentials).
     */
    private function applyNowPlayingVerdict(LastfmOutcome $outcome, string $userId, string $sessionKey): void
    {
        if ($outcome->success) {
            return;
        }
        $this->logger->warning('Last.fm now-playing update failed', $outcome->logContext() + [
            'user_id' => $userId,
        ]);
        if ($outcome->isInvalidSignature()) {
            $this->warnInvalidSignatureConfig($outcome, 'now-playing', $userId);
        }
        // Pass the snapshot key this call actually used (phlix-lastfm-015):
        // if the user rotated their session during the API round-trip,
        // the purge must see a mismatched stored key and skip deleting
        // the fresh credential.
        $this->purgeSessionIfInvalid($outcome, $userId, $sessionKey);
        // Note: transient now-playing failures are deliberately NOT
        // retried — "now playing" is ephemeral state that the next
        // event supersedes; replaying stale status would be a lie.
    }

    /**
     * Hand a signed submission to the deferred dispatch seam (004).
     *
     * TRUE only when the seam accepted ownership; FALSE (or a throw out
     * of the seam) means nothing was scheduled and the caller must
     * dispatch inline. A scheduling failure is NOT a transport failure:
     * no breaker credit, no claim release — the inline path performs the
     * very same submission the deferred one would have.
     *
     * @param array{method: string, session_key: string, track: string, artist: string, album: ?string, timestamp: ?int, deadline_at?: ?float} $submission
     * @param callable(?\Throwable, ?LastfmOutcome): void $complete
     */
    private function attemptDeferred(array $submission, callable $complete): bool
    {
        $seam = $this->deferredDispatch;
        if ($seam === null) {
            return false;
        }
        try {
            return $seam($submission, $complete) === true;
        } catch (\Throwable $t) {
            $this->logger->warning('Last.fm deferred dispatch seam failed — submitting inline instead', [
                'method'    => $submission['method'],
                'exception' => get_class($t),
                'error'     => LogSafety::boundedMessage($t),
            ]);
            return false;
        }
    }

    /**
     * Remember where a session started (see {@see self::$startPositions}).
     *
     * A negative client offset is clamped at the source: subtracting a
     * negative would inflate the listened time measured at stop. A new
     * start re-arms the pair: it clears BOTH the completion verdict and a
     * stale queue marker, and drops any in-flight deferred marker (the
     * previous submission's identity is the past session, not this one —
     * its late verdict self-discards on the token guard). The write
     * re-inserts at the young end so the
     * cache order stays least-recently-used-first.
     */
    private function recordStartOffset(PlaybackStarted $event): void
    {
        $key = $event->sessionId . '|' . $event->mediaItemId;
        unset($this->startPositions[$key]);
        $this->startPositions[$key] = max(0, $event->positionTicks);
        unset($this->scrobbledPairs[$key], $this->queuedPairs[$key], $this->inFlightDeferred[$key]);

        while (count($this->startPositions) > self::MAX_START_CACHE) {
            array_shift($this->startPositions);
        }
    }

    private function markPairScrobbled(string $key): void
    {
        $this->scrobbledPairs[$key] = true;
        while (count($this->scrobbledPairs) > self::MAX_START_CACHE) {
            array_shift($this->scrobbledPairs);
        }
    }

    /**
     * LRU touch: a verdict lookup proves the entry is live, so it moves to
     * the young end before any eviction pass can reach it.
     */
    private function touchScrobbledPair(string $key): void
    {
        unset($this->scrobbledPairs[$key]);
        $this->scrobbledPairs[$key] = true;
    }

    /**
     * Handle `phlix.playback.stopped` — scrobbles when Last.fm's official
     * `>30s AND >50%` rule is satisfied.
     *
     * The rule is enforced here (the underlying {@see LastfmApi::scrobble()}
     * does no gating of its own).
     *
     * Twin of the started path: full `Throwable` containment — a scrobble
     * failure must never surface in
     * the user's stop-request flow.
     */
    public function onPlaybackStopped(PlaybackStopped $event): void
    {
        try {
            $this->handlePlaybackStopped($event);
        } catch (\Throwable $t) {
            $this->logHookFailure('playback.stopped', $event->userId, $t);
        }
    }

    /**
     * Log one containment warning for a failed playback hook.
     *
     * Context carries only exception class/message + user UUID (the
     * session key is request-side state and is deliberately absent; the
     * message is bounded at the boundary — {@see LogSafety::boundedMessage}
     * — because the host connection's emulated prepares can re-materialize
     * bound values into SQL exception text).
     */
    private function logHookFailure(string $hook, string $userId, \Throwable $t): void
    {
        $this->logger->warning('Last.fm playback hook failed', [
            'hook'      => $hook,
            'user_id'   => $userId,
            'exception' => get_class($t),
            'error'     => LogSafety::boundedMessage($t),
        ]);
    }

    private function handlePlaybackStopped(PlaybackStopped $event): void
    {
        // S-lastfm-018 (phlix-lastfm-019): arm ONE wall-clock budget for the
        // whole event before anything dispatches. Both the drain replay and
        // the live submission carry it into their API call as `$deadlineAt`,
        // so the transport clamps each await to the remainder and a dispatch
        // after the clock is spent is declined outright — the handler's
        // blocking time is capped by EVENT_WALL_CLOCK_SECONDS, a composed
        // wall clock, instead of "the 2 s admission window plus whatever each
        // in-flight request wanted to take".
        $this->eventBudgetUntil = LastfmApi::monotonicSeconds() + self::EVENT_WALL_CLOCK_SECONDS;

        // Circuit breaker (020): while open, a stop event dispatches
        // NOTHING — no drain replays, no live attempt. The gate runs
        // before any queue or claim touch, so queued work survives the
        // window untouched and unmarked pairs re-admit after it.
        if ($this->scrobbleBreakerBlocks()) {
            $this->logger->debug('Last.fm scrobble dispatch skipped: circuit breaker open', [
                'user_id' => $event->userId,
            ]);
            return;
        }
        if (!$this->ensureSchema()) {
            // Cached not-ready verdict (026): dispatching against a known-
            // missing schema replays the failure; queued work simply waits
            // for the window, exactly as under the breaker.
            return;
        }

        // Hoisted verdict (033): the pair dedupe rides ONLY on the state
        // this check itself needs — the durable claim row or the in-process
        // marker maps — and runs before the session SELECT and the track
        // resolver. A repeat stop for a decided (or still-outstanding) pair
        // therefore returns on one cheap check instead of paying ~4 DB
        // round-trips for a submission that can never happen. Honest cost:
        // such a repeat stop also returns BEFORE the replay leg below,
        // deferring other users' queued submissions to the next event that
        // passes the dedupe — accepted because the durable queue (S-03)
        // keeps nothing waiting on this path.
        $pairKey = $event->sessionId . '|' . $event->mediaItemId;
        $store = $this->state;

        if ($store !== null) {
            try {
                $claimState = $store->readClaimState($event->sessionId, $event->mediaItemId);
            } catch (\Throwable $t) {
                $this->logger->warning('Last.fm scrobble state store unavailable — falling back to in-process state', [
                    'hook'      => 'playback.stopped',
                    'user_id'   => $event->userId,
                    'exception' => get_class($t),
                    'error'     => LogSafety::boundedMessage($t),
                ]);
                $claimState = null;
                $store = null; // this event runs the in-process law only
            }
            if ($claimState === 'done' || $claimState === 'terminal') {
                $this->logger->debug('Last.fm scrobble skipped: pair already scrobbled', [
                    'media_item_id' => $event->mediaItemId,
                ]);
                return;
            }
            if ($claimState === 'queued' || $claimState === 'submitting') {
                $this->logger->debug('Last.fm scrobble skipped: pair has an outstanding submission awaiting replay', [
                    'media_item_id' => $event->mediaItemId,
                ]);
                return;
            }
        } else {
            if (isset($this->scrobbledPairs[$pairKey])) {
                $this->touchScrobbledPair($pairKey);
                $this->logger->debug('Last.fm scrobble skipped: pair already scrobbled', [
                    'media_item_id' => $event->mediaItemId,
                ]);
                return;
            }
            if (isset($this->queuedPairs[$pairKey])) {
                $this->logger->debug('Last.fm scrobble skipped: pair has an outstanding submission awaiting replay', [
                    'media_item_id' => $event->mediaItemId,
                ]);
                return;
            }
            if (isset($this->inFlightDeferred[$pairKey])) {
                $this->logger->debug('Last.fm scrobble skipped: deferred submission awaits its verdict', [
                    'media_item_id' => $event->mediaItemId,
                ]);
                return;
            }
        }

        // Session eligibility gate, memoized negative (022): an unconnected
        // user's stop answers from the cache after the first miss inside
        // the window, and pays for NOTHING on a miss — no replay leg, no
        // live dispatch, no track resolve.
        $session = $this->sessionFor($event->userId);
        if ($session === null) {
            return;
        }

        // Replay due transients AFTER the eligibility gate (004: one user's
        // stop must never serve another user's retries on the request path
        // before we even know this user can scrobble). The queue still rides
        // on real stop events — no timer/worker is needed (scrobbles carry
        // explicit timestamps; Last.fm dedups, late arrival is spec-legal) —
        // but each event admits at most MAX_DRAIN_PER_EVENT replay under the
        // twin count + total-time budgets. A degraded store ($store === null
        // from the claim read above) runs this event's in-process law only.
        if ($store === null) {
            $this->drainRetryQueue();
        } else {
            $this->drainDurableClaims();
        }

        $track = $this->lookupTrack($event->mediaItemId);
        if ($track === null) {
            return;
        }
        $title = is_string($track['title'] ?? null) ? $track['title'] : null;
        $artist = is_string($track['artist'] ?? null) ? $track['artist'] : null;
        if ($title === null || $artist === null) {
            return;
        }

        $duration = is_int($track['duration_seconds'] ?? null) ? $track['duration_seconds'] : null;
        $album = is_string($track['album'] ?? null) ? $track['album'] : null;
        // Listened time, not playhead position: subtract where this session
        // started. An unknown start (never recorded here, nowhere durable)
        // refuses rather than crediting the raw playhead.

        $startTicks = 0;
        $startKnown = false;
        if (isset($this->startPositions[$pairKey])) {
            $startTicks = $this->startPositions[$pairKey];
            $ticks = $startTicks;
            unset($this->startPositions[$pairKey]);
            $this->startPositions[$pairKey] = $ticks; // LRU touch
            $startKnown = true;
        } elseif ($store !== null) {
            try {
                $stored = $store->lookupStart($event->sessionId, $event->mediaItemId);
            } catch (\Throwable $t) {
                $this->logger->warning('Last.fm scrobble state store unavailable — falling back to in-process state', [
                    'hook'      => 'playback.stopped',
                    'user_id'   => $event->userId,
                    'exception' => get_class($t),
                    'error'     => LogSafety::boundedMessage($t),
                ]);
                $stored = null;
                $store = null; // verdicts cannot be made durable without it
            }
            if ($stored !== null) {
                $startTicks = $stored['start_ticks'];
                $startKnown = true;
            }
        }

        if (!$startKnown) {
            $playheadSeconds = PlaybackTicks::toSeconds(max(0, $event->finalPositionTicks));
            if ($this->meetsScrobbleRules($duration, $playheadSeconds)) {
                $this->logger->warning('Last.fm scrobble refused: start offset unknown — refusing to credit the full playhead', [
                    'user_id'          => $event->userId,
                    'media_item_id'    => $event->mediaItemId,
                    'playhead_seconds' => $playheadSeconds,
                ]);
            } else {
                $this->logger->debug('Last.fm scrobble skipped: rule not satisfied', [
                    'media_item_id'        => $event->mediaItemId,
                    'duration_seconds'     => $duration,
                    'played_seconds'       => $playheadSeconds,
                    'min_duration_seconds' => self::MIN_DURATION_SECONDS,
                    'min_played_fraction'  => self::MIN_PLAYED_FRACTION,
                ]);
            }
            return;
        }

        $playedSeconds = PlaybackTicks::toSeconds(max(0, $event->finalPositionTicks - $startTicks));

        if (!$this->meetsScrobbleRules($duration, $playedSeconds)) {
            $this->logger->debug('Last.fm scrobble skipped: rule not satisfied', [
                'media_item_id'        => $event->mediaItemId,
                'duration_seconds'     => $duration,
                'played_seconds'       => $playedSeconds,
                'min_duration_seconds' => self::MIN_DURATION_SECONDS,
                'min_played_fraction'  => self::MIN_PLAYED_FRACTION,
            ]);
            return;
        }

        // Last.fm wants the listen-start moment: anchor it to the listened
        // seconds, not to the playhead position.
        $startedAt = time() - $playedSeconds;
        $sessionKey = $session['session_key'];

        if ($store !== null) {
            try {
                $won = $store->claimPair(
                    $event->sessionId,
                    $event->mediaItemId,
                    $event->userId,
                    $sessionKey,
                    $title,
                    $artist,
                    $album,
                    $startedAt,
                );
            } catch (\Throwable $t) {
                // Durable dedupe is unavailable and cross-worker state is
                // unknowable — skip the submission conservatively; the next
                // event retries. A false submit is the worse failure.
                $this->logger->warning('Last.fm scrobble state store unavailable — submission skipped', [
                    'user_id'       => $event->userId,
                    'media_item_id' => $event->mediaItemId,
                    'exception'     => get_class($t),
                    'error'         => LogSafety::boundedMessage($t),
                ]);
                return;
            }
            if (!$won) {
                $this->logger->debug('Last.fm scrobble skipped: pair claimed concurrently', [
                    'media_item_id' => $event->mediaItemId,
                ]);
                return;
            }
        }

        // S-lastfm-018 (phlix-lastfm-019): the event's wall-clock budget is
        // shared by the drain leg above and this live submission. A drain
        // that consumed it declines the live scrobble rather than starting a
        // second full-budget request on the same callback: nothing marked the
        // pair, so a later stop re-admits it under a fresh window. The durable
        // claim this event already won is handed back first — an unanswered
        // `submitting` row is exactly the loss r1-minor-2 exists to prevent.
        if (self::eventBudgetSpent($this->eventBudgetUntil, LastfmApi::monotonicSeconds())) {
            if ($store !== null) {
                try {
                    $store->releaseClaim($event->sessionId, $event->mediaItemId);
                } catch (\Throwable) {
                }
            }
            $this->logger->debug('Last.fm scrobble skipped: event budget spent — the pair re-admits on a later stop', [
                'user_id'        => $event->userId,
                'media_item_id'  => $event->mediaItemId,
                'budget_seconds' => self::EVENT_WALL_CLOCK_SECONDS,
            ]);

            return;
        }

        $liveDeadlineAt = $this->dispatchDeadline();
        // Fire-and-forget leg (004): a seam that takes ownership returns
        // here and completes through the EXACT verdict table below, off
        // the request path. Process-local mode arms an in-flight marker
        // so a repeat stop dedupes while the submission is pending;
        // durable mode carries that role through the claim row's
        // `submitting` state (token 0 — no process marker, the late
        // verdict always settles onto the row: the store's per-pair
        // update law is unchanged).
        $deferredToken = 0;
        if ($store === null) {
            $this->deferredSubmissionSequence++;
            $deferredToken = $this->deferredSubmissionSequence;
        }
        if ($this->attemptDeferred([
            'method'      => 'scrobble',
            'session_key' => (string) $sessionKey,
            'track'       => $title,
            'artist'      => $artist,
            'album'       => $album,
            'timestamp'   => $startedAt,
            'deadline_at' => $liveDeadlineAt,
        ], function (?\Throwable $t, ?LastfmOutcome $outcome) use (
            $store,
            $pairKey,
            $deferredToken,
            $event,
            $sessionKey,
            $title,
            $artist,
            $album,
            $startedAt
        ): void {
            $this->completeDeferredScrobble($t, $outcome, $store, $pairKey, $deferredToken, $event, (string) $sessionKey, (string) $title, (string) $artist, $album, $startedAt);
        })) {
            if ($store === null) {
                $this->inFlightDeferred[$pairKey] = $deferredToken;
                while (count($this->inFlightDeferred) > self::MAX_START_CACHE) {
                    array_shift($this->inFlightDeferred);
                }
            }
            return;
        }

        try {
            $outcome = $this->api->scrobble(
                $sessionKey,
                $title,
                $artist,
                $album,
                $startedAt,
                $liveDeadlineAt,
            );
        } catch (\Throwable $t) {
            // A throw out of the transport is the loudest possible transient
            // failure — it feeds the breaker before the containment boundary.
            $this->noteTransientScrobbleFailure();
            if ($store !== null) {
                // The submission did not complete: release the claim so the
                // pair re-admits on the next stop instead of waiting out
                // the store TTL. Release failure is tolerated — the row
                // expires on its own.
                try {
                    $store->releaseClaim($event->sessionId, $event->mediaItemId);
                } catch (\Throwable) {
                }
            }
            throw $t;
        }
        $this->applyScrobbleVerdict(
            $outcome,
            $store,
            $pairKey,
            (string) $event->sessionId,
            (string) $event->mediaItemId,
            (string) $event->userId,
            (string) $sessionKey,
            (string) $title,
            (string) $artist,
            $album,
            $startedAt,
        );
    }

    /**
     * Settle the verdict of a DEFERRED scrobble submission (004) — the
     * completion callback the dispatch seam promises to fire exactly once.
     *
     * Token guard first: in process-local mode a marker whose token no
     * longer matches means a newer start (or a re-submission after one)
     * superseded this attempt — its verdict describes the past session,
     * so it is discarded rather than written into dedupe memory (applying
     * it could falsely suppress the fresher listen, the exact inversion
     * start-re-arm guards). Durable mode carries no marker (token 0): the
     * verdict always settles onto the pair's claim row, whose TTL +
     * per-pair update law is unchanged from the inline path.
     *
     * A null outcome is the transport-error arm: no rethrow — the handler
     * already returned, there is no catcher on this path — so it mirrors
     * what the inline catch did in order: breaker credit, claim release,
     * loud warning.
     *
     * A {@see AsyncTaskDropped} throwable with a null outcome is the third
     * arm (S-lastfm-017): the generation token cancelled the submission
     * before it fired, so it settles like a declined spawn — marker cleared,
     * claim released, no breaker credit, debug not warning.
     */
    private function completeDeferredScrobble(
        ?\Throwable $t,
        ?LastfmOutcome $outcome,
        ?LastfmPlaybackStateStore $store,
        string $pairKey,
        int $token,
        PlaybackStopped $event,
        string $sessionKey,
        string $title,
        string $artist,
        ?string $album,
        int $startedAt,
    ): void {
        if ($token !== 0 && ($this->inFlightDeferred[$pairKey] ?? null) !== $token) {
            $this->logger->debug('Last.fm deferred scrobble verdict discarded: submission superseded', [
                'media_item_id' => $event->mediaItemId,
            ]);
            return;
        }
        if ($token !== 0) {
            unset($this->inFlightDeferred[$pairKey]);
        }
        if ($t instanceof AsyncTaskDropped) {
            // S-lastfm-017: the submission was dropped by its generation
            // token BEFORE the request was made — nothing reached Last.fm, so
            // this is not a failed scrobble. It takes the same shape as a
            // declined spawn (the law buildDeferredDispatch() states): no
            // breaker credit, no warning line, and the pair re-admits — the
            // marker the token guard above just cleared, plus a claim release
            // in durable mode so the row returns to `queued` for any worker's
            // next drain instead of idling out under the store TTL. That is
            // the documented lifecycle of durable state across a disable (see
            // LastfmPlugin::onDisable()), and the listen is not lost.
            if ($store !== null) {
                try {
                    $store->releaseClaim($event->sessionId, $event->mediaItemId);
                } catch (\Throwable) {
                }
            }
            $this->logger->debug('Last.fm deferred scrobble dropped by generation before dispatch', [
                'user_id'       => $event->userId,
                'media_item_id' => $event->mediaItemId,
                'reason'        => LogSafety::boundedMessage($t),
            ]);

            return;
        }
        if ($outcome === null) {
            $this->noteTransientScrobbleFailure();
            if ($store !== null) {
                try {
                    $store->releaseClaim($event->sessionId, $event->mediaItemId);
                } catch (\Throwable) {
                }
            }
            $this->logger->warning('Last.fm deferred scrobble transport failed', [
                'user_id'   => $event->userId,
                'exception' => $t !== null ? get_class($t) : 'unknown',
                'error'     => $t !== null ? LogSafety::boundedMessage($t) : 'no outcome reported',
            ]);
            return;
        }
        $this->applyScrobbleVerdict(
            $outcome,
            $store,
            $pairKey,
            (string) $event->sessionId,
            (string) $event->mediaItemId,
            (string) $event->userId,
            $sessionKey,
            $title,
            $artist,
            $album,
            $startedAt,
        );
    }

    /**
     * The scrobble verdict table — every consequence of a settled outcome
     * (success marks, failures log + classify, transients queue, terminals
     * suppress). Moved verbatim out of {@see self::handlePlaybackStopped()}
     * so the inline submission and the deferred completion (004) share one
     * SSOT; the inline path's semantics are unchanged.
     *
     * Durable verdict writes are per-pair row updates; a late verdict
     * landing after a new start deleted the row simply updates zero rows
     * (pre-existing store law, cross-worker as much as cross-attempt).
     */
    private function applyScrobbleVerdict(
        LastfmOutcome $outcome,
        ?LastfmPlaybackStateStore $store,
        string $pairKey,
        string $sessionId,
        string $mediaItemId,
        string $userId,
        string $sessionKey,
        string $title,
        string $artist,
        ?string $album,
        int $startedAt,
    ): void {
        $this->recordScrobbleOutcome($outcome);
        // Twin of the now-playing path: failed submissions are logged,
        // never dropped.
        if ($outcome->success) {
            if ($store !== null) {
                try {
                    $store->markDone($sessionId, $mediaItemId);
                } catch (\Throwable $t) {
                    // The API ACCEPTED the scrobble but the durable verdict
                    // did not land — and the fallback used to be
                    // `markPairScrobbled($pairKey)`, a map the durable
                    // head-gate NEVER reads (phlix-lastfm-020): it bought
                    // nothing. The cure acts on the ROW: re-queue it with
                    // its attempts spent, so the next drain replays the
                    // SAME persisted tuple — same timestamp, Last.fm-dedup
                    // harmless — and whatever answer lands then writes. A
                    // re-queue that also throws leaves the row
                    // `submitting`, where the stale-`submitting` reclaim
                    // window (LastfmPlaybackStateStore::
                    // STALE_SUBMITTING_SECONDS) returns it to a later drain
                    // instead of the 24 h TTL — the loss this step exists
                    // to close. Never a crash path.
                    $this->logger->warning('Last.fm scrobble accepted but the durable done-mark failed — the row is re-queued for a dedupe-safe replay', [
                        'hook'      => 'scrobble.mark-done',
                        'user_id'   => $userId,
                        'exception' => get_class($t),
                        'error'     => LogSafety::boundedMessage($t),
                    ]);
                    try {
                        $store->markQueued(
                            $sessionId,
                            $mediaItemId,
                            self::MAX_SCROBBLE_ATTEMPTS,
                            (int) ceil(self::retryBackoffSeconds(null)),
                        );
                    } catch (\Throwable) {
                        // Store still down: the reclaim window is the
                        // documented backstop — nothing to add to the
                        // warning that already fired.
                    }
                }
            } else {
                $this->markPairScrobbled($pairKey);
            }
            return;
        }
        $this->logger->warning('Last.fm scrobble submission failed', $outcome->logContext() + [
            'user_id' => $userId,
        ]);
        if ($outcome->isInvalidSignature()) {
            $this->warnInvalidSignatureConfig($outcome, 'scrobble', $userId);
        }
        if ($outcome->isInvalidSession()) {
            // Snapshot-qualified purge (phlix-lastfm-015): only the key this
            // submission used may be deleted, never a credential rotated
            // during the round-trip.
            $this->purgeSessionIfInvalid($outcome, $userId, $sessionKey);
            return;
        }
        // A transient failure is NOT the end of the story — queue the
        // submission for replay (attempt 1 spent). Queueing deliberately
        // does NOT mark the pair: a lost queue entry must re-admit, not
        // hide behind a suppression the submission never earned (018).
        if ($outcome->transient) {
            if ($store !== null) {
                try {
                    // A DELAY, never a PHP epoch (phlix-lastfm-014): the
                    // store stamps the maturity on the DB clock the due
                    // test reads, so host-vs-mysqld skew cannot park the
                    // row out of reach or jump it ahead of its backoff.
                    $store->markQueued(
                        $sessionId,
                        $mediaItemId,
                        1,
                        (int) ceil(self::retryBackoffSeconds($outcome->retryAfterSeconds)),
                    );
                } catch (\Throwable $t) {
                    $this->logger->warning('Last.fm scrobble state store unavailable — queue entry lost', [
                        'user_id'       => $userId,
                        'media_item_id' => $mediaItemId,
                        'exception'     => get_class($t),
                        'error'         => LogSafety::boundedMessage($t),
                    ]);
                    // Release so the pair re-admits on the next stop.
                    try {
                        $store->releaseClaim($sessionId, $mediaItemId);
                    } catch (\Throwable) {
                    }
                    return;
                }
                $this->logger->warning('Last.fm scrobble queued for retry', [
                    'user_id'             => $userId,
                    'attempt'             => 1,
                    'retry_after_seconds' => $outcome->retryAfterSeconds,
                    'durable'             => true,
                ]);
                return;
            }
            $this->enqueueScrobble([
                'user_id'       => $userId,
                'media_item_id' => $mediaItemId,
                'session_key'   => $sessionKey,
                'track'       => $title,
                'artist'      => $artist,
                'album'       => $album,
                'timestamp'   => $startedAt,
                'attempts'    => 1,
                'not_before'  => LastfmApi::monotonicSeconds() + self::retryBackoffSeconds($outcome->retryAfterSeconds),
                'pair_key'    => $pairKey,
            ]);
            $this->queuedPairs[$pairKey] = true;
            $this->logger->warning('Last.fm scrobble queued for retry', [
                'user_id'            => $userId,
                'attempt'            => 1,
                'retry_after_seconds' => $outcome->retryAfterSeconds,
                'queue_size'         => count($this->scrobbleRetryQueue),
            ]);
            return;
        }
        // Terminal rejection (019): mark the pair so repeat stops do not
        // re-dispatch a doomed track forever. The one warning already fired
        // above; every later repeat is a debug skip.
        if ($store !== null) {
            try {
                $store->markTerminal($sessionId, $mediaItemId);
            } catch (\Throwable $t) {
                // Same law as the accepted-mark catch above
                // (phlix-lastfm-020): the durable head-gate reads the ROW,
                // never the in-process map, so `markPairScrobbled` here
                // suppressed nothing — the pair would have re-submitted on
                // every stop until the TTL. Re-queue the row instead: the
                // next drain replays the same tuple, and the wire's own
                // verdict (rejected again → terminal, store now healthy →
                // terminal) settles it; attempts are pre-spent so the
                // replay cannot loop. A re-queue that also throws leaves
                // the row to the stale-`submitting` reclaim window.
                $this->logger->warning('Last.fm scrobble terminal-mark failed — the row is re-queued to settle its verdict on replay', [
                    'hook'      => 'scrobble.mark-terminal',
                    'user_id'   => $userId,
                    'exception' => get_class($t),
                    'error'     => LogSafety::boundedMessage($t),
                ]);
                try {
                    $store->markQueued(
                        $sessionId,
                        $mediaItemId,
                        self::MAX_SCROBBLE_ATTEMPTS,
                        (int) ceil(self::retryBackoffSeconds(null)),
                    );
                } catch (\Throwable) {
                    // Store still down: the reclaim window is the
                    // documented backstop.
                }
            }
        } else {
            $this->markPairScrobbled($pairKey);
        }
    }

    /**
     * Seconds to wait before replaying a queued scrobble.
     *
     * An absent hint takes the floor {@see self::DEFAULT_RETRY_BACKOFF_SECONDS}
     * on EVERY path — including the first queueing (020: the old call-site
     * `0.0` made a 429 without Retry-After immediately due, re-trying on the
     * very next stop event). A hint above
     * {@see LastfmApi::MAX_RETRY_AFTER_SECONDS} is not trusted: it falls back
     * to the default instead of parking the job for as long as the server
     * claims. Every delay then carries the upward-only jitter factor of
     * {@see self::backoffJitterFactor()} — waits only GROW, so a server hint
     * stays honoured and the floor is never undercut, while a ~14-worker
     * fleet recovering from one brownout spreads its replays instead of
     * re-arriving on identical boundaries.
     */
    private static function retryBackoffSeconds(?int $retryAfterSeconds): float
    {
        $base = $retryAfterSeconds === null
            || $retryAfterSeconds > LastfmApi::MAX_RETRY_AFTER_SECONDS
            ? self::DEFAULT_RETRY_BACKOFF_SECONDS
            : (float) $retryAfterSeconds;

        return $base * self::backoffJitterFactor();
    }

    /**
     * Uniform multiplicative jitter drawn from
     * [1.0, {@see self::BACKOFF_JITTER_MAX_MULTIPLIER}] (documented bounds,
     * 020). A separate seam so the band is directly testable.
     */
    private static function backoffJitterFactor(): float
    {
        return 1.0 + ((float) mt_rand() / (float) mt_getrandmax())
            * (self::BACKOFF_JITTER_MAX_MULTIPLIER - 1.0);
    }

    /**
     * Pure window decision of the circuit breaker (020) — the pacing-law
     * twin of {@see LastfmApi::paceWaitSeconds()}: dispatch is blocked while
     * $now lies strictly before $openUntil; at or after the instant the
     * window elapses the next event is the documented half-open trial.
     * 0.0 means the breaker has never opened.
     */
    private static function breakerBlocks(float $openUntil, float $now): bool
    {
        return $openUntil > 0.0 && $now < $openUntil;
    }

    /**
     * Is the per-process scrobble breaker currently suspending dispatch?
     * On window expiry resets the state so the event that re-admits starts
     * a fresh streak (half-open trial), re-tripping immediately if it fails
     * N times again.
     */
    private function scrobbleBreakerBlocks(): bool
    {
        $now = LastfmApi::monotonicSeconds();
        if (self::breakerBlocks($this->breakerOpenUntil, $now)) {
            return true;
        }
        if ($this->breakerOpenUntil > 0.0) {
            $this->breakerOpenUntil = 0.0;
            $this->consecutiveTransientFailures = 0;
        }
        return false;
    }

    /**
     * Pure total-time deadline seam (021), pacing-test twin of
     * {@see self::breakerBlocks()}: the drain window is spent once the
     * monotonic now REACHES the armed deadline instant; a 0.0 value is the
     * unarmed sentinel and never reads as spent.
     */
    private static function drainDeadlineReached(float $deadlineAt, float $now): bool
    {
        return $deadlineAt > 0.0 && $now >= $deadlineAt;
    }

    /**
     * The absolute monotonic deadline the CURRENT event's dispatches must
     * honour (S-lastfm-018), or null when no budget is armed. Pass
     * `$drainLeg = true` from a replay: the drain takes the TIGHTER of the
     * event clock and the {@see self::MAX_DRAIN_SECONDS} window its own entry
     * armed, which is what makes that window a wall clock over the await and
     * not just over admission. A live leg takes the event clock, so the
     * submission this user just earned still has a full request to finish in.
     * Both compose from the same constants, and the per-drain 021 deadline is
     * re-stamped only when a drain runs — reading it on a start event that
     * never drained would be stale, which is why the event clock is armed at
     * handler entry instead.
     */
    private function dispatchDeadline(bool $drainLeg = false): ?float
    {
        $event = $this->eventBudgetUntil > 0.0 ? $this->eventBudgetUntil : null;
        if (!$drainLeg) {
            return $event;
        }

        return $this->drainDeadlineAt > 0.0
            ? ($event === null ? $this->drainDeadlineAt : min($event, $this->drainDeadlineAt))
            : $event;
    }

    /**
     * Pure budget-spent seam (S-lastfm-018), pacing-test twin of
     * {@see self::drainDeadlineReached()}: the event's wall-clock budget is
     * spent once the monotonic now REACHES the armed instant; the 0.0 unarmed
     * sentinel never reads as spent. The legs keying their skip on this are
     * the live scrobble (the pair re-admits on a later stop) and the
     * now-playing status — an ephemeral post is never worth a request the
     * event can no longer pay for.
     */
    private static function eventBudgetSpent(float $budgetUntil, float $now): bool
    {
        return $budgetUntil > 0.0 && $now >= $budgetUntil;
    }

    /**
     * Feed one typed scrobble verdict into the breaker (020): a transient
     * failure extends the streak, anything the API ANSWERED with (accepted
     * or terminal, including a dead session) proves the endpoint is alive
     * and resets it.
     */
    private function recordScrobbleOutcome(LastfmOutcome $outcome): void
    {
        if (!$outcome->transient || $outcome->isInvalidSession()) {
            $this->consecutiveTransientFailures = 0;
            return;
        }
        $this->noteTransientScrobbleFailure();
    }

    /**
     * Count one transient scrobble failure; crossing the threshold opens
     * the window with exactly one warning (no credential material — counts
     * and constants only).
     */
    private function noteTransientScrobbleFailure(): void
    {
        $this->consecutiveTransientFailures++;
        if (
            $this->consecutiveTransientFailures === self::BREAKER_FAILURE_THRESHOLD
            && $this->breakerOpenUntil <= 0.0
        ) {
            $this->breakerOpenUntil = LastfmApi::monotonicSeconds() + self::BREAKER_COOLDOWN_SECONDS;
            $this->logger->warning('Last.fm scrobble circuit breaker open — dispatch paused after consecutive transient failures', [
                'failures'         => self::BREAKER_FAILURE_THRESHOLD,
                'cooldown_seconds' => (int) self::BREAKER_COOLDOWN_SECONDS,
            ]);
        }
    }

    /**
     * Replay due entries of the transient retry queue (in-process mode).
     *
     * Budgeted on twin budgets per event (021): at most
     * {@see self::MAX_DRAIN_PER_EVENT} dispatches AND at most
     * {@see self::MAX_DRAIN_SECONDS} of monotonic time, so a long or SLOW
     * outage cannot turn one stop event into a blocking burst; immature
     * jobs (Retry-After not elapsed) and any work past either bound stay
     * queued untouched. Runs inside the
     * `Throwable` containment boundary of the stop handler.
     */
    private function drainRetryQueue(): void
    {
        if ($this->scrobbleRetryQueue === []) {
            return;
        }
        $pending = array_values($this->scrobbleRetryQueue);
        $this->scrobbleRetryQueue = [];
        $budget = self::MAX_DRAIN_PER_EVENT;
        $this->drainDeadlineAt = LastfmApi::monotonicSeconds() + self::MAX_DRAIN_SECONDS;
        $now = LastfmApi::monotonicSeconds();
        // Users whose session was purged by an EARLIER job in this swapped-out
        // batch (phlix-lastfm-014): dropQueuedForUser only sees the live
        // property, which the swap just emptied, so remaining same-user jobs
        // in $pending would dispatch doomed calls against the just-deleted
        // key — each re-triggering the purge and burning pace budget.
        $purgedDuringDrain = [];

        // S-lastfm-025 (phlix-lastfm-039): the swap-out above made every
        // pending job invisible to the rest of the class — a throw from one
        // job's dispatch or settle (a hostile mock today, a fatal inside
        // settle tomorrow) used to destroy the WHOLE swapped-out batch,
        // including the job that threw. The unanswered tail rides back
        // untouched — attempts, maturity and pair markers were never
        // settled, so a later event replays them honestly — and the throw
        // is re-raised so the stop handler's containment still logs it once.
        // A job whose settle already re-queued it (the transient arm) sits
        // behind the current index and is never double-added.
        $index = 0;
        try {
            foreach ($pending as $job) {
                $index++;
                if (isset($purgedDuringDrain[$job['user_id']])) {
                    // The job is LOST with its session, so its marker must go
                    // too (018: suppression must not outlive the queue entry).
                    if (isset($job['pair_key'])) {
                        unset($this->queuedPairs[$job['pair_key']]);
                    }
                    $this->logger->debug('Last.fm queued scrobble dropped: session purged mid-drain', [
                        'user_id'       => $job['user_id'],
                        'media_item_id' => $job['media_item_id'],
                    ]);
                    continue;
                }
                if (
                    $budget <= 0
                    || self::drainDeadlineReached($this->drainDeadlineAt, LastfmApi::monotonicSeconds())
                    || $job['not_before'] > $now
                ) {
                    // Over either budget (or not yet mature): the job waits for
                    // a later event with attempts and maturity untouched.
                    $this->scrobbleRetryQueue[] = $job;
                    continue;
                }
                $budget--;
                // S-lastfm-018 (phlix-lastfm-019): the admitted replay carries the
                // stop event's remaining wall-clock budget as an absolute
                // deadline, and where the async transport is live it is handed to
                // the dispatch seam — the drain no longer awaits a full request
                // inline on the event-loop callback. A seam that is absent or
                // declines runs the inline replay, whose transport clamps its own
                // wait to the same deadline. `true` asks for the TIGHT clamp: the
                // replay's await is bounded by MAX_DRAIN_SECONDS itself, which is
                // what turns that window from an admission gate into a wall clock.
                $deadlineAt = $this->dispatchDeadline(true);
                if ($this->attemptDeferred([
                    'method'      => 'scrobble',
                    'session_key' => (string) $job['session_key'],
                    'track'       => $job['track'],
                    'artist'      => $job['artist'],
                    'album'       => $job['album'],
                    'timestamp'   => $job['timestamp'],
                    'deadline_at' => $deadlineAt,
                ], function (?\Throwable $t, ?LastfmOutcome $outcome) use ($job, &$purgedDuringDrain): void {
                    $this->settleDrainedScrobble($job, $outcome, $t, $purgedDuringDrain);
                })) {
                    continue;
                }
                $outcome = $this->api->scrobble(
                    $job['session_key'],
                    $job['track'],
                    $job['artist'],
                    $job['album'],
                    $job['timestamp'],
                    $deadlineAt,
                );
                $this->settleDrainedScrobble($job, $outcome, null, $purgedDuringDrain);
            }
        } catch (\Throwable $t) {
            // The throwing job and every pending job behind it never reached
            // a settle verdict — hand the whole unanswered tail back
            // untouched (attempts, maturity and markers as found; none lost)
            // and re-raise: the stop handler's containment boundary logs the
            // failure once, exactly as for any other hook throw. Jobs the
            // loop already answered sit behind $index and were placed by
            // their own legs, never here.
            $this->scrobbleRetryQueue = array_merge(
                $this->scrobbleRetryQueue,
                array_slice($pending, $index - 1),
            );

            throw $t;
        }
    }

    /**
     * Settle one drained (queued) scrobble's verdict — the in-process drain's
     * verdict table, shared by the inline replay and, since S-lastfm-018,
     * its deferred completion.
     *
     * Three arms, in the order the seam's contract states them:
     *  - a {@see AsyncTaskDropped} means the generation token cancelled the
     *    submission BEFORE it fired: nothing reached Last.fm, so the listen
     *    is not lost and not a failure — the job rides back to the queue with
     *    its attempts and marker untouched and the breaker is NOT credited
     *    (the declined-spawn law {@see LastfmPlugin::buildDeferredDispatch()}
     *    documents);
     *  - a null outcome without a drop is the transport arm: no typed verdict
     *    exists, so it settles as the loudest transient — a synthesized
     *    transient failure that spends one attempt and re-queues under the
     *    default backoff, exactly what the status-0 shape produced inline;
     *  - a typed outcome runs the table as written before this extraction.
     *
     * @param array{user_id:string,media_item_id:string,session_key:string,track:string,artist:string,album:?string,timestamp:int,attempts:int,not_before:float,pair_key?:string} $job
     * @param array<string, true> $purgedDuringDrain
     */
    private function settleDrainedScrobble(array $job, ?LastfmOutcome $outcome, ?\Throwable $t, array &$purgedDuringDrain): void
    {
        if ($t instanceof AsyncTaskDropped) {
            $this->enqueueScrobble($job);
            $this->logger->debug('Last.fm queued scrobble dropped by generation before dispatch — requeued untouched', [
                'user_id'       => $job['user_id'],
                'media_item_id' => $job['media_item_id'],
                'reason'        => LogSafety::boundedMessage($t),
            ]);

            return;
        }
        if ($outcome === null) {
            $outcome = LastfmOutcome::failure(
                null,
                $t !== null ? LogSafety::boundedMessage($t) : 'no outcome reported',
                true,
                null,
            );
        }

        $this->recordScrobbleOutcome($outcome);
        if ($outcome->success) {
            // The queue entry earned its verdict: mark completed (the
            // pair-key was carried by the live stop that queued it) and
            // release the marker.
            if (isset($job['pair_key'])) {
                $this->markPairScrobbled($job['pair_key']);
                unset($this->queuedPairs[$job['pair_key']]);
            }

            return;
        }
        $this->logger->warning('Last.fm queued scrobble attempt failed', $outcome->logContext() + [
            'user_id'  => $job['user_id'],
            'attempts' => $job['attempts'],
        ]);
        if ($outcome->isInvalidSignature()) {
            $this->warnInvalidSignatureConfig($outcome, 'drain', (string) $job['user_id']);
        }
        if ($outcome->isInvalidSession()) {
            if ($this->purgeSessionIfInvalid($outcome, $job['user_id'], $job['session_key'])) {
                $purgedDuringDrain[$job['user_id']] = true;
            }
            if (isset($job['pair_key'])) {
                unset($this->queuedPairs[$job['pair_key']]);
            }

            return;
        }
        if ($outcome->transient && $job['attempts'] < self::MAX_SCROBBLE_ATTEMPTS) {
            $job['attempts']++;
            $job['not_before'] = LastfmApi::monotonicSeconds()
                + self::retryBackoffSeconds($outcome->retryAfterSeconds);
            $this->enqueueScrobble($job);

            return;
        }
        if (isset($job['pair_key'])) {
            unset($this->queuedPairs[$job['pair_key']]);
        }
        if (!$outcome->transient) {
            // Permanent rejection (phlix-lastfm-020): this is the same
            // verdict the LIVE in-process path reaches in
            // applyScrobbleVerdict and the durable drain persists as
            // `markTerminal` — a doomed track must not re-dispatch on
            // every later stop, so the pair takes the terminal marker
            // (the start-re-arm law clears it for a genuinely new listen).
            // The old code fell through to the exhaustion line below,
            // which claimed "dropped after exhausting retries" for a job
            // that never exhausted anything, and left the pair unmarked so
            // the next stop re-submitted the doomed track — the in-process
            // half of the divergence this step closes.
            if (isset($job['pair_key'])) {
                $this->markPairScrobbled($job['pair_key']);
            }
            $this->logger->warning('Last.fm queued scrobble permanently rejected — the pair takes its terminal verdict', [
                'user_id'       => $job['user_id'],
                'attempts'      => $job['attempts'],
                'media_item_id' => $job['media_item_id'],
            ]);

            return;
        }
        // Transient exhaustion: the scrobble is LOST, so it must NOT stay
        // suppressed — clear the marker and let a future stop re-admit
        // honestly (018: suppression outliving the queue entry was the
        // bug). This is the one leg the "exhausting retries" line is true
        // of; it matches the durable drain, which persists the same
        // exhaustion verdict as `markTerminal` because its row IS the
        // suppression memory the TTL will age out.
        $this->logger->warning('Last.fm queued scrobble dropped after exhausting retries', [
            'user_id'       => $job['user_id'],
            'attempts'      => $job['attempts'],
            'media_item_id' => $job['media_item_id'],
            'max_attempts'  => self::MAX_SCROBBLE_ATTEMPTS,
        ]);
    }

    /**
     * Replay due claims from the durable queue (store mode).
     *
     * Rows survive worker death and restarts — any worker drains them.
     * Twin budgets per event (021, batched by 020): the batch is capped
     * at {@see self::MAX_DRAIN_PER_EVENT} due claims and the loop admits
     * no dispatch once the {@see self::MAX_DRAIN_SECONDS} window is spent.
     * Rows past the cap were never handed out, so they simply stay due;
     * rows this call DID hand out but will not dispatch (the window closed
     * mid-batch, phlix-lastfm-020) are handed BACK to `queued` cost-free —
     * attempts exactly as found and maturity reset to due-now on the
     * store's clock (the write is markQueued(..., 0), which stamps
     * UNIX_TIMESTAMP(): an over-budget skip is not a failure and must
     * stay replayable at once, and a caller-echoed epoch would violate
     * the -014 one-clock-domain law. The skipped head-of-batch rows
     * re-queue behind the older due rows on the next event — their order
     * is not preserved, their listen is. (Refusals
     * inside dueClaims are costed by the store's own law; a row this call
     * fails to ANSWER is costed by
     * {@see self::handBackUnansweredClaim()}.) A drain that stops on a
     * full batch logs the durable queue DEPTH first — the gauge that makes
     * the documented cap decision observable (a quiet host whose backlog
     * outruns min(batch, budget) loses rows to the TTL, and the operator
     * should see that coming).
     * Attempt semantics mirror {@see self::drainRetryQueue()}; the submit
     * tuple (session-key snapshot, timestamp) persisted at queueing time
     * makes the replay Last.fm-dedup-identical. A throw inside one row's
     * answer no longer costs the listen (r1 minor 2): the claim this call
     * flipped is handed back to `queued` with an attempt spent by
     * {@see self::handBackUnansweredClaim()}, because after the ownership
     * flip an un-answered claim is not merely pending — nothing ever
     * re-claims a `submitting` row until the stale-`submitting` reclaim
     * window (phlix-lastfm-020), so losing the answer delays the listen
     * for that whole window. Only a throw that outlives THAT write (the
     * store itself is unreachable) falls to the outer containment.
     */
    private function drainDurableClaims(): void
    {
        $store = $this->state;
        if ($store === null) {
            return;
        }
        try {
            $this->drainDeadlineAt = LastfmApi::monotonicSeconds() + self::MAX_DRAIN_SECONDS;
            $due = $store->dueClaims(self::MAX_DRAIN_PER_EVENT);
            if (count($due) >= self::MAX_DRAIN_PER_EVENT) {
                // The batch was full, so the queue may hold more than this
                // event can pay for — read the depth from the store's own
                // due predicate (phlix-lastfm-020/033) and announce it.
                // Best-effort: a depth probe that fails must never stop the
                // drain this call already owns rows of.
                try {
                    $depth = $store->queuedClaimCount();
                } catch (\Throwable) {
                    $depth = -1;
                }
                if ($depth !== 0) {
                    $this->logger->warning('Last.fm durable scrobble queue depth beyond this event\'s batch', [
                        'batch'          => self::MAX_DRAIN_PER_EVENT,
                        'due_remaining'  => $depth,
                        'budget_seconds' => self::MAX_DRAIN_SECONDS,
                    ]);
                }
            }
            // Same mid-batch law as the in-process drain (phlix-lastfm-014):
            // once a user's session is purged, their remaining due claims
            // this batch are doomed — skip dispatch, the purge already
            // wiped the user's claims via deleteClaimsForUser.
            $purgedDuringDrain = [];
            foreach ($due as $index => $job) {
                if (isset($purgedDuringDrain[$job['user_id']])) {
                    $this->logger->debug('Last.fm durable claim skipped: session purged mid-drain', [
                        'user_id'       => $job['user_id'],
                        'media_item_id' => $job['media_item_id'],
                    ]);
                    continue;
                }
                if (self::drainDeadlineReached($this->drainDeadlineAt, LastfmApi::monotonicSeconds())) {
                    // Window spent. Rows past the cap were never handed out
                    // by dueClaims, so they stay 'queued'; the rows this
                    // call DID hand out and will not dispatch are handed
                    // back now (phlix-lastfm-020) — left `submitting` they
                    // would idle until the stale-claim reclaim window,
                    // and a due row the drain merely outran has earned
                    // nothing: no attempt spent, and its maturity reset
                    // to due-now on the store's clock (markQueued's
                    // 0-delay stamps UNIX_TIMESTAMP(), never the found
                    // epoch).
                    $remaining = array_slice($due, $index);
                    foreach ($remaining as $skipped) {
                        try {
                            $store->markQueued(
                                $skipped['session_id'],
                                $skipped['media_item_id'],
                                $skipped['attempts'],
                                0,
                            );
                        } catch (\Throwable) {
                            // Store went down mid-hand-back: the row rides
                            // the reclaim window, and the outer containment
                            // below is what the next statement's failure
                            // will reach anyway.
                        }
                    }
                    $this->logger->debug('Last.fm durable claim drain stopped: total-time budget spent', [
                        'dispatched'     => $index,
                        'remaining'      => count($due) - $index,
                        'budget_seconds' => self::MAX_DRAIN_SECONDS,
                    ]);
                    break;
                }
                // r1 minor 2: the flip bought ownership BEFORE any of this,
                // so a throw anywhere below left the row `submitting` with
                // no verdict — nothing in the codebase re-claims a
                // `submitting` row, so the listen was LOST where pre-cure it
                // stayed `queued` and a later stop replayed it. Answering
                // one claim is therefore its own guarded leg, and its
                // failure hands the row back costed. A hand-back that itself
                // throws escapes to the outer containment, which is the
                // right verdict: the store is down, stop draining.
                // S-lastfm-018 (phlix-lastfm-019): the admitted replay carries
                // the stop event's remaining wall-clock budget as an absolute
                // deadline, and where the async transport is live it rides the
                // dispatch seam — the await parks in a coroutine instead of on
                // this event-loop callback. The answer block is the SAME
                // `answerDurableClaim()` either way; only its timing moves, and
                // the row's `submitting` state already carries an off-path
                // verdict across workers (the live-submission law of
                // handlePlaybackStopped), so deferring costs no durability.
                $deadlineAt = $this->dispatchDeadline(true);
                if ($this->attemptDeferred([
                    'method'      => 'scrobble',
                    'session_key' => (string) $job['session_key'],
                    'track'       => $job['track'],
                    'artist'      => $job['artist'],
                    'album'       => $job['album'],
                    'timestamp'   => $job['timestamp'],
                    'deadline_at' => $deadlineAt,
                ], function (?\Throwable $t, ?LastfmOutcome $outcome) use ($store, $job): void {
                    // Off-path: the inline guard below cannot wrap a callback
                    // that fires after this loop returned, so the deferred leg
                    // carries its own — an unanswered claim is handed back
                    // exactly as the inline throw does, and a hand-back that
                    // itself fails ages out under the store TTL.
                    try {
                        $this->answerDurableClaim($store, $job, $outcome, $t, []);
                    } catch (\Throwable $answerFailure) {
                        try {
                            $this->handBackUnansweredClaim($store, $job, $answerFailure);
                        } catch (\Throwable) {
                        }
                    }
                })) {
                    continue;
                }
                try {
                    $outcome = $this->api->scrobble(
                        $job['session_key'],
                        $job['track'],
                        $job['artist'],
                        $job['album'],
                        $job['timestamp'],
                        $deadlineAt,
                    );
                    if ($this->answerDurableClaim($store, $job, $outcome, null, $purgedDuringDrain)) {
                        $purgedDuringDrain[$job['user_id']] = true;
                    }
                } catch (\Throwable $t) {
                    $this->handBackUnansweredClaim($store, $job, $t);
                }
            }
        } catch (\Throwable $t) {
            $this->logger->warning('Last.fm scrobble state store unavailable — falling back to in-process state', [
                'hook'      => 'scrobble.drain',
                'exception' => get_class($t),
                'error'     => LogSafety::boundedMessage($t),
            ]);
        }
    }

    /**
     * Answer ONE claimed durable row with the verdict its dispatch produced
     * — the drain's verdict table, shared by the inline replay and, since
     * S-lastfm-018, its deferred completion.
     *
     * The arms mirror {@see self::settleDrainedScrobble()}: a
     * {@see AsyncTaskDropped} means nothing reached Last.fm, so the row is
     * released back to `queued` untouched with no breaker credit; a null
     * outcome without a drop is the transport arm and settles as the loudest
     * transient; a typed outcome runs the table as written before this
     * extraction. Store writes are NOT contained here — an unanswered claim
     * is the caller's guarded leg to hand back (r1 minor 2).
     *
     * @param array{session_id:string,media_item_id:string,user_id:string,session_key:string,track:string,artist:string,album:?string,timestamp:int,attempts:int} $job
     * @param array<string, true> $purgedDuringDrain
     *
     * @return bool TRUE when this answer purged the user's session — the
     *              caller records it in the mid-batch doomed-dispatch map.
     */
    private function answerDurableClaim(
        LastfmPlaybackStateStore $store,
        array $job,
        ?LastfmOutcome $outcome,
        ?\Throwable $t,
        array $purgedDuringDrain,
    ): bool {
        if ($t instanceof AsyncTaskDropped) {
            try {
                $store->releaseClaim($job['session_id'], $job['media_item_id']);
            } catch (\Throwable) {
            }
            $this->logger->debug('Last.fm durable claim dropped by generation before dispatch — row handed back', [
                'user_id'       => $job['user_id'],
                'media_item_id' => $job['media_item_id'],
                'reason'        => LogSafety::boundedMessage($t),
            ]);

            return false;
        }
        if ($outcome === null) {
            $outcome = LastfmOutcome::failure(
                null,
                $t !== null ? LogSafety::boundedMessage($t) : 'no outcome reported',
                true,
                null,
            );
        }

        $this->recordScrobbleOutcome($outcome);
        if ($outcome->success) {
            $store->markDone($job['session_id'], $job['media_item_id']);

            return false;
        }
        $this->logger->warning('Last.fm queued scrobble attempt failed', $outcome->logContext() + [
            'user_id'  => $job['user_id'],
            'attempts' => $job['attempts'],
        ]);
        if ($outcome->isInvalidSignature()) {
            $this->warnInvalidSignatureConfig($outcome, 'drain', (string) $job['user_id']);
        }
        if ($outcome->isInvalidSession()) {
            $purged = $this->purgeSessionIfInvalid($outcome, $job['user_id'], $job['session_key']);
            try {
                $store->releaseClaim($job['session_id'], $job['media_item_id']);
            } catch (\Throwable) {
            }

            return $purged;
        }
        if ($outcome->transient && $job['attempts'] < self::MAX_SCROBBLE_ATTEMPTS) {
            // The delay, not an epoch — see the DB-clock law on
            // LastfmPlaybackStateStore::markQueued()
            // (phlix-lastfm-014).
            $store->markQueued(
                $job['session_id'],
                $job['media_item_id'],
                $job['attempts'] + 1,
                (int) ceil(self::retryBackoffSeconds($outcome->retryAfterSeconds)),
            );

            return false;
        }
        // Terminal / exhausted (019 law): persist the suppression — the row
        // IS the dedupe memory here, and both verdicts mean "this pair
        // stops re-dispatching until the TTL ages it out" (phlix-lastfm-020
        // gives the in-process drain the same semantics through the
        // terminal marker). The WARNING carries NO track/artist (privacy
        // pins mirrored from the in-process drain), and now names WHICH
        // verdict closed the row — a permanent rejection never "exhausted
        // retries", and the old shared line said it had (lastfm-020).
        $store->markTerminal($job['session_id'], $job['media_item_id']);
        $this->logger->warning($outcome->transient
            ? 'Last.fm queued scrobble dropped after exhausting retries'
            : 'Last.fm queued scrobble permanently rejected — the row takes its terminal verdict', [
            'user_id'       => $job['user_id'],
            'attempts'      => $job['attempts'],
            'media_item_id' => $job['media_item_id'],
            'max_attempts'  => self::MAX_SCROBBLE_ATTEMPTS,
        ]);

        return false;
    }

    /**
     * Put a claim the drain took but could not answer back where a later
     * event can find it (r1 minor 2).
     *
     * The row lies `submitting` under this caller's flip with no verdict on
     * it, and `dueClaims()` reads `queued` only — left alone, the durable
     * queue loses the listen until the TTL deletes the row. So the hand-back
     * mirrors the transient-failure leg exactly: one attempt spent, a
     * backoff maturity, and the terminal verdict once the attempt budget is
     * gone (the same bounded life the wire gives a doomed pair, so a row
     * that throws on every event cannot occupy the queue forever).
     *
     * Every write here is predicated on `submitting` (phlix-lastfm-009), so
     * a claim that DID settle before the throw — the verdict landed and the
     * statement after it exploded — keeps that verdict: a hand-back can
     * never re-open a `done`.
     *
     * A hand-back that throws is deliberately NOT contained: that is the
     * store being unreachable, which is the outer leg's business.
     *
     * @param array{session_id:string, media_item_id:string, user_id:string, session_key:string, track:string, artist:string, album:?string, timestamp:int, attempts:int} $job
     */
    private function handBackUnansweredClaim(LastfmPlaybackStateStore $store, array $job, \Throwable $t): void
    {
        $attempts = $job['attempts'] + 1;
        $exhausted = $attempts >= self::MAX_SCROBBLE_ATTEMPTS;
        if ($exhausted) {
            $store->markTerminal($job['session_id'], $job['media_item_id']);
        } else {
            // A delay stamped on the DB clock, like every other
            // maturity this file hands the store (phlix-lastfm-014).
            $store->markQueued(
                $job['session_id'],
                $job['media_item_id'],
                $attempts,
                (int) ceil(self::retryBackoffSeconds(null)),
            );
        }

        // NO track/artist: the privacy pins of every other drain line.
        $this->logger->warning('Last.fm durable claim unanswered by the drain — the row keeps its remaining attempts', [
            'user_id'       => $job['user_id'],
            'media_item_id' => $job['media_item_id'],
            'attempts'      => $attempts,
            'max_attempts'  => self::MAX_SCROBBLE_ATTEMPTS,
            'verdict'       => $exhausted ? 'terminal' : 'queued',
            'exception'     => get_class($t),
            'error'         => LogSafety::boundedMessage($t),
        ]);
    }

    /**
     * Append to the bounded queue, evicting the oldest entry (loudly) past
     * the ceiling.
     *
     * @param array{user_id:string,media_item_id:string,session_key:string,track:string,artist:string,album:?string,timestamp:int,attempts:int,not_before:float,pair_key?:string} $job
     */
    private function enqueueScrobble(array $job): void
    {
        $this->scrobbleRetryQueue[] = $job;
        while (count($this->scrobbleRetryQueue) > self::MAX_RETRY_QUEUE_SIZE) {
            $evicted = array_shift($this->scrobbleRetryQueue);
            if (isset($evicted['pair_key'])) {
                // The evicted job is LOST — its marker must go too, or the
                // pair hides behind a suppression no queue entry backs (018).
                unset($this->queuedPairs[$evicted['pair_key']]);
            }
            $this->logger->warning('Last.fm scrobble retry queue overflow — oldest submission dropped', [
                'max_queue_size' => self::MAX_RETRY_QUEUE_SIZE,
            ]);
        }
    }

    /**
     * A dead credential's pending replays are dead too: drop the user's
     * queued jobs when their session is purged (markers go with them —
     * re-connection and a fresh start re-arm the pair).
     */
    private function dropQueuedForUser(string $userId): void
    {
        $this->scrobbleRetryQueue = array_values(array_filter(
            $this->scrobbleRetryQueue,
            function (array $job) use ($userId): bool {
                if ($job['user_id'] === $userId) {
                    if (isset($job['pair_key'])) {
                        unset($this->queuedPairs[$job['pair_key']]);
                    }
                    return false;
                }
                return true;
            },
        ));
    }

    /**
     * Queue dispositions for the disable-time disclosure
     * ({@see LastfmPlugin::onDisable()}) — one snapshot line, never throws:
     * the durable count is best-effort (null when the store is absent or
     * unreachable at that moment).
     *
     * @return array{in_process:int,durable_queued:int|null}
     */
    public function pendingDispositions(): array
    {
        $durable = null;
        if ($this->state !== null) {
            try {
                $durable = $this->state->queuedClaimCount();
            } catch (\Throwable) {
                $durable = null;
            }
        }
        return [
            'in_process'     => count($this->scrobbleRetryQueue),
            'durable_queued' => $durable,
        ];
    }

    /**
     * Loud, NON-destructive disclosure of the INVALID_SIGNATURE (code 13)
     * configuration fault (phlix-lastfm-005).
     *
     * A broken shared-secret pairing makes Last.fm reject EVERY call with
     * code 13 while the stored session remains valid — no reconnect can
     * heal it, so it must never reach the purge path. The line is logged at
     * ERROR level: it outranks routine per-event warnings precisely because
     * the fix is operator-visible configuration, and it is the single
     * terminal disclosure (the caller's own failure warning still fires;
     * nothing deletes credentials here).
     *
     * The scrobble circuit breaker (S-lastfm-06) stays coherent by
     * construction: code 13 is non-transient, and
     * {@see self::recordScrobbleOutcome()} resets the failure streak on any
     * non-transient outcome — this helper feeds nothing.
     */
    private function warnInvalidSignatureConfig(LastfmOutcome $outcome, string $hook, string $userId): void
    {
        $this->logger->error(
            'Last.fm INVALID_SIGNATURE — configured API secret pairing is broken; fix config, no reconnect can heal it; stored session NOT purged',
            $outcome->logContext() + ['hook' => $hook, 'user_id' => $userId]
        );
    }

    /**
     * Self-heal a permanently rejected session.
     *
     * When the API answers with an invalid-session envelope code, the
     * stored `session_key` will fail on EVERY future event: the plugin
     * keeps replaying a dead credential (log spam, rate-limit pressure)
     * while the host UI still shows the account connected. Deleting the
     * row stops the replay and flips the UI to disconnected (existence ==
     * connected is the host's read law); the user re-authenticates through
     * the normal Web Auth flow. Cleanup failure is contained locally with its
     * own warning — it must never replace the diagnostic that already
     * fired, and never throws into the `Throwable` boundary. The durable
     * claims wipe runs AFTER the reconnect warning and behind its own
     * containment, so a sick store cannot hide the operator-facing line;
     * any claims it strands expire on the store TTL.
     *
     * Replay-path guard: a queued job carries a session-key SNAPSHOT taken
     * at enqueue time. If the user reconnected since, the stored key was
     * rotated and the stale snapshot's rejection says nothing about the
     * fresh credential, so when `$staleSnapshotKey` differs from the stored
     * key the purge is skipped. Live callers now pass their own snapshot
     * too (phlix-lastfm-015), and the delete itself is key-qualified: even
     * if a rotation lands between the guard read and the DELETE, the
     * qualified statement closes the race in the database — the fresh
     * credential can never be removed by a stale-key purge.
     *
     * The return value drives the mid-drain doomed-dispatch stop
     * (phlix-lastfm-014): TRUE only when credentials were actually
     * removed, so drain loops can drop the purged user's remaining
     * same-batch jobs instead of dispatching them against a dead key.
     *
     * Trust note (LFM-13): the invalid-session verdict is trusted as
     * delivered by the API client, i.e. it depends on the TLS identity of
     * the Last.fm endpoint being verified by the transport (strict peer
     * verification). A spoofed endpoint could force a purge; the cost is a
     * reconnect, and no logic here compensates for it.
     *
     * @param string|null $staleSnapshotKey Session key the failing call used, when it may be older than the stored one (retry drain AND live calls); null only when no key is known.
     *
     * @return bool True when the stored session was actually deleted.
     */
    private function purgeSessionIfInvalid(LastfmOutcome $outcome, string $userId, ?string $staleSnapshotKey = null): bool
    {
        if (!$outcome->isInvalidSession()) {
            return false;
        }
        try {
            if ($staleSnapshotKey !== null) {
                $stored = null;
                try {
                    // RAW read on purpose: the rotation-race guard must see
                    // the live row, never a cached answer — this call site
                    // bypasses sessionFor() and stays cache-bypassing by law.
                    $stored = $this->sessions->findByUserId($userId);
                } catch (\Throwable) {
                    $stored = null;
                }
                if (is_array($stored) && $stored['session_key'] !== $staleSnapshotKey) {
                    return false;
                }
            }
            $this->sessions->delete($userId, $staleSnapshotKey);
            // 022 invalidation door: a purge deletes the session, so any
            // remembered absence for this user must die with it — the next
            // event re-reads and sees the (post-reconnect) truth at once.
            unset($this->negativeSessionsUntil[$userId]);
            $this->dropQueuedForUser($userId);
            $this->logger->warning('Last.fm session cleared — the API rejected the stored session key; reconnect required', [
                'user_id'    => $userId,
                'error_code' => $outcome->errorCode,
            ]);
            if ($this->state !== null) {
                try {
                    $this->state->deleteClaimsForUser($userId);
                } catch (\Throwable $wipeFailure) {
                    // Post-diagnostic housekeeping: the reconnect WARNING
                    // has already fired and a sick store must not swallow
                    // it. Surviving durable rows expire on the store TTL.
                    $this->logger->warning('Last.fm invalid-session cleanup failed', [
                        'user_id'   => $userId,
                        'exception' => get_class($wipeFailure),
                        'error'     => LogSafety::boundedMessage($wipeFailure),
                    ]);
                }
            }
            return true;
        } catch (\Throwable $t) {
            $this->logger->warning('Last.fm invalid-session cleanup failed', [
                'user_id'   => $userId,
                'exception' => get_class($t),
                'error'     => LogSafety::boundedMessage($t),
            ]);
            return false;
        }
    }

    /**
     * Apply Last.fm's official rule: the track must be longer than 30
     * seconds AND the user must have listened to more than 50% of it.
     *
     * Returns false when the track duration is unknown — we are
     * deliberately conservative because mis-counted scrobbles are worse
     * than missing ones.
     *
     * @param int|null $durationSeconds Track duration in seconds, or null when unknown.
     * @param int      $playedSeconds   Seconds of audio actually played.
     */
    public function meetsScrobbleRules(?int $durationSeconds, int $playedSeconds): bool
    {
        if ($durationSeconds === null || $durationSeconds <= self::MIN_DURATION_SECONDS) {
            return false;
        }
        $fractionPlayed = $playedSeconds / $durationSeconds;
        return $fractionPlayed > self::MIN_PLAYED_FRACTION;
    }
}
