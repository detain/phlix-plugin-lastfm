<?php

/**
 * Unit::LastfmApiTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Phlix\Plugins\Scrobbler\Lastfm\LogSafety;

/**
 * Unit tests for {@see LastfmApi}.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 0.15.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmApi::class)]
final class LastfmApiTest extends TestCase
{
    /**
     * Worked example from the Last.fm Web Service authentication docs:
     * the api_sig is the MD5 of the alphabetically-sorted concatenation
     * of (key . value) for every parameter except `format`/`callback`,
     * followed by the shared secret. Fixtures and the external golden live
     * in {@see LastfmSignatureVectorsTest} (S-lastfm-22) so this test and
     * the host twin check against one anchor, not against each other.
     */
    public function testBuildApiSigMatchesLastfmWorkedExample(): void
    {
        $vector = LastfmSignatureVectorsTest::VECTORS['docs_worked_example'];

        $api = new LastfmApi($vector['api_key'], $vector['secret']);

        // The seam exposes steps 1-3 (sorted key.value concatenation, no
        // secret); the documented signature is the MD5 of that input with
        // the secret folded on at the end, which signParams() does over
        // this same seam (phlix-lastfm-029 sealed the signer itself).
        $input = $api->signatureInputForTests($vector['params']);
        $this->assertSame($vector['input'], $input);
        // Golden hex from md5sum provenance — a real external anchor, not
        // the vacuous md5(X) == md5(X) this assertion used to be.
        $this->assertSame($vector['sig'], md5($input . $vector['secret']));
    }

    public function testBuildApiSigSkipsFormatAndCallback(): void
    {
        $vector = LastfmSignatureVectorsTest::VECTORS['format_and_callback_dropped'];

        $api = new LastfmApi($vector['api_key'], $vector['secret']);
        $input = $api->signatureInputForTests($vector['params']);
        $this->assertSame($vector['input'], $input);
        $this->assertSame($vector['sig'], md5($input . $vector['secret']));
    }

    public function testGetSessionReturnsSessionKeyAndUsernameOnSuccess(): void
    {
        $api = $this->apiWith(200, json_encode([
            'session' => ['key' => 'SESSION_KEY', 'name' => 'rj'],
        ]));
        $session = $api->getSession('TOKEN');
        $this->assertNotNull($session);
        $this->assertSame('SESSION_KEY', $session['session_key']);
        $this->assertSame('rj', $session['username']);
    }

    public function testGetSessionReturnsNullOnHttpError(): void
    {
        $api = $this->apiWith(403, json_encode(['error' => 14, 'message' => 'Unauthorized Token']));
        $this->assertNull($api->getSession('BAD_TOKEN'));
    }

    /**
     * S-lastfm-024 (phlix-lastfm-030): the session payload is trusted only
     * inside the 2xx window — a non-2xx answer smuggling a full, valid-shape
     * session key is a forged verdict from a repointed endpoint, never a
     * token exchange. Same trust law as updateNowPlaying()/scrobble().
     */
    public function testGetSessionRejectsSessionPayloadOnNonSuccessStatus(): void
    {
        $sessionBody = (string) json_encode([
            'session' => ['key' => 'SESSION_KEY', 'name' => 'rj'],
        ]);
        foreach ([301, 307, 400, 403, 429, 500] as $status) {
            $api = $this->apiWith($status, $sessionBody);
            $this->assertNull($api->getSession('TOKEN'), "forged session smuggled on status {$status}");
        }
    }

    /**
     * The error envelope is the wire's own per-session-key failure flag and
     * convicts even on a 200 that also carries a session object — a
     * revoked-token answer must not hydrate a session.
     */
    public function testGetSessionRejectsErrorEnvelopeAlongsideSession(): void
    {
        $api = $this->apiWith(200, json_encode([
            'error' => 17,
            'message' => 'Session failed',
            'session' => ['key' => 'SESSION_KEY', 'name' => 'rj'],
        ]));
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testGetSessionReturnsNullOnUnparseableBody(): void
    {
        $api = $this->apiWith(200, 'not-json');
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testGetSessionReturnsNullWhenSessionNotArray(): void
    {
        // session is present but not an array (e.g., a string)
        $api = $this->apiWith(200, json_encode(['session' => 'not-an-array']));
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testGetSessionReturnsNullWhenKeyIsEmpty(): void
    {
        // session key is an empty string
        $api = $this->apiWith(200, json_encode(['session' => ['key' => '', 'name' => 'username']]));
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testGetSessionReturnsNullWhenNameIsEmpty(): void
    {
        // session name is an empty string
        $api = $this->apiWith(200, json_encode(['session' => ['key' => 'sessionkey', 'name' => '']]));
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testGetSessionReturnsNullWhenKeyIsNotString(): void
    {
        // session key is a number instead of string
        $api = $this->apiWith(200, json_encode(['session' => ['key' => 12345, 'name' => 'username']]));
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testGetSessionReturnsNullWhenNameIsNotString(): void
    {
        // session name is a number instead of string
        $api = $this->apiWith(200, json_encode(['session' => ['key' => 'sessionkey', 'name' => 12345]]));
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testGetSessionRejectsOversizedSessionKey(): void
    {
        // Plaintext domain bound MAX_SESSION_FIELD_BYTES=64: a hostile or
        // compromised response carrying a 65-byte key must be rejected at the
        // API boundary, not left for sql_mode to truncate (the widened
        // VARCHAR(255) column stores envelopes, not oversized plaintext).
        // The cap is byte-based, deliberately stricter than a char count.
        $api = $this->apiWith(200, json_encode([
            'session' => ['key' => str_repeat('K', 65), 'name' => 'rj'],
        ]));
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testGetSessionAcceptsExactlySizedSixtyFourByteKey(): void
    {
        $api = $this->apiWith(200, json_encode([
            'session' => ['key' => str_repeat('K', 64), 'name' => 'rj'],
        ]));
        $session = $api->getSession('TOKEN');
        $this->assertNotNull($session);
        $this->assertSame(64, strlen($session['session_key']));
    }

    public function testGetSessionRejectsControlCharactersInUsername(): void
    {
        // Raw control chars in `username` must not persist (secaudit m-4).
        $api = $this->apiWith(200, json_encode([
            'session' => ['key' => 'SESSION_KEY', 'name' => "rj\ra"],
        ]));
        $this->assertNull($api->getSession('TOKEN'));

        $api = $this->apiWith(200, json_encode([
            'session' => ['key' => 'SESSION' . "\x00" . '_KEY', 'name' => 'rj'],
        ]));
        $this->assertNull($api->getSession('TOKEN'));
    }

    /**
     * The widened rejection (phlix-lastfm-026): C1 8-bit controls and
     * Unicode format characters are LEGAL UTF-8 and sailed through the old
     * byte-only C0 check — an invisible CSI smuggles terminal escapes and a
     * zero-width forges a visually-identical username into the stored
     * session row. They now convict via the shared LogSafety class.
     */
    public function testGetSessionRejectsC1AndFormatCharactersInSessionFields(): void
    {
        $cases = [
            'C1 CSI in username' => ['key' => 'SESSION_KEY', 'name' => "rj\u{009B}a"],
            'C1 OSC in key' => ['key' => "SESSION\u{009D}_KEY", 'name' => 'rj'],
            'zero-width space in username' => ['key' => 'SESSION_KEY', 'name' => "rj\u{200B}a"],
            'BOM in username' => ['key' => 'SESSION_KEY', 'name' => "\u{FEFF}rj"],
        ];
        foreach ($cases as $label => $session) {
            $api = $this->apiWith(200, (string) json_encode(['session' => $session]));
            $this->assertNull($api->getSession('TOKEN'), $label);
        }
    }

    /**
     * The acceptance side of the widened check (regression law): it must
     * convict controls and format characters, NOT multi-byte text — accented,
     * CJK, Cyrillic and supplementary-plane names are legitimate code points
     * outside C0/C1/DEL/Cf and must survive normalization untouched.
     */
    public function testGetSessionAcceptsLegitMultiByteUsernames(): void
    {
        $names = ['José', 'Björk', '山田太郎', "Никита\u{1F3A4}"];
        foreach ($names as $name) {
            $api = $this->apiWith(200, (string) json_encode([
                'session' => ['key' => 'SESSION_KEY', 'name' => $name],
            ]));
            $session = $api->getSession('TOKEN');
            $this->assertNotNull($session, "legit multi-byte username refused: {$name}");
            $this->assertSame($name, $session['username']);
        }
    }

    public function testGetSessionTrimsSurroundingWhitespace(): void
    {
        $api = $this->apiWith(200, json_encode([
            'session' => ['key' => "  SESSION_KEY\t", 'name' => " rj\n"],
        ]));
        $session = $api->getSession('TOKEN');
        $this->assertNotNull($session);
        $this->assertSame('SESSION_KEY', $session['session_key']);
        $this->assertSame('rj', $session['username']);
    }

    public function testUpdateNowPlayingReturnsTrueOn200(): void
    {
        $api = $this->apiWith(200, json_encode([
            'nowplaying' => ['track' => ['#text' => 'Song'], 'artist' => ['#text' => 'Artist']],
        ]));
        $this->assertTrue($api->updateNowPlaying('SK', 'Song', 'Artist')->success);
    }

    public function testUpdateNowPlayingReturnsFalseOnApiError(): void
    {
        $api = $this->apiWith(200, json_encode(['error' => 9, 'message' => 'Invalid session key']));
        $this->assertFalse($api->updateNowPlaying('SK', 'Song', 'Artist')->success);
    }

    public function testScrobbleReturnsTrueOn200(): void
    {
        $api = $this->apiWith(200, json_encode([
            'scrobbles' => ['scrobble' => ['track' => ['#text' => 'Song']]],
        ]));
        $this->assertTrue($api->scrobble('SK', 'Song', 'Artist', 'Album', 1700000000)->success);
    }

    public function testScrobbleReturnsFalseOn500(): void
    {
        $api = $this->apiWith(500, '');
        $this->assertFalse($api->scrobble('SK', 'Song', 'Artist')->success);
    }

    /**
     * M-03 [review lastfm__srphp M03] — recorded-shape refusal: Last.fm
     * answers a refused submission with HTTP 200, no top-level `error`, and
     * `scrobbles.@attr` carrying accepted=0/ignored=1 plus the per-scrobble
     * ignore reason. That is a rejection, not a success.
     */
    public function testScrobble200WithIgnoredAttrIsRejectedAndCarriesReason(): void
    {
        $recorded = json_encode([
            'scrobbles' => [
                '@attr' => ['accepted' => '0', 'ignored' => '1', 'total' => '1'],
                'scrobble' => [
                    'artist' => ['#text' => 'Artist'],
                    'track'  => ['#text' => 'Song'],
                    'ignore' => ['#text' => 'true', '@attr' => ['reason' => 'banned']],
                ],
            ],
        ]);
        $api = $this->apiWith(200, $recorded);

        $outcome = $api->scrobble('SK', 'Song', 'Artist', null, 1700000000);

        $this->assertFalse($outcome->success, '200-but-ignored must not be reported as success');
        $this->assertSame(0, $outcome->accepted);
        $this->assertSame(1, $outcome->ignored);
        $this->assertSame('banned', $outcome->ignoreReason);
        // The reason must reach the log line the scrobbler emits (M-04 wiring):
        $this->assertArrayHasKey('ignore_reason', $outcome->logContext());
        $this->assertSame('banned', $outcome->logContext()['ignore_reason']);
    }

    /**
     * LFM-S4: an oversize, control-character-laden envelope message and
     * ignore reason arriving through the API seam reach the outcome and its
     * log context scrubbed and bounded.
     */
    public function testOversizeControlCharEnvelopeMessageIsScrubbedAtTheApiSeam(): void
    {
        $hostile = "bad\r\nINJECTED line\x00\x07" . str_repeat('x', 1000) . 'TAIL-MUST-NOT-SURVIVE';
        $api = $this->apiWith(200, (string) json_encode(['error' => 6, 'message' => $hostile]));

        $outcome = $api->scrobble('SK', 'Song', 'Artist', null, 1700000000);

        $this->assertFalse($outcome->success);
        $message = (string) $outcome->errorMessage;
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $message);
        $this->assertStringStartsWith('bad  INJECTED line', $message);
        $this->assertStringNotContainsString('TAIL-MUST-NOT-SURVIVE', $message);
        $this->assertStringContainsString('truncated', $message);
        $this->assertLessThanOrEqual(
            LogSafety::MAX_RESPONSE_STRING_BYTES + LogSafety::MAX_MARKER_BYTES,
            strlen($message),
        );
        $this->assertSame($message, $outcome->logContext()['error_message']);
    }

    public function testOversizeControlCharIgnoreReasonIsScrubbedAtTheApiSeam(): void
    {
        $hostile = "dup\nlicate\x1B[31m" . str_repeat('y', 1000) . 'TAIL-MUST-NOT-SURVIVE';
        $api = $this->apiWith(200, (string) json_encode([
            'scrobbles' => [
                '@attr' => ['accepted' => '0', 'ignored' => '1'],
                'scrobble' => ['ignore' => ['@attr' => ['reason' => $hostile]]],
            ],
        ]));

        $outcome = $api->scrobble('SK', 'Song', 'Artist', null, 1700000000);

        $reason = (string) $outcome->ignoreReason;
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $reason);
        $this->assertStringStartsWith('dup licate', $reason);
        $this->assertStringNotContainsString('TAIL-MUST-NOT-SURVIVE', $reason);
        $this->assertStringContainsString('truncated', $reason);
        $this->assertSame($reason, $outcome->logContext()['ignore_reason']);
    }

    /** The @attr-accepted twin: accepted=1/ignored=0 keeps the success verdict. */
    public function testScrobble200WithAcceptedAttrSucceeds(): void
    {
        $recorded = json_encode([
            'scrobbles' => [
                '@attr' => ['accepted' => '1', 'ignored' => '0', 'total' => '1'],
                'scrobble' => ['artist' => ['#text' => 'Artist'], 'track' => ['#text' => 'Song']],
            ],
        ]);
        $api = $this->apiWith(200, $recorded);

        $outcome = $api->scrobble('SK', 'Song', 'Artist', null, 1700000000);

        $this->assertTrue($outcome->success);
        $this->assertSame(1, $outcome->accepted);
        $this->assertSame(0, $outcome->ignored);
        $this->assertNull($outcome->ignoreReason);
    }

    /**
     * Shape-variance law (per the review's fix-essence): an absent or
     * non-numeric `@attr` keeps the permissive verdict — the parser must
     * never turn a Last.fm format change into crashed scrobbling. The
     * fixture in testScrobbleReturnsTrueOn200 pins the absent half.
     */
    public function testScrobbleGarbageAttrKeepsPermissiveSuccess(): void
    {
        $recorded = json_encode([
            'scrobbles' => ['@attr' => ['accepted' => 'yes', 'ignored' => ['weird']], 'scrobble' => []],
        ]);
        $api = $this->apiWith(200, $recorded);

        $outcome = $api->scrobble('SK', 'Song', 'Artist', null, 1700000000);

        $this->assertTrue($outcome->success);
        $this->assertNull($outcome->accepted);
        $this->assertNull($outcome->ignored);
    }

    /** Some recorded deliveries carry the reason as a direct `reason` key. */
    public function testScrobbleIgnoreReasonFromDirectKeyShape(): void
    {
        $recorded = json_encode([
            'scrobbles' => [
                '@attr' => ['accepted' => '0', 'ignored' => '1'],
                'scrobble' => ['ignore' => ['#text' => 'true', 'reason' => 'duplicate']],
            ],
        ]);
        $api = $this->apiWith(200, $recorded);

        $outcome = $api->scrobble('SK', 'Song', 'Artist', null, 1700000000);

        $this->assertFalse($outcome->success);
        $this->assertSame('duplicate', $outcome->ignoreReason);
    }

    /**
     * W-min52 M-20 [review lastfm minors W-min52] — a RECORDED payload,
     * held verbatim as wire text (the Last.fm API documentation's sample
     * JSON response for track.scrobble), not a hand-crafted json_encode
     * array. Real deliveries carry the full entry shape — album/
     * albumArtist blocks, an empty ignoredMessage with a `_type` marker,
     * a url-bearing track element keyed `name` instead of `#text` — and
     * the @attr verdict parser must ride that shape unchanged.
     */
    public function testRecordedDocsPayloadWithFullScrobbleEntryParsesAttrVerdict(): void
    {
        $recorded = <<<'JSON'
{
   "scrobbles": {
      "scrobble": [
         {
            "artist": {
               "mbid": "",
               "#text": "Pigbag"
            },
            "track": {
               "url": "https://www.last.fm/music/Pigbag/_/Papa+Was+a+Rollin+Stone",
               "name": "Papa Was a Rollin Stone"
            },
            "album": {
               "mbid": "",
               "#text": "Papa Was a Rollin'"
            },
            "albumArtist": {
               "mbid": "",
               "#text": "Pigbag"
            },
            "ignoredMessage": {
               "code": "0",
               "#text": "",
               "_type": "int"
            }
         }
      ],
      "@attr": {
         "accepted": "1",
         "ignored": "0"
      }
   }
}
JSON;
        $api = $this->apiWith(200, $recorded);

        $outcome = $api->scrobble('SK', 'Papa Was a Rollin Stone', 'Pigbag', null, 1700000000);

        $this->assertTrue($outcome->success, 'the documented accepted verdict must survive the recorded shape');
        $this->assertSame(1, $outcome->accepted);
        $this->assertSame(0, $outcome->ignored);
        $this->assertNull($outcome->ignoreReason);
    }

    /**
     * S-lastfm-025 (phlix-lastfm-039): the `@var array<string,mixed>`
     * annotation behind {@see LastfmApi}'s decode used to be a claim, not a
     * check — a top-level JSON ARRAY passed the `is_array()` leg and flowed
     * on, where every `error` lookup misses on integer keys. The empty list
     * is the sharpest shape: `[]` decoded to `[]`, `isset($decoded['error'])`
     * read false, and a 200 answering a bare list was reported as an
     * ACCEPTED scrobble. The list guard refuses it, so a list-shaped body
     * now meets the honest unparseable-failure path instead.
     */
    public function testListShapedBodyIsRefusedNotAdmittedBehindTheObjectClaim(): void
    {
        // A list smuggling an error-shaped ENTRY still carries no readable
        // top-level envelope: the verdict is the unparseable shape, never a
        // fabricated code, and never success.
        $api = $this->apiWith(200, '[{"error":9,"message":"Invalid session key"}]');
        $outcome = $api->scrobble('SK', 'Song', 'Artist', null, 1700000000);
        $this->assertFalse($outcome->success, 'a list-shaped 200 must never read as an accepted scrobble');
        $this->assertNull($outcome->errorCode, 'the integer-keyed entry is not a readable envelope');
        $this->assertFalse($outcome->transient, 'a 2xx unparseable body is terminal, not a transport hiccup');

        // The empty list — the exact shape an assoc decode cannot tell apart
        // from an empty object — is refused on the now-playing leg too.
        $npApi = $this->apiWith(200, '[]');
        $this->assertFalse(
            $npApi->updateNowPlaying('SK', 'Song', 'Artist')->success,
            'a bare empty list is not a verdict-bearing object',
        );

        // The object road is untouched: a real error envelope still parses.
        $objApi = $this->apiWith(200, '{"error":9,"message":"Invalid session key"}');
        $objOutcome = $objApi->scrobble('SK', 'Song', 'Artist', null, 1700000000);
        $this->assertFalse($objOutcome->success);
        $this->assertSame(9, $objOutcome->errorCode, 'object-shaped bodies keep parsing exactly as before');
    }

    /**
     * S-lastfm-025 (phlix-lastfm-039): the `@attr` counts arrive through
     * json_decode and can be giant; the rejection message sums
     * `accepted + ignored`, which at the int ceiling overflows to a float,
     * and naive concatenation rendered that float in exponent notation —
     * an operator-facing line reading "ignored 1 of
     * 9.2233720368548E+18 submissions". Both numbers must render as plain
     * digit strings.
     */
    public function testGiantAttrCountsRenderAsIntegerStringsInTheRejectedMessage(): void
    {
        $api = $this->apiWith(
            200,
            '{"scrobbles":{"@attr":{"accepted":"9223372036854775807","ignored":"1"}}}',
        );

        $outcome = $api->scrobble('SK', 'Song', 'Artist', null, 1700000000);

        $this->assertFalse($outcome->success);
        $this->assertStringNotContainsString(
            'E+',
            (string) $outcome->errorMessage,
            'no exponent notation may reach an operator-facing message',
        );
        $this->assertSame(
            'Last.fm ignored 1 of 9223372036854775808 scrobble submissions',
            $outcome->errorMessage,
            'the overflowed sum prints its full digit expansion',
        );
    }

    public function testScrobbleIncludesSortedSignatureAndTimestamp(): void
    {
        $captured = ['url' => '', 'body' => ''];
        $http = function (string $url, string $body) use (&$captured) {
            $captured['url'] = $url;
            $captured['body'] = $body;
            return ['status' => 200, 'body' => '{"scrobbles":{}}'];
        };
        $api = new LastfmApi('K', 'S', null, $http);
        $api->scrobble('SK', 'Song', 'Artist', 'Album', 1700000000);

        parse_str($captured['body'], $parsed);
        $this->assertSame('track.scrobble', $parsed['method'] ?? null);
        $this->assertSame('Song', $parsed['track'] ?? null);
        $this->assertSame('Artist', $parsed['artist'] ?? null);
        $this->assertSame('Album', $parsed['album'] ?? null);
        $this->assertSame('1700000000', $parsed['timestamp'] ?? null);
        $this->assertSame('json', $parsed['format'] ?? null);
        $expectedSig = md5(
            'albumAlbumapi_keyKartistArtistmethodtrack.scrobbleskSKtimestamp1700000000trackSongS'
        );
        $this->assertSame($expectedSig, $parsed['api_sig'] ?? null);
    }

    /**
     * Build a LastfmApi backed by a stubbed HTTP runner.
     */
    private function apiWith(int $status, string|false $body): LastfmApi
    {
        $http = static function () use ($status, $body): array {
            return ['status' => $status, 'body' => is_string($body) ? $body : ''];
        };
        return new LastfmApi('API_KEY', 'SHARED_SECRET', null, $http);
    }
}
