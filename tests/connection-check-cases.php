<?php
if (PHP_SAPI !== 'cli') { exit; }
// The cases of connection-check-test.php ($run and $check come from there).

// --- the exchange rates service (needed for BTCPay only) fails
foreach (['timeout', 'limited'] as $rates) {
    [$json, $raw] = $run(['provider' => 'coinsnap', 'rates' => $rates]);
    $check(($json['result'] ?? null) === true && strpos($json['message'], 'Min order amount is 0.01 EUR') !== false, "Coinsnap, rates service $rates: connected, minimum amount shown");

    [$json, $raw] = $run(['provider' => 'btcpay', 'rates' => $rates]);
    $check(is_array($json) && stripos($raw, 'fatal') === false, "BTCPay, rates service $rates: the check answers with JSON, no fatal error");
    $check(($json['result'] ?? null) === true && strpos($json['message'] ?? '', 'BTCPay server is connected (Exchange rates are not available right now)') !== false, "BTCPay, rates service $rates: connected, with a note that the rates are not available");

    [$json, $raw] = $run(['provider' => 'btcpay', 'rates' => $rates, 'run' => 'submit']);
    $check(is_array($json) && $json['redirect'] === null && is_string($json['error']) && stripos($json['error'], 'rates') === false && strpos($json['error'], ' ') !== false, "BTCPay, rates service $rates: the visitor gets a readable message, no internal error code");

    [$json, $raw] = $run(['provider' => 'coinsnap', 'rates' => $rates, 'run' => 'submit']);
    $check(($json['redirect'] ?? null) === 'https://pay.test/i' && $json['error'] === null, "Coinsnap, rates service $rates: the visitor is sent to the payment page");
}
[$json, $raw] = $run(['provider' => 'btcpay', 'rates' => 'up']);
$check(($json['result'] ?? null) === true && strpos($json['message'], 'Min order amount is') !== false, 'BTCPay, rates service up: connected, minimum amount shown');

// --- the admin is told why the connection failed; the visitor is not
$reasons = [
    'wrong API key or Store ID (401)' => [[401, ['message' => 'Unauthorized']], 'the API key or the Store ID was refused', 'HTTP 401: Unauthorized'],
    'store not found (400)' => [[400, ['errors' => [['message' => "Store doesn't exist."]]]], 'the store was not found', "HTTP 400: Store doesn't exist."],
    'too many requests (429)' => [[429, ['message' => 'Too many requests']], 'too many requests', 'HTTP 429'],
    'server error (500)' => [[500, ['error' => 'An error occurred while trying to get information about store.']], 'answered with an error', 'HTTP 500'],
    'server not reachable' => ['timeout', 'could not be reached', ''],
    'answer that is not a store' => [[200, 'not a store'], 'an unexpected error occurred', ''],
];
foreach ($reasons as $label => [$store, $expected, $detail]) {
    [$json, $raw, $state] = $run(['store' => $store]);
    $message = (string) ($json['message'] ?? '');
    $check(($json['result'] ?? null) === false && strpos($message, 'Ninja Forms: API connection is not established: ') === 0 && strpos($message, $expected) !== false && ($detail === '' || strpos($message, $detail) !== false), "status line, $label: says \"$expected\"");
    $check(strpos($state['log'] ?? '', 'API store lookup failed status=' . ((is_array($store) && $store[0] !== 200) ? $store[0] : 0)) !== false, "$label: logged with the HTTP status");
    $check(strpos($raw, 'key') === false || strpos($raw, 'API key') !== false, "$label: no credential in the answer or the log");

    [$json, $raw, $state] = $run(['store' => $store, 'run' => 'submit']);
    $check(($json['error'] ?? null) === 'API connection is not established' && $json['redirect'] === null, "visitor, $label: the generic message only");
}

// --- a refused webhook: the API's reason is shown to the admin and logged
$refusals = [
    'not HTTPS' => [[400, ['message' => 'Webhook URL must be a valid HTTPS URL.', 'field' => 'url']], 'Webhook URL must be a valid HTTPS URL. (HTTP 400)'],
    'not reachable' => [[400, ['message' => 'The provided URL (https://shop.test/?nf-listener=coinsnap&form_id=3) is not reachable. Please ensure that the URL is correct and that the server is accepting requests. You may want to check your network connection or verify that the server is online.']], 'is not reachable'],
    'webhook limit' => [[403, ['message' => 'This store has reached its webhook limit']], 'This store has reached its webhook limit (HTTP 403)'],
    'no reason given' => [[500, []], 'HTTP 500'],
    'not reachable (network)' => ['timeout', 'the payment server could not be reached'],
];
foreach ($refusals as $label => [$create, $expected]) {
    [$json, $raw, $state] = $run(['form_id' => 3, 'create' => $create]);
    $message = (string) ($json['message'] ?? '');
    $check(($json['result'] ?? null) === false && strpos($message, 'Unable to create webhook on Coinsnap Server: ') !== false && strpos($message, $expected) !== false, "webhook refused, $label: the admin sees \"$expected\"");
    $check(strpos($state['log'] ?? '', 'API webhook registration failed status=' . (is_array($create) ? $create[0] : 0)) !== false, "webhook refused, $label: logged with the HTTP status");
}
[$json, $raw, $state] = $run(['form_id' => 3, 'create' => [400, ['message' => str_repeat('<b>x</b> ', 300)]]]);
$reason = substr((string) ($json['message'] ?? ''), strpos((string) ($json['message'] ?? ''), 'Server: ') + 8);
$check(strpos($reason, '<') === false && strlen($reason) <= 215, 'webhook refused: the reason is plain text of at most 200 characters');
[$json, $raw, $state] = $run(['form_id' => 3]);
$check(($json['result'] ?? null) === true && strpos($json['message'], 'Successfully registered webhook') !== false, 'webhook accepted: unchanged success message');

// --- a refused invoice: logged with status and reason, the visitor still gets the generic text
[$json, $raw, $state] = $run(['run' => 'submit', 'invoice' => [403, ['message' => 'Merchant account cannot accept new payments: verification pending']]]);
$check(($json['error'] ?? null) === 'API connection is not established', 'invoice refused: the visitor gets the generic message');
$check(strpos($state['log'] ?? '', 'API invoice creation failed status=403 reason=Merchant account cannot accept new payments') !== false, 'invoice refused: status and reason are logged');

// --- the connection check script loads only on the Ninja Forms screens that show its result
foreach (['nf-settings' => true, 'ninja-forms' => true, '' => false, 'woocommerce' => false, 'nf-submissions' => false] as $page => $expected) {
    [$json] = $run(['run' => 'scripts', 'page' => $page]);
    $check(is_array($json) && in_array('coinsnapnf-connection-check', $json, true) === $expected, 'admin page "' . ($page === '' ? '(any other wp-admin page)' : $page) . '": connection check ' . ($expected ? 'runs' : 'does not run'));
}
