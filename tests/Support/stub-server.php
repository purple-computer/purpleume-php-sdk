<?php

// Router for PHP's built-in server, used by CurlTransportTest.

declare(strict_types=1);

$path = (string) parse_url(\is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', \PHP_URL_PATH);
switch (str_starts_with($path, '/echo') ? '/echo' : $path) {
    case '/echo':
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_') || $key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', preg_replace('/^HTTP_/', '', (string) $key) ?? ''))] = $value;
            }
        }
        header('Content-Type: application/json');
        header('X-Request-Id: req_stub');
        echo json_encode([
            'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            'path' => $path,
            'query' => $_SERVER['QUERY_STRING'] ?? '',
            'headers' => $headers,
            'body' => file_get_contents('php://input'),
        ]);
        break;
    case '/redirect':
        header('Location: /echo', true, 302);
        break;
    case '/big':
        header('Content-Length: 4096');
        echo str_repeat('x', 4096);
        break;
    case '/big-unknown-length':
        for ($i = 0; $i < 8; $i++) {
            echo str_repeat('y', 1024);
            flush();
        }
        break;
    case '/slow':
        sleep(2);
        echo '{}';
        break;
    default:
        http_response_code(404);
        echo '{"error":{"code":"not_found","message":"no such path"}}';
}
