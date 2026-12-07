#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""loveya.ai 前端收口：只留 USDT，页面上不再出现卡组织/其它支付方式。

处理项
1. 页脚信任标（Home.html / FeaturedCharacters.html）：Visa + Mastercard → USDT
2. CryptoPay.html：「or choose other methods / Continue with card」整块移除
3. tokens.html（遗留页）：整段卡片支付表单移除，链上表单图标改成 USDT
4. settings.html（遗留页）：保存的假卡（Mastercard ····6768）+ Add payment method 整块隐藏
5. purchasePoints.html：卡手续费说明（Stripe/Link）改成中性的链上说明（本就隐藏，防泄露）

用法：  python3 cleanup_payments.py <站点目录> [--dry-run]
"""
import io
import os
import re
import sys

BADGE_RE = re.compile(
    r'<span class="c-footer-badges">.*?</span>', re.S
)
CRYPTO_OR_RE = re.compile(r'\t*<div class="cp-or" id="cp-or">.*?</div>\n', re.S)
CRYPTO_ALT_RE = re.compile(r'\t*<div class="cp-panel" id="cp-alt-panel">.*?\n\t\t\t</div>\n', re.S)
TOKEN_CARD_FORM_RE = re.compile(
    r'<form id="token-card-payment-form".*?</form>\n', re.S
)
TOKEN_COIN_GROUP_RE = re.compile(
    r'<div class="flex gap-1 items-center">\s*'
    r'<img[^>]*alt="Bitcoin">\s*<img[^>]*alt="Ethereum">\s*<img[^>]*alt="Litecoin">\s*</div>',
    re.S,
)
FEE_NOTE_RE = re.compile(r'<p class="pm-note" id="pm-fee-note">.*?</p>', re.S)
SAVED_CARD_RE = re.compile(
    r'(<div id="settings_payments_orchestrations_upgate_payment_token_\d+")', re.S
)


def usdt_badge(prefix):
    return (
        '<span class="c-footer-badges">\n'
        '\t\t\t\t\t\t\t\t\t\t<img class="c-badge" src="%staocan_files/usdt-tether.svg" alt="Tether (USDT)">\n'
        '\t\t\t\t\t\t\t\t\t</span>' % prefix
    )


def read(path):
    """统一按 LF 读入再处理，写回时由 write() 还原原文件的换行风格。"""
    return io.open(path, encoding="utf-8", newline="").read().replace("\r\n", "\n")


def write(path, text):
    """保持原文件的换行风格（源站 HTML 是 CRLF，仓库里是 LF），避免整文件 diff 噪声。"""
    raw = io.open(path, "rb").read()
    if b"\r\n" in raw:
        text = text.replace("\r\n", "\n").replace("\n", "\r\n")
    io.open(path, "w", encoding="utf-8", newline="").write(text)


def patch_badges(site, dry):
    for name in ("Home.html", "FeaturedCharacters.html"):
        p = os.path.join(site, name)
        if not os.path.exists(p):
            continue
        src = read(p)
        m = BADGE_RE.search(src)
        if not m:
            print("  [skip] 无 c-footer-badges: " + name)
            continue
        if "usdt-tether.svg" in m.group(0):
            print("  [skip] 已是 USDT 标: " + name)
            continue
        pm = re.search(r'src="([^"]*?)(?:Girls_files|taocan_files)/[^"/]*\.svg"', m.group(0))
        if not pm:
            print("  [warn] 取不到资源前缀: " + name)
            continue
        prefix = pm.group(1)
        new = usdt_badge(prefix)
        src = src[: m.start()] + new + src[m.end():]
        if not dry:
            write(p, src)
        print("  [ok] 页脚卡标→USDT: " + name)


def patch_cryptopay(site, dry):
    p = os.path.join(site, "CryptoPay.html")
    if not os.path.exists(p):
        return
    src = read(p)
    before = src
    src = CRYPTO_OR_RE.sub("", src, count=1)
    src = CRYPTO_ALT_RE.sub("", src, count=1)
    src = src.replace('\t\t\t<div class="cp-panel" id="cp-alt-panel">', '')
    if src == before:
        print("  [skip] CryptoPay 无备用支付块")
        return
    if not dry:
        write(p, src)
    print("  [ok] CryptoPay 移除「其他支付方式/卡」入口")


def patch_tokens(site, dry):
    p = os.path.join(site, "tokens.html")
    if not os.path.exists(p):
        return
    src = read(p)
    changed = False
    m = TOKEN_CARD_FORM_RE.search(src)
    if m:
        src = src[: m.start()] + src[m.end():]
        changed = True
    pm = re.search(r'src="([^"]*?)(?:tokens_files|taocan_files)/bitcoin-[^"]*"', src)
    if pm:
        prefix = pm.group(1)
        src = TOKEN_COIN_GROUP_RE.sub(
            '<div class="flex gap-1 items-center">\n'
            '        <img src="%staocan_files/usdt-tether.svg" class="w-[19px] h-[19px]" alt="Tether (USDT)">\n'
            '      </div>' % prefix,
            src,
            count=1,
        )
        src = re.sub(r'>\s*Continue with\s*</span>', '>Continue with USDT</span>', src, count=1)
        changed = True
    if changed and not dry:
        write(p, src)
    print("  [%s] tokens.html 去卡片表单 + USDT 图标" % ("ok" if changed else "skip"))


def _cut_div(src, start):
    """从 start 处的 <div 开始按深度找配对的 </div>，返回切掉区间的终点（找不到返回 -1）。

    扫描时整段跳过 <script>…</script>：JS 字符串里常有 '</div>'（弹窗模板），
    不跳过会提前配平，切出半截 HTML。
    """
    tag = re.compile(r'<script\b.*?</script>|<div\b|</div>', re.S)
    depth, i = 0, start
    while True:
        m = tag.search(src, i)
        if not m:
            return -1
        token = m.group(0)
        if token.startswith('<script'):
            pass
        elif token == '</div>':
            depth -= 1
            if depth == 0:
                return m.end()
        else:
            depth += 1
        i = m.end()


USDT_SECTION = '''  <div class="px-8 py-6">
    <h2 class="text-base font-medium text-white">Payment method</h2>
    <p class="mt-1 text-sm text-grey-default">Tokens are purchased with USDT (Tether). No card details are stored.</p>
    <a href="./CryptoPay.html" class="mt-3 inline-flex items-center gap-2 rounded-[10px] bg-neutral-700 px-4 py-2.5 text-sm font-semibold text-white">Top up with USDT</a>
  </div>'''


def patch_settings_html(site, dry):
    p = os.path.join(site, "settings.html")
    if not os.path.exists(p):
        return
    src = read(p)
    idx = src.find('data-controller="payment-methods"')
    if idx == -1:
        print("  [skip] settings.html 无支付卡区块")
        return
    start = src.rfind("<div", 0, idx)
    end = _cut_div(src, start) if start != -1 else -1
    if start == -1 or end == -1:
        print("  !! settings.html 支付区块结构异常，跳过")
        return
    removed = end - start
    src = src[:start] + USDT_SECTION + src[end:]
    if not dry:
        write(p, src)
    print("  [ok] settings.html 卡管理整块换成 USDT 说明（-%d 字符）" % removed)


def patch_fee_note(site, dry):
    p = os.path.join(site, "purchasePoints.html")
    if not os.path.exists(p):
        return
    src = read(p)
    if "Stripe" not in src:
        print("  [skip] purchasePoints 无卡手续费文案")
        return
    src = FEE_NOTE_RE.sub(
        '<p class="pm-note" id="pm-fee-note">Crypto payments settle on-chain. '
        'Network fees are paid by the sender and are not charged by Loveya.</p>',
        src,
        count=1,
    )
    if not dry:
        write(p, src)
    print("  [ok] purchasePoints 卡手续费文案改为链上说明")


def main():
    if len(sys.argv) < 2:
        raise SystemExit(__doc__)
    site = sys.argv[1]
    dry = "--dry-run" in sys.argv
    print("site: " + site + (" (dry-run)" if dry else ""))
    patch_badges(site, dry)
    patch_cryptopay(site, dry)
    patch_tokens(site, dry)
    patch_settings_html(site, dry)
    patch_fee_note(site, dry)


if __name__ == "__main__":
    main()
