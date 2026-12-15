<?php

use PHPUnit\Framework\TestCase;

if (! defined('BASEPATH')) {
    define('BASEPATH', __DIR__);
}
if (! function_exists('env')) {
    function env($key, $default = null)
    {
        return $default;
    }
}
if (! function_exists('log_message')) {
    function log_message($level, $message)
    {
    }
}

require_once __DIR__ . '/../../application/libraries/Instagram_rapid_api.php';
require_once __DIR__ . '/../../application/libraries/Instagram_socialholmes_api.php';

/**
 * Reel views come from the account's SocialHolmes reel feed, since the post endpoint
 * has none. The fake provider answers each run from the feed rows it holds.
 *
 * @internal
 */
final class InstagramReelViewsTest extends TestCase
{
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/reels-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    private function api(array $feed, array $config = []): FakeReelsSocialHolmes
    {
        $api = new FakeReelsSocialHolmes(array_merge([
            'base_url'     => 'https://sh.invalid', 'key' => 'test-key', 'timeout' => 30, 'poll_interval' => 0,
            'reels_limits' => '12,40', 'reels_ttl_hours' => 20, 'reels_daily_credits' => 1000, 'reels_dir' => $this->dir,
        ], $config));
        $api->feed = $feed;

        return $api;
    }

    /**
     * $n reels code0..code{n-1}, play_count 1000+i.
     */
    private static function feed(int $n): array
    {
        $rows = [];

        for ($i = 0; $i < $n; $i++) {
            $rows[] = ['shortcode' => 'code' . $i, 'play_count' => 1000 + $i];
        }

        return $rows;
    }

    public function testReelPostTakesViewsFromTheNewestReels(): void
    {
        $api  = $this->api(self::feed(30));
        $post = $api->post('https://www.instagram.com/reel/code3/?igsh=x');

        $this->assertTrue($post['status']);
        $this->assertSame(1003, $post['data']['view']);
        $this->assertContains('view', $post['stats_fields']);
        $this->assertSame([['post', 1], ['reels', 12]], $api->runs);
        $this->assertSame(['username' => 'creator'], $api->reelParams[0], 'the account comes from the post author');
    }

    public function testOlderReelAsksTheBiggerFeedOnceAndThenUsesTheCache(): void
    {
        $api = $this->api(self::feed(30));

        $this->assertSame(1020, $api->reelPlays('Creator', 'code20'));
        $this->assertSame(1005, $api->reelPlays('creator', 'code5'));
        $this->assertSame(1029, $api->reelPlays('@creator', 'code29'));
        $this->assertSame([['reels', 12], ['reels', 40]], $api->runs);
    }

    public function testReelNotInTheWholeFeedIsNotAskedAgain(): void
    {
        $api = $this->api(self::feed(5));

        $this->assertNull($api->reelPlays('creator', 'gone'));
        $this->assertNull($api->reelPlays('creator', 'gone'));
        $this->assertSame([['reels', 12]], $api->runs, 'a feed shorter than its limit is the whole feed');
    }

    public function testGoneAccountIsCachedAsNoReels(): void
    {
        $api       = $this->api([]);
        $api->fail = ['status' => 'failed', 'failure_reason' => 'target_not_found'];

        $this->assertNull($api->reelPlays('gone_account', 'x'));
        $this->assertNull($api->reelPlays('gone_account', 'y'));
        $this->assertSame([['reels', 12]], $api->runs);
    }

    public function testProviderFailureIsNotCached(): void
    {
        $api       = $this->api(self::feed(30));
        $api->fail = ['status' => 'failed', 'failure_reason' => 'upstream_error'];
        $this->assertNull($api->reelPlays('creator', 'code1'));

        $api->fail = null;
        $this->assertSame(1001, $api->reelPlays('creator', 'code1'));
        $this->assertSame([['reels', 12], ['reels', 12]], $api->runs);
    }

    public function testStaleFeedIsFetchedAgain(): void
    {
        $api = $this->api(self::feed(30), ['reels_ttl_hours' => 0]);
        $api->reelPlays('creator', 'code1');
        $api->reelPlays('creator', 'code1');

        $this->assertSame([['reels', 12], ['reels', 12]], $api->runs);
    }

    public function testDailyCreditCapStopsFeeds(): void
    {
        $api = $this->api(self::feed(30), ['reels_daily_credits' => 30]);

        $this->assertSame(1001, $api->reelPlays('creator', 'code1'));
        $this->assertNull($api->reelPlays('creator', 'code20'), '12 + 40 is over the 30 cap');
        $this->assertSame(1001, $api->reelPlays('other', 'code1'), '12 + 12 still fits');
        $this->assertNull($api->reelPlays('third', 'code1'), '12 + 12 + 12 does not');
        $this->assertSame([['reels', 12], ['reels', 12]], $api->runs);
    }

    public function testPhotosHiddenFeedAndNoAccountKeepTheLastViews(): void
    {
        $photo           = $this->api(self::feed(30));
        $photo->postType = 'image';
        $this->assertNull($photo->post('https://www.instagram.com/p/code1/')['data']['view']);
        $this->assertSame([['post', 1]], $photo->runs);

        $off = $this->api(self::feed(30), ['reels_limits' => '']);
        $this->assertNotContains('view', $off->post('https://www.instagram.com/reel/code1/')['stats_fields']);
        $this->assertSame([['post', 1]], $off->runs);

        $anon         = $this->api(self::feed(30));
        $anon->author = '';
        $this->assertNull($anon->post('https://www.instagram.com/reel/code1/')['data']['view']);
        $this->assertSame([['post', 1]], $anon->runs);
    }

    public function testAccountInTheLinkWinsOverTheAuthor(): void
    {
        $api = $this->api(self::feed(30));
        $api->post('https://www.instagram.com/Collab.Partner/reel/code1/');

        $this->assertSame(['username' => 'collab.partner'], $api->reelParams[0]);
        $this->assertSame('', Instagram_socialholmes_api::accountFromUrl('https://www.instagram.com/reel/code1/'));
        $this->assertSame('', Instagram_socialholmes_api::accountFromUrl('https://www.instagram.com/reels/code1/'));
    }
}

/**
 * Answers post and reels runs (submit returns a finished run, then its results).
 */
final class FakeReelsSocialHolmes extends Instagram_socialholmes_api
{
    public $feed = [];
    public $fail;
    public $postType   = 'clips';
    public $author     = 'creator';
    public $runs       = [];
    public $reelParams = [];
    private $pending;

    protected function call(string $method, string $path = '', array $body = []): array
    {
        if ($method === 'POST') {
            $endpoint     = substr($path, strlen('/scrape/instagram/'));
            $this->runs[] = [$endpoint, $body['limit']];
            if ($endpoint === 'reels') {
                $this->reelParams[] = $body['parameters'];
                if ($this->fail !== null) {
                    return ['status' => true, 'data' => array_merge(['id' => 'run'], $this->fail)];
                }
                $this->pending = array_slice($this->feed, 0, $body['limit']);
                if ($this->pending === []) {
                    return ['status' => true, 'data' => ['id' => 'run', 'status' => 'empty']];
                }
            } else {
                $this->pending = [[
                    'id'         => '1', 'shortcode' => $body['parameters']['shortcode'], 'type' => $this->postType,
                    'like_count' => 10, 'comment_count' => 2, 'author' => ['username' => $this->author],
                ]];
            }

            return ['status' => true, 'data' => ['id' => 'run', 'status' => 'succeeded']];
        }

        return ['status' => true, 'data' => ['results' => $this->pending]];
    }
}
