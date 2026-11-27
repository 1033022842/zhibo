<?php

declare(strict_types=1);

/**
 * personaProfile 角色资料回归（本地，无需数据库）
 *
 * 覆盖线上真实冲突：lp_home_character.id=99 → Chelsea，lp_ai_content.id=99 → Rita，
 * 以及 home 行缺失/禁用时不得回落到同数字内容。
 *
 * 运行：php php/tests/persona_profile_regression.php
 */

require __DIR__ . '/../vendor/autoload.php';

use app\live\service\PersonaProfileService;

$fail = 0;
$pass = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $fail, $pass;
    if ($ok) {
        $pass++;
        echo "  ok   {$label}\n";
        return;
    }
    $fail++;
    echo "  FAIL {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n";
}

function eq(string $label, $expected, $actual): void
{
    check($label, $expected === $actual, 'expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
}

/** 模拟 lp_home_character 行（Chelsea） */
$homeChelsea = [
    'id'          => 99,
    'name'        => 'Chelsea',
    'age'         => '23',
    'tagline'     => 'Sunlit sweetheart',
    'description' => 'Chelsea is the girl next door who remembers your coffee order.',
    'cover_url'   => '/storage/home_character/chelsea.jpg',
    'tags'        => 'Sweet,Girlfriend',
    'status'      => 1,
];

/** 模拟 lp_ai_content 行（Rita） */
$contentRita = [
    'id'          => 99,
    'title'       => 'Rita',
    'description' => 'Rita is a late-night radio host.',
    'cover_url'   => '/storage/ai_media/Rita/cover.jpg',
    'personality' => json_encode([
        '年龄' => '27',
        '族裔' => 'Latina',
        '性格' => 'Bold',
        '爱好' => 'Jazz',
        '关系' => 'Girlfriend',
        '场景' => 'Late night studio',
    ], JSON_UNESCAPED_UNICODE),
    'status'      => 1,
];

echo "[1] role_key 分表解析\n";
eq('home-99 走首页角色表', ['kind' => 'home', 'id' => 99], PersonaProfileService::parseRoleKey('home-99'));
eq('99 走平台内容表', ['kind' => 'content', 'id' => 99], PersonaProfileService::parseRoleKey('99'));
eq('home-099 归一到 99', ['kind' => 'home', 'id' => 99], PersonaProfileService::parseRoleKey('home-099'));
eq('my-279 无服务端资料', ['kind' => 'none', 'id' => 0], PersonaProfileService::parseRoleKey('my-279'));
eq('home-abc 不命中', ['kind' => 'none', 'id' => 0], PersonaProfileService::parseRoleKey('home-abc'));
eq('空串不命中', ['kind' => 'none', 'id' => 0], PersonaProfileService::parseRoleKey(''));

echo "[2] home-99 返回 Chelsea 而不是同号 Rita\n";
$profile = PersonaProfileService::blankProfile('home-99');
PersonaProfileService::applyHomeRow($profile, $homeChelsea);
eq('name', 'Chelsea', $profile['name']);
eq('age', '23', $profile['age']);
eq('description', $homeChelsea['description'], $profile['description']);
eq('cover', '/storage/home_character/chelsea.jpg', $profile['cover']);
eq('loop_url', '/storage/ai_media/Chelsea/loop.mp4', $profile['loop_url']);
eq('不带 Rita 的 scenario', '', $profile['scenario']);
eq('不带 Rita 的 personality', '', $profile['personality']);
check('绝不出现 Rita', strpos(json_encode($profile, JSON_UNESCAPED_UNICODE), 'Rita') === false);

$taglineOnly = $homeChelsea;
unset($taglineOnly['description']);
$profile2 = PersonaProfileService::blankProfile('home-99');
PersonaProfileService::applyHomeRow($profile2, $taglineOnly);
eq('description 为空时回退 tagline', 'Sunlit sweetheart', $profile2['description']);

echo "[3] home-99 缺行/禁用时不回落同号内容\n";
$missing = PersonaProfileService::blankProfile('home-99');
PersonaProfileService::applyHomeRow($missing, null);
eq('name 为空', '', $missing['name']);
eq('cover 为空', '', $missing['cover']);
eq('loop_url 为空', '', $missing['loop_url']);
eq('description 为空', '', $missing['description']);
check('缺行不会变成 Rita', $missing['name'] !== 'Rita');

echo "[4] 纯数字 99 保留旧 lp_ai_content 映射与字段\n";
$legacy = PersonaProfileService::blankProfile('99');
PersonaProfileService::applyContentRow($legacy, $contentRita);
eq('name = title', 'Rita', $legacy['name']);
eq('description', $contentRita['description'], $legacy['description']);
eq('cover', '/storage/ai_media/Rita/cover.jpg', $legacy['cover']);
eq('loop_url 沿用旧拼接', '/storage/ai_media/Rita/loop.mp4', $legacy['loop_url']);
eq('age 来自 personality.年龄', '27', $legacy['age']);
eq('ethnicity', 'Latina', $legacy['ethnicity']);
eq('personality', 'Bold', $legacy['personality']);
eq('hobbies', 'Jazz', $legacy['hobbies']);
eq('relationship', 'Girlfriend', $legacy['relationship']);
eq('scenario', 'Late night studio', $legacy['scenario']);

echo "[5] API data 结构保持不变\n";
$expectKeys = ['role_key', 'name', 'age', 'ethnicity', 'personality', 'hobbies', 'relationship', 'scenario', 'description', 'cover', 'loop_url'];
eq('字段与顺序', $expectKeys, array_keys(PersonaProfileService::blankProfile('home-99')));
eq('role_key 原样回显', 'home-99', PersonaProfileService::blankProfile('home-99')['role_key']);

echo "[6] 空 personality / 非法 JSON 不炸\n";
$noPersona = PersonaProfileService::blankProfile('7');
PersonaProfileService::applyContentRow($noPersona, ['title' => 'Neo', 'description' => '', 'cover_url' => '', 'personality' => null]);
eq('name', 'Neo', $noPersona['name']);
eq('scenario 留空', '', $noPersona['scenario']);
$badJson = PersonaProfileService::blankProfile('8');
PersonaProfileService::applyContentRow($badJson, ['title' => 'Bad', 'personality' => '{not json']);
eq('坏 JSON 不写入属性', '', $badJson['age']);

echo "[7] link_url 只认本地 Chat.html?id=home-N\n";
eq('相对路径别名', 159, PersonaProfileService::linkContentId('./Chat.html?id=home-159'));
eq('根路径别名', 137, PersonaProfileService::linkContentId('/Chat.html?id=home-137'));
eq('带其它参数', 155, PersonaProfileService::linkContentId('./Chat.html?foo=1&id=home-155'));
eq('外站绝对 URL 不算', 0, PersonaProfileService::linkContentId('https://heygirl.live/Chat.html?id=home-159'));
eq('协议相对 URL 不算', 0, PersonaProfileService::linkContentId('//evil.example/Chat.html?id=home-159'));
eq('非 Chat.html 不算', 0, PersonaProfileService::linkContentId('./Girls.html'));
eq('纯数字 id 不算别名', 0, PersonaProfileService::linkContentId('./Chat.html?id=159'));
eq('重复 id 参数算冲突', 0, PersonaProfileService::linkContentId('./Chat.html?id=home-1&id=home-2'));
eq('空 link_url', 0, PersonaProfileService::linkContentId(''));

/** 模拟 lp_home_character：Victoria canonical 135，link 显式指向 home-159 */
$homeVictoria = [
    'id'          => 135,
    'name'        => 'Victoria',
    'age'         => '27',
    'tagline'     => 'Boardroom heat',
    'description' => "Appearance:\nRed suit, black waves, red lips.\n\nPersonality:\nDecisive, high standards.\n\nSpeaking style:\nShort and clear.",
    'cover_url'   => '/storage/home_character/victoria.jpg',
    'link_url'    => './Chat.html?id=home-159',
    'status'      => 1,
];

/** Chelsea canonical 99，link 指向 home-137（该数字不是真实 home 行） */
$homeChelseaAlias = [
    'id'          => 99,
    'name'        => 'Chelsea',
    'age'         => '24',
    'tagline'     => 'Closet confessions',
    'description' => "Appearance:\nPurple lace in the walk-in closet.",
    'cover_url'   => '/storage/home_character/chelsea.jpg',
    'link_url'    => './Chat.html?id=home-137',
    'status'      => 1,
];

echo "[8] home 别名解析：唯一、启用、真实 id 占用优先\n";
$rows = [$homeVictoria, $homeChelseaAlias];
eq('home-159 → Victoria 135', 135, (int) PersonaProfileService::resolveHomeAlias($rows, 159)['id']);
eq('home-137 → Chelsea 99', 99, (int) PersonaProfileService::resolveHomeAlias($rows, 137)['id']);
eq('没人声明的 155 保持空', null, PersonaProfileService::resolveHomeAlias($rows, 155));
$occupied = $rows;
$occupied[] = ['id' => 159, 'name' => 'RealRow', 'link_url' => '', 'status' => 0];
eq('真实行占用 159（含禁用）不解析', null, PersonaProfileService::resolveHomeAlias($occupied, 159));
$disabled = [$homeVictoria];
$disabled[0]['status'] = 0;
eq('别名目标的 home 行禁用则不解析', null, PersonaProfileService::resolveHomeAlias($disabled, 159));
$dup = $rows;
$dup[] = ['id' => 140, 'name' => 'Dupe', 'link_url' => './Chat.html?id=home-159', 'status' => 1];
eq('重复声明同一别名算冲突', null, PersonaProfileService::resolveHomeAlias($dup, 159));

echo "[9] 已验证内容补剧情/简介，身份仍用 Home\n";
$contentVictoria = [
    'id'          => 159,
    'title'       => 'Victoria',
    'description' => 'A powerful digital host in a red suit, signing documents',
    'cover_url'   => '/storage/ai_media/Victoria/cover.jpg',
    'personality' => json_encode([
        '年龄' => '30',
        '族裔' => 'East Asian',
        '性格' => 'Decisive',
        '爱好' => 'Night meetings',
        '关系' => 'Brand owner',
        '场景' => 'You wanted this meeting. Justify it.',
    ], JSON_UNESCAPED_UNICODE),
    'status'      => 1,
];
$vp = PersonaProfileService::blankProfile('home-159');
PersonaProfileService::applyHomeRow($vp, $homeVictoria);
PersonaProfileService::mergeVerifiedContent($vp, $homeVictoria, $contentVictoria);
eq('name 保持 Victoria', 'Victoria', $vp['name']);
eq('age 用内容属性', '30', $vp['age']);
eq('scenario 由内容补齐', 'You wanted this meeting. Justify it.', $vp['scenario']);
eq('简介用内容短简介', $contentVictoria['description'], $vp['description']);
eq('封面保持 Home', '/storage/home_character/victoria.jpg', $vp['cover']);
eq('动图保持 Home', '/storage/ai_media/Victoria/loop.mp4', $vp['loop_url']);
check('不出现 Appearance 提示串', strpos(json_encode($vp, JSON_UNESCAPED_UNICODE), 'Appearance') === false);

$wrongTitle = $contentVictoria;
$wrongTitle['title'] = 'Catalina';
$wt = PersonaProfileService::blankProfile('home-159');
PersonaProfileService::applyHomeRow($wt, $homeVictoria);
PersonaProfileService::mergeVerifiedContent($wt, $homeVictoria, $wrongTitle);
eq('title 不一致：scenario 不写', '', $wt['scenario']);
eq('title 不一致：简介回退 tagline', 'Boardroom heat', $wt['description']);

$disabledContent = $contentVictoria;
$disabledContent['status'] = 0;
$dc = PersonaProfileService::blankProfile('home-159');
PersonaProfileService::applyHomeRow($dc, $homeVictoria);
PersonaProfileService::mergeVerifiedContent($dc, $homeVictoria, $disabledContent);
eq('内容禁用：不补 scenario', '', $dc['scenario']);

$wrongLink = $contentVictoria;
$wrongLink['id'] = 999;
$wl = PersonaProfileService::blankProfile('home-159');
PersonaProfileService::applyHomeRow($wl, $homeVictoria);
PersonaProfileService::mergeVerifiedContent($wl, $homeVictoria, $wrongLink);
eq('link 与内容 id 不一致：不补 scenario', '', $wl['scenario']);

echo "[10] 生成用提示串不展示\n";
eq('Appearance 串识别', true, PersonaProfileService::isPromptDescription($homeVictoria['description']));
eq('真实简介不误杀', false, PersonaProfileService::isPromptDescription('Chelsea is the girl next door.'));
$promptOnly = PersonaProfileService::blankProfile('home-135');
PersonaProfileService::applyHomeRow($promptOnly, $homeVictoria);
eq('提示串回退 tagline', 'Boardroom heat', $promptOnly['description']);

echo "[11] Elise 显式配置只在 id=101 + name=Elise 时生效\n";
$homeElise = [
    'id'          => 101,
    'name'        => 'Elise',
    'age'         => '25',
    'tagline'     => 'A soft digital host in warm light',
    'description' => "Appearance:\nSoft warm light, apron.",
    'cover_url'   => '/storage/home_character/elise.jpg',
    'link_url'    => './Girls.html',
    'status'      => 1,
];
$ep = PersonaProfileService::blankProfile('home-101');
PersonaProfileService::applyHomeRow($ep, $homeElise);
PersonaProfileService::applyHomeOverride($ep, $homeElise);
check('Elise scenario 写入', strpos($ep['scenario'], 'last customer in the dessert shop') !== false);
eq('Elise 简介用 tagline', 'A soft digital host in warm light', $ep['description']);
eq('Girls.html 不产生内容别名', 0, PersonaProfileService::linkContentId('./Girls.html'));
$notElise = $homeElise;
$notElise['name'] = 'Someone';
$ne = PersonaProfileService::blankProfile('home-101');
PersonaProfileService::applyHomeRow($ne, $notElise);
PersonaProfileService::applyHomeOverride($ne, $notElise);
eq('id 同但 name 不同：不写 Elise 剧情', '', $ne['scenario']);

echo "[12] 共享解析入口：未核证别名不改身份 / 真实行永远占位\n";
$lookup = static fn (int $id): ?array => $id === 159 ? $contentVictoria : null;
$id159 = PersonaProfileService::resolveHomeIdentity($rows, 159, $lookup);
eq('home-159 解析到 canonical 135', 135, (int) $id159['id']);
eq('home-159 key 用于素材', 'home-135', $id159['key']);
eq('home-159 标记 via_alias', true, $id159['via_alias']);
check('home-159 携带核证内容', is_array($id159['content']));
$unverified = PersonaProfileService::resolveHomeIdentity($rows, 159, static fn (int $id): ?array => $wrongTitle);
eq('内容 title 不一致：别名不改变身份', null, $unverified['row']);
$id135 = PersonaProfileService::resolveHomeIdentity($rows, 135, $lookup);
eq('真实行 135 命中', 135, (int) $id135['id']);
eq('真实行不标记 alias', false, $id135['via_alias']);
$occupiedRows = $rows;
$occupiedRows[] = ['id' => 159, 'name' => 'Hidden', 'link_url' => '', 'status' => 0];
eq('真实禁用行 159 占位：别名失效', null, PersonaProfileService::resolveHomeIdentity($occupiedRows, 159, $lookup)['row']);

echo "[13] 内容合并的安全边界\n";
$contentPromptDesc = $contentVictoria;
$contentPromptDesc['description'] = "Appearance:\nRed suit, black waves.";
$cp = PersonaProfileService::blankProfile('home-159');
PersonaProfileService::applyHomeRow($cp, $homeVictoria);
PersonaProfileService::mergeVerifiedContent($cp, $homeVictoria, $contentPromptDesc);
eq('结构化内容简介不展示：回退 tagline', 'Boardroom heat', $cp['description']);

$contentNoAge = $contentVictoria;
$contentNoAge['personality'] = json_encode(['年龄' => '', '族裔' => 'East Asian'], JSON_UNESCAPED_UNICODE);
$na = PersonaProfileService::blankProfile('home-159');
PersonaProfileService::applyHomeRow($na, $homeVictoria);
PersonaProfileService::mergeVerifiedContent($na, $homeVictoria, $contentNoAge);
eq('空 JSON 年龄不清掉 home age', '27', $na['age']);
eq('其它属性仍补齐', 'East Asian', $na['ethnicity']);

$homeNoCover = $homeVictoria;
$homeNoCover['cover_url'] = '';
$nc = PersonaProfileService::blankProfile('home-159');
PersonaProfileService::applyHomeRow($nc, $homeNoCover);
PersonaProfileService::mergeVerifiedContent($nc, $homeNoCover, $contentVictoria);
eq('home 封面为空也不借内容封面', '', $nc['cover']);

echo "[14] personality 已解码为数组时也能补齐（不报 array→string）\n";
$contentDecoded = $contentVictoria;
$contentDecoded['personality'] = ['年龄' => '30', '族裔' => 'East Asian', '场景' => 'Boardroom heat'];
$cd = PersonaProfileService::blankProfile('home-159');
PersonaProfileService::applyHomeRow($cd, $homeVictoria);
PersonaProfileService::mergeVerifiedContent($cd, $homeVictoria, $contentDecoded);
eq('数组 personality：年龄补齐', '30', $cd['age']);
eq('数组 personality：场景补齐', 'Boardroom heat', $cd['scenario']);

echo "[15] 迁移格式：id=home-<自己>&content=<内容> 显式绑定\n";
/** 迁移后的 Alexandra：导航键是自己的 130，内容绑定 126（原 home-130 曾被 Sloane 占用） */
$homeAlexandra = [
    'id'          => 130,
    'name'        => 'Alexandra',
    'age'         => '26',
    'tagline'     => 'Cold marble, warm intentions',
    'description' => "Appearance:\nNavy suit, sharp bob.",
    'cover_url'   => '/storage/home_character/alexandra.jpg',
    'link_url'    => './Chat.html?id=home-130&content=126',
    'status'      => 1,
];
$contentAlexandra = [
    'id'          => 126,
    'title'       => 'Alexandra',
    'description' => 'Alexandra runs the gallery and knows exactly what you came for.',
    'cover_url'   => '/storage/ai_media/Alexandra/cover.jpg',
    'personality' => json_encode([
        '年龄' => '29',
        '场景' => 'After-hours gallery tour, lights already off.',
    ], JSON_UNESCAPED_UNICODE),
    'status'      => 1,
];
$homeVictoriaMigrated = $homeVictoria;
$homeVictoriaMigrated['link_url'] = './Chat.html?id=home-135&content=159';
/** 旧格式 Chelsea：link 里没有 content，语义仍是「home-133 = 内容 133」 */
$homeChelseaLegacy = [
    'id'          => 99,
    'name'        => 'Chelsea',
    'age'         => '24',
    'tagline'     => 'Closet confessions',
    'description' => "Appearance:\nPurple lace in the walk-in closet.",
    'cover_url'   => '/storage/home_character/chelsea.jpg',
    'link_url'    => './Chat.html?id=home-133',
    'status'      => 1,
];
$contentChelsea133 = [
    'id'          => 133,
    'title'       => 'Chelsea',
    'description' => 'Chelsea pulls you into the walk-in closet.',
    'cover_url'   => '/storage/ai_media/Chelsea/cover.jpg',
    'personality' => json_encode(['年龄' => '25', '场景' => 'Walk-in closet, door closed.'], JSON_UNESCAPED_UNICODE),
    'status'      => 1,
];
$contentByMigrated = [126 => $contentAlexandra, 133 => $contentChelsea133, 159 => $contentVictoria];
$lookupMigrated = static function (int $id) use ($contentByMigrated): ?array {
    return $contentByMigrated[$id] ?? null;
};

eq('explicitContentId 取 content', 126, PersonaProfileService::explicitContentId('./Chat.html?id=home-130&content=126'));
eq('explicitContentId 无 content 返回 0', 0, PersonaProfileService::explicitContentId('./Chat.html?id=home-130'));
eq('linkContentId 只认导航 id', 130, PersonaProfileService::linkContentId('./Chat.html?id=home-130&content=126'));
check('linkContentId 不再把内容 id 当导航 id', PersonaProfileService::linkContentId('./Chat.html?id=home-130&content=126') !== 126);
eq('contentRef 优先 content', 126, PersonaProfileService::contentRef('./Chat.html?id=home-130&content=126'));
eq('contentRef 回退旧 home-N', 133, PersonaProfileService::contentRef('./Chat.html?id=home-133'));
eq('contentRef 非 Chat.html 为 0', 0, PersonaProfileService::contentRef('./Girls.html?content=126'));

$alexandraIdentity = PersonaProfileService::resolveHomeIdentity([$homeAlexandra, $homeVictoriaMigrated], 130, $lookupMigrated);
eq('home-130 解析到真实行自己', 130, (int) $alexandraIdentity['id']);
eq('home-130 的名字是 Alexandra', 'Alexandra', (string) ($alexandraIdentity['row']['name'] ?? ''));
eq('home-130 的 key 是自己的键', 'home-130', $alexandraIdentity['key']);
eq('home-130 的内容来自 content=126', 126, (int) $alexandraIdentity['content_id']);
eq('home-130 不是别名', false, $alexandraIdentity['via_alias']);
$ap = PersonaProfileService::blankProfile('home-130');
PersonaProfileService::applyHomeRow($ap, $alexandraIdentity['row']);
PersonaProfileService::mergeVerifiedContent($ap, $alexandraIdentity['row'], $alexandraIdentity['content']);
eq('迁移行：name 保持 Alexandra', 'Alexandra', $ap['name']);
eq('迁移行：age 用内容 126', '29', $ap['age']);
eq('迁移行：scenario 用内容 126', 'After-hours gallery tour, lights already off.', $ap['scenario']);
eq('迁移行：简介用内容 126', 'Alexandra runs the gallery and knows exactly what you came for.', $ap['description']);
eq('迁移行：封面仍用首页行', '/storage/home_character/alexandra.jpg', $ap['cover']);

$victoriaMigrated = PersonaProfileService::resolveHomeIdentity([$homeAlexandra, $homeVictoriaMigrated], 159, $lookupMigrated);
eq('旧深链 home-159 解析到 Victoria 135', 135, (int) $victoriaMigrated['id']);
eq('旧深链 home-159 的 key 是 home-135', 'home-135', $victoriaMigrated['key']);
eq('旧深链 home-159 标记 via_alias', true, $victoriaMigrated['via_alias']);
eq('旧深链 home-159 内容仍是 159', 159, (int) $victoriaMigrated['content_id']);
eq('旧深链 home-159 内容 title 一致', 'Victoria', (string) ($victoriaMigrated['content']['title'] ?? ''));

echo "[16] content=<N> 冲突时不解析\n";
$conflictRows = [
    ['id' => 88, 'name' => 'Alexandra', 'link_url' => './Chat.html?id=home-88&content=130', 'status' => 1],
    ['id' => 99, 'name' => 'Chelsea', 'link_url' => './Chat.html?id=home-99&content=130', 'status' => 1],
];
eq('两行声明 content=130：别名冲突', null, PersonaProfileService::resolveHomeAlias($conflictRows, 130));
$conflictIdentity = PersonaProfileService::resolveHomeIdentity($conflictRows, 130, $lookupMigrated);
eq('冲突时 home-130 无身份', null, $conflictIdentity['row']);
eq('冲突时 key 原样保留', 'home-130', $conflictIdentity['key']);
eq('冲突时 content_id 为 0', 0, (int) $conflictIdentity['content_id']);

echo "[17] 旧格式（无 content）行为不变\n";
eq('旧格式 explicitContentId 为 0', 0, PersonaProfileService::explicitContentId('./Chat.html?id=home-133'));
eq('旧格式 contentRef 仍是导航数字 133', 133, PersonaProfileService::contentRef('./Chat.html?id=home-133'));
$oldSelf = PersonaProfileService::resolveHomeIdentity([$homeChelseaLegacy], 99, $lookupMigrated);
eq('home-99 仍命中自己', 99, (int) $oldSelf['id']);
eq('home-99 内容仍是 133', 133, (int) $oldSelf['content_id']);
$oldAlias = PersonaProfileService::resolveHomeIdentity([$homeChelseaLegacy], 133, $lookupMigrated);
eq('旧深链 home-133 仍解析到 Chelsea 99', 99, (int) $oldAlias['id']);
eq('旧深链 home-133 标记 via_alias', true, $oldAlias['via_alias']);
eq('旧深链 home-133 内容 133 核证通过', 'Chelsea', (string) ($oldAlias['content']['title'] ?? ''));

echo "[18] explicitContentId 安全边界\n";
eq('非数字 content', 0, PersonaProfileService::explicitContentId('./Chat.html?id=home-1&content=abc'));
eq('content=0', 0, PersonaProfileService::explicitContentId('./Chat.html?id=home-1&content=0'));
eq('重复 content 参数', 0, PersonaProfileService::explicitContentId('./Chat.html?content=1&content=2'));
eq('外站绝对 URL', 0, PersonaProfileService::explicitContentId('https://heygirl.live/Chat.html?id=home-1&content=126'));
eq('协议相对 URL', 0, PersonaProfileService::explicitContentId('//evil.example/Chat.html?content=126'));
eq('反斜杠路径', 0, PersonaProfileService::explicitContentId('.\\Chat.html?content=126'));
eq('路径穿越', 0, PersonaProfileService::explicitContentId('./../Chat.html?content=126'));
eq('非 Chat.html', 0, PersonaProfileService::explicitContentId('./Girls.html?content=126'));
eq('空 link_url', 0, PersonaProfileService::explicitContentId(''));
eq('超过 500 字符', 0, PersonaProfileService::explicitContentId('./Chat.html?content=126&pad=' . str_repeat('a', 500)));
eq('上限 100000 生效', 100000, PersonaProfileService::explicitContentId('./Chat.html?content=100000'));
eq('超过 100000 不算', 0, PersonaProfileService::explicitContentId('./Chat.html?content=100001'));
eq('content 在 id 之前也认', 126, PersonaProfileService::explicitContentId('./Chat.html?content=126&id=home-88'));
eq('只有 content 也认（导航 id 缺省）', 126, PersonaProfileService::explicitContentId('./Chat.html?content=126'));
eq('大小写 CHAT.HTML 也认', 126, PersonaProfileService::explicitContentId('./CHAT.HTML?content=126'));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
