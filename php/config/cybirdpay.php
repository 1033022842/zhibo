<?php
/**
 * CybirdPay（MatrixPay / CryptoPay「快速模式」）支付网关配置
 *
 * 文档：https://docs.matrixpay.io/
 * 商户后台：正式 https://pay.cybirdpay.com/#/login   测试 https://sandbox-admin.cybirdpay.com/
 * API 节点：正式 https://xapi.cybirdpay.com          测试 https://sandbox-api.cybirdpay.com
 *
 * .env（[CYBIRDPAY] 段，不要把密钥提交进仓库）：
 *   GATEWAY             = https://sandbox-api.cybirdpay.com
 *   KEY                 = 商户后台「API密钥」里的 key（请求头 key）
 *   SECRET              = 商户后台「API密钥」里的应用密钥（签名用，只在本机）
 *   PLATFORM_PUBLIC_KEY = 平台 RSA 公钥（验回调签名用，去掉 BEGIN/END 与换行）
 *   NOTIFY_URL          = https://本站域名/api/v1/recharge/notifyCybirdPay
 *   TOKEN_ID            = 4       ; 4 = TRON 主网 USDT（1=ETH 2=ETH-USDT 3=TRX 5=BNB 6=BSC-USDT）
 *   ORDER_PREFIX        = CYB
 *
 * 接入方式：快速模式（Fast Mode）——我方提交收款订单，网关分配收款地址，
 * 用户往该地址转账，到账后网关回调 notifyCybirdPay，我方验签入账。
 * 每个订单一个地址，所以渠道表里不存固定地址（address 留空，地址写在订单 pay_url 里）。
 */
return [
    // 网关根地址（不含 /sdk/... 路径）
    'gateway'            => rtrim((string) env('cybirdpay.gateway', 'https://sandbox-api.cybirdpay.com'), '/'),
    // 商户 key（请求头 key）
    'key'                => (string) env('cybirdpay.key', ''),
    // 应用密钥（MD5(secret + k=v&... + timestamp)，只存服务器 .env）
    'secret'             => (string) env('cybirdpay.secret', ''),
    // 平台 RSA 公钥：回调 sign 用平台私钥签，我方用公钥验，缺了它回调一律拒绝
    'platform_public_key' => preg_replace('/\s+/', '', (string) env('cybirdpay.platform_public_key', '')),
    // 回调地址（本站域名）
    'notify_url'         => (string) env('cybirdpay.notify_url', ''),
    // 币种：4 = TRON USDT
    'token_id'           => (int) env('cybirdpay.token_id', 4),
    // 订单号前缀：网关要求 outOrderNo 全商户唯一，多站共用 key 时靠前缀区分
    'order_prefix'       => (string) env('cybirdpay.order_prefix', 'CYB'),
    // 请求超时（秒）
    'timeout'            => 15,
    // 回调验签算法：rsa（默认，平台公钥）｜md5（个别沙箱环境用 secret 拼串）
    'callback_sign_mode' => (string) env('cybirdpay.callback_sign_mode', 'rsa'),
    // 订单有效期（分钟），与原生加密渠道一致的 2 小时
    'expire_minutes'     => 120,
];
