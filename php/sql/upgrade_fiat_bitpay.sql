-- BitPay（169 卡收银台）法币通道：新增通道 + 下架旧的 HissPay 卡通道
-- 可重复执行；只影响 kiss（其它站没有 BITPAY 的 .env 段时该通道即使存在也不会显示）
INSERT INTO lp_fiat_channel
    (name, gateway, gateway_ref, currency, currency_symbol, usd_rate, auto_rate, decimals, min_amount, diamond_rate, pay_instructions, sort, status, created_at, updated_at)
SELECT 'Card - Visa / Mastercard (USD)', 'bitpay', '', 'USD', '$', 1, 0, 2, 0, 100, '', 0, 1, NOW(), NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM lp_fiat_channel WHERE gateway = 'bitpay');

-- 同一个「信用卡」入口只保留一条：把旧的 HissPay 通道关掉（用户要求「另外的那个可以下掉了」）
UPDATE lp_fiat_channel SET status = 0, updated_at = NOW() WHERE gateway = 'hisspay' AND status = 1;
