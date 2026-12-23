<?php
require_once 'config.php';
require_once __DIR__ . '/views/site_shared.php';

$user_ip = getUserIP();
$user = lotteryCurrentUser($pdo);

// 未登录则跳转到 OA 账号登录页
if (!$user) {
    logUserAction('history_redirect_login', '成功', '未登录，跳转登录页');
    header('Location: login.php');
    exit;
}

// 分页参数
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 20;
$offset = ($page - 1) * $per_page;

// 筛选参数
$project_filter = $_GET['project'] ?? '';
$result_filter = $_GET['result'] ?? ''; // 'won' 或 'lost'
$start_date = trim($_GET['start_date'] ?? '');
$end_date = trim($_GET['end_date'] ?? '');

// 构建查询条件
$where_conditions = ['lr.user_id = ?'];
$params = [$user['id']];

if ($project_filter) {
    $where_conditions[] = 'lr.project_id = ?';
    $params[] = $project_filter;
}

if ($result_filter === 'won') {
    $where_conditions[] = 'lr.prize_id IS NOT NULL';
} elseif ($result_filter === 'lost') {
    $where_conditions[] = 'lr.prize_id IS NULL';
}

if ($start_date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) {
    $where_conditions[] = 'lr.created_at >= ?';
    $params[] = $start_date . ' 00:00:00';
}

if ($end_date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
    $where_conditions[] = 'lr.created_at <= ?';
    $params[] = $end_date . ' 23:59:59';
}

$where_clause = implode(' AND ', $where_conditions);

// 获取总记录数
$count_sql = "
    SELECT COUNT(*) as total 
    FROM lottery_records lr 
    WHERE {$where_clause}
";
$stmt = $pdo->prepare($count_sql);
$stmt->execute($params);
$total_records = $stmt->fetch()['total'];
$total_pages = ceil($total_records / $per_page);

// 获取抽奖记录
$sql = "
    SELECT lr.*, p.name as prize_name, pr.name as project_name,
           EXISTS(SELECT 1 FROM expense_records er WHERE er.project_id = lr.project_id AND er.user_id = lr.user_id AND er.is_used = 1 AND er.reason REGEXP CONCAT('抽奖记录 #', lr.id, '([^0-9]|$)')) as is_used
    FROM lottery_records lr 
    LEFT JOIN prizes p ON lr.prize_id = p.id 
    JOIN projects pr ON lr.project_id = pr.id
    WHERE {$where_clause}
    ORDER BY lr.created_at DESC, lr.id DESC
    LIMIT {$per_page} OFFSET {$offset}
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll();
logUserAction('history_view', '成功', ['user_id' => $user['id'], 'page' => $page, 'project' => $project_filter, 'result' => $result_filter]);

// 获取所有项目用于筛选
$projects = $pdo->query("SELECT * FROM projects ORDER BY name")->fetchAll();

// 统计信息
$stats_sql = "
    SELECT 
        COUNT(*) as total_draws,
        COUNT(lr.prize_id) as total_wins,
        COUNT(CASE WHEN lr.prize_id IS NULL THEN 1 END) as total_losses
    FROM lottery_records lr 
    WHERE lr.user_id = ?
";
$stmt = $pdo->prepare($stats_sql);
$stmt->execute([$user['id']]);
$stats = $stmt->fetch();

// 待核销/报销总数计算
$pending_sql = "
    SELECT COUNT(*) as total_pending
    FROM lottery_records lr
    WHERE lr.user_id = ? AND lr.prize_id IS NOT NULL
      AND NOT EXISTS (
          SELECT 1 FROM expense_records er 
          WHERE er.project_id = lr.project_id 
            AND er.user_id = lr.user_id 
            AND er.is_used = 1 
            AND er.reason REGEXP CONCAT('抽奖记录 #', lr.id, '([^0-9]|$)')
      )
";
$stmt = $pdo->prepare($pending_sql);
$stmt->execute([$user['id']]);
$total_pending = (int)($stmt->fetch()['total_pending'] ?? 0);
$total_completed = max(0, (int)$stats['total_wins'] - $total_pending);

// 用户可用剩余抽奖总资格
$stmt = $pdo->prepare("SELECT COALESCE(SUM(remaining_times), 0) as total_remaining FROM user_project_times WHERE user_id = ? AND is_visible = 1");
$stmt->execute([$user['id']]);
$total_remaining_times = (int)($stmt->fetch()['total_remaining'] ?? 0);

$win_rate = $stats['total_draws'] > 0 ? round(($stats['total_wins'] / $stats['total_draws']) * 100, 2) : 0;
?>

<!DOCTYPE html>
<html lang="zh-CN" data-zcode-design>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>我的抽奖战绩 - <?php echo htmlspecialchars(SITE_NAME); ?></title>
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
            <a href="index.php">幸运抽奖</a>
            <a href="history.php" aria-current="page">我的战绩</a>
            <a href="admin.php">管理后台</a>
        </nav>
        <div class="who-group">
            <a class="who" href="history.php" title="我的抽奖战绩">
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
        <section class="page-head" aria-labelledby="page-title">
            <div>
                <div class="eyebrow"><span class="dot"></span>个人中心 · 抽奖与报销</div>
                <h1 id="page-title">我的抽奖战绩</h1>
                <p>中奖记录均已实时归档，待报销项目可联系管理员或由管理员在后台审批。</p>
            </div>
            <div class="head-actions">
                <span class="user-chip"><?php echo siteIcon('badge'); ?><?php echo htmlspecialchars($user['name']); ?><span>IP：<?php echo htmlspecialchars($user['ip_address']); ?></span></span>
                <a class="btn btn-gold" href="index.php"><?php echo siteIcon('spark'); ?>返回抽奖大厅</a>
            </div>
        </section>

        <!-- 统计卡 -->
        <section class="stat-row" aria-label="抽奖统计">
            <div class="stat-card">
                <div>
                    <span class="k">累计获得奖品</span>
                    <div class="v">
                        <b class="num"><?php echo (int)$stats['total_wins']; ?></b>
                        <span>件（共抽 <?php echo (int)$stats['total_draws']; ?> 次）</span>
                    </div>
                </div>
                <div class="ic"><?php echo siteIcon('trophy'); ?></div>
            </div>
            <div class="stat-card is-warn">
                <div>
                    <span class="k">待报销奖品</span>
                    <div class="v">
                        <b class="num"><?php echo (int)$total_pending; ?></b>
                        <span>件待审批或报销</span>
                    </div>
                </div>
                <div class="ic"><?php echo siteIcon('receipt'); ?></div>
            </div>
            <div class="stat-card is-ok">
                <div>
                    <span class="k">剩余抽奖配额</span>
                    <div class="v">
                        <b class="num"><?php echo (int)$total_remaining_times; ?></b>
                        <span>次当前可用</span>
                    </div>
                </div>
                <div class="ic"><?php echo siteIcon('ticket'); ?></div>
            </div>
        </section>

        <!-- 筛选与切换 -->
        <section class="toolbar" aria-label="记录筛选">
            <div class="seg" role="group" aria-label="记录状态">
                <button type="button" id="tab-btn-all" aria-pressed="true" onclick="filterTab('all')">全部 (<?php echo count($records); ?>)</button>
                <button type="button" id="tab-btn-pending" aria-pressed="false" onclick="filterTab('pending')">待报销</button>
                <button type="button" id="tab-btn-completed" aria-pressed="false" onclick="filterTab('completed')">已发放/已报销</button>
                <button type="button" id="tab-btn-history" aria-pressed="false" onclick="filterTab('history')">全部抽奖足迹</button>
            </div>

            <form method="GET" id="filter-form" class="filters">
                <div class="filter-field">
                    <label for="start_date">开始日期</label>
                    <input type="date" id="start_date" name="start_date" value="<?php echo htmlspecialchars($start_date); ?>" title="开始日期" onchange="this.form.submit()">
                </div>
                <div class="filter-field">
                    <label for="end_date">结束日期</label>
                    <input type="date" id="end_date" name="end_date" value="<?php echo htmlspecialchars($end_date); ?>" title="结束日期" onchange="this.form.submit()">
                </div>
                <div class="filter-field">
                    <label for="project_filter">抽奖活动</label>
                    <select id="project_filter" name="project" onchange="this.form.submit()">
                        <option value="">所有抽奖活动</option>
                        <?php foreach ($projects as $p): ?>
                            <option value="<?php echo (int)$p['id']; ?>" <?php echo $p['id'] == $project_filter ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($p['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($result_filter): ?>
                    <input type="hidden" name="result" value="<?php echo htmlspecialchars($result_filter); ?>">
                <?php endif; ?>
                <?php if ($start_date || $end_date): ?>
                    <a class="btn-reset" href="?project=<?php echo urlencode($project_filter); ?>&amp;result=<?php echo urlencode($result_filter); ?>" title="清除时间筛选"><?php echo siteIcon('refresh'); ?>重置日期</a>
                <?php endif; ?>
            </form>
        </section>

        <!-- 记录列表 -->
        <section aria-label="抽奖记录列表">
            <div class="record-list" id="rewards-container">
            <?php if (empty($records)): ?>
                <div class="empty">
                    <?php echo siteIcon('inbox'); ?>
                    <strong>暂无抽奖记录</strong>
                    <span>参与抽奖后，所有的获奖成果都将归档于此。</span>
                    <a class="btn btn-gold" href="index.php" style="margin-top:6px"><?php echo siteIcon('spark'); ?>前往抽奖</a>
                </div>
            <?php else: ?>
                <?php foreach ($records as $row):
                    $is_win = !empty($row['prize_id']);
                    $is_used = !empty($row['is_used']);
                    $item_class = !$is_win ? 'reward-history' : ($is_used ? 'reward-completed' : 'reward-pending');
                ?>
                <article class="rec-row <?php echo $item_class; ?> <?php echo !$is_win ? 'is-lost' : ''; ?>">
                    <span class="rec-ico"><?php echo siteIcon(!$is_win ? 'meh' : ($is_used ? 'check-circle' : 'gift')); ?></span>
                    <div class="rec-body">
                        <h2 class="rec-title">
                            <?php echo htmlspecialchars($row['prize_name'] ?: '未中奖 (谢谢参与)'); ?>
                            <?php if (!$is_win): ?>
                            <span class="rec-tags"><span class="tag tag-muted">足迹</span></span>
                            <?php endif; ?>
                        </h2>
                        <div class="rec-meta">
                            <time datetime="<?php echo htmlspecialchars($row['created_at']); ?>"><?php echo date('Y-m-d H:i', strtotime($row['created_at'])); ?></time>
                            <span class="sep" aria-hidden="true">·</span>
                            <span><?php echo htmlspecialchars($row['project_name']); ?></span>
                            <span class="sep" aria-hidden="true">·</span>
                            <span class="rid">#<?php echo (int)$row['id']; ?></span>
                        </div>
                    </div>
                    <?php if ($is_win && !$is_used): ?>
                        <span class="rec-state is-warn"><?php echo siteIcon('clock'); ?>待报销</span>
                    <?php elseif ($is_win && $is_used): ?>
                        <span class="rec-state is-ok"><?php echo siteIcon('check-circle'); ?>已报销</span>
                    <?php else: ?>
                        <span class="rec-state">未中奖</span>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
            <?php endif; ?>
            </div>

            <!-- 分页 -->
            <?php if ($total_pages > 1): ?>
            <div class="pager">
                <div>共 <?php echo (int)$total_records; ?> 条记录 · 当前第 <?php echo (int)$page; ?> / <?php echo (int)$total_pages; ?> 页</div>
                <div class="pager-links">
                    <?php $page_query = '&project=' . urlencode($project_filter) . '&result=' . urlencode($result_filter) . '&start_date=' . urlencode($start_date) . '&end_date=' . urlencode($end_date); ?>
                    <?php if ($page > 1): ?>
                        <a href="?page=<?php echo $page - 1 . $page_query; ?>"><?php echo siteIcon('chevron', 'ico'); ?>上一页</a>
                    <?php endif; ?>
                    <?php if ($page < $total_pages): ?>
                        <a href="?page=<?php echo $page + 1 . $page_query; ?>">下一页<?php echo siteIcon('chevron', 'ico'); ?></a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="tip-bar">
                <span class="tip-l"><?php echo siteIcon('receipt'); ?><span>中奖记录均已实时归档，待报销项目可联系管理员或在管理后台录入审批。</span></span>
                <span>系统数据实时同步存证</span>
            </div>
        </section>
    </div>
</main>

<footer>
    <div class="footer-in">
        <span class="brandline"><i aria-hidden="true"></i><?php echo htmlspecialchars(SITE_NAME); ?> 组委会技术支持</span>
        <span>© <?php echo date('Y'); ?> 内部抽奖系统 · 严禁外传</span>
    </div>
</footer>

<script>
function filterTab(category) {
    var buttons = {
        all: document.getElementById('tab-btn-all'),
        pending: document.getElementById('tab-btn-pending'),
        completed: document.getElementById('tab-btn-completed'),
        history: document.getElementById('tab-btn-history')
    };
    Object.keys(buttons).forEach(function (k) {
        if (buttons[k]) buttons[k].setAttribute('aria-pressed', k === category ? 'true' : 'false');
    });
    var items = document.querySelectorAll('.rec-row');
    items.forEach(function (el) {
        var show = false;
        if (category === 'all') show = !el.classList.contains('reward-history');
        else if (category === 'pending') show = el.classList.contains('reward-pending');
        else if (category === 'completed') show = el.classList.contains('reward-completed');
        else show = true;
        el.classList.toggle('is-hidden', !show);
    });
}
</script>
</body>
</html>
