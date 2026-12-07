#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""PWA 落地工具：生成图标 / manifest / service worker，并把 head 注入静态站。

三个子命令：

  gen    从一张方形源图生成 192 / 512 / maskable-512 / apple-touch-180 + manifest + sw.js
  inject 把 manifest / theme-color / iOS meta / SW 注册注入站点所有 HTML（幂等，带标记块）
  check  体检：每页 manifest、theme-color、SW 注册、apple-touch 各几个，有没有重复

设计要点（踩过的坑都写在注释里）：
  * 标记块内联在 <head> 里，重复执行先摘掉旧块再插，避免越跑越多；
  * 站点 HTML 是 CRLF，读的时候归一化成 \\n、写回时按原行尾，否则每跑一次整文件行尾就变；
  * rel="icon" / rel="apple-touch-icon" 只在页面本来有的时候就地改 href，不额外插第二份
    （重复插会让浏览器按顺序取最后一个，v4 旧图就会盖掉新图）；
  * SW 是空 fetch 处理器，只为满足可安装判定，不缓存任何请求（JWT 在 localStorage，缓存会串号）。
"""

import argparse
import io
import json
import os
import re
import sys

try:
    from PIL import Image, ImageDraw, ImageFilter
except ImportError:  # gen 需要 PIL；inject/check 只用标准库，服务器上不用装
    Image = None


# ────────────────────────── 图标生成 ──────────────────────────

def _hex(c):
    c = c.lstrip('#')
    if len(c) == 3:
        c = ''.join(ch * 2 for ch in c)
    return tuple(int(c[i:i + 2], 16) for i in (0, 2, 4))


def _plate(size, kind):
    """底色板：solid / gradient / blur（blur 由调用方叠）"""
    if kind.startswith('solid:'):
        img = Image.new('RGB', (size, size), _hex(kind.split(':', 1)[1]))
        return img
    if kind.startswith('gradient:'):
        _, top, bottom = kind.split(':', 2)
        top, bottom = _hex(top), _hex(bottom)
        img = Image.new('RGB', (size, size))
        d = ImageDraw.Draw(img)
        for y in range(size):
            t = y / max(size - 1, 1)
            d.line([(0, y), (size, y)],
                   fill=tuple(round(top[i] + (bottom[i] - top[i]) * t) for i in range(3)))
        return img
    return None


def compose(src, size, content=0.86, plate=None, radius_ratio=0.0, trim=0.0):
    """把源图放进 size×size 画布。content = 内容占画布的比例（1.0 = 满幅）。

    trim: 先往里裁掉百分之几（去掉源图自带的描边/圆角残留，否则会看到一个细框）。
    """
    canvas = Image.new('RGBA', (size, size), (0, 0, 0, 0))
    plate = None if plate in (None, 'none') else plate

    if plate is None:
        pass  # 完全透明（标签页图标用）
    elif plate.startswith('blur:'):
        # 用源图自身糊成背景，边缘颜色自然，不会有色块接缝
        b = src.convert('RGB').resize((size, size), Image.LANCZOS)
        b = b.filter(ImageFilter.GaussianBlur(size * 0.07))
        canvas = b.convert('RGBA')
    else:
        canvas = _plate(size, plate).convert('RGBA')

    fg = src.convert('RGBA')
    if trim > 0:
        t = round(min(fg.size) * trim)
        fg = fg.crop((t, t, fg.width - t, fg.height - t))

    inner = round(size * content)
    if inner != size:
        # 先压到画布底色上再缩放：直接缩放带透明的图，缩放核会把透明像素的 RGB
        # 混进边缘（白底透明图尤其明显，会在糖果四周糊出一圈白雾）。
        if plate not in (None, 'none'):
            flat = (_plate(inner, plate) if not plate.startswith('blur:')
                    else Image.new('RGB', (inner, inner), (0, 0, 0)))
            fg = fg.resize((inner, inner), Image.LANCZOS)
            flat.paste(fg, (0, 0), fg)
            fg = flat.convert('RGBA')
        else:
            fg = fg.resize((inner, inner), Image.LANCZOS)
    canvas.paste(fg, ((size - fg.width) // 2, (size - fg.height) // 2), fg)

    if radius_ratio > 0:
        mask = Image.new('L', (size, size), 0)
        ImageDraw.Draw(mask).rounded_rectangle(
            (0, 0, size - 1, size - 1), radius=round(size * radius_ratio), fill=255)
        out = Image.new('RGBA', (size, size), (0, 0, 0, 0))
        out.paste(canvas, (0, 0), mask)
        return out
    return canvas


MANIFEST = {
    "id": "./",
    "lang": "en",
    "start_url": "./Home.html",
    "scope": "./",
    "display": "standalone",
    "display_override": ["standalone", "minimal-ui"],
    "orientation": "portrait",
    "categories": ["social", "entertainment"],
}

SW_JS = """/* Service worker: 只为让 Chrome 判定站点可安装。
 * 故意不缓存任何请求 —— 站点把 JWT 放在 localStorage，缓存 HTML/JS 会串账号，
 * fetch 处理器留空即可满足可安装的三个条件之一（有 SW + 有 fetch 监听）。 */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });
self.addEventListener('fetch', function () { /* 不调用 respondWith，走浏览器默认网络路径 */ });
"""


def cmd_gen(a):
    if Image is None:
        sys.exit('gen 需要 Pillow：pip install pillow')
    src = Image.open(a.src)
    os.makedirs(a.out, exist_ok=True)

    # 透明源图 + 无底色板时先裁到内容边界，否则四周留白会让图标显得很小
    if src.mode in ('RGBA', 'LA') and a.plate == 'none':
        bbox = src.convert('RGBA').split()[-1].getbbox()
        if bbox:
            src = src.crop(bbox)

    def emit(name, size, content, plate, radius=0.0):
        img = compose(src, size, content=content, plate=plate, radius_ratio=radius, trim=a.trim)
        path = os.path.join(a.out, name)
        img.save(path, optimize=True)
        print('  %-34s %4dx%-4d %7d B' % (name, size, size, os.path.getsize(path)))

    plate = 'none' if a.plate == 'none' else a.plate
    emit('%s-icon-192.png' % a.slug, 192, a.content, plate)
    emit('%s-icon-512.png' % a.slug, 512, a.content, plate)
    emit('%s-icon-maskable-512.png' % a.slug, 512, a.maskable_content, plate)
    emit('%s-apple-touch-180.png' % a.slug, 180, a.content, plate)

    man = dict(MANIFEST)
    man.update({
        "name": a.name,
        "short_name": a.short,
        "background_color": a.bg,
        "theme_color": a.theme,
        "icons": [
            {"src": "./%s-icon-192.png" % a.slug, "sizes": "192x192", "type": "image/png", "purpose": "any"},
            {"src": "./%s-icon-512.png" % a.slug, "sizes": "512x512", "type": "image/png", "purpose": "any"},
            {"src": "./%s-icon-maskable-512.png" % a.slug, "sizes": "512x512", "type": "image/png", "purpose": "maskable"},
            {"src": "./%s-apple-touch-180.png" % a.slug, "sizes": "180x180", "type": "image/png"},
        ],
    })
    mp = os.path.join(a.out, 'site-manifest.json')
    with io.open(mp, 'w', encoding='utf-8', newline='\n') as f:
        json.dump(man, f, ensure_ascii=False, indent=2)
        f.write('\n')
    print('  %-34s %7d B' % ('site-manifest.json', os.path.getsize(mp)))

    sp = os.path.join(a.out, 'sw.js')
    with io.open(sp, 'w', encoding='utf-8', newline='\n') as f:
        f.write(SW_JS)
    print('  %-34s %7d B' % ('sw.js', os.path.getsize(sp)))


# ────────────────────────── head 注入 ──────────────────────────

def _block(slug, title, theme, ver, with_manifest=True):
    return (
        '<!-- pwa:%(s)s:start -->\n'
        '%(m)s'
        '<meta name="theme-color" content="%(t)s">\n'
        '<meta name="mobile-web-app-capable" content="yes">\n'
        '<meta name="apple-mobile-web-app-capable" content="yes">\n'
        '<meta name="apple-mobile-web-app-title" content="%(n)s">\n'
        '<meta name="apple-mobile-web-app-status-bar-style" content="black">\n'
        '<script>(function(){if(\'serviceWorker\' in navigator){'
        'window.addEventListener(\'load\',function(){'
        'navigator.serviceWorker.register(\'./sw.js\',{scope:\'./\'}).catch(function(){});'
        '});}})();</script>\n'
        '<!-- pwa:%(s)s:end -->\n'
    ) % {'s': slug, 'v': ver, 't': theme, 'n': title,
         'm': '<link rel="manifest" href="./site-manifest.json?v=%s">\n' % ver if with_manifest else ''}


def inject_one(path, slug, title, theme, ver):
    raw = io.open(path, 'rb').read()
    eol = '\r\n' if b'\r\n' in raw[:4000] else '\n'
    s = raw.decode('utf-8').replace('\r\n', '\n')

    # 1) 摘旧块（含尾部换行，避免每跑一次多一行）
    s, n_old = re.subn(r'<!-- pwa:%s:start -->.*?<!-- pwa:%s:end -->\n?' % (slug, slug), '', s, flags=re.S)

    # 2) apple-touch-icon 就地改 href（有才改，没插）
    s, n_touch = re.subn(
        r'(<link[^>]*rel="apple-touch-icon"[^>]*href=")([^"]*)(")',
        lambda m: m.group(1) + './%s-apple-touch-180.png?v=%s' % (slug, ver) + m.group(3),
        s, flags=re.I)

    # 3) 已有 manifest 链接的页面，把 href 统一（版本戳一起）
    s, n_man = re.subn(
        r'(<link[^>]*rel="manifest"[^>]*href=")([^"]*)(")',
        lambda m: m.group(1) + './site-manifest.json?v=%s' % ver + m.group(3),
        s, flags=re.I)

    # 4) 插到 </head> 前；页面本来就有 manifest 链接的，块里不再重复插一份
    #    （重复会让浏览器按文档顺序取第一个，容易新旧地址各指一份）
    if '</head>' not in s:
        return None
    s = s.replace('</head>', _block(slug, title, theme, ver, with_manifest=(n_man == 0)) + '</head>', 1)

    io.open(path, 'wb').write(s.replace('\n', eol).encode('utf-8'))
    return {'old': n_old, 'touch': n_touch, 'manifest': n_man}


def cmd_inject(a):
    files = sorted(f for f in os.listdir(a.site) if f.endswith('.html'))
    stats = {'ok': 0, 'nohead': 0, 'touch': 0, 'old': 0, 'manifest': 0}
    nohead = []
    for f in files:
        r = inject_one(os.path.join(a.site, f), a.slug, a.title, a.theme, a.ver)
        if r is None:
            stats['nohead'] += 1
            nohead.append(f)
            continue
        stats['ok'] += 1
        stats['touch'] += r['touch']
        stats['old'] += r['old']
        stats['manifest'] += r['manifest']
    print(' 注入 %d 页（无 </head> 跳过 %d）：apple-touch 改写 %d、旧块替换 %d、manifest 改写 %d'
          % (stats['ok'], stats['nohead'], stats['touch'], stats['old'], stats['manifest']))
    if nohead:
        print('   跳过：' + ', '.join(nohead))


def cmd_check(a):
    files = sorted(f for f in os.listdir(a.site) if f.endswith('.html'))
    bad = []
    for f in files:
        s = io.open(os.path.join(a.site, f), 'rb').read().decode('utf-8', 'replace')
        c = {
            'manifest': len(re.findall(r'rel="manifest"', s, re.I)),
            'theme': len(re.findall(r'name="theme-color"', s, re.I)),
            'sw': s.count('serviceWorker.register'),
            'touch': len(re.findall(r'rel="apple-touch-icon"', s, re.I)),
        }
        if c['manifest'] != 1 or c['theme'] < 1 or c['sw'] < 1 or c['touch'] > 1:
            bad.append((f, c))
    print(' 体检 %d 页，异常 %d 页' % (len(files), len(bad)))
    for f, c in bad:
        print('   %-28s manifest=%d theme=%d sw=%d apple-touch=%d'
              % (f, c['manifest'], c['theme'], c['sw'], c['touch']))


def main(argv=None):
    ap = argparse.ArgumentParser(description='PWA 图标/manifest/SW 生成与注入')
    sub = ap.add_subparsers(dest='cmd', required=True)

    g = sub.add_parser('gen', help='生成图标 + manifest + sw')
    g.add_argument('--src', required=True, help='方形源图（≥512）')
    g.add_argument('--out', required=True, help='输出目录')
    g.add_argument('--slug', required=True, help='文件名前缀，如 loveya')
    g.add_argument('--name', required=True, help='manifest name')
    g.add_argument('--short', required=True, help='manifest short_name')
    g.add_argument('--theme', default='#131313')
    g.add_argument('--bg', default='#131313')
    g.add_argument('--plate', default='none',
                   help='底色板：none / solid:#16171c / gradient:#FFF7F3:#FFE1EA / blur:')
    g.add_argument('--content', type=float, default=0.86)
    g.add_argument('--maskable-content', type=float, default=0.78, dest='maskable_content')
    g.add_argument('--trim', type=float, default=0.0, help='先裁掉源图四周的百分比，如 0.025')
    g.set_defaults(func=cmd_gen)

    i = sub.add_parser('inject', help='把 head 注入站点所有 HTML')
    i.add_argument('--site', required=True)
    i.add_argument('--slug', required=True)
    i.add_argument('--title', required=True, help='apple-mobile-web-app-title')
    i.add_argument('--theme', default='#131313')
    i.add_argument('--ver', required=True)
    i.set_defaults(func=cmd_inject)

    c = sub.add_parser('check', help='体检')
    c.add_argument('--site', required=True)
    c.add_argument('--slug', default='')
    c.set_defaults(func=cmd_check)

    a = ap.parse_args(argv)
    a.func(a)


if __name__ == '__main__':
    main()
