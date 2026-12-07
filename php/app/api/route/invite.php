<?php

use think\facade\Route;

/**
 * 邀请好友（Affiliate Program / Inviter 页）
 *
 * 注意：本机只有 app/api/route/ 下的模块路由文件在运行时生效，
 * 放在全局 route/ 目录里的规则不会注册（route:list 能看到但不生效）。
 */
Route::get('live/invite',          '\app\api\controller\Invite@index')->middleware(\app\live\middleware\Auth::class);
Route::post('live/saveInviteCode', '\app\api\controller\Invite@saveCode')->middleware(\app\live\middleware\Auth::class);
Route::post('live/affiliatePlan',  '\app\api\controller\Invite@plan')->middleware(\app\live\middleware\Auth::class);

// 现金返佣账户（仅 invite_cash_enabled=1 的站点，当前 kiss 生效）
Route::get('live/inviteCash',         '\app\api\controller\InviteCash@index')->middleware(\app\live\middleware\Auth::class);
Route::post('live/inviteCashMode',    '\app\api\controller\InviteCash@mode')->middleware(\app\live\middleware\Auth::class);
Route::post('live/inviteCashConvert', '\app\api\controller\InviteCash@convert')->middleware(\app\live\middleware\Auth::class);
Route::post('live/inviteCashWithdraw','\app\api\controller\InviteCash@withdraw')->middleware(\app\live\middleware\Auth::class);
Route::get('live/inviteCashRecords',  '\app\api\controller\InviteCash@records')->middleware(\app\live\middleware\Auth::class);
