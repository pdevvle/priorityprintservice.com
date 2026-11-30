<?php
/**
 * pps-quickbooks.php — signature verification and payload handling, against
 * the shipped file.
 *
 * The signature check is the whole of the webhook's authentication: anything
 * that reaches the handler can mark an order paid. It is tested here against
 * the real function rather than a retyped copy, because a copy passes happily
 * while the deployed bytes say something else.
 *
 * Run: php tools-tests/quickbooks.php
 */
define('ABSPATH', '/tmp/');
$GLOBALS['opts'] = array();
$GLOBALS['tr']   = array();

class WP_Error { public $code; public $msg;
    public function __construct($c = '', $m = '') { $this->code = $c; $this->msg = $m; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->msg; } }
function is_wp_error($t) { return $t instanceof WP_Error; }

function add_action(...$a) {}
function add_submenu_page(...$a) {}
function get_option($k, $d = '') { return $GLOBALS['opts'][$k] ?? $d; }
function update_option($k, $v, $a = true) { $GLOBALS['opts'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['opts'][$k]); return true; }
function get_transient($k) { return $GLOBALS['tr'][$k] ?? false; }
function set_transient($k, $v, $t = 0) { $GLOBALS['tr'][$k] = $v; return true; }
function delete_transient($k) { unset($GLOBALS['tr'][$k]); return true; }
function sanitize_email($e) { return trim((string) $e); }
function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function add_query_arg($a, $u = '') { return $u; }
function rest_url($p = '') { return 'https://example.test/wp-json/' . $p; }
function admin_url($p = '') { return 'https://example.test/wp-admin/' . $p; }

require __DIR__ . '/../pps-quickbooks.php';

$pass = 0; $fail = 0;
function ok($label, $got, $want) {
    global $pass, $fail;
    if ($got === $want) { $pass++; return; }
    $fail++;
    printf("FAIL %s: got %s want %s\n", $label, var_export($got, true), var_export($want, true));
}

// ── Webhook signature ────────────────────────────────────────────────────
$GLOBALS['opts']['pps_qbo_webhook_token'] = 'verifier-secret';
$body = '{"eventNotifications":[{"realmId":"123"}]}';
$good = base64_encode(hash_hmac('sha256', $body, 'verifier-secret', true));

ok('valid signature accepted',   pps_qbo_webhook_signature_valid($body, $good), true);
ok('wrong signature refused',    pps_qbo_webhook_signature_valid($body, base64_encode('nope')), false);
ok('empty signature refused',    pps_qbo_webhook_signature_valid($body, ''), false);
ok('null signature refused',     pps_qbo_webhook_signature_valid($body, null), false);
// A single altered byte in the body must invalidate it -- this is the check
// that stops a replayed signature carrying different content.
ok('tampered body refused',      pps_qbo_webhook_signature_valid($body . ' ', $good), false);
// Hex rather than base64 is the classic wrong-encoding bug.
ok('hex digest refused',         pps_qbo_webhook_signature_valid($body, hash_hmac('sha256', $body, 'verifier-secret')), false);

// With no verifier configured NOTHING may authenticate -- otherwise an
// unconfigured install would accept any caller that sends an empty signature.
$GLOBALS['opts']['pps_qbo_webhook_token'] = '';
ok('no token: valid sig refused', pps_qbo_webhook_signature_valid($body, $good), false);
ok('no token: empty sig refused', pps_qbo_webhook_signature_valid($body, ''), false);
$GLOBALS['opts']['pps_qbo_webhook_token'] = 'verifier-secret';

// ── Display name ─────────────────────────────────────────────────────────
ok('name carries email', pps_qbo_display_name('Jane', 'Smith', 'jane@x.com'), 'Jane Smith (jane@x.com)');
ok('missing name falls back', pps_qbo_display_name('', '', 'a@b.com'), 'Customer (a@b.com)');
ok('name is capped at 100', strlen(pps_qbo_display_name(str_repeat('A', 200), 'B', 'c@d.com')), 100);
// Two people called Jane Smith must not collide.
$a = pps_qbo_display_name('Jane', 'Smith', 'jane1@x.com');
$b = pps_qbo_display_name('Jane', 'Smith', 'jane2@x.com');
ok('same name different email differs', $a === $b, false);

// ── Query escaping ───────────────────────────────────────────────────────
ok('apostrophe escaped', pps_qbo_q("O'Brien"), "O\\'Brien");
ok('plain untouched',    pps_qbo_q('Smith'),   'Smith');

// ── Readiness gate ───────────────────────────────────────────────────────
$GLOBALS['opts'] = array();   // nothing configured
ok('not ready when unconfigured', pps_qbo_can_take_payment(), false);
$GLOBALS['opts']['pps_qbo_refresh_token']    = 'r';
$GLOBALS['opts']['pps_qbo_realm_id']         = '123';
ok('connected but no item is not ready', pps_qbo_can_take_payment(), false);
$GLOBALS['opts']['pps_qbo_item_ref'] = '7';
// Connected with an item, but the operator has not confirmed Payments is on.
ok('unconfirmed payments is not ready', pps_qbo_can_take_payment(), false);
$GLOBALS['opts']['pps_qbo_payments_enabled'] = true;
ok('fully configured is ready', pps_qbo_can_take_payment(), true);

// ── Environment defaults to sandbox ──────────────────────────────────────
$GLOBALS['opts'] = array();
ok('defaults to sandbox', pps_qbo_is_production(), false);
ok('sandbox base url', pps_qbo_api_base(), PPS_QBO_API_SANDBOX);
$GLOBALS['opts']['pps_qbo_environment'] = 'production';
ok('production base url', pps_qbo_api_base(), PPS_QBO_API_PROD);

// ── Token storage always persists a rotated refresh token ────────────────
$GLOBALS['opts'] = array(); $GLOBALS['tr'] = array();
pps_qbo_store_tokens(array('access_token' => 'a1', 'refresh_token' => 'r1', 'expires_in' => 3600));
ok('refresh stored',  get_option('pps_qbo_refresh_token'), 'r1');
pps_qbo_store_tokens(array('access_token' => 'a2', 'refresh_token' => 'r2', 'expires_in' => 3600));
// The rotation case: Intuit reissues, and the NEW one must win.
ok('rotated refresh replaces old', get_option('pps_qbo_refresh_token'), 'r2');

// --- duplicate-name detection
// This is the hinge of the production customer bug: QuickBooks refuses a name
// that a Customer query cannot see, and the refusal is the proof it exists.
// Misreading it as a generic failure is what put "could not find or create"
// on a real order while the record sat in the books.
ok('duplicate detected', pps_qbo_is_duplicate_name(
    new WP_Error('qbo_http_400', 'Duplicate Name Exists Error — The name supplied already exists. : null')), true);
ok('duplicate is case-insensitive', pps_qbo_is_duplicate_name(
    new WP_Error('qbo_http_400', 'duplicate name exists error')), true);
// Everything else must NOT be swallowed into the recovery path.
ok('other 400 is not duplicate', pps_qbo_is_duplicate_name(
    new WP_Error('qbo_http_400', 'Invalid Reference Id')), false);
ok('401 is not duplicate', pps_qbo_is_duplicate_name(
    new WP_Error('qbo_http_401', 'AuthenticationFailed')), false);
ok('success is not duplicate', pps_qbo_is_duplicate_name(array('Customer' => array('Id' => '7'))), false);
ok('null is not duplicate', pps_qbo_is_duplicate_name(null), false);

// --- the payment link, whatever QuickBooks calls it
// The bug this pins: the request parameter is include=invoiceLink, the response
// field is InvoiceLink. Reading only the lower-case form discarded the link on
// every invoice ever raised, and the error blamed the company's payment setup.
$L = 'https://connect.intuit.com/pay/abc123';
ok('reads InvoiceLink',   pps_qbo_pick_link(array('InvoiceLink' => $L)), $L);
ok('reads invoiceLink',   pps_qbo_pick_link(array('invoiceLink' => $L)), $L);
ok('reads INVOICELINK',   pps_qbo_pick_link(array('INVOICELINK' => $L)), $L);
// Found among the other fields a real invoice carries, not alone.
ok('found among siblings', pps_qbo_pick_link(array(
    'AllowOnlineCreditCardPayment' => true, 'InvoiceLink' => $L, 'Balance' => 1.0)), $L);
// And absence must still be absence -- the empty case is what the error path reports.
ok('missing is empty',    pps_qbo_pick_link(array('Balance' => 1.0)), '');
ok('empty string is empty', pps_qbo_pick_link(array('InvoiceLink' => '')), '');
ok('non-string ignored',  pps_qbo_pick_link(array('InvoiceLink' => true)), '');
ok('no fields is empty',  pps_qbo_pick_link(array()), '');

// --- Qty x UnitPrice must equal Amount, or QuickBooks refuses the invoice
// The bug this pins: UnitPrice was round($amount / $qty, 2), so any amount that
// does not divide into the quantity as whole cents made QuickBooks compute a
// different total and answer 400. The customer saw "We could not start the
// payment for this order" and the order sat unpayable. Orders 87941 ($444.77,
// 4 Nov) and 88089 ($67.00 for 1000, 30 Nov) both died this way.

// THE INVARIANT, stated once: whatever comes back must multiply to the amount.
function qu_ok($amount, $qty) {
    $r = pps_qbo_line_qty_unit($amount, $qty);
    return round($r['unit'] * $r['qty'], 2) === round((float) $amount, 2);
}

// The two real failures.
ok('88089: 67.00 over 1000',   qu_ok(67.00, 1000), true);
ok('  falls back to qty 1',    pps_qbo_line_qty_unit(67.00, 1000), array('qty' => 1, 'unit' => 67.00));
ok('87941: 444.77 over 3',     qu_ok(444.77, 3), true);
ok('  also falls back',        pps_qbo_line_qty_unit(444.77, 3)['qty'], 1);

// An exact division keeps its quantity — the invoice stays informative where
// that costs nothing.
ok('250.00 over 250 is 1.00',  pps_qbo_line_qty_unit(250.00, 250), array('qty' => 250, 'unit' => 1.00));
ok('70.00 over 1000 is 0.07',  pps_qbo_line_qty_unit(70.00, 1000), array('qty' => 1000, 'unit' => 0.07));
ok('180.00 over 500',          pps_qbo_line_qty_unit(180.00, 500), array('qty' => 500, 'unit' => 0.36));
ok('  and multiplies back',    qu_ok(180.00, 500), true);

// Quantity of one, or none, is already the fallback shape.
ok('qty 1 untouched',          pps_qbo_line_qty_unit(99.99, 1), array('qty' => 1, 'unit' => 99.99));
ok('qty 0 becomes 1',          pps_qbo_line_qty_unit(99.99, 0), array('qty' => 1, 'unit' => 99.99));
ok('negative qty becomes 1',   pps_qbo_line_qty_unit(99.99, -5), array('qty' => 1, 'unit' => 99.99));

// A quantity larger than the amount in cents can never divide exactly.
ok('1.00 over 1000',           pps_qbo_line_qty_unit(1.00, 1000)['qty'], 1);

// The invariant across a wide sweep, including the thirds and sevenths that
// float arithmetic gets wrong.
$bad = array();
// 0.29 and 1.15 are here deliberately: in binary floating point 0.29 * 100 is
// 28.999... and 1.15 * 100 is 114.999..., so TRUNCATING to cents gives 28 and
// 114. Both of those then divide evenly by 2, so a truncating implementation
// takes the "exact" branch and emits a unit price that multiplies back to
// 0.28 and 1.14 — the very mismatch this whole function exists to prevent.
// The first version of this sweep used only round numbers and let that
// mutation through.
foreach (array(0.01, 0.29, 1.00, 1.15, 2.29, 4.58, 67.00, 99.99, 100.00, 148.26, 250.00, 444.77, 695.02, 1586.08, 9999.99) as $a) {
    foreach (array(1, 2, 3, 4, 6, 7, 9, 11, 50, 100, 250, 500, 1000, 2500) as $q) {
        if (!qu_ok($a, $q)) $bad[] = "$a/$q";
    }
}
ok('every combination multiplies back', $bad, array());

// The two that pin round() specifically, named so the reason survives.
ok('0.29 over 2 is exact',     qu_ok(0.29, 2), true);
ok('1.15 over 2 is exact',     qu_ok(1.15, 2), true);
ok('0.29 over 2 falls back',   pps_qbo_line_qty_unit(0.29, 2), array('qty' => 1, 'unit' => 0.29));

// And the unit price is always whole cents, because UnitPrice is money.
$notcents = array();
foreach (array(67.00, 250.00, 180.00, 444.77, 1586.08) as $a) {
    foreach (array(1, 3, 250, 500, 1000) as $q) {
        $r = pps_qbo_line_qty_unit($a, $q);
        if (round($r['unit'] * 100) != $r['unit'] * 100) $notcents[] = "$a/$q";
    }
}
ok('unit price is whole cents', $notcents, array());

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
