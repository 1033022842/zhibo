<?php
declare(strict_types=1);

namespace app\live\service;

use app\common\exception\BusinessException;
use app\common\web\ResultCode;
use GuzzleHttp\Client;
use think\facade\Log;

/**
 * CybirdPay（MatrixPay / CryptoPay 快速模式）对接 —— 仅代收
 *
 *  - 建单：POST {gateway}/sdk/api/v2/exchange/deposit
 *          请求头 key / sign / timestamp(ms)，body 为 JSON
 *  - 签名：md5(secret + 按 key 字典序拼接的 "k=v&k=v" + timestamp)，跳过空值与 sign
 *  - 回调：POST 我方 notify_url（JSON，字段见 verifyCallback），sign 用平台 RSA 公钥验
 *          我方回 {"code":0,"message":"success","data":null,"error":null} 表示处理成功
 *  - 地址：每个订单分配一个收款地址（响应 data.addresses），所以不入渠道表，
 *          由 RechargeService 写进订单 pay_url（addr:<地址>）供收款页与回调匹配
 */
final class CybirdPayService
{
    private array $cfg;

    /** 快速模式收款接口路径 */
    private const DEPOSIT_PATH = '/sdk/api/v2/exchange/deposit';

    public function __construct()
    {
        $this->cfg = (array) config('cybirdpay');
    }

    public function enabled(): bool
    {
        return (string) ($this->cfg['gateway'] ?? '') !== ''
            && (string) ($this->cfg['key'] ?? '') !== ''
            && (string) ($this->cfg['secret'] ?? '') !== '';
    }

    private function assertEnabled(): void
    {
        if (!$this->enabled()) {
            throw new BusinessException(
                ResultCode::SERVER_ERROR,
                'CybirdPay 商户参数未配置（.env [CYBIRDPAY] 段的 KEY / SECRET）'
            );
        }
    }

    /**
     * 签名：md5(secret + "k1=v1&k2=v2" + timestamp)
     *
     * 与文档一致：键名升序；跳过 sign；值为空（null / ''）的参数不参与拼串。
     */
    public static function sign(array $params, string $secret, string $timestamp): string
    {
        return md5($secret . self::dataString($params) . $timestamp);
    }

    /**
     * 拼串：键名升序、跳过 sign、空值不参与，得到 "k1=v1&k2=v2"
     *
     * 同时用于两处：md5 的 sign（拼 secret/timestamp）与 RSA 的 clientSign（只用拼串本身）。
     */
    public static function dataString(array $params): string
    {
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            if ((string) $k === 'sign') {
                continue;
            }
            if (is_array($v) || is_object($v)) {
                $v = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $v = (string) $v;
            if ($v === '') {
                continue;
            }
            $pairs[] = $k . '=' . $v;
        }
        return implode('&', $pairs);
    }

    /**
     * 创建收款订单，拿本单专属收款地址
     *
     * @param string $outOrderNo 本站订单号（网关要求全商户唯一）
     * @param int    $userId     本站用户 ID（回调用 openid 带回来）
     * @param string $quantity   收款数量（USDT，两位小数，如 3.99）
     * @return array{order_no:string,address:string,quantity:string,token_id:int,raw:array}
     */
    public function createDeposit(string $outOrderNo, int $userId, string $quantity, string $notifyUrl = ''): array
    {
        $this->assertEnabled();

        $params = [
            'outOrderNo' => $outOrderNo,
            'outUserId'  => (string) $userId,
            'tokenId'    => (int) ($this->cfg['token_id'] ?? 4),
            'quantity'   => (float) $quantity,
        ];
        $notify = $notifyUrl !== '' ? $notifyUrl : (string) ($this->cfg['notify_url'] ?? '');
        if ($notify !== '') {
            $params['notifyUrl'] = $notify;
        }

        $timestamp = (string) (int) round(microtime(true) * 1000);
        $sign      = self::sign($params, (string) $this->cfg['secret'], $timestamp);
        $url       = rtrim((string) $this->cfg['gateway'], '/') . self::DEPOSIT_PATH;

        // 文档[推荐]的 clientSign：对同一份拼串做 RSA(SHA256withRSA) 签名，
        // 平台用商户后台登记的「商户RSA公钥」验签 —— 配了私钥就带上，验签通过后请求更可信
        $headers = [
            'key'          => (string) $this->cfg['key'],
            'sign'         => $sign,
            'timestamp'    => $timestamp,
            'Content-Type' => 'application/json',
        ];
        try {
            if (!empty($this->cfg['client_sign'])) {
                $headers['clientSign'] = $this->signRsa(self::dataString($params));
            }
        } catch (\Throwable $e) {
            Log::warning('[cybirdpay] clientSign 未生成（不影响 md5 主签名）：' . $e->getMessage());
        }

        $client = new Client(['timeout' => (int) ($this->cfg['timeout'] ?? 15), 'http_errors' => false]);
        try {
            $resp = $client->post($url, [
                'headers' => $headers,
                'json'    => $params,
            ]);
        } catch (\Throwable $e) {
            Log::error('[cybirdpay] 建单请求异常：' . $e->getMessage() . ' order=' . $outOrderNo);
            throw new BusinessException(ResultCode::SERVER_ERROR, '支付通道暂时不可用，请稍后再试');
        }

        $body = (string) $resp->getBody();
        $json = json_decode($body, true);
        if (!is_array($json)) {
            Log::error('[cybirdpay] 建单响应非 JSON：' . mb_substr($body, 0, 500));
            throw new BusinessException(ResultCode::SERVER_ERROR, '支付通道返回异常，请联系客服');
        }

        $code = (int) ($json['code'] ?? 0);
        if ($code !== 1) {
            Log::warning(sprintf(
                '[cybirdpay] 建单失败 order=%s code=%s msg=%s body=%s',
                $outOrderNo,
                (string) ($json['code'] ?? ''),
                (string) ($json['msg'] ?? ''),
                mb_substr($body, 0, 500)
            ));
            throw new BusinessException(
                ResultCode::SERVER_ERROR,
                '支付通道下单失败：' . ((string) ($json['msg'] ?? '') ?: '未知错误')
            );
        }

        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $addr = (string) ($data['addresses'] ?? '');
        if ($addr === '') {
            Log::error('[cybirdpay] 建单成功但没有收款地址：' . mb_substr($body, 0, 500));
            throw new BusinessException(ResultCode::SERVER_ERROR, '支付通道未返回收款地址，请联系客服');
        }

        return [
            'order_no' => (string) ($data['orderNo'] ?? ''),
            'address'  => $addr,
            'quantity' => (string) ($data['quantity'] ?? $quantity),
            'token_id' => (int) ($data['tokenId'] ?? ($this->cfg['token_id'] ?? 4)),
            'raw'      => $json,
        ];
    }

    /**
     * 校验回调签名
     *
     * 回调 sign 是平台私钥签的，拼串规则与请求签名相同（去掉 sign，键名升序，k=v&...），
     * 只是不再拼 secret 与 timestamp —— secret 只有我方知道，平台不需要它来签名。
     *
     * @return array 验签通过的原始参数
     */
    public function verifyCallback(array $post): array
    {
        $sign = (string) ($post['sign'] ?? '');
        if ($sign === '') {
            throw new \RuntimeException('回调缺少 sign');
        }

        ksort($post);
        $plain = self::dataString($post);

        if ((string) ($this->cfg['callback_sign_mode'] ?? 'rsa') === 'md5') {
            $expect = md5($plain . (string) $this->cfg['secret']);
            if (!hash_equals($expect, $sign)) {
                throw new \RuntimeException('md5 验签失败');
            }
            return $post;
        }

        $pub = (string) ($this->cfg['platform_public_key'] ?? '');
        if ($pub === '') {
            // 没配平台公钥就等于无法证明回调来源，宁可让网关重试也不要凭空入账
            throw new \RuntimeException('未配置平台公钥（.env [CYBIRDPAY] PLATFORM_PUBLIC_KEY）');
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($pub, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException('平台公钥格式错误');
        }
        $raw = base64_decode($sign, true);
        if ($raw === false) {
            throw new \RuntimeException('回调 sign 不是合法 base64');
        }
        // 平台文档示例签名为 2048 位 RSA，兼容签串原样/去空白两种口径
        $ok = openssl_verify($plain, $raw, $key, OPENSSL_ALGO_SHA256) === 1
            || openssl_verify($plain, $raw, $key, OPENSSL_ALGO_SHA1) === 1;
        if (!$ok) {
            throw new \RuntimeException('RSA 验签失败');
        }
        return $post;
    }

    /** 从订单 pay_url 里取回顾款地址（存的是 addr:<地址>） */
    public static function addressOf(string $payUrl): string
    {
        return str_starts_with($payUrl, 'addr:') ? substr($payUrl, 5) : '';
    }

    /** 我方（商户）RSA 私钥：后台登记的「商户RSA公钥」与它配对 */
    public function merchantPrivateKey(): \OpenSSLAsymmetricKey
    {
        $file = (string) ($this->cfg['merchant_private_key_file'] ?? '');
        if ($file === '' || !is_file($file)) {
            throw new \RuntimeException('未配置商户私钥文件（.env [CYBIRDPAY] MERCHANT_PRIVATE_KEY_FILE）');
        }
        $key = openssl_pkey_get_private((string) file_get_contents($file));
        if ($key === false) {
            throw new \RuntimeException('商户私钥格式错误');
        }
        return $key;
    }

    /** 用商户私钥做 SHA256 签名，返回 base64（代付等需要商户签名的接口用） */
    public function signRsa(string $plain): string
    {
        $sig = '';
        if (!openssl_sign($plain, $sig, $this->merchantPrivateKey(), OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('商户签名失败');
        }
        return base64_encode($sig);
    }

    /**
     * 代付/提现回调验签 —— 用平台的「提现风控 RSA 公钥」，规则同收款回调
     */
    public function verifyWithdrawCallback(array $post): array
    {
        $sign = (string) ($post['sign'] ?? '');
        if ($sign === '') {
            throw new \RuntimeException('提现回调缺少 sign');
        }
        $pub = (string) ($this->cfg['withdraw_public_key'] ?? '');
        if ($pub === '') {
            throw new \RuntimeException('未配置平台提现风控公钥（.env [CYBIRDPAY] WITHDRAW_PUBLIC_KEY）');
        }
        $plain = self::dataString($post);
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($pub, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException('提现风控公钥格式错误');
        }
        $raw = base64_decode($sign, true);
        if ($raw === false) {
            throw new \RuntimeException('提现回调 sign 不是合法 base64');
        }
        $ok = openssl_verify($plain, $raw, $key, OPENSSL_ALGO_SHA256) === 1
            || openssl_verify($plain, $raw, $key, OPENSSL_ALGO_SHA1) === 1;
        if (!$ok) {
            throw new \RuntimeException('提现回调 RSA 验签失败');
        }
        return $post;
    }
}
