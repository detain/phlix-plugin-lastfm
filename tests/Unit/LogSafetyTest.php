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
 * The forwarded-exception-text bound (review lastfm__secaudit info).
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
        $message = str_repeat('a', LogSafety::MAX_EXCEPTION_MESSAGE_BYTES);
        $this->assertSame($message, LogSafety::boundedMessage(new \RuntimeException($message)));
    }

    public function testOversizedMessageIsBoundedWithTheHeadIntact(): void
    {
        $message = 'HEAD-SURVIVES: drive full on ' . str_repeat('x', 4096) . ' sk=TAIL-MUST-NOT-LOG';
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
     * visually-identical strings.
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
