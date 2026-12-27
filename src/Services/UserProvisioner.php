<?php

namespace NjitOauth\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 官网统一身份 → 方块次元皮肤站用户。
 *
 * - 社团身份（skin.njit-fkcy.top）：
 *   - 已有 club 映射：直接登录，并顺手同步/核销邀请码（失败不影响登录）；
 *   - 首次登录：必须在官网通过本校（南京工程学院）学生身份验证（存量账号由官网按 legacy_full 算已验证），
 *     官网发放邀请码，首次登录自动生成皮肤站账号并核销邀请码；
 *   - 没有资格/邀请码的账号不创建社团皮肤站用户。
 * - 社区身份（skin-public.njit-fkcy.top）：
 *   - 官网注册账号即可登录/建号，不要求学校验证与邀请码；
 *   - 映射表 tier 记为 community；若账号已有学生验证资格则记为 club；
 *   - 社区层级账号不能登录社团皮肤站，也不会同步到 MUA Union。
 */
class UserProvisioner
{
    public const TIER_CLUB = 'club';
    public const TIER_COMMUNITY = 'community';

    public static function resolve(
        string $accountId,
        string $displayName,
        string $email,
        string $ip,
        bool $communityHost = false
    ): User {
        self::ensureMappingTable();
        $row = DB::table('njit_oauth_users')->where('account_id', $accountId)->first();
        $user = $row ? User::where('uid', (int) $row->bs_uid)->first() : null;
        $tier = $row ? self::normalizeTier($row->tier ?? self::TIER_CLUB) : '';

        if ($user) {
            if ($communityHost) {
                // 社区身份站点：不要求学生验证；若后来已具备学生资格则自动升级为社团层级
                if ($tier !== self::TIER_CLUB) {
                    self::upgradeIfEligible($accountId, (int) $user->uid);
                }
                self::syncExisting($accountId, (int) $user->uid);

                return self::ensureAdmin($accountId, $user);
            }

            // 社团身份站点：社区层级账号只有在官网补齐学生验证后才能进入
            if ($tier !== self::TIER_CLUB) {
                $invitation = InvitationManager::fetchAccountCode($accountId);
                if ($invitation === null) {
                    throw new InvitationException('仅通过本校（南京工程学院）学生身份验证的社团成员可以登录方块次元皮肤站，请先到社团官网完成学生身份验证。');
                }
                self::setTier($accountId, self::TIER_CLUB);
                self::tryRedeem($accountId, (int) $user->uid);
            }
            self::syncExisting($accountId, (int) $user->uid);

            return self::ensureAdmin($accountId, $user);
        }

        if ($communityHost) {
            // 社区身份：官网注册即可创建皮肤站账号，不核销邀请码、不要求学生验证
            $eligible = self::isEligible($accountId);
            // 社区身份不按邮箱复用已有皮肤站账号，避免命中其他（含管理员/社团）账号
            $user = self::createUser($accountId, $displayName, $email, $ip, false);
            $finalTier = $eligible ? self::TIER_CLUB : self::TIER_COMMUNITY;
            DB::table('njit_oauth_users')->updateOrInsert(
                ['account_id' => $accountId],
                ['bs_uid' => (int) $user->uid, 'created_at' => time(), 'tier' => $finalTier]
            );
            if ($eligible) {
                self::tryRedeem($accountId, (int) $user->uid);
            }

            return self::ensureAdmin($accountId, $user);
        }

        // 社团身份首次登录：资格由官网学生验证结果决定；不合格账号不下发邀请码、不创建皮肤站用户
        $invitation = InvitationManager::fetchAccountCode($accountId);
        if ($invitation === null) {
            throw new InvitationException('仅通过本校（南京工程学院）学生身份验证的社团成员可以登录方块次元皮肤站，请先到社团官网完成学生身份验证。');
        }
        $usedBy = (int) ($invitation['used_by'] ?? 0);
        if ($usedBy > 0) {
            $boundUser = User::where('uid', $usedBy)->first();
            if ($boundUser) {
                self::mapAccount($accountId, (int) $boundUser->uid, self::TIER_CLUB);

                return self::ensureAdmin($accountId, $boundUser);
            }
            throw new InvitationException('该账号的邀请码已被使用，请联系社团管理员处理。');
        }

        $user = self::createUser($accountId, $displayName, $email, $ip);
        // 自动核销邀请码（原子更新的 WHERE used_by=0 保证并发下只有一次成功）
        if (!InvitationManager::redeem($accountId, (int) $user->uid)) {
            if ($user->wasRecentlyCreated) {
                try {
                    $user->delete();
                } catch (\Throwable $e) {
                }
            }
            throw new InvitationException('邀请码核销失败，请稍后重试或联系社团管理员。');
        }
        self::mapAccount($accountId, (int) $user->uid, self::TIER_CLUB);

        return self::ensureAdmin($accountId, $user);
    }

    /**
     * 账号当前在皮肤站映射表中的层级；未映射默认 club。
     */
    public static function tierFor(string $accountId): string
    {
        try {
            self::ensureMappingTable();
            $row = DB::table('njit_oauth_users')->where('account_id', $accountId)->first();

            return $row ? self::normalizeTier($row->tier ?? self::TIER_CLUB) : self::TIER_CLUB;
        } catch (\Throwable $e) {
            return self::TIER_CLUB;
        }
    }

    /**
     * 按皮肤站 uid 判断是否存在 community 层级映射（用于阻止社区账号跨域名复用会话/令牌）。
     */
    public static function tierForUid(int $uid): string
    {
        try {
            self::ensureMappingTable();
            $community = DB::table('njit_oauth_users')
                ->where('bs_uid', $uid)
                ->where('tier', self::TIER_COMMUNITY)
                ->exists();

            return $community ? self::TIER_COMMUNITY : self::TIER_CLUB;
        } catch (\Throwable $e) {
            return self::TIER_CLUB;
        }
    }

    private static function ensureMappingTable(): void
    {
        DB::statement('CREATE TABLE IF NOT EXISTS njit_oauth_users (account_id VARCHAR(64) PRIMARY KEY, bs_uid INTEGER NOT NULL, created_at INTEGER NOT NULL)');
        $columns = [];
        foreach (DB::select('PRAGMA table_info(njit_oauth_users)') as $column) {
            $columns[] = (string) $column->name;
        }
        if (!in_array('tier', $columns, true)) {
            DB::statement("ALTER TABLE njit_oauth_users ADD COLUMN tier VARCHAR(16) NOT NULL DEFAULT 'club'");
        }
    }

    private static function normalizeTier($tier): string
    {
        return strtolower(trim((string) $tier)) === self::TIER_COMMUNITY
            ? self::TIER_COMMUNITY
            : self::TIER_CLUB;
    }

    private static function setTier(string $accountId, string $tier): void
    {
        DB::table('njit_oauth_users')->where('account_id', $accountId)->update(['tier' => $tier]);
    }

    private static function mapAccount(string $accountId, int $bsUid, string $tier): void
    {
        DB::table('njit_oauth_users')->updateOrInsert(
            ['account_id' => $accountId],
            ['bs_uid' => $bsUid, 'created_at' => time(), 'tier' => $tier]
        );
    }

    private static function isEligible(string $accountId): bool
    {
        try {
            return InvitationManager::fetchAccountCode($accountId) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function tryRedeem(string $accountId, int $bsUid): void
    {
        try {
            InvitationManager::redeem($accountId, $bsUid);
        } catch (\Throwable $e) {
        }
    }

    private static function upgradeIfEligible(string $accountId, int $bsUid): bool
    {
        try {
            $invitation = InvitationManager::fetchAccountCode($accountId);
        } catch (\Throwable $e) {
            return false;
        }
        if ($invitation === null) {
            return false;
        }
        self::setTier($accountId, self::TIER_CLUB);
        self::tryRedeem($accountId, $bsUid);

        return true;
    }

    private static function createUser(string $accountId, string $displayName, string $email, string $ip, bool $reuseEmail = true): User
    {
        $validEmail = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && !User::where('email', $email)->exists();
        $user = null;
        if ($reuseEmail && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $user = User::where('email', $email)->first();
        }
        if (!$user) {
            $user = new User();
            $finalEmail = $validEmail ? $email : ($accountId . '@njit-oauth.local');
            if (User::where('email', $finalEmail)->exists()) {
                $finalEmail = $accountId . '+' . bin2hex(random_bytes(6)) . '@njit-oauth.local';
            }
            $nick = $displayName !== '' ? mb_substr($displayName, 0, 32) : ('njit_' . substr($accountId, 0, 8));
            $baseNick = $nick;
            $i = 1;
            while (User::where('nickname', $nick)->exists()) {
                $nick = mb_substr($baseNick, 0, 28) . '_' . $i;
                $i++;
            }
            $user->email = $finalEmail;
            $user->nickname = $nick;
            $user->score = (int) option('user_initial_score');
            $user->avatar = 0;
            $user->password = app('cipher')->hash(bin2hex(random_bytes(32)), config('secure.salt'));
            $user->ip = $ip !== '' ? $ip : '0.0.0.0';
            $user->permission = User::NORMAL;
            $user->register_at = now();
            $user->last_sign_at = now()->subDay();
            $user->verified = true;
            $user->save();
        }

        return $user;
    }

    private static function syncExisting(string $accountId, int $bsUid): void
    {
        try {
            InvitationManager::fetchAccountCode($accountId);
            InvitationManager::redeem($accountId, $bsUid);
        } catch (\Throwable $e) {
            // 已有账号登录不受邀请码同步失败影响
        }
    }

    private static function ensureAdmin(string $accountId, User $user): User
    {
        $cfg = self::config();
        $adminIds = $cfg['admin_account_ids'] ?? [];
        if (is_array($adminIds)
            && in_array($accountId, array_map('strval', $adminIds), true)
            && (int) $user->permission < User::ADMIN) {
            $user->permission = User::SUPER_ADMIN;
            $user->save();
        }

        return $user;
    }

    public static function config(): array
    {
        $path = dirname(__DIR__, 2) . '/config.json';
        $cfg = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($cfg) ? $cfg : [];
    }
}
