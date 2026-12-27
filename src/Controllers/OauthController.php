<?php

namespace NjitOauth\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OauthController
{
    /**
     * 跳转到社团统一身份 OAuth 授权页。
     */
    public function redirect(Request $request)
    {
        try {
            $cfg = $this->config();
        } catch (\Throwable $e) {
            return $this->fail('皮肤站 OAuth 尚未配置完成，请联系管理员。');
        }
        $state = bin2hex(random_bytes(16));
        $request->session()->put('njit_oauth_state', $state);
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $cfg['client_id'],
            'redirect_uri' => $this->callbackUrl(),
            'scope' => 'profile',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return redirect()->away(rtrim($cfg['base_url'], '/') . '/oauth/authorize?' . $query);
    }

    /**
     * OAuth 回调：核销授权码，读取官网账号信息，映射 / 创建皮肤站用户并登录。
     */
    public function callback(Request $request)
    {
        $error = (string) $request->query('error', '');
        if ($error !== '') {
            return $this->fail('授权已取消或失败（' . $error . '），请返回登录页重新尝试。');
        }
        $state = (string) $request->query('state', '');
        $expected = (string) $request->session()->pull('njit_oauth_state', '');
        if ($expected === '' || $state === '' || !hash_equals($expected, $state)) {
            return $this->fail('授权状态校验失败，请返回登录页重试。');
        }
        $code = (string) $request->query('code', '');
        if ($code === '') {
            return $this->fail('没有收到授权码，请返回登录页重试。');
        }
        try {
            $cfg = $this->config();
        } catch (\Throwable $e) {
            return $this->fail('皮肤站 OAuth 尚未配置完成，请联系管理员。');
        }
        $payload = $this->post(rtrim($cfg['base_url'], '/') . '/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->callbackUrl(),
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
        ]);
        if (!is_array($payload) || empty($payload['access_token'])) {
            Log::warning('njit-oauth token exchange failed', [
                'error' => is_array($payload) ? (string) ($payload['error'] ?? '') : 'invalid_response',
            ]);
            return $this->fail('换取授权令牌失败，请返回登录页重试。');
        }
        $info = $this->get(rtrim($cfg['base_url'], '/') . '/oauth/userinfo', (string) $payload['access_token']);
        if (!is_array($info) || empty($info['sub'])) {
            return $this->fail('读取社团账号信息失败，请返回登录页重试。');
        }
        $accountId = (string) $info['sub'];
        $displayName = trim((string) ($info['displayName'] ?? ''));
        $email = trim((string) ($info['email'] ?? ''));
        try {
            $user = $this->resolveUser($accountId, $displayName, $email, $request);
        } catch (\NjitOauth\Services\InvitationException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('njit-oauth resolve user failed: ' . $e->getMessage());

            return $this->fail('同步皮肤站账号失败，请稍后重试。');
        }
        if ((int) $user->permission === User::BANNED) {
            return $this->fail('你在皮肤站的账号已被禁用，无法登录。');
        }
        Auth::login($user, true);
        $request->session()->regenerate();

        return redirect('/');
    }

    /**
     * 按官网 account_id 映射皮肤站用户；首次登录需通过学生验证并自动核销邀请码。
     */
    private function resolveUser(string $accountId, string $displayName, string $email, Request $request): User
    {
        return \NjitOauth\Services\UserProvisioner::resolve(
            $accountId,
            $displayName,
            $email,
            (string) ($request->ip() ?: '0.0.0.0'),
            \NjitOauth\Services\HostPolicy::isCommunityHost($request->getHost())
        );
    }

    /**
     * 读取 config.json 中的 admin_account_ids（管理员对应的官网账号 ID 列表）。
     */
    private function adminAccounts(): array
    {
        try {
            $cfg = $this->config();
        } catch (\Throwable $e) {
            return [];
        }
        $ids = $cfg['admin_account_ids'] ?? [];
        if (!is_array($ids)) {
            return [];
        }

        return array_map('strval', $ids);
    }

    private function config(): array
    {
        $path = dirname(__DIR__, 2) . '/config.json';
        if (!is_file($path)) {
            throw new \RuntimeException('missing config');
        }
        $cfg = json_decode((string) file_get_contents($path), true);
        if (!is_array($cfg) || empty($cfg['client_id']) || empty($cfg['client_secret']) || empty($cfg['base_url'])) {
            throw new \RuntimeException('invalid config');
        }

        return $cfg;
    }

    private function callbackUrl(): string
    {
        return url('auth/njit/callback');
    }

    private function post(string $url, array $data): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'njit-skin-blessing/1.0',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $status < 200 || $status >= 300) {
            return null;
        }
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function get(string $url, string $bearer): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $bearer],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'njit-skin-blessing/1.0',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $status < 200 || $status >= 300) {
            return null;
        }
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function fail(string $message)
    {
        $safe = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>NJIT 统一身份登录失败</title></head>'
            . '<body style="font-family:system-ui,-apple-system,sans-serif;max-width:480px;margin:60px auto;padding:0 20px;line-height:1.7;color:#1f2937;">'
            . '<h1 style="font-size:20px;">登录未完成</h1><p>' . $safe . '</p>'
            . '<p><a href="/auth/login" style="color:#2563eb;">返回皮肤站登录页</a></p></body></html>';

        return response($html, 400)->header('Content-Type', 'text/html; charset=utf-8');
    }
}
