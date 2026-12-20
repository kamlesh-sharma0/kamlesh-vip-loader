<?php
// Transparent proxy: native mod posts game/user_key/serial here.
// Forwards the raw body to the panel endpoint (single source of truth).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, max-age=0');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    echo json_encode(['status' => false, 'reason' => 'WRONG KEY!!']);
    exit;
}

$upstream = getenv('CONNECT_UPSTREAM') ?: 'https://kamlesh-vip-panel.onrender.com/connect';
$body = file_get_contents('php://input');
if (! is_string($body)) { $body = ''; }

$ch = curl_init($upstream);
if ($ch === false) {
    echo json_encode(['status' => false, 'reason' => 'SERVER ERROR']);
    exit;
}
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $body,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => 0,
]);
$raw = curl_exec($ch);
curl_close($ch);

echo $raw !== false ? $raw : json_encode(['status' => false, 'reason' => 'SERVER ERROR']);
