<?php
/*
  ServerChan notification routing (Max, ServerChan 3, Turbo) and secret hygiene.
*/

require_once WALLOS_ROOT . '/includes/serverchan_helper.php';

wallos_test('serverchan_build_url routes Max, ServerChan 3, and Turbo keys accurately', function () {
    assert_same(
        'https://12345.max.ft07.com/scx-12345-AbCdEfGhIjKlMnOpQrStUvWx.send',
        serverchan_build_url('scx-12345-AbCdEfGhIjKlMnOpQrStUvWx'),
        'ServerChan Max routes to <uid>.max.ft07.com and preserves exact case'
    );

    assert_same(
        'https://12345.max.ft07.com/scx-12345-AbCdEfGhIjKlMnOpQrStUvWx.send',
        serverchan_build_url("  \t scx-12345-AbCdEfGhIjKlMnOpQrStUvWx \r\n "),
        'surrounding whitespace is trimmed before routing Max keys'
    );

    assert_same(
        'https://1.max.ft07.com/scx-1-a.send',
        serverchan_build_url('scx-1-a'),
        'minimum valid 1-digit Max uid and 1-char secret'
    );

    assert_same(
        'https://12345678901234567890.max.ft07.com/scx-12345678901234567890-Sec-Ret_99.send',
        serverchan_build_url('scx-12345678901234567890-Sec-Ret_99'),
        'maximum valid 20-digit Max uid and dashes in secret'
    );

    assert_same(
        'https://12345.push.ft07.com/send/sctp12345tAbCdEf.send',
        serverchan_build_url('sctp12345tAbCdEf'),
        'ServerChan 3 routes to <uid>.push.ft07.com/send/<key>.send'
    );

    assert_same(
        'https://12345.push.ft07.com/send/sctp12345tAbCdEf.send',
        serverchan_build_url('  sctp12345tAbCdEf  '),
        'surrounding whitespace is trimmed before routing ServerChan 3 keys'
    );

    assert_same(
        'https://sctapi.ftqq.com/SCT12345TAbCdEf.send',
        serverchan_build_url('SCT12345TAbCdEf'),
        'ServerChan Turbo routes to sctapi.ftqq.com and preserves case'
    );

    assert_same(
        'https://sctapi.ftqq.com/SCT12345TAbCdEf.send',
        serverchan_build_url("  SCT12345TAbCdEf\n"),
        'surrounding whitespace is trimmed before routing Turbo keys'
    );

    assert_same(
        'https://sctapi.ftqq.com/SCX-12345-AbCdEf.send',
        serverchan_build_url('SCX-12345-AbCdEf'),
        'prefix matching for scx- is strictly case-sensitive and never lowercases the key'
    );
});

wallos_test('serverchan_build_url rejects invalid scx-, sctp, and empty keys without fallback or secret leakage', function () {
    $invalidKeys = [
        '',
        '   ',
        'scx-0-abc',
        'scx-01-abc',
        'scx-abc-def',
        'scx-1-',
        'scx-1',
        'scx-',
        'scx-123456789012345678901-abc',
        "scx-123-foo\nbar",
        'sctp',
        'sctpabc',
        'sctp12345',
        'sctptabc',
    ];

    foreach ($invalidKeys as $badKey) {
        $thrown = null;
        try {
            serverchan_build_url($badKey);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        assert_true($thrown instanceof InvalidArgumentException, 'invalid key throws InvalidArgumentException: ' . var_export($badKey, true));
        if ($thrown !== null) {
            $msg = $thrown->getMessage();
            assert_not_contains('sctapi.ftqq.com', $msg, 'error message never mentions Turbo fallback');
            $trimmed = trim($badKey);
            if ($trimmed !== '') {
                assert_not_contains($trimmed, $msg, 'error message never echoes the raw SendKey');
            }
        }
    }
});

wallos_test('serverchan_send sends expected POST URL, headers, and payload via transport and blocks invalid keys', function () {
    $captured = [];
    $mockTransport = function ($url, $headers, $body) use (&$captured) {
        $captured[] = [
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
        ];
        return [
            'body' => '{"code":0,"message":"success","data":{}}',
            'http_code' => 200,
            'error' => '',
        ];
    };

    $cases = [
        [
            'key' => 'scx-12345-AbCdEfGhIjKlMnOpQrStUvWx',
            'expected_url' => 'https://12345.max.ft07.com/scx-12345-AbCdEfGhIjKlMnOpQrStUvWx.send',
        ],
        [
            'key' => 'sctp12345tAbCdEf',
            'expected_url' => 'https://12345.push.ft07.com/send/sctp12345tAbCdEf.send',
        ],
        [
            'key' => 'SCT12345TAbCdEf',
            'expected_url' => 'https://sctapi.ftqq.com/SCT12345TAbCdEf.send',
        ],
    ];

    foreach ($cases as $index => $case) {
        $res = serverchan_send('Wallos Notification Test', 'Renewal due tomorrow', $case['key'], $mockTransport);
        assert_true($res['ok'], 'mock request succeeds for case ' . $index);
        assert_same(200, $res['http_code'], 'HTTP status 200 recorded for case ' . $index);
        assert_same($case['expected_url'], $captured[$index]['url'], 'exact target URL for case ' . $index);
        assert_same(['Content-Type: application/x-www-form-urlencoded'], $captured[$index]['headers'], 'form-urlencoded header');

        parse_str($captured[$index]['body'], $parsedBody);
        assert_same('Wallos Notification Test', $parsedBody['text'] ?? null, 'text field matches title');
        assert_same('Renewal due tomorrow', $parsedBody['desp'] ?? null, 'desp field matches body');
    }

    $beforeInvalidCount = count($captured);
    $threw = false;
    try {
        serverchan_send('Title', 'Body', 'scx-0-abc', $mockTransport);
    } catch (InvalidArgumentException $e) {
        $threw = true;
        assert_not_contains('scx-0-abc', $e->getMessage(), 'invalid key not leaked');
    }
    assert_true($threw, 'invalid scx- key throws before transport');
    assert_same($beforeInvalidCount, count($captured), 'no HTTP request is ever sent for invalid key');
});

wallos_test('serverchan_send redacts SendKey from transport error messages and reports HTTP errors safely', function () {
    $secretKey = 'scx-12345-AbCdEfGhIjKlMnOpQrStUvWx';
    $failingTransport = function ($url, $headers, $body) {
        return [
            'body' => false,
            'http_code' => 0,
            'error' => 'Failed to connect to ' . $url,
        ];
    };

    $res = serverchan_send('Title', 'Body', $secretKey, $failingTransport);
    assert_same(false, $res['ok'], 'failed transport returns ok=false');
    assert_not_contains($secretKey, $res['error'], 'raw SendKey is redacted from error message');
    assert_contains('[REDACTED]', $res['error'], 'redaction marker replaces SendKey');

    $httpErrorTransport = function ($url, $headers, $body) {
        return [
            'body' => '{"code":40001,"message":"bad key"}',
            'http_code' => 403,
            'error' => '',
        ];
    };

    $httpRes = serverchan_send('Title', 'Body', $secretKey, $httpErrorTransport);
    assert_same(false, $httpRes['ok'], 'HTTP 403 returns ok=false');
    assert_same(403, $httpRes['http_code'], 'HTTP status preserved');
    assert_same('403', $httpRes['error'], 'error reports HTTP code without key');
    assert_not_contains($secretKey, $httpRes['error'], 'HTTP error does not echo SendKey');
});

wallos_test('cron ServerChan dispatch block handles valid Max keys and invalid keys without fallback or secret leakage', function () {
    $source = file_get_contents(WALLOS_ROOT . '/endpoints/cronjobs/sendnotifications.php');
    $start = strpos($source, '// Serverchan notifications if enabled');
    $end = strpos($source, '// Push notifications if enabled');
    assert_true($start !== false && $end > $start, 'ServerChan cron block found');
    $block = substr($source, $start, $end - $start);

    $helperCode = <<<'PHP'
namespace WallosServerchanCronTest;

class StubDb {
    public function prepare($query) { return $this; }
    public function bindValue($key, $value, $type) {}
    public function execute() { return $this; }
    public function fetchArray($mode) { return ['name' => 'Alice']; }
}

function translate($key, $i18n) { return 'Wallos Notification'; }
function buildNotificationMessage($name, $perUser, $summary, $summaryOnly) { return 'Netflix renewal tomorrow'; }
function serverchan_send($title, $desp, $sendkey) {
    $url = \serverchan_build_url($sendkey);
    $GLOBALS['wallos_sc_cron_calls'][] = ['url' => $url, 'title' => $title, 'desp' => $desp];
    return ['ok' => true, 'http_code' => 200, 'body' => '{"code":0}', 'error' => ''];
}
PHP;
    if (!class_exists('WallosServerchanCronTest\\StubDb')) {
        eval($helperCode);
    }

    $runBlock = function ($sendkey) use ($block) {
        $GLOBALS['wallos_sc_cron_calls'] = [];
        $db = new \WallosServerchanCronTest\StubDb();
        $userId = 1;
        $i18n = [];
        $notify = [1 => [['name' => 'Netflix']]];
        $periodSummaryLine = '';
        $sendPeriodStartSummaryOnly = false;
        $serverchanNotificationsEnabled = true;
        $serverchan = ['sendkey' => $sendkey];

        ob_start();
        try {
            eval('namespace WallosServerchanCronTest; ' . $block);
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    };

    $okOut = $runBlock('scx-12345-AbCdEfGhIjKlMnOpQrStUvWx');
    assert_contains('Serverchan Notifications sent', $okOut, 'valid Max key dispatches successfully in cron');
    assert_same(1, count($GLOBALS['wallos_sc_cron_calls']), 'one ServerChan request made');
    assert_same(
        'https://12345.max.ft07.com/scx-12345-AbCdEfGhIjKlMnOpQrStUvWx.send',
        $GLOBALS['wallos_sc_cron_calls'][0]['url'],
        'cron routes Max key to max.ft07.com'
    );

    $badOut = $runBlock('scx-0-abc');
    assert_same(0, count($GLOBALS['wallos_sc_cron_calls']), 'invalid Max key makes zero requests in cron');
    assert_contains('Error sending Serverchan notifications:', $badOut, 'invalid Max key logs error in cron');
    assert_not_contains('scx-0-abc', $badOut, 'cron error output never leaks invalid SendKey');
    assert_not_contains('sctapi.ftqq.com', $badOut, 'cron error output never falls back to Turbo');
});

wallos_test('serverchan_http_post delivers real HTTP POST request to local mock server', function () {
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($socket === false) {
        wallos_test_fail('could not allocate local port: ' . $errstr);
        return;
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    $captureFile = WALLOS_TEST_TMP . '/serverchan-mock-' . uniqid('', true) . '.json';
    $routerFile = WALLOS_TEST_TMP . '/serverchan-router-' . uniqid('', true) . '.php';
    $routerCode = <<<'PHP'
<?php
$capturePath = getenv('WALLOS_SC_CAPTURE');
$rawBody = file_get_contents('php://input');
$payload = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'uri' => $_SERVER['REQUEST_URI'] ?? '',
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? ''),
    'body' => $rawBody,
];
file_put_contents($capturePath, json_encode($payload));
header('Content-Type: application/json');
echo json_encode(['code' => 0, 'message' => 'success', 'data' => ['pushid' => '1']]);
PHP;
    file_put_contents($routerFile, $routerCode);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $env = array_merge($_ENV, [
        'WALLOS_SC_CAPTURE' => $captureFile,
    ]);
    $cmd = sprintf('%s -S %s %s', escapeshellarg(PHP_BINARY), escapeshellarg($address), escapeshellarg($routerFile));
    $proc = proc_open($cmd, $descriptors, $pipes, WALLOS_TEST_TMP, $env);
    assert_true(is_resource($proc), 'mock HTTP server started');

    try {
        // Wait until the local server is listening.
        $ready = false;
        for ($i = 0; $i < 40; $i++) {
            $conn = @fsockopen('127.0.0.1', (int) explode(':', $address)[1], $e1, $e2, 0.1);
            if (is_resource($conn)) {
                fclose($conn);
                $ready = true;
                break;
            }
            usleep(50000);
        }
        assert_true($ready, 'mock HTTP server accepts connections');

        $url = 'http://' . $address . '/scx-12345-AbCdEfGhIjKlMnOpQrStUvWx.send';
        $postdata = http_build_query([
            'text' => 'Wallos Notification Test',
            'desp' => 'Real cURL POST payload check',
        ]);
        $result = serverchan_http_post($url, ['Content-Type: application/x-www-form-urlencoded'], $postdata);

        assert_same(200, $result['http_code'], 'mock server responded HTTP 200');
        assert_same('', $result['error'], 'no cURL transport error');
        $decoded = json_decode($result['body'], true);
        assert_same(0, $decoded['code'] ?? null, 'response JSON has code === 0');

        $captured = json_decode((string) @file_get_contents($captureFile), true);
        assert_same('POST', $captured['method'] ?? null, 'HTTP method is POST');
        assert_same('/scx-12345-AbCdEfGhIjKlMnOpQrStUvWx.send', $captured['uri'] ?? null, 'request path preserves exact SendKey case');
        assert_contains('application/x-www-form-urlencoded', $captured['content_type'] ?? '', 'Content-Type header is form-urlencoded');

        parse_str($captured['body'] ?? '', $form);
        assert_same('Wallos Notification Test', $form['text'] ?? null, 'received text matches');
        assert_same('Real cURL POST payload check', $form['desp'] ?? null, 'received desp matches');
    } finally {
        if (is_resource($proc)) {
            proc_terminate($proc);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($proc);
        }
        @unlink($captureFile);
        @unlink($routerFile);
    }
});

wallos_test('all ServerChan endpoints use the shared helper without legacy inline URL routing', function () {
    $files = [
        'endpoints/cronjobs/sendnotifications.php',
        'endpoints/notifications/testserverchannotifications.php',
        'endpoints/notifications/saveserverchannotifications.php',
    ];

    foreach ($files as $path) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        assert_contains('serverchan_helper.php', $source, $path . ' includes serverchan_helper.php');
        assert_not_contains('sctapi.ftqq.com', $source, $path . ' does not hardcode sctapi.ftqq.com');
        assert_not_contains('push.ft07.com', $source, $path . ' does not hardcode push.ft07.com');
    }
});
