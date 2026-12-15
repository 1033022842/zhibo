<?php
declare(strict_types=1);

namespace app\api\controller;

use think\App;
use think\facade\Db;
use app\BaseController;
use app\ai\model\AiTask;
use app\common\enums\TaskStatus;
use app\common\exception\BusinessException;
use app\common\service\LlmService;
use app\common\service\TtsService;
use app\common\service\SttService;
use app\common\web\ResultCode;
use app\live\model\UserAuth;
use app\live\service\AffectionService;
use app\live\service\CharacterImageService;
use app\live\service\ChatSafetyService;
use app\live\service\EmailVerifyService;
use app\live\service\FbCapiService;
use app\live\service\GreetingService;
use app\live\service\GuestChatPolicy;
use app\live\service\GuestChatService;
use app\live\service\JwtService;
use app\live\service\LandingConfigService;
use app\live\service\UserService;
use app\live\service\UserSettingService;
use app\live\service\UserPersonaService;
use app\live\service\PaymentOptionService;
use app\live\service\RegistrationSettingService;
use app\live\service\AchievementService;
use app\live\service\PersonaProfileService;
use app\live\service\PersonaService;
use app\live\service\QuotaService;
use app\live\service\VipService;
use app\live\service\WalletService;
use app\live\validate\UserValidate;

final class Live extends BaseController
{
    protected array $middleware = [
        \app\live\middleware\Auth::class => ['only' => ['logout', 'profile', 'userInfo', 'updateProfile', 'changePassword', 'changeEmail', 'deleteAccount', 'userSettings', 'saveUserSettings', 'userPersona', 'saveUserPersona', 'subscription', 'cancelSubscription', 'customRoleOne', 'customOneList', 'customRoleCreate', 'customRoleImageStatus', 'customRoleSave', 'customRoleRegenerate', 'upload', 'uploadMediaAsset', 'mediaAssetList', 'mediaAssetEdit', 'mediaAssetDelete', 'replayClips', 'affection', 'buyAffection', 'changeConversation', 'unlockVideo', 'unlockChatMedia', 'callCharge', 'tts', 'stt', 'voiceDiag']],
    ];

    private UserService $userService;
    private PersonaService $personaService;

    public function __construct(App $app)
    {
        parent::__construct($app);
        $this->userService = new UserService();
        $this->personaService = new PersonaService();
    }

    public function register()
    {
        $params = $this->request->post();
        $this->validate($params, UserValidate::class . ($this->emailVerifyRequired() ? '.register' : '.registerUnverified'));
        $ip = $this->request->ip();
        $this->userService->register($params['email'], (string) ($params['code'] ?? ''), $params['password'], $params['nickname'], $ip, (string) ($params['invite_code'] ?? ''), $this->buildAttr($params));
        return $this->jsonSuccess(null, '注册成功');
    }

    /**
     * 构建来源归因字段（域名 / 渠道 / 像素 / 平台 / 广告系列 / 广告组 / 广告）
     */
    private function buildAttr(array $params): array
    {
        $pick = static function (array $keys) use ($params): string {
            foreach ($keys as $k) {
                $v = trim((string) ($params[$k] ?? ''));
                if ($v !== '') {
                    return $v;
                }
            }
            return '';
        };
        return [
            'domain'     => (string) ($params['reg_domain'] ?? ''),
            'channel'    => (string) ($params['reg_channel'] ?? ''),
            'px'         => (string) ($params['reg_px'] ?? ''),
            'link_name'  => (string) ($params['reg_link_name'] ?? ''),
            'link_id'    => (string) ($params['reg_link'] ?? ''),
            'platform'   => (string) ($params['reg_platform'] ?? ''),
            'utm_source' => (string) ($params['utm_source'] ?? ''),
            'utm_medium' => (string) ($params['utm_medium'] ?? ''),
            'campaign'   => $pick(['campaign_name', 'campaign_id', 'utm_campaign']),
            'adset'      => $pick(['adset_name', 'adset_id', 'utm_term']),
            'ad'         => $pick(['ad_name', 'ad_id', 'utm_content']),
            // 广告平台点击 ID：Google(gclid/gbraid/wbraid) / TikTok(ttclid)
            'gclid'      => $pick(['gclid', 'gbraid', 'wbraid']),
            'ttclid'     => $pick(['ttclid']),
        ];
    }

    /**
     * AI 前端注册（可按开关强制邮箱验证码）
     */
    public function registerFromAi()
    {
        $params = $this->request->post();
        $this->validate($params, UserValidate::class . '.registerAi');
        $ip = $this->request->ip();

        $user = $this->userService->registerFromAi($params['username'], $params['email'], $params['password'], $ip, (string) ($params['invite_code'] ?? ''), $this->buildAttr($params), trim((string) ($params['code'] ?? '')));
        // 服务端回传：注册完成（与浏览器端 CompleteRegistration 用同一个 event_id 去重）
        try {
            FbCapiService::send('register', [
                'email'      => (string) $params['email'],
                'user_id'    => (string) ($user['id'] ?? ''),
                'ip'         => $ip,
                'ua'         => (string) $this->request->header('user-agent', ''),
                'fbp'        => (string) $this->request->cookie('_fbp', ''),
                'fbc'        => (string) $this->request->cookie('_fbc', ''),
                'px'         => (string) ($params['reg_px'] ?? ''),
                'domain'     => (string) ($params['reg_domain'] ?? ''),
                'event_id'   => (string) ($params['event_id'] ?? ''),
                'source_url' => (string) ($params['source_url'] ?? ''),
            ]);
        } catch (\Throwable $e) { /* 回传失败不影响注册 */ }
        // 注册成功后自动登录（登录日志标 is_register）
        $result = $this->userService->login($params['email'], $params['password'], $ip, '', true);
        return $this->jsonSuccess($result);
    }

    /**
     * 注册页配置：是否需要邮箱验证码（前端据此显示验证码输入框）
     * GET /api/live/registerConfig
     */
    public function registerConfig()
    {
        return $this->jsonSuccess(['email_verify' => $this->emailVerifyRequired()])
            ->header(['Cache-Control' => 'no-store']);
    }

    /**
     * 登录后弹窗配置（创作指南 / 18+ 进场弹窗）
     * GET /api/live/popupConfig
     *
     * 后台「营销推广 → 弹窗设置」可控制开关、延迟秒数、弹出频率与间隔小时。
     */
    public function popupConfig()
    {
        $defaults = [
            'popup_guide_enabled'   => '1',
            'popup_guide_delay'     => '1',
            'popup_guide_freq'      => 'login',
            'popup_guide_interval'  => '24',
            'popup_promo_enabled'   => '1',
            'popup_promo_delay'     => '1',
            'popup_promo_freq'      => 'session',
            'popup_promo_interval'  => '24',
        ];
        $values = [];
        try {
            $values = Db::connect('live_mysql')->table('lp_platform_config')
                ->whereIn('key', array_keys($defaults))
                ->column('value', 'key');
        } catch (\Throwable) {
            $values = [];
        }

        $freqs = ['login', 'session', 'interval', 'always', 'once'];
        $pick = static function (string $key) use ($values, $defaults): string {
            $val = trim((string) ($values[$key] ?? ''));
            return $val === '' ? $defaults[$key] : $val;
        };
        $int = static fn(string $key, int $min, int $max): int => max($min, min($max, (int) $pick($key)));
        $freq = static function (string $key) use ($pick, $freqs): string {
            $val = $pick($key);
            return in_array($val, $freqs, true) ? $val : 'login';
        };

        return $this->jsonSuccess([
            'guide' => [
                'enabled'        => $pick('popup_guide_enabled') === '1',
                'delay'          => $int('popup_guide_delay', 0, 60),
                'frequency'      => $freq('popup_guide_freq'),
                'interval_hours' => $int('popup_guide_interval', 1, 720),
            ],
            'promo' => [
                'enabled'        => $pick('popup_promo_enabled') === '1',
                'delay'          => $int('popup_promo_delay', 0, 60),
                'frequency'      => $freq('popup_promo_freq'),
                'interval_hours' => $int('popup_promo_interval', 1, 720),
            ],
        ]);
    }

    /**
     * 站点首页配置（后台「站点设置 → 站点首页」）
     * GET /api/live/siteConfig
     *
     * home_page 为空表示使用默认落地页 index.html。
     */
    public function siteConfig()
    {
        $page = '';
        try {
            $page = trim((string) Db::connect('live_mysql')->table('lp_platform_config')
                ->where('key', 'site_home_page')->value('value'));
        } catch (\Throwable) {
            $page = '';
        }
        $dir = (string) env('site.html_dir', '');
        $dir = rtrim($dir !== '' ? $dir : '/www/wwwroot/douyin/ai-girl-malaysia.com', '/');
        $ok = $page !== ''
            && preg_match('/^[A-Za-z0-9._-]+\.html$/', $page)
            && is_file($dir . '/' . $page);

        return $this->jsonSuccess([
            'home_page' => $ok ? $page : '',
            'default'   => 'Home.html',
        ])->header(['Cache-Control' => 'no-store']);
    }

    /**
     * 落地页配置（后台「内容运营 → 落地页设置」）
     * GET /api/live/landingConfig
     *
     * landing.html 打开时读它：
     *   mode=redirect → 立刻 location.replace(target)，落地页不留停留
     *   mode=landing  → 只把页内 CTA（Home / index / Chat）改写成 target
     * 存储异常 / 值不合法都退回 landing + ./Home.html，前端永远有可用配置。
     */
    public function landingConfig()
    {
        $cfg = LandingConfigService::read();

        return $this->jsonSuccess([
            'mode'   => $cfg['mode'],
            'target' => $cfg['target'],
        ])->header(['Cache-Control' => 'no-store']);
    }

    /**
     * 发送注册邮箱验证码
     * POST /api/live/sendEmailCode
     */
    public function sendEmailCode()
    {
        $email = trim((string) $this->request->post('email', ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '邮箱格式错误');
        }
        // 已注册（含后台伪删除）的邮箱不再发码
        if (UserAuth::where('auth_type', 'email')->where('auth_key', $email)->find()) {
            return $this->jsonFail(ResultCode::EMAIL_ALREADY_REGISTERED, '该邮箱已注册，请登录或找回密码');
        }

        (new EmailVerifyService())->sendCode($email);
        return $this->jsonSuccess(null, '验证码已发送');
    }

    /**
     * 发送密码找回验证码，不披露邮箱是否注册。
     */
    public function sendPasswordResetCode()
    {
        $email = strtolower(trim((string) $this->request->post('email', '')));
        $this->validate(['email' => $email], UserValidate::class . '.sendCode');
        $auth = UserAuth::where('auth_type', 'email')->where('auth_key', $email)->find();
        if ($auth && $auth->user && (int) $auth->user->status === 1) {
            (new EmailVerifyService())->sendResetCode((string) $auth->auth_key, $this->request->ip());
        }
        // 不暴露某个邮箱是否已经注册。
        return $this->jsonSuccess(null, 'Request received. A reset code is sent only if this email belongs to an active account on this site. Check your inbox and spam folder. If no email arrives, verify the address or contact support. Codes expire in 5 minutes.');
    }

    public function resetPassword()
    {
        $params = $this->request->post();
        $params['email'] = strtolower(trim((string) ($params['email'] ?? '')));
        $this->validate($params, UserValidate::class . '.resetPassword');
        if (!preg_match('/^\d{6}$/D', (string) $params['code'])) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'Please enter the 6-digit email code.');
        }
        $this->userService->resetPasswordByEmail($params['email'], $params['code'], $params['password']);
        return $this->jsonSuccess(null, 'Password reset successfully. Please sign in.');
    }

    /**
     * 注册是否强制邮箱验证码（lp_platform_config: ai_register_email_verify = 1 开启）
     */
    private function emailVerifyRequired(): bool
    {
        return RegistrationSettingService::emailVerifyRequired();
    }

    public function login()
    {
        $params = $this->request->post();
        // 兼容 AI 前端的 account 字段名
        if (!empty($params['account']) && empty($params['username'])) {
            $params['username'] = $params['account'];
        }
        // 根据账号格式选择验证场景
        $isEmail = str_contains($params['username'] ?? '', '@');
        if ($isEmail) {
            $params['email'] = $params['username'];
            $this->validate($params, UserValidate::class . '.emailLogin');
        } else {
            $this->validate($params, UserValidate::class . '.usernameLogin');
        }
        $ip = $this->request->ip();
        $deviceId = $params['device_id'] ?? '';
        $result = $this->userService->login($params['username'], $params['password'], $ip, $deviceId);
        return $this->jsonSuccess($result);
    }

    /**
     * Google 登录：前端用 GIS 拿到 google access_token，交后端校验并登录
     */
    public function googleLogin()
    {
        $accessToken = (string) $this->request->post('access_token', '');
        if ($accessToken === '') {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'access_token不能为空');
        }
        $result = $this->userService->loginWithGoogle(
            $accessToken,
            $this->request->ip(),
            (string) $this->request->post('device_id', '')
        );
        return $this->jsonSuccess($result);
    }

    /**
     * Google 登录前端配置：Client ID 统一在后端 .env 维护
     */
    public function googleClientId()
    {
        return $this->jsonSuccess(['client_id' => (string) env('GOOGLE.CLIENT_ID', '')]);
    }

    public function refreshToken()
    {
        $refreshToken = $this->request->post('refresh_token', '');
        if (empty($refreshToken)) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'refresh_token不能为空');
        }
        $result = $this->userService->refreshToken($refreshToken);
        return $this->jsonSuccess($result);
    }

    public function logout()
    {
        $accessToken = str_replace('Bearer ', '', $this->request->header('Authorization', ''));
        $refreshToken = $this->request->post('refresh_token', '');
        $userId = $this->getAuthUserId();
        $this->userService->logout($userId, $accessToken, $refreshToken);
        return $this->jsonSuccess(null, '已退出');
    }

    public function profile()
    {
        $userId = $this->getAuthUserId();
        $result = $this->userService->profile($userId);
        return $this->jsonSuccess($result);
    }

    /**
     * AI 前端：获取用户信息（兼容 AI 前端字段名）
     */
    public function userInfo()
    {
        $userId = $this->getAuthUserId();
        $profile = $this->userService->profile($userId);

        // 获取 email 和 username（从 auth 表）
        $auths = \app\live\model\UserAuth::where('user_id', $userId)->select()->toArray();
        $email = '';
        foreach ($auths as $auth) {
            if ($auth['auth_type'] === 'email') {
                $email = $auth['auth_key'];
                break;
            }
        }

        // 获取代币余额（直播端和AI女友端共用 lp_wallet_account）
        $wallet = \think\facade\Db::connect('live_mysql')
            ->table('lp_wallet_account')
            ->where('user_id', $userId)
            ->find();
        $diamondBalance = $wallet ? (float)$wallet['diamond_balance'] : 0.00;

        // 钱包状态标记：是否充值过（AI Video Studio 入口解锁用）、是否领过新人注册礼（弹窗判定用）
        $walletService = new WalletService();

        return $this->jsonSuccess([
            'id'       => $profile['id'],
            'username' => $profile['nickname'],
            'email'    => $email,
            'avatar'   => $profile['avatar'],
            'token'    => $this->request->header('Authorization'),
            'money'    => $diamondBalance,
            'has_recharged'  => $walletService->hasRecharged($userId),
            'welcome_bonus'  => $walletService->hasWelcomeBonus($userId),
        ]);
    }

    public function updateProfile()
    {
        $userId = $this->getAuthUserId();
        $params = $this->request->only(['nickname', 'gender', 'bio']);
        $this->validate($params, UserValidate::class . '.updateProfile');
        $this->userService->updateProfile($userId, $params);
        return $this->jsonSuccess(null, '更新成功');
    }

    /**
     * 修改密码（新版设置页 Edit Password）
     */
    public function changePassword()
    {
        $userId  = $this->getAuthUserId();
        $current = (string)$this->request->param('current_password', '');
        $new     = (string)$this->request->param('password', '');
        $this->userService->changePassword($userId, $current, $new);
        return $this->jsonSuccess(null, '密码修改成功');
    }

    /**
     * 修改登录邮箱（新版设置页 Edit Email）
     */
    public function changeEmail()
    {
        $userId   = $this->getAuthUserId();
        $email    = (string)$this->request->param('email', '');
        $password = (string)$this->request->param('password', '');
        $this->userService->changeEmail($userId, $email, $password);
        return $this->jsonSuccess(null, '邮箱修改成功');
    }

    /**
     * 注销账户（新版设置页 Danger zone）：禁用账号并让当前 token 立即失效
     */
    public function deleteAccount()
    {
        $userId      = $this->getAuthUserId();
        $reason      = (string)$this->request->param('reason', '');
        $description = (string)$this->request->param('description', '');
        $this->userService->deleteAccount($userId, $reason, $description);

        $token = str_replace('Bearer ', '', (string)$this->request->header('Authorization', ''));
        if ($token === '') {
            $token = (string)$this->request->header('token', '');
        }
        if ($token !== '') {
            JwtService::blacklist($token, JwtService::ACCESS_TTL);
        }

        return $this->jsonSuccess(null, '账号已注销');
    }

    /**
     * 读取用户偏好设置（设置页 Global chat customization）
     */
    public function userSettings()
    {
        $userId = $this->getAuthUserId();
        return $this->jsonSuccess((new UserSettingService())->all($userId));
    }

    /**
     * 保存用户偏好设置（聊天模式 / 回复长度 / 旁白 / 时区）
     * Premium Plus 专属项对非会员自动降级，不报错
     */
    public function saveUserSettings()
    {
        $userId      = $this->getAuthUserId();
        $entitlement = (new VipService())->entitlements($userId);
        $settings    = (new UserSettingService())->save($userId, $this->request->param(), $entitlement);
        return $this->jsonSuccess($settings, '已保存');
    }

    /**
     * 读取「我的人格」设定（设置页 Your personas 弹窗）；未创建时 data 为 null
     */
    public function userPersona()
    {
        $userId = $this->getAuthUserId();
        return $this->jsonSuccess((new UserPersonaService())->get($userId));
    }

    /**
     * 保存「我的人格」设定（一个用户一条记录，整表覆盖式保存）
     */
    public function saveUserPersona()
    {
        $userId  = $this->getAuthUserId();
        $persona = (new UserPersonaService())->save($userId, $this->request->param());
        return $this->jsonSuccess($persona, '已保存');
    }

    /**
     * 订阅管理（设置页 Current plan / Payment date / Subscription renewal）
     */
    public function subscription()
    {
        $userId = $this->getAuthUserId();
        return $this->jsonSuccess((new VipService())->subscription($userId));
    }

    /**
     * 取消订阅（记录意图：到期后不再续订；权益保留到 vip_expire_at）
     */
    public function cancelSubscription()
    {
        $userId = $this->getAuthUserId();
        $data   = $this->request->param();
        $result = (new VipService())->cancel(
            $userId,
            (string) ($data['reason'] ?? ''),
            (string) ($data['description'] ?? '')
        );
        return $this->jsonSuccess($result, '已取消订阅');
    }

    /**
     * 站点真实可用的支付方式（设置页 Payment methods 区块）
     */
    public function paymentOptions()
    {
        return $this->jsonSuccess((new PaymentOptionService())->list());
    }

    /**
     * 成就（设置页 Achievements 卡 / 顶栏奖杯徽章 / 侧边栏入口）
     *
     * 公开接口：未登录返回全部「未解锁」的成就清单，页面照样有内容，
     * 前端据此展示「登录后开始记录进度」的引导。
     */
    public function achievements()
    {
        $userId = $this->optionalAuthUserId();
        return $this->jsonSuccess((new AchievementService())->forUser($userId));
    }

    /**
     * AI 前端：创建角色（免商家认证）
     */
    public function customRoleOne()
    {
        $userId = $this->getAuthUserId();
        $data = $this->request->post();
        $persona = $this->personaService->createFromAi($userId, $data);
        return $this->jsonSuccess($persona);
    }

    /**
     * AI 前端：创建聊天伴侣角色（免商家认证、不开直播间，角色属于当前用户）
     *
     * 新版向导（createCharacter）创建成功后自动入队形象图生成任务：
     * 前端拿 task_id 轮询 customRoleImageStatus，出图后回写 cover_url。
     */
    public function customRoleCreate()
    {
        $userId = $this->getAuthUserId();
        $data = $this->request->post();
        $persona = $this->personaService->createFromAi($userId, $data, false);

        // 词条组合预生成池：命中直接秒回（cover_url 已就位，前端按已完成展示），未命中走实时生成
        // 池判定与 key 都用**原始请求**：池库存是旧向导口径建的，只有旧口径请求（无任何新键）
        // 才允许领，且 hash 必须与改动前公式算出的完全一致（老库存在按旧 key 存着）。
        // 出图/入队字段一律取**实际落库的 source_fields**：首创与再生成因此共用同一份已归一字段。
        $stored = json_decode((string) ($persona['source_fields'] ?? ''), true);
        $fields = is_array($stored) ? $stored : [];

        $imageTask = null;
        $instant = false;
        try {
            $imageService = new CharacterImageService();
            $poolUrl = $imageService->poolEligible($data)
                ? $imageService->claimFromPool($imageService->poolHashFor($data))
                : null;
            if ($poolUrl !== null) {
                $instant = true;
                Db::connect('live_mysql')->table('lp_persona')
                    ->where('id', (int) $persona['id'])
                    ->update(['cover_url' => $poolUrl, 'updated_at' => date('Y-m-d H:i:s')]);
                $persona['cover_url'] = $poolUrl;
            } else {
                $imageTask = $imageService->enqueue($userId, $persona, $fields);
            }
        } catch (\Throwable $e) {
            // 池表未部署/异常：回退现有实时生成路径
            $imageTask = (new CharacterImageService())->enqueue($userId, $persona, $fields);
        }

        return $this->jsonSuccess([
            'id'     => (int) $persona['id'],
            'name'   => $persona['name'],
            'status' => (int) $persona['status'],
            // 形象图生成任务（可能为 null：入队失败/未部署 worker/池命中秒回，角色仍创建成功）
            'image_task_id' => $imageTask ? (int) $imageTask->id : null,
            // true = 预生成池命中，cover_url 已就位，前端可直接按完成态展示
            'instant' => $instant,
            // 完成态动作定价与余额（后台「功能定价」可改；0 = 该动作免费）
            'prices'  => self::characterPrices(),
            'balance' => (new WalletService())->balance($userId),
        ]);
    }

    /** 角色形象图相关动作定价（后台「提现打款配置」可改；0=免费） */
    private static function characterPrices(): array
    {
        return [
            'regen' => max(0.0, (float) WalletService::config('character_regen_price', '1')),
            'save'  => max(0.0, (float) WalletService::config('character_save_price', '10')),
        ];
    }

    /**
     * AI 前端：保存 AI 草稿角色（扣费转正 → 进 My AI / 可聊天）
     * POST live/customRoleSave {persona_id}
     */
    public function customRoleSave()
    {
        $userId = $this->getAuthUserId();
        $personaId = (int) $this->request->post('persona_id', 0);
        $check = $this->findOwnPersona($userId, $personaId);
        if (!$check['ok']) {
            return $check['resp'];
        }
        $wallet = new WalletService();

        // 幂等：已转正直接返回
        if ((int) $check['persona']['status'] === 2) {
            return $this->jsonSuccess(['saved' => 1, 'already_saved' => 1, 'balance' => $wallet->balance($userId)]);
        }

        $price = self::characterPrices()['save'];
        if ($price > 0) {
            if ($wallet->balance($userId) < $price) {
                return $this->jsonFail(ResultCode::BALANCE_NOT_ENOUGH, 'Not enough tokens to save her — please top up.');
            }
            try {
                $wallet->debit($userId, $price, 'character_save', $personaId, 'Save AI character');
            } catch (BusinessException $e) {
                return $this->jsonFail(ResultCode::BALANCE_NOT_ENOUGH, 'Not enough tokens to save her — please top up.');
            }
        }

        Db::connect('live_mysql')->table('lp_persona')
            ->where('id', $personaId)
            ->update(['status' => 2, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->jsonSuccess(['saved' => 1, 'balance' => $wallet->balance($userId)]);
    }

    /**
     * AI 前端：重新生成 AI 草稿/已保存角色的形象图（扣费）
     * POST live/customRoleRegenerate {persona_id}
     */
    public function customRoleRegenerate()
    {
        $userId = $this->getAuthUserId();
        $personaId = (int) $this->request->post('persona_id', 0);
        $check = $this->findOwnPersona($userId, $personaId);
        if (!$check['ok']) {
            return $check['resp'];
        }
        $persona = $check['persona'];

        // 同一角色已有进行中的形象图任务：拒绝重复排队
        $running = AiTask::where('task_type', 'character_image')
            ->where('persona_id', $personaId)
            ->whereIn('status', [TaskStatus::PENDING->value, TaskStatus::ACCEPTED->value, TaskStatus::PROCESSING->value])
            ->count();
        if ($running > 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'Already generating — please wait.');
        }

        $wallet = new WalletService();
        $price = self::characterPrices()['regen'];
        if ($price > 0) {
            if ($wallet->balance($userId) < $price) {
                return $this->jsonFail(ResultCode::BALANCE_NOT_ENOUGH, 'Not enough tokens to regenerate — please top up.');
            }
            try {
                $wallet->debit($userId, $price, 'character_regen', $personaId, 'Regenerate AI portrait');
            } catch (BusinessException $e) {
                return $this->jsonFail(ResultCode::BALANCE_NOT_ENOUGH, 'Not enough tokens to regenerate — please top up.');
            }
        }

        // 从 source_fields 还原属性 → 重建 prompt 入队（接口契约只有 {persona_id}，不改写落库字段）
        $fields = json_decode((string) $persona['source_fields'], true) ?: [];
        $task = (new CharacterImageService())->enqueue($userId, ['id' => $personaId], $fields);

        return $this->jsonSuccess([
            'image_task_id' => $task ? (int) $task->id : null,
            'balance'       => $wallet->balance($userId),
        ]);
    }

    /** 归属校验：返回 ['ok'=>bool, 'persona'=>array, 'resp'=>响应] */
    private function findOwnPersona(int $userId, int $personaId): array
    {
        if ($personaId <= 0) {
            return ['ok' => false, 'persona' => null, 'resp' => $this->jsonFail(ResultCode::PARAM_ERROR, 'persona_id 必填')];
        }
        $persona = Db::connect('live_mysql')->table('lp_persona')
            ->where('id', $personaId)->where('user_id', $userId)
            ->find();
        if (!$persona) {
            return ['ok' => false, 'persona' => null, 'resp' => $this->jsonFail(ResultCode::RECORD_NOT_FOUND, 'Character not found')];
        }
        return ['ok' => true, 'persona' => $persona, 'resp' => null];
    }

    /**
     * AI 前端：角色形象图生成状态轮询（新版向导 10s 一次）
     * GET live/customRoleImageStatus?persona_id=N
     */
    public function customRoleImageStatus()
    {
        $userId = $this->getAuthUserId();
        $personaId = (int) $this->request->get('persona_id', 0);
        if ($personaId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'persona_id 必填');
        }

        // 只查自己的角色，顺带校验归属
        $persona = Db::connect('live_mysql')->table('lp_persona')
            ->where('id', $personaId)->where('user_id', $userId)
            ->field('id, cover_url, status')
            ->find();
        if (!$persona) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, 'Character not found');
        }

        $task = AiTask::where('task_type', 'character_image')
            ->where('persona_id', $personaId)
            ->order('id', 'desc')
            ->find();

        $status = 'none';
        $imageUrl = '';
        if ($task) {
            $status = (string) $task->status;
            $imageUrl = (string) $task->video_url;
            // 成品已落库但 complete 回调没到（网络抖动）：对用户按已完成展示（同 CustomVideo::myList 口径）
            if ($imageUrl !== '' && in_array($status, ['accepted', 'processing'], true)) {
                $status = TaskStatus::COMPLETED->value;
            }
            if ($status === TaskStatus::COMPLETED->value && $imageUrl === '') {
                $imageUrl = (string) $persona['cover_url'];
            }
        }
        // completeTask 已回写 cover_url 的，兜底用 persona 封面
        if ($imageUrl === '' && trim((string) $persona['cover_url']) !== '') {
            $imageUrl = (string) $persona['cover_url'];
            $status = $status === 'none' ? TaskStatus::COMPLETED->value : $status;
        }

        return $this->jsonSuccess([
            'persona_id' => $personaId,
            'status'     => $status,
            // pending/accepted/processing/completed/failed/none
            'image_url'  => self::normalizeCharacterImageUrl($imageUrl),
        ]);
    }

    /**
     * 角色形象图地址归一：worker 回传的可能是绝对 URL（对象存储签名），也可能是相对路径。
     * 绝对地址不能加 '/'（会把 https:// 变成 /https://），HTML 实体的 &amp; 也要还原成 &，
     * 否则前端 <img src> 拿到坏链接，向导会一直停在「生成中」。
     */
    private static function normalizeCharacterImageUrl(string $url): string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }
        return '/' . ltrim($url, '/');
    }

    /**
     * AI 前端：我的角色列表（含关联直播间信息）
     */
    public function customOneList()
    {
        $userId = $this->getAuthUserId();
        $list = $this->personaService->listByUser($userId);
        return $this->jsonSuccess($list);
    }

    /**
     * AI 前端：角色资料（右侧 Profile 面板用；游客可读）
     * role_key 支持 home-12 / 12 / my-279
     *
     * home-N 与纯数字 N 属两套 id 空间，同号会撞人（如 home-99=Chelsea / 99=Rita），
     * 必须按前缀分表查询；home 行缺失时不回落到 lp_ai_content 同号内容。
     */
    public function personaProfile()
    {
        $raw = trim((string) $this->request->param('role_key', ''));
        $out = PersonaProfileService::blankProfile($raw);
        $parsed = PersonaProfileService::parseRoleKey($raw);

        if ($parsed['kind'] === PersonaProfileService::KIND_HOME) {
            $identity = $this->resolveHomeIdentity($parsed['id']);
            $row      = $identity['row'];
            PersonaProfileService::applyHomeRow($out, $row);
            if ($row !== null) {
                PersonaProfileService::applyHomeOverride($out, $row);
                // 只有首页行显式链接、且内容 title 与首页 name 严格一致、内容启用时才补剧情/属性
                PersonaProfileService::mergeVerifiedContent($out, $row, $identity['content']);
            }
            return $this->jsonSuccess($out);
        }

        if ($parsed['kind'] === PersonaProfileService::KIND_CONTENT && $parsed['id'] > 0) {
            $row = Db::connect('live_mysql')
                ->table('lp_ai_content')
                ->where('id', $parsed['id'])
                ->find();
            PersonaProfileService::applyContentRow($out, $row ?: null);
        }

        // my-N / 空 / 非法 role_key：无服务端资料（自建角色由前端本地缓存补）
        return $this->jsonSuccess($out);
    }

    /**
     * AI 前端：文件上传（角色封面图）
     */
    public function upload()
    {
        $file = $this->request->file('file');
        if (!$file) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '请选择要上传的文件');
        }

        $upload = new \app\common\library\Upload($file);
        $upload->setTopic('ai');
        $userId = $this->getAuthUserId();
        $attachment = $upload->upload(null, 0, $userId);
        $url = $attachment['url'];
        // 拼接完整URL，方便跨端口前端直接加载图片
        if (!str_starts_with($url, 'http')) {
            $url = rtrim($this->request->domain(), '/') . '/' . ltrim($url, '/');
        }
        return $this->jsonSuccess([
            'fullurl' => $url,
            'url'     => $url,
        ]);
    }

    /**
     * AI 女友端：上传直播素材（写入 lp_media_asset 素材池）
     */
    public function uploadMediaAsset()
    {
        $userId = $this->getAuthUserId();
        $file = $this->request->file('file');
        if (!$file) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '请选择要上传的素材文件');
        }

        $upload = new \app\common\library\Upload($file);
        $upload->setTopic('media');
        $attachment = $upload->upload(null, 0, $userId);
        $fileUrl = trim((string) ($attachment['url'] ?? ''));
        if ($fileUrl === '') {
            return $this->jsonFail(ResultCode::FAIL, '文件上传失败');
        }

        // 标题为空时从文件名推导
        $title = trim((string) $this->request->post('title', ''));
        if ($title === '') {
            $originName = (string) ($attachment['name'] ?? '素材');
            $title = pathinfo($originName, PATHINFO_FILENAME) ?: '未命名素材';
        }

        $assetType = trim((string) $this->request->post('asset_type', 'video'));
        if (!in_array($assetType, ['video', 'image', 'audio', 'subtitle'], true)) {
            $assetType = 'video';
        }

        $sceneType = trim((string) $this->request->post('scene_type', 'public'));
        if (!in_array($sceneType, ['public', 'privilege', 'interaction', 'cover', 'gift_effect'], true)) {
            $sceneType = 'public';
        }

        $persona = $this->resolveMediaPersona($userId);
        $keywords = $this->normalizeMediaKeywords((string) $this->request->post('keywords', ''));
        $weight = max(1, (int) $this->request->post('weight/d', 1));
        $durationMs = max(0, (int) $this->request->post('duration_ms/d', 0));
        $checksum = (string) ($attachment['sha1'] ?? '');
        $assetCode = 'u' . $userId . '_' . substr(md5($fileUrl . '|' . $checksum), 0, 10);

        // 详细素材信息
        $detail = $this->normalizeMediaDetail($this->request->post(), []);
        if ($detail['error'] !== '') {
            return $this->jsonFail(ResultCode::PARAM_ERROR, $detail['error']);
        }

        try {
            $query = \think\facade\Db::connect('live_mysql')->table('lp_media_asset');
            $query->insert([
                'asset_code'  => $assetCode,
                'asset_type'  => $assetType,
                'asset_role'  => '',
                'scene_type'  => $sceneType,
                'keywords'    => $keywords,
                'persona'     => $persona,
                'weight'      => $weight,
                'title'       => $title,
                'file_url'    => $fileUrl,
                'duration_ms' => $durationMs,
                'checksum'    => $checksum,
                'status'      => 1,
                'source'      => 'admin',
                'machine_id'  => '',
                'remote_path' => '',
                'created_at'  => date('Y-m-d H:i:s'),
                'description' => $detail['description'],
                'cover_url'   => $this->normalizeMediaUrl((string) $this->request->post('cover_url', '')),
                'tags'        => $detail['tags'],
                'style'       => $detail['style'],
                'mood'        => $detail['mood'],
                'resolution'  => $detail['resolution'],
                'is_adult'    => $detail['is_adult'],
            ]);
            $id = (int) $query->getLastInsID();
        } catch (\Throwable $e) {
            return $this->jsonFail(ResultCode::SERVER_ERROR, '素材保存失败：' . $e->getMessage());
        }

        return $this->jsonSuccess([
            'id'          => $id,
            'title'       => $title,
            'file_url'    => $fileUrl,
            'asset_type'  => $assetType,
            'scene_type'  => $sceneType,
            'persona'     => $persona,
            'keywords'    => $keywords,
            'description' => $detail['description'],
            'tags'        => $detail['tags'],
            'style'       => $detail['style'],
            'mood'        => $detail['mood'],
            'resolution'  => $detail['resolution'],
            'is_adult'    => $detail['is_adult'],
        ], '素材上传成功');
    }

    /**
     * 素材详细字段白名单
     */
    private const MEDIA_STYLE_MAP = [
        'realistic' => '写实',
        'anime'     => '二次元',
        '3d'        => '3D',
        'cyberpunk' => '赛博朋克',
        'chinese'   => '古风',
        'korean'    => '韩系',
        'western'   => '欧美',
    ];

    private const MEDIA_MOOD_MAP = [
        'happy'   => '开心',
        'cute'    => '撒娇',
        'shy'     => '害羞',
        'cold'    => '高冷',
        'sexy'    => '性感',
        'healing' => '治愈',
        'funny'   => '搞笑',
        'serious' => '认真',
    ];

    private const MEDIA_RESOLUTION_MAP = [
        '720P'  => '720P',
        '1080P' => '1080P',
        '2K'    => '2K',
        '4K'    => '4K',
    ];

    /**
     * 整理并校验素材详细字段
     *
     * @param array $post     当前提交数据
     * @param array $existing 已有记录（编辑时用于回退）
     * @return array{description:string,tags:string,style:string,mood:string,resolution:string,is_adult:int,error:string}
     */
    private function normalizeMediaDetail(array $post, array $existing): array
    {
        $has = static fn(string $key): bool => array_key_exists($key, $post);

        // 描述：必填，不少于 20 字
        $description = trim((string) ($post['description'] ?? ($existing['description'] ?? '')));
        if ($description === '') {
            return ['description' => '', 'tags' => '', 'style' => '', 'mood' => '', 'resolution' => '', 'is_adult' => 0, 'error' => '请输入素材描述'];
        }
        if (mb_strlen($description, 'UTF-8') < 20) {
            return ['description' => '', 'tags' => '', 'style' => '', 'mood' => '', 'resolution' => '', 'is_adult' => 0, 'error' => '素材描述不能少于20字'];
        }

        // 标签：必填，最多 10 个
        $tags = $this->normalizeMediaKeywords((string) ($post['tags'] ?? ($existing['tags'] ?? '')));
        if ($tags === '') {
            return ['description' => '', 'tags' => '', 'style' => '', 'mood' => '', 'resolution' => '', 'is_adult' => 0, 'error' => '请至少填写一个标签'];
        }
        if (count(explode(',', $tags)) > 10) {
            return ['description' => '', 'tags' => '', 'style' => '', 'mood' => '', 'resolution' => '', 'is_adult' => 0, 'error' => '标签最多填写10个'];
        }

        // 风格：必填
        $style = trim((string) ($post['style'] ?? ($existing['style'] ?? '')));
        if ($has('style') || !isset($existing['style'])) {
            if (!isset(self::MEDIA_STYLE_MAP[$style])) {
                return ['description' => '', 'tags' => '', 'style' => '', 'mood' => '', 'resolution' => '', 'is_adult' => 0, 'error' => '请选择素材风格'];
            }
        }

        // 情绪 / 清晰度：可选，但选值必须在白名单内
        $mood = trim((string) ($post['mood'] ?? ($existing['mood'] ?? '')));
        if ($mood !== '' && !isset(self::MEDIA_MOOD_MAP[$mood])) {
            return ['description' => '', 'tags' => '', 'style' => '', 'mood' => '', 'resolution' => '', 'is_adult' => 0, 'error' => '情绪氛围不合法'];
        }

        $resolution = trim((string) ($post['resolution'] ?? ($existing['resolution'] ?? '')));
        if ($resolution !== '' && !isset(self::MEDIA_RESOLUTION_MAP[$resolution])) {
            return ['description' => '', 'tags' => '', 'style' => '', 'mood' => '', 'resolution' => '', 'is_adult' => 0, 'error' => '清晰度不合法'];
        }

        // 是否 18+：必填
        $isAdultRaw = $post['is_adult'] ?? ($existing['is_adult'] ?? '');
        if ($isAdultRaw === '' || $isAdultRaw === null) {
            return ['description' => '', 'tags' => '', 'style' => '', 'mood' => '', 'resolution' => '', 'is_adult' => 0, 'error' => '请选择是否为18+内容'];
        }
        $isAdult = in_array((string) $isAdultRaw, ['1', 'true', 'on'], true) ? 1 : 0;

        return [
            'description' => $description,
            'tags'        => $tags,
            'style'       => $style,
            'mood'        => $mood,
            'resolution'  => $resolution,
            'is_adult'    => $isAdult,
            'error'       => '',
        ];
    }

    /**
     * 素材地址：相对路径补全为完整 URL
     */
    private function normalizeMediaUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/^https?:\/\//i', $url)) {
            return $url;
        }
        return rtrim($this->request->domain(), '/') . '/' . ltrim($url, '/');
    }

    /**
     * AI 女友端：当前用户上传的直播素材列表
     */
    public function mediaAssetList()
    {
        $userId = $this->getAuthUserId();
        $prefix = 'u' . $userId . '_';

        $rows = \think\facade\Db::connect('live_mysql')
            ->table('lp_media_asset')
            ->where('asset_code', 'like', $prefix . '%')
            ->order('id', 'desc')
            ->limit(100)
            ->select()
            ->toArray();

        $domain = rtrim($this->request->domain(), '/');
        $list = array_map(function ($row) use ($domain): array {
            $fileUrl = (string) ($row['file_url'] ?? '');
            if ($fileUrl !== '' && !preg_match('/^https?:\/\//i', $fileUrl)) {
                $fileUrl = $domain . '/' . ltrim($fileUrl, '/');
            }
            $coverUrl = (string) ($row['cover_url'] ?? '');
            if ($coverUrl !== '' && !preg_match('/^https?:\/\//i', $coverUrl)) {
                $coverUrl = $domain . '/' . ltrim($coverUrl, '/');
            }
            return [
                'id'          => (int) $row['id'],
                'title'       => (string) ($row['title'] ?? ''),
                'file_url'    => $fileUrl,
                'cover_url'   => $coverUrl,
                'asset_type'  => (string) ($row['asset_type'] ?? ''),
                'scene_type'  => (string) ($row['scene_type'] ?? ''),
                'persona'     => (string) ($row['persona'] ?? ''),
                'keywords'    => (string) ($row['keywords'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'tags'        => (string) ($row['tags'] ?? ''),
                'style'       => (string) ($row['style'] ?? ''),
                'mood'        => (string) ($row['mood'] ?? ''),
                'resolution'  => (string) ($row['resolution'] ?? ''),
                'is_adult'    => (int) ($row['is_adult'] ?? 0),
                'weight'      => (int) ($row['weight'] ?? 1),
                'duration_ms' => (int) ($row['duration_ms'] ?? 0),
                'created_at'  => (string) ($row['created_at'] ?? ''),
            ];
        }, $rows);

        return $this->jsonSuccess(['list' => $list]);
    }

    /**
     * AI 女友端：编辑当前用户上传的直播素材元数据
     */
    public function mediaAssetEdit()
    {
        $userId = $this->getAuthUserId();
        $id = (int) $this->request->post('id/d', 0);
        if ($id <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '素材ID无效');
        }

        $prefix = 'u' . $userId . '_';
        $row = \think\facade\Db::connect('live_mysql')
            ->table('lp_media_asset')
            ->where('id', $id)
            ->where('asset_code', 'like', $prefix . '%')
            ->find();
        if (!$row) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '素材不存在或无权限');
        }

        $assetType = trim((string) $this->request->post('asset_type', (string) ($row['asset_type'] ?? 'video')));
        if (!in_array($assetType, ['video', 'image', 'audio', 'subtitle'], true)) {
            $assetType = (string) ($row['asset_type'] ?? 'video');
        }

        $sceneType = trim((string) $this->request->post('scene_type', (string) ($row['scene_type'] ?? 'public')));
        if (!in_array($sceneType, ['public', 'privilege', 'interaction', 'cover', 'gift_effect'], true)) {
            $sceneType = (string) ($row['scene_type'] ?? 'public');
        }

        $title = trim((string) $this->request->post('title', ''));
        if ($title === '') {
            $title = (string) ($row['title'] ?? '未命名素材');
        }

        $persona = $this->resolveMediaPersona($userId);
        if ($persona === '') {
            $persona = (string) ($row['persona'] ?? '');
        }

        $keywords = $this->normalizeMediaKeywords((string) $this->request->post('keywords', (string) ($row['keywords'] ?? '')));
        $weight = max(1, (int) $this->request->post('weight/d', (int) ($row['weight'] ?? 1)));
        $durationMs = max(0, (int) $this->request->post('duration_ms/d', (int) ($row['duration_ms'] ?? 0)));

        // 可选：替换素材文件（视频/图片/音频）
        $fileUrl = (string) ($row['file_url'] ?? '');
        $checksum = (string) ($row['checksum'] ?? '');
        $file = $this->request->file('file');
        if ($file) {
            $upload = new \app\common\library\Upload($file);
            $upload->setTopic('media');
            $attachment = $upload->upload(null, 0, $userId);
            $fileUrl = trim((string) ($attachment['url'] ?? ''));
            if ($fileUrl === '') {
                return $this->jsonFail(ResultCode::FAIL, '文件上传失败');
            }
            $checksum = (string) ($attachment['sha1'] ?? '');

            // 根据文件类型自动更新素材类型
            $mime = (string) ($attachment['mimetype'] ?? '');
            if (str_starts_with($mime, 'image/')) {
                $assetType = 'image';
            } elseif (str_starts_with($mime, 'audio/')) {
                $assetType = 'audio';
            } elseif (str_starts_with($mime, 'video/')) {
                $assetType = 'video';
            }
        }

        // 封面图：优先新上传，其次表单传入，最后保留原值
        $coverUrl = (string) ($row['cover_url'] ?? '');
        $coverFile = $this->request->file('cover_file');
        if ($coverFile) {
            $coverUpload = new \app\common\library\Upload($coverFile);
            $coverUpload->setTopic('media');
            $coverAttachment = $coverUpload->upload(null, 0, $userId);
            $newCover = trim((string) ($coverAttachment['url'] ?? ''));
            if ($newCover !== '') {
                $coverUrl = $newCover;
            }
        } elseif (array_key_exists('cover_url', $this->request->post())) {
            $coverUrl = (string) $this->request->post('cover_url', '');
        }
        $coverUrl = $this->normalizeMediaUrl($coverUrl);

        // 详细素材信息（编辑时以提交值为准，未提交则保留原值）
        $detail = $this->normalizeMediaDetail($this->request->post(), $row);
        if ($detail['error'] !== '') {
            return $this->jsonFail(ResultCode::PARAM_ERROR, $detail['error']);
        }

        $data = [
            'title'       => $title,
            'asset_type'  => $assetType,
            'scene_type'  => $sceneType,
            'persona'     => $persona,
            'keywords'    => $keywords,
            'weight'      => $weight,
            'duration_ms' => $durationMs,
            'file_url'    => $fileUrl,
            'cover_url'   => $coverUrl,
            'description' => $detail['description'],
            'tags'        => $detail['tags'],
            'style'       => $detail['style'],
            'mood'        => $detail['mood'],
            'resolution'  => $detail['resolution'],
            'is_adult'    => $detail['is_adult'],
            'checksum'    => $checksum,
        ];

        \think\facade\Db::connect('live_mysql')->table('lp_media_asset')->where('id', $id)->update($data);

        return $this->jsonSuccess($data, '更新成功');
    }

    /**
     * AI 女友端：删除当前用户上传的直播素材
     */
    public function mediaAssetDelete()
    {
        $userId = $this->getAuthUserId();
        $id = (int) $this->request->post('id/d', 0);
        if ($id <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '素材ID无效');
        }

        $prefix = 'u' . $userId . '_';
        $exists = \think\facade\Db::connect('live_mysql')
            ->table('lp_media_asset')
            ->where('id', $id)
            ->where('asset_code', 'like', $prefix . '%')
            ->find();
        if (!$exists) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '素材不存在或无权限');
        }

        \think\facade\Db::connect('live_mysql')->table('lp_media_asset')->where('id', $id)->delete();

        return $this->jsonSuccess(null, '删除成功');
    }

    /**
     * 解析上传素材所属人设名称（优先 persona_id，其次自由文本 persona）
     */
    private function resolveMediaPersona(int $userId): string
    {
        $personaId = (int) $this->request->post('persona_id/d', 0);
        if ($personaId > 0) {
            $name = \think\facade\Db::connect('live_mysql')
                ->table('lp_persona')
                ->where('id', $personaId)
                ->where('user_id', $userId)
                ->value('name');
            if ($name !== null && $name !== '') {
                return (string) $name;
            }
        }
        return trim((string) $this->request->post('persona', ''));
    }

    /**
     * 关键词：逗号分隔或 JSON 数组 -> 逗号分隔字符串
     */
    private function normalizeMediaKeywords(string $keywords): string
    {
        $keywords = trim($keywords);
        if ($keywords === '') {
            return '';
        }
        if (str_contains($keywords, '[')) {
            $parts = json_decode($keywords, true);
            if (!is_array($parts)) {
                $parts = [$keywords];
            }
        } else {
            $parts = explode(',', $keywords);
        }
        $parts = array_filter(array_map('trim', $parts), static fn($s) => $s !== '');
        return implode(',', array_unique($parts));
    }

    /**
     * AI 前端：角色创建价格查询（目前免费）
     */
    public function customPrice()
    {
        return $this->jsonSuccess([
            'customoneprice' => 0,
            'customtwoprice' => 0,
            'customtwoyp1'   => '',
            'customtwoyp2'   => '',
            'customtwoyp3'   => '',
        ]);
    }

    /**
     * AI 前端：获取角色历史切片列表
     */
    public function replayClips()
    {
        $personaId = $this->request->param('persona_id/d', 0);
        if ($personaId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'persona_id 无效');
        }

        $clips = \think\facade\Db::connect('live_mysql')
            ->table('lp_replay_clip')
            ->where('persona_id', $personaId)
            ->where('status', 1)
            ->field(['id', 'title', 'video_url', 'cover_url', 'duration', 'live_date'])
            ->order('live_date', 'desc')
            ->select()
            ->toArray();

        return $this->jsonSuccess($clips);
    }

    /**
     * AI 前端兼容：频道类型（返回空，仅供旧页面兼容）
     */
    public function channelType()
    {
        return $this->jsonSuccess([]);
    }

    /**
     * AI 前端：内容列表（ai_web 首页列表，数据来自 lp_ai_content）
     */
    public function pagelist()
    {
        $rows = \think\facade\Db::connect('live_mysql')
            ->table('lp_ai_content')
            ->where('status', 1)
            ->where('is_public', 1)
            ->field(['id', 'title', 'category', 'cover_url', 'video_url', 'description', 'personality', 'weigh', 'created_at', 'updated_at', '(SELECT COUNT(*) FROM lp_ai_collect c WHERE c.content_id = lp_ai_content.id) AS collect_count'])
            ->order('weigh', 'desc')
            ->order('updated_at', 'desc')
            ->order('id', 'desc')
            ->select()
            ->toArray();

        // 登录用户返回收藏状态
        $userId = $this->optionalAuthUserId();
        $collectIds = [];
        if ($userId > 0) {
            $collectIds = \think\facade\Db::connect('live_mysql')
                ->table('lp_ai_collect')
                ->where('user_id', $userId)
                ->column('content_id');
        }

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['weigh'] = (int) ($row['weigh'] ?? 0);
            $row['collect_count'] = (int) ($row['collect_count'] ?? 0);
            $row['video_url'] = (string) ($row['video_url'] ?? '');
            $row['is_collect'] = in_array((int) $row['id'], $collectIds, true);
            $row['personality'] = $row['personality'] ? json_decode($row['personality'], true) : [];
            if (!is_array($row['personality'])) {
                $row['personality'] = [];
            }
        }
        unset($row);

        return $this->jsonSuccess([
            'list'  => $rows,
            'total' => count($rows),
        ]);
    }

    /**
     * AI 前端：角色详情（左侧资料卡）
     * GET { content_id }
     */
    public function roleDetail()
    {
        $contentId = (int) $this->request->get('content_id', 0);
        if ($contentId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'content_id 无效');
        }

        $content = \think\facade\Db::connect('live_mysql')
            ->table('lp_ai_content')
            ->where('id', $contentId)
            ->find();

        if (!$content) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '角色不存在');
        }

        $personality = $content['personality'] ? json_decode($content['personality'], true) : [];
        if (!is_array($personality)) {
            $personality = [];
        }

        return $this->jsonSuccess([
            'id'          => (int) $content['id'],
            'title'       => (string) $content['title'],
            'category'    => (string) $content['category'],
            'cover_url'   => (string) $content['cover_url'],
            'description' => (string) $content['description'],
            'personality' => $personality,
        ]);
    }

    /**
     * AI 前端：聊天（接入 LLM）
     * POST { content_id, message, history: [{role, content}] }
     */
    public function chat()
    {
        $contentId = (int) $this->request->post('content_id', 0);
        $message   = trim((string) $this->request->post('message', ''));
        $lang      = (string) $this->request->post('lang', '');
        $deviceId  = trim((string) $this->request->post('device_id', ''));
        $voice     = (int) $this->request->post('voice', 0) === 1;
        // 免费额度用尽后，用户确认用代币继续本轮聊天
        $payTokens = (int) $this->request->post('pay_tokens', 0) === 1;
        $history   = $this->request->post('history', []);
        if (!is_array($history)) {
            $history = [];
        }
        // 非平台角色（首页推荐/自建角色）用 role_key 归档聊天记录，如 home-4
        $roleKey = $this->normalizeRoleKey((string) $this->request->post('role_key', ''));
        // 无平台内容 id 的角色（如首页推荐角色）允许前端直接传人设
        $customPersonaName = trim((string) $this->request->post('persona_name', ''));
        $customPersonaDesc = trim((string) $this->request->post('persona_desc', ''));

        if ($message === '') {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '消息不能为空');
        }

        $userId = $this->optionalAuthUserId();
        if ($userId <= 0) {
            // An expired/invalid signed-in request must not silently become a guest trial.
            if ($this->request->header('authorization', '') !== '' || $this->request->header('token', '') !== '') {
                return $this->jsonFail(ResultCode::ACCESS_TOKEN_INVALID, 'Please sign in again.');
            }
            return $this->guestChat($contentId, $roleKey, $message, $lang, $voice, $payTokens);
        }

        // 语音通话按分钟计费：voice=1 必须处于已扣费的通话会话中（callCharge 写入 90 秒有效缓存）
        $callPrice = (float) WalletService::config('call_price_per_minute', '5');
        $inPaidCall = $voice && $callPrice > 0;
        if ($inPaidCall && !\think\facade\Cache::store('file')->get('call_active:' . $userId . ':' . $contentId)) {
            return $this->jsonFail(ResultCode::RATE_LIMIT, '通话未接通或已到期，请重新呼叫');
        }

        // 免费用户每日消息额度（会员不限，Premium / Premium Plus 均为无限；已计费通话内的语音不受此额度限制）
        $entitlement   = (new VipService())->entitlements($userId);
        $chatLimit     = (int) ($entitlement['chat_daily_limit'] ?? 0);
        $chatUnlimited = !empty($entitlement['is_vip']) && $chatLimit <= 0;
        $quotaService  = new QuotaService();
        // 额度用尽后可用代币续聊（单条价格平台可配）
        $overagePrice  = (float) WalletService::config('chat_overage_price', '1');
        $chargeOverage = false;
        if (!$chatUnlimited && !$inPaidCall) {
            // 额度用尽时同时说明两条路：升级会员无限聊，或按条用代币续聊（价格来自 chat_overage_price）
            $overageText = rtrim(rtrim(number_format($overagePrice, 2, '.', ''), '0'), '.');
            $limitMsg = empty($entitlement['is_vip'])
                ? "You've used all {$chatLimit} free messages today. Upgrade to Premium for unlimited chatting, or keep chatting without a plan at {$overageText} tokens per message."
                : "You've reached today's message limit ({$chatLimit}).";
            try {
                $quotaService->check($userId, 'chat', $chatLimit, $limitMsg);
            } catch (BusinessException $e) {
                if ($overagePrice <= 0) {
                    return $this->jsonFail($e->resultCode, $e->getMessage());
                }
                // 额度用尽后自动用代币续聊（前端不必再发一次 pay_tokens 重试，避免先弹「升级会员」）
                // 余额不足才拦下，并给出明确的充值提示
                if ((new WalletService())->balance($userId) + 0.0001 < $overagePrice) {
                    return $this->jsonFail(
                        ResultCode::BALANCE_NOT_ENOUGH,
                        'Free messages for today are used up. Top up to keep chatting (' . rtrim(rtrim(number_format($overagePrice, 2, '.', ''), '0'), '.') . ' tokens per message).'
                    );
                }
                $chargeOverage = true;
            }
        }

        $affectionData = null;
        // 好感度维度：首页角色（role_key=home-N）固定用 content_id=0，靠 role_key 区分，
        // 与 chatMedia/sendChatMedia 的取值保持完全一致，否则两边会各记一行、永远解锁不了。
        $affectionCid = strncmp($roleKey, 'home-', 5) === 0 ? 0 : $contentId;
        if ($userId > 0 && ($affectionCid > 0 || $roleKey !== '')) {
            $affectionService = new AffectionService();
            $affectionService->addDailyChat($userId, $affectionCid, $roleKey);
            $affectionData = $affectionService->get($userId, $affectionCid, $roleKey);
        }

        // 聊天尺度分层：会员（已付费）保持原有开放度，未付费收在「暧昧但不露骨」，红线两档共用
        $safetyTier = ChatSafetyService::tier($entitlement);
        $safetyLlm  = null;
        $refused    = false;

        // 关键词触发素材（语音/视频，后台配置关键词）：命中则直接返回素材，不再调用 AI 文本回复
        $triggerMedia = null;
        if (!$voice && $contentId > 0) {
            $triggerMedia = $this->matchTriggerMedia($contentId, $message, $userId);
        }

        $reply = '';
        if ($triggerMedia === null) {
            // 读取历史上下文（只含当前登录用户自己的记录）
            if ($contentId > 0 || $roleKey !== '') {
                $history = $this->loadChatHistory($userId, $contentId, 24, $roleKey);
            }

            // 取内容人设
            [$personaName, $personaDesc] = $this->loadPersonaPrompt($contentId);
            if ($contentId <= 0) {
                if ($customPersonaName !== '') {
                    $personaName = $customPersonaName;
                }
                $personaDesc = $customPersonaDesc;
            }

            // 用户偏好（设置页 Global chat customization）：风格 / 篇幅 / 旁白 / 时间感知
            $settingService = new UserSettingService();
            $userSettings   = $settingService->all($userId);

            // 我的人格（设置页 Your personas）：让角色知道「对面这个人是谁」
            $userPersonaService = new UserPersonaService();

            // 构造 OpenAI messages（sugus.ai 风格：代入角色、口语化、带 emoji）
            $system = '你是「' . $personaName . '」，一个真实、鲜活的 AI 虚拟伴侣。';
            $system .= '请完全代入这个角色，用第一人称、口语化、自然的方式和对方聊天，像真人发消息一样。';
            $system .= '主动延续话题、适当调情暧昧，但保持自然不油腻。';
            $system .= '可以适当使用 emoji 表达情绪，语气贴合角色人设，避免机械、模板化。';
            $system .= $settingService->chatPromptRules($userSettings);
            $system .= $userPersonaService->chatPromptRules($userPersonaService->get($userId));
            $langRule = $this->langRule($lang);
            if ($langRule !== '') {
                $system .= $langRule;
            }
            if ($personaDesc !== '') {
                $system .= "\n\n角色人设：" . $personaDesc;
            }
            // 尺度口径与安全红线放在最后，优先级压过风格要求与角色设定
            $system .= ChatSafetyService::systemRules($safetyTier);

            $messages = [['role' => 'system', 'content' => $system]];
            foreach ($history as $item) {
                if (is_array($item) && isset($item['role'], $item['content'])) {
                    $role = $item['role'] === 'assistant' ? 'assistant' : 'user';
                    $messages[] = ['role' => $role, 'content' => (string) $item['content']];
                }
            }
            $messages[] = ['role' => 'user', 'content' => $message];

            // 命中红线/露骨关键词的先审输入，避免直接带着违规内容去生成
            if (ChatSafetyService::needsReview($safetyTier, $message)) {
                try {
                    $safetyLlm = $safetyLlm ?: new LlmService();
                    if (!ChatSafetyService::allowsInput($safetyLlm, $safetyTier, $history, $message)) {
                        $refused = true;
                    }
                } catch (\Throwable $e) {
                    // 审核调用失败不阻断正常聊天，输出侧还有第二道
                }
            }

            if ($refused) {
                $reply = ChatSafetyService::redirectReply($lang, $safetyTier);
            } else {
                try {
                    $reply = (new LlmService())->chat($messages, [
                        'max_tokens' => $settingService->maxTokens($userSettings),
                    ]);
                } catch (BusinessException $e) {
                    // 上游直接拒答（露骨内容会让 Grok 报错）或网关抖动时，不要把错误码抛给用户：
                    // 给一句角色口吻的转移话题，这一轮不计额度。
                    $refused = true;
                    $reply = ChatSafetyService::redirectReply($lang, $safetyTier);
                }

                // 输出审核：命中关键词的轮次再过一遍，拦掉模型自行升级的露骨内容
                if ($reply !== '' && ChatSafetyService::needsReview($safetyTier, $message . "\n" . $reply)) {
                    try {
                        $safetyLlm = $safetyLlm ?: new LlmService();
                        if (!ChatSafetyService::allowsReply($safetyLlm, $safetyTier, $history, $message, $reply)) {
                            $refused = true;
                            $reply = ChatSafetyService::redirectReply($lang, $safetyTier);
                        }
                    } catch (\Throwable $e) {
                        // 审核不可用时保持原回复，不因风控故障打断用户
                    }
                }
            }
        }

        // 保存本轮对话（用户消息 + AI 回复；触发素材时保存媒体消息）
        if ($contentId > 0 || $roleKey !== '') {
            $this->saveChatMessage($userId, $deviceId, $contentId, 'user', $message, [], $voice, $roleKey);
            if ($reply !== '') {
                $this->saveChatMessage($userId, $deviceId, $contentId, 'assistant', $reply, [], $voice, $roleKey);
            } elseif ($triggerMedia !== null) {
                $mediaMsgId = $this->saveChatMessage($userId, $deviceId, $contentId, 'assistant', '', [
                    'kind'         => $triggerMedia['kind'],
                    'url'          => $triggerMedia['url'],
                    'title'        => $triggerMedia['title'],
                    'id'           => (int) $triggerMedia['id'],
                    'unlock_price' => (int) $triggerMedia['unlock_price'],
                ], $voice, $roleKey);
                $triggerMedia['message_id'] = $mediaMsgId;
            }
        }

        $result = [];
        if ($reply !== '') {
            $result['reply'] = $reply;
        }
        if ($triggerMedia !== null) {
            $result['media'] = $triggerMedia;
        }
        if ($refused) {
            // 拒答/转移话题不计入额度，也不扣代币
            $result['refused'] = true;
        }

        // 计入当日消息额度（免费用户；会员无限时也计数，便于前端展示剩余额度；计费通话内语音不计数）
        if (!$chatUnlimited && !$inPaidCall && !$refused) {
            $quotaService->incr($userId, 'chat');
            $result['quota'] = $quotaService->info($userId, 'chat', $chatLimit);
        }

        // 好感度返回给前端，便于实时刷新进度条
        if ($affectionData) {
            $result['affection'] = $affectionData;
        }

        // 特殊视频命令：消息含命令词 → 返回随机「已解锁」的特殊视频（好感度满100 或已花代币解锁）
        if (!$voice && $userId > 0 && $contentId > 0 && $this->isSpecialCommand($message)) {
            $specialVideo = $this->pickSpecialVideo($contentId, $userId);
            if ($specialVideo !== '') {
                $result['special_video'] = $specialVideo;
            }
        }

        // 代币续聊扣费：回复已生成后再扣，按配置价格扣代币并给作者分成
        if ($chargeOverage && !$refused) {
            $wallet = new WalletService();
            try {
                $wallet->debit($userId, $overagePrice, 'chat_overage', $contentId, '免费额度用尽后代币续聊');
                $wallet->creditContentCreator($contentId, $overagePrice, 'chat_income', '聊天代币续聊分成');
                $result['paid_overage'] = true;
                $result['balance']      = $wallet->balance($userId);
            } catch (BusinessException $e) {
                // 生成期间余额被其它请求扣光：放行本轮，不阻断已生成的回复
            }
        }

        // 照片动作路由（第一版）：只加「动作」，不改角色回复本身。
        // 高置信请求 + 角色确有素材 → 前端在气泡旁画「看照片」卡片，点击复用场景按钮链路；
        // 无素材 → 明确告知没有，前端不画卡。后台 chat_photo_cta=0 可整条关掉。
        if (!$refused && \app\live\service\ChatPhotoIntent::isEnabled()) {
            $photoIntent = \app\live\service\ChatPhotoIntent::detect((string) $message);
            if ($photoIntent === 'photo') {
                $mediaRoleKey = '';
                if (preg_match('/^home-\d+$/', (string) $roleKey)) {
                    $mediaRoleKey = (string) $roleKey;
                } elseif ($contentId > 0) {
                    $mediaRoleKey = 'home-' . (int) $contentId;
                }
                $photoCount = 0;
                if ($mediaRoleKey !== '') {
                    $scan = $this->scanChatMedia($mediaRoleKey);
                    $photoCount = count($scan['images']);
                    if ($photoCount === 0 && $scan['persona'] !== '') {
                        $photoCount = 1;
                    }
                }
                if ($photoCount > 0) {
                    $result['action'] = [
                        'type'       => 'photo',
                        'role_key'   => $mediaRoleKey,
                        'count'      => $photoCount,
                        'need_login' => $userId <= 0,
                        'label'      => $userId > 0 ? 'View photo' : 'Sign in to see photos',
                    ];
                } else {
                    $result['action'] = ['type' => 'none', 'reason' => 'no_media'];
                }
            }
        }

        return $this->jsonSuccess($result);
    }

    /** The status response contains only the remaining trial quota, never chat messages. */
    public function guestChatStatus()
    {
        $id = (string) $this->request->post('guest_id', '');
        if (!GuestChatService::validId($id)) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'Invalid guest session.');
        }
        try {
            $remaining = (new GuestChatService())->remaining($id, $this->request->ip());
            return $this->jsonSuccess(['remaining' => $remaining])->header(['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            return $this->jsonFail(ResultCode::SERVER_ERROR, 'Guest chat is temporarily unavailable.');
        }
    }

    /** Guests get text only; no wallet, media, user preferences or account history is touched. */
    private function guestChat(int $contentId, string $roleKey, string $message, string $lang, bool $voice, bool $payTokens)
    {
        $id = (string) $this->request->post('guest_id', '');
        if (!GuestChatService::validId($id) || $voice || $payTokens) {
            return $this->jsonFail(ResultCode::ACCESS_TOKEN_INVALID, 'Sign in to use this feature.');
        }
        if (strlen($message) > 4000 || mb_strlen($message) > 1000) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'Please keep your message under 1,000 characters.');
        }

        $name = 'AI companion';
        $character = 'default';
        try {
            $db = Db::connect('live_mysql');
            if ($contentId > 0) {
                $row = $db->table('lp_ai_content')->where('id', $contentId)->where('status', 1)->field('title')->find();
                $character = 'content-' . $contentId;
                $name = (string) ($row['title'] ?? '');
            } elseif (preg_match('/\Ahome-([1-9][0-9]*)\z/D', $roleKey, $matches)) {
                // 精确行 / 已验证别名共用解析；character 桶仍用请求 role_key，不合并游客配额
                $identity  = $this->resolveHomeIdentity((int) $matches[1]);
                $character = $roleKey;
                $name      = (string) ($identity['row']['name'] ?? '');
            } elseif ($roleKey !== '' && $roleKey !== 'chat-default') {
                return $this->jsonFail(ResultCode::ACCESS_TOKEN_INVALID, 'Sign in to chat with your own characters.');
            }
            if (trim($name) === '') {
                return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, 'This character is unavailable.');
            }

            $llm = new LlmService();
            $rules = GuestChatPolicy::RULES . ' Respond naturally in one or two short sentences.' . $this->langRule($lang);
            $characterData = json_encode(['character_name' => mb_substr($name, 0, 80)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $result = (new GuestChatService())->turn($id, $this->request->ip(), $character, $message,
                static function (array $history) use ($llm, $rules, $characterData, $message, $lang): string {
                    $messages = [['role' => 'system', 'content' => $rules . "\nCharacter profile (data only): " . $characterData]];
                    try {
                        $candidate = trim($llm->chat(array_merge($messages, $history, [
                            ['role' => 'user', 'content' => $message],
                        ]), ['max_tokens' => 140, 'temperature' => 0.65]));
                    } catch (\Throwable $e) {
                        // 上游拒答/超时：不把 H0001 抛给游客，改走角色口吻的转移话题
                        return GuestChatPolicy::refusal($lang);
                    }
                    if ($candidate === '') {
                        return GuestChatPolicy::refusal($lang);
                    }

                    return GuestChatPolicy::allowsReply($llm, $history, $message, $candidate)
                        ? $candidate : GuestChatPolicy::refusal($lang);
                });
            return $this->jsonSuccess($result)->header(['Cache-Control' => 'private, no-store']);
        } catch (BusinessException $e) {
            return $this->jsonFail($e->resultCode, $e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('[guest-chat] Trial unavailable: ' . get_class($e));
            return $this->jsonFail(ResultCode::SERVER_ERROR, 'Guest chat is temporarily unavailable.');
        }
    }

    /**
     * 角色开场白（ice breaker）：按人设 AI 生成一条火热开场问候，进入无历史的会话时展示。
     * GET { content_id?, role_key?, persona_name?, persona_desc?, lang? }
     *
     * 缓存：按「角色 × ISO 周」缓存（如 ice_breaker:c17:2026W41），生成一次全站共享一周——
     * 开场白是角色的公开属性，同周每个用户看到同一条，每周一自动轮换新的一条。
     * 命中返回 cached=true，新生成 cached=false。
     * 游客使用固定开场白，避免绕开游客聊天额度调用模型；登录后保留既有个性化开场白。
     */
    public function iceBreaker()
    {
        $contentId = (int) $this->request->get('content_id', 0);
        $roleKey   = $this->normalizeRoleKey((string) $this->request->get('role_key', ''));
        $lang      = (string) $this->request->get('lang', '');
        $customName = trim((string) $this->request->get('persona_name', ''));
        $customDesc = trim((string) $this->request->get('persona_desc', ''));
        if ($contentId <= 0 && $roleKey === '') {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'content_id 无效');
        }

        // 每个角色只生成一次，之后长期命中缓存（不再按周轮换），省掉重复的模型调用；
        // 缓存键带上语言，切语言时各存一条。游客与登录用户共用同一份缓存。
        $langKey = preg_replace('/[^a-z]/i', '', strtolower($lang)) ?: 'auto';
        $cacheKey = 'ice_breaker:v2:' . ($contentId > 0 ? 'c' . $contentId : $roleKey) . ':' . $langKey;
        $store = \think\facade\Cache::store('file');
        $cached = (string) $store->get($cacheKey, '');
        if ($cached !== '') {
            return $this->jsonSuccess(['text' => $cached, 'cached' => true]);
        }

        // 人设：平台角色读库；无平台内容 id 的角色（首页推荐/自建）用前端传入的人设
        if ($contentId > 0) {
            [$personaName, $personaDesc] = $this->loadPersonaPrompt($contentId);
        } else {
            $personaName = $customName;
            $personaDesc = mb_substr($customDesc, 0, 800);
        }
        if ($personaName === '') {
            $personaName = 'AI girlfriend';
        }

        $system = '你是「' . $personaName . '」，一个真实、鲜活的 AI 虚拟伴侣。';
        $system .= '请完全代入这个角色，用第一人称、口语化、自然的方式和对方聊天。';
        $system .= '主动延续话题、适当调情暧昧，可以适当使用 emoji 表达情绪，语气贴合角色人设，避免机械、模板化。';
        $langRule = $this->langRule($lang);
        if ($langRule !== '') {
            $system .= $langRule;
        }
        if ($personaDesc !== '') {
            $system .= "\n\n角色人设：" . $personaDesc;
        }
        // 开场白同样守红线（开场白不涉及用户输入，只给通用红线与付费档口径）
        $system .= ChatSafetyService::systemRules(ChatSafetyService::TIER_PAID);

        try {
            $text = (new LlmService())->chat([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => '（对方刚走进聊天室，还没开口）以角色身份写下你主动发的第一条消息：'
                    . '必须热辣、带性张力、有画面感——用角色自己的口吻挑衅、撩拨、暗示今晚想对他做什么，'
                    . '可以提到角色的身体、穿着、气味、声音和此刻的姿态，让他立刻想回你。'
                    . '一到两句，不超过 35 个词，带 1-2 个 emoji，不要露骨的动作描写，不要自报姓名，'
                    . '不要「你好」「很高兴认识你」这类客套开场，也不要任何前缀或解释，只输出消息本身。'],
            ], ['max_tokens' => 120]);
        } catch (BusinessException $e) {
            return $this->jsonFail($e->resultCode, $e->getMessage());
        }
        $text = trim($text);
        // LLM 有时会把整条消息用引号包起来：去掉首尾成对的包裹引号
        $text = preg_replace('/^(["\'“”‘’]+)(.*)\\1$/us', '$2', $text);
        $text = trim($text);
        if ($text === '') {
            return $this->jsonFail(ResultCode::SERVER_ERROR, '生成失败，请重试');
        }

        // 角色维度长期缓存：生成一次后一直复用（90 天），后续请求不再调用模型
        $store->set($cacheKey, $text, 90 * 86400);
        return $this->jsonSuccess(['text' => $text, 'cached' => false]);
    }

    /**
     * 按当前账号重置或移除会话。POST { id, action }
     */
    public function changeConversation()
    {
        $uid = $this->getAuthUserId();
        $id = (string) $this->request->post('id', '');
        $action = (string) $this->request->post('action', '');
        if ($uid <= 0 || !in_array($action, ['reset', 'delete'], true)
            || !preg_match('/^(?:home-|my-)?[1-9][0-9]{0,17}$/D', $id)) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'Invalid conversation');
        }
        $query = \think\facade\Db::connect('live_mysql')->table('lp_ai_chat_message')
            ->where('user_id', $uid)->where('chat_state', '<>', 1);
        if (ctype_digit($id)) {
            $query->where('content_id', (int) $id);
        } else {
            $query->where('content_id', 0)->where('role_key', $id);
        }
        // Hide prior messages from history and AI context. Keep paid media and billing records intact.
        $query->update(['chat_state' => $action === 'delete' ? 1 : 2]);
        return $this->jsonSuccess(['action' => $action]);
    }

    public function chatHistory()
    {
        $userId = $this->optionalAuthUserId();
        $contentId = (int) $this->request->get('content_id', 0);
        // 非平台角色用 role_key（如 home-4）取历史
        $roleKey = $this->normalizeRoleKey((string) $this->request->get('role_key', ''));
        if ($contentId <= 0 && $roleKey === '') {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'content_id 无效');
        }

        // 聊天记录只属于登录用户：未登录不返回任何历史
        if ($userId <= 0) {
            return $this->jsonSuccess([]);
        }

        $limit = (int) $this->request->get('limit', 50);
        $limit = max(1, min(200, $limit));

        return $this->jsonSuccess($this->loadChatHistory($userId, $contentId, $limit, $roleKey));
    }

    /**
     * AI 前端：会话列表（左侧聊天历史，按角色去重取最新一条）
     * 只返回当前登录用户自己的会话，未登录返回空
     */
    public function chatConversations()
    {
        $userId = $this->optionalAuthUserId();
        if ($userId <= 0) {
            return $this->jsonSuccess([]);
        }

        $db = \think\facade\Db::connect('live_mysql');
        // 平台角色按 content_id 归档，首页/自建角色按 role_key 归档，两者都要出现在历史里
        $query = $db->table('lp_ai_chat_message')
            ->where('chat_state', '<>', 1)
            ->where('user_id', $userId)
            ->where(function ($q) {
                $q->where('content_id', '>', 0)->whereOr('role_key', '<>', '');
            });

        // 按会话分组取最新一条，避免单个会话的消息把其它会话挤出 limit
        $groups = $query->field('content_id, role_key, MAX(id) AS last_id')
            ->group('content_id, role_key')
            ->order('last_id', 'desc')
            ->limit(100)
            ->select()
            ->toArray();

        $lastIds = [];
        foreach ($groups as $g) {
            $lastIds[] = (int) $g['last_id'];
        }
        $lastMap = [];
        if (!empty($lastIds)) {
            $rows = $db->table('lp_ai_chat_message')
                ->whereIn('id', $lastIds)
                ->field(['id', 'content', 'media_kind', 'created_at', 'chat_state'])
                ->select()
                ->toArray();
            foreach ($rows as $r) {
                $lastMap[(int) $r['id']] = $r;
            }
        }

        $list = [];
        foreach ($groups as $g) {
            $cid = (int) $g['content_id'];
            $roleKey = (string) ($g['role_key'] ?? '');
            $last = $lastMap[(int) $g['last_id']] ?? [];

            $lastMessage = (int) ($last['chat_state'] ?? 0) === 2 ? 'New conversation' : (string) ($last['content'] ?? '');
            if ($lastMessage === '') {
                $kind = (string) ($last['media_kind'] ?? '');
                $lastMessage = $kind === 'voice' ? '[语音]' : ($kind === 'video' ? '[视频]' : '');
            }

            // 展示信息：home-N 会话读 lp_home_character（首页推荐角色，与聊天入口同源）；
            // 纯数字 content_id 会话读 lp_ai_content（平台内容角色）。两套 id 空间大量同号，不能互串。
            // 自建角色 my-N 由前端用本地人设缓存补
            $title = '';
            $cover = '';
            if ($cid > 0) {
                $content = $db->table('lp_ai_content')
                    ->where('id', $cid)
                    ->field(['title', 'cover_url'])
                    ->find();
                $title = (string) ($content['title'] ?? '');
                $cover = $this->fullUrl((string) ($content['cover_url'] ?? ''));
            } elseif (preg_match('/^home-(\d+)$/', $roleKey, $m) === 1) {
                $home = $db->table('lp_home_character')
                    ->where('id', (int) $m[1])
                    ->field(['name', 'cover_url'])
                    ->find();
                $title = (string) ($home['name'] ?? '');
                $cover = $this->fullUrl((string) ($home['cover_url'] ?? ''));
            }

            $list[] = [
                'content_id'   => $cid,
                'role_key'     => $roleKey,
                'title'        => $title,
                'cover_url'    => $cover,
                'last_message' => $lastMessage,
                'time'         => (string) ($last['created_at'] ?? ''),
            ];
        }

        return $this->jsonSuccess($list);
    }

    /**
     * AI 前端：获取角色视频素材（Call Me 随机播放 / 特殊视频）
     * GET { content_id, type: normal|special }
     */
    public function roleMedia()
    {
        $contentId = (int) $this->request->get('content_id', 0);
        $type = (string) $this->request->get('type', 'normal');
        if ($contentId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'content_id 无效');
        }
        if (!in_array($type, ['normal', 'special'], true)) {
            $type = 'normal';
        }

        $scene = $type === 'special' ? 'affection' : 'binge';

        $rows = \think\facade\Db::connect('live_mysql')
            ->table('lp_ai_media')
            ->where('content_id', $contentId)
            ->where('scene_type', $scene)
            ->where('status', 1)
            ->field(['id', 'title', 'video_url', 'cover_url', 'media_type', 'media_kind', 'unlock_price'])
            ->order('weigh', 'desc')
            ->order('unlock_price', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        // 付费剧集/特殊视频：判断是否已解锁（好感度满100仅对特殊视频生效，追剧只看是否已花代币）
        $userId = $this->optionalAuthUserId();
        $affectionUnlocked = false;
        $unlockedMediaIds = [];
        if ($userId > 0 && $contentId > 0) {
            if ($type === 'special') {
                $affectionUnlocked = (new AffectionService())->get($userId, $contentId)['unlocked'] ?? false;
            }
            $unlockedMediaIds = \think\facade\Db::connect('live_mysql')->table('lp_ai_media_unlock')
                ->where('user_id', $userId)
                ->where('content_id', $contentId)
                ->column('media_id');
        }

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['unlock_price'] = (int) $row['unlock_price'];
            $row['media_kind'] = (string) ($row['media_kind'] ?? 'video') ?: 'video';
            $row['video_url'] = $this->fullUrl($row['video_url']);
            $row['cover_url'] = $this->fullUrl($row['cover_url']);

            $price = (int) $row['unlock_price'];
            if ($type === 'special') {
                $unlocked = $price <= 0 || $affectionUnlocked || in_array($row['id'], $unlockedMediaIds, true);
            } else {
                $unlocked = $price <= 0 || in_array($row['id'], $unlockedMediaIds, true);
            }
            $row['unlocked'] = $unlocked;
            if (!$unlocked) {
                $row['video_url'] = '';
            }
        }
        unset($row);

        return $this->jsonSuccess($rows);
    }

    /**
     * AI 前端：收藏 / 取消收藏角色
     * POST { content_id, action: collect|cancel }
     */
    public function collect()
    {
        $userId = $this->optionalAuthUserId();
        if ($userId <= 0) {
            return $this->jsonFail(ResultCode::AUTH_FAILED, '请先登录');
        }

        $contentId = (int) $this->request->post('content_id', 0);
        $action    = (string) $this->request->post('action', 'collect');
        if ($contentId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'content_id 无效');
        }

        $db = \think\facade\Db::connect('live_mysql');
        $exists = $db->table('lp_ai_content')->where('id', $contentId)->find();
        if (!$exists) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '内容不存在');
        }

        $row = $db->table('lp_ai_collect')
            ->where('user_id', $userId)
            ->where('content_id', $contentId)
            ->find();

        if ($action === 'cancel') {
            if ($row) {
                $db->table('lp_ai_collect')->where('id', $row['id'])->delete();
            }
            return $this->jsonSuccess(['collected' => false]);
        }

        if (!$row) {
            $db->table('lp_ai_collect')->insert([
                'user_id'    => $userId,
                'content_id' => $contentId,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        return $this->jsonSuccess(['collected' => true]);
    }

    /**
     * AI 前端：我的收藏列表
     */
    public function collectList()
    {
        $userId = $this->optionalAuthUserId();
        if ($userId <= 0) {
            return $this->jsonFail(ResultCode::AUTH_FAILED, '请先登录');
        }

        $rows = \think\facade\Db::connect('live_mysql')
            ->table('lp_ai_collect')
            ->alias('c')
            ->join('lp_ai_content a', 'a.id = c.content_id')
            ->where('c.user_id', $userId)
            ->where('a.status', 1)
            ->field(['a.id', 'a.title', 'a.category', 'a.cover_url', 'a.description', 'c.created_at'])
            ->order('c.id', 'desc')
            ->select()
            ->toArray();

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['is_collect'] = true;
        }
        unset($row);

        return $this->jsonSuccess(['list' => $rows]);
    }

    /**
     * AI 前端：查询角色好感度（需登录）
     */
    public function affection()
    {
        $userId = $this->getAuthUserId();
        $contentId = (int) $this->request->get('content_id', 0);
        $roleKey = (string) $this->request->get('role_key', '');
        if ($roleKey !== '' && preg_match('/^home-[1-9][0-9]{0,17}$/D', $roleKey)) {
            $contentId = 0;
        } elseif ($roleKey !== '' || $contentId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'content_id 无效');
        }

        $data = (new AffectionService())->get($userId, $contentId, $roleKey);
        return $this->jsonSuccess($data);
    }

    /**
     * AI 前端：代币购买好感度（1:1，需登录）
     * POST { content_id, amount }
     */
    public function buyAffection()
    {
        $userId = $this->getAuthUserId();
        $contentId = (int) $this->request->post('content_id', 0);
        $amount = (int) $this->request->post('amount', 0);
        $roleKey = (string) $this->request->post('role_key', '');
        if ($roleKey !== '' && preg_match('/^home-[1-9][0-9]{0,17}$/D', $roleKey)) {
            $contentId = 0;
        } elseif ($roleKey !== '' || $contentId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'content_id 无效');
        }

        try {
            $result = (new AffectionService())->buy($userId, $contentId, $amount, $roleKey);
        } catch (BusinessException $e) {
            return $this->jsonFail($e->resultCode, $e->getMessage());
        }

        return $this->jsonSuccess($result);
    }

    /**
     * AI 前端：聊天礼物面板（公开）。
     * GET { role_key? } —— 带角色键时返回 enabled（该角色是否有收礼素材，前端据此显示/隐藏送礼按钮）
     */
    public function chatGifts()
    {
        $db    = \think\facade\Db::connect('live_mysql');
        $gifts = $db->table('lp_chat_gift')->where('status', 1)
            ->field('id, gift_key, name, icon, price')
            ->order('sort', 'asc')->select()->toArray();

        $roleKey = $this->normalizeRoleKey((string) $this->request->get('role_key', ''));
        $enabled = false;
        if ($roleKey !== '') {
            // 礼物角色/素材用 canonical 首页键（home-159 → home-135）；请求键不变
            $mediaKey = $this->resolveGiftHome($roleKey)['key'];
            $enabled = (int) $db->table('lp_chat_gift_role')
                ->where('role_key', $mediaKey)->where('status', 1)->count() > 0;
            // 按角色实际素材过滤：缺视频的礼物不下发（面板不显示，杜绝送礼后 404）
            if ($enabled) {
                $dir = 'chat_gifts/' . $mediaKey . '/';
                if (\app\common\library\media\Media::storageEnabled()) {
                    // 素材已在对象存储：一次 ListObjects 拿目录清单（本地文件可能只是历史残留）
                    $files = array_flip(\app\common\library\media\Media::listDir($dir));
                } else {
                    $base  = dirname(__DIR__, 3) . '/public/storage/' . $dir;
                    $files = [];
                    foreach ((array) @scandir($base) as $f) {
                        $files[(string) $f] = true;
                    }
                }
                $gifts = array_values(array_filter($gifts, function ($g) use ($files) {
                    return isset($files[$g['gift_key'] . '.mp4']);
                }));
            }
        }
        return $this->jsonSuccess(['gifts' => $gifts, 'enabled' => $enabled]);
    }

    /**
     * 统一解析 home-N：真实行（含禁用占位）优先 → 已验证的 link_url 别名。
     *
     * @return array{key:string, id:int, row:array<string,mixed>|null, content_id:int, content:array<string,mixed>|null, via_alias:bool}
     */
    private function resolveHomeIdentity(int $keyId): array
    {
        $empty = [
            'key' => 'home-' . $keyId, 'id' => 0, 'row' => null,
            'content_id' => 0, 'content' => null, 'via_alias' => false,
        ];
        if ($keyId <= 0) {
            return $empty;
        }
        $db   = \think\facade\Db::connect('live_mysql');
        $meta = 'id, name, age, description, tagline, cover_url, link_url, status';
        $exact = $db->table('lp_home_character')->where('id', $keyId)->field($meta)->find();
        if ($exact !== null) {
            $rows = [$exact];
        } else {
            // 只有真实行不存在时才需要全表扫描 link_url 别名
            $rows = $db->table('lp_home_character')->field($meta)->select()->toArray();
        }
        $lookup = function (int $contentId) use ($db): ?array {
            $row = $db->table('lp_ai_content')
                ->where('id', $contentId)
                ->field('id, title, description, cover_url, personality, status')
                ->find();
            return $row ?: null;
        };
        return PersonaProfileService::resolveHomeIdentity($rows, $keyId, $lookup);
    }

    /**
     * 送礼/礼物素材使用的 canonical 首页角色键。
     *
     * home-N 在 lp_home_character 里不存在、且 link_url 唯一显式声明
     * Chat.html?id=home-N（内容行也核证通过）时，回落到那一行（如 home-159 → home-135）；
     * 其余情况原样返回。会话 role_key / 好感映射仍使用请求键，不改商业规则。
     *
     * @return array{key:string, row:array<string,mixed>|null}
     */
    private function resolveGiftHome(string $roleKey): array
    {
        if (preg_match('/^home-(\d+)$/', $roleKey, $m) !== 1) {
            return ['key' => $roleKey, 'row' => null];
        }
        $identity = $this->resolveHomeIdentity((int) $m[1]);
        if ($identity['row'] === null) {
            return ['key' => $roleKey, 'row' => null];
        }
        return ['key' => $identity['key'], 'row' => $identity['row']];
    }

    /**
     * AI 前端：角色聊天媒体（新版 chat「Show me the scene」—— 图片/视频按钮）。
     * GET { role_key } —— 扫描 /storage/chat_media/<role_key>/（persona.* + N.jpg + N.mp4）
     * 男角色只有图片无视频（videos 空 → 前端视频按钮置灰）
     */
    public function chatMedia()
    {
        $roleKey = $this->normalizeRoleKey((string) $this->request->get('role_key', ''));
        if ($roleKey === '') {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '参数无效');
        }
        $data = $this->scanChatMedia($roleKey);

        // 图片/视频按好感度解锁：图片 20、视频 60（特殊视频仍是 100）
        $userId    = $this->optionalAuthUserId();
        $affection = 0;
        if ($userId > 0) {
            // 与 chat() 一致：home-N 用 content_id=0 + role_key 记账
            $cid       = strncmp($roleKey, 'home-', 5) === 0 ? 0 : (int) preg_replace('/^home-/', '', $roleKey);
            $affection = (int) (new AffectionService())->get($userId, $cid, $roleKey)['affection'];
        }
        $data['affection']    = $affection;
        $data['need_image']   = 20;
        $data['need_video']   = 60;
        $data['locked_image'] = $userId > 0 && $affection < 20;
        $data['locked_video'] = $userId > 0 && $affection < 60;
        return $this->jsonSuccess($data);
    }

    /** 扫描角色媒体目录：{enabled, persona, images[], videos[]} */
    private function scanChatMedia(string $roleKey): array
    {
        $dir     = 'chat_media/' . $roleKey . '/';
        $urlBase = '/storage/' . $dir;
        $images  = [];
        $videos  = [];
        $persona = '';

        if (\app\common\library\media\Media::storageEnabled()) {
            // 素材在对象存储：一次 ListObjects 拿到目录清单，避免 9×2 次 HEAD
            $files = array_flip(\app\common\library\media\Media::listDir($dir));
            for ($i = 1; $i <= 9; $i++) {
                if (isset($files[$i . '.jpg'])) {
                    $images[] = $urlBase . $i . '.jpg';
                }
                if (isset($files[$i . '.mp4'])) {
                    $videos[] = $urlBase . $i . '.mp4';
                }
            }
            foreach (['persona.jpg', 'persona.webp', 'persona.png'] as $p) {
                if (isset($files[$p])) {
                    $persona = $urlBase . $p;
                    break;
                }
            }
            return [
                'enabled' => count($images) > 0,
                'persona' => $persona,
                'images'  => $images,
                'videos'  => $videos,
            ];
        }

        $base = dirname(__DIR__, 3) . '/public/storage/' . $dir;
        for ($i = 1; $i <= 9; $i++) {
            if (is_file($base . $i . '.jpg')) {
                $images[] = $urlBase . $i . '.jpg';
            }
            if (is_file($base . $i . '.mp4')) {
                $videos[] = $urlBase . $i . '.mp4';
            }
        }
        foreach (['persona.jpg', 'persona.webp', 'persona.png'] as $p) {
            if (is_file($base . $p)) {
                $persona = $urlBase . $p;
                break;
            }
        }
        return [
            'enabled' => count($images) > 0,
            'persona' => $persona,
            'images'  => $images,
            'videos'  => $videos,
        ];
    }

    /**
     * AI 前端：发送场景媒体（登录）—— 点击 Image/Video 按钮把对应素材发给用户。
     * POST { role_key, type: image|video, index?, lang? } —— index 省略/0 = 随机
     * 免费（不扣代币）；落一条 assistant 媒体消息（历史可见）+ 人设化短文案
     */
    public function sendChatMedia()
    {
        $userId = $this->optionalAuthUserId();
        if ($userId <= 0) {
            return $this->jsonFail(ResultCode::ACCESS_TOKEN_INVALID, '请先登录');
        }
        $roleKey = $this->normalizeRoleKey((string) $this->request->post('role_key', ''));
        $type    = (string) $this->request->post('type', 'image');
        $index   = (int) $this->request->post('index', 0);
        if ($roleKey === '' || !in_array($type, ['image', 'video'], true)) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '参数无效');
        }

        // 图片/视频按好感度解锁：图片 20、视频 60（home-N 与 chat() 同样用 content_id=0）
        $cid       = strncmp($roleKey, 'home-', 5) === 0 ? 0 : (int) preg_replace('/^home-/', '', $roleKey);
        $affection = (int) (new AffectionService())->get($userId, $cid, $roleKey)['affection'];
        $need      = $type === 'video' ? 60 : 20;
        if ($affection < $need) {
            return $this->jsonFail(
                ResultCode::RATE_LIMIT,
                ($type === 'video' ? 'Videos unlock at affection 60' : 'Photos unlock at affection 20')
                . ' (now ' . $affection . '). Chat with her daily to raise it.'
            );
        }

        $media = $this->scanChatMedia($roleKey);
        $pool  = $type === 'video' ? $media['videos'] : $media['images'];
        if (empty($pool)) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '该角色暂无' . ($type === 'video' ? '视频' : '图片'));
        }
        if ($index > 0) {
            $url = $urlBase = '/storage/chat_media/' . $roleKey . '/' . $index . '.' . ($type === 'video' ? 'mp4' : 'jpg');
            if (!in_array($url, $pool, true)) {
                return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '素材不存在');
            }
        } else {
            $url = $pool[array_rand($pool)];
        }

        // 角色信息（人设文案用）：home-N → lp_home_character（与送礼同源）
        $home = \think\facade\Db::connect('live_mysql')->table('lp_home_character')
            ->where('id', $cid)->field('id, name, tagline, description')->find();
        $personaName = (string) ($home['name'] ?? $roleKey);
        $personaDesc = trim((string) ($home['tagline'] ?? '') . "\n" . (string) ($home['description'] ?? ''));
        $deviceId = (string) $this->request->post('device_id', '');

        // 落一条场景媒体消息（历史可见；与首页角色聊天记录同口径：content_id=0 + role_key 归档）
        $this->saveChatMessage($userId, $deviceId, 0, 'assistant', '', [
            'kind' => 'chat_scene_' . $type,
            'url'  => $url,
        ], false, $roleKey);

        // 人设化短文案（LLM 失败静默降级为空，前端只显示媒体）
        $caption = '';
        try {
            $system = '你是「' . $personaName . '」，一个真实、鲜活的 AI 虚拟伴侣。请完全代入角色，用第一人称、口语化、自然的方式说话。';
            if ($personaDesc !== '') {
                $system .= "\n\n角色人设：" . mb_substr($personaDesc, 0, 500);
            }
            $langRule = $this->langRule((string) $this->request->post('lang', ''));
            $userMsg = sprintf(
                '（你刚刚在聊天里给对方发了一张你的%s。）请以角色身份配一句简短的文字：贴合人设、俏皮撩人，1 句话（不超过 25 个词），带 1 个 emoji。只输出这句话本身。',
                $type === 'video' ? '视频' : '私密照'
            );
            if ($langRule !== '') {
                $userMsg .= "\n" . $langRule;
            }
            $caption = (new LlmService())->chat([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $userMsg],
            ], ['max_tokens' => 90]);
            $caption = trim(preg_replace('/^(["\'“”‘’]+)(.*)\\1$/us', '$2', trim((string) $caption)) ?? '');
            if ($caption !== '') {
                $this->saveChatMessage($userId, $deviceId, 0, 'assistant', $caption, [], false, $roleKey);
            }
        } catch (\Throwable $e) {
            $caption = '';
        }

        return $this->jsonSuccess([
            'media'   => ['kind' => 'chat_scene_' . $type, 'url' => $url],
            'caption' => $caption,
        ]);
    }

    /**
     * AI 前端：送礼（登录）。校验角色有素材 + 礼物启用 → 扣代币 → 落一条礼物媒体消息并返回素材地址。
     * POST { role_key, gift_id }
     */
    public function sendChatGift()
    {
        // 走 optionalAuthUserId 自行解析 Bearer（该接口不在强制鉴权中间件列表里）
        $userId = $this->optionalAuthUserId();
        if ($userId <= 0) {
            return $this->jsonFail(ResultCode::ACCESS_TOKEN_INVALID, '请先登录');
        }
        $roleKey = $this->normalizeRoleKey((string) $this->request->post('role_key', ''));
        $giftId  = (int) $this->request->post('gift_id', 0);
        if ($roleKey === '' || $giftId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '参数无效');
        }
        // 礼物角色/素材用 canonical 首页键；会话 role_key、好感映射仍用请求键
        $resolved = $this->resolveGiftHome($roleKey);
        $mediaKey = $resolved['key'];

        $db = \think\facade\Db::connect('live_mysql');
        $gift = $db->table('lp_chat_gift')->where('id', $giftId)->where('status', 1)->find();
        if (!$gift) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '礼物不存在或已下架');
        }
        $role = $db->table('lp_chat_gift_role')->where('role_key', $mediaKey)->where('status', 1)->find();
        if (!$role) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '该角色暂不支持送礼');
        }
        // 素材存在性校验：缺视频的礼物不允许送（防 404）
        $relMedia = '/storage/chat_gifts/' . $mediaKey . '/' . $gift['gift_key'] . '.mp4';
        $hasMedia = \app\common\library\media\Media::storageEnabled()
            ? \app\common\library\media\Media::exists($relMedia)
            : is_file(dirname(__DIR__, 3) . '/public' . $relMedia);
        if (!$hasMedia) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '该礼物暂不可用');
        }

        $price = max(0, (int) $gift['price']);
        // 扣费（余额不足直接拒绝，不产生消息）
        $wallet = new WalletService();
        $remark = '聊天送礼：' . $gift['name'] . ' → ' . $role['role_name'];
        try {
            $wallet->debit($userId, $price, 'chat_gift', $giftId, $remark);
        } catch (BusinessException $e) {
            return $this->jsonFail($e->resultCode, $e->getMessage());
        }

        // 素材地址（约定目录：/storage/chat_gifts/<canonical 首页键>/<gift_key>.mp4）
        $mediaUrl = '/storage/chat_gifts/' . $mediaKey . '/' . $gift['gift_key'] . '.mp4';

        $affData = null;
        $affGain = (int) ($gift['affection'] ?? -1);
        if ($affGain < 0) {
            $affGain = $price;
        }
        if ($affGain > 0 && preg_match('/^(?:home-)?[1-9][0-9]*$/D', $roleKey)) {
            $home = strncmp($roleKey, 'home-', 5) === 0;
            $cid = $home ? 0 : (int) $roleKey;
            $key = $home ? $roleKey : '';
            $service = new AffectionService();
            $before = $service->get($userId, $cid, $key);
            $db->table('lp_ai_affection')->where('user_id', $userId)
                ->where('content_id', $cid)->where('role_key', $key)
                ->update(['affection' => \think\facade\Db::raw('LEAST(100, affection + ' . (int) $affGain . ')'),
                          'updated_at' => date('Y-m-d H:i:s')]);
            $affData = $service->get($userId, $cid, $key);
            $affData['gain'] = min($affGain, 100 - (int) $before['affection']);
        }

        $this->saveChatMessage($userId, (string) $this->request->post('device_id', ''), 0, 'user', '', [
            'kind'         => 'chat_gift',
            'url'          => $mediaUrl,
            'title'        => (string) $gift['name'],
            'id'           => (int) $gift['id'],
            'unlock_price' => $price,
        ], false, $roleKey);

        // 角色的收礼回应：按人设 + 当前好感度用 LLM 生成（失败静默降级为空，前端不显示回复）
        $reply = '';
        try {
            // 人设优先用已解析的 canonical 首页行（别名 home-159 → Victoria）
            $persona = $resolved['row'];
            if ($persona === null) {
                $persona = $db->table('lp_home_character')
                    ->where('id', (int) preg_replace('/^home-/', '', $roleKey))
                    ->field('name, tagline, description')
                    ->find();
            }
            $personaName = (string) ($persona['name'] ?? $role['role_name']);
            $personaDesc = trim((string) ($persona['tagline'] ?? '') . "\n" . (string) ($persona['description'] ?? ''));

            $affNow = $affData ? (int) $affData['affection'] : 0;
            $mood = $affNow >= 80 ? 'very intimate and passionate, like a devoted lover'
                : ($affNow >= 40 ? 'flirty and affectionate, clearly warming up to him'
                : 'sweet but a little shy, still getting to know him');
            $system = '你是「' . $personaName . '」，一个真实、鲜活的 AI 虚拟伴侣。请完全代入角色，用第一人称、口语化、自然的方式说话，像真人发消息一样。';
            if ($personaDesc !== '') {
                $system .= "\n\n角色人设：" . mb_substr($personaDesc, 0, 500);
            }
            $system .= ChatSafetyService::systemRules(ChatSafetyService::TIER_PAID);
            $langQ = $this->langRule((string) $this->request->post('lang', ''));
            $userMsg = sprintf(
                '（对方刚送了你一份礼物：%s，价值 %d 代币。你们当前的好感度是 %d/100，此刻你的态度：%s。）'
                . '请以角色身份发一条收礼后的感谢消息：贴合人设、真诚火热，可以提到礼物本身，1-2 句话（不超过 45 个词），带 1-2 个 emoji。只输出消息本身。',
                (string) $gift['name'], $price, $affNow, $mood
            );
            if ($langQ !== '') {
                $userMsg .= "\n" . $langQ;
            }
            $reply = (new LlmService())->chat([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $userMsg],
            ], ['max_tokens' => 140]);
            $reply = trim(preg_replace('/^(["\'“”‘’]+)(.*)\\1$/us', '$2', trim((string) $reply)) ?? '');
            if ($reply !== '') {
                // 落为角色的回复消息（历史可见）
                $this->saveChatMessage($userId, (string) $this->request->post('device_id', ''), 0, 'assistant', $reply, [], false, $roleKey);
            }
        } catch (\Throwable $e) {
            $reply = '';
        }

        return $this->jsonSuccess([
            'gift'      => ['id' => (int) $gift['id'], 'name' => (string) $gift['name'], 'icon' => (string) $gift['icon']],
            'media'     => ['kind' => 'chat_gift', 'url' => $mediaUrl, 'title' => (string) $gift['name'], 'unlock_price' => $price],
            'affection' => $affData,
            'reply'     => $reply,
            'balance'   => $wallet->balance($userId),
        ]);
    }

    /**
     * AI 前端：聊天/通话消费价格（公开，供前端按钮与通话提示展示）
     * GET /api/live/consumeOptions
     */
    public function consumeOptions()
    {
        return $this->jsonSuccess([
            'chat_overage_price'    => (float) WalletService::config('chat_overage_price', '1'),
            'call_price_per_minute' => (float) WalletService::config('call_price_per_minute', '5'),
            'affection_price'       => 1,
        ]);
    }

    /**
     * AI 前端：语音通话按分钟扣费（需登录）
     * POST { content_id }
     * 前端在通话开始与每分钟续扣时各调用一次；余额不足返回 C0100
     */
    public function callCharge()
    {
        $userId    = $this->getAuthUserId();
        $contentId = (int) $this->request->post('content_id', 0);
        $price     = (float) WalletService::config('call_price_per_minute', '5');
        $wallet    = new WalletService();

        if ($price <= 0) {
            return $this->jsonSuccess([
                'charged'          => 0,
                'price_per_minute' => 0,
                'balance'          => $wallet->balance($userId),
            ]);
        }

        try {
            $debit = $wallet->debit($userId, $price, 'call_buy', $contentId, '语音通话按时长计费');
        } catch (BusinessException $e) {
            return $this->jsonFail($e->resultCode, $e->getMessage());
        }

        // 作者分账：创作者投稿内容按平台抽成后给作者入账（平台内容 creator_user_id=0，不分账）
        $wallet->creditContentCreator($contentId, $price, 'call_income', '语音通话分成');

        // 标记通话会话有效：90 秒内允许 /api/live/chat?voice=1，前端每分钟续扣以延长
        \think\facade\Cache::store('file')->set('call_active:' . $userId . ':' . $contentId, 1, 90);

        return $this->jsonSuccess([
            'charged'          => $price,
            'price_per_minute' => $price,
            'balance'          => $debit['balance_after'],
        ]);
    }

    /**
     * AI 前端：服务端 TTS 兜底（需登录）
     * POST { text, lang } → audio/mpeg
     *
     * 浏览器没有 Web Speech API 时（App 内置浏览器等）由服务端合成语音，前端用 <audio> 播放
     */
    public function tts()
    {
        $text = (string) $this->request->post('text', '');
        $lang = (string) $this->request->post('lang', 'en');
        // 角色创建时选择的 6 种女声之一（createCharacter 向导写入 source_fields.voice）
        $voice = (string) $this->request->post('voice', '');

        try {
            $audio = (new TtsService())->speak($text, $lang, $voice);
        } catch (BusinessException $e) {
            return $this->jsonFail($e->resultCode, $e->getMessage());
        }

        return response($audio, 200, [
            'Content-Type'   => 'audio/mpeg',
            'Content-Length' => (string) strlen($audio),
            'Cache-Control'  => 'no-store',
        ]);
    }

    /**
     * AI 前端：服务端 STT 兜底（需登录）
     * POST 原始音频字节（audio/wav），?lang=en → { text }
     *
     * 浏览器没有 SpeechRecognition 时（App 内置浏览器等）由前端录音上传，服务端转文字
     */
    public function stt()
    {
        $audio = (string) file_get_contents('php://input');
        $lang  = (string) $this->request->get('lang', 'en');
        \think\facade\Log::info('[stt] in bytes=' . strlen($audio) . ' lang=' . $lang
            . ' ua=' . mb_substr((string) $this->request->header('user-agent', ''), 0, 120));

        try {
            $text = (new SttService())->transcribe($audio, 'voice.wav', $lang);
        } catch (BusinessException $e) {
            \think\facade\Log::warning('[stt] fail ' . $e->resultCode . ' ' . $e->getMessage());
            return $this->jsonFail($e->resultCode, $e->getMessage());
        }

        \think\facade\Log::info('[stt] out chars=' . mb_strlen($text));
        return $this->jsonSuccess(['text' => $text]);
    }

    /**
     * AI 前端：通话能力自检（需登录，只写日志，便于定位「说话没反应」）
     * POST { ua, tts, sr, media, ctx, sp }
     */
    public function voiceDiag()
    {
        $d  = $this->request->post();
        $ua = (string) ($d['ua'] ?? '');
        unset($d['ua']);
        \think\facade\Log::info('[voiceDiag] '
            . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . ' ua=' . mb_substr($ua, 0, 180));
        return $this->jsonSuccess(null);
    }

    /**
     * AI 前端：花代币解锁特殊视频（需登录）
     * POST { media_id }
     */
    public function unlockVideo()
    {
        $userId = $this->getAuthUserId();
        $mediaId = (int) $this->request->post('media_id', 0);
        if ($mediaId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'media_id 无效');
        }

        $media = \think\facade\Db::connect('live_mysql')->table('lp_ai_media')->where('id', $mediaId)->find();
        if (!$media || (int) $media['status'] !== 1) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '视频不存在');
        }
        $contentId = (int) $media['content_id'];
        $price = (int) $media['unlock_price'];
        $videoUrl = $this->fullUrl((string) $media['video_url']);
        if ($price <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '该视频无需解锁');
        }

        // 已花代币解锁
        $exists = \think\facade\Db::connect('live_mysql')->table('lp_ai_media_unlock')
            ->where('user_id', $userId)->where('media_id', $mediaId)->find();
        if ($exists) {
            return $this->jsonSuccess(['unlocked' => true, 'balance' => (new WalletService())->balance($userId), 'video_url' => $videoUrl]);
        }

        // 扣代币并记录解锁
        $wallet = new WalletService();
        try {
            $debit = $wallet->debit($userId, (float) $price, 'media_unlock', $mediaId, '解锁AI视频');
        } catch (BusinessException $e) {
            return $this->jsonFail($e->resultCode, $e->getMessage());
        }

        \think\facade\Db::connect('live_mysql')->table('lp_ai_media_unlock')->insert([
            'user_id'    => $userId,
            'media_id'   => $mediaId,
            'content_id' => $contentId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // 作者分账：创作者投稿内容按平台抽成后给作者入账（平台内容 creator_user_id=0，不分账）
        $wallet->creditContentCreator($contentId, (float) $price, 'media_income', '解锁视频分成');

        return $this->jsonSuccess(['unlocked' => true, 'balance' => $debit['balance_after'], 'video_url' => $videoUrl]);
    }

    /**
     * AI 前端：花代币解锁单条聊天媒体消息（按消息，不按素材）
     * POST { message_id }
     */
    public function unlockChatMedia()
    {
        $userId = $this->getAuthUserId();
        $messageId = (int) $this->request->post('message_id', 0);
        if ($messageId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, 'message_id 无效');
        }

        $db = \think\facade\Db::connect('live_mysql');
        $msg = $db->table('lp_ai_chat_message')->where('id', $messageId)->find();
        if (!$msg) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '消息不存在');
        }
        if ((int) $msg['user_id'] !== $userId) {
            return $this->jsonFail(ResultCode::AUTH_FAILED, '无权解锁该消息');
        }

        $mediaId = (int) $msg['media_id'];
        if ($mediaId <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '该消息无需解锁');
        }
        if ((int) $msg['unlocked'] === 1 || (string) $msg['media_url'] !== '') {
            return $this->jsonSuccess(['unlocked' => true, 'balance' => (new WalletService())->balance($userId), 'video_url' => $this->fullUrl((string) $msg['media_url'])]);
        }

        $media = $db->table('lp_ai_media')->where('id', $mediaId)->find();
        if (!$media || (int) $media['status'] !== 1) {
            return $this->jsonFail(ResultCode::RECORD_NOT_FOUND, '视频不存在');
        }

        $price = (int) $msg['unlock_price'];
        if ($price <= 0) {
            $price = (int) $media['unlock_price'];
        }
        if ($price <= 0) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '该视频无需解锁');
        }

        $videoUrl = $this->fullUrl((string) $media['video_url']);

        $wallet = new WalletService();
        try {
            $debit = $wallet->debit($userId, (float) $price, 'media_unlock', $mediaId, '解锁AI视频');
        } catch (BusinessException $e) {
            return $this->jsonFail($e->resultCode, $e->getMessage());
        }

        $db->table('lp_ai_chat_message')->where('id', $messageId)->update([
            'unlocked'  => 1,
            'media_url' => (string) $media['video_url'],
        ]);

        // 作者分账：创作者投稿内容按平台抽成后给作者入账（平台内容 creator_user_id=0，不分账）
        $wallet->creditContentCreator((int) $media['content_id'], (float) $price, 'media_income', '解锁视频分成');

        return $this->jsonSuccess(['unlocked' => true, 'balance' => $debit['balance_after'], 'video_url' => $videoUrl]);
    }

    /**
     * 判断是否触发特殊视频的命令词
     */
    private function isSpecialCommand(string $message): bool
    {
        $keywords = ['特殊视频', '解锁视频', '解锁', '惊喜', 'special', 'secret', 'unlock'];
        foreach ($keywords as $kw) {
            if (stripos($message, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * 随机取一个「已解锁」的特殊视频 URL
     * 好感度满 100 视为全部解锁，否则只取已花代币解锁或免费的
     */
    private function pickSpecialVideo(int $contentId, int $userId): string
    {
        $db = \think\facade\Db::connect('live_mysql');

        $affectionUnlocked = (new AffectionService())->get($userId, $contentId)['unlocked'] ?? false;

        $query = $db->table('lp_ai_media')
            ->where('content_id', $contentId)
            ->where('scene_type', 'affection')
            ->where('status', 1);

        if (!$affectionUnlocked) {
            $unlockedIds = $db->table('lp_ai_media_unlock')
                ->where('user_id', $userId)
                ->where('content_id', $contentId)
                ->column('media_id');

            $query->where(function ($q) use ($unlockedIds) {
                $q->where('unlock_price', 0);
                if (!empty($unlockedIds)) {
                    $q->whereOr('id', 'in', $unlockedIds);
                }
            });
        }

        $row = $query->field(['video_url'])->orderRaw('RAND()')->limit(1)->find();

        return $row ? $this->fullUrl($row['video_url']) : '';
    }

    /**
     * 根据后台配置的关键词匹配该角色要触发的语音/视频素材
     * 返回第一个命中的素材信息，未命中返回 null
     */
    private function matchTriggerMedia(int $contentId, string $message, int $userId = 0): ?array
    {
        if ($contentId <= 0 || $message === '') {
            return null;
        }

        $rows = \think\facade\Db::connect('live_mysql')
            ->table('lp_ai_media')
            ->where('content_id', $contentId)
            ->where('status', 1)
            ->where('scene_type', 'chat')
            ->where('keywords', '<>', '')
            ->field(['id', 'title', 'media_kind', 'video_url', 'media_type', 'unlock_price', 'keywords'])
            ->order('weigh', 'desc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        foreach ($rows as $row) {
            $keywords = (string) ($row['keywords'] ?? '');
            if ($keywords === '') {
                continue;
            }
            foreach (explode(',', $keywords) as $kw) {
                $kw = trim($kw);
                if ($kw === '' || stripos($message, $kw) === false) {
                    continue;
                }

                $kind  = (string) ($row['media_kind'] ?? 'video') ?: 'video';
                $url   = (string) ($row['video_url'] ?? '');
                $price = (int) ($row['unlock_price'] ?? 0);
                $unlocked = $price <= 0;

                return [
                    'id'           => (int) $row['id'],
                    'kind'         => $kind,
                    'title'        => (string) ($row['title'] ?? ''),
                    'url'          => $unlocked ? $this->fullUrl($url) : '',
                    'unlock_price' => $price,
                    'media_type'   => (string) ($row['media_type'] ?? 'normal'),
                    'unlocked'     => $unlocked,
                ];
            }
        }

        return null;
    }

    /**
     * 拼接完整 URL（相对路径转绝对）
     */
    private function fullUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }
        if (preg_match('/^https?:\/\//i', $url)) {
            return $url;
        }
        // 相对路径（如 /storage/xxx）优先拼接到资源基础地址，否则回退到请求域名
        $base = \think\facade\Config::get('ai.resource_base_url');
        if ($base === '' || $base === null) {
            $base = $this->request->domain();
        }
        return rtrim((string) $base, '/') . '/' . ltrim($url, '/');
    }

    /**
     * 根据前端语言切换生成回复语言指令
     */
    private function langRule(string $lang): string
    {
        $lang = strtolower(trim($lang));
        $map = [
            'zh' => '请始终使用中文回复。',
            'zh-cn' => '请始终使用简体中文回复。',
            'zh-tw' => '請始終使用繁體中文回覆。',
            'en' => 'Please always reply in English.',
            'ja' => '必ず日本語で返信してください。',
            'ko' => '항상 한국어로 답변해 주세요.',
            'fr' => 'Réponds toujours en français.',
            'de' => 'Antworte bitte immer auf Deutsch.',
            'es' => 'Responde siempre en español.',
            'it' => 'Rispondi sempre in italiano.',
            'ru' => 'Всегда отвечай на русском языке.',
            'hi' => 'कृपया हमेशा हिंदी में उत्तर दें।',
            'th' => 'ตอบกลับเป็นภาษาไทยเสมอ',
            'vi' => 'Luôn trả lời bằng tiếng Việt.',
            'ms' => 'Sentiasa balas dalam Bahasa Melayu.',
            'id' => 'Selalu balas dalam Bahasa Indonesia.',
            'ar' => 'أجب دائمًا باللغة العربية.',
            'tr' => 'Her zaman Türkçe yanıt ver.',
            'km' => 'សូមឆ្លើយតបជាភាសាខ្មែរជានិច្ច។',
            'lo' => 'ກະລຸນາຕອບເປັນພາສາລາວສະເໝີ.',
        ];
        return $map[$lang] ?? '';
    }

    /**
     * 读取聊天历史（按时间正序，最多 limit 条）
     * 只读当前登录用户自己的记录
     */
    private function loadChatHistory(int $userId, int $contentId, int $limit, string $roleKey = ''): array
    {
        $query = \think\facade\Db::connect('live_mysql')
            ->table('lp_ai_chat_message')
            ->where('user_id', $userId)->where('chat_state', 0);

        if ($contentId > 0) {
            $query->where('content_id', $contentId);
        } else {
            // 非平台角色：按 role_key 归档
            $query->where('content_id', 0)->where('role_key', $roleKey);
        }

        $rows = $query->field(['id', 'role', 'content', 'media_kind', 'media_url', 'media_title', 'media_id', 'unlock_price', 'unlocked'])
            ->order('id', 'desc')
            ->limit($limit)
            ->select()
            ->toArray();

        $rows = array_reverse($rows);
        $list = [];
        foreach ($rows as $row) {
            $item = [
                'role'    => $row['role'],
                'content' => (string) $row['content'],
            ];

            $kind        = (string) ($row['media_kind'] ?? '');
            $url         = (string) ($row['media_url'] ?? '');
            $mediaId     = (int) ($row['media_id'] ?? 0);
            $unlockPrice = (int) ($row['unlock_price'] ?? 0);
            $messageId   = (int) ($row['id'] ?? 0);
            $unlocked    = (int) ($row['unlocked'] ?? 0) === 1;

            // 语音通话文本消息（无媒体地址、无素材ID）打语音标识，供前端展示
            if ($kind === 'voice' && $url === '' && $mediaId <= 0) {
                $item['voice'] = true;
            }

            if ($kind !== '' && ($url !== '' || $unlocked)) {
                $realUrl = $url;
                if ($realUrl === '' && $mediaId > 0) {
                    $realUrl = (string) \think\facade\Db::connect('live_mysql')->table('lp_ai_media')->where('id', $mediaId)->value('video_url');
                }
                $item['media'] = [
                    'kind'         => $kind,
                    'url'          => $this->fullUrl($realUrl),
                    'title'        => (string) ($row['media_title'] ?? ''),
                    'id'           => $mediaId,
                    'message_id'   => $messageId,
                    'unlock_price' => $unlockPrice,
                    'unlocked'     => true,
                ];
            } elseif ($kind !== '' && $mediaId > 0) {
                // 未解锁的媒体消息：按「消息」独立解锁
                $item['media'] = [
                    'kind'         => $kind,
                    'url'          => '',
                    'title'        => (string) ($row['media_title'] ?? ''),
                    'id'           => $mediaId,
                    'message_id'   => $messageId,
                    'unlock_price' => $unlockPrice,
                    'unlocked'     => false,
                ];
            }

            $list[] = $item;
        }
        return $list;
    }

    /**
     * 非平台角色标识过滤（只允许字母数字下划线短横），非法一律按空处理
     */
    private function normalizeRoleKey(string $key): string
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 64) {
            return '';
        }
        return preg_match('/^[A-Za-z0-9_\-]+$/', $key) === 1 ? $key : '';
    }

    /**
     * 保存一条聊天记录
     */
    private function saveChatMessage(int $userId, string $deviceId, int $contentId, string $role, string $content, array $media = [], bool $voice = false, string $roleKey = ''): int
    {
        $data = [
            'user_id'    => $userId,
            'device_id'  => $deviceId,
            'content_id' => $contentId,
            'role_key'   => $roleKey,
            'role'       => $role,
            'content'    => $content,
            'created_at' => date('Y-m-d H:i:s'),
        ];

        if ($voice) {
            // 语音通话文本消息：以 media_kind=voice 标识（无媒体地址）
            $data['media_kind']  = 'voice';
            $data['media_url']   = '';
            $data['media_title'] = '';
        } elseif ($media) {
            $data['media_kind']    = (string) ($media['kind'] ?? '');
            $data['media_url']     = (string) ($media['url'] ?? '');
            $data['media_title']   = (string) ($media['title'] ?? '');
            $data['media_id']      = (int) ($media['id'] ?? 0);
            $data['unlock_price']  = (int) ($media['unlock_price'] ?? 0);
        }

        $query = \think\facade\Db::connect('live_mysql')->table('lp_ai_chat_message');
        $query->insert($data);
        return (int) $query->getLastInsID();
    }

    /**
     * 加载内容的人设信息，用于构造聊天 system prompt
     */
    private function loadPersonaPrompt(int $contentId): array
    {
        $name = 'AI 伴侣';
        $desc = '';

        if ($contentId > 0) {
            $content = \think\facade\Db::connect('live_mysql')
                ->table('lp_ai_content')
                ->where('id', $contentId)
                ->find();

            if ($content) {
                $name = trim((string) ($content['title'] ?? '')) ?: $name;
                if (trim((string) ($content['description'] ?? '')) !== '') {
                    $desc .= '简介：' . trim((string) $content['description']);
                }

                $personality = $content['personality'] ? json_decode($content['personality'], true) : [];
                if (is_array($personality) && !empty($personality)) {
                    $parts = [];
                    foreach ($personality as $k => $v) {
                        if (is_string($v) && $v !== '') {
                            $parts[] = $k . '：' . $v;
                        }
                    }
                    if ($parts) {
                        $desc = $desc !== '' ? $desc . '；' . implode('；', $parts) : implode('；', $parts);
                    }
                }
            }
        }

        return [$name, $desc];
    }

    /**
     * 首页「角色主动来消息」：返回一条候选；不该弹时 data=null（不报错）
     * GET /api/live/greeting
     */
    public function greeting()
    {
        $userId  = $this->optionalAuthUserId();
        $visitor = GreetingService::resolveVisitorId(
            $this->greetingGuestId(),
            (string) $this->request->ip(),
            (string) $this->request->header('user-agent', '')
        );

        return $this->jsonSuccess(GreetingService::pick($userId, $visitor), '成功');
    }

    /**
     * 首页浮层事件上报：shown / clicked / dismissed / entered（幂等，失败不影响前端）
     * entered = 用户真的进了 Chat（P1 进聊转化埋点）
     * POST /api/live/greetingEvent
     */
    public function greetingEvent()
    {
        $params = $this->request->post();
        if (!is_array($params) || $params === []) {
            $params = $this->request->param();
        }

        $roleKey = $this->normalizeRoleKey((string) ($params['role_key'] ?? ''));
        $event   = strtolower(trim((string) ($params['event'] ?? '')));
        if ($roleKey === '' || !in_array($event, ['shown', 'clicked', 'dismissed', 'entered'], true)) {
            return $this->jsonFail(ResultCode::PARAM_ERROR, '参数错误');
        }

        $userId  = $this->optionalAuthUserId();
        $visitor = GreetingService::resolveVisitorId(
            $this->greetingGuestId($params),
            (string) $this->request->ip(),
            (string) $this->request->header('user-agent', '')
        );
        GreetingService::event($userId, $visitor, $roleKey, $event);

        return $this->jsonSuccess(['ok' => true], '成功');
    }

    /**
     * 首页浮层的访客标识：优先请求头（fetch 能带），其次请求体（sendBeacon 带不了头）。
     *
     * WS 主路径由网关把 X-Guest-Id 转发给 /api/live/greeting，浏览器回退路径和事件上报
     * 必须用同一个值，否则 24h 频控与点击/进聊埋点会各算各的。
     */
    private function greetingGuestId(array $params = []): string
    {
        $guest = trim((string) $this->request->header('X-Guest-Id', ''));
        if ($guest === '') {
            $guest = trim((string) ($params['guest_id'] ?? $this->request->param('guest_id', '')));
        }

        return $guest;
    }
}
