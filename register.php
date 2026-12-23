<?php
require_once 'config.php';
require_once __DIR__ . '/views/site_shared.php';

$user_ip = getUserIP();
$user = checkUser($pdo, $user_ip);

// 如果用户已存在，重定向到首页
if ($user) {
    logUserAction('register_redirect', '成功', 'IP已注册，自动跳转首页');
    header('Location: index.php');
    exit;
}

$error = '';
$success = '';

if (!$_POST) {
    logUserAction('register_view', '成功', ['ip_address' => $user_ip]);
}

if ($_POST) {
    $name = trim($_POST['name'] ?? '');
    
    if (empty($name)) {
        $error = '请输入您的姓名';
        logUserAction('register', '失败', '姓名为空');
    } elseif (strlen($name) < 2) {
        $error = '姓名至少需要2个字符';
        logUserAction('register', '失败', '姓名长度不足');
    } else {
        try {
            // 创建用户
            $stmt = $pdo->prepare("INSERT INTO users (name, ip_address) VALUES (?, ?)");
            $stmt->execute([$name, $user_ip]);
            logUserAction('register', '成功', ['name' => $name, 'ip_address' => $user_ip]);
            
            $success = '注册成功！正在跳转到抽奖页面...';
            
            // 3秒后跳转
            header('refresh:3;url=index.php');
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) { // 重复键错误
                $error = '该IP地址已经注册过了';
                logUserAction('register', '失败', 'IP已注册');
            } else {
                $error = '注册失败，请重试';
                logUserAction('register', '失败', '数据库错误：' . $e->getMessage());
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN" data-zcode-design>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>用户注册 - <?php echo htmlspecialchars(SITE_NAME); ?></title>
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
            <span class="auth-icon"><?php echo siteIcon('user', 'ico-lg'); ?></span>
            <div class="eyebrow"><span class="dot"></span>首次访问 · 身份登记</div>
            <h1 id="auth-title"><?php echo htmlspecialchars(SITE_NAME); ?></h1>
            <p>绑定本机 IP 后即可参与销售部内部抽奖活动。</p>
        </div>

        <?php if ($error): ?>
        <div class="notice notice-error" role="alert">
            <?php echo siteIcon('alert'); ?>
            <span><?php echo htmlspecialchars($error); ?></span>
        </div>
        <?php endif; ?>

        <?php if ($success): ?>
        <div class="notice notice-ok" role="status">
            <?php echo siteIcon('check-circle'); ?>
            <span><?php echo htmlspecialchars($success); ?></span>
        </div>
        <?php endif; ?>

        <form method="POST" class="auth-form" novalidate>
            <div class="field">
                <label for="name">真实姓名</label>
                <input type="text"
                       id="name"
                       name="name"
                       value="<?php echo htmlspecialchars($_POST['name'] ?? ''); ?>"
                       placeholder="请输入您的真实姓名"
                       autocomplete="name"
                       required
                       maxlength="100">
            </div>

            <div class="auth-rules">
                <div class="auth-rules-title"><?php echo siteIcon('info'); ?><span>注册说明</span></div>
                <ul>
                    <li>系统将自动绑定您的 IP 地址</li>
                    <li>每个 IP 地址只能注册一次</li>
                    <li>请使用常用姓名进行注册</li>
                    <li>注册后即可参与抽奖活动</li>
                </ul>
            </div>

            <div class="auth-ip">
                <span>当前 IP 地址</span>
                <b class="num"><?php echo htmlspecialchars($user_ip); ?></b>
            </div>

            <button type="submit" class="btn-auth">
                <?php echo siteIcon('arrow'); ?>立即注册
            </button>
        </form>

        <p class="auth-foot">已有账号？<a href="index.php">返回抽奖首页</a></p>
    </section>
</main>

<footer>
    <div class="footer-in">
        <span class="brandline"><i aria-hidden="true"></i><?php echo htmlspecialchars(SITE_NAME); ?> 组委会技术支持</span>
        <span>© <?php echo date('Y'); ?> 内部系统严禁外传</span>
    </div>
</footer>

<script>
document.getElementById('name').focus();
document.querySelector('form').addEventListener('submit', function (e) {
    const name = document.getElementById('name').value.trim();
    if (name.length < 2) {
        e.preventDefault();
        alert('姓名至少需要2个字符');
        return false;
    }
});
</script>
</body>
</html>
