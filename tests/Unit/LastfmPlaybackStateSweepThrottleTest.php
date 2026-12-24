<?php

/**
 * Unit::LastfmPlaybackStateSweepThrottleTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PDO;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Consequence tests for the S-lastfm-010 sweep throttle
 * ({@see LastfmMysqlPlaybackStateStore::sweepExpired()} via
 * {@see LastfmMysqlPlaybackStateStore::recordStart()}).
 *
 * The TTL sweep used to run on EVERY playback.started — the delete pair
 * fired once per start event from every worker against the two durable
 * tables. The throttle law: at most one ISSUED sweep per worker per
 * {@see LastfmMysqlPlaybackStateStore::SWEEP_THROTTLE_SECONDS} window,
 * measured on the estate's monotonic clock (031) so a wall-clock step
 * can neither cut the window short nor freeze it. Reads already ignore
 * expired rows (CLAIM_TTL_SECONDS), so the sweep is bounding
 * housekeeping, never a correctness gate — the first write of a window
 * pays it, the rest of the window's writes never touch it.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmMysqlPlaybackStateStore::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmPlaybackStateSweepThrottleTest extends TestCase
{
    /**
     * The throttle rides a process-wide static. Every test must start as
     * a fresh worker does — no sweep issued yet — so the per-scenario
     * statement counts stay honest.
     */
    protected function setUp(): void
    {
        $this->resetSweepStamp();
    }

    /**
     * Latch seam: settle the per-process sweep stamp back to "never
     * swept" — what a fresh worker process starts with.
     */
    private function resetSweepStamp(): void
    {
        (new \ReflectionProperty(LastfmMysqlPlaybackStateStore::class, 'lastSweepAt'))
            ->setValue(null, null);
    }

    /**
     * A recording connection in the repo's store-test shape: every
     * statement is logged on the recorder's public property; the driver
     * always answers the empty-list success.
     */
    private function recorder(): Connection
    {
        return new class extends Connection
        {
            /** @var list<array{0: string, 1: list<mixed>}> */
            public array $statements = [];

            public function __construct()
            {
                // Deliberately skip the parent ctor: no PDO handle is
                // ever opened; this recorder only observes statements.
            }

            public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
            {
                $this->statements[] = [(string) $query, is_array($params) ? array_values($params) : []];

                return [];
            }

            /**
             * recordStart writes its pair inside ONE transaction (the
             * S-lastfm-011 leg), so the recorder must answer the verbs too.
             * The vendor's open them against a PDO handle this double never
             * has — the statement log below is what this suite observes, so
             * the verbs pass through as the no-ops a working connection
             * would not notice.
             */
            public function beginTrans(): bool
            {
                return true;
            }

            public function commitTrans(): bool
            {
                return true;
            }

            public function rollBackTrans(): bool
            {
                return true;
            }
        };
    }

    /**
     * The sweep's two range deletes, picked out of a statement log by
     * their `updated_at <` predicate.
     *
     * recordStart's own claim delete carries that predicate too since
     * S-lastfm-011 (its expired-row arm), so the pair-keyed bind is what
     * separates them: a true sweep delete is a bind-free range delete over
     * the whole table, and a pair delete names the pair it settles.
     *
     * @param list<array{0: string, 1: list<mixed>}> $statements
     *
     * @return list<string>
     */
    private function sweepDeletes(array $statements): array
    {
        $deletes = [];
        foreach ($statements as [$sql, $params]) {
            if (str_contains($sql, 'DELETE FROM') && str_contains($sql, 'updated_at <') && $params === []) {
                $deletes[] = $sql;
            }
        }

        return $deletes;
    }

    /**
     * The documented law: the window is the hour — an order of magnitude
     * below the day-TTL it bounds, so garbage caps at ~25 h of rows
     * while per-event writes stop paying for the sweep.
     */
    public function testThrottleWindowIsTheDocumentedHour(): void
    {
        self::assertSame(3600.0, LastfmMysqlPlaybackStateStore::SWEEP_THROTTLE_SECONDS);
        self::assertLessThan(
            (float) LastfmMysqlPlaybackStateStore::CLAIM_TTL_SECONDS,
            LastfmMysqlPlaybackStateStore::SWEEP_THROTTLE_SECONDS,
            'the window must stay inside the TTL it bounds',
        );
    }

    /**
     * First write of a fresh worker sweeps: exactly the two indexed
     * range deletes (claim table + start table), each naming its table.
     */
    public function testFirstRecordStartOfAWorkerIssuesTheSweep(): void
    {
        $conn = $this->recorder();
        $store = new LastfmMysqlPlaybackStateStore($conn);

        $store->recordStart('s-1', 'm-1', 'u-1', 100, time());

        $deletes = $this->sweepDeletes($conn->statements);
        self::assertCount(2, $deletes, 'the first write of a worker pays the sweep: both range deletes');
        self::assertStringContainsString('`' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`', $deletes[0], 'claim verdicts go first');
        self::assertStringContainsString('`' . CreateLastfmPlaybackStateTable::NAME_START . '`', $deletes[1], 'abandoned starts go second');
        // The sweep is a pure range delete — no binds, cutoff inlined.
        foreach ($conn->statements as [$sql, $params]) {
            if (in_array($sql, $deletes, true)) {
                self::assertSame([], $params, 'the indexed range delete carries no binds');
            }
        }
    }

    /**
     * The throttle itself: every later write inside the window skips the
     * sweep entirely — the delete pair stays at its first-write count no
     * matter how many starts the worker processes.
     */
    public function testLaterWritesInsideTheWindowSkipTheSweep(): void
    {
        $conn = $this->recorder();
        $store = new LastfmMysqlPlaybackStateStore($conn);

        $store->recordStart('s-1', 'm-1', 'u-1', 100, time());
        $store->recordStart('s-2', 'm-2', 'u-1', 100, time());
        $store->recordStart('s-3', 'm-3', 'u-2', 100, time());

        self::assertCount(
            2,
            $this->sweepDeletes($conn->statements),
            'three start events, one issued sweep: the pair fired once for the window',
        );
        // The writes themselves still happened: three start upserts.
        self::assertCount(
            3,
            array_filter(
                $conn->statements,
                static fn (array $call): bool => str_contains($call[0], 'INSERT INTO `' . CreateLastfmPlaybackStateTable::NAME_START . '`'),
            ),
            'throttling the sweep must never throttle the durable start write itself',
        );
    }

    /**
     * The stamp is per WORKER, not per store instance: a second store
     * built on any connection inside the window still sees the
     * process's issued sweep and stays silent.
     */
    public function testThrottleIsProcessWideNotPerInstance(): void
    {
        $connA = $this->recorder();
        $connB = $this->recorder();

        (new LastfmMysqlPlaybackStateStore($connA))->recordStart('s-1', 'm-1', 'u-1', 100, time());
        (new LastfmMysqlPlaybackStateStore($connB))->recordStart('s-2', 'm-2', 'u-1', 100, time());

        self::assertCount(2, $this->sweepDeletes($connA->statements), 'the first store instance pays the window');
        self::assertCount(0, $this->sweepDeletes($connB->statements), 'the second instance inherits the window the first opened');
    }

    /**
     * Window expiry: once the monotonic stamp is older than the window,
     * the next write sweeps again. The stamp is planted the same way the
     * code sets it (monotonic now minus window), which a wall-clock step
     * can never fake (031 convention).
     */
    public function testSweepRerunsOnceTheWindowElapsed(): void
    {
        $conn = $this->recorder();
        $store = new LastfmMysqlPlaybackStateStore($conn);

        $store->recordStart('s-1', 'm-1', 'u-1', 100, time());
        self::assertCount(2, $this->sweepDeletes($conn->statements));

        // Age the stamp past the window: the next write pays again.
        (new \ReflectionProperty(LastfmMysqlPlaybackStateStore::class, 'lastSweepAt'))
            ->setValue(null, LastfmApi::monotonicSeconds() - LastfmMysqlPlaybackStateStore::SWEEP_THROTTLE_SECONDS - 1.0);

        $store->recordStart('s-2', 'm-2', 'u-1', 100, time());
        self::assertCount(4, $this->sweepDeletes($conn->statements), 'an elapsed window re-arms the sweep');
    }

    /**
     * A stamp in the future (corrupt-state belt, unreachable under a
     * monotonic base) must NOT wedge the throttle open: the elapsed test
     * is `< window` on the difference, so a future stamp reads as spent
     * and the next write sweeps.
     */
    public function testFutureStampDoesNotWedgeTheThrottle(): void
    {
        $conn = $this->recorder();
        $store = new LastfmMysqlPlaybackStateStore($conn);

        (new \ReflectionProperty(LastfmMysqlPlaybackStateStore::class, 'lastSweepAt'))
            ->setValue(null, LastfmApi::monotonicSeconds() + 10_000.0);

        $store->recordStart('s-1', 'm-1', 'u-1', 100, time());
        self::assertCount(2, $this->sweepDeletes($conn->statements), 'a stamp ahead of now reads as an elapsed window, never as a held one');
    }
}
