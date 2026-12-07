<?php
/**
 * 注册用户列表（后台）
 * 访问: /admin/live.UserList/index?_key=<ADMIN_FLOAT_KEY>
 *
 * 背景：运营此前只能在「会员订阅记录」里看到买过会员的人，看不到全量注册用户。
 * 本页直接读 lp_user 的全量注册数据，顶部给 4 个统计卡（总注册 / 今日新增 /
 * 有代币余额 / 买过会员），支持按 id、昵称、邮箱（以及手机号、用户编号）模糊搜索，
 * tab 切「全部 / 买过会员 / 有代币」，50 条一页。
 *
 * 列不确定怎么办：不同环境（dump 与线上）的 lp_user 列并不一致——dump 里没有
 * vip_expire_at，也一直没有 tokens 列。因此每次请求先
 *     SHOW COLUMNS FROM `lp_user`
 * 拿真实列，再按 USER_COLUMNS 的候选名做映射：缺列就不显示那一列，也不让它参与
 * 排序与筛选，绝不硬编码不存在的字段。余额列缺失时退到
 * lp_wallet_account.diamond_balance，最近登录缺失时退到
 * lp_user_profile.last_login_at，会员标记按
 *     vip_expire_at（未过期） → vip_level（>0） → lp_vip_order（存在有效订单）
 * 逐级降级。表名/列名全部来自数据库自己的元数据，不做猜测性拼接。
 *
 * 本页是只读列表，不提供新增/编辑/删除；「查看」暂时跳到「按该 id 过滤」的同一页（详情页未实现）。
 */
declare(strict_types=1);

namespace app\admin\controller\live;

use app\common\controller\Backend;
use think\facade\Db;

final class UserList extends Backend
{
    protected array $noNeedLogin = ['*'];

    protected array $middleware = [
        \app\admin\middleware\FloatAuth::class,
    ];

    private const PAGE_SIZE = 50;

    /** 展示列 => lp_user 上的候选列名（从左到右优先命中） */
    private const USER_COLUMNS = [
        'id'            => ['id'],
        'nickname'      => ['nickname', 'nick_name', 'name'],
        'email'         => ['email'],
        'phone'         => ['phone', 'mobile', 'mobile_phone', 'tel'],
        'user_no'       => ['user_no', 'user_code'],
        'tokens'        => ['tokens', 'token_balance', 'diamond_balance', 'balance', 'coin'],
        'vip_level'     => ['vip_level', 'member_level'],
        'vip_expire_at' => ['vip_expire_at', 'vip_expire', 'vip_end_at'],
        'created_at'    => ['created_at', 'create_time', 'reg_time'],
        'last_login_at' => ['last_login_at', 'last_login_time', 'login_at'],
        'status'        => ['status'],
        'is_deleted'    => ['is_deleted'],
        // 「已添加到桌面」：前端 tracking.js 上报的 PWA standalone / appinstalled
        'pwa_installed_at' => ['pwa_installed_at'],
        'pwa_source'       => ['pwa_source'],
        // 注册来源：推广渠道快照 + 原始参数（?px= 推广像素行 ID / 像素串、推广域名）
        'reg_channel_name' => ['reg_channel_name'],
        'reg_link_name'    => ['reg_link_name'],
        'reg_channel'      => ['reg_channel'],
        'reg_platform'     => ['reg_platform'],
        'reg_px'           => ['reg_px'],
        'reg_domain'       => ['reg_domain'],
    ];

    /** 代币余额在关联表上的候选列名 */
    private const WALLET_COLUMNS = ['diamond_balance', 'balance', 'tokens', 'coin_balance', 'amount'];

    /** 最近登录时间在 lp_user_profile 上的候选列名 */
    private const PROFILE_COLUMNS = ['last_login_at', 'last_login_time', 'login_at'];

    /** lp_vip_order 上会员判断/到期时间用到的候选列名 */
    private const VIP_ORDER_COLUMNS = [
        'status'    => ['status', 'state', 'pay_status'],
        'expire_to' => ['expire_to', 'expire_at', 'end_at', 'expire_time'],
    ];

    private function db()
    {
        return Db::connect('live_mysql');
    }

    public function index(): void
    {
        $q     = trim((string) $this->request->param('q', ''));
        $tab   = self::normalizeTab((string) $this->request->param('tab', 'all'));
        $tabIn = $tab;
        $page  = max(1, (int) $this->request->param('page', 1));

        $schema   = [];
        $plan     = [];
        $sortable = [];
        $sort     = '';
        $dir      = 'desc';
        $rows     = [];
        $total    = 0;
        $pages    = 1;
        $stats    = ['total' => 0, 'today' => 0, 'token' => 0, 'vip' => 0, 'today_ok' => false];
        $loadError = '';
        $statError = '';
        $notes     = [];

        try {
            $schema = $this->loadSchema();
            $plan   = self::buildSelectPlan($schema);
            // 注册渠道列：把 reg_px 解析成后台「推广与像素」里配置的渠道名称（老数据没有快照时兜底）
            $plan['pixel_names'] = $this->pixelNameMap();

            if ($tab === 'vip' && !$plan['has_vip']) {
                $tab = 'all';
            }
            if ($tab === 'token' && !$plan['has_token']) {
                $tab = 'all';
            }

            $sortable = $plan['sortable'];
            $sort     = (string) $this->request->param('sort', '');
            if ($sort === '' || !isset($sortable[$sort])) {
                $sort = $plan['default_sort'];
            }
            $dir = strtolower((string) $this->request->param('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

            $total = $this->countRows($schema, $plan, $q, $tab);
            $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
            if ($page > $pages) {
                $page = $pages;
            }
            $rows = $this->fetchRows($schema, $plan, $q, $tab, $sort, $dir, $page);

            try {
                $stats = $this->fetchStats($schema, $plan);
            } catch (\Throwable $e) {
                $statError = '统计卡片读取失败：' . $e->getMessage();
            }

            $notes = $this->buildNotes($schema, $plan, $tabIn, $tab, $q, $sortable);
        } catch (\Throwable $e) {
            $loadError = '读取 lp_user 失败：' . $e->getMessage();
        }

        $noticeHtml = '';
        if ($loadError !== '') {
            $noticeHtml = '<div class="notice err">' . $this->e($loadError) . '</div>';
        } elseif ($statError !== '') {
            $noticeHtml = '<div class="notice err">' . $this->e($statError) . '</div>';
        }
        if ($notes !== []) {
            $noticeHtml .= '<div class="notice info">' . implode('<br>', array_map([$this, 'e'], $notes)) . '</div>';
        }

        $tokenLabel = self::tokenSourceLabel($plan['token_source'] ?? 'none');
        $vipLabel   = self::vipSourceLabel($plan['vip_source'] ?? 'none');
        $tokenLabelHtml = $this->e($tokenLabel);
        $vipLabelHtml   = $this->e($vipLabel);

        // ---- 统计卡 ----
        $cardDefs = [
            ['总注册数', (string) $stats['total'], 'lp_user 全表'],
            ['今日新增', (string) $stats['today'], $stats['today_ok'] ? date('Y-m-d') : '缺少注册时间列'],
            ['有代币余额', (string) $stats['token'], $tokenLabel],
            ['买过会员', (string) $stats['vip'], $vipLabel],
        ];
        $cardsHtml = '';
        foreach ($cardDefs as $card) {
            $cardsHtml .= '<div class="card"><div class="label">' . $this->e($card[0]) . '</div>'
                . '<div class="value">' . $this->e($card[1]) . '</div>'
                . '<div class="cap">' . $this->e($card[2]) . '</div></div>';
        }

        // ---- tab ----
        $tabs = [['all', '全部用户']];
        if (!empty($plan['has_vip'])) {
            $tabs[] = ['vip', '买过会员'];
        }
        if (!empty($plan['has_token'])) {
            $tabs[] = ['token', '有代币余额'];
        }
        $tabsHtml = '';
        foreach ($tabs as $item) {
            $on = $tab === $item[0] ? ' on' : '';
            $tabsHtml .= '<a class="tab' . $on . '" href="'
                . $this->e($this->listUrl(['tab' => $item[0], 'page' => null]))
                . '">' . $this->e($item[1]) . '</a>';
        }

        // ---- 表头 ----
        $headHtml = '';
        foreach (self::tableHead($plan) as $col) {
            $label = $this->e($col['label']);
            if (isset($col['sort']) && isset($sortable[$col['sort']])) {
                $arrow = $sort === $col['sort'] ? ($dir === 'asc' ? ' ↑' : ' ↓') : '';
                $label = '<a href="' . $this->e($this->sortUrl($col['sort'], $sort, $dir)) . '">'
                    . $label . $arrow . '</a>';
            }
            $headHtml .= '<th class="' . $col['class'] . '">' . $label . '</th>';
        }

        $rowsHtml = $loadError === '' ? $this->rowsHtml($rows, $plan) : '';
        $colCount = count(self::tableHead($plan));
        if ($loadError === '') {
            $tableHtml = '<div class="tablewrap"><table><thead><tr>' . $headHtml . '</tr></thead><tbody>'
                . $rowsHtml . '</tbody></table></div>';
            if ($rowsHtml === '') {
                $tableHtml = '<div class="tablewrap"><table><thead><tr>' . $headHtml . '</tr></thead>'
                    . '<tbody><tr><td class="empty" colspan="' . $colCount . '">当前筛选下没有注册用户</td></tr></tbody></table></div>';
            }
        } else {
            $tableHtml = '';
        }

        // ---- 单条命中时的只读详情卡（「查看」点进来就落到这里） ----
        $detailHtml = '';
        if ($loadError === '' && $q !== '' && count($rows) === 1) {
            $row   = $rows[0];
            $items = '';
            foreach (self::tableHead($plan) as $col) {
                if ($col['key'] === 'op') {
                    continue;
                }
                $items .= '<div class="kv"><div class="k">' . $this->e($col['label']) . '</div>'
                    . '<div class="v">' . $this->cell($row, (string) $col['key'], $plan) . '</div></div>';
            }
            $detailHtml = '<div class="detail"><div class="detail-head">用户详情'
                . '<span class="detail-id">ID ' . (int) ($row['id'] ?? 0) . ' · 只读</span></div>'
                . '<div class="kv-grid">' . $items . '</div></div>';
        }

        // ---- 分页 ----
        $prevUrl = $this->e($this->listUrl(['page' => $page > 1 ? $page - 1 : null]));
        $nextUrl = $this->e($this->listUrl(['page' => $page < $pages ? $page + 1 : null]));
        $pagerHtml = '<div class="pager"><span>共 ' . $total . ' 条 / ' . $pages . ' 页（每页 '
            . self::PAGE_SIZE . '）</span><span class="links">'
            . ($page > 1 ? '<a class="btn ghost" href="' . $prevUrl . '">上一页</a>' : '')
            . '<b>' . $page . '</b>'
            . ($page < $pages ? '<a class="btn ghost" href="' . $nextUrl . '">下一页</a>' : '')
            . '</span></div>';

        $resetUrl = $this->e($this->listUrl([
            'q' => null, 'tab' => null, 'sort' => null, 'dir' => null, 'page' => null,
        ]));
        $key       = $this->e((string) $this->request->param('_key', ''));
        $qValue    = $this->e($q);
        $tabValue  = $this->e($tab);
        $placeholder = 'ID / 昵称 / 邮箱';
        if (!empty($plan['has_phone'])) {
            $placeholder .= ' / 手机号';
        }
        $placeholder = $this->e($placeholder);

        echo <<<HTML
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>注册用户 · 列表</title>
<style>
    *{margin:0;padding:0;box-sizing:border-box}
    body{background:#0e1014;color:#dfe3ea;padding:18px;font:13px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif}
    .wrap{max-width:1360px;margin:0 auto}
    h1{font-size:18px;font-weight:700;letter-spacing:.01em}
    .sub{color:#7d8696;font-size:12px;margin:5px 0 14px}
    .sub code{color:#9db0d8}
    .panel{background:#161a21;border:1px solid #222833;border-radius:12px;padding:14px 16px}
    .cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:14px}
    .card{background:#161a21;border:1px solid #222833;border-radius:12px;padding:12px 14px}
    .card .label{color:#8c95a5;font-size:12px}
    .card .value{font-size:22px;font-weight:700;color:#e8eefc;margin:2px 0 1px;font-variant-numeric:tabular-nums}
    .card .cap{color:#5f6877;font-size:11px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .notice{margin:0 0 12px;padding:8px 12px;border-radius:8px;font-size:12.5px;border:1px solid transparent;line-height:1.7}
    .notice.ok{background:#0f2a20;border-color:#1d4a37;color:#69d39c}
    .notice.err{background:#2a1418;border-color:#4d2028;color:#ff8b9a}
    .notice.info{background:#141c2b;border-color:#22314c;color:#8fa9d6}
    .tabs{display:flex;gap:6px;margin-bottom:12px}
    .tab{padding:5px 12px;border-radius:999px;border:1px solid #272d39;background:#12161d;color:#9aa4b5;font-size:12.5px;text-decoration:none}
    .tab:hover{background:#1a2130;color:#cfd9ea}
    .tab.on{background:#2f5bd7;border-color:#3a68e8;color:#fff}
    .filters{display:flex;gap:8px;align-items:center;margin-bottom:12px;flex-wrap:wrap}
    .filters input[name=q]{width:280px}
    input,select{height:30px;padding:0 8px;background:#0f1319;border:1px solid #272d39;border-radius:7px;color:#dfe3ea;font-size:12.5px;outline:none}
    input:focus{border-color:#4b7cff}
    .btn{height:30px;padding:0 12px;border:1px solid #2f3a4d;border-radius:7px;background:#1b2230;color:#cfd9ea;font-size:12.5px;cursor:pointer;white-space:nowrap;text-decoration:none;display:inline-flex;align-items:center}
    .btn:hover{background:#232c3d}
    .btn.ghost{background:transparent}
    .btn.sm{height:24px;padding:0 9px;font-size:12px}
    .detail{background:#161a21;border:1px solid #2a3240;border-radius:12px;padding:14px 16px;margin:0 0 14px}
    .detail-head{font-size:13.5px;font-weight:600;color:#cfd8e8;margin:0 0 10px;display:flex;align-items:baseline;gap:10px}
    .detail-id{font-size:11px;color:#6f7887;font-weight:400}
    .kv-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px 18px}
    .kv .k{color:#6f7887;font-size:11px;letter-spacing:.04em;margin-bottom:2px}
    .kv .v{color:#dfe6f2;font-size:12.5px;word-break:break-all}
    .tablewrap{overflow-x:auto}
    table{width:100%;border-collapse:collapse;font-size:12.5px}
    th{color:#6f7887;font-size:11px;letter-spacing:.06em;text-transform:uppercase;text-align:left;font-weight:600;padding:0 10px 7px;white-space:nowrap}
    th a{color:inherit;text-decoration:none}
    th a:hover{color:#a9b6cc}
    td{padding:9px 10px;border-top:1px solid #1d222b;vertical-align:middle}
    tbody tr:hover{background:#12161d}
    td.num,th.num{text-align:right;font-variant-numeric:tabular-nums}
    th.num{padding-right:14px}
    td.num{padding-right:14px}
    .col-id{width:78px}
    .col-name{width:170px}
    .col-account{min-width:200px}
    .col-token{width:120px}
    .col-vip{width:190px}
    .col-time{width:140px}
    .col-pwa{width:150px}
    .col-channel{width:210px}
    .chan-name{display:block;font-weight:600;color:#e8e8ee;line-height:1.35;word-break:break-all}
    .chan-dom{display:block;font-size:12px;color:#8b8b95;line-height:1.4;margin-top:1px}
    .chan-px{display:inline-block;margin-top:3px;font-size:11px;color:#7f7f89;background:#1d1d23;border:1px solid #2d2d35;border-radius:4px;padding:0 4px}
    .tag.pwa{background:#12251c;border-color:#1e4634;color:#5fd6a0}
    .col-op{width:76px;text-align:right}
    .name{color:#e8eefc;font-weight:600;display:inline-block;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:bottom}
    .mono{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;color:#9db0d8}
    .muted{color:#5f6877}
    .acc{display:block;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .tag{display:inline-block;padding:1px 7px;border-radius:999px;font-size:11px;line-height:17px;border:1px solid transparent;white-space:nowrap}
    .tag.vip{background:#2a2210;border-color:#4d3f16;color:#e8c46a}
    .tag.on{background:#0f2a20;border-color:#1d4a37;color:#69d39c}
    .tag.off{background:#2a1418;border-color:#4d2028;color:#ff8b9a;margin-left:6px}
    .vip-exp{color:#8c95a5;font-size:11.5px;margin-left:6px}
    .empty{color:#6f7887;padding:26px 0;text-align:center;font-size:12.5px}
    .pager{display:flex;justify-content:space-between;align-items:center;margin-top:12px;color:#7d8696;font-size:12px}
    .pager .links{display:flex;gap:8px;align-items:center}
    .pager b{color:#c8d3e6}
    .tip{margin-top:14px;color:#6f7887;font-size:11.5px;line-height:1.8}
</style>
</head>
<body>
<div class="wrap">
    <h1>注册用户</h1>
    <p class="sub">表 <code>lp_user</code> · 全量注册用户（含未购买会员） · 余额：<code>{$tokenLabelHtml}</code> · 会员：<code>{$vipLabelHtml}</code></p>
    <div class="cards">{$cardsHtml}</div>
    {$noticeHtml}
    <div class="panel">
        <div class="tabs">{$tabsHtml}</div>
        <form class="filters" method="get" action="/admin/live.UserList/index">
            <input type="hidden" name="_key" value="{$key}">
            <input type="hidden" name="tab" value="{$tabValue}">
            <input name="q" value="{$qValue}" placeholder="{$placeholder}" autocomplete="off">
            <button class="btn" type="submit">搜索</button>
            <a class="btn ghost" href="{$resetUrl}">重置</a>
        </form>
        {$detailHtml}
        {$tableHtml}
        {$pagerHtml}
    </div>
    <p class="tip">说明：列表只读；列与排序项按 <code>SHOW COLUMNS FROM lp_user</code> 的真实结构动态生成，缺列自动隐藏。时间统一 Y-m-d H:i，代币保留 2 位小数。「查看」暂时跳到按该 id 过滤的列表。</p>
</div>
</body>
</html>
HTML;
        exit;
    }

    /**
     * 读取当前库的真实结构（只读元数据，不读业务数据）。
     *
     * @return array{map:array<string,string>,types:array<string,string>,wallet:?array{table:string,col:string},profile:?array{table:string,col:string},vip_order:bool,vip_plan:bool,vip_order_status:string,vip_order_expire:string}
     */
    private function loadSchema(): array
    {
        $db = $this->db();

        $userColumns = [];
        $types       = [];
        foreach ($db->query('SHOW COLUMNS FROM `lp_user`') as $row) {
            $field = (string) ($row['Field'] ?? '');
            if ($field === '') {
                continue;
            }
            $userColumns[] = $field;
            $types[$field] = strtolower((string) ($row['Type'] ?? ''));
        }
        if ($userColumns === []) {
            throw new \RuntimeException('lp_user 不存在或没有任何列');
        }

        $tables = [];
        foreach ($db->query('SHOW TABLES') as $row) {
            $name = (string) reset($row);
            if ($name !== '') {
                $tables[] = $name;
            }
        }

        $walletColumns   = in_array('lp_wallet_account', $tables, true) ? $this->peekColumns('lp_wallet_account') : [];
        $profileColumns  = in_array('lp_user_profile', $tables, true) ? $this->peekColumns('lp_user_profile') : [];
        $vipOrderColumns = in_array('lp_vip_order', $tables, true) ? $this->peekColumns('lp_vip_order') : [];

        $schema = self::resolveSchema($userColumns, $walletColumns, $profileColumns, $vipOrderColumns, $tables, $types);

        return $schema;
    }

    /**
     * 读某张表的列名；表在这期间被删掉也不让整页挂掉。
     *
     * @return array<int,string>
     */
    private function peekColumns(string $table): array
    {
        $table = (string) preg_replace('/[^A-Za-z0-9_]/', '', $table);
        if ($table === '') {
            return [];
        }

        try {
            $columns = [];
            foreach ($this->db()->query('SHOW COLUMNS FROM `' . $table . '`') as $row) {
                $field = (string) ($row['Field'] ?? '');
                if ($field !== '') {
                    $columns[] = $field;
                }
            }

            return $columns;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 把「真实列名列表」解析成页面需要的数据源描述。纯函数，便于不连库自测。
     *
     * @param array<int,string> $userColumns
     * @param array<int,string> $walletColumns
     * @param array<int,string> $profileColumns
     * @param array<int,string> $vipOrderColumns
     * @param array<int,string> $tables
     * @param array<string,string> $types
     * @return array{map:array<string,string>,types:array<string,string>,wallet:?array{table:string,col:string},profile:?array{table:string,col:string},vip_order:bool,vip_plan:bool,vip_order_status:string,vip_order_expire:string}
     */
    public static function resolveSchema(
        array $userColumns,
        array $walletColumns = [],
        array $profileColumns = [],
        array $vipOrderColumns = [],
        array $tables = [],
        array $types = []
    ): array {
        $tableFlags = [];
        foreach ($tables as $table) {
            $tableFlags[(string) $table] = true;
        }

        $map = self::mapColumns($userColumns, self::USER_COLUMNS);

        $wallet = null;
        if (isset($tableFlags['lp_wallet_account'])) {
            $walletMap = self::mapColumns($walletColumns, ['balance' => self::WALLET_COLUMNS]);
            if (isset($walletMap['balance'])) {
                $wallet = ['table' => 'lp_wallet_account', 'col' => $walletMap['balance']];
            }
        }

        $profile = null;
        if (isset($tableFlags['lp_user_profile'])) {
            $profileMap = self::mapColumns($profileColumns, ['last_login_at' => self::PROFILE_COLUMNS]);
            if (isset($profileMap['last_login_at'])) {
                $profile = ['table' => 'lp_user_profile', 'col' => $profileMap['last_login_at']];
            }
        }

        $vipOrderMap = self::mapColumns($vipOrderColumns, self::VIP_ORDER_COLUMNS);

        $hasChannel = isset($map['reg_channel']) || isset($map['reg_channel_name'])
            || isset($map['reg_link_name']) || isset($map['reg_px']) || isset($map['reg_platform']);

        return [
            'map'              => $map,
            'has_channel'      => $hasChannel,
            'types'            => $types,
            'wallet'           => $wallet,
            'profile'          => $profile,
            'vip_order'        => isset($tableFlags['lp_vip_order']),
            'vip_plan'         => isset($tableFlags['lp_vip_plan']),
            'vip_order_status' => $vipOrderMap['status'] ?? '',
            'vip_order_expire' => $vipOrderMap['expire_to'] ?? '',
        ];
    }

    /**
     * 候选列名映射：$candidates 形如 ['key' => ['col_a','col_b']]，返回 ['key' => '命中的真实列名']。
     *
     * @param array<int,string> $columns
     * @param array<string,array<int,string>> $candidates
     * @return array<string,string>
     */
    public static function mapColumns(array $columns, array $candidates): array
    {
        $available = [];
        foreach ($columns as $name) {
            $available[(string) $name] = true;
        }

        $map = [];
        foreach ($candidates as $key => $list) {
            $hit = self::pickFirst($available, $list);
            if ($hit !== '') {
                $map[(string) $key] = $hit;
            }
        }

        return $map;
    }

    /**
     * @param array<string,bool> $available
     * @param array<int,string> $candidates
     */
    public static function pickFirst(array $available, array $candidates): string
    {
        foreach ($candidates as $name) {
            if (isset($available[(string) $name])) {
                return (string) $name;
            }
        }

        return '';
    }

    /**
     * 生成 SELECT 字段、JOIN、代币/会员表达式与可排序列。纯函数，便于不连库自测。
     *
     * @return array<string,mixed>
     */
    public static function buildSelectPlan(array $schema): array
    {
        $map     = $schema['map'] ?? [];
        $wallet  = $schema['wallet'] ?? null;
        $profile = $schema['profile'] ?? null;
        $types   = $schema['types'] ?? [];

        $fields = [];
        $joins  = [];

        foreach ([
            'id', 'nickname', 'email', 'phone', 'user_no', 'status', 'pwa_installed_at', 'pwa_source',
            // 注册来源：渠道名称快照 + 原始 px / 渠道标签 / 推广域名
            'reg_channel_name', 'reg_link_name', 'reg_channel', 'reg_platform', 'reg_px', 'reg_domain',
        ] as $key) {
            if (isset($map[$key])) {
                $fields[] = '`u`.`' . $map[$key] . '` AS `' . $key . '`';
            }
        }
        if (isset($map['created_at'])) {
            $fields[] = '`u`.`' . $map['created_at'] . '` AS `created_at`';
        }

        // 最近登录：lp_user 自己有就用；没有退到 lp_user_profile。
        $lastLoginExpr = '';
        if (isset($map['last_login_at'])) {
            $lastLoginExpr = '`u`.`' . $map['last_login_at'] . '`';
        } elseif ($profile !== null) {
            $joins[]       = ['table' => '`' . $profile['table'] . '` `p`', 'on' => '`p`.`user_id` = `u`.`id`'];
            $lastLoginExpr = '`p`.`' . $profile['col'] . '`';
        }
        if ($lastLoginExpr !== '') {
            $fields[] = $lastLoginExpr . ' AS `last_login_at`';
        }

        // 代币余额：优先 lp_user 自己的余额列，没有才退到钱包表。
        if (isset($map['tokens'])) {
            $tokenExpr   = 'IFNULL(`u`.`' . $map['tokens'] . '`, 0)';
            $tokenSource = 'user';
        } elseif ($wallet !== null) {
            $joins[]     = ['table' => '`' . $wallet['table'] . '` `w`', 'on' => '`w`.`user_id` = `u`.`id`'];
            $tokenExpr   = 'IFNULL(`w`.`' . $wallet['col'] . '`, 0)';
            $tokenSource = 'wallet';
        } else {
            $tokenExpr   = '0';
            $tokenSource = 'none';
        }
        $fields[] = $tokenExpr . ' AS `token_balance`';

        // 会员：vip_expire_at（未过期） -> vip_level（>0） -> lp_vip_order（存在有效订单）。
        $vipExpr   = '0';
        $vipSource = 'none';

        if (isset($map['vip_expire_at'])) {
            $col      = $map['vip_expire_at'];
            $vipExpr  = 'CASE WHEN `u`.`' . $col . '` IS NOT NULL AND `u`.`' . $col . '` > NOW() THEN 1 ELSE 0 END';
            $vipSource = 'expire';
            $fields[] = '`u`.`' . $col . '` AS `vip_expire_at`';
        } elseif (isset($map['vip_level']) && self::isNumericType((string) ($types[$map['vip_level']] ?? ''))) {
            $col     = $map['vip_level'];
            $vipExpr = 'CASE WHEN `u`.`' . $col . '` > 0 THEN 1 ELSE 0 END';
            $vipSource = 'level';
            $fields[]  = '`u`.`' . $col . '` AS `vip_level`';
        } elseif (!empty($schema['vip_order'])) {
            $statusCol = (string) ($schema['vip_order_status'] ?? '');
            $expireCol = (string) ($schema['vip_order_expire'] ?? '');
            $cond      = '`vo`.`user_id` = `u`.`id`' . ($statusCol !== '' ? ' AND `vo`.`' . $statusCol . '` = 1' : '');

            $vipExpr   = 'EXISTS (SELECT 1 FROM `lp_vip_order` `vo` WHERE ' . $cond . ')';
            $vipSource = 'order';

            if ($expireCol !== '') {
                $fields[] = '(SELECT MAX(`vo2`.`' . $expireCol . '`) FROM `lp_vip_order` `vo2`'
                    . ' WHERE `vo2`.`user_id` = `u`.`id`'
                    . ($statusCol !== '' ? ' AND `vo2`.`' . $statusCol . '` = 1' : '')
                    . ') AS `vip_expire_at`';
            }
        }
        $fields[] = $vipExpr . ' AS `is_vip`';

        // 可排序列：只放真实存在的列/表达式，默认 id ↓（没有 id 就 created_at ↓）。
        $sortable    = [];
        $defaultSort = '';
        if (isset($map['id'])) {
            $sortable['id'] = '`u`.`' . $map['id'] . '`';
            $defaultSort    = 'id';
        }
        if (isset($map['created_at'])) {
            $sortable['created_at'] = '`u`.`' . $map['created_at'] . '`';
            if ($defaultSort === '') {
                $defaultSort = 'created_at';
            }
        }
        if ($lastLoginExpr !== '') {
            $sortable['last_login'] = $lastLoginExpr;
        }
        if ($tokenSource !== 'none') {
            $sortable['token'] = $tokenExpr;
        }
        if ($vipSource !== 'none') {
            $sortable['vip'] = $vipExpr;
        }

        return [
            'fields'          => $fields,
            'joins'           => $joins,
            'token_expr'      => $tokenExpr,
            'vip_expr'        => $vipExpr,
            'token_source'    => $tokenSource,
            'vip_source'      => $vipSource,
            'has_token'       => $tokenSource !== 'none',
            'has_vip'         => $vipSource !== 'none',
            'has_email'       => isset($map['email']),
            'has_phone'       => isset($map['phone']),
            'has_user_no'     => isset($map['user_no']),
            'has_created'     => isset($map['created_at']),
            'has_last_login'  => $lastLoginExpr !== '',
            'has_status'      => isset($map['status']),
            'has_pwa'         => isset($map['pwa_installed_at']),
            'has_channel'     => isset($map['reg_channel']) || isset($map['reg_channel_name'])
                || isset($map['reg_link_name']) || isset($map['reg_px']) || isset($map['reg_platform']),
            'sortable'        => $sortable,
            'default_sort'    => $defaultSort,
            'default_dir'     => 'desc',
        ];
    }

    /**
     * 表头定义（列随结构变化）。rowsHtml 也按它逐格渲染。
     *
     * @return array<int,array{key:string,label:string,class:string,sort?:string}>
     */
    public static function tableHead(array $plan): array
    {
        $head = [];
        if (isset($plan['sortable']['id'])) {
            $head[] = ['key' => 'id', 'label' => 'ID', 'class' => 'num col-id', 'sort' => 'id'];
        }
        $head[] = ['key' => 'nickname', 'label' => '昵称', 'class' => 'col-name'];
        $head[] = ['key' => 'account', 'label' => '账号', 'class' => 'col-account'];
        if (!empty($plan['has_token'])) {
            $head[] = ['key' => 'token', 'label' => '代币余额', 'class' => 'num col-token', 'sort' => 'token'];
        }
        if (!empty($plan['has_vip'])) {
            $head[] = ['key' => 'vip', 'label' => '会员', 'class' => 'col-vip', 'sort' => 'vip'];
        }
        if (!empty($plan['has_channel'])) {
            $head[] = ['key' => 'channel', 'label' => '注册渠道', 'class' => 'col-channel'];
        }
        if (!empty($plan['has_created'])) {
            $head[] = ['key' => 'created', 'label' => '注册时间', 'class' => 'col-time', 'sort' => 'created_at'];
        }
        if (!empty($plan['has_last_login'])) {
            $head[] = ['key' => 'last_login', 'label' => '最近登录', 'class' => 'col-time', 'sort' => 'last_login'];
        }
        if (!empty($plan['has_pwa'])) {
            $head[] = ['key' => 'pwa', 'label' => '桌面安装', 'class' => 'col-pwa'];
        }
        $head[] = ['key' => 'op', 'label' => '操作', 'class' => 'col-op'];

        return $head;
    }

    /**
     * 渲染表格行。列由 $plan 决定，缺列不会出现空 <td>。
     *
     * @param array<int,array<string,mixed>> $rows
     */
    public function rowsHtml(array $rows, array $plan): string
    {
        if ($rows === []) {
            return '';
        }

        $head = self::tableHead($plan);
        $html = '';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($head as $col) {
                $class = $col['class'];
                $html .= '<td class="' . $class . '">' . $this->cell($row, (string) $col['key'], $plan) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html;
    }

    private function cell(array $row, string $key, array $plan): string
    {
        switch ($key) {
            case 'id':
                return '<span class="mono">' . (int) ($row['id'] ?? 0) . '</span>';

            case 'nickname':
                $nick = (string) ($row['nickname'] ?? '');
                $name = $nick !== ''
                    ? '<span class="name" title="' . $this->e($nick) . '">' . $this->e($nick) . '</span>'
                    : '<span class="muted">—</span>';
                if (!empty($plan['has_status']) && array_key_exists('status', $row) && (int) $row['status'] !== 1) {
                    $name .= '<span class="tag off">停用</span>';
                }

                return $name;

            case 'account':
                $parts = [];
                $email = (string) ($row['email'] ?? '');
                $phone = (string) ($row['phone'] ?? '');
                if ($email !== '') {
                    $parts[] = '<span class="acc" title="' . $this->e($email) . '">' . $this->e($email) . '</span>';
                }
                if ($phone !== '') {
                    $parts[] = '<span class="acc mono" title="' . $this->e($phone) . '">' . $this->e($phone) . '</span>';
                }
                if ($parts === []) {
                    $userNo = (string) ($row['user_no'] ?? '');
                    if ($userNo !== '') {
                        return '<span class="mono muted" title="用户编号">#' . $this->e($userNo) . '</span>';
                    }

                    return '<span class="muted">—</span>';
                }

                return implode('', $parts);

            case 'token':
                return '<span class="mono">' . $this->e(self::formatAmount($row['token_balance'] ?? 0)) . '</span>';

            case 'vip':
                if (empty($plan['has_vip']) || empty($row['is_vip'])) {
                    return '<span class="muted">—</span>';
                }
                $out = '<span class="tag vip">会员</span>';
                if (!empty($row['vip_level'])) {
                    $out .= '<span class="vip-exp">Lv.' . $this->e((string) (int) $row['vip_level']) . '</span>';
                }
                $expire = $row['vip_expire_at'] ?? null;
                if ($expire !== null && $expire !== '') {
                    $out .= '<span class="vip-exp">至 ' . $this->e(self::formatTime($expire)) . '</span>';
                }

                return $out;

            case 'channel':
                return $this->channelCell($row, $plan);

            case 'created':
                return '<span class="muted">' . $this->e(self::formatTime($row['created_at'] ?? null)) . '</span>';

            case 'last_login':
                $value = $row['last_login_at'] ?? null;

                return $value === null
                    ? '<span class="muted">—</span>'
                    : '<span class="muted">' . $this->e(self::formatTime($value)) . '</span>';

            case 'pwa':
                if (empty($plan['has_pwa'])) {
                    return '<span class="muted">—</span>';
                }
                $at = (int) ($row['pwa_installed_at'] ?? 0);
                if ($at <= 0) {
                    return '<span class="muted">未安装</span>';
                }
                $src  = (string) ($row['pwa_source'] ?? '');
                $tip  = $src === 'installed' ? '浏览器 appinstalled 事件' : '从桌面图标独立窗口打开';
                return '<span class="tag pwa" title="' . $this->e($tip) . '">已安装</span>'
                    . '<span class="vip-exp">' . $this->e(self::formatTime($at)) . '</span>';

            case 'op':
                $id = (int) ($row['id'] ?? 0);

                // 跳「按这个 id 过滤」的列表当详情用；必须带上 _key，否则会被 FloatAuth 拦掉
                $href = $this->listUrl(['q' => $id, 'page' => null]);

                return '<a class="btn ghost sm" href="' . $this->e($href) . '">查看</a>';
        }

        return '';
    }

    /**
     * 列表计数（与列表共用同一套 where）。
     */
    private function countRows(array $schema, array $plan, string $q, string $tab)
    {
        return (int) $this->buildQuery($schema, $plan, $q, $tab)->count();
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function fetchRows(array $schema, array $plan, string $q, string $tab, string $sort, string $dir, int $page): array
    {
        $query = $this->buildQuery($schema, $plan, $q, $tab);

        if (!empty($plan['fields'])) {
            $query->field($plan['fields']);
        }
        if ($sort !== '' && isset($plan['sortable'][$sort])) {
            $query->orderRaw($plan['sortable'][$sort] . ' ' . ($dir === 'asc' ? 'ASC' : 'DESC'));
        }

        $rows = $query->page($page, self::PAGE_SIZE)->select();
        if (is_object($rows) && method_exists($rows, 'toArray')) {
            $rows = $rows->toArray();
        }

        return is_array($rows) ? $rows : [];
    }

    /**
     * 推广渠道名称映射（lp_promo_pixel）：reg_px 里既可能是渠道行 ID，也可能是像素串，两个键都建一份。
     *
     * @return array{id:array<string,string>,pid:array<string,string>}
     */
    private function pixelNameMap(): array
    {
        $map = ['id' => [], 'pid' => []];
        try {
            $rows = $this->db()->table('lp_promo_pixel')->field('id,name,pixel_id')->select();
            foreach ((is_object($rows) && method_exists($rows, 'toArray') ? $rows->toArray() : (array) $rows) as $r) {
                $name = trim((string) ($r['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $id = trim((string) ($r['id'] ?? ''));
                if ($id !== '') {
                    $map['id'][$id] = $name;
                }
                $pid = trim((string) ($r['pixel_id'] ?? ''));
                if ($pid !== '') {
                    $map['pid'][$pid] = $name;
                }
            }
        } catch (\Throwable $e) {
            // 没装推广像素表的站：忽略，列照常显示其它来源
        }

        return $map;
    }

    /**
     * 注册渠道单元格：渠道名称（注册时快照）→ 渠道配置当前名称 → 推广链接名 → 渠道标签 → 像素串。
     */
    private function channelCell(array $row, array $plan): string
    {
        $px     = trim((string) ($row['reg_px'] ?? ''));
        $snap   = trim((string) ($row['reg_channel_name'] ?? ''));
        $names  = $plan['pixel_names'] ?? ['id' => [], 'pid' => []];
        $pixName = $px !== '' ? ($names['id'][$px] ?? $names['pid'][$px] ?? '') : '';

        $name = $snap !== '' ? $snap : $pixName;
        if ($name === '') {
            $name = trim((string) ($row['reg_link_name'] ?? ''));
        }
        if ($name === '') {
            $name = trim((string) ($row['reg_channel'] ?? ''));
        }
        if ($name === '') {
            $name = trim((string) ($row['reg_platform'] ?? ''));
        }
        if ($name === '') {
            $name = $px;
        }
        if ($name === '') {
            return '<span class="muted">—</span>';
        }

        $html = '<span class="chan-name">' . $this->e($name) . '</span>';
        $domain = trim((string) ($row['reg_domain'] ?? ''));
        if ($domain !== '') {
            $html .= '<span class="chan-dom">' . $this->e($domain) . '</span>';
        }
        if ($px !== '' && $px !== $name && $pixName !== '' || ($px !== '' && $snap === '' && $pixName === '' && $px !== $name)) {
            $html .= '<span class="chan-px">px=' . $this->e($px) . '</span>';
        }

        return $html;
    }

    private function buildQuery(array $schema, array $plan, string $q, string $tab)
    {
        $query = $this->db()->table('lp_user')->alias('u');

        foreach ($plan['joins'] as $join) {
            $query->leftJoin($join['table'], $join['on']);
        }

        $map = $schema['map'];
        if (isset($map['is_deleted'])) {
            $query->where('u.' . $map['is_deleted'], 0);
        }

        if ($tab === 'vip' && !empty($plan['has_vip'])) {
            $query->whereRaw($plan['vip_expr'] . ' = 1');
        } elseif ($tab === 'token' && !empty($plan['has_token'])) {
            $query->whereRaw($plan['token_expr'] . ' > 0');
        }

        if ($q !== '') {
            $like = '%' . self::escapeLike($q) . '%';
            $ors  = [];
            $bind = [];
            if (ctype_digit($q) && isset($map['id'])) {
                $ors[]  = '`u`.`' . $map['id'] . '` = ?';
                $bind[] = (int) $q;
            }
            foreach (['nickname', 'email', 'phone', 'user_no'] as $key) {
                if (!isset($map[$key])) {
                    continue;
                }
                $ors[]  = '`u`.`' . $map[$key] . '` LIKE ?';
                $bind[] = $like;
            }
            if ($ors !== []) {
                $query->whereRaw('(' . implode(' OR ', $ors) . ')', $bind);
            }
        }

        return $query;
    }

    /**
     * 顶部 4 个统计卡。每个统计都基于同一套「真实列 + 降级」规则。
     *
     * @return array{total:int,today:int,token:int,vip:int,today_ok:bool}
     */
    private function fetchStats(array $schema, array $plan): array
    {
        $db  = $this->db();
        $map = $schema['map'];

        $soft = static function (string $alias = '') use ($map): string {
            if (!isset($map['is_deleted'])) {
                return '';
            }
            $col = $alias !== ''
                ? '`' . $alias . '`.`' . $map['is_deleted'] . '`'
                : '`' . $map['is_deleted'] . '`';

            return ' AND ' . $col . ' = 0';
        };

        $stats = ['total' => 0, 'today' => 0, 'token' => 0, 'vip' => 0, 'today_ok' => isset($map['created_at'])];

        $rows           = $db->query('SELECT COUNT(*) AS `c` FROM `lp_user` WHERE 1 = 1' . $soft());
        $stats['total'] = (int) ($rows[0]['c'] ?? 0);

        if (isset($map['created_at'])) {
            $col  = $map['created_at'];
            $type = (string) ($schema['types'][$col] ?? '');
            if (self::isIntegerType($type)) {
                $sql  = 'SELECT COUNT(*) AS `c` FROM `lp_user` WHERE `' . $col . '` >= UNIX_TIMESTAMP(CURDATE())' . $soft();
                $rows = $db->query($sql);
            } else {
                $sql  = 'SELECT COUNT(*) AS `c` FROM `lp_user` WHERE `' . $col . '` >= ?' . $soft();
                $rows = $db->query($sql, [date('Y-m-d 00:00:00')]);
            }
            $stats['today'] = (int) ($rows[0]['c'] ?? 0);
        }

        if (($plan['token_source'] ?? 'none') === 'user') {
            $sql  = 'SELECT COUNT(*) AS `c` FROM `lp_user` WHERE `' . $map['tokens'] . '` > 0' . $soft();
            $rows = $db->query($sql);
            $stats['token'] = (int) ($rows[0]['c'] ?? 0);
        } elseif (($plan['token_source'] ?? 'none') === 'wallet' && $schema['wallet'] !== null) {
            $wallet = $schema['wallet'];
            $sql    = 'SELECT COUNT(*) AS `c` FROM `' . $wallet['table'] . '` `w`'
                . ' INNER JOIN `lp_user` `u` ON `u`.`id` = `w`.`user_id`'
                . ' WHERE `w`.`' . $wallet['col'] . '` > 0' . $soft('u');
            $rows   = $db->query($sql);
            $stats['token'] = (int) ($rows[0]['c'] ?? 0);
        }

        $statusCol = (string) ($schema['vip_order_status'] ?? '');
        if (!empty($schema['vip_order'])) {
            $sql = 'SELECT COUNT(DISTINCT `vo`.`user_id`) AS `c` FROM `lp_vip_order` `vo`'
                . ' INNER JOIN `lp_user` `u` ON `u`.`id` = `vo`.`user_id`'
                . ' WHERE 1 = 1'
                . ($statusCol !== '' ? ' AND `vo`.`' . $statusCol . '` = 1' : '')
                . $soft('u');
            $rows = $db->query($sql);
            $stats['vip'] = (int) ($rows[0]['c'] ?? 0);
        } elseif (($plan['vip_source'] ?? 'none') !== 'none') {
            $sql  = 'SELECT COUNT(*) AS `c` FROM `lp_user` WHERE (' . $plan['vip_expr'] . ') = 1' . $soft();
            $rows = $db->query($sql);
            $stats['vip'] = (int) ($rows[0]['c'] ?? 0);
        }

        return $stats;
    }

    /**
     * 结构降级时给运营的提示，避免「看不到列」被误当成「没有数据」。
     *
     * @param array<string,mixed> $schema
     * @param array<string,mixed> $plan
     * @param array<string,string> $sortable
     * @return array<int,string>
     */
    private function buildNotes(array $schema, array $plan, string $tabIn, string $tab, string $q, array $sortable): array
    {
        $notes = [];

        if ($tabIn !== $tab) {
            $notes[] = $tabIn === 'vip'
                ? '当前库没有可用的会员字段或会员订单表，已回退到「全部用户」。'
                : '当前库没有可用的代币余额字段，已回退到「全部用户」。';
        }
        if (empty($plan['has_token'])) {
            $notes[] = 'lp_user 与关联表都找不到余额列，代币余额列已隐藏。';
        }
        if (empty($plan['has_vip'])) {
            $notes[] = 'lp_user 没有 vip_level / vip_expire_at，也没有 lp_vip_order 表，会员列已隐藏。';
        }
        if (empty($plan['has_created'])) {
            $notes[] = '未找到注册时间列，「今日新增」显示 0。';
        }
        if (empty($plan['has_last_login'])) {
            $notes[] = '未找到最近登录列（lp_user / lp_user_profile），该列已隐藏。';
        }
        if (empty($plan['has_pwa'])) {
            $notes[] = 'lp_user 没有 pwa_installed_at 列，「桌面安装」列已隐藏（先执行升级 SQL）。';
        }
        if ($q !== '' && $sortable === []) {
            $notes[] = '该表没有可用排序列，已按数据库默认顺序输出。';
        }
        if ($q !== '' && !isset($schema['map']['nickname']) && !isset($schema['map']['email'])) {
            $notes[] = '该表没有昵称/邮箱列，搜索只按 id 命中。';
        }

        return $notes;
    }

    public static function normalizeTab(string $tab): string
    {
        return in_array($tab, ['all', 'vip', 'token'], true) ? $tab : 'all';
    }

    /** LIKE 通配符转义（配合 LIKE ? 使用，MySQL 默认以反斜杠为转义符） */
    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    /** 金额/代币：保留 2 位小数，千分位 */
    public static function formatAmount(mixed $value): string
    {
        return number_format((float) $value, 2, '.', ',');
    }

    /** 时间：统一 Y-m-d H:i；支持 datetime 字符串与 unix 时间戳；空值给 — */
    public static function formatTime(mixed $value): string
    {
        if ($value === null || $value === '' || $value === false) {
            return '—';
        }
        if (is_numeric($value)) {
            $ts = (int) $value;

            return $ts > 0 ? date('Y-m-d H:i', $ts) : '—';
        }

        $ts = strtotime((string) $value);
        if ($ts === false || $ts <= 0) {
            return '—';
        }

        return date('Y-m-d H:i', $ts);
    }

    private static function isIntegerType(string $type): bool
    {
        return (bool) preg_match('/^(tiny|small|medium|big)?int(eger)?\b/', strtolower($type));
    }

    private static function isNumericType(string $type): bool
    {
        $type = strtolower($type);
        if ($type === '') {
            return true; // 结构未知时按数值列处理，与线上 vip_level 一致
        }

        return (bool) preg_match('/^(tiny|small|medium|big)?int|^decimal|^numeric|^float|^double|^bit/', $type);
    }

    private static function tokenSourceLabel(string $source): string
    {
        return match ($source) {
            'user'   => 'lp_user 余额列',
            'wallet' => 'lp_wallet_account.diamond_balance',
            default  => '无可用余额字段',
        };
    }

    private static function vipSourceLabel(string $source): string
    {
        return match ($source) {
            'expire' => 'vip_expire_at 未过期',
            'level'  => 'vip_level > 0',
            'order'  => 'lp_vip_order 有效订单',
            default  => '无可用会员字段',
        };
    }

    private function sortUrl(string $sortKey, string $currentSort, string $currentDir): string
    {
        $dir = ($currentSort === $sortKey && $currentDir === 'asc') ? 'desc' : 'asc';

        return $this->listUrl(['sort' => $sortKey, 'dir' => $dir, 'page' => null]);
    }

    /**
     * 列表页 URL：保留 q/tab/sort/dir/page 与 FloatAuth 的 _key；
     * $extra 传 null 表示显式清掉该参数（重置、翻页越界时用得上）。
     */
    private function listUrl(array $extra = []): string
    {
        $params = [];
        foreach (['q', 'tab', 'sort', 'dir', 'page'] as $name) {
            $value = (string) $this->request->param($name, '');
            if ($value === '' || $value === '1') {
                continue;
            }
            if ($name === 'tab' && $value === 'all') {
                continue;
            }
            if ($name === 'dir' && $value === 'desc') {
                continue;
            }
            $params[$name] = $value;
        }

        foreach ($extra as $name => $value) {
            if ($value === null || $value === '') {
                unset($params[$name]);
                continue;
            }
            $params[$name] = (string) $value;
        }

        $key = (string) $this->request->param('_key', '');
        if ($key !== '') {
            $params['_key'] = $key;
        }

        $query = http_build_query($params);

        return '/admin/live.UserList/index' . ($query !== '' ? '?' . $query : '');
    }

    private function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
