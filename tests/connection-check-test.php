<?php
if (PHP_SAPI !== 'cli') { exit; }
// Standalone test of the admin connection check (the AJAX handler behind the status line) and of what a
// visitor sees when a payment can't start, with minimal WordPress / Ninja Forms stubs and a fake HTTP API.
// The handler ends with exit(), so every case runs in a child process: php tests/connection-check-test.php
define('ABSPATH', '/');
define('COINSNAP_CURRENCIES', ['EUR', 'USD', 'SATS', 'BTC']);

if (($argv[1] ?? '') !== 'child') {
    $fail = 0;
    $check = function ($ok, $label) use (&$fail) { echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; if (!$ok) { $fail++; } };
    // Runs one case in a child process; returns [the answer or null, raw output, state after the run (log lines)].
    $run = function (array $case) {
        $out = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=' . (E_ALL & ~E_DEPRECATED) . ' ' . escapeshellarg(__FILE__) . ' child ' . escapeshellarg(json_encode($case)) . ' 2>&1', $out, $code);
        $raw = implode("\n", $out);
        $answer = json_decode($out[0] ?? '', true);
        $state = json_decode($out[count($out) - 1] ?? '', true);
        return [is_array($answer) ? $answer : null, $raw, is_array($state) ? $state : []];
    };
    require __DIR__ . '/connection-check-cases.php';
    exit($fail ? 1 : 0);
}

// ---------------------------------------------------------------- child: one case
$case = json_decode($argv[2], true) + ['provider' => 'coinsnap', 'rates' => 'up', 'store' => [200, ['storeId' => 'store1']], 'list' => null, 'create' => null, 'invoice' => null, 'run' => 'check', 'form_id' => 0, 'page' => ''];
$GLOBALS['t_case'] = $case;
$GLOBALS['t_settings'] = ['coinsnap_provider' => $case['provider'], 'coinsnap_store_id' => 'store1', 'coinsnap_api_key' => 'key', 'currency' => 'EUR',
    'btcpay_server_url' => 'https://btcpay.test', 'btcpay_store_id' => 'store1', 'btcpay_api_key' => 'key'];
$GLOBALS['t_options'] = [];
$GLOBALS['t_log'] = [];
$GLOBALS['t_scripts'] = [];
$_POST = ['_wpnonce' => 'good'] + ($case['form_id'] ? ['form_id' => (string) $case['form_id']] : []);
if ($case['page'] !== '') { $_GET['page'] = $case['page']; }

function add_action(...$a) {}
function add_filter(...$a) {}
function is_admin() { return true; }
function plugin_dir_path($f) { return dirname($f) . '/'; }
function plugin_dir_url($f) { return 'https://shop.test/'; }
function __($s, $d = null) { return $s; }
function esc_html__($s, $d = null) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_url($s) { return $s; }
function wp_unslash($s) { return $s; }
function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function absint($v) { return abs((int) $v); }
function current_user_can($c) { return true; }
function wp_verify_nonce($n, $a) { return $n === 'good'; }
function wp_create_nonce($a) { return 'good'; }
function admin_url($p = '') { return 'https://shop.test/wp-admin/' . $p; }
function get_site_url() { return 'https://shop.test'; }
function wp_get_referer() { return 'https://shop.test/pay/'; }
function add_query_arg($a, $u) { return $u; }
function determine_locale() { return 'en_US'; }
function get_bloginfo($k) { return '7.2'; }
function get_option($k, $d = false) { return $GLOBALS['t_options'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['t_options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['t_options'][$k]); return true; }
function get_transient($k) { return $GLOBALS['t_options']['_t_' . $k] ?? false; }
function set_transient($k, $v, $e = 0) { $GLOBALS['t_options']['_t_' . $k] = $v; return true; }
function delete_transient($k) { unset($GLOBALS['t_options']['_t_' . $k]); return true; }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function wp_send_json($v, $code = 200) { echo json_encode($v); exit; }
function wp_register_style(...$a) {}
function wp_enqueue_style(...$a) {}
function wp_enqueue_script($handle, ...$a) { $GLOBALS['t_scripts'][] = $handle; }
function wp_localize_script(...$a) {}
function error_log_stub($m) { $GLOBALS['t_log'][] = $m; }
class T_WP_Error { public function get_error_message() { return 'cURL error 28: Operation timed out'; } public function get_error_code() { return 'http_request_failed'; } }
function is_wp_error($v) { return $v instanceof T_WP_Error; }
class T_Headers { public function getAll() { return []; } }
function wp_remote_retrieve_headers($r) { return new T_Headers(); }
function wp_remote_request($url, $args) {
    $c = $GLOBALS['t_case'];
    $json = function ($v, $code = 200) { return ['response' => ['code' => $code], 'body' => json_encode($v)]; };
    $answer = function ($spec) use ($json) { return $spec === 'timeout' ? new T_WP_Error() : $json($spec[1], $spec[0]); };
    if (strpos($url, 'coingecko') !== false) {
        if ($c['rates'] === 'timeout') { return new T_WP_Error(); }
        if ($c['rates'] === 'limited') { return $json(['status' => ['error_code' => 429]], 429); }
        return $json(['rates' => ['btc' => ['value' => 1], 'eur' => ['value' => 80000], 'usd' => ['value' => 90000]]]);
    }
    if (substr($url, -16) === '/payment-methods') { return $json([['paymentMethodId' => 'BTC-LN', 'enabled' => true]]); }
    if (strpos($url, '/rates?') !== false) { return $json([['currencyPair' => 'BTC_EUR', 'rate' => '80000']]); }
    if ($args['method'] === 'GET' && substr($url, -7) === '/store1') { return $answer($c['store']); }
    if ($args['method'] === 'GET' && substr($url, -9) === '/webhooks') { return $answer($c['list'] ?? [400, ['message' => 'No webhooks found.']]); }
    if ($args['method'] === 'POST' && substr($url, -9) === '/webhooks') {
        $body = json_decode($args['body'], true);
        return $answer($c['create'] ?? [200, ['id' => '7', 'secret' => $body['secret'] ?? 's', 'url' => $body['url']]]);
    }
    if ($args['method'] === 'POST' && substr($url, -9) === '/invoices') { return $answer($c['invoice'] ?? [200, ['id' => 'inv1', 'checkoutLink' => 'https://pay.test/i']]); }
    return ['response' => ['code' => 404], 'body' => '{}'];
}
// sleep() between the retries of a rate-limited rates call: no waiting in the test.
eval('namespace Coinsnap\Client; function sleep($s) { return 0; }');
class NF_Abstracts_PaymentGateway { public function __construct() {} }
class T_Setting { private $s; public function __construct(array $s) { $this->s = $s; } public function get_id() { return $this->s['id'] ?? 0; } public function get_setting($k) { return $this->s[$k] ?? null; } }
class T_Sub { public function get_seq_num() { return 1; } public function get_extra_value($k) { return null; } public function update_extra_value($k, $v) {} public function save() {} }
class T_Form {
    public function get_action($id) { return new T_Setting(['id' => $id, 'payment_total' => '10.00']); }
    public function get_fields() { return []; }
    public function sub($id = null) { return $this; }
    public function get() { return new T_Sub(); }
}
class T_NF { public function get_setting($k, $d = null) { return $GLOBALS['t_settings'][$k] ?? $d; } public function get_settings() { return (array) ($GLOBALS['t_settings'] ?? array()); } public function form($id = null) { return new T_Form(); } }
function Ninja_Forms() { return new T_NF(); }
spl_autoload_register(function ($c) { if ($c === 'CoinsnapNF_Metadata') { require dirname(__DIR__) . '/includes/Metadata.php'; } if ($c === 'CoinsnapNF_Security') { require dirname(__DIR__) . '/includes/Security.php'; } });
// The plugin's log lines go to a file and are handed back as the last output line.
$GLOBALS['t_logfile'] = tempnam(sys_get_temp_dir(), 'nflog');
ini_set('error_log', $GLOBALS['t_logfile']);
register_shutdown_function(function () {
    $log = (string) file_get_contents($GLOBALS['t_logfile']);
    unlink($GLOBALS['t_logfile']);
    echo "\n" . json_encode(['log' => $log, 'options' => array_keys($GLOBALS['t_options'])]);
});
require dirname(__DIR__) . '/coinsnap-for-ninja-forms.php';
require dirname(__DIR__) . '/includes/PaymentGateway.php';

$gateway = new CoinsnapNF_PaymentGateway();
if ($case['run'] === 'scripts') {
    $gateway->enqueueAdminScripts();
    echo json_encode($GLOBALS['t_scripts']);
    exit;
}
if ($case['run'] === 'submit') {
    $data = ['form_id' => 3, 'settings' => ['title' => 'Pay', 'currency' => 'EUR'], 'fields' => [], 'fields_by_key' => [], 'actions' => ['save' => ['sub_id' => 42]]];
    $out = $gateway->process(['id' => 7, 'payment_total' => '10.00'], 3, $data);
    echo json_encode(['error' => $out['errors']['form']['coinsnap'] ?? null, 'redirect' => $out['actions']['redirect'] ?? null]);
    exit;
}
$gateway->coinsnapConnectionHandler();
