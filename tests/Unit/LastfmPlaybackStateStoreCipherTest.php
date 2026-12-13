<?php

/**
 * Unit::LastfmPlaybackStateStoreCipherTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PDO;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Phlix\Shared\Security\SodiumTokenCipher;
use Phlix\Shared\Security\TokenCipherInterface;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use Workerman\MySQL\Connection;

/**
 * PLATE2-LASTFM-QUEUE — close the half-met gap the cipher review flagged:
 * the durable retry queue `lastfm_scrobble_claim` persisted the SAME
 * session key in plaintext while `lastfm_sessions` had just become
 * envelope-capable. The store gains the identical OPTIONAL cipher seam
 * ({@see LastfmSessionRepository} S-lastfm-18 shape): enqueue encrypts,
 * drain decrypts, and the shipped claim DDL widens `session_key` to
 * VARCHAR(255) so a worst-case envelope fits the column the repo owns.
 *
 * Red-first pinned laws (mirror of the repository suite, per finding):
 *  1. WIRING TRUTH — the ctor's cipher parameter is exactly
 *     {@see TokenCipherInterface}, nullable, default null: an unmigrated
 *     host keeps byte-identical plaintext behavior.
 *  2. ENCRYPT-AT-ENQUEUE — a keyed claimPair binds a `v1:` envelope at the
 *     session_key position, and the plaintext is NOT a substring of what
 *     flows to the server (the conviction: before the cure the raw key
 *     sat in that bind verbatim).
 *  3. DECRYPT-AT-DRAIN — a keyed dueClaims hands back the OPENED plaintext
 *     (the scrobbler signs with it; ciphertext must never reach Last.fm).
 *  4. MIXED-SHAPE READ — legacy plaintext rows pass through a keyed drain
 *     (untagged pass-through, drop-in upgrade), and an envelope written
 *     under a FOREIGN key is skipped row-wise, never leaked.
 *  5. CIPHER-LESS REFUSAL — an unmigrated reader refuses `v1:`-tagged
 *     rows; the fixture is deliberately inside the 64-byte session-field
 *     cap so the refusal leg is observable (over-cap ciphertext the old
 *     width already rejected would make this pin vacuous).
 *  6. CIPHER-LESS VERBATIM — claimPair without a cipher binds the
 *     plaintext byte-identically (legacy writer untouched).
 *  7. DDL WIDTH — the shipped claim CREATE carries VARCHAR(255) and the
 *     measured worst-case envelope (a full 64-byte session key) lands in
 *     (64, 255]: the widening is load-bearing, not decorative.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmMysqlPlaybackStateStore::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmPlaybackStateStoreCipherTest extends TestCase
{
    /** 64-hex key form accepted by the shared SSOT's fromConfig vocabulary. */
    private const KEY_HEX = '3333333333333333333333333333333333333333333333333333333333333333';

    /** Positional index of session_key in claimPair's bind list. */
    private const CLAIM_KEY_BIND_INDEX = 3;

    private function keyCipher(): TokenCipherInterface
    {
        return new SodiumTokenCipher((string) hex2bin(self::KEY_HEX));
    }

    /**
     * Scripted connection double: dispatches `query()` by SQL shape and
     * records every [sql, params] call for assertion (same house idiom as
     * LastfmSessionRepositoryCipherTest — store binds are positional lists).
     *
     * @param array<string, list<array<string, mixed>>> $results keyed by match token
     * @param list<array{0: string, 1: array<array-key, mixed>}> $calls out-record
     */
    private function scriptedConnection(array $results, array &$calls): Connection&MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<array-key, mixed> $params */
            function (string $sql, ?array $params = null) use ($results, &$calls): ?array {
                $calls[] = [$sql, $params ?? []];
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

    /**
     * A dueClaims-shaped row with every column the drain guard reads.
     *
     * @return array<string, mixed>
     */
    private function claimRow(string $sessionKey, string $suffix = 'pair'): array
    {
        return [
            'session_id'         => 'session-' . $suffix,
            'media_item_id'      => 'media-' . $suffix,
            'user_id'            => 'user-' . $suffix,
            'session_key'        => $sessionKey,
            'track'              => 'Track ' . $suffix,
            'artist'             => 'Artist ' . $suffix,
            'album'              => null,
            'scrobble_timestamp' => 1765000000,
            'attempts'           => 1,
        ];
    }

    /**
     * Law 1: the seam types on the shared contract, nullable, defaulting
     * to null — the unmigrated host constructor call stays arity-1.
     */
    public function testCipherSeamTypesOnTheSharedContract(): void
    {
        $parameter = new ReflectionParameter([LastfmMysqlPlaybackStateStore::class, '__construct'], 'cipher');
        $type = $parameter->getType();

        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertSame(TokenCipherInterface::class, $type->getName());
        $this->assertTrue($type->allowsNull());
        $this->assertTrue($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() === null);
    }

    /**
     * Law 2: a keyed enqueue must land the shared envelope, never the key.
     */
    public function testKeyedClaimStoresEnvelopeNotPlaintext(): void
    {
        $cipher = $this->keyCipher();
        $plain = str_repeat('k', LastfmApi::MAX_SESSION_FIELD_BYTES);
        $calls = [];
        $db = $this->scriptedConnection([], $calls);

        $won = (new LastfmMysqlPlaybackStateStore($db, $cipher))
            ->claimPair('session-1', 'media-1', 'user-1', $plain, 'Track', 'Artist', null, 1765000000);

        $this->assertTrue($won, 'a non-null INSERT result is the claim-won verdict');
        $this->assertCount(1, $calls);
        [$sql, $params] = $calls[0];
        $this->assertStringContainsString('INSERT IGNORE INTO `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`', $sql);

        $stored = $params[self::CLAIM_KEY_BIND_INDEX];
        $this->assertIsString($stored);
        $this->assertStringStartsWith('v1:', $stored, 'the session_key bind must carry the frozen envelope — plaintext at rest is the finding this leg closes');
        $this->assertStringNotContainsString($plain, $sql . serialize($params), 'the plaintext key must not appear anywhere in what flows to the server');
        $this->assertSame($plain, $cipher->decrypt($stored), 'what we bind must open under the very cipher that wrote it');
    }

    /**
     * Law 3: a keyed drain opens envelope rows before handing the job to
     * the scrobbler (the signed dispatch consumes this exact string).
     */
    public function testKeyedDrainReturnsOpenedPlaintext(): void
    {
        $cipher = $this->keyCipher();
        $plain = str_repeat('k', LastfmApi::MAX_SESSION_FIELD_BYTES);
        $envelope = $cipher->encrypt($plain);
        $calls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [$this->claimRow($envelope)]],
            $calls
        );

        $due = (new LastfmMysqlPlaybackStateStore($db, $cipher))->dueClaims(5);

        $this->assertCount(1, $due, 'an envelope row readable under the configured cipher must drain');
        $this->assertSame($plain, $due[0]['session_key'], 'the drain must hand plaintext upstream, never ciphertext');
    }

    /**
     * Law 4: mixed shapes under one keyed reader — a foreign-key envelope
     * is skipped row-wise, a legacy plaintext row survives (the shared
     * cipher's untagged pass-through is the transitional admission).
     */
    public function testKeyedDrainSkipsForeignEnvelopeAndKeepsLegacyPlaintext(): void
    {
        $cipher = $this->keyCipher();
        $foreign = new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $calls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [
                $this->claimRow($foreign->encrypt('sk-stranded-by-rotation'), 'rogue'),
                $this->claimRow('sk-legacy-plaintext-row', 'legacy'),
            ]],
            $calls
        );

        $due = (new LastfmMysqlPlaybackStateStore($db, $cipher))->dueClaims(5);

        $this->assertCount(1, $due, 'an envelope that fails authentication is skipped, not forwarded, not fatal');
        $this->assertSame('session-legacy', $due[0]['session_id']);
        $this->assertSame('sk-legacy-plaintext-row', $due[0]['session_key'], 'the drop-in upgrade path: pre-cure plaintext rows drain under the keyed reader');
    }

    /**
     * Law 5: an unmigrated (cipher-less) reader refuses `v1:`-tagged rows
     * while admitting plaintext verbatim. The envelope fixture is ≤ the
     * 64-byte cap, so without the refusal leg raw ciphertext would ride
     * upstream as a permanently-401ing bearer token (finding -043 class).
     */
    public function testCipherlessDrainRefusesEnvelopeWithinLegacyCap(): void
    {
        $shortEnvelope = $this->keyCipher()->encrypt('x');
        $this->assertLessThanOrEqual(
            LastfmApi::MAX_SESSION_FIELD_BYTES,
            strlen($shortEnvelope),
            'fixture premise: the refusal conviction requires an in-cap envelope the old width never rejected'
        );

        $calls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [
                $this->claimRow($shortEnvelope, 'cipher-era'),
                $this->claimRow('sk-host-writes-today', 'plain'),
            ]],
            $calls
        );

        $due = (new LastfmMysqlPlaybackStateStore($db))->dueClaims(5);

        $this->assertCount(1, $due);
        $this->assertSame('session-plain', $due[0]['session_id'], 'cipher-less reads keep admitting plaintext exactly as before');
        $this->assertSame('sk-host-writes-today', $due[0]['session_key']);
    }

    /**
     * Law 6: cipher-less enqueue is the byte-identical legacy writer —
     * the plaintext goes to the bind untagged, untouched.
     */
    public function testCipherlessClaimStoresPlaintextVerbatim(): void
    {
        $plain = 'sk-as-host-writes-today';
        $calls = [];
        $db = $this->scriptedConnection([], $calls);

        (new LastfmMysqlPlaybackStateStore($db))->claimPair('session-1', 'media-1', 'user-1', $plain, 'Track', 'Artist', 'Album', 1765000000);

        $this->assertCount(1, $calls);
        [, $params] = $calls[0];
        $this->assertSame($plain, $params[self::CLAIM_KEY_BIND_INDEX], 'null-cipher behavior is byte-identical to the pre-seam writer');
    }

    /**
     * Law 7: the repo-owned claim DDL carries the widened column, and the
     * measured worst-case envelope needs it — > 64 (the retired width) and
     * <= 255 (what ships). The migration-vs-live-shape lag story mirrors
     * the sessions-column register: hosts with a pre-widening table need
     * the owner ALTER before keying goes live.
     */
    public function testShippedClaimDdlWidthCarriesWorstCaseEnvelope(): void
    {
        $recorder = new class extends Connection
        {
            /** @var list<string> */
            public array $statements = [];

            public function __construct()
            {
                // Deliberately skip the parent ctor: no PDO handle is ever
                // opened; this recorder only observes the composed DDL.
            }

            public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
            {
                $this->statements[] = (string) $query;

                return [];
            }
        };

        (new CreateLastfmPlaybackStateTable())->up($recorder);

        $claimDdl = null;
        foreach ($recorder->statements as $sql) {
            if (str_contains($sql, CreateLastfmPlaybackStateTable::NAME_CLAIM)) {
                $claimDdl = $sql;
                break;
            }
        }
        $this->assertIsString($claimDdl, 'up() must ship the claim-table CREATE the store enqueues into');
        $this->assertSame(
            1,
            preg_match('/`session_key` VARCHAR\((\d+)\)/i', $claimDdl, $matches),
            'the claim session_key column must be declared with an explicit width'
        );
        $declaredWidth = (int) $matches[1];

        $worstCaseEnvelope = $this->keyCipher()->encrypt(str_repeat('k', LastfmApi::MAX_SESSION_FIELD_BYTES));
        $this->assertGreaterThan(
            64,
            strlen($worstCaseEnvelope),
            'premise of the widening: a worst-case envelope does NOT fit the retired 64-char column (INSERT IGNORE would silently truncate it there)'
        );
        $this->assertLessThanOrEqual(
            $declaredWidth,
            strlen($worstCaseEnvelope),
            'the shipped width must actually carry the largest envelope the cipher can emit for a capped session key'
        );

        $cipherProperty = new ReflectionProperty(LastfmMysqlPlaybackStateStore::class, 'cipher');
        $this->assertTrue($cipherProperty->isPrivate(), 'the seam stays private state like the repository mirror');
    }
}
