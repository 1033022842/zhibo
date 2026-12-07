#!/usr/bin/env python
# -*- coding: utf-8 -*-
"""把 purchasePoints.js / subscriptions.js 的「链上支付行」从写死 BTC·ETH·LTC 改成按后台渠道动态渲染。

原实现：PM_COIN_ICONS 固定三枚图标 + 副标题硬编码 'BTC · ETH · LTC'。
问题：后台只启用 USDT 一条渠道时（loveya.ai 就是这样），弹窗仍卖 BTC/ETH/LTC，
      用户点进去落到 USDT 收款页，前后不一致。
新实现：币种取自 /api/v1/recharge/channels 的 unit/chain_label；单币单链显示「USDT · TRC-20」，
      多币按启用顺序最多列 4 个；图标只画有素材的币。

源站文件里的图标地址被部署脚本改写成了 CDN 绝对地址，所以这里用正则抽出现有前缀，
生成的新代码沿用同一前缀——仓库版（相对路径）与线上版（CDN 绝对路径）都能跑。

用法：python tools/patch_pay_coins.py <js 文件...>
"""
import io
import re
import sys

ICON_BLOCK_RE = re.compile(
    r"    var PM_COIN_ICONS = '<img src=\"(?P<prefix>[^\"]*?)bitcoin-[^\"]*\" alt=\"Bitcoin\">' \+"
    r".*?alt=\"Litecoin\">'\n",
    re.S,
)

ROW_RE = re.compile(
    r"        if \(avail\.crypto\) \{\n"
    r"            html \+= '<button type=\"button\" class=\"pm-row\" data-pm-method=\"crypto\">' \+\n"
    r"                '<span class=\"pm-row-main\"><span class=\"pm-row-text\">Continue with</span>' \+\n"
    r"                '<span class=\"pm-row-sub\">BTC \\u00b7 ETH \\u00b7 LTC</span></span>' \+\n"
    r"                '<span class=\"pm-row-icons\">' \+ PM_COIN_ICONS \+ '</span>' \+\n"
    r"                '<span class=\"pm-row-chev\"></span></button>'\n"
    r"        \}\n"
)

TEMpl = r"""    // 链上币种图标：显示哪个币由后台启用的渠道决定，不再写死 BTC/ETH/LTC
    var PM_COIN_ICON = {
        BTC: '<img src="{p}bitcoin-eb1103743040983f739826c12ef909c787ed1e6104bb0f5eff7112d31fde0036.svg" alt="Bitcoin">',
        ETH: '<img src="{p}eth-0f77f739edf37b7fc60d467b5fb8317f4467f3bfce952c865551f5d8f4953124.svg" alt="Ethereum">',
        LTC: '<img src="{p}litecoin-39b215ee717df466cd2599dc7a1f63ad0e05d619dca3a8b1a74be7112954086d.svg" alt="Litecoin">',
        USDT: '<img src="{p}usdt-tether.svg" alt="Tether USD">'
    }

    /** "TRON (TRC-20)" → "TRC-20"：括号里是网络短名，没括号就用原文 */
    function pmChainShort(label) {
        var t = String(label || '').replace(/\s+/g, ' ').trim()
        var m = t.match(/\(([^)]+)\)/)
        return m ? m[1] : t
    }

    /** 链上支付行：只列后台实际启用的币种（同币多链合并）；单币单链时把网络一起带上 */
    function pmCoinRow() {
        var units = [], icons = '', seen = {}, iconCount = 0
        for (var i = 0; i < channels.length; i++) {
            var ch = channels[i] || {}
            var unit = String(ch.unit || '').toUpperCase() || 'USDT'
            if (seen[unit]) { continue }
            seen[unit] = true
            units.push(unit)
            if (PM_COIN_ICON[unit] && iconCount < 3) { icons += PM_COIN_ICON[unit]; iconCount++ }
        }
        if (!units.length) { units.push('USDT') }
        var single = units.length === 1 && channels.length === 1
        var sub
        if (single) {
            var chain = pmChainShort(channels[0].chain_label || channels[0].chain)
            sub = chain ? units[0] + ' \u00b7 ' + chain : units[0]
        } else {
            sub = units.slice(0, 4).join(' \u00b7 ')
            if (units.length > 4) { sub += ' +' + (units.length - 4) }
        }
        return { title: single ? 'Pay with' : 'Continue with', sub: sub, icons: icons }
    }
"""

NEW_ROW = """        if (avail.crypto) {
            var coinRow = pmCoinRow()
            html += '<button type="button" class="pm-row" data-pm-method="crypto">' +
                '<span class="pm-row-main"><span class="pm-row-text">' + coinRow.title + '</span>' +
                '<span class="pm-row-sub">' + coinRow.sub + '</span></span>' +
                (coinRow.icons ? '<span class="pm-row-icons">' + coinRow.icons + '</span>' : '') +
                '<span class="pm-row-chev"></span></button>'
        }
"""


def patch(path):
    src = io.open(path, encoding="utf-8", newline="").read()
    nl = "\r\n" if "\r\n" in src else "\n"
    body = src.replace("\r\n", "\n")
    if "function pmCoinRow" in body:
        print("skip (already patched): " + path)
        return
    m = ICON_BLOCK_RE.search(body)
    if not m:
        raise SystemExit("icon block not found in %s" % path)
    if not ROW_RE.search(body):
        raise SystemExit("crypto row not found in %s" % path)
    body = body[: m.start()] + TEMpl.replace("{p}", m.group("prefix")) + body[m.end():]
    body = ROW_RE.sub(NEW_ROW, body, count=1)
    out = body if nl == "\n" else body.replace("\n", "\r\n")
    io.open(path, "w", encoding="utf-8", newline="").write(out)
    print("patched: " + path)


if __name__ == "__main__":
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    for p in sys.argv[1:]:
        patch(p)
