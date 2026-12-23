<?php
// settings.php - OA 接口与系统设置
require_once __DIR__ . '/auth.php';
require_once dirname(__DIR__) . '/admin_records.php';
require_once dirname(__DIR__) . '/views/oa_sso.php';

$message = '';
$error = '';
$action = $_POST['action'] ?? $_GET['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        switch ($action) {
            case 'save_oa_api':
                $url = trim($_POST['oa_api_url'] ?? '');
                $token = trim($_POST['oa_api_token'] ?? '');
                $sso_issuer = trim($_POST['oa_sso_issuer'] ?? '');
                if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                    throw new Exception('OA 接口地址必须以 http:// 或 https:// 开头');
                }
                if ($sso_issuer !== '' && !preg_match('#^https?://#i', $sso_issuer)) {
                    throw new Exception('OA 授权地址必须以 http:// 或 https:// 开头');
                }
                appSettingSet($pdo, 'oa_api_url', $url);
                appSettingSet($pdo, 'oa_api_token', $token);
                appSettingSet($pdo, 'oa_sso_issuer', rtrim($sso_issuer, '/'));
                logAdminAction('save_oa_api', '成功', ['oa_api_url' => $url, 'oa_sso_issuer' => $sso_issuer], $admin_log_file);
                header('Location: settings.php?msg=' . urlencode('OA 接口设置已保存'));
                exit;

            case 'test_oa_sso':
                header('Content-Type: application/json; charset=utf-8');
                $issuer = trim($_POST['oa_sso_issuer'] ?? '');
                if ($issuer === '') {
                    $issuer = oaApiSettings($pdo)['url'];
                }
                $issuer = rtrim($issuer, '/');
                if (!preg_match('#^https?://#i', $issuer)) {
                    echo json_encode(['success' => false, 'message' => '授权地址必须以 http:// 或 https:// 开头'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                // 探测 OIDC 发现文档，确认授权地址可用
                $meta = null;
                list($mstatus, $mbody) = ssoHttpRequest($issuer . '/.well-known/openid-configuration', 'GET', null, ['Accept: application/json'], 10);
                if ($mstatus === 200) {
                    $meta = json_decode((string)$mbody, true);
                }
                if (!is_array($meta) || empty($meta['issuer'])) {
                    // 兼容只填根地址（如 http://192.168.0.54:13000）时自动补 /api
                    $alt = preg_replace('#/api$#', '', $issuer) . '/api';
                    $alt = preg_replace('#/api/api$#', '/api', $alt);
                    list($mstatus2, $mbody2) = ssoHttpRequest($alt . '/.well-known/openid-configuration', 'GET', null, ['Accept: application/json'], 10);
                    if ($mstatus2 === 200) {
                        $meta2 = json_decode((string)$mbody2, true);
                        if (is_array($meta2) && !empty($meta2['issuer'])) {
                            $meta = $meta2;
                            $issuer = $alt;
                        }
                    }
                }
                if (!is_array($meta) || empty($meta['issuer'])) {
                    echo json_encode(['success' => false, 'message' => '无法读取 OIDC 配置（HTTP ' . $mstatus . '），请检查授权地址是否正确'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                $dCfg = ssoDeviceClientConfig($pdo);
                $post = [
                    'client_id' => $dCfg['client_id'],
                    'client_secret' => $dCfg['client_secret'],
                    'scope' => 'openid profile email',
                ];
                list($dstatus, $dbody) = ssoHttpRequest($issuer . '/idpOAuth/device/auth', 'POST', $post, ['Accept: application/json'], 10);
                $djson = json_decode((string)$dbody, true);
                if ($dstatus !== 200 || !is_array($djson) || empty($djson['user_code'])) {
                    $detail = is_array($djson) && !empty($djson['error_description']) ? $djson['error_description'] : ('HTTP ' . $dstatus);
                    echo json_encode(['success' => false, 'message' => 'OIDC 配置可读取，但设备码授权失败：' . $detail], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                echo json_encode([
                    'success' => true,
                    'message' => '授权地址可用：OIDC issuer = ' . $meta['issuer'] . '，设备码流程已就绪（示例设备码 ' . $djson['user_code'] . '）',
                ], JSON_UNESCAPED_UNICODE);
                exit;

            case 'test_oa_api':
                header('Content-Type: application/json; charset=utf-8');
                $url = trim($_POST['oa_api_url'] ?? '');
                $token = trim($_POST['oa_api_token'] ?? '');
                $err = null;
                $users = oaApiListUsers($url, $token, $err);
                if ($users === null) {
                    echo json_encode(['success' => false, 'message' => $err ?: '连接失败'], JSON_UNESCAPED_UNICODE);
                } else {
                    $names = array_map(function ($u) { return (string)($u['username'] ?? ''); }, array_slice($users, 0, 5));
                    echo json_encode(['success' => true, 'message' => '连接成功，读取到 ' . count($users) . ' 个 OA 账号（示例：' . implode('、', $names) . '）'], JSON_UNESCAPED_UNICODE);
                }
                exit;

            case 'sync_oa_accounts':
                $settings = oaApiSettings($pdo);
                $err = null;
                $users = oaApiListUsers($settings['url'], $settings['token'], $err);
                if ($users === null) {
                    throw new Exception($err ?: 'OA 接口请求失败');
                }
                $localUsers = $pdo->query("SELECT * FROM users ORDER BY id")->fetchAll();
                $bound = 0;
                $already = 0;
                $unmatched = [];
                $stmt = $pdo->prepare("UPDATE users SET oa_account = ? WHERE id = ?");
                $usedAccounts = [];
                foreach ($localUsers as $lu) {
                    if (!empty($lu['oa_account'])) {
                        $already++;
                        $usedAccounts[strtolower($lu['oa_account'])] = (int)$lu['id'];
                    }
                }
                foreach ($localUsers as $lu) {
                    if (!empty($lu['oa_account'])) {
                        continue;
                    }
                    // 用本地姓名在 OA 用户中查找唯一匹配（支持邮箱前缀、英文名等）
                    list($oaUser, $findErr) = oaFindAccountForLocalUser($users, $lu['name']);
                    if (!$oaUser) {
                        $unmatched[] = $lu['name'];
                        continue;
                    }
                    $oaUsername = trim((string)($oaUser['username'] ?? ''));
                    if ($oaUsername === '') {
                        $unmatched[] = $lu['name'];
                        continue;
                    }
                    $key = strtolower($oaUsername);
                    if (isset($usedAccounts[$key]) && $usedAccounts[$key] !== (int)$lu['id']) {
                        $unmatched[] = $lu['name'];
                        continue;
                    }
                    $stmt->execute([$oaUsername, (int)$lu['id']]);
                    $usedAccounts[$key] = (int)$lu['id'];
                    $bound++;
                }
                logAdminAction('sync_oa_accounts', '成功', ['bound' => $bound, 'already' => $already, 'unmatched' => $unmatched], $admin_log_file);
                $msg = '已自动绑定 ' . $bound . ' 个 OA 账号' . ($already > 0 ? '，已有绑定 ' . $already . ' 个' : '');
                if (!empty($unmatched)) {
                    $msg .= '；未匹配：' . implode('、', array_slice($unmatched, 0, 12)) . (count($unmatched) > 12 ? ' 等 ' . count($unmatched) . ' 人' : '');
                }
                header('Location: settings.php?msg=' . urlencode($msg));
                exit;
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

if (!empty($_GET['msg'])) {
    $message = $_GET['msg'];
}

$record_summary = adminRecordSummary($pdo);
$oa_settings = oaApiSettings($pdo);
$oa_sso_settings = ssoClientConfig($pdo);
$bound_count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE oa_account IS NOT NULL AND oa_account <> ''")->fetchColumn();
$total_users = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

$active_tab = 'settings';
$page_title = '接口设置';
require dirname(__DIR__) . '/views/admin/header.php';
?>

<div class="flex justify-between items-center mb-6 flex-wrap gap-4">
    <div>
        <h2 class="text-xl font-bold text-gray-800">OA 接口与登录设置</h2>
        <p class="text-xs text-gray-500 mt-1">配置 OA 系统 API 地址与访问令牌，供前台账号登录与用户匹配使用</p>
    </div>
    <span class="text-xs text-gray-500">已绑定 OA 账号 <b class="text-gray-800"><?= $bound_count ?></b> / <?= $total_users ?> 人</span>
</div>

<form method="POST" action="settings.php" class="space-y-4">
    <input type="hidden" name="action" value="save_oa_api">
    <div class="bg-white border border-gray-200 rounded-xl p-5 mb-6">
        <h3 class="font-bold text-gray-800 text-base mb-4"><i class="fa fa-link text-teal-600 mr-2"></i>OA 接口配置</h3>
        <div class="mb-4">
            <label class="block text-sm font-medium text-gray-700 mb-2" for="oa_api_url">API 地址</label>
            <input type="text" id="oa_api_url" name="oa_api_url" value="<?= htmlspecialchars($oa_settings['url']) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2" placeholder="http://192.168.0.54:13000/api" required>
            <p class="text-xs text-gray-500 mt-1">填写 OA（NocoBase）接口基址，例如 http://192.168.0.54:13000/api</p>
        </div>
        <div class="mb-4">
            <label class="block text-sm font-medium text-gray-700 mb-2" for="oa_api_token">访问令牌（Token）</label>
            <textarea id="oa_api_token" name="oa_api_token" rows="4" class="w-full border border-gray-300 rounded-lg px-3 py-2 font-mono text-xs" placeholder="粘贴 OA 系统 API Key / JWT"><?= htmlspecialchars($oa_settings['token']) ?></textarea>
            <p class="text-xs text-gray-500 mt-1">用于调用 OA 的 users:list 接口校验系统账号，需具备用户查看权限。</p>
        </div>
        <div class="mb-4">
            <label class="block text-sm font-medium text-gray-700 mb-2" for="oa_sso_issuer">OIDC 授权地址（Issuer）</label>
            <input type="text" id="oa_sso_issuer" name="oa_sso_issuer" value="<?= htmlspecialchars($oa_sso_settings['issuer']) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2" placeholder="http://192.168.0.54:13000/api">
            <p class="text-xs text-gray-500 mt-1">OA（NocoBase）的 OIDC issuer 地址，单点登录的授权页、令牌交换和用户信息都走这里；留空则使用系统默认值。填写 <code>/api</code> 结尾地址即可（如 http://192.168.0.54:13000/api）。</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <button type="submit" class="px-4 py-2 bg-blue-500 hover:bg-blue-600 text-white rounded-lg transition flex items-center">
                <i class="fa fa-save mr-2"></i>保存设置
            </button>
            <button type="button" onclick="testOaApi()" class="px-4 py-2 bg-green-500 hover:bg-green-600 text-white rounded-lg transition flex items-center">
                <i class="fa fa-plug mr-2"></i>测试接口连接
            </button>
            <button type="button" onclick="testOaSso()" class="px-4 py-2 bg-teal-600 hover:bg-teal-700 text-white rounded-lg transition flex items-center">
                <i class="fa fa-shield mr-2"></i>测试单点登录
            </button>
            <button type="button" onclick="if(confirm('将根据本地用户姓名自动匹配并绑定 OA 账号，未绑定的用户才会被处理，是否继续？')){document.getElementById('sync-form').submit();}" class="px-4 py-2 bg-purple-500 hover:bg-purple-600 text-white rounded-lg transition flex items-center">
                <i class="fa fa-refresh mr-2"></i>自动匹配并绑定 OA 账号
            </button>
        </div>
        <div id="oa-test-result" class="mt-4 hidden rounded-lg px-4 py-3 text-sm"></div>
        <div id="oa-sso-test-result" class="mt-4 hidden rounded-lg px-4 py-3 text-sm"></div>
    </div>
</form>

<form id="sync-form" method="POST" action="settings.php" class="hidden">
    <input type="hidden" name="action" value="sync_oa_accounts">
</form>

<div class="bg-white border border-gray-200 rounded-xl p-5">
    <h3 class="font-bold text-gray-800 text-base mb-3"><i class="fa fa-info-circle text-teal-600 mr-2"></i>登录说明</h3>
    <ul class="text-sm text-gray-600 space-y-2">
        <li class="flex gap-2"><i class="fa fa-angle-right text-teal-600 mt-1"></i><span>用户在前台 <code>login.php</code> 输入 OA 系统账号（如 <b>Ethan</b>），系统调用 OA 接口校验账号后免密登录。</li>
        <li class="flex gap-2"><i class="fa fa-angle-right text-teal-600 mt-1"></i><span>优先按已绑定的 OA 账号匹配本地用户；未绑定时自动按姓名、昵称、邮箱前缀、英文名智能匹配（如“陈萌萌”→“Yulia-陈萌萌”、“Chris”→“Chris”）。</li>
        <li class="flex gap-2"><i class="fa fa-angle-right text-teal-600 mt-1"></i><span>如自动匹配失败或存在重名，请在“用户管理”中编辑用户并填写 OA 系统账号。</li>
        <li class="flex gap-2"><i class="fa fa-angle-right text-teal-600 mt-1"></i><span>抽奖次数、中奖记录等仍与“用户管理”中的账号一一对应，登录后按账号身份抽奖，不再依赖 IP。</li>
        <li class="flex gap-2"><i class="fa fa-angle-right text-teal-600 mt-1"></i><span>OA 单点登录（SSO）使用上方「OIDC 授权地址」：本机访问走授权码流程，其他设备走设备码授权（在 OA 中确认设备码后自动登录）。</span></li>
    </ul>
</div>

<script>
function testOaSso() {
    var result = document.getElementById('oa-sso-test-result');
    result.className = 'mt-4 rounded-lg px-4 py-3 text-sm bg-gray-100 text-gray-700';
    result.textContent = '正在测试授权地址...';
    var form = new FormData();
    form.append('action', 'test_oa_sso');
    form.append('oa_sso_issuer', document.getElementById('oa_sso_issuer').value);
    fetch('settings.php', { method: 'POST', body: form })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            result.className = 'mt-4 rounded-lg px-4 py-3 text-sm ' + (data.success ? 'bg-green-100 text-green-700 border border-green-200' : 'bg-red-100 text-red-700 border border-red-200');
            result.textContent = data.message || (data.success ? '授权地址可用' : '授权地址不可用');
        })
        .catch(function () {
            result.className = 'mt-4 rounded-lg px-4 py-3 text-sm bg-red-100 text-red-700 border border-red-200';
            result.textContent = '测试请求失败，请重试';
        });
}

function testOaApi() {
    var result = document.getElementById('oa-test-result');
    result.className = 'mt-4 rounded-lg px-4 py-3 text-sm bg-gray-100 text-gray-700';
    result.textContent = '正在测试连接...';
    var form = new FormData();
    form.append('action', 'test_oa_api');
    form.append('oa_api_url', document.getElementById('oa_api_url').value);
    form.append('oa_api_token', document.getElementById('oa_api_token').value);
    fetch('settings.php', { method: 'POST', body: form })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            result.className = 'mt-4 rounded-lg px-4 py-3 text-sm ' + (data.success ? 'bg-green-100 text-green-700 border border-green-200' : 'bg-red-100 text-red-700 border border-red-200');
            result.textContent = data.message || (data.success ? '连接成功' : '连接失败');
        })
        .catch(function () {
            result.className = 'mt-4 rounded-lg px-4 py-3 text-sm bg-red-100 text-red-700 border border-red-200';
            result.textContent = '测试请求失败，请重试';
        });
}
</script>

<?php require dirname(__DIR__) . '/views/admin/footer.php'; ?>
