<?php

/**
 * Unit::ParityLockTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm\Database;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\Database\ParityLock;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable;

/**
 * S-lastfm-017: the advisory-lock naming law the two migration classes now
 * share. The bound is the point — MySQL fails the whole statement (error 4163)
 * on a user-level lock name over 64 characters, so a long host database name
 * used to exception every parity leg's lock take and strand the schema-ensure.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm\Database
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\Database\ParityLock::class)]
final class ParityLockTest extends TestCase
{
    /**
     * The composed NAME itself must fit the cap for any schema. The expression
     * text cannot be measured (it is SQL, not the value), so the bound is
     * proven by its shape: a fixed-width digest plus an explicit
     * LEFT(..., 64) wrapper. SHA2, not SHA1/MD5 — the legacy spellings are
     * removed from MySQL 9.x and a kernel that raises 1305 strands the very
     * ensure it protects.
     */
    public function testTheNameExpressionIsStructurallyBounded(): void
    {
        $expr = ParityLock::nameExpr('phlix_lastfm_claim_updated_at_parity');

        self::assertStringContainsString('SHA2(DATABASE(), 256)', $expr, 'the schema enters as a fixed-width digest, never at its own length');
        self::assertStringNotContainsString('SHA1(', $expr, 'SHA1 is gone from MySQL 9.x — a 1305 out of the lock take is the failure mode this class exists to prevent');
        self::assertStringContainsString('LEFT(', $expr, 'the cap is structural, so a long marker loses its tail instead of erroring');
        self::assertStringContainsString(', ' . ParityLock::MAX_NAME_LENGTH . ')', $expr);
    }

    /**
     * Executed against the live venue: the longest database name the estate
     * integration scratch shapes reach (28 characters — the length that
     * reddened the pre-fix composition) must take and release the lock rather
     * than raise 4163. Skips, never fails, when no server answers.
     */
    public function testTheComposedNameIsAcceptedByALiveServerEvenForALongSchema(): void
    {
        $venue = self::venue();
        if ($venue === null) {
            self::markTestSkipped('no MySQL listening on the configured venue — the 64-character cap is a server law, so this pin executes only against a live one');
        }

        $scratch = 'phlix_exec_l001_' . bin2hex(random_bytes(6)); // 28 chars, the failing length
        try {
            $venue->exec('CREATE DATABASE `' . $scratch . '`');
            $venue->exec('USE `' . $scratch . '`');

            $expr = ParityLock::nameExpr('phlix_lastfm_claim_updated_at_parity');
            $acquired = $venue->query('SELECT GET_LOCK(' . $expr . ', 2)')->fetch(\PDO::FETCH_NUM);
            self::assertSame('1', (string) ($acquired[0] ?? ''), 'the bounded name must be acquirable');

            $name = $venue->query('SELECT LENGTH(' . $expr . ')')->fetch(\PDO::FETCH_NUM);
            self::assertLessThanOrEqual(
                ParityLock::MAX_NAME_LENGTH,
                (int) ($name[0] ?? 0),
                'the composed name must sit inside the server cap',
            );

            $released = $venue->query('SELECT RELEASE_LOCK(' . $expr . ')')->fetch(\PDO::FETCH_NUM);
            self::assertSame('1', (string) ($released[0] ?? ''), 'the release recomputes the identical name');
        } finally {
            try {
                $venue->exec('DROP DATABASE IF EXISTS `' . $scratch . '`');
            } catch (\Throwable) {
                // Teardown never masks the result; the prefix keeps a leak
                // greppable for the hygiene pass.
            }
        }
    }

    /**
     * The pre-fix composition, replayed verbatim, is what this law exists
     * because of: the same 28-character schema name raises 4163 out of the
     * lock take. Pinned so nobody "simplifies" the bound away.
     */
    public function testTheUnboundedCompositionIsRejectedByTheSameServer(): void
    {
        $venue = self::venue();
        if ($venue === null) {
            self::markTestSkipped('no MySQL listening on the configured venue — the cap is a server law');
        }

        $scratch = 'phlix_exec_l001_' . bin2hex(random_bytes(6));
        try {
            $venue->exec('CREATE DATABASE `' . $scratch . '`');
            $venue->exec('USE `' . $scratch . '`');

            $raised = null;
            try {
                $venue->query("SELECT GET_LOCK(CONCAT(DATABASE(), '.phlix_lastfm_claim_updated_at_parity'), 2)");
            } catch (\PDOException $t) {
                $raised = $t;
            }
            self::assertNotNull(
                $raised,
                'the historical unbounded CONCAT form must still error at this schema length — if the server stopped enforcing the cap, revisit the bound, do not delete it',
            );
            self::assertStringContainsString('should not exceed 64 characters', (string) $raised->getMessage());
        } finally {
            try {
                $venue->exec('DROP DATABASE IF EXISTS `' . $scratch . '`');
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Acquire and release must recompute the SAME name — a drift between the
     * two strands the lock on a long-lived worker connection.
     */
    public function testAcquireAndReleaseNameTheIdenticalLock(): void
    {
        $acquire = ParityLock::acquireSql('phlix_lastfm_column_shape_parity', 10);
        $release = ParityLock::releaseSql('phlix_lastfm_column_shape_parity');

        self::assertStringStartsWith('SELECT GET_LOCK(', $acquire);
        self::assertStringStartsWith('SELECT RELEASE_LOCK(', $release);
        self::assertStringContainsString(', 10)', $acquire, 'the timeout rides the acquire leg only');

        $acquireName = substr($acquire, strlen('SELECT GET_LOCK('), -strlen(', 10)'));
        $releaseName = substr($release, strlen('SELECT RELEASE_LOCK('), -1);
        self::assertSame($acquireName, $releaseName);
    }

    /**
     * Every marker the shipped migrations use must be a legal bare identifier
     * (the builder interpolates it into SQL text, so it refuses anything else)
     * and must still appear verbatim in the emitted statement — the intent
     * stays legible at the call site even though the name is now a digest.
     */
    public function testEveryShippedMarkerSurvivesIntoItsStatement(): void
    {
        $markers = [
            self::privateConst(CreateLastfmSessionsTable::class, 'PARITY_LOCK_NAME'),
            self::privateConst(CreateLastfmPlaybackStateTable::class, 'PARITY_LOCK_NAME'),
            self::privateConst(CreateLastfmPlaybackStateTable::class, 'SHAPE_LOCK_NAME'),
        ];

        foreach ($markers as $marker) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_.]{1,64}$/', (string) $marker);
            self::assertStringContainsString((string) $marker, ParityLock::acquireSql((string) $marker, 5));
        }

        self::assertNotSame($markers[0], $markers[1], 'distinct legs must not collide into one lock');
        self::assertNotSame($markers[1], $markers[2], 'distinct legs must not collide into one lock');
    }

    /**
     * A marker that is not a bare identifier is refused, not interpolated —
     * the builder is the last line of defence on SQL text.
     */
    public function testAMarkerThatIsNotABareIdentifierIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ParityLock::nameExpr("evil' OR 1=1 --");
    }

    private static function privateConst(string $class, string $name): string
    {
        foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
            if ($constant->getName() === $name) {
                // getReflectionConstants() is the only reflection surface that
                // sees PRIVATE constants — getConstant() filters to public ones.
                return (string) $constant->getValue();
            }
        }

        self::fail("$class has no $name constant — the lock-naming law lost a leg");
    }

    /**
     * A live PDO venue on the suite's configured coordinates, or null when
     * nothing is listening (the estate skip doctrine these files already use).
     */
    private static function venue(): ?\PDO
    {
        $host = getenv('DB_HOST');
        $port = getenv('DB_PORT');
        $user = getenv('DB_USER');
        $password = getenv('DB_PASSWORD');

        $host = is_string($host) && $host !== '' ? $host : '127.0.0.1';
        $port = is_string($port) && $port !== '' ? (int) $port : 3306;
        $user = is_string($user) && $user !== '' ? $user : 'root';
        $password = is_string($password) ? $password : '';

        $probe = @fsockopen($host, $port, $errno, $errstr, 3.0);
        if ($probe === false) {
            return null;
        }
        fclose($probe);

        try {
            return new \PDO(
                sprintf('mysql:host=%s;port=%d;dbname=information_schema;charset=utf8mb4', $host, $port),
                $user,
                $password,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
            );
        } catch (\PDOException) {
            // Reachable-but-unusable is this venue's own premise failing, and
            // a unit-level pin has no authority to redden the gate for it: the
            // integration suites carry that law.
            return null;
        }
    }
}
