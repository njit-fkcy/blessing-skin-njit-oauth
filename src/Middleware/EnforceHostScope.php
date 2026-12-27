<?php

namespace NjitOauth\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use NjitOauth\Services\HostPolicy;
use NjitOauth\Services\UserProvisioner;

/**
 * 两个皮肤站共用同一个 Blessing Skin 实例与 session：
 * 社区层级账号的浏览器会话/加密 Cookie 不能被重放到社团皮肤站域名使用。
 */
class EnforceHostScope
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $path = trim($request->path(), '/');
            if (HostPolicy::isCommunityHost($request->getHost())) {
                // 社区身份不加入 MUA Union：社区皮肤站域名不暴露 Union 绑定/成员接口
                foreach (['auth/union', 'union', 'api/union', 'admin/union'] as $prefix) {
                    if ($path === $prefix || strpos($path, $prefix . '/') === 0) {
                        if ($request->expectsJson() || strpos($path, 'api/') === 0) {
                            return response()->json([
                                'success' => false,
                                'error' => 'ForbiddenOperationException',
                                'message' => '社区身份不加入 MUA Union',
                            ], 403);
                        }

                        return response(\NjitOauth\Services\HostScopeDenied::page($path), 404)
                            ->header('Content-Type', 'text/html; charset=utf-8');
                    }
                }
            }
            if (!HostPolicy::isCommunityHost($request->getHost())) {
                $user = Auth::user();
                $uid = $user ? (int) $user->uid : 0;
                if ($uid > 0 && UserProvisioner::tierForUid($uid) === UserProvisioner::TIER_COMMUNITY) {
                    Auth::logout();
                    if ($request->hasSession()) {
                        $request->session()->invalidate();
                        $request->session()->regenerateToken();
                    }
                    if ($request->expectsJson() || strpos(trim($request->path(), '/'), 'api/') === 0) {
                        return response()->json([
                            'success' => false,
                            'error' => 'ForbiddenOperationException',
                            'message' => '该账号为社区身份，请前往社区皮肤站（skin-public.njit-fkcy.top）',
                        ], 403);
                    }

                    return redirect('/auth/login');
                }
            }
        } catch (\Throwable $e) {
            // 辅助检查异常时不阻断正常请求
        }

        return $next($request);
    }
}
