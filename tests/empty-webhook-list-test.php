<?php
if (PHP_SAPI !== 'cli') { exit; }
// Standalone test: a store without webhooks. The real Coinsnap API answers GET /stores/{id}/webhooks with
// 400 {"message":"No webhooks found."}; that is an empty list, so the form's webhook must be registered.
// Every other failure of that call stays an error. Minimal WordPress / Ninja Forms stubs and a fake HTTP API.
// Run: php tests/empty-webhook-list-test.php
define('ABSPATH', '/');
$GLOBALS['t_settings'] = ['coinsnap_provider' => 'coinsnap', 'coinsnap_store_id' => 'store1', 'coinsnap_api_key' => 'key'];
$GLOBALS['t_options'] = [];
$GLOBALS['t_webhooks'] = [];
$GLOBALS['t_list'] = null;
$GLOBALS['t_posts'] = 0;
function add_action(...$a) {}
function add_filter(...$a) {}
function is_admin() { return false; }
function plugin_dir_path($f) { return dirname($f) . '/'; }
function plugin_dir_url($f) { return 'https://shop.test/'; }
function __($s, $d = null) { return $s; }
function esc_html($s) { return $s; }
function esc_url($s) { return $s; }
function get_site_url() { return 'https://shop.test'; }
function get_option($k, $d = false) { return $GLOBALS['t_options'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['t_options'][$k] = $v; return true; }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function is_wp_error($v) { return false; }
function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
class T_Headers { public function getAll() { return []; } }
function wp_remote_retrieve_headers($r) { return new T_Headers(); }
// The webhook calls as the real backend answers them; $GLOBALS['t_list'] overrides the answer to the list call.
function wp_remote_request($url, $args) {
    $json = function ($v, $code = 200) { return ['response' => ['code' => $code], 'body' => json_encode($v)]; };
    if ($args['method'] === 'GET' && substr($url, -9) === '/webhooks') {
        if ($GLOBALS['t_list'] !== null) { return $json($GLOBALS['t_list'][1], $GLOBALS['t_list'][0]); }
        return $GLOBALS['t_webhooks'] ? $json(array_values($GLOBALS['t_webhooks'])) : $json(['message' => 'No webhooks found.'], 400);
    }
    if ($args['method'] === 'GET' && preg_match('#/webhooks/(\w+)$#', $url, $m)) {
        return isset($GLOBALS['t_webhooks'][$m[1]]) ? $json($GLOBALS['t_webhooks'][$m[1]]) : $json(['message' => "Webhook doesn't exist"], 400);
    }
    if ($args['method'] === 'POST' && substr($url, -9) === '/webhooks') {
        $GLOBALS['t_posts']++;
        $body = json_decode($args['body'], true);
        $GLOBALS['t_webhooks']['7'] = ['id' => '7', 'enabled' => 1, 'url' => $body['url'], 'events' => ['New']];
        return $json(['id' => '7', 'secret' => $body['secret'], 'url' => $body['url'], 'events' => ['New']]);
    }
    return ['response' => ['code' => 404], 'body' => '{}'];
}
class NF_Abstracts_PaymentGateway { public function __construct() {} }
class T_NF { public function get_setting($k, $d = null) { return $GLOBALS['t_settings'][$k] ?? $d; } public function get_settings() { return (array) ($GLOBALS['t_settings'] ?? array()); } }
function Ninja_Forms() { return new T_NF(); }
require dirname(__DIR__) . '/coinsnap-for-ninja-forms.php';
require dirname(__DIR__) . '/includes/PaymentGateway.php';

$fail = 0;
$check = function ($ok, $label) use (&$fail) { echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; if (!$ok) { $fail++; } };
$list = function () {
    try {
        return (new \Coinsnap\Client\Webhook('https://app.coinsnap.io', 'key'))->getWebhooks('store1');
    } catch (\Throwable $e) {
        return get_class($e) . ' ' . $e->getCode();
    }
};
$gateway = new CoinsnapNF_PaymentGateway();
$option = 'ninja_forms_settings_coinsnap_webhook_3';

// --- a store without webhooks
$check($list() === [], 'store without webhooks (400 "No webhooks found."): empty list');
$check($gateway->ensureWebhook(3) === 'created', 'store without webhooks: the form\'s webhook is created');
$stored = $GLOBALS['t_options'][$option] ?? [];
$check(($stored['id'] ?? null) === '7' && strlen((string) ($stored['secret'] ?? '')) === 64 && ($stored['store_id'] ?? null) === 'store1', 'the webhook ID and secret are stored for this store');
$check($gateway->ensureWebhook(3) === 'exists' && $GLOBALS['t_posts'] === 1, 'the next check finds it and creates nothing');

// --- the stored webhook was deleted on the server and the store has none again
$GLOBALS['t_webhooks'] = [];
$check($gateway->ensureWebhook(3) === 'created' && $GLOBALS['t_posts'] === 2, 'stored webhook deleted on the server: created again');

// --- real failures of the list call are still errors and change nothing
$GLOBALS['t_webhooks'] = [];
$before = $GLOBALS['t_options'][$option];
foreach ([[401, ['message' => 'Unauthorized']], [429, ['message' => 'Too many requests']], [500, ['error' => 'x']], [400, ['message' => 'Store ID is required.']], [404, []]] as $case) {
    $GLOBALS['t_list'] = $case;
    $result = $list();
    $check(is_string($result) && substr($result, -3) === (string) $case[0], 'list answers ' . $case[0] . ' ' . json_encode($case[1]) . ': still an exception');
    $check($gateway->ensureWebhook(3) === 'error' && $GLOBALS['t_posts'] === 2 && $GLOBALS['t_options'][$option] === $before, 'list answers ' . $case[0] . ': ensureWebhook() reports an error, creates nothing, keeps the secret');
}

exit($fail ? 1 : 0);
