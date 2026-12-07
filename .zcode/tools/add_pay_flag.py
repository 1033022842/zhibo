#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""给 purchasePoints.js / subscriptions.js 的 pmCoinRow() 加「按后台币种渲染」开关。

背景：loveya 只留 USDT，需要支付行按后台真实通道渲染（单通道＝USDT · TRC-20）。
但 sugus / heygirl 后台是 USDT/ETH/TRX/USDC/BNB 七条，动态渲染会把它们的
「BTC · ETH · LTC」文案换成真实币种——那是修正，但属于可见变更，客户要求
不能动其他三站。所以这里做成开关：

    window.PAY_COINS_DYNAMIC === true  →  按 channels 渲染（loveya 在 brand.js 里打开）
    falsy（默认）                       →  保持原来写死的 BTC/ETH/LTC，字节级不变

用法：python add_pay_flag.py <目录> [<目录> ...]
      <目录> 下应有 purchasePoints.js / subscriptions.js（有哪个补哪个），
      仓库版（./taocan_files/…）与线上版（https://kelymi-live.b-cdn.net/ai/…）都适用。
"""
import io
import os
import re
import sys

GATE = """        /* 兼容开关：只有站点点亮 window.PAY_COINS_DYNAMIC 才按后台真实币种渲染；
           没点亮的站点保持原有 BTC·ETH·LTC 三币展示，行为完全不变。
           loveya 在 js/brand.js 里打开；全站迁移完成后可删掉这段 legacy 分支。 */
        if (!window.PAY_COINS_DYNAMIC) {
            return { title: 'Continue with', sub: 'BTC \\u00b7 ETH \\u00b7 LTC',
                     icons: PM_COIN_ICON.BTC + PM_COIN_ICON.ETH + PM_COIN_ICON.LTC }
        }
"""

ANCHOR = re.compile(r"(?m)^(    function pmCoinRow\(\) \{\n)")


def patch(path):
    raw = io.open(path, "rb").read()
    crlf = b"\r\n" in raw
    src = raw.decode("utf-8").replace("\r\n", "\n")
    if "PAY_COINS_DYNAMIC" in src:
        return "skip", 0
    if not ANCHOR.search(src):
        return "no-anchor", 0
    if "var PM_COIN_ICON = {" not in src:
        # 没有币种图标表的版本（未打过动态补丁）不处理
        return "no-legacy-icons", 0
    src = ANCHOR.sub(lambda m: m.group(1) + GATE, src, count=1)
    out = src.replace("\n", "\r\n") if crlf else src
    io.open(path, "wb").write(out.encode("utf-8"))
    return "patched", len(out)


def main():
    dirs = sys.argv[1:]
    if not dirs:
        print("用法: add_pay_flag.py <站点目录或 js 目录> [...]")
        return 2
    for d in dirs:
        for name in ("purchasePoints.js", "subscriptions.js"):
            p = os.path.join(d, name)
            if not os.path.isfile(p):
                p = os.path.join(d, "js", name)
            if not os.path.isfile(p):
                print(f"  - {name}: 未找到，跳过")
                continue
            status, size = patch(p)
            mark = {"patched": "ok  ", "skip": "skip"}.get(status, "!!  ")
            print(f"  [{mark}] {os.path.relpath(p)}  {status}  {size or ''}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
