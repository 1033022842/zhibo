# chat-role-alias 回归与线上冒烟

> **品牌更名记录**：原 `kelymi`（`kelymi.autos`）站已于 2026-12-03 更名为 **chinoir**（`chinoir.life`）。本文档已同步替换品牌名；`kelymi-live.b-cdn.net` / `kelymi-media.b-cdn.net` 是 Bunny 的 Pull Zone 名，不能改名，故保持原样。

覆盖 Chat 页「角色串号 / 剧情缺失 / 动图与礼物入口」的那一整套修复：

- `home-N` 首页角色键与纯数字 `N` 内容键是**两套 id 空间**，同号会撞人；
- `link_url` 现在写成 `./Chat.html?id=home-<自己的 id>&content=<内容 id>`（导航键与内容绑定分开）；
- 旧格式 `?id=home-N`（无 `content`）仍按下标语义解析，旧深链不会失效。

## 目录

| 文件 | 作用 | 依赖 |
| --- | --- | --- |
| `persona_description_race.cjs` | 离线：慢网下 `paintPersona()` 不得把内部提示串写进 `#infomation` | 无 |
| `role_alias_fixture.cjs` | 离线：别名 / 真名 / 过期响应不得串角，动图状态无关断言 | 无 |
| `online_smoke.cjs` | 线上：四站角色资料、剧情、礼物、动图、箭头 | playwright-core + Chromium + 代理 |
| `verify_loop_and_scenario.cjs` | 线上：动图自动播放、箭头常显、Scenario 独立整宽卡片 | 同上 |

## 离线用例

```bash
node tests/chat-role-alias/persona_description_race.cjs
node tests/chat-role-alias/role_alias_fixture.cjs
```

输出 `{"ok": true, ...}` 即通过。

## 线上冒烟

国内机器直连三站会被 nginx geo 挡成 `403 Service not available in your region.`，必须走代理：

```bash
export SMOKE_PROXY=http://127.0.0.1:7890
node tests/chat-role-alias/online_smoke.cjs
node tests/chat-role-alias/verify_loop_and_scenario.cjs
```

脚本里写死的依赖路径（换机器要改）：

- `playwright-core`：`D:/ever/douyin/_clone_probe/drv/node_modules/playwright-core`
- Chromium：`C:/Users/a1033/AppData/Local/ms-playwright/chromium-1228/chrome-win64/chrome.exe`

站点域名：`www.sugus.ai` / `heygirl.live` / **`chinoir.life`**（不是 chinoir.ai）/ `kisss.ai`。

## 判定标准

- `scenario` 长度 > 0 且不含 `Appearance:` / `Personality:` 之类的提示串；
- `chatGifts` 返回 `enabled: true` 且条目数 9–11；
- 不点任何东西动图就应在播（`paused=false`、`readyState=4`），点箭头 3 次后左右箭头仍可见；
- Scenario 卡片宽度接近面板宽（≈面板宽 - 36），DOM 位于「简介 + Generate Image」块之后、`.fy-profile-meta`（Age 胶囊）之前。

chinoir 偶发「礼物按钮未显示 / 面板空」是冷 CDN 首次拉 `chatGifts` 的时序抖动，重跑即过；连续复现才当回归。
