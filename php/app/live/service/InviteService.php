<?php
declare(strict_types=1);

namespace app\live\service;

use app\common\exception\BusinessException;
use app\common\web\ResultCode;
use think\facade\Db;
use think\facade\Log;

/**
 * 邀请好友（Affiliate Program / Inviter 页）
 *
 * 规则：
 *   1. 每个用户有唯一「邀请码」（自定义短码），邀请链接 = https://<站点>/?code=<邀请码>
 *   2. 好友通过邀请链接注册 → 落 lp_invite_record 绑定邀请关系
 *   3. 好友首次成为高级会员（VIP 生效）→ 邀请人与被邀请人各得 invite_reward_tokens 个代币（默认 100），每次邀请只发一次
 *   4. 好友每次充值成功 → 直接邀请人（一级）按实付 USD × 返佣比例拿代币佣金；比例支持全局 + 单人专属
 */
final class InviteService
{
    /** 邀请人奖励流水类型 */
    public const BIZ_INVITER = 'invite_reward';
    /** 被邀请人奖励流水类型 */
    public const BIZ_INVITEE = 'invite_bonus';
    /** 充值佣金流水类型 */
    public const BIZ_RECHARGE_COMMISSION = 'invite_recharge_commission';

    /** 联盟计划：Revenue Share / CPA（CPA 每个被邀请人只结算一次） */
    public const PLAN_RS  = 'rs';
    public const PLAN_CPA = 'cpa';
    public const KIND_RS  = 'rs';
    public const KIND_CPA = 'cpa';

    private const CODE_LEN = 6;
    /** 去掉易混的 l / o / 0 / 1 */
    private const CODE_ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';

    /**
     * 单边奖励代币数（运营可在 lp_platform_config 里改 invite_reward_tokens）
     */
    public static function rewardTokens(): float
    {
        return max(0.0, (float) WalletService::config('invite_reward_tokens', '100'));
    }

    /**
     * 全局充值返佣比例（0~1，运营在后台「广告渠道配置」里改，0 = 关闭）
     */
    public static function globalRechargeRate(): float
    {
        return max(0.0, min(1.0, (float) WalletService::config('invite_recharge_rate', '0')));
    }

    /**
     * 新版联盟计划开关（kiss 首发；其他站点保持旧口径）
     */
    public static function v2Enabled(): bool
    {
        return WalletService::config('affiliate_v2_enabled', '0') === '1';
    }

    public static function rsRate(): float
    {
        return max(0.0, min(1.0, (float) WalletService::config('affiliate_rs_rate', '0.30')));
    }

    /**
     * 当前计划：rs（30% 复购返佣）/ cpa（首单固定佣金）
     */
    public function planForUser(int $userId): string
    {
        if ($userId <= 0) {
            return self::PLAN_RS;
        }
        try {
            $plan = (string) Db::connect('live_mysql')->table('lp_user')
                ->where('id', $userId)->value('affiliate_plan');
        } catch (\Throwable $e) {
            return self::PLAN_RS;
        }

        return $plan === self::PLAN_CPA ? self::PLAN_CPA : self::PLAN_RS;
    }

    /**
     * 只影响之后新绑定的好友；已绑定关系保留当时的 plan / rate 快照。
     */
    public function setPlan(int $userId, string $plan): array
    {
        $plan = strtolower(trim($plan));
        if (!in_array($plan, [self::PLAN_RS, self::PLAN_CPA], true)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid commission plan.');
        }

        Db::connect('live_mysql')->table('lp_user')->where('id', $userId)
            ->update(['affiliate_plan' => $plan, 'updated_at' => date('Y-m-d H:i:s')]);

        return ['plan' => $plan, 'rs_rate' => round($this->effectiveRsRate($userId) * 100, 2)];
    }

    /**
     * CPA 首单档位：金额取实付 USD（不含赠送/订阅/人工补币）
     *
     * @return array{0:float,1:string} [佣金 USD, 档位说明]
     */
    public static function cpaTier(float $payUsd): array
    {
        if ($payUsd >= 299.99) {
            return [200.0, '$299.99+'];
        }
        if ($payUsd >= 199.99) {
            return [110.0, '$199.99–$299.98'];
        }
        if ($payUsd >= 99.99) {
            return [50.0, '$99.99–$199.98'];
        }
        if ($payUsd >= 49.99) {
            return [20.0, '$49.99–$99.98'];
        }

        return [0.0, 'Under $49.99'];
    }

    /**
     * Revenue Share 阶梯：邀请人数越多，后续充值返佣比例越高。
     * 只按已绑定（注册成功）的好友数计算，不影响历史已结算佣金。
     */
    public static function rsTiers(): array
    {
        return [
            ['min' => 1,  'max' => 9,    'rate' => 30.0, 'label' => '1–9 friends'],
            ['min' => 10, 'max' => 19,   'rate' => 35.0, 'label' => '10–19 friends'],
            ['min' => 20, 'max' => 49,   'rate' => 40.0, 'label' => '20–49 friends'],
            ['min' => 50, 'max' => null, 'rate' => 50.0, 'label' => '50+ friends'],
        ];
    }

    public static function rsRateForCount(int $count): float
    {
        if ($count >= 50) {
            return 0.50;
        }
        if ($count >= 20) {
            return 0.40;
        }
        if ($count >= 10) {
            return 0.35;
        }

        return 0.30;
    }

    public static function rsTierLabel(int $count): string
    {
        if ($count >= 50) {
            return '50+ friends';
        }
        if ($count >= 20) {
            return '20–49 friends';
        }
        if ($count >= 10) {
            return '10–19 friends';
        }

        return 'Under 10 friends';
    }

    public function invitedCount(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            return (int) Db::connect('live_mysql')->table('lp_invite_record')
                ->where('inviter_id', $userId)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 新版有效比例：按邀请人数取阶梯；旧的 invite_recharge_rate 只服务 flag-off 旧口径。
     */
    public function effectiveRsRate(int $inviterId): float
    {
        if (!self::v2Enabled()) {
            return $this->rechargeRate($inviterId);
        }

        return self::rsRateForCount($this->invitedCount($inviterId));
    }

    /**
     * 某邀请人的充值返佣比例：优先个人专属比例，未设置（NULL）时用全局
     */
    public function rechargeRate(int $inviterId): float
    {
        if ($inviterId > 0) {
            $custom = Db::connect('live_mysql')->table('lp_user')
                ->where('id', $inviterId)->value('invite_recharge_rate');
            if ($custom !== null && $custom !== '') {
                return max(0.0, min(1.0, (float) $custom));
            }
        }

        return self::globalRechargeRate();
    }

    /**
     * 我的邀请码：没有就生成一个（并发下以库里最终值为准）
     */
    public function ensureCode(int $userId): string
    {
        $db   = Db::connect('live_mysql');
        $code = (string) $db->table('lp_user')->where('id', $userId)->value('invite_code');
        if ($code !== '') {
            return $code;
        }

        for ($i = 0; $i < 5; $i++) {
            $candidate = $this->randomCode();
            if ($db->table('lp_user')->where('invite_code', $candidate)->find()) {
                continue;
            }
            $db->table('lp_user')->where('id', $userId)->whereNull('invite_code')
                ->update(['invite_code' => $candidate]);

            $saved = (string) $db->table('lp_user')->where('id', $userId)->value('invite_code');
            if ($saved !== '') {
                return $saved;
            }
        }

        throw new BusinessException(ResultCode::SERVER_ERROR, '邀请码生成失败，请重试');
    }

    /**
     * 邀请页数据：我的邀请码 + 收益统计 + 邀请记录
     */
    public function overview(int $userId): array
    {
        $code = $this->ensureCode($userId);
        $db   = Db::connect('live_mysql');

        $row = $db->table('lp_invite_record')
            ->where('inviter_id', $userId)
            ->field('COUNT(*) AS invited_count,
                     SUM(CASE WHEN premium_at IS NOT NULL THEN 1 ELSE 0 END) AS premium_friends,
                     SUM(reward_tokens) AS total_earned')
            ->find() ?: [];

        $v2 = self::v2Enabled();

        $recordFields = 'ir.registered_at, ir.premium_at, ir.reward_tokens, u.nickname, u.avatar';
        if ($v2) {
            $recordFields .= ', ir.affiliate_plan, ir.rs_rate, ir.cpa_amount_usd, ir.cpa_awarded_at';
        }

        $records = $db->table('lp_invite_record')->alias('ir')
            ->leftJoin('lp_user u', 'u.id = ir.invitee_id')
            ->where('ir.inviter_id', $userId)
            ->field($recordFields)
            ->order('ir.id', 'desc')
            ->limit(20)
            ->select()->toArray();

        $items = [];
        foreach ($records as $record) {
            $nickname = trim((string) ($record['nickname'] ?? ''));
            $items[] = [
                'nickname'      => $nickname !== '' ? $nickname : 'Friend',
                'avatar'        => (string) ($record['avatar'] ?? ''),
                'registered_at' => (string) ($record['registered_at'] ?? ''),
                'premium_at'    => (string) ($record['premium_at'] ?? ''),
                'reward_tokens' => (float) ($record['reward_tokens'] ?? 0),
                'plan'          => (string) ($record['affiliate_plan'] ?? self::PLAN_RS),
                'rs_rate'       => round((float) ($record['rs_rate'] ?? self::rsRate()) * 100, 2),
                'cpa_amount_usd'=> (float) ($record['cpa_amount_usd'] ?? 0),
                'cpa_paid'      => !empty($record['cpa_awarded_at']),
            ];
        }

        // 充值佣金：累计发放 + 明细（只统计我作为邀请人的记录）
        $commissionStat = $db->table('lp_invite_commission')
            ->where('inviter_id', $userId)
            ->field("COUNT(*) AS orders, COUNT(DISTINCT invitee_id) AS friends, SUM(tokens) AS tokens, SUM(cash_usd) AS cash_usd, SUM(CASE WHEN asset = 'cash' THEN 1 ELSE 0 END) AS cash_orders")
            ->find() ?: [];

        $commissionFields = 'ic.created_at, ic.pay_usd, ic.rate, ic.tokens, ic.asset, ic.cash_usd, u.nickname, u.avatar';
        if ($v2) {
            $commissionFields .= ', ic.kind, ic.hold_days';
        }

        $commissionRows = $db->table('lp_invite_commission')->alias('ic')
            ->leftJoin('lp_user u', 'u.id = ic.invitee_id')
            ->where('ic.inviter_id', $userId)
            ->field($commissionFields)
            ->order('ic.id', 'desc')
            ->limit(20)
            ->select()->toArray();

        $commissions = [];
        foreach ($commissionRows as $item) {
            $nickname = trim((string) ($item['nickname'] ?? ''));
            $commissions[] = [
                'nickname'   => $nickname !== '' ? $nickname : 'Friend',
                'avatar'     => (string) ($item['avatar'] ?? ''),
                'pay_usd'    => (float) ($item['pay_usd'] ?? 0),
                'rate'       => round((float) ($item['rate'] ?? 0) * 100, 2),
                'tokens'     => (float) ($item['tokens'] ?? 0),
                'asset'      => (string) (($item['asset'] ?? 'token') === 'cash' ? 'cash' : 'token'),
                'cash_usd'   => (float) ($item['cash_usd'] ?? 0),
                'kind'       => (string) (($item['kind'] ?? self::KIND_RS) === self::KIND_CPA ? self::KIND_CPA : self::KIND_RS),
                'hold_days'  => (int) ($item['hold_days'] ?? 0),
                'created_at' => (string) ($item['created_at'] ?? ''),
            ];
        }

        $tokenBalance = 0.0;
        try {
            $tokenBalance = (float) (new WalletService())->balance($userId);
        } catch (\Throwable $e) {
            Log::info('[invite] 读取代币余额失败 uid=' . $userId . ' err=' . $e->getMessage());
        }

        $plan = $v2 ? $this->planForUser($userId) : self::PLAN_RS;

        return [
            'code'               => $code,
            'reward_tokens'      => self::rewardTokens(),
            'affiliate_v2'       => $v2,
            'plan'               => $plan,
            'rs_rate'            => round(($v2 ? $this->effectiveRsRate($userId) : $this->rechargeRate($userId)) * 100, 2),
            'rs_tier'            => $v2 ? self::rsTierLabel((int) ($row['invited_count'] ?? 0)) : '',
            'rs_tiers'           => self::rsTiers(),
            'cpa_tiers'          => [
                ['min' => 0,     'max' => 49.98,  'amount' => 0,   'label' => 'Under $49.99'],
                ['min' => 49.99, 'max' => 99.98,  'amount' => 20,  'label' => '$49.99–$99.98'],
                ['min' => 99.99, 'max' => 199.98, 'amount' => 50,  'label' => '$99.99–$199.98'],
                ['min' => 199.99,'max' => 299.98, 'amount' => 110, 'label' => '$199.99–$299.98'],
                ['min' => 299.99,'max' => null,   'amount' => 200, 'label' => '$299.99+'],
            ],
            'invited_count'      => (int) ($row['invited_count'] ?? 0),
            'premium_friends'    => (int) ($row['premium_friends'] ?? 0),
            'total_earned'       => (float) ($row['total_earned'] ?? 0),
            'recharge_rate'      => round($this->rechargeRate($userId) * 100, 2),
            'commission_tokens'  => (float) ($commissionStat['tokens'] ?? 0),
            'commission_orders'  => (int) ($commissionStat['orders'] ?? 0),
            'commission_friends' => (int) ($commissionStat['friends'] ?? 0),
            'commission_cash_usd' => (float) ($commissionStat['cash_usd'] ?? 0),
            'commission_cash_orders' => (int) ($commissionStat['cash_orders'] ?? 0),
            'token_balance'      => $tokenBalance,
            'payout_mode'        => $v2 ? 'cash' : (InviteCashService::enabled() ? (new InviteCashService())->mode($userId) : 'token'),
            // 现金账户仅在开关打开（当前 kiss）时才查询，其他站点不建表也不受影响
            'cash'               => InviteCashService::enabled() ? (new InviteCashService())->overview($userId) : ['enabled' => false],
            'activity'           => $v2 ? $this->activity(10) : [],
            'commissions'        => $commissions,
            'records'            => $items,
        ];
    }

    /**
     * 全站最近的真实返佣（只暴露国家码与金额，不暴露用户身份）
     */
    private function activity(int $limit = 10): array
    {
        try {
            $rows = Db::connect('live_mysql')->table('lp_invite_commission')->alias('ic')
                ->leftJoin('lp_user_profile p', 'p.user_id = ic.invitee_id')
                ->where('ic.asset', 'cash')
                ->where('ic.cash_usd', '>', 0)
                ->field('ic.pay_usd, ic.cash_usd, ic.kind, ic.created_at, p.country_code')
                ->order('ic.id', 'desc')
                ->limit(max(1, min(20, $limit)))
                ->select()->toArray();
        } catch (\Throwable $e) {
            Log::info('[invite] 读取动态失败: ' . $e->getMessage());
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $cc = strtoupper(trim((string) ($row['country_code'] ?? '')));
            if (!preg_match('/^[A-Z]{2}$/', $cc)) {
                $cc = '';
            }
            $out[] = [
                'country'    => $cc,
                'amount'     => round((float) ($row['cash_usd'] ?? 0), 2),
                'pay_usd'    => round((float) ($row['pay_usd'] ?? 0), 2),
                'kind'       => (string) (($row['kind'] ?? self::KIND_RS) === self::KIND_CPA ? self::KIND_CPA : self::KIND_RS),
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * 自定义邀请码（3-25 位小写字母 / 数字 / 连字符，全局唯一）
     */
    public function saveCode(int $userId, string $slug): array
    {
        $slug = strtolower(trim($slug));
        if (!preg_match('/^[a-z0-9-]{3,25}$/', $slug)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invite link can only contain letters, numbers and hyphens (3-25 characters).');
        }

        $db    = Db::connect('live_mysql');
        $owner = (int) $db->table('lp_user')->where('invite_code', $slug)->value('id');
        if ($owner > 0 && $owner !== $userId) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'This invite link is already taken.');
        }

        $db->table('lp_user')->where('id', $userId)->update(['invite_code' => $slug]);

        return ['code' => $slug];
    }

    /**
     * 注册时绑定邀请关系（邀请码无效 / 自己邀请自己都直接忽略，不影响注册）
     */
    public function bind(int $inviteeId, string $code): void
    {
        $code = strtolower(trim($code));
        if ($code === '' || $inviteeId <= 0) {
            return;
        }

        $db        = Db::connect('live_mysql');
        $inviterId = (int) $db->table('lp_user')
            ->where('invite_code', $code)->where('status', 1)->value('id');
        if ($inviterId <= 0 || $inviterId === $inviteeId) {
            Log::info('[invite] 邀请码无效或自邀，忽略 code=' . $code . ' invitee=' . $inviteeId);
            return;
        }
        if ($db->table('lp_invite_record')->where('invitee_id', $inviteeId)->find()) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $data = [
            'inviter_id'    => $inviterId,
            'invitee_id'    => $inviteeId,
            'invite_code'   => $code,
            'registered_at' => $now,
            'created_at'    => $now,
        ];
        if (self::v2Enabled()) {
            // 绑定瞬间锁定计划与比例：之后邀请人切换计划不追溯已绑定好友
            $data['affiliate_plan'] = $this->planForUser($inviterId);
            $data['rs_rate']        = $this->effectiveRsRate($inviterId);
        }
        $db->table('lp_invite_record')->insert($data);
    }

    /**
     * 被邀请人成为高级会员：记录会员时间，并给双方各发一次奖励
     *
     * 由 VipService::activate() 调用；内部已兜异常，失败只记日志，不影响开通
     */
    /**
     * 被邀请人会员退款/撤销：扣回双方的首单奖励（现金账户不足时扣到 0）
     */
    public function onVipRevoked(int $userId): void
    {
        $db     = Db::connect('live_mysql');
        $record = $db->table('lp_invite_record')->where('invitee_id', $userId)->find();
        if (!$record || empty($record['reward_at']) || $record['reward_at'] === null) {
            return;
        }

        $amount    = (float) ($record['reward_tokens'] ?? 0);
        $inviterId = (int) $record['inviter_id'];
        $cash      = InviteCashService::enabled();
        $usd       = round($amount * InviteCashService::tokenUsdRate(), 2);

        foreach ([$inviterId, $userId] as $uid) {
            if ($uid <= 0 || $amount <= 0) {
                continue;
            }
            try {
                if ($cash && (new InviteCashService())->mode($uid) === 'cash') {
                    (new InviteCashService())->reverse(
                        $uid,
                        $usd,
                        (int) $record['id'],
                        '会员退款扣回邀请奖励'
                    );
                } else {
                    $wallet  = new WalletService();
                    $balance = (float) $wallet->balance($uid);
                    $take    = min($amount, $balance);
                    if ($take > 0) {
                        $wallet->debit($uid, $take, 'invite_reward_revoke', (int) $record['id'], '会员退款扣回邀请奖励');
                    }
                }
            } catch (\Throwable $e) {
                Log::error('[invite] 扣回奖励失败 uid=' . $uid . ' err=' . $e->getMessage());
            }
        }

        $db->table('lp_invite_record')->where('id', (int) $record['id'])
            ->update(['reward_at' => null, 'reward_available_at' => null, 'reward_tokens' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
    }

    public function onVipActivated(int $userId, float $orderUsd = 0, string $orderNo = ''): void
    {
        if ($orderUsd <= 0) {
            // 没有金额（后台手工开通等）不发奖励，避免被当成免费发币入口
            return;
        }
        $db     = Db::connect('live_mysql');
        $record = $db->table('lp_invite_record')->where('invitee_id', $userId)->find();
        if (!$record) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        if (empty($record['premium_at'])) {
            $db->table('lp_invite_record')->where('id', (int) $record['id'])->whereNull('premium_at')
                ->update(['premium_at' => $now, 'updated_at' => $now]);
        }

        if (self::v2Enabled()) {
            // v2 只结代币充值：VIP/订阅不参与 RS 或 CPA，避免和计划奖励重复
            return;
        }

        // 奖励 = 首单金额 × 比例，单边封顶 cap；不再用固定 100 代币
        $rate = max(0.0, min(1.0, (float) WalletService::config('invite_vip_reward_rate', '0.15')));
        $cap  = max(0.0, (float) WalletService::config('invite_vip_reward_cap', '100'));
        $tokenUsd = InviteCashService::tokenUsdRate();
        if ($rate <= 0 || $cap <= 0) {
            return;
        }
        if ($tokenUsd <= 0) {
            return;
        }
        $amount = round($orderUsd * $rate / $tokenUsd, 2);
        $amount = min($amount, $cap);
        if ($amount <= 0 || !empty($record['reward_at'])) {
            return;
        }

        // 先抢占发奖资格：并发 / 重复回调下只发一次
        $claimed = $db->table('lp_invite_record')
            ->where('id', (int) $record['id'])->whereNull('reward_at')
            ->update(['reward_tokens' => $amount, 'reward_at' => $now, 'updated_at' => $now]);
        if ($claimed === 0) {
            return;
        }

        $cashEnabled = InviteCashService::enabled();
        $holdDays    = max(0, (int) WalletService::config('invite_cash_hold_days', '7'));
        $availableAt = date('Y-m-d H:i:s', time() + $holdDays * 86400);
        $db->table('lp_invite_record')->where('id', (int) $record['id'])
            ->update(['reward_available_at' => $availableAt]);

        $wallet = new WalletService();
        $pairs  = [
            [(int) $record['inviter_id'], self::BIZ_INVITER, '邀请好友成为高级会员'],
            [$userId, self::BIZ_INVITEE, '好友邀请奖励'],
        ];
        foreach ($pairs as [$uid, $bizType, $remark]) {
            try {
                if ($cashEnabled && (new InviteCashService())->mode($uid) === 'cash') {
                    // 现金账户：奖励延迟 holdDays 天可提，覆盖退款期
                    (new InviteCashService())->credit(
                        $uid,
                        round($amount * max(0.000001, InviteCashService::tokenUsdRate()), 2),
                        InviteCashService::BIZ_VIP_REWARD,
                        (int) $record['id'],
                        $remark . '（' . $orderNo . '）',
                        true
                    );
                } else {
                    $wallet->credit($uid, $amount, $bizType, (int) $record['id'], $remark);
                }
            } catch (\Throwable $e) {
                Log::error('[invite] 发奖失败 record=' . $record['id'] . ' uid=' . $uid . ' err=' . $e->getMessage());
            }
        }
    }

    /**
     * 好友充值到账：给直接邀请人（一级）发充值佣金
     *
     * 佣金 = 实付 USD × 返佣比例 ÷ 代币美元单价（按套餐零售价折算，见 InviteCashService::tokenUsdRate），以代币入账。
     * 由 RechargeService::settleOrder() 在订单结算时调用；同一订单只发一次（uk_order 兜底），
     * 单价/比例取当时值，后续调整比例不影响已发佣金。
     */
    /**
     * 新版联盟计划：Revenue Share 每笔复购 / CPA 首单只结一次。
     * 计划在绑定时快照；Revenue Share 比例按当前邀请人数阶梯实时计算。
     */
    private function payV2($db, array $record, int $orderId, string $orderNo, float $payUsd): void
    {
        if (!InviteCashService::enabled()) {
            Log::error('[invite] v2 需要现金账户，但 invite_cash_enabled 未开启 order=' . $orderNo);
            return;
        }

        $inviterId = (int) ($record['inviter_id'] ?? 0);
        $inviteeId = (int) ($record['invitee_id'] ?? 0);
        if ($inviterId <= 0 || $inviterId === $inviteeId) {
            return;
        }

        $plan = (string) ($record['affiliate_plan'] ?? self::PLAN_RS);
        $plan = $plan === self::PLAN_CPA ? self::PLAN_CPA : self::PLAN_RS;
        $now  = date('Y-m-d H:i:s');

        if ($plan === self::PLAN_CPA) {
            if (!empty($record['cpa_awarded_at'])) {
                return;
            }
            [$cashUsd, $tierLabel] = self::cpaTier($payUsd);

            // 先原子占位，重复/并发回调只结一次。
            // 即使首单低于最低档也要占用 CPA 资格：CPA 只认第一笔已支付充值，不追第二笔。
            $claimed = $db->table('lp_invite_record')
                ->where('id', (int) $record['id'])->whereNull('cpa_awarded_at')
                ->update([
                    'cpa_awarded_at' => $now,
                    'cpa_amount_usd' => $cashUsd,
                    'cpa_order_id'   => $orderId,
                    'updated_at'     => $now,
                ]);
            if ($claimed === 0) {
                return;
            }

            if ($cashUsd <= 0) {
                // 首单未达最低档：资格已消耗，不再补发后续充值
                return;
            }

            $holdDays = max(0, (int) WalletService::config('affiliate_cpa_hold_days', '14'));
            try {
                $db->table('lp_invite_commission')->insert([
                    'inviter_id' => $inviterId,
                    'invitee_id' => $inviteeId,
                    'order_id'   => $orderId,
                    'order_no'   => $orderNo,
                    'pay_usd'    => round($payUsd, 2),
                    'rate'       => 0,
                    'asset'      => 'cash',
                    'tokens'     => 0,
                    'cash_usd'   => $cashUsd,
                    'kind'       => self::KIND_CPA,
                    'hold_days'  => $holdDays,
                    'created_at' => $now,
                ]);
            } catch (\Throwable $e) {
                // 订单占位失败时释放 CPA 资格，下一笔合格首充仍可结算
                $db->table('lp_invite_record')->where('id', (int) $record['id'])
                    ->update(['cpa_awarded_at' => null, 'cpa_amount_usd' => 0, 'cpa_order_id' => 0]);
                Log::info('[invite] CPA 返佣已存在，跳过 order=' . $orderNo . ' tier=' . $tierLabel . ' err=' . $e->getMessage());
                return;
            }

            try {
                (new InviteCashService())->credit(
                    $inviterId,
                    $cashUsd,
                    InviteCashService::BIZ_COMMISSION,
                    $orderId,
                    'CPA 首单佣金 ' . $tierLabel . ' · ' . $orderNo,
                    true,
                    $holdDays
                );
            } catch (\Throwable $e) {
                // 现金入账失败：撤销本笔流水与 CPA 占位，允许订单重试，避免“有流水没到账”
                try {
                    $db->table('lp_invite_commission')->where('order_id', $orderId)
                        ->where('inviter_id', $inviterId)->delete();
                    $db->table('lp_invite_record')->where('id', (int) $record['id'])
                        ->update(['cpa_awarded_at' => null, 'cpa_amount_usd' => 0, 'cpa_order_id' => 0]);
                } catch (\Throwable $cleanupError) {
                    Log::error('[invite] CPA 入账失败且回滚占位失败 order=' . $orderNo . ' err=' . $cleanupError->getMessage());
                }
                Log::error('[invite] CPA 现金入账失败 order=' . $orderNo . ' inviter=' . $inviterId . ' err=' . $e->getMessage());
            }
            return;
        }

        // 阶梯比例按“当前已绑定好友数”实时计算，历史已结算佣金不回改
        $rate = $this->effectiveRsRate($inviterId);
        $rate = max(0.0, min(1.0, $rate));
        $cashUsd = round($payUsd * $rate, 2);
        if ($cashUsd <= 0) {
            return;
        }

        $holdDays = max(0, (int) WalletService::config('affiliate_rs_hold_days', '7'));
        try {
            $db->table('lp_invite_commission')->insert([
                'inviter_id' => $inviterId,
                'invitee_id' => $inviteeId,
                'order_id'   => $orderId,
                'order_no'   => $orderNo,
                'pay_usd'    => round($payUsd, 2),
                'rate'       => $rate,
                'asset'      => 'cash',
                'tokens'     => 0,
                'cash_usd'   => $cashUsd,
                'kind'       => self::KIND_RS,
                'hold_days'  => $holdDays,
                'created_at' => $now,
            ]);
        } catch (\Throwable $e) {
            Log::info('[invite] 充值返现已存在，跳过 order=' . $orderNo . ' err=' . $e->getMessage());
            return;
        }

        try {
            (new InviteCashService())->credit(
                $inviterId,
                $cashUsd,
                InviteCashService::BIZ_COMMISSION,
                $orderId,
                'Revenue Share ' . round($rate * 100, 2) . '% · ' . $orderNo,
                true,
                $holdDays
            );
        } catch (\Throwable $e) {
            // 现金入账失败：撤销本笔流水，允许订单重试，避免“有流水没到账”
            try {
                $db->table('lp_invite_commission')->where('order_id', $orderId)
                    ->where('inviter_id', $inviterId)->delete();
            } catch (\Throwable $cleanupError) {
                Log::error('[invite] RS 入账失败且回滚流水失败 order=' . $orderNo . ' err=' . $cleanupError->getMessage());
            }
            Log::error('[invite] 现金返佣入账失败 order=' . $orderNo . ' inviter=' . $inviterId . ' err=' . $e->getMessage());
        }
    }

    public function onRechargePaid(int $inviteeId, int $orderId, string $orderNo, float $payUsd, string $bizType = 'coin'): void
    {
        if ($inviteeId <= 0 || $orderId <= 0 || $payUsd <= 0) {
            return;
        }

        $db     = Db::connect('live_mysql');
        $record = $db->table('lp_invite_record')->where('invitee_id', $inviteeId)->find();
        if (!$record) {
            return;
        }

        if (self::v2Enabled()) {
            // 订阅/会员订单不走新版联盟计佣，避免与 VIP 奖励重复
            if ($bizType !== 'coin') {
                return;
            }
            $this->payV2($db, $record, $orderId, $orderNo, $payUsd);
            return;
        }

        $inviterId = (int) $record['inviter_id'];
        if ($inviterId <= 0 || $inviterId === $inviteeId) {
            return;
        }

        $rate = $this->rechargeRate($inviterId);
        if ($rate <= 0) {
            return;
        }

        // 返佣口径：token（默认，行为不变）/ cash（现金账户，仅开关打开的站点）
        $cashMode = InviteCashService::enabled() && (new InviteCashService())->mode($inviterId) === 'cash';

        if ($cashMode) {
            $cashUsd = round($payUsd * $rate, 2);
            if ($cashUsd <= 0) {
                return;
            }

            $now = date('Y-m-d H:i:s');
            try {
                $db->table('lp_invite_commission')->insert([
                    'inviter_id' => $inviterId,
                    'invitee_id' => $inviteeId,
                    'order_id'   => $orderId,
                    'order_no'   => $orderNo,
                    'pay_usd'    => round($payUsd, 2),
                    'rate'       => $rate,
                    'asset'      => 'cash',
                    'tokens'     => 0,
                    'cash_usd'   => $cashUsd,
                    'created_at' => $now,
                ]);
            } catch (\Throwable $e) {
                Log::info('[invite] 充值返现已存在，跳过 order=' . $orderNo . ' err=' . $e->getMessage());
                return;
            }

            try {
                (new InviteCashService())->credit(
                    $inviterId,
                    $cashUsd,
                    InviteCashService::BIZ_COMMISSION,
                    $orderId,
                    '好友充值返现 ' . $orderNo
                );
            } catch (\Throwable $e) {
                Log::error('[invite] 现金返佣入账失败 order=' . $orderNo . ' inviter=' . $inviterId . ' err=' . $e->getMessage());
            }

            return;
        }

        // 代币美元单价：1 代币 = 多少 USDT（与提现口径一致）
        $tokenUsd = InviteCashService::tokenUsdRate();
        if ($tokenUsd <= 0) {
            return;
        }

        $tokens = round($payUsd * $rate / $tokenUsd, 2);
        if ($tokens <= 0) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        try {
            $db->table('lp_invite_commission')->insert([
                'inviter_id' => $inviterId,
                'invitee_id' => $inviteeId,
                'order_id'   => $orderId,
                'order_no'   => $orderNo,
                'pay_usd'    => round($payUsd, 2),
                'rate'       => $rate,
                'asset'      => 'token',
                'tokens'     => $tokens,
                'cash_usd'   => 0,
                'created_at' => $now,
            ]);
        } catch (\Throwable $e) {
            // 唯一键冲突 = 该订单已发过佣金，直接跳过
            Log::info('[invite] 充值佣金已存在，跳过 order=' . $orderNo . ' err=' . $e->getMessage());
            return;
        }

        try {
            (new WalletService())->credit(
                $inviterId,
                $tokens,
                self::BIZ_RECHARGE_COMMISSION,
                $orderId,
                '好友充值返佣 ' . $orderNo
            );
        } catch (\Throwable $e) {
            Log::error('[invite] 充值佣金入账失败 order=' . $orderNo . ' inviter=' . $inviterId . ' err=' . $e->getMessage());
        }
    }

    private function randomCode(): string
    {
        $alphabet = self::CODE_ALPHABET;
        $max      = strlen($alphabet) - 1;
        $code     = '';
        for ($i = 0; $i < self::CODE_LEN; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return $code;
    }
}
