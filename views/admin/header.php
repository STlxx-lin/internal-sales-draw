<?php
// views/admin/header.php - 后台统一公共头部与侧边栏
/**
 * 接收参数:
 * $active_tab: 'dashboard' | 'projects' | 'prizes' | 'users' | 'user-times' | 'records' | 'expense' | 'settings'
 * $page_title: 页面标题文本（可选）
 * $message: 成功提示信息（可选）
 * $error: 错误提示信息（可选）
 * $record_summary: 报销概览数据（可选）
 * $base_prefix: 页面相对后台目录的根前缀；后台子页留空，站点根目录页面（如 expense.php）传空字符串。
 *              后台子页默认前缀为 '../'，根目录页面为 ''。
 */
$active_tab = $active_tab ?? 'dashboard';
$page_title = $page_title ?? '管理后台';
if (!isset($base_prefix) || !in_array($base_prefix, ['../', ''], true)) {
    $base_prefix = '../';
}
$root_dir = $base_prefix === '' ? '' : '../';
$admin_dir = $base_prefix === '' ? 'admin/' : '';
if (!function_exists('adminNavClass')) {
    function adminNavClass($tab, $active_tab) {
        return $tab === $active_tab
            ? 'tab-button py-4 px-1 border-b-2 font-medium text-sm border-blue-500 text-blue-600 font-bold'
            : 'tab-button py-4 px-1 border-b-2 font-medium text-sm border-transparent text-gray-500 hover:text-gray-700';
    }
}
if (!isset($record_summary) && isset($pdo)) {
    if (function_exists('adminRecordSummary')) {
        $record_summary = adminRecordSummary($pdo);
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - <?= defined('SITE_NAME') ? htmlspecialchars(SITE_NAME) : '抽奖系统' ?></title>
    <link rel="stylesheet" href="<?= $root_dir ?>font-awesome-4.7.0/css/font-awesome.min.css">
    <link rel="stylesheet" href="<?= $root_dir ?>assets/css/fa-aliases.css">
    <link rel="stylesheet" href="<?= $root_dir ?>assets/css/ui.css">
    <link rel="stylesheet" href="<?= $root_dir ?>assets/css/admin.css">
</head>
<body>
    <div class="container mx-auto px-4 py-8">
        <header class="admin-header">
            <div>
                <div class="eyebrow">SALES OPERATIONS / 销售运营</div>
                <h1>抽奖与报销工作台</h1>
                <p>集中管理活动与中奖记录，让每一笔报销清晰有序。</p>
            </div>
            <a href="<?= $root_dir ?>index.php" target="_blank"><i class="fa fa-external-link mr-2"></i>打开抽奖首页</a>
        </header>

        <?php if (defined('PREVIEW_MODE') && PREVIEW_MODE): ?>
            <div class="admin-preview">测试环境 · 使用独立演示数据，可以放心体验快速报销。</div>
        <?php endif; ?>

        <?php if (isset($record_summary) && is_array($record_summary)): ?>
        <section class="admin-stats" aria-label="报销概览">
            <div class="admin-stat featured">
                <small>待报销中奖记录</small>
                <strong id="summary-pending"><?= (int)($record_summary['pending'] ?? 0) ?></strong>
                <span>选择中奖记录，即可快速处理</span>
            </div>
            <div class="admin-stat">
                <small>已完成报销</small>
                <strong id="summary-used"><?= (int)($record_summary['used'] ?? 0) ?></strong>
                <span>报销凭证与操作历史已保存</span>
            </div>
            <div class="admin-stat">
                <small>累计抽奖记录</small>
                <strong id="summary-total"><?= (int)($record_summary['total'] ?? 0) ?></strong>
                <span>覆盖全部活动与参与员工</span>
            </div>
        </section>
        <?php endif; ?>

        <!-- 全局消息提示 -->
        <?php if (!empty($message)): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6">
                <i class="fa fa-check-circle mr-2"></i>
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($error)): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6">
                <i class="fa fa-exclamation-circle mr-2"></i>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <!-- 主面板容器 -->
        <div class="admin-panel">
            <aside class="admin-sidebar">
                <div class="admin-brand">
                    SALES<span style="color:var(--accent)">.</span> 后台
                    <small>REWARDS &amp; EXPENSES</small>
                </div>
                <p>工作空间</p>
                <nav class="-mb-px flex space-x-8 px-6">
                    <a href="<?= $admin_dir ?>index.php" id="tab-dashboard" class="<?= adminNavClass('dashboard', $active_tab) ?>">
                        <i class="fa fa-dashboard mr-2"></i>概览面板
                    </a>
                    <a href="<?= $admin_dir ?>projects.php" id="tab-projects" class="<?= adminNavClass('projects', $active_tab) ?>">
                        <i class="fa fa-sitemap mr-2"></i>项目管理
                    </a>
                    <a href="<?= $admin_dir ?>prizes.php" id="tab-prizes" class="<?= adminNavClass('prizes', $active_tab) ?>">
                        <i class="fa fa-gift mr-2"></i>奖品管理
                    </a>
                    <a href="<?= $admin_dir ?>users.php" id="tab-users" class="<?= adminNavClass('users', $active_tab) ?>">
                        <i class="fa fa-users mr-2"></i>用户管理
                    </a>
                    <a href="<?= $admin_dir ?>user_times.php" id="tab-user-times" class="<?= adminNavClass('user-times', $active_tab) ?>">
                        <i class="fa fa-clock-o mr-2"></i>次数分配
                    </a>
                    <a href="<?= $admin_dir ?>lottery_records.php" id="tab-records" class="<?= adminNavClass('records', $active_tab) ?>">
                        <i class="fa fa-history mr-2"></i>抽奖记录
                    </a>
                    <a href="<?= $root_dir ?>expense.php" id="tab-expense" class="<?= adminNavClass('expense', $active_tab) ?>">
                        <i class="fa fa-money mr-2"></i>报销管理
                    </a>
                    <a href="<?= $admin_dir ?>settings.php" id="tab-settings" class="<?= adminNavClass('settings', $active_tab) ?>">
                        <i class="fa fa-link mr-2"></i>接口设置
                    </a>
                    <a href="<?= $admin_dir ?>index.php?action=logout" onclick="return confirm('确定要退出登录吗？')" id="tab-logout" class="tab-button py-4 px-1 border-b-2 font-medium text-sm border-transparent text-gray-500 hover:text-gray-700">
                        <i class="fa fa-sign-out mr-2"></i>退出登录
                    </a>
                </nav>
                <div class="sidebar-foot">● 管理员工作空间</div>
            </aside>

            <!-- 子页面内容开始 -->
            <div class="tab-content p-6 flex-1 min-w-0">
