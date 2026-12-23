<?php
// views/oa_auth.php - OA 系统账号免密登录与接口配置辅助

if (!function_exists('appSettingGet')) {
    /** 读取系统设置（表不存在时返回默认值） */
    function appSettingGet($pdo, $key, $default = null) {
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
            $stmt->execute([$key]);
            $value = $stmt->fetchColumn();
            return ($value === false || $value === null) ? $default : $value;
        } catch (Throwable $e) {
            return $default;
        }
    }
}

if (!function_exists('appSettingSet')) {
    /** 写入系统设置（首次自动建表） */
    function appSettingSet($pdo, $key, $value) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `system_settings` (
            `setting_key` VARCHAR(100) NOT NULL,
            `setting_value` TEXT NULL,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`setting_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统设置表'");
        $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute([$key, (string)$value]);
    }
}

if (!function_exists('ensureOaSchema')) {
    /** 确保 OA 登录所需字段与设置表存在（每个请求只检查一次） */
    function ensureOaSchema($pdo) {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('oa_account', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN oa_account VARCHAR(100) NULL COMMENT 'OA系统账号' AFTER ip_address, ADD KEY idx_oa_account (oa_account)");
            }
        } catch (Throwable $e) {
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `system_settings` (
                `setting_key` VARCHAR(100) NOT NULL,
                `setting_value` TEXT NULL,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统设置表'");
        } catch (Throwable $e) {
        }
    }
}

if (!defined('OA_API_URL_DEFAULT')) define('OA_API_URL_DEFAULT', 'http://192.168.0.54:13000/api');
if (!defined('OA_API_TOKEN_DEFAULT')) define('OA_API_TOKEN_DEFAULT', 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJ1c2VySWQiOjEsInJvbGVOYW1lIjoiYWRtaW4iLCJpYXQiOjE3OTgwMTQxMzIsImV4cCI6MzMzNTU2MTQxMzJ9.3V_dttgvevWi91LBMMO1TLe6_r697gmWEEgAHYUBDWo');

if (!function_exists('oaApiSettings')) {
    /** 读取 OA 接口配置 */
    function oaApiSettings($pdo) {
        $url = trim((string)appSettingGet($pdo, 'oa_api_url', ''));
        $token = trim((string)appSettingGet($pdo, 'oa_api_token', ''));
        if ($url === '') $url = OA_API_URL_DEFAULT;
        if ($token === '') $token = OA_API_TOKEN_DEFAULT;
        return ['url' => $url, 'token' => $token];
    }
}

if (!function_exists('oaApiRequest')) {
    /** 调用 OA 接口（JSON） */
    function oaApiRequest($base, $token, $path, $query = [], &$error = null, $timeout = 8) {
        $base = rtrim(trim((string)$base), '/');
        if ($base === '') {
            $error = '未配置 OA 接口地址';
            return null;
        }
        $url = $base . '/' . ltrim($path, '/');
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }
        if (!function_exists('curl_init')) {
            $error = 'PHP 未启用 cURL 扩展';
            return null;
        }
        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $error = 'OA 接口请求失败: ' . curl_error($ch);
            curl_close($ch);
            return null;
        }
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = json_decode($body, true);
        if ($code < 200 || $code >= 300) {
            $msg = 'HTTP ' . $code;
            if (is_array($json) && isset($json['errors'][0]['message'])) {
                $msg = $json['errors'][0]['message'];
            }
            $error = 'OA 接口错误: ' . $msg;
            return null;
        }
        if (!is_array($json)) {
            $error = 'OA 接口返回格式异常';
            return null;
        }
        return $json;
    }
}

if (!function_exists('oaApiListUsers')) {
    /** 拉取 OA 用户列表（含工单系统用户信息中的补充账号，如 Nichole） */
    function oaApiListUsers($base, $token, &$error = null) {
        $json = oaApiRequest($base, $token, 'users:list', ['pageSize' => 1000, 'fields' => 'id,username,nickname,email'], $error);
        if ($json === null) {
            return null;
        }
        $users = (isset($json['data']) && is_array($json['data'])) ? $json['data'] : [];

        // 补充：OA 工单系统-用户信息中维护的账号（例如 Nichole）
        $extraErr = null;
        $extra = oaApiRequest($base, $token, 't_2en4tgo7n4n:list', ['pageSize' => 500], $extraErr);
        if (is_array($extra) && isset($extra['data']) && is_array($extra['data'])) {
            $known = [];
            foreach ($users as $u) {
                $known[oaNormText($u['username'] ?? '')] = true;
                $known[oaNormText($u['nickname'] ?? '')] = true;
            }
            foreach ($extra['data'] as $row) {
                $name = trim((string)($row['f_6gn7j4flc7c'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $key = oaNormText($name);
                if (!empty($known[$key])) {
                    continue;
                }
                $users[] = ['id' => $row['id'] ?? null, 'username' => $name, 'nickname' => $name, 'email' => '', '_source' => 'workorder'];
                $known[$key] = true;
            }
        }
        return $users;
    }
}

if (!function_exists('oaNormText')) {
    function oaNormText($s) {
        $s = function_exists('mb_strtolower') ? mb_strtolower(trim((string)$s)) : strtolower(trim((string)$s));
        $s = str_replace(['－', '—', '–', '_'], '-', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return $s;
    }
}

if (!function_exists('oaNameTokens')) {
    function oaNameTokens($s) {
        $norm = oaNormText($s);
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $norm);
        if ($parts === false) {
            $parts = preg_split('/[\s\-]+/', $norm);
        }
        return array_values(array_filter(array_map('trim', (array)$parts), function ($x) { return $x !== ''; }));
    }
}

if (!function_exists('oaEmailLocalPart')) {
    function oaEmailLocalPart($email) {
        $email = trim((string)$email);
        $pos = strpos($email, '@');
        return $pos === false ? '' : substr($email, 0, $pos);
    }
}

if (!function_exists('oaCjkTokens')) {
    /** 中文词元 */
    function oaCjkTokens($tokens) {
        $out = [];
        foreach ((array)$tokens as $t) {
            if (preg_match('/[\x{4e00}-\x{9fff}]/u', $t)) {
                $out[] = $t;
            }
        }
        return $out;
    }
}

if (!function_exists('oaLatinTokens')) {
    /** 英文词元（不含中文） */
    function oaLatinTokens($tokens) {
        $out = [];
        foreach ((array)$tokens as $t) {
            if (!preg_match('/[\x{4e00}-\x{9fff}]/u', $t) && preg_match('/[a-z]/i', $t)) {
                $out[] = $t;
            }
        }
        return $out;
    }
}

if (!function_exists('oaTokensSubset')) {
    /** $small 的每个词都出现在 $big 里 */
    function oaTokensSubset($small, $big) {
        if (empty($small) || empty($big)) {
            return false;
        }
        foreach ($small as $tok) {
            if (!in_array($tok, $big, true)) {
                return false;
            }
        }
        return true;
    }
}

if (!function_exists('oaFindAccount')) {
    /** 在 OA 用户列表中匹配输入的账号，返回 [用户, 错误信息] */
    function oaFindAccount($oaUsers, $account) {
        $account = trim((string)$account);
        if ($account === '') {
            return [null, '请输入 OA 系统账号'];
        }
        $accNorm = oaNormText($account);

        // 1) 用户名/昵称精确匹配
        foreach ($oaUsers as $u) {
            if (oaNormText($u['username'] ?? '') === $accNorm) {
                return [$u, null];
            }
        }
        $nickExact = [];
        $emailExact = [];
        $emailLocalExact = [];
        foreach ($oaUsers as $u) {
            if (oaNormText($u['nickname'] ?? '') === $accNorm) {
                $nickExact[] = $u;
            }
            $email = oaNormText($u['email'] ?? '');
            if ($email !== '' && $email === $accNorm) {
                $emailExact[] = $u;
            }
            $local = oaNormText(oaEmailLocalPart($u['email'] ?? ''));
            if ($local !== '' && $local === $accNorm) {
                $emailLocalExact[] = $u;
            }
        }
        foreach ([[$nickExact, '昵称'], [$emailExact, '邮箱'], [$emailLocalExact, '邮箱前缀']] as $pair) {
            list($hits, $kind) = $pair;
            if (count($hits) === 1) {
                return [$hits[0], null];
            }
            if (count($hits) > 1) {
                $names = array_map(function ($u) { return $u['username'] ?? ''; }, $hits);
                return [null, '匹配到多个 OA 账号（按' . $kind . '），请使用完整用户名登录：' . implode('、', array_slice($names, 0, 5))];
            }
        }

        // 2) 分词包含匹配（如输入“陈萌萌”匹配“Yulia-陈萌萌”、输入“veronica”匹配邮箱前缀）
        $inTokens = oaNameTokens($account);
        if (empty($inTokens)) {
            return [null, '请输入有效的 OA 系统账号'];
        }
        $candidates = [];
        foreach ($oaUsers as $u) {
            $full = trim(($u['username'] ?? '') . ' ' . ($u['nickname'] ?? '') . ' ' . ($u['email'] ?? ''));
            $uTokens = oaNameTokens($full);
            if (oaTokensSubset($inTokens, $uTokens)) {
                $candidates[] = $u;
            }
        }
        if (count($candidates) === 1) {
            return [$candidates[0], null];
        }
        if (count($candidates) > 1) {
            $names = array_map(function ($u) { return $u['username'] ?? ''; }, $candidates);
            return [null, '匹配到多个 OA 账号，请输入完整用户名：' . implode('、', array_slice($names, 0, 5))];
        }
        // 3) 本地已绑定回溯：允许用本地姓名登录（例如 “Lynn-吴文瑞” 已绑定 OA 账号 “Lynn”）
        if (function_exists('oaResolveAccountByLocalBinding')) {
            $bound = oaResolveAccountByLocalBinding($account, $oaUsers);
            if ($bound !== null) {
                return [$bound, null];
            }
        }
        return [null, '在 OA 系统中未找到账号「' . $account . '」'];
    }
}

if (!function_exists('oaResolveAccountByLocalBinding')) {
    /** 用本地用户已绑定的 oa_account 反查 OA 用户 */
    function oaResolveAccountByLocalBinding($account, $oaUsers) {
        global $pdo;
        if (!($pdo instanceof PDO)) {
            return null;
        }
        try {
            $stmt = $pdo->prepare("SELECT oa_account FROM users WHERE LOWER(name) = LOWER(?) AND oa_account IS NOT NULL AND oa_account <> '' LIMIT 1");
            $stmt->execute([trim((string)$account)]);
            $bound = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return null;
        }
        if (!$bound) {
            return null;
        }
        $boundNorm = oaNormText($bound);
        foreach ($oaUsers as $u) {
            if (oaNormText($u['username'] ?? '') === $boundNorm) {
                return $u;
            }
        }
        return null;
    }
}

if (!function_exists('oaMatchLocalUser')) {
    /** 根据 OA 账号匹配本地用户，返回 [本地用户, 错误信息] */
    function oaMatchLocalUser($pdo, $oaUser, $account = '') {
        $oaUsername = trim((string)($oaUser['username'] ?? ''));
        $oaNickname = trim((string)($oaUser['nickname'] ?? ''));
        $oaEmail = trim((string)($oaUser['email'] ?? ''));
        $oaEmailLocal = trim(oaEmailLocalPart($oaEmail));

        // 1) 已绑定的 OA 账号
        if ($oaUsername !== '') {
            try {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE oa_account IS NOT NULL AND oa_account <> '' AND LOWER(oa_account) = LOWER(?) LIMIT 1");
                $stmt->execute([$oaUsername]);
                $row = $stmt->fetch();
                if ($row) {
                    return [$row, null];
                }
            } catch (Throwable $e) {
                // 未迁移 oa_account 字段时忽略，继续按姓名匹配
            }
        }

        $allUsers = $pdo->query("SELECT * FROM users ORDER BY id")->fetchAll();

        $oaIdNames = array_filter(array_unique([$oaUsername, $oaNickname, $oaEmail, $oaEmailLocal, $account]));
        $oaNormNames = [];
        foreach ($oaIdNames as $n) {
            $norm = oaNormText($n);
            if ($norm !== '') {
                $oaNormNames[] = $norm;
            }
        }

        // 2) 本地姓名精确匹配 OA 用户名 / 昵称 / 邮箱 / 邮箱前缀 / 输入账号
        $exactHits = [];
        foreach ($allUsers as $u) {
            if (in_array(oaNormText($u['name'] ?? ''), $oaNormNames, true)) {
                $exactHits[] = $u;
            }
        }
        if (count($exactHits) === 1) {
            return [$exactHits[0], null];
        }
        if (count($exactHits) > 1) {
            $names = array_map(function ($u) { return $u['name'] . '#' . $u['id']; }, $exactHits);
            return [null, '匹配到多个本地用户（' . implode('、', $names) . '），请联系管理员在后台绑定 OA 账号'];
        }

        // 3) 本地姓名词元 ⊆ OA 身份词元（如“陈萌萌”匹配“Yulia-陈萌萌”）
        $oaTokens = oaNameTokens(trim($oaUsername . ' ' . $oaNickname . ' ' . $oaEmail . ' ' . $account));
        $tokenHits = [];
        foreach ($allUsers as $u) {
            $localTokens = oaNameTokens($u['name'] ?? '');
            if (!empty($localTokens) && oaTokensSubset($localTokens, $oaTokens)) {
                $tokenHits[] = $u;
            }
        }
        if (count($tokenHits) === 1) {
            return [$tokenHits[0], null];
        }
        if (count($tokenHits) > 1) {
            $names = array_map(function ($u) { return $u['name'] . '#' . $u['id']; }, $tokenHits);
            return [null, '匹配到多个本地用户（' . implode('、', $names) . '），请联系管理员在后台绑定 OA 账号'];
        }

        // 4) 英文名匹配：本地英文名与 OA 英文名（用户名/昵称/邮箱前缀）一致，且中文名不冲突
        $oaAllTokens = oaNameTokens(trim($oaUsername . ' ' . $oaNickname . ' ' . $oaEmailLocal));
        $oaLatin = oaLatinTokens($oaAllTokens);
        $oaCjk = oaCjkTokens(oaNameTokens(trim($oaUsername . ' ' . $oaNickname)));
        if (!empty($oaLatin)) {
            $latinHits = [];
            $latinHitsAll = [];
            foreach ($allUsers as $u) {
                $localTokens = oaNameTokens($u['name'] ?? '');
                $localLatin = oaLatinTokens($localTokens);
                $localCjk = oaCjkTokens($localTokens);
                if (empty($localLatin)) {
                    continue;
                }
                $latinOverlap = array_intersect($localLatin, $oaLatin);
                if (empty($latinOverlap)) {
                    continue;
                }
                $latinHitsAll[] = $u;
                if (!empty($localCjk) && !empty($oaCjk) && array_values($localCjk) !== array_values($oaCjk)) {
                    continue;
                }
                $latinHits[] = $u;
            }
            if (count($latinHits) === 1) {
                return [$latinHits[0], null];
            }
            if (count($latinHits) > 1) {
                $names = array_map(function ($u) { return $u['name'] . '#' . $u['id']; }, $latinHits);
                return [null, '匹配到多个本地用户（' . implode('、', $names) . '），请联系管理员在后台绑定 OA 账号'];
            }
            // 中文名不一致但英文名全库唯一（如 Lynn 婚后改名），仍然自动识别
            if (count($latinHitsAll) === 1) {
                return [$latinHitsAll[0], null];
            }
        }

        return [null, '该 OA 账号尚未在抽奖系统中登记，请联系管理员在后台添加并绑定 OA 账号'];
    }
}

if (!function_exists('oaFindAccountForLocalUser')) {
    /** 在 OA 用户中为本地用户姓名查找唯一的 OA 账号，返回 [OA 用户, 错误信息] */
    function oaFindAccountForLocalUser($oaUsers, $localName) {
        $localName = trim((string)$localName);
        if ($localName === '') {
            return [null, '本地用户姓名为空'];
        }
        $norm = oaNormText($localName);

        // 1) 精确匹配 OA 用户名 / 昵称 / 邮箱 / 邮箱前缀
        $exact = [];
        foreach ($oaUsers as $u) {
            $names = [
                oaNormText($u['username'] ?? ''),
                oaNormText($u['nickname'] ?? ''),
                oaNormText($u['email'] ?? ''),
                oaNormText(oaEmailLocalPart($u['email'] ?? '')),
            ];
            if (in_array($norm, $names, true)) {
                $exact[] = $u;
            }
        }
        if (count($exact) === 1) {
            return [$exact[0], null];
        }
        if (count($exact) > 1) {
            return [null, '匹配到多个 OA 账号'];
        }

        // 2) 词元包含：本地词元 ⊆ OA 身份词元
        $localTokens = oaNameTokens($localName);
        if (!empty($localTokens)) {
            $hits = [];
            foreach ($oaUsers as $u) {
                $oaTokens = oaNameTokens(trim(($u['username'] ?? '') . ' ' . ($u['nickname'] ?? '') . ' ' . ($u['email'] ?? '')));
                if (oaTokensSubset($localTokens, $oaTokens)) {
                    $hits[] = $u;
                }
            }
            if (count($hits) === 1) {
                return [$hits[0], null];
            }
            if (count($hits) > 1) {
                return [null, '匹配到多个 OA 账号'];
            }
        }

        // 3) 英文名匹配（中文名不冲突）
        $localLatin = oaLatinTokens($localTokens);
        $localCjk = oaCjkTokens($localTokens);
        if (!empty($localLatin)) {
            $hits = [];
            foreach ($oaUsers as $u) {
                $oaTokens = oaNameTokens(trim(($u['username'] ?? '') . ' ' . ($u['nickname'] ?? '') . ' ' . oaEmailLocalPart($u['email'] ?? '')));
                $oaLatin = oaLatinTokens($oaTokens);
                $oaCjk = oaCjkTokens(oaNameTokens(trim(($u['username'] ?? '') . ' ' . ($u['nickname'] ?? ''))));
                if (empty(array_intersect($localLatin, $oaLatin))) {
                    continue;
                }
                if (!empty($localCjk) && !empty($oaCjk) && array_values($localCjk) !== array_values($oaCjk)) {
                    continue;
                }
                $hits[] = $u;
            }
            if (count($hits) === 1) {
                return [$hits[0], null];
            }
            if (count($hits) > 1) {
                return [null, '匹配到多个 OA 账号'];
            }
        }

        return [null, '未找到匹配的 OA 账号'];
    }
}

if (!function_exists('lotterySessionStart')) {
    function lotterySessionStart() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }
}

if (!function_exists('lotteryCurrentUser')) {
    /** 当前登录的抽奖用户（仅会话，不按 IP） */
    function lotteryCurrentUser($pdo) {
        if ($pdo instanceof PDO) {
            lotterySessionStart();
        }
        if (empty($_SESSION['lottery_user_id'])) {
            return null;
        }
        try {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$_SESSION['lottery_user_id']]);
            $row = $stmt->fetch();
        } catch (Throwable $e) {
            $row = null;
        }
        if (!$row) {
            unset($_SESSION['lottery_user_id']);
            return null;
        }
        return $row;
    }
}

if (!function_exists('lotteryLoginUser')) {
    function lotteryLoginUser($user) {
        lotterySessionStart();
        session_regenerate_id(true);
        $_SESSION['lottery_user_id'] = (int)$user['id'];
        $_SESSION['lottery_oa_account'] = (string)($user['oa_account'] ?? '');
    }
}

if (!function_exists('lotteryLogoutUser')) {
    function lotteryLogoutUser() {
        lotterySessionStart();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }
}

if (!function_exists('oaLoginByAccount')) {
    /** 使用 OA 系统账号免密登录，返回 [本地用户, 错误信息] */
    function oaLoginByAccount($pdo, $account) {
        $settings = oaApiSettings($pdo);
        $err = null;
        $oaUsers = oaApiListUsers($settings['url'], $settings['token'], $err);
        if ($oaUsers === null) {
            return [null, $err ?: 'OA 接口请求失败，请联系管理员检查接口设置'];
        }
        list($oaUser, $findErr) = oaFindAccount($oaUsers, $account);
        if (!$oaUser) {
            return [null, $findErr];
        }
        list($user, $matchErr) = oaMatchLocalUser($pdo, $oaUser, $account);
        if (!$user) {
            return [null, $matchErr];
        }
        $oaUsername = trim((string)($oaUser['username'] ?? ''));
        if ($oaUsername !== '') {
            try {
                if (empty($user['oa_account']) || strcasecmp($user['oa_account'], $oaUsername) !== 0) {
                    $stmt = $pdo->prepare("UPDATE users SET oa_account = ? WHERE id = ?");
                    $stmt->execute([$oaUsername, (int)$user['id']]);
                    $user['oa_account'] = $oaUsername;
                }
            } catch (Throwable $e) {
                // 字段缺失时忽略自动绑定
            }
        }
        return [$user, null];
    }
}
