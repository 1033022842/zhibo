# loveya.ai 品牌迁移与支付收口记录（2026-12-07）

第三站（源站 `172.81.99.42`，站点目录 `/www/wwwroot/douyin/ai-girl-malaysia.com`，Bunny Pull Zone `kelymi-live` 6841572）
对外品牌：**chinoir → loveya.AI**；支付方式：**只留 USDT（Tether / TRC-20）**。

## 一、品牌包与资产

服务器 `/opt/brand-kit/`，仓库 `douyin/.zcode/brand_kit_loveya/`：

```
brand/loveya/
  manifest.env            # SITE_NAME=Loveya, WORDMARK_TEXT=loveya.AI, DOMAIN=loveya.ai
  cdn_assets.env          # CDN_ASSET_BASE=https://kelymi-live.b-cdn.net/ai
  assets/{loveya-favicon-v2.png, apple-touch-icon-loveya-v2.png, loveya-icon-512.png,
          loveya-wordmark.png, loveya-wordmark@2x.png, loveya-logo.png, login-logo.png,
          loveya-mark.png, share_card_loveya.png, site-manifest.json, brand.js}
tools/{apply_brand_loveya.sh, cleanup_payments.py, make_assets.py}
source/loveya-master.jpg  # 客户给的 logo 原图（1280x1280）
```

- 原图是「黑色圆角方块 + 粉红手写 L + 白色衬线 loveya.AI（.AI 紫）+ ELEGANT AI 标语」的整幅 lockup。
- `make_assets.py` 从原图里抠三样东西：L（透明 PNG）、字标 `loveya.AI`（透明 PNG）、分享卡排版。
  抠图用亮度做 alpha 后再**反预乘去黑底**（`F=(obs-(1-a)*B)/a`），否则半透明边缘带一圈灰黑脏边。
- favicon / apple-touch-icon 只放 L（黑色圆角方块 + 居中粉红 L）：整幅 lockup 缩到 32px 会糊成一片。
- `brand.js` 整文件覆盖，成套写死：`DOMAINS=['loveya.ai', …]`、`DEFAULT_BRAND='Loveya.AI'`、`RE=/Loveya\.AI/g`，
  `brandOf()` 返回 `'Loveya.' + (tld==='ai' ? 'AI' : 首字母大写)`，保证 `.ai` 后缀大写。

## 二、apply_brand_loveya.sh 的规则顺序（改顺序会出事）

1. **占位保护**：`kelymi-live/kelymi-media.b-cdn.net`、`media.chinoir.life`、`cdn.sugus.ai`、`sugus.ai-<hash>.svg` → `__BRAND_*__`。
2. **资产名**：`apple-touch-icon-(chinoir-v1|kelymi-v4)`、`(chinoir-favicon-v1|kelymi-favicon-v4)`、`chinoir-wordmark(@2x)`、`chinoir-logo`、`share_card_(chinoir|kelymi)` → loveya 版。
3. **页脚 logo**：`chinoir<em>.life</em>` / `chinoir<em>.ai</em>` / `kelymi<em>.ai</em>` → `loveya<em>.AI</em>`。
4. **域名**：`chinoir.(life|live|chat|me)`、`kelymi.autos`、`kelymi.ai` → `https://loveya.ai`。
5. **文案**：`Chinoir`→`Loveya`、`Kelymi`→`Loveya`、`Sugus.ai`→`Loveya.AI`、`Sugus AI`→`Loveya`，最后 `\bSugus\b`→`Loveya`。
6. **兜底小写**：`chinoir`→`loveya`、`kelymi`→`loveya`，再还原占位。

> 1.2 段额外摘掉 `background-image: url(&#39;https://cdn.sugus.ai/…)`：Chat.html 的来电弹窗背景图指向
> 别家已下线的 Cloudflare 图床（TLS 都握不上手），既 404 又把 sugus 域名暴露在源码里。

处理范围是 `*.html` + `js/*.js`，**包含 privacy/terms**（chinoir 版当年把法务页排除在外，导致法律页残留旧域名）。
改 JS 必须打 `?v=` 戳（`JS_STAMP=date +%Y%m%d%H%M`），HTML 走 CDN 60 秒缓存，purge 即可。

## 三、支付收口：只留 USDT

三层收敛，缺一层就会露出别的支付方式：

| 层 | 位置 | 处理 |
|---|---|---|
| 数据库 | `lp_recharge_channel` | 只留 `id=1 USDT-（TRC20）` `type=usdt_trc20` `status=1`，其余（eth/trx/usdt_erc20/usdc_erc20/bnb…）status=0 |
| 数据库 | `lp_fiat_channel` | 两条（WeChat Pay / Alipay，sjhsll）status=0，法币渠道 0 条 |
| 后端 | `php/.env` | `[FLOWPAY_DISABLED]`、`[STARPAY_DISABLED]` 已存在；`/api/live/paymentOptions` 返回空数组 |
| 前端 | `js/purchasePoints.js`、`js/subscriptions.js` | 币种行不再写死 BTC/ETH/LTC，改成按 `channels` 的 `unit`/`chain_label` 动态生成（单通道时显示 `USDT · TRC-20` + USDT 图标） |
| 前端 | `cleanup_payments.py` | 页面级残留：页脚 Visa/Mastercard 标、CryptoPay 的「or choose other methods」、tokens 的卡片表单、settings 的卡管理整块、purchasePoints 的 Stripe 手续费文案 |

- `RechargeService::channels()` 会给每条渠道补 `unit` / `chain_label` / `decimals` / `pegged` / `scan`，前端据此渲染，不用硬编码。
- `cleanup_payments.py` 幂等：已经是 USDT 的页面走 `[skip]`，重跑品牌脚本不会把卡 UI 带回来。
- `settings.html` 是**没入链的设计稿**（真设置页是 `setting.html`）。它的卡管理区块用深度配平整块替换成 USDT 说明，
  扫描时必须跳过 `<script>…</script>`——JS 字符串里有 `</div>`，不跳过会切出半截 HTML。

## 四、验证（2026-12-07 线上实测）

- 10 个页面（Home / Subscriptions / purchasePoints / CryptoPay / tokens / setting / settings / Chat / taocan / invite）：
  可见文案旧品牌词 **0**、卡支付词（visa/mastercard/credit card/stripe/other payment method…）**0**、属性文案同样 0。
- `apply_brand_loveya.sh` 自检：用户可见旧品牌词 0；代码里仅剩 3 行白名单（CDN 主机名、`SugusDialog` 等 JS 全局）。
- 页脚 `loveya<em>.AI</em>`、`og:image` 指向 `assets/brand/share_card_loveya.png`、title 为 `Loveya: …`。
- 新资产经 CDN 回源口 8081 全部 200。

## 五、故意不动的东西

- `kelymi-live.b-cdn.net` / `kelymi-media.b-cdn.net`：Bunny Zone 名不能改，改名让历史图片视频全 404。
- `media.chinoir.life`：媒体网关的对外域名，桶里对象按它签名落盘。想做 `media.loveya.ai` 得新建 Zone + 迁移对象，另行评估。
- `php/.env` 的 `[MEDIA] PROJECT=kelymi`、`BUCKET=sugus-media`、`SIGN_SECRET`、`lp_user_auth` 历史数据。
- `window.SugusDialog` / `SugusTrack` / `sugus_vid` / `sugus_last_page`：JS 全局与存储 key，改名断功能。
- `chinoir.life`、`kelymi.autos` 的 301：**暂不改成 301 到 loveya.ai**——支付回调 notify 走 POST，301 会被降级成 GET，回调失效。
  真要统一，先把 `.env` 里 `RETURN_URL`/`NOTIFY_URL` 换成 `https://loveya.ai` 再说。

## 六、回滚

```bash
# 品牌：执行前的整站备份（含 admin/dist，180M）
ls -l /root/site_backup_before_loveya_*.tgz
# 支付：仅 7 个被改的文件
ls -l /root/site_backup_before_usdt_20261207/
```

## 七、后续可做

1. `media.loveya.ai`：新建 Bunny Zone + 迁移对象前缀，替换 `[MEDIA] ENDPOINT` 与页面 preconnect（`media.chinoir.life` 目前 53 个文件引用）。
2. `support@loveya.ai`：loveya.ai 现在没有 MX 记录，先挂着 `support@chinoir.life`。
3. `js/purchasePoints.js` / `js/subscriptions.js` 里还留着 `PM_CARD_ICON`（Visa/Mastercard 图）与卡登录态分支：
   目前是**不可达代码**（`flowpayEnabled` 为假、法币 0 条，`pmAvailable().card` 恒 false），页面不会渲染。
   如果以后要彻底删掉这条分支，记得连带删 `PM_CARD_ICON` 与 `updateFeeNote()` 里的卡分支。
4. 后台 SPA（`admin/dist`）已确认干净：标题 `Loveya Admin`，logo/favicon/login-logo 都是 loveya 资产，
   0 处 `chinoir`/`kelymi`；登录页 JS 里内联的 `alt:\`Sugus\`` 也已改成 `alt:\`Loveya\``（图片内容早被覆盖）。

## 八、单站支付差异怎么落地（`client_overrides/loveya-pay/`，2026-12-07 修正）

四个站共用同一份上游前端，`ai-girl-malaysia.com/` 里的任何提交都会在下一次
`sync_clients.py` 时推到 sugus / heygirl / kiss。**正确做法不是在上游加开关，而是走仓库
原有的客户差异化机制**：`client_overrides/<变体>/`（目录结构 = 站点根镜像，
见 `client_overrides/README.md` 与 SOP 第 3/7 条）。

| 位置 | 内容 |
|---|---|
| `client_overrides/loveya-pay/js/purchasePoints.js` | 上游版 + `PM_COIN_ICON`（含 USDT）+ `pmChainShort()` + `pmCoinRow()`：按 `/api/v1/recharge/channels` 渲染 |
| `client_overrides/loveya-pay/js/subscriptions.js` | 同上（订阅页共用 `renderMethods`） |
| `client_overrides/loveya-pay/taocan_files/usdt-tether.svg` | 40×40 Tether 图标（`taocan_files/` 属 `*_files`，默认不推，只有覆盖目录会带上去） |
| `CLIENTS["kelymi"]["overrides"]` | `client_overrides/loveya-pay`（`--client loveya` 是它的别名） |

- 上游 `ai-girl-malaysia.com/js/{purchasePoints,subscriptions}.js` **恢复成原始字节**
  （`git diff 50ef9598 -- …` 为空），sugus / heygirl / kiss 的支付行零变化。
- 效果：loveya 后台只剩 `USDT-（TRC20）` 一条通道 → 支付行显示 `Pay with / USDT · TRC-20 / Tether`；
  多币站仍显示 `Continue with / BTC · ETH · LTC`（它们后台是 7 条通道，本来就该给真实币种，
  但那是各自客户的决定，不在这次改动范围）。
- 覆盖机制的固有成本：上游这两个 js 升级后要手工把改动合并回覆盖目录
  （与 `image-sugus/` 的 `customVideo.js` 同理），README 里已写明。
- **走过的弯路（别再走）**：第一版在上游 js 里插 `window.PAY_COINS_DYNAMIC` 开关、
  由品牌包 `brand.js` 点亮。它确实让三站输出逐字节不变，但本质是把「站点分支」塞进共用代码，
  每加一个站就多一个开关，且同步时仍要推这两份文件给三站。已撤销（`84f95795` → 本次修正提交）。
  另外两条路也否掉了：给三站加 `exclude` 只挡服务器推送，`git checkout douyin/main -- ai-girl-malaysia.com/`
  仍会把新文件写进客户仓库，破坏「仓库 = 服务器」；改动不提交则 `sync_client()` 第 0 步会卡住其他站发布。

---

## 七、USDT 小额放开（2026-12-08）

背景：客户群里反馈「商户最低 10 刀，我们最低 3.99，小额没法收」。核查后两点要澄清：

1. **线上收款本来就是自建，不是商户。** `lp_recharge_channel` id=1 是自建 TRC-20 地址
   `TXg3h152z3MLE399oUqVU6p9MmKLfWjXMZ`（`confirm_mode=auto`、`api_key` 为空、扫链走 TronGrid
   公共接口），第三方商户通道 `status=0`。所谓「最低 10 刀」是这条自建渠道的
   `min_amount=10.00` 抄了商户起收额，跟商户无关。
2. **入账倍率与页面报价不一致（已修）。** `submitOrder()` 原来按
   `floor($amount) × diamond_rate`（=100）记账：$3.99 记 300 钻石，而页面
   `/api/v1/recharge/quote-amount?amount=3.99` 承诺 72（40 × 入门档首充加赠 80%），
   等于每笔小额白送 4 倍；$10 更是 1000 vs 100。同时 `floor()` 把 3.99 砍成 3，
   又把最低档做成全场最划算。现改为与页面同源报价：

   ```php
   $diamondAmount = (string) (int) $this->quoteByAmount($amount, $userId)['tokens'];
   ```

   与法币自选金额（`submitFiatCoinOrder()`）走同一条折算，`diamond_rate` 在这条路径上不再参与。

### 7.1 改动

| 位置 | 改动 |
|---|---|
| `lp_recharge_channel` id=1 | `min_amount` 10.00 → **3.99**（`diamond_rate` 保留 100，已不参与加密路径） |
| `php/app/live/service/RechargeService.php` | `submitOrder()` 入账改走 `quoteByAmount()`（线上单点补丁，已有 `.bak-20261208065803`） |
| 前端 | 无需改：`purchasePoints.js` 的 `CUSTOM_MIN=3.99`、`customAmountRange()` 本来就是 3.99 起 |

### 7.2 验证（CLI 直连线上库，逐笔建单后立即删除，订单表 27 → 27）

| 金额 | 结果 |
|---|---|
| 3.98 | 拒绝：`最低充值 3.99 USD` |
| 3.99 | `pay=3.99` / **72 钻石**（与页面报价一致） |
| 4.00 | `pay=4.00` / 40 钻石（脱离入门档，首充加赠不再生效） |
| 9.99 / 10.00 | 100 / 100 |
| 34.99 | 350 |
| 299.99 | 3750 |
| 300.00 | 拒绝：`金额需在 $3.99~$299.99 之间` |

### 7.3 遗留风险（运营侧要知会客户）

- **TRC-20 手续费由付款方承担**：每次转账约 1–2 USDT 等值能量（钱包通常从 USDT 余额里扣），
  $3.99 的单用户实际支出接近 $5–6，占比 30–50%。小额更适合当引流入口而不是主推档。
- **金额必须分毫不差**：扫链按 `pay_amount` 精确匹配，交易所提币扣手续费后到账金额对不上就匹配不到，
  单子会停在待付直到 2 小时过期。客服话术要写「按页面显示金额原样转，不要用交易所直接提币」。
- **无 TronGrid Key**：`cron_recharge.log` 里 `no_key=1`，扫链走公共接口，量上来会被限流导致到账延迟，
  建议申请免费 Key 填进渠道配置。
- **3.99 vs 4.00 的落差**：首充 80% 只挂在入门档，用户把金额滑到 4.00 反而少拿 32 钻石。
  要么把首充加赠改成「首充订单加赠」不限档位，要么前端把 3.99 做成唯一入口价、区间从 4.99 起。
