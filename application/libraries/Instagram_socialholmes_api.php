<?php
defined('BASEPATH') or exit('No direct script access allowed');

if (!class_exists('Instagram_rapid_api', false)) require_once __DIR__ . '/Instagram_rapid_api.php';

/**
 * Instagram via SocialHolmes (default provider; Template falls back to RapidAPI).
 *
 * SocialHolmes runs are async: POST /scrape/instagram/{endpoint} returns a run id,
 * GET /runs/{id} until terminal, then GET /runs/{id}/results. Public methods return the
 * same normalized shapes as Instagram_rapid_api so callers don't care which ran.
 */
class Instagram_socialholmes_api extends Instagram_rapid_api
{
    protected $baseUrl;
    protected $pollInterval;

    public function __construct(array $config = [])
    {
        $this->baseUrl = rtrim(trim((string) ($config['base_url'] ?? env('SOCIALHOLMES_BASE_URL', 'https://api.socialholmes.com/api/public/v1'))), '/');
        $this->key = trim((string) ($config['key'] ?? env('SOCIALHOLMES_API_KEY', '')));
        // ponytail: blocking poll inside the request, move to an async queue (like Threads) if runs get slow.
        $this->timeout = max(5, intval($config['timeout'] ?? env('SOCIALHOLMES_TIMEOUT', 45)));
        $this->pollInterval = max(0, floatval($config['poll_interval'] ?? 2));
    }

    public function profile(string $username): array
    {
        $username = ltrim(trim($username), '@');
        if ($username === '') return $this->failure('Username Instagram tidak ditemukan.', 'permanent');
        $run = $this->run('profile', ['username' => $username], 1);
        if (empty($run['status'])) return $run;
        $raw = $run['data'][0];
        $id = strval($raw['id'] ?? '');
        if ($id === '') return $this->failure('Profil Instagram tidak ditemukan.', 'empty');
        return $this->success([
            'account_id' => $id,
            'username' => strval($raw['username'] ?? $username),
            'full_name' => strval($raw['full_name'] ?? ($raw['username'] ?? $username)),
            'img' => strval($raw['profile_pic_url'] ?? ''),
            'follower' => intval($raw['follower_count'] ?? 0),
            'media_count' => intval($raw['media_count'] ?? 0),
        ], 'Data profil Instagram ditemukan.');
    }

    /** SocialHolmes lists posts by username, not by account id. */
    public function posts(string $username, int $count = 10): array
    {
        $username = ltrim(trim($username), '@');
        if ($username === '') return $this->failure('Username Instagram tidak ditemukan.', 'permanent');
        $count = max(1, min(50, $count));
        $run = $this->run('posts', ['username' => $username], $count);
        if (empty($run['status'])) return $run;
        return $this->success(array_map([$this, 'normalizeRow'], array_slice($run['data'], 0, $count)), 'Data posting Instagram ditemukan.');
    }

    public function post(string $url): array
    {
        $shortcode = self::shortcodeFromUrl($url);
        if ($shortcode === '') return $this->failure('Shortcode Instagram tidak ditemukan dari URL: ' . $url, 'permanent');
        $run = $this->run('post', ['shortcode' => $shortcode], 1);
        if (empty($run['status'])) return $run;
        $post = $this->normalizeRow($run['data'][0]);
        $fields = ['like', 'comment'];
        if ($post['share'] !== null) $fields[] = 'share';
        if ($post['view'] !== null) $fields[] = 'view';
        return ['status' => true, 'msg' => 'Statistik Instagram ditemukan.', 'data' => $post,
            'stats_fields' => $fields, 'stats_source' => 'instagram_socialholmes', 'http_status' => 200];
    }

    public static function shortcodeFromUrl(string $url): string
    {
        return preg_match('~instagram\.com/(?:[^/?#]+/)?(?:p|reels?|tv)/([A-Za-z0-9_-]+)~i', $url, $m) ? $m[1] : '';
    }

    /** Submit a run, wait for it, and return its result rows (non-empty) or a failure. */
    protected function run(string $endpoint, array $parameters, int $limit): array
    {
        $submit = $this->call('POST', '/scrape/instagram/' . $endpoint, ['parameters' => $parameters, 'limit' => $limit]);
        if (empty($submit['status'])) return $submit;
        $runId = strval($submit['data']['id'] ?? '');
        if ($runId === '') return $this->failure('Respons SocialHolmes tanpa run id.', 'transient');

        $deadline = microtime(true) + $this->timeout;
        $status = strval($submit['data']['status'] ?? '');
        $run = $submit['data'];
        while (!in_array($status, ['succeeded', 'empty', 'failed', 'cancelled'], true)) {
            if (microtime(true) >= $deadline) return $this->failure('SocialHolmes run ' . $runId . ' belum selesai (timeout).', 'transient');
            if ($this->pollInterval > 0) usleep(intval($this->pollInterval * 1000000));
            $poll = $this->call('GET', '/runs/' . rawurlencode($runId));
            if (empty($poll['status'])) return $poll;
            $run = $poll['data']['run'] ?? $poll['data'];
            $status = strval($run['status'] ?? '');
        }

        if ($status === 'empty') return $this->failure('Data Instagram tidak ditemukan.', 'empty');
        if ($status !== 'succeeded') {
            $reason = strval($run['failure_reason'] ?? ($run['reason'] ?? ($run['error']['code'] ?? $status)));
            $permanent = in_array($reason, ['target_not_found', 'private_account', 'no_data', 'page_unavailable'], true);
            return $this->failure('SocialHolmes run gagal: ' . $reason . '.', $permanent ? 'permanent' : 'transient');
        }

        $results = $this->call('GET', '/runs/' . rawurlencode($runId) . '/results?limit=' . $limit);
        if (empty($results['status'])) return $results;
        $rows = $results['data']['results'] ?? [];
        return is_array($rows) && !empty($rows) && is_array($rows[0] ?? null)
            ? ['status' => true, 'msg' => 'OK', 'data' => array_values($rows), 'http_status' => 200]
            : $this->failure('Data Instagram tidak ditemukan.', 'empty');
    }

    protected function normalizeRow(array $r): array
    {
        $shortcode = strval($r['shortcode'] ?? '');
        $view = null;
        foreach (['view_count', 'play_count', 'video_view_count', 'video_play_count'] as $field) {
            if (isset($r[$field]) && $r[$field] !== '') { $view = intval($r[$field]); break; }
        }
        $type = strtolower(strval($r['type'] ?? ''));
        $timestamp = strtotime(strval($r['taken_at'] ?? ''));
        return [
            'content_id' => strval($r['id'] ?? '') !== '' ? strval($r['id']) : $shortcode,
            'shortcode' => $shortcode,
            'like' => intval($r['like_count'] ?? 0),
            'comment' => intval($r['comment_count'] ?? 0),
            'share' => isset($r['share_count']) ? intval($r['share_count']) : null,
            'collect' => null, 'view' => $view,
            'media_type' => in_array($type, ['video', 'reel', 'clips'], true) ? 'video' : ($type === 'carousel' ? 'carousel' : 'image'),
            'cover' => strval($r['thumbnail_url'] ?? ($r['image_versions2']['candidates'][0]['url'] ?? '')),
            'video_link' => strval($r['video_versions'][0]['url'] ?? ''),
            'created_at' => $timestamp ? date('Y-m-d H:i:s', $timestamp) : null,
            'url' => strval($r['url'] ?? ($shortcode !== '' ? 'https://www.instagram.com/p/' . rawurlencode($shortcode) . '/' : '')),
        ];
    }

    protected function call(string $method, string $path = '', array $body = []): array
    {
        if ($this->key === '' || $this->baseUrl === '') return $this->failure('Konfigurasi SocialHolmes belum lengkap (SOCIALHOLMES_API_KEY).', 'config');
        $curl = curl_init($this->baseUrl . $path);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->key];
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30];
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($curl, $options);
        $raw = curl_exec($curl); $errno = curl_errno($curl); $error = curl_error($curl);
        $status = intval(curl_getinfo($curl, CURLINFO_HTTP_CODE)); curl_close($curl);
        if ($errno !== 0) return $this->failure('SocialHolmes transport error: ' . $error, $this->curlErrorClass($errno), $status);
        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300) {
            $code = strval($decoded['error']['code'] ?? '');
            $class = in_array($status, [401, 402, 403], true) ? 'config' : (in_array($status, [404, 422], true) ? 'permanent' : 'transient');
            return $this->failure('SocialHolmes gagal (HTTP ' . $status . ($code !== '' ? ', ' . $code : '') . ').', $class, $status);
        }
        return is_array($decoded) ? ['status' => true, 'msg' => 'OK', 'data' => $decoded, 'http_status' => $status]
            : $this->failure('Respons SocialHolmes tidak valid.', 'transient', $status);
    }
}
