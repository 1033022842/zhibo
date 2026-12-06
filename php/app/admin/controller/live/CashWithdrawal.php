<?php
/**
 * 邀请现金返佣：提现审核 / 登记链上打款
 * 访问: /admin/live.CashWithdrawal/index?_key=<ADMIN_FLOAT_KEY>
 *
 * 通过 = 人工链上转账后登记 TxHash（本期不自动打款）；拒绝 = 金额退回用户现金账户。
 */
declare(strict_types=1);

namespace app\admin\controller\live;

use app\common\controller\Backend;
use app\live\service\InviteCashService;

final class CashWithdrawal extends Backend
{
    protected array $noNeedLogin = ['index', 'approve', 'reject'];
    protected array $middleware = [
        \app\admin\middleware\FloatAuth::class,
    ];

    public function index(): void
    {
        try {
            $keyword = (string) $this->request->param('search', '');
            $status  = $this->request->param('status', '');
            $page    = max(1, (int) $this->request->param('page', 1));

            $svc  = new InviteCashService();
            $data = $svc->adminList($keyword, $status === '' ? -1 : (int) $status, $page, 30);
            $html = $this->renderPage($data);
            response($html)->send();
        } catch (\Exception $e) {
            echo '<pre>Error: ' . htmlspecialchars($e->getMessage()) . '</pre>';
        }
        exit;
    }

    public function approve(): void
    {
        $id     = (int) $this->request->param('id', 0);
        $txHash = trim((string) $this->request->param('tx_hash', ''));
        try {
            (new InviteCashService())->approve($id, (int) ($this->auth->id ?? 0), $txHash);
            echo json_encode(['code' => 1, 'msg' => '已确认打款并登记 TxHash'], JSON_UNESCAPED_UNICODE);
        } catch (\Exception $e) {
            echo json_encode(['code' => 0, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    public function reject(): void
    {
        $id     = (int) $this->request->param('id', 0);
        $reason = trim((string) $this->request->param('reason', ''));
        if ($reason === '') {
            echo json_encode(['code' => 0, 'msg' => '请填写拒绝原因（金额将退回用户）'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        try {
            (new InviteCashService())->reject($id, (int) ($this->auth->id ?? 0), $reason);
            echo json_encode(['code' => 1, 'msg' => '已拒绝，金额已退回用户现金账户'], JSON_UNESCAPED_UNICODE);
        } catch (\Exception $e) {
            echo json_encode(['code' => 0, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    private function renderPage(array $page): string
    {
        $rows = '';
        $map  = [InviteCashService::ST_PENDING => '待审核', InviteCashService::ST_PAID => '已打款', InviteCashService::ST_REJECTED => '已拒绝'];
        foreach ($page['data'] ?? [] as $r) {
            $st  = (int) $r['status'];
            $cls = $st === InviteCashService::ST_PENDING ? 'pending' : ($st === InviteCashService::ST_PAID ? 'passed' : 'rejected');

            $rid     = (int) $r['id'];
            $actions = '';
            if ($st === InviteCashService::ST_PENDING) {
                $actions .= "<button class='btn btn-sm btn-success' onclick=\"showApprove({$rid})\">确认打款</button>";
                $actions .= "<button class='btn btn-sm btn-danger' onclick=\"showReject({$rid})\">拒绝</button>";
            } else {
                $actions = "<span class='hint'>-</span>";
            }

            $txHash = (string) ($r['tx_hash'] ?? '');
            $note   = (string) ($r['reject_reason'] ?? '');
            $addr   = (string) ($r['address'] ?? '');
            $user   = trim((string) ($r['nickname'] ?? '')) !== '' ? (string) $r['nickname'] : (string) ($r['email'] ?? '-');

            $rows .= "<tr>
                <td>{$r['id']}</td>
                <td>" . htmlspecialchars($user) . "</td>
                <td>" . htmlspecialchars((string) $r['order_no']) . "</td>
                <td>\$" . number_format((float) $r['usd_amount'], 2) . "</td>
                <td>{$r['network']}</td>
                <td title='" . htmlspecialchars($addr) . "'>" . htmlspecialchars(substr($addr, 0, 12) . (strlen($addr) > 12 ? '…' : '')) . "</td>
                <td><span class='status-badge {$cls}'>" . ($map[$st] ?? '?') . "</span></td>
                <td>" . ($txHash !== '' ? "<a class='tx' target='_blank' href='" . $this->explorerUrl((string) $r['network'], $txHash) . "'>" . htmlspecialchars(substr($txHash, 0, 16)) . "…</a>" : '-') . "</td>
                <td>" . htmlspecialchars($note !== '' ? mb_substr($note, 0, 40) : '-') . "</td>
                <td>" . htmlspecialchars((string) $r['created_at']) . "</td>
                <td>{$actions}</td>
            </tr>";
        }

        $sv  = (int) ($this->request->param('status', '') === '' ? -1 : $this->request->param('status', -1));
        $kw  = htmlspecialchars((string) $this->request->param('search', ''));
        $sel = fn(int $v) => $sv === $v ? 'selected' : '';
        $total = (int) ($page['total'] ?? 0);
        $cur   = (int) ($page['page'] ?? 1);
        $size  = (int) ($page['page_size'] ?? 30);
        $pages = max(1, (int) ceil($total / max(1, $size)));
        $prev  = max(1, $cur - 1);
        $next  = min($pages, $cur + 1);
        $q     = 'search=' . urlencode((string) $this->request->param('search', '')) . '&status=' . ($sv === -1 ? '' : $sv);

        return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title>现金提现审核</title>
<style>
body{font-family:system-ui,sans-serif;background:#1a1d2e;color:#fff;margin:0;padding:20px}
h2{margin:0 0 8px}
.mode{margin:0 0 16px;font-size:13px;color:#9aa}
.toolbar{display:flex;gap:10px;margin-bottom:14px}
.toolbar input,.toolbar select{padding:8px 12px;border-radius:6px;border:1px solid #444;background:#242840;color:#fff}
.toolbar button{padding:8px 18px;border:none;border-radius:6px;background:#4f6ef7;color:#fff;cursor:pointer}
table{width:100%;border-collapse:collapse;background:#20243a;border-radius:8px;overflow:hidden}
th,td{padding:10px 12px;text-align:left;font-size:13px;border-bottom:1px solid #2c3050}
th{background:#191d32;color:#9aa}
.status-badge{padding:2px 10px;border-radius:10px;font-size:12px}
.status-badge.pending{background:rgba(245,158,11,.15);color:#f59e0b}
.status-badge.passed{background:rgba(0,200,120,.15);color:#28c76f}
.status-badge.rejected{background:rgba(255,80,80,.15);color:#ff5050}
.btn{padding:4px 12px;border:none;border-radius:6px;cursor:pointer;margin-right:4px}
.btn-success{background:#28c76f;color:#fff}
.btn-danger{background:#ff5050;color:#fff}
.tx{color:#6ea8ff;text-decoration:none}
.modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:99;align-items:center;justify-content:center}
.modal.show{display:flex}
.modal-box{background:#242840;padding:24px;border-radius:12px;width:400px}
.modal-box input,.modal-box textarea{width:100%;padding:8px;margin:6px 0 14px;border-radius:6px;border:1px solid #444;background:#1a1d2e;color:#fff;box-sizing:border-box}
.hint{font-size:12px;color:#889}
.page{margin-top:14px;font-size:13px;color:#9aa}
.page a{color:#6ea8ff;text-decoration:none;margin:0 6px}
</style>
</head>
<body>
<h2>现金提现审核</h2>
<p class="mode">邀请现金返佣 · 人工链上打款。确认前请先在钱包完成转账，再把 TxHash 贴进来；拒绝会把金额退回用户现金账户。</p>
<div class="toolbar">
    <input id="kw" placeholder="订单号 / 地址 / 邮箱" value="{$kw}">
    <select id="st">
        <option value="" {$sel(-1)}>全部</option>
        <option value="0" {$sel(0)}>待审核</option>
        <option value="1" {$sel(1)}>已打款</option>
        <option value="2" {$sel(2)}>已拒绝</option>
    </select>
    <button onclick="doSearch()">搜索</button>
</div>
<table>
<thead><tr><th>ID</th><th>用户</th><th>订单号</th><th>金额</th><th>网络</th><th>地址</th><th>状态</th><th>TxHash</th><th>备注</th><th>申请时间</th><th>操作</th></tr></thead>
<tbody>{$rows}</tbody>
</table>
<div class="page">共 {$total} 条 · 第 {$cur}/{$pages} 页
    <a href="?{$q}&page={$prev}">上一页</a><a href="?{$q}&page={$next}">下一页</a>
</div>

<div class="modal" id="approveModal"><div class="modal-box">
<h3>确认打款</h3>
<p class="hint">请先在链上完成转账，再填写 TxHash。</p>
<input type="hidden" id="approveId">
<input id="txHash" placeholder="Tx Hash">
<button class="btn btn-success" onclick="doApprove()">确认</button>
<button class="btn" style="background:#444;color:#fff" onclick="closeModal('approveModal')">取消</button>
</div></div>

<div class="modal" id="rejectModal"><div class="modal-box">
<h3>拒绝提现</h3>
<p class="hint">拒绝后金额自动退回用户的现金账户余额。</p>
<input type="hidden" id="rejectId">
<textarea id="reason" rows="2" placeholder="拒绝原因（用户可见）"></textarea>
<button class="btn btn-danger" onclick="doReject()">确认拒绝</button>
<button class="btn" style="background:#444;color:#fff" onclick="closeModal('rejectModal')">取消</button>
</div></div>

<script>
function doSearch(){var k=document.getElementById('kw').value;var s=document.getElementById('st').value;location.href='?search='+encodeURIComponent(k)+'&status='+s}
function showApprove(id){document.getElementById('approveId').value=id;document.getElementById('txHash').value='';document.getElementById('approveModal').classList.add('show')}
function showReject(id){document.getElementById('rejectId').value=id;document.getElementById('reason').value='';document.getElementById('rejectModal').classList.add('show')}
function closeModal(m){document.getElementById(m).classList.remove('show')}
function post(url,body,cb){fetch(url,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body}).then(r=>r.json()).then(d=>{if(d.code===1){cb?cb(d):location.reload()}else{alert(d.msg)}})}
function doApprove(){var id=document.getElementById('approveId').value;var tx=document.getElementById('txHash').value;
if(!tx){alert('请填写 TxHash');return}
post('/admin/live.CashWithdrawal/approve','id='+id+'&tx_hash='+encodeURIComponent(tx),function(d){alert(d.msg);location.reload()})}
function doReject(){var id=document.getElementById('rejectId').value;var reason=document.getElementById('reason').value;
if(!reason){alert('请填写拒绝原因');return}
post('/admin/live.CashWithdrawal/reject','id='+id+'&reason='+encodeURIComponent(reason))}
</script>
</body>
</html>
HTML;
    }

    private function explorerUrl(string $network, string $txHash): string
    {
        return match (strtoupper($network)) {
            'TRC20' => 'https://tronscan.org/#/transaction/' . $txHash,
            'BEP20' => 'https://bscscan.com/tx/' . $txHash,
            default => 'https://etherscan.io/tx/' . $txHash,
        };
    }
}
