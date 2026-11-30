<?php
/**
 * 数据库连通性自检（不依赖 CI，库挂了也能跑）
 *
 * 访问： https://<域名>/diag.php
 * 返回： JSON，包含 errno / 错误文本 / 解析到的 IP / 耗时
 *
 * 不输出账号密码；主机名与库名做掩码，只保留可判断的部分。
 */
// 简单口令，避免被路人探测；调试完请删除本文件
if (($_GET['k'] ?? '') !== 'h5erp-diag') {
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code(404);
    echo "Not Found\n";
    exit;
}
header('Content-Type: application/json; charset=utf-8');

$host = getenv('DB_HOST');
$port = (int) (getenv('DB_PORT') ?: 3306);
$db   = getenv('DB_DATABASE');
$user = getenv('DB_USERNAME');
$pass = getenv('DB_PASSWORD');

function mask($s, $keep = 3) {
    $s = (string) $s;
    if ($s === '') return '';
    return substr($s, 0, $keep) . str_repeat('*', max(0, strlen($s) - $keep));
}

$out = array(
    'php'      => PHP_VERSION,
    'host'     => mask($host),
    'port'     => $port,
    'database' => mask($db),
    'user'     => mask($user, 2),
    'password_set' => ($pass !== false && $pass !== ''),
    'env_keys' => array_values(array_filter(array_keys($_ENV), function ($k) {
        return strpos($k, 'DB_') === 0;
    })),
);

// 0) 容器出口公网 IP（给数据库白名单用）
function erp_egress_ip() {
    $urls = array('https://api.ipify.org', 'https://ifconfig.me/ip', 'https://ipinfo.io/ip');
    foreach ($urls as $u) {
        $ctx = stream_context_create(array('http' => array('timeout' => 3, 'ignore_errors' => true)));
        $ip = @file_get_contents($u, false, $ctx);
        if ($ip !== false) {
            $ip = trim($ip);
            if (preg_match('/^[0-9a-fA-F:.]+$/', $ip)) {
                return $ip;
            }
        }
    }
    return 'UNKNOWN';
}
$out['egress_ip'] = erp_egress_ip();

// 1) DNS
$ip = gethostbyname((string) $host);
$out['resolved_ip'] = ($ip === $host) ? 'DNS_FAIL' : $ip;

// 2) TCP
$t0 = microtime(true);
$fp = @fsockopen($host, $port, $errno, $errstr, 5);
$out['tcp'] = array(
    'ok'      => (bool) $fp,
    'errno'   => $errno,
    'error'   => $errstr,
    'elapsed' => round(microtime(true) - $t0, 2),
);
if ($fp) { fclose($fp); }

// 3) MySQL 握手
if (function_exists('mysqli_init')) {
    $t1 = microtime(true);
    mysqli_report(MYSQLI_REPORT_OFF);
    $c = @mysqli_init();
    if ($c) {
        @mysqli_options($c, MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $ok = @mysqli_real_connect($c, $host, $user, $pass, $db, $port);
        $out['mysql'] = array(
            'ok'      => (bool) $ok,
            'errno'   => mysqli_connect_errno(),
            'error'   => mysqli_connect_error(),
            'elapsed' => round(microtime(true) - $t1, 2),
        );
        if ($ok) {
            $r = @mysqli_query($c, 'select version() v, database() d, user() u');
            if ($r) {
                $row = mysqli_fetch_assoc($r);
                $out['mysql']['server'] = $row['v'];
                $out['mysql']['db']     = $row['d'];
                $out['mysql']['auth_as'] = $row['u'];
            }
            @mysqli_close($c);
        }
    } else {
        $out['mysql'] = array('ok' => false, 'error' => 'mysqli_init failed');
    }
} else {
    $out['mysql'] = array('ok' => false, 'error' => 'mysqli extension missing');
}

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
