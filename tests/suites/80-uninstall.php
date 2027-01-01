<?php
/**
 * Uninstall (PLAN-3.1 A4/A5): removes this plugin's data only, on every site
 * of a network. It wipes plugin meta, so it runs only in the throw-away
 * Docker containers (never on Studio or staging).
 */

if ( 'erdo-m-db' !== DB_HOST ) {
    et_test( 'uninstall', function () {
        et_skip( 'runs only in the tests/docker containers' );
    } );
    return;
}

$foreign = array( 'erdo_client_preview_settings', 'erdo_craguard_settings', 'erdo_draft_link_settings', 'erdo_some_future_plugin' );
foreach ( $foreign as $o ) {
    update_option( $o, array( 'keep' => 'me' ) );
}
update_option( 'erdo_quality', 77 );
update_option( 'erdo_total_saved_bytes', 5 ); // 2.x leftover
et_index_rebuild();

$m = et_fixtures();
et_not_error( et_quarantine( $m['img']['unused'], true ) );
$file = get_post_meta( $m['img']['unused'], '_wp_attached_file', true );

$blog  = 0;
$sub   = 0;
$sub_r = null;
if ( is_multisite() ) {
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    $blog = wp_insert_site( array( 'domain' => wp_parse_url( network_home_url(), PHP_URL_HOST ), 'path' => '/fxsub' . wp_rand( 100, 999 ) . '/', 'title' => 'sub', 'user_id' => get_current_user_id() ) );
    switch_to_blog( $blog );
    et_index_rebuild();
    $dir = wp_upload_dir()['path'];
    wp_mkdir_p( $dir );
    imagejpeg( et_noise( 400, 300, 5 ), "$dir/sub-unused.jpg", 80 );
    $sub = et_add_attachment( "$dir/sub-unused.jpg", 'sub' );
    $sub_r = et_quarantine( $sub, true );
    update_option( 'erdo_quality', 66 );
    restore_current_blog();
}

define( 'WP_UNINSTALL_PLUGIN', 'erdo-image-optimizer/erdo-image-optimizer.php' );
require ERDO_PATH . 'uninstall.php';
wp_cache_flush();

et_test( 'settings of other Erdo plugins survive', function () use ( $foreign ) {
    foreach ( $foreign as $o ) {
        et_eq( array( 'keep' => 'me' ), get_option( $o ), $o );
    }
} );

et_test( 'all options of this plugin are gone', function () {
    global $wpdb;
    $left = array_filter( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'erdo\\_%' OR option_name LIKE '\\_transient%erdo\\_%'" ), function ( $o ) {
        return ! preg_match( '/client_preview|craguard|draft_link|some_future/', $o );
    } );
    et_eq( array(), array_values( $left ) );
} );

et_test( 'every option the code uses is on the uninstall list', function () {
    $src = '';
    foreach ( array_merge( array( ERDO_PATH . 'erdo-image-optimizer.php' ), glob( ERDO_PATH . 'includes/*.php' ), glob( ERDO_PATH . 'includes/views/*.php' ) ) as $f ) {
        $src .= file_get_contents( $f );
    }
    preg_match_all( "/(?:get|update|add|delete)_option\\(\\s*'(erdo_[a-z0-9_]+)'/", $src, $a );
    preg_match_all( "/const\\s+\\w*OPTION\\w*\\s*=\\s*'(erdo_[a-z0-9_]+)'/", $src, $b );
    $un      = file_get_contents( ERDO_PATH . 'uninstall.php' );
    $missing = array_filter( array_unique( array_merge( $a[1], $b[1] ) ), function ( $o ) use ( $un ) {
        return false === strpos( $un, "'$o'" );
    } );
    et_eq( array(), array_values( $missing ) );
} );

et_test( 'quarantined image is back in the library', function () use ( $m, $file ) {
    clean_post_cache( $m['img']['unused'] );
    et_eq( 'inherit', get_post( $m['img']['unused'] )->post_status );
    et_assert( file_exists( wp_upload_dir()['basedir'] . '/' . $file ), 'file not restored' );
} );

et_test( 'multisite: the other sites are cleaned too', function () use ( $blog, $sub, $sub_r ) {
    if ( ! $blog ) {
        et_skip( 'single site' );
    }
    et_not_error( $sub_r, 'precondition' );
    global $wpdb;
    switch_to_blog( $blog );
    clean_post_cache( $sub );
    $status = get_post( $sub )->post_status;
    $exists = file_exists( get_attached_file( $sub ) );
    $q      = get_option( 'erdo_quality' );
    $table  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'erdo_usage' ) ) );
    restore_current_blog();
    wp_delete_site( $blog );
    et_eq( 'inherit', $status );
    et_assert( $exists, 'file not restored' );
    et_eq( false, $q, 'option left' );
    et_eq( null, $table, 'usage table left' );
} );

foreach ( $foreign as $o ) {
    delete_option( $o );
}
ERDO_Usage::install(); // the next suites expect the table
