<?php

/**
 * Unit::LastfmSessionRepositoryTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see LastfmSessionRepository}.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 0.15.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmSessionRepositoryTest extends TestCase
{
    /** @var Connection&\PHPUnit\Framework\MockObject\MockObject */
    private Connection $db;

    private LastfmSessionRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->createMock(Connection::class);
        $this->repo = new LastfmSessionRepository($this->db);
    }

    public function testFindByUserIdReturnsHydratedRow(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(self::stringContains('SELECT user_id, session_key'), ['user-1'])
            ->willReturn([
                ['user_id' => 'user-1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00'],
            ]);

        $row = $this->repo->findByUserId('user-1');
        $this->assertNotNull($row);
        $this->assertSame('user-1', $row['user_id']);
        $this->assertSame('SK', $row['session_key']);
        $this->assertSame('2024-01-01 00:00:00', $row['connected_at']);
    }

    public function testFindByUserIdReturnsNullWhenMissing(): void
    {
        $this->db->method('query')->willReturn([]);
        $this->assertNull($this->repo->findByUserId('nope'));
    }

    public function testFindByUserIdReturnsNullWhenColumnsMistyped(): void
    {
        $this->db->method('query')->willReturn([['user_id' => 1, 'session_key' => null, 'connected_at' => null]]);
        $this->assertNull($this->repo->findByUserId('user-1'));
    }

    /**
     * phlix-lastfm-028: the read path applies the SAME session-field
     * boundary as the wire path (LastfmApi::normalizeSessionField —
     * trim / ≤64 bytes / no control or format characters). A stored row
     * exceeding the byte cap refuses to load (null ⇒ scrobble inert)
     * instead of flowing into signed dispatch and logs.
     */
    public function testFindByUserIdRefusesOversizedStoredSessionKey(): void
    {
        $this->db->method('query')->willReturn([
            ['user_id' => 'user-1', 'session_key' => str_repeat('A', 65), 'connected_at' => '2024-01-01 00:00:00'],
        ]);
        $this->assertNull($this->repo->findByUserId('user-1'));
    }

    /**
     * The byte cap is ≤, not <: a key at exactly the ceiling loads
     * unchanged, pinning the shared constant rather than an off-by-one.
     */
    public function testFindByUserIdAcceptsSessionKeyAtExactByteCeiling(): void
    {
        $key = str_repeat('A', 64);
        $this->db->method('query')->willReturn([
            ['user_id' => 'user-1', 'session_key' => $key, 'connected_at' => '2024-01-01 00:00:00'],
        ]);
        $row = $this->repo->findByUserId('user-1');
        $this->assertNotNull($row);
        $this->assertSame($key, $row['session_key']);
    }

    /**
     * phlix-lastfm-028: control characters baked into a stored row (C0,
     * C1 as legal UTF-8, or a Unicode format char — the class widened by
     * S-lastfm-08) reject the load outright.
     */
    public static function provideStoredSessionKeysCarryingForbiddenCharacters(): array
    {
        return [
            'C0 byte (ESC)' => ["SK\u{001B}1337"],
            'C0 byte (NUL-class SOH)' => ["SK\x01injected"],
            'DEL' => ["SK\x7F"],
            'C1 as legal UTF-8 (CSI)' => ["SK\u{009B}0m"],
            'Unicode format char (zero-width space)' => ["SK\u{200B}"],
        ];
    }

    #[DataProvider('provideStoredSessionKeysCarryingForbiddenCharacters')]
    public function testFindByUserIdRefusesControlCharBearingStoredSessionKey(string $stored): void
    {
        $this->db->method('query')->willReturn([
            ['user_id' => 'user-1', 'session_key' => $stored, 'connected_at' => '2024-01-01 00:00:00'],
        ]);
        $this->assertNull($this->repo->findByUserId('user-1'));
    }

    public function testSaveIssuesUpsert(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('ON DUPLICATE KEY UPDATE'),
                ['user-1', 'SK'],
            )
            ->willReturn([]);
        $this->repo->save('user-1', 'SK');
    }

    /** The reference save carries exactly the host insert's two bind values. */
    public function testSaveCarriesOnlyUserIdAndSessionKeyBindValues(): void
    {
        $captured = null;
        $this->db->expects(self::once())
            ->method('query')
            ->willReturnCallback(function (string $sql, array $args) use (&$captured): array {
                $captured = [$sql, $args];
                return [];
            });

        $this->repo->save('user-1', 'SK');

        $this->assertIsArray($captured);
        $this->assertSame(['user-1', 'SK'], $captured[1]);
        $this->assertSame(2, substr_count($captured[0], '?'));
    }

    public function testSaveUsesRowAliasUpsertNotDeprecatedValuesFunction(): void
    {
        // VALUES() inside ON DUPLICATE KEY UPDATE is deprecated since MySQL
        // 8.0.20; the row-alias form (8.0.19+) is the forward-compatible
        // spelling of the same upsert [review lastfm__srphp M-18].
        $captured = null;
        $this->db->expects(self::once())
            ->method('query')
            ->willReturnCallback(function (string $sql, array $args) use (&$captured): array {
                $captured = [$sql, $args];
                return [];
            });

        $this->repo->save('user-1', 'SK');

        $this->assertIsArray($captured);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $captured[0]);
        $this->assertStringContainsString('AS new', $captured[0]);
        $this->assertStringNotContainsString('= VALUES(', $captured[0]);
        $this->assertStringContainsString('session_key = new.session_key', $captured[0]);
        $this->assertStringContainsString('connected_at = new.connected_at', $captured[0]);
        $this->assertSame(['user-1', 'SK'], $captured[1]);
    }

    public function testDeleteIssuesDelete(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with('DELETE FROM lastfm_sessions WHERE user_id = ?', ['user-1'])
            ->willReturn([]);
        $this->repo->delete('user-1');
    }

    /**
     * phlix-lastfm-015: the key-qualified arm deletes ONLY the row holding
     * the rejected snapshot key — a rotated credential on the same user_id
     * is structurally undeletable through this path.
     */
    public function testDeleteKeyQualifiedArmOnlyMatchesTheStaleSessionKey(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with('DELETE FROM lastfm_sessions WHERE user_id = ? AND session_key = ?', ['user-1', 'SK-OLD'])
            ->willReturn([]);
        $this->repo->delete('user-1', 'SK-OLD');
    }
}
