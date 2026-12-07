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

## 八、跨站共用代码怎么改才不伤其他站（`window.PAY_COINS_DYNAMIC`）

四个站共用同一份上游前端，任何提交到 `ai-girl-malaysia.com/js/` 的改动都会在下一次
`sync_clients.py` 时被推到 sugus / heygirl / kiss。所以「只给 loveya 改支付展示」这件事
不能靠改文件本身，只能靠开关：

```js
// js/purchasePoints.js、js/subscriptions.js 里的 pmCoinRow()
if (!window.PAY_COINS_DYNAMIC) {
    return { title: 'Continue with', sub: 'BTC \u00b7 ETH \u00b7 LTC',
             icons: PM_COIN_ICON.BTC + PM_COIN_ICON.ETH + PM_COIN_ICON.LTC }
}
```

- 开关**由品牌包打开**：`brand/loveya/assets/brand.js` 第二行 `window.PAY_COINS_DYNAMIC = true`，
  由 `apply_brand_loveya.sh` 拷到 `js/brand.js`；sugus / heygirl / kiss 的 `brand.js` 没有这句。
- 为什么不是给三站加 `exclude`：`exclude` 只挡服务器推送，`sync_clients.py` 里
  `git checkout douyin/main -- ai-girl-malaysia.com/` 仍会把新文件写进客户仓库，
  于是「仓库 = 服务器」这条约束当场破掉，下次同步又会来回打架。开关是唯一不破坏该约束的做法。
- 为什么不是改动后停在上游不提交：`sync_client()` 第 0 步会拒绝在 `ai-girl-malaysia.com`
  有未提交改动时同步，一提交就卡死其他站的发布。
- 已实测两种分支（用仓库里的真实代码跑 node）：开关关闭时输出
  `Continue with / BTC · ETH · LTC / Bitcoin+Ethereum+Litecoin` 三个图标，与改动前逐字节一致；
  开关打开且后台只有 USDT-TRC20 时输出 `Pay with / USDT · TRC-20 / Tether USD`。
- 全部站点都切到「按后台通道渲染」后，删掉这段 legacy 分支和 `PAY_COINS_DYNAMIC` 即可。
