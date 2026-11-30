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
