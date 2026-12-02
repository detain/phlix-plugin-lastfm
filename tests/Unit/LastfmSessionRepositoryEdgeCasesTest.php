<?php

/**
 * Unit::LastfmSessionRepositoryEdgeCasesTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Workerman\MySQL\Connection;

/**
 * Edge case tests for {@see LastfmSessionRepository}.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 0.15.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository::class)]
final class LastfmSessionRepositoryEdgeCasesTest extends TestCase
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

    /**
     * Test that findByUserId returns null when the first row is not an array.
     * Exercises the non-array first-row guard in LastfmSessionRepository::findByUserId().
     */
    public function testFindByUserIdReturnsNullWhenRowIsNotAnArray(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->willReturn([null]); // First element is null, not an array

        $result = $this->repo->findByUserId('user-1');

        $this->assertNull($result);
    }

    /**
     * Test that findByUserId returns null when query returns non-array.
     */
    public function testFindByUserIdReturnsNullWhenQueryReturnsNonArray(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->willReturn(false); // Query failed or returned false

        $result = $this->repo->findByUserId('user-1');

        $this->assertNull($result);
    }

    /**
     * Test that findByUserId returns null when session_key is empty string.
     */
    public function testFindByUserIdReturnsNullWhenSessionKeyEmpty(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->willReturn([
                ['user_id' => 'user-1', 'session_key' => '', 'connected_at' => '2024-01-01 00:00:00'],
            ]);

        $result = $this->repo->findByUserId('user-1');

        $this->assertNull($result);
    }

    /**
     * findByUserId returns the stored columns — user_id, session_key,
     * connected_at — and nothing else. The SELECT list is the contract;
     * the retired display column was never in it and must not reappear.
     */
    public function testFindByUserIdReturnsStoredColumnsOnly(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->willReturn([
                ['user_id' => 'user-1', 'session_key' => 'SK', 'connected_at' => '2024-01-01 00:00:00'],
            ]);

        $result = $this->repo->findByUserId('user-1');

        $this->assertNotNull($result);
        $this->assertSame('user-1', $result['user_id']);
        $this->assertSame('SK', $result['session_key']);
        $this->assertSame(['user_id', 'session_key', 'connected_at'], array_keys($result));
    }

    /**
     * Test that delete issues the correct query with userId parameter.
     */
    public function testDeleteCallsQueryWithCorrectUserId(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(
                'DELETE FROM lastfm_sessions WHERE user_id = ?',
                ['test-user-id']
            )
            ->willReturn([]);

        $this->repo->delete('test-user-id');
    }

    /**
     * save() issues the host-mirrored insert with exactly two bind values.
     */
    public function testSaveCarriesExactlyTwoBindValues(): void
    {
        $this->db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('INSERT INTO lastfm_sessions'),
                ['user-1', 'SK'] // user_id, session_key — connected_at is a NOW() literal
            )
            ->willReturn([]);

        $this->repo->save('user-1', 'SK');
    }
}
