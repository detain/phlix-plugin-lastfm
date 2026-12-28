<?php

/**
 * LogSafety.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

/**
 * Bounds and character-class guards for text leaving the plugin.
 *
 * Three members, one shared control/format character class, one key-material
 * shape, two ceilings:
 *
 *  - {@see self::boundedMessage()} caps exception text forwarded into log
 *    context AND redacts key material inside it. The host connection class
 *    forces PDO emulated prepares, which re-materializes bound parameters as
 *    quoted literals inside SQL exception messages. The durable claim path
 *    binds the user's live session key
 *    ({@see LastfmMysqlPlaybackStateStore::claimPair()}) — ciphertext when a
 *    host cipher is wired, plaintext verbatim on the cipher-less default —
 *    so a plaintext key DOES pass a plugin-side bound write, and a store
 *    error can re-materialize it inside the kept head of a bounded line,
 *    where truncation alone would log the secret in the clear (review
 *    phlix-lastfm-023). The opaque-run leg therefore treats every
 *    claim-table value shape — a 32+ character hex/base64 run, i.e. a
 *    Last.fm session key or a sealed envelope body — as key material and
 *    replaces it before the cut. Truncating at the catch boundary still
 *    keeps the diagnostic head (error class, SQLSTATE, the first clause)
 *    while capping the unbounded-line effect; the identifiers a head
 *    legitimately names (hyphenated user UUIDs, snake_case table and column
 *    names) never form a run that long, so they survive as diagnostics.
 *  - {@see self::scrubbed()} neutralizes and caps RESPONSE-sourced strings
 *    (envelope message, ignore reason) on their way to outcomes, logs, and
 *    queue records, bounded by {@see self::MAX_RESPONSE_STRING_BYTES}.
 *  - {@see self::containsControlOrFormatCharacter()} is the wire-boundary
 *    probe — it rejects rather than repairs, and
 *    `LastfmApi::normalizeSessionField()` shares it for stored session keys.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.3.0
 */
final class LogSafety
{
    /** Bytes of exception message kept before the truncation marker. */
    public const MAX_EXCEPTION_MESSAGE_BYTES = 512;

    /**
     * Worst-case length of the marker (fixed text + the decimal original
     * size, which cannot exceed PHP_INT_MAX's 20 digits) — lets callers
     * assert a hard bound on the whole line without matching the format.
     */
    public const MAX_MARKER_BYTES = 64;

    /**
     * The key-material shape on the cipher-less claim path: an unbroken run
     * of 32 or more characters from the hex/base64 alphabet — the exact
     * shape of a Last.fm session key (32 hex) and of a sealed envelope body
     * (base64 after the `v1:` marker). Emulated prepares re-materialize the
     * bound session key of {@see LastfmMysqlPlaybackStateStore::claimPair()}
     * as a quoted literal inside SQL exception text, so this run IS a secret
     * (review phlix-lastfm-023). Byte-semantics pattern: the class never
     * crosses a non-alphabet byte, so hyphenated UUIDs, snake_case table and
     * column names, and dotted hosts break their runs well below 32 and
     * survive as diagnostics.
     */
    private const KEY_MATERIAL_PATTERN = '/[A-Za-z0-9+\/=]{32,}/';

    /** Replacement for every {@see self::KEY_MATERIAL_PATTERN} conviction. */
    public const REDACTION_MARKER = '[redacted]';

    /**
     * The throwable's message, cut to at most `$maxBytes` on a character
     * boundary, plus a marker naming the original size when it was cut.
     *
     * Key material is scrubbed BEFORE the cut: the durable claim path binds
     * the user's live session key — plaintext verbatim on the cipher-less
     * default — so a store error can re-materialize it inside the kept head,
     * where truncation alone would log the secret in the clear. The
     * redaction runs regardless of length; the truncation marker then names
     * the size of what the scrub produced, matching
     * {@see self::scrubbed()}'s post-scrub accounting.
     *
     * @throws \InvalidArgumentException when `$maxBytes` is not positive —
     *         a zero bound would silently discard every diagnostic.
     */
    public static function boundedMessage(\Throwable $t, int $maxBytes = self::MAX_EXCEPTION_MESSAGE_BYTES): string
    {
        if ($maxBytes <= 0) {
            throw new \InvalidArgumentException(
                'A log-message bound must be positive, got ' . $maxBytes . '.',
            );
        }

        // Byte-class pattern: cannot fail on malformed input; the guard is
        // honesty, not a leak road — on failure the original text would
        // still meet the ceiling below.
        $message = preg_replace(self::KEY_MATERIAL_PATTERN, self::REDACTION_MARKER, $t->getMessage())
            ?? $t->getMessage();
        if (strlen($message) <= $maxBytes) {
            return $message;
        }

        $kept = substr($message, 0, $maxBytes);
        // Back off any trailing partial multi-byte sequence: a cut mid
        // character would put invalid UTF-8 into every log consumer. At
        // most a few iterations (a UTF-8 sequence is ≤ 4 bytes).
        while ($kept !== '' && preg_match('//u', $kept) !== 1) {
            $kept = substr($kept, 0, -1);
        }

        return $kept . '... [truncated from ' . strlen($message) . ' bytes]';
    }

    /** Bytes of a response-sourced string kept before the truncation marker. */
    public const MAX_RESPONSE_STRING_BYTES = 256;

    /**
     * The control/format character class in code-point semantics: C0, DEL,
     * the C1 8-bit controls (U+0080-U+009F — CSI/OSC arrive as LEGAL UTF-8,
     * where the historical byte-only C0 strip let them through), every
     * Unicode format character (\p{Cf}: soft hyphen, zero-width joiners,
     * bidi isolates, BOM — invisible in display, forging visually identical
     * strings), and the Unicode line/paragraph separators U+2028/U+2029
     * (\p{Zl}/\p{Zp} — printable in most viewers, but a LINE BREAK for
     * every consumer that splits records on them, so one smuggled into a
     * log field forges a second line the plugin never wrote;
     * phlix-lastfm-039). The /u flag means this pattern only runs on
     * well-formed UTF-8: {@see self::scrubbed()} normalizes first, and
     * {@see self::containsControlOrFormatCharacter()} carries a byte-mode
     * C0/DEL leg so a control character can never hide behind malformed
     * bytes. Shared by the scrub below and the wire-boundary rejection in
     * LastfmApi::normalizeSessionField (phlix-lastfm-026) — one helper, one
     * character class.
     */
    private const CONTROL_AND_FORMAT_PATTERN = '/[\x{00}-\x{1F}\x{7F}-\x{9F}\p{Cf}\p{Zl}\p{Zp}]/u';

    /**
     * A response-sourced string (envelope message, ignore reason) made safe
     * for outcomes and log context: C0, DEL, C1 and Unicode format (\p{Cf})
     * characters are replaced with a space, invalid UTF-8 is dropped, and
     * the text is capped on a character boundary with a truncation marker.
     *
     * @throws \InvalidArgumentException when `$maxBytes` is not positive.
     */
    public static function scrubbed(string $raw, int $maxBytes = self::MAX_RESPONSE_STRING_BYTES): string
    {
        if ($maxBytes <= 0) {
            throw new \InvalidArgumentException(
                'A response-string bound must be positive, got ' . $maxBytes . '.',
            );
        }

        // Normalize before scrubbing (the reverse of the old order, with the
        // same outcome: C0 bytes are valid single-byte UTF-8 so they survive
        // normalization to meet the replacement, and mb's byte-drops never
        // create one): the widened class is code-point based and cannot
        // match inside a malformed sequence.
        $clean = $raw;
        if (preg_match('//u', $clean) !== 1) {
            $clean = mb_convert_encoding($clean, 'UTF-8', 'UTF-8');
        }
        $clean = preg_replace(self::CONTROL_AND_FORMAT_PATTERN, ' ', $clean) ?? '';
        if (strlen($clean) <= $maxBytes) {
            return $clean;
        }

        $kept = substr($clean, 0, $maxBytes);
        while ($kept !== '' && preg_match('//u', $kept) !== 1) {
            $kept = substr($kept, 0, -1);
        }

        return $kept . '... [truncated from ' . strlen($clean) . ' bytes]';
    }

    /**
     * Whether the value carries any control or format character the class
     * above exists to defuse: C0, DEL, the C1 8-bit controls, or a Unicode
     * format character.
     *
     * Malformed UTF-8 safe: the C0/DEL leg matches in byte semantics — a
     * byte below 0x20 or 0x7F is always its own code point in UTF-8 and can
     * never be a continuation byte — so a control character cannot hide
     * behind surrounding invalid bytes; the code-point leg simply does not
     * match malformed input (preg returns false), which is honest: a lone
     * 0xFF is neither a control nor a format character.
     */
    public static function containsControlOrFormatCharacter(string $value): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return true;
        }

        return preg_match(self::CONTROL_AND_FORMAT_PATTERN, $value) === 1;
    }
}
