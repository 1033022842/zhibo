<?php
declare(strict_types=1);

namespace app\live\service;

use app\common\exception\BusinessException;
use app\common\web\ResultCode;
use app\live\model\RechargeChannel;
use app\common\util\StrHelper;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

final class RechargeService
{
    /**
     * 支持的币种/链（后台「充值渠道」type 的可选值，全部走后台配置，不接三方加密货币收单）
     *
     *  - pegged=true ：1 币 ≈ 1 美元，应付金额直接等于 USD 金额（USDT/USDC/DAI/TUSD 这类稳定币）
     *  - pegged=false：按后台 lp_platform_config 的 <type>_usd_rate 折算，精度取 decimals
     *  - scan=true   ：已有链上自动到账任务 ——
     *                  recharge:scan（usdt_trc20）、recharge:scan-eth（eth）、recharge:scan-trx（trx）、
     *                  recharge:scan-alt（ERC-20 代币 / BEP-20 代币 / bnb / btc / ton / sol / xrp）；
     *                  其余币种没有扫链实现，即使后台勾了「自动」也会退化成人工审核，避免订单永远不到账
     */
    public const COINS = [
        // 稳定币 / 多链（1:1 美元）
        'usdt_trc20'    => ['label' => 'USDT · TRON (TRC-20)',    'unit' => 'USDT', 'decimals' => 2, 'pegged' => true,  'chain' => 'TRON (TRC-20)',   'scan' => true],
        'usdt_erc20'    => ['label' => 'USDT · Ethereum (ERC-20)', 'unit' => 'USDT', 'decimals' => 2, 'pegged' => true,  'chain' => 'Ethereum (ERC-20)', 'scan' => true],
        'usdt_bep20'    => ['label' => 'USDT · BNB Chain (BEP-20)', 'unit' => 'USDT', 'decimals' => 2, 'pegged' => true, 'chain' => 'BNB Chain (BEP-20)', 'scan' => true],
        'usdt_polygon'  => ['label' => 'USDT · Polygon',          'unit' => 'USDT', 'decimals' => 2, 'pegged' => true,  'chain' => 'Polygon',         'scan' => false],
        'usdt_sol'      => ['label' => 'USDT · Solana',           'unit' => 'USDT', 'decimals' => 2, 'pegged' => true,  'chain' => 'Solana',          'scan' => false],
        'usdc_erc20'    => ['label' => 'USDC · Ethereum (ERC-20)', 'unit' => 'USDC', 'decimals' => 2, 'pegged' => true, 'chain' => 'Ethereum (ERC-20)', 'scan' => true],
        'usdc_sol'      => ['label' => 'USDC · Solana',           'unit' => 'USDC', 'decimals' => 2, 'pegged' => true,  'chain' => 'Solana',          'scan' => false],
        'dai_erc20'     => ['label' => 'DAI · Ethereum (ERC-20)', 'unit' => 'DAI',  'decimals' => 2, 'pegged' => true,  'chain' => 'Ethereum (ERC-20)', 'scan' => true],
        'tusd_erc20'    => ['label' => 'TUSD · Ethereum (ERC-20)', 'unit' => 'TUSD', 'decimals' => 2, 'pegged' => true, 'chain' => 'Ethereum (ERC-20)', 'scan' => true],
        // 网关代收（CybirdPay 快速模式）：地址由网关按订单分配，到账靠网关回调，
        // 我方不扫链，所以 scan=false；gateway=true 让确认方式与下单流程走网关分支
        'cybird'        => ['label' => 'USDT · TRON (TRC-20) · CybirdPay', 'unit' => 'USDT', 'decimals' => 2, 'pegged' => true, 'chain' => 'TRON (TRC-20)', 'scan' => false, 'gateway' => true],
        // 主流币（按后台汇率折算）
        'btc'           => ['label' => 'BTC · Bitcoin',           'unit' => 'BTC',  'decimals' => 8, 'pegged' => false, 'chain' => 'Bitcoin',         'scan' => true],
        'ltc'           => ['label' => 'LTC · Litecoin',          'unit' => 'LTC',  'decimals' => 8, 'pegged' => false, 'chain' => 'Litecoin',        'scan' => false],
        'bch'           => ['label' => 'BCH · Bitcoin Cash',      'unit' => 'BCH',  'decimals' => 8, 'pegged' => false, 'chain' => 'Bitcoin Cash',    'scan' => false],
        'doge'          => ['label' => 'DOGE · Dogecoin',         'unit' => 'DOGE', 'decimals' => 8, 'pegged' => false, 'chain' => 'Dogecoin',        'scan' => false],
        // 公链原生币
        'eth'           => ['label' => 'ETH · Ethereum',          'unit' => 'ETH',  'decimals' => 8, 'pegged' => false, 'chain' => 'Ethereum',        'scan' => true],
        'trx'           => ['label' => 'TRX · TRON',              'unit' => 'TRX',  'decimals' => 6, 'pegged' => false, 'chain' => 'TRON',            'scan' => true],
        'bnb'           => ['label' => 'BNB · BNB Chain',         'unit' => 'BNB',  'decimals' => 6, 'pegged' => false, 'chain' => 'BNB Chain',       'scan' => true],
        'sol'           => ['label' => 'SOL · Solana',            'unit' => 'SOL',  'decimals' => 6, 'pegged' => false, 'chain' => 'Solana',          'scan' => true],
        'ton'           => ['label' => 'TON · Toncoin',           'unit' => 'TON',  'decimals' => 6, 'pegged' => false, 'chain' => 'TON',             'scan' => true],
        'xrp'           => ['label' => 'XRP · XRP Ledger',        'unit' => 'XRP',  'decimals' => 6, 'pegged' => false, 'chain' => 'XRP Ledger',      'scan' => true],
    ];

    /**
     * 地址族：同族地址格式一致，校验规则共用（未登记的 type 不做格式校验）
     */
    private const ADDR_FAMILY = [
        'usdt_trc20' => 'tron',   'trx' => 'tron',
        'usdt_erc20' => 'evm',    'usdt_bep20' => 'evm', 'usdt_polygon' => 'evm',
        'usdc_erc20' => 'evm',    'dai_erc20' => 'evm',  'tusd_erc20' => 'evm',
        'eth' => 'evm',           'bnb' => 'evm',
        'usdt_sol' => 'solana',   'usdc_sol' => 'solana', 'sol' => 'solana',
        'btc' => 'bitcoin',       'ltc' => 'litecoin',    'bch' => 'bitcoincash',
        'doge' => 'dogecoin',     'xrp' => 'xrp',         'ton' => 'ton',
    ];

    /**
     * 币种规格：type 不在白名单里（后台选「其他」）时，用渠道名当币种代号，按稳定币处理
     *
     * @param array|object $channel 渠道数组或渠道模型（后台列表拿到的就是模型对象）
     */
    public static function specOf($channel): array
    {
        $channel = self::toRow($channel);
        $type = (string) ($channel['type'] ?? '');
        if (isset(self::COINS[$type])) {
            return self::COINS[$type];
        }

        $name = trim((string) ($channel['name'] ?? ''));
        // 渠道名形如「USDT (TRC-20)」，取第一个词当币种代号
        $unit = strtoupper((string) preg_split('/[\s(（·\/|-]+/u', $name)[0]);
        $unit = preg_replace('/[^A-Z0-9]/', '', $unit) ?: 'COIN';

        return [
            'label'    => $name !== '' ? $name : $type,
            'unit'     => $unit,
            'decimals' => 2,
            'pegged'   => true,
            'chain'    => $name !== '' ? $name : $type,
            'scan'     => false,
        ];
    }

    /**
     * 可用渠道列表（附币种规格，前端不再靠渠道名猜币种/网络）
     */
    public function channels(): array
    {
        $rows = RechargeChannel::where('status', 1)
            ->order('sort', 'asc')
            ->select()
            ->toArray();

        foreach ($rows as &$row) {
            $spec            = self::specOf($row);
            $row['unit']        = $spec['unit'];
            $row['chain_label'] = $spec['chain'];
            $row['decimals']    = $spec['decimals'];
            $row['pegged']      = $spec['pegged'];
            $row['scan']        = $spec['scan'];
        }
        unset($row);

        return $rows;
    }

    /**
     * 该渠道实际生效的确认方式：没扫链实现的币种一律按人工审核，
     * 否则用户付了钱订单永远停在「待支付」，只能过期。
     *
     * @param array|object $channel
     */
    public static function effectiveConfirmMode($channel): string
    {
        $channel = self::toRow($channel);
        $mode = (string) ($channel['confirm_mode'] ?? 'auto');
        $spec = self::specOf($channel);
        // 网关代收（CybirdPay）由网关回调确认，不依赖我方扫链
        if (!empty($spec['gateway'])) {
            return $mode === 'manual' ? 'manual' : 'auto';
        }
        if ($mode === 'auto' && !$spec['scan']) {
            return 'manual';
        }
        return $mode === 'manual' ? 'manual' : 'auto';
    }

    /** 渠道模型 / 数组统一成数组 */
    private static function toRow($channel): array
    {
        if (is_array($channel)) {
            return $channel;
        }
        if (is_object($channel) && method_exists($channel, 'toArray')) {
            return $channel->toArray();
        }
        return (array) $channel;
    }

    /**
     * 提交充值订单
     */
    public function submitOrder(int $userId, int $channelId, float $amount, string $proofImage = ''): array
    {
        $channel = RechargeChannel::find($channelId);
        if (!$channel || $channel->status != 1) {
            throw new BusinessException(ResultCode::RECORD_NOT_FOUND, '充值渠道不可用');
        }
        $row = $channel->toArray();
        if ($amount < (float)$channel->min_amount) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '最低充值 ' . $channel->min_amount . ' USD');
        }

        $orderNo = StrHelper::orderNo('RC');
        // 代币按页面同一套报价折算（档位插值 + 入门档首充加赠）
        $diamondAmount = (string) (int) $this->quoteByAmount($amount, $userId)['tokens'];

        $confirmMode = self::effectiveConfirmMode($row);
        $spec        = self::specOf($row);
        $isGateway   = !empty($spec['gateway']);
        // 网关代收：下单数量就是网关收款数量，不做唯一尾数
        // （地址已按订单独立分配，尾数反而让网关对账与用户实付对不上）
        $payAmount   = $isGateway
            ? number_format($amount, (int) $spec['decimals'], '.', '')
            : $this->channelPayAmount($row, $amount, $confirmMode, $channelId);
        $expireAt    = date('Y-m-d H:i:s', time() + ($confirmMode === 'auto' ? 7200 : 86400));

        if ($isGateway) {
            $chainType = 'TRC20';
        } elseif ((string) $channel->type === 'eth') {
            $chainType = 'ETH';
        } elseif ((string) $channel->type === 'usdt_trc20') {
            $chainType = 'TRC20';
        } else {
            $chainType = strtoupper((string) $channel->type);
        }

        $order = [
            'order_no'       => $orderNo,
            'user_id'        => $userId,
            'pay_channel'    => $channel->type,
            'channel_id'     => $channelId,
            'chain_type'     => $chainType,
            'pay_amount'     => $payAmount,
            'diamond_amount' => $diamondAmount,
            'proof_image'    => $proofImage,
            'status'         => 0,
            'expire_at'      => $expireAt,
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ];

        if ($isGateway) {
            // 网关按「用户」分配收款地址：同一用户多笔未支付单会共用一个地址，
            // 回调只有 amount 能和订单对上，两笔同额单就会串账（实测踩过）。
            // 所以开新单时把该用户其它未支付的网关单置为关闭(3)，保证一个地址同一时刻只有一笔活单。
            Db::connect('live_mysql')->table('lp_recharge_order')
                ->where('pay_channel', $channel->type)
                ->where('user_id', $userId)
                ->where('status', 0)
                ->update([
                    'status'       => 3,
                    'admin_remark' => 'CybirdPay 新订单顶替，旧单自动关闭',
                    'updated_at'   => date('Y-m-d H:i:s'),
                ]);
        }

        $payAddress = '';
        if ($isGateway) {
            // 先向网关下单拿专属收款地址，失败就不落库（避免用户看到一个收不到钱的地址）
            $deposit    = (new CybirdPayService())->createDeposit($orderNo, $userId, $payAmount);
            $payAddress = $deposit['address'];
            // 订单表没有地址列：地址写 pay_url（addr:<地址>），网关订单号写 system_ref 供对账
            $order['pay_url']    = 'addr:' . $payAddress;
            $order['system_ref'] = $deposit['order_no'];
        }

        Db::connect('live_mysql')->table('lp_recharge_order')->insert($order);

        return array_merge($order, [
            'channel'     => $channel->toArray(),
            'pay_address' => $payAddress,
        ]);
    }

    /**
     * 渠道应付金额
     *
     * 自动确认（已有扫链实现的币种）带唯一标识尾数，扫链按金额精确匹配：
     *   非稳定币先按后台汇率折算到该币精度，尾数加在末两位（价值守恒）；
     *   稳定币 1:1 锚定，按标价收，只有同渠道撞到相同待支付金额时才叠加 6 位小数微尾数。
     * 人工审核不带尾数：稳定币直接用 USD 金额，其它币按后台汇率折算到该币精度。
     */
    private function channelPayAmount(array $channel, float $usd, string $confirmMode, int $channelId): string
    {
        $spec = self::specOf($channel);
        $type = (string) ($channel['type'] ?? '');

        if ($confirmMode === 'auto') {
            if ($type === 'eth') {
                return $this->uniqueEthPayAmount($usd, $channelId);
            }
            // TRX 与 ETH 同属「非稳定币自动扫链」：先按汇率折成 TRX，再加随机尾数当匹配标识
            if ($type === 'trx') {
                return $this->uniqueTrxPayAmount($usd, $channelId);
            }
            // 其余已支持扫链的非稳定币（BTC / TON / SOL / XRP）：统一按汇率折算 + 精度尾数
            if ($spec['scan'] && !$spec['pegged']) {
                return $this->uniqueCoinPayAmount($usd, $type, $spec, $channelId);
            }
            // 稳定币（USDT/USDC/DAI/TUSD 各链版本）1:1 锚定，按标价收，撞车才加微尾数
            return $this->peggedPayAmount($usd, $channelId);
        }

        if ($spec['pegged']) {
            return number_format($usd, 2, '.', '');
        }

        return $this->usdToCoin($usd, $type, $spec);
    }

    /**
     * USD → 币：按后台 lp_platform_config 的 <type>_usd_rate 折算，保留该币精度
     */
    private function usdToCoin(float $usd, string $type, array $spec): string
    {
        $rate = (float) WalletService::config($type . '_usd_rate', '0');
        if ($rate <= 0) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '后台未配置 ' . $spec['unit'] . ' 兑 USD 价格，请联系客服');
        }
        return number_format($usd / $rate, (int) $spec['decimals'], '.', '');
    }

    /**
     * 审核通过
     */
    public function approve(int $orderId, string $remark = ''): void
    {
        $db = Db::connect('live_mysql');
        $order = $db->table('lp_recharge_order')->where('id', $orderId)->find();
        if (!$order) throw new BusinessException(ResultCode::ORDER_NOT_FOUND);
        // status=3 允许放行：链上转账迟到、订单已被 expireOrders() 关掉时，
        // 运营核对到账后仍要能人工补单，否则用户的钱就白付了
        if (!in_array((int)$order['status'], [0, 3], true)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '订单状态不允许此操作');
        }

        $db->startTrans();
        try {
            $now = date('Y-m-d H:i:s');
            // 人工审核通过 = 人工已核对到账，支付状态一并置为已支付
            $db->table('lp_recharge_order')->where('id', $orderId)->update([
                'status'         => 1,
                'paid_at'        => $now,
                'reviewed_at'    => $now,
                'pay_state'      => 1,
                'pay_checked_at' => $now,
                'admin_remark'   => $remark,
                'updated_at'     => $now,
            ]);

            // 结算：订阅单开通/顺延会员，充值单加代币（与网关回调、链上自动确认同一套口径）
            $this->settleOrder($db, $order, $remark !== '' ? $remark : '管理员审核充值');

            $db->commit();
        } catch (\Exception $e) {
            $db->rollback();
            throw $e;
        }

        // 人工审核单与网关单 / 链上单同一口径回传：commit 之后再补发购物或订阅事件，
        // 否则 USDT 这类人工审核单永远不会进广告户的转化事件。
        // sendCapiForOrder() 内部已 try/catch，回传失败不影响入账。
        $order['status'] = 1;
        $this->sendCapiForOrder($order);
    }

    /**
     * 订单结算：biz_type=vip 开通会员，否则加代币
     *
     * 人工审核 / 链上自动确认 / 网关回调三条入账路径共用，避免某条路径漏开会员。
     */
    private function settleOrder($db, array $order, string $remark): void
    {
        if ((string) ($order['biz_type'] ?? 'coin') === 'vip') {
            (new VipService())->activate(
                (int) $order['user_id'],
                (int) $order['vip_plan_id'],
                (string) $order['order_no'],
                (float) $order['pay_amount']
            );
        } else {
            $this->creditDiamond($db, (int) $order['user_id'], (float) $order['diamond_amount'], (int) $order['id'], $remark);
        }

        // 邀请充值佣金：好友充值成功 → 直接邀请人（一级）拿佣金，失败只记日志不影响入账
        $this->creditInviteCommission($order);
    }

    /**
     * 邀请充值佣金（一级）：按订单实付 USD × 返佣比例折算代币发给邀请人
     *
     * 挂在 settleOrder 上，人工审核 / 链上自动确认 / 网关回调三条入账路径都能覆盖；
     * 同一订单由 lp_invite_commission.uk_order 兜底只发一次。
     */
    private function creditInviteCommission(array $order): void
    {
        try {
            $inviteeId = (int) ($order['user_id'] ?? 0);
            $orderId   = (int) ($order['id'] ?? 0);
            if ($inviteeId <= 0 || $orderId <= 0) {
                return;
            }
            (new InviteService())->onRechargePaid(
                $inviteeId,
                $orderId,
                (string) ($order['order_no'] ?? ''),
                $this->usdBaseOfOrder($order),
                (string) ($order['biz_type'] ?? 'coin')
            );
        } catch (\Throwable $e) {
            Log::warning('[invite] 充值佣金发放失败 order=' . (string) ($order['order_no'] ?? '') . ' err=' . $e->getMessage());
        }
    }

    /**
     * 订单实付金额的 USD 口径（佣金基数）
     *
     * pay_amount 是「渠道币种」金额：法币单为本币、链上单为币种数量，只有网关单正好是 USD。
     * 因此按以下顺序取 USD：usd_amount（法币单已锁定）→ 会员套餐标价 → 代币数 ÷ 渠道代币单价 → pay_amount。
     */
    private function usdBaseOfOrder(array $order): float
    {
        $usd = (float) ($order['usd_amount'] ?? 0);
        if ($usd > 0) {
            return $usd;
        }

        $db = Db::connect('live_mysql');
        if ((string) ($order['biz_type'] ?? 'coin') === 'vip' && (int) ($order['vip_plan_id'] ?? 0) > 0) {
            $price = (float) $db->table('lp_vip_plan')
                ->where('id', (int) $order['vip_plan_id'])->value('usd_price');
            if ($price > 0) {
                return $price;
            }
        }

        $diamond   = (float) ($order['diamond_amount'] ?? 0);
        $channelId = (int) ($order['channel_id'] ?? 0);
        if ($channelId > 0) {
            $channel = $db->table('lp_recharge_channel')
                ->where('id', $channelId)->field('type,diamond_rate')->find();
            // 稳定币渠道 pay_amount 就是 USD（只多了可忽略的匹配尾数）
            $pegged = (bool) (self::COINS[(string) ($channel['type'] ?? '')]['pegged'] ?? false);
            if ($pegged) {
                return max(0.0, (float) ($order['pay_amount'] ?? 0));
            }
            // 非稳定币：pay_amount 是币种数量，用「到账代币数 ÷ 渠道代币单价」还原 USD
            $rate = (float) ($channel['diamond_rate'] ?? 0);
            if ($diamond > 0 && $rate > 0) {
                return $diamond / $rate;
            }
        }

        return max(0.0, (float) ($order['pay_amount'] ?? 0));
    }

    /**
     * 审核拒绝
     */
    public function reject(int $orderId, string $remark): void
    {
        $order = Db::connect('live_mysql')->table('lp_recharge_order')
            ->where('id', $orderId)->find();
        if (!$order) throw new BusinessException(ResultCode::ORDER_NOT_FOUND);
        if (!in_array((int)$order['status'], [0, 3], true)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '订单状态不允许此操作');
        }

        Db::connect('live_mysql')->table('lp_recharge_order')
            ->where('id', $orderId)->update([
                'status'         => 2,
                'reviewed_at'    => date('Y-m-d H:i:s'),
                'admin_remark'   => $remark,
                // 人工拒绝通常就是「没收到钱/凭证不符」：把支付状态明确成未支付，
                // 避免它一直挂在「未确认」上看不出结论
                'pay_state'      => 2,
                'pay_checked_at' => date('Y-m-d H:i:s'),
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * 用户充值记录
     */
    public function orderList(int $userId, int $page = 1, int $pageSize = 20): array
    {
        $query = Db::connect('live_mysql')->table('lp_recharge_order')
            ->where('user_id', $userId)
            ->order('id', 'desc');

        $total = $query->count();
        $list  = $query->page($page, $pageSize)->select()->toArray();

        $statusMap = [0 => '待审核', 1 => '已通过', 2 => '已拒绝', 3 => '已关闭'];
        foreach ($list as &$row) {
            $row['status_text'] = $statusMap[(int)$row['status']] ?? '未知';
        }

        return ['list' => $list, 'total' => $total];
    }

    /**
     * 稳定币（1:1 锚定）的链上收款金额：直接按标价收（金额本身就是识别标识），
     * 只有该渠道已有同金额的待支付单时才叠加 6 位小数微尾数——金额几乎不变，同时保持唯一可匹配。
     */
    private function peggedPayAmount(float $usd, int $channelId): string
    {
        $exact = number_format($usd, 2, '.', '');
        if (!$this->hasPendingAmount($channelId, $exact)) {
            return $exact;
        }
        for ($i = 0; $i < 99; $i++) {
            $amt = bcadd($exact, sprintf('0.0000%02d', random_int(1, 99)), 6);
            if (!$this->hasPendingAmount($channelId, $amt)) {
                return $amt;
            }
        }
        throw new BusinessException(ResultCode::SERVER_ERROR, '下单繁忙请稍后再试');
    }

    /** 该渠道是否已有相同金额的待支付订单（扫链按金额精确匹配，同金额必须区分开） */
    private function hasPendingAmount(int $channelId, string $amount): bool
    {
        return (bool) Db::connect('live_mysql')->table('lp_recharge_order')
            ->where('channel_id', $channelId)
            ->where('pay_amount', $amount)
            ->where('status', 0)
            ->where('expire_at', '>', date('Y-m-d H:i:s'))
            ->count();
    }

    /**
     * ETH 兑 USD 汇率（后台 lp_platform_config.eth_usd_rate，缺省 3000）
     */
    private function ethRate(): string
    {
        $rate = (float) WalletService::config('eth_usd_rate', '3000');
        if ($rate <= 0) {
            $rate = 3000.0;
        }
        return (string) $rate;
    }

    /**
     * USD → ETH（保留 6 位小数，最后两位留给识别尾数）
     */
    private function usdToEth(float $usd): string
    {
        return bcdiv((string) $usd, $this->ethRate(), 6);
    }

    /**
     * ETH 渠道的链上唯一应付金额：USD 折算成 ETH + 第 7/8 位随机尾数作识别标识
     */
    private function uniqueEthPayAmount(float $usd, int $channelId): string
    {
        $db   = Db::connect('live_mysql');
        $base = $this->usdToEth($usd);

        for ($i = 0; $i < 30; $i++) {
            $amt = bcadd($base, sprintf('0.000000%02d', random_int(1, 99)), 8);
            $exists = $db->table('lp_recharge_order')
                ->where('channel_id', $channelId)
                ->where('pay_amount', $amt)
                ->where('status', 0)
                ->where('expire_at', '>', date('Y-m-d H:i:s'))
                ->count();
            if (!$exists) {
                return $amt;
            }
        }
        throw new BusinessException(ResultCode::SERVER_ERROR, '下单繁忙请稍后再试');
    }

    /**
     * TRX 自动扫链收款金额：USD → TRX（按 trx_usd_rate 折算，6 位精度），
     * 再往小数第 5/6 位加随机尾数当匹配标识（TRON 原生转账只有 6 位小数）
     */
    private function uniqueTrxPayAmount(float $usd, int $channelId): string
    {
        $db   = Db::connect('live_mysql');
        $spec = self::COINS['trx'];
        $base = $this->usdToCoin($usd, 'trx', $spec);

        for ($i = 0; $i < 30; $i++) {
            $amt = bcadd($base, sprintf('0.0000%02d', random_int(1, 99)), 6);
            $exists = $db->table('lp_recharge_order')
                ->where('channel_id', $channelId)
                ->where('pay_amount', $amt)
                ->where('status', 0)
                ->where('expire_at', '>', date('Y-m-d H:i:s'))
                ->count();
            if (!$exists) {
                return $amt;
            }
        }
        throw new BusinessException(ResultCode::SERVER_ERROR, '下单繁忙请稍后再试');
    }

    /**
     * 通用「非稳定币」链上唯一应付金额（BTC / TON / SOL / XRP）：
     * USD 按 <type>_usd_rate 折算成币，再在末两位加随机尾数当匹配标识，精度随币种
     */
    private function uniqueCoinPayAmount(float $usd, string $type, array $spec, int $channelId): string
    {
        $db   = Db::connect('live_mysql');
        $dec  = max(2, (int) $spec['decimals']);
        $base = $this->usdToCoin($usd, $type, $spec);          // 例：BTC 8 位 / XRP 6 位
        $tail = '0.' . str_repeat('0', $dec - 2) . '%02d';     // 例：BTC '0.000000%02d'

        for ($i = 0; $i < 30; $i++) {
            $amt = bcadd($base, sprintf($tail, random_int(1, 99)), $dec);
            $exists = $db->table('lp_recharge_order')
                ->where('channel_id', $channelId)
                ->where('pay_amount', $amt)
                ->where('status', 0)
                ->where('expire_at', '>', date('Y-m-d H:i:s'))
                ->count();
            if (!$exists) {
                return $amt;
            }
        }
        throw new BusinessException(ResultCode::SERVER_ERROR, '下单繁忙请稍后再试');
    }

    /**
     * 链上自动确认入账（由 recharge:scan / recharge:scan-eth / recharge:scan-trx / recharge:scan-alt 扫描任务调用，幂等）
     */
    public function confirmByChain(int $orderId, array $tx, string $label = 'USDT链上自动充值'): void
    {
        $db = Db::connect('live_mysql');
        $txId = (string)($tx['transaction_id'] ?? '');

        $db->startTrans();
        try {
            $order = $db->table('lp_recharge_order')->where('id', $orderId)->lock(true)->find();
            if (!$order || (int)$order['status'] !== 0) {
                $db->commit();
                return; // 已处理或不存在，幂等返回
            }

            $now = date('Y-m-d H:i:s');
            $db->table('lp_recharge_order')->where('id', $orderId)->update([
                'status'         => 1,
                'paid_at'        => $now,
                'reviewed_at'    => $now,
                'pay_state'      => 1,
                'pay_checked_at' => $now,
                'admin_remark'   => '链上自动确认 tx=' . $txId,
                'updated_at'     => $now,
            ]);

            // 结算：订阅单开通/顺延会员，充值单加代币
            $this->settleOrder($db, $order, $label);

            $db->commit();
            $order['status'] = 1;
            // 服务端回传：链上自动到账也要回传（原先只在网关回调里回传，链上单会漏掉购物/订阅事件）
            $this->sendCapiForOrder($order);
        } catch (\Exception $e) {
            $db->rollback();
            throw $e;
        }
    }

    /**
     * 过期未支付订单关闭（status 0 -> 3）
     */
    public function expireOrders(): int
    {
        return Db::connect('live_mysql')->table('lp_recharge_order')
            ->where('status', 0)
            ->where('expire_at', '<', date('Y-m-d H:i:s'))
            ->update(['status' => 3, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * 充值套餐列表（后台可配，AI 女友端动态下发）
     */
    public function packages(): array
    {
        return Db::connect('live_mysql')->table('lp_recharge_package')
            ->where('status', 1)
            ->order('sort', 'asc')
            ->order('price', 'asc')
            ->select()->toArray();
    }

    /**
     * 网关下单（固定套餐）
     *
     * @param string $gcode FlowPay 收单通道（用户在前台自选），非 FlowPay 忽略
     */
    public function submitPackageOrder(int $userId, int $packageId, string $product = '', string $gateway = 'starpay', string $gcode = ''): array
    {
        $pkg = Db::connect('live_mysql')->table('lp_recharge_package')
            ->where('id', $packageId)->where('status', 1)->find();
        if (!$pkg) {
            throw new BusinessException(ResultCode::RECORD_NOT_FOUND, '充值套餐不存在或已下架');
        }

        $tokens = (int) $pkg['tokens'];
        $amount = number_format((float) $pkg['price'], 2, '.', '');
        if ($gateway === 'flowpay') {
            return $this->createFlowPayOrder($userId, $tokens, $amount, (int) $pkg['id'], [], $gcode);
        }

        return $this->createStarPayOrder($userId, $tokens, $amount, $product, (int) $pkg['id']);
    }

    /**
     * 自选点数报价：在相邻两档套餐之间线性插值（与前端算法一致）
     */
    public function quoteByTokens(int $tokens): array
    {
        $list = $this->packages();
        if (!$list) {
            throw new BusinessException(ResultCode::RECORD_NOT_FOUND, '充值套餐未配置');
        }
        usort($list, static fn($a, $b) => (int) $a['tokens'] <=> (int) $b['tokens']);

        $min = (int) $list[0]['tokens'];
        $max = (int) $list[count($list) - 1]['tokens'];
        if ($tokens < $min || $tokens > $max) {
            throw new BusinessException(ResultCode::PARAM_ERROR, "点数需在 {$min}~{$max} 之间");
        }

        $low  = $list[0];
        $high = $list[count($list) - 1];
        foreach ($list as $i => $row) {
            if ((int) $row['tokens'] <= $tokens && ($i + 1) < count($list)) {
                $low  = $row;
                $high = $list[$i + 1];
            }
        }

        $lowTokens  = (int) $low['tokens'];
        $highTokens = (int) $high['tokens'];
        $ratio      = $highTokens > $lowTokens ? ($tokens - $lowTokens) / ($highTokens - $lowTokens) : 0.0;
        $price      = (float) $low['price'] + $ratio * ((float) $high['price'] - (float) $low['price']);
        $bonus      = (int) round((int) $low['bonus_percent'] + $ratio * ((int) $high['bonus_percent'] - (int) $low['bonus_percent']));

        return [
            'tokens'        => $tokens,
            'price'         => number_format(round($price, 2), 2, '.', ''),
            'bonus_percent' => $bonus,
        ];
    }

    /**
     * 网关下单（自选点数）
     */
    public function submitCustomOrder(int $userId, int $tokens, string $product = '', string $gateway = 'starpay', string $gcode = ''): array
    {
        $quote = $this->quoteByTokens($tokens);

        if ($gateway === 'flowpay') {
            return $this->createFlowPayOrder($userId, (int) $quote['tokens'], $quote['price'], null, [], $gcode);
        }

        return $this->createStarPayOrder($userId, (int) $quote['tokens'], $quote['price'], $product, null);
    }

    /**
     * 自选金额（按 USD 输入）的入门档位
     *
     * 3.99 是最低档：代币数不写死，按最低套餐单价（199 tokens / $10.99）折算
     * 得到 72 tokens；首次购买再加赠 80% → 130 tokens，之后恢复 72。
     * 原来这里写 10.99，前端兜底又写 3.99，导致报价接口拒绝 3.99、
     * 而付款页仍按下单，最终走到 floor(3.99)×diamond_rate 的兜底公式白送代币。
     */
    public const CUSTOM_MIN_USD = 3.99;

    /** 入门档首次购买加赠比例（%） */
    public const FIRST_BUY_BONUS_PERCENT = 80;

    /**
     * 自选金额区间（前端滑条用）
     *
     * @return array{min:string,max:string,step:string}
     */
    public function customAmountRange(): array
    {
        $list = $this->packages();
        $max  = '299.99';
        if ($list) {
            usort($list, static fn($a, $b) => (float) $a['price'] <=> (float) $b['price']);
            $max = number_format((float) $list[count($list) - 1]['price'], 2, '.', '');
        }
        return [
            'min'  => number_format(self::CUSTOM_MIN_USD, 2, '.', ''),
            'max'  => $max,
            'step' => '0.01',
        ];
    }

    /**
     * 按 USD 金额报价：金额 → 代币（相邻档位线性插值反算）
     *
     * 与 quoteByTokens 是同一映射的两个方向；金额低于第一档时按第一档单价折算。
     * 传入 $userId 时，若该用户从未充值过、且正好买入门档，则加赠首充比例。
     *
     * @param int|null $userId 有登录态时传用户 ID，用于判定首充加赠；免登录预览传 null
     */
    public function quoteByAmount(float $amount, ?int $userId = null): array
    {
        $list = $this->packages();
        if (!$list) {
            throw new BusinessException(ResultCode::RECORD_NOT_FOUND, '充值套餐未配置');
        }
        usort($list, static fn($a, $b) => (float) $a['price'] <=> (float) $b['price']);

        $minUsd = self::CUSTOM_MIN_USD;
        $maxUsd = (float) $list[count($list) - 1]['price'];
        $amount = round($amount, 2);
        if ($amount < $minUsd || $amount > $maxUsd) {
            throw new BusinessException(
                ResultCode::PARAM_ERROR,
                '金额需在 $' . number_format($minUsd, 2) . '~$' . number_format($maxUsd, 2) . ' 之间'
            );
        }

        // 找金额所在区间（低于第一档时用第一档单价外推）
        $low  = $list[0];
        $high = count($list) > 1 ? $list[1] : $list[0];
        foreach ($list as $i => $row) {
            if ((float) $row['price'] <= $amount && ($i + 1) < count($list)) {
                $low  = $row;
                $high = $list[$i + 1];
            }
        }

        $lowPrice   = (float) $low['price'];
        $highPrice  = (float) $high['price'];
        $lowTokens  = (int) $low['tokens'];
        $highTokens = (int) $high['tokens'];

        if ($amount < $lowPrice) {
            // 低于最低档：按第一档单价线性折算
            $perUsd = ($lowTokens > 0 && $lowPrice > 0) ? $lowTokens / $lowPrice : 0.0;
            $tokens = (int) max(1, round($amount * $perUsd));
            $bonus  = (int) ($low['bonus_percent'] ?? 0);
        } else {
            $ratio  = $highPrice > $lowPrice ? ($amount - $lowPrice) / ($highPrice - $lowPrice) : 0.0;
            $tokens = (int) round($lowTokens + $ratio * ($highTokens - $lowTokens));
            $bonus  = (int) round((int) ($low['bonus_percent'] ?? 0)
                + $ratio * ((int) ($high['bonus_percent'] ?? 0) - (int) ($low['bonus_percent'] ?? 0)));
        }

        // 入门档首充加赠：只对最低档生效
        //   $userId > 0 且未充值过  → 确定能享，first_buy=true，tokens 含加赠
        //   $userId = null（未登录）→ 按「可能首充」给预览价，first_buy=false 但 eligible=true
        //   $userId > 0 但已充值过  → 不享，tokens 为基础值
        // 这样未登录用户也能看到促销标签和 130 这个数，登录后接口会再校准。
        $isEntryTier = abs($amount - $minUsd) < 0.005;
        $firstBuy    = false;
        $eligible    = false;
        if ($isEntryTier) {
            if ($userId === null || $userId <= 0) {
                $eligible = true;                 // 未知，按可能享处理（仅影响前端展示）
            } elseif (!(new WalletService())->hasRecharged($userId)) {
                $eligible = true;
                $firstBuy = true;
            }
        }
        // 有资格时（含未登录预览）一律按加赠后的数字展示，保证前后端口径一致
        if ($eligible) {
            $tokens = (int) round($tokens * (1 + self::FIRST_BUY_BONUS_PERCENT / 100));
            $bonus  = self::FIRST_BUY_BONUS_PERCENT;
        }

        return [
            'tokens'        => max(1, $tokens),
            'price'         => number_format($amount, 2, '.', ''),
            'bonus_percent' => $bonus,
            'first_buy'     => $firstBuy,
            'first_buy_eligible' => $eligible,
            'min'           => number_format($minUsd, 2, '.', ''),
            'max'           => number_format($maxUsd, 2, '.', ''),
        ];
    }

    /**
     * 网关下单（自选金额，按 USD 输入）
     *
     * 订单 pay_amount 就是用户输入的金额本身，与第三方自定义金额商品的
     * amount 参数严格一致，回调 amountTotal 比对不会因折算出现分差。
     */
    public function submitCustomAmountOrder(int $userId, float $amount, string $product = '', string $gateway = 'starpay', string $gcode = ''): array
    {
        $quote = $this->quoteByAmount($amount, $userId);

        if ($gateway === 'flowpay') {
            return $this->createFlowPayOrder($userId, (int) $quote['tokens'], $quote['price'], null, [], $gcode);
        }

        return $this->createStarPayOrder($userId, (int) $quote['tokens'], $quote['price'], $product, null);
    }

    /**
     * 网关下单（会员订阅）
     *
     * 与充值共用 lp_recharge_order（biz_type=vip 标记），回调时开通会员而非加代币
     */
    public function submitVipOrder(int $userId, int $planId, string $product = '', string $gateway = 'starpay', string $gcode = '', int $channelId = 0, int $fiatChannelId = 0, array $payer = []): array
    {
        $plan = Db::connect('live_mysql')->table('lp_vip_plan')
            ->where('id', $planId)->where('status', 1)->find();
        if (!$plan) {
            throw new BusinessException(ResultCode::RECORD_NOT_FOUND, '会员套餐不存在或已下架');
        }

        // 法币通道（后台 lp_fiat_channel）：按后台汇率把套餐 USD 价折算成本币收款
        if ($fiatChannelId > 0) {
            return $this->submitFiatOrder($userId, $fiatChannelId, (float) $plan['usd_price'], [
                'biz_type'    => 'vip',
                'vip_plan_id' => (int) $plan['id'],
                'payer'       => $payer,
            ]);
        }

        // 链上收款渠道（后台 lp_recharge_channel）：站内收款页直接用渠道地址收款
        if ($channelId > 0) {
            return $this->submitVipOrderByChannel($userId, $plan, $channelId);
        }

        $amount = number_format((float) $plan['usd_price'], 2, '.', '');
        $opt    = [
            'biz_type'    => 'vip',
            'vip_plan_id' => (int) $plan['id'],
        ];

        if ($gateway === 'flowpay') {
            return $this->createFlowPayOrder($userId, 0, $amount, null, $opt, $gcode);
        }

        $min = (float) config('starpay.min_amount');
        if ((float) $amount < $min) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '该套餐金额低于网关最小支付金额 ' . number_format($min, 2));
        }
        $opt['return_url'] = (string) config('starpay.return_url_vip');

        return $this->createStarPayOrder($userId, 0, $amount, $product, null, $opt);
    }

    /**
     * 链上渠道下单（会员订阅）
     *
     * 与充值共用 lp_recharge_order（biz_type=vip）：扫链确认后开通会员而非加代币。
     * 金额识别尾数与充值渠道保持一致（自动模式带唯一尾数，人工审核按原价）。
     */
    private function submitVipOrderByChannel(int $userId, array $plan, int $channelId): array
    {
        $channel = RechargeChannel::find($channelId);
        if (!$channel || $channel->status != 1) {
            throw new BusinessException(ResultCode::RECORD_NOT_FOUND, '收款渠道不可用');
        }

        $amount = (float) $plan['usd_price'];
        if ($amount < (float) $channel->min_amount) {
            throw new BusinessException(
                ResultCode::PARAM_ERROR,
                '该套餐金额低于 ' . $channel->name . ' 的最低收款金额 ' . $channel->min_amount
            );
        }

        $row         = $channel->toArray();
        $type        = (string) $channel->type;
        $confirmMode = self::effectiveConfirmMode($row);
        $payAmount   = $this->channelPayAmount($row, $amount, $confirmMode, $channelId);
        $expireAt    = date('Y-m-d H:i:s', time() + ($confirmMode === 'auto' ? 7200 : 86400));

        $chainType = ['eth' => 'ETH', 'usdt_trc20' => 'TRC20'][$type] ?? strtoupper($type);
        $now       = date('Y-m-d H:i:s');
        $order     = [
            'order_no'       => StrHelper::orderNo('RC'),
            'user_id'        => $userId,
            'pay_channel'    => $type,
            'channel_id'     => $channelId,
            'biz_type'       => 'vip',
            'vip_plan_id'    => (int) $plan['id'],
            'chain_type'     => $chainType,
            'pay_amount'     => $payAmount,
            'diamond_amount' => 0,
            'proof_image'    => '',
            'status'         => 0,
            'expire_at'      => $expireAt,
            'created_at'     => $now,
            'updated_at'     => $now,
        ];
        Db::connect('live_mysql')->table('lp_recharge_order')->insert($order);

        return array_merge($order, ['channel' => $channel->toArray()]);
    }

    /**
     * 法币通道下单（会员订阅 / 代币充值共用）
     *
     * 金额按后台配置的汇率在「下单这一刻」折算成本币并锁定：
     *   pay_amount = 本币实付（如 70.53）、usd_amount = 原始 USD 标价（如 15.00）、
     *   fx_rate    = 锁定的 1 USD = ? 本币。
     * 之后运营改汇率，已生成的订单金额不变。
     *
     * @param array $opt biz_type / vip_plan_id / diamond_amount / package_id / return_url
     */
    public function submitFiatOrder(int $userId, int $fiatChannelId, float $usd, array $opt = []): array
    {
        $channel = FiatChannelService::find($fiatChannelId);
        $fx      = FiatChannelService::convert($usd, $channel);
        $gateway = (string) $channel['gateway'];
        if ($gateway === 'skytrade') {
            // Skytrade 商品链接本身按 USD 标价：通道必须配成 USD 且汇率 1，
            // 否则页面展示金额与第三方实收金额会对不上
            if (strtoupper((string) $fx['currency']) !== 'USD' || abs((float) $fx['rate'] - 1) > 0.000001) {
                throw new BusinessException(
                    ResultCode::PARAM_ERROR,
                    'Skytrade 通道需配置为 USD 且汇率 1（当前 ' . (string) $fx['currency'] . ' / ' . (string) $fx['rate'] . '）'
                );
            }
        }
        if ($gateway === 'wisonpay') {
            // gref 存地区代码（US/IN/TH/ID）：币种和金额精度必须与该地区一致
            $region = strtoupper((string) $channel['gref']);
            $regionCfg = WisonPayService::regionOf($region);
            if ($fx['currency'] !== (string) $regionCfg['currency']
                || (int) $channel['decimals'] !== (int) $regionCfg['decimals']) {
                throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid wallet payment channel configuration.');
            }
            $opt['payer'] = WisonPayService::validatePayer((array) ($opt['payer'] ?? []), $region);
            if (!(new WisonPayService())->enabled()) {
                throw new BusinessException(ResultCode::SERVER_ERROR, 'This payment method is not available yet.');
            }
        }
        if ($gateway === 'hisspay') {
            // HissPay 托管收银台：订单币种、精度必须与网关开通的产品一致（当前 USD / 2 位）
            if (strtoupper((string) $fx['currency']) !== (string) config('hisspay.currency')
                || (int) $channel['decimals'] !== 2) {
                throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid payment channel configuration.');
            }
            $opt['payer'] = HissPayService::validatePayer((array) ($opt['payer'] ?? []));
            if (!(new HissPayService())->enabled()) {
                throw new BusinessException(ResultCode::SERVER_ERROR, 'This payment method is not available yet.');
            }
        }
        if ($gateway === 'bitpay') {
            // BitPay 169 卡收银台：固定美元计价、2 位小数（金额按美分整数传）
            if (strtoupper((string) $fx['currency']) !== (string) config('bitpay.currency')
                || (int) $channel['decimals'] !== 2) {
                throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid payment channel configuration.');
            }
            if (!(new BitPayService())->enabled()) {
                throw new BusinessException(ResultCode::SERVER_ERROR, 'This payment method is not available yet.');
            }
        }

        // 印度网关只认整数卢比：带派萨的金额（如 ₹949.95）会返回 submitted 但收银台地址为空，
        // 用户点支付没有任何反应。落单前就抹平到整卢比，保证页面展示金额与实际扣款一致。
        if ($gateway === 'mkpay_in') {
            $fx['amount'] = (string) (int) round((float) $fx['amount']);
        }

        // 网关要求商户订单号全程唯一，各家用自己的前缀
        $prefixes = [
            'mkpay'      => (string) config('mkpay.order_prefix'),
            'mkpay_vn'   => (string) config('mkpay_vn.order_prefix'),
            'mkpay_mx'   => (string) config('mkpay_mx.order_prefix'),
            'mkpay_in'   => (string) config('mkpay_in.order_prefix'),
            'cregis'     => (string) config('cregis.order_prefix'),
            'aipowerpay' => (string) config('aipowerpay.order_prefix'),
            'wisonpay'   => (string) config('wisonpay.order_prefix'),
            'sjhsll'     => (string) config('sjhsll.order_prefix'),
            'skytrade'   => (string) config('skytrade.order_prefix'),
            'hisspay'    => (string) config('hisspay.order_prefix'),
            'bitpay'     => (string) config('bitpay.order_prefix'),
        ];

        $db  = Db::connect('live_mysql');
        $now = date('Y-m-d H:i:s');
        $order = [
            'order_no'        => StrHelper::orderNo($prefixes[$gateway] ?? 'RC'),
            'user_id'         => $userId,
            // 走网关的记网关 code，这样网关查单补单（reconcileGateway）能自动带上；
            // 纯人工通道记 'fiat'，订单直接进后台「充值审核」等运营核对
            'pay_channel'     => in_array($gateway, ['starpay', 'mkpay', 'mkpay_vn', 'mkpay_mx', 'mkpay_in', 'cregis', 'aipowerpay', 'wisonpay', 'sjhsll', 'skytrade', 'hisspay', 'bitpay'], true) ? $gateway : 'fiat',
            'channel_id'      => 0,
            'fiat_channel_id' => (int) $channel['id'],
            'package_id'      => $opt['package_id'] ?? null,
            'biz_type'        => (string) ($opt['biz_type'] ?? 'coin'),
            'vip_plan_id'     => $opt['vip_plan_id'] ?? null,
            'chain_type'      => strtoupper((string) $fx['currency']),
            'pay_amount'      => $fx['amount'],
            'pay_currency'    => $fx['currency'],
            'usd_amount'      => $fx['usd'],
            'fx_rate'         => $fx['rate'],
            'diamond_amount'  => (float) ($opt['diamond_amount'] ?? 0),
            'proof_image'     => '',
            'status'          => 0,
            'expire_at'       => date('Y-m-d H:i:s', time() + 7200),
            'created_at'      => $now,
            'updated_at'      => $now,
        ];
        $db->table('lp_recharge_order')->insert($order);
        $this->rememberReturnOrigin((string) $order['order_no']);

        $update = [];
        try {
            $update = $this->callFiatGateway($order, $channel, $fx, (string) ($opt['return_url'] ?? ''), (array) ($opt['payer'] ?? []));
        } catch (\Throwable $e) {
            $db->table('lp_recharge_order')->where('order_no', $order['order_no'])->update([
                'status'       => 3,
                'admin_remark' => $this->gatewayFailRemark($e),
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);
            throw $e;
        }
        if ($update !== []) {
            $db->table('lp_recharge_order')->where('order_no', $order['order_no'])->update($update);
        }

        return array_merge($order, $update, ['fiat' => $fx, 'fiat_channel' => $channel]);
    }

    /**
     * 记住下单页面所在的站点（scheme://host[:port]）
     *
     * 站点跑在多个域名上（如 sugus.ai / sugus.live / sugus.chat / sugus.me），
     * 登录态存在 localStorage 里、按域名隔离。网关回跳地址是固定域名的，
     * 用户在 A 域下单、回跳到 B 域就会「回到站点但登录态丢了」。
     * 下单这一刻把当前域名记下来，回跳时再 302 回同一个域名即可保持登录。
     */
    private function rememberReturnOrigin(string $orderNo): void
    {
        try {
            if ($orderNo === '' || PHP_SAPI === 'cli') {
                return;
            }
            $origin = $this->requestOrigin();
            if ($origin !== '') {
                // 有效期覆盖订单有效期（2 小时）即可
                Cache::set('recharge_origin_' . $orderNo, $origin, 7200);
            }
        } catch (\Throwable $e) {
            // 无请求上下文（命令行/任务）时忽略，回跳退化为配置里的地址
        }
    }

    /**
     * 取浏览器页面的真实域名
     *
     * 本站 API 走 CDN 回源 + 内层反代，PHP 拿到的 HTTP_HOST 会被改写成源站 IP，
     * 直接用 request()->domain() 会把用户带回 https://源站IP。浏览器的 Origin /
     * Referer 才是页面真实地址，优先用它们，取不到再退回 Host。
     */
    private function requestOrigin(): string
    {
        foreach (['origin', 'referer'] as $name) {
            $raw = (string) request()->header($name, '');
            if ($raw === '') {
                continue;
            }
            $parts = parse_url($raw);
            if (empty($parts['scheme']) || empty($parts['host'])) {
                continue;
            }
            $scheme = strtolower((string) $parts['scheme']);
            if ($scheme !== 'http' && $scheme !== 'https') {
                continue;
            }
            $origin = $scheme . '://' . (string) $parts['host']
                . (!empty($parts['port']) ? ':' . (int) $parts['port'] : '');
            if ($this->isValidOrigin($origin)) {
                return $origin;
            }
        }

        return (string) request()->domain(true);
    }

    /**
     * 只接受 http(s)://host[:port]，避免被拼出任意跳转地址
     */
    private function isValidOrigin(string $origin): bool
    {
        return (bool) preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?$#', $origin);
    }

    /**
     * 取下单时记录的站点；取不到返回空串
     */
    public function returnOrigin(string $orderNo): string
    {
        if ($orderNo === '') {
            return '';
        }
        try {
            $origin = (string) Cache::get('recharge_origin_' . $orderNo, '');
        } catch (\Throwable $e) {
            return '';
        }
        return $this->isValidOrigin($origin) ? $origin : '';
    }

    /**
     * 法币通道充值代币
     *
     * 到账代币一律以服务端报价为准，前端传来的 $tokens 不再作为结算依据：
     * 固定套餐 = 套餐 tokens；其余金额走 quoteByAmount 的档位报价（含入门档首充加赠）。
     * 原来兜底分支用 floor($usd) × diamond_rate，$3.99 会算成 3×100=300 代币，
     * 比 $10.99 套餐的 199 还多，既白送零头又把最低档做成全场最划算。
     */
    public function submitFiatCoinOrder(int $userId, int $fiatChannelId, float $usd, ?int $packageId = null, int $tokens = 0, array $payer = []): array
    {
        // 校验通道可用（不存在 / 已下架直接抛错）
        FiatChannelService::find($fiatChannelId);

        if ($packageId) {
            $pkg = Db::connect('live_mysql')->table('lp_recharge_package')
                ->where('id', $packageId)->where('status', 1)->find();
            if (!$pkg) {
                throw new BusinessException(ResultCode::RECORD_NOT_FOUND, '充值套餐不存在或已下架');
            }
            if (abs((float) $pkg['price'] - $usd) > 0.01) {
                throw new BusinessException(ResultCode::PARAM_ERROR, '套餐金额不匹配，请刷新后重试');
            }
            $diamonds = (string) (int) $pkg['tokens'];
        } else {
            // 自选金额：金额区间校验 + 代币折算都在服务端完成，前端传错也改不了结果
            $quote    = $this->quoteByAmount($usd, $userId);
            $diamonds = (string) (int) $quote['tokens'];
        }

        return $this->submitFiatOrder($userId, $fiatChannelId, $usd, [
            'biz_type'       => 'coin',
            'diamond_amount' => $diamonds,
            'package_id'     => $packageId,
            'payer'          => $payer,
        ]);
    }

    /**
     * 网关下单失败的后台备注
     *
     * 前端只看到 BusinessException 的友好文案；真实原因（网关 ret/msg、报文校验失败等）
     * 挂在 previous 上，这里拼进备注，运营/客服不用查日志也能判断是号码问题还是通道问题。
     */
    private function gatewayFailRemark(\Throwable $e): string
    {
        $text = $e->getMessage();
        $prev = $e->getPrevious();
        if ($prev !== null) {
            $text .= ' / ' . $prev->getMessage();
        }
        return mb_substr('网关下单失败：' . $text, 0, 240);
    }

    /**
     * 法币单的网关下单
     *
     * manual：不动网关（还没接，或本就想走人工），订单留在后台等运营核对；
     * starpay：金额传折算后的本币，币种走 extra.fiat_currency（网关按这个校验）；
     * skytrade：USD 固定商品链接，金额必须命中 config('skytrade.links')，
     *           到账靠第三方回调（notifySkytrade），无查单补单；
     * mkpay：巴西 BRL，金额单位为「分」（本币 ×100 取整）；网关无同步 return_url，
     *        用户支付后在网关收银台内自选 Pix/GGPay/ApplePay 等方式，到账靠异步回调（notifyMkPay）
     *        加对账补单（reconcileGateway）双保险；
     * mkpay_vn：越南 VND，金额为整数 VND（factor=1），返回 redirect_url / qr_code_url，
     *           到账靠异步回调（notifyMkPayVn）加对账补单（reconcileGateway）双保险；
     * mkpay_mx：墨西哥 MXN，金额为整数分（factor=100），返回 redirect_url / qr_code_url，
     *           到账靠异步回调（notifyMkPayMx）加对账补单（reconcileGateway）双保险；
     * mkpay_in：印度 INR，金额为整数分（factor=100），返回 redirect_url / qr_code_url，
     *           到账靠异步回调（notifyMkPayIn）加对账补单（reconcileGateway）双保险；
     * 其它 code 一律拒绝，避免「以为对接了其实没对接」把钱收错。
     */
    private function callFiatGateway(array $order, array $channel, array $fx, string $returnUrl, array $payer = []): array
    {
        $gateway = (string) $channel['gateway'];
        if ($gateway === '' || $gateway === 'manual') {
            return [];
        }
        if ($gateway === 'mkpay') {
            $gw = (new MkPayService())->createCollection(
                (string) $order['order_no'],
                MkPayService::toCents((float) $fx['amount']),
                (string) config('mkpay.notify_url')
            );

            return [
                'system_ref' => (string) ($gw['orderId'] ?? ''),
                'pay_url'    => (string) ($gw['payUrl'] ?? ''),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'skytrade') {
            // 固定商品链接：金额 → 第三方付款页，order_no 随链接带过去供回调入账
            $payUrl = (new SkytradeService())->payUrl(
                (string) ($order['biz_type'] ?? 'coin'),
                (string) $fx['usd'],
                (string) $order['order_no']
            );

            return [
                'system_ref' => '',
                'pay_url'    => $payUrl,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'mkpay_vn') {
            // VND 无小数（factor=1），直接取整数；不要乘 100
            $vn = (new MkPayVnService())->createCollection(
                (string) $order['order_no'],
                (int) round((float) $fx['amount']),
                (string) config('mkpay_vn.notify_url'),
                $returnUrl !== '' ? $returnUrl : (string) (
                    $order['biz_type'] === 'vip'
                        ? config('mkpay_vn.return_url_vip')
                        : config('mkpay_vn.return_url')
                )
            );

            return [
                'system_ref' => (string) ($vn['pay_order_id'] ?? ''),
                'pay_url'    => (string) ($vn['pay_url'] ?? ''),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'mkpay_mx') {
            // MXN 传分（factor=100）：20.00 MXN → 2000
            $mx = (new MkPayMxService())->createCollection(
                (string) $order['order_no'],
                (int) round((float) $fx['amount'] * 100),
                (string) config('mkpay_mx.notify_url'),
                $returnUrl !== '' ? $returnUrl : (string) (
                    $order['biz_type'] === 'vip'
                        ? config('mkpay_mx.return_url_vip')
                        : config('mkpay_mx.return_url')
                )
            );

            return [
                'system_ref' => (string) ($mx['pay_order_id'] ?? ''),
                'pay_url'    => (string) ($mx['pay_url'] ?? ''),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'mkpay_in') {
            // INR 只支持整卢比（带派萨的金额网关返回空收银台地址），传「整卢比 × 100」
            $in = (new MkPayInService())->createCollection(
                (string) $order['order_no'],
                (int) round((float) $fx['amount']) * 100,
                (string) config('mkpay_in.notify_url'),
                $returnUrl !== '' ? $returnUrl : (string) (
                    $order['biz_type'] === 'vip'
                        ? config('mkpay_in.return_url_vip')
                        : config('mkpay_in.return_url')
                )
            );

            return [
                'system_ref' => (string) ($in['pay_order_id'] ?? ''),
                'pay_url'    => (string) ($in['pay_url'] ?? ''),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'sjhsll') {
            // 铭森支付（微信/支付宝）：gref 存通道编码 1=微信 2=支付宝；
            // 网关成功时直接返回收银台地址，到账靠异步回调（notifySjhsll）加对账补单双保险
            $pay = (new SjhsllPayService())->createOrder(
                (string) $order['order_no'],
                (string) $fx['amount'],
                (string) $channel['gref'] !== '' ? (string) $channel['gref'] : '2',
                (string) config('sjhsll.notify_url'),
                // 网关用 POST 回跳，必须走动态入口，不能直接填静态 .html（nginx 会 405）
                (string) config('sjhsll.return_endpoint') !== ''
                    ? (string) config('sjhsll.return_endpoint')
                    : (string) ($order['biz_type'] === 'vip'
                        ? config('sjhsll.return_url_vip')
                        : config('sjhsll.return_url')),
                $order['biz_type'] === 'vip' ? 'Membership' : 'Tokens'
            );

            return [
                'system_ref' => '',
                'pay_url'    => (string) ($pay['pay_url'] ?? ''),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'cregis') {
            // Cregis 收银台：订单币种即通道币种（建议 USD），用户自选支付币种由 Cregis 换算；
            // 到账靠异步回调（notifyCregis）加对账补单（reconcileGateway）双保险
            $cg  = new CregisPayService();
            $pay = $cg->createCheckout(
                (string) $order['order_no'],
                (string) $fx['amount'],
                (string) $fx['currency'],
                (int) $order['user_id'],
                (string) config('cregis.notify_url'),
                $returnUrl !== '' ? $returnUrl : (string) (
                    $order['biz_type'] === 'vip'
                        ? config('cregis.return_url_vip')
                        : config('cregis.return_url')
                )
            );

            return [
                'system_ref' => (string) ($pay['cregis_id'] ?? ''),
                'pay_url'    => (string) ($pay['checkout_url'] ?? ''),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'aipowerpay') {
            // AIPowerPay 信用卡收银台：订单币种即通道币种，3DS 在网关页面内完成；
            // 到账靠异步回调（notifyAiPowerPay）加对账补单（reconcileGateway）双保险
            $user  = Db::connect('live_mysql')->table('lp_user')->where('id', (int) $order['user_id'])->find();
            $email = (string) ($user['email'] ?? '');
            $device = [];
            if (PHP_SAPI !== 'cli') {
                try {
                    $device = [
                        'client_ip'       => (string) request()->ip(),
                        'client_agent'    => (string) request()->header('user-agent', ''),
                        'client_language' => (string) request()->header('accept-language', ''),
                    ];
                } catch (\Throwable $e) {
                    $device = [];
                }
            }

            $ap = (new AiPowerPayService())->createOrder(
                (string) $order['order_no'],
                (string) $fx['amount'],
                (string) $fx['currency'],
                (int) $order['user_id'],
                $email,
                (string) config('aipowerpay.notify_url'),
                $returnUrl !== '' ? $returnUrl : (string) (
                    $order['biz_type'] === 'vip'
                        ? config('aipowerpay.return_url_vip')
                        : config('aipowerpay.return_url')
                ),
                $device
            );

            return [
                'system_ref' => (string) ($ap['gateway_id'] ?? ''),
                'pay_url'    => (string) ($ap['pay_url'] ?? ''),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'wisonpay') {
            $pay = (new WisonPayService())->createOrder(
                (string) $order['order_no'], (string) $fx['amount'],
                (int) $order['user_id'], strtoupper((string) $channel['gref']), $payer,
                ['method' => (string) ($payer['method'] ?? '')]
            );
            return [
                'system_ref' => $pay['gateway_id'],
                'pay_url' => $pay['pay_url'],
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'hisspay') {
            // HissPay 托管收银台：必须带真实付款人 IP（不能是服务器 IP）
            $clientIp = '';
            try {
                $clientIp = (string) request()->ip();
            } catch (\Throwable $e) {
            }
            if (!filter_var($clientIp, FILTER_VALIDATE_IP)) {
                throw new BusinessException(ResultCode::PARAM_ERROR, 'Unable to identify your network address. Please try again.');
            }
            $pay = (new HissPayService())->createOrder(
                (string) $order['order_no'],
                (string) $fx['amount'],
                (string) $fx['currency'],
                (int) $order['user_id'],
                $payer,
                $returnUrl !== '' ? $returnUrl : (string) (
                    $order['biz_type'] === 'vip'
                        ? config('hisspay.return_url_vip')
                        : config('hisspay.return_url')
                ),
                (string) ($channel['gref'] ?? ''),
                $clientIp
            );
            return [
                'system_ref' => $pay['gateway_id'],
                'pay_url'    => $pay['pay_url'],
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway === 'bitpay') {
            // BitPay 169 卡收银台：只要订单号 / 金额 / 描述 / 回跳地址，卡信息在收银台页填写
            $pay = (new BitPayService())->createCheckout(
                (string) $order['order_no'],
                BitPayService::cents((float) $fx['amount']),
                (string) ($channel['instructions'] ?? '') !== ''
                    ? (string) $channel['instructions']
                    : (string) ($order['biz_type'] === 'vip' ? 'Membership subscription' : 'AI companion coins'),
                (string) config('bitpay.notify_url'),
                $returnUrl !== '' ? $returnUrl : (string) (
                    $order['biz_type'] === 'vip'
                        ? config('bitpay.return_url_vip')
                        : config('bitpay.return_url')
                )
            );
            return [
                'system_ref' => $pay['gateway_id'],
                'pay_url'    => $pay['pay_url'],
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }
        if ($gateway !== 'starpay') {
            throw new BusinessException(
                ResultCode::PARAM_ERROR,
                '「' . $channel['name'] . '」尚未对接网关，请联系客服'
            );
        }

        $product = (string) $channel['gref'] !== '' ? (string) $channel['gref'] : (string) config('starpay.product');
        $gw = (new StarPayService())->createDeposit(
            (string) $order['order_no'],
            (string) $fx['amount'],
            $product,
            ['fiat_currency' => (string) $fx['currency']],
            $returnUrl !== '' ? $returnUrl : (string) config('starpay.return_url')
        );

        return [
            'system_ref' => (string) ($gw['system_ref'] ?? ''),
            'pay_url'    => (string) ($gw['payurl'] ?? ''),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 落库 + 调用网关下单，返回订单（含 pay_url）
     *
     * @param array $opt biz_type / vip_plan_id / return_url
     */
    private function createStarPayOrder(int $userId, int $tokens, string $amount, string $product, ?int $packageId, array $opt = []): array
    {
        $db      = Db::connect('live_mysql');
        $starPay = new StarPayService();
        $product = $product !== '' ? $product : (string) config('starpay.product');
        if (!$starPay->isProductEnabled($product)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '不支持的支付方式');
        }

        $now = date('Y-m-d H:i:s');
        $order = [
            'order_no'       => StrHelper::orderNo('RC'),
            'user_id'        => $userId,
            'pay_channel'    => 'starpay',
            'channel_id'     => 0,
            'package_id'     => $packageId,
            'biz_type'       => (string) ($opt['biz_type'] ?? 'coin'),
            'vip_plan_id'    => $opt['vip_plan_id'] ?? null,
            'chain_type'     => $product,
            'pay_amount'     => number_format((float) $amount, 2, '.', ''),
            'diamond_amount' => $tokens,
            'proof_image'    => '',
            'status'         => 0,
            'expire_at'      => date('Y-m-d H:i:s', time() + ((int) (config('starpay.expire_minutes') ?: 120)) * 60),
            'created_at'     => $now,
            'updated_at'     => $now,
        ];
        $db->table('lp_recharge_order')->insert($order);
        $this->rememberReturnOrigin((string) $order['order_no']);

        try {
            $gw = $starPay->createDeposit($order['order_no'], $order['pay_amount'], $product, [], (string) ($opt['return_url'] ?? ''));
        } catch (\Throwable $e) {
            $db->table('lp_recharge_order')->where('order_no', $order['order_no'])->update([
                'status'       => 3,
                'admin_remark' => $this->gatewayFailRemark($e),
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);
            throw $e;
        }

        $update = [
            'system_ref' => (string) ($gw['system_ref'] ?? ''),
            'pay_url'    => (string) ($gw['payurl'] ?? ''),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $db->table('lp_recharge_order')->where('order_no', $order['order_no'])->update($update);

        return array_merge($order, $update, ['product' => $product]);
    }

    /**
     * FlowPay 网关下单（收银台模式，返回 pay_url）
     *
     * @param array  $opt   biz_type / vip_plan_id / return_url
     * @param string $gcode 收单通道（前台用户自选），留空走默认通道
     */
    private function createFlowPayOrder(int $userId, int $tokens, string $amount, ?int $packageId, array $opt = [], string $gcode = ''): array
    {
        $db = Db::connect('live_mysql');
        $flowPay = new FlowPayService();
        if (!$flowPay->enabled()) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'FlowPay 支付方式未配置');
        }
        if (!$flowPay->switchOn()) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '信用卡支付当前已关闭');
        }
        $min = (float) config('flowpay.min_amount');
        if ((float) $amount < $min) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '订单金额低于网关最小支付金额 ' . number_format($min, 2));
        }

        // 先归一化通道（留空走默认，传入未开通的 gcode 直接拒绝），再落库
        $gcode = $flowPay->resolveChannel($gcode);

        $now = date('Y-m-d H:i:s');
        $order = [
            'order_no'       => StrHelper::orderNo('RC'),
            'user_id'        => $userId,
            'pay_channel'    => 'flowpay',
            'channel_id'     => 0,
            'package_id'     => $packageId,
            'biz_type'       => (string) ($opt['biz_type'] ?? 'coin'),
            'vip_plan_id'    => $opt['vip_plan_id'] ?? null,
            'chain_type'     => 'flowpay',
            'pay_gcode'      => $gcode,
            'pay_amount'     => number_format((float) $amount, 2, '.', ''),
            'diamond_amount' => $tokens,
            'proof_image'    => '',
            'status'         => 0,
            'expire_at'      => date('Y-m-d H:i:s', time() + ((int) (config('flowpay.expire_minutes') ?: 120)) * 60),
            'created_at'     => $now,
            'updated_at'     => $now,
        ];
        $db->table('lp_recharge_order')->insert($order);
        $this->rememberReturnOrigin((string) $order['order_no']);

        try {
            $gw = $flowPay->createOrder($order['order_no'], $order['pay_amount'], $gcode);
        } catch (\Throwable $e) {
            $db->table('lp_recharge_order')->where('order_no', $order['order_no'])->update([
                'status'       => 3,
                'admin_remark' => $this->gatewayFailRemark($e),
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);
            throw $e;
        }

        $update = [
            'system_ref' => (string) ($gw['order_sn'] ?? ''),
            'pay_url'    => (string) ($gw['payurl'] ?? ''),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $db->table('lp_recharge_order')->where('order_no', $order['order_no'])->update($update);

        return array_merge($order, $update, ['product' => 'flowpay']);
    }

    /**
     * star-pay / FlowPay 异步通知确认入账（幂等）
     *
     * 允许两种状态入账：
     *   status=0 待支付 —— 正常路径
     *   status=3 已关闭 —— 用户在有效期最后时刻付款、或回调/查单迟到时，订单已被
     *                     expireOrders() 关闭；网关既然确认收到钱就必须补上，
     *                     否则就是「用户付了钱不到账」
     * status=1（已入账）幂等返回；status=2（人工拒绝）不放行。
     */
    public function confirmByGateway(string $orderNo, string $systemRef = '', string $productRef = '', string $gateway = 'star-pay', array $wisonPayment = [], array $hissPayment = []): array
    {
        $db = Db::connect('live_mysql');

        $db->startTrans();
        try {
            $order = $db->table('lp_recharge_order')->where('order_no', $orderNo)->lock(true)->find();
            if (!$order) {
                $db->commit();
                throw new BusinessException(ResultCode::ORDER_NOT_FOUND);
            }

            if ($wisonPayment !== []) {
                WisonPayService::assertMatchesOrder($order, $wisonPayment);
            }
            if ($hissPayment !== []) {
                HissPayService::assertMatchesOrder($order, $hissPayment);
            }
            $status = (int) $order['status'];
            if ($status === 1) {
                $db->commit();
                return $order; // 已入账，幂等返回
            }
            if ($status !== 0 && $status !== 3) {
                $db->commit();
                return $order; // 已拒绝等状态不自动放行
            }

            $now    = date('Y-m-d H:i:s');
            $isVip  = (string) ($order['biz_type'] ?? 'coin') === 'vip';
            $late   = $status === 3 ? ' [订单已关闭后补单]' : '';
            $remark = ($isVip ? $gateway . ' 订阅到账 system_ref=' : $gateway . ' 自动到账 system_ref=')
                . $systemRef . ($productRef !== '' ? ' product_ref=' . $productRef : '') . $late;

            $db->table('lp_recharge_order')->where('id', $order['id'])->update([
                'status'         => 1,
                'paid_at'        => $now,
                'reviewed_at'    => $now,
                'pay_state'      => 1,
                'pay_checked_at' => $now,
                'system_ref'     => $systemRef !== '' ? $systemRef : (string) ($order['system_ref'] ?? ''),
                'admin_remark'   => $remark,
                'updated_at'     => $now,
            ]);

            // 结算：订阅单开通/顺延会员，充值单加代币
            $this->settleOrder($db, $order, $remark);

            $db->commit();
            $order['status'] = 1;
            // 服务端回传：充值 / 订阅成功（与浏览器端用同一个 event_id 去重）
            $this->sendCapiForOrder($order);
            return $order;
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    /**
     * 服务端回传充值 / 订阅事件到 Facebook（尽力而为，失败只记日志）
     */
    private function sendCapiForOrder(array $order): void
    {
        try {
            $userId = (int) ($order['user_id'] ?? 0);
            if ($userId <= 0) {
                return;
            }
            $db      = Db::connect('live_mysql');
            $user    = $db->table('lp_user')->where('id', $userId)->find();
            $profile = $db->table('lp_user_profile')->where('user_id', $userId)->find();
            $isVip   = (string) ($order['biz_type'] ?? 'coin') === 'vip';
            // 广告回传的价值统一按 USD：法币单 pay_amount 是本币实付，取折算前的原始标价
            $usdValue = (float) ($order['usd_amount'] ?? 0);
            if ($usdValue <= 0) {
                $usdValue = (float) ($order['pay_amount'] ?? 0);
            }

            FbCapiService::send($isVip ? 'subscribe' : 'recharge', [
                'email'    => (string) ($user['email'] ?? ''),
                'user_id'  => (string) $userId,
                'ip'       => (string) ($profile['last_login_ip'] ?? ''),
                'px'       => (string) ($user['reg_px'] ?? ''),
                'domain'   => (string) ($user['reg_domain'] ?? ''),
                'event_id' => (string) ($order['order_no'] ?? ''),
                'value'    => $usdValue,
                'currency' => 'USD',
            ]);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('[capi] 订单回传异常 order=' . ($order['order_no'] ?? '') . ' err=' . $e->getMessage());
        }
    }

    /**
     * 网关订单查单补单：回调丢失时的兜底
     *
     * 回调URL不通、网关重试耗尽、用户在收银台付完直接关页面……都会让订单停在待支付，
     * 最后被 expireOrders() 关掉，用户钱付了不到账。这里周期性主动找网关对账：
     * 网关确认已付款就补入账（confirmByGateway 幂等），否则什么都不做。
     *
     * 由 recharge:scan 每分钟调用。
     *
     * 顺带把网关查单结果写进 pay_state（1 已支付 / 2 未支付），
     * 让后台能分清「未支付过期」和「已支付但没入账」。
     *
     * @return array{checked:int, recovered:int, failed:int, skipped:int, unpaid:int}
     */
    public function reconcileGateway(int $staleMinutes = 5, int $limit = 50): array
    {
        $db  = Db::connect('live_mysql');
        $now = time();

        $rows = $db->table('lp_recharge_order')
            ->whereIn('pay_channel', ['flowpay', 'starpay', 'mkpay', 'mkpay_vn', 'mkpay_mx', 'mkpay_in', 'cregis', 'aipowerpay', 'wisonpay', 'sjhsll', 'hisspay'])
            ->whereIn('status', [0, 3])
            // 刚下完单还没付款的不用查；超过 7 天的直接放弃，避免每分钟白查历史单
            ->where('created_at', '<', date('Y-m-d H:i:s', $now - max(1, $staleMinutes) * 60))
            ->where('created_at', '>', date('Y-m-d H:i:s', $now - 7 * 86400))
            ->order('id', 'asc')
            ->limit($limit)
            ->select()->toArray();

        $stat = ['checked' => 0, 'recovered' => 0, 'failed' => 0, 'skipped' => 0, 'unpaid' => 0];
        if (!$rows) {
            return $stat;
        }

        // 下单就被网关拒掉的单（remark 里记了失败原因）不必再查
        $rows = array_values(array_filter($rows, static function (array $r): bool {
            return !str_starts_with((string) ($r['admin_remark'] ?? ''), '网关下单失败');
        }));
        if (!$rows) {
            return $stat;
        }

        // star-pay 支持批量查单（一次最多 20 笔），先一次性拿回状态
        // $starStates[order_no] = ['paid' => bool, 'system_ref' => string]
        $starStates = [];
        $starRefs   = [];
        foreach ($rows as $r) {
            if ((string) $r['pay_channel'] === 'starpay') {
                $starRefs[] = (string) $r['order_no'];
            }
        }
        if ($starRefs) {
            foreach (array_chunk($starRefs, 20) as $chunk) {
                try {
                    foreach ((new StarPayService())->queryOrders($chunk) as $item) {
                        $ref = (string) ($item['merchant_ref'] ?? '');
                        if ($ref === '') {
                            continue;
                        }
                        $starStates[$ref] = [
                            'paid'       => (int) ($item['status'] ?? 0) === 1,
                            'system_ref' => (string) ($item['system_ref'] ?? ''),
                        ];
                    }
                } catch (\Throwable $e) {
                    Log::error('[recharge:reconcile] star-pay 批量查单失败：' . $e->getMessage());
                }
            }
        }

        /** @var FlowPayService $flowPay */
        $flowPay = null;
        foreach ($rows as $r) {
            $stat['checked']++;
            $orderNo = (string) $r['order_no'];

            try {
                if ((string) $r['pay_channel'] === 'starpay') {
                    if (!isset($starStates[$orderNo])) {
                        continue; // 网关没返回这笔，支付状态仍未知，不动
                    }
                    if (!$starStates[$orderNo]['paid']) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                        continue;
                    }
                    // 先把支付状态落成「已支付」再补单：万一补单抛错，
                    // 后台也能看到「已支付但订单没入账」，而不是什么都查不到
                    $this->markPayChecked((int) $r['id'], 1);
                    $this->confirmByGateway($orderNo, $starStates[$orderNo]['system_ref'], '', 'star-pay(查单补单)');
                    $stat['recovered']++;
                    Log::info('[recharge:reconcile] star-pay 补单成功 ' . $orderNo);
                    continue;
                }

                if ((string) $r['pay_channel'] === 'mkpay') {
                    // MKPay 无批量查单，逐笔查（文档明确查单返回不验签）
                    $mk = new MkPayService();
                    if (!$mk->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $res    = $mk->queryOrder($orderNo);
                    $status = (string) ($res['status'] ?? '');
                    if (MkPayService::isSuccess($status)) {
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, (string) ($res['orderId'] ?? ''), '', 'MKPay(查单补单)');
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] MKPay 补单成功 ' . $orderNo);
                        continue;
                    }
                    if (MkPayService::isFailed($status)) {
                        // 02 失败 / 03 超时：终态未付，明确落「未支付」；00/06/90/99 处理中不动
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'mkpay_vn') {
                    // 越南版：按商户订单号查单，以 status_code 为准（2 成功 / 3,4,6 终态失败）
                    $vn = new MkPayVnService();
                    if (!$vn->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $res  = $vn->queryOrder($orderNo);
                    $code = (int) ($res['status_code'] ?? 0);
                    if (MkPayVnService::isSuccess($code)) {
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, (string) ($res['pay_order_id'] ?? ''), '', 'MKPay-VN(查单补单)');
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] MKPay-VN 补单成功 ' . $orderNo);
                        continue;
                    }
                    if (MkPayVnService::isFailed($code)) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'mkpay_mx') {
                    // 墨西哥版：按商户订单号查单，以 status_code 为准（2 成功 / 3,4,6 终态失败）
                    $mx = new MkPayMxService();
                    if (!$mx->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $res  = $mx->queryOrder($orderNo);
                    $code = (int) ($res['status_code'] ?? 0);
                    if (MkPayMxService::isSuccess($code)) {
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, (string) ($res['pay_order_id'] ?? ''), '', 'MKPay-MX(查单补单)');
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] MKPay-MX 补单成功 ' . $orderNo);
                        continue;
                    }
                    if (MkPayMxService::isFailed($code)) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'mkpay_in') {
                    // 印度版：按商户订单号查单，以 status_code 为准（2 成功 / 3,4,6 终态失败）
                    $in = new MkPayInService();
                    if (!$in->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $res  = $in->queryOrder($orderNo);
                    $code = (int) ($res['status_code'] ?? 0);
                    if (MkPayInService::isSuccess($code)) {
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, (string) ($res['pay_order_id'] ?? ''), '', 'MKPay-IN(查单补单)');
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] MKPay-IN 补单成功 ' . $orderNo);
                        continue;
                    }
                    if (MkPayInService::isFailed($code)) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'sjhsll') {
                    // 铭森支付：按商户订单号查单，trade_state=SUCCESS 已支付 / NOTPAY 未支付
                    $sj = new SjhsllPayService();
                    if (!$sj->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $res = $sj->queryOrder($orderNo);
                    if (SjhsllPayService::isPaid($res)) {
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, (string) ($res['transaction_id'] ?? ''), '', '铭森支付(查单补单)');
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] 铭森支付 补单成功 ' . $orderNo);
                        continue;
                    }
                    if (SjhsllPayService::isUnpaid($res)) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'cregis') {
                    // Cregis：按 cregis_id 查单，paid / paid_over 视为已付款，expired / canceled 落未支付
                    $cg = new CregisPayService();
                    if (!$cg->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $ref = (string) ($r['system_ref'] ?? '');
                    if ($ref === '') {
                        $stat['skipped']++;
                        continue;
                    }
                    $res = $cg->queryOrder($ref);
                    if (CregisPayService::isPaid((string) $res['status'])) {
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, $ref, (string) $res['tx_id'], 'Cregis(查单补单)');
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] Cregis 补单成功 ' . $orderNo);
                        continue;
                    }
                    if (CregisPayService::isClosed((string) $res['status'])) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'aipowerpay') {
                    // AIPowerPay：按商户订单号查单，PAY_SUCCESS 视为已付款
                    $ap = new AiPowerPayService();
                    if (!$ap->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $res = $ap->queryOrder($orderNo);
                    if (AiPowerPayService::isPaid((string) $res['status'])) {
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, (string) $res['id'], '', 'AIPowerPay(查单补单)');
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] AIPowerPay 补单成功 ' . $orderNo);
                        continue;
                    }
                    if (AiPowerPayService::isFailed((string) $res['status'])) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'wisonpay') {
                    $wp = new WisonPayService();
                    if (!$wp->enabled() || empty($r['system_ref'])) {
                        $stat['skipped']++;
                        continue;
                    }
                    $payment = $wp->queryOrder(
                        (string) $r['system_ref'],
                        $orderNo,
                        WisonPayService::regionOfCurrency((string) ($r['pay_currency'] ?? ''))
                    );
                    if ((string) $payment['code'] === '0') {
                        $this->confirmByGateway($orderNo, (string) $payment['order_id'], '', 'WisonPay(查单补单)', $payment);
                        $stat['recovered']++;
                    } elseif ((string) $payment['code'] === '1') {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'hisspay') {
                    // HissPay：按商户订单号查单，payStatus=1 已收款，2 / FAILED 明确失败
                    $hp = new HissPayService();
                    if (!$hp->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $payment = $hp->queryOrder($orderNo);
                    if (HissPayService::isPaid($payment)) {
                        $payment['status']  = '1';
                        $payment['_appId']  = (string) config('hisspay.app_id');
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, (string) ($payment['orderNo'] ?? ''), '', 'HissPay(查单补单)', [], $payment);
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] HissPay 补单成功 ' . $orderNo);
                    } elseif (HissPayService::isFailed($payment)) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                if ((string) $r['pay_channel'] === 'bitpay') {
                    // BitPay 169：按商户订单号查会话/订单状态，PAID 才入账
                    $bp = new BitPayService();
                    if (!$bp->enabled()) {
                        $stat['skipped']++;
                        continue;
                    }
                    $payment = $bp->query($orderNo);
                    if (BitPayService::isPaid($payment)) {
                        $payment['merchantOrderId'] = $orderNo;
                        $payment['_appId'] = (string) config('bitpay.app_id');
                        $this->markPayChecked((int) $r['id'], 1);
                        $this->confirmByGateway($orderNo, (string) ($payment['orderId'] ?? ''), '', 'BitPay(查单补单)', [], $payment);
                        $stat['recovered']++;
                        Log::info('[recharge:reconcile] BitPay 补单成功 ' . $orderNo);
                    } elseif (BitPayService::isFailed($payment)) {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }

                $flowPay = $flowPay ?: new FlowPayService();
                if (!$flowPay->enabled()) {
                    $stat['skipped']++;
                    continue;
                }
                $res = $flowPay->queryOrder($orderNo);
                // 实测：查单接口里 trade_state 恒为 notpay、pay_time 恒为 0（网关没维护这两个字段），
                // 真正标记「已支付」的是 status=success，所以以它为准；trade_state=success 也一并认。
                $trade  = (string) ($res['trade_state'] ?? '');
                $ostate = (string) ($res['status'] ?? '');
                if ($trade !== 'success' && $ostate !== 'success') {
                    // 只有网关明确给了「未支付」才落这个状态，拿不到结论时保持未知
                    if ($trade === 'notpay' || $ostate === 'pending') {
                        $this->markPayChecked((int) $r['id'], 2);
                        $stat['unpaid']++;
                    }
                    continue;
                }
                $this->markPayChecked((int) $r['id'], 1);
                $this->confirmByGateway($orderNo, (string) ($res['transaction_id'] ?? ''), '', 'FlowPay(查单补单)');
                $stat['recovered']++;
                Log::info('[recharge:reconcile] FlowPay 补单成功 ' . $orderNo);
            } catch (\Throwable $e) {
                $stat['failed']++;
                Log::error('[recharge:reconcile] ' . $orderNo . ' 查单失败：' . $e->getMessage());
            }
        }

        return $stat;
    }

    /**
     * 记录支付状态（0 未确认 / 1 已支付 / 2 未支付）
     *
     * 已是「已支付」的不允许被后续查单覆盖回未支付（钱到账是终态）。
     */
    public function markPayChecked(int $orderId, int $payState): void
    {
        $db    = Db::connect('live_mysql');
        $order = $db->table('lp_recharge_order')->where('id', $orderId)->field('id, pay_state')->find();
        if (!$order) {
            return;
        }
        if ((int) $order['pay_state'] === 1 && $payState !== 1) {
            return;
        }

        $db->table('lp_recharge_order')->where('id', $orderId)->update([
            'pay_state'      => $payState,
            'pay_checked_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 网关明确失败通知：只写支付状态和备注，不入账也不关闭订单
     * （成功回调迟到时仍按 confirmByGateway 正常补单）
     */
    public function markGatewayFailed(string $orderNo, string $remark): void
    {
        $db    = Db::connect('live_mysql');
        $order = $db->table('lp_recharge_order')->where('order_no', $orderNo)->find();
        if (!$order || (int) $order['status'] !== 0) {
            return;
        }
        $db->table('lp_recharge_order')->where('id', $order['id'])->update([
            'pay_state'      => 2,
            'pay_checked_at' => date('Y-m-d H:i:s'),
            'admin_remark'   => mb_substr($remark, 0, 240),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 未匹配（待人工处理）的链上转账
     */
    public function unmatchedCallbacks(int $limit = 50): array
    {
        return Db::connect('live_mysql')->table('lp_payment_callback_log')
            ->where('verify_status', 0)
            ->order('id', 'desc')
            ->limit($limit)
            ->select()->toArray();
    }

    /**
     * 把某条链上回调标记为已人工处理（verify_status 2=已忽略）
     */
    public function markCallbackHandled(int $id): void
    {
        Db::connect('live_mysql')->table('lp_payment_callback_log')
            ->where('id', $id)
            ->update(['verify_status' => 2]);
    }

    /**
     * 为一条未匹配的链上转账找「可能对应的订单」
     *
     * 匹配口径：同一渠道 + 金额完全相同 + 下单时间落在到账前 2 小时 ~ 到账后 1 小时，
     * 且订单是待审核或已关闭（已关闭说明过期才到账，正是要补单的典型场景）。
     * 只用于给运营提示，不做任何自动入账。
     */
    public function callbackCandidates(array $callback, int $limit = 3): array
    {
        $gateway = (string) ($callback['gateway'] ?? '');
        $amount  = (string) ($callback['amount'] ?? '');
        $ts      = (int) ($callback['block_timestamp'] ?? 0);
        if ($gateway === '' || $amount === '' || $ts <= 0) {
            return [];
        }

        $db = Db::connect('live_mysql');
        $channelIds = $db->table('lp_recharge_channel')->where('type', $gateway)->column('id');
        if (!$channelIds) {
            return [];
        }

        return $db->table('lp_recharge_order')
            ->whereIn('channel_id', $channelIds)
            ->where('pay_amount', $amount)
            ->whereIn('status', [0, 3])
            ->where('created_at', '>=', date('Y-m-d H:i:s', $ts - 7200))
            ->where('created_at', '<=', date('Y-m-d H:i:s', $ts + 3600))
            ->field('id, order_no, user_id, status, pay_amount, diamond_amount, created_at')
            ->order('id', 'asc')
            ->limit($limit)
            ->select()->toArray();
    }

    /**
     * 收款地址合法性检查，返回错误原因（'' 表示合法）
     *
     * 线上就踩过这个坑：USDT-TRC20 渠道填了一个 base58check 校验和不通过的地址，
     * 钱包会直接拒绝转账，链上扫链接口也一律报「not a valid address」，
     * 但因为异常被吞掉，表面看不出问题——所以这里做前置校验。
     */
    public static function addressError(string $type, string $address): string
    {
        $addr = trim($address);
        if ($addr === '') {
            return '未填写收款地址';
        }

        switch (self::ADDR_FAMILY[$type] ?? '') {
            case 'evm':
                if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $addr)) {
                    return 'EVM 地址格式不对（应为 0x 开头的 42 位十六进制）';
                }
                if (preg_match('/^0x0{40}$/i', $addr)) {
                    return '不能使用全 0 占位地址，请填真实收款地址';
                }
                return '';

            case 'tron':
                if (!str_starts_with($addr, 'T') || strlen($addr) !== 34) {
                    return 'TRON 地址应以 T 开头且共 34 位';
                }
                return self::base58checkValid($addr)
                    ? ''
                    : 'TRON 地址 base58 校验和不通过（地址被改动过），钱包会拒绝转账，请核对后重填';

            case 'solana':
                return preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $addr)
                    ? ''
                    : 'Solana 地址格式不对（应为 32~44 位 base58）';

            case 'bitcoin':
                return preg_match('/^(bc1[a-z0-9]{25,62}|[13][1-9A-HJ-NP-Za-km-z]{25,34})$/', $addr)
                    ? ''
                    : 'BTC 地址格式不对（应为 bc1 开头或 1/3 开头）';

            case 'litecoin':
                return preg_match('/^(ltc1[a-z0-9]{25,62}|[LM3][1-9A-HJ-NP-Za-km-z]{25,34})$/', $addr)
                    ? ''
                    : 'LTC 地址格式不对（应为 ltc1 或 L/M 开头）';

            case 'bitcoincash':
                return preg_match('/^(bitcoincash:)?[qp][a-z0-9]{25,62}$/i', $addr)
                    ? ''
                    : 'BCH 地址格式不对（CashAddr 应以 bitcoincash: 或 q/p 开头）';

            case 'dogecoin':
                return preg_match('/^D[1-9A-HJ-NP-Za-km-z]{33}$/', $addr)
                    ? ''
                    : 'DOGE 地址格式不对（应以 D 开头且共 34 位）';

            case 'xrp':
                return preg_match('/^r[1-9A-HJ-NP-Za-km-z]{24,34}$/', $addr)
                    ? ''
                    : 'XRP 地址格式不对（应以 r 开头）';

            case 'ton':
                return preg_match('/^(EQ|UQ|kQ|0Q)[A-Za-z0-9_-]{46}$/', $addr)
                    ? ''
                    : 'TON 地址格式不对（应为 EQ/UQ 开头的 48 位）';
        }

        return '';
    }

    /**
     * TRON base58check 地址校验（25 字节：0x41 版本 + 20 字节地址 + 4 字节校验和）
     */
    private static function base58checkValid(string $s): bool
    {
        $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $num      = '0';
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $pos = strpos($alphabet, $s[$i]);
            if ($pos === false) {
                return false;
            }
            $num = bcadd(bcmul($num, '58'), (string) $pos);
        }

        $bin = '';
        while (bccomp($num, '0') > 0) {
            $bin = chr((int) bcmod($num, '256')) . $bin;
            $num = bcdiv($num, '256', 0);
        }
        for ($i = 0, $n = strlen($s); $i < $n && $s[$i] === '1'; $i++) {
            $bin = "\x00" . $bin;
        }

        if (strlen($bin) !== 25 || $bin[0] !== "\x41") {
            return false;
        }
        $expect = substr(hash('sha256', hash('sha256', substr($bin, 0, 21), true), true), 0, 4);

        return hash_equals($expect, substr($bin, 21));
    }

    private function creditDiamond($db, int $userId, float $amount, int $bizId, string $remark = '管理员审核充值'): void
    {
        $wallet = $db->table('lp_wallet_account')
            ->where('user_id', $userId)->lock(true)->find();

        if (!$wallet) {
            $db->table('lp_wallet_account')->insert([
                'user_id' => $userId, 'diamond_balance' => 0.00, 'status' => 1,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $balanceBefore = 0.00;
        } else {
            $balanceBefore = (float)$wallet['diamond_balance'];
        }

        $balanceAfter = bcadd((string)$balanceBefore, (string)$amount, 2);
        $db->table('lp_wallet_account')
            ->where('user_id', $userId)->update([
                'diamond_balance' => $balanceAfter, 'updated_at' => date('Y-m-d H:i:s'),
            ]);

        $db->table('lp_wallet_ledger')->insert([
            'user_id' => $userId, 'biz_type' => 'recharge', 'direction' => 1,
            'asset_type' => 'diamond', 'amount' => $amount,
            'balance_before' => $balanceBefore, 'balance_after' => $balanceAfter,
            'biz_id' => $bizId, 'remark' => $remark, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
