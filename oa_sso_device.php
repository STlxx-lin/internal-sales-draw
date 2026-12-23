<?php
// oa_sso_device.php - OA 单点登录（设备码授权，供非本机/其他设备使用）
// 流程：抽奖系统向 OA 申请设备码 → 用户在已登录 OA 的浏览器确认设备码 → 抽奖系统轮询到授权完成 → 匹配本地用户并登录。
require_once 'config.php';
require_once __DIR__ . '/views/site_shared.php';
require_once __DIR__ . '/views/oa_sso.php';

// 兼容旧版 views/oa_sso.php：若服务端未同步新版辅助函数，这里内置一份设备码实现
if (!function_exists('ssoDeviceClientConfig')) {
    function ssoDeviceClientConfig($pdo) {
        $default = [
            'client_id' => '9mlMPLOPuuQyzFp2dUM4w0KNb4QsBYWmyfGsWHRfKRE',
            'client_secret' => 'vXj4FnkWN8NJJyNHkFixCW-8ycO29Tsq_BgV6xbXSSViCG08pGEBhAusutx0vsNJUlAGTjjIARLmBK9hWUudPw',
        ];
        $cid = trim((string)appSettingGet($pdo, 'oa_sso_device_client_id', ''));
        $csec = trim((string)appSettingGet($pdo, 'oa_sso_device_client_secret', ''));
        $issuer = ssoClientConfig($pdo)['issuer'];
        return [
            'issuer' => $issuer,
            'client_id' => $cid !== '' ? $cid : $default['client_id'],
            'client_secret' => $csec !== '' ? $csec : $default['client_secret'],
        ];
    }
}
if (!function_exists('ssoDeviceFetchUserinfo')) {
    function ssoDeviceFetchUserinfo($pdo, $accessToken) {
        $cfg = ssoDeviceClientConfig($pdo);
        list($mstatus, $mbody) = ssoHttpRequest($cfg['issuer'] . '/idpOAuth/me', 'GET', null, [
            'Authorization: Bearer ' . $accessToken,
            'Accept: application/json',
        ]);
        if ($mstatus !== 200) {
            return [null, '读取 OA 用户信息失败（HTTP ' . $mstatus . '）'];
        }
        $info = json_decode((string)$mbody, true);
        if (!is_array($info) || empty($info['sub'])) {
            return [null, 'OA 用户信息格式异常'];
        }
        return [$info, null];
    }
}
if (!function_exists('ssoDeviceStart')) {
    function ssoDeviceStart($pdo, &$error = null) {
        $cfg = ssoDeviceClientConfig($pdo);
        $post = [
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'scope' => 'openid profile email',
        ];
        list($status, $body) = ssoHttpRequest($cfg['issuer'] . '/idpOAuth/device/auth', 'POST', $post, ['Accept: application/json']);
        if ($status !== 200) {
            $json = json_decode((string)$body, true);
            $detail = is_array($json) && !empty($json['error_description']) ? $json['error_description'] : ('HTTP ' . $status);
            $error = 'OA 设备授权发起失败：' . $detail;
            return null;
        }
        $json = json_decode((string)$body, true);
        if (!is_array($json) || empty($json['device_code']) || empty($json['user_code'])) {
            $error = 'OA 设备授权返回格式异常';
            return null;
        }
        return $json;
    }
}
if (!function_exists('ssoDevicePoll')) {
    function ssoDevicePoll($pdo, $deviceCode, &$state = null, &$error = null) {
        $cfg = ssoDeviceClientConfig($pdo);
        $post = [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => $deviceCode,
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
        ];
        list($status, $body) = ssoHttpRequest($cfg['issuer'] . '/idpOAuth/token', 'POST', $post, ['Accept: application/json']);
        $json = json_decode((string)$body, true);
        if ($status === 200 && is_array($json) && !empty($json['access_token'])) {
            $state = 'approved';
            list($info, $err) = ssoDeviceFetchUserinfo($pdo, $json['access_token']);
            if (!$info) {
                $state = 'error';
                $error = $err;
                return null;
            }
            return $info;
        }
        $code = is_array($json) && !empty($json['error']) ? (string)$json['error'] : '';
        if ($code === 'authorization_pending') {
            $state = 'pending';
        } elseif ($code === 'slow_down') {
            $state = 'slow_down';
        } elseif ($code === 'access_denied') {
            $state = 'denied';
        } elseif ($code === 'expired_token') {
            $state = 'expired';
        } else {
            $state = 'error';
            $error = is_array($json) && !empty($json['error_description']) ? $json['error_description'] : ('HTTP ' . $status);
        }
        return null;
    }
}

lotterySessionStart();

// 轮询接口：由页面脚本定时调用，返回 JSON 状态
if (isset($_GET['poll'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $current = lotteryCurrentUser($pdo);
    if ($current) {
        echo json_encode(['status' => 'approved', 'redirect' => 'index.php']);
        exit;
    }
    $pending = $_SESSION['oa_sso_device'] ?? null;
    if (!is_array($pending) || empty($pending['device_code'])) {
        echo json_encode(['status' => 'expired', 'message' => '登录请求已失效，请重新发起登录']);
        exit;
    }
    $expiresIn = (int)($pending['expires_in'] ?? 600);
    if (time() - (int)($pending['started_at'] ?? 0) > $expiresIn + 15) {
        unset($_SESSION['oa_sso_device']);
        echo json_encode(['status' => 'expired', 'message' => '设备码已过期，请重新发起登录']);
        exit;
    }

    $state = '';
    $pollError = null;
    $info = ssoDevicePoll($pdo, $pending['device_code'], $state, $pollError);
    if ($info) {
        unset($_SESSION['oa_sso_device']);
        list($user, $matchErr) = ssoLoginByUserinfo($pdo, $info, $matchError);
        $oaUsername = trim((string)($info['preferred_username'] ?? ''));
        if (!$user) {
            $message = $matchErr ?: '该 OA 账号尚未在抽奖系统中登记，请联系管理员';
            logUserAction('sso_login', '失败', ['mode' => 'device', 'oa_username' => $oaUsername, 'message' => $message]);
            echo json_encode(['status' => 'error', 'message' => $message], JSON_UNESCAPED_UNICODE);
            exit;
        }
        lotteryLoginUser($user);
        if ($oaUsername !== '') {
            try {
                $stmt = $pdo->prepare("UPDATE users SET oa_account = ? WHERE id = ?");
                $stmt->execute([$oaUsername, (int)$user['id']]);
            } catch (Throwable $e) {
            }
        }
        logUserAction('sso_login', '成功', ['mode' => 'device', 'user_id' => (int)$user['id'], 'oa_username' => $oaUsername]);
        echo json_encode(['status' => 'approved', 'redirect' => 'index.php']);
        exit;
    }

    if ($state === 'pending' || $state === 'slow_down') {
        echo json_encode(['status' => 'pending']);
        exit;
    }
    unset($_SESSION['oa_sso_device']);
    if ($state === 'denied') {
        echo json_encode(['status' => 'denied', 'message' => '已在 OA 中取消授权'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($state === 'expired') {
        echo json_encode(['status' => 'expired', 'message' => '设备码已过期，请重新发起登录'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['status' => 'error', 'message' => $pollError ?: 'OA 登录失败'], JSON_UNESCAPED_UNICODE);
    exit;
}

// 已登录直接进入抽奖首页
$current_user = lotteryCurrentUser($pdo);
if ($current_user) {
    header('Location: index.php');
    exit;
}

// 获取/复用设备码：默认复用会话中未过期的设备码，?restart=1 强制重新获取
$restart = isset($_GET['restart']) && $_GET['restart'] === '1';
$pending = $_SESSION['oa_sso_device'] ?? null;
$reuse = is_array($pending)
    && !empty($pending['device_code'])
    && !empty($pending['user_code'])
    && !$restart
    && time() - (int)($pending['started_at'] ?? 0) < (int)($pending['expires_in'] ?? 600) - 60;

$error = '';
if (!$reuse) {
    $deviceError = null;
    $device = ssoDeviceStart($pdo, $deviceError);
    if (!$device) {
        $error = $deviceError ?: 'OA 设备授权发起失败';
    } else {
        $pending = [
            'device_code' => (string)$device['device_code'],
            'user_code' => (string)$device['user_code'],
            'verification_uri' => (string)($device['verification_uri'] ?? ''),
            'verification_uri_complete' => (string)($device['verification_uri_complete'] ?? ''),
            'expires_in' => (int)($device['expires_in'] ?? 600),
            'started_at' => time(),
        ];
        $_SESSION['oa_sso_device'] = $pending;
    }
}

$userCode = $pending['user_code'] ?? '';
$verificationUrl = $pending['verification_uri_complete'] ?? ($pending['verification_uri'] ?? '');
if ($verificationUrl === '' && !empty($pending['user_code'])) {
    $cfg = ssoDeviceClientConfig($pdo);
    $verificationUrl = preg_replace('#/api$#', '', $cfg['issuer']) . '/idpOAuth/device?user_code=' . rawurlencode($pending['user_code']);
}
$expiresIn = (int)($pending['expires_in'] ?? 600);
?>
<!DOCTYPE html>
<html lang="zh-CN" data-zcode-design>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>OA 授权登录 - <?php echo htmlspecialchars(SITE_NAME); ?></title>
<link rel="stylesheet" href="assets/css/site.css">
<style>
.device-code-row { display: flex; align-items: center; justify-content: center; gap: 12px; margin: 6px 0 2px; }
.device-code { font-family: var(--font-num); font-size: 30px; font-weight: 700; letter-spacing: .16em; color: var(--gold-bright); background: var(--surface-2); border: 1px solid var(--line); border-radius: var(--r-md); padding: 12px 18px; text-align: center; user-select: all; }
.device-copy { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: var(--muted); background: transparent; border: 1px solid var(--line); border-radius: var(--r-sm); padding: 9px 12px; cursor: pointer; white-space: nowrap; }
.device-copy:hover { color: var(--gold-bright); border-color: var(--gold); }
.device-copy .ico { width: 15px; height: 15px; }
.device-steps { margin: 4px 0 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 7px; }
.device-steps li { display: flex; gap: 9px; align-items: flex-start; font-size: 13px; color: var(--muted); line-height: 1.6; }
.device-steps li b { display: inline-grid; place-items: center; flex: none; width: 19px; height: 19px; margin-top: 1px; border-radius: 50%; background: var(--gold-track); color: var(--gold-bright); font-family: var(--font-num); font-size: 11px; font-weight: 700; }
.device-status { display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-radius: var(--r-sm); background: var(--surface-2); border: 1px solid var(--line-soft); font-size: 13.5px; color: var(--fg-soft); }
.device-status .spinner { width: 15px; height: 15px; flex: none; border: 2px solid var(--line); border-top-color: var(--gold); border-radius: 50%; animation: device-spin .8s linear infinite; }
@keyframes device-spin { to { transform: rotate(360deg); } }
.device-status.is-error { background: rgba(248, 113, 113, .14); color: #ffc4bd; border-color: rgba(248, 113, 113, .3); }
.device-status.is-error .spinner { display: none; }
.device-status.is-done { background: var(--ok-track); color: var(--ok); border-color: rgba(88, 201, 138, .3); }
.device-status.is-done .spinner { display: none; }
.device-actions { display: flex; flex-direction: column; gap: 10px; }
.device-actions .btn, .device-actions .btn-auth { text-decoration: none; width: 100%; }
.device-alt { margin: 2px 0 0; text-align: center; font-size: 13px; color: var(--muted); }
.device-alt a { color: var(--gold); font-weight: 600; }
.device-alt a:hover { color: var(--gold-bright); }
@media (max-width: 480px) {
    .device-code { font-size: 24px; padding: 10px 12px; }
    .device-code-row { flex-direction: column; }
}
</style>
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
            <span class="auth-icon"><?php echo siteIcon('shield', 'ico-lg'); ?></span>
            <div class="eyebrow"><span class="dot"></span>OA 单点登录 · 设备授权</div>
            <h1 id="auth-title">OA 授权登录</h1>
            <p>在已登录 OA 的浏览器中确认下方设备码，无需输入账号即可自动登录抽奖系统。</p>
        </div>

        <?php if ($error !== ''): ?>
        <div class="notice notice-error" role="alert">
            <?php echo siteIcon('alert'); ?>
            <span><?php echo htmlspecialchars($error); ?></span>
        </div>
        <div class="auth-form">
            <a class="btn-auth" href="oa_sso_device.php?restart=1" style="text-decoration:none"><?php echo siteIcon('refresh'); ?>重新发起登录</a>
            <a class="btn btn-ghost" href="login.php?manual=1" style="justify-content:center">使用账号手动登录</a>
        </div>
        <?php else: ?>
        <ul class="device-steps" aria-label="登录步骤">
            <li><b>1</b><span>复制下方设备码，或直接点击“打开 OA 授权页面”。</span></li>
            <li><b>2</b><span>在 OA 页面确认设备码一致后点击 <b style="background:none;color:var(--fg-soft);width:auto;height:auto;display:inline;border-radius:0;font-family:inherit;font-size:inherit">Continue（继续）</b>。</span></li>
            <li><b>3</b><span>本页面检测到授权成功后会自动进入抽奖大厅。</span></li>
        </ul>

        <div class="device-code-row">
            <div class="device-code" id="device-code" role="text" aria-label="设备码"><?php echo htmlspecialchars($userCode); ?></div>
            <button type="button" class="device-copy" id="device-copy" title="复制设备码">
                <?php echo siteIcon('check'); ?><span id="device-copy-text">复制</span>
            </button>
        </div>

        <div class="device-status" id="device-status" role="status" aria-live="polite" data-state="pending" data-expires="<?php echo $expiresIn; ?>">
            <span class="spinner" aria-hidden="true"></span>
            <span id="device-status-text">等待在 OA 中确认授权…</span>
        </div>

        <div class="device-actions">
            <a class="btn-auth" id="device-open" href="<?php echo htmlspecialchars($verificationUrl); ?>" target="_blank" rel="noopener" style="text-decoration:none"><?php echo siteIcon('arrow'); ?>打开 OA 授权页面</a>
            <div class="device-alt">授权遇到问题？<a href="login.php?manual=1">使用 OA 账号手动登录</a></div>
        </div>
        <?php endif; ?>
    </section>
</main>

<footer>
    <div class="footer-in">
        <span class="brandline"><i aria-hidden="true"></i><?php echo htmlspecialchars(SITE_NAME); ?> 组委会技术支持</span>
        <span>© <?php echo date('Y'); ?> 内部系统严禁外传</span>
    </div>
</footer>

<?php if ($error === ''): ?>
<script>
(function () {
    var statusBox = document.getElementById('device-status');
    var statusText = document.getElementById('device-status-text');
    var copyBtn = document.getElementById('device-copy');
    var copyText = document.getElementById('device-copy-text');
    var codeEl = document.getElementById('device-code');
    var timer = null;

    function setStatus(state, text) {
        statusBox.classList.remove('is-error', 'is-done');
        if (state === 'error' || state === 'denied' || state === 'expired') statusBox.classList.add('is-error');
        if (state === 'approved') statusBox.classList.add('is-done');
        statusBox.dataset.state = state;
        statusText.textContent = text;
    }

    function stop() { if (timer) { clearInterval(timer); timer = null; } }

    function poll() {
        fetch('oa_sso_device.php?poll=1', { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data) return;
                if (data.status === 'pending') return;
                stop();
                if (data.status === 'approved') {
                    setStatus('approved', '授权成功，正在进入抽奖大厅…');
                    window.location.href = data.redirect || 'index.php';
                    return;
                }
                if (data.status === 'denied') {
                    setStatus('denied', data.message || '已在 OA 中取消授权');
                } else if (data.status === 'expired') {
                    setStatus('expired', data.message || '设备码已过期，请重新发起登录');
                } else {
                    setStatus('error', data.message || 'OA 登录失败');
                }
                showRetry();
            })
            .catch(function () {
                // 网络抖动时继续轮询，不打断流程
            });
    }

    function showRetry() {
        var actions = document.querySelector('.device-actions');
        if (!actions || actions.querySelector('.device-retry')) return;
        var btn = document.createElement('a');
        btn.className = 'btn-auth device-retry';
        btn.href = 'oa_sso_device.php?restart=1';
        btn.style.textDecoration = 'none';
        btn.textContent = '重新发起登录';
        actions.insertBefore(btn, actions.firstChild);
        var open = document.getElementById('device-open');
        if (open) open.style.display = 'none';
    }

    copyBtn.addEventListener('click', function () {
        var code = codeEl.textContent.trim();
        var done = function () {
            copyText.textContent = '已复制';
            setTimeout(function () { copyText.textContent = '复制'; }, 1800);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(code).then(done).catch(function () {});
        } else {
            var input = document.createElement('textarea');
            input.value = code;
            document.body.appendChild(input);
            input.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
            document.body.removeChild(input);
        }
    });

    timer = setInterval(poll, 2500);
    poll();
})();
</script>
<?php endif; ?>
</body>
</html>
