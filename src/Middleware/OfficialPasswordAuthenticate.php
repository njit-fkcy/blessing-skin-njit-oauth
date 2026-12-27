<?php

namespace NjitOauth\Middleware;

use Closure;
use Illuminate\Http\Request;
use NjitOauth\Controllers\YggdrasilBridgeController;

/**
 * 接管皮肤站 Yggdrasil 密码登录，改为校验官网账号密码。
 */
class OfficialPasswordAuthenticate
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethod('POST') && trim($request->path(), '/') === 'api/yggdrasil/authserver/authenticate') {
            return app(YggdrasilBridgeController::class)->authenticate($request);
        }

        return $next($request);
    }
}
