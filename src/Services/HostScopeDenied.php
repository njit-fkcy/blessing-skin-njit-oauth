<?php

namespace NjitOauth\Services;

/**
 * 社区皮肤站域名下被拦截的页面返回带原因的 404 页面。
 */
class HostScopeDenied
{
    public static function page(string $path = ''): string
    {
        $isAuth = strpos(trim($path, '/'), 'auth/union') === 0;
        $reason = $isAuth
            ? '社区身份不加入 MUA Union，社区皮肤站不支持 MUA 联合认证登录。'
            : '社区身份不加入 MUA Union，社区皮肤站不提供 Union 联合认证、角色绑定或成员接口。';

        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>404 · 社区身份不加入 MUA Union</title>'
            . '<style>'
            . 'body{margin:0;background:#f4f6fb;color:#1f2937;font:15px/1.8 -apple-system,"PingFang SC","Microsoft YaHei",sans-serif}'
            . '.wrap{max-width:560px;margin:12vh auto 0;padding:0 20px}'
            . '.card{background:#fff;border:1px solid #e3e6ea;border-radius:10px;padding:28px 30px;box-shadow:0 4px 18px rgba(15,23,42,.05)}'
            . '.code{font-size:12px;letter-spacing:2px;color:#6b7280;margin:0 0 8px}'
            . 'h1{font-size:22px;margin:0 0 12px;font-weight:600}'
            . 'p{margin:0 0 10px;color:#4b5563}'
            . '.reason{color:#b45309;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:10px 12px;margin:14px 0}'
            . '.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:20px}'
            . 'a{display:inline-block;padding:9px 16px;border-radius:6px;text-decoration:none;font-size:14px}'
            . '.primary{background:#1e6b4f;color:#fff}.secondary{border:1px solid #d1d5db;color:#374151}'
            . '</style></head><body><div class="wrap"><div class="card">'
            . '<p class="code">404 · NOT FOUND</p>'
            . '<h1>该入口在社区皮肤站不可用</h1>'
            . '<p>当前访问的是社区身份皮肤站（skin-public.njit-fkcy.top）。</p>'
            . '<p class="reason">原因：' . $reason . '</p>'
            . '<p>社团身份（通过本校学生身份验证的社团成员）请前往社团皮肤站使用 Union 相关功能；社区身份请使用官网社区身份接口进服。</p>'
            . '<div class="actions">'
            . '<a class="primary" href="https://skin.njit-fkcy.top/">前往社团皮肤站 ↗</a>'
            . '<a class="secondary" href="https://skin-public.njit-fkcy.top/">返回社区皮肤站</a>'
            . '</div></div></div></body></html>';
    }
}
