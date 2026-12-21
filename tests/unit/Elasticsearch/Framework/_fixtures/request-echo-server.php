<?php declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}

echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), \PHP_EOL;

$client = stream_socket_accept($server, 10);
if ($client === false) {
    exit(1);
}

[$method, $target] = explode(' ', trim((string) fgets($client))) + [1 => ''];

$headers = [];
while (($line = fgets($client)) !== false && trim($line) !== '') {
    [$name, $value] = explode(':', $line, 2) + [1 => ''];
    $headers[strtolower(trim($name))] = trim($value);
}

$length = (int) ($headers['content-length'] ?? 0);
$body = $length > 0 ? (string) stream_get_contents($client, $length) : '';

$response = (string) json_encode(['method' => $method, 'target' => $target, 'body' => $body] + $headers);
fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . \strlen($response) . "\r\nConnection: close\r\n\r\n" . $response);
fclose($client);
