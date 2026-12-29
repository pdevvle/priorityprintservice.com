<?php
/**
 * PPS Missive Impose, removed from the site 2026-12-28 (owner). The imposition tool now runs in
 * Printegrate. The full tool is kept in GitHub: docs/IMPOSITION_TOOL.md, "Removed from the site".
 *
 * This small file stays because pps-missive-panel.php loads it by name (require_once): without it
 * the site would stop. pps-imposition.php also stays, because the panel lists an order's Drive
 * files through it. This only hides the old menu entry and answers the panel's Impose button.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', function () {
    remove_submenu_page( 'pps-calculators', 'pps-imposition' );
}, 999 );

add_action( 'wp_loaded', function () {
    if ( ! isset( $_GET['pps_missive_impose'] ) ) return;
    if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true );
    nocache_headers();
    header_remove( 'X-Frame-Options' );
    header( 'Content-Type: text/html; charset=UTF-8' );
    header( 'Referrer-Policy: no-referrer' );
    if ( ! function_exists( 'pps_mp_key_ok' ) || ! pps_mp_key_ok( (string) wp_unslash( $_GET['k'] ?? '' ) ) ) {
        status_header( 403 );
        echo 'This link is not valid.';
        exit;
    }
    echo '<!doctype html><meta charset="utf-8"><title>Impose</title><p style="font:16px sans-serif;margin:24px">Impose has moved to Printegrate.</p>';
    exit;
} );
