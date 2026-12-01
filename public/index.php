<?php

declare(strict_types=1);

/**
 * Front controller for the recording-desk API.
 *
 * Run locally with the PHP built-in server:
 *   php -S 127.0.0.1:8080 -t public public/index.php
 */

require __DIR__ . '/../vendor/autoload.php';

use Volley\Api\JsonFileMatchRepository;
use Volley\Api\MatchController;

$dataDir = getenv('VOLLEY_DATA_DIR') ?: __DIR__ . '/../data';
$repository = new JsonFileMatchRepository($dataDir);
$controller = new MatchController($repository);

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$rawBody = file_get_contents('php://input');
$body = $rawBody === '' || $rawBody === false ? null : json_decode($rawBody, true);

if ($body !== null && !is_array($body)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'BAD_REQUEST', 'message' => 'Request body must be valid JSON'], JSON_UNESCAPED_UNICODE);
    exit;
}

$result = $controller->handle($method, $path, $body);

http_response_code($result['status']);
header('Content-Type: application/json; charset=utf-8');
echo json_encode($result['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
