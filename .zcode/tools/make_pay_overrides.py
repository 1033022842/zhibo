#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""把 loveya 的「按后台币种渲染支付行」从上游 JS 里搬进 client_overrides/。

背景（2026-12-07 复盘）：
    第一次的做法是在共用的 ai-girl-malaysia.com/js/purchasePoints.js 里插一个
    window.PAY_COINS_DYNAMIC 开关，靠品牌包点亮。这违反 SOP 第 3/7 条——
    「不要改上游同名文件来承载单站差异」，本质是把站点分支塞进了上游代码，
    以后每加一个站就多一个开关。

    仓库已有的正解是 client_overrides/<变体>/（目录结构 = 站点根镜像）：
    覆盖文件不推上游版、每次同步单独上传、同步完还会写回客户仓库。
    所以这里做三件事：
      1) 上游两个 JS 从 50ef9598 恢复成原始字节（其他三站零感知）
      2) 覆盖目录 = 当前工作区版本去掉开关后的内容（loveya 用的就是它）
      3) taocan_files/usdt-tether.svg 一起搬进覆盖目录
         （taocan_files 属 *_files，默认 in_scope 不推，只有覆盖目录会带上去）

用法：python make_pay_overrides.py [--check]
"""
import io
import os
import re
import subprocess
import sys

REPO = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SITE = "ai-girl-malaysia.com"
OV_DIR = "client_overrides/loveya-pay"
BASE_REV = "50ef9598"
JS_FILES = ("purchasePoints.js", "subscriptions.js")
SVG = "taocan_files/usdt-tether.svg"

# 历史开关块原文（add_pay_flag.py 已删除，这段仅用于从旧版文件里剥离）
GATE = """        /* 兼容开关：只有站点点亮 window.PAY_COINS_DYNAMIC 才按后台真实币种渲染；
           没点亮的站点保持原有 BTC·ETH·LTC 三币展示，行为完全不变。
           loveya 在 js/brand.js 里打开；全站迁移完成后可删掉这段 legacy 分支。 */
        if (!window.PAY_COINS_DYNAMIC) {
            return { title: 'Continue with', sub: 'BTC \\u00b7 ETH \\u00b7 LTC',
                     icons: PM_COIN_ICON.BTC + PM_COIN_ICON.ETH + PM_COIN_ICON.LTC }
        }
"""


def git(*args, binary=False):
    r = subprocess.run(["git"] + list(args), cwd=REPO, capture_output=True)
    if r.returncode:
        raise SystemExit("git %s 失败: %s" % (" ".join(args), r.stderr.decode("utf-8", "replace")))
    return r.stdout if binary else r.stdout.decode("utf-8", "replace")


def main():
    check = "--check" in sys.argv
    ov_js = os.path.join(REPO, OV_DIR, "js")
    ov_taocan = os.path.join(REPO, OV_DIR, "taocan_files")
    if not check:
        os.makedirs(ov_js, exist_ok=True)
        os.makedirs(ov_taocan, exist_ok=True)

    for name in JS_FILES:
        up = os.path.join(REPO, SITE, "js", name)
        cur = io.open(up, "rb").read()
        if b"PAY_COINS_DYNAMIC" not in cur:
            # 已执行过（上游已还原、覆盖目录已就位）→ 幂等跳过
            if os.path.exists(os.path.join(ov_js, name)):
                print("  [skip] %s 已是覆盖版结构（上游无开关、覆盖已在）" % name)
                continue
            print("  !! %s 不含开关，也没有覆盖版，无法判断该怎么搬" % name)
            return 1
        # 覆盖版 = 现工作区版本 - 开关（LF 归一后按整块删，再还原行尾）
        crlf = b"\r\n" in cur
        text = cur.decode("utf-8")
        norm = text.replace("\r\n", "\n")
        gate = GATE
        if gate not in norm:
            # 工作区若有 CRLF，GATE 常量是 LF，归一化后仍应命中
            print("  !! %s 找不到开关块，无法剥离" % name)
            return 1
        ov = norm.replace(gate, "", 1)
        if crlf:
            ov = ov.replace("\n", "\r\n")
        orig = git("show", "%s:%s/js/%s" % (BASE_REV, SITE, name), binary=True)
        if check:
            print("  [check] %s 覆盖版 %d B / 上游原版 %d B" % (name, len(ov.encode("utf-8")), len(orig)))
            continue
        io.open(os.path.join(ov_js, name), "wb").write(ov.encode("utf-8"))
        io.open(up, "wb").write(orig)
        print("  [ok] %s → 覆盖 %d B，上游恢复 %d B" % (name, len(ov.encode("utf-8")), len(orig)))

    # 图标随覆盖目录走
    up_svg = os.path.join(REPO, SITE, SVG)
    dst_svg = os.path.join(REPO, OV_DIR, SVG)
    if os.path.exists(up_svg):
        if check:
            print("  [check] %s 需搬到 %s" % (SVG, OV_DIR))
        else:
            data = io.open(up_svg, "rb").read()
            io.open(dst_svg, "wb").write(data)
            git("rm", "-q", "--cached", "%s/%s" % (SITE, SVG))
            os.remove(up_svg)
            print("  [ok] %s → %s（%d B）" % (SVG, OV_DIR, len(data)))
    return 0


if __name__ == "__main__":
    sys.exit(main())
