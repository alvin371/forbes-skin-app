<?php
defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Single source of truth for endorse-refresh claim selection.
 *
 * The claim is one serialized UPDATE that flips `pending` rows to `processing`, stamps the
 * worker id and respects the exponential retry cooldown. Production (`claimBatch`) and the
 * MySQL concurrency tests both build the statement here so the tested SQL can never drift
 * from the shipped SQL.
 *
 * Inputs are controlled (worker id is uniqid(), timestamps are formatted, limit/base are
 * ints) so single-quote interpolation is safe; there is no user input in this statement.
 */
final class EndorseRefreshClaimRepository
{
    /**
     * Select and lock eligible parent rows. Attempt allocation and the parent
     * transition are performed in the same transaction by QueueService.
     */
    /**
     * @param int $retryDemotion priority bands a row drops per consumed attempt. 0 (the
     *                           default) reproduces the historical ordering exactly, so the
     *                           cron path is unchanged unless a caller opts in.
     *
     * Why the option exists: `ORDER BY priority DESC` is absolute and has no starvation guard.
     * Within one band `attempts ASC` correctly serves fresh rows before retries, but ACROSS
     * bands a failing high-priority cohort outranks every fresh row beneath it. When those
     * failures are deterministic — a deleted or private video fails identically on every
     * attempt — the cohort consumes the entire provider budget while lower-priority rows that
     * would have succeeded wait for it to exhaust max_attempts.
     *
     * Measured in the 30-minute run: two separate minutes spent their whole request budget on
     * attempt-2 and attempt-3 cohorts and completed ZERO posts, against 11,366 eligible fresh
     * rows (docs/loadtest/ISSUES.md#issue-19).
     *
     * Demoting by attempt keeps priority meaningful for fresh work while bounding how long a
     * failing cohort can hold the head of the queue: it can only outrank rows within
     * `max_attempts` bands of itself.
     *
     * @param bool $excludeQuarantined skip rows whose exact URL was already proven gone.
     *                                 Default false: off unless the caller has confirmed the
     *                                 quarantine table exists on THIS tenant's schema, and
     *                                 byte-identical to the historical string when off.
     *
     * Why the exclusion belongs HERE and not only at enqueue: `enqueueRows` already filters
     * quarantined content, but that only protects rows this codebase enqueued. sec-forbes runs
     * its own older enqueue path against the same tables (docs/loadtest/MULTI-TENANCY.md), so
     * an enqueue-side filter alone would let a known-dead post be claimed and re-attempted on
     * every pass. The claim is the one gate every row passes through, whoever queued it.
     *
     * Matching is on `url_snapshot`, not on the normalised content key, because URL
     * normalisation lives in PHP and this predicate has to be evaluable in SQL. The practical
     * difference is narrow and in the safe direction: two spellings of the same dead post each
     * cost one attempt before both are quarantined, and re-pointing an endorse at a fresh post
     * changes `link_upload`, stops the match, and re-opens the row with no operator action.
     */
    public static function buildSelectForUpdateSql(
        int $limit,
        int $retryBaseSeconds,
        int $retryDemotion = 0,
        bool $excludeQuarantined = false
    ): string {
        $limit = max(1, min(500, $limit));
        $retryBaseSeconds = max(1, min(3600, $retryBaseSeconds));
        $retryDemotion = max(0, min(100, $retryDemotion));

        // Demotion 0 emits the ORIGINAL string, not an arithmetically-equivalent one, so the
        // cron's claim SQL is byte-identical and the shape contract test still pins it.
        $effectivePriority = $retryDemotion === 0
            ? 'q.priority'
            : "(q.priority - q.attempts * {$retryDemotion})";

        $quarantineClause = $excludeQuarantined
            ? "
              AND NOT EXISTS (
                    SELECT 1 FROM endorse_refresh_quarantine z
                    WHERE z.id_endorse = q.id_endorse
                      AND z.cleared_at IS NULL
                      AND z.url_snapshot = q.link_upload
              )"
            : '';

        return "
            SELECT q.*,
                   COALESCE((
                       SELECT MAX(a.attempt_no)
                       FROM endorse_refresh_queue_attempts a
                       WHERE a.queue_id = q.id
                   ), 0) AS history_attempt_sequence
            FROM endorse_refresh_queue q
            WHERE q.status = 'pending'
              AND q.platform NOT IN ('Threads', 'Instagram')
              AND q.worker_id IS NULL
              AND q.attempts < q.max_attempts
              AND (
                    (q.next_attempt_at IS NOT NULL AND q.next_attempt_at <= NOW(6))
                    OR (
                        q.next_attempt_at IS NULL
                        AND (
                            q.claimed_at IS NULL
                            OR TIMESTAMPDIFF(SECOND, q.claimed_at, NOW(6)) >=
                               ($retryBaseSeconds * POW(2, LEAST(10, GREATEST(q.attempts - 1, 0))))
                        )
                    )
              ){$quarantineClause}
            ORDER BY {$effectivePriority} DESC, q.attempts ASC, q.created_at ASC, q.id ASC
            LIMIT $limit
            FOR UPDATE SKIP LOCKED
        ";
    }

    /**
     * Re-select ONE still-eligible candidate under its own lock, for the isolation pass
     * that runs after a batch claim was rolled back. Same eligibility predicate as the
     * batch select, so isolation can never claim a row the batch would have rejected.
     */
    public static function buildSelectOneForUpdateSql(int $queueId, int $retryBaseSeconds): string
    {
        $queueId = max(0, $queueId);
        $retryBaseSeconds = max(1, min(3600, $retryBaseSeconds));

        return "
            SELECT q.*,
                   COALESCE((
                       SELECT MAX(a.attempt_no)
                       FROM endorse_refresh_queue_attempts a
                       WHERE a.queue_id = q.id
                   ), 0) AS history_attempt_sequence
            FROM endorse_refresh_queue q
            WHERE q.id = $queueId
              AND q.status = 'pending'
              AND q.platform NOT IN ('Threads', 'Instagram')
              AND q.worker_id IS NULL
              AND q.attempts < q.max_attempts
              AND (
                    (q.next_attempt_at IS NOT NULL AND q.next_attempt_at <= NOW(6))
                    OR (
                        q.next_attempt_at IS NULL
                        AND (
                            q.claimed_at IS NULL
                            OR TIMESTAMPDIFF(SECOND, q.claimed_at, NOW(6)) >=
                               ($retryBaseSeconds * POW(2, LEAST(10, GREATEST(q.attempts - 1, 0))))
                        )
                    )
              )
            LIMIT 1
            FOR UPDATE SKIP LOCKED
        ";
    }

    /**
     * DEPRECATED — NOT the production claim path.
     *
     * This single-UPDATE claim predates attempt allocation: it flips rows to `processing`
     * without creating an attempt row, without a lease and without an affected-row check.
     * Production claims go through EndorseRefreshQueueService::claimBatch(), which uses
     * buildSelectForUpdateSql() and allocates the attempt in the same transaction.
     *
     * It is retained only for the drain E2E behaviour simulator, which runs against its own
     * disposable database. Do not call it from application code.
     */
    public static function buildClaimSql(string $workerId, string $now, int $limit, int $retryBaseSeconds): string
    {
        $limit = max(1, $limit);
        $retryBaseSeconds = max(1, $retryBaseSeconds);

        return "
            UPDATE endorse_refresh_queue
            SET status = 'processing', worker_id = '$workerId', claimed_at = '$now', started_at = '$now'
            WHERE status = 'pending' AND platform NOT IN ('Threads', 'Instagram') AND worker_id IS NULL
              AND (
                    claimed_at IS NULL
                    OR TIMESTAMPDIFF(SECOND, claimed_at, NOW()) >=
                       ($retryBaseSeconds * POW(2, LEAST(10, GREATEST(attempts - 1, 0))))
              )
            ORDER BY priority DESC, attempts ASC, created_at ASC
            LIMIT $limit
        ";
    }
}
