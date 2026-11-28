<?php
/**
 * 首页「角色主动来消息」A/B 与转化看板（P1）
 * 访问: /admin/live.GreetingReport/index?_key=<ADMIN_FLOAT_KEY>
 *
 * 数据源只有 lp_greeting_log：
 *   shown     = 行数（pick 命中即落一条）
 *   clicked   = clicked_at > 0
 *   entered   = entered_at > 0（P1 进聊埋点）
 *   dismissed = dismissed > 0
 *
 * 迁移 upgrade_greeting_p1.sql 没跑时 variant / entered_at 列不存在，
 * 这里 try/catch 降级成「只统计 shown / dismissed」，并在页头红字提示，不让看板白屏。
 */
declare(strict_types=1);

namespace app\admin\controller\live;

use app\common\controller\Backend;
use think\facade\Db;

final class GreetingReport extends Backend
{
    protected array $noNeedLogin = ['index'];

    protected array $middleware = [
        \app\admin\middleware\FloatAuth::class,
    ];

    private const DAYS      = 14;
    private const TOP_ROLES = 15;

    private function db()
    {
        return Db::connect('live_mysql');
    }

    public function index(): void
    {
        $days  = self::DAYS;
        $since = strtotime(date('Y-m-d', time() - ($days - 1) * 86400));

        $degraded = false;
        $dayRows  = [];
        $roleRows = [];
        $loadError = '';

        try {
            $dayRows = $this->queryByDay($since);
        } catch (\Throwable $e) {
            $degraded = true;
            try {
                $dayRows = $this->queryByDayDegraded($since);
            } catch (\Throwable $e2) {
                $loadError = '读取 lp_greeting_log 失败：' . $e2->getMessage();
                $dayRows   = [];
            }
        }

        try {
            $roleRows = $degraded ? $this->queryByRoleDegraded($since) : $this->queryByRole($since);
        } catch (\Throwable $e) {
            $roleRows = [];
        }

        // 日历补齐：最近 14 天，每天都出现，避免空白天看不出来
        $byDate = [];
        for ($i = 0; $i < $days; $i++) {
            $byDate[date('Y-m-d', $since + $i * 86400)] = [
                'A'  => self::zero(),
                'B'  => self::zero(),
                ''   => self::zero(),
            ];
        }

        foreach ($dayRows as $row) {
            $date = (string) ($row['d'] ?? '');
            if (!isset($byDate[$date])) {
                continue;
            }
            $variant = strtoupper(trim((string) ($row['v'] ?? '')));
            if ($variant !== 'A' && $variant !== 'B') {
                $variant = '';
            }
            $byDate[$date][$variant] = self::merge($byDate[$date][$variant], $row);
        }

        $overall = self::zero();
        $ungrouped = self::zero();
        foreach ($byDate as $bucket) {
            foreach ($bucket as $variant => $metrics) {
                $overall = self::merge($overall, $metrics);
                if ($variant === '') {
                    $ungrouped = self::merge($ungrouped, $metrics);
                }
            }
        }

        $maxDayShown = 0;
        foreach ($byDate as $bucket) {
            foreach ($bucket as $metrics) {
                $maxDayShown = max($maxDayShown, (int) $metrics['shown']);
            }
        }

        $dayHtml = '';
        foreach ($byDate as $date => $bucket) {
            $total = self::merge(self::merge($bucket['A'], $bucket['B']), $bucket['']);
            foreach (['A' => $bucket['A'], 'B' => $bucket['B'], '' => $total] as $variant => $metrics) {
                $dayHtml .= $this->dayRow(
                    $date,
                    $variant === '' ? '合计' : $variant,
                    $metrics,
                    $maxDayShown,
                    $variant === ''
                );
            }
        }

        $maxRoleShown = 0;
        foreach ($roleRows as $row) {
            $maxRoleShown = max($maxRoleShown, (int) ($row['shown'] ?? 0));
        }

        $roleHtml = '';
        foreach ($roleRows as $row) {
            $shown   = (int) ($row['shown'] ?? 0);
            $clicked = (int) ($row['clicked'] ?? 0);
            $entered = (int) ($row['entered'] ?? 0);
            $roleHtml .= '<tr>'
                . '<td class="rk">' . $this->e((string) ($row['role_key'] ?? '')) . '</td>'
                . '<td class="num">' . $shown . $this->bar($maxRoleShown > 0 ? $shown * 100 / $maxRoleShown : 0.0) . '</td>'
                . '<td class="num">' . $clicked . '</td>'
                . '<td class="num">' . $this->rate($clicked, $shown) . '</td>'
                . '<td class="num">' . $entered . '</td>'
                . '<td class="num">' . $this->rate($entered, $shown) . '</td>'
                . '</tr>';
        }
        if ($roleHtml === '') {
            $roleHtml = '<tr><td colspan="6" class="empty">暂无数据</td></tr>';
        }

        $roleHtml .= '<tr class="sum">'
            . '<td class="rk">合计</td>'
            . '<td class="num">' . (int) $overall['shown'] . '</td>'
            . '<td class="num">' . (int) $overall['clicked'] . '</td>'
            . '<td class="num">' . $this->rate((int) $overall['clicked'], (int) $overall['shown']) . '</td>'
            . '<td class="num">' . (int) $overall['entered'] . '</td>'
            . '<td class="num">' . $this->rate((int) $overall['entered'], (int) $overall['shown']) . '</td>'
            . '</tr>';

        $notice = '';
        if ($degraded) {
            $notice = '<div class="notice err">未执行 upgrade_greeting_p1.sql：lp_greeting_log 缺少 variant / entered_at，'
                . '当前只统计 shown 与 dismissed；A/B 分组、点击与进聊转化不可用。</div>';
        } elseif ($loadError !== '') {
            $notice = '<div class="notice err">' . $this->e($loadError) . '</div>';
        } elseif ((int) $ungrouped['shown'] > 0) {
            $notice = '<div class="notice warn">有 ' . (int) $ungrouped['shown']
                . ' 条迁移前的老日志 variant 为空，只计入「合计」，不参与 A/B 对比。</div>';
        }

        $window = date('Y-m-d', $since) . ' ~ ' . date('Y-m-d') . '（最近 ' . $days . ' 天，按 shown_at 归日）';
        $topRoles = (string) self::TOP_ROLES;
        $overallLine = '曝光 <b>' . (int) $overall['shown'] . '</b>'
            . ' · 点击 <b>' . (int) $overall['clicked'] . '</b>'
            . ' · 进聊 <b>' . (int) $overall['entered'] . '</b>'
            . ' · 关闭 <b>' . (int) $overall['dismissed'] . '</b>'
            . ' · CTR <b>' . $this->rate((int) $overall['clicked'], (int) $overall['shown']) . '</b>'
            . ' · 进聊率 <b>' . $this->rate((int) $overall['entered'], (int) $overall['shown']) . '</b>';

        echo <<<HTML
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>角色主动来消息 · A/B 与转化</title>
<style>
    *{margin:0;padding:0;box-sizing:border-box}
    body{background:#0e1014;color:#dfe3ea;padding:18px;font:13px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif}
    .wrap{max-width:1180px;margin:0 auto}
    h1{font-size:18px;font-weight:700}
    h2{font-size:13px;font-weight:600;color:#aab4c6;margin:0 0 10px;letter-spacing:.02em}
    .sub{color:#7d8696;font-size:12px;margin:5px 0 14px}
    .panel{background:#161a21;border:1px solid #222833;border-radius:12px;padding:14px 16px;margin-bottom:14px;overflow-x:auto}
    .stats{font-size:12px;color:#8c95a5;margin-bottom:12px}
    .stats b{color:#c8d3e6;font-weight:600}
    .notice{margin:0 0 12px;padding:8px 12px;border-radius:8px;font-size:12.5px}
    .notice.err{background:#2a1418;border:1px solid #4d2028;color:#ff8b9a}
    .notice.warn{background:#241f10;border:1px solid #4a3d16;color:#e8c96a}
    table{width:100%;border-collapse:collapse;font-size:12.5px}
    th{text-align:right;color:#6f7887;font-size:11px;font-weight:500;letter-spacing:.05em;text-transform:uppercase;padding:0 8px 7px;white-space:nowrap}
    th:first-child,td:first-child{text-align:left}
    td{padding:6px 8px;border-top:1px solid #1d222b;white-space:nowrap}
    tbody tr:hover td{background:#12161d}
    tr.sum td{border-top:1px solid #2c3444;color:#cfd9ea;font-weight:600;background:#12161d}
    td.rk{color:#8fb0ff}
    td.num{text-align:right;font-variant-numeric:tabular-nums;min-width:78px}
    .fb{height:4px;background:#1e2530;border-radius:3px;margin-top:5px;overflow:hidden}
    .fb>div{height:100%;background:#3d67d8;border-radius:3px}
    .fb.b>div{background:#c04f8a}
    .fb.t>div{background:#4a5466}
    .empty{color:#6f7887;text-align:center;padding:16px 0}
    .tag{display:inline-block;min-width:18px;padding:0 5px;border-radius:4px;font-size:11px;background:#1e2530;color:#9fb0cd;text-align:center}
    .tip{margin:14px 0 0;color:#6f7887;font-size:11.5px;line-height:1.8}
</style>
</head>
<body>
<div class="wrap">
    <h1>角色主动来消息 · A/B 与转化</h1>
    <p class="sub">统计窗口：{$this->e($window)} · 数据源 <code style="color:#9db0d8">lp_greeting_log</code></p>
    {$notice}
    <div class="panel">
        <div class="stats">{$overallLine}</div>
        <h2>按天 × 变体</h2>
        <table>
            <thead><tr>
                <th>日期</th><th>变体</th><th>曝光</th><th>点击</th><th>CTR</th>
                <th>进聊</th><th>进聊率</th><th>关闭</th><th>关闭率</th>
            </tr></thead>
            <tbody>{$dayHtml}</tbody>
        </table>
    </div>
    <div class="panel">
        <h2>按角色 TOP {$topRoles}</h2>
        <table>
            <thead><tr>
                <th>role_key</th><th>曝光</th><th>点击</th><th>CTR</th><th>进聊</th><th>进聊率</th>
            </tr></thead>
            <tbody>{$roleHtml}</tbody>
        </table>
    </div>
    <p class="tip">
        A = 卡片优先（现有体验），B = 角标优先（前端另做）；同一主体（登录 u&lt;id&gt; / 游客 v&lt;visitor&gt;）恒定同组。<br>
        曝光 = pick 命中落库行数；CTR / 进聊率 / 关闭率 均以曝光为分母，保留 1 位小数，分母为 0 显示「-」。
    </p>
</div>
</body>
</html>
HTML;
        exit;
    }

    /** @return array<int, array<string, mixed>> */
    private function queryByDay(int $since): array
    {
        return $this->db()->table('lp_greeting_log')
            ->where('shown_at', '>=', $since)
            ->fieldRaw(
                "FROM_UNIXTIME(`shown_at`, '%Y-%m-%d') AS d, `variant` AS v,"
                . ' COUNT(*) AS shown,'
                . ' SUM(CASE WHEN `clicked_at` > 0 THEN 1 ELSE 0 END) AS clicked,'
                . ' SUM(CASE WHEN `entered_at` > 0 THEN 1 ELSE 0 END) AS entered,'
                . ' SUM(CASE WHEN `dismissed` > 0 THEN 1 ELSE 0 END) AS dismissed'
            )
            ->group('d, v')
            ->order('d', 'asc')
            ->order('v', 'asc')
            ->select()->toArray();
    }

    /** 迁移未跑：只统计 shown / dismissed */
    private function queryByDayDegraded(int $since): array
    {
        return $this->db()->table('lp_greeting_log')
            ->where('shown_at', '>=', $since)
            ->fieldRaw(
                "FROM_UNIXTIME(`shown_at`, '%Y-%m-%d') AS d, '' AS v,"
                . ' COUNT(*) AS shown, 0 AS clicked, 0 AS entered,'
                . ' SUM(CASE WHEN `dismissed` > 0 THEN 1 ELSE 0 END) AS dismissed'
            )
            ->group('d')
            ->order('d', 'asc')
            ->select()->toArray();
    }

    /** @return array<int, array<string, mixed>> */
    private function queryByRole(int $since): array
    {
        return $this->db()->table('lp_greeting_log')
            ->where('shown_at', '>=', $since)
            ->fieldRaw(
                '`role_key`, COUNT(*) AS shown,'
                . ' SUM(CASE WHEN `clicked_at` > 0 THEN 1 ELSE 0 END) AS clicked,'
                . ' SUM(CASE WHEN `entered_at` > 0 THEN 1 ELSE 0 END) AS entered'
            )
            ->group('role_key')
            ->order('shown', 'desc')
            ->order('role_key', 'asc')
            ->limit(self::TOP_ROLES)
            ->select()->toArray();
    }

    /** @return array<int, array<string, mixed>> */
    private function queryByRoleDegraded(int $since): array
    {
        return $this->db()->table('lp_greeting_log')
            ->where('shown_at', '>=', $since)
            ->fieldRaw('`role_key`, COUNT(*) AS shown, 0 AS clicked, 0 AS entered')
            ->group('role_key')
            ->order('shown', 'desc')
            ->order('role_key', 'asc')
            ->limit(self::TOP_ROLES)
            ->select()->toArray();
    }

    /** @param array<string, int|string> $metrics */
    private function dayRow(string $date, string $variant, array $metrics, int $maxShown, bool $isTotal): string
    {
        $shown     = (int) ($metrics['shown'] ?? 0);
        $clicked   = (int) ($metrics['clicked'] ?? 0);
        $entered   = (int) ($metrics['entered'] ?? 0);
        $dismissed = (int) ($metrics['dismissed'] ?? 0);

        $shownBar = '<div class="fb' . ($variant === 'B' ? ' b' : ($isTotal ? ' t' : '')) . '"><div style="width:'
            . $this->pct($maxShown > 0 ? $shown * 100 / $maxShown : 0.0) . '%"></div></div>';
        $ctrBar  = '<div class="fb"><div style="width:' . $this->pct($shown > 0 ? $clicked * 100 / $shown : 0.0) . '%"></div></div>';
        $enterBar = '<div class="fb"><div style="width:' . $this->pct($shown > 0 ? $entered * 100 / $shown : 0.0) . '%"></div></div>';
        $closeBar = '<div class="fb"><div style="width:' . $this->pct($shown > 0 ? $dismissed * 100 / $shown : 0.0) . '%"></div></div>';

        return '<tr' . ($isTotal ? ' class="sum"' : '') . '>'
            . '<td class="rk">' . $this->e($date) . '</td>'
            . '<td>' . ($isTotal ? '合计' : '<span class="tag">' . $this->e($variant) . '</span>') . '</td>'
            . '<td class="num">' . $shown . $shownBar . '</td>'
            . '<td class="num">' . $clicked . '</td>'
            . '<td class="num">' . $this->rate($clicked, $shown) . $ctrBar . '</td>'
            . '<td class="num">' . $entered . '</td>'
            . '<td class="num">' . $this->rate($entered, $shown) . $enterBar . '</td>'
            . '<td class="num">' . $dismissed . '</td>'
            . '<td class="num">' . $this->rate($dismissed, $shown) . $closeBar . '</td>'
            . '</tr>';
    }

    /** @return array{shown:int,clicked:int,entered:int,dismissed:int} */
    private static function zero(): array
    {
        return ['shown' => 0, 'clicked' => 0, 'entered' => 0, 'dismissed' => 0];
    }

    /**
     * @param array<string, int|string> $left
     * @param array<string, mixed>      $right
     * @return array{shown:int,clicked:int,entered:int,dismissed:int}
     */
    private static function merge(array $left, array $right): array
    {
        foreach (['shown', 'clicked', 'entered', 'dismissed'] as $key) {
            $left[$key] = (int) ($left[$key] ?? 0) + (int) ($right[$key] ?? 0);
        }

        return $left;
    }

    private function rate(int $numerator, int $denominator): string
    {
        if ($denominator <= 0) {
            return '-';
        }

        return number_format($numerator * 100 / $denominator, 1) . '%';
    }

    private function pct(float $value): string
    {
        $value = max(0.0, min(100.0, $value));

        return number_format($value, 1, '.', '');
    }

    private function bar(float $percent): string
    {
        return '<div class="fb"><div style="width:' . $this->pct($percent) . '%"></div></div>';
    }

    private function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
