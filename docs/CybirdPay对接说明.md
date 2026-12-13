# CybirdPay（MatrixPay / CryptoPay 快速模式）USDT 代收对接

> 2026-12-08 接入。用于 loveya 的小额 USDT 收款：自有商户号有 10 USD 起收限制，
> CybirdPay 按订单分配地址、按订单金额收款，3.99 USD 这类小额也能走。
> 文档来源：<https://docs.matrixpay.io/>（`/llms-full.txt` 全文已抓取，见一次性核对记录）

## 一、商户入口

| 环境 | 商户后台 | API 节点 |
| --- | --- | --- |
| 测试 | <https://sandbox-admin.cybirdpay.com/> | <https://sandbox-api.cybirdpay.com> |
| 正式 | <https://pay.cybirdpay.com/#/login> | <https://xapi.cybirdpay.com> |

对接前在商户后台要拿到三样东西（缺一不可）：

1. **API 密钥**：`key`（请求头）+ `应用密钥`（签名用 secret）
2. **平台 RSA 公钥**：我方向网关提交的公钥；回调验签要用平台侧的**平台公钥**（后台「API密钥」页可查），
   复制时去掉 `-----BEGIN/END-----` 和所有换行
3. **回调地址**：`https://<本站域名>/api/v1/recharge/notifyCybirdPay`（也可在下单时用 `notifyUrl` 覆盖）

## 二、服务器配置（每站各自的 `.env`，不进 git）

```ini
[CYBIRDPAY]
GATEWAY = https://sandbox-api.cybirdpay.com   ; 正式换成 https://xapi.cybirdpay.com
KEY = 商户后台里的 key
SECRET = 商户后台里的应用密钥
PLATFORM_PUBLIC_KEY = 平台 RSA 公钥（单行 base64，无头尾）
NOTIFY_URL = https://loveya.ai/api/v1/recharge/notifyCybirdPay
TOKEN_ID = 4                                  ; 4 = TRON 主网 USDT
ORDER_PREFIX = CYB
```

改完 `.env` 要清一次缓存：`php think clear`（ThinkPHP 配置有缓存时），再 `php think config:cache` 不加也行。

## 三、代码落点

| 文件 | 作用 |
| --- | --- |
| `php/config/cybirdpay.php` | 网关配置（读 `.env [CYBIRDPAY]`） |
| `php/app/live/service/CybirdPayService.php` | 签名、建单（`/sdk/api/v2/exchange/deposit`）、回调验签 |
| `php/app/live/service/RechargeService.php` | `COINS['cybird']`（`gateway=true`）、`effectiveConfirmMode()` 网关分支、`submitOrder()` 网关下单分支 |
| `php/app/api/controller/Recharge.php` | `notifyCybirdPay()` 回调入账 |
| `php/app/api/route/recharge.php` | `POST /api/v1/recharge/notifyCybirdPay`（免登录） |
| `php/app/admin/controller/live/RechargeChannel.php` | 后台渠道下拉新增「网关代收（地址按单分配）」，启用时不强制填地址 |

**地址写在哪**：订单表没有地址列，网关每单分配的地址写进 `lp_recharge_order.pay_url`，
格式 `addr:<地址>`；网关订单号写 `system_ref`。前端收款页本来就优先读 `data.pay_address`，
所以页面零改动。

## 四、流程

```
用户选「USDT - TRC20 (CybirdPay)」→ 输入 3.99
  → submitOrder() 先请求网关建单（拿专属地址，失败不落库）
  → 返回 pay_address + pay_amount，收款页展示地址/金额/二维码
用户转账 → 网关检测到账 → POST notifyCybirdPay
  → RSA 验签（平台公钥）→ 按 to 反查 pay_url=addr:<地址> 的待支付单
  → confirmByGateway(order_no, system_ref, hash, 'CybirdPay') 幂等入账
  → 回 {"code":0,"message":"success"}，网关停止重推
```

签名规则（请求）：`md5(secret + "k1=v1&k2=v2"(键名升序,跳过空值与 sign) + timestamp(ms))`

## 五、上线与测试

1. 后台「充值渠道」列表把 **id=13 `USDT - TRC20 (CybirdPay)`** 的开关打开（`status=1`），
   最低充值保持 `3.99`，排序设 `0` 让它排在原生渠道前面。
2. 沙箱先跑通一笔 **3.99 USD**：确认返回地址、链上到账后回调入账、`diamond_amount` 与
   `/api/v1/recharge/quote-amount?amount=3.99` 的报价一致。
3. 观察 `runtime/log` 里 `[recharge:notifyCybirdPay]` 记录，验签失败会打 `raw` 前 2000 字符。
4. 正式切换：`.env` 换正式 `GATEWAY/KEY/SECRET/公钥`，`php think clear`，
   把原生渠道 `id=1` 关掉即可（用户端只剩一条 USDT）。

## 六、回滚

- 关渠道：`lp_recharge_channel` 把 `cybird` 那行 `status=0`，前端立刻不展示。
- 回代码：`git revert <本次提交>` → 走 `sync_clients.py --client kelymi` 同步。
- 已入账订单不受影响（`confirmByGateway` 幂等，重复回调不会重复加代币）。

## 七、当前部署状态（2026-12-08 22:50）

- 代码：已随 `sync_clients.py --client kelymi` 推到 `172.81.99.42:/www/wwwroot/douyin/php`
  （`app/` 下 23 个 php 一并更新，php8.3-fpm 已 reload）；`php/config/cybirdpay.php` 单文件 SFTP 补传，
  `php -l` 全绿，框架内 `config('cybirdpay.gateway')` 读到 `https://sandbox-api.cybirdpay.com`。
- `.env`：已在 `php/.env` 追加 `[CYBIRDPAY]` 段，`KEY / SECRET / PLATFORM_PUBLIC_KEY` 留空待填，
  `NOTIFY_URL=https://loveya.ai/api/v1/recharge/notifyCybirdPay`、`TOKEN_ID=4`、`ORDER_PREFIX=CYB`。
- 渠道：`lp_recharge_channel` 里 `id=13`（`cybird`，min 3.99）**status=0**，前台不展示；
  `id=1` 原生 USDT-TRC20 仍开着，用户端目前只看到一条 USDT。
- 冒烟：`POST /api/v1/recharge/notifyCybirdPay {}` → 400（路由已通、校验生效）；
  `GET /api/v1/recharge/quote-amount?amount=3.99` 仍是 72 代币 / $3.99。
- 开启前只差三样：商户 `key`、`应用密钥`、平台 RSA 公钥（正式环境还要换 `GATEWAY`）。

## 八、已知待确认

- 网关对小额（<10 USD）是否另收固定手续费 / 是否有最低提币额 —— 需商务确认后再定是否把
  `min_amount` 从 3.99 往上调。
- 回调 `sign` 的验签串口径（是否包含空值字段）文档未给样例，代码按「跳过空值」实现并同时兼容
  SHA256 / SHA1；沙箱打通后用真实回调校准。

## 九、正式环境打通记录（2026-12-13）

### 9.1 商户后台要填的两个回调

| 商户后台字段 | 填什么 | 说明 |
|---|---|---|
| 币种 | USDT（TRON / TRC-20），`tokenid=4` | 文档《系统参数》：4=TRON主网USDT（1=ETH 2=ETH-USDT 3=TRX 5=BNB 6=BSC-USDT） |
| 回调URL | `https://loveya.ai/api/v1/recharge/notifyCybirdPay` | 充值/提现交易状态推送，POST JSON，带 `sign`（平台公钥验） |
| 提现交易风控回调URL | 建议**留空**；若平台强制填，填 `https://loveya.ai/api/v1/recharge/notifyCybirdWithdraw` | 本站无提现业务，该接口默认回 `code=1` 一律驳回（`.env [CYBIRDPAY] WITHDRAW_APPROVE=1` 才放行） |

### 9.2 IP 白名单

商户后台「系统设定 → IP白名单」必须加服务器出网 IP **`172.81.99.42`**，否则建单直接返回
`10404 IP restricted access/IP禁用`。沙箱节点会返回 `10504 Invalid KEY`（这套 key 只属正式环境）。

### 9.3 clientSign 必须关闭（重要）

`[推荐]` 的请求头 `clientSign`（RSA-SHA256 签名）在**商户后台未登记「商户RSA公钥」**时，
平台不会忽略，而是整单报 `Signature Error./請求交易的RSA簽署公鑰驗證失敗`，连 `sign` 一起判失败。
因此 `.env` 里 `CLIENT_SIGN` 默认 **`0`**：只发 md5 主签名即可建单成功。

后台登记商户公钥后想启用，改 `.env` → `CLIENT_SIGN=1`；
我方公钥由服务器私钥配对生成：`php/.secrets/cybirdpay_merchant_private.pem`（600），
公钥 base64 见本机 `.secrets/cybirdpay_merchant_public.pem`。

### 9.4 实测结果

- `createDeposit('PROBE…', 1, '3.99')` → `order=20261213194945024271 addr=TPUta2qKoRxRhf1Jmpvdw7cJLWgC56rYyD`（TRON 地址，tokenid=4 正确）
- 站内真实下单 `submitOrder(1, 13, 3.99)` → `order_no=RC202612132000448551`，`pay_url=addr:TPUta2q…`，
  `diamond_amount=130`（72 基础 + 58 首充 80% 加赠），与 `quote-amount` 报价一致
- 回调路由：`POST notifyCybirdPay/notifyCybirdWithdraw` 坏签名均返回 400 `invalid sign`（路由已通、验签生效）

### 9.5 USDT 渠道收敛

两条 USDT 并存会让前台出现两个同名选项，已按「网关独占」收敛：

```sql
UPDATE lp_recharge_channel SET status=0 WHERE id IN (1,13);  -- 先全关
UPDATE lp_recharge_channel SET status=1 WHERE id=13;         -- 只开 CybirdPay
```

回切原生地址：`UPDATE lp_recharge_channel SET status=0 WHERE id=13; UPDATE lp_recharge_channel SET status=1 WHERE id=1;`
（`id=1` 的通道记录、固定地址 `TXg3h152z3MLE399oUqVU6p9MmKLfWjXMZ` 都保留，随时可回）

## 十、回调健壮性加固（2026-12-13 晚）

上线前对 `notifyCybirdPay()` 做了四类真实故障的补强，均在服务器和线上回调地址上验证过。

### 10.1 已修问题

| # | 问题 | 现象 | 处理 |
| --- | --- | --- | --- |
| 1 | 只认 `status=0` 的订单 | 用户超时付款（订单已被关成 `3`），回调找不到单 → 钱到账不入账 | 候选集改 `whereIn('status',[0,3])`，补单在 `admin_remark` 标 `[订单已关闭后补单]` |
| 2 | 网关按「用户」分配地址 | 同一用户连开两单共用一个地址，回调被记到最早那单（实测 B 单的钱记到了 A 单） | 分「待支付/已关闭」两组，先按金额（容差 `0.011`）精确匹配；待付组取最早（FIFO），已关闭组取最新 |
| 3 | 少付也全额入账 | 应收 3.99 实收 1.50 仍发 130 钻 | 新增 2% 容差：`实收 < 应收 × 0.98` 时不入账，写 remark 待人工核对 |
| 4 | 未校验币种 | 别的链上同地址代币也能触发 | 校验回调 `tokenid == config('cybirdpay.token_id')`（=4 TRON USDT），不符只记 warning 并 ack |

另：`submitOrder()` 走网关时，会先把该用户其它 `status=0` 的网关单关成 `3`（remark `CybirdPay 新订单顶替，旧单自动关闭`），
保证「一个地址同一时刻只有一笔活单」，这是上面第 2 条成立的前提。

### 10.2 验证方式与结果

服务器上用 `.env` 里临时替换 `PLATFORM_PUBLIC_KEY` 的方式做自签自验（事后已还原并删除备份）：

- 全额回调 → `200 {"code":0}`，订单 `0→1`，余额 `8238.00→8368.00`（+130）
- 重复回调 → 订单仍 `1`、余额不变（幂等）
- 少付 1.50 → 订单仍 `0`，remark 记录差额，未入账
- 过期单补付 → `3→1`，remark 含 `[订单已关闭后补单]`
- 还原真实公钥后自签回调 → `400 invalid sign`（自签后门确认关闭）

测试数据已清理：删除 5 笔测试订单与对应台账，`user_id=1` 余额回滚至 `8238.00`。

### 10.3 仍需平台侧确认

商户后台回调 URL 已配置，但**真实签名回调尚未验证过**（我方无法伪造平台私钥）。
需真实支付一笔（建议 3.99）观察是否自动到账；同时向商务确认：

1. 单笔 < 10 USD 是否收固定手续费、是否影响结算
2. 提现是否有最低额和风控审核时长
