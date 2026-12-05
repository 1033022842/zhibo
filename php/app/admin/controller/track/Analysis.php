<?php

declare(strict_types=1);

namespace app\admin\controller\track;

use Throwable;
use think\facade\Db;
use app\common\controller\Backend;

/**
 * 行为分析报表（埋点：lp_track_event + 登录日志：lp_user_login_log）
 *
 * 单页多 Tab，action 与前端 Tab 一一对应：
 * - overview 总览漏斗（PV/UV/注册/登录 + 按日趋势）
 * - page     页面分析（PV/UV/停留/退出率）
 * - feature  功能使用（事件次数/触达访客/触达用户）
 * - login    登录分析（次数分布/多次登录用户/登录明细）
 * - detail   行为明细（按 vid/用户还原访问路径）
 *
 * 渠道/域名归因：lp_track_event 本身不存渠道，按 sid 关联 lp_promo_visit（uk_sid）。
 */
final class Analysis extends Backend
{
    protected string $connection = 'live_mysql';

    /** 时间范围上限（天），防止全表扫描 */
    private const MAX_RANGE_DAYS = 92;

    public function initialize(): void
    {
        parent::initialize();
    }

    /* ============================================================
     * 总览漏斗
     * ============================================================ */
    public function overview(): void
    {
        [$start, $end] = $this->range();
        [$w, $b] = $this->trackWhere();

        // ---- 浏览卡片（lp_track_event 的 pageview 行） ----
        $pvRow = Db::connect($this->connection)->query(
            "SELECT COUNT(*) AS pv, COUNT(DISTINCT vid) AS uv, COUNT(DISTINCT sid) AS sessions,"
            . " IFNULL(AVG(NULLIF(duration, 0)), 0) AS avg_duration"
            . " FROM lp_track_event WHERE {$w} AND event = 'pageview'",
            $b
        )[0] ?? [];

        // ---- 注册（lp_user 按创建时间；域名筛选时用 reg_domain；缺列的旧库降级为 0） ----
        $regWhere  = 'created_at BETWEEN ? AND ?';
        $regBind   = [$start . ' 00:00:00', $end . ' 23:59:59'];
        $domain    = $this->filterParam('domain');
        if ($domain !== '') {
            $regWhere .= ' AND reg_domain = ?';
            $regBind[] = $domain;
        }
        try {
            $registers = (int) (Db::connect($this->connection)->query(
                "SELECT COUNT(*) AS c FROM lp_user WHERE {$regWhere}",
                $regBind
            )[0]['c'] ?? 0);
        } catch (Throwable $e) {
            $registers = 0;
        }

        // ---- 登录（lp_user_login_log；域名/渠道筛选走 sid 关联 lp_promo_visit） ----
        [$lw, $lb]     = $this->loginWhere(true);
        $loginRow = Db::connect($this->connection)->query(
            "SELECT COUNT(*) AS login_count,"
            . " COUNT(DISTINCT CASE WHEN user_id > 0 THEN user_id END) AS login_users"
            . " FROM lp_user_login_log l WHERE {$lw}",
            $lb
        )[0] ?? [];
        $loginUsers = (int) ($loginRow['login_users'] ?? 0);
        $multiUsers = 0;
        if ($loginUsers > 0) {
            $sub        = $this->loginUserCountSub(true);
            $multiUsers = (int) (Db::connect($this->connection)->query(
                "SELECT COUNT(*) AS c FROM ({$sub}) t WHERE t.c >= 2",
                $lb
            )[0]['c'] ?? 0);
        }

        $uv = (int) ($pvRow['uv'] ?? 0);

        // ---- 按日趋势：pv/uv + 注册 + 登录 ----
        $trend = [];
        for ($t = strtotime($start); $t <= strtotime($end); $t += 86400) {
            $d           = date('Y-m-d', $t);
            $trend[$d]   = ['date' => $d, 'pv' => 0, 'uv' => 0, 'register' => 0, 'login' => 0];
        }
        $rows = Db::connect($this->connection)->query(
            "SELECT DATE(created_at) AS d, COUNT(*) AS pv, COUNT(DISTINCT vid) AS uv"
            . " FROM lp_track_event WHERE {$w} AND event = 'pageview' GROUP BY DATE(created_at)",
            $b
        );
        foreach ($rows as $r) {
            $d = (string) $r['d'];
            if (isset($trend[$d])) {
                $trend[$d]['pv'] = (int) $r['pv'];
                $trend[$d]['uv'] = (int) $r['uv'];
            }
        }
        try {
            $rows = Db::connect($this->connection)->query(
                "SELECT DATE(created_at) AS d, COUNT(*) AS c FROM lp_user WHERE {$regWhere} GROUP BY DATE(created_at)",
                $regBind
            );
        } catch (Throwable $e) {
            $rows = [];
        }
        foreach ($rows as $r) {
            $d = (string) $r['d'];
            if (isset($trend[$d])) {
                $trend[$d]['register'] = (int) $r['c'];
            }
        }
        $rows = Db::connect($this->connection)->query(
            "SELECT DATE(l.created_at) AS d,"
            . " COUNT(DISTINCT CASE WHEN l.success = 1 THEN l.user_id END) AS c"
            . " FROM lp_user_login_log l WHERE {$lw} GROUP BY DATE(l.created_at)",
            $lb
        );
        foreach ($rows as $r) {
            $d = (string) $r['d'];
            if (isset($trend[$d])) {
                $trend[$d]['login'] = (int) $r['c'];
            }
        }

        // ---- 筛选下拉选项：域名 / 渠道 ----
        [$domains, $channels] = $this->filterOptions();

        $this->success('', [
            'cards' => [
                'pv'            => (int) ($pvRow['pv'] ?? 0),
                'uv'            => $uv,
                'sessions'      => (int) ($pvRow['sessions'] ?? 0),
                'avg_duration'  => round((float) ($pvRow['avg_duration'] ?? 0), 1),
                'registers'     => $registers,
                'register_rate' => $uv > 0 ? round($registers / $uv * 100, 2) : 0,
                'login_count'   => (int) ($loginRow['login_count'] ?? 0),
                'login_users'   => $loginUsers,
                'multi_users'   => $multiUsers,
                'multi_rate'    => $loginUsers > 0 ? round($multiUsers / $loginUsers * 100, 2) : 0,
            ],
            'trend'   => array_values($trend),
            'options' => ['domains' => $domains, 'channels' => $channels],
            'range'   => ['start' => $start, 'end' => $end],
        ]);
    }

    /* ============================================================
     * 页面分析：PV / UV / 平均停留 / 退出率
     * 退出 = 该页是会话内最后一次页面浏览
     * ============================================================ */
    public function page(): void
    {
        [$start, $end] = $this->range();
        [$w, $b] = $this->trackWhere();

        $keyword = trim((string) $this->request->get('keyword', ''));
        $kwSql   = '';
        $kwBind  = [];
        if ($keyword !== '') {
            $kwSql  = ' AND page LIKE ?';
            $kwBind = ['%' . $keyword . '%'];
        }

        $main = "SELECT page, COUNT(*) AS pv, COUNT(DISTINCT vid) AS uv,"
            . " IFNULL(AVG(NULLIF(duration, 0)), 0) AS avg_duration"
            . " FROM lp_track_event WHERE {$w} AND event = 'pageview' {$kwSql} GROUP BY page";
        $exit = "SELECT t.page, COUNT(*) AS exits FROM lp_track_event t"
            . " JOIN (SELECT sid, MAX(id) AS mid FROM lp_track_event WHERE {$w} AND event = 'pageview' GROUP BY sid) m ON m.mid = t.id"
            . ' GROUP BY t.page';
        $combined = "SELECT g.page, g.pv, g.uv, g.avg_duration, IFNULL(e.exits, 0) AS exits"
            . " FROM ({$main}) g LEFT JOIN ({$exit}) e ON e.page = g.page";
        $binds = array_merge($b, $kwBind, $b);

        $total = (int) (Db::connect($this->connection)->query(
            "SELECT COUNT(*) AS c FROM ({$combined}) x",
            $binds
        )[0]['c'] ?? 0);

        // 排序白名单（外层查询别名是 x，列名不能带内层前缀）
        $sort  = (string) $this->request->get('sort', 'pv');
        $order = match ($sort) {
            'duration' => 'avg_duration DESC',
            'exit'     => 'exits DESC',
            default    => 'pv DESC',
        };

        [$page, $limit] = $this->pager();
        $offset = ($page - 1) * $limit;
        $rows = Db::connect($this->connection)->query(
            "SELECT * FROM ({$combined}) x ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}",
            $binds
        );
        foreach ($rows as &$r) {
            $r['pv']          = (int) $r['pv'];
            $r['uv']          = (int) $r['uv'];
            $r['avg_duration'] = round((float) $r['avg_duration'], 1);
            $r['exits']       = (int) $r['exits'];
            $r['exit_rate']   = $r['pv'] > 0 ? round($r['exits'] / $r['pv'] * 100, 2) : 0;
        }
        unset($r);

        $this->success('', ['list' => $rows, 'total' => $total]);
    }

    /* ============================================================
     * 功能使用：事件次数 / 触达访客 / 触达用户
     * ============================================================ */
    public function feature(): void
    {
        [$w, $b] = $this->trackWhere();

        $keyword = trim((string) $this->request->get('keyword', ''));
        $kwSql   = '';
        $kwBind  = [];
        if ($keyword !== '') {
            $kwSql  = ' AND event LIKE ?';
            $kwBind = ['%' . $keyword . '%'];
        }

        $rows = Db::connect($this->connection)->query(
            'SELECT event, COUNT(*) AS cnt, COUNT(DISTINCT vid) AS visitors,'
            . ' COUNT(DISTINCT CASE WHEN user_id > 0 THEN user_id END) AS users,'
            . ' MAX(created_at) AS last_at'
            . " FROM lp_track_event WHERE {$w} AND event <> 'pageview' {$kwSql}"
            . ' GROUP BY event ORDER BY cnt DESC LIMIT 200',
            array_merge($b, $kwBind)
        );

        $this->success('', ['list' => $rows, 'total' => count($rows)]);
    }

    /* ============================================================
     * 登录分析：次数分布 / 多次登录用户 / 登录明细
     * ============================================================ */
    public function login(): void
    {
        [$start, $end] = $this->range();
        [$lw, $lb] = $this->loginWhere(true);
        $sub = $this->loginUserCountSub(true);

        // ---- 登录次数分布（按用户） ----
        $buckets  = ['1次' => 0, '2-3次' => 0, '4-10次' => 0, '10次以上' => 0];
        $cntRows  = Db::connect($this->connection)->query(
            "SELECT t.c FROM ({$sub}) t",
            $lb
        );
        foreach ($cntRows as $r) {
            $c = (int) $r['c'];
            if ($c <= 1) {
                $buckets['1次']++;
            } elseif ($c <= 3) {
                $buckets['2-3次']++;
            } elseif ($c <= 10) {
                $buckets['4-10次']++;
            } else {
                $buckets['10次以上']++;
            }
        }

        // ---- 多次登录用户列表 ----
        [$_, $limit]  = $this->pager();
        $multiPage  = max(1, (int) $this->request->get('multi_page/d', 1));
        $multiTotal = (int) (Db::connect($this->connection)->query(
            "SELECT COUNT(*) AS c FROM ({$sub}) t WHERE t.c >= 2",
            $lb
        )[0]['c'] ?? 0);
        $multiList = Db::connect($this->connection)->query(
            'SELECT t.user_id, u.user_no, u.nickname, u.created_at AS reg_time,'
            . ' t.c AS login_count, t.last_at'
            . " FROM ({$sub}) t"
            . ' LEFT JOIN lp_user u ON u.id = t.user_id'
            . ' WHERE t.c >= 2 ORDER BY t.c DESC, t.last_at DESC'
            . " LIMIT {$limit} OFFSET " . (($multiPage - 1) * $limit),
            $lb
        );

        // ---- 登录明细（含失败；关键词：账号/IP/vid/用户名） ----
        [$dw, $db2]     = $this->loginDetailWhere();
        $detailPage  = max(1, (int) $this->request->get('detail_page/d', 1));
        $detailTotal = (int) (Db::connect($this->connection)->query(
            "SELECT COUNT(*) AS c FROM lp_user_login_log l LEFT JOIN lp_user u ON u.id = l.user_id WHERE {$dw}",
            $db2
        )[0]['c'] ?? 0);
        $detailList = Db::connect($this->connection)->query(
            'SELECT l.id, l.user_id, u.user_no, u.nickname, l.account, l.success, l.is_register,'
            . ' l.fail_reason, l.vid, l.sid, l.ip, l.ua, l.created_at'
            . ' FROM lp_user_login_log l LEFT JOIN lp_user u ON u.id = l.user_id'
            . " WHERE {$dw} ORDER BY l.id DESC"
            . " LIMIT {$limit} OFFSET " . (($detailPage - 1) * $limit),
            $db2
        );

        $this->success('', [
            'distribution' => $buckets,
            'range'        => ['start' => $start, 'end' => $end],
            'multi'        => ['list' => $multiList, 'total' => $multiTotal, 'page' => $multiPage, 'limit' => $limit],
            'detail'       => ['list' => $detailList, 'total' => $detailTotal, 'page' => $detailPage, 'limit' => $limit],
        ]);
    }

    /* ============================================================
     * 行为明细：按 vid / user_no / 用户ID 还原访问路径
     * ============================================================ */
    public function detail(): void
    {
        $keyword = trim((string) $this->request->get('keyword', ''));
        if ($keyword === '') {
            $this->success('', ['mode' => '', 'sessions' => [], 'timeline' => []]);
            return;
        }

        $vids  = [];
        $user  = null;
        $mode  = 'vid';
        $kwInt = (int) $keyword;
        try {
            if (str_starts_with($keyword, 'v_') || str_starts_with($keyword, 's_')) {
                $vids[] = $keyword;
            } elseif ($kwInt > 0 || str_starts_with($keyword, 'U')) {
                // 用户编号（U 开头）或数字ID
                $user = Db::connect($this->connection)->table('lp_user')
                    ->field(['id', 'user_no', 'nickname'])
                    ->where('user_no', $keyword)
                    ->find();
                if (!$user && $kwInt > 0) {
                    $user = Db::connect($this->connection)->table('lp_user')
                        ->field(['id', 'user_no', 'nickname'])
                        ->where('id', $kwInt)
                        ->find();
                }
                if ($user) {
                    $mode  = 'user';
                    $uid   = (int) $user['id'];
                    $vids  = array_column(Db::connect($this->connection)->query(
                        'SELECT DISTINCT vid FROM lp_track_event WHERE user_id = ? AND vid <> \'\' LIMIT 20',
                        [$uid]
                    ), 'vid');
                    $vids  = array_merge($vids, array_column(Db::connect($this->connection)->query(
                        'SELECT DISTINCT vid FROM lp_user_login_log WHERE user_id = ? AND vid <> \'\' LIMIT 20',
                        [$uid]
                    ), 'vid'));
                    $vids  = array_values(array_unique(array_filter($vids)));
                }
            } else {
                $vids[] = $keyword;
            }
        } catch (Throwable $e) {
            $user = null;
        }

        if ($vids === []) {
            $this->success('', ['mode' => $mode, 'user' => null, 'sessions' => [], 'timeline' => [], 'logins' => []]);
            return;
        }

        // ---- 会话列表（最近 20 个） ----
        [$w, $b] = $this->trackWhere();
        $vidIn     = implode(',', array_fill(0, count($vids), '?'));
        $sessions  = Db::connect($this->connection)->query(
            "SELECT sid, MIN(created_at) AS started_at, MAX(created_at) AS ended_at,"
            . " COUNT(*) AS events, SUM(event = 'pageview') AS pv,"
            . ' SUM(event <> \'pageview\') AS acts, IFNULL(SUM(duration), 0) AS stay'
            . " FROM lp_track_event WHERE {$w} AND (vid IN ({$vidIn})"
            . ($mode === 'user' && $user ? ' OR user_id = ?' : '') . ')'
            . ' GROUP BY sid ORDER BY started_at DESC LIMIT 20',
            array_merge($b, $vids, ($mode === 'user' && $user) ? [(int) $user['id']] : [])
        );

        // ---- 时间线（默认最新会话；可传 sid 查看） ----
        $sid      = trim((string) $this->request->get('sid', ''));
        $timeline = [];
        if ($sid === '' && $sessions !== []) {
            $sid = (string) ($sessions[0]['sid'] ?? '');
        }
        if ($sid !== '') {
            $timeline = Db::connect($this->connection)->query(
                'SELECT event, page, title, duration, user_id, props, created_at'
                . ' FROM lp_track_event WHERE sid = ? ORDER BY id ASC LIMIT 500',
                [$sid]
            );
        }

        // ---- 该用户最近登录记录（用户模式） ----
        $logins = [];
        if ($mode === 'user' && $user) {
            $logins = Db::connect($this->connection)->query(
                'SELECT account, success, is_register, fail_reason, ip, created_at'
                . ' FROM lp_user_login_log WHERE user_id = ? ORDER BY id DESC LIMIT 20',
                [(int) $user['id']]
            );
        }

        $this->success('', [
            'mode'     => $mode,
            'user'     => $user,
            'vids'     => $vids,
            'sessions' => $sessions,
            'sid'      => $sid,
            'timeline' => $timeline,
            'logins'   => $logins,
        ]);
    }

    /* ============================================================
     * 付费用户画像：谁付了钱、付了多少、钱花在哪
     * ============================================================ */
    public function paid(): void
    {
        [$start, $end] = $this->range();
        [$page, $limit] = $this->pager();
        $offset = ($page - 1) * $limit;

        $keyword = trim((string) $this->request->get('keyword', ''));
        $kwSql   = '';
        $kwBind  = [];
        if ($keyword !== '') {
            $kwSql  = ' AND (u.user_no LIKE ? OR u.nickname LIKE ? OR u.email LIKE ?)';
            $kw     = '%' . $keyword . '%';
            $kwBind = [$kw, $kw, $kw];
        }

        // ---- 汇总卡片 ----
        $sum = Db::connect($this->connection)->query(
            "SELECT COUNT(DISTINCT o.user_id) AS payers, IFNULL(SUM(o.pay_amount),0) AS revenue,"
            . " COUNT(*) AS orders, IFNULL(AVG(o.pay_amount),0) AS avg_order"
            . " FROM lp_recharge_order o WHERE o.status = 1"
            . " AND o.created_at BETWEEN ? AND ?",
            [$start . ' 00:00:00', $end . ' 23:59:59']
        )[0] ?? [];

        // ---- 消费去向（按 biz_type，只统计付过费的用户）----
        $spend = Db::connect($this->connection)->query(
            "SELECT l.biz_type, COUNT(*) AS cnt, IFNULL(SUM(l.amount),0) AS total,"
            . " COUNT(DISTINCT l.user_id) AS users"
            . " FROM lp_wallet_ledger l"
            . " WHERE l.direction = 2 AND l.user_id IN"
            . " (SELECT DISTINCT user_id FROM lp_recharge_order WHERE status = 1)"
            . " AND l.created_at BETWEEN ? AND ?"
            . " GROUP BY l.biz_type ORDER BY total DESC",
            [$start . ' 00:00:00', $end . ' 23:59:59']
        );

        // ---- 付费用户列表 ----
        $total = (int) (Db::connect($this->connection)->query(
            "SELECT COUNT(DISTINCT u.id) AS c FROM lp_user u"
            . " WHERE EXISTS (SELECT 1 FROM lp_recharge_order o WHERE o.user_id = u.id AND o.status = 1"
            . " AND o.created_at BETWEEN ? AND ?) {$kwSql}",
            array_merge([$start . ' 00:00:00', $end . ' 23:59:59'], $kwBind)
        )[0]['c'] ?? 0);

        $list = Db::connect($this->connection)->query(
            "SELECT u.id, u.user_no, u.nickname, u.email, u.reg_domain, u.reg_platform, u.created_at,"
            . " pay.paid, pay.orders, pay.first_paid, pay.last_paid,"
            . " IFNULL(acc.diamond_balance, 0) AS balance,"
            . " IFNULL(sp.spent, 0) AS spent,"
            . " (SELECT COUNT(*) FROM lp_user_login_log lg WHERE lg.user_id = u.id AND lg.success = 1) AS logins"
            . " FROM lp_user u"
            . " JOIN (SELECT user_id, SUM(pay_amount) AS paid, COUNT(*) AS orders,"
            . "              MIN(COALESCE(paid_at, created_at)) AS first_paid,"
            . "              MAX(COALESCE(paid_at, created_at)) AS last_paid"
            . "        FROM lp_recharge_order WHERE status = 1"
            . "        AND created_at BETWEEN ? AND ? GROUP BY user_id) pay ON pay.user_id = u.id"
            . " LEFT JOIN lp_wallet_account acc ON acc.user_id = u.id"
            . " LEFT JOIN (SELECT user_id, SUM(amount) AS spent FROM lp_wallet_ledger"
            . "            WHERE direction = 2 GROUP BY user_id) sp ON sp.user_id = u.id"
            . " WHERE 1=1 {$kwSql}"
            . " ORDER BY pay.paid DESC LIMIT {$limit} OFFSET {$offset}",
            array_merge([$start . ' 00:00:00', $end . ' 23:59:59'], $kwBind)
        );

        $this->success('', [
            'cards' => [
                'payers'    => (int) ($sum['payers'] ?? 0),
                'revenue'   => round((float) ($sum['revenue'] ?? 0), 2),
                'orders'    => (int) ($sum['orders'] ?? 0),
                'avg_order' => round((float) ($sum['avg_order'] ?? 0), 2),
            ],
            'spend'  => $spend,
            'list'   => $list,
            'total'  => $total,
            'range'  => ['start' => $start, 'end' => $end],
        ]);
    }

    /* ============================================================
     * 单用户流水明细：按用户查「充值 + 每一笔消费」
     * ?keyword=<user_no|用户ID|昵称>   或 ?user_id=<数字>
     * ============================================================ */
    public function wallet(): void
    {
        $keyword = trim((string) $this->request->get('keyword', ''));
        $userId  = (int) $this->request->get('user_id/d', 0);

        $user = null;
        if ($userId > 0) {
            $user = Db::connect($this->connection)->table('lp_user')
                ->field(['id', 'user_no', 'nickname', 'email', 'reg_domain', 'reg_platform', 'created_at'])
                ->where('id', $userId)->find();
        } elseif ($keyword !== '') {
            $user = Db::connect($this->connection)->table('lp_user')
                ->field(['id', 'user_no', 'nickname', 'email', 'reg_domain', 'reg_platform', 'created_at'])
                ->where('user_no', $keyword)->find();
            if (!$user) {
                $user = Db::connect($this->connection)->table('lp_user')
                    ->field(['id', 'user_no', 'nickname', 'email', 'reg_domain', 'reg_platform', 'created_at'])
                    ->where('nickname', $keyword)->find();
            }
            if (!$user && ctype_digit($keyword)) {
                $user = Db::connect($this->connection)->table('lp_user')
                    ->field(['id', 'user_no', 'nickname', 'email', 'reg_domain', 'reg_platform', 'created_at'])
                    ->where('id', (int) $keyword)->find();
            }
        }
        if (!$user) {
            $this->success('', ['user' => null, 'summary' => [], 'ledger' => [], 'orders' => []]);
            return;
        }
        $uid = (int) $user['id'];

        // 账户与汇总
        $acc = Db::connect($this->connection)->table('lp_wallet_account')
            ->where('user_id', $uid)->find() ?: [];
        $agg = Db::connect($this->connection)->query(
            "SELECT"
            . " IFNULL(SUM(CASE WHEN direction = 1 THEN amount ELSE 0 END), 0) AS total_in,"
            . " IFNULL(SUM(CASE WHEN direction = 2 THEN amount ELSE 0 END), 0) AS total_out,"
            . " COUNT(*) AS records"
            . " FROM lp_wallet_ledger WHERE user_id = ?",
            [$uid]
        )[0] ?? [];
        $paid = (float) (Db::connect($this->connection)->query(
            "SELECT IFNULL(SUM(pay_amount),0) AS p FROM lp_recharge_order WHERE user_id = ? AND status = 1",
            [$uid]
        )[0]['p'] ?? 0);

        // 按类型汇总消费（一眼看出钱花在哪）
        $byType = Db::connect($this->connection)->query(
            "SELECT biz_type, direction, COUNT(*) AS cnt, IFNULL(SUM(amount),0) AS total"
            . " FROM lp_wallet_ledger WHERE user_id = ?"
            . " GROUP BY biz_type, direction ORDER BY direction DESC, total DESC",
            [$uid]
        );

        // 完整流水（分页）
        [$page, $limit] = $this->pager();
        $offset = ($page - 1) * $limit;
        $ledger = Db::connect($this->connection)->table('lp_wallet_ledger')
            ->field(['id', 'biz_type', 'direction', 'amount', 'balance_before', 'balance_after', 'remark', 'created_at'])
            ->where('user_id', $uid)
            ->order('id', 'desc')
            ->limit($offset, $limit)
            ->select()->toArray();
        $ledgerTotal = (int) Db::connect($this->connection)->table('lp_wallet_ledger')
            ->where('user_id', $uid)->count();

        // 充值订单
        $orders = Db::connect($this->connection)->table('lp_recharge_order')
            ->field(['id', 'order_no', 'pay_amount', 'diamond_amount', 'pay_channel', 'biz_type',
                'status', 'created_at', 'paid_at'])
            ->where('user_id', $uid)
            ->order('id', 'desc')
            ->limit(50)
            ->select()->toArray();

        // 行为：最近登录
        $logins = Db::connect($this->connection)->table('lp_user_login_log')
            ->field(['account', 'success', 'ip', 'created_at'])
            ->where('user_id', $uid)
            ->order('id', 'desc')
            ->limit(20)
            ->select()->toArray();

        $this->success('', [
            'user'    => $user,
            'summary' => [
                'balance'   => round((float) ($acc['diamond_balance'] ?? 0), 2),
                'total_in'  => round((float) ($agg['total_in'] ?? 0), 2),
                'total_out' => round((float) ($agg['total_out'] ?? 0), 2),
                'paid'      => round($paid, 2),
                'records'   => (int) ($agg['records'] ?? 0),
            ],
            'by_type'    => $byType,
            'ledger'     => $ledger,
            'ledger_total' => $ledgerTotal,
            'orders'     => $orders,
            'logins'     => $logins,
            'page'       => $page,
            'limit'      => $limit,
        ]);
    }

    /* ============================================================
     * 流量来源：平台 / 推广链接 / 渠道 / 域名 / 来源站
     * ?dim=platform|link|channel|domain|referer
     *
     * 事件侧按 sid 关联 lp_promo_visit 取渠道/链接/平台；
     * 注册与付费按 lp_user 的 reg_* 归因列分组，两者按同一个 key 合并。
     * 来源站（referer）没有对应的归因列，只出点击与访客。
     * ============================================================ */
    public function traffic(): void
    {
        [$start, $end] = $this->range();
        $dim = (string) $this->request->get('dim', 'platform');
        if (!in_array($dim, ['platform', 'link', 'channel', 'domain', 'referer'], true)) {
            $dim = 'platform';
        }

        $db = Db::connect($this->connection);
        [$where, $bind] = $this->trackWhereAlias('e');

        $seen = [
            'platform' => 'v.platform',
            'link'     => 'v.link_name',
            'channel'  => 'v.channel',
            'domain'   => 'e.domain',
            'referer'  => 'e.referrer',
        ];
        $seenCol = $seen[$dim];

        // ---- 事件侧：点击 / 访客 ----
        $rows = $db->query(
            "SELECT IFNULL(NULLIF({$seenCol}, ''), '未识别') AS k,"
            . " COUNT(*) AS clicks, COUNT(DISTINCT e.vid) AS uv"
            . " FROM lp_track_event e"
            . " LEFT JOIN (SELECT sid, MAX(channel) AS channel, MAX(platform) AS platform,"
            . "                   MAX(link_name) AS link_name FROM lp_promo_visit GROUP BY sid) v"
            . "        ON v.sid = e.sid"
            . " WHERE {$where} GROUP BY k ORDER BY clicks DESC LIMIT 200",
            $bind
        );

        $map = [];
        foreach ($rows as $r) {
            $k = (string) $r['k'];
            if ($dim === 'referer') {
                $k = $this->refererHost($k);
            }
            if (!isset($map[$k])) {
                $map[$k] = ['key' => $k, 'uv' => 0, 'clicks' => 0,
                    'registers' => 0, 'payers' => 0, 'recharge' => 0, 'subs' => 0];
            }
            $map[$k]['uv']     += (int) $r['uv'];
            $map[$k]['clicks'] += (int) $r['clicks'];
        }

        // ---- 注册 / 付费 / 订阅：按归因列合并到同一个 key ----
        $attrCol = ['domain' => 'reg_domain', 'channel' => 'reg_channel',
            'link' => 'reg_link_name', 'platform' => 'reg_platform'][$dim] ?? '';
        if ($attrCol !== '') {
            $range = [$start . ' 00:00:00', $end . ' 23:59:59'];
            try {
                foreach ($db->query(
                    "SELECT IFNULL(NULLIF({$attrCol}, ''), '未识别') AS k, COUNT(*) AS c,"
                    . " SUM(CASE WHEN {$attrCol} = '' OR {$attrCol} IS NULL THEN 1 ELSE 0 END) AS blank"
                    . " FROM lp_user WHERE created_at BETWEEN ? AND ? GROUP BY k",
                    $range
                ) as $r) {
                    $k = (string) $r['k'];
                    $map[$k] ??= ['key' => $k, 'uv' => 0, 'clicks' => 0,
                        'registers' => 0, 'payers' => 0, 'recharge' => 0, 'subs' => 0];
                    $map[$k]['registers'] += (int) $r['c'];
                }
            } catch (Throwable $e) {
                // 旧库没有归因列
            }
            try {
                foreach ($db->query(
                    "SELECT IFNULL(NULLIF(u.{$attrCol}, ''), '未识别') AS k,"
                    . " COUNT(DISTINCT o.user_id) AS payers, IFNULL(SUM(o.pay_amount), 0) AS rev"
                    . " FROM lp_recharge_order o JOIN lp_user u ON u.id = o.user_id"
                    . " WHERE o.status = 1 AND o.created_at BETWEEN ? AND ? GROUP BY k",
                    $range
                ) as $r) {
                    $k = (string) $r['k'];
                    $map[$k] ??= ['key' => $k, 'uv' => 0, 'clicks' => 0,
                        'registers' => 0, 'payers' => 0, 'recharge' => 0, 'subs' => 0];
                    $map[$k]['payers']   += (int) $r['payers'];
                    $map[$k]['recharge'] += (float) $r['rev'];
                }
            } catch (Throwable $e) {
                // 订单表缺失
            }
            try {
                foreach ($db->query(
                    "SELECT IFNULL(NULLIF(u.{$attrCol}, ''), '未识别') AS k, COUNT(*) AS c"
                    . " FROM lp_vip_order v JOIN lp_user u ON u.id = v.user_id"
                    . " WHERE v.status = 1 AND v.created_at BETWEEN ? AND ? GROUP BY k",
                    $range
                ) as $r) {
                    $k = (string) $r['k'];
                    $map[$k] ??= ['key' => $k, 'uv' => 0, 'clicks' => 0,
                        'registers' => 0, 'payers' => 0, 'recharge' => 0, 'subs' => 0];
                    $map[$k]['subs'] += (int) $r['c'];
                }
            } catch (Throwable $e) {
                // 订阅表缺失
            }
        }

        // ---- 总量（UV 不能横向相加，单独算一次）----
        $tot = $db->query(
            "SELECT COUNT(*) AS clicks, COUNT(DISTINCT e.vid) AS uv FROM lp_track_event e WHERE {$where}",
            $bind
        )[0] ?? [];
        $totReg = (int) ($db->query(
            "SELECT COUNT(*) AS c FROM lp_user WHERE created_at BETWEEN ? AND ?",
            [$start . ' 00:00:00', $end . ' 23:59:59']
        )[0]['c'] ?? 0);
        $totPay = $db->query(
            "SELECT COUNT(DISTINCT user_id) AS payers, IFNULL(SUM(pay_amount), 0) AS rev"
            . " FROM lp_recharge_order WHERE status = 1 AND created_at BETWEEN ? AND ?",
            [$start . ' 00:00:00', $end . ' 23:59:59']
        )[0] ?? [];

        $list = array_values($map);
        usort($list, static function (array $a, array $b): int {
            return [$b['clicks'], $b['registers']] <=> [$a['clicks'], $a['registers']];
        });
        foreach ($list as &$r) {
            $r['recharge']    = round((float) $r['recharge'], 2);
            $r['reg_rate']    = $r['uv'] > 0 ? round($r['registers'] / $r['uv'] * 100, 2) : 0;
            $r['pay_rate']    = $r['registers'] > 0 ? round($r['payers'] / $r['registers'] * 100, 2) : 0;
        }
        unset($r);

        $this->success('', [
            'dim'    => $dim,
            'rows'   => $list,
            'totals' => [
                'clicks'    => (int) ($tot['clicks'] ?? 0),
                'uv'        => (int) ($tot['uv'] ?? 0),
                'registers' => $totReg,
                'payers'    => (int) ($totPay['payers'] ?? 0),
                'recharge'  => round((float) ($totPay['rev'] ?? 0), 2),
            ],
            'range'  => ['start' => $start, 'end' => $end],
        ]);
    }

    /* ============================================================
     * 代理数据：按代理汇总注册 / 付费 / 订阅（原「代理数据」页）
     * 归因列：lp_user.reg_agent_id（注册时快照，代理改名不影响历史）
     * ============================================================ */
    public function agents(): void
    {
        [$start, $end] = $this->range();
        $range = [$start . ' 00:00:00', $end . ' 23:59:59'];
        $db    = Db::connect($this->connection);

        try {
            $agents = $db->query(
                "SELECT a.id, a.agent_no, a.name, a.status, a.parent_id, p.name AS parent_name"
                . " FROM lp_agent a LEFT JOIN lp_agent p ON p.id = a.parent_id ORDER BY a.id"
            );
        } catch (Throwable $e) {
            $agents = [];
        }

        $reg = [];
        try {
            foreach ($db->query(
                "SELECT IFNULL(reg_agent_id, 0) AS aid, COUNT(*) AS c FROM lp_user"
                . " WHERE created_at BETWEEN ? AND ? GROUP BY aid",
                $range
            ) as $r) {
                $reg[(int) $r['aid']] = (int) $r['c'];
            }
        } catch (Throwable $e) {
            // 旧库没有代理归因列
        }

        $pay = [];
        try {
            foreach ($db->query(
                "SELECT IFNULL(u.reg_agent_id, 0) AS aid, COUNT(DISTINCT o.user_id) AS payers,"
                . " IFNULL(SUM(o.pay_amount), 0) AS rev"
                . " FROM lp_recharge_order o JOIN lp_user u ON u.id = o.user_id"
                . " WHERE o.status = 1 AND o.created_at BETWEEN ? AND ? GROUP BY aid",
                $range
            ) as $r) {
                $pay[(int) $r['aid']] = ['payers' => (int) $r['payers'], 'rev' => (float) $r['rev']];
            }
        } catch (Throwable $e) {
            // 订单表缺失
        }

        $subs = [];
        try {
            foreach ($db->query(
                "SELECT IFNULL(u.reg_agent_id, 0) AS aid, COUNT(*) AS c"
                . " FROM lp_vip_order v JOIN lp_user u ON u.id = v.user_id"
                . " WHERE v.status = 1 AND v.created_at BETWEEN ? AND ? GROUP BY aid",
                $range
            ) as $r) {
                $subs[(int) $r['aid']] = (int) $r['c'];
            }
        } catch (Throwable $e) {
            // 订阅表缺失
        }

        $rows = [];
        foreach ($agents as $a) {
            $id = (int) $a['id'];
            $rows[] = [
                'id'          => $id,
                'agent_no'    => (string) $a['agent_no'],
                'name'        => (string) $a['name'],
                'parent_name' => (string) ($a['parent_name'] ?? ''),
                'status'      => (int) $a['status'],
                'registers'   => $reg[$id] ?? 0,
                'payers'      => $pay[$id]['payers'] ?? 0,
                'recharge'    => round((float) ($pay[$id]['rev'] ?? 0), 2),
                'subs'        => $subs[$id] ?? 0,
                'pay_rate'    => ($reg[$id] ?? 0) > 0
                    ? round((($pay[$id]['payers'] ?? 0) / $reg[$id]) * 100, 2) : 0,
            ];
        }

        // 未归因 / 直访
        $rows[] = [
            'id'          => 0,
            'agent_no'    => '',
            'name'        => '未归因 / 直访',
            'parent_name' => '',
            'status'      => 1,
            'registers'   => $reg[0] ?? 0,
            'payers'      => $pay[0]['payers'] ?? 0,
            'recharge'    => round((float) ($pay[0]['rev'] ?? 0), 2),
            'subs'        => $subs[0] ?? 0,
            'pay_rate'    => ($reg[0] ?? 0) > 0
                ? round((($pay[0]['payers'] ?? 0) / $reg[0]) * 100, 2) : 0,
        ];

        usort($rows, static function (array $a, array $b): int {
            return [$b['registers'], $b['recharge']] <=> [$a['registers'], $a['recharge']];
        });

        $sumReg = array_sum($reg);
        $sumPay = 0;
        $sumRev = 0.0;
        foreach ($pay as $p) {
            $sumPay += $p['payers'];
            $sumRev += $p['rev'];
        }

        $this->success('', [
            'rows'   => $rows,
            'totals' => [
                'agents'    => count($agents),
                'registers' => $sumReg,
                'payers'    => $sumPay,
                'recharge'  => round($sumRev, 2),
                'pay_rate'  => $sumReg > 0 ? round($sumPay / $sumReg * 100, 2) : 0,
            ],
            'range'  => ['start' => $start, 'end' => $end],
        ]);
    }

    /* ============================================================
     * 域名访问：按域名 PV / UV / IP + 按日趋势（原「域名访问统计」页）
     * 事件表与落地访问表都算，同域名相加
     * ============================================================ */
    public function visitDomain(): void
    {
        [$start, $end] = $this->range();
        $db = Db::connect($this->connection);
        [$where, $bind] = $this->trackWhereAlias('e');

        $rows = $db->query(
            "SELECT IFNULL(NULLIF(e.domain, ''), '未识别') AS k, COUNT(*) AS pv,"
            . " COUNT(DISTINCT e.vid) AS uv, COUNT(DISTINCT e.ip) AS ip"
            . " FROM lp_track_event e WHERE {$where} AND e.event = 'pageview'"
            . " GROUP BY k ORDER BY pv DESC LIMIT 100",
            $bind
        );

        $map = [];
        foreach ($rows as $r) {
            $k = (string) $r['k'];
            $map[$k] = ['key' => $k, 'pv' => (int) $r['pv'], 'uv' => (int) $r['uv'],
                'ip' => (int) $r['ip'], 'visit_pv' => 0];
        }

        // 落地访问表（老站没有这张表就跳过）
        try {
            $vWhere = 'created_at BETWEEN ? AND ?';
            $vBind  = [$start . ' 00:00:00', $end . ' 23:59:59'];
            $domain = $this->filterParam('domain');
            if ($domain !== '') {
                $vWhere .= ' AND domain = ?';
                $vBind[] = $domain;
            }
            foreach ($db->query(
                "SELECT IFNULL(NULLIF(domain, ''), '未识别') AS k, COUNT(*) AS pv,"
                . " COUNT(DISTINCT vid) AS uv, COUNT(DISTINCT ip) AS ip"
                . " FROM lp_promo_visit WHERE {$vWhere} GROUP BY k",
                $vBind
            ) as $r) {
                $k = (string) $r['k'];
                $map[$k] ??= ['key' => $k, 'pv' => 0, 'uv' => 0, 'ip' => 0, 'visit_pv' => 0];
                $map[$k]['pv']       += (int) $r['pv'];
                $map[$k]['uv']        = max($map[$k]['uv'], (int) $r['uv']);
                $map[$k]['ip']        = max($map[$k]['ip'], (int) $r['ip']);
                $map[$k]['visit_pv'] += (int) $r['pv'];
            }
        } catch (Throwable $e) {
            // 访问表缺失
        }

        $list = array_values($map);
        usort($list, static fn (array $a, array $b): int => $b['pv'] <=> $a['pv']);

        // ---- 按日趋势 ----
        $trend = [];
        for ($t = strtotime($start); $t <= strtotime($end); $t += 86400) {
            $d         = date('Y-m-d', $t);
            $trend[$d] = ['date' => $d, 'pv' => 0, 'uv' => 0];
        }
        foreach ($db->query(
            "SELECT DATE(e.created_at) AS d, COUNT(*) AS pv, COUNT(DISTINCT e.vid) AS uv"
            . " FROM lp_track_event e WHERE {$where} AND e.event = 'pageview'"
            . " GROUP BY DATE(e.created_at)",
            $bind
        ) as $r) {
            $d = (string) $r['d'];
            if (isset($trend[$d])) {
                $trend[$d]['pv'] = (int) $r['pv'];
                $trend[$d]['uv'] = (int) $r['uv'];
            }
        }

        $pv = 0;
        foreach ($list as $r) {
            $pv += $r['pv'];
        }

        $this->success('', [
            'rows'   => $list,
            'trend'  => array_values($trend),
            'totals' => [
                'domains' => count($list),
                'pv'      => $pv,
                'uv'      => (int) ($this->request->get('uv', 0)),
            ],
            'range'  => ['start' => $start, 'end' => $end],
        ]);
    }

    /* ============================================================
     * 流量来源构成：参考 SimilarWeb 的来源占比柱状图
     * 归属（代理推广 / 自有团队）× 来源（直接 / 外链 / 搜索 / 社交 …）
     * 会话口径：每个 sid 取第一条事件的 referer 作为这次访问的来源
     * ============================================================ */
    public function sourceMix(): void
    {
        [$start, $end] = $this->range();
        $db = Db::connect($this->connection);

        // ---- 每个会话的首个事件 ----
        [$w2, $b2] = $this->trackWhereAlias('e2');
        [$w1, $b1] = $this->trackWhereAlias('e');
        $rows = $db->query(
            "SELECT e.sid, e.vid, e.user_id, e.referrer, e.props"
            . " FROM lp_track_event e"
            . " JOIN (SELECT sid, MIN(created_at) AS t FROM lp_track_event e2"
            . "        WHERE {$w2} GROUP BY sid) f ON f.sid = e.sid AND f.t = e.created_at"
            . " WHERE {$w1}",
            array_merge($b2, $b1)
        );

        // ---- 代理相关会话：有渠道/链接/像素上报，或落在代理归因用户身上 ----
        $agentSid = [];
        $visitRef = [];
        try {
            foreach ($db->query(
                "SELECT sid, MAX(referer) AS referer,"
                . " MAX(channel) AS channel, MAX(link_name) AS link_name, MAX(px) AS px"
                . " FROM lp_promo_visit WHERE sid <> '' GROUP BY sid"
            ) as $r) {
                $sid = (string) $r['sid'];
                if ((string) $r['channel'] !== '' || (string) $r['link_name'] !== '' || (string) $r['px'] !== '') {
                    $agentSid[$sid] = true;
                }
                if ((string) $r['referer'] !== '') {
                    $visitRef[$sid] = (string) $r['referer'];
                }
            }
        } catch (Throwable $e) {
            // 落地上报表缺失
        }
        $agentUser = [];
        try {
            foreach ($db->query(
                "SELECT id FROM lp_user WHERE IFNULL(reg_agent_id, 0) > 0"
                . " OR IFNULL(reg_channel, '') <> '' OR IFNULL(reg_link_name, '') <> ''"
            ) as $r) {
                $agentUser[(int) $r['id']] = true;
            }
        } catch (Throwable $e) {
            // 旧库没有归因列
        }

        $cats = [
            'direct'   => ['name' => '直接访问'],
            'agent'    => ['name' => '代理推广'],
            'referral' => ['name' => '外链'],
            'organic'  => ['name' => '有机搜索'],
            'paid'     => ['name' => '付费搜索'],
            'social'   => ['name' => '社交'],
            'email'    => ['name' => '邮件'],
            'display'  => ['name' => '显示广告'],
            'other'    => ['name' => '其他'],
        ];
        $stat = [];
        foreach ($cats as $k => $v) {
            $stat[$k] = ['key' => $k, 'name' => $v['name'],
                'sessions' => 0, 'uv' => 0, 'agent_sessions' => 0, 'own_sessions' => 0,
                'agent_uv' => 0, 'own_uv' => 0];
        }

        $seenSid = [];
        $uvMap   = [];
        foreach ($rows as $r) {
            $sid = (string) ($r['sid'] ?? '');
            if ($sid !== '') {
                if (isset($seenSid[$sid])) {
                    continue;
                }
                $seenSid[$sid] = true;
            }
            $vid   = (string) ($r['vid'] ?? '');
            $uid   = (int) ($r['user_id'] ?? 0);
            $agent = ($sid !== '' && isset($agentSid[$sid])) || ($uid > 0 && isset($agentUser[$uid]));
            $ref   = $this->eventRef($r);
            if ($ref === '' && isset($visitRef[$sid])) {
                $ref = $visitRef[$sid];
            }
            $key   = $agent ? 'agent' : $this->sourceBucket($ref);

            $stat[$key]['sessions']++;
            if ($agent) {
                $stat[$key]['agent_sessions']++;
            } else {
                $stat[$key]['own_sessions']++;
            }
            $uvKey = $key . '|' . ($vid !== '' ? $vid : 'sid:' . $sid);
            if (!isset($uvMap[$uvKey])) {
                $uvMap[$uvKey] = true;
                $stat[$key]['uv']++;
                if ($agent) {
                    $stat[$key]['agent_uv']++;
                } else {
                    $stat[$key]['own_uv']++;
                }
            }
        }

        $totalSessions = 0;
        $totalUv       = 0;
        $agentTotal    = 0;
        $ownTotal      = 0;
        foreach ($stat as $v) {
            $totalSessions += $v['sessions'];
            $totalUv       += $v['uv'];
            $agentTotal    += $v['agent_sessions'];
            $ownTotal      += $v['own_sessions'];
        }

        $list = [];
        foreach ($stat as $v) {
            $v['pct']       = $totalSessions > 0 ? round($v['sessions'] / $totalSessions * 100, 2) : 0;
            $v['agent_pct'] = $agentTotal > 0 ? round($v['agent_sessions'] / $agentTotal * 100, 2) : 0;
            $v['own_pct']   = $ownTotal > 0 ? round($v['own_sessions'] / $ownTotal * 100, 2) : 0;
            $list[] = $v;
        }

        $this->success('', [
            'rows'   => $list,
            'totals' => [
                'sessions'       => $totalSessions,
                'uv'             => $totalUv,
                'agent_sessions' => $agentTotal,
                'own_sessions'   => $ownTotal,
                'agent_pct'      => $totalSessions > 0 ? round($agentTotal / $totalSessions * 100, 2) : 0,
                'own_pct'        => $totalSessions > 0 ? round($ownTotal / $totalSessions * 100, 2) : 0,
            ],
            'range'  => ['start' => $start, 'end' => $end],
        ]);
    }

    /**
     * 取一次访问的来源串：优先 referrer 列，其次 props.ref（tracking.js 一直把来源放在这里），
     * 再把 props.utm.* / ch / px 拼成查询串，交给 sourceBucket 归类。
     */
    private function eventRef(array $row): string
    {
        $ref = trim((string) ($row['referrer'] ?? ''));
        $props = [];
        if (!empty($row['props'])) {
            $decoded = json_decode((string) $row['props'], true);
            if (is_array($decoded)) {
                $props = $decoded;
            }
        }
        if ($ref === '' && !empty($props['ref'])) {
            $ref = trim((string) $props['ref']);
        }
        $extra = [];
        foreach ((array) ($props['utm'] ?? []) as $k => $v) {
            if (is_scalar($v) && (string) $v !== '') {
                $extra[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
            }
        }
        foreach (['ch', 'px'] as $k) {
            if (!empty($props[$k])) {
                $extra[] = $k . '=' . rawurlencode((string) $props[$k]);
            }
        }
        if ($extra) {
            $ref .= ($ref === '' ? '?' : (strpos($ref, '?') === false ? '?' : '&')) . implode('&', $extra);
        }
        return $ref;
    }

    /**
     * 按 referer 归类来源。utm 参数优先，其次看来源站点。
     * 站点自己的域名一律算「直接」（站内跳转不是新流量来源）。
     */
    private function sourceBucket(string $referer): string
    {
        $ref = strtolower(trim($referer));
        if ($ref === '') {
            return 'direct';
        }
        $host = $this->refererHost($ref);
        if ($host === '') {
            return 'direct';
        }
        if (in_array($host, $this->ownDomains(), true)) {
            return 'direct';
        }

        $medium = '';
        if (preg_match('/[?&]utm_medium=([a-z0-9_\-]+)/', $ref, $m)) {
            $medium = $m[1];
        }
        if (in_array($medium, ['email', 'newsletter', 'mail'], true)) {
            return 'email';
        }
        if (in_array($medium, ['display', 'banner', 'cpm', 'cpc_banner'], true)) {
            return 'display';
        }
        if (in_array($medium, ['cpc', 'ppc', 'paid', 'sem', 'paidsearch'], true)
            || strpos($ref, 'gclid=') !== false
            || strpos($ref, 'msclkid=') !== false) {
            return 'paid';
        }

        if (preg_match('/(^|\.)(google|bing|yahoo|duckduckgo|baidu|yandex|naver|ecosia|brave|ask|aol|qwant|yep)\.[a-z.]+$/', $host)) {
            return 'organic';
        }
        if (preg_match('/(^|\.)(t\.co|x\.com|twitter|facebook|fb\.com|instagram|reddit|youtube|youtu\.be|tiktok|telegram|t\.me|whatsapp|wa\.me|threads|pinterest|linkedin|discord|kwai|snapchat|quora|weibo|zhihu|douyin)\.[a-z.]+$/', $host)) {
            return 'social';
        }
        if (preg_match('/^(mail|webmail|email|outlook|mail\.google|mail\.yahoo)\./', $host)
            || preg_match('/(^|\.)(gmail|outlook|hotmail|qq|163|126|protonmail|zoho|mail)\.(com|cn|net|me)$/', $host)) {
            return 'email';
        }
        if (preg_match('/^(ad|ads|adserver|doubleclick|googlesyndication|adnxs|taboola|outbrain|criteo|popads|propellerads)\./', $host)
            || strpos($ref, 'utm_medium=display') !== false) {
            return 'display';
        }
        if ($host === 'localhost' || preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $host)) {
            return 'other';
        }
        return 'referral';
    }

    /**
     * 只统计本站自有域名：历史库里可能残留别的站（库是从母站复制来的）或 CDN 回源 IP 的记录，
     * 混进来会让「哪个渠道引流多」失真。ownDomains() 为空时不做限制。
     *
     * @param array{0:string,1:array} $whereBind [where, binds]
     * @return array{0:string,1:array}
     */
    private function ownDomainClause(string $where, array $bind, string $column): array
    {
        $own = $this->ownDomains();
        if ($own === [] || count($own) > 60) {
            return [$where, $bind];
        }
        $marks = implode(',', array_fill(0, count($own), '?'));
        $where .= " AND {$column} IN ({$marks})";
        foreach ($own as $d) {
            $bind[] = $d;
        }
        return [$where, $bind];
    }

    /** referer 归一化成域名；没有 referer 的算直访 */
    private function refererHost(string $url): string
    {
        $url = trim($url);
        if ($url === '' || $url === 'null') {
            return '直访 / 无来源';
        }
        $host = parse_url(str_contains($url, '://') ? $url : 'http://' . $url, PHP_URL_HOST);
        $host = is_string($host) ? strtolower($host) : '';
        if ($host === '') {
            return '直访 / 无来源';
        }
        return (string) preg_replace('/^www\./', '', $host);
    }

    /**
     * 带表别名的埋点过滤条件（traffic / visitDomain 用：要 LEFT JOIN 访问表）
     * @return array{0:string,1:array}
     */
    private function trackWhereAlias(string $alias): array
    {
        [$start, $end] = $this->range();
        $where = "{$alias}.created_at BETWEEN ? AND ?";
        $bind  = [$start . ' 00:00:00', $end . ' 23:59:59'];
        [$where, $bind] = $this->ownDomainClause($where, $bind, $alias . '.domain');

        $domain = $this->filterParam('domain');
        if ($domain !== '') {
            $where .= " AND {$alias}.domain = ?";
            $bind[] = $domain;
        }
        $channel = $this->filterParam('channel');
        if ($channel !== '') {
            $where .= " AND {$alias}.sid IN (SELECT sid FROM lp_promo_visit WHERE channel = ?)";
            $bind[] = $channel;
        }
        return [$where, $bind];
    }

    /* ============================================================
     * 私有：参数与过滤条件
     * ============================================================ */

    /** 时间范围：?start=YYYY-MM-DD&end=YYYY-MM-DD，默认近 7 天，最长 92 天 */
    private function range(): array
    {
        $end   = trim((string) $this->request->get('end', ''));
        $start = trim((string) $this->request->get('start', ''));
        $tsEnd   = $end !== '' ? strtotime($end) : false;
        $tsStart = $start !== '' ? strtotime($start) : false;
        if ($tsEnd === false || $tsEnd > time()) {
            $tsEnd = time();
        }
        if ($tsStart === false || $tsStart > $tsEnd) {
            $tsStart = $tsEnd - 6 * 86400;
        }
        if ($tsEnd - $tsStart > (self::MAX_RANGE_DAYS - 1) * 86400) {
            $tsStart = $tsEnd - (self::MAX_RANGE_DAYS - 1) * 86400;
        }
        return [date('Y-m-d', $tsStart), date('Y-m-d', $tsEnd)];
    }

    private function filterParam(string $name): string
    {
        $v = mb_substr(trim((string) $this->request->get($name, '')), 0, 64);
        if ($name === 'domain' && $v !== '') {
            // 只接受本站自有域名：历史库里可能留有别的站的域名（例如从母站复制过来的数据），
            // 传进来也不认，避免报表被外部域名带偏。
            $ok = in_array(strtolower($v), $this->ownDomains(), true);
            return $ok ? strtolower($v) : '';
        }
        return $v;
    }

    /**
     * 本站自有域名集合：后台配置的推广域名 + 当前访问域名（含 www/裸域）。
     * 用于把 lp_promo_visit 里的历史遗留域名（别的站、CDN 回源 Host、IP）挡在报表之外。
     */
    private function ownDomains(): array
    {
        $set = [];
        try {
            foreach ((new \app\live\service\PromoService())->siteDomains() as $d) {
                $d = strtolower(trim((string) $d));
                if ($d !== '' && preg_match('/^[a-z0-9.\-]{1,120}$/', $d)) {
                    $set[$d] = true;
                }
            }
        } catch (Throwable $e) {
            // 配置读取失败时只按访问域名判断
        }
        $host = strtolower((string) $this->request->host(true));
        $host = (string) preg_replace('/:\d+$/', '', $host);
        if ($host !== '' && preg_match('/^[a-z0-9.\-]{1,120}$/', $host)) {
            $bare = (string) preg_replace('/^www\./', '', $host);
            $set[$host]  = true;
            $set[$bare]  = true;
            $set['www.' . $bare] = true;
        }
        return array_keys($set);
    }

    /**
     * 筛选下拉选项：域名 / 渠道
     *
     * 口径（并集，再按本站自有域名收口）：
     *   域名 = 埋点表出现过的域名 ∪ 落地访问表域名 ∪ 后台配置的推广域名 ∪ 注册归因域名
     *   渠道 = 落地访问渠道 ∪ 注册归因渠道 ∪ 推广链接渠道 ∪ 推广与像素里配置的渠道名
     * 只要站内有真实流量，下拉就不会是空的；配置了新渠道也能立刻选到。结果缓存 5 分钟。
     *
     * @return array{0:string[],1:string[]} [domains, channels]
     */
    private function filterOptions(): array
    {
        $cacheKey = 'track_filter_options_' . md5((string) $this->request->host(true));
        try {
            $cached = \think\facade\Cache::store('file')->get($cacheKey);
            if (is_array($cached) && isset($cached['domains'], $cached['channels'])) {
                return [$cached['domains'], $cached['channels']];
            }
        } catch (Throwable $e) {
            // 缓存不可用就直接查库
        }

        $db  = Db::connect($this->connection);
        $raw = [];

        // 1) 埋点表里真实出现过的域名（近 MAX_RANGE_DAYS 天，走 created_at 索引）
        try {
            $since = date('Y-m-d 00:00:00', strtotime('-' . (self::MAX_RANGE_DAYS - 1) . ' day'));
            foreach ($db->query(
                "SELECT DISTINCT domain FROM lp_track_event WHERE domain <> '' AND created_at >= ? LIMIT 300",
                [$since]
            ) as $r) {
                $raw[] = (string) ($r['domain'] ?? '');
            }
        } catch (Throwable $e) {
            // 表或索引缺失时跳过这一路来源
        }

        // 2) 落地访问上报
        try {
            foreach ($db->query("SELECT DISTINCT domain FROM lp_promo_visit WHERE domain <> '' ORDER BY domain LIMIT 300") as $r) {
                $raw[] = (string) ($r['domain'] ?? '');
            }
        } catch (Throwable $e) {
            // 老库没有访问表
        }

        // 3) 后台配置的推广域名
        try {
            foreach ((new \app\live\service\PromoService())->siteDomains() as $d) {
                $raw[] = (string) $d;
            }
        } catch (Throwable $e) {
            // 配置读取失败时只靠流量数据
        }

        // 4) 注册首触归因域名
        try {
            foreach ($db->query("SELECT DISTINCT reg_domain FROM lp_user WHERE reg_domain <> '' LIMIT 300") as $r) {
                $raw[] = (string) ($r['reg_domain'] ?? '');
            }
        } catch (Throwable $e) {
            // 旧库没有归因列
        }

        $own     = array_map('strtolower', $this->ownDomains());
        $domains = [];
        foreach ($raw as $d) {
            $d = strtolower(trim($d));
            if ($d === '' || !preg_match('/^[a-z0-9.\-]{1,120}$/', $d)) {
                continue;
            }
            if (!in_array($d, $own, true)) {
                continue;
            }
            $domains[$d] = true;
        }
        $domains = array_keys($domains);
        sort($domains);

        $channels = [];
        $channelSqls = [
            "SELECT DISTINCT channel FROM lp_promo_visit WHERE channel <> '' LIMIT 200",
            "SELECT DISTINCT reg_channel FROM lp_user WHERE reg_channel <> '' LIMIT 200",
            "SELECT DISTINCT channel FROM lp_promo_link WHERE channel <> '' LIMIT 200",
            "SELECT DISTINCT name FROM lp_promo_pixel WHERE name <> '' LIMIT 200",
        ];
        foreach ($channelSqls as $sql) {
            try {
                foreach ($db->query($sql) as $r) {
                    $v = trim((string) reset($r));
                    if ($v !== '') {
                        $channels[$v] = true;
                    }
                }
            } catch (Throwable $e) {
                // 单表缺失不影响其它来源
            }
        }
        $channels = array_keys($channels);
        sort($channels);

        $opt = ['domains' => $domains, 'channels' => $channels];
        try {
            \think\facade\Cache::store('file')->set($cacheKey, $opt, 300);
        } catch (Throwable $e) {
            // 缓存写失败不影响本次返回
        }

        return [$domains, $channels];
    }

    /** 分页参数 */
    private function pager(): array
    {
        $page  = max(1, (int) $this->request->get('page/d', 1));
        $limit = min(100, max(5, (int) $this->request->get('limit/d', 20)));
        return [$page, $limit];
    }

    /**
     * lp_track_event 过滤条件（时间 + 域名；渠道按 sid 关联 lp_promo_visit）
     * @return array{0:string,1:array} [whereSql, binds]
     */
    private function trackWhere(): array
    {
        [$start, $end] = $this->range();
        $where = 'created_at BETWEEN ? AND ?';
        $bind  = [$start . ' 00:00:00', $end . ' 23:59:59'];
        [$where, $bind] = $this->ownDomainClause($where, $bind, 'domain');

        $domain = $this->filterParam('domain');
        if ($domain !== '') {
            $where .= ' AND domain = ?';
            $bind[] = $domain;
        }
        $channel = $this->filterParam('channel');
        if ($channel !== '') {
            $where .= ' AND sid IN (SELECT sid FROM lp_promo_visit WHERE channel = ?)';
            $bind[] = $channel;
        }
        return [$where, $bind];
    }

    /**
     * lp_user_login_log 过滤条件（别名 l：时间 + 成功 + 域名/渠道按 sid 关联 lp_promo_visit）
     * @return array{0:string,1:array}
     */
    private function loginWhere(bool $onlySuccess): array
    {
        [$start, $end] = $this->range();
        $where = 'l.created_at BETWEEN ? AND ?';
        $bind  = [$start . ' 00:00:00', $end . ' 23:59:59'];
        // 只统计本站真实会员的登录；库里可能残留其它站点迁移过来的日志（user_id 已不存在）
        $where .= ' AND EXISTS (SELECT 1 FROM lp_user u WHERE u.id = l.user_id)';
        if ($onlySuccess) {
            $where .= ' AND l.success = 1';
        }

        $domain = $this->filterParam('domain');
        if ($domain !== '') {
            $where .= ' AND l.sid IN (SELECT sid FROM lp_promo_visit WHERE domain = ?)';
            $bind[] = $domain;
        }
        $channel = $this->filterParam('channel');
        if ($channel !== '') {
            $where .= ' AND l.sid IN (SELECT sid FROM lp_promo_visit WHERE channel = ?)';
            $bind[] = $channel;
        }
        return [$where, $bind];
    }

    /** 登录明细过滤（含失败 + 关键词搜索） */
    private function loginDetailWhere(): array
    {
        [$where, $bind] = $this->loginWhere(false);

        $success = $this->request->get('success', '');
        if ($success === '0' || $success === '1') {
            $where .= ' AND l.success = ?';
            $bind[] = (int) $success;
        }
        $keyword = trim((string) $this->request->get('keyword', ''));
        if ($keyword !== '') {
            $where .= ' AND (l.account LIKE ? OR l.ip LIKE ? OR l.vid LIKE ? OR u.user_no LIKE ? OR u.nickname LIKE ?)';
            $kw     = '%' . $keyword . '%';
            array_push($bind, $kw, $kw, $kw, $kw, $kw);
        }
        return [$where, $bind];
    }

    /** 按用户聚合成功登录次数子查询（依赖 loginWhere 的绑定） */
    private function loginUserCountSub(bool $onlySuccess): string
    {
        [$lw, ] = $this->loginWhere($onlySuccess);
        return 'SELECT user_id, COUNT(*) AS c, MAX(created_at) AS last_at'
            . " FROM lp_user_login_log l WHERE {$lw} AND user_id > 0 GROUP BY user_id";
    }
}
