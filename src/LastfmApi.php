<?php

/**
 * LastfmApi.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * HTTP client for the Last.fm Web Service v2 (`https://ws.audioscrobbler.com/2.0/`).
 *
 * This client implements the three call types needed for scrobbling from
 * an authenticated user's session: `auth.getSession` (token exchange),
 * `track.updateNowPlaying` (real-time status) and `track.scrobble`
 * (history submission).
 *
 * ## Signature
 *
 * Last.fm signs every authenticated call. The signature input is the
 * alphabetically-sorted concatenation of all request parameters
 * (excluding `format`, `callback`, and any pre-existing `api_sig`), with
 * their values appended, and the shared secret tacked on at the end. The
 * MD5 of that UTF-8 byte string becomes the `api_sig` parameter.
 *
 * The algorithm is anchored by golden vectors — externally computed
 * input/api_sig pairs (md5sum provenance, not derived from either PHP
 * implementation) — in `tests/Unit/LastfmSignatureVectorsTest.php`. The
 * host twin builds the same signature as the public `buildApiSig()` in
 * phlix-server `src/Server/Integrations/Lastfm/LastfmApi.php`; the vectors
 * test reads that file directly (S-20-style cross-repo check, skipping on
 * plugin-only CI checkouts) so the two independent signers are pinned to
 * one anchor. Divergence between the copies is a live risk — they already
 * drifted once in DOCUMENTATION (the twin's step-1 prose omitted the
 * `api_sig` drop its own code performs) — and lifting the signer into
 * phlix-shared or adding a dedicated cross-repo parity guard is a deferred
 * owner/architect decision. Change either implementation only with the
 * vectors' unanimous consent.
 *
 * The class is intentionally framework-agnostic — it uses a pluggable
 * HTTP runner callable so test doubles can swap in a custom implementation
 * without dragging cURL in. The default runner uses `file_get_contents`;
 * production Workerman deployments should inject an async runner such as
 * `workerman/http-client`.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.1.0
 */
class LastfmApi
{
    /**
     * The Last.fm Web Service host — the single source of truth for both the
     * endpoint URL below and the TLS peer identity the async client pins
     * ({@see LastfmPlugin::asyncClientOptions()}).
     */
    public const API_HOST = 'ws.audioscrobbler.com';

    /** Default Last.fm Web Service endpoint. */
    public const API_ROOT = 'https://' . self::API_HOST . '/2.0/';

    /**
     * Hard ceiling on the size of a response body this client will DECODE.
     * Honest Last.fm answers to these three methods are kilobytes; a
     * compromised or DNS-repointed endpoint answering with a giant body
     * would otherwise push `json_decode` — and the retained associative
     * array — through a resident worker. An oversized body is refused at the
     * dispatch normalization step and treated as unparseable, which keeps
     * the failure shape honest (no fabricated envelope verdict).
     *
     * The runner still materializes the bytes it read (a PHP stream read is
     * not size-cappable mid-flight); the ceiling bounds decode and
     * retention, which is where the worker-resident cost lives.
     */
    public const MAX_RESPONSE_BYTES = 1_048_576;

    /**
     * Per-request CONNECT timeout (seconds) — the single source of truth
     * for both transports' connect leg (the async client's
     * `connect_timeout` and, transitively, the wait-ceiling derivation
     * below). S-lastfm-018 (phlix-lastfm-037): the cooperative wait
     * ceiling must be composed from these numbers, not from a magic
     * constant that silently drifts when they change.
     */
    public const HTTP_CONNECT_TIMEOUT_SECONDS = 3;

    /**
     * Per-request TRANSFER timeout (seconds) — the async client's
     * `timeout` and the stream runner's context `timeout` both dial with
     * this value.
     */
    public const HTTP_TRANSFER_TIMEOUT_SECONDS = 10;

    /**
     * Worst-case wall time of ONE full request: connect + transfer. The
     * plugin's cooperative wait ceiling is this budget plus a margin
     * (phlix-lastfm-037), and the stop-event drain clamp
     * ({@see LastfmScrobbler::remainingRequestBudget()}) treats any wait
     * below it as a truncated request.
     */
    public const MAX_REQUEST_BUDGET_SECONDS = self::HTTP_CONNECT_TIMEOUT_SECONDS + self::HTTP_TRANSFER_TIMEOUT_SECONDS;

    /**
     * Last.fm is a courtesy-polite API; hammering it during a transient
     * outage converts backoff into harder throttling, so each client
     * instance enforces a minimum interval between its own dispatches.
     *
     * This is a PER-WORKER FLOOR, not a per-API-key ceiling. Every resident
     * worker enables its own LastfmPlugin and therefore constructs its own
     * LastfmApi (see LastfmPlugin::onEnable()), and the dispatch stamp lives
     * in instance memory — nothing is shared across processes. With N
     * workers serving the same API key, the aggregate dispatch rate can
     * reach N times 1/interval. There is deliberately no cross-process
     * limiter; upstream throttling is absorbed by the transient
     * classification of {@see self::RATE_LIMIT_ENVELOPE_CODE} and HTTP 429
     * instead.
     */
    public const DEFAULT_MIN_INTERVAL_SECONDS = 0.2;

    /**
     * Envelope code that means the APPLICATION (API key) hit its rate
     * limit — the docs list 29 as "API key is disabled", and live traffic
     * also returns it for daily/hourly throttling. Either way the fix is
     * operator/upstream-side and WAITING is the correct client behavior,
     * so it classifies as transient.
     */
    public const RATE_LIMIT_ENVELOPE_CODE = 29;

    /**
     * Sanity ceiling (seconds) for a server-sent `Retry-After` hint. The
     * parser below reports the hint faithfully (so logs show what the
     * server actually said); consumers MUST NOT honour a hint above this
     * ceiling — a misconfigured or hostile edge answering
     * `Retry-After: 31536000` would otherwise park a queued scrobble for a
     * year. Past the ceiling the consumer falls back to its own default
     * backoff ({@see LastfmScrobbler} re-queue policy).
     */
    public const MAX_RETRY_AFTER_SECONDS = 3600;

    /**
     * Byte ceiling for inbound `session_key`/`username` values from the
     * auth handshake. The 64 is a PLAINTEXT-domain bound, not a column
     * width: the live `session_key` column was owner-widened to
     * `VARCHAR(255)` (2026-12-12) to carry the cipher envelope at rest,
     * but the envelope never reaches this boundary — under a cipher the
     * stored value is decrypted before normalization, and cipher-less
     * readers refuse `v1:` rows outright (see
     * {@see LastfmSessionRepository::ENVELOPE_PREFIX}), so only a genuine
     * handshake key is ever size-checked here. The wire display name is no
     * longer stored anywhere, but the same ceiling still bounds it at the
     * API boundary. Oversized wire values are refused here rather than
     * reaching callers or storage.
     */
    public const MAX_SESSION_FIELD_BYTES = 64;

    /**
     * Byte ceilings for the configured credentials, enforced at the settings
     * boundary ({@see LastfmConfig::fromArray()}, S-lastfm-025 /
     * phlix-lastfm-039). A genuine Last.fm API key / shared secret is 32
     * hex characters; the ceiling is the estate's generous VARCHAR(255)
     * host-column width, not a wire claim. A longer stored value cannot be
     * a credential the host ever meant to hand over — it is junk or a
     * balloon — and is refused to empty at the boundary (the plugin then
     * reports `isUsable()` false and stays off) instead of riding into
     * every signature input, log line and form body.
     */
    public const MAX_API_KEY_BYTES = 255;

    /** Byte ceiling for `shared_secret` — see {@see self::MAX_API_KEY_BYTES}. */
    public const MAX_SHARED_SECRET_BYTES = 255;

    private LoggerInterface $logger;

    private float $minIntervalSeconds;

    /**
     * Monotonic seconds ({@see self::monotonicSeconds()}) of the previous
     * dispatch; null until the first call.
     */
    private ?float $lastDispatchAt = null;

    /**
     * Pluggable HTTP runner for tests. Defaults to {@see self::defaultHttp()}.
     *
     * The optional fourth parameter (S-lastfm-018 / phlix-lastfm-019) is an
     * absolute monotonic deadline ({@see self::monotonicSeconds()}) by which
     * the transport must have its answer: runners clamp their own wait to the
     * remaining budget so one slow request can never overrun the caller's
     * event window. A runner that ignores the parameter still works — the
     * deadline is an upper bound the caller has ALREADY proven positive
     * (dispatch declines a spent budget before ever reaching the runner) —
     * it just forfeits the wall-clock guarantee.
     *
     * @var callable(string $url, string $body, array<string, string> $headers, ?float $deadlineAt): array{status: int, body: string, headers?: array<array-key, mixed>}
     */
    private $http;

    /**
     * @param string                              $apiKey       Last.fm API key.
     * @param string                              $sharedSecret Shared secret used to sign requests.
     * @param LoggerInterface|null                $logger       Optional PSR-3 logger.
     * @param (callable(string, string, array<string, string>, ?float): array{status: int, body: string, headers?: array<array-key, mixed>})|null $http
     *        Optional HTTP runner override (test hook). The fourth parameter
     *        is the optional monotonic deadline — see
     *        {@see self::$http}.
     * @param float|null                          $minIntervalSeconds
     *        Pacing floor between dispatches. Null = {@see self::DEFAULT_MIN_INTERVAL_SECONDS};
     *        0 disables pacing (unit tests).
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly string $sharedSecret,
        ?LoggerInterface $logger = null,
        ?callable $http = null,
        ?float $minIntervalSeconds = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->http = $http ?? self::defaultHttp();
        $this->minIntervalSeconds = $minIntervalSeconds ?? self::DEFAULT_MIN_INTERVAL_SECONDS;
    }

    /**
     * Exchange a request token for a long-lived session.
     *
     * Mirrors Last.fm `auth.getSession`. The returned session key never
     * expires unless the user revokes it from their Last.fm settings.
     *
     * Reference implementation only: the connect flow is served by the
     * **host** (its Web Auth callback performs this exchange and persists the
     * key), so nothing in plugin runtime calls this method — it documents
     * the wire protocol the host mirrors (pinned by unit tests). Deleting
     * and reading session rows are the plugin-side live operations.
     *
     * @param string $token Request token delivered on the callback redirect:
     *                      the user authorizes at
     *                      `https://www.last.fm/api/auth/?api_key=...&cb=<callback>`
     *                      and Last.fm appends `&token=...` when bouncing the
     *                      browser back to the callback — the authorize link
     *                      itself never carries a token (phlix-lastfm-030;
     *                      the README's Connect flow states the real shape).
     * @param float|null $deadlineAt Absolute monotonic instant
     *                      ({@see self::monotonicSeconds()}) by which this
     *                      request must be answered (S-lastfm-018). Null =
     *                      no clamp; a spent budget declines the dispatch.
     *
     * @return array{session_key: string, username: string}|null
     *         Hydrated (trimmed, length/control-char checked) session payload,
     *         or null when the HTTP status is not 2xx, Last.fm rejected the
     *         token (error envelope), or the response fields fail the inbound
     *         boundary parse.
     */
    public function getSession(string $token, ?float $deadlineAt = null): ?array
    {
        $params = [
            'method'  => 'auth.getSession',
            'api_key' => $this->apiKey,
            'token'   => $token,
        ];
        $params['api_sig'] = $this->signParams($params);
        $params['format']  = 'json';

        // S-lastfm-024 (phlix-lastfm-030): the session payload is trusted
        // only inside the 2xx window — a 4xx/5xx (or redirect) answer
        // carrying a full `session` key is a forged verdict from a repointed
        // endpoint, not a token exchange. An error envelope is the wire's own
        // per-session failure flag and convicts even on a 200, same trust
        // law as updateNowPlaying() and scrobble().
        $response = $this->dispatch($params, $deadlineAt);
        $decoded = $response['decoded'];
        if (!self::isSuccessStatus($response['status']) || $decoded === null || isset($decoded['error'])) {
            return null;
        }

        $session = $decoded['session'] ?? null;
        if (!is_array($session)) {
            return null;
        }
        $key = $session['key'] ?? null;
        $name = $session['name'] ?? null;
        $key = self::normalizeSessionField($key);
        $name = self::normalizeSessionField($name);
        if ($key === null || $name === null) {
            return null;
        }
        return ['session_key' => $key, 'username' => $name];
    }

    /**
     * Parse a session field into the shape the plaintext key domain accepts —
     * trimmed, non-empty, ≤64 bytes, and rejected outright if it carries a
     * C0, DEL, C1, or Unicode format (\p{Cf}) character — or refuse it
     * (null) at the boundary. Detection is delegated to
     * {@see LogSafety::containsControlOrFormatCharacter()}, the same
     * character class {@see LogSafety::scrubbed()} neutralizes in response
     * text (phlix-lastfm-026).
     *
     * This is the ONE session-field boundary, applied on both roads into
     * the plugin: the wire answer in {@see self::getSession()} and the
     * stored row read back by `LastfmSessionRepository::findByUserId()`
     * (phlix-lastfm-028 — the read path previously admitted any non-empty
     * string, so an oversized or control-bearing row — however it got
     * into the table, e.g. a manual SQL write — flowed straight into
     * signed dispatch and logs).
     *
     * The byte cap is deliberately stricter than the column's character
     * count. The guarantees this boundary holds are exactly trim, the byte
     * cap, and the widened control/format rejection; it does NOT validate
     * UTF-8 well-formedness, so a malformed byte sequence (e.g. 0xFF 0xFE)
     * passes and, were it ever written on a strict character-set sql_mode,
     * the server would reject it with `Incorrect string value`
     * (phlix-lastfm-027 — the old wording claimed sql_mode independence
     * outright; that claim was false). Latent only: the plugin-side
     * persisted write is host-mirrored reference code with zero runtime
     * callers — the live writer is the host.
     */
    public static function normalizeSessionField(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_SESSION_FIELD_BYTES) {
            return null;
        }
        if (LogSafety::containsControlOrFormatCharacter($trimmed)) {
            return null;
        }
        return $trimmed;
    }

    /**
     * Notify Last.fm that the user has just begun listening to a track.
     *
     * Calls `track.updateNowPlaying`. Returns a typed {@see LastfmOutcome}:
     * success requires a 2xx response with no `error` envelope — any other
     * outcome (transport failure, non-2xx, unparseable body, or the
     * error-in-200 that Last.fm uses for revoked sessions) surfaces as a
     * failure carrying the envelope's code/message when available.
     *
     * @param string $sessionKey Authenticated session key from {@see getSession()}.
     * @param string $track      Track title.
     * @param string $artist     Artist name.
     * @param string|null $album Optional album name.
     * @param float|null $deadlineAt Optional absolute monotonic deadline
     *                               ({@see self::monotonicSeconds()}) for
     *                               this request (S-lastfm-018); see
     *                               {@see self::getSession()}.
     */
    public function updateNowPlaying(
        string $sessionKey,
        string $track,
        string $artist,
        ?string $album = null,
        ?float $deadlineAt = null,
    ): LastfmOutcome {
        $params = [
            'method'  => 'track.updateNowPlaying',
            'api_key' => $this->apiKey,
            'sk'      => $sessionKey,
            'track'   => $track,
            'artist'  => $artist,
        ];
        if ($album !== null && $album !== '') {
            $params['album'] = $album;
        }
        $params['api_sig'] = $this->signParams($params);
        $params['format']  = 'json';

        $response = $this->dispatch($params, $deadlineAt);
        $decoded = $response['decoded'];
        // S-lastfm-21 r1: the ok-shape body is trusted only on a 2xx
        // status. A 3xx echoing the documented nowplaying payload is a
        // forged verdict from a repointed endpoint, not success.
        if (self::isSuccessStatus($response['status']) && $decoded !== null && !isset($decoded['error'])) {
            // An "ok-shaped" body that is not the documented `nowplaying`
            // payload still counts as success (the permissive verdict
            // survives upstream shape variance by design) but leaves a
            // debug breadcrumb rather than passing in total silence — the
            // milder twin of the scrobble @attr story.
            if (!isset($decoded['nowplaying'])) {
                $this->logger->debug('Last.fm now-playing reply carried no nowplaying echo', [
                    'method' => 'track.updateNowPlaying',
                ]);
            }
            return LastfmOutcome::success();
        }
        return self::failureOutcome($response);
    }

    /**
     * Submit a single scrobble to Last.fm.
     *
     * Calls `track.scrobble`. Last.fm's scrobble rules
     * (>30s duration AND >50% played) are NOT enforced here — the caller
     * (see {@see LastfmScrobbler::onPlaybackStopped()}) is responsible
     * for that gating.
     *
     * The returned verdict is Last.fm's own: a 200 whose
     * `scrobbles.@attr.ignored` count is positive is a REFUSAL
     * (`scrobbleRejected`, reason carried when the API reports one), never
     * a success — HTTP-level "no error" alone is not acceptance.
     *
     * @param string      $sessionKey Authenticated session key.
     * @param string      $track      Track title.
     * @param string      $artist     Artist name.
     * @param string|null $album      Optional album name.
     * @param int|null    $timestamp  Unix timestamp when the user started
     *                                listening. Defaults to `time()`.
     * @param float|null  $deadlineAt Optional absolute monotonic deadline
     *                                ({@see self::monotonicSeconds()}) for
     *                                this request (S-lastfm-018); see
     *                                {@see self::getSession()}.
     */
    public function scrobble(
        string $sessionKey,
        string $track,
        string $artist,
        ?string $album = null,
        ?int $timestamp = null,
        ?float $deadlineAt = null,
    ): LastfmOutcome {
        $params = [
            'method'    => 'track.scrobble',
            'api_key'   => $this->apiKey,
            'sk'        => $sessionKey,
            'track'     => $track,
            'artist'    => $artist,
            'timestamp' => (string) ($timestamp ?? time()),
        ];
        if ($album !== null && $album !== '') {
            $params['album'] = $album;
        }
        $params['api_sig'] = $this->signParams($params);
        $params['format']  = 'json';

        $response = $this->dispatch($params, $deadlineAt);
        $decoded = $response['decoded'];
        // S-lastfm-21 r1: same 2xx trust window as updateNowPlaying — a
        // redirect carrying a `scrobbles.@attr` acceptance body must never
        // be read as an accepted scrobble.
        if (self::isSuccessStatus($response['status']) && $decoded !== null && !isset($decoded['error'])) {
            return self::scrobbleOutcome($decoded);
        }
        return self::failureOutcome($response);
    }

    /**
     * Build the `api_sig` parameter per the Last.fm authentication spec.
     *
     * Algorithm:
     *  1. Drop `format`, `callback`, and `api_sig` itself from the parameter
     *     set (a set that already carries a signature must never fold the
     *     old signature into the new one — re-signing has to be idempotent).
     *  2. Sort the remaining keys alphabetically.
     *  3. Concatenate `key . value` for each kept parameter, in order.
     *  4. Append the shared secret.
     *  5. UTF-8 encode then MD5 the resulting string.
     *
     * PRIVATE (phlix-lastfm-029): signing is an internal detail of the
     * three audited method wrappers, never a public capability. A public
     * signer hands any holder of the DI-resolved instance an oracle for
     * minting valid `api_sig` values under the tenant shared secret over
     * arbitrary parameter sets, bypassing the dispatch path's key and
     * pacing policy. The documentation worked example is exercised through
     * the narrower {@see self::signatureInputForTests()} seam, which
     * exposes only the secret-free parameter half of the input.
     *
     * The five steps are pinned — for this class AND the phlix-server
     * `buildApiSig()` twin — by the golden vectors in
     * `tests/Unit/LastfmSignatureVectorsTest.php`; see the class
     * docblock's Signature section for the divergence/enforcement story.
     *
     * @param array<string, string> $params Parameter set destined for the API.
     *
     * @return string Lower-case hex-encoded MD5 of the signature input.
     */
    private function signParams(array $params): string
    {
        return md5($this->signatureInputForTests($params) . $this->sharedSecret);
    }

    /**
     * Test seam for the Last.fm documentation worked example.
     *
     * Performs steps 1-3 of the {@see self::signParams()} algorithm — drop
     * `format`, `callback` and any pre-existing `api_sig`, sort the
     * remaining keys alphabetically, concatenate `key . value` in order —
     * and returns that parameter-derived string WITHOUT the shared secret
     * appended. The seam is deliberately weaker than the old public
     * signer: it proves the production normalization while yielding
     * neither the secret nor a forgeable signature (the parameters it
     * reflects are the caller's own). {@see LastfmApiTest} and the golden
     * vectors in `tests/Unit/LastfmSignatureVectorsTest.php` append their
     * own literal test secrets and MD5 the results to reproduce documented
     * signatures end-to-end — the vectors file additionally cross-checks
     * this normalization against the phlix-server `buildApiSig()` twin; the
     * real signed dispatches are pinned separately over the wire shape.
     *
     * @internal Public solely for {@see LastfmApiTest}; not part of the
     *           consumer contract.
     *
     * @param array<string, string> $params Parameter set destined for the API.
     *
     * @return string The secret-free signature input.
     */
    public function signatureInputForTests(array $params): string
    {
        $filtered = $params;
        unset($filtered['format'], $filtered['callback'], $filtered['api_sig']);
        ksort($filtered);

        $input = '';
        foreach ($filtered as $key => $value) {
            $input .= $key . $value;
        }
        return $input;
    }

    /**
     * One signed API dispatch: pacing, transport, status handling, decode.
     *
     * The old shape returned bare `?array`, which threw away the HTTP
     * status and headers — the very signals that separate a retryable
     * hiccup (transport drop, 429, 5xx, envelope 29) from a terminal
     * rejection. The dispatch result is the parsed boundary the
     * classification layer reads instead of guessing.
     *
     * The runner result is normalized here (contract: `array{status:int,
     * body:string, headers?:array}`): a third-party runner missing keys — or
     * one that throws instead of returning (a PSR-18 client's transport
     * exception, a DNS error surfaced as an exception) — can only degrade to
     * a zero-status transport failure, never an explosion. The throw is
     * caught at this seam and mapped to the same `status: 0` shape the
     * default runner returns on a transport error, so the classifier sees a
     * transient failure and the caller's own containment boundary is never
     * the first line of defence.
     *
     * The optional `$deadlineAt` (S-lastfm-018 / phlix-lastfm-019) is the
     * caller's remaining request budget as an absolute monotonic instant.
     * A budget already spent declines the dispatch HERE — no runner call,
     * the same zero-status transport shape — so a slow-failing upstream
     * cannot push a stop event past its wall-clock window by re-entering
     * the transport one more time. A positive budget rides to the runner,
     * which clamps its own wait to it.
     *
     * @param array<string, string> $params
     *
     * @return array{status: int, decoded: array<string,mixed>|null, headers: array<array-key, mixed>}
     */
    private function dispatch(array $params, ?float $deadlineAt = null): array
    {
        if ($deadlineAt !== null && $deadlineAt - self::monotonicSeconds() <= 0.0) {
            $this->logger->debug('Last.fm dispatch declined: request budget already spent', [
                'method' => $params['method'] ?? null,
            ]);

            return ['status' => 0, 'decoded' => null, 'headers' => []];
        }

        $this->pace();

        $body = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        // The User-Agent cites the phlix-server repo URL deliberately
        // (phlix-lastfm-041): Last.fm attributes API traffic to the
        // product, and Phlix — server plus plugins — is the product, so
        // the plugin identifies the estate's public surface, not its own
        // repo.
        $headers = [
            'Content-Type'   => 'application/x-www-form-urlencoded',
            'Content-Length' => (string) strlen($body),
            'User-Agent'     => 'phlix/last.fm (+https://github.com/detain/phlix-server)',
        ];

        try {
            /** @var array<array-key, mixed> $raw */
            $raw = ($this->http)(self::API_ROOT, $body, $headers, $deadlineAt);
        } catch (\Throwable $t) {
            // An injected runner that throws is a transport failure by
            // another name: map it to the status-0 shape (empty body, no
            // headers) rather than letting it escape. Context carries the
            // exception class plus its bounded message only — the request
            // body (api_key/sk) is never forwarded.
            $this->logger->warning('Last.fm HTTP runner threw; treating as transport failure', [
                'exception' => get_class($t),
                'error'     => LogSafety::boundedMessage($t),
                'method'    => $params['method'] ?? null,
            ]);
            $raw = ['status' => 0, 'body' => '', 'headers' => []];
        }
        $status = isset($raw['status']) && is_numeric($raw['status']) ? (int) $raw['status'] : 0;
        $payload = isset($raw['body']) && is_string($raw['body']) ? $raw['body'] : '';
        if (strlen($payload) > self::MAX_RESPONSE_BYTES) {
            // The byte ceiling ({@see self::MAX_RESPONSE_BYTES}) refuses to
            // decode an oversized body: collapsing it to the empty string
            // routes the response through the same unparseable path a
            // malformed body takes, so a balloon attack yields an honest
            // transport-shaped failure instead of a huge retained array.
            $this->logger->warning('Last.fm API response exceeded the decode size ceiling', [
                'bytes'     => strlen($payload),
                'max_bytes' => self::MAX_RESPONSE_BYTES,
                'method'    => $params['method'] ?? null,
            ]);
            $payload = '';
        }
        /** @var array<array-key, mixed> $responseHeaders */
        $responseHeaders = isset($raw['headers']) && is_array($raw['headers']) ? $raw['headers'] : [];

        if ($status < 200 || $status >= 300) {
            $this->logger->warning('Last.fm API returned non-2xx', [
                'status' => $status,
                'method' => $params['method'] ?? null,
            ]);
            // Last.fm also serves the JSON error envelope on 4xx bodies —
            // decoding it here costs nothing and feeds the classifier. On
            // every runner: the stream default sets `ignore_errors`, so the
            // envelope survives even on this blocking path.
            return ['status' => $status, 'decoded' => self::decodeObject($payload), 'headers' => $responseHeaders];
        }

        $decoded = self::decodeObject($payload);
        if ($decoded !== null && isset($decoded['error'])) {
            // Last.fm signals a revoked or stale session as HTTP 200 +
            // error envelope; the non-2xx branch above was the only site
            // that ever logged, so a permanently broken integration was
            // silent forever. Response bodies carry no request credentials
            // (api_key/sk are request-side), so the code+message are safe
            // to log.
            $this->logger->warning('Last.fm API error envelope', [
                'error'   => self::envelopeCode($decoded),
                'message' => self::envelopeMessage($decoded),
                'method'  => $params['method'] ?? null,
            ]);
        }
        return ['status' => $status, 'decoded' => $decoded, 'headers' => $responseHeaders];
    }

    /**
     * Monotonic seconds for elapsed-time measurement (phlix-lastfm-031).
     *
     * Estate convention: pacing floors and backoff maturities must not ride
     * the wall clock — an NTP correction or a manual `date` step would skip
     * or double the floor and prematurely release (or freeze) queued jobs.
     * Wall time stays reserved for values submitted on the wire (the
     * scrobble `timestamp` itself).
     *
     * @internal Also serves the retry-queue stamps of {@see LastfmScrobbler}.
     */
    public static function monotonicSeconds(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Enforce the per-instance pacing floor before a dispatch.
     *
     * Under Swoole coroutine hooks `usleep` yields instead of blocking the
     * worker, and the fallback stream runner is a blocking path anyway — the
     * wait is correct in both. Non-positive intervals disable the gate.
     *
     * Intervals are measured on the monotonic clock, so a wall-clock step
     * can no longer turn `$due - $now` into an hours-long `usleep` that
     * wedges the resident worker (the crutch {@see self::paceWaitSeconds()}
     * used to absorb exactly that). The clamp stays as a belt: the wait is
     * bounded by one interval whatever the stamps carry, and the stamp taken
     * after the (bounded) wait re-anchors the gate on the current clock.
     */
    private function pace(): void
    {
        if ($this->minIntervalSeconds <= 0.0) {
            return;
        }
        $wait = self::paceWaitSeconds($this->lastDispatchAt, self::monotonicSeconds(), $this->minIntervalSeconds);
        if ($wait > 0.0) {
            usleep((int) round($wait * 1_000_000));
        }
        $this->lastDispatchAt = self::monotonicSeconds();
    }

    /**
     * Seconds {@see self::pace()} must wait before the next dispatch, always
     * within `[0, $minIntervalSeconds]`. Stamps are monotonic seconds
     * ({@see self::monotonicSeconds()}).
     *
     * - First dispatch (no previous stamp) or a due time already passed: 0.
     * - Normal pacing window: `$due - $now`, which is at most the interval.
     * - A previous stamp later than `$now`, or a non-finite result (not
     *   reachable under a monotonic base — belt for corrupt stamps): treated
     *   as a reset, the previous dispatch is taken to have happened at
     *   `$now`, so the wait is exactly one interval, never the size of the
     *   stamp anomaly.
     */
    private static function paceWaitSeconds(?float $lastDispatchAt, float $now, float $minIntervalSeconds): float
    {
        if ($lastDispatchAt === null || $minIntervalSeconds <= 0.0) {
            return 0.0;
        }
        $wait = ($lastDispatchAt + $minIntervalSeconds) - $now;
        if (!is_finite($wait) || $wait > $minIntervalSeconds) {
            return $minIntervalSeconds;
        }
        return $wait > 0.0 ? $wait : 0.0;
    }

    /**
     * Trust window for reading an ok-shaped body as success: only 2xx
     * answers qualify (S-lastfm-21 r1). Anything else — a 3xx smuggling a
     * documented success shape, or a non-2xx body without an error
     * envelope — belongs to the classification in {@see self::failureOutcome()},
     * where the 3xx law rules every redirect terminal.
     */
    private static function isSuccessStatus(int $status): bool
    {
        return $status >= 200 && $status < 300;
    }

    /**
     * The typed failure verdict for a dispatch that did not succeed.
     *
     * Transient ⟺ transport drop (status 0), HTTP 429, HTTP >= 500, or an
     * envelope carrying {@see self::RATE_LIMIT_ENVELOPE_CODE}. Everything
     * else (permission, invalid params, item shapes, unparseable 2xx) is
     * terminal — replaying it would fail identically. Retry-After (seconds
     * form) is attached only to transient verdicts.
     *
     * Any 3xx answer is TERMINAL by law (phlix-lastfm-032) and outranks the
     * envelope rule: Last.fm does not redirect authenticated POSTs, so a
     * redirect means a hostile or repointed endpoint trying to bounce the
     * credential-bearing form onto another origin. Re-queueing it would
     * re-dispatch toward that origin, and a 3xx smuggled an error-29 body
     * would otherwise buy itself the transient verdict via the envelope law.
     *
     * @param array{status: int, decoded: array<string,mixed>|null, headers: array<array-key, mixed>} $response
     */
    private static function failureOutcome(array $response): LastfmOutcome
    {
        $decoded = $response['decoded'];
        $status = $response['status'];
        $isRedirect = $status >= 300 && $status < 400;

        if ($decoded !== null && isset($decoded['error'])) {
            $code = self::envelopeCode($decoded);
            $transient = !$isRedirect
                && ($code === self::RATE_LIMIT_ENVELOPE_CODE || $status === 429 || $status >= 500);
            return LastfmOutcome::failure(
                $code,
                self::envelopeMessage($decoded),
                $transient,
                $transient ? self::retryAfterSeconds($response['headers']) : null,
            );
        }

        $transient = !$isRedirect && ($status === 0 || $status === 429 || $status >= 500);
        return LastfmOutcome::failure(
            null,
            null,
            $transient,
            $transient ? self::retryAfterSeconds($response['headers']) : null,
        );
    }

    /**
     * `Retry-After` in seconds form, case-insensitively, list-value
     * tolerant (PSR-7 runners hand back arrays). The HTTP-date variant is
     * deliberately unsupported: Last.fm throttles with delta-seconds, and
     * silently mis-parsing a date would be worse than ignoring it.
     * No ceiling is applied here: the value is the server's raw hint, and
     * {@see self::MAX_RETRY_AFTER_SECONDS} is enforced where it becomes a
     * wait.
     *
     * A non-positive hint (S-lastfm-024 / phlix-lastfm-038) reports null,
     * not `0`: a literal zero used to ride downstream as a real value and,
     * multiplied by the backoff jitter, collapsed to an immediate replay —
     * bypassing the 60s floor that exists precisely so a courtesy-polite
     * API is not hammered during a transient outage. Null means "the server
     * named no usable wait", which is what the consumer's floor keys on.
     *
     * @param array<array-key, mixed> $headers
     */
    private static function retryAfterSeconds(array $headers): ?int
    {
        foreach ($headers as $name => $value) {
            if (!is_string($name) || strcasecmp($name, 'Retry-After') !== 0) {
                continue;
            }
            if (is_array($value)) {
                $value = reset($value);
            }
            if (!is_numeric($value)) {
                return null;
            }
            $seconds = (int) $value;
            return $seconds > 0 ? $seconds : null;
        }
        return null;
    }

    /**
     * Decode a JSON object body, or null for anything else.
     *
     * The list-shape guard (S-lastfm-025 / phlix-lastfm-039) makes the
     * `array<string,mixed>` claim mechanical: a top-level JSON ARRAY decodes
     * to a list-shaped PHP array that previously passed the `is_array()`
     * check and flowed behind the annotation, where every `error`/`message`
     * lookup silently missed on integer keys. A list body — like the empty
     * list, which an assoc decode cannot tell apart from an empty object —
     * carries no envelope to read, so it is refused here and routed through
     * the honest unparseable-failure path instead of masquerading as a
     * verdict-bearing object.
     *
     * @return array<string,mixed>|null
     */
    private static function decodeObject(string $payload): ?array
    {
        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return null;
        }
        if (array_is_list($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $arr */
        $arr = $decoded;
        return $arr;
    }

    /**
     * Map a decoded 2xx **scrobble** body (no top-level error) to a typed
     * outcome via Last.fm's per-submission verdict channel.
     *
     * `track.scrobble` answers a REFUSED submission with HTTP 200, no
     * `error`, and `scrobbles.@attr` counts (`accepted`/`ignored`) plus a
     * per-scrobble `ignore` reason (banned channel, timestamp rules,
     * quality filter). Treating that shape as success reported listens as
     * recorded while holes appeared in the user's history with zero
     * diagnostic trail.
     *
     * The parse is cast-guarded end to end: an absent or non-numeric
     * `@attr` keeps the permissive verdict, so upstream shape variance can
     * never break the scrobble path — it can only lose the extra detail.
     *
     * @param array<string, mixed> $response
     */
    private static function scrobbleOutcome(array $response): LastfmOutcome
    {
        $scrobbles = $response['scrobbles'] ?? null;
        if (!is_array($scrobbles)) {
            return LastfmOutcome::success();
        }
        $attr = $scrobbles['@attr'] ?? null;
        if (!is_array($attr)) {
            return LastfmOutcome::success();
        }
        $accepted = self::numericField($attr, 'accepted');
        $ignored = self::numericField($attr, 'ignored');
        if ($accepted === null && $ignored === null) {
            return LastfmOutcome::success();
        }
        if ($ignored !== null && $ignored > 0) {
            return LastfmOutcome::scrobbleRejected($accepted ?? 0, $ignored, self::ignoreReason($scrobbles));
        }
        return LastfmOutcome::scrobbleAccepted($accepted ?? 0);
    }

    /**
     * Extract the per-scrobble ignore reason from the recorded response
     * shapes — `ignore.@attr.reason` and `ignore.reason` both occur in the
     * wild; a list-shaped `scrobble` element (multi submissions) is scanned
     * entry-wise.
     *
     * @param array<array-key, mixed> $scrobbles
     */
    private static function ignoreReason(array $scrobbles): ?string
    {
        $element = $scrobbles['scrobble'] ?? null;
        if (!is_array($element)) {
            return null;
        }
        $entries = array_is_list($element) ? $element : [$element];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $ignore = $entry['ignore'] ?? null;
            if (!is_array($ignore)) {
                continue;
            }
            $attrReason = is_array($ignore['@attr'] ?? null) ? $ignore['@attr']['reason'] ?? null : null;
            if (is_string($attrReason) && $attrReason !== '') {
                return LogSafety::scrubbed($attrReason);
            }
            $directReason = $ignore['reason'] ?? null;
            if (is_string($directReason) && $directReason !== '') {
                return LogSafety::scrubbed($directReason);
            }
        }
        return null;
    }

    /**
     * Numeric map field as int, or null when absent/non-numeric — shape
     * variance must never explode the parser.
     *
     * @param array<array-key, mixed> $row
     */
    private static function numericField(array $row, string $key): ?int
    {
        $raw = $row[$key] ?? null;
        return is_numeric($raw) ? (int) $raw : null;
    }

    /**
     * Envelope `error` as int, or null when absent/non-numeric — shape
     * variance must never explode the parser.
     *
     * @param array<string, mixed> $response
     */
    private static function envelopeCode(array $response): ?int
    {
        return self::numericField($response, 'error');
    }

    /**
     * Envelope `message` as string, or null when absent/non-string.
     *
     * @param array<string, mixed> $response
     */
    private static function envelopeMessage(array $response): ?string
    {
        $raw = $response['message'] ?? null;
        return is_string($raw) ? LogSafety::scrubbed($raw) : null;
    }

    /**
     * The stream-context options the blocking {@see defaultHttp()} runner
     * dials with — the ONLY place this package configures that context.
     *
     * The `ssl` subtree states the TLS policy explicitly instead of leaning
     * on PHP's stream defaults (which happen to be safe today), and states
     * the SAME three verification flags as the async client's strict subtree
     * ({@see LastfmPlugin::asyncClientOptions()}): `verify_peer=true`,
     * `verify_peer_name=true`, `allow_self_signed=false`. A future php.ini or
     * default-context change can therefore never quietly downgrade the
     * fallback that carries `api_key`, `sk` and `api_sig`. `peer_name` is
     * deliberately NOT pinned here: unlike the vendor's async pool, the
     * stream wrapper derives it from the dialed URL's host itself, so the
     * verified identity already tracks the endpoint. Under PHP's safe
     * defaults this is no behavior change.
     *
     * @param float|null $deadlineAt Optional absolute monotonic deadline
     *        ({@see self::monotonicSeconds()}) — when provided and still
     *        positive, the http `timeout` is clamped to the remaining budget
     *        (never above the transfer-timeout constant). S-lastfm-018.
     *
     * @return array{http: array{method: string, header: string, content: string, timeout: int, ignore_errors: bool, follow_location: int, max_redirects: int}, ssl: array{verify_peer: bool, verify_peer_name: bool, allow_self_signed: bool}}
     */
    public static function defaultHttpContextOptions(string $headerLines, string $body, ?float $deadlineAt = null): array
    {
        $timeout = self::HTTP_TRANSFER_TIMEOUT_SECONDS;
        if ($deadlineAt !== null) {
            $remaining = $deadlineAt - self::monotonicSeconds();
            if ($remaining > 0.0) {
                // Ceil, never floor: a 0.4s remainder must not truncate to a
                // zero-second context timeout (which the wrapper would read
                // as "no time at all").
                $timeout = min($timeout, max(1, (int) ceil($remaining)));
            }
        }

        return [
            'http' => [
                'method'          => 'POST',
                'header'          => $headerLines,
                'content'         => $body,
                'timeout'         => $timeout,
                // Without this the wrapper treats >= 400 as a failed
                // READ (false, empty body): the 403 carrying envelope 29
                // would lose its transient verdict to the classifier.
                'ignore_errors'   => true,
                // The wrapper follows redirects by default (up to ~20 per
                // PHP docs). Last.fm never redirects these authenticated
                // POSTs, so any 3xx means a repointed or hostile endpoint:
                // following it would escape the strict TLS subtree below
                // and hand the credential-bearing form to another origin.
                // follow_location=0 is the authoritative no-follow switch;
                // max_redirects=0 is the redundant belt so neither option
                // can silently re-open following. The surfaced 3xx reaches
                // failureOutcome, which rules it terminal (phlix-lastfm-032).
                'follow_location' => 0,
                'max_redirects'   => 0,
            ],
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ];
    }

    /**
     * Default HTTP runner using PHP streams. Tests can override via the
     * constructor's `$http` parameter.
     *
     * NOTE: This is a **synchronous, blocking** runner. It is NOT safe for
     * use inside a Workerman/event-loop worker — use an async runner
     * (e.g. workerman/http-client) in production. This default exists
     * for CLI scripts and unit tests only.
     *
     * Transport errors (DNS failure, connection refused, timeout) result in
     * a zero-status response so the caller can distinguish them from 2xx
     * responses via the status code. Non-2xx responses are delivered
     * COMPLETE: `ignore_errors` keeps the body file_get_contents() would
     * otherwise discard on any status >= 400, which is exactly where
     * Last.fm's JSON error envelope (and its classifier-relevant code)
     * lives. Response headers are parsed from the platform's raw header-line
     * list — `http_get_last_response_headers()` on PHP 8.5+, the predefined
     * locally scoped `$http_response_header` below it (the retry verdict
     * needs Retry-After; duplicate header names collapse last-wins, which
     * Retry-After never legitimately hits).
     *
     * @return callable(string $url, string $body, array<string, string> $headers, ?float $deadlineAt): array{status: int, body: string, headers: array<string, string>}
     */
    public static function defaultHttp(): callable
    {
        // PHP 8.5 deprecates the predefined locally scoped
        // $http_response_header variable in favour of
        // http_get_last_response_headers() — and it is a COMPILE-time
        // notice: including any file whose code reads the literal name emits
        // it on 8.5, even from a branch that never executes (measured on
        // 8.5.14). The deprecated name therefore cannot live in this file at
        // all. The two platform arms are separate closures: the modern one
        // below, and the legacy one in legacyHttpRunner.php, which is
        // required only when http_get_last_response_headers() is absent
        // (PHP 8.3/8.4) and so never compiled on 8.5. Both arms dial through
        // streamContextFor() and assemble the identical {status, body,
        // headers} verdict through streamResponseResult(), so neither can
        // drift from the other.
        if (function_exists('http_get_last_response_headers')) {
            return static function (string $url, string $body, array $headers, ?float $deadlineAt = null): array {
                $response = @file_get_contents($url, false, self::streamContextFor($headers, $body, $deadlineAt));

                return self::streamResponseResult($response, http_get_last_response_headers() ?? []);
            };
        }

        /** @var callable(string, string, array<string, string>, ?float): array{status: int, body: string, headers: array<string, string>} $legacy */
        $legacy = require __DIR__ . '/legacyHttpRunner.php';

        return $legacy;
    }

    /**
     * Build the blocking stream context for one defaultHttp() request:
     * the caller's headers folded into the wire lines, dialed through the
     * pinned option shape in {@see defaultHttpContextOptions()}.
     *
     * Public for the legacy platform arm in legacyHttpRunner.php, which
     * shares the exact same dial.
     *
     * @param array<string, string> $headers
     * @return resource
     */
    public static function streamContextFor(array $headers, string $body, ?float $deadlineAt)
    {
        $headerLines = '';
        foreach ($headers as $name => $value) {
            $headerLines .= $name . ': ' . $value . "\r\n";
        }

        return stream_context_create(self::defaultHttpContextOptions($headerLines, $body, $deadlineAt));
    }

    /**
     * Shared assembly for both defaultHttp() platform arms: fold the raw
     * header lines into the {status, body, headers} shape the retry
     * classifier consumes. Transport failure (false body, no headers)
     * keeps its documented zero-status verdict.
     *
     * Public for the legacy platform arm in legacyHttpRunner.php, which
     * shares the exact same verdict assembly.
     *
     * @param string|false $response
     * @param list<string> $rawHeaders
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public static function streamResponseResult(string|false $response, array $rawHeaders): array
    {
        $statusLine = isset($rawHeaders[0])
            ? (string) $rawHeaders[0]
            : '';
        $status = 0;
        if ($statusLine !== '' && preg_match('#HTTP/\S+\s+(\d{3})#', $statusLine, $m) === 1) {
            $status = (int) $m[1];
        }
        $responseHeaders = [];
        if ($statusLine !== '') {
            foreach ($rawHeaders as $line) {
                $colon = strpos($line, ':');
                if ($colon === false) {
                    continue;
                }
                $name = trim(substr($line, 0, $colon));
                if ($name !== '') {
                    $responseHeaders[$name] = ltrim(substr($line, $colon + 1));
                }
            }
        }
        return [
            'status' => $status,
            'body' => is_string($response) ? $response : '',
            'headers' => $responseHeaders,
        ];
    }
}
