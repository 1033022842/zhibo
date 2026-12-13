#!/bin/bash
# apply_brand_loveya.sh — 部署时把中性站点打上 loveya 品牌（幂等，可反复执行）
#
# loveya 专用版：由 apply_brand_chinoir.sh 派生（2026-12-07）。
# 与 chinoir 版的差别：
#   1) 目标品牌 loveya.ai / Loveya，页脚 logo 为 loveya<em>.AI</em>；
#   2) 同时吃掉 kelymi 与 Chinoir 两代品牌词（本站由 kelymi → chinoir → loveya 一路改来）；
#   3) 保留美元定价，不做 ¥ 改写（USDT 收款，价格以 USD 标）。
#
# 用法: apply_brand_loveya.sh [site_dir] [repo_root]
#   site_dir  站点目录（默认 /www/wwwroot/douyin/ai-girl-malaysia.com）
#   repo_root brand kit 根（默认脚本上上级目录）
set -euo pipefail

CLIENT=loveya
SITE=${1:-/www/wwwroot/douyin/ai-girl-malaysia.com}
ROOT=${2:-$(cd "$(dirname "$0")/.." && pwd)}
BRAND="$ROOT/brand/$CLIENT"
[ -d "$BRAND" ] || { echo "!! 找不到品牌包 $BRAND"; exit 1; }

cd "$SITE"
# 法律页（privacy/terms）也要打品牌：站点换域名后，页面里的 chinoir.life 是错的
# 运营主体（EverAI Limited）等实质条款不动，只跑第 1 段文本替换。
mapfile -t FILES < <(ls *.html js/*.js 2>/dev/null)
[ ${#FILES[@]} -gt 0 ] || { echo "!! 站点目录没有可处理文件: $SITE"; exit 1; }

echo "== [$CLIENT] 应用品牌到 $SITE =="
STAMP=$(date +%Y%m%d)
# 订阅/充值页 JS 用分钟级版本号：同一天多次改 JS 也能绕开 CDN 边缘缓存
JS_STAMP=$(date +%Y%m%d%H%M)
BAK="/tmp/brand_bak_${CLIENT}_$STAMP"
mkdir -p "$BAK"
cp -a --parents "${FILES[@]}" "$BAK/" 2>/dev/null || true

# ── 1) 文本替换（中性/旧品牌 → loveya）──
# 顺序有依赖，逐条别乱动：
#   a. 先占位保护「故意保留」的技术标识（CDN 域名、共享图床、SVG 文件名、素材域名）；
#   b. 资产文件名要在通用品牌词替换之前改（否则 chinoir-wordmark 已被换成 loveya-wordmark 再匹配不到）；
#   c. 页脚 <em> 后缀要在裸域名替换之前处理（chinoir<em>.life</em> 里的 .life 不在域名规则里）；
#   d. Chinoir/Kelymi 大写 → 小写 → 最后兜底裸词。
sed -i -E \
  -e 's/kelymi-live\.b-cdn\.net/__KEEP_CDN__/g' \
  -e 's/kelymi-media\.b-cdn\.net/__KEEP_MEDIA__/g' \
  -e 's/media\.chinoir\.life/__KEEP_MEDIAHOST__/g' \
  -e 's/cdn\.sugus\.ai/__SUGUS_CDN__/g' \
  -e 's/sugus\.ai-[0-9a-f]{16,}/__SUGUS_SVG__/g' \
  -e 's/apple-touch-icon-(chinoir-v1|kelymi-v4)\.png/apple-touch-icon-loveya-v2.png/g' \
  -e 's/(chinoir-favicon-v1|kelymi-favicon-v4)\.png/loveya-favicon-v2.png/g' \
  -e "s#(loveya-favicon-v2\.png)(\?v=[0-9]*)?#\1?v=$STAMP#g" \
  -e "s#(apple-touch-icon-loveya-v2\.png)(\?v=[0-9]*)?#\1?v=$STAMP#g" \
  -e 's/chinoir-wordmark@2x\.png/loveya-wordmark@2x.png/g' \
  -e 's/sugus-wordmark\.png/loveya-wordmark.png/g' \
  -e 's/chinoir-wordmark\.png/loveya-wordmark.png/g' \
  -e 's/chinoir-logo\.png/loveya-logo.png/g' \
  -e 's/share_card_(chinoir|kelymi)\.png/share_card_loveya.png/g' \
  -e 's#chinoir<em>\.life</em>#loveya<em>.AI</em>#g' \
  -e 's#kelymi<em>\.ai</em>#loveya<em>.AI</em>#g' \
  -e 's#chinoir<em>\.ai</em>#loveya<em>.AI</em>#g' \
  -e 's#chinoir\.life#loveya.ai#g' \
  -e 's#(assets/brand/)share_card\.png#\1share_card_loveya.png#g' \
  -e 's#(https:)?//(www\.)?sugus\.ai#https://loveya.ai#g' \
  -e 's#chinoir\.live#loveya.ai#g' \
  -e 's#chinoir\.chat#loveya.ai#g' \
  -e 's#chinoir\.me#loveya.ai#g' \
  -e "s#'kelymi\.autos': \['Kelymi','\.autos'\]#'loveya.ai': ['Loveya','.ai']#g" \
  -e "s#'loveya\.ai': \['Loveya','\.autos'\]#'loveya.ai': ['Loveya','.ai']#g" \
  -e "s#'loveya\.ai': \['Loveya','\.ai'\], *'loveya\.ai': \['Loveya','\.ai'\]#'loveya.ai': ['Loveya','.ai']#g" \
  -e 's#kelymi\.autos#loveya.ai#g' \
  -e 's#kelymi\.ai#loveya.ai#g' \
  -e "s/'Loveya','\.life'/'Loveya','.ai'/g" \
  -e 's/support@(sugus\.ai|chinoir\.life|kelymi\.autos|chinoir\.chat)/support@loveya.ai/g' \
  -e 's/Chinoir/Loveya/g' \
  -e 's/Kelymi/Loveya/g' \
  -e 's/Sugus\.ai/Loveya.AI/g' \
  -e 's/Sugus AI/Loveya/g' \
  -e 's/\bSugus\b/Loveya/g' \
  -e 's/chinoir/loveya/g' \
  -e 's/kelymi/loveya/g' \
  -e "s#(js/(subscriptions|purchasePoints|crypto-pay|pending-order|brand)\.js)(\?v=[^\"]*)?#\1?v=$JS_STAMP#g" \
  -e 's/__KEEP_CDN__/kelymi-live.b-cdn.net/g' \
  -e 's/__KEEP_MEDIA__/kelymi-media.b-cdn.net/g' \
  -e 's/__KEEP_MEDIAHOST__/media.chinoir.life/g' \
  -e 's/__SUGUS_CDN__/cdn.sugus.ai/g' \
  -e 's#__SUGUS_SVG__#sugus.ai-65df24cd0fbc2899bc9e90b5e1af77e05e951ea0d6c3aec1b76f811040e368f6#g' \
  "${FILES[@]}"

# ── 1.2) 别家 CDN 的失效外链（cdn.sugus.ai 早已不可达）：直接摘掉，避免 404 与品牌外泄 ──
if command -v python3 >/dev/null 2>&1; then
  python3 - "$SITE" <<'PY'
import glob, io, os, re, sys
root, hit = sys.argv[1], 0
for p in glob.glob(os.path.join(root, '*.html')):
    s = io.open(p, encoding='utf-8', newline='').read()
    s2, n = re.subn(r'background-image: url\(&#39;https://cdn\.sugus\.ai/[^)]*\)', '', s)
    if n:
        io.open(p, 'w', encoding='utf-8', newline='').write(s2)
        hit += n
print('   cdn.sugus.ai 失效外链已摘除 %d 处' % hit)
PY
fi

# ── 1.5) 定价档位文案：Premium → VIP / SVIP（只改页面文案，不动 data-* / class / JS 逻辑）──
for f in "$SITE"/*.html; do
  case "$f" in
    */privacy.html|*/terms.html) continue ;;
  esac
  sed -i -e 's/Premium Plus/SVIP/g' -e 's/Premium/VIP/g' "$f"
done

# 未登录也展示 VIP / SVIP 切换器（两档都能看到）
if [ -f "$SITE/Subscriptions.html" ]; then
  sed -i 's/html\.no-auth #sub-tier-tabs{display:none;}/html.no-auth #sub-tier-tabs{display:flex;}/' "$SITE/Subscriptions.html"
fi

# ── 2) 资产与清单 ──
cp -f "$BRAND"/assets/*.png "$SITE"/
mkdir -p "$SITE"/assets/brand
cp -f "$BRAND"/assets/share_card_loveya.png "$SITE"/assets/brand/
cp -f "$BRAND"/assets/site-manifest.json "$SITE"/site-manifest.json
# brand.js 是运行时域名→品牌后缀切换器，sed 改不可靠（DOMAINS/DEFAULT_BRAND/正则联动），整文件覆盖
cp -f "$BRAND"/assets/brand.js "$SITE"/js/brand.js

# ── 3.5) 静态资源改走 CDN（由 brand/loveya/cdn_assets.env 的 CDN_ASSET_BASE 控制）──
if [ -f "$BRAND/cdn_assets.env" ]; then
  # shellcheck disable=SC1090
  . "$BRAND/cdn_assets.env"
  if [ -n "${CDN_ASSET_BASE:-}" ]; then
    CDN_ASSET_BASE=${CDN_ASSET_BASE%/}
    echo "== 静态资源改走 CDN: $CDN_ASSET_BASE =="
    sed -i -E \
      -e "s#(src|href)=\"\./(js|_shared|assets)/#\1=\"$CDN_ASSET_BASE/\2/#g" \
      -e "s#(src|href)=\"\./([A-Za-z0-9_-]+_files)/#\1=\"$CDN_ASSET_BASE/\2/#g" \
      -e "s#url\((['\"]?)\./(assets|_shared)/#url(\1$CDN_ASSET_BASE/\2/#g" \
      "${FILES[@]}"
    echo "   剩余相对资源引用（应为 0）: $(grep -ohE '(src|href)=\"\./(js|_shared|assets)/' "${FILES[@]}" 2>/dev/null | wc -l)"
  fi
fi

# ── 3.6) 后台 SPA（admin/dist）品牌：标题 / 登录词标 / 标签图标 ──
ADMIN_DIST="$(dirname "$SITE")/admin/dist"
if [ -d "$ADMIN_DIST" ]; then
  echo "== 后台 SPA 品牌: $ADMIN_DIST =="
  if [ -f "$ADMIN_DIST/index.html" ]; then
    sed -i -E '0,/<title>[^<]*<\/title>/s//<title>Loveya Admin<\/title>/' "$ADMIN_DIST/index.html"
  fi
  LOGIN_LOGO="$BRAND/assets/login-logo.png"
  [ -f "$LOGIN_LOGO" ] || LOGIN_LOGO="$BRAND/assets/loveya-wordmark.png"
  [ -f "$LOGIN_LOGO" ] && cp -f "$LOGIN_LOGO" "$ADMIN_DIST/login-logo.png"
  if [ -f "$BRAND/assets/loveya-favicon-v2.png" ]; then
    cp -f "$BRAND/assets/loveya-favicon-v2.png" "$ADMIN_DIST/logo.png"
    cp -f "$BRAND/assets/loveya-favicon-v2.png" "$ADMIN_DIST/favicon.png"
  fi
  # 打包进 JS 的旧词标（登录兜底/侧栏）：文件名不变，内容换客户词标
  if [ -f "$BRAND/assets/loveya-wordmark.png" ]; then
    find "$ADMIN_DIST/assets" -maxdepth 1 -name '*sugus*.png' -exec cp -f "$BRAND/assets/loveya-wordmark.png" {} \; 2>/dev/null || true
  fi
  # 登录页 JS 里内联的 alt 文案（图片内容已被覆盖成 loveya 词标，alt 还写着 Sugus）
  # 注意：脚本是 set -euo pipefail，grep 没匹配时返回 1 会直接杀掉整个脚本，故补 || true
  if command -v perl >/dev/null 2>&1; then
    { grep -rl 'alt:`Sugus`' "$ADMIN_DIST/assets" 2>/dev/null || true; } | while read -r js; do
      perl -pi -e 's/alt:`Sugus`/alt:`Loveya`/g' "$js"
    done
  fi
  echo "   标题: $(grep -o '<title>[^<]*' "$ADMIN_DIST/index.html" 2>/dev/null | head -1)"
fi

# ── 3.7) 支付方式收敛：本站只收 USDT（Tether/TRC-20），清掉卡/法币入口 ──
CLEANER="$(dirname "$0")/cleanup_payments.py"
if [ -f "$CLEANER" ] && command -v python3 >/dev/null 2>&1; then
  echo "== 支付方式收敛（只留 USDT）=="
  python3 "$CLEANER" "$SITE" 2>&1 | sed 's/^/   /' || echo "   !! 支付清理返回非零，检查上面的输出"
elif [ -f "$CLEANER" ]; then
  echo "!! 有 cleanup_payments.py 但没有 python3，跳过支付清理"
else
  echo "!! 缺少 cleanup_payments.py，跳过支付清理"
fi

# ── 4) 自检：旧品牌词应为 0 ──
# 分两档看：① 用户可见文本（HTML 文本节点、title/meta/alt 等属性）必须 0；
#            ② 代码里的技术标识（CDN 主机名、SugusDialog/SugusTrack 等 JS 全局、旧存储 key、
#              工程注释）属白名单：改名会让历史资源 404 或让前后端对接断掉。
if command -v python3 >/dev/null 2>&1; then
  python3 - "$SITE" <<'PY'
import glob, io, os, re, sys

root = sys.argv[1]
BRAND = re.compile(r'kelymi|chinoir|sugus', re.I)
# 白名单：外部主机名 / JS 全局 / 存储 key / 目录名（都是不看会写字的标识符）
ALLOW = re.compile(
    r'kelymi-live\.b-cdn\.net|kelymi-media\.b-cdn\.net|media\.chinoir\.life|cdn\.sugus\.ai|'
    r'SugusDialog|SugusTrack(Evt)?|sugus_vid|sugus_last_page|sugus\.chat_price|'
    r'try_sugus_banner|__sugusPromo\w*|image-sugus|__BRAND_\w+__', re.I)

visible, codeonly = [], 0
for p in sorted(glob.glob(os.path.join(root, '*.html'))):
    src = io.open(p, encoding='utf-8', errors='replace').read()
    # 去掉脚本/样式/注释后再看文本，这才是用户眼睛能看到的
    text = re.sub(r'(?is)<script.*?</script>|<style.*?</style>|<!--.*?-->', ' ', src)
    text = re.sub(r'(?s)<[^>]+>', ' ', text)
    text = ALLOW.sub(' ', text)
    hits = sorted(set(m.group(0).lower() for m in BRAND.finditer(text)))
    if hits:
        visible.append('%s: %s' % (os.path.basename(p), ', '.join(hits)))
    for line in src.splitlines():
        stripped = ALLOW.sub('', line)
        if BRAND.search(stripped):
            codeonly += 1

if visible:
    print('!! 用户可见文案仍有旧品牌词 %d 页:' % len(visible))
    for row in visible[:20]:
        print('   ' + row)
else:
    print('== 自检：用户可见文案旧品牌词 0 处 ==')
print('== 自检：代码/注释里的技术标识 %d 行（白名单，含 CDN 主机名与 SugusDialog 等）==' % codeonly)
PY
fi
# ── 4) PWA：manifest / service worker / 图标 / head meta（幂等，重部署不丢）──
bash "$(dirname "$0")/pwa_apply.sh" "$SITE" 2>&1 | sed 's/^/   /' || echo "   !! PWA 刷新失败（不影响品牌替换，可单独重跑）"

echo "== [$CLIENT] 完成。抽查: =="
grep -oE '<title>[^<]{0,60}' Home.html | head -1 || true
grep -oE 'class="logo">[a-zA-Z]+<em>[a-zA-Z.]+' Home.html | head -1 || true
grep -oE 'og:image" content="[^"]+' Home.html | head -1 || true
grep -oE 'rel="icon"[^>]*' Home.html | head -1 || true

# ── 5) 收尾自检：任何页面残留上一代品牌图标就报错（防止「改完又被改回去」无人发现）──
stale=$(grep -lE 'kelymi-favicon|chinoir-favicon|apple-touch-icon-(kelymi|chinoir)' *.html 2>/dev/null || true)
if [ -n "$stale" ]; then
  echo "!! 自检失败：以下页面仍引用旧品牌图标："
  echo "$stale" | sed 's/^/   /'
  exit 1
fi
echo "== 自检：旧品牌图标引用 0 处 =="
# ── 6) 登录页品牌映射自检：后缀必须与域名一致（2026-12-10：kelymi 条目只换域名 → 渲染成 Loveya.autos）──
if grep -q "\['Loveya','\.autos'\]" Login.html 2>/dev/null; then
  echo "!! 自检失败：Login.html 品牌映射后缀仍是 .autos"
  exit 1
fi
echo "== 自检：登录页品牌映射后缀 .ai =="
