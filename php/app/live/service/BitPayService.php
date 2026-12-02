<?php
declare(strict_types=1);

namespace app\live\service;

use app\common\exception\BusinessException;
use app\common\web\ResultCode;
use GuzzleHttp\Client;
use think\facade\Log;

/**
 * BitPay 卡收银台（169 渠道）
 *
 * 建单 POST /pay/checkout/v1/create → data.checkoutUrl（付款人跳过去填卡号/3DS，
 * 卡信息不进商户系统）；查单 POST /pay/checkout/v1/query；异步通知推 notifyUrl。
 *
 * 金额：网关只收「正整数美分」字符串（"2000" = USD 20.00），订单里存的是美元，
 *       调用前统一 ×100 取整。
 * 签名：非空参数按参数名不区分大小写升序拼 k=v&，末尾拼 key={signKey}，MD5 小写，
 *       放请求头 sign（回调也是同一规则、同一个头）。
 */
final class BitPayService
{
    private array $cfg;

    public function __construct()
    {
        $this->cfg = (array) config('bitpay');
    }

    public function enabled(): bool
    {
        return (string) ($this->cfg['gateway'] ?? '') !== ''
            && (string) ($this->cfg['app_id'] ?? '') !== ''
            && (string) ($this->cfg['wallet_id'] ?? '') !== ''
            && (string) ($this->cfg['sign_key'] ?? '') !== '';
    }

    /** 美元金额（如 15.00）→ 正整数美分字符串（"1500"） */
    public static function cents(float $usd): string
    {
        return (string) max(0, (int) round($usd * 100));
    }

    /**
     * 待签串 + MD5
     *
     * 对应文档 4.2：过滤空值 → 按参数名 ASCII 升序（不区分大小写）→ k1=v1&k2=v2&
     * → 末尾直接拼 key={signKey}（注意是 "key=" 字面量，不是参数 key）→ md5 小写。
     */
    public static function sign(array $params, string $signKey): string
    {
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (!is_scalar($value)) {
                continue;
            }
            $parts[] = $key . '=' . (string) $value . '&';
        }
        usort($parts, static fn(string $a, string $b): int => strcasecmp($a, $b));
        return md5(implode('', $parts) . 'key=' . $signKey);
    }

    /**
     * 建卡收银台会话，返回 ['pay_url' => checkoutUrl, 'gateway_id' => merchantOrderId, 'expires_at' => ...]
     */
    public function createCheckout(string $orderNo, string $amountCents, string $describe, string $notifyUrl, string $returnUrl): array
    {
        if (!$this->enabled()) {
            throw new BusinessException(ResultCode::SERVER_ERROR, 'This payment method is not available yet.');
        }
        $describe = trim($describe);
        if ($describe === '') {
            $describe = (string) ($this->cfg['describe'] ?? 'AI companion coins');
        }
        $describe = mb_substr($describe, 0, 300);
        $amountCents = trim($amountCents);
        if (!preg_match('/^[1-9][0-9]{0,16}$/D', $amountCents)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid payment amount.');
        }

        $body = [
            'appId'           => (string) $this->cfg['app_id'],
            'walletId'        => (string) $this->cfg['wallet_id'],
            'merchantOrderId' => $orderNo,
            'amount'          => $amountCents,
            'describe'        => $describe,
            'timestamp'       => (string) (int) floor(microtime(true) * 1000),
            'requestSeq'      => self::requestSeq($orderNo, 'c'),
        ];
        if ($notifyUrl !== '') {
            $body['notifyUrl'] = $notifyUrl;
        }
        if ($returnUrl !== '') {
            $body['returnUrl'] = $returnUrl;
        }

        $data = $this->request('/pay/checkout/v1/create', $body);
        $url  = (string) ($data['checkoutUrl'] ?? '');
        $urlOk = filter_var($url, FILTER_VALIDATE_URL)
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
        if ((string) ($data['merchantOrderId'] ?? '') !== $orderNo || !$urlOk) {
            throw new BusinessException(ResultCode::SERVER_ERROR, 'Unable to open payment checkout.', 200,
                new \RuntimeException('bad checkout: ' . mb_substr(json_encode($data, JSON_UNESCAPED_SLASHES) ?: '', 0, 200)));
        }

        return [
            'pay_url'    => $url,
            'gateway_id' => (string) ($data['orderId'] ?? $orderNo),
            'expires_at' => (int) ($data['expiresAt'] ?? 0),
            'status'     => (string) ($data['status'] ?? ''),
        ];
    }

    /** 查单：返回网关 data（status / orderStatus / orderId / expiresAt） */
    public function query(string $orderNo): array
    {
        $data = $this->request('/pay/checkout/v1/query', [
            'appId'           => (string) $this->cfg['app_id'],
            'walletId'        => (string) $this->cfg['wallet_id'],
            'merchantOrderId' => $orderNo,
            'timestamp'       => (string) (int) floor(microtime(true) * 1000),
            'requestSeq'      => self::requestSeq($orderNo, 'q'),
        ]);
        // 查单应答只回 status/expiresAt/orderId/orderStatus，不回 merchantOrderId，
        // 所以这里不校验订单号（调用方按自己的订单号落账）
        return $data;
    }

    /** 已收款：orderStatus=PAID（会话 status 也可能直接是 PAID） */
    public static function isPaid(array $data): bool
    {
        $status = strtoupper((string) ($data['orderStatus'] ?? ''));
        return $status === 'PAID' || strtoupper((string) ($data['status'] ?? '')) === 'PAID';
    }

    /** 明确失败：FAILED / REJECTED / EXPIRED / UNAVAILABLE 都可判死，FAILED 最常用 */
    public static function isFailed(array $data): bool
    {
        $status = strtoupper((string) ($data['orderStatus'] ?? ''));
        if ($status === '') {
            $status = strtoupper((string) ($data['status'] ?? ''));
        }
        return in_array($status, ['FAILED', 'REJECTED', 'EXPIRED', 'UNAVAILABLE'], true);
    }

    /**
     * 异步通知验签
     *
     * @param array  $body 通知 JSON
     * @param string $sign 请求头 sign
     */
    public function verifyNotify(array $body, string $sign): array
    {
        $sign = strtolower(trim($sign));
        if (!preg_match('/^[0-9a-f]{32}$/D', $sign)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid payment signature.');
        }
        $params = $body;
        unset($params['sign']);
        $expected = self::sign($params, (string) $this->cfg['sign_key']);
        if (!hash_equals($expected, $sign)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid payment signature.');
        }

        $orderStatus = strtoupper((string) ($body['orderStatus'] ?? ''));
        if (empty($body['merchantOrderId']) || empty($body['orderId'])
            || !in_array($orderStatus, ['PAID', 'FAILED', 'REJECTED', 'EXPIRED', 'PENDING', 'CREATED', 'PAYING', 'PROCESSING'], true)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid payment notification.');
        }
        if (!is_numeric($body['amount'] ?? '') || (int) $body['amount'] <= 0) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid payment notification.');
        }

        $body['_appId'] = (string) ($body['appId'] ?? '');
        return $body;
    }

    /** 回调入账前核对：应用、订单号、金额（美分）、币种 */
    public static function assertMatchesOrder(array $order, array $payment): void
    {
        $cfg = (array) config('bitpay');
        $expectCents = self::cents((float) ($order['pay_amount'] ?? 0));
        if ((string) ($order['pay_channel'] ?? '') !== 'bitpay'
            || (string) ($payment['_appId'] ?? '') !== (string) ($cfg['app_id'] ?? '')
            || (string) ($order['order_no'] ?? '') !== (string) ($payment['merchantOrderId'] ?? '')
            || strtoupper((string) ($order['pay_currency'] ?? '')) !== strtoupper((string) ($cfg['currency'] ?? 'USD'))
            || (string) ($payment['amount'] ?? '') !== $expectCents) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Payment does not match the order.');
        }
    }

    /** 32 位以内的唯一流水号：订单号 + 方向标记（网关要求全局唯一、同单重试需一致） */
    private static function requestSeq(string $orderNo, string $tag): string
    {
        return mb_substr($orderNo . $tag, 0, 64);
    }

    private function request(string $path, array $body): array
    {
        if (!$this->enabled()) {
            throw new BusinessException(ResultCode::SERVER_ERROR, 'This payment method is not available yet.');
        }
        // 网关要求所有参数值都是字符串，金额不能用 JSON 数字
        foreach ($body as $key => $value) {
            if ($value === null) {
                throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid payment fields.');
            }
            $body[$key] = (string) $value;
        }
        $sign = self::sign($body, (string) $this->cfg['sign_key']);

        try {
            $response = (new Client())->post((string) $this->cfg['gateway'] . $path, [
                'json'    => $body,
                'headers' => [
                    'Content-Type' => 'application/json; charset=UTF-8',
                    'Accept'       => 'application/json; charset=UTF-8',
                    'sign'         => $sign,
                ],
                'timeout'         => (int) ($this->cfg['timeout'] ?? 20),
                'connect_timeout' => 10,
                'http_errors'     => false,
                'allow_redirects' => false,
            ]);
            $raw  = (string) $response->getBody();
            $json = json_decode($raw, true);
            if ($response->getStatusCode() !== 200 || !is_array($json)
                || (string) ($json['code'] ?? '') !== '0000' || !is_array($json['data'] ?? null)) {
                throw new \RuntimeException(
                    'Gateway rejected request, HTTP=' . $response->getStatusCode()
                    . ' code=' . (string) ($json['code'] ?? 'unknown')
                    . ' msg=' . mb_substr((string) ($json['msg'] ?? ''), 0, 120)
                );
            }
            return $json['data'];
        } catch (BusinessException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[bitpay] ' . $path . ' ' . $e->getMessage());
            throw new BusinessException(
                ResultCode::SERVER_ERROR,
                'Payment is temporarily unavailable. Please try again later.',
                200,
                $e
            );
        }
    }
}
