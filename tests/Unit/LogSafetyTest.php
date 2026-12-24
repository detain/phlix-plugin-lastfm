<?php

/**
 * Unit::LogSafetyTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LogSafety;

/**
 * The forwarded-exception-text bound (review lastfm__secaudit info) and its
 * key-material redaction leg (review phlix-lastfm-023).
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LogSafety::class)]
final class LogSafetyTest extends TestCase
{
    public function testShortMessagePassesThroughUnchanged(): void
    {
        $message = 'SQLSTATE[HY000]: MySQL server has gone away';
        $this->assertSame($message, LogSafety::boundedMessage(new \RuntimeException($message)));
    }

    public function testMessageOfExactlyTheCeilingIsNotMarkedTruncated(): void
    {
        // Hyphen-broken filler: an unbroken 512-byte alphabet run is key
        // material and meets the redaction leg (S-lastfm-020) — this pin is
        // about the ceiling boundary, so it must not trip that leg.
        $message = str_repeat('a-', LogSafety::MAX_EXCEPTION_MESSAGE_BYTES / 2);
        $this->assertSame($message, LogSafety::boundedMessage(new \RuntimeException($message)));
    }

    public function testOversizedMessageIsBoundedWithTheHeadIntact(): void
    {
        $message = 'HEAD-SURVIVES: drive full on ' . str_repeat('x-', 2048) . ' sk=TAIL-MUST-NOT-LOG';
        $bounded = LogSafety::boundedMessage(new \RuntimeException($message));

        $this->assertStringStartsWith('HEAD-SURVIVES: ', $bounded);
        $this->assertStringNotContainsString('TAIL-MUST-NOT-LOG', $bounded);
        $this->assertStringContainsString('truncated', $bounded);
        $this->assertStringContainsString((string) strlen($message), $bounded, 'the log line states the original size');
        $this->assertLessThanOrEqual(
            LogSafety::MAX_EXCEPTION_MESSAGE_BYTES + LogSafety::MAX_MARKER_BYTES,
            strlen($bounded),
        );
    }

    /**
     * The cut must land on a character boundary — a prefix chopped mid
     * multi-byte sequence would put invalid UTF-8 into every log consumer.
     * A 3-byte character straddles the 512-byte ceiling (512 = 3×170+2).
     */
    public function testTruncationNeverSplitsAMultiByteCharacter(): void
    {
        $message = str_repeat('あ', 400); // 1200 bytes
        $bounded = LogSafety::boundedMessage(new \RuntimeException($message));

        $this->assertSame(1, preg_match('//u', $bounded), 'bounded text must be valid UTF-8');
        $head = substr($bounded, 0, LogSafety::MAX_EXCEPTION_MESSAGE_BYTES);
        $this->assertSame(1, preg_match('//u', $head), 'the kept prefix itself must be character-clean');
    }

    public function testNonPositiveCeilingFailsFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A log-message bound must be positive, got 0.');
        LogSafety::boundedMessage(new \RuntimeException('x'), 0);
    }

    /**
     * Key-material shapes the cipher-less claim path can re-materialize into
     * a SQL exception: a 32-hex Last.fm session key, and the base64 body of a
     * sealed `v1:` envelope (both an unbroken run of the hex/base64 alphabet).
     */
    public static function provideKeyMaterialShapes(): array
    {
        return [
            'plaintext session key (32 hex)' => ['0123456789abcdef0123456789abcdef'],
            'sealed envelope body (base64)' => [base64_encode(str_repeat("\x01", 32))],
        ];
    }

    /**
     * The acceptance pin (review phlix-lastfm-023): the durable claim path
     * binds the user's live session key, and the host connection's emulated
     * prepares re-materialize that bound value as a quoted literal inside the
     * SQL exception text. A plaintext key surfacing through a store-error
     * context must be REDACTED, not merely bounded — the diagnostic head
     * survives, the secret does not.
     */
    #[DataProvider('provideKeyMaterialShapes')]
    public function testSessionKeySurfacingThroughStoreErrorIsRedacted(string $key): void
    {
        $message = "SQLSTATE[HY000]: General error: 1366 at row 1 — "
            . 'INSERT INTO `lastfm_playback_state_claim` (session_key) VALUES (\'' . $key . '\')';

        $bounded = LogSafety::boundedMessage(new \RuntimeException($message));

        $this->assertStringNotContainsString($key, $bounded, 'the bound session key must never reach the log line');
        $this->assertStringContainsString(LogSafety::REDACTION_MARKER, $bounded);
        $this->assertStringContainsString('SQLSTATE[HY000]', $bounded, 'the diagnostic head survives the redaction');
    }

    /**
     * Redaction runs regardless of length: a key inside a short line that
     * would otherwise pass through the ceiling untouched is still scrubbed.
     */
    public function testKeyMaterialIsRedactedEvenBelowTheCeiling(): void
    {
        $key = 'abcdef0123456789abcdef0123456789';
        $message = 'failed to persist session key ' . $key;

        $this->assertSame(
            'failed to persist session key ' . LogSafety::REDACTION_MARKER,
            LogSafety::boundedMessage(new \RuntimeException($message)),
        );
    }

    /**
     * The scrub runs BEFORE the cut: a key sitting inside the kept head of an
     * oversized line — where truncation alone would log it in the clear — is
     * redacted.
     */
    public function testKeyMaterialInsideTheKeptHeadIsRedactedBeforeTheCut(): void
    {
        $key = '0123456789abcdef0123456789abcdef';
        $message = 'SQLSTATE[HY000]: VALUES (\'' . $key . '\') — '
            . str_repeat('x-', 4096)
            . ' sk=TAIL-MUST-NOT-LOG';

        $bounded = LogSafety::boundedMessage(new \RuntimeException($message));

        $this->assertStringNotContainsString($key, $bounded);
        $this->assertStringNotContainsString('TAIL-MUST-NOT-LOG', $bounded);
        $this->assertStringContainsString(LogSafety::REDACTION_MARKER, $bounded);
        $this->assertStringContainsString('SQLSTATE[HY000]', $bounded);
    }

    /**
     * The leg must convict key material and nothing else: the identifiers a
     * diagnostic head legitimately names — a hyphenated user UUID, snake_case
     * table and column names, a dotted host — never form a 32+ character run,
     * so a short line built from them passes through byte-identically.
     */
    public function testDiagnosticsAreNotFalseConvictions(): void
    {
        $message = 'Duplicate entry for user f47ac10b-58cc-4372-a567-0e02b2c3d479 '
            . 'on lastfm_playback_state_claim.session_key at api.last.fm';

        $this->assertSame($message, LogSafety::boundedMessage(new \RuntimeException($message)));
    }

    public function testScrubbedNonPositiveCeilingFailsFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A response-string bound must be positive, got 0.');
        LogSafety::scrubbed('x', 0);
    }

    public function testScrubbedStripsControlCharsAndCaps(): void
    {
        $raw = "bad\r\nINJECTED\x00\x1B[31m\x7F" . str_repeat('x', 1000);
        $out = LogSafety::scrubbed($raw);

        $this->assertSame(0, preg_match('/[\x00-\x1F\x7F]/', $out));
        $this->assertStringContainsString('truncated', $out);
        $this->assertLessThanOrEqual(
            LogSafety::MAX_RESPONSE_STRING_BYTES + LogSafety::MAX_MARKER_BYTES,
            strlen($out),
        );
        $this->assertSame('short ok', LogSafety::scrubbed('short ok'));
        $this->assertSame(1, preg_match('//u', LogSafety::scrubbed(str_repeat('あ', 300))));
    }

    /**
     * Dataset rows for the widened scrub class (phlix-lastfm-026): the C1
     * 8-bit controls CSI (U+009B) and OSC (U+009D) arrive as LEGAL UTF-8
     * (0xC2 0x9B / 0xC2 0x9D) and sailed through the old byte-only C0 strip,
     * handing terminal-emitting consumers a live escape introducer. Unicode
     * format characters join them: invisible in display, they forge
     * visually-identical strings. So do the line/paragraph separators
     * U+2028/U+2029 (S-lastfm-025 / phlix-lastfm-039): printable in most
     * viewers, but a LINE BREAK for every consumer that splits records on
     * them — one smuggled into a log field forges a second line the plugin
     * never wrote.
     */
    public static function provideInvisibleControls(): array
    {
        return [
            'C1 CSI' => ["banned\u{009B}evil", 'banned evil'],
            'C1 OSC' => ["banned\u{009D}evil", 'banned evil'],
            'C1 range edges' => ["x\u{0080}\u{009F}y", 'x  y'],
            'soft hyphen (Cf)' => ["a\u{00AD}b", 'a b'],
            'zero-width joiner (Cf)' => ["a\u{200D}b", 'a b'],
            'BOM (Cf)' => ["a\u{FEFF}b", 'a b'],
            'line separator (Zl)' => ["banned\u{2028}evil", 'banned evil'],
            'paragraph separator (Zp)' => ["banned\u{2029}evil", 'banned evil'],
        ];
    }

    #[DataProvider('provideInvisibleControls')]
    public function testScrubbedNeutralizesC1AndFormatCharacters(string $raw, string $expected): void
    {
        $this->assertSame($expected, LogSafety::scrubbed($raw));
    }

    /**
     * The boundary predicate shared with LastfmApi::normalizeSessionField:
     * convicts the widened class, keeps convicting the old C0/DEL class even
     * amid malformed UTF-8 (byte leg), and stays silent on legitimate text —
     * malformed bytes that are not controls belong to UTF-8 validation, not
     * to this check (phlix-lastfm-027 scope).
     */
    public function testContainsControlOrFormatCharacterTwoSided(): void
    {
        $this->assertTrue(LogSafety::containsControlOrFormatCharacter("rj\u{009B}a"));
        $this->assertTrue(LogSafety::containsControlOrFormatCharacter("rj\u{200B}a"));
        // The line/paragraph separators ride the same code-point leg
        // (S-lastfm-025 / phlix-lastfm-039).
        $this->assertTrue(LogSafety::containsControlOrFormatCharacter("rj\u{2028}a"));
        $this->assertTrue(LogSafety::containsControlOrFormatCharacter("rj\u{2029}a"));
        $this->assertTrue(LogSafety::containsControlOrFormatCharacter("\x00"));
        $this->assertTrue(LogSafety::containsControlOrFormatCharacter("\x7F"));
        // Byte leg holds even when surrounding bytes are invalid UTF-8:
        $this->assertTrue(LogSafety::containsControlOrFormatCharacter("\xFF\x01a"));
        $this->assertTrue(LogSafety::containsControlOrFormatCharacter("a\x1F\xC2"));

        // Legitimate multi-byte text is not control or format:
        $this->assertFalse(LogSafety::containsControlOrFormatCharacter('Björk 山田太郎'));
        $this->assertFalse(LogSafety::containsControlOrFormatCharacter("plain \xC2\xB5 micro"));
        // Malformed-but-non-control bytes are honestly not convictions:
        $this->assertFalse(LogSafety::containsControlOrFormatCharacter("\xFF"));
    }
}
