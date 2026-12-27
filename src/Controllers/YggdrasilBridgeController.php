<?php

namespace NjitOauth\Controllers;

use App\Events\PlayerWasAdded;
use App\Models\Player;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LittleSkin\YggdrasilConnect\Models\AccessToken;
use LittleSkin\YggdrasilConnect\Models\Profile;

/**
 * 社团统一身份 OAuth → 官方 Union 插件（yggdrasil-connect）Yggdrasil 会话桥接。
 *
 * - 启动器沿用旧地址 POST /api/yggdrasil/njit/session，携带官网 OAuth access_token（Bearer）。
 * - 其他启动器的标准 Yggdrasil 密码登录：POST /api/yggdrasil/authserver/authenticate，
 *   由 OfficialPasswordAuthenticate 中间件接管，账号密码直接校验官网（不落皮肤站密码）。
 */
class YggdrasilBridgeController
{
    private const UA = 'njit-skin-blessing/1.0';

    public function session(Request $request)
    {
        if (!class_exists(AccessToken::class) || !class_exists(Profile::class)) {
            return $this->fail('ForbiddenOperationException', '皮肤站 Yggdrasil 服务尚未就绪，请联系管理员', 503);
        }
        $header = (string) $request->header('Authorization', '');
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            return $this->fail('ForbiddenOperationException', '缺少社团统一身份授权令牌', 401);
        }
        try {
            $cfg = $this->config();
        } catch (\Throwable $e) {
            return $this->fail('InternalServerError', '社团统一身份登录尚未配置完成', 503);
        }
        $info = $this->getJson(rtrim($cfg['base_url'], '/') . '/oauth/userinfo', $m[1]);
        if (!is_array($info) || empty($info['sub'])) {
            return $this->fail('ForbiddenOperationException', '社团统一身份授权无效或已过期', 401);
        }
        // 只接受启动器客户端签发、且带 profile 范围的令牌，防止其它 OAuth 客户端令牌换发皮肤站会话
        if ((string) ($info['clientId'] ?? '') !== $this->launcherClientId($cfg)) {
            return $this->fail('ForbiddenOperationException', '该授权令牌不属于启动器客户端，请通过启动器登录', 401);
        }
        if (strpos(' ' . (string) ($info['scope'] ?? '') . ' ', ' profile ') === false) {
            return $this->fail('ForbiddenOperationException', '授权范围不足，请通过启动器重新登录', 401);
        }
        $accountId = (string) $info['sub'];
        $displayName = trim((string) ($info['displayName'] ?? ''));
        $email = trim((string) ($info['email'] ?? ''));
        try {
            // 已有映射直接登录；社团域名首次登录需通过本校学生验证并核销邀请码，社区域名注册即可
            $user = \NjitOauth\Services\UserProvisioner::resolve(
                $accountId,
                $displayName,
                $email,
                (string) ($request->ip() ?: '0.0.0.0'),
                \NjitOauth\Services\HostPolicy::isCommunityHost($request->getHost())
            );
        } catch (\NjitOauth\Services\InvitationException $e) {
            return $this->fail('ForbiddenOperationException', $e->getMessage(), 403);
        } catch (\Throwable $e) {
            Log::error('njit-yggdrasil provision failed: ' . $e->getMessage());

            return $this->fail('InternalServerError', '同步皮肤站账号失败，请稍后再试', 500);
        }
        if (!$user) {
            return $this->fail('ForbiddenOperationException', '该社团账号尚未同步到皮肤站', 403);
        }
        if ((int) $user->permission === User::BANNED) {
            return $this->fail('ForbiddenOperationException', '该皮肤站账号已被禁用', 403);
        }

        $payload = $this->jsonBody($request);
        $clientToken = trim((string) (is_array($payload) ? ($payload['clientToken'] ?? '') : ''));
        if ($clientToken === '') {
            $clientToken = bin2hex(random_bytes(16));
        }
        $tier = \NjitOauth\Services\UserProvisioner::tierFor($accountId);
        try {
            $session = $this->buildSession($user, $accountId, $displayName, $clientToken, $tier);
        } catch (\Throwable $e) {
            Log::error('njit-yggdrasil issue token failed: ' . $e->getMessage());

            return $this->fail('InternalServerError', '签发皮肤站登录令牌失败，请稍后再试', 500);
        }

        return response()->json([
            'accessToken' => $session['accessToken'],
            'clientToken' => $session['clientToken'],
            'availableProfiles' => $session['availableProfiles'],
            'selectedProfile' => $session['selectedProfile'],
            'user' => ['id' => md5($accountId), 'properties' => []],
            'id' => $session['uuid'],
            'name' => $session['name'],
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * 标准 Yggdrasil authserver/authenticate：用官网账号密码校验后签发皮肤站会话。
     */
    public function authenticate(Request $request)
    {
        if (!class_exists(AccessToken::class) || !class_exists(Profile::class)) {
            return $this->fail('ForbiddenOperationException', '皮肤站 Yggdrasil 服务尚未就绪，请联系管理员', 503);
        }
        $data = $this->jsonBody($request);
        $username = is_string($data['username'] ?? null) ? trim($data['username']) : '';
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';
        if ($username === '' || $password === '') {
            return $this->fail('IllegalArgumentException', '缺少账号或密码', 400);
        }
        $clientToken = trim((string) ($data['clientToken'] ?? ''));
        if ($clientToken === '') {
            $clientToken = bin2hex(random_bytes(16));
        }
        $throttleKey = 'njit_official_pw_fail:' . sha1(strtolower($username) . '|' . (string) ($request->ip() ?: '0.0.0.0'));
        if ((int) Cache::get($throttleKey, 0) >= 10) {
            return $this->fail('ForbiddenOperationException', '尝试次数过多，请稍后再试', 429);
        }
        try {
            $cfg = $this->config();
        } catch (\Throwable $e) {
            return $this->fail('InternalServerError', '官网密码校验尚未配置完成', 503);
        }
        $secret = trim((string) ($cfg['official_password_secret'] ?? ''));
        if ($secret === '') {
            return $this->fail('InternalServerError', '官网密码校验尚未配置完成', 503);
        }
        $url = trim((string) ($cfg['official_verify_url'] ?? ''));
        if ($url === '') {
            $url = rtrim($cfg['base_url'], '/') . '/api/internal/yggdrasil-verify';
        }
        [$status, $body] = $this->postJson($url, ['username' => $username, 'password' => $password], [
            'X-NJIT-Password-Secret: ' . $secret,
        ]);
        if ($status === 403) {
            Cache::put($throttleKey, (int) Cache::get($throttleKey, 0) + 1, 300);
            $message = is_array($body) && !empty($body['errorMessage']) ? (string) $body['errorMessage'] : '账号或密码不正确';

            return $this->fail('ForbiddenOperationException', $message, 403);
        }
        if ($status !== 200 || !is_array($body) || empty($body['success']) || empty($body['account_id'])) {
            Log::warning('njit official password verify failed: status=' . $status);

            return $this->fail('ForbiddenOperationException', '官网密码校验服务暂不可用，请稍后再试', 503);
        }
        Cache::forget($throttleKey);
        $accountId = (string) $body['account_id'];
        $displayName = trim((string) ($body['displayName'] ?? ($body['profile']['name'] ?? '')));
        try {
            $user = \NjitOauth\Services\UserProvisioner::resolve(
                $accountId,
                $displayName,
                '',
                (string) ($request->ip() ?: '0.0.0.0'),
                \NjitOauth\Services\HostPolicy::isCommunityHost($request->getHost())
            );
        } catch (\NjitOauth\Services\InvitationException $e) {
            return $this->fail('ForbiddenOperationException', $e->getMessage(), 403);
        } catch (\Throwable $e) {
            Log::error('njit-yggdrasil password provision failed: ' . $e->getMessage());

            return $this->fail('InternalServerError', '同步皮肤站账号失败，请稍后再试', 500);
        }
        if (!$user) {
            return $this->fail('ForbiddenOperationException', '该社团账号尚未同步到皮肤站', 403);
        }
        if ((int) $user->permission === User::BANNED) {
            return $this->fail('ForbiddenOperationException', '该皮肤站账号已被禁用', 403);
        }
        $tier = \NjitOauth\Services\UserProvisioner::tierFor($accountId);
        try {
            $session = $this->buildSession($user, $accountId, $displayName, $clientToken, $tier);
        } catch (\Throwable $e) {
            Log::error('njit-yggdrasil issue token failed: ' . $e->getMessage());

            return $this->fail('InternalServerError', '签发皮肤站登录令牌失败，请稍后再试', 500);
        }
        $payload = [
            'accessToken' => $session['accessToken'],
            'clientToken' => $session['clientToken'],
            'availableProfiles' => $session['availableProfiles'],
            'selectedProfile' => $session['selectedProfile'],
        ];
        if (!empty($data['requestUser'])) {
            $payload['user'] = [
                'id' => \LittleSkin\YggdrasilConnect\Models\User::getUserUuid($user),
                'properties' => [],
            ];
        }

        return response()->json($payload)->header('Cache-Control', 'no-store');
    }

    /**
     * 确保皮肤站角色、UUID 与官方插件 JWT 访问令牌就绪。
     */
    private function buildSession(User $user, string $accountId, string $displayName, string $clientToken, string $tier = 'club'): array
    {
        [$player, $created] = $this->ensurePlayer($user, $displayName);
        if (!$player) {
            throw new \RuntimeException('创建皮肤站角色失败');
        }
        if ($created) {
            // 与 Blessing Skin 创建角色保持一致的钩子：OnPlayerAdded 写入 uuid 表
            app('events')->dispatch('player.added', [$player, $user]);
            // 社区身份不加入 MUA Union：社区层级角色不同步到 Union 档案
            if ((string) option('union_member_key') !== '' && $tier !== 'community') {
                event(new PlayerWasAdded($player));
            }
        }
        $profile = Profile::createFromPlayer($player);
        if (!$profile) {
            throw new \RuntimeException('profile not available');
        }
        $this->ensurePassportScopes();
        $accessToken = AccessToken::create($user);
        $accessToken = $accessToken->refresh($profile->uuid);
        Log::info('njit-oauth yggdrasil session issued: account=' . $accountId . ' uid=' . $user->uid . ' player=' . $player->name);

        return [
            'accessToken' => $accessToken->jwt,
            'clientToken' => $clientToken,
            'availableProfiles' => [['id' => $profile->uuid, 'name' => $player->name]],
            'selectedProfile' => ['id' => $profile->uuid, 'name' => $player->name],
            'uuid' => $profile->uuid,
            'name' => $player->name,
        ];
    }

    /**
     * Blessing Skin 在 AuthServiceProvider 启动时从缓存读取 OAuth scopes；
     * 若期间执行过 cache:clear，Passport 会报 invalid_scope，这里从 scopes 表自愈。
     */
    private function ensurePassportScopes(): void
    {
        try {
            $cached = Cache::get('scopes', []);
            if (is_array($cached)
                && isset($cached['Yggdrasil.PlayerProfiles.Select'])
                && isset($cached['Yggdrasil.Server.Join'])) {
                return;
            }
            $scopes = \App\Models\Scope::pluck('description', 'name')->toArray();
            Cache::forever('scopes', $scopes);
            \Laravel\Passport\Passport::tokensCan($scopes);
        } catch (\Throwable $e) {
            Log::warning('njit-yggdrasil scope cache refresh failed: ' . $e->getMessage());
        }
    }

    private function ensurePlayer(User $user, string $displayName): array
    {
        // 同一台机器上的并发首登用文件锁串行化，避免先查后插产生重复角色
        $lockPath = storage_path('framework' . DIRECTORY_SEPARATOR . 'njit-oauth-yggdrasil.lock');
        $handle = @fopen($lockPath, 'c');
        if ($handle) {
            @flock($handle, LOCK_EX);
        }
        try {
            $player = $this->playerOf((int) $user->uid);
            if ($player) {
                return [$player, false];
            }
            $name = $this->uniquePlayerName($displayName);
            DB::table('players')->insert([
                'uid' => (int) $user->uid,
                'tid_cape' => 0,
                'last_modified' => date('Y-m-d H:i:s'),
                'tid_skin' => -1,
                'name' => $name,
            ]);

            return [$this->playerOf((int) $user->uid), true];
        } finally {
            if ($handle) {
                @flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    private function playerOf(int $uid): ?Player
    {
        /** @var Player|null $player */
        $player = Player::where('uid', $uid)->orderBy('pid')->first();

        return $player;
    }

    private function uniquePlayerName(string $displayName): string
    {
        $base = preg_replace('/[^A-Za-z0-9_]/', '', $displayName);
        if (strlen($base) < 3) {
            $base = substr(($base === '' ? 'Player' : $base) . 'Player', 0, 16);
        }
        $base = substr($base, 0, 16);
        $candidate = $base;
        $i = 1;
        while (DB::table('players')->whereRaw('LOWER(name) = ?', [strtolower($candidate)])->exists()) {
            $i++;
            $suffix = (string) $i;
            $candidate = substr($base, 0, max(1, 16 - strlen($suffix))) . $suffix;
            if ($i > 9999) {
                $candidate = 'P' . substr(bin2hex(random_bytes(6)), 0, 15);
                break;
            }
        }

        return $candidate;
    }

    private function jsonBody(Request $request): array
    {
        $decoded = json_decode((string) $request->getContent(), true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $all = $request->all();

        return is_array($all) ? $all : [];
    }

    private function config(): array
    {
        $path = dirname(__DIR__, 2) . '/config.json';
        if (!is_file($path)) {
            throw new \RuntimeException('missing config');
        }
        $cfg = json_decode((string) file_get_contents($path), true);
        if (!is_array($cfg) || empty($cfg['base_url'])) {
            throw new \RuntimeException('invalid config');
        }

        return $cfg;
    }

    private function launcherClientId(array $cfg): string
    {
        $clientId = !empty($cfg['launcher_client_id']) ? (string) $cfg['launcher_client_id'] : 'njitmcl-launcher';

        return $clientId;
    }

    private function postJson(string $url, array $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => self::UA,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if (!is_string($raw)) {
            Log::warning('njit-yggdrasil internal http error: ' . $error);

            return [0, null];
        }
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : null];
    }

    private function getJson(string $url, string $bearer): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $bearer],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => self::UA,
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

    private function fail(string $error, string $message, int $status)
    {
        return response()->json(['error' => $error, 'errorMessage' => $message], $status)
            ->header('Cache-Control', 'no-store');
    }
}
