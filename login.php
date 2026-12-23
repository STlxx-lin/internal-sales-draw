<?php
require_once 'config.php';
require_once __DIR__ . '/views/site_shared.php';
require_once __DIR__ . '/views/oa_sso.php';

// 退出登录
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    lotteryLogoutUser();
    logUserAction('logout', '成功', '用户退出登录');
    header('Location: login.php');
    exit;
}

// 已登录直接进入抽奖首页
$current_user = lotteryCurrentUser($pdo);
if ($current_user) {
    header('Location: index.php');
    exit;
}

// 自动发起 OA 单点登录（同机访问自动收敛到 127.0.0.1 回环地址完成 SSO；?manual=1/POST/远端访问走手动账号登录）
$manual = isset($_GET['manual']) && $_GET['manual'] === '1';
$same_machine = ssoSameMachineRequest();
$sso_local_only = isset($_GET['sso']) && $_GET['sso'] === 'local_only';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !$manual && $same_machine) {
    list($reqHost, $reqPort) = ssoSplitHostPort($_SERVER['HTTP_HOST'] ?? '', $_SERVER['SERVER_PORT'] ?? '8888');
    if (!ssoIsLoopbackHost($reqHost)) {
        // 通过本机 LAN IP 访问：先切到回环地址，保证 OIDC 回调与 session 一致
        header('Location: ' . ssoLoopbackBaseUrl() . '/login.php');
        exit;
    }
    header('Location: oa_sso.php?start=1');
    exit;
}

$error = '';
$account = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $account = trim($_POST['account'] ?? '');
    if ($account === '') {
        $error = '请输入 OA 系统账号';
        logUserAction('login', '失败', ['message' => '账号为空']);
    } else {
        list($user, $login_error) = oaLoginByAccount($pdo, $account);
        if ($user) {
            lotteryLoginUser($user);
            logUserAction('login', '成功', ['user_id' => (int)$user['id'], 'oa_account' => $account]);
            header('Location: index.php');
            exit;
        }
        $error = $login_error ?: '登录失败，请重试';
        logUserAction('login', '失败', ['account' => $account, 'message' => $error]);
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN" data-zcode-design>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>账号登录 - <?php echo htmlspecialchars(SITE_NAME); ?></title>
<link rel="stylesheet" href="assets/css/site.css">
</head>
<body class="auth-page">
<header class="topbar">
    <div class="topbar-in">
        <a class="brand" href="index.php" aria-label="<?php echo htmlspecialchars(SITE_NAME); ?> 首页">
            <?php echo siteIcon('spark', 'ico-lg'); ?>
            <span><?php echo htmlspecialchars(SITE_NAME); ?></span>
            <small>内部抽奖</small>
        </a>
        <a class="who" href="admin.php" title="管理员入口">
            <?php echo siteIcon('shield'); ?>
            <span>管理员入口</span>
        </a>
    </div>
</header>

<main class="auth-main">
    <section class="auth-card" aria-labelledby="auth-title">
        <div class="auth-head">
            <span class="auth-icon"><?php echo siteIcon('shield', 'ico-lg'); ?></span>
            <div class="eyebrow"><span class="dot"></span>OA 系统账号 · 免密登录</div>
            <h1 id="auth-title"><?php echo htmlspecialchars(SITE_NAME); ?></h1>
            <p>已通过 OA 单点登录自动识别；如需手动登录，请输入您的 OA 系统账号（如 <b>Ethan</b>）。</p>
        </div>

        <?php if (!empty($sso_local_only) || !$same_machine): ?>
        <div class="notice notice-warn" role="status">
            <?php echo siteIcon('info'); ?>
            <span>OA 单点登录仅支持在 OA 所在电脑（本机）使用；当前为其他设备访问，请使用账号手动登录。</span>
        </div>
        <?php endif; ?>

        <?php if ($error): ?>
        <div class="notice notice-error" role="alert">
            <?php echo siteIcon('alert'); ?>
            <span><?php echo htmlspecialchars($error); ?></span>
        </div>
        <?php endif; ?>

        <form method="POST" class="auth-form" novalidate>
            <div class="field">
                <label for="account">OA 系统账号</label>
                <input type="text"
                       id="account"
                       name="account"
                       value="<?php echo htmlspecialchars($account); ?>"
                       placeholder="请输入 OA 用户名（例如 Ethan）"
                       autocomplete="username"
                       required
                       maxlength="100">
            </div>

            <div class="auth-ip">
                <span>当前访问 IP</span>
                <b class="num"><?php echo htmlspecialchars(getUserIP()); ?></b>
            </div>

            <button type="submit" class="btn-auth">
                <?php echo siteIcon('arrow'); ?>登录抽奖大厅
            </button>
        </form>

        <ul class="auth-tips">
            <li><?php echo siteIcon('info'); ?><span>登录账号由 OA 系统统一维护，无需密码。</span></li>
            <li><?php echo siteIcon('info'); ?><span>支持 OA 用户名、昵称、邮箱前缀，以及本系统登记的中文名/英文名自动识别，登录后自动绑定。</span></li>
            <li><?php echo siteIcon('info'); ?><span>如提示未登记，请联系管理员在后台「用户管理」中添加用户。</span></li>
        </ul>
        <p class="auth-foot" style="text-align:center"><a href="oa_sso.php?start=1">使用 OA 单点登录</a></p>
    </section>
</main>

<footer>
    <div class="footer-in">
        <span class="brandline"><i aria-hidden="true"></i><?php echo htmlspecialchars(SITE_NAME); ?> 组委会技术支持</span>
        <span>© <?php echo date('Y'); ?> 内部系统严禁外传</span>
    </div>
</footer>

<script>
document.getElementById('account').focus();
</script>
</body>
</html>
