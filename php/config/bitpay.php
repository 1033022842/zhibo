<?php
declare(strict_types=1);

/**
 * BitPay（169 借记/信用卡收银台）网关配置
 *
 * .env 示例（[BITPAY] 段）：
 *   GATEWAY = https://www.uspayss.com
 *   APP_ID = 商户应用编号（appId）
 *   WALLET_ID = 已开通卡收银台的美元代收钱包编号（walletId）
 *   SIGN_KEY = 签名密钥（signKey，MD5 拼在待签串最后）
 *   NOTIFY_URL = https://域名/api/v1/recharge/notifyBitPay
 *   RETURN_URL = https://域名/ai/CryptoPay.html?pay=ok
 *   RETURN_URL_VIP = https://域名/ai/Subscriptions.html?pay=ok
 *   ORDER_PREFIX = BTP
 *   DESCRIBE = 收银台商品描述（默认 AI companion coins）
 *
 * 签名：所有非空参数按参数名（不区分大小写）升序拼成 k1=v1&k2=v2&，
 *       末尾直接拼 key={signKey}，取 MD5 小写；结果放请求头 sign。
 */
return [
    'gateway'        => rtrim((string) env('bitpay.gateway', 'https://www.uspayss.com'), '/'),
    'app_id'         => (string) env('bitpay.app_id', ''),
    'wallet_id'      => (string) env('bitpay.wallet_id', ''),
    'sign_key'       => (string) env('bitpay.sign_key', ''),
    'notify_url'     => (string) env('bitpay.notify_url', ''),
    'return_url'     => (string) env('bitpay.return_url', ''),
    'return_url_vip' => (string) env('bitpay.return_url_vip', ''),
    // 卡收银台固定美元计价
    'currency'       => 'USD',
    // 169 = 卡收银台（借记/信用卡）
    'channel_id'     => (string) env('bitpay.channel_id', '169'),
    'order_prefix'   => (string) env('bitpay.order_prefix', 'BTP'),
    'describe'       => (string) env('bitpay.describe', 'AI companion coins'),
    'timeout'        => 20,
];
