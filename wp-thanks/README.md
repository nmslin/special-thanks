# 特别鸣谢 (wp-thanks) — WordPress 插件

克制、编辑部风格的 WordPress 打赏与支持者致谢录插件，支持：

- **匿名 / 登录双模式署名**：访客可不登录直接打赏并填写自定义昵称（留空显示“匿名支持者”）；登录用户自动读取 WordPress 账号名，也可勾选此次匿名显示并自定义昵称。
- **实时致谢名录**：支付完成后自动出现在页面右侧的支持者列表中，展示支持人数、累计金额、最新/金额排序及分页。
- **双支付通道**：
  - 支付宝当面付（`alipay.trade.precreate` + `alipay.trade.query` + RSA2 验签）
  - 小豆支付（支持 **易支付/彩虹协议兼容模式 `mapi.php` + MD5** 与 **开放平台原生 v1 API `XD-Signature-v1` + RSA2**）
- **纵深防篡改安全保险库**：
  1. `wp-config.php` 常量锁定（最高安全等级，只读、不入库）
  2. 数据库存储采用 `AES-256-GCM`（回退 `AES-256-CBC + HMAC`）加密，密钥由 WordPress `AUTH_KEY / SECURE_AUTH_KEY / NONCE_SALT` 派生
  3. 每次下单与回调验签前校验 `HMAC-SHA256` 完整性封印，若数据库被篡改立即自动熔断收款
  4. 后台配置锁定开关 + 修改/解锁强制校验管理员登录密码
  5. 私钥与密钥永不回显明文（仅显示 SHA-256 短指纹），所有敏感变更写入独立审计日志表
- **零外链本地二维码渲染**：使用内置本地 QR 编码器在浏览器直接绘制 SVG 二维码，不依赖任何第三方二维码 API 或外部 CDN。

## 安装步骤

1. 在 WordPress 后台进入 **插件 → 安装插件 → 上传插件**，上传 `wp-thanks.zip` 并启用。
2. 启用后在左侧菜单进入 **特别鸣谢 → 页面与金额**，点击 **一键创建“支持我们”页面 (/support)**（或在任意页面插入简码 `[wp_sponsor_wall]`）。
3. 进入 **特别鸣谢 → 支付与安全保险库** 配置支付宝当面付和/或小豆支付。
4. 建议在配置完成后点击 **立即锁定支付配置**，或直接改用下方 `wp-config.php` 常量方式托管密钥。

## 推荐：wp-config.php 常量锁定（防拖库与防改库）

将以下内容放入站点根目录 `wp-config.php`（位于 `/* That's all, stop editing! */` 之前）：

```php
// 支付宝当面付
define('SL_ALIPAY_ENABLED', 1);
define('SL_ALIPAY_APP_ID', '你的应用AppID');
define('SL_ALIPAY_PRIVATE_KEY', '你的RSA2应用私钥');
define('SL_ALIPAY_PUBLIC_KEY', '支付宝RSA2公钥');

// 小豆支付（易支付兼容模式）
define('SL_XIAODOU_ENABLED', 1);
define('SL_XIAODOU_MODE', 'epay'); // 如使用开放平台原生v1，请改为 'openapi_v1'
define('SL_XIAODOU_GATEWAY_URL', 'https://你的小豆网关域名');
define('SL_XIAODOU_PID', '商户ID');
define('SL_XIAODOU_KEY', '商户密钥');
```

如果使用小豆支付开放平台原生 v1 API，使用以下常量：

```php
define('SL_XIAODOU_ENABLED', 1);
define('SL_XIAODOU_MODE', 'openapi_v1');
define('SL_XIAODOU_GATEWAY_URL', 'https://你的小豆开放平台BASE_URL');
define('SL_XIAODOU_APP_ID', '你的AppID');
define('SL_XIAODOU_KID', '你的KeyID');
define('SL_XIAODOU_MERCHANT_PRIVATE_KEY', '你的RSA2私钥');
define('SL_XIAODOU_PLATFORM_PUBLIC_KEY', '小豆平台RSA2公钥');
```

## 回调地址说明

- 支付宝当面付异步通知：`https://你的域名/wp-json/sponsor-ledger/v1/notify/alipay`
- 小豆支付异步通知：`https://你的域名/wp-json/sponsor-ledger/v1/notify/xiaodou`

注意：请确保 WordPress 固定链接（Permalinks）不是“朴素”模式，否则 REST API 路径将变为 `?rest_route=...`。
