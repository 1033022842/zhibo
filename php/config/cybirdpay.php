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
 *   WITHDRAW_PUBLIC_KEY = 平台提现风控 RSA 公钥（代付/提现回调验签，去掉 BEGIN/END 与换行）
 *   MERCHANT_PRIVATE_KEY_FILE = 我方 RSA 私钥文件（后台「商户RSA公钥」对应，代付请求签名用）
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
    // 平台提现风控 RSA 公钥：代付/提现状态回调用，代收流程不用它
    'withdraw_public_key' => preg_replace('/\s+/', '', (string) env('cybirdpay.withdraw_public_key', '')),
    // 我方（商户）RSA 私钥文件：商户后台登记的「商户RSA公钥」与之配对，
    // 代付等需要商户签名的接口用它签，文件权限 600，不进 web 目录
    'merchant_private_key_file' => (string) env('cybirdpay.merchant_private_key_file', ''),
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
    // 是否在请求头里带 clientSign（RSA 签名，平台用「商户RSA公钥」验）。
    // 后台没登记商户公钥时必须关掉，否则平台直接回 "Signature Error."。
    'client_sign'        => (string) env('cybirdpay.client_sign', '0') === '1',
    // 订单有效期（分钟），与原生加密渠道一致的 2 小时
    'expire_minutes'     => 120,
];
