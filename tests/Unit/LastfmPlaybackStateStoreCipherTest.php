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
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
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

    /** Name of the session_key entry in claimPair's named bind map. */
    private const CLAIM_KEY_BIND_NAME = 'session_key';

    private function keyCipher(): TokenCipherInterface
    {
        return new SodiumTokenCipher((string) hex2bin(self::KEY_HEX));
    }

    /**
     * Scripted connection double: dispatches `query()` by SQL shape and
     * records every [sql, params] call for assertion (same house idiom as
     * LastfmSessionRepositoryCipherTest — the store binds by name, the
     * repo's one contract, since S-lastfm-013).
     *
     * Writes answer the way vendor workerman/mysql answers them — with the
     * affected-row COUNT, not a row set — because the drain's ownership
     * flip (phlix-lastfm-009) reads that count as its verdict. A scripted
     * row set must therefore only reach the SELECT legs.
     *
     * @param array<string, list<array<string, mixed>>> $results keyed by match token
     * @param list<array{0: string, 1: array<array-key, mixed>}> $calls out-record
     */
    private function scriptedConnection(array $results, array &$calls): Connection&MockObject
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<array-key, mixed> $params */
            function (string $sql, ?array $params = null) use ($results, &$calls): mixed {
                $calls[] = [$sql, $params ?? []];
                if (preg_match('/^\s*(UPDATE|DELETE|INSERT)/i', $sql) === 1) {
                    return $this->writeVerdict($sql);
                }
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
     * The write leg of the double: `1` (the row this caller was allowed to
     * write) for every statement whose state predicate still matches, `0`
     * for a write that arrives after the pair settled — which is exactly
     * the answer a drain must be able to act on.
     *
     * @return int|list<array<string, mixed>>
     */
    private function writeVerdict(string $sql): int|array
    {
        return preg_match("/AND state = '(queued|submitting)'/", $sql) === 1 ? 1 : [];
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

        $stored = $params[self::CLAIM_KEY_BIND_NAME];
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
        $this->assertSame($plain, $params[self::CLAIM_KEY_BIND_NAME], 'null-cipher behavior is byte-identical to the pre-seam writer');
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

    /**
     * Law 8: the logger seam is optional and last — an unmigrated caller
     * (and every existing wiring site) keeps the arity-1/arity-2 shape,
     * while the boundary drop below stays unconditional without one.
     */
    public function testBoundaryLoggerSeamIsOptionalAndNullable(): void
    {
        $parameter = new ReflectionParameter([LastfmMysqlPlaybackStateStore::class, '__construct'], 'logger');
        $type = $parameter->getType();

        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertSame(LoggerInterface::class, $type->getName());
        $this->assertTrue($type->allowsNull());
        $this->assertTrue($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() === null);
        $this->assertSame(2, $parameter->getPosition(), 'the log seam is appended after the cipher seam, never inserted before it');
    }

    /**
     * Law 9 (phlix-lastfm-016, cipher-less leg): an over-cap column value is
     * terminal-dropped at the drain, not skipped-and-refetched forever, and
     * the drop costs exactly one log line carrying the LENGTH. Before this
     * cure the value flowed out of dueClaims verbatim and the scrobbler
     * signed it (LastfmScrobbler::drainDurableClaims()).
     */
    public function testCipherlessDrainTerminalDropsAnOverCapKeyWithOneLogLine(): void
    {
        $overCap = str_repeat('k', LastfmApi::MAX_SESSION_FIELD_BYTES + 1);
        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $calls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [
                $this->claimRow($overCap, 'over'),
                $this->claimRow('sk-in-cap', 'ok'),
            ]],
            $calls
        );

        $due = (new LastfmMysqlPlaybackStateStore($db, null, $this->warningCollector($warnings)))->dueClaims(5);

        $this->assertSame(
            ['session-ok'],
            array_column($due, 'session_id'),
            'the refused row never rides upstream, and its refusal costs its neighbours nothing (row-wise, never a fatal drain)',
        );
        $this->assertSame(
            [['session-over', 'media-over']],
            $this->terminalWrites($calls),
            'a boundary refusal is TERMINAL: the same bytes would refuse on every future drain, so the row must not sit due forever',
        );
        $this->assertCount(1, $warnings, 'one log line per drop — the drain does not re-warn on later events for a row already terminal');
        $this->assertSame(
            'Last.fm durable claim dropped: session key refused at the session-field boundary',
            $warnings[0]['message'],
        );
        $this->assertSame('user-over', $warnings[0]['context']['user_id']);
        $this->assertSame('session-over', $warnings[0]['context']['session_id']);
        $this->assertSame('media-over', $warnings[0]['context']['media_item_id']);
        $this->assertSame(strlen($overCap), $warnings[0]['context']['key_bytes'], 'the diagnostic is the size, not the secret');
        $this->assertStringNotContainsString(
            $overCap,
            serialize($warnings) . serialize($calls),
            'the refused key bytes appear in no log context and in no statement bind',
        );
    }

    /**
     * Law 10 (phlix-lastfm-016, the leg the column width cannot catch): an
     * IN-cap value carrying a control character is refused too. The fixture
     * is deliberately inside the 64-byte cap, so without the widened
     * character class the old boundary would have admitted it — this is the
     * conviction that normalizeSessionField (not the column) is doing the
     * refusing.
     */
    public function testCipherlessDrainTerminalDropsAnInCapControlBearingKey(): void
    {
        $tainted = "sk\x01hand-written-row";
        $this->assertLessThanOrEqual(
            LastfmApi::MAX_SESSION_FIELD_BYTES,
            strlen($tainted),
            'fixture premise: an in-cap value the retired width would have waved through',
        );

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $calls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [$this->claimRow($tainted, 'taint')]],
            $calls
        );

        $due = (new LastfmMysqlPlaybackStateStore($db, null, $this->warningCollector($warnings)))->dueClaims(5);

        $this->assertSame([], $due, 'a control-bearing session key is never handed to the signer');
        $this->assertSame([['session-taint', 'media-taint']], $this->terminalWrites($calls));
        $this->assertCount(1, $warnings);
        $this->assertSame(strlen($tainted), $warnings[0]['context']['key_bytes']);
    }

    /**
     * Law 11 (phlix-lastfm-016, decrypted leg): the boundary runs on what
     * the cipher OPENED, not only on the column bytes — a decrypt() that
     * yields an over-cap plaintext is refused and terminal-dropped. The fake
     * answers every envelope with the oversized value, so the only leg that
     * can catch it is the one added here.
     */
    public function testKeyedDrainTerminalDropsAnOverCapDecryptedPlaintext(): void
    {
        $oversized = new class implements TokenCipherInterface {
            public function encrypt(string $plain): string
            {
                return 'v1:' . $plain;
            }

            public function decrypt(string $cipher): ?string
            {
                return str_repeat('p', LastfmApi::MAX_SESSION_FIELD_BYTES + 1);
            }
        };

        /** @var array<int, array{message: string, context: array<string, mixed>}> $warnings */
        $warnings = [];
        $calls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [$this->claimRow('v1:envelope-bytes', 'opened')]],
            $calls
        );

        $due = (new LastfmMysqlPlaybackStateStore($db, $oversized, $this->warningCollector($warnings)))->dueClaims(5);

        $this->assertSame([], $due, 'an opened value past the cap is refused exactly like a raw column value past it');
        $this->assertSame([['session-opened', 'media-opened']], $this->terminalWrites($calls));
        $this->assertCount(1, $warnings);
    }

    /**
     * Law 12 (scope guard): the boundary normalizes the admitted key with
     * the SAME parse the session row gets — trim, then the caps — so a
     * padded value drains trimmed rather than being refused for its
     * whitespace or forwarded with it.
     */
    public function testDrainHandsUpstreamTheNormalizedKey(): void
    {
        $plain = 'sk-padded-session-key';
        $calls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [$this->claimRow('  ' . $plain . "\t", 'pad')]],
            $calls
        );

        $due = (new LastfmMysqlPlaybackStateStore($db))->dueClaims(5);

        $this->assertCount(1, $due, 'whitespace around a cipher-less column value is the boundary to trim, not a reason to drop the pair');
        $this->assertSame($plain, $due[0]['session_key']);
        $this->assertSame([], $this->terminalWrites($calls), 'an admitted row takes no verdict — the drain stays a read except at a refusal');
    }

    /**
     * Law 13 (scope guard): the two STRAND legs keep their old semantics —
     * an auth-failed envelope and a cipher-era row met without its cipher
     * are skipped WITHOUT a terminal write, because both are wiring states a
     * later drain (re-authorization, a keyed rebind) can legitimately
     * outlive. Only the session-field boundary is terminal.
     */
    public function testStrandLegsSkipWithoutATerminalWrite(): void
    {
        $foreign = new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $calls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [
                $this->claimRow($foreign->encrypt('sk-rotated-away'), 'rogue'),
            ]],
            $calls
        );
        $this->assertSame([], (new LastfmMysqlPlaybackStateStore($db, $this->keyCipher()))->dueClaims(5));
        $this->assertSame([], $this->terminalWrites($calls), 'a key-rotation strand stays re-claimable, never terminal-dressed');

        $cipherlessCalls = [];
        $db = $this->scriptedConnection(
            ["FROM `" . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`' => [
                $this->claimRow($this->keyCipher()->encrypt('x'), 'cipher-era'),
            ]],
            $cipherlessCalls
        );
        $this->assertSame([], (new LastfmMysqlPlaybackStateStore($db))->dueClaims(5));
        $this->assertSame([], $this->terminalWrites($cipherlessCalls), 'the mid-migration wiring mismatch is a wiring state, not a dead pair');
    }

    /**
     * Collect the [session_id, media_item_id] pairs a call list marked
     * `terminal` — the verdict the boundary drop is required to write.
     *
     * @param list<array{0: string, 1: array<array-key, mixed>}> $calls
     *
     * @return list<array{0: string, 1: string}>
     */
    private function terminalWrites(array $calls): array
    {
        $pairs = [];
        foreach ($calls as [$sql, $params]) {
            if (
                str_contains($sql, 'SET state = :state')
                && ($params['state'] ?? null) === 'terminal'
                && is_string($params['session_id'] ?? null) && is_string($params['media_item_id'] ?? null)
            ) {
                $pairs[] = [$params['session_id'], $params['media_item_id']];
            }
        }

        return $pairs;
    }

    /**
     * PSR-3 warning recorder (house idiom, mirrored from the scrobbler
     * suite): the store's only log touch is the boundary drop.
     *
     * @param array<int, array{message: string, context: array<string, mixed>}> $warnings
     */
    private function warningCollector(array &$warnings): NullLogger
    {
        return new class ($warnings) extends NullLogger {
            /** @var array<int, array{message: string, context: array<string, mixed>}> */
            private array $warningsRef;

            public function __construct(array &$warningsRef)
            {
                $this->warningsRef = &$warningsRef;
            }

            public function warning($message, array $context = []): void
            {
                $this->warningsRef[] = ['message' => (string) $message, 'context' => $context];
            }
        };
    }
}
