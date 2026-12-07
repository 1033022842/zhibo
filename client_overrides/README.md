# client_overrides —— 客户差异化页面

> **品牌更名记录**：原 `kelymi`（`kelymi.autos`）站已于 2026-12-03 更名为 **chinoir**（`chinoir.life`）。本文档已同步替换品牌名；`kelymi-live.b-cdn.net` / `kelymi-media.b-cdn.net` 是 Bunny 的 Pull Zone 名，不能改名，故保持原样。

某些页面只在个别客户上需要**完全不同的实现**时，把客户版放在这里；
上游 `ai-girl-malaysia.com/` 里的同名文件继续只服务其余客户。


## 部署前必须先同步 Gitee（强制）

任何部署到服务器的操作，**之前**必须按顺序执行：

```bash
cd /root/deploy/zhibo
git fetch origin
git log main..origin/main --oneline   # 有输出 = 同事有新改动，先 rebase 合并
git pull --rebase origin main
git push origin main
```

- 本地领先 origin：说明自己/上次改动还没推送 → 推送后再部署。
- origin 领先本地：说明同事有新改动 → `git pull --rebase` 合并并解决冲突后再推送。
- **不先推送就部署** = 下一次同步/checkout 会用仓库当前状态覆盖线上，
  会把同事的改动直接抹掉（2026-11-07 已发生一次：More 菜单门控、Create 菜单、
  入口清理、注册发放补丁被旧文件覆盖）。
- 部署完成后也必须再 `git push`，保持 Gitee 与线上一致。

## 当前配置

| 变体目录 | 应用客户 | 覆盖文件 | 说明 |
|---|---|---|---|
| `image-sugus/` | sugus | `Image.html`、`js/customVideo.js`（`media/gs/` 由服务器按 `media-src/` 清单自拉，不入库也不随同步上传） | 新版图片页（瀑布流卡片视频自动播放 + 生成器式弹窗）+ AI 工作室卡片 |
| `image-heygirl/` | heygirl | `Image.html`、`js/customVideo.js` | 同上（与 sugus 同客户，功能须保持一致） |
| `loveya-pay/` | loveya（原 kelymi） | `js/purchasePoints.js`、`js/subscriptions.js`、`taocan_files/usdt-tether.svg` | 支付行按后台真实通道渲染，单通道时显示 `USDT · TRC-20`（loveya 只收 USDT-TRC20）；其余三站继续用上游写死 BTC·ETH·LTC 的版本 |
| `inviter-kiss/` | kiss | `Inviter.html` | Kiss 联盟计划专版（30% Revenue Share / CPA、USD 佣金与 Tokens 分离、钱包记录）；上游 `Inviter.html` 继续服务其余客户，主站同步不会覆盖此页 |

> **sugus 与 heygirl 是同一个客户**，两份覆盖文件除脚本版本号（`shell-new.js?v=`、
> `creator-guide.js?v=`）外应保持内容一致。改一处必须同步另一处。
> chinoir / kiss 是别的客户，新版图片页和 AI 工作室卡片**都不部署**给它们。
> **loveya 的支付渲染也在本目录**（`loveya-pay/`）：它只收 USDT-TRC20，需要按
> `/api/v1/recharge/channels` 动态渲染；上游两个 js 保持写死的 BTC·ETH·LTC，
> 所以 sugus / heygirl / kiss 的支付行一个字节都没变（2026-12-07）。

页面若带专属脚本（`Image.html` 引用 `./js/customVideo.js`），**必须一并覆盖**：
只覆盖 HTML 会让客户页加载上游脚本，DOM 与逻辑对不上（新版页面无渲染、控制台报错）。

谁在用哪份，永远以 `.zcode/sync_clients.py` 里各客户的 `"overrides"` 字段为准：

```bash
grep -n overrides .zcode/sync_clients.py
```

## 目录规则

- 目录结构 = **站点根镜像**（不是 `ai-girl-malaysia.com/` 镜像）：
  `client_overrides/image-sugus/Image.html` → 站点 `/Image.html`
  `client_overrides/image-sugus/js/foo.js` → 站点 `/js/foo.js`
- 以 `.` 开头的文件（如 `.gitkeep`）不会发布
- 覆盖文件不在 git blob 快照里，每次同步都会重传（同尺寸自动跳过），请保持体积小
- **素材目录不进站点**：`media-src/`（清单 `clips-manifest.json` + 抓取脚本 `fetch_media.py`）
  由 `OVERRIDE_SKIP_DIRS` 排除；205MB 的 `media/gs/` 由服务器执行
  `python3 fetch_media.py` 自己从公开 CDN 拉，**不要**放进覆盖目录（否则每次同步都会重传 205MB）
- 没有配 `overrides` 的客户（chinoir）继续用上游基线，改这里不会影响它
- **AI 工作室卡片（aiShort 通道）只给 sugus + heygirl**：除这两个覆盖页，还需要
  `media/gs/` 素材、`lp_short_preset` 表、`AiShort.php` 控制器、GPU 上对应的
  `custom-short-worker@<站点>` 实例。接入清单见 `docs/多客户同步SOP.md` 第四节。

## 分发时脚本自动做什么

`python .zcode/sync_clients.py --client sugus` 会：

1. 把被覆盖的路径（如 `ai-girl-malaysia.com/Image.html`）从本次推送清单剔除，不推上游版；
2. 增量文件推完后补传覆盖文件（跳板 / 直连两条链路都支持）；
3. 直连客户再跑 `apply_brand.sh`，品牌替换作用在覆盖页上；
4. 客户仓库 `git checkout douyin/main -- ai-girl-malaysia.com/` 之后，把覆盖文件写回仓库再提交，
   保证「服务器 = 客户仓库」；
5. 发布前自检一并扫覆盖文件（candy.ai / uta-api / 品牌串 / canonical）。

## 红线

- 改 sugus / heygirl 的 `Image.html` 或 `js/customVideo.js` **只能改对应变体目录**；
  改上游 `ai-girl-malaysia.com/Image.html` 只会影响 chinoir / kiss。
- 同理，loveya 的支付渲染只能改 `loveya-pay/` 里的两个 js；**不要**在共用 js 里加
  「站点开关」来承载单站差异（2026-12-07 试过 `PAY_COINS_DYNAMIC`，已撤销）。
- 只覆盖 HTML 不覆盖配套脚本（或反之）会造成「页面新、逻辑旧」，两者必须成对更新。
- 不要手改客户服务器上的覆盖页，也不要在客户仓库里手敲
  `git checkout douyin/main -- ai-girl-malaysia.com/Image.html`（会把客户版冲掉）。
- 新增变体或调整应用客户时，同步更新：本 README 表格、`docs/多客户同步SOP.md`、
  `.zcode/skills/client-sync/SKILL.md`。

## 协作约定（Gitee）

- 只有一个仓库、一条 `main`，**不建客户分支、不建客户专属仓库放差异化页面**。
- `main` 设为保护分支，改动走 Pull Request；PR 描述注明「是否改动了 `client_overrides/`」。
- 同事拉取 `main` 后，打开上游同名文件会看到头部注释，指向本目录，避免误改。
