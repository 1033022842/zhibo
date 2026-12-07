#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""kiss: 把「可安装为桌面/主屏应用」所需的 head 片段注入站点所有 HTML（幂等）。

做三件事：
1. 图标版本号：kisss-favicon-v4 → v5、apple-touch-icon-kisss-v4 → v5（带 ?v=STAMP）
2. 补齐 PWA head：manifest / theme-color / apple-mobile-web-app-* / SW 注册
3. 用 <!-- pwa:kisss:start --> 标记块，重跑只更新块内内容，不会越叠越多；
   页面原本没有 rel="icon" 的才补一条指向 v5 favicon

用法: pwa_head.py <site_dir> [stamp]
"""
import os
import re
import sys

MARK_START = "<!-- pwa:kisss:start -->"
MARK_END = "<!-- pwa:kisss:end -->"
THEME = "#18181b"          # 与站点底色一致；site-manifest.json 的 theme/background 同值
FAVICON = "kisss-favicon-v5.png"
TOUCH = "apple-touch-icon-kisss-v5.png"


def head_block(stamp, need_icon, need_touch):
    lines = [MARK_START, '<link rel="manifest" href="./site-manifest.json">']
    if need_icon:
        lines.append('<link rel="icon" type="image/png" href="./%s?v=%s">'
                     % (FAVICON, stamp))
    if need_touch:
        lines.append('<link rel="apple-touch-icon" sizes="180x180" href="./%s?v=%s">'
                     % (TOUCH, stamp))
    lines += [
        '<meta name="theme-color" content="%s">' % THEME,
        '<meta name="mobile-web-app-capable" content="yes">',
        '<meta name="apple-mobile-web-app-capable" content="yes">',
        # 站点 viewport 没开 viewport-fit=cover、也没有 env(safe-area-inset) 内边距，
        # 用 black-translucent 会让顶栏钻到状态栏下面；black 是不透明黑条，内容从下方开始。
        '<meta name="apple-mobile-web-app-status-bar-style" content="black">',
        "<script>if('serviceWorker' in navigator){"
        "window.addEventListener('load',function(){"
        "navigator.serviceWorker.register('./sw.js').catch(function(){})})}</script>",
        MARK_END,
    ]
    return "\n".join(lines)


def patch(path, stamp):
    with open(path, "rb") as f:
        raw = f.read()
    crlf = b"\r\n" in raw
    # 统一按 LF 处理，最后按原行尾写回——否则 CRLF 页面上摘块会残留 \r\n，每跑一次多一行
    src = raw.decode("utf-8", "surrogateescape").replace("\r\n", "\n")
    before = src

    # 先把自己的标记块（连同其后的换行）摘掉：之后所有判断/写入都在「干净页面」上做，
    # 这样重跑结果逐字节稳定，也不会每跑一次多一行空白。
    stripped = re.sub(re.escape(MARK_START) + r".*?" + re.escape(MARK_END) + r"\n?", "",
                      src, flags=re.S)
    stripped = re.sub(r'kisss-favicon-v[0-9]+\.png(\?v=[^"\']*)?',
                      FAVICON + '?v=%s' % stamp, stripped)
    stripped = re.sub(r'apple-touch-icon-kisss-v[0-9]+\.png(\?v=[^"\']*)?',
                      TOUCH + '?v=%s' % stamp, stripped)
    if "</head>" not in stripped:
        return "no-head"

    block = head_block(stamp,
                       need_icon=('rel="icon"' not in stripped),
                       need_touch=('rel="apple-touch-icon"' not in stripped))
    src = stripped.replace("</head>", block + "\n</head>", 1)

    if src == before:
        return "same"
    if crlf:
        src = src.replace("\n", "\r\n")
    out = src.encode("utf-8", "surrogateescape")
    with open(path, "wb") as f:
        f.write(out)
    return "ok"


def main():
    site = sys.argv[1]
    stamp = sys.argv[2] if len(sys.argv) > 2 else "1"
    stats = {}
    for name in sorted(os.listdir(site)):
        if not name.endswith(".html"):
            continue
        r = patch(os.path.join(site, name), stamp)
        stats[r] = stats.get(r, 0) + 1
    print("   pwa head: " + ", ".join("%s=%d" % (k, v) for k, v in sorted(stats.items())))
    return 0


if __name__ == "__main__":
    sys.exit(main())
