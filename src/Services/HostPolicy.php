<?php

namespace NjitOauth\Services;

/**
 * 按访问域名区分皮肤站身份层级：
 * - 社团身份：skin.njit-fkcy.top（学生验证 / MUA Union 成员站 NJITMC）
 * - 社区身份：skin-public.njit-fkcy.top（官网注册即可，不加入 Union）
 */
class HostPolicy
{
    public static function isCommunityHost(?string $host): bool
    {
        $host = strtolower(trim((string) $host));
        if ($host === '') {
            return false;
        }

        return in_array($host, self::communityHosts(), true);
    }

    public static function communityHosts(): array
    {
        $cfg = UserProvisioner::config();
        $configured = $cfg['community_hosts'] ?? null;
        $hosts = is_array($configured) && $configured !== []
            ? $configured
            : ['skin-public.njit-fkcy.top'];
        $normalized = [];
        foreach ($hosts as $host) {
            $host = strtolower(trim((string) $host));
            if ($host !== '' && !in_array($host, $normalized, true)) {
                $normalized[] = $host;
            }
        }

        return $normalized;
    }
}
