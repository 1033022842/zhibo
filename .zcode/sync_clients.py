#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""sync_clients.py —— 从 douyin 上游向客户项目分发 ai-girl-malaysia.com（多客户同步工具）

架构前提（见 docs/多客户同步SOP.md）：
  - douyin 仓库 = 唯一功能上游；客户仓库业务文件保持与本仓库一致的中性基线
  - 客户品牌收敛在客户服务器的 brand kit（/opt/brand-kit），分发后由 apply_brand.sh 打上
  - 无共同 git 历史，同步方式 = 内容对齐（不是 git merge）

用法：
  python .zcode/sync_clients.py                      # 全部客户
  python .zcode/sync_clients.py --client heygirl     # 单客户
  python .zcode/sync_clients.py --client heygirl --dry-run
  python .zcode/sync_clients.py --client heygirl --full   # 忽略快照，全量推送
  python .zcode/sync_clients.py --client kiss --seed-snapshot-from 7a38a72
                              # 服务器已部署该提交 → 用它做基线，首次只推之后的变更
                              # （不预热快照的话首次会把 assets/ 几十 MB 全量重传）

客户差异化页面：某个页面在个别客户上要完全不同的实现时，不要改上游同名文件、
也不要手改客户服务器，而是把客户版放进 client_overrides/<变体>/（目录结构 = 站点根镜像），
再在 CLIENTS 里给该客户加 "overrides": "client_overrides/<变体>"。详见 client_overrides/README.md。

首次给新客户使用前：先按 SOP 完成服务器 brand kit 初始化 + 客户仓库中性基线，
并在下面 CLIENTS 里补齐该客户配置。
"""
import argparse, hashlib, json, os, posixpath, re, shlex, shutil, subprocess, sys, time
import paramiko

import deploy_creds as creds

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(HERE)                       # douyin 仓库根
SITE_DIR = "ai-girl-malaysia.com"
# loveya 与 kelymi 是同一台机器：别名共用同一份快照，避免改名后首次全量重推几十 MB
_STATE_ALIAS = {"loveya": "kelymi"}
STATE_FILE = lambda c: os.path.join(HERE, f".sync_state_{_STATE_ALIAS.get(c, c)}.json")

# ── 客户配置 ────────────────────────────────────────────────
CLIENTS = {
    # heygirl：网站机直连；服务器 brand kit 已就绪（/opt/brand-kit）
    "heygirl": {
        "host": creds.get("heygirl")["host"], "user": creds.get("heygirl")["user"],
        "key": creds.get("heygirl")["key"],   # SSH 走密钥（密码登录已在服务器禁用）
        "site": "/www/wwwroot/douyin/ai-girl-malaysia.com",
        "brand": "heygirl",                        # 服务器上 apply_brand 的客户名；None=不打品牌
        "brand_kit": "/opt/brand-kit",
        "verify_url": "https://heygirl.live/ai/Home.html",
        "verify_expect": "heygirl",                # 验证页面应包含的品牌词
        # 后端 PHP 一并同步（2026-11-14 起）：主线站点，PHP 漂移已逐文件核对完
        "sync_php": True,
        # 客户差异化的 PHP：整份商品/费率表按站点硬编码，绝不能拿上游版覆盖。
        # config/skytrade.php 的 links 是各站自己的 Skytrade 商品链接表
        # （sugus 卖服装、heygirl 卖首饰），覆盖后充值会全指向别家的商品页。
        "exclude_php": ["php/config/skytrade.php"],
        # 客户仓库跟进（防「只改服务器不进仓库」的漂移事故）
        "repo": r"D:\ever\heygirl",
        "keep_files": {                             # 客户特有文件：仓库 checkout 后需恢复/保留
            "ai-girl-malaysia.com/privacy.html": "keep",   # 上游没有、客户有 → checkout 不动它
            "ai-girl-malaysia.com/terms.html": "keep",
        },
        # 法务页不推服务器：heygirl 有自己的品牌版（heygirl.live / support@heygirl.live）。
        # 2026-11-13 上游新增 privacy/terms 后，同步把客户版覆盖成了 Sugus 品牌；
        # keep_files 只保护客户仓库，不阻止服务器推送，故这里显式排除。
        "exclude": [
            "ai-girl-malaysia.com/privacy.html",
            "ai-girl-malaysia.com/terms.html",
        ],
        # 客户差异化页面：Image.html 与 sugus / kelymi / kiss 完全不同实现
        "overrides": "client_overrides/image-heygirl",
        # 品牌包会用客户版分享卡覆盖 share_card.png（预期行为）：
        # blob 校验时这张与品牌版比对，不与上游比对
        "blob_branded_abs": {"assets/brand/share_card.png": "/opt/brand-kit/brand/heygirl/assets/share_card_heygirl.png"},
    },
    # sugus（上游自己的生产）：2026-11-23 起密钥直连（本机公钥已装到 sugus），不再走 99.11 跳板
    "sugus": {
        "host": creds.get("sugus")["host"], "user": creds.get("sugus")["user"],
        "key": creds.get("sugus")["key"],
        "site": "/www/wwwroot/douyin/ai-girl-malaysia.com",
        "brand": None, "brand_kit": None,
        "verify_url": "http://172.81.98.55/ai/Home.html",
        "verify_expect": "Sugus",
        "repo": None,
        # 后端 PHP 一并同步（2026-11-14 起）：与 heygirl 同为客户主线
        "sync_php": True,
        # 客户差异化页面：Image.html 与 heygirl / kelymi / kiss 完全不同实现
        "overrides": "client_overrides/image-sugus",
    },
    # kelymi→loveya（第三项目）：2026-10-18 初始化；2026-12-07 品牌切到 loveya.ai
    # 键名仍是 kelymi：SSH 凭据（creds）与远端主机别名都叫 kelymi，改名会找不到机器；
    # 对外品牌走 "brand": "loveya"，品牌脚本 = /opt/brand-kit/tools/apply_brand_loveya.sh
    "kelymi": {
        "host": creds.get("kelymi")["host"], "user": creds.get("kelymi")["user"],
        "key": creds.get("kelymi")["key"],
        "site": "/www/wwwroot/douyin/ai-girl-malaysia.com",
        "brand": "loveya",
        "brand_kit": "/opt/brand-kit",
        "verify_url": "https://loveya.ai/ai/Home.html",
        "verify_expect": "Loveya",
        "repo": r"D:\ever\kelymi",   # 2026-10-18 按 SOP 三.A 初始化（douyin 基线 + brand kit）
        # 2026-11-26 起后端 PHP 一并同步（此前后端靠手工 SFTP，落后仓库多版）
        "sync_php": True,
        # 法务页不推服务器：客户有品牌版（品牌脚本刻意跳过 privacy/terms），见 2026-11-13
        "exclude": [
            "ai-girl-malaysia.com/privacy.html",
            "ai-girl-malaysia.com/terms.html",
        ],
        # 支付行按后台真实通道渲染（本店只收 USDT-TRC20）：实现放在覆盖目录，
        # 上游 js 保持写死 BTC·ETH·LTC 的版本 —— sugus/heygirl/kiss 零感知。
        # 覆盖文件：js/purchasePoints.js、js/subscriptions.js、taocan_files/usdt-tether.svg
        "overrides": "client_overrides/loveya-pay",
    },
    # kiss（第四项目）：2026-10-19 初始化；2026-11-10 旧机（103.217.252.52）故障后
    # 迁到新服务器 111.90.150.230，SSH 端口非标准 20203（配置里用 "port" 指定）
    "kiss": {
        "host": creds.get("kiss")["host"], "port": creds.get("kiss")["port"], "user": creds.get("kiss")["user"],
        "key": creds.get("kiss")["key"],
        "site": "/www/wwwroot/douyin/ai-girl-malaysia.com",
        "brand": "kiss",
        "brand_kit": "/opt/brand-kit",
        # Kiss 联盟页是客户专版：上游 Inviter.html 仍供其他客户使用，
        # 此处只覆盖 kiss 的 Inviter.html，主站同步不会冲掉联盟改造。
        "overrides": "client_overrides/inviter-kiss",
        # 80 端口是 Certbot 的 default_server return 404，必须走域名 https
        "verify_url": "https://kisss.ai/ai/Home.html",
        "verify_expect": "Kiss",
        "repo": r"D:\ever\kiss",   # 2026-10-20 按 SOP 三.A 初始化（douyin 基线 + brand kit）
        # 2026-11-26 起后端 PHP 一并同步（此前 kiss 后端落后，userInfo 500 就是由此而来）
        "sync_php": True,
        # 换脸前台文件不同步（apply_brand 也会兜底删除，这里避免白推）
        # 法务页同理：客户有品牌版（品牌脚本刻意跳过 privacy/terms），见 2026-11-13
        "exclude": [
            "ai-girl-malaysia.com/face_swap.html",
            "ai-girl-malaysia.com/js/face_swap.js",
            "ai-girl-malaysia.com/privacy.html",
            "ai-girl-malaysia.com/terms.html",
        ],
    },
}

# 品牌已从 kelymi 切到 loveya：--client loveya 与 --client kelymi 指同一台机器（同一份配置）。
# 对外一律用 --client loveya；kelymi 仅作为兼容别名保留。
CLIENTS["loveya"] = CLIENTS["kelymi"]

def sh(cmd, cwd=None):
    r = subprocess.run(cmd, shell=True, capture_output=True, cwd=cwd)
    return r.returncode, r.stdout.decode("utf-8", "replace"), r.stderr.decode("utf-8", "replace")

def tree_hashes(rev):
    """返回 <rev> 下「站点目录 + 后端 php/」的 {路径: blob hash}

    2026-11-14 修：以前只扫 SITE_DIR，php/ 永远进不了变更集，in_scope() 里的
    PHP 分支从来不会命中 —— 文档写着「PHP 一并同步」，实际后端改动全靠人手 SFTP
    （sugus 的 mp4 faststart 热修就这样漂在服务器上、kiss 的 class_exists 兜底
    也没进仓库）。详见 docs/PHP漂移分析-20261114.md。

    范围与首次放开的风险都在那份文档里；in_scope_php() 已收紧到只放行运行时代码。
    """
    cur = {}
    for scope in (SITE_DIR, "php"):
        rc, out, err = sh(f'git ls-tree -r "{rev}" "{scope}"', cwd=REPO)
        if rc:
            sys.exit(f"git ls-tree {rev} {scope} 失败: {err}")
        for line in out.splitlines():
            meta, path = line.split("\t", 1)
            cur[path.strip()] = meta.split()[2]
    return cur

def changed_files(client, full):
    """git blob 快照对比：返回自上次同步以来 ai-girl 目录变更/新增的文件（相对仓库根）
    默认只管 *.html / js/** / assets/** / site-manifest.json；
    _files/（保存页素材，几十万文件）默认不同步，--include-files 开启。"""
    cur = tree_hashes("HEAD")
    state = {} if full else json.load(open(STATE_FILE(client), encoding="utf-8")) if os.path.exists(STATE_FILE(client)) else {}
    changed = [p for p, h in cur.items() if state.get(p) != h]
    return cur, changed

def in_scope(path, include_files):
    # ── 后端 PHP（2026-11-10 纳入）──
    # 以前 sync 只管静态站，PHP 改动只能手工 SFTP，于是「改完服务器没进仓库」反复发生
    # （SOP 踩坑表第 504 行）。现在一并同步 PHP，推完自动 reload php-fpm。
    # 只推代码与 sql 迁移脚本；.env 等敏感/运行时文件永不推。
    # 注意：必须用原始 path 判断 —— 下面 rel 是按 SITE_DIR 前缀截取的，php/ 不匹配。
    if path.startswith("php/"):
        return in_scope_php(path)

    if path.endswith(".html") or path == f"{SITE_DIR}/site-manifest.json":
        return True
    rel = path[len(SITE_DIR) + 1:]
    # 站点根 index.php：后台「站点首页」的入口（/ 与 /ai/ 302），见 .zcode/sitehome/
    if rel == "index.php":
        return True
    # _shared/：10-18 起页面间共享大资源（52 个内页引用），漏推会整页 404 JS/CSS
    if rel.startswith(("js/", "assets/", "_shared/")):
        return True
    # media/：站点本地素材（如 media/gs 的 clip 视频/封图），漏推列表页整屏空白
    if rel.startswith("media/"):
        return True
    if include_files and rel.split("/", 1)[0].endswith("_files"):
        return True
    return False


# PHP 同步规则：仓库内路径都以 "php/" 开头
# 只推「运行时会加载的代码」。以下一律不部署（2026-11-14 收紧，见 docs/PHP漂移分析-20261114.md）：
#   database/migrations/ —— 迁移脚本，部署时应由 SQL 单独执行，不推文件
#   sql/                —— 同上；此前 in_scope 放行 sql 是把它当代码推，其实服务器从不需要
#   web/                —— 后台前端源码（构建产物 admin/dist 另行分发）
#   tools/  _test_*.php  test_*.php  check_model.php —— 运维/测试脚本，不该进生产
PHP_DENY_PREFIX = (
    "php/vendor/", "php/runtime/", "php/public/storage/", "php/storage/",
    "php/database/", "php/sql/", "php/web/", "php/tools/",
)
PHP_DENY_NAME = (".env", ".env-example", ".gitignore", "composer.lock", "composer.json",
                 "check_model.php")
PHP_DENY_PREFIX_NAME = (".env.", "_test_", "test_")
PHP_KEEP_SUFFIX = (".php", ".json", ".phtml")


def in_scope_php(rel):
    """php/ 目录下哪些文件要同步（只放行运行时真正会 require 的代码）"""
    if any(rel.startswith(p) for p in PHP_DENY_PREFIX):
        return False
    name = posixpath.basename(rel)
    if name in PHP_DENY_NAME or any(name.startswith(p) for p in PHP_DENY_PREFIX_NAME):
        return False
    return rel.endswith(PHP_KEEP_SUFFIX)

# ── 客户差异化页面（overrides）─────────────────────────────────
# 覆盖目录 = 站点根镜像：client_overrides/image-sugus/Image.html → 站点 /Image.html
# 这些文件不在 SITE_DIR 里，天然不进 blob 快照；每次同步按需补传（同尺寸自动跳过）。

# 覆盖目录里只放「要发布到站点根」的文件；以下不进站点：
#   media-src/  —— 素材清单 + 服务器抓取脚本（体积大，由服务器自己拉，见该目录 README）
#   README.md   —— 变体说明
OVERRIDE_SKIP_DIRS = {"media-src"}
OVERRIDE_SKIP_FILES = {"README.md"}
def override_plan(cfg):
    """返回 (覆盖目录绝对路径, [(本地绝对路径, 站点相对路径)])；未配置返回 (None, [])"""
    od = cfg.get("overrides")
    if not od:
        return None, []
    root = os.path.join(REPO, od.replace("/", os.sep))
    if not os.path.isdir(root):
        print(f"  !! 覆盖目录不存在: {od}（该客户将使用上游基线）")
        return None, []
    files = []
    for dirpath, dirnames, filenames in os.walk(root):
        dirnames[:] = [d for d in dirnames
                       if not d.startswith(".") and d not in OVERRIDE_SKIP_DIRS]
        for f in filenames:
            if f.startswith("."):      # .gitkeep 等占位文件不发布
                continue
            if dirpath == root and f in OVERRIDE_SKIP_FILES:
                continue               # 覆盖目录的说明文档不是站点文件
            lp = os.path.join(dirpath, f)
            rel = os.path.relpath(lp, root).replace(os.sep, "/")
            files.append((lp, rel))
    files.sort(key=lambda x: x[1])
    return root, files

# ── 发布前自检：原站残留 / 品牌串 / 错误 canonical ────────────────
# 这些在同步上游时会反复出现（10-18~10-20 各踩过一次）：
#   1) candy.ai / uta.candy.ai：原站品牌、JSON-LD、第三方埋点（会把数据发去别家）
#   2) 非客户品牌串：sugusmail / MotionGen / 硬编码 sugus.ai 绝对地址
#   3) og:url / canonical 指向别家域名或不存在的根路径（分享与 SEO 都会错）
ORIGIN_PATTERNS = [
    # (正则, 标签, 是否会被 apply_brand 自动修掉)
    (re.compile(rb"\bcandy\.ai\b", re.I),          "candy.ai 原站引用",  True),
    (re.compile(rb"uta-api|data-uta-api-", re.I),  "原站 uta-api 埋点",  False),
    (re.compile(rb"sugusmail\.ai", re.I),          "sugus 客服邮箱",     True),
    (re.compile(rb"MotionGen", re.I),              "MotionGen 旧品牌",   True),
]
CANON_PAT = re.compile(rb'<meta property="og:url" content="([^"]*)"|<link rel="canonical" href="([^"]*)"')
COMMENT_HINT = re.compile(rb"/\*|^\s*//|<!--")

def preflight(client, cfg, files=None, quiet=False):
    """扫描仓库中将被发布的文件，返回问题列表。files=None 时扫整个 SITE_DIR。"""
    import glob as _glob
    targets = files or sorted(
        p for p in _glob.glob(os.path.join(REPO, SITE_DIR, "*.html"))
        + _glob.glob(os.path.join(REPO, SITE_DIR, "js", "*.js")))
    problems = []
    brand = (cfg.get("brand") or "").lower()

    for p in targets:
        if not os.path.isfile(p):
            continue
        rel = os.path.relpath(p, REPO).replace(os.sep, "/")
        raw = open(p, "rb").read()
        for pat, label, auto in ORIGIN_PATTERNS:
            for m in pat.finditer(raw):
                line = raw[:m.start()].count(b"\n") + 1
                row = raw.splitlines()[line - 1]
                if COMMENT_HINT.search(row):   # 开发注释里的参考说明不算问题
                    continue
                problems.append((rel, line, label, row.decode("utf-8", "replace")[:110], auto))
        for m in CANON_PAT.finditer(raw):
            val = (m.group(1) or m.group(2) or b"").decode("utf-8", "replace")
            if not val:
                continue
            bad = ("candy.ai" in val.lower()
                   or (val.startswith("/") and not val.startswith("//"))
                   or (brand and brand not in val.lower() and val.startswith("http")
                       and "heygirl" in val.lower() and brand != "heygirl"))
            if bad:
                line = raw[:m.start()].count(b"\n") + 1
                auto = "candy.ai" in val.lower()   # apply_brand 会把 candy.ai 域转成客户域
                problems.append((rel, line, "og:url/canonical 指向错误", val[:110], auto))
    return problems

def report_preflight(problems, client):
    if not problems:
        print("  自检: 通过（无原站残留）")
        return True
    fatal = [p for p in problems if not p[4]]      # 品牌脚本修不掉的
    auto  = [p for p in problems if p[4]]          # apply_brand 会处理的
    if fatal:
        print(f"  !! 自检发现 {len(fatal)} 处【需手工修复】的问题：")
        shown = set()
        for rel, line, label, ctx, _ in fatal:
            if (rel, label) in shown: continue
            shown.add((rel, label))
            print(f"     {rel}:{line}  [{label}]  {ctx}")
        if len(fatal) > len(shown):
            print(f"     …（同类问题共 {len(fatal)} 处，仅列每文件首个）")
    if auto:
        print(f"  ·  另有 {len(auto)} 处品牌残留，apply_brand.sh 会自动替换（无需处理）")
    if fatal:
        print("     提示：uta-api 埋点会把用户数据发往原站，务必手工删除。")
    return not fatal

def repair_public_brand(cli, cfg):
    """Correct inherited template values without replacing customer legal pages."""
    domain = {None: "sugus.ai", "kiss": "kisss.ai", "heygirl": "heygirl.live",
              "loveya": "loveya.ai"}[cfg["brand"]]
    command = "cd " + cfg["site"] + " && python3 - " + domain + """ <<'PY'
import os, sys, pathlib, tempfile, shutil, hashlib
domain = sys.argv[1].encode()
support = b'support@chinoir.life' if domain == b'loveya.ai' else b'support@' + domain
pages = list(pathlib.Path('.').glob('*.html'))
shell = pathlib.Path('js/shell-new.js')
if shell.is_file():
    pages.append(shell)
for page in pages:
    if page.is_symlink():
        continue
    old = data = page.read_bytes()
    if domain != b'sugus.ai':
        data = data.replace(b'support@sugusmail.ai', support)
        data = data.replace(b'support@sugus.ai', support)
        data = data.replace(b'wss://www.sugus.ai/cable', b'wss://'+domain+b'/cable')
        data = data.replace(b'wss://sugus.ai/cable', b'wss://'+domain+b'/cable')
    if domain == b'loveya.ai':
        data = data.replace(b'support@loveya.ai', support)
    if page.name == 'invite.html':
        data = data.replace(b'heygirl.live', domain)
    if data == old:
        continue
    backup = pathlib.Path('/root/brand-page-backups')
    backup.mkdir(mode=0o700, exist_ok=True)
    shutil.copy2(page, backup / (page.name+'.'+hashlib.sha256(old).hexdigest()))
    stat = page.stat()
    with tempfile.NamedTemporaryFile(dir=str(page.parent), delete=False) as f:
        f.write(data)
        os.fchown(f.fileno(), stat.st_uid, stat.st_gid)
        os.fchmod(f.fileno(), stat.st_mode & 0o777)
    if page.read_bytes() != old:
        os.unlink(f.name)
        raise RuntimeError(str(page)+' changed during sync')
    os.replace(f.name, page)
    if page.read_bytes() != data:
        raise RuntimeError(str(page))
    print(page)
PY"""
    _, out, err = cli.exec_command(command, timeout=90)
    changed = out.read().decode().splitlines()
    if out.channel.recv_exit_status():
        raise RuntimeError(err.read().decode())
    print(domain, "updated", len(changed), changed[:15])



def connect(cfg):
    """SSH 连接：端口默认 22，配置里给了 "port" 就用它（kiss 是 20203）"""
    cli = paramiko.SSHClient(); cli.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    kw = dict(timeout=30, banner_timeout=30, look_for_keys=False, allow_agent=False)
    key = cfg.get("key") or os.environ.get("DOUYIN_SSH_KEY")
    if key:
        # 2026-11-23 起四站已禁用密码登录，统一密钥登录
        kw["key_filename"] = os.path.expanduser(key)
        cli.connect(cfg["host"], int(cfg.get("port", 22)), cfg["user"], **kw)
    else:
        kw.pop("banner_timeout", None)
        cli.connect(cfg["host"], int(cfg.get("port", 22)), cfg["user"],
                    cfg.get("password", ""), **kw)
    return cli

def _md5_local(path):
    h = hashlib.md5()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def _md5_remote(sftp, path):
    """远端文件 md5：优先跑 md5sum（快），跑不了再走 sftp 流式读（慢但通用）"""
    try:
        chan = sftp.get_channel()
        cmd = f"md5sum {shlex.quote(path)} 2>/dev/null | cut -d' ' -f1"
        stdin, stdout, stderr = chan.get_transport().open_session()
        stdin.exec_command(cmd)
        out = stdout.read().decode("ascii", "replace").strip()
        stdout.channel.recv_exit_status()
        if len(out) == 32:
            return out
    except Exception:
        pass
    try:
        h = hashlib.md5()
        with sftp.open(path, "rb") as f:
            for chunk in iter(lambda: f.read(1 << 20), b""):
                h.update(chunk)
        return h.hexdigest()
    except IOError:
        return ""


def upload(cli, local_root, files, site, php_root=None):
    # 后端 PHP 与站点同级的 php/ 目录（site = /www/wwwroot/douyin/ai-girl-malaysia.com）
    if php_root is None:
        php_root = posixpath.join(posixpath.dirname(site.rstrip("/")), "php")
    sftp = cli.open_sftp()
    # 长连接静默挂死时，写阻塞会在超时后抛异常，交给外层重连续传
    sftp.get_channel().settimeout(120)
    n = 0
    skipped = 0
    for rel in files:
        lp = os.path.join(local_root, rel.replace("/", os.sep))
        if not os.path.isfile(lp):
            continue
        # 远程路径解析：
        #   ai-girl-malaysia.com/xxx  → {site}/xxx      （站点根）
        #   php/xxx                   → {php_root}/xxx  （后端根，site 的上一级 + /php）
        # 不剥前缀会推进 site/ai-girl-malaysia.com/ 嵌套目录，真实站点一个文件都不动
        if rel.startswith("php/"):
            rp = posixpath.join(php_root, rel[len("php/"):])
        else:
            rel_site = rel[len(SITE_DIR) + 1:] if rel.startswith(SITE_DIR + "/") else rel
            rp = posixpath.join(site, rel_site)
        d = posixpath.dirname(rp)
        parts = d.split("/")[1:]
        acc = ""
        for p in parts:
            acc += "/" + p
            try: sftp.stat(acc)
            except IOError:
                try: sftp.mkdir(acc)
                except IOError: pass
        # 已就位判定必须比内容，不能只看尺寸：
        # 2026-11-10 给 chat.js 补一个分号（大小恰好不变 160134），同尺寸判定直接跳过，
        # 线上一直跑着没修复的版本，排查了半天。
        try:
            remote_size = sftp.stat(rp).st_size
        except IOError:
            remote_size = -1
        if remote_size == os.path.getsize(lp):
            if _md5_remote(sftp, rp) == _md5_local(lp):
                skipped += 1
                continue
        sftp.put(lp, rp); n += 1
    sftp.close()
    return n, skipped

def sync_client(name, cfg, dry, full, init_snapshot=False, include_files=False, seed_from=None, strict=False):
    print(f"\n===== [{name}] =====")
    if not cfg.get("host") and not cfg.get("jump"):
        print("  !! 未配置服务器（占位），跳过。补齐 CLIENTS 配置后重试。"); return
    # 0) 源头必须干净（只看已跟踪文件；未跟踪的本地抓页残留不会被推送）
    rc, out, _ = sh(f'git status --short --untracked-files=no -- {SITE_DIR}', cwd=REPO)
    if out.strip():
        sys.exit(f"!! douyin 工作区 {SITE_DIR} 有未提交改动，先提交再分发：\n{out}")

    if seed_from:
        # 服务器已部署 seed_from 时用它当基线：首次同步只推该提交之后的变更
        # （--init-snapshot 记的是 HEAD，会把没推过的变更一并标成「已同步」）
        base = tree_hashes(seed_from)
        json.dump(base, open(STATE_FILE(name), "w", encoding="utf-8"))
        print(f"  已用 {seed_from} 的 blob 快照初始化基线（不推送）。")
        return

    cur, changed = changed_files(name, full)
    changed = [p for p in changed if in_scope(p, include_files)]
    excluded = set(cfg.get("exclude", []))
    if excluded:
        changed = [p for p in changed if p not in excluded]
    # 客户差异化的 PHP（整份商品表/费率表按站点硬编码，覆盖会直接搞坏该站业务）
    excluded_php = set(cfg.get("exclude_php", []))
    if excluded_php:
        kept = [p for p in changed if p not in excluded_php]
        if len(kept) != len(changed):
            print(f"  排除客户定制 PHP {len(changed) - len(kept)} 个: "
                  + "、".join(p.replace('php/', '') for p in excluded_php))
        changed = kept
    # 配了 overrides 的客户：同路径的上游文件不推（否则先推上游版再被覆盖，白传且易误判）
    ov_root, ov_files = override_plan(cfg)
    if ov_files:
        ov_targets = {f"{SITE_DIR}/{rel}" for _, rel in ov_files}
        changed = [p for p in changed if p not in ov_targets]
    print(f"  变更文件 {len(changed)} 个（范围: html/js/assets/manifest{' +_files' if include_files else ''}）")
    if cfg.get("overrides"):
        detail = "、".join(rel for _, rel in ov_files[:6]) if ov_files else "（目录为空，沿用上游版）"
        print(f"  覆盖文件 {len(ov_files)} 个（{cfg['overrides']}）: {detail}")
    if init_snapshot:
        json.dump(cur, open(STATE_FILE(name), "w", encoding="utf-8"))
        print("  已记录快照（不推送）。")
        return

    # 发布前自检：扫本次要发布的文件（无变更时扫全站，便于随时体检）；覆盖文件一并体检
    check_targets = [os.path.join(REPO, p.replace("/", os.sep)) for p in changed]
    check_targets += [lp for lp, _ in ov_files]
    problems = preflight(name, cfg, check_targets or None)
    if not report_preflight(problems, name) and strict:
        sys.exit(f"!! --strict: 自检未通过，已中止分发（共 {len(problems)} 处问题）")

    if not changed:
        print("  无变更，仅刷新验证。")
    # 站点静态文件与后端 PHP 分开推：前者落 {site}，后者落 {site 上一级}/php
    # PHP 白名单：只有主线站点（sugus / heygirl）吃 PHP 同步。
    # kelymi / kiss 的 PHP 与仓库有大量漂移，且仓库里有它们根本没部署的模块
    # （kiss 缺 30 个文件含 Agent 代理体系 / AiShort 工作室 / ShortPreset 卡片管理；
    #  kelymi 缺 AiShort）。放开等于给客户站装入未启用功能，需要客户确认后单独开，
    # 故默认关闭。详见 docs/PHP漂移分析-20261114.md。
    sync_php = cfg.get("sync_php", False)
    php_files = [p for p in changed if p.startswith("php/")] if sync_php else []
    site_files = [p for p in changed if not p.startswith("php/")]
    if not sync_php:
        skipped_php = sum(1 for p in changed if p.startswith("php/"))
        if skipped_php:
            print(f"  ! 跳过后端 PHP {skipped_php} 个（该客户未开 sync_php）")
    if php_files:
        print(f"  其中后端 PHP {len(php_files)} 个（推完会 reload php-fpm）")
    if dry:
        for p in site_files[:20]: print("   dry:", p)
        for p in php_files[:20]: print("   dry: [php]", p)
        for _, rel in ov_files[:20]: print("   dry: [覆盖]", rel)
        return

    if cfg.get("jump"):  # 两跳：先到跳板，再一次 tar 流过去（逐文件 scp = 几百次建连，必被限流）
        tmp = f"/tmp/sync_{name}"
        tmp_php = f"/tmp/sync_{name}_php"
        j = connect(cfg["jump"])
        _, out, err = j.exec_command(f"rm -rf {tmp} {tmp_php} && mkdir -p {tmp} {tmp_php}", timeout=30)
        err.channel.recv_exit_status()
        j.close()
        n = 0
        skipped = 0
        for attempt in range(1, 4):  # 断连后重连续传（内容一致才跳过）
            j = connect(cfg["jump"])
            try:
                sent, sk = upload(j, REPO, site_files, tmp); n += sent; skipped += sk
                if ov_files:
                    sent, sk = upload(j, ov_root, [rel for _, rel in ov_files], tmp); n += sent; skipped += sk
                if php_files:
                    # php 文件在跳板上按仓库相对路径存放，tar 到目标机后再剥掉 php/ 前缀
                    # 2026-11-20 修：php_root 必须显式传 tmp_php —— upload() 的默认 php_root 是
                    # dirname(site)+"/php"，对跳板会算成 /tmp/php，文件落到那里，随后
                    # `cd {tmp_php}/php` 必然失败（tar rc=1），PHP 静默一个都没推过去。
                    sent, sk = upload(j, REPO, php_files, tmp_php, php_root=tmp_php); n += sent; skipped += sk
                break
            except Exception as e:
                print(f"  跳板上传中断（第 {attempt}/3 次）: {e}")
                if attempt == 3:
                    raise
                time.sleep(20)
            finally:
                try: j.close()
                except Exception: pass
        key = cfg["key_on_jump"]
        php_root = posixpath.join(posixpath.dirname(cfg["site"].rstrip("/")), "php")
        j = connect(cfg["jump"])
        _, out, err = j.exec_command(
            f'cd {tmp} && tar -cf - . | ssh -i {key} -o StrictHostKeyChecking=no -o BatchMode=yes '
            f'{cfg["user"]}@{cfg["host"]} "tar -xf - -C {cfg["site"]}"', timeout=1800)
        rc = out.channel.recv_exit_status()
        if php_files:
            # 跳板上 php/xxx 已按 php_root=tmp_php 摊平存放（tmp_php/app/...），
            # 目标机 php 根下即是同样的相对结构
            _, out2, _ = j.exec_command(
                f'cd {tmp_php} 2>/dev/null && tar -cf - . | '
                f'ssh -i {key} -o StrictHostKeyChecking=no -o BatchMode=yes '
                f'{cfg["user"]}@{cfg["host"]} "tar -xf - -C {php_root}"', timeout=1800)
            rc2 = out2.channel.recv_exit_status()
            print(f"  经跳板推送 PHP -> {php_root}（tar rc={rc2}）")
        print(f"  经跳板推送 {n} 个文件 -> {cfg['host']}（跳过 {skipped} 个内容一致；tar rc={rc}）")
        j.close()
    else:
        n = 0
        skipped = 0
        for attempt in range(1, 4):
            cli = None
            try:
                cli = connect(cfg)
                # 站点根：只推 site_files；后端 PHP 推到 {site 上一级}/php
                sent, sk = upload(cli, REPO, site_files, cfg["site"]); n += sent; skipped += sk
                if php_files:
                    php_root = posixpath.join(posixpath.dirname(cfg["site"].rstrip("/")), "php")
                    sent, sk = upload(cli, REPO, php_files, cfg["site"], php_root=php_root)
                    n += sent; skipped += sk
                if ov_files:
                    sent, sk = upload(cli, ov_root, [rel for _, rel in ov_files], cfg["site"]); n += sent; skipped += sk
                break
            except Exception as e:
                print(f"  上传中断（第 {attempt}/3 次）: {e}")
                if attempt == 3:
                    raise
                time.sleep(20)
            finally:
                if cli:
                    try: cli.close()
                    except Exception: pass
        print(f"  推送 {n} 个文件 -> {cfg['host']}（跳过 {skipped} 个内容一致）")
        # 打品牌：客户有专属脚本（apply_brand_<brand>.sh，如 loveya）就优先用它，
        # 否则退回通用 apply_brand.sh。
        if cfg.get("brand"):
            cli = connect(cfg)
            brand = cfg["brand"]
            kit = cfg["brand_kit"]
            _, out, err = cli.exec_command(
                f"sed -i 's/\\r$//' {kit}/tools/apply_brand.sh 2>/dev/null; "
                f'if [ -f {kit}/tools/apply_brand_{brand}.sh ]; then '
                f'bash {kit}/tools/apply_brand_{brand}.sh {cfg["site"]} 2>&1 | tail -3; '
                f'else bash {kit}/tools/apply_brand.sh {brand} {cfg["site"]} {kit} 2>&1 | tail -3; fi',
                timeout=300)
            print("  apply_brand:", out.read().decode().strip())
        else:
            cli = connect(cfg)
        try:
            repair_public_brand(cli, cfg)
        finally:
            cli.close()

    # PHP 有变更：reload php-fpm（opcache 会缓存文件，不 reload 等于没生效）
    if php_files:
        try:
            if cfg.get("jump"):
                j = connect(cfg["jump"])
                _, out, err = j.exec_command(
                    f'ssh -i {cfg["key_on_jump"]} -o StrictHostKeyChecking=no -o BatchMode=yes '
                    f'{cfg["user"]}@{cfg["host"]} "systemctl reload php*-fpm 2>/dev/null '
                    f'|| systemctl reload php8.3-fpm" 2>&1', timeout=120)
                print(f"  php-fpm reload（经跳板）: {(out.read().decode() or err.read().decode()).strip()[:80]}")
                j.close()
            else:
                cli = connect(cfg)
                _, out, err = cli.exec_command(
                    "systemctl reload php*-fpm 2>/dev/null || systemctl reload php8.3-fpm 2>&1", timeout=120)
                print(f"  php-fpm reload: {(out.read().decode() or err.read().decode()).strip()[:80]}")
                cli.close()
        except Exception as e:
            print(f"  !! php-fpm reload 失败（请手动 reload）: {e}")

    # 记录快照（推送成功后才落）
    json.dump(cur, open(STATE_FILE(name), "w", encoding="utf-8"))

    # 线上验证
    if cfg.get("verify_url"):
        import urllib.request, ssl
        ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
        try:
            html = urllib.request.urlopen(cfg["verify_url"] + "?v=" + str(os.getpid()), timeout=15, context=ctx).read().decode("utf-8", "replace")
            ok = cfg["verify_expect"] in html
            print(f"  线上验证: {'OK' if ok else '!! 失败'}（应含 {cfg['verify_expect']!r}）")
        except Exception as e:
            print(f"  线上验证异常: {e}")

    # 客户仓库跟进：内容对齐 + 保留客户特有文件 + 提交
    repo = cfg.get("repo")
    if repo and os.path.isdir(repo):
        # 客户仓库没有 douyin remote 时先加
        if 'douyin' not in sh('git remote', cwd=repo)[1].split():
            sh('git remote add douyin git@gitee.com:autumn_birds_in_the_moon_sea/zhibo.git', cwd=repo)
        # 关键：每次都先 fetch。之前只在 checkout 失败时才 fetch，douyin/main 会停在旧提交，
        # checkout 就把客户仓库静默回滚成上一版（2026-11-18 踩过：3 个客户仓被还原成旧 Home.html）
        sh('git fetch -q douyin', cwd=repo)
        rc, _, err = sh(f'git checkout douyin/main -- {SITE_DIR}/', cwd=repo)
        print(f"  客户仓库内容对齐: {'OK' if rc == 0 else err}")
        # 覆盖文件回写：checkout 会把覆盖页还原成上游版，必须把客户版写回仓库，
        # 否则「服务器 = 仓库」这条约束当场破掉（下次同步又得靠脚本兜）
        if ov_files:
            for lp, rel in ov_files:
                dest = os.path.join(repo, SITE_DIR, rel.replace("/", os.sep))
                os.makedirs(os.path.dirname(dest), exist_ok=True)
                shutil.copyfile(lp, dest)
            print(f"  覆盖文件已写回客户仓库: {len(ov_files)} 个")
        # keep 文件恢复：checkout 不会删除上游没有的文件，但被上游同名覆盖的需注意
        msg = f"sync(upstream): 从 douyin 上游同步 {SITE_DIR}（{len(changed)} 文件" \
              f"{f'，含覆盖 {len(ov_files)} 个' if ov_files else ''}）"
        sh(f'git add -A {SITE_DIR} && git commit -m "{msg}"', cwd=repo)
        sh('git push origin master', cwd=repo)
        print(f"  客户仓库已提交推送: {msg}")
    print(f"  [{name}] 完成")

if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("--client", choices=list(CLIENTS) + ["all"], default="all")
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--full", action="store_true", help="忽略快照全量对比")
    ap.add_argument("--init-snapshot", action="store_true", help="只记录当前 blob 快照，不推送（服务器已是最新时预热用）")
    ap.add_argument("--include-files", action="store_true", help="连 *_files/ 素材目录一起同步（默认排除）")
    ap.add_argument("--strict", action="store_true", help="自检发现问题时中止分发（CI/发布前推荐）")
    ap.add_argument("--check", action="store_true", help="只跑发布前自检，不分发")
    ap.add_argument("--seed-snapshot-from", metavar="REV",
                    help="服务器已部署该提交时，用它（而非 HEAD）初始化快照基线，首次只推之后的变更")
    a = ap.parse_args()

    # 部署前强制同步 Gitee：同事改动先 rebase 合并，自己的先推送（防覆盖）
    sh('git fetch origin', cwd=REPO)
    _behind = sh('git log main..origin/main --oneline', cwd=REPO)[1].strip()
    if _behind:
        sys.exit('!! origin/main 有同事的新提交，请先 git pull --rebase origin main 解决冲突后再部署：\n' + _behind)
    _ahead = sh('git log origin/main..main --oneline', cwd=REPO)[1].strip()
    if _ahead:
        print('  本地领先 %d 个提交，先推送 Gitee…' % len(_ahead.splitlines()))
        _prc, _pout, _perr = sh('git push origin main', cwd=REPO)
        if _prc != 0:
            sys.exit('!! git push 失败，请手动处理后再部署：\n' + (_perr or _pout))

    names = list(CLIENTS) if a.client == "all" else [a.client]
    for n in names:
        if a.check:
            p = preflight(n, CLIENTS[n])
            report_preflight(p, n)
        else:
            sync_client(n, CLIENTS[n], a.dry_run, a.full, a.init_snapshot, a.include_files,
                        a.seed_snapshot_from, a.strict)
