<?php
// oa_sso.php - OA 单点登录入口与回调
require_once 'config.php';
require_once __DIR__ . '/views/site_shared.php';
require_once __DIR__ . '/views/oa_sso.php';

lotterySessionStart();

// 步骤1：发起登录（跳转到 OA 授权页）
if (isset($_GET['start'])) {
    $current = lotteryCurrentUser($pdo);
    if ($current) {
        header('Location: index.php');
        exit;
    }
    // OA 的 OIDC 动态注册只允许 http 回环回调地址：
    // - 同机 LAN 入口先收敛到回环地址走授权码流程
    // - 其他设备走 OA 设备码流程（oa_sso_device.php），无需回调地址
    list($host, $port) = ssoSplitHostPort($_SERVER['HTTP_HOST'] ?? '', $_SERVER['SERVER_PORT'] ?? '8888');
    if (!ssoIsLoopbackHost($host)) {
        if (ssoSameMachineRequest()) {
            header('Location: ' . ssoLoopbackBaseUrl() . '/oa_sso.php?start=1');
            exit;
        }
        header('Location: oa_sso_device.php');
        exit;
    }
    $callback = ssoCurrentCallbackUrl();
    $authUrl = ssoBuildAuthorizeUrl($pdo, $callback);
    header('Location: ' . $authUrl);
    exit;
}

// 步骤2：OA 回调（携带 code 和 state）
$code = trim((string)($_GET['code'] ?? ''));
$state = trim((string)($_GET['state'] ?? ''));
$ssoError = trim((string)($_GET['error_description'] ?? ($_GET['error'] ?? '')));

if ($code === '') {
    $error = $ssoError !== '' ? 'OA 授权失败：' . $ssoError : '缺少 OA 授权码，请重新发起登录';
} elseif (empty($_SESSION['oa_sso_state']) || !hash_equals((string)$_SESSION['oa_sso_state'], $state)) {
    $error = '登录状态已失效（state 校验失败），请重新发起登录';
} else {
    $verifier = (string)($_SESSION['oa_sso_verifier'] ?? '');
    $redirect = (string)($_SESSION['oa_sso_redirect'] ?? ssoCurrentCallbackUrl());
    unset($_SESSION['oa_sso_state'], $_SESSION['oa_sso_verifier'], $_SESSION['oa_sso_redirect']);

    list($info, $exchangeErr) = ssoExchangeCode($pdo, $code, $redirect, $verifier);
    if (!$info) {
        $error = $exchangeErr ?: 'OA 登录失败';
    } else {
        list($user, $matchErr) = ssoLoginByUserinfo($pdo, $info, $matchError);
        if ($user) {
            $oaUsername = trim((string)($info['preferred_username'] ?? ''));
            lotteryLoginUser($user);
            if ($oaUsername !== '') {
                try {
                    $stmt = $pdo->prepare("UPDATE users SET oa_account = ? WHERE id = ?");
                    $stmt->execute([$oaUsername, (int)$user['id']]);
                } catch (Throwable $e) {
                }
            }
            logUserAction('sso_login', '成功', ['user_id' => (int)$user['id'], 'oa_username' => $oaUsername]);
            header('Location: index.php');
            exit;
        }
        $error = $matchErr ?: '该 OA 账号尚未在抽奖系统中登记，请联系管理员';
        logUserAction('sso_login', '失败', ['oa_username' => (string)($info['preferred_username'] ?? ''), 'message' => $error]);
    }
}

// 失败时展示错误页并引导重新登录
?>
<!DOCTYPE html>
<html lang="zh-CN" data-zcode-design>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>登录失败 - <?php echo htmlspecialchars(SITE_NAME); ?></title>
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
    </div>
</header>
<main class="auth-main">
    <section class="auth-card" aria-labelledby="auth-title">
        <div class="auth-head">
            <span class="auth-icon"><?php echo siteIcon('alert', 'ico-lg'); ?></span>
            <div class="eyebrow"><span class="dot"></span>OA 单点登录</div>
            <h1 id="auth-title">无法自动登录</h1>
        </div>
        <div class="notice notice-error" role="alert">
            <?php echo siteIcon('alert'); ?>
            <span><?php echo htmlspecialchars($error ?: '登录失败'); ?></span>
        </div>
        <div class="auth-form">
            <a class="btn-auth" href="oa_sso.php?start=1" style="text-decoration:none"><?php echo siteIcon('arrow'); ?>重新使用 OA 账号登录</a>
            <a class="btn btn-ghost" href="login.php" style="justify-content:center">使用账号手动登录</a>
        </div>
    </section>
</main>
<footer>
    <div class="footer-in">
        <span class="brandline"><i aria-hidden="true"></i><?php echo htmlspecialchars(SITE_NAME); ?> 组委会技术支持</span>
        <span>© <?php echo date('Y'); ?> 内部系统严禁外传</span>
    </div>
</footer>
</body>
</html>
