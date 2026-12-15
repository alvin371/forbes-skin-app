<?php

defined('BASEPATH') || exit('No direct script access allowed');

if (! class_exists('ThreadsEndorseScraperService', false)) {
    require_once __DIR__ . '/ThreadsEndorseScraperService.php';
}

/**
 * Owns the Instagram slice of endorse_refresh_queue (the TikTok workers exclude it).
 *
 * A SocialHolmes post run (plus, for reels, the account's reel feed) blocks for seconds,
 * which would stall the TikTok curl_multi pipeline, so Instagram drains here: one row at a
 * time under the cron lock, until the limit or the time budget. It reuses the Threads
 * drain's attempt bookkeeping (retryOrFail / finalizeAttempt), which is platform-neutral.
 */
class InstagramEndorseRefreshService extends ThreadsEndorseScraperService
{
    public function __construct()
    {
        parent::__construct();
        $this->CI->load->library('template');
    }

    public function run(int $limit = 10, float $budgetSeconds = 30.0): array
    {
        $limit     = max(1, min(200, $limit));
        $startedAt = microtime(true);
        $summary   = ['status' => true, 'completed' => 0, 'retrying' => 0, 'failed' => 0];
        $campaigns = [];

        // Start a row only inside the budget; a started row runs to its end.
        while ($summary['completed'] + $summary['retrying'] + $summary['failed'] < $limit
            && (microtime(true) - $startedAt) < $budgetSeconds) {
            $row = $this->claimOne();
            if ($row === null) {
                break;
            }
            [$outcome, $errorClass, $campaign] = $this->refresh($row);
            $summary[$outcome]++;
            if ($campaign > 0) {
                $campaigns[$campaign] = true;
            }
            // A dead key or no credits fails every row the same way: stop, don't burn attempts.
            if ($errorClass === Endorse_sync::ERR_CONFIG) {
                $summary['stopped'] = 'provider_config';
                break;
            }
        }
        foreach (array_keys($campaigns) as $campaign) {
            $this->CI->endorse_sync->update_campaign_parent($campaign, 0);
        }

        return $summary;
    }

    /** Claim the next due Instagram row and open its attempt, or null when none is due. */
    protected function claimOne(): ?array
    {
        $workerId = $this->workerId();
        $now      = date('Y-m-d H:i:s');
        $this->db->query("
            UPDATE endorse_refresh_queue
            SET status = 'processing', worker_id = " . $this->db->escape($workerId) . ",
                started_at = '{$now}', claimed_at = '{$now}'
            WHERE status = 'pending' AND platform = 'Instagram' AND worker_id IS NULL
              AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP(6))
            ORDER BY priority DESC, attempts ASC, created_at ASC
            LIMIT 1
        ");
        $rows = $this->CI->mymodel->selectWithQuery("
            SELECT * FROM endorse_refresh_queue
            WHERE status = 'processing' AND worker_id = " . $this->db->escape($workerId) . '
            LIMIT 1
        ');
        if (empty($rows)) {
            return null;
        }
        $row       = $rows[0];
        $attemptNo = (int) ($row['attempt_sequence'] ?? 0) + 1;
        $this->db->insert('endorse_refresh_queue_attempts', [
            'queue_id'   => (int) ($row['id']), 'attempt_no' => $attemptNo,
            'worker_id'  => $workerId, 'status' => 'processing',
            'started_at' => $now, 'created_at' => $now,
        ]);
        $this->db->update('endorse_refresh_queue', [
            'attempt_sequence' => $attemptNo, 'active_attempt_id' => (int) ($this->db->insert_id()),
            'attempts'         => (int) ($row['attempts']) + 1,
        ], ['id' => (int) ($row['id'])]);
        $row['attempt_sequence'] = $attemptNo;
        $row['worker_id']        = $workerId;

        return $row;
    }

    /** @return array{0: string, 1: ?string, 2: int} outcome, error class, campaign to roll up */
    protected function refresh(array $row): array
    {
        $attemptNo = (int) ($row['attempt_sequence']);
        $workerId  = (string) ($row['worker_id']);
        $endorse   = $this->CI->mymodel->selectWithQuery('SELECT * FROM endorse WHERE id = ' . (int) ($row['id_endorse']) . ' LIMIT 1');
        if (empty($endorse)) {
            return [$this->retryOrFail($row, $attemptNo, $workerId, 'Endorse row no longer exists.', Endorse_sync::ERR_PERMANENT), Endorse_sync::ERR_PERMANENT, 0];
        }
        $endorse = $endorse[0];

        $response = $this->CI->template->instagram_fetch('post', (string) ($row['link_upload']));
        if (empty($response['status'])) {
            $class = (string) ($response['error_class'] ?? Endorse_sync::ERR_TRANSIENT);

            return [$this->retryOrFail($row, $attemptNo, $workerId, (string) ($response['msg'] ?? 'Gagal mengambil statistik Instagram.'), $class), $class, 0];
        }

        // The queue row is this observation's single, stable source across its retries.
        $response['observation_seq'] = (int) ($row['id']);
        $purpose                     = (string) ($row['purpose'] ?? 'daily');
        $applied                     = $purpose === 'daily'
            ? $this->CI->endorse_sync->apply($endorse, $response, (int) ($row['enqueued_by'] ?? 0))
            : $this->CI->endorse_sync->apply_snapshot($endorse, $response, $purpose, (int) ($row['enqueued_by'] ?? 0));
        if (empty($applied['status'])) {
            $class = (string) ($applied['error_class'] ?? Endorse_sync::ERR_TRANSIENT);

            return [$this->retryOrFail($row, $attemptNo, $workerId, (string) ($applied['msg'] ?? 'Gagal menerapkan statistik Instagram.'), $class), $class, 0];
        }

        $now = date('Y-m-d H:i:s');
        $this->db->update('endorse_refresh_queue', [
            'status'            => 'completed', 'error_message' => null, 'worker_id' => null,
            'active_attempt_id' => null, 'completed_at' => $now,
        ], ['id' => (int) ($row['id'])]);
        $this->finalizeAttempt((int) ($row['id']), $attemptNo, $workerId, 'completed', null, null, $now);

        return ['completed', null, $purpose === 'daily' ? (int) ($endorse['id_campaign']) : 0];
    }
}
