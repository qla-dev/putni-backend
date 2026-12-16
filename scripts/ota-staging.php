<?php

// Called only inside the authenticated redeploy entry point. Pin the reviewed
// staging manifest so deployment credentials alone cannot inject another bundle.
if (!isset($baseDir) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(403);
    exit;
}
$pin = 'c76b110746bb736d290e076ec998720c5ef43421e9890b8934ebf477230e7225';
$dir = $baseDir.'/storage/app/private/ota-staging';
if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
    throw new RuntimeException('Storage unavailable');
}
$lock = fopen($dir.'/publish.lock', 'c');
if (!flock($lock, LOCK_EX)) {
    throw new RuntimeException('Lock unavailable');
}
$reject = static function () {
    http_response_code(422);
    exit;
};
$action = $_GET['ota'];
$body = file_get_contents('php://input', false, null, 0, 524289);
if (!$body || strlen($body) > 524288) {
    $reject();
}
$draft = $dir.'/'.$pin.'.json';
if ($action === 'prepare' || $action === 'activate') {
    if (hash('sha256', $body) !== $pin) {
        $reject();
    }
    if ($action === 'prepare' && !is_file($draft)) {
        if (file_put_contents($draft.'.tmp', $body) !== strlen($body) || !rename($draft.'.tmp', $draft)) {
            throw new RuntimeException('Cannot prepare');
        }
    }
} elseif ($action !== 'asset') {
    $reject();
}
if (!is_file($draft) || hash_file('sha256', $draft) !== $pin) {
    $reject();
}
$manifest = json_decode(file_get_contents($draft), true, 32, JSON_THROW_ON_ERROR);
$hashes = array_column([$manifest['launchAsset'], ...$manifest['assets']], 'hash');
$hashFile = static fn ($file) => rtrim(strtr(base64_encode(hash_file('sha256', $file, true)), '+/', '-_'), '=');
if ($action === 'asset') {
    $hash = $_GET['hash'] ?? '';
    $offset = filter_var($_GET['offset'] ?? '', FILTER_VALIDATE_INT);
    if (!in_array($hash, $hashes, true) || $offset === false || $offset < 0 || $offset + strlen($body) > 16777216) {
        $reject();
    }
    $target = $dir.'/'.$hash;
    if (!is_file($target)) {
        $part = $target.'.part';
        if ($offset && (!is_file($part) || filesize($part) !== $offset)) {
            $reject();
        }
        if (file_put_contents($part, $body, $offset ? FILE_APPEND : 0) !== strlen($body)) {
            throw new RuntimeException('Write failed');
        }
        if ($hashFile($part) === $hash && !rename($part, $target)) {
            throw new RuntimeException('Cannot finalize asset');
        }
    }
} elseif ($action === 'activate') {
    foreach ($hashes as $hash) {
        if (!is_file($dir.'/'.$hash) || $hashFile($dir.'/'.$hash) !== $hash) {
            $reject();
        }
    }
    if (file_put_contents($dir.'/active.tmp', $body) !== strlen($body) || !rename($dir.'/active.tmp', $dir.'/active.json')) {
        throw new RuntimeException('Cannot activate');
    }
    error_log('OTA staging activated '.$manifest['id']);
}
echo 'OK';
