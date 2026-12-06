<?php
declare(strict_types=1);

namespace app\api\controller;

use think\App;
use app\BaseController;
use app\live\service\InviteCashService;

/**
 * 邀请返佣「现金账户」：查询、切换口径、兑换代币、自助提现
 *
 * 仅在 invite_cash_enabled=1 的站点（当前 kiss）由前端调用；服务层仍会二次校验开关。
 */
final class InviteCash extends BaseController
{
    protected array $middleware = [
        \app\live\middleware\Auth::class => ['only' => ['index', 'mode', 'convert', 'withdraw', 'records']],
    ];

    private InviteCashService $service;

    public function __construct(App $app)
    {
        parent::__construct($app);
        $this->service = new InviteCashService();
    }

    /**
     * 现金账户概览（余额 / 冻结 / 门槛 / 到账时间 / 最近提现）
     */
    public function index()
    {
        return $this->jsonSuccess($this->service->overview($this->getAuthUserId()));
    }

    /**
     * 切换返佣口径 token/cash
     */
    public function mode()
    {
        $mode = (string) $this->request->post('mode', 'token');

        return $this->jsonSuccess(['mode' => $this->service->setMode($this->getAuthUserId(), $mode)], 'Saved');
    }

    /**
     * 现金兑换代币
     */
    public function convert()
    {
        $usd = (float) $this->request->post('usd', 0);

        return $this->jsonSuccess($this->service->convert($this->getAuthUserId(), $usd), 'Converted');
    }

    /**
     * 提交提现申请（冻结现金，等待人工审核）
     */
    public function withdraw()
    {
        $usd     = (float) $this->request->post('usd', 0);
        $network = (string) $this->request->post('network', 'TRC20');
        $address = (string) $this->request->post('address', '');

        return $this->jsonSuccess($this->service->apply($this->getAuthUserId(), $usd, $network, $address), 'Submitted');
    }

    /**
     * 提现记录
     */
    public function records()
    {
        $page     = max(1, (int) $this->request->get('page', 1));
        $pageSize = min(50, max(1, (int) $this->request->get('page_size', 10)));

        return $this->jsonSuccess($this->service->records($this->getAuthUserId(), $page, $pageSize));
    }
}
