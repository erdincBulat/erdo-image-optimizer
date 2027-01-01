<?php
/**
 * Encoder quality, animation, EXIF (PLAN-3.1 B2-B7, B10, B11), with GD and Imagick.
 */

$caps = ERDO_Encoder::capabilities( true );
$tmp  = trailingslashit( wp_upload_dir()['path'] ) . 'et-enc' . wp_rand( 1000, 9999 );
wp_mkdir_p( $tmp );
update_option( ET_FIXTURE_DIRS, array_merge( (array) get_option( ET_FIXTURE_DIRS, array() ), array( $tmp ) ), false );
et_options( array( 'erdo_quality' => 80, 'erdo_lossless' => 0, 'erdo_smart_quality' => 0, 'erdo_remove_exif' => 0, 'erdo_auto_webp' => 0, 'erdo_max_width' => 0, 'erdo_auto_sanitize' => 0 ) );

/** Runs $fn once per library that can write $format. */
$each_engine = function ( $format, callable $fn ) use ( $caps ) {
    $ran = 0;
    foreach ( array( 'gd', 'imagick' ) as $engine ) {
        if ( empty( $caps[ $format ][ $engine ] ) ) {
            continue;
        }
        $pick = function () use ( $engine ) {
            return 'imagick' === $engine;
        };
        add_filter( 'erdo_prefer_imagick', $pick, 99 );
        try {
            $fn( $engine );
        } finally {
            remove_filter( 'erdo_prefer_imagick', $pick, 99 );
        }
        $ran++;
    }
    if ( ! $ran ) {
        et_skip( "no $format encoder here" );
    }
};

// A real photo when the default theme has one: synthetic noise does not behave like a photo in AVIF.
$photo = "$tmp/photo.jpg";
$webp  = get_theme_root() . '/twentytwentyfour/assets/images/building-exterior.webp';
$real  = file_exists( $webp );
$im    = $real ? imagescale( imagecreatefromwebp( $webp ), 1400 ) : et_noise( 1400, 900, 7 );
imagejpeg( $im, $photo, 88 );
$smooth = "$tmp/smooth.jpg";
$g      = imagecreatetruecolor( 900, 600 );
for ( $y = 0; $y < 600; $y++ ) {
    imageline( $g, 0, $y, 899, $y, imagecolorallocate( $g, 40 + intdiv( $y, 5 ), 90 + intdiv( $y, 8 ), 200 - intdiv( $y, 6 ) ) );
}
imagejpeg( $g, $smooth, 92 );

$size = function ( $src, $format, $opts ) use ( $tmp ) {
    $out   = "$tmp/out-" . wp_rand() . ".$format";
    $bytes = et_not_error( et_encode( $src, $out, $format, $opts ) );
    wp_delete_file( $out );
    return $bytes;
};

foreach ( array( 'webp', 'avif' ) as $format ) {
    et_test( "$format: the quality setting changes the file size", function () use ( $each_engine, $size, $photo, $format ) {
        $each_engine( $format, function ( $engine ) use ( $size, $photo, $format ) {
            $low  = $size( $photo, $format, array( 'quality' => 40 ) );
            $high = $size( $photo, $format, array( 'quality' => 90 ) );
            et_assert( $high > $low * 1.3, "$engine: q40=$low q90=$high" );
        } );
    } );

    et_test( "$format: smart quality saves on a smooth image, and differs per image", function () use ( $each_engine, $size, $smooth, $photo, $format, $real ) {
        $each_engine( $format, function ( $engine ) use ( $size, $smooth, $photo, $format, $real ) {
            $fixed = $size( $smooth, $format, array( 'quality' => 80 ) );
            $smart = $size( $smooth, $format, array( 'quality' => 80, 'smart' => true ) );
            et_assert( $smart < $fixed, "$engine: smart=$smart q80=$fixed" );
            if ( ! $real ) {
                return; // flat synthetic shapes need no more than the lowest quality
            }
            $max = $size( $photo, $format, array( 'quality' => 92 ) );
            $min = $size( $photo, $format, array( 'quality' => 45 ) );
            $s   = $size( $photo, $format, array( 'quality' => 80, 'smart' => true ) );
            et_assert( $s > $min && $s < $max, "$engine photo: q45=$min smart=$s q92=$max" );
        } );
    } );
}

et_test( 'AVIF + WebP at the same quality setting: the AVIF is the smaller file', function () use ( $caps, $size, $photo ) {
    if ( empty( $caps['avif']['gd'] ) && empty( $caps['avif']['imagick'] ) ) {
        et_skip( 'no AVIF encoder here' );
    }
    foreach ( array( 60, 80, 90 ) as $q ) {
        $a = $size( $photo, 'avif', array( 'quality' => $q ) );
        $w = $size( $photo, 'webp', array( 'quality' => $q ) );
        et_assert( $a < $w, "q$q avif=$a webp=$w" );
    }
} );

et_test( 'images whose AVIF was dropped by 3.0.0 are offered for conversion again, once', function () use ( $caps, $photo, $tmp ) {
    if ( empty( $caps['avif']['gd'] ) && empty( $caps['avif']['imagick'] ) ) {
        et_skip( 'no AVIF encoder here' );
    }
    copy( $photo, "$tmp/old-avif.jpg" );
    $id = et_add_attachment( "$tmp/old-avif.jpg", 'old avif' );
    et_convert( $id, 'webp' );
    // What 3.0.0 stored: WebP kept, every AVIF "larger".
    $rec = ERDO_Converter::record( $id );
    unset( $rec['sig'] );
    $rec['larger']['avif'] = array_map( 'wp_basename', et_served_files( $id ) );
    update_post_meta( $id, '_erdo_formats', $rec );
    update_option( 'erdo_convert_format', 'both' );
    et_assert( in_array( $id, array_map( 'intval', ERDO_Converter::pending_ids() ), true ), 'not offered again' );
    et_eq( 'ok', et_convert( $id, 'both' ) );
    et_assert( file_exists( "$tmp/old-avif.jpg.avif" ), 'no AVIF after converting again' );
    et_assert( ! in_array( $id, array_map( 'intval', ERDO_Converter::pending_ids() ), true ), 'still offered after converting' );
} );

/* --- Animated GIF ------------------------------------------------------ */
et_test( 'animated GIF in "AVIF + WebP" mode becomes an animated WebP, without a still AVIF', function () use ( $caps, $tmp ) {
    if ( empty( $caps['webp']['animated'] ) ) {
        et_skip( 'needs Imagick' );
    }
    $gif = "$tmp/anim.gif";
    $a   = new Imagick();
    for ( $i = 0; $i < 6; $i++ ) {
        $f = new Imagick();
        $f->newPseudoImage( 300, 200, 'plasma:fractal' );
        $f->setImageFormat( 'gif' );
        $f->setImageDelay( 20 );
        $a->addImage( $f );
    }
    $a->writeImages( "gif:$gif", true );
    $id = et_add_attachment( $gif, 'anim both' );
    et_eq( 'ok', et_convert( $id, 'both' ) );
    et_assert( file_exists( "$gif.webp" ), 'no WebP copy' );
    et_assert( false !== strpos( file_get_contents( "$gif.webp" ), 'ANIM' ), 'animation lost' ); // phpcs:ignore
    foreach ( et_modern_files( $id ) as $f ) {
        et_assert( '.avif' !== substr( $f, -5 ), 'still AVIF written: ' . basename( $f ) );
    }
} );

/* --- EXIF orientation -------------------------------------------------- */
et_test( 'EXIF orientation: the copy looks the way browsers show the original (all 8 values)', function () use ( $each_engine, $tmp ) {
    // Corner that holds the stored top-left pixel, per the EXIF spec.
    $corner = array( 1 => 'tl', 2 => 'tr', 3 => 'br', 4 => 'bl', 5 => 'tl', 6 => 'tr', 7 => 'br', 8 => 'bl' );
    $each_engine( 'webp', function ( $engine ) use ( $corner, $tmp ) {
        foreach ( $corner as $o => $want ) {
            $src = "$tmp/o$o.jpg";
            et_exif_jpeg( $src, 160, 96, $o );
            $out = "$src.$engine.webp";
            et_not_error( et_encode( $src, $out, 'webp', array( 'quality' => 90 ) ) );
            $im = imagecreatefromwebp( $out );
            $w  = imagesx( $im );
            $h  = imagesy( $im );
            et_eq( $o >= 5 ? '96x160' : '160x96', "{$w}x{$h}", "$engine orientation $o size" );
            $found = '';
            foreach ( array( 'tl' => array( 8, 8 ), 'tr' => array( $w - 9, 8 ), 'bl' => array( 8, $h - 9 ), 'br' => array( $w - 9, $h - 9 ) ) as $k => $p ) {
                $c = imagecolorat( $im, $p[0], $p[1] );
                if ( ( ( $c >> 16 ) & 255 ) > 150 && ( $c & 255 ) < 110 ) {
                    $found .= $k;
                }
            }
            et_eq( $want, $found, "$engine orientation $o red corner" );
        }
    } );
} );

/* --- EXIF removal ------------------------------------------------------ */
$has_secret = function ( $file ) {
    return false !== strpos( file_get_contents( $file ), 'ERDOSECRETCAM' ); // phpcs:ignore
};

et_test( 'remove EXIF: main file, every size and the full-size original are cleaned', function () use ( $tmp, $has_secret ) {
    $src = "$tmp/big-src.jpg";
    et_exif_jpeg( $src, 3000, 2000, 1 );
    et_assert( $has_secret( $src ), 'fixture has no camera data' );
    update_option( 'erdo_remove_exif', 1 );
    $id = et_not_error( et_upload( $src, 'exif-big.jpg' ) );
    update_option( 'erdo_remove_exif', 0 );
    $files = et_attachment_files( $id );
    et_assert( count( $files ) > 3, 'too few files: ' . count( $files ) );
    $orig = wp_get_original_image_path( $id );
    et_assert( $orig && $orig !== get_attached_file( $id ), 'no -scaled copy was made' );
    $dirty = array_filter( array_unique( array_merge( $files, array( $orig ) ) ), $has_secret );
    et_assert( ! $dirty, 'camera data left in: ' . implode( ', ', array_map( 'basename', $dirty ) ) );
    $meta = wp_get_attachment_metadata( $id );
    clearstatcache();
    et_eq( filesize( get_attached_file( $id ) ), (int) $meta['filesize'], 'stored file size' );
} );

et_test( 'remove EXIF: pixels, colour profile and orientation of the original are kept', function () use ( $tmp, $has_secret ) {
    $src = "$tmp/rot-src.jpg";
    et_exif_jpeg( $src, 1200, 800, 6 );
    $icc = "ICC_PROFILE\0\x01\x01" . str_repeat( 'p', 64 );
    $jpg = file_get_contents( $src ); // phpcs:ignore
    file_put_contents( $src, substr( $jpg, 0, 2 ) . "\xFF\xE2" . pack( 'n', strlen( $icc ) + 2 ) . $icc . substr( $jpg, 2 ) ); // phpcs:ignore
    $before = imagecreatefromjpeg( $src );
    update_option( 'erdo_remove_exif', 1 );
    $id = et_not_error( et_upload( $src, 'exif-rot.jpg' ) );
    update_option( 'erdo_remove_exif', 0 );
    $orig = wp_get_original_image_path( $id );
    et_assert( ! $has_secret( $orig ), 'camera data left' );
    et_eq( 6, (int) ( exif_read_data( $orig )['Orientation'] ?? 0 ), 'orientation of the original' );
    et_assert( false !== strpos( file_get_contents( $orig ), 'ICC_PROFILE' ), 'colour profile lost' ); // phpcs:ignore
    $after = imagecreatefromjpeg( $orig );
    for ( $i = 0; $i < 300; $i++ ) {
        $x = ( $i * 37 ) % 1200;
        $y = ( $i * 53 ) % 800;
        et_eq( imagecolorat( $before, $x, $y ), imagecolorat( $after, $x, $y ), "pixel $x,$y re-encoded" );
    }
} );

et_test( 'remove EXIF: PNG and WebP text/EXIF chunks go, the image still decodes', function () use ( $tmp, $has_secret ) {
    $chunk = function ( $type, $data ) {
        return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
    };
    $im = et_noise( 200, 120, 3, true );
    imagepng( $im, "$tmp/meta.png" );
    $png = file_get_contents( "$tmp/meta.png" ); // phpcs:ignore
    file_put_contents( "$tmp/meta.png", substr( $png, 0, 33 ) . $chunk( 'tEXt', "Make\0ERDOSECRETCAM" ) . substr( $png, 33 ) ); // phpcs:ignore
    imagewebp( $im, "$tmp/meta.webp", 80 );
    $w    = file_get_contents( "$tmp/meta.webp" ); // phpcs:ignore
    $body = substr( $w, 12 );
    if ( 'VP8X' === substr( $body, 0, 4 ) ) {
        $body[8] = chr( ord( $body[8] ) | 0x08 );
        $exif    = 'ERDOSECRETCAM!';
        $body   .= 'EXIF' . pack( 'V', strlen( $exif ) ) . $exif;
        file_put_contents( "$tmp/meta.webp", 'RIFF' . pack( 'V', strlen( $body ) + 4 ) . 'WEBP' . $body ); // phpcs:ignore
    }
    update_option( 'erdo_remove_exif', 1 );
    $ids = array( et_not_error( et_upload( "$tmp/meta.png", 'exif-meta.png' ) ), et_not_error( et_upload( "$tmp/meta.webp", 'exif-meta.webp' ) ) );
    update_option( 'erdo_remove_exif', 0 );
    foreach ( $ids as $id ) {
        $f = get_attached_file( $id );
        et_assert( ! $has_secret( $f ), 'metadata left in ' . basename( $f ) );
        $d = imagecreatefromstring( file_get_contents( $f ) ); // phpcs:ignore
        et_eq( 200, imagesx( $d ) );
    }
} );

et_test( 'remove EXIF: an animated GIF is left alone', function () use ( $tmp ) {
    file_put_contents( "$tmp/a.gif", et_animated_gif_bytes() ); // phpcs:ignore
    update_option( 'erdo_remove_exif', 1 );
    $id = et_not_error( et_upload( "$tmp/a.gif", 'exif-anim.gif' ) );
    update_option( 'erdo_remove_exif', 0 );
    et_eq( md5_file( "$tmp/a.gif" ), md5_file( get_attached_file( $id ) ), 'GIF rewritten' );
} );

et_test( 'remove EXIF: a damaged JPEG is not rewritten', function () use ( $tmp ) {
    $f = "$tmp/broken.jpg";
    et_exif_jpeg( $f, 300, 200, 1 );
    file_put_contents( $f, substr( file_get_contents( $f ), 0, 90 ) ); // phpcs:ignore
    $md5 = md5_file( $f );
    ERDO_Metadata::strip( $f );
    et_eq( $md5, md5_file( $f ) );
} );

et_test( 'encoding raises no PHP notices or deprecations', function () use ( $each_engine, $tmp, $photo ) {
    $seen = array();
    set_error_handler( function ( $no, $msg ) use ( &$seen ) {
        if ( error_reporting() & $no ) { // phpcs:ignore
            $seen[] = $msg;
        }
        return true;
    } );
    try {
        $each_engine( 'webp', function () use ( $tmp, $photo ) {
            et_encode( $photo, "$tmp/n.webp", 'webp', array( 'smart' => true ) );
        } );
        ERDO_Encoder::capabilities( true );
    } finally {
        restore_error_handler();
    }
    et_eq( array(), $seen );
} );
