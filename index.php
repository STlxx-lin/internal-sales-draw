<?php
require_once 'config.php';
require_once __DIR__ . '/views/site_shared.php';

$user_ip = getUserIP();
$user = lotteryCurrentUser($pdo);

// 未登录则跳转到 OA 账号登录页
if (!$user) {
    logUserAction('index_redirect_login', '成功', '未登录，跳转登录页');
    header('Location: login.php');
    exit;
}

// 一次查询获取用户可见的启用项目和次数，避免项目列表逐项查询。
$stmt = $pdo->prepare("SELECT p.*, upt.remaining_times FROM projects p JOIN user_project_times upt ON upt.project_id = p.id AND upt.user_id = ? AND upt.is_visible = 1 WHERE p.status = 1 ORDER BY p.id");
$stmt->execute([$user['id']]);
$projects = $stmt->fetchAll();

// 获取当前选中的项目（默认第一个）
$current_project_id = isset($_GET['project']) ? (int)$_GET['project'] : ($projects[0]['id'] ?? 0);

// 获取当前项目信息
$current_project = null;
foreach ($projects as $project) {
    if ($project['id'] == $current_project_id) {
        $current_project = $project;
        break;
    }
}

// 当前项目来自已过滤权限的项目列表。
$user_project = $current_project;
if (!$current_project) {
    $current_project_id = 0;
}

$remaining_times = $user_project ? $user_project['remaining_times'] : 0;
// 是否在前端展示奖品等级（特等奖/一等奖等标签），默认开启
$show_prize_level = isset($current_project['show_prize_level']) ? (int)$current_project['show_prize_level'] : 1;

// 获取当前项目的奖品（过滤掉概率为0%的奖品，不在转盘和奖品池中显示）
$stmt = $pdo->prepare("SELECT * FROM prizes WHERE project_id = ? AND probability > 0 ORDER BY sort_order, id");
$stmt->execute([$current_project_id]);
$prizes = $stmt->fetchAll();

// 提前计算概率阶梯（概率越低越稀有珍贵，供转盘和奖品池共享）
$distinct_probs = array_values(array_unique(array_map(function($p) {
    return (float)($p['probability'] ?? 0);
}, $prizes)));
sort($distinct_probs);

// 获取用户的抽奖历史（最近20条）
$stmt = $pdo->prepare("
    SELECT lr.*, p.name as prize_name, pr.name as project_name,
           EXISTS(SELECT 1 FROM expense_records er WHERE er.project_id = lr.project_id AND er.user_id = lr.user_id AND er.is_used = 1 AND er.reason REGEXP CONCAT('抽奖记录 #', lr.id, '([^0-9]|$)')) as is_used
    FROM lottery_records lr 
    LEFT JOIN prizes p ON lr.prize_id = p.id 
    JOIN projects pr ON lr.project_id = pr.id
    WHERE lr.user_id = ? 
    ORDER BY lr.created_at DESC, lr.id DESC
    LIMIT 20
");
$stmt->execute([$user['id']]);
$recent_records = $stmt->fetchAll();
logUserAction('index_view', '成功', ['user_id' => $user['id'], 'project_id' => $current_project_id, 'remaining_times' => $remaining_times, 'visible' => $user_project ? 1 : 0]);

?>
<!DOCTYPE html>
<html lang="zh-CN" data-zcode-design>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars(SITE_NAME); ?> - 年会盛典幸运抽奖</title>
<link rel="stylesheet" href="assets/css/site.css">
</head>
<body>
<header class="topbar">
    <div class="topbar-in">
        <a class="brand" href="index.php" aria-label="<?php echo htmlspecialchars(SITE_NAME); ?> 首页">
            <?php echo siteIcon('spark', 'ico-lg'); ?>
            <span><?php echo htmlspecialchars(SITE_NAME); ?></span>
            <small>内部抽奖</small>
        </a>
        <nav class="nav" aria-label="主导航">
            <a href="index.php" aria-current="page">幸运抽奖</a>
            <a href="history.php">我的战绩</a>
            <a href="admin.php">管理后台</a>
        </nav>
        <div class="who-group">
            <a class="who" href="history.php" title="查看我的抽奖记录">
                <?php echo siteIcon('user'); ?>
                <span><?php echo htmlspecialchars($user['name']); ?></span>
                <?php if (!empty($user['oa_account'])): ?><span>OA · <?php echo htmlspecialchars($user['oa_account']); ?></span><?php else: ?><span><?php echo htmlspecialchars($user['ip_address']); ?></span><?php endif; ?>
            </a>
            <a class="who who-logout" href="login.php?action=logout" title="退出登录" aria-label="退出登录">
                <?php echo siteIcon('logout'); ?>
            </a>
        </div>
    </div>
</header>

<main>
    <div class="wrap">

        <!-- 标题与配额 -->
        <section class="stage-head" aria-labelledby="stage-title">
            <div class="stage-title">
                <div class="eyebrow"><span class="dot"></span>内部专属 · 公平公正公开</div>
                <h1 id="stage-title"><?php echo htmlspecialchars($current_project['name'] ?? '请选择抽奖项目'); ?></h1>
                <p>参与年会抽奖，所中奖品自动记入员工档案与待报销清单。</p>
            </div>
            <div class="quota">
                <div class="quota-item">
                    <span class="k">当前项目剩余机会</span>
                    <span class="v">剩余 <b class="num" id="chance-count"><?php echo (int)$remaining_times; ?></b> 次</span>
                </div>
                <span class="quota-sep" aria-hidden="true"></span>
                <div class="quota-item">
                    <span class="k">身份认证状态</span>
                    <span class="pill pill-ok"><?php echo siteIcon('shield'); ?>已核实准入</span>
                </div>
            </div>
        </section>

        <!-- 项目标签 -->
        <nav class="tabs" aria-label="抽奖项目">
            <?php foreach ($projects as $idx => $p):
                $is_active = ($p['id'] == $current_project_id);
            ?>
            <a class="tab" href="?project=<?php echo (int)$p['id']; ?>" <?php echo $is_active ? 'aria-current="true"' : ''; ?>>
                <?php echo siteIcon($idx === 0 ? 'spark' : ($idx === 1 ? 'badge' : 'trophy')); ?>
                <span><?php echo htmlspecialchars($p['name']); ?></span>
                <span class="n" id="project-quota-<?php echo (int)$p['id']; ?>"><?php echo (int)$p['remaining_times']; ?></span>
            </a>
            <?php endforeach; ?>
            <?php if (empty($projects)): ?>
            <span class="tab-empty">暂无可用抽奖项目</span>
            <?php endif; ?>
        </nav>

        <!-- 主舞台 -->
        <div class="stage">
            <!-- 转盘 -->
            <section class="panel wheel-panel" aria-label="抽奖转盘">
                <div class="wheel-stage">
                    <div class="wheel-glow" aria-hidden="true"></div>
                    <div class="wheel-ring" aria-hidden="true"></div>
                    <div class="wheel-gems" aria-hidden="true">
                        <?php
                        // 外环装饰灯：12 颗沿圆周分布
                        $gem_r = 48.6; // 相对转盘半径的百分比
                        for ($g = 0; $g < 12; $g++) {
                            echo '<i style="--a:' . ($g * 30) . 'deg;--r:' . $gem_r . '%"></i>';
                        }
                        ?>
                    </div>

                    <!-- 转盘 SVG -->
                    <div class="wheel-disc" id="wheel-element">
                        <?php
                        // 构建转盘扇区数据：包含当前项目的所有真实奖品
                        $wheel_items = [];
                        $total_prize_probability = 0;
                        foreach ($prizes as $p) {
                            $prob = (float)($p['probability'] ?? 0);
                            $total_prize_probability += $prob;
                            $prob_rank = array_search($prob, $distinct_probs);
                            if ($prob_rank === false) $prob_rank = 99;

                            if (empty($show_prize_level)) {
                                $level_name = '';
                            } elseif ($prob_rank === 0) $level_name = '特等奖';
                            elseif ($prob_rank === 1) $level_name = '一等奖';
                            elseif ($prob_rank === 2) $level_name = '二等奖';
                            elseif ($prob_rank === 3) $level_name = '三等奖';
                            else $level_name = '幸运奖';

                            $wheel_items[] = [
                                'id' => (int)$p['id'],
                                'name' => $p['name'],
                                'level' => $level_name,
                                'probability' => $prob,
                                'is_win' => true
                            ];
                        }
                        // 如果奖品总概率不足100%（存在未中奖空白区）或没有可用奖品，补充"谢谢参与"扇区
                        if (empty($wheel_items) || round($total_prize_probability, 2) < 100) {
                            $wheel_items[] = [
                                'id' => 0,
                                'name' => '谢谢参与',
                                'level' => '再接再厉',
                                'probability' => max(0, round(100 - $total_prize_probability, 2)),
                                'is_win' => false
                            ];
                        }

                        $segment_count = count($wheel_items);
                        $angle_per_segment = $segment_count > 0 ? (360 / $segment_count) : 360;

                        // 扇区配色（低饱和墨色系 + 浅色文字，对比度均 ≥ 8:1）
                        $sector_palette = [
                            ['bg' => '#26344e', 'fg' => '#f1f4fa'], // 石板蓝
                            ['bg' => '#3b2f2a', 'fg' => '#f6efe2'], // 暖炭棕
                            ['bg' => '#1f4a44', 'fg' => '#e7f8f1'], // 深松绿
                            ['bg' => '#543526', 'fg' => '#fdeee2'], // 铜棕
                            ['bg' => '#2f3d55', 'fg' => '#eef3fb'], // 钢蓝
                            ['bg' => '#43322e', 'fg' => '#f7efe6'], // 烟褐
                        ];
                        $sector_none = ['bg' => '#262c38', 'fg' => '#c3cbd9'];
                        // 有等级时的等级色（与奖品池标签一致）
                        $tier_style = [
                            '特等奖' => ['tag_bg' => '#6a4c1a', 'tag_fg' => '#fdf0d2', 'chip_bg' => 'rgba(224,178,90,.15)', 'chip_fg' => '#f3d9a4', 'sector' => ['bg' => '#6a4c1a', 'fg' => '#fdf0d2'], 'icon' => 'trophy'],
                            '一等奖' => ['tag_bg' => '#2b4a73', 'tag_fg' => '#eaf2ff', 'chip_bg' => 'rgba(82,130,196,.16)', 'chip_fg' => '#c3d9fa', 'sector' => ['bg' => '#2b4a73', 'fg' => '#eaf2ff'], 'icon' => 'badge'],
                            '二等奖' => ['tag_bg' => '#1f5748', 'tag_fg' => '#e0f7ef', 'chip_bg' => 'rgba(64,160,134,.16)', 'chip_fg' => '#a9e6d4', 'sector' => ['bg' => '#1f5748', 'fg' => '#e0f7ef'], 'icon' => 'card'],
                            '三等奖' => ['tag_bg' => '#6a2c40', 'tag_fg' => '#ffe6ec', 'chip_bg' => 'rgba(176,84,116,.16)', 'chip_fg' => '#f6c7d5', 'sector' => ['bg' => '#6a2c40', 'fg' => '#ffe6ec'], 'icon' => 'gift'],
                            '幸运奖' => ['tag_bg' => '#26344e', 'tag_fg' => '#f1f4fa', 'chip_bg' => 'rgba(130,146,176,.14)', 'chip_fg' => '#c9d3e6', 'sector' => ['bg' => '#3b2f2a', 'fg' => '#f6efe2'], 'icon' => 'redeem'],
                        ];
                        ?>
                        <svg viewBox="0 0 400 400" role="img" aria-label="抽奖转盘，共 <?php echo $segment_count; ?> 个奖项扇区">
                            <?php if ($segment_count === 1):
                                $item = $wheel_items[0];
                                $st = (!$item['is_win'] ? $sector_none : (empty($show_prize_level) ? $sector_palette[0] : ($tier_style[$item['level']]['sector'] ?? $sector_palette[0])));
                            ?>
                            <circle cx="200" cy="200" r="198" fill="<?php echo $st['bg']; ?>" stroke="#0e1118" stroke-width="2"></circle>
                            <text x="200" y="96" fill="<?php echo $st['fg']; ?>" font-size="14" font-weight="700" text-anchor="middle" dominant-baseline="central"><?php echo htmlspecialchars(empty($show_prize_level) ? mb_substr($item['name'], 0, 8) : $item['level']); ?></text>
                            <?php if (!empty($show_prize_level) && $item['name'] !== $item['level']): ?>
                            <text x="200" y="122" fill="<?php echo $st['fg']; ?>" font-size="13" font-weight="600" text-anchor="middle" dominant-baseline="central"><?php echo htmlspecialchars(mb_substr($item['name'], 0, 8)); ?></text>
                            <?php endif; ?>
                            <?php else:
                                // 扇区文字几何：按扇区数量自适应半径、字号与截断长度，避免相邻标签碰撞
                                $has_level_ring = !empty($show_prize_level) && $segment_count <= 18;
                                $max_level_chars = 3;
                                $fs_level = 12;
                                if ($has_level_ring) {
                                    if ($segment_count <= 10) { $r_name = 105; $r_level = 167; $max_chars = 5; $fs_name = 14.5; }
                                    elseif ($segment_count <= 12) { $r_name = 97; $r_level = 167; $max_chars = 4; $fs_name = 14.5; }
                                    elseif ($segment_count === 13) { $r_name = 112; $r_level = 167; $max_chars = 4; $fs_name = 14.5; }
                                    elseif ($segment_count === 14) { $r_name = 98; $r_level = 167; $max_chars = 3; $fs_name = 14.5; }
                                    elseif ($segment_count === 15) { $r_name = 106; $r_level = 167; $max_chars = 3; $fs_name = 14.5; }
                                    elseif ($segment_count === 16) { $r_name = 113; $r_level = 167; $max_chars = 3; $fs_name = 14.5; }
                                    else { $r_name = 127; $r_level = 175.5; $max_chars = 3; $max_level_chars = 2; $fs_name = 14.5; }
                                } else {
                                    if ($segment_count <= 10) { $r_name = 114; $max_chars = 6; }
                                    elseif ($segment_count === 11) { $r_name = 129; $max_chars = 6; }
                                    elseif ($segment_count === 12) { $r_name = 123; $max_chars = 6; }
                                    elseif ($segment_count === 13) { $r_name = 133; $max_chars = 5; }
                                    elseif ($segment_count === 14) { $r_name = 140.5; $max_chars = 5; }
                                    elseif ($segment_count === 15) { $r_name = 130; $max_chars = 4; }
                                    elseif ($segment_count === 16) { $r_name = 139; $max_chars = 4; }
                                    elseif ($segment_count <= 18) { $r_name = 127; $max_chars = 3; }
                                    else { $r_name = 133; $max_chars = 2; }
                                    $fs_name = 15;
                                    $r_level = 172;
                                }
                                for ($i = 0; $i < $segment_count; $i++):
                                    $item = $wheel_items[$i];
                                    $start_deg = $i * $angle_per_segment;
                                    $end_deg = ($i + 1) * $angle_per_segment;
                                    $start_rad = deg2rad($start_deg);
                                    $end_rad = deg2rad($end_deg);
                                    $x1 = 200 + 198 * cos($start_rad);
                                    $y1 = 200 + 198 * sin($start_rad);
                                    $x2 = 200 + 198 * cos($end_rad);
                                    $y2 = 200 + 198 * sin($end_rad);
                                    $large_arc = ($angle_per_segment > 180) ? 1 : 0;

                                    if (!$item['is_win']) {
                                        $st = $sector_none;
                                    } elseif (empty($show_prize_level)) {
                                        $st = $sector_palette[$i % count($sector_palette)];
                                    } else {
                                        $st = $tier_style[$item['level']]['sector'] ?? $sector_palette[$i % count($sector_palette)];
                                    }

                                    $center_deg = $start_deg + ($angle_per_segment / 2);
                            ?>
                            <path d="M200 200 L<?php echo round($x1, 2); ?> <?php echo round($y1, 2); ?> A198 198 0 <?php echo $large_arc; ?> 1 <?php echo round($x2, 2); ?> <?php echo round($y2, 2); ?> Z" fill="<?php echo $st['bg']; ?>" stroke="#0e1118" stroke-width="2"></path>
                            <g transform="rotate(<?php echo $center_deg; ?> 200 200)">
                                <?php
                                // 左半圈（90°~270°）文字各自绕锚点翻转 180°，避免倒置
                                $need_flip = ($center_deg > 90 && $center_deg < 270);
                                $flip_name = $need_flip ? ' transform="rotate(180 ' . (200 + $r_name) . ' 200)"' : '';
                                $flip_level = $need_flip ? ' transform="rotate(180 ' . (200 + $r_level) . ' 200)"' : '';
                                ?>
                                <?php if ($has_level_ring && !empty($item['level'])): ?>
                                <text<?php echo $flip_level; ?> x="<?php echo 200 + $r_level; ?>" y="200" fill="<?php echo $st['fg']; ?>" font-size="<?php echo $fs_level; ?>" font-weight="600" text-anchor="middle" dominant-baseline="central" opacity=".82"><?php echo htmlspecialchars(mb_substr($item['level'], 0, $max_level_chars)); ?></text>
                                <text<?php echo $flip_name; ?> x="<?php echo 200 + $r_name; ?>" y="200" fill="<?php echo $st['fg']; ?>" font-size="<?php echo $fs_name; ?>" font-weight="700" text-anchor="middle" dominant-baseline="central"><?php echo htmlspecialchars(mb_substr($item['name'], 0, $max_chars)); ?></text>
                                <?php else: ?>
                                <text<?php echo $flip_name; ?> x="<?php echo 200 + $r_name; ?>" y="200" fill="<?php echo $st['fg']; ?>" font-size="<?php echo $fs_name; ?>" font-weight="700" text-anchor="middle" dominant-baseline="central"><?php echo htmlspecialchars(mb_substr($item['name'], 0, $max_chars)); ?></text>
                                <?php endif; ?>
                            </g>
                            <?php endfor;
                            endif; ?>
                        </svg>
                    </div>

                    <!-- 指针 -->
                    <div class="pointer" aria-hidden="true"><span class="tri"></span><span class="cap"></span></div>

                    <!-- 中心抽奖按钮 -->
                    <button class="hub" id="spin-btn" type="button" onclick="spinWheel()" <?php echo $remaining_times <= 0 ? 'disabled' : ''; ?> aria-label="立即抽奖，消耗 1 次机会">
                        <?php echo siteIcon('spark', 'ico'); ?>
                        <span class="hub-label" id="spin-text">立即抽奖</span>
                        <span class="hub-sub" id="spin-sub">消耗 1 次</span>
                    </button>
                </div>

                <div class="wheel-actions">
                    <button class="btn btn-gold" type="button" onclick="spinWheel()" <?php echo $remaining_times <= 0 ? 'disabled' : ''; ?>>
                        <?php echo siteIcon('spark'); ?>单次抽奖
                    </button>
                    <a class="btn btn-ghost" href="history.php">
                        <?php echo siteIcon('history'); ?>历史与报销
                    </a>
                    <button class="btn btn-ghost" type="button" onclick="openRulesModal()">
                        <?php echo siteIcon('info'); ?>抽奖规则说明
                    </button>
                </div>
            </section>

            <!-- 我的中奖记录 -->
            <aside class="panel log-panel" aria-label="我的中奖记录">
                <?php
                $win_records = array_values(array_filter($recent_records, function ($rec) {
                    return !empty($rec['prize_name']);
                }));
                $log_limit = 5;
                $log_records = array_slice($win_records, 0, $log_limit);
                $log_more = max(0, count($win_records) - count($log_records));
                ?>
                <div class="log-head">
                    <h2><?php echo siteIcon('gift'); ?>我的中奖记录</h2>
                    <span class="count">最近 <?php echo count($win_records); ?> 笔</span>
                </div>
                <ul class="log-list">
                    <?php
                    $has_wins = false;
                    foreach ($log_records as $rec):
                        if ($rec['prize_name']):
                            $has_wins = true;
                    ?>
                    <li class="rec">
                        <span class="rec-ico"><?php echo siteIcon('gift'); ?></span>
                        <div class="rec-main">
                            <div class="rec-name"><?php echo htmlspecialchars($rec['prize_name']); ?></div>
                            <div class="rec-meta">
                                <span><?php echo htmlspecialchars($rec['project_name']); ?></span>
                                <span class="sep" aria-hidden="true">·</span>
                                <time datetime="<?php echo htmlspecialchars($rec['created_at']); ?>"><?php echo date('m-d H:i', strtotime($rec['created_at'])); ?></time>
                            </div>
                        </div>
                        <?php if ($rec['is_used']): ?>
                        <span class="pill pill-ok">已报销</span>
                        <?php else: ?>
                        <span class="pill pill-warn">待报销</span>
                        <?php endif; ?>
                    </li>
                    <?php endif; endforeach; ?>
                    <?php if (!$has_wins): ?>
                    <li>
                        <div class="empty">
                            <?php echo siteIcon('gift'); ?>
                            <span>暂无中奖记录，快去启动转盘试试手气吧。</span>
                        </div>
                    </li>
                    <?php endif; ?>
                </ul>
                <div class="log-foot">
                    <a href="history.php"><?php echo $log_more > 0 ? '还有 ' . $log_more . ' 笔更早记录 · 查看全部' : '前往抽奖战绩 / 查看我的奖品'; ?> <?php echo siteIcon('arrow'); ?></a>
                </div>
            </aside>
        </div>

        <!-- 奖品池 -->
        <section class="panel pool" aria-labelledby="pool-title">
            <div class="pool-head">
                <h2 id="pool-title">本轮活动奖品池</h2>
                <p>当前项目 <b>【<?php echo htmlspecialchars($current_project['name'] ?? '未选择'); ?>】</b> 所包含的奖品配额及库存</p>
            </div>
            <div class="pool-grid">
                <?php
                $distinct_probs = array_values(array_unique(array_map(function($p) {
                    return (float)($p['probability'] ?? 0);
                }, $prizes)));
                sort($distinct_probs);

                foreach ($prizes as $idx => $prize):
                    $is_infinite = ($prize['remaining_quantity'] >= 999999);
                    $is_empty = (!$is_infinite && $prize['remaining_quantity'] <= 0);
                    $prob = (float)($prize['probability'] ?? 0);
                    $prob_rank = array_search($prob, $distinct_probs);
                    if ($prob_rank === false) $prob_rank = 99;

                    if (empty($show_prize_level)) {
                        $tier_name = ''; $tier_fg = ''; $tier_bg = ''; $tier_icon = 'gift';
                    } elseif ($prob_rank === 0) {
                        $tier_name = '特等奖'; $tier_fg = $tier_style['特等奖']['chip_fg']; $tier_bg = $tier_style['特等奖']['chip_bg']; $tier_icon = $tier_style['特等奖']['icon'];
                    } elseif ($prob_rank === 1) {
                        $tier_name = '一等奖'; $tier_fg = $tier_style['一等奖']['chip_fg']; $tier_bg = $tier_style['一等奖']['chip_bg']; $tier_icon = $tier_style['一等奖']['icon'];
                    } elseif ($prob_rank === 2) {
                        $tier_name = '二等奖'; $tier_fg = $tier_style['二等奖']['chip_fg']; $tier_bg = $tier_style['二等奖']['chip_bg']; $tier_icon = $tier_style['二等奖']['icon'];
                    } elseif ($prob_rank === 3) {
                        $tier_name = '三等奖'; $tier_fg = $tier_style['三等奖']['chip_fg']; $tier_bg = $tier_style['三等奖']['chip_bg']; $tier_icon = $tier_style['三等奖']['icon'];
                    } else {
                        $tier_name = '幸运奖'; $tier_fg = $tier_style['幸运奖']['chip_fg']; $tier_bg = $tier_style['幸运奖']['chip_bg']; $tier_icon = $tier_style['幸运奖']['icon'];
                    }
                ?>
                <article class="prize <?php echo $is_empty ? 'is-empty' : ''; ?>">
                    <div class="prize-top">
                        <span class="prize-ico"><?php echo siteIcon($tier_icon); ?></span>
                        <?php if (!empty($show_prize_level)): ?>
                        <span class="tier" style="color:<?php echo $tier_fg; ?>"><?php echo $tier_name; ?></span>
                        <?php endif; ?>
                    </div>
                    <h3 class="prize-name"><?php echo htmlspecialchars($prize['name']); ?></h3>
                    <p class="prize-left">
                        <?php if ($is_infinite): ?>
                            库存充足
                        <?php elseif ($is_empty): ?>
                            已抢完
                        <?php else: ?>
                            剩余 <?php echo (int)$prize['remaining_quantity']; ?> 份
                        <?php endif; ?>
                    </p>
                </article>
                <?php endforeach; ?>
                <?php if (empty($prizes)): ?>
                <div class="empty" style="grid-column: 1 / -1;">当前项目暂未配置奖品</div>
                <?php endif; ?>
            </div>
        </section>
    </div>
</main>

<!-- 中奖结果弹窗 -->
<div class="overlay" id="win-modal" role="dialog" aria-modal="true" aria-labelledby="modal-title" aria-hidden="true">
    <div class="dialog" id="modal-content">
        <div class="result-icon" id="modal-icon-wrap"><?php echo siteIcon('spark', 'ico'); ?></div>
        <div class="result-eyebrow" id="modal-sub">CONGRATULATIONS</div>
        <h3 id="modal-title"><?php echo htmlspecialchars($current_project['name'] ?? '恭喜中奖'); ?></h3>
        <p id="win-message">您抽中了 <strong id="win-prize-name"></strong>，奖品已凭工号写入个人账户。</p>
        <div class="dialog-actions">
            <button class="btn btn-ghost" type="button" onclick="closeModal()">好的，收下</button>
            <button class="btn btn-gold" type="button" onclick="closeModal(); location.reload();">再抽一次</button>
        </div>
    </div>
</div>

<!-- 规则说明弹窗 -->
<div class="overlay" id="rules-modal" role="dialog" aria-modal="true" aria-labelledby="rules-title" aria-hidden="true">
    <div class="dialog dialog-lg">
        <div class="rules-head">
            <h3 id="rules-title"><?php echo siteIcon('info'); ?>年终盛典抽奖规则说明</h3>
            <button type="button" onclick="closeRulesModal()" aria-label="关闭规则说明"><?php echo siteIcon('close'); ?></button>
        </div>
        <ol class="rules-list">
            <li><span class="step">1</span><b>资格与次数：</b>凡在册员工均享有管理员统一分配的项目专属抽奖配额，实时在线核验，扣完即止。</li>
            <li><span class="step">2</span><b>结果公示与公证：</b>所有抽奖请求均由后端核心服务即时计算，现场与后台数据实时同步上链，杜绝暗箱操作。</li>
            <li><span class="step">3</span><b>奖品领取与报销：</b>中奖后系统自动归档记录，员工可在“我的战绩 / 抽奖历史”中凭工号提交报销申请或由管理员直接审批发放。</li>
        </ol>
        <button class="btn btn-gold" type="button" style="width:100%" onclick="closeRulesModal()">我已知晓</button>
    </div>
</div>

<footer>
    <div class="footer-in">
        <span class="brandline"><i aria-hidden="true"></i><?php echo htmlspecialchars(SITE_NAME); ?> 组委会技术支持</span>
        <span>© <?php echo date('Y'); ?> 内部系统严禁外传</span>
    </div>
</footer>

<script>
    var remainingChances = <?php echo (int)$remaining_times; ?>;
    var currentRotation = 0;
    var isRotating = false;
    var currentProjectId = <?php echo (int)$current_project_id; ?>;
    var currentProjectName = <?php echo json_encode($current_project['name'] ?? '幸运抽奖', JSON_UNESCAPED_UNICODE); ?>;
    var segments = <?php echo json_encode($wheel_items, JSON_UNESCAPED_UNICODE); ?>;
    var anglePerSegment = 360 / segments.length;

    var ICON_SPARK = '<?php echo siteIcon('spark', 'ico'); ?>';
    var ICON_SYNC = '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 10-2.3 5.7M20 4v7h-7"/></svg>';
    var ICON_MISS = '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 017 0M9 9.5v.2M15 9.5v.2"/></svg>';

    function updateQuotaDisplay(count) {
        var quotaEl = document.getElementById('chance-count');
        if (quotaEl) quotaEl.textContent = count;
        var tabQuotaEl = document.getElementById('project-quota-' + currentProjectId);
        if (tabQuotaEl) tabQuotaEl.textContent = count;
        var spinBtn = document.getElementById('spin-btn');
        if (spinBtn && count <= 0) {
            spinBtn.disabled = true;
        }
        var actionBtns = document.querySelectorAll('.wheel-actions .btn-gold');
        actionBtns.forEach(function (b) { if (count <= 0) b.disabled = true; });
    }

    function setSpinState(busy) {
        var spinBtn = document.getElementById('spin-btn');
        var spinText = document.getElementById('spin-text');
        var spinSub = document.getElementById('spin-sub');
        if (!spinBtn) return;
        spinBtn.classList.toggle('is-busy', busy);
        if (busy) {
            spinBtn.setAttribute('aria-busy', 'true');
            if (spinText) spinText.textContent = '开奖中';
            if (spinSub) spinSub.textContent = '请稍候';
            spinBtn.querySelector('.ico').outerHTML = ICON_SYNC;
        } else {
            spinBtn.removeAttribute('aria-busy');
            if (spinText) spinText.textContent = '立即抽奖';
            if (spinSub) spinSub.textContent = '消耗 1 次';
            spinBtn.querySelector('.ico').outerHTML = ICON_SPARK;
        }
    }

    function spinWheel() {
        if (isRotating) return;
        if (remainingChances <= 0) {
            alert("您的抽奖配额已用尽，感谢参与！");
            return;
        }

        isRotating = true;
        setSpinState(true);

        fetch('lottery.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ project_id: currentProjectId })
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (!data.success) {
                alert(data.message || '抽奖失败，请重试');
                isRotating = false;
                setSpinState(false);
                return;
            }

            remainingChances = data.remaining_times;
            updateQuotaDisplay(remainingChances);

            var wheel = document.getElementById('wheel-element');

            // 查找实际抽中奖品对应的扇区索引（支持数字/字符串类型自适应及名称精准匹配）
            var targetIndex = -1;
            if (data.prize && data.prize.id !== undefined && data.prize.id !== null) {
                targetIndex = segments.findIndex(function (s) { return s.id == data.prize.id; });
                if (targetIndex === -1 && data.prize.name) {
                    targetIndex = segments.findIndex(function (s) { return s.name === data.prize.name; });
                }
            }
            // 如果没找到或未中奖，定位到"谢谢参与"扇区
            if (targetIndex === -1) {
                targetIndex = segments.findIndex(function (s) { return !s.is_win || s.name === '谢谢参与'; });
                if (targetIndex === -1) targetIndex = segments.length - 1;
            }

            // 计算该扇区正中位置角度（相对于0度即3点钟方向顺时针角）
            var centerAngle = (targetIndex * anglePerSegment) + (anglePerSegment / 2);
            // 指针位于12点钟方向（即270度）。转盘顺时针旋转 R 度后，中心点到达 270 度需满足: (centerAngle + R) mod 360 = 270
            var targetMod = ((270 - (centerAngle % 360) + 360) % 360);
            var currentMod = ((currentRotation % 360) + 360) % 360;
            var delta = targetMod - currentMod;
            if (delta <= 0) delta += 360;
            var extraLaps = 5 * 360; // 额外平滑转5圈
            currentRotation += extraLaps + delta;

            var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (reduceMotion) {
                wheel.classList.remove('is-spinning');
                wheel.style.transform = 'rotate(' + currentRotation + 'deg)';
            } else {
                wheel.classList.add('is-spinning');
                // 强制一次回流，确保 transition 从当前角度起算
                void wheel.offsetWidth;
                wheel.style.transform = 'rotate(' + currentRotation + 'deg)';
            }

            var wait = reduceMotion ? 60 : 4600;
            setTimeout(function () {
                isRotating = false;
                setSpinState(false);

                if (data.prize) {
                    showModal(data.prize.name, true);
                } else {
                    showModal('很遗憾，这次未中奖', false);
                }
            }, wait);
        })
        .catch(function (err) {
            console.error(err);
            alert("网络通信异常，请重试！");
            isRotating = false;
            setSpinState(false);
        });
    }

    var lastFocused = null;
    var lastFocusedRules = null;

    function showModal(prizeName, isWin) {
        var modal = document.getElementById('win-modal');
        var content = document.getElementById('modal-content');
        var msg = document.getElementById('win-message');
        var title = document.getElementById('modal-title');
        var sub = document.getElementById('modal-sub');
        var iconWrap = document.getElementById('modal-icon-wrap');

        if (isWin) {
            sub.textContent = "CONGRATULATIONS";
            title.textContent = currentProjectName;
            iconWrap.innerHTML = ICON_SPARK;
            msg.innerHTML = '恭喜您在【' + escapeHtml(currentProjectName) + '】中抽中 <strong>' + escapeHtml(prizeName) + '</strong>，奖品已凭工号存入记录。';
        } else {
            sub.textContent = "THANK YOU FOR PARTICIPATING";
            title.textContent = currentProjectName;
            iconWrap.innerHTML = ICON_MISS;
            msg.innerHTML = '<span>' + escapeHtml(prizeName) + '，好运就在下一次！</span>';
        }

        lastFocused = document.activeElement;
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        setTimeout(function () { content.querySelector('.btn-gold').focus(); }, 30);
    }

    function closeModal() {
        var modal = document.getElementById('win-modal');
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        if (lastFocused && lastFocused.focus) lastFocused.focus();
    }

    function openRulesModal() {
        var modal = document.getElementById('rules-modal');
        lastFocusedRules = document.activeElement;
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        setTimeout(function () { modal.querySelector('.rules-head button').focus(); }, 30);
    }

    function closeRulesModal() {
        var modal = document.getElementById('rules-modal');
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        if (lastFocusedRules && lastFocusedRules.focus) lastFocusedRules.focus();
    }

    function escapeHtml(str) {
        return String(str).replace(/[&<>"']/g, function (c) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
        });
    }

    // Esc 关闭弹窗；Tab 在弹窗内循环焦点
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            if (document.getElementById('win-modal').classList.contains('is-open')) closeModal();
            else if (document.getElementById('rules-modal').classList.contains('is-open')) closeRulesModal();
            return;
        }
        if (e.key !== 'Tab') return;
        var open = document.querySelector('.overlay.is-open');
        if (!open) return;
        var focusables = open.querySelectorAll('button, a[href], [tabindex]:not([tabindex="-1"])');
        if (!focusables.length) return;
        var first = focusables[0], last = focusables[focusables.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });

    // 点击遮罩关闭
    document.querySelectorAll('.overlay').forEach(function (ov) {
        ov.addEventListener('mousedown', function (e) {
            if (e.target === ov) {
                if (ov.id === 'win-modal') closeModal(); else closeRulesModal();
            }
        });
    });
</script>
</body>
</html>
