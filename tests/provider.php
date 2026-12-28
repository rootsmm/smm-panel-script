<?php
// A provider that does exactly what the test tells it to. State lives in the file named by STATE.
$file = getenv('STATE');
$state = is_file($file) ? json_decode(file_get_contents($file), true) : ['next' => 700, 'orders' => [], 'calls' => []];
$action = $_POST['action'] ?? '';
$state['calls'][] = $action;
$answer = match (true) {
    ($_POST['key'] ?? '') !== 'secret' => ['error' => 'Invalid API key'],
    $action === 'balance' => ['balance' => '100.50', 'currency' => 'USD'],
    $action === 'services' => [
        ['service' => 1, 'name' => 'Instagram Likes', 'type' => 'Default', 'category' => 'Instagram', 'rate' => '0.90', 'min' => '10', 'max' => '10000', 'refill' => true, 'cancel' => true],
        ['service' => 2, 'name' => 'Custom comments', 'type' => 'Custom Comments', 'category' => 'Instagram', 'rate' => '5', 'min' => '5', 'max' => '100'],
        ['service' => 3, 'name' => 'Free thing', 'type' => 'Default', 'category' => 'Other', 'rate' => '0', 'min' => '1', 'max' => '10'],
        ['service' => 4, 'name' => 'Refused', 'type' => 'Default', 'category' => 'Other <b>', 'rate' => '1', 'min' => '10', 'max' => '1000'],
        ['service' => 5, 'name' => 'No answer', 'type' => 'Default', 'category' => 'Other', 'rate' => '1', 'min' => '10', 'max' => '1000'],
    ],
    $action === 'add' && $_POST['service'] === '4' => ['error' => 'Not enough funds on balance'],
    $action === 'add' => ['order' => $state['next']++],
    $action === 'status' => array_combine($ids = explode(',', $_POST['orders']), array_map(fn ($id) => $state['orders'][$id] ?? ['status' => 'Pending', 'remains' => '0', 'start_count' => '0'], $ids)),
    default => ['error' => 'Incorrect request'],
};
file_put_contents($file, json_encode($state), LOCK_EX);
if ($action === 'add' && $_POST['service'] === '5') { http_response_code(502); exit('<h1>Bad gateway</h1>'); } // the order was made, the answer was lost
header('Content-Type: application/json');
echo json_encode($answer);
