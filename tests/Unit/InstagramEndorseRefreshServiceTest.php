<?php

use PHPUnit\Framework\TestCase;

if (! defined('BASEPATH')) {
    define('BASEPATH', __DIR__);
}

require_once __DIR__ . '/../../application/libraries/Endorse_sync.php';
require_once __DIR__ . '/../../application/libraries/InstagramEndorseRefreshService.php';

/**
 * The Instagram drain over a fake queue: claim one due row, fetch, apply, complete;
 * failures go through the shared retry/fail bookkeeping.
 *
 * @internal
 */
final class InstagramEndorseRefreshServiceTest extends TestCase
{
    private function service(FakeIgQueueDb $db, array $responses, array $applied = []): InstagramEndorseRefreshService
    {
        $service          = (new ReflectionClass(InstagramEndorseRefreshService::class))->newInstanceWithoutConstructor();
        $ci               = new stdClass();
        $ci->db           = $db;
        $ci->mymodel      = new FakeIgModel($db);
        $ci->template     = new FakeIgTemplate($responses);
        $ci->endorse_sync = new FakeIgSync($applied);
        $db->ci           = $ci;

        foreach (['CI' => $ci, 'db' => $db] as $name => $value) {
            $prop = new ReflectionProperty(ThreadsEndorseScraperService::class, $name);
            $prop->setAccessible(true);
            $prop->setValue($service, $value);
        }

        return $service;
    }

    private static function ok(int $views = 500): array
    {
        return ['status'   => true, 'msg' => 'ok', 'data' => ['like' => 10, 'comment' => 2, 'view' => $views],
            'stats_fields' => ['like', 'comment', 'view'], 'stats_source' => 'instagram_socialholmes'];
    }

    public function testDrainsDueRowsAndRollsUpEachCampaignOnce(): void
    {
        $db = new FakeIgQueueDb([
            ['id' => 1, 'id_endorse' => 11, 'link_upload' => 'https://www.instagram.com/reel/A/', 'purpose' => 'daily'],
            ['id' => 2, 'id_endorse' => 12, 'link_upload' => 'https://www.instagram.com/reel/B/', 'purpose' => 'daily'],
        ]);
        $service = $this->service($db, [self::ok(500), self::ok(700)]);

        $summary = $service->run(10, 30);

        $this->assertSame(['status' => true, 'completed' => 2, 'retrying' => 0, 'failed' => 0], $summary);
        $this->assertSame('completed', $db->queue[1]['status']);
        $this->assertSame('completed', $db->queue[2]['status']);
        $this->assertSame(['https://www.instagram.com/reel/A/', 'https://www.instagram.com/reel/B/'], $db->ci->template->urls);
        $this->assertSame([1, 2], array_column($db->ci->endorse_sync->applied, 'observation_seq'));
        $this->assertSame([7], $db->ci->endorse_sync->rolledUp, 'both rows are in campaign 7');
        $this->assertSame(['completed', 'completed'], array_column($db->attempts, 'status'));
    }

    public function testTransientFailureRetriesAndPermanentFails(): void
    {
        $db = new FakeIgQueueDb([
            ['id' => 1, 'id_endorse' => 11, 'link_upload' => 'https://www.instagram.com/reel/A/'],
            ['id' => 2, 'id_endorse' => 12, 'link_upload' => 'https://www.instagram.com/reel/B/'],
        ]);
        $service = $this->service($db, [
            ['status' => false, 'msg' => 'timeout', 'error_class' => 'transient'],
            ['status' => false, 'msg' => 'gone', 'error_class' => 'permanent'],
        ]);

        $summary = $service->run(10, 30);

        $this->assertSame(1, $summary['retrying']);
        $this->assertSame(1, $summary['failed']);
        $this->assertSame('pending', $db->queue[1]['status']);
        $this->assertNotNull($db->queue[1]['next_attempt_at'], 'a retry waits, so the same run does not take it again');
        $this->assertSame('failed', $db->queue[2]['status']);
        $this->assertSame([], $db->ci->endorse_sync->rolledUp);
    }

    public function testProviderConfigErrorStopsTheRun(): void
    {
        $db = new FakeIgQueueDb([
            ['id' => 1, 'id_endorse' => 11, 'link_upload' => 'https://www.instagram.com/reel/A/'],
            ['id' => 2, 'id_endorse' => 12, 'link_upload' => 'https://www.instagram.com/reel/B/'],
        ]);
        $service = $this->service($db, [['status' => false, 'msg' => 'HTTP 402', 'error_class' => 'config']]);

        $summary = $service->run(10, 30);

        $this->assertSame('provider_config', $summary['stopped']);
        $this->assertSame(1, $summary['retrying']);
        $this->assertSame('pending', $db->queue[2]['status']);
        $this->assertSame(0, $db->queue[2]['attempts'], 'the second row was never claimed');
    }

    public function testLimitAndTimeBudgetBoundTheRun(): void
    {
        $rows = [];

        for ($i = 1; $i <= 5; $i++) {
            $rows[] = ['id' => $i, 'id_endorse' => 10 + $i, 'link_upload' => 'https://www.instagram.com/reel/R' . $i . '/'];
        }
        $db = new FakeIgQueueDb($rows);
        $this->assertSame(2, $this->service($db, array_fill(0, 5, self::ok()))->run(2, 30)['completed']);

        $db = new FakeIgQueueDb($rows);
        $this->assertSame(0, $this->service($db, array_fill(0, 5, self::ok()))->run(10, 0)['completed'], 'no row starts past the budget');
    }

    public function testApplyFailureIsRetried(): void
    {
        $db      = new FakeIgQueueDb([['id' => 1, 'id_endorse' => 11, 'link_upload' => 'https://www.instagram.com/reel/A/']]);
        $service = $this->service($db, [self::ok()], [['status' => false, 'msg' => 'lock', 'error_class' => 'transient']]);

        $this->assertSame(1, $service->run(10, 30)['retrying']);
        $this->assertSame('pending', $db->queue[1]['status']);
    }
}

/**
 * Just enough of CI's query builder for the drain's statements.
 */
final class FakeIgQueueDb
{
    public $queue    = [];
    public $attempts = [];
    public $ci;
    private $lastId = 0;

    public function __construct(array $rows)
    {
        foreach ($rows as $row) {
            $this->queue[$row['id']] = array_merge([
                'platform'         => 'Instagram', 'status' => 'pending', 'worker_id' => null, 'attempts' => 0,
                'attempt_sequence' => 0, 'max_attempts' => 3, 'next_attempt_at' => null, 'purpose' => 'daily',
                'enqueued_by'      => 0, 'priority' => 0,
            ], $row);
        }
    }

    public function escape($value): string
    {
        return "'" . addslashes((string) $value) . "'";
    }

    public function query(string $sql): void
    {
        if (preg_match("~SET status = 'processing', worker_id = '([^']+)'~", $sql, $m)) {
            foreach ($this->queue as $id => $row) {
                if ($row['status'] === 'pending' && $row['platform'] === 'Instagram' && $row['next_attempt_at'] === null) {
                    $this->queue[$id]['status']    = 'processing';
                    $this->queue[$id]['worker_id'] = $m[1];

                    return;
                }
            }
        }
    }

    public function insert(string $table, array $data): void
    {
        $this->attempts[++$this->lastId] = $data;
    }

    public function insert_id(): int
    {
        return $this->lastId;
    }

    public function update(string $table, array $data, array $where): void
    {
        if ($table === 'endorse_refresh_queue') {
            $this->queue[$where['id']] = array_merge($this->queue[$where['id']], $data);

            return;
        }

        foreach ($this->attempts as $id => $attempt) {
            if ($attempt['queue_id'] === $where['queue_id'] && $attempt['attempt_no'] === $where['attempt_no']) {
                $this->attempts[$id] = array_merge($attempt, $data);
            }
        }
    }
}

final class FakeIgModel
{
    private $db;

    public function __construct(FakeIgQueueDb $db)
    {
        $this->db = $db;
    }

    public function selectWithQuery(string $sql): array
    {
        if (preg_match("~worker_id = '([^']+)'~", $sql, $m)) {
            return array_values(array_filter($this->db->queue, static fn ($row) => $row['status'] === 'processing' && $row['worker_id'] === $m[1]));
        }
        if (preg_match('~FROM endorse WHERE id = (\d+)~', $sql, $m)) {
            return [['id' => (int) $m[1], 'id_campaign' => 7, 'platform' => 'Instagram']];
        }

        return [];
    }
}

final class FakeIgTemplate
{
    public $urls = [];
    private $responses;

    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    public function instagram_fetch(string $method, string $url): array
    {
        $this->urls[] = $url;

        return array_shift($this->responses);
    }
}

final class FakeIgSync
{
    public $applied  = [];
    public $rolledUp = [];
    private $results;

    public function __construct(array $results)
    {
        $this->results = $results;
    }

    public function apply(array $endorse, array $response, int $user): array
    {
        $this->applied[] = $response;

        return array_shift($this->results) ?? ['status' => true];
    }

    public function update_campaign_parent(int $campaign, int $user): void
    {
        $this->rolledUp[] = $campaign;
    }
}
