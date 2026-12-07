#!/usr/bin/env bash
# 刷新 heygirl 的 PWA 资产与 head —— 幂等，品牌脚本末尾都会跑一遍，
# 这样重新部署（品牌 sed / 上游同步覆盖 HTML）不会把 manifest、SW、图标弄丢。
set -euo pipefail

SITE=${1:-/www/wwwroot/douyin/ai-girl-malaysia.com}
HERE=$(cd "$(dirname "$0")" && pwd)
BRAND=${HERE%/tools}/brand/heygirl
VER=${VER:-$(date +%Y%m%d)}

cp -f "$BRAND"/assets/heygirl-icon-192.png "$BRAND"/assets/heygirl-icon-512.png \
      "$BRAND"/assets/heygirl-icon-maskable-512.png "$BRAND"/assets/heygirl-apple-touch-180.png \
      "$BRAND"/assets/site-manifest.json "$BRAND"/assets/sw.js "$SITE"/

python3 "$HERE/pwa_kit.py" inject --site "$SITE" --slug heygirl --title heygirl --theme '#131313' --ver "$VER"
python3 "$HERE/pwa_kit.py" check  --site "$SITE" --slug heygirl
