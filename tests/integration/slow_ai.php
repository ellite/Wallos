<?php
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
// A local OpenAI-compatible provider for the timeout regression, with no model
// download or external service. Only the isolated integration container uses it.
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/v1/chat/completions') {
    http_response_code(404);
    exit;
}
$input = json_decode(file_get_contents('php://input'), true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($input['model'] ?? '') !== 'slow-test'
    || ($input['stream'] ?? null) !== false || empty($input['messages'][0]['content'])) {
    http_response_code(400);
    exit;
}
file_put_contents('/tmp/wallos-ai-request-started', '1');
sleep((int) (getenv('WALLOS_TEST_AI_DELAY') ?: 65));
header('Content-Type: application/json');
echo json_encode(['choices' => [['message' => ['content' => json_encode([
    ['title'=>'Slow local result', 'description'=>'Generated after the old gateway deadline.', 'savings'=>'5 EUR/month'],
])]]]]);
