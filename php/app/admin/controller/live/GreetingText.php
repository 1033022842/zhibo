<?php
/**
 * 首页「角色主动来消息」文案管理（P1）
 * 访问: /admin/live.GreetingText/index?_key=<ADMIN_FLOAT_KEY>
 *
 * 管理 lp_home_greeting：按 role_key + mood 维护每个角色的邀请文案，
 * weight 为后台排序权重（越大越靠前），status 控制该文案是否参与随机取用。
 *
 * 交互是纯服务端表单：整页 POST 回自身，成功后 302 回列表并带 ?msg=，
 * 因此不需要额外的前端构建产物，也不依赖 BuildAdmin 的表格组件。
 */
declare(strict_types=1);

namespace app\admin\controller\live;

use app\common\controller\Backend;
use think\facade\Db;

final class GreetingText extends Backend
{
    protected array $noNeedLogin = ['index'];

    protected array $middleware = [
        \app\admin\middleware\FloatAuth::class,
    ];

    private const PAGE_SIZE = 50;
    private const MOOD_MAX  = 24;
    private const TEXT_MAX  = 200;

    private function db()
    {
        return Db::connect('live_mysql');
    }

    public function index(): void
    {
        if ($this->request->isPost()) {
            [$message, $ok] = $this->handlePost();
            $this->redirect($this->listUrl([
                'msg' => $message,
                'err' => $ok ? null : 1,
            ]));
        }

        $message = (string) $this->request->param('msg', '');
        $isError = (int) $this->request->param('err', 0) === 1;

        $rk         = $this->cleanRoleKey((string) $this->request->param('rk', ''));
        $moodFilter = $this->cleanMood((string) $this->request->param('mood', ''));
        $page       = max(1, (int) $this->request->param('page', 1));

        $total      = 0;
        $pages      = 1;
        $rows       = [];
        $statTotal  = 0;
        $statEnable = 0;
        $statRoles  = 0;
        $moodLine   = '-';
        $loadError  = '';

        try {
            $total = (int) $this->filteredQuery($rk, $moodFilter)->count();
            $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
            if ($page > $pages) {
                $page = $pages;
            }

            $rows = $this->filteredQuery($rk, $moodFilter)
                ->field(['id', 'role_key', 'mood', 'text', 'weight', 'status'])
                ->order('role_key', 'asc')
                ->order('weight', 'desc')
                ->order('id', 'asc')
                ->limit(($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE)
                ->select()->toArray();

            $statTotal  = (int) $this->db()->table('lp_home_greeting')->count();
            $statEnable = (int) $this->db()->table('lp_home_greeting')->where('status', 1)->count();

            $roleRow   = $this->db()->table('lp_home_greeting')
                ->fieldRaw('COUNT(DISTINCT `role_key`) AS c')
                ->find();
            $statRoles = is_array($roleRow) ? (int) ($roleRow['c'] ?? 0) : 0;

            $moods = $this->db()->table('lp_home_greeting')
                ->fieldRaw('`mood`, COUNT(*) AS c')
                ->group('mood')
                ->order('c', 'desc')
                ->limit(12)
                ->select()->toArray();
            $parts = [];
            foreach ($moods as $m) {
                $name    = trim((string) ($m['mood'] ?? ''));
                $parts[] = ($name !== '' ? $name : '(空)') . ':' . (int) ($m['c'] ?? 0);
            }
            $moodLine = $parts !== [] ? implode(' · ', $parts) : '-';
        } catch (\Throwable $e) {
            // 文案表还没建（P0 迁移未跑）时给出可读提示，而不是白屏
            $loadError = '读取 lp_home_greeting 失败：' . $e->getMessage();
        }

        $selfUrl  = $this->e($this->listUrl(['page' => $page > 1 ? $page : null]));
        $prevUrl  = $this->e($this->listUrl(['page' => $page > 1 ? $page - 1 : null]));
        $nextUrl  = $this->e($this->listUrl(['page' => $page < $pages ? $page + 1 : null]));
        $resetUrl = $this->e($this->listUrl());
        $notice   = '';

        if ($loadError !== '') {
            $notice = '<div class="notice err">' . $this->e($loadError) . '</div>';
        } elseif ($message !== '') {
            $notice = '<div class="notice ' . ($isError ? 'err' : 'ok') . '">' . $this->e($message) . '</div>';
        }

        $rowsHtml = '';
        foreach ($rows as $row) {
            $id       = (int) ($row['id'] ?? 0);
            $roleKey  = (string) ($row['role_key'] ?? '');
            $mood     = (string) ($row['mood'] ?? '');
            $text     = (string) ($row['text'] ?? '');
            $weight   = (int) ($row['weight'] ?? 0);
            $status   = (int) ($row['status'] ?? 0);
            $onSel    = $status === 1 ? ' selected' : '';
            $offSel   = $status === 1 ? '' : ' selected';
            $toggle   = $status === 1 ? '停用' : '启用';

            $rowsHtml .= '<form class="row" method="post" action="' . $selfUrl . '">'
                . '<input type="hidden" name="id" value="' . $id . '">'
                . '<div class="c rk"><code>' . $this->e($roleKey) . '</code></div>'
                . '<input class="c" name="mood" value="' . $this->e($mood) . '" maxlength="' . self::MOOD_MAX . '">'
                . '<input class="c wide" name="text" value="' . $this->e($text) . '" maxlength="' . self::TEXT_MAX . '">'
                . '<input class="c" type="number" name="weight" value="' . $weight . '" min="0" max="100000">'
                . '<select class="c" name="status">'
                . '<option value="1"' . $onSel . '>启用</option>'
                . '<option value="0"' . $offSel . '>停用</option>'
                . '</select>'
                . '<div class="c btns">'
                . '<button class="btn" name="action" value="update">保存</button>'
                . '<button class="btn ghost" name="action" value="toggle">' . $toggle . '</button>'
                . '<button class="btn danger" name="action" value="delete"'
                . ' onclick="return confirm(\'删除这条文案？此操作不可撤销。\');">删除</button>'
                . '</div>'
                . '</form>';
        }

        if ($rowsHtml === '') {
            $rowsHtml = '<div class="empty">当前筛选下没有文案</div>';
        }

        $pager = '<div class="pager">'
            . '<span>共 ' . $total . ' 条 / ' . $pages . ' 页（每页 ' . self::PAGE_SIZE . '）</span>'
            . '<span class="links">'
            . ($page > 1 ? '<a class="btn ghost" href="' . $prevUrl . '">上一页</a>' : '')
            . '<b>' . $page . '</b>'
            . ($page < $pages ? '<a class="btn ghost" href="' . $nextUrl . '">下一页</a>' : '')
            . '</span></div>';

        $statLine = '总条数 <b>' . $statTotal . '</b> · 启用 <b>' . $statEnable . '</b>'
            . ' · 覆盖角色 <b>' . $statRoles . '</b> · mood：' . $this->e($moodLine);

        $key = (string) $this->request->param('_key', '');

        echo <<<HTML
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>角色主动来消息 · 文案管理</title>
<style>
    *{margin:0;padding:0;box-sizing:border-box}
    body{background:#0e1014;color:#dfe3ea;padding:18px;font:13px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif}
    .wrap{max-width:1180px;margin:0 auto}
    h1{font-size:18px;font-weight:700;letter-spacing:.01em}
    .sub{color:#7d8696;font-size:12px;margin:5px 0 14px}
    .sub code{color:#9db0d8}
    .panel{background:#161a21;border:1px solid #222833;border-radius:12px;padding:14px 16px}
    .stats{font-size:12px;color:#8c95a5;margin-bottom:12px}
    .stats b{color:#c8d3e6;font-weight:600}
    .notice{margin:0 0 12px;padding:8px 12px;border-radius:8px;font-size:12.5px;border:1px solid transparent}
    .notice.ok{background:#0f2a20;border-color:#1d4a37;color:#69d39c}
    .notice.err{background:#2a1418;border-color:#4d2028;color:#ff8b9a}
    .filters{display:flex;gap:8px;align-items:center;margin-bottom:12px}
    .filters input{max-width:230px}
    .head,.row{display:grid;grid-template-columns:132px 96px minmax(260px,1fr) 84px 84px 216px;gap:8px;align-items:center}
    .head{padding:0 2px 6px;color:#6f7887;font-size:11px;letter-spacing:.06em;text-transform:uppercase}
    .row{padding:6px 2px;border-top:1px solid #1d222b}
    .row:hover{background:#12161d}
    .row.new{border-top:1px dashed #2a3140;background:#12161d;border-radius:8px;padding:8px 2px;margin-bottom:8px}
    .c{min-width:0}
    .rk code{color:#8fb0ff;font-size:12px}
    input,select{width:100%;height:30px;padding:0 8px;background:#0f1319;border:1px solid #272d39;border-radius:7px;color:#dfe3ea;font-size:12.5px;outline:none}
    input:focus,select:focus{border-color:#4b7cff}
    .wide{font-size:12.5px}
    .btns{display:flex;gap:6px;justify-content:flex-end}
    .btn{height:30px;padding:0 12px;border:1px solid #2f3a4d;border-radius:7px;background:#1b2230;color:#cfd9ea;font-size:12.5px;cursor:pointer;white-space:nowrap;text-decoration:none;display:inline-flex;align-items:center}
    .btn:hover{background:#232c3d}
    .btn.primary{background:#2f5bd7;border-color:#3a68e8;color:#fff}
    .btn.ghost{background:transparent}
    .btn.danger{border-color:#59222c;color:#ff98a6;background:#22151a}
    .empty{color:#6f7887;padding:22px 0;text-align:center;font-size:12.5px}
    .pager{display:flex;justify-content:space-between;align-items:center;margin-top:12px;color:#7d8696;font-size:12px}
    .pager .links{display:flex;gap:8px;align-items:center}
    .pager b{color:#c8d3e6}
    .tip{margin-top:14px;color:#6f7887;font-size:11.5px;line-height:1.8}
</style>
</head>
<body>
<div class="wrap">
    <h1>角色主动来消息 · 文案管理</h1>
    <p class="sub">表 <code>lp_home_greeting</code> · 文案参与前端随机取用，weight 越大越优先 · 排序：role_key ↑ / weight ↓ / id ↑</p>
    {$notice}
    <div class="panel">
        <div class="stats">{$statLine}</div>
        <form class="filters" method="get" action="/admin/live.GreetingText/index">
            <input type="hidden" name="_key" value="{$this->e($key)}">
            <input name="rk" value="{$this->e($rk)}" placeholder="role_key 前缀，如 home-8">
            <input name="mood" value="{$this->e($moodFilter)}" placeholder="mood 精确匹配，如 elegant">
            <button class="btn" type="submit">筛选</button>
            <a class="btn ghost" href="{$resetUrl}">重置</a>
        </form>

        <form class="row new" method="post" action="{$selfUrl}">
            <input class="c rk" name="role_key" value="" placeholder="home-88 / 123">
            <input class="c" name="mood" value="" placeholder="mood" maxlength="24">
            <input class="c wide" name="text" value="" placeholder="新增文案（≤200 字符）" maxlength="200">
            <input class="c" type="number" name="weight" value="0" min="0" max="100000">
            <select class="c" name="status"><option value="1">启用</option><option value="0">停用</option></select>
            <div class="c btns"><button class="btn primary" name="action" value="create">新增</button></div>
        </form>

        <div class="head">
            <div class="c">role_key</div>
            <div class="c">mood</div>
            <div class="c">text</div>
            <div class="c">weight</div>
            <div class="c">status</div>
            <div class="c" style="text-align:right">操作</div>
        </div>
        {$rowsHtml}
        {$pager}
    </div>
    <p class="tip">说明：同一 role_key 下不允许出现完全相同的文案（唯一键 uk_role_text）；空 mood 走 GreetingService 内置兜底模板。</p>
</div>
</body>
</html>
HTML;
        exit;
    }

    /**
     * 处理列表页提交（新增 / 保存 / 启停 / 删除），返回 [提示文案, 是否成功]。
     *
     * @return array{0:string,1:bool}
     */
    private function handlePost(): array
    {
        $action = (string) $this->request->post('action', '');

        try {
            if ($action === 'create') {
                return $this->createOne();
            }
            if ($action === 'update') {
                return $this->updateOne();
            }
            if ($action === 'toggle') {
                return $this->toggleOne();
            }
            if ($action === 'delete') {
                return $this->deleteOne();
            }
        } catch (\Throwable $e) {
            return ['操作失败：' . $e->getMessage(), false];
        }

        return ['未知操作', false];
    }

    /** @return array{0:string,1:bool} */
    private function createOne(): array
    {
        $roleKey = $this->cleanRoleKey((string) $this->request->post('role_key', ''));
        $mood    = $this->cleanMood((string) $this->request->post('mood', ''));
        $text    = $this->cleanText((string) $this->request->post('text', ''));
        $weight  = $this->cleanWeight($this->request->post('weight', 0));
        $status  = ((int) $this->request->post('status', 0)) === 1 ? 1 : 0;

        if ($roleKey === '' || $text === '') {
            return ['角色与文案不能为空', false];
        }

        $exists = $this->db()->table('lp_home_greeting')
            ->where('role_key', $roleKey)
            ->where('text', $text)
            ->field(['id'])
            ->find();
        if (is_array($exists)) {
            return ['同一角色下已有完全相同的文案', false];
        }

        $now = date('Y-m-d H:i:s');
        $this->db()->table('lp_home_greeting')->insert([
            'role_key'   => $roleKey,
            'mood'       => $mood,
            'text'       => $text,
            'weight'     => $weight,
            'status'     => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['已新增 1 条文案', true];
    }

    /** @return array{0:string,1:bool} */
    private function updateOne(): array
    {
        $id = (int) $this->request->post('id', 0);
        if ($id <= 0) {
            return ['缺少记录 id', false];
        }

        $mood   = $this->cleanMood((string) $this->request->post('mood', ''));
        $text   = $this->cleanText((string) $this->request->post('text', ''));
        $weight = $this->cleanWeight($this->request->post('weight', 0));
        $status = ((int) $this->request->post('status', 0)) === 1 ? 1 : 0;

        if ($text === '') {
            return ['文案不能为空', false];
        }

        $this->db()->table('lp_home_greeting')->where('id', $id)->update([
            'mood'       => $mood,
            'text'       => $text,
            'weight'     => $weight,
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return ['已保存 #' . $id, true];
    }

    /** @return array{0:string,1:bool} */
    private function toggleOne(): array
    {
        $id = (int) $this->request->post('id', 0);
        if ($id <= 0) {
            return ['缺少记录 id', false];
        }

        $row = $this->db()->table('lp_home_greeting')->where('id', $id)->field(['id', 'status'])->find();
        if (!is_array($row)) {
            return ['记录不存在或已被删除', false];
        }

        $next = ((int) ($row['status'] ?? 0)) === 1 ? 0 : 1;
        $this->db()->table('lp_home_greeting')->where('id', $id)->update([
            'status'     => $next,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return [$next === 1 ? '已启用 #' . $id : '已停用 #' . $id, true];
    }

    /** @return array{0:string,1:bool} */
    private function deleteOne(): array
    {
        $id = (int) $this->request->post('id', 0);
        if ($id <= 0) {
            return ['缺少记录 id', false];
        }

        $deleted = $this->db()->table('lp_home_greeting')->where('id', $id)->delete();

        return [(int) $deleted > 0 ? '已删除 #' . $id : '记录不存在或已被删除', (int) $deleted > 0];
    }

    private function filteredQuery(string $rolePrefix, string $mood)
    {
        $query = $this->db()->table('lp_home_greeting');
        if ($rolePrefix !== '') {
            // 前缀匹配：role_key 已被白名单字符清洗，不存在 LIKE 通配符注入
            $query->where('role_key', 'like', $rolePrefix . '%');
        }
        if ($mood !== '') {
            $query->where('mood', $mood);
        }

        return $query;
    }

    /** 列表地址（保留筛选与 _key，供表单 action / 分页 / 回跳复用） */
    private function listUrl(array $extra = []): string
    {
        $params = [];
        foreach (['rk', 'mood', 'page'] as $name) {
            $value = (string) $this->request->param($name, '');
            if ($value !== '' && $value !== '1') {
                $params[$name] = $value;
            }
        }
        foreach ($extra as $name => $value) {
            if ($value !== null && $value !== '') {
                $params[$name] = (string) $value;
            }
        }

        $key = (string) $this->request->param('_key', '');
        if ($key !== '') {
            $params['_key'] = $key;
        }

        $query = http_build_query($params);

        return '/admin/live.GreetingText/index' . ($query !== '' ? '?' . $query : '');
    }

    private function cleanRoleKey(string $value): string
    {
        $value = (string) preg_replace('/[^A-Za-z0-9_-]/', '', trim($value));

        return substr($value, 0, 32);
    }

    private function cleanMood(string $value): string
    {
        $value = strtolower(trim($value));
        $value = (string) preg_replace('/[^a-z0-9_-]/', '', $value);

        return substr($value, 0, self::MOOD_MAX);
    }

    private function cleanText(string $value): string
    {
        return self::cut(trim($value), self::TEXT_MAX);
    }

    private function cleanWeight(mixed $value): int
    {
        return max(0, min(100000, (int) $value));
    }

    /** 按字符截断（列宽是字符数，不是字节数） */
    private static function cut(string $value, int $length): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $length, 'UTF-8');
        }
        if (function_exists('iconv_substr')) {
            return (string) iconv_substr($value, 0, $length, 'UTF-8');
        }

        return substr($value, 0, $length);
    }

    private function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    private function redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }
}
