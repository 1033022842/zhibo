<?php
/**
 * 推广链接（可命名，按链接名称归因）
 * 访问: /admin/live.PromoLink/index?_key=<ADMIN_FLOAT_KEY>
 *
 * 一条推广链接 = 链接名称 + 推广域名 + 绑定像素 + 渠道。
 * 生成的短链接形如：https://域名/?px=像素ID&l=链接ID
 * 客户从这个链接进来并注册后，服务端按 l 反解出「链接名称」写入 lp_user.reg_link_name，
 * 后台「会员列表」与「推广数据（按推广链接名称维度）」即可区分是哪条链接带来的客户。
 * 旧版长链接（?px=&name=&ch=）仍然兼容，已投放的链接无需更换。
 */
declare(strict_types=1);

namespace app\admin\controller\live;

use app\common\controller\Backend;
use app\live\service\AgentService;
use app\live\service\PromoService;
use think\facade\Db;

final class PromoLink extends Backend
{
    protected array $noNeedLogin = ['index', 'save', 'toggle', 'del'];

    protected array $middleware = [
        \app\admin\middleware\FloatAuth::class,
    ];

    public function index(): void
    {
        // 代理账号：推广链接统一在代理中心「推广与像素」里生成
        if (\app\live\service\AgentService::scopeTeamIds() !== []) {
            header('Location: /agent/pixel/index');
            exit;
        }

        $db = Db::connect('live_mysql');

        $svc     = new PromoService();
        $domains = $svc->siteDomains();
        $pixels  = $svc->pixels(true); // 只列启用中的像素，避免生成到已停用像素

        $agentReady = AgentService::ready();
        $agentNames = [];
        if ($agentReady) {
            foreach ($db->table('lp_agent')->field('id,name,agent_no')->order('id', 'desc')->select()->toArray() as $a) {
                $agentNames[(int) $a['id']] = (string) $a['name'] . '（' . (string) $a['agent_no'] . '）';
            }
        }
        $filterAgent = $agentReady ? (int) $this->request->param('agent_id', 0) : 0;

        // ---------- 编辑中的链接 ----------
        $editId = (int) $this->request->param('id', 0);
        $edit   = ['id' => 0, 'name' => '', 'domain' => '', 'pixel_id' => 0, 'channel' => '', 'remark' => '', 'sort' => 0, 'status' => 1, 'agent_id' => 0, 'entry' => 'home', 'entry_path' => ''];
        if ($editId > 0) {
            $row = $db->table('lp_promo_link')->where('id', $editId)->find();
            if ($row) {
                $edit = array_merge($edit, $row);
            }
        }

        // ---------- 列表 ----------
        $listQuery = $db->table('lp_promo_link')->order('sort', 'asc')->order('id', 'desc');
        if ($filterAgent > 0) {
            $listQuery->where('agent_id', $filterAgent);
        }
        $links = $listQuery->select()->toArray();

        // 按「链接名称」聚合：注册数 / 充值人数·金额 / 订阅人数·金额
        $regMap = [];
        foreach ($db->query("SELECT reg_link_name AS k, COUNT(*) AS c FROM lp_user WHERE reg_link_name <> '' GROUP BY reg_link_name") as $r) {
            $regMap[(string) $r['k']] = (int) $r['c'];
        }
        $payMap = [];
        foreach ($db->query("SELECT u.reg_link_name AS k, COUNT(DISTINCT o.user_id) AS b, IFNULL(SUM(o.pay_amount),0) AS amt
                FROM lp_recharge_order o JOIN lp_user u ON u.id = o.user_id
                WHERE o.status = 1 AND o.biz_type <> 'vip' AND u.reg_link_name <> ''
                GROUP BY u.reg_link_name") as $r) {
            $payMap[(string) $r['k']] = ['b' => (int) $r['b'], 'amt' => (float) $r['amt']];
        }
        $subMap = [];
        foreach ($db->query("SELECT u.reg_link_name AS k, COUNT(DISTINCT o.user_id) AS b, IFNULL(SUM(o.pay_amount),0) AS amt
                FROM lp_recharge_order o JOIN lp_user u ON u.id = o.user_id
                WHERE o.status = 1 AND o.biz_type = 'vip' AND u.reg_link_name <> ''
                GROUP BY u.reg_link_name") as $r) {
            $subMap[(string) $r['k']] = ['b' => (int) $r['b'], 'amt' => (float) $r['amt']];
        }

        // 像素：id => 展示名
        $pixelLabel = [];
        foreach ($pixels as $p) {
            $pid = (int) $p['id'];
            $pf  = PromoService::PIXEL_PLATFORMS[(string) $p['platform']] ?? (string) $p['platform'];
            $pn  = trim((string) $p['name']);
            $pixelLabel[$pid] = $pf . ($pn !== '' ? ' · ' . $pn : '') . '（#' . $pid . '）';
        }

        $rows = '';
        $sumReg = 0;
        $sumPay = 0.0;
        $enabledN = 0;
        foreach ($links as $l) {
            $lid    = (int) $l['id'];
            $name   = (string) $l['name'];
            $domain = (string) $l['domain'];
            $ch     = (string) $l['channel'];
            $px     = (int) $l['pixel_id'];
            $remark = (string) $l['remark'];
            $status = (int) $l['status'];

            if ($status === 1) {
                $enabledN++;
            }
            $reg = $regMap[$name] ?? 0;
            $pay = $payMap[$name] ?? ['b' => 0, 'amt' => 0.0];
            $sub = $subMap[$name] ?? ['b' => 0, 'amt' => 0.0];
            $sumReg += $reg;
            $sumPay += (float) $pay['amt'];

            $url    = $domain !== '' ? $this->buildLink(
                $domain,
                $lid,
                $px,
                (string) ($l['entry'] ?? 'home'),
                (string) ($l['entry_path'] ?? '')
            ) : '';
            $urlEsc = htmlspecialchars($url, ENT_QUOTES);
            $linkCell = $url === ''
                ? '<span class="muted">未设置域名</span>'
                : '<div class="lk"><code>' . $urlEsc . '</code>'
                    . '<button type="button" class="btn-copy" data-link="' . $urlEsc . '">复制</button></div>';

            $nameEsc   = htmlspecialchars($name, ENT_QUOTES);
            $linkAgent = $agentReady ? (int) ($l['agent_id'] ?? 0) : 0;
            $agentCell = $linkAgent > 0
                ? htmlspecialchars($agentNames[$linkAgent] ?? ('代理#' . $linkAgent), ENT_QUOTES)
                : '<span class="muted">平台</span>';
            $domainEsc = $domain !== '' ? htmlspecialchars($domain, ENT_QUOTES) : '<span class="muted">—</span>';
            $chEsc     = $ch !== '' ? htmlspecialchars($ch, ENT_QUOTES) : '<span class="muted">—</span>';
            $entryVal  = (string) ($l['entry'] ?? 'home');
            if (!in_array($entryVal, ['home', 'landing', 'custom'], true)) {
                $entryVal = 'home';
            }
            $entryPathEsc = htmlspecialchars((string) ($l['entry_path'] ?? ''), ENT_QUOTES);
            if ($entryVal === 'landing') {
                $entryCell = '落地页';
            } elseif ($entryVal === 'custom') {
                $entryCell = '自定义 ' . ($entryPathEsc !== '' ? '<code>' . $entryPathEsc . '</code>' : '<span class="muted">（未填）</span>');
            } else {
                $entryCell = '首页';
            }
            $pxEsc     = isset($pixelLabel[$px]) ? htmlspecialchars($pixelLabel[$px], ENT_QUOTES) : '<span class="muted">不绑定</span>';
            $remarkEsc = $remark !== '' ? htmlspecialchars($remark, ENT_QUOTES) : '';
            $statusHtml = $status === 1 ? '<span class="chip on">启用</span>' : '<span class="chip off">停用</span>';
            $toggleText = $status === 1 ? '停用' : '启用';

            $rows .= '<tr>'
                . '<td>' . $lid . '</td>'
                . '<td><b>' . $nameEsc . '</b>' . ($remarkEsc !== '' ? '<div class="rmk">' . $remarkEsc . '</div>' : '') . '</td>'
                . '<td>' . $agentCell . '</td>'
                . '<td class="url">' . $linkCell . '</td>'
                . '<td>' . $domainEsc . '</td>'
                . '<td>' . $pxEsc . '</td>'
                . '<td>' . $chEsc . '</td>'
                . '<td>' . $entryCell . '</td>'
                . '<td class="num">' . $reg . '</td>'
                . '<td class="num">' . (int) $pay['b'] . ' / ' . number_format((float) $pay['amt'], 2) . '</td>'
                . '<td class="num">' . (int) $sub['b'] . ' / ' . number_format((float) $sub['amt'], 2) . '</td>'
                . '<td>' . $statusHtml . '</td>'
                . '<td class="ops">'
                    . '<a href="/admin/live.PromoLink/index?id=' . $lid . $this->keyQuery('&') . '">编辑</a>'
                    . '<a href="/admin/live.PromoLink/toggle?id=' . $lid . $this->keyQuery('&') . '">' . $toggleText . '</a>'
                    . '<a href="/admin/live.PromoLink/del?id=' . $lid . $this->keyQuery('&') . '" onclick="return confirm(\'确认删除该推广链接？\')" class="danger">删除</a>'
                . '</td>'
                . '</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="13" class="empty">还没有推广链接，先在下面「新建推广链接」加一条</td></tr>';
        }

        // ---------- 表单数据 ----------
        $eId       = (int) $edit['id'];
        $eName     = htmlspecialchars((string) $edit['name'], ENT_QUOTES);
        $eDomain   = htmlspecialchars((string) $edit['domain'], ENT_QUOTES);
        $ePixel    = (int) $edit['pixel_id'];
        $eChannel  = htmlspecialchars((string) $edit['channel'], ENT_QUOTES);
        $eEntry     = in_array((string) ($edit['entry'] ?? 'home'), ['home', 'landing', 'custom'], true) ? (string) $edit['entry'] : 'home';
        $eEntryPath = htmlspecialchars((string) ($edit['entry_path'] ?? ''), ENT_QUOTES);
        $entryHomeSel    = $eEntry === 'home' ? ' selected' : '';
        $entryLandingSel = $eEntry === 'landing' ? ' selected' : '';
        $entryCustomSel  = $eEntry === 'custom' ? ' selected' : '';
        $eRemark   = htmlspecialchars((string) $edit['remark'], ENT_QUOTES);
        $eSort     = (int) $edit['sort'];
        $eStatus   = (int) $edit['status'] === 1 ? ' checked' : '';
        $eAgent    = $agentReady ? (int) ($edit['agent_id'] ?? 0) : 0;

        $agentOptions = '';
        $agentFilterOptions = '<option value="0">全部链接</option>';
        if ($agentReady) {
            $agentOptions = '<option value="0">平台自营</option>';
            foreach ($agentNames as $aid => $alabel) {
                $sel = $aid === $eAgent ? ' selected' : '';
                $agentOptions .= '<option value="' . $aid . '"' . $sel . '>' . htmlspecialchars($alabel, ENT_QUOTES) . '</option>';
                $selF = $aid === $filterAgent ? ' selected' : '';
                $agentFilterOptions .= '<option value="' . $aid . '"' . $selF . '>' . htmlspecialchars($alabel, ENT_QUOTES) . '</option>';
            }
        }
        $agentField = $agentReady
            ? '<div class="fld"><label>归属代理</label><select name="agent_id">' . $agentOptions . '</select></div>'
            : '';
        $agentFilter = '';
        if ($agentReady) {
            $key = (string) $this->request->param('_key', '');
            $keyHidden = $key !== ''
                ? '<input type="hidden" name="_key" value="' . htmlspecialchars($key, ENT_QUOTES) . '">'
                : '';
            $agentFilter = '<form method="get" action="/admin/live.PromoLink/index" style="margin-bottom:14px;display:flex;gap:8px;align-items:center">'
                . '<span class="muted" style="font-size:12px">按代理筛选</span>'
                . '<select name="agent_id" style="height:34px;border:1px solid #e2e5ee;border-radius:9px;padding:0 10px;background:#fff">' . $agentFilterOptions . '</select>'
                . '<button type="submit" class="btn-copy" style="height:34px">筛选</button>'
                . $keyHidden
                . '</form>';
        }

        $domDataList = '';
        foreach ($domains as $d) {
            $domDataList .= '<option value="' . htmlspecialchars($d, ENT_QUOTES) . '"></option>';
        }

        $pxOptions = '<option value="0"' . ($ePixel === 0 ? ' selected' : '') . '>不绑定（按域名规则自动匹配）</option>';
        foreach ($pixels as $p) {
            $pid = (int) $p['id'];
            $sel = $pid === $ePixel ? ' selected' : '';
            $pxOptions .= '<option value="' . $pid . '"' . $sel . '>' . htmlspecialchars($pixelLabel[$pid], ENT_QUOTES) . '</option>';
        }
        if ($ePixel > 0 && !isset($pixelLabel[$ePixel])) {
            $pxOptions .= '<option value="' . $ePixel . '" selected>（已停用/不存在的像素 #' . $ePixel . '）</option>';
        }

        $formTitle = $eId > 0 ? '编辑推广链接 #' . $eId : '新建推广链接';
        $cancelBtn = $eId > 0 ? '<a class="btn-ghost" href="/admin/live.PromoLink/index' . $this->keyQuery() . '">取消编辑</a>' : '';

        $totalN   = count($links);
        $sumPayFmt = number_format($sumPay, 2);
        $sumRegFmt = number_format($sumReg);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>推广链接</title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI','PingFang SC','Microsoft YaHei',sans-serif;background:#f4f5fb;color:#1f2430;font-size:14px}
.container{max-width:1240px;margin:0 auto;padding:28px 24px 60px}
h1{font-size:23px;font-weight:700;color:#1a1f36}
.sub{margin-top:6px;font-size:13px;color:#8a90a3;line-height:1.7}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin:22px 0}
.stat{background:#fff;border:1px solid #eef0f6;border-radius:14px;padding:16px;box-shadow:0 1px 3px rgba(30,34,60,.04)}
.stat .v{font-size:20px;font-weight:700;color:#1a1f36}
.stat .k{font-size:12px;color:#8a90a3;margin-top:3px}
.card{background:#fff;border:1px solid #eef0f6;border-radius:14px;padding:20px;margin-bottom:18px;box-shadow:0 1px 3px rgba(30,34,60,.04)}
.card h2{font-size:15px;font-weight:700;margin-bottom:14px;color:#1a1f36}
.frm{display:grid;grid-template-columns:repeat(3,1fr);gap:14px}
.fld{display:flex;flex-direction:column;gap:6px}
.fld label{font-size:12px;color:#8a90a3}
.fld input,.fld select{height:38px;padding:0 12px;border:1px solid #e2e5ee;border-radius:10px;font-size:14px;color:#1f2430;background:#fff;outline:none;width:100%}
.fld input:focus,.fld select:focus{border-color:#6366f1}
.fld.full{grid-column:1/-1}
.actions{grid-column:1/-1;display:flex;gap:10px;align-items:center}
.btn{height:38px;padding:0 20px;border:none;border-radius:10px;font-size:14px;font-weight:600;cursor:pointer;background:linear-gradient(135deg,#6366f1,#8b5cf6);color:#fff}
.btn-ghost{height:38px;line-height:36px;padding:0 16px;border:1px solid #e2e5ee;border-radius:10px;font-size:14px;color:#5b6072;text-decoration:none;background:#fff}
table{width:100%;border-collapse:collapse}
th{background:#fafbfe;font-weight:600;font-size:12px;color:#8a90a3;text-align:left;padding:12px 14px;border-bottom:1px solid #eef0f6;white-space:nowrap}
td{padding:12px 14px;border-bottom:1px solid #f2f3f8;font-size:13px;color:#3a4051;vertical-align:top}
td.num,th.num{text-align:right;font-variant-numeric:tabular-nums}
tr:last-child td{border-bottom:none}
.empty{text-align:center;color:#9aa0b0;padding:26px 0}
.muted{color:#9aa0b0}
.rmk{font-size:12px;color:#9aa0b0;margin-top:3px}
.chip{font-size:12px;padding:2px 9px;border-radius:999px;white-space:nowrap}
.chip.on{background:#e8f7ef;color:#00a870}
.chip.off{background:#f2f3f5;color:#999}
td.url{max-width:340px}
.lk{display:flex;align-items:center;gap:8px}
.lk code{flex:1;min-width:0;background:#f7f8fc;border:1px solid #eef0f6;border-radius:8px;padding:6px 10px;font-family:Consolas,Menlo,monospace;font-size:12px;color:#4a5069;word-break:break-all}
.btn-copy{flex:0 0 auto;padding:5px 12px;border:1px solid #6366f1;border-radius:8px;background:#fff;color:#6366f1;font-size:12px;cursor:pointer}
.btn-copy:hover{background:#eef0ff}
.btn-copy.copied{border-color:#00a870;color:#00a870;background:#e8f7ef}
td.ops a{color:#6366f1;text-decoration:none;margin-right:12px;white-space:nowrap}
td.ops a.danger{color:#ff2d55}
.tip{font-size:12px;color:#9aa0b0;margin-top:12px;line-height:1.8}
</style>
</head>
<body>
<div class="container">
    <h1>推广链接</h1>
    <div class="sub">每条推广链接有独立「名称」，生成短链接 <b>?px=&amp;l=</b>（l 为链接 ID）。
        客户从链接进来注册后，后台「会员列表」与「推广数据（推广链接名称维度）」即可区分是<b>哪条链接</b>带来的客户。</div>

    <div class="stats">
        <div class="stat"><div class="v">{$totalN}</div><div class="k">推广链接总数</div></div>
        <div class="stat"><div class="v">{$enabledN}</div><div class="k">启用中</div></div>
        <div class="stat"><div class="v">{$sumRegFmt}</div><div class="k">按链接归因的注册数</div></div>
        <div class="stat"><div class="v">{$sumPayFmt}</div><div class="k">按链接归因的充值金额(USD)</div></div>
    </div>

    <div class="card">
        <h2>{$formTitle}</h2>
        <form class="frm" method="post" action="/admin/live.PromoLink/save">
            <input type="hidden" name="id" value="{$eId}">
            <div class="fld">
                <label>链接名称（必填，唯一）</label>
                <input type="text" name="name" value="{$eName}" placeholder="如 FB-素材A" maxlength="128" required>
            </div>
            {$agentField}
            <div class="fld">
                <label>推广域名</label>
                <input type="text" name="domain" value="{$eDomain}" list="domList" placeholder="如 sugus.live" maxlength="120">
                <datalist id="domList">{$domDataList}</datalist>
            </div>
            <div class="fld">
                <label>绑定像素（可选）</label>
                <select name="pixel_id">{$pxOptions}</select>
            </div>
            <div class="fld">
                <label>渠道 ch（可选）</label>
                <input type="text" name="channel" value="{$eChannel}" placeholder="如 fb1" maxlength="64">
            </div>
            <div class="fld">
                <label>入口</label>
                <select name="entry" id="plEntry">
                    <option value="home"{$entryHomeSel}>首页 /</option>
                    <option value="landing"{$entryLandingSel}>落地页 /ai/landing.html</option>
                    <option value="custom"{$entryCustomSel}>自定义站内路径</option>
                </select>
            </div>
            <div class="fld" id="plEntryPathWrap">
                <label>自定义站内路径</label>
                <input type="text" name="entry_path" id="plEntryPath" value="{$eEntryPath}" placeholder="如 /ai/landing2.html" maxlength="255">
            </div>
            <div class="fld">
                <label>备注（可选，仅自己看）</label>
                <input type="text" name="remark" value="{$eRemark}" placeholder="如 投美国区、素材A" maxlength="255">
            </div>
            <div class="fld">
                <label>排序（小的在前）</label>
                <input type="number" name="sort" value="{$eSort}">
            </div>
            <div class="actions">
                <button class="btn" type="submit">保存</button>
                {$cancelBtn}
                <label class="muted" style="margin-left:auto"><input type="checkbox" name="status" value="1"{$eStatus}> 启用</label>
            </div>
        </form>
        <div class="tip">绑定像素后短链接带 <b>?px=像素ID</b>：从该链接进来的访客只打这一条像素（不受域名规则影响），跳转其它页面也保持绑定。<br>
            不绑定像素也可以，只靠 <b>?l=链接ID</b> 做来源区分（像素按「推广与像素」页的域名规则匹配）。<br>
            旧版 <b>?px=&amp;name=&amp;ch=</b> 长链接仍可正常使用，已投放的链接无需更换。</div>
    </div>

    <div class="card">
        <h2>链接列表<span class="muted" style="font-weight:400"> · 注册/充值按「链接名称」归因（首触）</span></h2>
        {$agentFilter}
        <table>
            <thead><tr>
                <th>ID</th><th>链接名称</th><th>归属代理</th><th>推广链接</th><th>域名</th><th>像素</th><th>渠道</th><th>入口</th>
                <th class="num">注册数</th><th class="num">充值人数/金额</th><th class="num">订阅人数/金额</th>
                <th>状态</th><th>操作</th>
            </tr></thead>
            <tbody>{$rows}</tbody>
        </table>
    </div>
</div>
<script>
(function () {
    function fallback(text, done) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
        done();
    }
    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('.btn-copy') : null;
        if (!btn) return;
        var link = btn.getAttribute('data-link') || '';
        if (!link) return;
        var done = function () {
            var old = btn.textContent;
            btn.textContent = '已复制';
            btn.classList.add('copied');
            setTimeout(function () { btn.textContent = old; btn.classList.remove('copied'); }, 1500);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(link).then(done, function () { fallback(link, done); });
        } else {
            fallback(link, done);
        }
    });
})();
</script>
<script>
(function () {
    var sel  = document.getElementById('plEntry');
    var wrap = document.getElementById('plEntryPathWrap');
    if (!sel || !wrap) return;
    function sync() {
        wrap.style.display = sel.value === 'custom' ? '' : 'none';
    }
    sel.addEventListener('change', sync);
    sync();
})();
</script>
</body>
</html>
HTML;

        response($html)->send();
        exit;
    }

    /** 新增 / 编辑 */
    public function save(): void
    {
        try {
            $id     = (int) $this->request->post('id', 0);
            $name   = mb_substr(trim((string) $this->request->post('name', '')), 0, 128);
            $domain = PromoService::normalizeDomain((string) $this->request->post('domain', ''));
            $pixel  = (int) $this->request->post('pixel_id', 0);
            $ch     = mb_substr(trim((string) $this->request->post('channel', '')), 0, 64);
            $remark = mb_substr(trim((string) $this->request->post('remark', '')), 0, 255);
            $sort   = (int) $this->request->post('sort', 0);
            $status = (string) $this->request->post('status', '') === '1' ? 1 : 0;

            $entry = (string) $this->request->post('entry', 'home');
            if (!in_array($entry, ['home', 'landing', 'custom'], true)) {
                $entry = 'home';
            }
            // 只有自定义入口才校验路径，避免用户切回「首页」后残留的旧路径把保存挡下来
            $entryPath = $entry === 'custom'
                ? $this->normalizeEntryPath((string) $this->request->post('entry_path', ''))
                : '';
            if ($entry === 'custom' && $entryPath === '') {
                throw new \InvalidArgumentException('选了自定义入口就必须填站内路径');
            }

            if ($name === '') {
                throw new \InvalidArgumentException('链接名称必填');
            }

            $db        = Db::connect('live_mysql');
            $agentReady = AgentService::ready();
            $agentId    = $agentReady ? max(0, (int) $this->request->post('agent_id', 0)) : 0;
            // 名称唯一
            $dup = $db->table('lp_promo_link')->where('name', $name)->where('id', '<>', $id)->find();
            if ($dup) {
                throw new \InvalidArgumentException('链接名称「' . $name . '」已存在，请换一个');
            }
            if ($agentId > 0 && !$db->table('lp_agent')->where('id', $agentId)->find()) {
                throw new \InvalidArgumentException('归属代理不存在');
            }

            $now  = date('Y-m-d H:i:s');
            $data = [
                'name' => $name, 'domain' => $domain, 'pixel_id' => max(0, $pixel),
                'channel' => $ch, 'remark' => $remark, 'sort' => $sort,
                'status' => $status, 'updated_at' => $now,
                'entry' => $entry, 'entry_path' => $entry === 'custom' ? $entryPath : '',
            ];
            if ($agentReady) {
                $data['agent_id'] = $agentId;
            }
            if ($id > 0) {
                $db->table('lp_promo_link')->where('id', $id)->update($data);
            } else {
                $data['created_at'] = $now;
                $db->table('lp_promo_link')->insert($data);
            }
            $this->backToIndex($id > 0 ? '推广链接已更新' : '推广链接已新建');
        } catch (\Throwable $e) {
            $this->renderToast(false, $e->getMessage(), '/admin/live.PromoLink/index');
        }
    }

    /** 启用 / 停用 */
    public function toggle(): void
    {
        $id  = (int) $this->request->param('id', 0);
        $db  = Db::connect('live_mysql');
        $row = $id > 0 ? $db->table('lp_promo_link')->where('id', $id)->find() : null;
        if ($row) {
            $db->table('lp_promo_link')->where('id', $id)->update([
                'status'     => (int) $row['status'] === 1 ? 0 : 1,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $this->backToIndex('已切换状态');
    }

    /** 删除 */
    public function del(): void
    {
        $id = (int) $this->request->param('id', 0);
        if ($id > 0) {
            Db::connect('live_mysql')->table('lp_promo_link')->where('id', $id)->delete();
        }
        $this->backToIndex('已删除');
    }

    // ================= 内部 =================

    /** 组装短推广链接：https://域名[/入口路径]/?px=像素ID&l=链接ID（名称/渠道由服务端按 l 反解） */
    private function buildLink(string $domain, int $linkId, int $pixelId, string $entry = 'home', string $entryPath = ''): string
    {
        $path = '';
        if ($entry === 'landing') {
            // /ai/ 才是站点目录，根目录 /landing.html 只是 CDN 缓存残留
            $path = '/ai/landing.html';
        } elseif ($entry === 'custom') {
            // 列表渲染时库里可能是历史脏数据，这里只做容错，不抛异常
            try {
                $path = $this->normalizeEntryPath($entryPath);
            } catch (\InvalidArgumentException $e) {
                $path = '';
            }
        }

        $qs = [];
        if ($pixelId > 0) {
            $qs['px'] = (string) $pixelId;
        }
        $qs['l'] = (string) $linkId;

        if ($path === '') {
            return 'https://' . $domain . '/?' . http_build_query($qs);
        }
        return 'https://' . $domain . $path . '?' . http_build_query($qs);
    }

    /**
     * 自定义站内入口路径规范化
     *
     * 空串 → 返回 ''（表示不设置）；非空必须是 .html 结尾的站内路径，
     * 合规时统一返回以 / 开头的形式（./landing2.html → /landing2.html）。
     * 不合法抛 \InvalidArgumentException。
     */
    private function normalizeEntryPath(string $raw): string
    {
        $p = trim($raw);
        if ($p === '') {
            return '';
        }
        if (strlen($p) > 255) {
            throw new \InvalidArgumentException('自定义路径不合法，示例：/ai/landing2.html');
        }
        // 控制字符、空白、引号、尖括号、反斜杠、反引号一律不合法
        if (preg_match('/[\x00-\x20\x7f"\'<>\\\\`]/u', $p) === 1) {
            throw new \InvalidArgumentException('自定义路径不合法，示例：/ai/landing2.html');
        }
        if (str_contains($p, '..') || str_contains($p, '//') || str_contains($p, '?') || str_contains($p, '#')) {
            throw new \InvalidArgumentException('自定义路径不合法，示例：/ai/landing2.html');
        }
        if (str_starts_with($p, './')) {
            $p = '/' . substr($p, 2);
        } elseif (!str_starts_with($p, '/')) {
            throw new \InvalidArgumentException('自定义路径不合法，示例：/ai/landing2.html');
        }
        if ($p === '/' || preg_match('/\.html$/i', $p) !== 1) {
            throw new \InvalidArgumentException('自定义路径不合法，示例：/ai/landing2.html');
        }
        if (strlen($p) > 255) {
            throw new \InvalidArgumentException('自定义路径不合法，示例：/ai/landing2.html');
        }
        return $p;
    }

    /** 保留当前 _key，便于首次访问的飘页鉴权不断 */
    private function keyQuery(): string
    {
        $key = (string) $this->request->param('_key', '');
        if ($key === '') {
            // 页面内的链接（如代理列表的「编辑」）必须自带浮动密钥：
            // 从菜单 iframe 进入时若未带 _key，浏览器又不发 Referer/Cookie，FloatAuth 会直接 404。
            $key = trim((string) env('ADMIN_FLOAT_KEY', ''));
        }
        return $key !== '' ? '?_key=' . urlencode($key) : '';
    }

    private function backToIndex(string $msg): void
    {
        $this->renderToast(true, $msg, '/admin/live.PromoLink/index' . $this->keyQuery(), 1200);
    }

    private function renderToast(bool $success, string $msg, string $listUrl, int $delay = 5000): void
    {
        $escMsg   = htmlspecialchars($msg, ENT_QUOTES);
        $redirect = $success ? "<script>setTimeout(function(){location.href='{$listUrl}'},{$delay})</script>" : '';
        $color    = $success ? '#00a870' : '#ff2d55';
        $icon     = $success
            ? '<polyline points="20 6 9 17 4 12"/>'
            : '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>';
        echo <<<HTML
        <!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>操作结果</title>
        <style>
            *{margin:0;padding:0;box-sizing:border-box}
            body{font-family:-apple-system,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;background:#f5f7fa}
            .box{background:#fff;border-radius:12px;padding:34px 40px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.08)}
            .box svg{width:52px;height:52px;fill:none;stroke:{$color};stroke-width:2.4;stroke-linecap:round;stroke-linejoin:round}
            .box p{margin-top:16px;font-size:15px;color:#333}
        </style></head>
        <body><div class="box"><svg viewBox="0 0 24 24">{$icon}</svg><p>{$escMsg}</p></div>{$redirect}</body></html>
HTML;
        exit;
    }
}
