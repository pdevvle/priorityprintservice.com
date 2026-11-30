<?php
/**
 * PPS Imposition — wp-admin host for the browser imposition tool.
 *
 * Serves imposition-tool.html inside an admin iframe and provides three
 * AJAX endpoints that bridge it to WooCommerce + the existing Google Drive
 * connection (pps-gdrive.php OAuth — no separate Drive login):
 *
 *   pps_impose_app        — stream the tool HTML with PPS_IMPOSE_CFG injected
 *   pps_impose_list       — open orders with Drive artwork + parsed spec
 *   pps_impose_download   — proxy an artwork file from Drive to the browser
 *   pps_impose_upload     — file the imposed PDF back into the order's folder
 *   pps_impose_set_status — move an order to another WooCommerce status
 *   pps_impose_set_hidden — park an order out of the queue without touching it
 *
 * Queue visibility: the queue is a WORK LIST, not an order report. It shows
 * orders that still need imposing, so completed orders drop off it by status
 * and anything else the operator is done with can be parked with Hide
 * (`_pps_impose_hidden` order meta). Neither is destructive and both are
 * reversible from the queue itself with "Show completed & hidden".
 *
 * The imposition engine itself runs entirely in the browser
 * (imposition-tool.html, pdf-lib) — no PDF processing happens in PHP.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'PPS_IMPOSE_NONCE', 'pps_impose' );

// ═══════════════════════════════════════════════════════════════
// ADMIN MENU — iframe host page
// ═══════════════════════════════════════════════════════════════

add_action( 'admin_menu', function() {
    add_submenu_page(
        'pps-calculators',
        'Imposition',
        'Imposition',
        'manage_options',
        'pps-imposition',
        'pps_imposition_admin_page'
    );
}, 20 );

function pps_imposition_admin_page() {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized' );
    $src = admin_url( 'admin-ajax.php?action=pps_impose_app&nonce=' . wp_create_nonce( PPS_IMPOSE_NONCE ) );
    echo '<div class="wrap" style="margin:0;padding:0">';
    echo '<iframe src="' . esc_url( $src ) . '" style="width:calc(100% + 20px);height:calc(100vh - 65px);border:0;margin-left:-20px;display:block" title="PPS Imposition Tool"></iframe>';
    echo '</div>';
}

// ═══════════════════════════════════════════════════════════════
// APP SHELL — stream the tool HTML with config injected
// ═══════════════════════════════════════════════════════════════

add_action( 'wp_ajax_pps_impose_app', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_die( 'Unauthorized' );
    }
    $file = PPS_CALC_DIR . 'imposition-tool.html';
    if ( ! file_exists( $file ) ) wp_die( 'imposition-tool.html not found in plugin directory' );
    $html = file_get_contents( $file );
    // sizePresets: the LIVE saddle preset table (same wp_options config the
    // calculator prices with) so tool and pricing can never drift; the tool
    // falls back to its embedded copy only when this is absent (standalone).
    $size_presets = null;
    if ( function_exists( 'pps_get_config' ) ) {
        $conf = pps_get_config();
        if ( ! empty( $conf['size_presets'] ) && is_array( $conf['size_presets'] ) ) {
            $size_presets = $conf['size_presets'];
        }
    }
    // Statuses come from WooCommerce itself (wc_get_order_statuses) so any
    // custom status the shop registers shows up without touching this file.
    $statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
    $cfg  = wp_json_encode( array(
        'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
        'nonce'         => wp_create_nonce( PPS_IMPOSE_NONCE ),
        'gdrive'        => function_exists( 'pps_gdrive_is_connected' ) ? pps_gdrive_is_connected() : false,
        'sizePresets'   => $size_presets,
        'orderStatuses' => $statuses,          // { 'wc-processing': 'Processing', … }
        'doneStatuses'  => pps_impose_done_statuses(),
        // The imposed PDF comes back through admin-ajax as an ordinary form
        // POST, so PHP's upload limits apply; tell the tool so it can refuse
        // with the real reason instead of the "Unauthorized" a truncated POST
        // produces (the nonce is lost with the rest of the body).
        'maxUpload'     => (int) wp_max_upload_size(),
        // 1.70: anything larger goes up in pieces (pps_impose_upload_begin / _chunk).
        'chunkUpload'   => true,
        'chunkBytes'    => pps_impose_chunk_size(),
        'maxBytes'      => PPS_IMPOSE_MAX_BYTES,
    ), JSON_HEX_TAG );
    $inject = '<script>window.PPS_IMPOSE_CFG = ' . $cfg . ';</script>';
    $html   = str_replace( '</head>', $inject . "\n</head>", $html );
    // Serve the runtime libraries from the plugin, not from public CDNs. The
    // tool is prepress infrastructure: if unpkg or cdnjs is slow, blocked by
    // an office firewall, or simply down, the queue must still open. The
    // standalone (GitHub Pages) copy keeps the CDN tags; only this wp-admin
    // stream is rewritten, and only for a vendored file that is present and
    // the right size. pps_impose_vendor_provision() fills the directory.
    $vendor_dir = PPS_CALC_DIR . 'imposition-vendor/';
    $vendor_url = PPS_CALC_URL . 'imposition-vendor/';
    pps_impose_vendor_provision( $vendor_dir );
    foreach ( pps_impose_vendor_map() as $cdn => $lib ) {
        $path = $vendor_dir . $lib['file'];
        if ( file_exists( $path ) && filesize( $path ) === $lib['bytes'] ) {
            $html = str_replace( $cdn, esc_url( $vendor_url . $lib['file'] . '?v=' . filemtime( $path ) ), $html );
        }
    }
    header( 'Content-Type: text/html; charset=utf-8' );
    header( 'X-Frame-Options: SAMEORIGIN' );
    echo $html;
    wp_die();
});

// ═══════════════════════════════════════════════════════════════
// VENDORED RUNTIME (react, react-dom, babel, pdf.js + worker, pdf-lib)
// ═══════════════════════════════════════════════════════════════
// The six libraries the tool loads are pinned by URL, byte size AND SHA-256.
// The reference copies live in the repo (imposition-vendor/ — the same bytes
// the headless regression harness runs against). The server copy is
// self-provisioned: the deploy tooling cannot create a sub-directory, so on
// the first load of the imposition page PHP makes the directory and fetches
// each file from its pinned CDN URL, keeping it only if the hash matches.
// A file that fails (network, hash) is not written and the page falls back
// to the CDN tag for that one file; a failed attempt is not retried for an
// hour so a blocked CDN cannot slow every page load.
//
// Changing a library version means: new file in imposition-vendor/ in the
// repo, new URL in imposition-tool.html, new hash/size here — same commit.
function pps_impose_vendor_map() {
    return array(
        'https://unpkg.com/react@18.3.1/umd/react.production.min.js' => array(
            'file' => 'react.production.min.js', 'bytes' => 10751,
            'sha256' => 'd949f1c3687aedadcedac85261865f29b17cd273997e7f6b2bfc53b2f9d4c4dd' ),
        'https://unpkg.com/react-dom@18.3.1/umd/react-dom.production.min.js' => array(
            'file' => 'react-dom.production.min.js', 'bytes' => 131835,
            'sha256' => '35f4f974f4b2bcd44da73963347f8952e341f83909e4498227d4e26b98f66f0d' ),
        'https://unpkg.com/@babel/standalone@7.26.9/babel.min.js' => array(
            'file' => 'babel.min.js', 'bytes' => 3015411,
            'sha256' => 'f94a254a8ff8019c28fcc560090860ea0918f30b5484a47eba1ef63c8dab1880' ),
        'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js' => array(
            'file' => 'pdf.min.js', 'bytes' => 320004,
            'sha256' => '5b5799e6f8c680663207ac5b42ee14eed2a406fa7af48f50c154f0c0b1566946' ),
        'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js' => array(
            'file' => 'pdf.worker.min.js', 'bytes' => 1087212,
            'sha256' => 'feabdf309770ed24bba31a5467836cdc8cf639c705af27d52b585b041bb8527b' ),
        'https://unpkg.com/pdf-lib@1.17.1/dist/pdf-lib.min.js' => array(
            'file' => 'pdf-lib.min.js', 'bytes' => 525099,
            'sha256' => '0f9a5cad07941f0826586c94e089d89b918c46e5c17cf2d5a3c6f666e3bc694f' ),
    );
}

function pps_impose_vendor_provision( $dir ) {
    $map     = pps_impose_vendor_map();
    $missing = array();
    foreach ( $map as $cdn => $lib ) {
        $path = $dir . $lib['file'];
        if ( ! file_exists( $path ) || filesize( $path ) !== $lib['bytes'] ) $missing[ $cdn ] = $lib;
    }
    if ( ! $missing ) return;
    if ( get_transient( 'pps_impose_vendor_backoff' ) ) return;
    if ( ! wp_mkdir_p( $dir ) ) { set_transient( 'pps_impose_vendor_backoff', 1, HOUR_IN_SECONDS ); return; }
    if ( ! file_exists( $dir . 'index.html' ) ) {
        @file_put_contents( $dir . 'index.html', "<!-- directory guard: the imposition tool's vendored runtime libraries live here; nothing to index. -->\n" );
    }
    $failed = 0;
    foreach ( $missing as $cdn => $lib ) {
        $r = wp_remote_get( $cdn, array( 'timeout' => 30, 'redirection' => 3 ) );
        if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) { $failed++; continue; }
        $body = wp_remote_retrieve_body( $r );
        if ( strlen( $body ) !== $lib['bytes'] || hash( 'sha256', $body ) !== $lib['sha256'] ) { $failed++; continue; }
        if ( false === @file_put_contents( $dir . $lib['file'], $body ) ) { $failed++; continue; }
    }
    if ( $failed ) set_transient( 'pps_impose_vendor_backoff', 1, HOUR_IN_SECONDS );
}

// ═══════════════════════════════════════════════════════════════
// DRIVE HELPERS (read side — upload reuses pps_gdrive_upload_file)
// ═══════════════════════════════════════════════════════════════

// ═══════════════════════════════════════════════════════════════
// QUEUE VISIBILITY
// ═══════════════════════════════════════════════════════════════

/**
 * Statuses that mean "this job is off the prepress work list".
 * Completed and the terminal states; filterable so the shop can add its own
 * (e.g. a custom wc-shipped) without editing the plugin.
 */
function pps_impose_done_statuses() {
    return apply_filters( 'pps_impose_done_statuses', array( 'completed', 'cancelled', 'refunded', 'failed', 'trash' ) );
}

/** Orders the operator has parked. Order meta, so it travels with the order. */
function pps_impose_is_hidden( $order ) {
    return $order->get_meta( '_pps_impose_hidden' ) === 'yes';
}

function pps_impose_drive_list( $folder_id, $bypass_cache = false ) {
    // The queue lists many orders in one request — cache each folder listing
    // briefly so repeat opens don't fan out a Drive API call per order.
    $cache_key = 'pps_impose_ls_' . md5( $folder_id );
    if ( ! $bypass_cache ) {
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) return $cached;
    }
    if ( ! function_exists( 'pps_gdrive_get_access_token' ) ) return null;
    $token = pps_gdrive_get_access_token();
    if ( ! $token ) return null;
    $url = 'https://www.googleapis.com/drive/v3/files?q=' . rawurlencode( "'" . $folder_id . "' in parents and trashed=false" )
         . '&fields=' . rawurlencode( 'files(id,name,mimeType,size)' ) . '&pageSize=100';
    $resp = wp_remote_get( $url, array(
        'headers' => array( 'Authorization' => 'Bearer ' . $token ),
        'timeout' => 15,
    ) );
    if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) return null;
    $body = json_decode( wp_remote_retrieve_body( $resp ), true );
    $files = isset( $body['files'] ) && is_array( $body['files'] ) ? $body['files'] : null;
    if ( is_array( $files ) ) set_transient( $cache_key, $files, 3 * MINUTE_IN_SECONDS );
    return $files;
}

/**
 * Single source for the imposed-output filename contract — keep in sync
 * with imposedFilename() in imposition-tool.html (which always emits
 * "IMPOSED_..."). Match liberally (space/hyphen, any case) so manually
 * renamed outputs are still recognized as ours.
 */
function pps_impose_is_output_name( $name ) {
    return (bool) preg_match( '/^IMPOSED[_\s-]/i', (string) $name );
}

/**
 * Per-ITEM imposed detection: outputs are named IMPOSED_Order-<oid>-i<item>_…
 * When $sole_item is true (the order has one PPS item), any IMPOSED_* file
 * counts — covers files produced before item tagging existed.
 */
function pps_impose_item_imposed( $files, $order_id, $item_id, $sole_item ) {
    if ( ! is_array( $files ) ) return false;
    foreach ( $files as $f ) {
        $name = $f['name'] ?? '';
        if ( ! pps_impose_is_output_name( $name ) ) continue;
        if ( $sole_item ) return true;
        if ( preg_match( '/^IMPOSED[_\s-]Order-' . preg_quote( (string) $order_id, '/' ) . '-i' . preg_quote( (string) $item_id, '/' ) . '[_\s-]/i', $name ) ) return true;
    }
    return false;
}

/**
 * Per-ITEM artwork: match the folder listing against the deliverable names
 * this item uploaded (_pps_artwork_files), preferring its *_print-ready.pdf.
 * Fallbacks: the item's raw Drive file id (_pps_gdrive_file_id), then the
 * order-level pick — but ONLY when the order has a single PPS item, so a
 * multi-item order can never impose the wrong item's art.
 */
function pps_impose_item_artwork( $files, $item, $sole_item ) {
    if ( ! is_array( $files ) ) return null;

    $names = array();
    $meta  = $item->get_meta( '_pps_artwork_files' );
    if ( $meta ) {
        $dec = is_array( $meta ) ? $meta : json_decode( (string) $meta, true );
        if ( is_array( $dec ) ) {
            foreach ( $dec as $f ) {
                if ( ! empty( $f['name'] ) ) $names[ sanitize_file_name( $f['name'] ) ] = true;
            }
        }
    }
    if ( $names ) {
        $print_ready = null; $raw = null;
        foreach ( $files as $f ) {
            $name = $f['name'] ?? '';
            if ( ! isset( $names[ $name ] ) && ! isset( $names[ sanitize_file_name( $name ) ] ) ) continue;
            if ( ! preg_match( '/\.pdf$/i', $name ) || preg_match( '/_preview/i', $name ) ) continue;
            if ( preg_match( '/_print-ready\.pdf$/i', $name ) ) $print_ready = $f;
            elseif ( ! $raw ) $raw = $f;
        }
        if ( $print_ready || $raw ) return $print_ready ?: $raw;
    }

    $raw_id = $item->get_meta( '_pps_gdrive_file_id' );
    if ( $raw_id ) {
        foreach ( $files as $f ) {
            if ( ( $f['id'] ?? '' ) === $raw_id && preg_match( '/\.pdf$/i', $f['name'] ?? '' ) ) return $f;
        }
    }

    return $sole_item ? pps_impose_pick_artwork( $files ) : null;
}

/**
 * Calc type for an order item. Newer calculators stamp calcType into
 * _pps_metadata; older ones (saddle/perfect-bound/coupon) don't — fall back
 * to the product registry (calculator filename → calc type).
 */
function pps_impose_calc_type( $meta, $item ) {
    if ( ! empty( $meta['calcType'] ) ) return (string) $meta['calcType'];
    if ( ! function_exists( 'pps_get_calculator_for_product' ) || ! function_exists( 'pps_get_calc_type_for_filename' ) ) return '';
    $product_id = method_exists( $item, 'get_product_id' ) ? $item->get_product_id() : 0;
    $file = $product_id ? pps_get_calculator_for_product( $product_id ) : false;
    return $file ? pps_get_calc_type_for_filename( $file ) : '';
}

/**
 * Pick the imposition input among an order folder's files.
 * Preference: *_print-ready.pdf (customer-approved transforms baked in),
 * else any other PDF that isn't one of our outputs or a preview deliverable.
 */
function pps_impose_pick_artwork( $files ) {
    // PDF wins when present, but a raster is artwork too. The engine wraps
    // jpg/png into a single-page PDF at load, so anything here can be imposed.
    // Order 87045 is why: the customer's two JPGs sat in Drive, correct and
    // complete, while the queue reported no artwork at all — the filter below
    // used to require .pdf and silently skipped everything else.
    $print_ready = null;
    $raw         = null;
    $raster      = null;
    foreach ( $files as $f ) {
        $name = $f['name'] ?? '';
        $is_pdf    = (bool) preg_match( '/\.pdf$/i', $name );
        $is_raster = (bool) preg_match( '/\.(jpe?g|png)$/i', $name );
        if ( ! $is_pdf && ! $is_raster ) continue;   // tiff/eps/ai/indd: not impose-able here
        if ( pps_impose_is_output_name( $name ) ) continue;
        if ( preg_match( '/^CLEAN[_\s-]/i', $name ) ) continue; // sanitized copies are outputs, not artwork
        if ( preg_match( '/_preview/i', $name ) ) continue;
        if ( $is_raster ) {
            if ( ! $raster ) $raster = $f;
            continue;
        }
        if ( preg_match( '/_print-ready\.pdf$/i', $name ) ) {
            $print_ready = $f;
        } elseif ( ! $raw ) {
            $raw = $f;
        }
    }
    return $print_ready ?: ( $raw ?: $raster );
}

/**
 * Every file in the order folder the engine can impose (PDF, JPEG, PNG),
 * tagged by role, so the queue can offer ANY of them — owner, 2026-10-18:
 * "I want it to read any file in the directed folder." The matched artwork
 * (pps_impose_item_artwork) stays the default and the bulk pick; this list is
 * what the operator chooses from when the match is wrong or there are several
 * candidates. Outputs and previews are listed too, marked, never defaulted.
 */
function pps_impose_folder_files( $files ) {
    if ( ! is_array( $files ) ) return array();
    $out = array();
    foreach ( $files as $f ) {
        $name = (string) ( $f['name'] ?? '' );
        $id   = (string) ( $f['id'] ?? '' );
        if ( $id === '' || $name === '' ) continue;
        $is_pdf    = (bool) preg_match( '/\.pdf$/i', $name );
        $is_raster = (bool) preg_match( '/\.(jpe?g|png)$/i', $name );
        if ( ! $is_pdf && ! $is_raster ) continue;
        if ( pps_impose_is_output_name( $name ) )          $role = 'imposed';
        elseif ( preg_match( '/^CLEAN[_\s-]/i', $name ) )   $role = 'clean';
        elseif ( preg_match( '/^RETOUCHED[_\s-]/i', $name ) ) $role = 'retouched';
        elseif ( preg_match( '/_preview/i', $name ) )       $role = 'preview';
        elseif ( preg_match( '/_print-ready\.pdf$/i', $name ) ) $role = 'print-ready';
        elseif ( $is_raster )                                $role = 'raster';
        else                                                 $role = 'pdf';
        $out[] = array( 'id' => $id, 'name' => $name, 'size' => intval( $f['size'] ?? 0 ), 'role' => $role );
    }
    // Candidates first (print-ready, pdf, raster), then previews, then our own outputs.
    $rank = array( 'print-ready' => 0, 'retouched' => 1, 'pdf' => 2, 'raster' => 3, 'preview' => 4, 'clean' => 5, 'imposed' => 6 );
    usort( $out, function ( $a, $b ) use ( $rank ) {
        $d = $rank[ $a['role'] ] - $rank[ $b['role'] ];
        return $d !== 0 ? $d : strcasecmp( $a['name'], $b['name'] );
    } );
    return $out;
}

// ═══════════════════════════════════════════════════════════════
// LIST — recent orders with Drive artwork + parsed spec
// ═══════════════════════════════════════════════════════════════

add_action( 'wp_ajax_pps_impose_list', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    if ( ! function_exists( 'wc_get_orders' ) ) {
        wp_send_json_error( array( 'message' => 'WooCommerce not active' ) );
    }

    $bypass = ! empty( $_POST['refresh'] );
    // The queue is a work list: by default it carries only orders still to be
    // imposed. "Show completed & hidden" widens it so nothing is unreachable —
    // re-imposing a finished job stays possible, it just isn't the default view.
    $show_all = ! empty( $_POST['show_hidden'] );
    $open     = array( 'wc-processing', 'wc-on-hold', 'wc-pending' );
    $done     = array_map( function( $s ) { return 'wc-' . $s; }, pps_impose_done_statuses() );
    $done     = array_values( array_diff( $done, array( 'wc-trash' ) ) ); // never list trashed orders
    // Hidden orders are filtered in PHP (the flag is order meta and HPOS/legacy
    // meta queries differ), so ask for enough rows that filtering still fills
    // the list. The hidden check runs BEFORE any Drive call, so skipped orders
    // cost nothing.
    $orders = wc_get_orders( array(
        'limit'   => 60,
        'orderby' => 'date',
        'order'   => 'DESC',
        'status'  => $show_all ? array_merge( $open, $done ) : $open,
    ) );

    $items = array();
    $shown = 0;
    foreach ( $orders as $order ) {
        if ( $shown >= 30 ) break;
        $hidden = pps_impose_is_hidden( $order );
        if ( $hidden && ! $show_all ) continue;

        $folder_id = $order->get_meta( '_pps_gdrive_folder_id' );
        if ( ! $folder_id ) continue;
        $shown++;

        $files = pps_impose_drive_list( $folder_id, $bypass );

        // Count PPS items first: with a single item the order-level artwork
        // fallbacks are safe; with several they are not.
        $pps_items = array();
        foreach ( $order->get_items() as $iid => $it ) {
            if ( $it->get_meta( '_pps_metadata' ) ) $pps_items[ $iid ] = $it;
        }
        $sole_item = count( $pps_items ) === 1;
        $folder_files = pps_impose_folder_files( $files );

        foreach ( $pps_items as $item_id => $item ) {
            $meta_json = $item->get_meta( '_pps_metadata' );
            $m = json_decode( $meta_json, true );
            if ( ! is_array( $m ) ) continue;
            $art     = pps_impose_item_artwork( $files, $item, $sole_item );
            $imposed = pps_impose_item_imposed( $files, $order->get_id(), $item_id, $sole_item );

            // Trim dims: flat customs carry longEdge/shortEdge; saddle customs
            // carry customLong/customShort; presets parse out of the size
            // label ("8.5×11 …"). Client re-derives width/height for every
            // BOUND product (saddle / perfect bound / coupon — spine on the
            // height edge) from size_label / bind_dir; the long/short pair
            // here cannot carry orientation.
            $long = 0; $short = 0;
            if ( ( $m['sizeMode'] ?? '' ) !== 'preset' && ! empty( $m['longEdge'] ) && ! empty( $m['shortEdge'] ) ) {
                $long  = floatval( $m['longEdge'] );
                $short = floatval( $m['shortEdge'] );
            } elseif ( ! empty( $m['customLong'] ) && ! empty( $m['customShort'] ) ) {
                $long  = floatval( $m['customLong'] );
                $short = floatval( $m['customShort'] );
            } elseif ( preg_match( '/(\d+(?:\.\d+)?)\s*[×x]\s*(\d+(?:\.\d+)?)/u', (string) ( $m['sizeLabel'] ?? '' ), $mm ) ) {
                $long  = floatval( $mm[1] );
                $short = floatval( $mm[2] );
            }
            if ( $long && $short && $long < $short ) { $t = $long; $long = $short; $short = $t; }

            // Booklets: quantity lives in sets[] (qty per set)
            $qty = intval( $m['totalQty'] ?? $m['qty'] ?? 0 );
            if ( ! $qty && is_array( $m['sets'] ?? null ) ) {
                $qty = array_sum( array_map( 'intval', array_column( $m['sets'], 'qty' ) ) );
            }
            if ( ! $qty ) $qty = $item->get_quantity();

            $items[] = array(
                'order_id'      => $order->get_id(),
                'item_id'       => $item_id,
                'status'        => $order->get_status(),
                'status_label'  => function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $order->get_status() ) : $order->get_status(),
                'hidden'        => $hidden,
                'order_url'     => $order->get_edit_order_url(),
                'product'       => $item->get_name(),
                'job_name'      => (string) ( $m['jobName'] ?? '' ),
                'calc'          => pps_impose_calc_type( $m, $item ),
                'size_label'    => (string) ( $m['sizeLabel'] ?? '' ),
                'long_edge'     => $long,
                'short_edge'    => $short,
                'sides'         => intval( $m['sides'] ?? 1 ) === 2 ? 2 : 1,
                'bind_dir'      => (string) ( $m['bindDir'] ?? '' ),
                'qty'           => $qty,
                'folder_url'    => 'https://drive.google.com/drive/folders/' . rawurlencode( $folder_id ),
                'art_file_id'   => $art['id'] ?? '',
                'art_file_name' => $art['name'] ?? '',
                // Every imposable file in the folder (the operator may pick
                // any of them for this item; art_file_id is only the default).
                'files'         => $folder_files,
                // Approval binding: the SHA-256 the calculator computed over the
                // print-ready bytes at the moment of approval. The tool hashes
                // the file it downloads and compares — a mismatch is advisory
                // (it still imposes, flagged UNAPPROVED), never a refusal.
                // Empty for pre-hash orders, which impose unflagged.
                'proof_hash'    => (string) $item->get_meta( '_pps_proof_hash' ),
                // Brief A (1.67): the raw upload's hash and the soft-proof profile, written by the
                // proofer at approval (docs/PROOFING_PIPELINE_DESIGN.md §3.2). Empty until it does.
                'raw_hash'      => (string) $item->get_meta( '_pps_raw_hash' ),
                'proof_profile' => (string) $item->get_meta( '_pps_proof_profile' ),
                'imposed'       => $imposed,
                'files_listed'  => is_array( $files ),
            );
        }
    }

    wp_send_json_success( array( 'items' => $items ) );
});

// ═══════════════════════════════════════════════════════════════
// ORDER STATUS — move an order from the queue
// ═══════════════════════════════════════════════════════════════

add_action( 'wp_ajax_pps_impose_set_status', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    if ( ! function_exists( 'wc_get_order' ) ) {
        wp_send_json_error( array( 'message' => 'WooCommerce not active' ) );
    }
    $order_id = intval( $_POST['order_id'] ?? 0 );
    $order    = $order_id ? wc_get_order( $order_id ) : false;
    if ( ! $order ) wp_send_json_error( array( 'message' => 'Order not found' ) );

    // Validate against WooCommerce's own registry rather than a hard-coded
    // list, so custom statuses work and anything unregistered is refused.
    $status = sanitize_key( wp_unslash( $_POST['status'] ?? '' ) );
    $status = preg_replace( '/^wc-/', '', $status );
    $valid  = array_map( function( $s ) { return preg_replace( '/^wc-/', '', $s ); },
                         array_keys( wc_get_order_statuses() ) );
    if ( ! $status || ! in_array( $status, $valid, true ) ) {
        wp_send_json_error( array( 'message' => 'Unknown order status: ' . $status ) );
    }
    $from = $order->get_status();
    if ( $from === $status ) {
        wp_send_json_success( array( 'status' => $status, 'changed' => false ) );
    }

    // SILENT by owner's decision (2026-09-02): set_status() + save() writes the
    // status without running the transition, so none of WooCommerce's
    // customer-facing status emails fire. A prepress queue is a production-floor
    // tool — moving a job through it must not mail the customer as a side
    // effect. Use the order screen when a customer email IS wanted.
    //
    // Trade-off accepted with it: anything else hooked on the transition
    // (woocommerce_order_status_* actions — stock reduction, analytics,
    // fulfilment integrations) also does not run. The order note below is the
    // audit trail.
    $user = wp_get_current_user();
    $order->set_status( $status );
    $order->add_order_note( sprintf(
        'Status changed from %s to %s in the Imposition queue by %s (silent — no customer email sent).',
        $from,
        $status,
        $user && $user->display_name ? $user->display_name : 'an administrator'
    ) );
    $order->save();

    wp_send_json_success( array(
        'status'  => $order->get_status(),
        'label'   => wc_get_order_status_name( $order->get_status() ),
        'changed' => true,
        'done'    => in_array( $order->get_status(), pps_impose_done_statuses(), true ),
    ) );
});

// ═══════════════════════════════════════════════════════════════
// HIDE — park an order out of the queue (no order data touched)
// ═══════════════════════════════════════════════════════════════

add_action( 'wp_ajax_pps_impose_set_hidden', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    if ( ! function_exists( 'wc_get_order' ) ) {
        wp_send_json_error( array( 'message' => 'WooCommerce not active' ) );
    }
    $order_id = intval( $_POST['order_id'] ?? 0 );
    $order    = $order_id ? wc_get_order( $order_id ) : false;
    if ( ! $order ) wp_send_json_error( array( 'message' => 'Order not found' ) );

    $hidden = ! empty( $_POST['hidden'] );
    // Visibility only — the order's status, items and artwork are untouched, so
    // this is always reversible and never affects the customer.
    if ( $hidden ) $order->update_meta_data( '_pps_impose_hidden', 'yes' );
    else           $order->delete_meta_data( '_pps_impose_hidden' );
    $order->save();

    wp_send_json_success( array( 'order_id' => $order_id, 'hidden' => $hidden ) );
});

// ═══════════════════════════════════════════════════════════════
// SAVED SETUPS — named copies of the tool's control column
// ═══════════════════════════════════════════════════════════════
// One JSON list in wp_options, shared by everyone who uses the queue; the
// tool sends the whole list on every save (last writer wins — a two-person
// prepress desk, not a collaborative editor). Values are sanitised to
// scalars and small nested arrays; nothing in a setup is ever executed.

add_action( 'wp_ajax_pps_impose_setups', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    $op = sanitize_key( $_POST['op'] ?? 'get' );
    if ( $op === 'save' ) {
        $raw = (string) wp_unslash( $_POST['setups'] ?? '' );
        if ( strlen( $raw ) > 512 * 1024 ) wp_send_json_error( array( 'message' => 'Setups list is too large (512 KB cap) — delete some.' ) );
        $list = json_decode( $raw, true );
        if ( ! is_array( $list ) ) wp_send_json_error( array( 'message' => 'Setups must be a JSON list.' ) );
        $clean = pps_impose_setups_sanitize( $list );
        update_option( 'pps_impose_setups', wp_json_encode( $clean ), false );
        wp_send_json_success( array( 'setups' => $clean ) );
    }
    $stored = json_decode( (string) get_option( 'pps_impose_setups', '[]' ), true );
    wp_send_json_success( array( 'setups' => is_array( $stored ) ? pps_impose_setups_sanitize( $stored ) : array() ) );
});

function pps_impose_setups_sanitize( $list ) {
    $out = array();
    foreach ( array_slice( array_values( $list ), 0, 200 ) as $s ) {
        if ( ! is_array( $s ) || ! isset( $s['spec'] ) || ! is_array( $s['spec'] ) ) continue;
        $id   = substr( preg_replace( '/[^a-z0-9_-]/i', '', (string) ( $s['id'] ?? '' ) ), 0, 40 );
        $name = mb_substr( sanitize_text_field( (string) ( $s['name'] ?? '' ) ), 0, 80 );
        if ( $id === '' || $name === '' ) continue;
        $out[] = array(
            'id'    => $id,
            'name'  => $name,
            'spec'  => pps_impose_setups_value( $s['spec'], 0 ),
            'saved' => sanitize_text_field( (string) ( $s['saved'] ?? '' ) ),
        );
    }
    return $out;
}

function pps_impose_setups_value( $v, $depth ) {
    if ( $depth > 4 ) return null;
    if ( is_bool( $v ) || is_null( $v ) || is_int( $v ) || is_float( $v ) ) return $v;
    if ( is_string( $v ) ) return mb_substr( sanitize_text_field( $v ), 0, 200 );
    if ( is_array( $v ) ) {
        $o = array(); $n = 0;
        foreach ( $v as $k => $x ) {
            if ( ++$n > 500 ) break;
            $key = is_int( $k ) ? $k : preg_replace( '/[^a-zA-Z0-9_.-]/', '', (string) $k );
            $o[ $key ] = pps_impose_setups_value( $x, $depth + 1 );
        }
        return $o;
    }
    return null;
}

// ═══════════════════════════════════════════════════════════════
// DOWNLOAD — proxy an artwork PDF from Drive to the browser
// ═══════════════════════════════════════════════════════════════

add_action( 'wp_ajax_pps_impose_download', function() {
    // Errors go out as JSON (wp_send_json_error) so the client can show the
    // real reason ("Google Drive not connected") instead of a bare status.
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    $file_id = sanitize_text_field( $_POST['file_id'] ?? '' );
    if ( ! $file_id || ! preg_match( '/^[\w-]+$/', $file_id ) ) {
        wp_send_json_error( array( 'message' => 'Bad file id' ), 400 );
    }
    $token = function_exists( 'pps_gdrive_get_access_token' ) ? pps_gdrive_get_access_token() : false;
    if ( ! $token ) {
        wp_send_json_error( array( 'message' => 'Google Drive not connected — reconnect under PPS Calculators → Google Drive' ), 502 );
    }

    // Stream to a temp file instead of buffering the whole PDF in memory.
    if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 900 );
    $resp = wp_remote_get( 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file_id ) . '?alt=media', array(
        'headers'  => array( 'Authorization' => 'Bearer ' . $token ),
        'timeout'  => 900,   // 1.70: a 500 MB artwork file does not arrive in two minutes
        'stream'   => true,
        'filename' => wp_tempnam( 'pps-impose-art' ),
    ) );
    if ( is_wp_error( $resp ) ) {
        wp_send_json_error( array( 'message' => 'Drive download failed: ' . $resp->get_error_message() ), 502 );
    }
    $tmp  = $resp['filename'] ?? '';
    $code = wp_remote_retrieve_response_code( $resp );
    if ( $code !== 200 || ! $tmp || ! file_exists( $tmp ) ) {
        if ( $tmp && file_exists( $tmp ) ) @unlink( $tmp );
        wp_send_json_error( array( 'message' => 'Drive returned HTTP ' . intval( $code ) ), 502 );
    }

    header( 'Content-Type: application/pdf' );
    header( 'Content-Disposition: inline; filename="artwork.pdf"' );
    header( 'Content-Length: ' . filesize( $tmp ) );
    readfile( $tmp ); // binary PDF bytes — not HTML output
    @unlink( $tmp );
    wp_die();
});

// ═══════════════════════════════════════════════════════════════
// UPLOAD — file the imposed PDF back into the order's Drive folder
// ═══════════════════════════════════════════════════════════════

// ═══════════════════════════════════════════════════════════════
// CHUNKED UPLOAD (tool 1.70) — files past PHP's upload limit, up to 2 GB
// ═══════════════════════════════════════════════════════════════
// Owner, 2026-11-30: "raise the upload cap, some files are 500mb." A 663-record
// variable-data job imposes to 150 MB; the single form POST below cannot carry
// that — upload_max_filesize / post_max_size, the web server's body limit and
// any proxy in front all cut it, and pps_gdrive_upload_file() then reads the
// whole file into memory for one PUT with a 120 s timeout. No setting fixes
// all four, so large files do not go that way at all:
//
//   begin  — the server opens a Drive RESUMABLE session for the named file
//            (the OAuth token never leaves the server) and keeps its URL in a
//            transient under a random upload id.
//   chunk  — the tool posts the file in pieces (8 MB, a multiple of Drive's
//            256 KiB rule; smaller when PHP's own limit is under 9 MB); each
//            piece is relayed straight to the session with a Content-Range.
//            Nothing is written to disk and no request carries more than one
//            piece. Drive answers 308 with the bytes it holds — that number,
//            not the tool's, is the next offset, so a lost or repeated piece
//            resynchronises instead of corrupting the file. The last piece
//            returns the file id; the order note and listing refresh follow.
//
// Both hosts (this screen and the Missive panel) authorise the call their own
// way and then use these functions, so the rules cannot drift apart.
if ( ! defined( 'PPS_IMPOSE_CHUNK_BYTES' ) ) define( 'PPS_IMPOSE_CHUNK_BYTES', 8 * 1024 * 1024 );
if ( ! defined( 'PPS_IMPOSE_MAX_BYTES' ) )   define( 'PPS_IMPOSE_MAX_BYTES', 2 * 1024 * 1024 * 1024 );

/** Piece size the tool must use: 8 MB, or the largest 256 KiB multiple PHP will accept. */
function pps_impose_chunk_size() {
    $c   = PPS_IMPOSE_CHUNK_BYTES;
    $max = function_exists( 'wp_max_upload_size' ) ? (int) wp_max_upload_size() : 0;
    if ( $max > 0 && $max < $c + 1048576 ) {
        $c = max( 262144, (int) ( floor( ( $max - 524288 ) / 262144 ) * 262144 ) );
    }
    return $c;
}

function pps_impose_upload_name_ok( $filename ) {
    return (bool) ( $filename && preg_match( '/^(IMPOSED|CLEAN|RETOUCHED)_.*\.pdf$/', $filename ) );
}

/** The order note for a filed output — one wording for the single POST and the chunked path. */
function pps_impose_upload_note( $filename, $via = '' ) {
    $what = stripos( $filename, 'RETOUCHED_' ) === 0 ? 'Retouched (spot-healed, rasterised) source filed to Drive — not the file the customer approved'
          : ( stripos( $filename, 'CLEAN_' ) === 0 ? 'Sanitized (CLEAN) copy filed to Drive' : 'Imposed press-ready PDF filed to Drive' );
    return $what . ( $via !== '' ? ' ' . $via : '' ) . ': ' . $filename;
}

/** How many bytes the Drive session holds, from a 308's Range header ("bytes=0-N"). */
function pps_impose_range_next( $resp ) {
    $range = (string) wp_remote_retrieve_header( $resp, 'range' );
    return preg_match( '/-(\d+)$/', $range, $m ) ? ( (int) $m[1] + 1 ) : 0;
}

/**
 * Open a resumable Drive session for $filename in the order's folder.
 * @return array|WP_Error  { upload_id, chunk, size }
 */
function pps_impose_chunk_begin( $order, $folder_id, $filename, $size, $owner, $via = '' ) {
    if ( ! pps_impose_upload_name_ok( $filename ) ) return new WP_Error( 'name', 'Filename must be IMPOSED_*.pdf, CLEAN_*.pdf or RETOUCHED_*.pdf' );
    $size = (int) $size;
    if ( $size < 5 ) return new WP_Error( 'size', 'The file is empty.' );
    if ( $size > PPS_IMPOSE_MAX_BYTES ) return new WP_Error( 'size', 'The file is ' . size_format( $size ) . ' — over the ' . size_format( PPS_IMPOSE_MAX_BYTES ) . ' limit for filing from the tool. Download it and add it to the Drive folder by hand.' );
    $token = function_exists( 'pps_gdrive_get_access_token' ) ? pps_gdrive_get_access_token() : false;
    if ( ! $token ) return new WP_Error( 'drive', 'Google Drive not connected — reconnect under PPS Calculators → Google Drive' );
    $init = wp_remote_post( 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable', array(
        'timeout' => 30,
        'headers' => array(
            'Authorization'           => 'Bearer ' . $token,
            'Content-Type'            => 'application/json; charset=UTF-8',
            'X-Upload-Content-Type'   => 'application/pdf',
            'X-Upload-Content-Length' => $size,
        ),
        'body' => wp_json_encode( array( 'name' => $filename, 'parents' => array( $folder_id ) ) ),
    ) );
    if ( is_wp_error( $init ) ) return new WP_Error( 'drive', 'Drive did not open an upload session: ' . $init->get_error_message() );
    $url  = (string) wp_remote_retrieve_header( $init, 'location' );
    $code = (int) wp_remote_retrieve_response_code( $init );
    if ( $code !== 200 || $url === '' ) return new WP_Error( 'drive', 'Drive did not open an upload session (HTTP ' . $code . ').' );
    $id = bin2hex( random_bytes( 16 ) );
    set_transient( 'pps_impose_up_' . $id, array(
        'url' => $url, 'order_id' => (int) $order->get_id(), 'folder_id' => (string) $folder_id, 'filename' => $filename,
        'size' => $size, 'next' => 0, 'owner' => (string) $owner, 'via' => (string) $via,
    ), 12 * HOUR_IN_SECONDS );
    return array( 'upload_id' => $id, 'chunk' => pps_impose_chunk_size(), 'size' => $size );
}

/** Ask the session how much it holds; returns the next offset, true when complete, or WP_Error. */
function pps_impose_chunk_probe( $st ) {
    $resp = wp_remote_request( $st['url'], array(
        'method' => 'PUT', 'timeout' => 30, 'redirection' => 0,
        'headers' => array( 'Content-Length' => 0, 'Content-Range' => 'bytes */' . (int) $st['size'] ),
    ) );
    if ( is_wp_error( $resp ) ) return $resp;
    $code = (int) wp_remote_retrieve_response_code( $resp );
    if ( $code === 308 ) return pps_impose_range_next( $resp );
    if ( $code === 200 || $code === 201 ) return $resp;
    return new WP_Error( 'drive', 'Drive upload session answered HTTP ' . $code . '.' );
}

/** The file is whole on Drive: note the order, refresh its listing, forget the session. */
function pps_impose_chunk_done( $upload_id, $st, $resp ) {
    $body    = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
    $file_id = is_array( $body ) ? (string) ( $body['id'] ?? '' ) : '';
    delete_transient( 'pps_impose_up_' . $upload_id );
    if ( $file_id === '' ) return new WP_Error( 'drive', 'Drive accepted the upload but returned no file id — check the order folder before sending it again.' );
    delete_transient( 'pps_impose_ls_' . md5( $st['folder_id'] ) );
    $order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $st['order_id'] ) : false;
    if ( $order ) $order->add_order_note( pps_impose_upload_note( $st['filename'], $st['via'] ) . ' (' . size_format( (int) $st['size'] ) . ')' );
    return array( 'done' => true, 'file_id' => $file_id, 'next' => (int) $st['size'],
                  'url' => 'https://drive.google.com/file/d/' . rawurlencode( $file_id ) . '/view' );
}

/**
 * Relay one piece. $data is the piece's bytes, $offset where the tool believes it starts.
 * @return array|WP_Error  { next } or { done, file_id, url }; a WP_Error may carry
 *                         array( 'next' => n ) so the tool can resynchronise, or
 *                         array( 'fatal' => true ) when starting again is the only way on.
 */
function pps_impose_chunk_put( $upload_id, $offset, $data, $owner, $order_id ) {
    if ( ! preg_match( '/^[0-9a-f]{32}$/', (string) $upload_id ) ) return new WP_Error( 'id', 'Bad upload id.', array( 'fatal' => true ) );
    $key = 'pps_impose_up_' . $upload_id;
    $st  = get_transient( $key );
    if ( ! is_array( $st ) ) return new WP_Error( 'gone', 'This upload session has ended — send the file again.', array( 'fatal' => true ) );
    if ( (string) $st['owner'] !== (string) $owner || (int) $st['order_id'] !== (int) $order_id ) return new WP_Error( 'owner', 'This upload belongs to another session.', array( 'fatal' => true ) );
    $offset = (int) $offset; $len = strlen( $data ); $size = (int) $st['size'];
    if ( $offset !== (int) $st['next'] ) return new WP_Error( 'offset', 'Out of step — resuming from byte ' . (int) $st['next'] . '.', array( 'next' => (int) $st['next'] ) );
    if ( $len < 1 || $offset + $len > $size ) return new WP_Error( 'len', 'The piece does not fit the declared file size.', array( 'fatal' => true ) );
    $last = ( $offset + $len === $size );
    if ( ! $last && $len % 262144 !== 0 ) return new WP_Error( 'len', 'A piece must be a multiple of 256 KiB (Drive\'s rule).', array( 'fatal' => true ) );
    if ( $offset === 0 && strpos( $data, '%PDF' ) !== 0 ) { delete_transient( $key ); return new WP_Error( 'pdf', 'Upload is not a PDF', array( 'fatal' => true ) ); }

    $resp = wp_remote_request( $st['url'], array(
        'method' => 'PUT', 'timeout' => 180, 'redirection' => 0,
        'headers' => array(
            'Content-Length' => $len,
            'Content-Type'   => 'application/pdf',
            'Content-Range'  => 'bytes ' . $offset . '-' . ( $offset + $len - 1 ) . '/' . $size,
        ),
        'body' => $data,
    ) );
    $code = is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp );
    if ( $code === 200 || $code === 201 ) return pps_impose_chunk_done( $upload_id, $st, $resp );
    if ( $code === 308 ) {
        $st['next'] = pps_impose_range_next( $resp );
        set_transient( $key, $st, 12 * HOUR_IN_SECONDS );
        return array( 'next' => (int) $st['next'] );
    }
    if ( $code === 404 || $code === 410 ) {
        delete_transient( $key );
        return new WP_Error( 'gone', 'Drive ended the upload session (HTTP ' . $code . ') — send the file again.', array( 'fatal' => true ) );
    }
    // A timeout or a 5xx says nothing about what Drive kept: ask it, and hand
    // the tool the real offset so the next piece starts in the right place.
    $why   = is_wp_error( $resp ) ? $resp->get_error_message() : ( 'HTTP ' . $code );
    $probe = pps_impose_chunk_probe( $st );
    if ( is_array( $probe ) ) return pps_impose_chunk_done( $upload_id, $st, $probe );
    if ( is_int( $probe ) ) {
        $st['next'] = $probe; set_transient( $key, $st, 12 * HOUR_IN_SECONDS );
        return new WP_Error( 'retry', 'Drive did not take that piece (' . $why . ') — retrying from byte ' . $probe . '.', array( 'next' => $probe ) );
    }
    return new WP_Error( 'retry', 'Drive did not take that piece (' . $why . ') — retrying.', array( 'next' => (int) $st['next'] ) );
}

/** The uploaded piece of a chunk request, or WP_Error naming PHP's reason. */
function pps_impose_chunk_bytes() {
    if ( ! empty( $_FILES['file']['error'] ) ) return new WP_Error( 'php', 'The piece was rejected by PHP (upload error ' . (int) $_FILES['file']['error'] . ', limit ' . size_format( wp_max_upload_size() ) . ').', array( 'fatal' => true ) );
    if ( empty( $_FILES['file'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) return new WP_Error( 'php', 'No piece received (post_max_size ' . ini_get( 'post_max_size' ) . ').' );
    $data = file_get_contents( $_FILES['file']['tmp_name'] );
    return $data === false ? new WP_Error( 'php', 'The server could not read the uploaded piece.' ) : $data;
}

/** JSON out for a chunk-path result (success, or the error with its next / fatal data). */
function pps_impose_chunk_send( $r ) {
    if ( is_wp_error( $r ) ) {
        $d = $r->get_error_data();
        wp_send_json_error( array_merge( array( 'message' => $r->get_error_message() ), is_array( $d ) ? $d : array() ) );
    }
    wp_send_json_success( $r );
}

add_action( 'wp_ajax_pps_impose_upload_begin', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    $order_id = intval( $_POST['order_id'] ?? 0 );
    $order    = $order_id ? wc_get_order( $order_id ) : false;
    if ( ! $order ) wp_send_json_error( array( 'message' => 'Order not found' ) );
    $folder_id = $order->get_meta( '_pps_gdrive_folder_id' );
    if ( ! $folder_id ) wp_send_json_error( array( 'message' => 'Order has no Drive folder' ) );
    pps_impose_chunk_send( pps_impose_chunk_begin( $order, $folder_id, sanitize_file_name( $_POST['filename'] ?? '' ),
        (int) ( $_POST['size'] ?? 0 ), 'user:' . get_current_user_id() ) );
});

add_action( 'wp_ajax_pps_impose_upload_chunk', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 300 );
    $data = pps_impose_chunk_bytes();
    if ( is_wp_error( $data ) ) pps_impose_chunk_send( $data );
    pps_impose_chunk_send( pps_impose_chunk_put( sanitize_key( $_POST['upload_id'] ?? '' ), (int) ( $_POST['offset'] ?? 0 ), $data,
        'user:' . get_current_user_id(), intval( $_POST['order_id'] ?? 0 ) ) );
});

add_action( 'wp_ajax_pps_impose_upload', function() {
    if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( PPS_IMPOSE_NONCE, 'nonce', false ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    $order_id = intval( $_POST['order_id'] ?? 0 );
    $order    = $order_id ? wc_get_order( $order_id ) : false;
    if ( ! $order ) wp_send_json_error( array( 'message' => 'Order not found' ) );

    $folder_id = $order->get_meta( '_pps_gdrive_folder_id' );
    if ( ! $folder_id ) wp_send_json_error( array( 'message' => 'Order has no Drive folder' ) );

    if ( ! empty( $_FILES['file']['error'] ) ) {
        $codes = array(
            UPLOAD_ERR_INI_SIZE  => 'the file exceeds PHP upload_max_filesize (' . size_format( wp_max_upload_size() ) . ')',
            UPLOAD_ERR_FORM_SIZE => 'the file exceeds the form limit',
            UPLOAD_ERR_PARTIAL   => 'the upload was cut off part-way',
            UPLOAD_ERR_NO_FILE   => 'no file was sent',
            UPLOAD_ERR_NO_TMP_DIR => 'the server has no temp directory',
            UPLOAD_ERR_CANT_WRITE => 'the server could not write the temp file',
            UPLOAD_ERR_EXTENSION => 'a PHP extension blocked the upload',
        );
        $why = $codes[ (int) $_FILES['file']['error'] ] ?? ( 'upload error ' . (int) $_FILES['file']['error'] );
        wp_send_json_error( array( 'message' => 'Upload rejected: ' . $why . '.' ) );
    }
    if ( empty( $_FILES['file'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
        wp_send_json_error( array( 'message' => 'No file received — if the PDF is large, PHP may have dropped the whole POST (post_max_size ' . ini_get( 'post_max_size' ) . ').' ) );
    }
    // IMPOSED_ = press-ready sheet layout; CLEAN_ = 1:1 sanitized copy of the
    // customer file (active content stripped) — safe for staff to open;
    // RETOUCHED_ = the source with spot-healed pages rasterised (1.64) — the
    // record of what prepress changed, filed beside the customer's file.
    $filename = sanitize_file_name( $_POST['filename'] ?? '' );
    if ( ! $filename || ! preg_match( '/^(IMPOSED|CLEAN|RETOUCHED)_.*\.pdf$/', $filename ) ) {
        wp_send_json_error( array( 'message' => 'Filename must be IMPOSED_*.pdf, CLEAN_*.pdf or RETOUCHED_*.pdf' ) );
    }
    // Cheap validity check: PDF magic bytes
    $fh    = fopen( $_FILES['file']['tmp_name'], 'rb' );
    $magic = $fh ? fread( $fh, 5 ) : '';
    if ( $fh ) fclose( $fh );
    if ( strpos( (string) $magic, '%PDF' ) !== 0 ) {
        wp_send_json_error( array( 'message' => 'Upload is not a PDF' ) );
    }
    if ( ! function_exists( 'pps_gdrive_upload_file' ) ) {
        wp_send_json_error( array( 'message' => 'Drive integration not loaded' ) );
    }

    $file_id = pps_gdrive_upload_file( $_FILES['file']['tmp_name'], $filename, $folder_id );
    if ( ! $file_id ) wp_send_json_error( array( 'message' => 'Drive upload failed — see error log' ) );

    delete_transient( 'pps_impose_ls_' . md5( $folder_id ) ); // listing changed — new output file
    $is_clean = ( stripos( $filename, 'CLEAN_' ) === 0 );
    $is_retouched = ( stripos( $filename, 'RETOUCHED_' ) === 0 );
    $order->add_order_note( ( $is_retouched ? 'Retouched (spot-healed, rasterised) source filed to Drive — not the file the customer approved: ' : ( $is_clean ? 'Sanitized (CLEAN) copy filed to Drive: ' : 'Imposed press-ready PDF filed to Drive: ' ) ) . $filename );

    wp_send_json_success( array(
        'file_id' => $file_id,
        'url'     => 'https://drive.google.com/file/d/' . rawurlencode( $file_id ) . '/view',
    ) );
});
