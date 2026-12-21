<?php
function one_time_api_request($databaseFile, $post)
{
    $script = <<<'CODE'
chdir($argv[1] . '/api/subscriptions');
$db = new SQLite3($argv[2]);
$_POST = json_decode($argv[3], true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$source = file_get_contents('set_subscriptions.php');
$source = str_replace("require_once '../../includes/connect_endpoint.php';", '', $source);
eval('?>' . $source);
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($databaseFile)
        . ' ' . escapeshellarg(json_encode($post)));
    return json_decode($output, true);
}

wallos_test('API creates and edits one-time purchases while keeping recurring validation (#1326)', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("UPDATE user SET api_key='test-api' WHERE id=1");
    $currencyId = $db->querySingle('SELECT id FROM currencies WHERE user_id=1 LIMIT 1');
    $post = ['api_key' => 'test-api', 'action' => 'add', 'name' => 'One-time API test',
        'price' => '19.95', 'currency_id' => $currencyId, 'cycle' => '5',
        'next_payment' => '2027-01-12', 'auto_renew' => '1'];
    $response = one_time_api_request($file, $post);
    assert_same(true, $response['success'] ?? false, 'one-time purchase accepted without frequency');
    $id = $response['subscriptionId'] ?? 0;
    $row = $db->querySingle('SELECT cycle, frequency, auto_renew FROM subscriptions WHERE id=' . (int)$id, true);
    assert_same(['cycle' => 5, 'frequency' => 1, 'auto_renew' => 0], $row, 'one-time semantics stored');
    $response = one_time_api_request($file, ['api_key'=>'test-api', 'action'=>'edit', 'id'=>$id, 'price'=>'22.50']);
    assert_same(true, $response['success'] ?? false, 'partial edit of one-time purchase accepted');
    assert_same(22.5, $db->querySingle('SELECT price FROM subscriptions WHERE id=' . (int)$id), 'price saved');
    $response = one_time_api_request($file, ['api_key'=>'test-api', 'action'=>'edit', 'id'=>$id,
        'cycle'=>'3', 'frequency'=>'2', 'auto_renew'=>'1']);
    assert_same(true, $response['success'] ?? false, 'purchase can become recurring');
    $response = one_time_api_request($file, ['api_key'=>'test-api', 'action'=>'edit', 'id'=>$id,
        'cycle'=>'5', 'frequency'=>'0', 'auto_renew'=>'1']);
    assert_same(true, $response['success'] ?? false, 'recurring can become one-time despite irrelevant frequency');
    assert_same(0, $db->querySingle('SELECT auto_renew FROM subscriptions WHERE id=' . (int)$id), 'edit disables renewal');
    foreach (['0', '6', '5.5'] as $cycle) {
        $post['cycle'] = $cycle;
        $post['frequency'] = '1';
        $response = one_time_api_request($file, $post);
        assert_same(false, $response['success'] ?? null, 'invalid cycle refused: ' . $cycle);
    }
    $post['cycle'] = '3'; $post['frequency'] = '0';
    assert_same(false, one_time_api_request($file, $post)['success'] ?? null, 'recurring frequency still validated');
    $db->close();
});
