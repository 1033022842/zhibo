# PWA 可安装：四站落地记录（2026-12-07）

> 结论先说：四个站在 Chrome 里都能装成桌面/主屏应用了（`installabilityErrors = []`，
> service worker `activated`）。谁要复现或给新站上线，照第 3 节的四条命令走即可。

## 1. 之前为什么装不了

站点能"收藏"不等于能"安装"。Chrome 判可安装要同时满足：

1. 有 `<link rel="manifest">`，且 manifest 里 **至少一个 144px 以上的图标**；
2. 有 `display: standalone`（或 `minimal-ui` / `fullscreen`）；
3. **注册了 service worker**，且它有 `fetch` 监听（不要求真的缓存东西）。

kiss 补之前四站里只有 kiss 有这套东西，loveya / heygirl / sugus 三个站连 manifest 链接都没有，
所以地址栏永远不出现"安装"图标。heygirl 更绕：`site-manifest.json` 和 `icon-192-heygirl.png`
其实早就躺在服务器上了，但**只有 invite / settings / taocan / tokens 四个没人链的孤儿页**引用了它，
真正的入口页（Home / Login / Subscriptions …）一个都没有 → 等于没做。

## 2. 本次做了什么

| 站 | 标签页图标 | 桌面/主屏图标 | manifest | sw.js | 可安装 |
|---|---|---|---|---|---|
| kiss | `kisss-favicon-v5.png`（白底彩色 K 抠透明） | `kisss-icon-192/512`、`kisss-icon-maskable-512`、`apple-touch 180`（深底霓虹 K） | ✅ | ✅ | ✅ |
| loveya | `loveya-favicon-v2.png`（沿用） | `loveya-icon-192/512`、`loveya-icon-maskable-512`、`loveya-apple-touch-180` | ✅ | ✅ | ✅ |
| heygirl | `heygirl-favicon-v4.png`（沿用） | `heygirl-icon-192/512`、`heygirl-icon-maskable-512`、`heygirl-apple-touch-180` | ✅ | ✅ | ✅ |
| sugus | `sugus-favicon-v2.png`（沿用） | `sugus-icon-192/512`、`sugus-icon-maskable-512`、`sugus-apple-touch-180` | ✅ | ✅ | ✅ |

标签页图标三站没换图（用户只要求换 kiss 的），沿用原来的品牌 mark；**桌面/主屏图标是新生成的**，
因为 iOS / Android 会把标签页那枚透明小图直接糊成黑底，必须单独出「方形带底」的一组。

### 2.1 图标怎么来的

- **loveya**：源图 `loveya-icon-512.png`（黑色圆角底 + 粉 L）。满幅，先内缩 3% 把原图自带的圆角描边切掉，
  maskable 版本把内容缩到 72% 铺在同一块 `#16171c` 底上 —— 底色和图标底色一致，所以 padding 完全看不出来。
- **heygirl**：源图 `heygirl-favicon-v4.png`（512 的粉色 H 方图）。满幅直接用，maskable 缩到 86%、
  背景用源图自己高斯模糊后铺底，交界是软的，不会有硬方块。
- **sugus**：源图 `sugus-favicon-v2.png`（透明底的糖果）。先按 alpha 裁到内容边界，再贴到 `#FFEDF2` 粉底上，
  内容 80% / maskable 68%。**踩坑**：透明图直接缩放，缩放核会把透明像素的 RGB 混进边缘，
  糖果四周会糊出一圈白雾；正确做法是先把图压到目标底色上、再缩放整体。

三张 maskable 都在圆圈里试过遮罩，主体（L / H / 糖果）都在安全区内。

### 2.2 工具

`D:\ever\douyin\douyin\.zcode\tools\pwa_kit.py`（三套品牌包里各有一份副本 `tools/pwa_kit.py`）：

```bash
# 生成：一张方形源图 → 192/512/maskable/apple-touch + site-manifest.json + sw.js
python pwa_kit.py gen --src 源图.png --out 输出目录 --slug loveya \
  --name "Loveya.AI" --short Loveya --theme '#131313' --bg '#131313' \
  --plate 'solid:#16171c' --content 1.0 --trim 0.03 --maskable-content 0.72

# 注入：给站点所有 HTML 补 manifest / theme-color / iOS meta / SW 注册（幂等，带标记块）
python pwa_kit.py inject --site . --slug loveya --title Loveya --theme '#131313' --ver 20261207

# 体检：每页 manifest / theme / SW / apple-touch 各几个，有没有重复
python pwa_kit.py check --site . --slug loveya
```

`inject` 的几个要点（都是踩出来的）：

- 标记块 `<!-- pwa:<slug>:start/end -->` 先摘后插，跑第二遍输出 `旧块替换 62`、页面不变；
- **页面本来就有 manifest 链接的，块里不再插第二份**（heygirl 那四个孤儿页就是这种情况，
  重复插会让浏览器按顺序取第一个，新旧地址各指一份）；
- `rel="icon"` / `rel="apple-touch-icon"` 只在页面已有的时候**就地改 href**，不额外插；
- 站点 HTML 是 CRLF，读写都归一化成 LF 再按原行尾写回，否则跑一次整文件行尾就变。

### 2.3 nginx：两处都要改（最容易漏的一步）

`/ai/` 的 `add_header Cache-Control $ai_cache` 把 `.js` 打 30 天 `immutable`，`sw.js` 会被一起钉死 ——
现象是文件明明换了，浏览器还在用旧的 SW，安装图标时有时无。所以每台机器都要加精确匹配，
**并且站点 vhost 与 Bunny 回源口（8081）两份配置都要加**：

```nginx
location = /ai/sw.js {
    alias /www/wwwroot/douyin/ai-girl-malaysia.com/sw.js;
    default_type application/javascript;
    add_header Cache-Control "no-cache, must-revalidate";
    add_header Service-Worker-Allowed "/ai/";
}
location = /ai/site-manifest.json {
    alias /www/wwwroot/douyin/ai-girl-malaysia.com/site-manifest.json;
    default_type application/manifest+json;
    add_header Cache-Control "no-cache, must-revalidate";
}
```

| 站 | 改的文件 | 备份 |
|---|---|---|
| kiss | `sites-enabled/kiss.conf`、`kiss-cdn-origin.conf` | `/root/*.bak_*` |
| loveya | `sites-enabled/zhibo.conf`、`kelymi-cdn-origin.conf` | `/root/*.bak_pwa_*` |
| heygirl | `sites-enabled/zhibo.conf`、`heygirl-cdn-origin.conf` | `/root/*.bak_pwa_*` |
| sugus | `sites-enabled/douyin`（80 与 443 两个 server 块各一处） | `/root/douyin.bak_pwa_*` |

排查口诀：**源站已经 no-cache、公网还是 immutable → 说明只改了 vhost，没改回源口**。

### 2.4 重部署不丢

`pwa_apply.sh` 放在每套品牌包的 `tools/` 下，做三件事：拷图标/manifest/sw → `inject` → `check`，全程幂等。
已挂进品牌脚本末尾：

- `apply_brand_loveya.sh` → 第 4 步
- heygirl 的 `apply_brand.sh` → 第 4 步
- kiss 的 `apply_brand.sh` → 它用的是自己的 `pwa_head.py`，效果等价
- sugus 没有品牌脚本（它就是上游本体），重装后手动跑一次：
  `bash /opt/brand-kit/tools/pwa_apply.sh`（服务器上已建好 `/opt/brand-kit`）

## 3. 实测

Playwright 起真 Chromium 三份持久化 profile，读 CDP 的 `Page.getInstallabilityErrors`
（就是地址栏那个安装图标的判定），四站 × 三端：

| 站 | desktop-chrome | android-pixel5 | iphone-14 |
|---|---|---|---|
| loveya.ai | `[]` / activated | `[]` / activated | `[]` / activated |
| heygirl.live | `[]` / activated | `[]` / activated | `[]` / activated |
| sugus.ai | `[]` / activated | `[]` / activated | `[]` / activated |
| kisss.ai | `[]` / activated | `[]` / activated | `[]` / activated |

脚本：`D:\ever\douyin\_pwa_check\check.js`（`PWA_URL=... PWA_TAG=... node check.js`）。
线上缓存头核对：`sw.js`、`site-manifest.json` 均 `no-cache, must-revalidate`；图标仍是 7 天。

**人工验证（各一次）**

- 电脑 Chrome：打开 `/ai/Home.html` → 地址栏右侧出现安装图标 → 装完桌面有快捷方式；
- 安卓 Chrome：菜单 → 添加到主屏幕 / 安装应用；
- iPhone Safari：分享 → 添加到主屏幕（iOS 没有自动化接口，只能真机点一次；图标标题取
  `apple-mobile-web-app-title`，四站分别是 Loveya / heygirl / Sugus / Kisss）。

## 4. 回滚

| 站 | 站点备份 | nginx 备份 |
|---|---|---|
| loveya | `/root/site_backup_before_pwa_202612070659.tgz` | `/root/zhibo.conf.bak_pwa_*`、`/root/kelymi-cdn-origin.conf.bak_pwa_*` |
| heygirl | `/root/site_backup_before_pwa_*.tgz` | `/root/zhibo.conf.bak_pwa_*`、`/root/heygirl-cdn-origin.conf.bak_pwa_*` |
| sugus | `/root/site_backup_before_pwa_*.tgz` | `/root/douyin.bak_pwa_*` |
| kiss | `/root/site_backup_before_pwa_202612071439.tgz` | `/root/kiss*.conf.bak_*` |

只撤 HTML 注入不动 nginx：`git checkout` 回站点源码后重跑一次同步即可（manifest/sw 文件留着无害）。

## 5. 遗留

- **w16.com 当前 502**（回源不通），本次没动；恢复后照第 2、3 节走一遍即可，参数 `--slug w16 --name "w16.com"`。
- 站点根还留着历代旧图标（`sugus-favicon.png`、`icon-192-v3.png`、`apple-touch-icon-chinoir-v1.png` 等），
  已无页面引用，保留作回滚素材；要清就单独清，别和品牌脚本混在一起。
- `theme-color`：四站统一 `#131313`（页面底色），kiss 早先是 `#18181b`，肉眼无差，未再改。
