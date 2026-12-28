<?php
session_start();

/* PHP 5.6 compatible. Restrict file writes/downloads to public_html. */
define('ROOT_DIR', '/home/u3472140');
define('WRITE_ROOT', '/home/u3472140/public_html');
/* Ganti password ini sebelum dipakai. */
define('PASSWORD', 'GANTI_PASSWORD_INI_SEGERA');

$root = realpath(ROOT_DIR);
$writeRoot = realpath(WRITE_ROOT);
if (!$root || !$writeRoot) { die('Directory configuration error.'); }

function inside_root($path, $base) {
    return $path === $base || strpos($path, $base . DIRECTORY_SEPARATOR) === 0;
}
function esc($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function safe_remote_host($host) {
    if (!$host || preg_match('/[^a-z0-9.-]/i', $host)) return false;
    $ips = @gethostbynamel($host);
    if (!$ips) return false;
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    }
    return true;
}
function download_file($url, $filename, $current, $writeRoot) {
    $filename = trim($filename);
    if ($filename === '' || basename($filename) !== $filename || $filename === '.' || $filename === '..') {
        return 'Invalid filename.';
    }
    $scheme = parse_url($url, PHP_URL_SCHEME);
    $host = parse_url($url, PHP_URL_HOST);
    if (strtolower($scheme) !== 'https' || !safe_remote_host($host)) {
        return 'URL rejected. Use a public HTTPS host only.';
    }
    $parent = realpath($current);
    if (!$parent || !inside_root($parent, $writeRoot)) return 'Download is restricted to public_html.';
    $destination = $parent . DIRECTORY_SEPARATOR . $filename;
    if (file_exists($destination) || is_link($destination)) return 'Destination already exists; not overwritten.';
    if (!function_exists('curl_init')) return 'PHP cURL extension is unavailable.';

    $fp = @fopen($destination, 'x');
    if (!$fp) return 'Cannot create destination file.';
    $bytes = 0;
    $maxBytes = 10 * 1024 * 1024; // 10 MB limit
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'PHP-WebTerminal/1.0',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => function($resource, $downloadTotal, $downloadNow, $uploadTotal, $uploadNow) use (&$bytes, $maxBytes) {
            $bytes = $downloadNow;
            return ($downloadNow > $maxBytes) ? 1 : 0;
        }
    ));
    $ok = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    fclose($fp);
    if (!$ok || $httpCode < 200 || $httpCode >= 300 || $bytes > $maxBytes) {
        @unlink($destination);
        return 'Download failed or exceeded 10 MB. HTTP ' . $httpCode . ' ' . $error;
    }
    return 'Downloaded to: ' . $destination;
}

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: ' . basename($_SERVER['PHP_SELF']));
    exit;
}

if (empty($_SESSION['terminal_auth'])) {
    if (isset($_POST['password']) && hash_equals(PASSWORD, $_POST['password'])) {
        session_regenerate_id(true);
        $_SESSION['terminal_auth'] = true;
    } else {
        ?>
        <!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Terminal Login</title></head>
        <body style="background:#090d12;color:#7cff98;font-family:monospace;padding:30px">
        <h2>WEB TERMINAL LOGIN</h2>
        <form method="post"><input type="password" name="password" required autocomplete="current-password"><button type="submit">Login</button></form>
        </body></html>
        <?php
        exit;
    }
}

if (!isset($_SESSION['terminal_dir'])) $_SESSION['terminal_dir'] = $root;
$current = realpath($_SESSION['terminal_dir']);
if (!$current || !inside_root($current, $root)) $current = $root;
$output = '';

if (isset($_POST['command'])) {
    $command = trim($_POST['command']);
    $parts = preg_split('/\s+/', $command, 2);
    $cmd = isset($parts[0]) ? strtolower($parts[0]) : '';
    $arg = isset($parts[1]) ? $parts[1] : '';

    switch ($cmd) {
        case 'help':
            $output = "AVAILABLE COMMANDS\n\npwd\nls\ncd [path]\ncat [file]\nmkdir [folder]\ndownload URL filename\nwhoami\nphp-version\nclear\n\nWrites/downloads are restricted to public_html. No shell command execution.";
            break;
        case 'pwd':
            $output = $current;
            break;
        case 'ls':
            $items = @scandir($current);
            $output = ($items === false) ? 'Permission denied.' : implode("\n", $items);
            break;
        case 'cd':
            if ($arg === '') $target = $root;
            elseif (substr($arg, 0, 1) === '/') $target = realpath($arg);
            else $target = realpath($current . DIRECTORY_SEPARATOR . $arg);
            if ($target && is_dir($target) && inside_root($target, $root)) {
                $_SESSION['terminal_dir'] = $target;
                $current = $target;
                $output = $current;
            } else $output = 'Directory unavailable or access denied.';
            break;
        case 'cat':
            if ($arg === '') { $output = 'Usage: cat filename'; break; }
            $target = realpath($current . DIRECTORY_SEPARATOR . $arg);
            if ($target && is_file($target) && inside_root($target, $root) && @filesize($target) <= 1048576) {
                $content = @file_get_contents($target);
                $output = ($content === false) ? 'Cannot read file.' : $content;
            } else $output = 'File unavailable or larger than 1 MB.';
            break;
        case 'mkdir':
            $name = trim($arg);
            if ($name === '' || basename($name) !== $name) { $output = 'Usage: mkdir folder-name'; break; }
            $parent = realpath($current);
            $target = $parent . DIRECTORY_SEPARATOR . $name;
            if ($parent && inside_root($parent, $writeRoot) && !file_exists($target) && @mkdir($target, 0755)) $output = 'Directory created.';
            else $output = 'Cannot create directory. mkdir is restricted to public_html.';
            break;
        case 'download':
            $args = preg_split('/\s+/', $arg, 2);
            if (count($args) < 2) $output = 'Usage: download https://example.com/file.html filename.html';
            else $output = download_file($args[0], $args[1], $current, $writeRoot);
            break;
        case 'whoami':
            $output = 'PHP file owner: ' . get_current_user();
            break;
        case 'php-version':
            $output = PHP_VERSION;
            break;
        case 'clear':
            $output = '';
            break;
        default:
            $output = 'Command not found. Type help.';
    }
}
?>
<!DOCTYPE html>
<html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Web Terminal</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#080b10;color:#d8e5d8;font-family:monospace}.terminal{max-width:1100px;margin:20px auto;padding:20px}.header{color:#7cfc98;border-bottom:1px solid #26352b;padding-bottom:15px}.header a{float:right;color:#7cfc98}.screen{min-height:400px;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.7;padding:20px 0}.prompt{color:#7cfc98}input{width:80%;background:transparent;border:0;outline:none;color:white;font-family:monospace;font-size:16px}button{background:#153b24;color:#7cfc98;border:1px solid #39784a;padding:10px 15px}
</style></head><body><div class="terminal">
<div class="header"><strong>WEB TERMINAL</strong><a href="?logout=1">Logout</a><p>PHP <?php echo esc(PHP_VERSION); ?></p><p><?php echo esc($current); ?></p></div>
<div class="screen"><span class="prompt">$ </span><?php
if (isset($_POST['command'])) { echo esc($_POST['command']) . "\n" . esc($output); }
else { echo "Welcome to Web Terminal\nType help to see commands."; }
?></div>
<form method="post" autocomplete="off"><span class="prompt">$ </span><input type="text" name="command" autofocus placeholder="Enter command..." required><button type="submit">Run</button></form>
</div></body></html>
