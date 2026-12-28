

<?php
session_start();

define('ROOT_DIR', '/home/u3472140');
define('WRITE_ROOT', '/home/u3472140/public_html');
define('PASSWORD', 'SenaAdmin2026!');

$root = realpath(ROOT_DIR);
$writeRoot = realpath(WRITE_ROOT);

if (!$root || !$writeRoot) {
    die('Directory configuration error.');
}

function inside_root($path, $base) {
    return $path === $base ||
        strpos($path, $base . DIRECTORY_SEPARATOR) === 0;
}

function esc($value) {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function download_file($url, $filename, $current, $writeRoot) {

    $filename = basename($filename);

    if ($filename === '' || $filename === '.' ||
        $filename === '..') {
        return 'Invalid filename.';
    }

    $scheme = parse_url($url, PHP_URL_SCHEME);
    $host = parse_url($url, PHP_URL_HOST);

    if ($scheme !== 'https' || !$host) {
        return 'Only HTTPS URLs are allowed.';
    }

    $parent = realpath($current);

    if (!$parent || !inside_root($parent, $writeRoot)) {
        return 'Download is restricted to public_html.';
    }

    $destination = $parent . DIRECTORY_SEPARATOR . $filename;

    if (file_exists($destination)) {
        return 'Destination already exists.';
    }

    if (!function_exists('curl_init')) {
        return 'PHP cURL extension is unavailable.';
    }

    $fp = @fopen($destination, 'x');

    if (!$fp) {
        return 'Cannot create destination file.';
    }

    $ch = curl_init($url);

    curl_setopt($ch, CURLOPT_FILE, $fp);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
    curl_setopt($ch, CURLOPT_TIMEOUT, 120);
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_USERAGENT, 'PHP-WebTerminal');

    $success = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    curl_close($ch);
    fclose($fp);

    if (!$success || $httpCode < 200 || $httpCode >= 300) {
        @unlink($destination);
        return 'Download failed: ' . $error .
            ' HTTP ' . $httpCode;
    }

    return 'Download successful: ' . $filename;
}


function mass_download_file($url, $filename, $folderList, $writeRoot) {
    $filename = basename($filename);

    if ($filename === '' || $filename === '.' || $filename === '..') {
        return 'Invalid filename.';
    }

    $scheme = parse_url($url, PHP_URL_SCHEME);
    $host = parse_url($url, PHP_URL_HOST);
    if ($scheme !== 'https' || !$host) {
        return 'Only HTTPS URLs are allowed.';
    }
    if (!function_exists('curl_init')) {
        return 'PHP cURL extension is unavailable.';
    }

    $publicRoot = realpath($writeRoot);
    if (!$publicRoot || !is_dir($publicRoot)) {
        return 'public_html is unavailable.';
    }

    $names = array_map('trim', explode(',', $folderList));
    if (count($names) < 1 || count($names) > 20) {
        return 'Specify between 1 and 20 destinations.';
    }

    $destDirs = array();
    foreach ($names as $name) {
        if ($name === 'root') {
            $destDirs[] = $publicRoot;
            continue;
        }
        if ($name === '' || $name === '.' || $name === '..' ||
            basename($name) !== $name || strpos($name, '/') !== false ||
            strpos($name, '\\') !== false) {
            return 'Invalid folder name: ' . $name;
        }
        $candidate = $publicRoot . DIRECTORY_SEPARATOR . $name;
        $real = realpath($candidate);
        if (!$real || !is_dir($real) || is_link($candidate) ||
            dirname($real) !== $publicRoot) {
            return 'Folder not found or not a direct public_html folder: ' . $name;
        }
        $destDirs[] = $real;
    }

    $destDirs = array_values(array_unique($destDirs));
    $destinations = array();
    foreach ($destDirs as $dir) {
        $dest = $dir . DIRECTORY_SEPARATOR . $filename;
        if (file_exists($dest)) {
            return 'Aborted: destination already exists: ' . $dest;
        }
        if (!is_writable($dir)) {
            return 'Aborted: destination is not writable: ' . $dir;
        }
        $destinations[] = $dest;
    }

    $temp = @tempnam(sys_get_temp_dir(), 'mass_');
    if (!$temp) return 'Cannot create temporary file.';
    $fp = @fopen($temp, 'wb');
    if (!$fp) {
        @unlink($temp);
        return 'Cannot open temporary file.';
    }

    $bytes = 0;
    $maxBytes = 10 * 1024 * 1024;
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'PHP-WebTerminal-MassDownload'
    ));
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($handle, $data) use ($fp, &$bytes, $maxBytes) {
        $length = strlen($data);
        if ($bytes + $length > $maxBytes) return 0;
        $written = fwrite($fp, $data);
        if ($written === false) return 0;
        $bytes += $written;
        return $written;
    });

    $ok = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    fclose($fp);

    if (!$ok || $httpCode < 200 || $httpCode >= 300) {
        @unlink($temp);
        return 'Download failed or file exceeds 10 MB. ' . $error . ' HTTP ' . $httpCode;
    }

    $copied = array();
    foreach ($destinations as $dest) {
        // Exclusive create: never overwrite an existing file.
        $out = @fopen($dest, 'x');
        if (!$out) {
            foreach ($copied as $created) @unlink($created);
            @unlink($temp);
            return 'Copy failed; newly created copies were rolled back.';
        }
        $in = @fopen($temp, 'rb');
        if (!$in) {
            fclose($out);
            @unlink($dest);
            foreach ($copied as $created) @unlink($created);
            @unlink($temp);
            return 'Could not read temporary download; copies rolled back.';
        }
        $copyOk = true;
        while (!feof($in)) {
            $chunk = fread($in, 8192);
            if ($chunk === false || ($chunk !== '' && fwrite($out, $chunk) !== strlen($chunk))) {
                $copyOk = false;
                break;
            }
        }
        fclose($in);
        fclose($out);
        if (!$copyOk) {
            @unlink($dest);
            foreach ($copied as $created) @unlink($created);
            @unlink($temp);
            return 'Copy failed; newly created copies were rolled back.';
        }
        $copied[] = $dest;
    }

    @unlink($temp);
    return "Mass download completed.\nFile: " . $filename .
        "\nDestinations: " . count($copied) .
        "\n" . implode("\n", $copied);
}

/* LOGIN */

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: terminal.php');
    exit;
}

if (empty($_SESSION['terminal_auth'])) {

    if (isset($_POST['password']) &&
        hash_equals(PASSWORD, $_POST['password'])) {

        session_regenerate_id(true);
        $_SESSION['terminal_auth'] = true;

    } else {
        ?>
        <!DOCTYPE html>
        <html>
        <head>
        <meta charset="UTF-8">
        <title>Terminal Login</title>
        </head>
        <body style="background:#090d12;color:#7cff98;font-family:monospace;padding:50px">
        <h2>WEB TERMINAL</h2>
        <form method="post">
        <input type="password" name="password" required>
        <button type="submit">Login</button>
        </form>
        </body>
        </html>
        <?php
        exit;
    }
}

/* DIRECTORY */

if (!isset($_SESSION['terminal_dir'])) {
    $_SESSION['terminal_dir'] = $root;
}

$current = realpath($_SESSION['terminal_dir']);

if (!$current || !inside_root($current, $root)) {
    $current = $root;
}

$output = '';

/* COMMAND PROCESSOR */

if (isset($_POST['command'])) {

    $command = trim($_POST['command']);
    $parts = preg_split('/\s+/', $command, 2);

    $cmd = isset($parts[0]) ? $parts[0] : '';
    $arg = isset($parts[1]) ? $parts[1] : '';

    switch ($cmd) {

        case 'help':

            $output =
                "AVAILABLE COMMANDS\n\n" .
                "pwd\n" .
                "ls\n" .
                "cd [path]\n" .
                "cat [file]\n" .
                "mkdir [folder]\n" .
                "download URL filename\n" .
                "massdownload URL filename folder1,folder2 (use root for public_html)\n" .
                "whoami\n" .
                "php-version\n" .
                "clear";

            break;

        case 'pwd':

            $output = $current;
            break;

        case 'ls':

            $items = @scandir($current);

            $output = $items === false
                ? 'Permission denied.'
                : implode("\n", $items);

            break;

        case 'cd':

            if ($arg === '') {
                $target = $root;

            } elseif (substr($arg, 0, 1) === '/') {
                $target = realpath($arg);

            } else {
                $target = realpath(
                    $current . DIRECTORY_SEPARATOR . $arg
                );
            }

            if ($target &&
                is_dir($target) &&
                inside_root($target, $root)) {

                $_SESSION['terminal_dir'] = $target;
                $current = $target;
                $output = $current;

            } else {
                $output = 'Directory unavailable or access denied.';
            }

            break;

        case 'cat':

            $target = realpath(
                $current . DIRECTORY_SEPARATOR . $arg
            );

            if ($target &&
                is_file($target) &&
                inside_root($target, $root) &&
                filesize($target) <= 1048576) {

                $output = file_get_contents($target);

            } else {
                $output = 'File unavailable.';
            }

            break;

        case 'mkdir':

            $target = $current . DIRECTORY_SEPARATOR .
                basename($arg);

            if ($arg !== '' &&
                inside_root($current, $writeRoot) &&
                !file_exists($target) &&
                @mkdir($target, 0755)) {

                $output = 'Directory created.';

            } else {
                $output = 'Cannot create directory.';
            }

            break;

        case 'download':

            $args = preg_split('/\s+/', $arg, 2);

            if (count($args) < 2) {
                $output = 'Usage: download URL filename';
                break;
            }

            $output = download_file(
                $args[0],
                $args[1],
                $current,
                $writeRoot
            );

            break;

        case 'massdownload':

            $args = preg_split('/\\s+/', $arg, 3);
            if (count($args) < 3) {
                $output = 'Usage: massdownload URL filename folder1,folder2';
                break;
            }
            $output = mass_download_file(
                $args[0],
                $args[1],
                $args[2],
                $writeRoot
            );
            break;

        case 'whoami':

            $output = get_current_user();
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
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Web Terminal</title>

<style>
*{box-sizing:border-box}
body{
    margin:0;
    background:#080b10;
    color:#d8e5d8;
    font-family:monospace;
}
.terminal{
    max-width:1100px;
    margin:20px auto;
    padding:20px;
}
.header{
    color:#7cfc98;
    border-bottom:1px solid #26352b;
    padding-bottom:15px;
}
.header a{
    float:right;
    color:#7cfc98;
}
.screen{
    min-height:400px;
    white-space:pre-wrap;
    overflow-wrap:anywhere;
    line-height:1.7;
    padding:20px 0;
}
.prompt{color:#7cfc98}
input{
    width:80%;
    background:transparent;
    border:0;
    outline:none;
    color:white;
    font-family:monospace;
    font-size:16px;
}
button{
    background:#153b24;
    color:#7cfc98;
    border:1px solid #39784a;
    padding:10px 15px;
}
</style>
</head>

<body>
<div class="terminal">

<div class="header">
<strong>WEB TERMINAL</strong>
<a href="?logout=1">Logout</a>
<p>PHP <?php echo esc(PHP_VERSION); ?></p>
<p><?php echo esc($current); ?></p>
</div>

<div class="screen">
<span class="prompt">$ </span><?php
if (isset($_POST['command'])) {
    echo esc($_POST['command']);
    echo "\n" . esc($output);
} else {
    echo "Welcome to Web Terminal\nType help to see commands.";
}
?>
</div>

<form method="post" autocomplete="off">
<span class="prompt">$ </span>
<input type="text" name="command"
       autofocus placeholder="Enter command..." required>
<button type="submit">Run</button>
</form>

</div>
</body>
</html>