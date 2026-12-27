# blessing-skin-njit-oauth（njit-oauth）

方块次元皮肤站（Blessing Skin Server 6.x）插件：使用方块次元社团统一身份 OAuth 2.0 登录皮肤站（`version 1.0.1`，命名空间 `NjitOauth`）。

## 功能

- 皮肤站新增 `/auth/njit` 统一身份 OAuth 登录入口与回调处理（`OauthController`）；
- 与官网 Yggdrasil 身份桥接（`YggdrasilBridgeController`）：统一身份换取皮肤站角色会话、角色 UUID 回填与同步；
- 仅允许配置的宿主范围（`HostPolicy`、`HostScopeGate`、`EnforceHostScope`），超范围时拒绝；
- 官网账号密码登录中间件（`OfficialPasswordAuthenticate`）：皮肤站密码校验改为调用官网内部校验接口，皮肤站不保存密码；
- 邀请码校验与用户自动建号（`InvitationManager`、`UserProvisioner`）。

## 目录

- `package.json`：插件清单（`name=njit-oauth`、`version=1.0.1`，要求 `blessing-skin-server ^6.0.0`）
- `src/Providers/OauthServiceProvider.php`：服务注册
- `src/Controllers/OauthController.php`、`YggdrasilBridgeController.php`：OAuth 登录/回调与 Yggdrasil 桥接
- `src/Middleware/{EnforceHostScope,HostScopeGate,OfficialPasswordAuthenticate}.php`：宿主范围与密码认证中间件
- `src/Services/{HostPolicy,HostScopeDenied,InvitationException,InvitationManager,UserProvisioner}.php`：策略、邀请码与用户创建

## 安装

把本目录放到皮肤站 `plugins/njit-oauth/`，在后台插件页启用；OAuth 客户端凭据与内部接口密钥在运行环境的配置文件中（只存服务器，**不入库**）。

## 变更留痕

所有改动同步更新本仓库、`njit-fkcy/njitmc-changelog` 的 `changes/YYYY-MM-DD.md` 与 `njit-fkcy/njitmc-website` 的 `docs/`。
