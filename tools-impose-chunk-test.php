<?php
/**
 * Gate for the imposition tool's chunked upload (pps-imposition.php, tool 1.70).
 *
 *   node tools-impose-chunk-mock.mjs &        # prints "MOCK <port>"
 *   PPS_MOCK=http://127.0.0.1:<port> php tools-impose-chunk-test.php
 *
 * WordPress is stubbed just far enough to load pps-imposition.php and drive
 * pps_impose_chunk_begin() / pps_impose_chunk_put() against the mock Drive
 * session, with real HTTP (curl) in between — including the 308 a resumable
 * session answers with, which an HTTP layer that follows redirects mishandles.
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
$MOCK = getenv( 'PPS_MOCK' ); if ( ! $MOCK ) { fwrite( STDERR, "set PPS_MOCK\n" ); exit( 2 ); }
$GLOBALS['t'] = array(); $GLOBALS['notes'] = array(); $GLOBALS['fault'] = ''; $GLOBALS['max_upload'] = 64 * 1048576;

class WP_Error { public $m, $d, $c; function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; $this->d = $d; }
    function get_error_message() { return $this->m; } function get_error_data() { return $this->d; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function add_action() {} function add_filter() {} function add_submenu_page() {}
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['t'][ $k ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['t'][ $k ] ?? false; }
function delete_transient( $k ) { unset( $GLOBALS['t'][ $k ] ); return true; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function size_format( $b ) { return round( $b / 1048576, 1 ) . ' MB'; }
function wp_max_upload_size() { return $GLOBALS['max_upload']; }
function pps_gdrive_get_access_token() { return 'test-token'; }
function wc_get_order( $id ) { return new FakeOrder( $id ); }
class FakeOrder { public $id; function __construct( $id ) { $this->id = $id; } function get_id() { return $this->id; }
    function get_meta( $k ) { return 'FOLDER123'; } function add_order_note( $n ) { $GLOBALS['notes'][] = $n; } }
/** Real HTTP, no redirect following when redirection is 0 — as WP_Http behaves. */
function pps_test_http( $method, $url, $args ) {
    $ch = curl_init( $url ); $hdr = array();
    foreach ( ( $args['headers'] ?? array() ) as $k => $v ) { if ( strtolower( $k ) !== 'content-length' ) $hdr[] = $k . ': ' . $v; }
    $hdr[] = 'Expect:';
    curl_setopt_array( $ch, array( CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => (int) ( $args['timeout'] ?? 30 ), CURLOPT_POSTFIELDS => (string) ( $args['body'] ?? '' ),
        CURLOPT_FOLLOWLOCATION => ! empty( $args['redirection'] ) ) );
    $raw = curl_exec( $ch ); if ( $raw === false ) { $e = curl_error( $ch ); curl_close( $ch ); return new WP_Error( 'http', $e ); }
    $code = curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); $hs = curl_getinfo( $ch, CURLINFO_HEADER_SIZE ); curl_close( $ch );
    $headers = array(); foreach ( explode( "\r\n", substr( $raw, 0, $hs ) ) as $line ) { if ( strpos( $line, ':' ) ) { list( $k, $v ) = explode( ':', $line, 2 ); $headers[ strtolower( trim( $k ) ) ] = trim( $v ); } }
    return array( 'code' => $code, 'headers' => $headers, 'body' => substr( $raw, $hs ) );
}
function wp_remote_post( $url, $args ) {
    global $MOCK;   // the one hard-coded Google URL is pointed at the mock; nothing else is rewritten
    $url = str_replace( 'https://www.googleapis.com', $MOCK, $url ) . ( $GLOBALS['fault'] ? '&fault=' . rawurlencode( $GLOBALS['fault'] ) : '' );
    return pps_test_http( 'POST', $url, $args + array( 'redirection' => 5 ) );
}
function wp_remote_request( $url, $args ) { return pps_test_http( $args['method'] ?? 'GET', $url, $args ); }
function wp_remote_retrieve_header( $r, $h ) { return is_wp_error( $r ) ? '' : ( $r['headers'][ strtolower( $h ) ] ?? '' ); }
function wp_remote_retrieve_response_code( $r ) { return is_wp_error( $r ) ? '' : $r['code']; }
function wp_remote_retrieve_body( $r ) { return is_wp_error( $r ) ? '' : $r['body']; }

require __DIR__ . '/pps-imposition.php';

$pass = 0; $fail = 0;
function ok( $c, $m, $d = '' ) { global $pass, $fail; if ( $c ) { $pass++; echo "PASS $m\n"; } else { $fail++; echo "FAIL $m  $d\n"; } }
function remote( $fid ) { global $MOCK; return json_decode( file_get_contents( $MOCK . '/file/' . $fid ), true ); }
/** Drive the two functions as the tool does: follow `next`, retry on a retryable error. */
function send_all( $bytes, $filename, $owner = 'user:1', $order_id = 77 ) {
    $b = pps_impose_chunk_begin( wc_get_order( $order_id ), 'FOLDER123', $filename, strlen( $bytes ), $owner );
    if ( is_wp_error( $b ) ) return $b;
    $off = 0; $tries = 0; $calls = 0; $errors = array();
    while ( $off < strlen( $bytes ) && $calls++ < 400 ) {
        $r = pps_impose_chunk_put( $b['upload_id'], $off, substr( $bytes, $off, $b['chunk'] ), $owner, $order_id );
        if ( is_wp_error( $r ) ) {
            $d = $r->get_error_data(); $errors[] = $r->get_error_message();
            if ( is_array( $d ) && ! empty( $d['fatal'] ) ) return $r;
            if ( is_array( $d ) && isset( $d['next'] ) ) $off = $d['next'];
            if ( ++$tries > 6 ) return $r;
            continue;
        }
        $tries = 0;
        if ( ! empty( $r['done'] ) ) return $r + array( 'calls' => $calls, 'errors' => $errors, 'chunk' => $b['chunk'] );
        $off = $r['next'];
    }
    return new WP_Error( 'loop', 'did not finish' );
}
$pdf = '%PDF-1.7' . random_bytes( 20 * 1048576 + 12345 );     // 20 MB + an odd tail: three pieces at 8 MB

// 1. the plain run
$r = send_all( $pdf, 'IMPOSED_Order-77_job_VDP663.pdf' );
ok( ! is_wp_error( $r ) && ! empty( $r['file_id'] ), 'a 20 MB file goes up in pieces', is_wp_error( $r ) ? $r->get_error_message() : '' );
$f = is_wp_error( $r ) ? array() : remote( $r['file_id'] );
ok( ( $f['sha256'] ?? '' ) === hash( 'sha256', $pdf ) && ( $f['size'] ?? 0 ) === strlen( $pdf ), 'Drive holds the same bytes (SHA-256 and size)', json_encode( $f ) );
ok( ( $f['name'] ?? '' ) === 'IMPOSED_Order-77_job_VDP663.pdf' && ( $f['parents'][0] ?? '' ) === 'FOLDER123', 'under the right name, in the order folder' );
ok( ! is_wp_error( $r ) && $r['calls'] === 3 && $r['chunk'] === 8 * 1048576, 'in three 8 MB pieces', is_wp_error( $r ) ? '' : $r['calls'] . ' calls' );
ok( count( $GLOBALS['notes'] ) === 1 && strpos( $GLOBALS['notes'][0], 'Imposed press-ready PDF filed to Drive: IMPOSED_Order-77_job_VDP663.pdf' ) === 0, 'one order note, the usual wording', implode( ' | ', $GLOBALS['notes'] ) );
ok( count( array_filter( array_keys( $GLOBALS['t'] ), function( $k ) { return strpos( $k, 'pps_impose_up_' ) === 0; } ) ) === 0, 'the session is forgotten afterwards' );

// 2. a piece Drive never stored (503 before storing) is sent again
$GLOBALS['fault'] = 'drop@2'; $r = send_all( $pdf, 'IMPOSED_drop.pdf' ); $GLOBALS['fault'] = '';
$f = is_wp_error( $r ) ? array() : remote( $r['file_id'] );
ok( ( $f['sha256'] ?? '' ) === hash( 'sha256', $pdf ), 'a dropped piece is re-sent and the file is whole', is_wp_error( $r ) ? $r->get_error_message() : '' );
ok( ! is_wp_error( $r ) && count( $r['errors'] ) === 1 && strpos( $r['errors'][0], 'retrying from byte 8388608' ) !== false, 'the retry starts where Drive stands', is_wp_error( $r ) ? '' : implode( '|', $r['errors'] ) );

// 3. the ambiguous failure: Drive stored the piece, the answer was lost
$GLOBALS['fault'] = 'keep@2'; $r = send_all( $pdf, 'IMPOSED_keep.pdf' ); $GLOBALS['fault'] = '';
$f = is_wp_error( $r ) ? array() : remote( $r['file_id'] );
ok( ( $f['sha256'] ?? '' ) === hash( 'sha256', $pdf ) && ( $f['size'] ?? 0 ) === strlen( $pdf ), 'a piece stored but unacknowledged is NOT sent twice (hash matches)', json_encode( $f ) );
ok( ! is_wp_error( $r ) && strpos( $r['errors'][0] ?? '', 'retrying from byte 16777216' ) !== false, 'the tool is told the offset Drive really reached', is_wp_error( $r ) ? '' : implode( '|', $r['errors'] ) );

// 4. the LAST piece stored, answer lost: the probe finds the finished file
$GLOBALS['fault'] = 'keep@3'; $n0 = count( $GLOBALS['notes'] ); $r = send_all( $pdf, 'IMPOSED_last.pdf' ); $GLOBALS['fault'] = '';
ok( ! is_wp_error( $r ) && ! empty( $r['file_id'] ) && remote( $r['file_id'] )['sha256'] === hash( 'sha256', $pdf ), 'a lost answer to the final piece still ends in a filed file', is_wp_error( $r ) ? $r->get_error_message() : '' );
ok( count( $GLOBALS['notes'] ) === $n0 + 1, 'and exactly one order note' );

// 5. out of step: the server says where to resume, nothing is written
$b = pps_impose_chunk_begin( wc_get_order( 77 ), 'FOLDER123', 'IMPOSED_step.pdf', strlen( $pdf ), 'user:1' );
$r = pps_impose_chunk_put( $b['upload_id'], 8388608, substr( $pdf, 8388608, 8388608 ), 'user:1', 77 );
ok( is_wp_error( $r ) && ( $r->get_error_data()['next'] ?? -1 ) === 0, 'a piece out of order is refused with the offset to resume from' );
// 6. another session cannot write into it
$r = pps_impose_chunk_put( $b['upload_id'], 0, substr( $pdf, 0, 8388608 ), 'user:2', 77 );
ok( is_wp_error( $r ) && ! empty( $r->get_error_data()['fatal'] ), 'another user cannot continue the upload' );
$r = pps_impose_chunk_put( $b['upload_id'], 0, substr( $pdf, 0, 8388608 ), 'user:1', 78 );
ok( is_wp_error( $r ) && ! empty( $r->get_error_data()['fatal'] ), 'nor can a call naming another order' );
// 7. a middle piece that is not a 256 KiB multiple
$r = pps_impose_chunk_put( $b['upload_id'], 0, substr( $pdf, 0, 1000000 ), 'user:1', 77 );
ok( is_wp_error( $r ) && strpos( $r->get_error_message(), '256 KiB' ) !== false, 'a ragged middle piece is refused before it reaches Drive' );
// 8. not a PDF
$b2 = pps_impose_chunk_begin( wc_get_order( 77 ), 'FOLDER123', 'IMPOSED_notpdf.pdf', 300000, 'user:1' );
$r = pps_impose_chunk_put( $b2['upload_id'], 0, str_repeat( 'x', 300000 ), 'user:1', 77 );
ok( is_wp_error( $r ) && $r->get_error_message() === 'Upload is not a PDF' && get_transient( 'pps_impose_up_' . $b2['upload_id'] ) === false, 'a file that is not a PDF is refused and its session dropped' );
// 9. begin refusals
ok( is_wp_error( pps_impose_chunk_begin( wc_get_order( 77 ), 'FOLDER123', 'evil.php', 1000, 'user:1' ) ), 'only IMPOSED_/CLEAN_/RETOUCHED_ *.pdf names' );
$r = pps_impose_chunk_begin( wc_get_order( 77 ), 'FOLDER123', 'IMPOSED_big.pdf', PPS_IMPOSE_MAX_BYTES + 1, 'user:1' );
ok( is_wp_error( $r ) && strpos( $r->get_error_message(), 'over the' ) !== false, 'past 2 GB is refused with the limit named', is_wp_error( $r ) ? $r->get_error_message() : '' );
ok( is_wp_error( pps_impose_chunk_put( str_repeat( 'a', 32 ), 0, '%PDF', 'user:1', 77 ) ), 'an unknown upload id is refused' );
// 10. a host whose PHP limit is 2 MB: smaller pieces, same result
$GLOBALS['max_upload'] = 2 * 1048576;
ok( pps_impose_chunk_size() === 6 * 262144, 'a 2 MB PHP limit gives 1.5 MB pieces', (string) pps_impose_chunk_size() );
$small = '%PDF-1.4' . random_bytes( 5 * 1048576 + 7 );
$r = send_all( $small, 'CLEAN_small-limit.pdf' );
ok( ! is_wp_error( $r ) && remote( $r['file_id'] )['sha256'] === hash( 'sha256', $small ) && $r['calls'] === 4, 'and the file still arrives whole (4 pieces)', is_wp_error( $r ) ? $r->get_error_message() : $r['calls'] . ' calls' );
ok( strpos( end( $GLOBALS['notes'] ), 'Sanitized (CLEAN) copy filed to Drive: CLEAN_small-limit.pdf' ) === 0, 'CLEAN_ gets the CLEAN note' );
$GLOBALS['max_upload'] = 64 * 1048576;
// 11. a 500 MB-class declaration is accepted at begin (the size the owner named)
$r = pps_impose_chunk_begin( wc_get_order( 77 ), 'FOLDER123', 'IMPOSED_500.pdf', 500 * 1048576, 'user:1' );
ok( ! is_wp_error( $r ) && $r['size'] === 500 * 1048576, 'a 500 MB file is accepted' );

echo "\n$pass pass, $fail fail\n"; exit( $fail ? 1 : 0 );
