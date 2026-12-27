<?php

namespace NjitOauth\Middleware;

use Closure;
use Illuminate\Http\Request;
use NjitOauth\Services\HostPolicy;

/**
 * 全局前置隔离：社区皮肤站域名（skin-public）不暴露任何 MUA Union 入口/成员接口。
 */
class HostScopeGate
{
    public function handle(Request $request, Closure $next)
    {
        try {
            if (HostPolicy::isCommunityHost($request->getHost())) {
                $path = trim($request->path(), '/');
                foreach (['auth/union', 'union', 'api/union', 'admin/union'] as $prefix) {
                    if ($path === $prefix || strpos($path, $prefix . '/') === 0) {
                        if (strpos($path, 'api/') === 0 || $request->expectsJson()) {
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
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            // 辅助检查异常时不阻断正常请求
        }

        return $next($request);
    }
}
