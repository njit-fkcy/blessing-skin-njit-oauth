<?php

namespace NjitOauth\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use NjitOauth\Controllers\OauthController;
use NjitOauth\Controllers\YggdrasilBridgeController;

class OauthServiceProvider extends ServiceProvider
{
    public function boot()
    {
        Route::middleware('web')->group(function () {
            Route::get('auth/njit', [OauthController::class, 'redirect']);
            Route::get('auth/njit/callback', [OauthController::class, 'callback']);
        });

        // 启动器 OAuth 令牌换发官方 Union 插件 Yggdrasil 会话（JSON 接口，不套 web 中间件）
        Route::middleware('api')->group(function () {
            Route::post('api/yggdrasil/njit/session', [YggdrasilBridgeController::class, 'session']);
        });

        // 其他启动器标准 Yggdrasil 密码登录：改为校验官网账号密码
        if (class_exists(\App\Services\Hook::class)) {
            \App\Services\Hook::pushMiddleware(\NjitOauth\Middleware\OfficialPasswordAuthenticate::class);
            \App\Services\Hook::pushMiddleware(\NjitOauth\Middleware\HostScopeGate::class);
        }

        // 社区层级账号的会话不能重放到社团皮肤站域名使用
        app('router')->pushMiddlewareToGroup('web', \NjitOauth\Middleware\EnforceHostScope::class);
    }
}
