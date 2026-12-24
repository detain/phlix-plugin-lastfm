<?php

/**
 * LastfmOutcome.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

/**
 * Typed verdict of one Last.fm write call (`track.updateNowPlaying` /
 * `track.scrobble`), parsed once at the API boundary so callers consume
 * structured data instead of a bare boolean.
 *
 * Last.fm signals failures as an HTTP 200 whose body carries an error
 * envelope (`{"error":N,"message":"..."}`); the previous bool surface
 * collapsed "rejected with a reason" and "transport never answered" into
 * the same indistinguishable `false`, and callers discarded it entirely.
 * The outcome keeps the reason (response-side
 * fields only — Last.fm error envelopes never carry request credentials, so
 * {@see self::logContext()} is safe to hand to a logger).
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.2.0
 */
final class LastfmOutcome
{
    /**
     * Last.fm envelope codes that mean the STORED SESSION is permanently
     * rejected (re-authentication required): 9 = invalid session key /
     * re-authenticate and 88 = invalid session key per the current docs
     * (https://www.last.fm/api/errorcodes). 17 = "login was required" is
     * treated as session-trust as well: it only surfaces when the API no
     * longer trusts the stored session, so purging on it is correct. It is a
     * plugin-convention code (not in that catalogue), pinned here
     * deliberately.
     *
     * Code 4 is deliberately NOT in this set (phlix-lastfm-005): it is
     * Last.fm's legacy INPUT/PARAMETER-CLASS rejection (invalid parameters —
     * e.g. a malformed signature or an out-of-range argument), not a session
     * error. A broken shared_secret answers code 4 for EVERY call while the
     * stored key remains perfectly valid, so purging on it created an
     * unbreakable reconnect loop that punished users for a configuration
     * fault no reconnect can heal.
     *
     * Everything else (permission, throttling, item availability) says
     * nothing about session liveness. The typed classification replaces raw
     * code branching in callers.
     *
     * @var list<int>
     */
    public const INVALID_SESSION_ERROR_CODES = [9, 17, 88];

    /**
     * Last.fm API error code 13 (INVALID_SIGNATURE): the configured
     * shared-secret pairing is broken. This is a configuration fault, not a
     * session fault — it never heals by reconnecting and the stored
     * credential is not at fault, so callers surface it loudly and MUST NOT
     * purge (phlix-lastfm-005).
     *
     * @see https://www.last.fm/api/errorcodes
     */
    public const INVALID_SIGNATURE_ERROR_CODE = 13;

    /**
     * @param bool        $success      True only when Last.fm accepted the call outright.
     * @param int|null    $errorCode    Envelope `error` code when the API answered with one.
     * @param string|null $errorMessage Envelope `message` when present.
     * @param int|null    $accepted     Scrobble verdict: `@attr` accepted count
     *                                  (null = not reported — shape variance kept permissive).
     * @param int|null    $ignored      Scrobble verdict: `@attr` ignored count (null = not reported).
     * @param string|null $ignoreReason Per-scrobble ignore reason (banned/duplicate/…) when reported.
     * @param bool        $transient    The failure is retryable (transport drop,
     *                                  429/>=500, or envelope rate-limit 29) rather than
     *                                  terminal. Any 3xx redirect is terminal by law
     *                                  (phlix-lastfm-032): the client never follows or
     *                                  re-queues redirects of authenticated POSTs.
     * @param int|null    $retryAfterSeconds Seconds the server asked us to wait (Retry-After
     *                                  header, seconds form), when it said so.
     */
    private function __construct(
        public readonly bool $success,
        public readonly ?int $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly ?int $accepted = null,
        public readonly ?int $ignored = null,
        public readonly ?string $ignoreReason = null,
        public readonly bool $transient = false,
        public readonly ?int $retryAfterSeconds = null,
    ) {
    }

    /** The call was accepted (2xx, no top-level error envelope). */
    public static function success(): self
    {
        return new self(true);
    }

    /**
     * The call was not accepted — by envelope code (when the API answered)
     * or silently (transport failure / non-2xx / unparseable body).
     *
     * `$transient`/`$retryAfterSeconds` carry the retry verdict so
     * callers branch on the typed facet instead of re-reading codes; the
     * defaults keep every pre-retry call site (and terminal failure) honest.
     */
    public static function failure(
        ?int $errorCode = null,
        ?string $errorMessage = null,
        bool $transient = false,
        ?int $retryAfterSeconds = null,
    ): self {
        return new self(false, $errorCode, $errorMessage, null, null, null, $transient, $retryAfterSeconds);
    }

    /**
     * Scrobble whose recorded `@attr` verdict reports full acceptance.
     *
     * @since 1.2.0
     */
    public static function scrobbleAccepted(int $accepted): self
    {
        return new self(true, null, null, $accepted, 0);
    }

    /**
     * Scrobble answered 200 with no top-level error whose `@attr` reports
     * ignored > 0 — Last.fm REFUSED the submission (banned channel,
     * timestamp rules, quality filter). Reporting this as success left
     * users with unexplained holes in their history.
     *
     * @since 1.2.0
     */
    public static function scrobbleRejected(int $accepted, int $ignored, ?string $ignoreReason): self
    {
        // S-lastfm-025 (phlix-lastfm-039): the `@attr` counts arrive from
        // json_decode and can be giant; `$accepted + $ignored` then overflows
        // the int range into a float, and naive concatenation renders that
        // float in exponent notation — an operator-facing message reading
        // "ignored 1 of 9.2233720368548E+18 submissions". Both numbers go
        // through the digit-string renderer instead, whatever their width.
        return new self(
            false,
            null,
            'Last.fm ignored ' . self::decimalString($ignored)
                . ' of ' . self::decimalString($accepted + $ignored) . ' scrobble submissions',
            $accepted,
            $ignored,
            $ignoreReason,
        );
    }

    /**
     * Plain digit-string rendering of a (possibly overflowed) count: an int
     * prints as itself; a float — only reachable from int overflow in the
     * sum above, never from the typed fields — prints its full digit
     * expansion, never exponent notation.
     */
    private static function decimalString(int|float $value): string
    {
        return is_int($value) ? (string) $value : sprintf('%.0f', $value);
    }

    /**
     * Whether this failure means the STORED SESSION is permanently invalid
     * (the user must reconnect) — see {@see self::INVALID_SESSION_ERROR_CODES}.
     * Successes and code-less transport failures are never session-invalid.
     */
    public function isInvalidSession(): bool
    {
        return $this->errorCode !== null
            && in_array($this->errorCode, self::INVALID_SESSION_ERROR_CODES, true);
    }

    /**
     * Whether this failure is the INVALID_SIGNATURE configuration error
     * (code 13): the shared-secret pairing is broken, which no reconnect can
     * heal and which says NOTHING about the stored session's validity.
     * Callers surface it loudly and never purge (phlix-lastfm-005).
     * Successes and other codes are never invalid-signature.
     */
    public function isInvalidSignature(): bool
    {
        return $this->errorCode === self::INVALID_SIGNATURE_ERROR_CODE;
    }

    /**
     * Log-safe context for this outcome: response-side fields only.
     *
     * @return array<string, int|string>
     */
    public function logContext(): array
    {
        $context = [];
        if ($this->errorCode !== null) {
            $context['error_code'] = $this->errorCode;
        }
        if ($this->errorMessage !== null) {
            $context['error_message'] = $this->errorMessage;
        }
        if ($this->accepted !== null) {
            $context['accepted'] = $this->accepted;
        }
        if ($this->ignored !== null) {
            $context['ignored'] = $this->ignored;
        }
        if ($this->ignoreReason !== null) {
            $context['ignore_reason'] = $this->ignoreReason;
        }
        if ($this->transient) {
            $context['transient'] = 1;
            if ($this->retryAfterSeconds !== null) {
                $context['retry_after_seconds'] = $this->retryAfterSeconds;
            }
        }
        return $context;
    }
}
