<?php
declare(strict_types=1);

namespace app\live\service;

use app\common\exception\BusinessException;
use app\common\util\StrHelper;
use app\common\web\ResultCode;
use think\facade\Db;
use think\facade\Log;

/**
 * 邀请返佣「现金账户」
 *
 * 背景：好友每次充值成功，直接邀请人按实付 USD × 返佣比例拿佣金。
 * 默认口径仍是代币（lp_user.invite_payout_mode = token，与升级前完全一致）；
 * 用户主动切到 cash 后，佣金进本服务的现金账户，可兑换回代币，也可满 100 美元自助申请提现
 * （人工审核 + 人工链上打款，7–15 天）。
 *
 * 记账约定：金额一律 USD、两位小数；每笔余额变动都写 lp_invite_cash_ledger。
 * 并发：账户行 SELECT ... FOR UPDATE；提现单 order_no 唯一键兜底。
 */
final class InviteCashService
{
    /** 余额变动类型 */
    public const BIZ_COMMISSION      = 'commission';
    public const BIZ_CONVERT         = 'convert';
    public const BIZ_WITHDRAW_FREEZE = 'withdraw_freeze';
    public const BIZ_WITHDRAW_REFUND = 'withdraw_refund';
    public const BIZ_WITHDRAW_PAID   = 'withdraw_paid';
    public const BIZ_REVERSE         = 'reverse';
    public const BIZ_VIP_REWARD      = 'vip_reward';
    public const BIZ_PENDING_RELEASE = 'pending_release';

    /** 提现单状态 */
    public const ST_PENDING  = 0;
    public const ST_PAID     = 1;
    public const ST_REJECTED = 2;

    /** 出金网络白名单（与 ChainPayoutService 对齐） */
    private const NETWORKS = ['TRC20', 'ERC20', 'BEP20'];

    // ---------------------------------------------------------------- 配置

    /**
     * 1 枚代币折多少 USD。
     * 优先 platform_config.diamond_to_usdt_rate；本站该值被设成 0 时（kiss 现状），
     * 按「法币通道每 1 USD 给多少代币」反推，最后兜底 0.01。
     */
    public static function tokenUsdRate(): float
    {
        // 1) 后台显式配置优先（1 代币 = 多少 USD）
        $rate = (float) WalletService::config('diamond_to_usdt_rate', '0');
        if ($rate > 0) {
            return $rate;
        }

        // 2) 站长没配时，用「代币零售价」反推：取启用套餐里每美元给代币最多的那档
        //    （对用户最划算的档位，等同大额充值汇率，现金换币不会优于自己充值）
        try {
            $rows = Db::connect('live_mysql')->table('lp_recharge_package')
                ->where('status', 1)->where('price', '>', 0)->where('tokens', '>', 0)
                ->field('tokens,price,bonus_percent')->select()->toArray();
            $best = 0.0; // 每 USD 最多换多少代币
            foreach ($rows as $r) {
                $per = ((float) $r['tokens'] * (100 + (float) $r['bonus_percent']) / 100) / (float) $r['price'];
                if ($per > $best) {
                    $best = $per;
                }
            }
            if ($best > 0) {
                return round(1 / $best, 6);
            }
        } catch (\Throwable $e) {
            // 读不到套餐时走兜底
        }

        // 3) 最后兜底：站内标准档 100 代币 = $10
        return 0.1;
    }

    public static function enabled(): bool
    {
        return WalletService::config('invite_cash_enabled', '0') === '1';
    }

    public static function minWithdrawUsd(): float
    {
        return max(0.0, (float) WalletService::config('invite_cash_min_withdraw_usd', '100'));
    }

    public static function payoutDays(): string
    {
        $v = trim(WalletService::config('invite_cash_payout_days', '7-15'));

        return $v !== '' ? $v : '7-15';
    }

    public static function dailyLimit(): int
    {
        return max(1, (int) WalletService::config('invite_cash_daily_limit', '3'));
    }

    public static function feeRate(): float
    {
        return max(0.0, min(1.0, (float) WalletService::config('invite_cash_fee_rate', '0')));
    }

    // ---------------------------------------------------------------- 账户

    /**
     * 把到期的「待生效」奖励结转到可用余额
     */
    public function settleDue(int $userId): void
    {
        $db = Db::connect('live_mysql');
        $db->startTrans();
        try {
            $locked = $db->table('lp_invite_cash_account')->where('user_id', $userId)->lock(true)->find();
            if (!$locked) {
                $db->commit();
                return;
            }

            $now  = date('Y-m-d H:i:s');
            $rows = $db->table('lp_invite_cash_pending')
                ->where('user_id', $userId)
                ->whereNull('released_at')
                ->where('due_at', '<=', $now)
                ->lock(true)
                ->select()->toArray();
            if (!$rows) {
                $db->commit();
                return;
            }

            $release = 0.0;
            $ids     = [];
            foreach ($rows as $row) {
                $release += (float) $row['amount_usd'];
                $ids[]    = (int) $row['id'];
            }
            $release = round($release, 2);
            if ($release <= 0) {
                $db->commit();
                return;
            }

            $db->table('lp_invite_cash_pending')->whereIn('id', $ids)->update(['released_at' => $now]);

            $before = round((float) ($locked['balance_usd'] ?? 0), 2);
            $after  = round($before + $release, 2);
            $pendingLeft = max(0.0, round((float) ($locked['pending_usd'] ?? 0) - $release, 2));
            $nextDue = $db->table('lp_invite_cash_pending')
                ->where('user_id', $userId)
                ->whereNull('released_at')
                ->order('due_at', 'asc')
                ->value('due_at');

            $db->table('lp_invite_cash_account')->where('user_id', $userId)->update([
                'balance_usd'     => $after,
                'pending_usd'     => $pendingLeft,
                'pending_due_at'  => $nextDue ?: null,
                'updated_at'      => $now,
            ]);
            $db->table('lp_invite_cash_ledger')->insert([
                'user_id'        => $userId,
                'direction'      => 1,
                'amount_usd'     => $release,
                'balance_before' => $before,
                'balance_after'  => $after,
                'biz_type'       => self::BIZ_PENDING_RELEASE,
                'biz_id'         => 0,
                'remark'         => '待生效奖励到期结转',
                'created_at'     => $now,
            ]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            Log::error('[invite-cash] 结转失败 uid=' . $userId . ' err=' . $e->getMessage());
        }
    }

    public function account(int $userId): array
    {
        $this->settleDue($userId);
        $db  = Db::connect('live_mysql');
        $now = date('Y-m-d H:i:s');
        $row = $db->table('lp_invite_cash_account')->where('user_id', $userId)->find();
        if (!$row) {
            try {
                $db->table('lp_invite_cash_account')->insert([
                    'user_id'       => $userId,
                    'balance_usd'   => 0,
                    'frozen_usd'    => 0,
                    'total_in_usd'  => 0,
                    'total_out_usd' => 0,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
            } catch (\Throwable $e) {
                // 并发下另一请求已建好，忽略
                Log::info('[invite-cash] 账户并发创建，忽略 uid=' . $userId . ' err=' . $e->getMessage());
            }
            $row = $db->table('lp_invite_cash_account')->where('user_id', $userId)->find() ?: [];
        }

        return [
            'balance_usd'   => round((float) ($row['balance_usd'] ?? 0), 2),
            'frozen_usd'    => round((float) ($row['frozen_usd'] ?? 0), 2),
            'pending_usd'   => round((float) ($row['pending_usd'] ?? 0), 2),
            'pending_due_at' => (string) ($row['pending_due_at'] ?? ''),
            'total_in_usd'  => round((float) ($row['total_in_usd'] ?? 0), 2),
            'total_out_usd' => round((float) ($row['total_out_usd'] ?? 0), 2),
        ];
    }

    /**
     * 入账（佣金 / 提现退回）
     */
    public function credit(int $userId, float $amountUsd, string $bizType, int $bizId = 0, string $remark = '', bool $hold = false, ?int $holdDays = null): float
    {
        $amountUsd = round($amountUsd, 2);
        if ($userId <= 0 || $amountUsd <= 0) {
            return 0.0;
        }

        $db = Db::connect('live_mysql');
        $db->startTrans();
        try {
            $now = date('Y-m-d H:i:s');
            $row = $db->table('lp_invite_cash_account')->where('user_id', $userId)->lock(true)->find();
            if (!$row) {
                $db->table('lp_invite_cash_account')->insert([
                    'user_id'       => $userId,
                    'balance_usd'   => 0,
                    'frozen_usd'    => 0,
                    'total_in_usd'  => 0,
                    'total_out_usd' => 0,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
                $row = $db->table('lp_invite_cash_account')->where('user_id', $userId)->lock(true)->find() ?: [];
            }

            $before = round((float) ($row['balance_usd'] ?? 0), 2);
            $after  = round($before + ($hold ? 0 : $amountUsd), 2);
            $isIncome = in_array($bizType, [self::BIZ_COMMISSION, self::BIZ_VIP_REWARD], true);
            $update = [
                'balance_usd'  => $after,
                'total_in_usd' => $isIncome ? round((float) ($row['total_in_usd'] ?? 0) + $amountUsd, 2) : (float) ($row['total_in_usd'] ?? 0),
                'updated_at'   => date('Y-m-d H:i:s'),
            ];
            if ($hold) {
                $days = max(0, $holdDays ?? (int) WalletService::config('invite_cash_hold_days', '7'));
                $due  = date('Y-m-d H:i:s', time() + $days * 86400);
                // 每一笔单独记录到期时间，RS 7 天与 CPA 14 天互不拖延
                $db->table('lp_invite_cash_pending')->insert([
                    'user_id'    => $userId,
                    'amount_usd' => $amountUsd,
                    'due_at'     => $due,
                    'biz_type'   => $bizType,
                    'biz_id'     => $bizId,
                    'remark'     => mb_substr($remark, 0, 180),
                    'created_at' => $now,
                ]);
                // 账户上的 pending_due_at 只用于展示最近一笔到期
                $prev = (string) ($row['pending_due_at'] ?? '');
                if ($prev !== '' && strtotime($prev) < strtotime($due)) {
                    $due = $prev;
                }
                $update['pending_usd']    = round((float) ($row['pending_usd'] ?? 0) + $amountUsd, 2);
                $update['pending_due_at'] = $due;
            }

            $db->table('lp_invite_cash_account')->where('user_id', $userId)->update($update);

            $db->table('lp_invite_cash_ledger')->insert([
                'user_id'        => $userId,
                'direction'      => 1,
                'amount_usd'     => $amountUsd,
                'balance_before' => $before,
                'balance_after'  => $after,
                'biz_type'       => $bizType,
                'biz_id'         => $bizId,
                'remark'         => mb_substr($remark, 0, 180),
                'created_at'     => date('Y-m-d H:i:s'),
            ]);

            $db->commit();

            return $after;
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    /**
     * 扣减（兑换 / 提现冻结）
     */
    public function debit(int $userId, float $amountUsd, string $bizType, int $bizId = 0, string $remark = ''): float
    {
        $amountUsd = round($amountUsd, 2);
        if ($userId <= 0 || $amountUsd <= 0) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '金额必须大于 0');
        }

        $db = Db::connect('live_mysql');
        $db->startTrans();
        try {
            $row = $db->table('lp_invite_cash_account')->where('user_id', $userId)->lock(true)->find();
            if (!$row) {
                throw new BusinessException(ResultCode::BALANCE_NOT_ENOUGH, '现金余额不足');
            }

            $before = round((float) $row['balance_usd'], 2);
            if ($before + 0.0001 < $amountUsd) {
                throw new BusinessException(ResultCode::BALANCE_NOT_ENOUGH, '现金余额不足');
            }

            $after = round($before - $amountUsd, 2);
            $db->table('lp_invite_cash_account')->where('user_id', $userId)->update([
                'balance_usd' => $after,
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);

            $db->table('lp_invite_cash_ledger')->insert([
                'user_id'        => $userId,
                'direction'      => -1,
                'amount_usd'     => $amountUsd,
                'balance_before' => $before,
                'balance_after'  => $after,
                'biz_type'       => $bizType,
                'biz_id'         => $bizId,
                'remark'         => mb_substr($remark, 0, 180),
                'created_at'     => date('Y-m-d H:i:s'),
            ]);

            $db->commit();

            return $after;
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    // ---------------------------------------------------------------- 口径

    public function mode(int $userId): string
    {
        $mode = (string) Db::connect('live_mysql')->table('lp_user')
            ->where('id', $userId)->value('invite_payout_mode');

        return $mode === 'cash' ? 'cash' : 'token';
    }

    public function setMode(int $userId, string $mode): string
    {
        if (!self::enabled()) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Cash rewards are not available on this site.');
        }
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['token', 'cash'], true)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid reward mode.');
        }
        if (\app\live\service\InviteService::v2Enabled() && $mode !== 'cash') {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Affiliate earnings stay in USD and cannot be converted to tokens.');
        }

        Db::connect('live_mysql')->table('lp_user')->where('id', $userId)
            ->update(['invite_payout_mode' => $mode, 'updated_at' => date('Y-m-d H:i:s')]);

        return $mode;
    }

    // ---------------------------------------------------------------- 兑换

    public function convert(int $userId, float $usd): array
    {
        if (\app\live\service\InviteService::v2Enabled()) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Affiliate earnings cannot be converted to tokens.');
        }
        if (!self::enabled()) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Cash rewards are not available on this site.');
        }
        $usd = round($usd, 2);
        if ($usd < 1) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Minimum conversion is $1.');
        }

        $tokenUsd = self::tokenUsdRate();
        if ($tokenUsd <= 0) {
            throw new BusinessException(ResultCode::SERVER_ERROR, 'Token rate is not configured.');
        }
        $tokens = round($usd / $tokenUsd, 2);
        if ($tokens <= 0) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Amount is too small.');
        }

        // 先扣现金（事务内），再给钱包入代币；钱包失败则退回现金
        $this->debit($userId, $usd, self::BIZ_CONVERT, 0, '兑换为代币');

        try {
            (new WalletService())->credit($userId, $tokens, 'invite_cash_convert', 0, '现金佣金兑换 ' . $usd . ' USD');
        } catch (\Throwable $e) {
            try {
                $this->credit($userId, $usd, self::BIZ_WITHDRAW_REFUND, 0, '兑换失败退回');
            } catch (\Throwable $e2) {
                Log::error('[invite-cash] 兑换失败且退回失败 uid=' . $userId . ' usd=' . $usd . ' err=' . $e2->getMessage());
            }
            throw new BusinessException(ResultCode::SERVER_ERROR, 'Conversion failed, please try again.');
        }

        return ['usd' => $usd, 'tokens' => $tokens];
    }

    // ---------------------------------------------------------------- 提现

    public function preview(int $userId): array
    {
        $acc = $this->account($userId);

        return [
            'balance'      => $acc['balance_usd'],
            'frozen'       => $acc['frozen_usd'],
            'min_withdraw' => self::minWithdrawUsd(),
            'payout_days'  => self::payoutDays(),
            'fee_rate'     => self::feeRate(),
        ];
    }

    /**
     * 提交提现申请：校验开关/门槛/日限/地址 → 冻结 → 建单
     */
    public function apply(int $userId, float $usd, string $network, string $address): array
    {
        if (!self::enabled()) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Cash withdrawal is not available on this site.');
        }
        $usd = round($usd, 2);
        $min = self::minWithdrawUsd();
        if ($usd < $min) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Minimum withdrawal is $' . rtrim(rtrim(number_format($min, 2, '.', ''), '0'), '.') . '.');
        }

        $network = strtoupper(trim($network));
        if (!in_array($network, self::NETWORKS, true)) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Unsupported network.');
        }
        $address = trim($address);
        $addrErr = ChainPayoutService::addressError($network, $address);
        if ($addrErr !== '') {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid address: ' . $addrErr);
        }

        $db = Db::connect('live_mysql');
        $todayCount = $db->table('lp_cash_withdrawal')->where('user_id', $userId)
            ->where('created_at', '>=', date('Y-m-d 00:00:00'))->count();
        if ($todayCount >= self::dailyLimit()) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Daily withdrawal request limit reached.');
        }

        $acc = $this->account($userId);
        if ($acc['balance_usd'] + 0.0001 < $usd) {
            throw new BusinessException(ResultCode::BALANCE_NOT_ENOUGH, 'Cash balance is not enough.');
        }

        $orderNo = StrHelper::orderNo('CW');
        $this->debit($userId, $usd, self::BIZ_WITHDRAW_FREEZE, 0, '提现申请冻结 ' . $orderNo);

        try {
            $now = date('Y-m-d H:i:s');
            $db->table('lp_cash_withdrawal')->insert([
                'order_no'   => $orderNo,
                'user_id'    => $userId,
                'usd_amount' => $usd,
                'network'    => $network,
                'address'    => $address,
                'status'     => self::ST_PENDING,
                'tx_hash'    => '',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            $this->credit($userId, $usd, self::BIZ_WITHDRAW_REFUND, 0, '提现下单失败退回');
            throw new BusinessException(ResultCode::SERVER_ERROR, 'Withdrawal request failed: ' . $e->getMessage());
        }

        // 冻结额同步（单独一列，仅用于展示）
        $db->table('lp_invite_cash_account')->where('user_id', $userId)
            ->inc('frozen_usd', $usd)->update(['updated_at' => date('Y-m-d H:i:s')]);

        return [
            'order_no'    => $orderNo,
            'usd'         => $usd,
            'network'     => $network,
            'status_text' => 'Under review',
            'payout_days' => self::payoutDays(),
        ];
    }

    public function approve(int $id, int $adminId, string $txHash): array
    {
        $txHash = trim($txHash);
        if ($txHash === '') {
            throw new BusinessException(ResultCode::PARAM_ERROR, '请填写链上 TxHash');
        }

        $db = Db::connect('live_mysql');
        $w  = $db->table('lp_cash_withdrawal')->where('id', $id)->find();
        if (!$w) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '提现记录不存在');
        }
        if ((int) $w['status'] !== self::ST_PENDING) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '该申请已处理');
        }

        $now = date('Y-m-d H:i:s');
        $db->startTrans();
        try {
            $db->table('lp_cash_withdrawal')->where('id', $id)->update([
                'status'     => self::ST_PAID,
                'tx_hash'    => mb_substr($txHash, 0, 180),
                'admin_id'   => $adminId,
                'paid_at'    => $now,
                'updated_at' => $now,
            ]);
            $db->table('lp_invite_cash_account')->where('user_id', (int) $w['user_id'])
                ->dec('frozen_usd', (float) $w['usd_amount'])
                ->inc('total_out_usd', (float) $w['usd_amount'])
                ->update(['updated_at' => $now]);
            $db->table('lp_invite_cash_ledger')->insert([
                'user_id'        => (int) $w['user_id'],
                'direction'      => -1,
                'amount_usd'     => (float) $w['usd_amount'],
                'balance_before' => 0,
                'balance_after'  => 0,
                'biz_type'       => self::BIZ_WITHDRAW_PAID,
                'biz_id'         => $id,
                'remark'         => '提现打款 ' . (string) $w['order_no'] . ' tx=' . mb_substr($txHash, 0, 40),
                'created_at'     => $now,
            ]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw new BusinessException(ResultCode::SERVER_ERROR, 'Confirm payout failed: ' . $e->getMessage());
        }

        return ['id' => $id, 'tx_hash' => $txHash];
    }

    public function reject(int $id, int $adminId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new BusinessException(ResultCode::PARAM_ERROR, '请填写拒绝原因');
        }

        $db = Db::connect('live_mysql');
        $w  = $db->table('lp_cash_withdrawal')->where('id', $id)->find();
        if (!$w) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '提现记录不存在');
        }
        if ((int) $w['status'] !== self::ST_PENDING) {
            throw new BusinessException(ResultCode::PARAM_ERROR, '该申请已处理');
        }

        $now = date('Y-m-d H:i:s');
        $db->startTrans();
        try {
            $db->table('lp_cash_withdrawal')->where('id', $id)->update([
                'status'        => self::ST_REJECTED,
                'reject_reason' => mb_substr($reason, 0, 180),
                'admin_id'      => $adminId,
                'updated_at'    => $now,
            ]);
            $db->table('lp_invite_cash_account')->where('user_id', (int) $w['user_id'])
                ->dec('frozen_usd', (float) $w['usd_amount'])
                ->update(['updated_at' => $now]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw new BusinessException(ResultCode::SERVER_ERROR, 'Reject failed: ' . $e->getMessage());
        }

        // 退回可用余额（独立事务，失败也要让后台看到，不能吞）
        $this->credit((int) $w['user_id'], (float) $w['usd_amount'], self::BIZ_WITHDRAW_REFUND, $id, '提现被拒退回 ' . (string) $w['order_no']);

        return ['id' => $id];
    }

    /**
     * 退款/拒付时扣回已发佣金（不足则扣到 0，差额留在流水备注）
     */
    public function reverse(int $userId, float $usd, int $orderId, string $reason = ''): void
    {
        $usd = round($usd, 2);
        if ($userId <= 0 || $usd <= 0) {
            return;
        }

        $acc  = $this->account($userId);
        $take = min($usd, $acc['balance_usd']);
        if ($take <= 0) {
            Log::info('[invite-cash] 无可扣回的现金，跳过 uid=' . $userId . ' need=' . $usd . ' order=' . $orderId);
            return;
        }

        $this->debit($userId, $take, self::BIZ_REVERSE, $orderId, '订单退款扣回 ' . ($reason !== '' ? $reason : ('order=' . $orderId)));
        if ($take < $usd) {
            Log::warning('[invite-cash] 现金不足以全额扣回 uid=' . $userId . ' need=' . $usd . ' taken=' . $take);
        }
    }

    /**
     * 以代币数量申请提现（页面按代币计价，内部换算 USD）
     */
    public function applyTokens(int $userId, float $tokens, string $network, string $address): array
    {
        if (\app\live\service\InviteService::v2Enabled()) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Withdraw the USD balance; tokens are not withdrawable.');
        }
        $tokens = round($tokens, 2);
        if ($tokens <= 0) {
            throw new BusinessException(ResultCode::PARAM_ERROR, 'Invalid withdrawal amount.');
        }
        $usd = round($tokens * self::tokenUsdRate(), 2);

        return $this->apply($userId, $usd, $network, $address);
    }

    public function records(int $userId, int $page = 1, int $pageSize = 20): array
    {
        $db = Db::connect('live_mysql');
        $q  = $db->table('lp_cash_withdrawal')->where('user_id', $userId)->order('id', 'desc');
        $total = (int) $q->count();
        $list  = $q->page($page, $pageSize)->select()->toArray();

        $map = [self::ST_PENDING => 'Under review', self::ST_PAID => 'Paid', self::ST_REJECTED => 'Rejected'];
        foreach ($list as &$r) {
            $r['status_text'] = $map[(int) $r['status']] ?? 'Unknown';
            $r['usd_amount']  = round((float) $r['usd_amount'], 2);
            $r['address_short'] = strlen((string) $r['address']) > 16
                ? substr((string) $r['address'], 0, 8) . '…' . substr((string) $r['address'], -6)
                : (string) $r['address'];
            $r['tx_hash'] = (string) ($r['tx_hash'] ?? '');
            $r['reject_reason'] = (string) ($r['reject_reason'] ?? '');
        }

        return ['list' => $list, 'total' => $total];
    }

    /**
     * Inviter 页现金区块用的一揽子数据
     */
    public function overview(int $userId): array
    {
        $acc = $this->account($userId);

        $tokenUsd = self::tokenUsdRate();
        $toTokens = static fn (float $usd): float => round($usd / max(0.000001, $tokenUsd), 2);

        return [
            'enabled'      => self::enabled(),
            'mode'         => \app\live\service\InviteService::v2Enabled() ? 'cash' : $this->mode($userId),
            'balance'      => $acc['balance_usd'],
            'balance_tokens' => $toTokens((float) $acc['balance_usd']),
            'pending'      => $acc['pending_usd'],
            'pending_tokens' => $toTokens((float) $acc['pending_usd']),
            'pending_due_at' => $acc['pending_due_at'],
            'min_tokens'   => $toTokens(self::minWithdrawUsd()),
            'frozen'       => $acc['frozen_usd'],
            'total_in'     => $acc['total_in_usd'],
            'total_out'    => $acc['total_out_usd'],
            'min_withdraw' => self::minWithdrawUsd(),
            'payout_days'  => self::payoutDays(),
            'fee_rate'     => self::feeRate(),
            'token_usd'    => self::tokenUsdRate(),
            'records'      => $this->records($userId)['list'],
        ];
    }

    /**
     * 后台列表
     */
    public function adminList(string $keyword = '', int $status = -1, int $page = 1, int $pageSize = 30): array
    {
        $db = Db::connect('live_mysql');
        $q  = $db->table('lp_cash_withdrawal')->alias('w')
            ->leftJoin('lp_user u', 'u.id = w.user_id');

        if ($keyword !== '') {
            $q->where(function ($qq) use ($keyword) {
                $qq->whereLike('w.order_no', '%' . $keyword . '%')
                   ->whereOr('w.address', 'like', '%' . $keyword . '%')
                   ->whereOr('u.email', 'like', '%' . $keyword . '%')
                   ->whereOr('u.nickname', 'like', '%' . $keyword . '%');
            });
        }
        if ($status >= 0) {
            $q->where('w.status', $status);
        }

        $total = (int) (clone $q)->count();
        $rows  = $q->field('w.*, u.email, u.nickname, u.user_no')
            ->order('w.id', 'desc')->page($page, $pageSize)->select()->toArray();

        return ['data' => $rows, 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }
}
