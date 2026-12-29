<?php

// A stand-in for the authorization server, run by `php -S` from tests/Pgsql/OAuthTest.php.
//
// It serves whatever OAUTH_TEST_STATE (a JSON file the test writes) says for the requested
// path, and appends the path to OAUTH_TEST_LOG, so that a test can count the requests. The fields
// of the last POST are written to OAUTH_TEST_LOG with ".post" appended.
// Every request is also written to OAUTH_TEST_LOG with ".requests" appended, one JSON object a line.
// An entry for "METHOD path" is preferred, and one for "METHOD folder/*" answers for what is below it.
// An entry is {"status": 200, "body": ..., "headers": {...}, "size": <bytes>, "delay_ms": <int>}.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents(getenv('OAUTH_TEST_LOG'), $path . "\n", FILE_APPEND | LOCK_EX);

if ($_SERVER['REQUEST_METHOD'] === 'POST')
{
	file_put_contents(getenv('OAUTH_TEST_LOG') . '.post', json_encode(['path' => $path, 'type' => $_SERVER['CONTENT_TYPE'] ?? '', 'fields' => $_POST]));
}

file_put_contents(getenv('OAUTH_TEST_LOG') . '.requests', json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path,
	'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null, 'body' => json_decode((string)file_get_contents('php://input'), true), 'fields' => $_POST]) . "\n", FILE_APPEND | LOCK_EX);

$answers = json_decode((string)file_get_contents(getenv('OAUTH_TEST_STATE')), true);
$method = $_SERVER['REQUEST_METHOD'] . ' ';
$answer = $answers[$method . $path] ?? $answers[$method . dirname($path) . '/*'] ?? $answers[$path] ?? ['status' => 404, 'body' => null];

usleep(($answer['delay_ms'] ?? 0) * 1000);
http_response_code($answer['status'] ?? 200);
header('Content-Type: application/json');
foreach ($answer['headers'] ?? [] as $name => $value)
{
	header($name . ': ' . $value);
}

echo isset($answer['size']) ? str_repeat(' ', $answer['size']) : '', is_string($answer['body']) ? $answer['body'] : json_encode($answer['body']);
