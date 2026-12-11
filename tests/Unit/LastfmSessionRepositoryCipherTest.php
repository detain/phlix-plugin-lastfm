<?php

/**
 * Unit::LastfmSessionRepositoryCipherTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Phlix\Shared\Security\SodiumTokenCipher;
use Phlix\Shared\Security\TokenCipherInterface;
use ReflectionNamedType;
use ReflectionParameter;
use Workerman\MySQL\Connection;

/**
 * S-lastfm-18 (plugin-side leg, phlix-lastfm-007): the session repository
 * gains an OPTIONAL at-rest cipher seam typed on the phlix-shared v0.60.0
 * cipher SSOT, mirroring the server delegation shape (phlix-server
 * 65c17f7e6 / CipherSharedDelegationTest). Red-first pinned laws:
 *
 *  1. WIRING TRUTH — the constructor's cipher parameter is exactly
 *     {@see TokenCipherInterface}, nullable, defaulting to null, so an
 *     unmigrated host (no binding, no cipher) keeps today's byte-identical
 *     plaintext behavior.
 *  2. MIXED-SHAPE READ — plaintext and `v1:` envelope rows BOTH read
 *     correctly through a configured cipher (the plan's acceptance law;
 *     the shared cipher's untagged pass-through is the per-row shape
 *     detection, transitional like the server's 089 posture).
 *  3. PRE-CHANGE CIPHERTEXT CONTINUITY — the envelope fixtures below were
 *     captured in scratch BEFORE this seam landed, built with raw sodium
 *     in the frozen host/server writer shape (`v1:` + base64(nonce ||
 *     ciphertext)) against the shared SSOT's key; the plugin read path
 *     opens them byte-identical (lane register FIX-plate-lastfm.md carries
 *     the generating script + output).
 *  4. NEVER-FORWARD-THE-ENVELOPE — a recognised envelope that fails
 *     authentication reads as "not connected" (null), and an envelope row
 *     met by a cipher-less repository is REFUSED at the boundary instead
 *     of leaking `v1:` bytes into signed dispatch (the short fixture is
 *     deliberately ≤ the 64-byte session-field cap: without the refusal
 *     leg the raw envelope would flow upstream as a permanently-401ing
 *     bearer token, finding -043 class).
 *  5. ROTATION GUARD UNDER CIPHER — the key-qualified delete (law
 *     phlix-lastfm-015) cannot value-match a random-nonce envelope from
 *     the plaintext it holds, so it re-qualifies: read the stored bytes,
 *     decrypt, compare, and delete ONLY on the exact stored envelope —
 *     the DELETE stays a single atomic value-equality statement, and a
 *     mid-flight rotation (or a failed-auth row) deletes nothing.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmSessionRepository::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmSessionRepositoryCipherTest extends TestCase
{
    /** Key that produced the captured fixtures below (lane register). */
    private const CAPTURED_KEY_HEX = '2222222222222222222222222222222222222222222222222222222222222222';

    /** Host-writer-shaped envelope for a realistic session key, captured pre-seam. */
    private const HOST_ERA_ENVELOPE =
        'v1:AQIDBAUGBwgJCgsMDQ4PEBESExQVFhcYFNnH8B0XRZKdYp05oFlxd5wHYxyXYNVCbu38r/kzrolFxwVn'
        . 'sORv0hxRORjq5G4qErbrAPKCNEP18gKlT2prWfphqw==';

    /** Plaintext the captured envelope opens to. */
    private const HOST_ERA_PLAINTEXT = 'lastfm-session-key-8f14e45fceea167a5a36dedd4bea2543';

    /**
     * Short-plaintext envelope (plaintext 'x'), 59 bytes: INSIDE the
     * 64-byte session-field cap, so it is the load-bearing shape for law 4's
     * no-cipher refusal arm (an over-cap envelope would be refused by the
     * boundary alone and the pin would be vacuous).
     */
    private const SHORT_ENVELOPE = 'v1:AQIDBAUGBwgJCgsMDQ4PEBESExQVFhcYxFiv0aghnaQCfX2Yh6uzRog=';

    /**
     * Scripted connection double: dispatches `query()` by SQL shape and
     * records every [sql, params] call for assertion.
     *
     * @param array<string, list<array<string, mixed>>> $results keyed by match token
     * @param list<array{0: string, 1: array<string, mixed>}> $calls out-record
     */
    private function scriptedConnection(array $results, array &$calls): Connection&MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string|int, mixed> $params */
            function (string $sql, array $params = []) use ($results, &$calls): array {
                $calls[] = [$sql, $params];
                foreach ($results as $token => $rows) {
                    if (str_contains($sql, $token)) {
                        return $rows;
                    }
                }

                return [];
            }
        );

        return $db;
    }

    private function capturedKeyCipher(): TokenCipherInterface
    {
        $hex = self::CAPTURED_KEY_HEX;
        return new SodiumTokenCipher((string) hex2bin($hex));
    }

    public function testCipherSeamTypesOnTheSharedContract(): void
    {
        $parameter = new ReflectionParameter([LastfmSessionRepository::class, '__construct'], 'cipher');
        $type = $parameter->getType();

        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertSame(TokenCipherInterface::class, $type->getName());
        $this->assertTrue($type->allowsNull());
        $this->assertTrue($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() === null);
    }

    public function testSaveLandsSharedEnvelopeReadBackThroughSeam(): void
    {
        $cipher = $this->capturedKeyCipher();
        $calls = [];
        $db = $this->scriptedConnection([], $calls);

        $repo = new LastfmSessionRepository($db, $cipher);
        $repo->save('user-1', self::HOST_ERA_PLAINTEXT);

        $this->assertCount(1, $calls);
        [$sql, $params] = $calls[0];
        $this->assertStringContainsString('INSERT INTO lastfm_sessions', $sql);
        $stored = $params['session_key'];
        $this->assertIsString($stored);
        $this->assertStringStartsWith('v1:', $stored);
        $this->assertSame(self::HOST_ERA_PLAINTEXT, $cipher->decrypt($stored));

        // And the repository's own read path opens what its write path emitted.
        $readCalls = [];
        $reader = new LastfmSessionRepository(
            $this->scriptedConnection(['SELECT user_id' => [[
                'user_id' => 'user-1',
                'session_key' => $stored,
                'connected_at' => '2026-12-11 00:00:00',
            ]]], $readCalls),
            $cipher,
        );
        $row = $reader->findByUserId('user-1');
        $this->assertNotNull($row);
        $this->assertSame(self::HOST_ERA_PLAINTEXT, $row['session_key']);
    }

    /**
     * Acceptance law (plan S-lastfm-18): mixed plaintext + encrypted rows
     * both decrypt/read correctly under a configured cipher.
     */
    #[DataProvider('mixedShapeRows')]
    public function testMixedShapesReadCorrectlyUnderConfiguredCipher(string $stored, string $expected): void
    {
        $calls = [];
        $repo = new LastfmSessionRepository(
            $this->scriptedConnection(['SELECT user_id' => [[
                'user_id' => 'user-1',
                'session_key' => $stored,
                'connected_at' => '2026-12-11 00:00:00',
            ]]], $calls),
            $this->capturedKeyCipher(),
        );

        $row = $repo->findByUserId('user-1');
        $this->assertNotNull($row, 'a recognised-or-legacy row must read, never strand the user');
        $this->assertSame($expected, $row['session_key']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function mixedShapeRows(): array
    {
        return [
            'pre-change host-era ciphertext fixture' => [self::HOST_ERA_ENVELOPE, self::HOST_ERA_PLAINTEXT],
            'legacy plaintext pass-through (drop-in upgrade)' => ['SK-legacy-plaintext', 'SK-legacy-plaintext'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function authFailureEnvelopes(): array
    {
        return [
            'host-era envelope (over the field cap)' => [self::HOST_ERA_ENVELOPE],
            // ≤64-fixture law (header item 4): the over-cap leg is vacuous
            // WITHOUT this one — the boundary already rejects ~130-byte
            // ciphertext, so a neutered auth-fail arm would still pass it.
            // This 59-byte in-cap envelope makes the refuse arm observable:
            // passthrough would flow it upstream as a live bearer token.
            'in-cap short envelope (auth-fail conviction)' => [self::SHORT_ENVELOPE],
        ];
    }

    #[DataProvider('authFailureEnvelopes')]
    public function testEnvelopeFailingAuthenticationReadsAsNotConnected(string $stored): void
    {
        $foreignCipher = new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $calls = [];
        $repo = new LastfmSessionRepository(
            $this->scriptedConnection(['SELECT user_id' => [[
                'user_id' => 'user-1',
                'session_key' => $stored,
                'connected_at' => '2026-12-11 00:00:00',
            ]]], $calls),
            $foreignCipher,
        );

        $this->assertNull(
            $repo->findByUserId('user-1'),
            'a recognised envelope that fails auth must strand the row for re-authorization, never return the envelope'
        );
    }

    public function testUnmigratedHostReadsPlaintextVerbatimWithoutCipher(): void
    {
        $calls = [];
        $repo = new LastfmSessionRepository(
            $this->scriptedConnection(['SELECT user_id' => [[
                'user_id' => 'user-1',
                'session_key' => 'SK-as-host-writes-today',
                'connected_at' => '2026-12-11 00:00:00',
            ]]], $calls),
        );

        $row = $repo->findByUserId('user-1');
        $this->assertNotNull($row);
        $this->assertSame('SK-as-host-writes-today', $row['session_key']);
    }

    public function testEnvelopeRowRefusedWhenNoCipherConfigured(): void
    {
        $calls = [];
        $repo = new LastfmSessionRepository(
            $this->scriptedConnection(['SELECT user_id' => [[
                'user_id' => 'user-1',
                'session_key' => self::SHORT_ENVELOPE,
                'connected_at' => '2026-12-11 00:00:00',
            ]]], $calls),
        );

        $this->assertNull(
            $repo->findByUserId('user-1'),
            'a v1:-tagged row met by a cipher-less repository must refuse at the shape '
            . 'boundary — the fixture is deliberately inside the 64-byte cap, so WITHOUT '
            . 'the refusal leg the raw envelope would flow into signed dispatch'
        );
    }

    public function testKeyedDeleteRequalifiesOnStoredEnvelopeBytes(): void
    {
        $calls = [];
        $repo = new LastfmSessionRepository(
            $this->scriptedConnection([
                'SELECT session_key' => [['session_key' => self::HOST_ERA_ENVELOPE]],
            ], $calls),
            $this->capturedKeyCipher(),
        );

        $repo->delete('user-1', self::HOST_ERA_PLAINTEXT);

        $this->assertCount(2, $calls);
        [$scanSql] = $calls[0];
        $this->assertStringContainsString('SELECT session_key', $scanSql);
        [$deleteSql, $deleteParams] = $calls[1];
        $this->assertStringContainsString('DELETE FROM lastfm_sessions', $deleteSql);
        $this->assertStringContainsString('session_key = :session_key', $deleteSql);
        $this->assertSame(
            self::HOST_ERA_ENVELOPE,
            $deleteParams['session_key'],
            'the DELETE must re-qualify on the EXACT stored envelope bytes — single-statement value equality keeps '
            . 'the phlix-lastfm-015 rotation guard even though envelopes are nonce-random'
        );
    }

    public function testKeyedDeleteDeclinesWhenRowRotated(): void
    {
        $rotated = (new SodiumTokenCipher((string) hex2bin(self::CAPTURED_KEY_HEX)))
            ->encrypt('a-fresh-key-rotated-mid-flight');
        $calls = [];
        $repo = new LastfmSessionRepository(
            $this->scriptedConnection(['SELECT session_key' => [['session_key' => $rotated]]], $calls),
            $this->capturedKeyCipher(),
        );

        $repo->delete('user-1', 'the-stale-key-the-failing-call-used');

        foreach ($calls as [$sql]) {
            $this->assertStringNotContainsString(
                'DELETE FROM',
                $sql,
                'a rotated stored session must survive the stale-key delete'
            );
        }
    }

    public function testKeyedDeleteDeclinesWhenEnvelopeFailsAuthentication(): void
    {
        $calls = [];
        $repo = new LastfmSessionRepository(
            $this->scriptedConnection(['SELECT session_key' => [['session_key' => self::HOST_ERA_ENVELOPE]]], $calls),
            new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
        );

        $repo->delete('user-1', 'whatever-key-was-used');

        foreach ($calls as [$sql]) {
            $this->assertStringNotContainsString('DELETE FROM', $sql);
        }
    }

    public function testKeyedDeleteMatchesLegacyPlaintextUnderCipher(): void
    {
        $calls = [];
        $repo = new LastfmSessionRepository(
            $this->scriptedConnection(['SELECT session_key' => [['session_key' => 'PLAIN-LEGACY-ROW']]], $calls),
            $this->capturedKeyCipher(),
        );

        $repo->delete('user-1', 'PLAIN-LEGACY-ROW');

        $this->assertCount(2, $calls);
        [, $deleteParams] = $calls[1];
        $this->assertSame('PLAIN-LEGACY-ROW', $deleteParams['session_key']);
    }

    public function testUnkeyedDeleteStaysSingleStatementUnderCipher(): void
    {
        $calls = [];
        $repo = new LastfmSessionRepository($this->scriptedConnection([], $calls), $this->capturedKeyCipher());

        $repo->delete('user-1');

        $this->assertCount(1, $calls, 'the disconnect arm deletes by user_id alone — no scan, ever');
        [$sql, $params] = $calls[0];
        $this->assertStringContainsString('DELETE FROM lastfm_sessions WHERE user_id = :user_id', $sql);
        $this->assertArrayNotHasKey('session_key', $params);
    }

    public function testKeyedDeleteWithoutCipherUnchangedSingleStatement(): void
    {
        $calls = [];
        $repo = new LastfmSessionRepository($this->scriptedConnection([], $calls));

        $repo->delete('user-1', 'SK');

        $this->assertCount(1, $calls, 'null-cipher behavior is byte-identical to the pre-seam writer');
        [$sql, $params] = $calls[0];
        $this->assertStringContainsString(
            'DELETE FROM lastfm_sessions WHERE user_id = :user_id AND session_key = :session_key',
            $sql
        );
        $this->assertSame('SK', $params['session_key']);
    }

    public function testRepoEmittedEnvelopeOpensUnderRawSodiumPrimitives(): void
    {
        $cipher = $this->capturedKeyCipher();
        $key = (string) hex2bin(self::CAPTURED_KEY_HEX);
        $calls = [];
        $db = $this->scriptedConnection([], $calls);

        (new LastfmSessionRepository($db, $cipher))->save('user-1', 'cross-vector-token');
        $emitted = $calls[0][1]['session_key'];
        $this->assertIsString($emitted);

        $payload = (string) base64_decode(substr($emitted, strlen('v1:')), true);
        $this->assertSame(
            'cross-vector-token',
            sodium_crypto_secretbox_open(
                substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $key,
            ),
            'plugin-emitted envelopes must open under raw sodium so the host<->plugin cross-deploy window stays safe'
        );
    }
}
