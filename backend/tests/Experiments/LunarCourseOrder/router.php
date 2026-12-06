<?php

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/ready') {
    echo 'ready';

    return;
}
header('Content-Type: application/json');
try {
    require __DIR__.'/bootstrap.php';
    require __DIR__.'/settle.php';
    $dir = getenv('TRIAL_RUN_DIR');
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $raw = file_get_contents('php://input');
    if ($path === '/return' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $out = settleTrial('return', '', $_GET, [], $dir);
    } elseif ($path === '/webhook' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $out = settleTrial('webhook', $raw, json_decode($raw, true, flags: JSON_THROW_ON_ERROR), [$_SERVER['HTTP_X_KASHIER_SIGNATURE'] ?? ''], $dir);
    } else {
        http_response_code(404);

        return;
    }
    echo json_encode($out, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage(), 'location' => $e->getFile().':'.$e->getLine()]);
}
