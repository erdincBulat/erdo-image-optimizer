<?php
/**
 * Work in the background (PLAN-3.1 B8, B9): uploads don't wait for encoding,
 * and one image that kills PHP never blocks the conversion queue.
 */

$m = et_fixtures();
et_options( array( 'erdo_auto_webp' => 1, 'erdo_convert_format' => 'webp', 'erdo_remove_exif' => 0, 'erdo_max_width' => 0 ) );

const ET_UP_HOOK = 'erdo_convert_upload';
$events = function ( $id ) {
    $out = array();
    foreach ( (array) _get_cron_array() as $ts => $hooks ) {
        foreach ( (array) ( $hooks[ ET_UP_HOOK ] ?? array() ) as $e ) {
            if ( array( (int) $id ) === $e['args'] ) {
                $out[] = $ts;
            }
        }
    }
    return $out;
};

$src = get_temp_dir() . 'et-bg-' . wp_rand() . '.jpg';
imagejpeg( et_noise( 1400, 900, 5 ), $src, 88 );
add_filter( 'erdo_defer_upload_conversion', '__return_true' );

et_test( 'upload: copies are made in the background, not during the request', function () use ( $src, $events ) {
    $id = et_not_error( et_upload( $src, 'bg-upload.jpg' ) );
    et_eq( array(), et_modern_files( $id ), 'encoded during the upload' );
    et_eq( 1, count( $events( $id ) ), 'scheduled events' );
    et_assert( $events( $id )[0] <= time() + 5, 'not due right away' );
    do_action( ET_UP_HOOK, $id );
    et_assert( count( et_modern_files( $id ) ) >= 2, 'no copies after the background run' );
    wp_clear_scheduled_hook( ET_UP_HOOK, array( $id ) );
} );

et_test( 'browser-side processing (WP 7.1+): waits for the sizes, one job per image', function () use ( $src, $events ) {
    remove_filter( 'erdo_defer_upload_conversion', '__return_true' );
    update_option( 'erdo_auto_webp', 0 );
    $id = et_not_error( et_upload( $src, 'bg-client.jpg' ) );
    update_option( 'erdo_auto_webp', 1 );
    add_filter( 'erdo_defer_upload_conversion', '__return_true' );
    $meta = wp_get_attachment_metadata( $id );
    apply_filters( 'wp_generate_attachment_metadata', array_merge( $meta, array( 'sizes' => array() ) ), $id, 'create' );
    et_assert( count( $events( $id ) ) === 1 && $events( $id )[0] >= time() + 30, 'the original would be encoded before the sizes exist' );
    apply_filters( 'wp_generate_attachment_metadata', $meta, $id, 'update' );
    et_eq( 1, count( $events( $id ) ), 'events after finalize' );
    et_assert( $events( $id )[0] <= time() + 5, 'not due after finalize' );
    wp_clear_scheduled_hook( ET_UP_HOOK, array( $id ) );
} );

et_test( 'site whose cron never runs: converted during the upload instead', function () use ( $src ) {
    remove_filter( 'erdo_defer_upload_conversion', '__return_true' );
    et_eq( false, ERDO_Converter::cron_alive( array( time() - DAY_IN_SECONDS => array() ) ) );
    et_eq( true, ERDO_Converter::cron_alive( array( time() - 60 => array() ) ) );
    et_eq( true, ERDO_Converter::cron_alive( array() ) );
} );

et_test( 'a copy that failed for a moment is made later; the others are used meanwhile', function () use ( $src, $events ) {
    update_option( 'erdo_auto_webp', 0 );
    $id   = et_not_error( et_upload( $src, 'bg-retry.jpg' ) );
    $main = get_attached_file( $id );
    // A folder in the way makes writing this one copy fail.
    mkdir( "$main.webp" );
    touch( "$main.webp", time() - DAY_IN_SECONDS );
    et_eq( 'ok', et_convert( $id, 'webp' ) );
    et_assert( count( et_modern_files( $id ) ) >= 2, 'the sizes were not converted' );
    et_eq( 1, count( $events( $id ) ), 'retry events' );
    rmdir( "$main.webp" );
    clearstatcache();
    do_action( ET_UP_HOOK, $id );
    et_assert( is_file( "$main.webp" ), 'still missing after the retry' );
    et_restore( $id );
    et_eq( array(), $events( $id ), 'retry left after removing the copies' );
    update_option( 'erdo_auto_webp', 1 );
} );

/* --- Queue ------------------------------------------------------------- */
$ids = array( $m['img']['badname'], $m['img']['block'], $m['img']['camera'] );

et_test( 'queue: an image that kills PHP is skipped as an error, the rest is converted', function () use ( $ids ) {
    $wp = $GLOBALS['argv'][0] ?? '';
    if ( ! function_exists( 'exec' ) || ! $wp || ! file_exists( $wp ) || '\\' === DIRECTORY_SEPARATOR ) {
        et_skip( 'cannot start a second PHP process here' );
    }
    $bad  = $ids[0];
    $code = 'add_filter( "get_attached_file", function ( $f, $id ) { if ( ' . $bad . ' === (int) $id ) { exit( 9 ); } return $f; }, 10, 2 );';
    $run  = function ( $php ) use ( $wp ) {
        exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $wp ) . ' --path=' . escapeshellarg( ABSPATH ) . ' eval ' . escapeshellarg( $php ) . ' 2>&1', $o ); // phpcs:ignore
        return implode( ' ', $o );
    };
    $out = $run( $code . 'ERDO_Queue::start( array( ' . implode( ',', $ids ) . ' ) );' );
    for ( $i = 0; $i < 3; $i++ ) {
        $out .= $run( $code . 'ERDO_Queue::process_batch( 25 );' );
    }
    wp_cache_flush();
    $st = ERDO_Queue::get_status();
    et_eq( 'done', $st['status'], "stuck after 4 runs: {$st['done']}/{$st['total']} $out" );
    et_eq( 1, $st['errors'], 'errors' );
    et_eq( 3, $st['done'], 'done' );
    et_assert( file_exists( get_attached_file( $ids[1] ) . '.webp' ), 'second image not converted' );
} );

et_test( 'queue: starting it does not hold the request for the whole first batch', function () use ( $m ) {
    $last = 0;
    $slow = function ( $f ) use ( &$last ) {
        static $seen = array();
        if ( ! isset( $seen[ $f ] ) ) {
            $seen[ $f ] = 1;
            $last       = microtime( true );
            usleep( 900000 );
        }
        return $f;
    };
    $list = array_slice( array_values( array_diff( $m['img'], array( $m['img']['anim'] ) ) ), 0, 14 );
    add_filter( 'get_attached_file', $slow );
    $t = microtime( true );
    ERDO_Queue::start( $list );
    $s = $last - $t; // when the last image was started: independent of how fast this machine encodes
    remove_filter( 'get_attached_file', $slow );
    $st = ERDO_Queue::get_status();
    ERDO_Queue::cancel();
    et_assert( $st['done'] >= 1 && $st['done'] < 14, "done {$st['done']} of 14" );
    et_assert( $s < ERDO_Queue::START_SECONDS + 6, 'an image was started after ' . round( $s, 1 ) . ' s' );
} );

et_test( 'queue: cancelling stops it between two images', function () use ( $ids ) {
    $n    = 0;
    $stop = function ( $f ) use ( &$n ) {
        if ( 1 === ++$n ) {
            // As another request would do it: straight in the database.
            global $wpdb;
            $wpdb->update( $wpdb->options, array( 'option_value' => 'cancelled' ), array( 'option_name' => 'erdo_queue_status' ) ); // phpcs:ignore
        }
        return $f;
    };
    add_filter( 'get_attached_file', $stop );
    ERDO_Queue::start( $ids );
    remove_filter( 'get_attached_file', $stop );
    wp_cache_flush();
    et_eq( 1, ERDO_Queue::get_status()['done'] );
    ERDO_Queue::cancel();
} );

wp_delete_file( $src );
