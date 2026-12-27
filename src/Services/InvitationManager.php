<?php

namespace NjitOauth\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 方块次元皮肤站邀请码同步与核销。
 *
 * 资格与备注由官网内部接口提供（GET /api/internal/skin-invitations，共享密钥）：
 * - 只有通过本校学生身份验证的账号才下发邀请码；当前已有的存量账号全部算已通过验证；
 * - 每个合格账号绑定一条邀请码（invitation_codes.account_id），备注 description 来自官网
 *   个人中心「信息模板」，信息模板更新后再次同步会同步更新备注；
 * - 已有皮肤站用户的账号同步时直接核销；新账号首次 OAuth 登录时自动核销。
 */
class InvitationManager
{
    public static function ensureTable(): void
    {
        DB::statement('CREATE TABLE IF NOT EXISTS invitation_codes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code VARCHAR(255) NOT NULL,
            generated_at DATETIME NOT NULL,
            used_by INTEGER NOT NULL DEFAULT 0,
            used_at DATETIME NULL,
            description VARCHAR(255) NULL,
            account_id VARCHAR(64) NULL
        )');
        $columns = [];
        foreach (DB::select('PRAGMA table_info(invitation_codes)') as $column) {
            $columns[] = (string) $column->name;
        }
        if (!in_array('description', $columns, true)) {
            DB::statement('ALTER TABLE invitation_codes ADD COLUMN description VARCHAR(255) NULL');
        }
        if (!in_array('account_id', $columns, true)) {
            DB::statement('ALTER TABLE invitation_codes ADD COLUMN account_id VARCHAR(64) NULL');
        }
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS invitation_codes_account_unique ON invitation_codes(account_id)');
    }

    private static function config(): array
    {
        $path = dirname(__DIR__, 2) . '/config.json';
        $cfg = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($cfg)) {
            $cfg = [];
        }
        $cfg['base_url'] = rtrim((string) ($cfg['base_url'] ?? 'https://www.njit-fkcy.top'), '/');
        $cfg['invite_secret'] = (string) ($cfg['invite_secret'] ?? '');

        return $cfg;
    }

    public static function secret(): string
    {
        return (string) self::config()['invite_secret'];
    }

    private static function fetchRemote(?string $accountId = null): ?array
    {
        $cfg = self::config();
        if ($cfg['invite_secret'] === '') {
            Log::warning('njit invitations: invite_secret not configured');

            return null;
        }
        $url = $cfg['base_url'] . '/api/internal/skin-invitations';
        if ($accountId !== null && $accountId !== '') {
            $url .= '?account_id=' . rawurlencode($accountId);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'X-NJIT-Invite-Secret: ' . $cfg['invite_secret'],
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'njit-skin-invitations/1.0',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || $status !== 200) {
            Log::warning('njit invitations fetch failed: HTTP ' . $status);

            return null;
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || empty($decoded['success']) || !isset($decoded['items']) || !is_array($decoded['items'])) {
            return null;
        }

        return $decoded['items'];
    }

    /**
     * 同步邀请码：为合格账号生成/更新邀请码与备注；已有皮肤站用户的邀请码标记为已使用。
     */
    public static function syncAll(?string $onlyAccount = null): array
    {
        self::ensureTable();
        $items = self::fetchRemote($onlyAccount);
        if ($items === null) {
            throw new \RuntimeException('官网邀请码接口不可用');
        }
        $mapping = [];
        foreach (DB::table('njit_oauth_users')->get(['account_id', 'bs_uid']) as $row) {
            $mapping[(string) $row->account_id] = (int) $row->bs_uid;
        }
        $now = date('Y-m-d H:i:s');
        $created = 0;
        $updated = 0;
        $redeemed = 0;
        $total = 0;
        foreach ($items as $item) {
            $accountId = trim((string) ($item['accountId'] ?? ''));
            if ($accountId === '') {
                continue;
            }
            $remark = (string) ($item['remark'] ?? '');
            $total++;
            $row = DB::table('invitation_codes')->where('account_id', $accountId)->first();
            if (!$row) {
                try {
                    DB::table('invitation_codes')->insert([
                        'code' => bin2hex(random_bytes(16)),
                        'generated_at' => $now,
                        'used_by' => 0,
                        'used_at' => null,
                        'description' => $remark,
                        'account_id' => $accountId,
                    ]);
                    $created++;
                } catch (\Throwable $e) {
                    // 并发同步可能已插入同一账号的邀请码
                }
                $row = DB::table('invitation_codes')->where('account_id', $accountId)->first();
            } elseif ((string) $row->description !== $remark) {
                DB::table('invitation_codes')->where('id', $row->id)->update(['description' => $remark]);
                $updated++;
                $row->description = $remark;
            }
            if (!$row) {
                continue;
            }
            $bsUid = (int) ($mapping[$accountId] ?? 0);
            if ($bsUid > 0 && (int) $row->used_by === 0) {
                $affected = DB::table('invitation_codes')->where('id', $row->id)->where('used_by', 0)
                    ->update(['used_by' => $bsUid, 'used_at' => $now]);
                if ($affected === 1) {
                    $redeemed++;
                }
            }
        }

        return ['synced' => $total, 'created' => $created, 'updated' => $updated, 'redeemed' => $redeemed];
    }

    /**
     * 获取单个账号的邀请码（不存在时从官网同步创建并更新备注）；账号不合格返回 null。
     */
    public static function fetchAccountCode(string $accountId): ?array
    {
        self::ensureTable();
        $items = self::fetchRemote($accountId);
        if ($items === null) {
            throw new \RuntimeException('官网邀请码接口暂不可用，请稍后再试');
        }
        $found = null;
        foreach ($items as $item) {
            if ((string) ($item['accountId'] ?? '') === $accountId) {
                $found = $item;
                break;
            }
        }
        if ($found === null) {
            return null;
        }
        $remark = (string) ($found['remark'] ?? '');
        $now = date('Y-m-d H:i:s');
        $row = DB::table('invitation_codes')->where('account_id', $accountId)->first();
        if (!$row) {
            try {
                DB::table('invitation_codes')->insert([
                    'code' => bin2hex(random_bytes(16)),
                    'generated_at' => $now,
                    'used_by' => 0,
                    'used_at' => null,
                    'description' => $remark,
                    'account_id' => $accountId,
                ]);
            } catch (\Throwable $e) {
                // 并发插入时忽略，下面重新查询
            }
        } elseif ((string) $row->description !== $remark) {
            DB::table('invitation_codes')->where('id', $row->id)->update(['description' => $remark]);
        }
        $fresh = DB::table('invitation_codes')->where('account_id', $accountId)->first();

        return $fresh ? (array) $fresh : null;
    }

    /**
     * 核销邀请码：已由该皮肤站用户使用或刚核销成功返回 true；被其他用户占用返回 false。
     */
    public static function redeem(string $accountId, int $bsUid): bool
    {
        self::ensureTable();
        $row = DB::table('invitation_codes')->where('account_id', $accountId)->first();
        if (!$row) {
            return false;
        }
        if ((int) $row->used_by === $bsUid) {
            return true;
        }
        if ((int) $row->used_by !== 0) {
            return false;
        }
        $affected = DB::table('invitation_codes')->where('id', $row->id)->where('used_by', 0)
            ->update(['used_by' => $bsUid, 'used_at' => date('Y-m-d H:i:s')]);

        return $affected === 1;
    }
}
