# loveya-pay —— 支付行按后台真实通道渲染（仅 loveya）

## 为什么有这个变体

loveya（原 kelymi，`loveya.ai`）只收 **USDT-TRC20** 一条链上通道。上游
`js/purchasePoints.js` / `js/subscriptions.js` 的链上支付行是写死的三个币种：

```js
sub: 'BTC · ETH · LTC',  icons: PM_COIN_ICON.BTC + PM_COIN_ICON.ETH + PM_COIN_ICON.LTC
```

后台只有 USDT 时，实测会显示「Continue with / BTC · ETH · LTC」，点进去落到 USDT 收款页，
用户看到的是三个一分都付不了的币。

本变体把这一行改成**按 `/api/v1/recharge/channels` 返回的通道渲染**：

| 后台状态 | 前台显示 |
|---|---|
| 1 条 USDT-TRC20 | 标题 `Pay with`，副标题 `USDT · TRC-20`，图标 Tether |
| 多币多链 | 标题 `Continue with`，副标题 `BTC · ETH · LTC · USDT +N`，最多 3 个图标 + `+N` |
| 0 条 | 保持 `pmAvailable().crypto === false`，整行不出现（与上游一致） |

`sugus` / `heygirl` 后台是 7 条通道（USDT/ETH/TRX/USDC/BNB 等），`kiss` 全关；
它们继续用上游写死的三币版本 —— **本目录不参与它们的同步**。

## 覆盖清单

| 文件 | 说明 |
|---|---|
| `js/purchasePoints.js` | 上游版 + `PM_COIN_ICON`（含 USDT 图标）+ `pmChainShort()` + `pmCoinRow()` 动态渲染；`PM_CARD_ICON` 保留（卡支付受 `.env [FLOWPAY_DISABLED]` 与后台通道双重关闭，属不可达代码） |
| `js/subscriptions.js` | 同上（订阅页走同一套 `renderMethods`） |
| `taocan_files/usdt-tether.svg` | 40×40 Tether 图标（#26A17B 圆底 + 白色 ₮）。放这里是因为 `taocan_files/` 属 `*_files` 素材目录，默认 `in_scope()` 不推，只有覆盖目录会带上去 |

## 维护约定

- **改上游同名文件时不要顺手改这两个 js 的支付行**：上游只服务 sugus/heygirl/kiss，
  改了它们才是真的会串站；loveya 的差异只在本目录。
- 上游这两个 js 升级（新增支付方式、改 `renderMethods`）后，本目录要跟一次
  `diff ai-girl-malaysia.com/js/purchasePoints.js client_overrides/loveya-pay/js/purchasePoints.js`，
  把上游改动合并进来 —— 否则 loveya 会停在旧实现（这是覆盖机制的固有成本，
  与 `image-sugus/` 那份 `customVideo.js` 同理）。
- 改完必须升 `purchasePoints.html` / `Subscriptions.html` 里的 `?v=`（JS 是 30 天 immutable）。
- 历史：2026-12-07 第一版是在上游 js 里插 `window.PAY_COINS_DYNAMIC` 开关、由品牌包点亮，
  违反「单站差异不进上游」的约定，已撤销并改成本覆盖目录。
