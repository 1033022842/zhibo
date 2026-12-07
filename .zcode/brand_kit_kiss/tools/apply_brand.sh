#!/bin/bash
# apply_brand.sh — 部署时把中性站点打上 kiss/kisss 品牌（幂等，可反复执行）
#
# 从 kelymi 版拷贝改造（结构一致）；kiss 域名 kisss.ai（解析中），暂以 103.217.252.52 访问。
# 额外职责：每次同步后自动砍掉「换脸」前台入口（页面 / 导航 / 推广弹窗 CTA）。
#
# 用法: apply_brand.sh <client> [site_dir] [repo_root]
set -euo pipefail

CLIENT=${1:?用法: apply_brand.sh <client> [site_dir] [repo_root]}
SITE=${2:-/www/wwwroot/douyin/ai-girl-malaysia.com}
ROOT=${3:-$(cd "$(dirname "$0")/.." && pwd)}
BRAND="$ROOT/brand/$CLIENT"
[ -d "$BRAND" ] || { echo "!! 未知客户 $CLIENT（$BRAND 不存在）"; exit 1; }

cd "$SITE"
mapfile -t FILES < <(ls *.html js/*.js 2>/dev/null | grep -vE '^(privacy|terms)\.html$')
[ ${#FILES[@]} -gt 0 ] || { echo "!! 站点目录没有可处理文件: $SITE"; exit 1; }

echo "== [$CLIENT] 应用品牌到 $SITE =="
STAMP=$(date +%Y%m%d)
BAK="/tmp/brand_bak_${CLIENT}_$STAMP"
mkdir -p "$BAK"
cp -a --parents "${FILES[@]}" "$BAK/" 2>/dev/null || true

# ── 1) 文本替换（中性 Sugus → kisss）──
# 占位保护：cdn.sugus.ai 共享 CDN 外链、sugus.ai-<hash>.svg 矢量字标文件名（内容另行覆盖）
# 规则顺序有依赖：Sugus.ai→Kisss 要在 \bSugus\b 之前；@2x wordmark 要在 1x 之前
sed -i -E \
  -e 's/cdn\.sugus\.ai/__BRAND_CDN__/g' \
  -e 's/sugus\.ai-[0-9a-f]{16,}/__BRAND_SVG__/g' \
  -e 's#Sugus<em>\.ai</em>#kisss<em>.ai</em>#g' \
  -e "s/apple-touch-icon-v3\.png/apple-touch-icon-kisss-v5.png?v=$STAMP/g" \
  -e "s/sugus-favicon-v3\.png/kisss-favicon-v5.png?v=$STAMP/g" \
  -e "s/sugus-wordmark@2x\.png/kisss-wordmark-v6@2x.png?v=$STAMP/g" \
  -e "s/sugus-wordmark\.png/kisss-wordmark-v6.png?v=$STAMP/g" \
  -e "s/sugus-logo\.png/kisss-logo-v6.png?v=$STAMP/g" \
  -e 's#(/assets/brand/)share_card\.png#\1share_card_kisss.png#g' \
  -e 's#media\.sugus\.ai#media.kisss.ai#g' \
  -e 's#(https?:)?//(www\.)?sugus\.ai#https://kisss.ai#g' \
  -e 's/support@sugusmail\.ai/support@kisss.ai/g' \
  -e 's/Sugus\.ai/Kisss/g' \
  -e 's/Sugus AI/Kisss/g' \
  -e 's/sugusai/kisssai/g' \
  -e "s/'sugus\\./'kisss./g" \
  -e 's/sugus\\\.\[a-z.\]\+/kisss\\.[a-z.]+/g' \
  -e 's/(^|[^.\/])sugus\.ai/\1__BRAND_HOST__/g' \
  -e 's/__BRAND_HOST__/kisss.ai/g' \
  -e 's/\bSugus\b/Kisss/g' \
  -e 's/__BRAND_CDN__/cdn.sugus.ai/g' \
  -e 's/__BRAND_SVG__/sugus.ai-65df24cd0fbc2899bc9e90b5e1af77e05e951ea0d6c3aec1b76f811040e368f6/g' \
  "${FILES[@]}"

# ── 2) 资产与清单 ──
cp -f "$BRAND"/assets/*.png "$SITE"/
cp -f "$BRAND"/assets/share_card_kisss.png "$SITE"/assets/brand/
cp -f "$BRAND"/assets/site-manifest.json "$SITE"/site-manifest.json
cp -f "$BRAND"/assets/brand.js "$SITE"/js/brand.js
# PWA：sw.js 必须在站点根（scope 跟随脚本所在目录 /ai/）；manifest 与图标复用上面的 *.png
cp -f "$BRAND"/assets/sw.js "$SITE"/sw.js
# /favicon.ico 兜底：没带 rel=icon 的客户端（老 Safari、部分 RSS/预览器）会盲取
[ -f "$BRAND/assets/favicon.ico" ] && cp -f "$BRAND/assets/favicon.ico" "$SITE"/favicon.ico

# ── 2.5) PWA head：manifest / theme-color / apple-touch / SW 注册（幂等）──
python3 "$(dirname "$0")/pwa_head.py" "$SITE" "$STAMP" || echo "   !! pwa_head.py 返回非零（head 未注入，不影响其余步骤）"

# ── 3) kiss 特有：砍掉换脸前台入口（仅前台，后端路由/后台菜单保留）──
rm -f "$SITE"/face_swap.html "$SITE"/js/face_swap.js
sed -i '/face_swap\.html/d' "$SITE"/js/site-shell.js "$SITE"/js/promo-popup.js 2>/dev/null || true

# ── 3.5) 静态资源改走 CDN（可选；由 brand/<client>/cdn_assets.env 的 CDN_ASSET_BASE 控制）──
# 只改 HTML 里的相对资源引用，页面跳转（*.html）、favicon 根级小图、/api/ /ws/ 均不动——
# 因此同源会话（localStorage JWT）不受影响，只有 js/css/图片从 CDN 边缘加载。
# 资源名自带 hash 或 ?v=，可长缓存；源站仍是本机，CDN 未命中时回源。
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
# 后台 SPA 由 php/web 构建后整包部署，构建产物里写死 Sugus 标题与词标；
# 部署后不重打，客户后台会「又变回 Sugus」（2026-11-06 heygirl 复现）。本段幂等。
ADMIN_DIST="$(dirname "$SITE")/admin/dist"
if [ -d "$ADMIN_DIST" ]; then
  echo "== 后台 SPA 品牌: $ADMIN_DIST =="
  if [ -f "$ADMIN_DIST/index.html" ]; then
    sed -i -E '0,/<title>[^<]*<\/title>/s//<title>Kisss Admin<\/title>/' "$ADMIN_DIST/index.html"
  fi
  # 登录页词标：优先 kit 的 login-logo.png，缺省用客户 logo
  LOGIN_LOGO="$BRAND/assets/login-logo.png"
  if [ ! -f "$LOGIN_LOGO" ]; then LOGIN_LOGO="$BRAND/assets/kisss-logo-v6.png"; fi
  if [ -f "$LOGIN_LOGO" ]; then cp -f "$LOGIN_LOGO" "$ADMIN_DIST/login-logo.png"; fi
  # 浏览器标签图标 / 侧栏图标
  if [ -f "$BRAND/assets/kisss-favicon-v5.png" ]; then
    cp -f "$BRAND/assets/kisss-favicon-v5.png" "$ADMIN_DIST/logo.png"
    cp -f "$BRAND/assets/kisss-favicon-v5.png" "$ADMIN_DIST/favicon.png"
  fi
  # 打包进 JS 的旧 Sugus 词标（登录兜底/侧栏）：文件名不变，内容换客户词标
  if [ -f "$BRAND/assets/kisss-wordmark-v6.png" ]; then
    find "$ADMIN_DIST/assets" -maxdepth 1 -name '*sugus*.png' -exec cp -f "$BRAND/assets/kisss-wordmark-v6.png" {} \; 2>/dev/null || true
  fi
  echo "   标题: $(grep -o '<title>[^<]*' "$ADMIN_DIST/index.html" 2>/dev/null | head -1)"
fi

# ── 4) 自检 ──
LEFT=$(grep -lE 'Sugus|sugusmail' "${FILES[@]}" 2>/dev/null | grep -vE 'js/' || true)
if [ -n "$LEFT" ]; then
  echo "!! 这些文件仍有 Sugus 残留（JS 标识符 SugusDialog / try_sugus_banner / cdn.sugus.ai / sugus.ai-*.svg 属正常）:"
  echo "$LEFT"
fi
echo "== [$CLIENT] 完成。抽查: =="
grep -oE '<title>[^<]{0,50}' Home.html | head -1 || true
grep -oE 'class="logo">[a-zA-Z]+<em>[a-zA-Z.]+' Home.html | head -1 || true
echo "-- 换脸入口检查（应无输出）:"
grep -rn 'face_swap' "$SITE"/js/site-shell.js "$SITE"/js/promo-popup.js 2>/dev/null || true
