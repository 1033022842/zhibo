#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""从 source/loveya-master.jpg 生成 loveya 品牌资产（可重复执行）。

产出（brand/loveya/assets/）：
  loveya-favicon-v2.png        500x500  黑色圆角方块 L 图标（PWA 图标 / 浏览器标签）
  apple-touch-icon-loveya-v2.png 180x180 iOS 桌面图标
  loveya-wordmark.png          高 110   透明底 loveya.AI 字标（页脚 logo 兜底）
  loveya-wordmark@2x.png       高 220   2x 字标
  loveya-logo.png              高 120   登录/弹窗用字标
  login-logo.png               宽 320   后台登录页字标
  share_card_loveya.png        1200x630 分享卡（og:image）
  loveya-mark.png              透明底 L 标记（可混排进深色/浅色背景）
"""
import json
import os

import numpy as np
from PIL import Image, ImageDraw, ImageFilter

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SRC = os.path.join(ROOT, "source", "loveya-master.jpg")
OUT = os.path.join(ROOT, "brand", "loveya", "assets")
os.makedirs(OUT, exist_ok=True)

# 主图（1280x1280）里各元素的实测边界
ICON_BOX = (84, 73, 1192, 1203)     # 黑色圆角方块
MARK_BOX = (430, 242, 880, 772)     # 粉红手写体 L
WORD_BOX = (308, 813, 1044, 985)    # loveya.AI 字标（含 y 的降部）
BG_BG = (22, 23, 28)                # 方块底色 #16171c

master = Image.open(SRC).convert("RGB")
arr = np.asarray(master).astype(np.int16)


def cut(box, floor=30, ceil=205):
    """从黑底主图里抠出元素，生成透明 PNG。

    alpha 取亮度线性映射（保留抗锯齿），再做一次反预乘去底色：
    obs = a*F + (1-a)*B  ⇒  F = (obs - (1-a)*B) / a，其中 B 是方块底色。
    不去底色的话，半透明边缘会带一圈灰黑色脏边，贴在深色页面上看得出来。
    """
    x0, y0, x1, y1 = box
    sub = arr[y0:y1, x0:x1].astype(np.float32)
    bg = np.array(BG_BG, dtype=np.float32)
    lum = sub.max(axis=2)
    alpha = np.clip((lum - floor) / (ceil - floor), 0.0, 1.0)
    a3 = alpha[..., None]
    safe = np.maximum(a3, 0.06)
    fg = np.clip((sub - (1.0 - a3) * bg) / safe, 0, 255)
    alpha = np.where(alpha < 0.04, 0.0, alpha)
    out = np.dstack([fg, (alpha * 255)]).round().astype(np.uint8)
    return Image.fromarray(out, "RGBA")


def scaled(img, height=None, width=None):
    w, h = img.size
    if height:
        width = round(w * height / h)
    else:
        height = round(h * width / w)
    return img.resize((max(1, width), max(1, height)), Image.LANCZOS)


mark = cut(MARK_BOX, floor=40, ceil=210)
word = cut(WORD_BOX, floor=40, ceil=215)

def app_icon(size, radius_ratio=0.225, mark_ratio=0.62):
    """小尺寸图标只放 L：黑色圆角方块 + 居中粉红标记（字标在 32px 下会糊成一团）。"""
    canvas = Image.new("RGBA", (size, size), (0, 0, 0, 0))
    mask = Image.new("L", (size, size), 0)
    ImageDraw.Draw(mask).rounded_rectangle(
        (0, 0, size - 1, size - 1), radius=int(size * radius_ratio), fill=255
    )
    bg = Image.new("RGBA", (size, size), BG_BG + (255,))
    canvas.paste(bg, (0, 0), mask)
    m = scaled(mark, height=int(size * mark_ratio))
    canvas.paste(m, ((size - m.width) // 2, int(size * 0.185)), m)
    return canvas


# ── 图标：黑色圆角方块 + 居中 L ──
app_icon(500).save(os.path.join(OUT, "loveya-favicon-v2.png"))
app_icon(180).save(os.path.join(OUT, "apple-touch-icon-loveya-v2.png"))
app_icon(512).save(os.path.join(OUT, "loveya-icon-512.png"))
# 分享卡沿用主图的完整 lockup 素材（字标另行排版）

# ── 字标系列 ──
scaled(word, height=110).save(os.path.join(OUT, "loveya-wordmark.png"))
scaled(word, height=220).save(os.path.join(OUT, "loveya-wordmark@2x.png"))
scaled(word, height=120).save(os.path.join(OUT, "loveya-logo.png"))
scaled(word, width=320).save(os.path.join(OUT, "login-logo.png"))
scaled(mark, height=512).save(os.path.join(OUT, "loveya-mark.png"))

# ── 分享卡 1200x630 ──
W, H = 1200, 630
card = Image.new("RGB", (W, H), BG_BG)
glow = Image.new("L", (W, H), 0)
gd = ImageDraw.Draw(glow)
gd.ellipse((W // 2 - 420, -260, W // 2 + 420, 420), fill=90)
glow = glow.filter(ImageFilter.GaussianBlur(120))
tint = Image.new("RGB", (W, H), (232, 78, 138))
card = Image.composite(tint, card, glow.point(lambda v: int(v * 0.55)))

m = scaled(mark, height=300)
card.paste(m, ((W - m.width) // 2, 62), m)
w2 = scaled(word, height=92)
card.paste(w2, ((W - w2.width) // 2, 392), w2)

tag = Image.new("RGBA", (W, 60), (0, 0, 0, 0))
td = ImageDraw.Draw(tag)
td.line([(W // 2 - 232, 28), (W // 2 - 96, 28)], fill=(235, 92, 148, 255), width=3)
td.line([(W // 2 + 96, 28), (W // 2 + 232, 28)], fill=(235, 92, 148, 255), width=3)
card = card.convert("RGBA")
card.paste(tag, (0, 500), tag)
card.convert("RGB").save(os.path.join(OUT, "share_card_loveya.png"), quality=92)

# ── PWA 清单 ──
manifest = {
    "name": "loveya.AI",
    "short_name": "loveya",
    "start_url": "./Home.html",
    "scope": "./",
    "display": "standalone",
    "background_color": "#18181b",
    "theme_color": "#18181b",
    "icons": [
        {"src": "./loveya-favicon-v2.png", "sizes": "500x500", "type": "image/png"},
        {"src": "./apple-touch-icon-loveya-v2.png", "sizes": "180x180", "type": "image/png"},
    ],
}
with open(os.path.join(OUT, "site-manifest.json"), "w", encoding="utf-8") as f:
    json.dump(manifest, f, ensure_ascii=False, indent=2)
    f.write("\n")

for name in sorted(os.listdir(OUT)):
    p = os.path.join(OUT, name)
    print("%-34s %8d B" % (name, os.path.getsize(p)))
