<?php
// views/oa_sso.php - OA 单点登录（OIDC Authorization Code + PKCE）
// 流程：抽奖系统跳转 OA 授权 → OA 已登录用户确认授权后返回 code → 换取 token → 读取 userinfo → 匹配本地用户并登录。

if (!function_exists('ssoClientConfig')) {
    /** 读取 OIDC 客户端配置（默认指向已注册的 OA OIDC 客户端） */
    function ssoClientConfig($pdo) {
        $default = [
            'issuer' => 'http://192.168.0.54:13000/api',
            'client_id' => 'EJbbuvG0MR_X38auNX6TS6NLBaiBqDh0FruhpFh-pKH',
            'client_secret' => 'owcpqOR1ohYBa0rwhs2QNHHKtCvN7s0thdzy5aUnMXLTgK3z8cNJ1-t8EmqqX12MwxXK6y2taBZKxzrLglSEQg',
        ];
        $issuer = trim((string)appSettingGet($pdo, 'oa_sso_issuer', ''));
        $cid = trim((string)appSettingGet($pdo, 'oa_sso_client_id', ''));
        $csec = trim((string)appSettingGet($pdo, 'oa_sso_client_secret', ''));
        return [
            'issuer' => $issuer !== '' ? rtrim($issuer, '/') : $default['issuer'],
            'client_id' => $cid !== '' ? $cid : $default['client_id'],
            'client_secret' => $csec !== '' ? $csec : $default['client_secret'],
        ];
    }
}

if (!function_exists('ssoSplitHostPort')) {
    /** 拆分 HTTP_HOST 为主机与端口 */
    function ssoSplitHostPort($httpHost, $defaultPort = '8888') {
        $httpHost = trim((string)$httpHost);
        if ($httpHost === '') {
            return ['127.0.0.1', (string)$defaultPort];
        }
        if (preg_match('/^\[(.+)\]:(\d+)$/', $httpHost, $m)) {
            return [$m[1], $m[2]];
        }
        if (preg_match('/^(.+):(\d+)$/', $httpHost, $m)) {
            return [$m[1], $m[2]];
        }
        return [$httpHost, (string)$defaultPort];
    }
}

if (!function_exists('ssoSameMachineRequest')) {
    /** 浏览器与服务器在同一台机器：回环访问，或通过本机 LAN IP 访问（REMOTE_ADDR 等于请求主机） */
    function ssoSameMachineRequest() {
        list($host, $port) = ssoSplitHostPort($_SERVER['HTTP_HOST'] ?? '', $_SERVER['SERVER_PORT'] ?? '8888');
        if (ssoIsLoopbackHost($host)) {
            return true;
        }
        $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remote !== '' && strcasecmp($remote, $host) === 0) {
            return true;
        }
        return false;
    }
}

if (!function_exists('ssoLoopbackBaseUrl')) {
    /** 本机回环地址基址（保持当前端口） */
    function ssoLoopbackBaseUrl() {
        list($host, $port) = ssoSplitHostPort($_SERVER['HTTP_HOST'] ?? '', $_SERVER['SERVER_PORT'] ?? '8888');
        return 'http://127.0.0.1:' . $port;
    }
}

if (!function_exists('ssoBase64Url')) {
    function ssoBase64Url($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

if (!function_exists('ssoHttpRequest')) {
    /** 发送 HTTP 请求（支持 GET/POST 表单），返回 [状态码, 响应体] */
    function ssoHttpRequest($url, $method = 'GET', $postFields = null, $headers = [], $timeout = 15) {
        if (!function_exists('curl_init')) {
            return [0, 'PHP 未启用 cURL 扩展'];
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            if (is_array($postFields)) {
                $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields);
            } elseif ($postFields !== null) {
                $opts[CURLOPT_POSTFIELDS] = $postFields;
            }
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return [0, $err];
        }
        return [$code, $body];
    }
}

if (!function_exists('ssoIsLoopbackHost')) {
    function ssoIsLoopbackHost($host) {
        $name = strtolower(trim((string)$host));
        if ($name === '') return false;
        // 去掉端口
        if (preg_match('/^\[(.+)\](?::\d+)?$/', $name, $m)) {
            $name = $m[1];
        } elseif (strpos($name, ':') !== false) {
            $name = explode(':', $name)[0];
        }
        return in_array($name, ['127.0.0.1', 'localhost', '::1'], true);
    }
}

if (!function_exists('ssoCurrentCallbackUrl')) {
    /** 回调地址：OA 仅允许 http 回环地址 + 显式端口；非回环访问时回退到 127.0.0.1 本机 */
    function ssoCurrentCallbackUrl() {
        $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8888';
        if (!ssoIsLoopbackHost($host)) {
            $port = $_SERVER['SERVER_PORT'] ?? '8888';
            $host = '127.0.0.1:' . $port;
        }
        return 'http://' . $host . '/oa_sso.php';
    }
}

if (!function_exists('ssoBuildAuthorizeUrl')) {
    /** 生成 OA 授权地址（Authorization Code + PKCE），state/verifier 存入会话 */
    function ssoBuildAuthorizeUrl($pdo, $redirectUri) {
        $cfg = ssoClientConfig($pdo);
        $state = bin2hex(random_bytes(16));
        $verifier = ssoBase64Url(random_bytes(48));
        $challenge = ssoBase64Url(hash('sha256', $verifier, true));
        lotterySessionStart();
        $_SESSION['oa_sso_state'] = $state;
        $_SESSION['oa_sso_verifier'] = $verifier;
        $_SESSION['oa_sso_redirect'] = $redirectUri;
        $params = [
            'client_id' => $cfg['client_id'],
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ];
        return $cfg['issuer'] . '/idpOAuth/authorize?' . http_build_query($params);
    }
}

if (!function_exists('ssoFetchUserinfo')) {
    /** 用 access_token 读取 OA userinfo，返回 [userinfo 数组, 错误] */
    function ssoFetchUserinfo($pdo, $accessToken) {
        $cfg = ssoClientConfig($pdo);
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

if (!function_exists('ssoExchangeCode')) {
    /** 用授权码换取 token 并读取 userinfo，返回 [userinfo 数组, 错误] */
    function ssoExchangeCode($pdo, $code, $redirectUri, $verifier) {
        $cfg = ssoClientConfig($pdo);
        $post = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'code_verifier' => $verifier,
        ];
        list($status, $body) = ssoHttpRequest($cfg['issuer'] . '/idpOAuth/token', 'POST', $post, ['Accept: application/json']);
        if ($status !== 200) {
            return [null, 'OA 令牌交换失败（HTTP ' . $status . '）'];
        }
        $json = json_decode((string)$body, true);
        if (!is_array($json) || empty($json['access_token'])) {
            return [null, 'OA 返回的令牌无效'];
        }
        return ssoFetchUserinfo($pdo, $json['access_token']);
    }
}

if (!function_exists('ssoDeviceClientConfig')) {
    /**
     * 设备码流程客户端（grant_type=device_code，无需回调地址，用于其他设备登录）。
     * OA 的动态注册只允许回环回调地址，因此非本机访问改用设备码流程。
     */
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

if (!function_exists('ssoDeviceStart')) {
    /** 发起设备码授权，返回 [device_code, user_code, verification_uri, verification_uri_complete, expires_in] 或 null */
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
    /**
     * 轮询设备码授权结果。已授权时返回 userinfo 数组；未授权返回 null，
     * 并通过 $state 返回状态：pending / slow_down / denied / expired / error。
     */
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
            list($info, $err) = ssoFetchUserinfo($pdo, $json['access_token']);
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

if (!function_exists('ssoLoginByUserinfo')) {
    /** 根据 OIDC userinfo 匹配本地用户并建立会话，返回 [本地用户, 错误] */
    function ssoLoginByUserinfo($pdo, $info, &$error = null) {
        $preferred = trim((string)($info['preferred_username'] ?? ''));
        $name = trim((string)($info['name'] ?? ''));
        $email = trim((string)($info['email'] ?? ''));
        $sub = trim((string)($info['sub'] ?? ''));

        // 用 preferred_username 在 OA 用户列表中定位完整记录（含 username/nickname/email）
        $settings = oaApiSettings($pdo);
        $oaUsers = oaApiListUsers($settings['url'], $settings['token'], $apiErr);
        if (is_array($oaUsers) && $preferred !== '') {
            $hit = null;
            foreach ($oaUsers as $u) {
                if (strcasecmp(trim((string)($u['username'] ?? '')), $preferred) === 0) {
                    $hit = $u;
                    break;
                }
            }
            if ($hit === null) {
                foreach ($oaUsers as $u) {
                    if (!empty($u['id']) && (string)$u['id'] === $sub) {
                        $hit = $u;
                        break;
                    }
                }
            }
            if ($hit === null) {
                $hit = ['id' => $sub, 'username' => $preferred, 'nickname' => $name, 'email' => $email];
            }
            list($local, $err) = oaMatchLocalUser($pdo, $hit, $preferred);
            if ($local) {
                return [$local, null];
            }
            $error = $err ?: '未找到对应的本地用户';
            return [null, $error];
        }

        // 回退：直接用 userinfo 字段匹配
        $synthetic = ['id' => $sub, 'username' => $preferred, 'nickname' => $name, 'email' => $email];
        list($local, $err) = oaMatchLocalUser($pdo, $synthetic, $preferred);
        if ($local) {
            return [$local, null];
        }
        $error = $err ?: '未找到对应的本地用户';
        return [null, $error];
    }
}
