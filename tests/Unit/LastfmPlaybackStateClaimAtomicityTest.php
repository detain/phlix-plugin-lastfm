<?php

/**
 * Unit::LastfmPlaybackStateClaimAtomicityTest.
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
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmScrobbler;
use Workerman\MySQL\Connection;

/**
 * phlix-lastfm-009 — the durable drain must hand out work it has TAKEN,
 * and a verdict must land on a claim the writer still owns.
 *
 * Before this cure `dueClaims()` was a pure SELECT and every verdict was
 * an un-predicated `UPDATE … WHERE session_id = ? AND media_item_id = ?`.
 * Two workers reading the same `queued` row both believed they owned it,
 * and whichever answered LAST had the final word — so a slow worker's
 * re-queue could pull a persisted `done` back into the retry set and the
 * same listen re-scrobbled (with a fresh timestamp, past Last.fm's own
 * dedupe) until the 24 h TTL aged the pair out.
 *
 * The cure is one law stated twice: the claim is the flip
 * (`UPDATE … SET state = 'submitting' … WHERE … AND state = 'queued'`,
 * won on the affected-rows count) and the verdict is predicated on the
 * state it is allowed to leave. Both convictions below are RED on the
 * pre-cure store: law 1 sees two writers drain one row, law 2 sees `done`
 * invert to `queued`.
 *
 * The round-1 review added the second half of the claim law, and laws 5,
 * 5b and 5c carry it: a row the drain claims and then refuses must be
 * handed back COSTED (an attempt and a future maturity), because the drain
 * admits one row per event in `not_before_at` order — a strand released at
 * its own maturity owns the queue forever. Law 7 binds the refusal budget
 * to the dispatch attempt budget so the two cannot drift.
 *
 * The venue is a shared row table behind two store instances — the same
 * pair-keyed table the two production workers meet — with the vendor's
 * write semantics (an UPDATE answers with the affected-row COUNT, never a
 * row set) mirrored, because the flip's whole verdict IS that count.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmMysqlPlaybackStateStore::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmPlaybackStateClaimAtomicityTest extends TestCase
{
    /**
     * Law 1 (red-first on master): two writers, one `queued` row, ONE
     * dispatch. The pre-cure `dueClaims()` was a SELECT, so both drains
     * received the same pair and both signed it.
     */
    public function testTwoWritersCannotBothClaimOneDueRow(): void
    {
        $table = new SharedClaimTable();
        $table->seed('s-race', 'm-race', 'queued');

        $workerA = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));
        $workerB = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));

        $claimedByA = $workerA->dueClaims(5);
        $claimedByB = $workerB->dueClaims(5);

        $this->assertCount(1, $claimedByA, 'a due queued row is handed to the drain that finds it first');
        $this->assertCount(0, $claimedByB, 'the same row must NOT be handed to a second writer — the claim is the flip, not the read [lastfm-009]');
        $this->assertSame('submitting', $table->stateOf('s-race', 'm-race'), 'a claimed row leaves the queue at the moment it is handed out');

        // And the winner's verdict settles the row it owns.
        $workerA->markDone('s-race', 'm-race');
        $this->assertSame('done', $table->stateOf('s-race', 'm-race'));
    }

    /**
     * Law 2 (red-first on master): a late verdict cannot invert a
     * persisted `done` back into the retry queue. The pre-cure verdict
     * UPDATEs carried no state predicate, so this exact write — a worker
     * still holding the answer to a submission it no longer owns — moved
     * the row `done`→`queued` and re-submitted the listen until the TTL.
     */
    public function testALateVerdictCannotInvertDoneBackIntoTheQueue(): void
    {
        $table = new SharedClaimTable();
        $table->seed('s-late', 'm-late', 'queued');

        $first = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));
        $late = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));

        // The first worker claims and settles the pair.
        $this->assertCount(1, $first->dueClaims(5));
        $first->markDone('s-late', 'm-late');
        $this->assertSame('done', $table->stateOf('s-late', 'm-late'));

        // The late worker never got the row (its flip found no `queued`
        // row to take), yet it still answers for the pair — the out-of-
        // order verdict the finding names.
        $this->assertCount(0, $late->dueClaims(5), 'the settled pair is not claimable a second time');
        $late->markQueued('s-late', 'm-late', 2, 60);
        $this->assertSame('done', $table->stateOf('s-late', 'm-late'), 'a verdict written after the pair settled writes NOTHING — done is the last word [lastfm-009]');

        // The same inversion attempt through every other verdict leg.
        $late->markTerminal('s-late', 'm-late');
        $this->assertSame('done', $table->stateOf('s-late', 'm-late'), 'a late terminal mark cannot overwrite an accepted scrobble either');
    }

    /**
     * Law 3: the drain's ownership flip is the SELECT's replacement — a
     * candidate read is followed by one predicated UPDATE per candidate,
     * and no candidate is handed out without it. Pinned on the statement
     * shape so a future edit that drops the predicate (or the flip) is
     * caught here rather than in production.
     */
    public function testTheDrainClaimsEveryRowItHandsOut(): void
    {
        $table = new SharedClaimTable();
        $table->seed('s-shape', 'm-shape', 'queued');
        $conn = new ClaimTableConnection($table);
        $store = new LastfmMysqlPlaybackStateStore($conn);

        $this->assertCount(1, $store->dueClaims(5));
        $store->markDone('s-shape', 'm-shape');

        $flip = $table->statementMatching("SET state = 'submitting'");
        $this->assertNotNull($flip, 'the drain must flip the row it hands out');
        $this->assertMatchesRegularExpression("/WHERE session_id = :session_id AND media_item_id = :media_item_id\s+AND state = 'queued'/", $flip, 'the flip is predicated on the state it is allowed to leave');

        $unpredicated = array_values(array_filter(
            $table->statements,
            static fn (array $call): bool => str_contains($call[0], 'SET state')
                && preg_match("/AND state = '(queued|submitting)'/", $call[0]) !== 1,
        ));
        $this->assertSame(
            [],
            $unpredicated,
            'every state-writing UPDATE in the drain and verdict legs carries its state predicate [lastfm-009]',
        );
        $this->assertNotNull(
            $table->statementMatching('SET state = :state, not_before_at = 0'),
            'premise: this scenario writes a verdict to inspect',
        );
    }

    /**
     * Law 4: the accepted and terminal verdicts both land only on a claim
     * the writer holds — and a claim that already went back to the queue
     * is not the writer's to settle. This is the other half of the
     * first-verdict-wins law: without it, a worker whose re-queue raced a
     * second worker's dispatch could mark a row it no longer owns.
     */
    public function testVerdictsLandOnlyOnAClaimTheWriterHolds(): void
    {
        $table = new SharedClaimTable();
        $table->seed('s-own', 'm-own', 'queued');
        $store = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));

        // Never claimed: a verdict has nothing to settle onto.
        $store->markDone('s-own', 'm-own');
        $this->assertSame('queued', $table->stateOf('s-own', 'm-own'), 'a verdict on an unclaimed row changes nothing');

        // Claimed, then handed back to the queue: still not ours.
        $this->assertCount(1, $store->dueClaims(5));
        $store->markQueued('s-own', 'm-own', 2, 0);
        $this->assertSame('queued', $table->stateOf('s-own', 'm-own'), 'a re-queue from the owning worker is allowed');
        $store->markTerminal('s-own', 'm-own');
        $this->assertSame('queued', $table->stateOf('s-own', 'm-own'), 'once the row is back in the queue the previous owner has lost the right to settle it');

        // Re-claimed by the next drain: the verdict lands.
        $this->assertCount(1, $store->dueClaims(5));
        $store->markTerminal('s-own', 'm-own');
        $this->assertSame('terminal', $table->stateOf('s-own', 'm-own'), 'the current owner keeps its verdict leg');
    }

    /**
     * Law 5 (r1 re-aim): a row the drain refuses to use is HANDED BACK and
     * the refusal COSTS it — one attempt and a maturity in the future.
     *
     * The strand legs (an auth-failed envelope, a `v1:` row met without its
     * cipher) are wiring states a later drain can outlive, so leaving them
     * `submitting` would hide them from every re-claim until the TTL. But
     * handing them back at the maturity they were FOUND at — the shape this
     * file first pinned — is the mirror-image bug the r1 review convicted:
     * the candidate read is `ORDER BY not_before_at ASC` and the drain
     * admits ONE row per event, so a strictly-oldest refused row re-takes
     * that slot on every event, no other due claim ever drains, the row
     * never spends an attempt (so it can never exhaust), and each write
     * refreshes `updated_at`, which keeps it inside the TTL window forever.
     * A refusal must therefore move the row off the head of the queue.
     */
    public function testARefusedRowIsHandedBackCostedNotWhereItStood(): void
    {
        $table = new SharedClaimTable();
        $maturity = time() - 30;
        // A cipher-era envelope row met by a cipher-less store: the
        // refusal leg must skip it AND release the claim it took.
        $table->seed('s-strand', 'm-strand', 'queued', 0, $maturity, 'v1:not-this-ciphers-key');

        $store = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));

        $beforeRefusal = time();
        $this->assertSame([], $store->dueClaims(5), 'raw envelope bytes are never forwarded to the signer');
        $this->assertSame('queued', $table->stateOf('s-strand', 'm-strand'), 'a strand is handed back to the queue, not left claimed [lastfm-009]');
        $this->assertSame(1, $table->attemptsOf('s-strand', 'm-strand'), 'a refusal spends an attempt — a row that costs nothing can never exhaust');
        $this->assertGreaterThanOrEqual(
            $beforeRefusal + LastfmPlaybackStateStore::REFUSAL_BACKOFF_SECONDS,
            $table->notBeforeOf('s-strand', 'm-strand'),
            'a refusal moves the row OUT of the due window: handed back at its own maturity it re-takes the single drain slot on every event [lastfm-009 r1]',
        );
        $this->assertGreaterThan($maturity, $table->notBeforeOf('s-strand', 'm-strand'), 'the refused row yields its head position to the rest of the queue');

        // Re-claimable once the backoff matures: the strand is a wiring
        // state, not a dead pair — the next drain's flip must find it.
        $table->rows['s-strand|m-strand']['not_before_at'] = time() - 1;
        $this->assertSame([], $store->dueClaims(5));
        $flips = array_values(array_filter(
            $table->statements,
            static fn (array $call): bool => str_contains($call[0], "SET state = 'submitting'"),
        ));
        $this->assertCount(2, $flips, 'a handed-back strand is claimed a second time — a row left `submitting` could never be');
        $this->assertSame(2, $table->attemptsOf('s-strand', 'm-strand'), 'the second refusal spends the second attempt');
    }

    /**
     * Law 5b: the refusal budget is the row's bounded life. Once a strand
     * has spent {@see LastfmPlaybackStateStore::MAX_CLAIM_REFUSALS}
     * refusals it settles `terminal` instead of re-queueing, so a wiring
     * state that never heals cannot occupy the durable table forever —
     * the same verdict the transient-retry path reaches from the wire.
     */
    public function testARefusalBudgetExhaustionSettlesTheRowTerminal(): void
    {
        $table = new SharedClaimTable();
        $spent = LastfmPlaybackStateStore::MAX_CLAIM_REFUSALS - 1;
        $table->seed('s-last', 'm-last', 'queued', $spent, time() - 30, 'v1:not-this-ciphers-key');
        $store = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));

        $this->assertSame([], $store->dueClaims(5));

        $this->assertSame('terminal', $table->stateOf('s-last', 'm-last'), 'the refusal that spends the budget settles the row — it is not handed back a fourth time [lastfm-009 r1]');
        $this->assertNull(
            $table->statementMatching("SET state = 'queued'"),
            'an exhausted strand takes no re-queue write',
        );
    }

    /**
     * Law 5c: a refused row no longer blocks the queue behind it. Two
     * claims, the refused one strictly older: the next drain must be able
     * to hand out the YOUNGER one, which is the whole point of costing the
     * refusal (head-of-line starvation conviction).
     */
    public function testARefusedRowDoesNotStarveTheClaimsBehindIt(): void
    {
        $table = new SharedClaimTable();
        $table->seed('s-head', 'm-head', 'queued', 0, time() - 4000, 'v1:not-this-ciphers-key');
        $table->seed('s-behind', 'm-behind', 'queued', 0, time() - 10, 'sk-usable-key');
        $store = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));

        $first = $store->dueClaims(1);
        $this->assertSame([], $first, 'the drain admits one row and the head of the queue is the strand it refuses');

        $second = $store->dueClaims(1);
        $this->assertCount(1, $second, 'the refused strand yielded its slot — the next due claim drains on the following event [lastfm-009 r1]');
        $this->assertSame('s-behind', $second[0]['session_id']);
    }

    /**
     * Law 6: the re-queue leg keeps its own maturity and attempt count —
     * the transient-failure replay path. Predicated on `submitting` like
     * every other verdict, so the row it writes is the row it owns.
     */
    public function testReQueueFromTheOwnerCarriesAttemptsAndMaturity(): void
    {
        $table = new SharedClaimTable();
        $table->seed('s-requeue', 'm-requeue', 'queued', 1, 0);
        $store = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));

        $this->assertCount(1, $store->dueClaims(5));
        $store->markQueued('s-requeue', 'm-requeue', 2, 60);

        $this->assertSame('queued', $table->stateOf('s-requeue', 'm-requeue'));
        $this->assertSame(2, $table->attemptsOf('s-requeue', 'm-requeue'));
        $this->assertGreaterThanOrEqual(time() + 59, $table->notBeforeOf('s-requeue', 'm-requeue'));
        $this->assertCount(0, $store->dueClaims(5), 'a re-queued row is not due before its backoff matures');
    }

    /**
     * Law 7: the two attempt budgets are ONE number by law. The wire
     * settles a pair `terminal` after {@see LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS}
     * failed dispatches and the drain settles a strand after
     * {@see LastfmPlaybackStateStore::MAX_CLAIM_REFUSALS} refusals; a row
     * must have ONE bounded life however it spends it, so the two cannot
     * drift apart silently.
     */
    public function testTheRefusalBudgetEqualsTheDispatchAttemptBudget(): void
    {
        $this->assertSame(
            LastfmScrobbler::MAX_SCROBBLE_ATTEMPTS,
            LastfmPlaybackStateStore::MAX_CLAIM_REFUSALS,
            'a refused claim and a rejected claim share one attempt ceiling [lastfm-009 r1]',
        );
    }

    /**
     * Scope guard: the pair-key claim leg the submit path uses is
     * untouched — `INSERT IGNORE` on the pair primary key still answers
     * with the won/lost verdict, and the flip only owns the queue leg.
     */
    public function testTheSubmitLegStillClaimsByPairKey(): void
    {
        $table = new SharedClaimTable();
        $store = new LastfmMysqlPlaybackStateStore(new ClaimTableConnection($table));

        $this->assertTrue($store->claimPair('s-new', 'm-new', 'u1', 'SK', 'Track', 'Artist', null, 1765000000));
        $this->assertSame('submitting', $table->stateOf('s-new', 'm-new'), 'a fresh claim is born owned, exactly as shipped');
        $this->assertFalse($store->claimPair('s-new', 'm-new', 'u1', 'SK', 'Track', 'Artist', null, 1765000000), 'the pair key still admits exactly one winner');
    }
}

/**
 * The claim table both writers share — the production truth the finding
 * is about (two workers, one `lastfm_scrobble_claim`).
 */
final class SharedClaimTable
{
    /** @var array<string, array<string, mixed>> pair-keyed rows */
    public array $rows = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> every statement, whitespace-normalised */
    public array $statements = [];

    /** @return $this */
    public function seed(string $sessionId, string $mediaItemId, string $state, int $attempts = 1, int $notBeforeAt = 0, string $sessionKey = 'SK'): self
    {
        $this->rows[$sessionId . '|' . $mediaItemId] = [
            'session_id'         => $sessionId,
            'media_item_id'      => $mediaItemId,
            'user_id'            => 'u-' . $sessionId,
            'session_key'        => $sessionKey,
            'track'              => 'Track ' . $sessionId,
            'artist'             => 'Artist',
            'album'              => null,
            'scrobble_timestamp' => 1765000000,
            'attempts'           => $attempts,
            'not_before_at'      => $notBeforeAt,
            'state'              => $state,
        ];

        return $this;
    }

    public function stateOf(string $sessionId, string $mediaItemId): string
    {
        return (string) ($this->rows[$sessionId . '|' . $mediaItemId]['state'] ?? 'missing');
    }

    public function attemptsOf(string $sessionId, string $mediaItemId): int
    {
        return (int) ($this->rows[$sessionId . '|' . $mediaItemId]['attempts'] ?? -1);
    }

    public function notBeforeOf(string $sessionId, string $mediaItemId): int
    {
        return (int) ($this->rows[$sessionId . '|' . $mediaItemId]['not_before_at'] ?? -1);
    }

    /** The first normalised statement carrying $needle, or null when none did. */
    public function statementMatching(string $needle): ?string
    {
        foreach ($this->statements as [$sql, $_binds]) {
            if (str_contains($sql, $needle)) {
                return $sql;
            }
        }

        return null;
    }
}

/**
 * Connection double over a {@see SharedClaimTable}: answers the claim
 * legs the durable drain exercises with MySQL's own semantics, including
 * the one the cure depends on — an UPDATE reports the affected-row COUNT
 * (vendor workerman/mysql: `$statement->rowCount()`), so a predicate that
 * no longer matches reports 0 and the claim is simply lost.
 *
 * Deliberately narrow: the queue-leg SELECT, the three predicated UPDATE
 * shapes and the pair-key INSERT IGNORE. Anything else answers the empty
 * list, which no law here reads.
 */
final class ClaimTableConnection extends Connection
{
    /** @param SharedClaimTable $claimTable the pair-keyed rows both workers meet */
    public function __construct(private readonly SharedClaimTable $claimTable)
    {
        // Deliberately skip the parent ctor: no PDO handle is ever opened.
        // (Named $claimTable: vendor Workerman\MySQL\Connection already owns
        // a $table property, which a promoted property may not shadow.)
    }

    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim((string) $query));
        // S-lastfm-013 (phlix-lastfm-013): the store binds by name — the
        // repo's one contract — so the dispatch below reads the associative
        // map rather than positional slots.
        $binds = is_array($params) ? $params : [];
        $this->claimTable->statements[] = [$sql, $binds];

        if (str_starts_with($sql, 'SELECT session_id, media_item_id')) {
            return $this->dueCandidates($sql);
        }
        if (str_starts_with($sql, 'UPDATE')) {
            return $this->applyUpdate($sql, $binds);
        }
        if (str_starts_with($sql, 'INSERT IGNORE')) {
            return $this->applyInsertIgnore($sql, $binds);
        }

        return [];
    }

    /**
     * The candidate read: `queued`, matured, oldest first, capped. The
     * TTL leg is not modelled — every row this suite seeds is fresh.
     *
     * @return list<array<string, mixed>>
     */
    private function dueCandidates(string $sql): array
    {
        $limit = 1;
        if (preg_match('/LIMIT (\d+)/', $sql, $matches) === 1) {
            $limit = max(1, (int) $matches[1]);
        }

        $now = time();
        $due = array_values(array_filter(
            $this->claimTable->rows,
            static fn (array $row): bool => $row['state'] === 'queued' && (int) $row['not_before_at'] <= $now,
        ));
        usort($due, static fn (array $a, array $b): int => (int) $a['not_before_at'] <=> (int) $b['not_before_at']);

        return array_slice($due, 0, $limit);
    }

    /**
     * @param array<string, mixed> $binds
     */
    private function applyUpdate(string $sql, array $binds): int
    {
        $pair = $this->pairOf($sql, $binds);
        if ($pair === null || !isset($this->claimTable->rows[$pair])) {
            return 0;
        }

        // The state the write is allowed to leave. A write whose predicate
        // no longer matches affects nothing — which is the whole cure.
        $required = null;
        if (preg_match("/AND state = '([a-z]+)'/", $sql, $matches) === 1) {
            $required = $matches[1];
        }
        if ($required !== null && $this->claimTable->rows[$pair]['state'] !== $required) {
            return 0;
        }

        if (str_contains($sql, "SET state = 'submitting'")) {
            $this->claimTable->rows[$pair]['state'] = 'submitting';

            return 1;
        }
        if (str_contains($sql, "SET state = 'queued'")) {
            $this->claimTable->rows[$pair]['state'] = 'queued';
            $this->claimTable->rows[$pair]['attempts'] = (int) ($binds['attempts'] ?? 0);
            // The maturity is DB-side: the shipped statement reads
            // `not_before_at = UNIX_TIMESTAMP() + :not_before_in`, so this
            // venue's server clock (here, the process clock it stands in
            // for) does the addition and the bind is a DELAY, never an
            // epoch a caller computed on its own clock [lastfm-014].
            $this->claimTable->rows[$pair]['not_before_at'] = time() + max(0, (int) ($binds['not_before_in'] ?? 0));

            return 1;
        }
        // The verdict leg binds the state by name: SET state = :state, not_before_at = 0
        $settled = $binds['state'] ?? null;
        if (!is_string($settled) || $settled === '') {
            return 0;
        }
        $this->claimTable->rows[$pair]['state'] = $settled;
        $this->claimTable->rows[$pair]['not_before_at'] = 0;

        return 1;
    }

    /**
     * @param array<string, mixed> $binds
     */
    private function applyInsertIgnore(string $sql, array $binds): ?int
    {
        preg_match('/VALUES \((.*?)\)/s', $sql, $matches);
        $columns = array_map('trim', explode(',', $matches[1] ?? ''));
        $row = [];
        foreach ($columns as $column) {
            if (str_starts_with($column, ':')) {
                $row[] = $binds[substr($column, 1)] ?? null;
                continue;
            }
            // A literal in the VALUES list (`'submitting'`, `0`).
            $row[] = trim($column, "'");
        }

        $sessionId = (string) ($row[0] ?? '');
        $mediaItemId = (string) ($row[1] ?? '');
        $pair = $sessionId . '|' . $mediaItemId;
        if (isset($this->claimTable->rows[$pair])) {
            // IGNORE-dropped duplicate: the vendor answers null, which the
            // store reads as a lost claim.
            return null;
        }

        $this->claimTable->seed($sessionId, $mediaItemId, (string) ($row[3] ?? 'submitting'));
        $this->claimTable->rows[$pair]['user_id'] = (string) ($row[2] ?? '');
        $this->claimTable->rows[$pair]['session_key'] = (string) ($row[4] ?? '');
        $this->claimTable->rows[$pair]['track'] = (string) ($row[5] ?? '');
        $this->claimTable->rows[$pair]['artist'] = (string) ($row[6] ?? '');
        $this->claimTable->rows[$pair]['album'] = isset($row[7]) && is_string($row[7]) ? $row[7] : null;
        $this->claimTable->rows[$pair]['scrobble_timestamp'] = (int) ($row[8] ?? 0);

        return 0;
    }

    /**
     * The pair a statement names: the `session_id` / `media_item_id`
     * entries of its named bind map (S-lastfm-013).
     *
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
