<?php
/**
 * 落地页设置（landing.html 入口模式 / 目标页）
 * 访问: /admin/live.LandingSetting/index?_key=<ADMIN_FLOAT_KEY>
 *
 * 两个配置项存 lp_platform_config，前台 landing.html 通过 GET /api/live/landingConfig 读取：
 *   landing_mode    landing （正常展示落地页，仅把 CTA 改写成目标页）
 *                   redirect（访客一进 landing.html 就 location.replace 到目标页）
 *   landing_target  目标页：预设站内页面下拉，或自定义 URL（只接受 /、./ 或 http(s)://）
 *
 * 保存即写库，前端下次加载 landing.html 生效（API 带 no-store，不走缓存）。
 */
declare(strict_types=1);

namespace app\admin\controller\live;

use app\common\controller\Backend;
use app\live\service\LandingConfigService;

final class LandingSetting extends Backend
{
    protected array $noNeedLogin = ['index', 'save'];

    protected array $middleware = [
        \app\admin\middleware\FloatAuth::class,
    ];

    private const MODES = [
        LandingConfigService::MODE_LANDING  => '正常展示落地页（只改 CTA 指向）',
        LandingConfigService::MODE_REDIRECT => '访问即跳转（直接打开目标页）',
    ];

    private const CUSTOM = '__custom__';

    private function db()
    {
        return \think\facade\Db::connect('live_mysql');
    }

    public function index(): void
    {
        $cfg   = LandingConfigService::read();
        $pages = LandingConfigService::availablePages();
        $dir   = LandingConfigService::siteDir();

        $hasLanding = LandingConfigService::landingExists();
        $siteOk     = is_dir($dir);

        $mode    = $cfg['mode'];
        $target  = $cfg['target'];
        $isPreset = array_key_exists($target, $pages);

        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        $modeRadios = '';
        foreach (self::MODES as $value => $label) {
            $on = $value === $mode ? ' checked' : '';
            $modeRadios .= '<label class="opt"><input type="radio" name="mode" value="' . $e($value) . '"' . $on . '>'
                . '<span class="opt-t"><b>' . $e($value) . '</b>' . $e($label) . '</span></label>';
        }

        $pageOptions = '';
        foreach ($pages as $href => $label) {
            $on = $isPreset && $href === $target ? ' selected' : '';
            $pageOptions .= '<option value="' . $e($href) . '"' . $on . '>' . $e($label) . '（' . $e($href) . '）</option>';
        }
        if ($pageOptions === '') {
            $pageOptions = '<option value="">（站点目录里没有可选的预设页面）</option>';
        }
        $customOn = $isPreset ? '' : ' selected';
        $customVal = $isPreset ? '' : $target;
        $customDisabled = $isPreset ? ' disabled' : '';

        $modeBadge = $mode === LandingConfigService::MODE_REDIRECT
            ? '<span class="badge blue">访问即跳转</span>'
            : '<span class="badge">正常展示</span>';
        $landingBadge = $hasLanding
            ? '<span class="badge ok">已检测到 landing.html</span>'
            : '<span class="badge warn">未检测到 landing.html</span>';
        $dirBadge = $siteOk
            ? '<span class="badge ok">目录可读</span>'
            : '<span class="badge warn">目录不可读</span>';

        $updatedText = $cfg['updated_at'] !== '' ? $cfg['updated_at'] : '—（尚未保存过，当前是默认值）';
        $fallbackHtml = '';
        if ($cfg['fallback']) {
            $fallbackHtml = '<div class="alert">存储值不可用（为空 / 不合法 / 目标页已被删除 / 读不到库），'
                . '当前已回退到默认：landing + ' . $e(LandingConfigService::DEFAULT_TARGET) . '。请重新选择并保存。</div>';
        }
        $previewLanding = '/landing.html?fy_lp=landing';

        // 内联 heredoc 只认变量，转义值先算好
        $modeEsc      = $e($mode);
        $targetEsc    = $e($target);
        $dirEsc       = $e($dir);
        $updatedEsc   = $e($updatedText);
        $customEsc    = $e($customVal);
        $customKeyEsc = $e(self::CUSTOM);
        $previewEsc   = $e($previewLanding);

        echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>落地页设置</title>
<style>
    *{margin:0;padding:0;box-sizing:border-box}
    body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;background:#f5f7fa;color:#333;padding:20px;font-size:14px}
    .container{max-width:760px;margin:0 auto}
    .card{background:#fff;border-radius:12px;padding:22px;box-shadow:0 2px 12px rgba(0,0,0,.06);margin-bottom:18px}
    h2{font-size:17px;margin-bottom:4px;display:flex;align-items:center;gap:8px}
    h2 .dot{width:6px;height:18px;background:#409eff;border-radius:3px}
    .sub{font-size:12px;color:#999;margin:0 0 16px 14px;line-height:1.6}
    .opt{display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border:1px solid #dcdfe6;border-radius:10px;cursor:pointer;margin-bottom:10px;transition:border-color .15s,background .15s}
    .opt:hover{border-color:#a8c7ff;background:#fafcff}
    .opt input{margin-top:2px;accent-color:#409eff}
    .opt-t{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:#909399;line-height:1.5}
    .opt-t b{font-size:13.5px;color:#303133;font-family:Menlo,Consolas,monospace}
    .opt.on{border-color:#409eff;background:#f2f8ff}
    .field{margin-top:14px}
    .field label{display:block;font-size:12.5px;color:#666;font-weight:600;margin-bottom:6px}
    select,input[type=text]{width:100%;height:38px;padding:0 10px;border:1px solid #dcdfe6;border-radius:8px;font-size:13px;background:#fff;outline:none;font-family:inherit}
    select:focus,input[type=text]:focus{border-color:#409eff}
    input[type=text]:disabled{background:#f5f7fa;color:#c0c4cc;cursor:not-allowed}
    .hint{font-size:11.5px;color:#a8abb2;margin-top:6px;line-height:1.6}
    .badge{display:inline-block;padding:2px 8px;border-radius:20px;font-size:11.5px;font-weight:700;background:#eef1f6;color:#606266;vertical-align:middle}
    .badge.ok{background:#e7f7ef;color:#00a870}
    .badge.warn{background:#fdf0e6;color:#d97706}
    .badge.blue{background:#e8f2ff;color:#2b7bf6}
    .now{background:#fafbfc;border:1px solid #eef0f3;border-radius:10px;padding:12px 14px;font-size:13px;line-height:2}
    .now .k{color:#909399;display:inline-block;width:86px}
    .now code{font-family:Menlo,Consolas,monospace;background:#eef1f6;border-radius:5px;padding:2px 6px;color:#303133}
    .alert{margin-top:12px;background:#fff5f5;border:1px solid #ffd3d6;color:#c0353f;border-radius:8px;padding:10px 12px;font-size:12.5px;line-height:1.7}
    .alert:empty{display:none}
    .tip{font-size:12px;color:#909399;line-height:1.8;margin-top:14px;background:#fafbfc;border:1px solid #eef0f3;border-radius:8px;padding:10px 12px}
    .tip b{color:#606266}
    .actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
    .btn{padding:10px 24px;border:none;border-radius:8px;cursor:pointer;background:#409eff;color:#fff;font-weight:700;font-size:14px;font-family:inherit}
    .btn.ghost{background:#fff;color:#606266;border:1px solid #dcdfe6;font-weight:600}
    .btn:disabled{opacity:.6;cursor:not-allowed}
    .state{font-size:12.5px;color:#909399}
    a.link{color:#409eff;text-decoration:none;font-size:12.5px}
    a.link:hover{text-decoration:underline}
    .toast{position:fixed;top:18px;right:18px;padding:10px 18px;border-radius:8px;font-size:13px;color:#fff;display:none;z-index:9}
    .toast.ok{background:#00a870}
    .toast.err{background:#e34d59}
</style>
</head>
<body>
<div class="container">
    <div class="card">
        <h2><span class="dot"></span>当前生效配置</h2>
        <p class="sub">前台 landing.html 每次打开都会重新读一次（接口带 no-store），保存后访客刷新即生效。</p>
        <div class="now">
            <div><span class="k">入口模式</span>{$modeBadge} <code>{$modeEsc}</code></div>
            <div><span class="k">目标页</span><code>{$targetEsc}</code>
                <a class="link" href="{$targetEsc}" target="_blank" rel="noopener">预览目标页 ↗</a>
            </div>
            <div><span class="k">更新时间</span>{$updatedEsc}</div>
            <div><span class="k">站点文件</span>{$landingBadge} {$dirBadge}</div>
        </div>
        {$fallbackHtml}
        <div class="tip">
            <b>本页仅在站点存在 landing.html 时生效。</b><br>
            landing.html 与 js/landing-cta.js 需要部署到站点根目录；缺这个文件时下面的配置不会生效，访客看到的是站点默认首页。<br>
            站点目录：<code>{$dirEsc}</code>
        </div>
    </div>

    <div class="card">
        <h2><span class="dot" style="background:#e65073"></span>入口模式</h2>
        <p class="sub">redirect 会让访客看不到落地页（一闪都尽量不给）；landing 保留落地页，只把按钮指到目标页。</p>
        {$modeRadios}
        <div class="hint" id="modeHint"></div>
    </div>

    <div class="card">
        <h2><span class="dot" style="background:#00a870"></span>目标页</h2>
        <p class="sub">redirect 模式下访客直接落到这里；landing 模式下落地页里所有 CTA（Home / index / Chat 按钮）都改写成这里。</p>
        <div class="field">
            <label>站内页面（只列出站点目录里真实存在的 HTML）</label>
            <select id="targetSel">{$pageOptions}<option value="{$customKeyEsc}"{$customOn}>自定义 URL…</option></select>
        </div>
        <div class="field">
            <label>自定义 URL</label>
            <input type="text" id="customUrl" placeholder="/landing-v2.html 或 ./Chat.html 或 https://example.com/x" value="{$customEsc}"{$customDisabled}>
            <div class="hint">只接受 <code>/</code> 开头（站内根路径）、<code>./</code> 开头（站内相对）、或 <code>http(s)://</code> 绝对地址；不允许 <code>//</code> 开头、<code>..</code>、空格与引号。</div>
        </div>
        <div class="alert" id="errBox"></div>
    </div>

    <div class="card">
        <div class="actions">
            <button class="btn" id="saveBtn">保存</button>
            <button class="btn ghost" id="resetBtn">恢复默认</button>
            <a class="link" id="previewBtn" href="{$previewEsc}" target="_blank" rel="noopener">预览落地页（强制 landing）↗</a>
            <span class="state" id="stateText"></span>
        </div>
    </div>
</div>
<div class="toast" id="toast"></div>
<script>
(function () {
    var q = location.search || '';
    var toast = document.getElementById('toast');
    var btn = document.getElementById('saveBtn');
    var sel = document.getElementById('targetSel');
    var custom = document.getElementById('customUrl');
    var errBox = document.getElementById('errBox');
    var modeHint = document.getElementById('modeHint');
    var CUSTOM = '{$customKeyEsc}';

    function flash(ok, msg) {
        toast.className = 'toast ' + (ok ? 'ok' : 'err');
        toast.textContent = msg;
        toast.style.display = 'block';
        setTimeout(function () { toast.style.display = 'none'; }, 2600);
    }
    function fail(msg) {
        errBox.textContent = msg;
        errBox.style.display = 'block';
        flash(false, msg);
    }
    function clearErr() { errBox.textContent = ''; errBox.style.display = 'none'; }

    function mode() {
        var els = document.querySelectorAll('input[name=mode]');
        for (var i = 0; i < els.length; i++) { if (els[i].checked) return els[i].value; }
        return 'landing';
    }
    function paintMode() {
        var m = mode();
        var opts = document.querySelectorAll('.opt');
        for (var i = 0; i < opts.length; i++) {
            var input = opts[i].querySelector('input');
            opts[i].className = 'opt' + (input && input.checked ? ' on' : '');
        }
        modeHint.textContent = m === 'redirect'
            ? '当前：访客打开 landing.html 会立刻被送到目标页（落地页不会停留）。'
            : '当前：落地页正常展示，只有按钮指向目标页。';
    }
    function paintCustom() {
        var isCustom = sel.value === CUSTOM;
        custom.disabled = !isCustom;
        if (isCustom) { custom.focus(); }
    }
    function resolved() {
        if (sel.value === CUSTOM) { return String(custom.value || '').replace(/^\s+|\s+$/g, ''); }
        return sel.value || '';
    }

    // 与后端 LandingConfigService::normalizeTarget 同一套口径，先给一次即时反馈
    function precheck(t) {
        if (!t) { return '请选择站内页面，或填写自定义 URL'; }
        if (t.length > 255) { return '目标地址过长（上限 255 字符）'; }
        if (/[\s"'<>\\`]/.test(t)) { return '目标地址含非法字符（空格、引号、尖括号、反斜杠都不允许）'; }
        if (t.indexOf('//') === 0) { return '不支持 // 开头的协议相对地址，请写 / 或 ./ 开头'; }
        if (/^https?:\/\//i.test(t)) { return ''; }
        if (t.indexOf('./') !== 0 && t.indexOf('/') !== 0) { return '只接受站内相对路径（/ 或 ./ 开头）或 http(s):// 绝对地址'; }
        if (/(^|\/)\.\.(\/|$)/.test(t)) { return '不允许 .. 上级目录'; }
        return '';
    }

    document.querySelectorAll('input[name=mode]').forEach(function (el) {
        el.addEventListener('change', paintMode);
    });
    sel.addEventListener('change', function () { clearErr(); paintCustom(); });
    custom.addEventListener('input', clearErr);

    btn.addEventListener('click', function () {
        var target = resolved();
        var msg = precheck(target);
        if (msg) { fail(msg); return; }
        clearErr();

        var fd = new FormData();
        fd.append('landing_mode', mode());
        fd.append('landing_target', target);

        btn.disabled = true;
        fetch('/admin/live.LandingSetting/save' + q, { method: 'POST', body: fd })
            .then(function (r) { return r.json() })
            .then(function (d) {
                if (d && d.code === 1) {
                    flash(true, d.msg || '已保存');
                    document.getElementById('stateText').textContent = '已保存 · ' + new Date().toLocaleTimeString();
                } else {
                    fail((d && d.msg) || '保存失败');
                }
            })
            .catch(function () { fail('网络错误，请重试'); })
            .finally(function () { btn.disabled = false; });
    });

    document.getElementById('resetBtn').addEventListener('click', function () {
        var radios = document.querySelectorAll('input[name=mode]');
        for (var i = 0; i < radios.length; i++) { radios[i].checked = radios[i].value === 'landing'; }
        var hasDefault = false;
        for (var j = 0; j < sel.options.length; j++) {
            if (sel.options[j].value === './Home.html') { sel.selectedIndex = j; hasDefault = true; }
        }
        if (!hasDefault) { sel.value = CUSTOM; }
        custom.value = '';
        paintMode();
        paintCustom();
        clearErr();
        flash(true, '已填入默认值，点「保存」生效');
    });

    paintMode();
    paintCustom();
})();
</script>
</body>
</html>
HTML;
        exit;
    }

    public function save(): void
    {
        $mode   = LandingConfigService::normalizeMode((string) $this->request->post('landing_mode', 'landing'));
        $raw    = (string) $this->request->post('landing_target', '');
        [$target, $err] = LandingConfigService::normalizeTarget($raw);

        if ($err !== '') {
            echo json_encode(['code' => 0, 'msg' => '未保存：' . $err], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 站内目标页必须真实存在（外链不校验）；目录不可读时跳过，交给前台兜底
        if (!preg_match('#^https?://#i', $target)) {
            $rel = ltrim(str_starts_with($target, './') ? substr($target, 2) : $target, '/');
            $rel = preg_replace('~[?#].*$~', '', $rel) ?? $rel;
            $dir = LandingConfigService::siteDir();
            if (is_dir($dir) && $rel !== '' && !is_file($dir . '/' . $rel)) {
                echo json_encode(['code' => 0, 'msg' => '未保存：站点目录里没有 ' . $rel . '（请刷新页面重新选择）'], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        try {
            LandingConfigService::write($mode, $target);
        } catch (\Throwable $ex) {
            echo json_encode(['code' => 0, 'msg' => '写库失败：' . $ex->getMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }

        echo json_encode([
            'code' => 1,
            'msg'  => '已保存：' . $mode . ' → ' . $target . '（访客下次加载 landing.html 生效）',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
