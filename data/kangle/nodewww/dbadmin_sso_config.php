<?php
/**
 * phpMyAdmin 单点登录（SSO）共享密钥配置
 * --------------------------------------------------------------------------
 * 该文件位于 dbadmin 的 doc_root（nodewww/dbadmin）之外，不会被 Web 直接访问。
 * 同时被以下两处包含：
 *   1) easypanel vhost 面板 dbadmin() 处理器（签发令牌 + 授权 SSO 账号）
 *   2) phpMyAdmin 的 SignonScript（校验令牌、返回 SSO 账号凭据）
 * 注意：SSO 账号密码与 HMAC 密钥仅存于服务端，绝不下发到浏览器 / 令牌中。
 *
 * NP-02：PMA_SSO_SECRET 不得使用仓库内置值——公开仓库中的固定密钥意味着
 * 所有实例共用同一签名/派生密钥，任何人可伪造令牌。占位值会在容器启动时
 * 由 entrypoint 检测并替换为随机 64 位十六进制（本文件位于 bind mount，
 * 替换后宿主持久化，重启不再变更）。占位符与历史公开值都会被强制轮换。
 */

/* 旧共享 SSO 账号（已废弃）：NP-03 起每库使用 pma_sso_db_user() 派生的独立
 * 账号，本账号仅作为「回收历史授权」的目标保留，不再用于登录。 */
define('PMA_SSO_USER', 'easypanel_pma');

/* 旧共享账号密码（已废弃，不再下发；历史公开值视为已泄露，授权回收后无效） */
define('PMA_SSO_PASS', '6d904f05a873e0feea4ae7e89b8b2c4c');

/* 令牌签名与每库账号密码派生密钥（HMAC-SHA256）；占位符由 entrypoint 启动时替换 */
define('PMA_SSO_SECRET', '__PMA_SSO_SECRET_GENERATE_ON_BOOT__');

/* 令牌有效期（秒） */
define('PMA_SSO_TOKEN_TTL', 120);
