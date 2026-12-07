#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""kiss 图标生成（2026-12-07）：favicon 取 logo2，App 图标取 logo3。

logo2 = 白底彩色渐变 K 形（浏览器标签页小图标）
    白底抠图：alpha 取「离白距离」，再做反预乘去白边，否则小尺寸下会有一圈灰边。
logo3 = 深底霓虹圆角方块（App 图标 / apple-touch-icon / PWA 192·512）
    原图本身就带圆角与边缘辉光，直接居中裁 8% 再缩放：裁掉的正是辉光与圆角外沿，
    交给 iOS/Android 自己那层遮罩去圆角，避免「双层圆角」露黑角。

用法：python make_icons.py
输出到 brand/kiss/assets/：
    kisss-favicon-v5.png            512  透明底标签页图标
    favicon.ico                     16/32/48 兜底（老客户端盲取 /favicon.ico）
    apple-touch-icon-kisss-v5.png   180  iOS 主屏
    kisss-icon-192.png / -512.png        Android / PWA（manifest 里同时标 any + maskable：
                                         图形本身集中在中央 ~62%，圆形遮罩裁不到）
"""
import os
import numpy as np
from PIL import Image

HERE = os.path.dirname(os.path.abspath(__file__))
KIT = os.path.dirname(HERE)
SRC = os.path.join(KIT, "source")
OUT = os.path.join(KIT, "brand", "kiss", "assets")

FAVICON_BOX = (225, 142, 1041, 1031)   # logo2 里 K 形的像素边界
CROP_RATIO = 0.08                      # logo3 四边各裁 8%，去掉辉光/自带圆角


def favicon():
    im = Image.open(os.path.join(SRC, "kisss-logo2.jpg")).convert("RGB")
    sub = np.asarray(im.crop(FAVICON_BOX)).astype(np.float32)
    # 离白距离 → alpha（>55 完全实心，保留浅色高光的部分透明）
    d = 255.0 - sub.min(axis=2)
    alpha = np.clip(d / 200.0, 0.0, 1.0)
    a3 = alpha[..., None]
    fg = np.clip((sub - (1.0 - a3) * 255.0) / np.maximum(a3, 0.08), 0, 255)
    rgba = np.dstack([fg, alpha * 255]).round().astype(np.uint8)
    glyph = Image.fromarray(rgba, "RGBA")

    size = 512
    target_h = int(size * 0.86)
    target_w = round(glyph.width * target_h / glyph.height)
    glyph = glyph.resize((target_w, target_h), Image.LANCZOS)
    canvas = Image.new("RGBA", (size, size), (0, 0, 0, 0))
    canvas.paste(glyph, ((size - target_w) // 2, (size - target_h) // 2), glyph)
    canvas.save(os.path.join(OUT, "kisss-favicon-v5.png"))
    # 老浏览器/杂项客户端会盲取 /favicon.ico：给一份 16/32/48 多尺寸
    canvas.save(os.path.join(OUT, "favicon.ico"),
                sizes=[(16, 16), (32, 32), (48, 48)])
    return canvas


def app_icons():
    im = Image.open(os.path.join(SRC, "kiss-logo3.jpg")).convert("RGB")
    w, h = im.size
    c = int(min(w, h) * CROP_RATIO)
    sq = im.crop((c, c, w - c, h - c))
    made = []
    for name, size in (("kisss-icon-512.png", 512), ("kisss-icon-192.png", 192),
                       ("apple-touch-icon-kisss-v5.png", 180)):
        sq.resize((size, size), Image.LANCZOS).save(os.path.join(OUT, name),
                                                    optimize=True)
        made.append((name, size))
    return made


if __name__ == "__main__":
    os.makedirs(OUT, exist_ok=True)
    favicon()
    made = app_icons()
    for name, size in made:
        p = os.path.join(OUT, name)
        print("%-34s %4d  %6d B" % (name, size, os.path.getsize(p)))
