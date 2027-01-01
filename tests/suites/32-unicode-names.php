<?php
/**
 * File names in non-Latin scripts (PLAN-3.1 C3): uploads, URLs, renaming,
 * JSON-escaped references and the repair of names broken by 3.0.0.
 */

et_options( array( 'erdo_auto_sanitize' => 1, 'erdo_auto_webp' => 1, 'erdo_convert_format' => 'webp', 'erdo_serve_webp' => 1, 'erdo_webp_serve_method' => 'picture', 'erdo_remove_exif' => 0 ) );
et_cleanup_fixtures();
$src = get_temp_dir() . 'et-uni-' . wp_rand() . '.jpg';
imagejpeg( et_noise( 900, 600, 11 ), $src, 88 );

/** URL as a browser requests it. */
$enc = function ( $url ) {
    return preg_replace_callback( '/[^\x21-\x7E]/', function ( $c ) {
        return rawurlencode( $c[0] );
    }, $url );
};
$all_ok = function ( $id ) use ( $enc ) {
    $bad = array();
    foreach ( et_attachment_urls( $id ) as $u ) {
        foreach ( array( '', '.webp' ) as $x ) {
            $s = et_status( $enc( $u . $x ) );
            if ( ! $s || 200 !== $s['code'] ) {
                $bad[] = wp_basename( $u . $x ) . '=' . ( $s ? $s['code'] : 'ERR' );
            }
        }
    }
    et_assert( ! $bad, implode( ', ', $bad ) );
};

foreach ( array( 'Кот на крыше.jpg' => 'кот-на-крыше', 'Σπίτι_στη θάλασσα.jpg' => 'σπίτι-στη-θάλασσα', '日本語 写真.jpg' => '日本語-写真', 'قطة على السطح.jpg' => 'قطة-على-السطح' ) as $name => $want ) {
    et_test( "upload \"$name\" with clean file names: readable name, every URL works", function () use ( $name, $want, $src, $all_ok ) {
        $id   = et_not_error( et_upload( $src, $name ) );
        $file = get_attached_file( $id );
        et_assert( false === strpos( $file, '%' ), 'percent codes in the name: ' . wp_basename( $file ) );
        et_assert( 0 === strpos( wp_basename( $file ), remove_accents( $want ) ), 'got ' . wp_basename( $file ) );
        $all_ok( $id );
    } );
}

et_test( 'clean file names: Latin names as before, other file types and symbol-only names stay usable', function () {
    et_eq( 'summer-photo.jpg', sanitize_file_name( 'Summer Photo.jpg' ) );
    et_eq( 'sueper-cicek.jpg', str_replace( 'super', 'sueper', sanitize_file_name( 'Süper_Çiçek.jpg' ) ) );
    et_assert( false === strpos( sanitize_file_name( 'Отчёт за год.pdf' ), '%' ), 'pdf: ' . sanitize_file_name( 'Отчёт за год.pdf' ) );
    et_assert( '.jpg' !== sanitize_file_name( '😀😀.jpg' ), 'name became a hidden file' );
} );

$id   = et_not_error( et_upload( $src, 'Кот на крыше.jpg' ) );
$old  = wp_get_attachment_url( $id );
$post = et_add_post( 'FX Unicode', '<p>x</p><img class="wp-image-' . $id . '" src="' . esc_url( $old ) . '" alt="">' );
$enc2 = et_add_post( 'FX Unicode encoded', '<img src="' . $enc( $old ) . '" alt="">' );
update_post_meta( $post, '_elementor_data', wp_slash( wp_json_encode( array( array( 'settings' => array( 'bg' => array( 'url' => $old ) ) ) ) ) ) );

et_test( 'usage: a URL with \\uXXXX escapes in page-builder JSON counts as used', function () use ( $src ) {
    $id2 = et_not_error( et_upload( $src, 'Только джейсон.jpg' ) );
    $p   = et_add_post( 'FX JSON', '' );
    update_post_meta( $p, '_elementor_data', wp_slash( wp_json_encode( array( 'url' => wp_get_attachment_url( $id2 ) ) ) ) );
    et_index_rebuild();
    et_eq( true, et_is_used( $id2 ) );
    et_assert( ERDO_Usage::name_appears_anywhere( $id2 ), 'strict name search misses it' );
} );

et_test( 'rename keeps non-Latin letters and updates plain, encoded and JSON-escaped links', function () use ( $id, $post, $enc2, $old, $all_ok, $enc ) {
    et_not_error( et_rename( $id, 'Рыжий кот' ) );
    et_eq( 'рыжий-кот.jpg', wp_basename( get_attached_file( $id ) ) );
    $all_ok( $id );
    et_assert( false !== strpos( rawurldecode( et_post_content( $post ) ), 'рыжий-кот.jpg' ), 'content' );
    et_assert( false !== strpos( rawurldecode( et_post_content( $enc2 ) ), 'рыжий-кот.jpg' ), 'encoded content' );
    $el = json_decode( get_post_meta( $post, '_elementor_data', true ), true );
    et_eq( wp_get_attachment_url( $id ), $el[0]['settings']['bg']['url'] ?? null, 'Elementor JSON' );
    $s = et_status( $enc( $old ) );
    et_eq( 301, $s['code'] ?? null, 'old URL' );
} );

et_test( 'rename: a Latin name for a non-Latin file works too', function () use ( $id, $all_ok ) {
    et_not_error( et_rename( $id, 'Ginger cat' ) );
    et_eq( 'ginger-cat.jpg', wp_basename( get_attached_file( $id ) ) );
    $all_ok( $id );
} );

et_test( 'scoring: a descriptive non-Latin file name passes, a number still fails', function () {
    foreach ( array( 'кот-на-крыше', 'σπίτι-στη-θάλασσα', '日本語-写真', '고양이-지붕' ) as $n ) {
        et_eq( true, ERDO_SEO::check_filename( $n )['pass'], $n );
    }
    et_eq( false, ERDO_SEO::check_filename( '20240101-123456' )['pass'] );
} );

et_test( 'update repairs images 3.0.0 saved as %d0%ba….jpg (404 on the site)', function () use ( $src, $all_ok ) {
    $dir = wp_upload_dir()['path'] . '/et' . wp_rand( 10000, 99999 );
    wp_mkdir_p( $dir );
    update_option( ET_FIXTURE_DIRS, array_merge( (array) get_option( ET_FIXTURE_DIRS, array() ), array( $dir ) ), false );
    copy( $src, "$dir/%d0%b4%d0%be%d0%bc.jpg" );
    $bid = et_add_attachment( "$dir/%d0%b4%d0%be%d0%bc.jpg", 'дом' );
    et_convert( $bid, 'webp' );
    $url = wp_get_attachment_url( $bid );
    et_eq( 404, et_status( $url )['code'] ?? null, 'precondition: broken before the repair' );
    $p = et_add_post( 'FX broken name', '<img class="wp-image-' . $bid . '" src="' . $url . '" alt=""><img src="' . str_replace( '.jpg', '-300x200.jpg', $url ) . '" alt="">' );
    et_upgrade_from( 7 );
    for ( $i = 0; $i < 5; $i++ ) {
        do_action( 'erdo_upgrade_task', 0 );
    }
    et_eq( 'дом.jpg', wp_basename( get_attached_file( $bid ) ) );
    $all_ok( $bid );
    et_assert( false !== strpos( rawurldecode( et_post_content( $p ) ), '/дом.jpg' ), 'content not updated' );
    et_assert( false !== strpos( rawurldecode( et_post_content( $p ) ), '/дом-300x200.jpg' ), 'sized link not updated' );
    et_assert_page_ok( $p, '', array( 'broken' ) );
} );

et_test( 'update drops sideways copies 3.0.0 made from un-rotated JPEGs', function () {
    $dir = wp_upload_dir()['path'] . '/et' . wp_rand( 10000, 99999 );
    wp_mkdir_p( $dir );
    update_option( ET_FIXTURE_DIRS, array_merge( (array) get_option( ET_FIXTURE_DIRS, array() ), array( $dir ) ), false );
    et_exif_jpeg( "$dir/sideways.jpg", 800, 500, 6 );
    $sid = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'sideways', 'post_status' => 'inherit' ), "$dir/sideways.jpg" );
    update_post_meta( $sid, ET_FIXTURE_META, 1 );
    wp_update_attachment_metadata( $sid, array( 'width' => 800, 'height' => 500, 'file' => _wp_relative_upload_path( "$dir/sideways.jpg" ), 'sizes' => array(), 'image_meta' => array( 'orientation' => '6' ) ) );
    et_convert( $sid, 'webp' );
    $rec = ERDO_Converter::record( $sid );
    unset( $rec['sig'] );
    update_post_meta( $sid, '_erdo_formats', $rec );
    update_option( 'erdo_auto_webp', 0 );
    et_upgrade_from( 7 );
    do_action( 'erdo_upgrade_task', 0 );
    update_option( 'erdo_auto_webp', 1 );
    et_assert( ! file_exists( "$dir/sideways.jpg.webp" ), 'old copy still served' );
    et_assert( in_array( $sid, array_map( 'intval', ERDO_Converter::pending_ids() ), true ), 'not offered for conversion' );
} );

et_test( 'link replacement: very long text without spaces is never emptied', function () {
    $up   = ERDO_References::uploads_path();
    $long = 'https://x' . $up . str_repeat( 'a', 300000 ) . ' <img src="' . $up . '2026/10/a.jpg">' . str_repeat( 'b/', 50000 );
    $out  = ERDO_References::replace_in_value( $long, function ( $rel ) {
        return '2026/10/a.jpg' === $rel ? '2026/10/b.jpg' : null;
    } );
    et_eq( strlen( $long ), strlen( (string) $out ) );
    et_assert( false !== strpos( $out, '2026/10/b.jpg' ), 'not replaced' );
} );

wp_delete_file( $src );
