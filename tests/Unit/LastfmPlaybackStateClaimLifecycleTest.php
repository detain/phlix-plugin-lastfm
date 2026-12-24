<?php

/**
 * Unit::LastfmPlaybackStateClaimLifecycleTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PDO;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlaybackStateStore;
use Phlix\Shared\Security\TokenCipherInterface;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * phlix-lastfm-011, -015 and -034 — the three legs that decide WHEN a
 * claim row may die, which used to be "whenever a bigger statement
 * happened to name its pair or its user".
 *
 * The durable claim row is the only copy of two different things, and the
 * old writes treated them as one: the submit tuple of a listen that still
 * has to reach Last.fm, and the verdict on a listen that already did.
 *
 *  - law 1 (-011): `recordStart()` deleted by PAIR ALONE, so a new start
 *    destroyed a `queued` retry sitting on a live backoff (that listen is
 *    never scrobbled again — the row was the only copy of its tuple) and
 *    another worker's in-flight `submitting` row (the pair goes claimable a
 *    second time while a submission for it is on the wire). A new start
 *    settles only the verdicts it supersedes.
 *  - law 2 (-011): the offset write and that delete are ONE transaction —
 *    half of a new start is a state no reader should be left in.
 *  - law 3 (-015): `deleteClaimsForUser()` wiped `done` with the doomed
 *    replays, and a `done` row IS the dedupe memory. Purge the credential,
 *    reconnect, play the same thing: the listen re-submitted with a FRESH
 *    timestamp — the one duplicate shape Last.fm's own same-timestamp
 *    dedupe cannot catch.
 *  - law 4 (-034): every READ aged a row out at the TTL cutoff while the
 *    submit leg still deferred to it, so an expired row — invisible,
 *    undrainable, not yet swept — silently swallowed a new identical claim
 *    for the whole sweep window. The write now guards on the SAME cutoff
 *    the reads use: expired means overwritable, not merely unread.
 *
 * Laws 1, 3 and 4 are red-first on the pre-cure store: the pair delete
 * takes the queued row (law 1), the user delete takes the `done` row and
 * the second `claimPair()` then reports a WON claim (law 3), and the second
 * `claimPair()` over a dead row reports null while the dead tuple stands
 * (law 4).
 *
 * The venue is a row table with the two shapes behind it and MySQL's own
 * write semantics mirrored, because every law here IS a semantic detail:
 * an UPDATE/DELETE answers with the affected-row count, a no-op
 * `ON DUPLICATE KEY UPDATE` answers with ZERO affected rows (which the
 * vendor reports as null, and the store reads as a lost claim), and a
 * transaction's ROLLBACK puts the tables back as they were. The cutoff each
 * statement ages against is READ OUT OF THE STATEMENT TEXT rather than
 * assumed, which is what makes law 4's asymmetry convictable at all: a
 * store that aged its writes at a different instant than its reads would
 * otherwise pass a venue that hardcoded the shared constant.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmMysqlPlaybackStateStore::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmPlaybackStateClaimLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        // The TTL sweep rides a process-wide static: start every scenario as
        // a fresh worker does so the statement logs stay about THIS write.
        (new \ReflectionProperty(LastfmMysqlPlaybackStateStore::class, 'lastSweepAt'))
            ->setValue(null, null);
    }

    /**
     * Law 1 (red-first): a new start must NOT destroy a live retry. The
     * row is the only copy of that listen's submit tuple — deleting it on a
     * pair-keyed `playback.started` loses the scrobble outright.
     */
    public function testANewStartSparesALiveQueuedRetry(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-1', 'm-1', 'u-1', 'queued', 2, time() + 600);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $store->recordStart('s-1', 'm-1', 'u-1', 100, time());

        $row = $db->claimRow('s-1', 'm-1');
        $this->assertIsArray($row, 'a queued retry on a live backoff survives a new start — the row is the only copy of its submit tuple [lastfm-011]');
        $this->assertSame('queued', $row['state']);
        $this->assertSame(2, (int) $row['attempts'], 'the refusal/retry history the row carries is not the new start\'s to reset');
        $this->assertSame('sk-old', $row['session_key'], 'and neither is its persisted submit tuple');
    }

    /**
     * Law 1b: the other live state is another worker's. A `submitting` row
     * is a submission on the wire RIGHT NOW; clearing it makes the pair
     * claimable a second time while the first answer is still owed.
     */
    public function testANewStartSparesAnotherWorkersInFlightClaim(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-2', 'm-2', 'u-1', 'submitting', 1, 0);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $store->recordStart('s-2', 'm-2', 'u-1', 100, time());

        $this->assertSame(
            'submitting',
            $db->claimRow('s-2', 'm-2')['state'] ?? 'missing',
            'a claim another worker holds is not this event\'s to release [lastfm-011]',
        );
    }

    /**
     * Law 1c: what a new start DOES settle is the pair's settled verdicts —
     * the old `done` is exactly the stale memory that must not suppress the
     * new listen, and a `terminal` rejection describes a listen that is
     * over, not this one.
     */
    public function testANewStartSettlesTheVerdictsItSupersedes(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-3', 'm-3', 'u-1', 'done', 1, 0);
        $db->seedClaim('s-4', 'm-4', 'u-1', 'terminal', 3, 0);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $store->recordStart('s-3', 'm-3', 'u-1', 100, time());
        $store->recordStart('s-4', 'm-4', 'u-1', 100, time());

        $this->assertNull($db->claimRow('s-3', 'm-3'), 'a superseded done verdict must not hold the new listen back');
        $this->assertNull($db->claimRow('s-4', 'm-4'), 'nor may a terminal verdict from the previous play');
    }

    /**
     * Law 2 (red-first): the two writes are one transaction. The offset and
     * the verdict it supersedes describe one fact — "this pair started
     * again" — and a reader must never see one without the other.
     */
    public function testTheStartWriteAndTheClaimDeleteShareOneTransaction(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-5', 'm-5', 'u-1', 'done', 1, 0);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $store->recordStart('s-5', 'm-5', 'u-1', 100, time());

        $this->assertTrue($db->transactionCommitted, 'recordStart() must commit the pair it wrote [lastfm-011]');
        $this->assertFalse($db->transactionRolledBack, 'premise: the happy path opens and closes one window');
        $this->assertSame(
            ['begin', 'start-upsert', 'claim-delete', 'commit'],
            $db->transactionLegs(),
            'BEGIN, both writes, COMMIT — and the verbs, never a raw START TRANSACTION, which the host connection cannot see (PhlixMySQLConnection::query)',
        );
        $this->assertSame([], $db->rawStartTransactionStatements, 'no leg opens a transaction behind the host connection\'s back');
    }

    /**
     * Law 2b: a throw between the two writes rolls the pair back. The
     * caller's containment degrades THIS event to in-process state; what it
     * must not inherit is a half-applied durable change.
     */
    public function testAFailingClaimDeleteRollsTheStartWriteBack(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-6', 'm-6', 'u-1', 'done', 1, 0);
        $db->failOnClaimDelete = new RuntimeException('store down mid-write');
        $store = new LastfmMysqlPlaybackStateStore($db);

        try {
            $store->recordStart('s-6', 'm-6', 'u-1', 100, time());
            $this->fail('the store failure must ride out to the caller\'s own containment');
        } catch (RuntimeException $t) {
            $this->assertSame('store down mid-write', $t->getMessage(), 'the original exception, never the rollback\'s');
        }

        $this->assertTrue($db->transactionRolledBack, 'the window was closed by a ROLLBACK');
        $this->assertFalse($db->transactionCommitted);
        $this->assertNull($db->startRow('s-6', 'm-6'), 'the offset written before the failure is gone with it — no half-applied new start [lastfm-011]');
        $this->assertSame('done', $db->claimRow('s-6', 'm-6')['state'] ?? 'missing', 'and the verdict the delete never completed is still standing');
    }

    /**
     * Law 3 (red-first): a session purge drops the PENDING claims — whose
     * submit tuple carries the now-dead key — and keeps the settled
     * verdicts to their TTL. Wiping `done` is wiping the dedupe memory.
     */
    public function testAPurgeDropsPendingClaimsAndKeepsSettledVerdicts(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-7', 'm-7', 'purge-me', 'queued', 1, time() + 60);
        $db->seedClaim('s-8', 'm-8', 'purge-me', 'submitting', 0, 0);
        $db->seedClaim('s-9', 'm-9', 'purge-me', 'done', 1, 0);
        $db->seedClaim('s-10', 'm-10', 'purge-me', 'terminal', 3, 0);
        $db->seedClaim('s-11', 'm-11', 'someone-else', 'queued', 0, 0);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $store->deleteClaimsForUser('purge-me');

        $this->assertNull($db->claimRow('s-7', 'm-7'), 'a doomed replay of a dead credential goes');
        $this->assertNull($db->claimRow('s-8', 'm-8'), 'and so does an in-flight claim that can no longer be answered');
        $this->assertSame('done', $db->claimRow('s-9', 'm-9')['state'] ?? 'missing', 'the accepted verdict is the dedupe memory — a purge does not un-scrobble a listen [lastfm-015]');
        $this->assertSame('terminal', $db->claimRow('s-10', 'm-10')['state'] ?? 'missing', 'and the terminal verdict keeps its bounded life on the TTL');
        $this->assertSame('queued', $db->claimRow('s-11', 'm-11')['state'] ?? 'missing', 'premise: the purge is scoped to its user');
    }

    /**
     * Law 3b — the acceptance test the finding is actually about: after a
     * purge and a reconnect, the SAME listen must not re-submit with a
     * fresh timestamp. The kept `done` row is what the submit leg defers to,
     * so the purge leaving it is what makes the dedupe survive the
     * reconnect.
     */
    public function testAListenScrobbledBeforeAPurgeIsNotReSubmittedAfterIt(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-12', 'm-12', 'purge-me', 'done', 1, 0);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $store->deleteClaimsForUser('purge-me');

        $freshTimestamp = time();
        $this->assertFalse(
            $store->claimPair('s-12', 'm-12', 'purge-me', 'sk-reconnected', 'Track', 'Artist', null, $freshTimestamp),
            'the reconnect must NOT win a claim over a listen already accepted — that is the duplicate-history window [lastfm-015]',
        );
        $row = $db->claimRow('s-12', 'm-12');
        $this->assertIsArray($row);
        $this->assertSame('done', $row['state'], 'the verdict stands untouched');
        $this->assertSame(1765000000, (int) $row['scrobble_timestamp'], 'with the timestamp it was accepted at, never the new one');
        $this->assertSame('sk-old', $row['session_key'], 'and the reconnected key never lands in a row that is not its to own');
    }

    /**
     * Law 4 (red-first): an expired row must be OVERWRITABLE, not merely
     * unread. The reads already aged it out, so the pair key was the one
     * place a dead row still had power — and `INSERT IGNORE` deferred to
     * it, losing the new listen until the hourly sweep happened to run.
     */
    public function testAnExpiredClaimRowIsOverwrittenByANewClaim(): void
    {
        $db = new LifecycleConnection();
        $expired = $db->seedClaim('s-13', 'm-13', 'u-1', 'done', 1, 0);
        $db->ageClaim($expired, LastfmPlaybackStateStore::CLAIM_TTL_SECONDS + 600);

        $store = new LastfmMysqlPlaybackStateStore($db);
        $won = $store->claimPair('s-13', 'm-13', 'u-1', 'sk-fresh', 'New Track', 'New Artist', 'New Album', 1765000123);

        $this->assertTrue($won, 'a row every read already calls absent must not swallow a new identical claim [lastfm-034]');
        $row = $db->claimRow('s-13', 'm-13');
        $this->assertIsArray($row);
        $this->assertSame('submitting', $row['state'], 'the dead verdict is replaced by the live claim, not left standing behind it');
        $this->assertSame('sk-fresh', $row['session_key'], 'and the new submit tuple is what a later drain replays');
        $this->assertSame('New Track', $row['track']);
        $this->assertSame(1765000123, (int) $row['scrobble_timestamp']);
        $this->assertSame(0, (int) $row['attempts'], 'a new listen starts with its whole attempt budget');
        $this->assertGreaterThanOrEqual(
            time() - 2,
            (int) $row['updated_at'],
            'the rewrite refreshes updated_at — that is what takes the row back inside the TTL window every read already uses',
        );
    }

    /**
     * Law 4b: the guard is what keeps the ONE-WINNER verdict alive. A live
     * row must still lose the second claim, and lose it without touching
     * the winner's bytes — an unguarded upsert would hand both workers a
     * `true` and sign the listen twice.
     */
    public function testALiveClaimRowStillAdmitsExactlyOneWinner(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-14', 'm-14', 'u-1', 'submitting', 0, 0);

        $store = new LastfmMysqlPlaybackStateStore($db);
        $won = $store->claimPair('s-14', 'm-14', 'u-2', 'sk-thief', 'Stolen', 'Artist', null, 1765000999);

        $this->assertFalse($won, 'a live pair still admits exactly one winner — the upsert guard is the whole of it [lastfm-034]');
        $row = $db->claimRow('s-14', 'm-14');
        $this->assertIsArray($row);
        $this->assertSame('u-1', $row['user_id'], 'a lost claim rewrites NOTHING on the winner\'s row');
        $this->assertSame('sk-old', $row['session_key']);
        $this->assertSame('Track s-14', $row['track']);
        $this->assertSame('submitting', $row['state']);
    }

    /**
     * Law 4c: the fresh-pair INSERT (no duplicate at all) still reports a
     * won claim on the upsert shape — the common road cannot regress into a
     * lost one.
     */
    public function testAFreshPairIsStillClaimedOnTheUpsertShape(): void
    {
        $db = new LifecycleConnection();
        $store = new LastfmMysqlPlaybackStateStore($db);

        $this->assertTrue($store->claimPair('s-15', 'm-15', 'u-1', 'sk-15', 'Track', 'Artist', null, 1765000000));
        $this->assertSame('submitting', $db->claimRow('s-15', 'm-15')['state'] ?? 'missing', 'a fresh claim is born owned, exactly as shipped');
    }

    /**
     * Law 5: the shape that makes laws 1 and 4 one story instead of two
     * patches. Every leg that ages a row at all — both reads, the drain,
     * the sweep, both filtered deletes, the upsert guard — must name the
     * SAME interval the contract declares, and the three write legs must
     * name it at all. -034 was precisely the asymmetry: the reads aged at
     * the cutoff, the submit leg did not.
     */
    public function testEveryTtlLegSpeaksTheOneCutoff(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-16', 'm-16', 'u-1', 'done', 1, 0);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $store->recordStart('s-16', 'm-16', 'u-1', 100, time());
        $store->lookupStart('s-16', 'm-16');
        $store->readClaimState('s-16', 'm-16');
        $store->dueClaims(5);
        $store->deleteClaimsForUser('u-1');
        $store->claimPair('s-16', 'm-16', 'u-1', 'sk-16', 'Track', 'Artist', null, 1765000000);

        $this->assertSame([], $db->intervalsOtherThanTheTtl(), 'every DATE_SUB(NOW(), INTERVAL n SECOND) in the store speaks CLAIM_TTL_SECONDS — one cutoff, never two [lastfm-034]');

        $ttl = (string) LastfmPlaybackStateStore::CLAIM_TTL_SECONDS;
        $legs = [
            'the start-pair delete'  => 'DELETE FROM `lastfm_scrobble_claim` WHERE session_id = :session_id',
            'the user purge delete'  => 'DELETE FROM `lastfm_scrobble_claim` WHERE user_id = :user_id',
            'the submit upsert'      => 'INTO `lastfm_scrobble_claim`',
        ];
        foreach ($legs as $label => $needle) {
            $carrying = array_values(array_filter(
                $db->statementsMatching($needle),
                static fn (string $sql): bool => str_contains($sql, 'updated_at'),
            ));
            $this->assertNotSame(
                [],
                $carrying,
                "$label must age against the shared cutoff — a write that ignores it is the read/write asymmetry this finding is about [lastfm-034]",
            );
            foreach ($carrying as $sql) {
                $this->assertStringContainsString(
                    'INTERVAL ' . $ttl . ' SECOND',
                    $sql,
                    "$label speaks the contract TTL, not its own number",
                );
            }
        }
    }

    /**
     * Scope guard: the drain's ownership law (S-lastfm-009) is untouched by
     * this change — a live queued row still hands out to exactly one
     * worker, and the verdict legs keep their state predicates.
     */
    public function testTheClaimLawOfThePreviousStepStillHolds(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-17', 'm-17', 'u-1', 'queued', 1, 0);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $due = $store->dueClaims(5);
        $this->assertCount(1, $due, 'a live queued row is still handed to the drain that takes it');
        $this->assertSame('submitting', $db->claimRow('s-17', 'm-17')['state'] ?? 'missing');
        $this->assertCount(0, $store->dueClaims(5), 'and not to a second one');

        $store->markDone('s-17', 'm-17');
        $this->assertSame('done', $db->claimRow('s-17', 'm-17')['state'] ?? 'missing');
        $store->markQueued('s-17', 'm-17', 2, 0);
        $this->assertSame('done', $db->claimRow('s-17', 'm-17')['state'] ?? 'missing', 'a late verdict still cannot invert a settled one [lastfm-009]');
    }

    /**
     * Belt for the cipher leg this file also touches by way of claimPair:
     * the envelope a keyed store writes into the OVERWRITE arm is the
     * envelope, not the plaintext — the guard must not smuggle a raw key
     * past the at-rest law.
     */
    public function testTheOverwriteArmStillWritesTheEnvelope(): void
    {
        $cipher = new RecordingCipher();
        $db = new LifecycleConnection();
        $expired = $db->seedClaim('s-18', 'm-18', 'u-1', 'done', 1, 0);
        $db->ageClaim($expired, LastfmPlaybackStateStore::CLAIM_TTL_SECONDS + 600);

        (new LastfmMysqlPlaybackStateStore($db, $cipher))
            ->claimPair('s-18', 'm-18', 'u-1', 'sk-secret', 'Track', 'Artist', null, 1765000000);

        $row = $db->claimRow('s-18', 'm-18');
        $this->assertIsArray($row);
        $this->assertSame('rec:1', $row['session_key'], 'the expired-row rewrite carries the envelope the cipher produced, not the key');
        $this->assertSame('sk-secret', $cipher->decrypt((string) $row['session_key']), 'and the column value opens under the very cipher that wrote it');
        $this->assertStringNotContainsString('sk-secret', serialize($db->statements), 'the plaintext key never reaches the server on any leg');
    }

    /**
     * Law 5 (S-lastfm-004, finding phlix-lastfm-003): the stale rows a
     * REINSTALL inherits really do suppress a new listen, and the opt-in
     * cleanup is what un-suppresses them.
     *
     * The host's uninstall drops no plugin table and invokes no down(), so
     * the previous install's verdict row is still standing when the plugin
     * comes back. This scenario walks exactly that state: a `done` row for
     * the pair written BEFORE the current install's floor, then a fresh
     * identical listen. Before the cleanup the read reports the inherited
     * verdict and the submit leg loses the pair — the silent suppression the
     * finding names. After `clearOrphanDurableState()` the same listen wins
     * its claim, which is the whole point of the opt-in arm.
     *
     * The r1 cure added the two halves this scenario now pins: the cleanup
     * is predicated on the install floor (so it can only reach rows this
     * install provably cannot own) and it spares a live retry row even when
     * that row sits below the floor (a `queued` row is undelivered work, not
     * a verdict — destroying it is a lost listen with no re-admission path).
     */
    public function testAnInheritedVerdictSuppressesANewListenUntilTheScopedOptInCleanupRuns(): void
    {
        $db = new LifecycleConnection();
        $stale = $db->seedClaim('s-reinstall', 'm-reinstall', 'u-1', 'done', 1, 0);
        $db->ageClaim($stale, 7200);
        // A previous install's retry queue: below the floor, but live work.
        $queued = $db->seedClaim('s-queue', 'm-queue', 'u-1', 'queued', 1, 0);
        $db->ageClaim($queued, 7200);
        // The install standing now began a minute ago.
        $floor = gmdate('Y-m-d H:i:s', time() - 60);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $this->assertSame(
            'done',
            $store->readClaimState('s-reinstall', 'm-reinstall'),
            'the reinstall inherits the previous install verdict — this is the stale state the finding is about',
        );
        $this->assertFalse(
            $store->claimPair('s-reinstall', 'm-reinstall', 'u-1', 'sk-new', 'Track', 'Artist', null, 1765000000),
            'and the new identical listen is silently suppressed by it [lastfm-003]',
        );

        $counts = $store->orphanDurableStateCounts($floor);
        $this->assertSame(
            1,
            $counts['claim'],
            'the census counts the inherited VERDICT only — a below-floor queued retry is not an orphan [r1 critical 1]',
        );
        $this->assertSame(0, $counts['start'], 'and a start row this install wrote is not one either');

        $removed = $store->clearOrphanDurableState($floor);
        $this->assertSame(1, $removed['claim'] + $removed['start'], 'the opt-in cleanup reports the rows it removed');
        $this->assertSame(
            ['s-queue|m-queue'],
            array_keys($db->claims),
            'the durable retry queue survives the cleanup — a deleted queued row is a lost listen [r1 critical 1]',
        );
        $this->assertNull(
            $store->readClaimState('s-reinstall', 'm-reinstall'),
            'after the cleanup no inherited verdict stands',
        );
        $this->assertTrue(
            $store->claimPair('s-reinstall', 'm-reinstall', 'u-1', 'sk-new', 'Track', 'Artist', null, 1765000000),
            'so the new claim is admitted — a reinstall must not lose listens to rows it never made [lastfm-003]',
        );
        $this->assertSame(
            'sk-new',
            $db->claimRow('s-reinstall', 'm-reinstall')['session_key'] ?? null,
            'the fresh submit tuple is the one that stands, not the old one',
        );

        // Ownership law: the cleanup names ONLY the plugin's own tables.
        foreach ($db->statements as [$sql, $_]) {
            $this->assertStringNotContainsString('`lastfm_sessions`', $sql, 'the host-owned sessions table is never part of the plugin cleanup [lastfm-028]');
        }

        // Scoping law: every delete the leg issued predicates on the floor.
        $cleanupDeletes = array_values(array_filter(
            $db->statementsMatching('DELETE FROM `'),
            static fn (string $sql): bool => str_contains($sql, ':install_floor'),
        ));
        $this->assertNotSame([], $cleanupDeletes, 'the cleanup legs are visible in the statement log');
        foreach ($cleanupDeletes as $sql) {
            $this->assertStringContainsString('WHERE updated_at < :install_floor', $sql, 'no orphan cleanup statement is ever unscoped [r1 critical 1]');
        }
        $this->assertSame(
            [],
            array_values(array_filter(
                $db->statementsMatching('DELETE FROM `'),
                static fn (string $sql): bool => !str_contains($sql, 'WHERE'),
            )),
            'and nowhere on this path is a WHERE-less delete issued [r1 critical 1]',
        );
        $this->assertSame(
            ['BEGIN', 'COMMIT'],
            $db->transactionVerbs(),
            'the two cleanup deletes are one transaction [r1 minor 3]',
        );
    }

    /**
     * Scope guard: the orphan cleanup is predicated BY CONSTRUCTION (an
     * operator commanded it, and only against rows below the install floor),
     * so it must never be reachable from a routine write. A plain
     * recordStart leaves an unrelated pair's rows standing.
     */
    public function testTheCleanupIsNotReachableFromARoutineWrite(): void
    {
        $db = new LifecycleConnection();
        $db->seedClaim('s-other', 'm-other', 'u-9', 'done', 1, 0);
        $store = new LastfmMysqlPlaybackStateStore($db);

        $store->recordStart('s-mine', 'm-mine', 'u-1', 100, time());

        $this->assertIsArray($db->claimRow('s-other', 'm-other'), 'a routine start never sweeps another pair away — only clearOrphanDurableState() does, and only on command');
        $this->assertSame(
            [],
            array_values(array_filter(
                $db->statementsMatching('DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`'),
                static fn (string $sql): bool => !str_contains($sql, 'WHERE'),
            )),
            'no WHERE-less delete on a routine write path [lastfm-003]',
        );
    }
}

/**
 * The cipher seam's recording arm: an OPAQUE envelope (a counter token, with
 * the plaintext held only in this object's map) so the test can prove the
 * key bytes never reach the server. A reversible-but-verbatim fake would
 * make that assertion meaningless, and the SSOT's real `v1:` prefix is
 * private to SodiumTokenCipher anyway.
 */
final class RecordingCipher implements TokenCipherInterface
{
    private const MARKER = 'rec:';

    /** @var array<string, string> envelope => plaintext */
    private array $opened = [];

    private int $serial = 0;

    public function encrypt(string $plain): string
    {
        $envelope = self::MARKER . (++$this->serial);
        $this->opened[$envelope] = $plain;

        return $envelope;
    }

    public function decrypt(string $cipher): ?string
    {
        return $this->opened[$cipher] ?? null;
    }
}

/**
 * Both durable tables, with the write semantics the three laws depend on.
 *
 * Mirrors vendor `Workerman\MySQL\Connection::query()`: a SELECT answers a
 * row list, an UPDATE/DELETE answers the affected-row COUNT, and an INSERT
 * answers the insert id ONLY when it wrote something — a no-op
 * `ON DUPLICATE KEY UPDATE` therefore answers null, which is exactly the
 * lost-claim verdict the store's `!== null` reads.
 *
 * The TTL cutoff is parsed out of each statement rather than hardcoded, so
 * a store that aged one leg differently is convicted instead of accommodated.
 */
final class LifecycleConnection extends Connection
{
    /** @var array<string, array<string, mixed>> pair-keyed claim rows */
    public array $claims = [];

    /** @var array<string, array<string, mixed>> pair-keyed start rows */
    public array $starts = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> every statement, whitespace-normalised */
    public array $statements = [];

    /** @var list<string> every statement and verb, in the order they arrived */
    public array $journal = [];

    public bool $transactionCommitted = false;

    public bool $transactionRolledBack = false;

    /** @var list<string> statements that opened a transaction in raw SQL */
    public array $rawStartTransactionStatements = [];

    /** A throwable to fire the moment the claim-pair delete arrives. */
    public ?Throwable $failOnClaimDelete = null;

    /** @var array<string, mixed>|null tables as they stood at BEGIN */
    private ?array $snapshot = null;

    public function __construct()
    {
        // Deliberately skip the parent ctor: no PDO handle is ever opened.
    }

    /**
     * @param string $state     queued|submitting|done|terminal
     * @param int    $notBefore the row's retry maturity
     *
     * @return string the pair key, for {@see self::ageClaim()}
     */
    public function seedClaim(string $sessionId, string $mediaItemId, string $userId, string $state, int $attempts, int $notBefore): string
    {
        $this->claims[$sessionId . '|' . $mediaItemId] = [
            'session_id'         => $sessionId,
            'media_item_id'      => $mediaItemId,
            'user_id'            => $userId,
            'state'              => $state,
            'session_key'        => 'sk-old',
            'track'              => 'Track ' . $sessionId,
            'artist'             => 'Artist',
            'album'              => null,
            'scrobble_timestamp' => 1765000000,
            'attempts'           => $attempts,
            'not_before_at'      => $notBefore,
            'updated_at'         => time(),
        ];

        return $sessionId . '|' . $mediaItemId;
    }

    /** Push a row's `updated_at` past the cutoff — what every read already calls absent. */
    public function ageClaim(string $pairKey, int $seconds): void
    {
        $this->claims[$pairKey]['updated_at'] = time() - $seconds;
    }

    /** @return array<string, mixed>|null */
    public function claimRow(string $sessionId, string $mediaItemId): ?array
    {
        return $this->claims[$sessionId . '|' . $mediaItemId] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function startRow(string $sessionId, string $mediaItemId): ?array
    {
        return $this->starts[$sessionId . '|' . $mediaItemId] ?? null;
    }

    /**
     * The recordStart sequence as ordered labels — the shape law 2 pins.
     *
     * @return list<string>
     */
    public function transactionLegs(): array
    {
        $ordered = [];
        foreach ($this->journal as $entry) {
            if ($entry === 'BEGIN') {
                $ordered[] = 'begin';
                continue;
            }
            if ($entry === 'COMMIT') {
                $ordered[] = 'commit';
                continue;
            }
            if ($entry === 'ROLLBACK') {
                $ordered[] = 'rollback';
                continue;
            }
            if (str_contains($entry, 'INSERT INTO `' . CreateLastfmPlaybackStateTable::NAME_START . '`')) {
                $ordered[] = 'start-upsert';
                continue;
            }
            if (str_contains($entry, 'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`') && str_contains($entry, 'session_id = :session_id')) {
                $ordered[] = 'claim-delete';
            }
        }

        return $ordered;
    }

    /** Statements carrying a DATE_SUB interval that is NOT the contract TTL. @return list<string> */
    public function intervalsOtherThanTheTtl(): array
    {
        $out = [];
        foreach ($this->statements as [$sql, $_]) {
            $seconds = $this->cutoffSeconds($sql);
            if ($seconds === null || $seconds === LastfmPlaybackStateStore::CLAIM_TTL_SECONDS) {
                continue;
            }
            // The ONE sanctioned exception (phlix-lastfm-020): the declared
            // crash window, and only when the statement carries it as a
            // reclaim arm — an interval that is neither the TTL nor the
            // crash-window number is a drift no leg may speak.
            if ($seconds === LastfmPlaybackStateStore::STALE_SUBMITTING_SECONDS && $this->reclaimWindowSeconds($sql) === $seconds) {
                continue;
            }
            $out[] = $sql;
        }

        return $out;
    }

    /**
     * The transaction verbs in arrival order — the shape the orphan cleanup's
     * all-or-nothing law pins.
     *
     * @return list<string>
     */
    public function transactionVerbs(): array
    {
        return array_values(array_filter(
            $this->journal,
            static fn (string $entry): bool => in_array($entry, ['BEGIN', 'COMMIT', 'ROLLBACK'], true),
        ));
    }

    /**
     * The rows the statement's own orphan predicate selects, computed from
     * the row tables: below the install floor, and — for a claim — a state
     * the statement names that is still inside the TTL window, or — for a
     * start — already aged out of it. Reads the predicate out of the SQL
     * exactly as the venue reads every other cutoff, so a store that drifted
     * from the law is modelled as it actually behaves.
     *
     * @param array<string, mixed> $binds
     *
     * @return array<string, array<string, mixed>>
     */
    private function orphanVictims(string $table, string $sql, array $binds): array
    {
        $floor = $binds['install_floor'] ?? null;
        if (!is_string($floor) || $floor === '') {
            return [];
        }
        $floorEpoch = strtotime($floor . ' UTC');
        if ($floorEpoch === false) {
            return [];
        }

        $ttl = $this->cutoffSeconds($sql);
        $states = $this->deletedStates($sql);
        $rows = $table === CreateLastfmPlaybackStateTable::NAME_CLAIM
            ? $this->claims
            : ($table === CreateLastfmPlaybackStateTable::NAME_START ? $this->starts : []);

        $victims = [];
        foreach ($rows as $key => $row) {
            $updatedAt = (int) ($row['updated_at'] ?? 0);

            // Provably not this install's: stamped before the floor.
            if ($updatedAt >= $floorEpoch) {
                continue;
            }

            if ($table === CreateLastfmPlaybackStateTable::NAME_CLAIM) {
                if ($states !== [] && !in_array((string) ($row['state'] ?? ''), $states, true)) {
                    continue;
                }
                // Still biting: inside the window every read consults.
                if ($ttl !== null && $updatedAt < time() - $ttl) {
                    continue;
                }
            } elseif ($ttl !== null && $updatedAt >= time() - $ttl) {
                // The start leg is the complement: an in-window offset may
                // belong to a play that straddled the reinstall.
                continue;
            }

            $victims[$key] = $row;
        }

        return $victims;
    }

    /**
     * The interval a statement ages `updated_at` at, read out of its own
     * text, or null when it carries no TTL comparison.
     */
    private function cutoffSeconds(string $sql): ?int
    {
        if (preg_match('/updated_at\s*(?:<|>=)\s*DATE_SUB\(NOW\(\), INTERVAL (\d+) SECOND\)/', $sql, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * The crash window a statement re-claims stale `submitting` rows at,
     * read out of its own text (phlix-lastfm-020), or null when it carries
     * no reclaim arm.
     */
    private function reclaimWindowSeconds(string $sql): ?int
    {
        if (
            preg_match(
                "/state = 'submitting' AND updated_at < DATE_SUB\(NOW\(\), INTERVAL (\d+) SECOND\)/",
                $sql,
                $m,
            ) !== 1
        ) {
            return null;
        }

        return (int) $m[1];
    }

    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim((string) $query));
        // S-lastfm-013 (phlix-lastfm-013): the store hands an associative
        // named-bind map — the repo's one contract — so the dispatch below
        // reads it by name instead of by positional slot.
        $binds = is_array($params) ? $params : [];
        $this->statements[] = [$sql, $binds];
        $this->journal[] = $sql;

        if (preg_match('/^\s*(START\s+TRANSACTION|BEGIN)/i', $sql) === 1) {
            $this->rawStartTransactionStatements[] = $sql;
        }

        if (str_starts_with($sql, 'SELECT')) {
            return $this->answerSelect($sql, $binds);
        }
        if (str_starts_with($sql, 'INSERT')) {
            return $this->answerInsert($sql, $binds);
        }
        if (str_starts_with($sql, 'UPDATE')) {
            return $this->answerUpdate($sql, $binds);
        }
        if (str_starts_with($sql, 'DELETE')) {
            return $this->answerDelete($sql, $binds);
        }

        return [];
    }

    public function beginTrans(): bool
    {
        $this->journal[] = 'BEGIN';
        $this->snapshot = ['claims' => $this->claims, 'starts' => $this->starts];

        return true;
    }

    public function commitTrans(): bool
    {
        $this->journal[] = 'COMMIT';
        $this->snapshot = null;
        $this->transactionCommitted = true;

        return true;
    }

    public function rollBackTrans(): bool
    {
        $this->journal[] = 'ROLLBACK';
        $this->transactionRolledBack = true;
        if (is_array($this->snapshot)) {
            /** @var array{claims: array<string, array<string, mixed>>, starts: array<string, array<string, mixed>>} $snapshot */
            $snapshot = $this->snapshot;
            $this->claims = $snapshot['claims'];
            $this->starts = $snapshot['starts'];
        }
        $this->snapshot = null;

        return true;
    }

    /**
     * @param array<string, mixed> $binds
     *
     * @return list<array<string, mixed>>
     */
    private function answerSelect(string $sql, array $binds): array
    {
        $cutoff = $this->cutoffSeconds($sql);

        if (str_contains($sql, 'SELECT state FROM')) {
            $pair = $this->pairOf($sql, $binds);
            $row = $pair === null ? null : ($this->claims[$pair] ?? null);
            if ($row === null || ($cutoff !== null && (int) $row['updated_at'] < time() - $cutoff)) {
                return [];
            }

            return [['state' => $row['state']]];
        }

        if (str_contains($sql, 'SELECT start_ticks, started_at FROM')) {
            $pair = $this->pairOf($sql, $binds);
            $row = $pair === null ? null : ($this->starts[$pair] ?? null);
            if ($row === null || ($cutoff !== null && (int) $row['updated_at'] < time() - $cutoff)) {
                return [];
            }

            return [['start_ticks' => $row['start_ticks'], 'started_at' => $row['started_at']]];
        }

        if (str_starts_with($sql, 'SELECT session_id, media_item_id')) {
            $window = $this->reclaimWindowSeconds($sql);
            $due = array_values(array_filter(
                $this->claims,
                static function (array $row) use ($cutoff, $window): bool {
                    if ((int) $row['not_before_at'] > time()) {
                        return false;
                    }
                    if ($cutoff !== null && (int) $row['updated_at'] < time() - $cutoff) {
                        return false;
                    }
                    if ($row['state'] === 'queued') {
                        return true;
                    }

                    // phlix-lastfm-020: a `submitting` row is due only past
                    // the declared crash window — a live claim is not.
                    return $window !== null
                        && $row['state'] === 'submitting'
                        && (int) $row['updated_at'] < time() - $window;
                },
            ));
            usort($due, static fn (array $a, array $b): int => (int) $a['not_before_at'] <=> (int) $b['not_before_at']);
            $limit = preg_match('/LIMIT (\d+)/', $sql, $m) === 1 ? max(1, (int) $m[1]) : 1;

            return array_slice($due, 0, $limit);
        }

        // S-lastfm-004 (r1-scoped) orphan detection: a `SELECT COUNT(*) AS n
        // FROM <table> WHERE updated_at < :install_floor …` is the enable-time
        // census over each plugin-owned table. It is computed from the ROWS,
        // not canned: the whole point of the r1 cure is that a count of every
        // row is not an orphan test, so the venue applies the statement's own
        // predicate (floor, state list, TTL direction) to the row table and
        // answers how many rows actually match it.
        if (preg_match('/^SELECT COUNT\(\*\) AS n FROM `([^`]+)`/', $sql, $m) === 1) {
            return [['n' => count($this->orphanVictims($m[1], $sql, $binds))]];
        }

        return [];
    }

    /**
     * The submit leg and the start leg. Both are upserts; only the claim
     * table's carries the expired-row GUARD, and this is where law 4 lives:
     * a live duplicate is a no-op (zero affected rows -> the vendor's null),
     * an expired one is rewritten.
     *
     * @param array<string, mixed> $binds
     */
    private function answerInsert(string $sql, array $binds): ?int
    {
        if (str_contains($sql, 'INSERT INTO `' . CreateLastfmPlaybackStateTable::NAME_START . '`')) {
            $pair = $binds['session_id'] . '|' . $binds['media_item_id'];
            $wrote = !isset($this->starts[$pair]);
            $this->starts[$pair] = [
                'session_id'  => (string) $binds['session_id'],
                'media_item_id' => (string) $binds['media_item_id'],
                'user_id'     => (string) $binds['user_id'],
                'start_ticks' => (int) $binds['start_ticks'],
                'started_at'  => (int) $binds['started_at'],
                'updated_at'  => time(),
            ];

            return $wrote ? 1 : 2;
        }

        if (!str_contains($sql, 'INTO `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`')) {
            return null;
        }

        // Column order of the shipped statement; the VALUES list mixes
        // named placeholders with literals, which is what the loop below
        // walks. The `AS new` row-alias is OPTIONAL here on purpose: the
        // pre-cure statement had none, and the venue must parse it too so
        // the red-first run convicts the missing GUARD rather than a parse
        // miss.
        preg_match('/VALUES \((.*?)\)(?: AS new)?/s', $sql, $matches);
        $values = array_map('trim', explode(',', $matches[1] ?? ''));
        $tuple = [];
        foreach ($values as $value) {
            $tuple[] = str_starts_with($value, ':')
                ? ($binds[substr($value, 1)] ?? null)
                : trim($value, "'");
        }

        $pair = (string) ($tuple[0] ?? '') . '|' . (string) ($tuple[1] ?? '');
        $standing = $this->claims[$pair] ?? null;
        if ($standing === null) {
            $this->claims[$pair] = $this->claimFromTuple($tuple);

            return 0;
        }

        // The guard, read out of the statement the store composed: every
        // assignment is conditioned on the standing row's age. A statement
        // that carries no such condition (the pre-cure `INSERT IGNORE`) is
        // the asymmetry law 4 convicts — the row was unreadable by every
        // read yet still owned the key.
        $guard = $this->cutoffSeconds($sql);
        $expired = $guard !== null && (int) $standing['updated_at'] < time() - $guard;
        if (!$expired) {
            // A no-op ON DUPLICATE KEY UPDATE: zero affected rows, and the
            // vendor answers an INSERT that wrote nothing with null.
            return null;
        }

        $this->claims[$pair] = $this->claimFromTuple($tuple);

        return 2;
    }

    /**
     * @param list<mixed> $tuple
     *
     * @return array<string, mixed>
     */
    private function claimFromTuple(array $tuple): array
    {
        return [
            'session_id'         => (string) ($tuple[0] ?? ''),
            'media_item_id'      => (string) ($tuple[1] ?? ''),
            'user_id'            => (string) ($tuple[2] ?? ''),
            'state'              => (string) ($tuple[3] ?? 'submitting'),
            'session_key'        => (string) ($tuple[4] ?? ''),
            'track'              => (string) ($tuple[5] ?? ''),
            'artist'             => (string) ($tuple[6] ?? ''),
            'album'              => isset($tuple[7]) && is_string($tuple[7]) ? $tuple[7] : null,
            'scrobble_timestamp' => (int) ($tuple[8] ?? 0),
            'attempts'           => (int) ($tuple[9] ?? 0),
            'not_before_at'      => (int) ($tuple[10] ?? 0),
            'updated_at'         => time(),
        ];
    }

    /**
     * @param array<string, mixed> $binds
     */
    private function answerUpdate(string $sql, array $binds): int
    {
        $pair = $this->pairOf($sql, $binds);
        if ($pair === null || !isset($this->claims[$pair])) {
            return 0;
        }

        $required = null;
        if (preg_match("/AND state = '([a-z]+)'/", $sql, $matches) === 1) {
            $required = $matches[1];
        }
        if ($required !== null && $this->claims[$pair]['state'] !== $required) {
            return 0;
        }

        if (str_contains($sql, "SET state = 'submitting'")) {
            // The stale-`submitting` reclaim flip (phlix-lastfm-020) carries
            // the crash-window arm: a row that has not aged past it is a
            // live claim and the flip affects zero rows.
            $window = $this->reclaimWindowSeconds($sql);
            if ($window !== null) {
                if ((int) $this->claims[$pair]['updated_at'] >= time() - $window) {
                    return 0;
                }
                // MySQL changed-rows semantics (r1 critical 1): the WHERE
                // guarantees `state` already holds the SET value, so only
                // the explicit `updated_at = NOW()` arm makes this write a
                // change the affected-rows count can see. A flip without
                // it reports zero — exactly what real MySQL does, and what
                // this venue must keep convicting.
                if (!str_contains($sql, "SET state = 'submitting', updated_at = NOW()")) {
                    return 0;
                }
                $this->claims[$pair]['state'] = 'submitting';
                $this->claims[$pair]['updated_at'] = time();

                return 1;
            }
            $this->claims[$pair]['state'] = 'submitting';
            $this->claims[$pair]['updated_at'] = time();

            return 1;
        }
        if (str_contains($sql, "SET state = 'queued'")) {
            $this->claims[$pair]['state'] = 'queued';
            $this->claims[$pair]['attempts'] = (int) ($binds['attempts'] ?? 0);
            // The shipped statement stamps the maturity server-side:
            // `not_before_at = UNIX_TIMESTAMP() + :not_before_in`
            // (phlix-lastfm-014) — this venue's clock is the database's,
            // and the bind is a delay, never a caller-computed epoch.
            $this->claims[$pair]['not_before_at'] = time() + max(0, (int) ($binds['not_before_in'] ?? 0));
            $this->claims[$pair]['updated_at'] = time();

            return 1;
        }

        $settled = $binds['state'] ?? null;
        if (!is_string($settled) || $settled === '') {
            return 0;
        }
        $this->claims[$pair]['state'] = $settled;
        $this->claims[$pair]['not_before_at'] = 0;
        $this->claims[$pair]['updated_at'] = time();

        return 1;
    }

    /**
     * The three claim deletes, each with its own predicate: the pair-keyed
     * one law 1 filters, the user-keyed one law 3 filters, and the sweep's
     * pure range delete.
     *
     * @param array<string, mixed> $binds
     */
    private function answerDelete(string $sql, array $binds): int
    {
        // S-lastfm-004 opt-in orphan cleanup (r1-scoped): a delete that names
        // `:install_floor` removes exactly the rows its own predicate selects
        // — never a whole table. The pre-r1 shape here was a WHERE-less
        // `DELETE FROM <table>` that emptied both row maps, which is the
        // statement the r1 critical convicted: on any box that had played
        // anything in the last 24 h it destroyed the live retry queue and the
        // in-window resume offsets. A WHERE-less delete is no longer modelled
        // at all, so a store that regressed to it would find nothing removed
        // and the law-5 scenario would fail loudly rather than pass quietly.
        if (preg_match('/^DELETE FROM `([^`]+)`/', $sql, $m) === 1 && str_contains($sql, ':install_floor')) {
            $table = $m[1];
            $victims = $this->orphanVictims($table, $sql, $binds);

            if ($table === CreateLastfmPlaybackStateTable::NAME_CLAIM) {
                foreach (array_keys($victims) as $key) {
                    unset($this->claims[$key]);
                }
            } elseif ($table === CreateLastfmPlaybackStateTable::NAME_START) {
                foreach (array_keys($victims) as $key) {
                    unset($this->starts[$key]);
                }
            }

            return count($victims);
        }

        if (!str_contains($sql, 'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`')) {
            return 0;
        }

        if ($this->failOnClaimDelete !== null && str_contains($sql, 'session_id = :session_id')) {
            throw $this->failOnClaimDelete;
        }

        $cutoff = $this->cutoffSeconds($sql);
        $states = $this->deletedStates($sql);
        $pair = str_contains($sql, 'session_id = :session_id') ? $this->pairOf($sql, $binds) : null;
        $user = str_contains($sql, 'user_id = :user_id') ? (string) ($binds['user_id'] ?? '') : null;

        // A delete naming NEITHER a state list NOR the cutoff is
        // unfiltered: it removes every row in its scope, which is exactly
        // the pre-cure shape. Modelling it as a no-op would let the venue
        // spare the old code the very behavior the findings convict.
        $unfiltered = $states === [] && $cutoff === null;

        $removed = 0;
        foreach ($this->claims as $key => $row) {
            if ($pair !== null && $key !== $pair) {
                continue;
            }
            if ($user !== null && $row['user_id'] !== $user) {
                continue;
            }
            if ($pair === null && $user === null) {
                // The sweep's pure range delete: scope is the cutoff alone.
                $expired = $cutoff !== null && (int) $row['updated_at'] < time() - $cutoff;
                if (!$expired) {
                    continue;
                }
            } elseif (!$unfiltered) {
                $expired = $cutoff !== null && (int) $row['updated_at'] < time() - $cutoff;
                if (!in_array((string) $row['state'], $states, true) && !$expired) {
                    continue;
                }
            }
            unset($this->claims[$key]);
            $removed++;
        }

        return $removed;
    }

    /** Every statement whose normalised text carries $needle. @return list<string> */
    public function statementsMatching(string $needle): array
    {
        $out = [];
        foreach ($this->statements as [$sql, $_]) {
            if (str_contains($sql, $needle)) {
                $out[] = $sql;
            }
        }

        return $out;
    }

    /**
     * The states a filtered delete names — `state IN ('a', 'b')`. The sweep
     * delete names none, and is the range-only leg.
     *
     * @return list<string>
     */
    private function deletedStates(string $sql): array
    {
        if (preg_match("/state IN \((.*?)\)/s", $sql, $matches) !== 1) {
            return [];
        }
        $states = [];
        foreach (explode(',', $matches[1]) as $literal) {
            $states[] = trim($literal, " '");
        }

        return $states;
    }

    /**
     * @param array<string, mixed> $binds
     */
    private function pairOf(string $sql, array $binds): ?string
    {
        $sessionId = $binds['session_id'] ?? null;
        $mediaItemId = $binds['media_item_id'] ?? null;
        if (!is_string($sessionId) || !is_string($mediaItemId)) {
            return null;
        }

        return $sessionId . '|' . $mediaItemId;
    }
}
