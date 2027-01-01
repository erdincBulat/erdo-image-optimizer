<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ERDO_Encoder — WebP/AVIF kodlama motoru
 *
 * Tek bir dosyayı hedef formata kodlar; GD veya Imagick kullanır.
 * Sunucunun gerçekte neyi destekleyip desteklemediği function_exists()
 * ile değil, küçük bir deneme kodlamasıyla ölçülür — bazı sunucularda
 * imageavif() mevcut ama boş dosya üretiyor (core #60628, php #81217).
 */
class ERDO_Encoder {

    const CAPS_OPTION = 'erdo_encoder_caps';
    const FORMATS     = array( 'webp', 'avif' );

    /** Akıllı kalite: örnek blokların ortalama SSIM hedefi (gerçek fotoğraflarda WebP 80 ≈ 0,98). */
    const SMART_TARGET = 0.98;
    /** Akıllı kalitenin baktığı örnek: görselin dokuz yerinden 128 px'lik kareler, yan yana. */
    const TILE = 128;

    /* ------------------------------------------------------------------
       YETENEK TESPİTİ
    ------------------------------------------------------------------ */

    /**
     * array( 'webp' => array( 'gd' => bool, 'imagick' => bool, 'lossless' => bool, 'animated' => bool ), 'avif' => ... )
     * Sonuç PHP / eklenti sürümüne bağlı bir anahtarla saklanır; sunucu
     * güncellenince kendiliğinden yeniden ölçülür.
     */
    public static function capabilities( $refresh = false ) {
        $fingerprint = PHP_VERSION . '|' . ( function_exists( 'gd_info' ) ? ( gd_info()['GD Version'] ?? 'gd' ) : '-' ) . '|' . ( phpversion( 'imagick' ) ?: '-' );
        $stored      = get_option( self::CAPS_OPTION );

        if ( ! $refresh && is_array( $stored ) && ( $stored['fingerprint'] ?? '' ) === $fingerprint ) {
            return $stored['caps'];
        }

        $caps = array();
        foreach ( self::FORMATS as $fmt ) {
            $gd      = self::probe_gd( $fmt );
            $imagick = self::probe_imagick( $fmt );
            $caps[ $fmt ] = array(
                'gd'       => $gd,
                'imagick'  => $imagick,
                // GD'de gerçek lossless için IMG_WEBP_LOSSLESS (PHP 8.1+) gerekir.
                'lossless' => 'webp' === $fmt && ( $imagick || ( $gd && defined( 'IMG_WEBP_LOSSLESS' ) ) ),
                // GD animasyon yazamaz; animasyonlu GIF yalnızca Imagick ile korunur.
                'animated' => 'webp' === $fmt && $imagick,
            );
        }

        update_option( self::CAPS_OPTION, array( 'fingerprint' => $fingerprint, 'caps' => $caps ), false );
        return $caps;
    }

    public static function supports( $format ) {
        $caps = self::capabilities();
        return ! empty( $caps[ $format ]['gd'] ) || ! empty( $caps[ $format ]['imagick'] );
    }

    public static function supports_animated( $format ) {
        $caps = self::capabilities();
        return ! empty( $caps[ $format ]['animated'] );
    }

    private static function probe_gd( $format ) {
        $fn = 'image' . $format;
        if ( ! function_exists( $fn ) || ! function_exists( 'imagecreatetruecolor' ) ) {
            return false;
        }
        $im = imagecreatetruecolor( 8, 8 );
        imagefilledrectangle( $im, 0, 0, 7, 7, imagecolorallocate( $im, 200, 30, 30 ) );
        ob_start();
        $ok   = @$fn( $im, null, 80 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
        $data = ob_get_clean();
        self::free( $im );
        return $ok && self::sniff( $data ) === $format;
    }

    private static function probe_imagick( $format ) {
        if ( ! class_exists( 'Imagick' ) ) {
            return false;
        }
        try {
            if ( ! in_array( strtoupper( $format ), Imagick::queryFormats( strtoupper( $format ) ), true ) ) {
                return false;
            }
            $im = new Imagick();
            $im->newImage( 8, 8, 'red' );
            $im->setImageFormat( $format );
            $data = $im->getImageBlob();
            $im->clear();
            return self::sniff( $data ) === $format;
        } catch ( Exception $e ) {
            return false;
        }
    }

    /** PHP 8'de etkisiz, 8.5'te uyarı veren imagedestroy() yalnızca 7.4'te gerekir. */
    private static function free( $im ) {
        if ( PHP_VERSION_ID < 80000 ) {
            imagedestroy( $im ); // phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions, Generic.PHP.DeprecatedFunctions
        }
    }

    /** Dosya başlığından gerçek formatı okur: 'webp' | 'avif' | ''. */
    public static function sniff( $bytes ) {
        if ( strlen( $bytes ) < 16 ) {
            return '';
        }
        if ( 'RIFF' === substr( $bytes, 0, 4 ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
            return 'webp';
        }
        $brand = substr( $bytes, 4, 8 );
        if ( 'ftypavif' === $brand || 'ftypavis' === $brand ) {
            return 'avif';
        }
        return '';
    }

    /** Birden fazla kare içeren GIF mi? (Grafik kontrol uzantısı + görüntü tanımlayıcı sayısı) */
    public static function is_animated_gif( $path ) {
        $data = @file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
        if ( ! $data ) {
            return false;
        }
        return preg_match_all( '#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $data ) > 1;
    }

    /* ------------------------------------------------------------------
       KODLAMA
    ------------------------------------------------------------------ */

    /**
     * $src dosyasını $format olarak $dest'e yazar.
     *
     * $opts: quality (int, WebP ölçeğinde), lossless (bool, yalnızca WebP), smart (bool)
     * Döner: yazılan bayt sayısı | WP_Error ('unsupported', 'animated', 'encode_failed', 'read_failed')
     *
     * Çıktı önce geçici dosyaya yazılır ve doğrulandıktan sonra yerine
     * taşınır — ziyaretçiye hiçbir zaman yarım dosya sunulmaz.
     */
    public static function encode( $src, $dest, $format, array $opts = array() ) {
        $caps = self::capabilities();
        if ( empty( $caps[ $format ]['gd'] ) && empty( $caps[ $format ]['imagick'] ) ) {
            return new WP_Error( 'unsupported', sprintf( 'This server cannot encode %s.', strtoupper( $format ) ) );
        }

        $info = @getimagesize( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
        if ( ! $info ) {
            return new WP_Error( 'read_failed', __( 'Source image could not be read.', 'erdo-image-optimizer' ) );
        }
        wp_raise_memory_limit( 'image' );

        $mime     = $info['mime'];
        $animated = 'image/gif' === $mime && self::is_animated_gif( $src );

        if ( $animated && empty( $caps[ $format ]['animated'] ) ) {
            return new WP_Error( 'animated', /* translators: %s: image format (WEBP or AVIF) */
                sprintf( __( 'Animated GIF skipped: this server cannot write animated %s.', 'erdo-image-optimizer' ), strtoupper( $format ) ) );
        }

        $opts = wp_parse_args( $opts, array( 'quality' => 80, 'lossless' => false, 'smart' => false ) );
        $opts['lossless'] = $opts['lossless'] && ! empty( $caps[ $format ]['lossless'] );

        $use_imagick = ! empty( $caps[ $format ]['imagick'] ) && ( $animated || empty( $caps[ $format ]['gd'] ) || apply_filters( 'erdo_prefer_imagick', true ) );
        $tmp         = $dest . '.' . getmypid() . '.erdotmp'; // cron ve tarayıcı aynı görseli aynı anda kodlayabilir

        // Meta veri kopyaya taşınmaz; yön bilgisi bu yüzden piksellere uygulanır (tarayıcı orijinali öyle gösterir).
        $opts['orientation'] = 'image/jpeg' === $mime ? ERDO_Metadata::orientation( $src ) : 1;

        // Paylaşımlı sunucularda iş parçacığı sınırı dolunca Imagick'in AVIF kodlayıcısı ara sıra
        // hata verir ya da sessizce boş çıktı üretir: bir kez daha dene, yine olmazsa GD ile kodla.
        $engines = $use_imagick ? array( 'imagick', 'imagick' ) : array();
        if ( ! $animated && ! empty( $caps[ $format ]['gd'] ) ) {
            $engines[] = 'gd';
        }
        foreach ( $engines as $i => $engine ) {
            if ( 1 === $i && 'imagick' === $engine ) {
                usleep( 200000 );
            }
            $result = 'imagick' === $engine
                ? self::encode_imagick( $src, $tmp, $format, $opts, $animated )
                : self::encode_gd( $src, $tmp, $format, $mime, $opts );
            $result = is_wp_error( $result ) ? $result : self::check_output( $tmp, $format );
            if ( ! is_wp_error( $result ) ) {
                break;
            }
            if ( file_exists( $tmp ) ) {
                wp_delete_file( $tmp );
            }
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        if ( ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
            wp_delete_file( $tmp );
            return new WP_Error( 'encode_failed', /* translators: %s: file name */
                sprintf( __( 'Could not write %s', 'erdo-image-optimizer' ), wp_basename( $dest ) ) );
        }

        clearstatcache( true, $dest );
        return (int) filesize( $dest );
    }

    /** Yazılan dosya gerçekten istenen biçimde mi? true | WP_Error */
    private static function check_output( $tmp, $format ) {
        clearstatcache( true, $tmp );
        if ( ! file_exists( $tmp ) || filesize( $tmp ) < 16 ) {
            return new WP_Error( 'encode_failed', __( 'Encoder produced no output.', 'erdo-image-optimizer' ) );
        }
        $head = file_get_contents( $tmp, false, null, 0, 32 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        if ( self::sniff( $head ) !== $format ) {
            return new WP_Error( 'encode_failed', /* translators: %s: image format */
                sprintf( __( 'Encoder output is not valid %s.', 'erdo-image-optimizer' ), strtoupper( $format ) ) );
        }
        return true;
    }

    private static function encode_gd( $src, $tmp, $format, $mime, array $opts ) {
        switch ( $mime ) {
            case 'image/jpeg':
                $image = @imagecreatefromjpeg( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
                break;
            case 'image/png':
                $image = @imagecreatefrompng( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
                if ( $image ) {
                    imagepalettetotruecolor( $image );
                    imagealphablending( $image, false );
                    imagesavealpha( $image, true );
                }
                break;
            case 'image/gif':
                $gif = @imagecreatefromgif( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
                $image = false;
                if ( $gif ) {
                    // GIF'in şeffaflığını koru
                    $image = imagecreatetruecolor( imagesx( $gif ), imagesy( $gif ) );
                    imagealphablending( $image, false );
                    imagesavealpha( $image, true );
                    imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 255, 255, 255, 127 ) );
                    imagealphablending( $image, true );
                    imagecopy( $image, $gif, 0, 0, 0, 0, imagesx( $gif ), imagesy( $gif ) );
                    imagealphablending( $image, false );
                    self::free( $gif );
                }
                break;
            default:
                return new WP_Error( 'unsupported', /* translators: %s: MIME type */
                sprintf( __( 'Unsupported source type %s', 'erdo-image-optimizer' ), $mime ) );
        }

        if ( ! $image ) {
            return new WP_Error( 'read_failed', __( 'Source image could not be decoded.', 'erdo-image-optimizer' ) );
        }

        $image = self::orient_gd( $image, $opts['orientation'] );

        if ( $opts['lossless'] ) {
            $quality = IMG_WEBP_LOSSLESS;
        } else {
            $quality = self::format_quality( $format, $opts['smart'] ? self::smart_quality_gd( $image, $format, (int) $opts['quality'] ) : (int) $opts['quality'] );
        }

        $ok = ( 'avif' === $format )
            ? imageavif( $image, $tmp, $quality )
            : imagewebp( $image, $tmp, $quality );

        self::free( $image );
        return $ok ? true : new WP_Error( 'encode_failed', __( 'GD could not encode the image.', 'erdo-image-optimizer' ) );
    }

    /** EXIF yönünü piksellere uygular: 5–8 çeyrek dönüş, çift/tek sayılara göre ayna. */
    private static function orient_gd( $image, $o ) {
        if ( $o >= 5 ) {
            $turned = imagerotate( $image, 6 === $o ? 270 : 90, 0 );
            if ( ! $turned ) {
                return $image;
            }
            self::free( $image );
            $image = $turned;
        }
        $flip = array( 2 => IMG_FLIP_HORIZONTAL, 3 => IMG_FLIP_BOTH, 4 => IMG_FLIP_VERTICAL, 5 => IMG_FLIP_VERTICAL, 7 => IMG_FLIP_HORIZONTAL );
        if ( isset( $flip[ $o ] ) ) {
            imageflip( $image, $flip[ $o ] );
        }
        return $image;
    }

    private static function encode_imagick( $src, $tmp, $format, array $opts, $animated ) {
        try {
            $im = new Imagick( $src );
            if ( $animated ) {
                $im = $im->coalesceImages();
            }

            // Renk profilini (ICC) koru, diğer metadata'yı (EXIF/GPS) at.
            $icc = null;
            try {
                $profiles = $im->getImageProfiles( 'icc', true );
                $icc      = $profiles['icc'] ?? null;
            } catch ( Exception $e ) {
                $icc = null;
            }

            $o = $opts['orientation'];
            if ( $o >= 5 ) {
                $im->rotateImage( 'black', 6 === $o ? 90 : -90 );
                $im->setImagePage( 0, 0, 0, 0 );
            }
            if ( in_array( $o, array( 3, 4, 5 ), true ) ) {
                $im->flipImage(); // dikey
            }
            if ( in_array( $o, array( 2, 3, 7 ), true ) ) {
                $im->flopImage(); // yatay
            }

            $quality = (int) $opts['quality'];
            if ( $opts['smart'] && ! $opts['lossless'] && ! $animated ) {
                $quality = self::smart_quality_imagick( $im, $format, $quality );
            }
            $quality = self::format_quality( $format, $quality );
            // WebP görselin, AVIF (HEIC kodlayıcı) ise nesnenin kalite değerini okur: ikisi de verilir.
            $im->setCompressionQuality( $quality );

            foreach ( $im as $frame ) {
                $frame->setImageFormat( $format );
                $frame->stripImage();
                $frame->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
                if ( $icc ) {
                    $frame->profileImage( 'icc', $icc );
                }
                if ( $opts['lossless'] ) {
                    $frame->setOption( 'webp:lossless', 'true' );
                } else {
                    $frame->setImageCompressionQuality( $quality );
                }
            }

            $ok = $animated ? $im->writeImages( $format . ':' . $tmp, true ) : $im->writeImage( $format . ':' . $tmp );
            $im->clear();
            return $ok ? true : new WP_Error( 'encode_failed', __( 'Imagick could not encode the image.', 'erdo-image-optimizer' ) );
        } catch ( Exception $e ) {
            return new WP_Error( 'encode_failed', 'Imagick: ' . $e->getMessage() );
        }
    }

    /* ------------------------------------------------------------------
       KALİTE
    ------------------------------------------------------------------ */

    /**
     * Ayarlardaki kalite WebP ölçeğindedir. Aynı sayı AVIF'te çok daha yüksek kalite
     * demektir: 3.0.0'da AVIF bu yüzden her seferinde WebP'den büyük çıkıp atılıyordu.
     * Gerçek fotoğraflarda aynı SSIM: 60 → 47, 80 → 62, 90 → 78.
     */
    public static function format_quality( $format, $quality ) {
        $quality = max( 1, min( 100, (int) $quality ) );
        if ( 'avif' !== $format ) {
            return $quality;
        }
        return (int) round( $quality <= 80 ? 2 + 0.75 * $quality : 62 + 1.6 * ( $quality - 80 ) );
    }

    /**
     * 50–85 arasında, örneğin orijinale yeterince benzediği en düşük kalite (WebP ölçeğinde).
     * $render( int $kalite ): örneği kodlayıp geri okur, parlaklık bloklarını ya da null döndürür.
     */
    private static function smart_quality( array $reference, callable $render, $fallback ) {
        $lo = 0;
        $hi = 7;
        while ( $lo < $hi ) {
            $mid    = ( $lo + $hi ) >> 1;
            $blocks = $render( 50 + 5 * $mid );
            if ( ! $blocks || count( $blocks ) !== count( $reference ) ) {
                return $fallback;
            }
            if ( self::ssim( $reference, $blocks ) >= self::SMART_TARGET ) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }
        return 50 + 5 * $lo;
    }

    /** Örnek kareler: array( x, y, genişlik, yükseklik ). Küçük görselin tamamı tek karedir. */
    private static function sample_tiles( $w, $h ) {
        $t = self::TILE;
        if ( $w * $h <= 9 * $t * $t ) {
            return array( array( 0, 0, $w, $h ) );
        }
        if ( $w < $t || $h < $t ) { // çok ince uzun şerit: ortası
            $cw = min( $w, intdiv( 9 * $t * $t, $h ) );
            $ch = min( $h, intdiv( 9 * $t * $t, $w ) );
            return array( array( intdiv( $w - $cw, 2 ), intdiv( $h - $ch, 2 ), $cw, $ch ) );
        }
        $tiles = array();
        foreach ( array( 0.1, 0.5, 0.9 ) as $fy ) {
            foreach ( array( 0.1, 0.5, 0.9 ) as $fx ) {
                $tiles[] = array( (int) ( ( $w - $t ) * $fx ), (int) ( ( $h - $t ) * $fy ), $t, $t );
            }
        }
        return $tiles;
    }

    private static function smart_quality_gd( $image, $format, $fallback ) {
        $tiles  = self::sample_tiles( imagesx( $image ), imagesy( $image ) );
        $w      = array_sum( array_column( $tiles, 2 ) );
        $h      = $tiles[0][3];
        $sample = imagecreatetruecolor( $w, $h );
        imagefill( $sample, 0, 0, imagecolorallocate( $sample, 255, 255, 255 ) ); // saydam alanlar düz zemin sayılır
        $x = 0;
        foreach ( $tiles as $t ) {
            imagecopy( $sample, $image, $x, 0, $t[0], $t[1], $t[2], $t[3] );
            $x += $t[2];
        }

        $read = function ( $im ) use ( $w, $h ) {
            return self::blocks( $w, $h, function ( $x, $y ) use ( $im ) {
                $c = imagecolorat( $im, $x, $y );
                return ( 77 * ( ( $c >> 16 ) & 255 ) + 150 * ( ( $c >> 8 ) & 255 ) + 29 * ( $c & 255 ) ) >> 8;
            } );
        };
        $best = self::smart_quality( $read( $sample ), function ( $q ) use ( $sample, $format, $read ) {
            ob_start();
            $fn = 'image' . $format;
            $fn( $sample, null, self::format_quality( $format, $q ) );
            $blob = ob_get_clean();
            $back = '' === $blob ? false : @imagecreatefromstring( $blob ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
            if ( ! $back ) {
                return null;
            }
            imagepalettetotruecolor( $back );
            $blocks = $read( $back );
            self::free( $back );
            return $blocks;
        }, $fallback );
        self::free( $sample );
        return $best;
    }

    private static function smart_quality_imagick( Imagick $im, $format, $fallback ) {
        try {
            $tiles = self::sample_tiles( $im->getImageWidth(), $im->getImageHeight() );
            $row   = new Imagick();
            foreach ( $tiles as $t ) {
                $part = $im->getImageRegion( $t[2], $t[3], $t[0], $t[1] );
                $part->setImagePage( 0, 0, 0, 0 );
                $part->setImageBackgroundColor( 'white' );
                $part->setImageAlphaChannel( Imagick::ALPHACHANNEL_REMOVE );
                $row->addImage( $part );
            }
            $row->resetIterator();
            $sample = $row->appendImages( false );
            $sample->stripImage();
            $w = $sample->getImageWidth();
            $h = $sample->getImageHeight();

            $read = function ( Imagick $i ) use ( $w, $h ) {
                $px = $i->exportImagePixels( 0, 0, $w, $h, 'I', Imagick::PIXEL_CHAR );
                return self::blocks( $w, $h, function ( $x, $y ) use ( $px, $w ) {
                    return $px[ $y * $w + $x ] & 255;
                } );
            };
            $best = self::smart_quality( $read( $sample ), function ( $q ) use ( $sample, $format, $read ) {
                $try = clone $sample;
                $try->setImageFormat( $format );
                $try->setCompressionQuality( self::format_quality( $format, $q ) );
                $try->setImageCompressionQuality( self::format_quality( $format, $q ) );
                $back = new Imagick();
                $back->readImageBlob( $try->getImageBlob() );
                $blocks = $read( $back );
                $try->clear();
                $back->clear();
                return $blocks;
            }, $fallback );
            $row->clear();
            $sample->clear();
            return $best;
        } catch ( Exception $e ) {
            return $fallback;
        }
    }

    /** 16 pikselde bir 8x8 blok: array( array( 64 parlaklık değeri ), … ). Çok küçük görselde tek blok. */
    private static function blocks( $w, $h, callable $pixel ) {
        $bw  = min( 8, $w );
        $bh  = min( 8, $h );
        $out = array();
        for ( $y = 0; $y + $bh <= $h; $y += 16 ) {
            for ( $x = 0; $x + $bw <= $w; $x += 16 ) {
                $b = array();
                for ( $j = 0; $j < $bh; $j++ ) {
                    for ( $i = 0; $i < $bw; $i++ ) {
                        $b[] = $pixel( $x + $i, $y + $j );
                    }
                }
                $out[] = $b;
            }
        }
        return $out;
    }

    /** Blokların ortalama yapısal benzerliği (1 = aynı). */
    private static function ssim( array $a, array $b ) {
        $sum = 0;
        foreach ( $a as $k => $p ) {
            $q  = $b[ $k ];
            $n  = count( $p );
            $sa = 0;
            $sb = 0;
            $aa = 0;
            $bb = 0;
            $ab = 0;
            for ( $i = 0; $i < $n; $i++ ) {
                $x   = $p[ $i ];
                $y   = $q[ $i ];
                $sa += $x;
                $sb += $y;
                $aa += $x * $x;
                $bb += $y * $y;
                $ab += $x * $y;
            }
            $ma   = $sa / $n;
            $mb   = $sb / $n;
            $va   = $aa / $n - $ma * $ma;
            $vb   = $bb / $n - $mb * $mb;
            $cov  = $ab / $n - $ma * $mb;
            $sum += ( ( 2 * $ma * $mb + 6.5025 ) * ( 2 * $cov + 58.5225 ) ) / ( ( $ma * $ma + $mb * $mb + 6.5025 ) * ( $va + $vb + 58.5225 ) );
        }
        return $sum / max( 1, count( $a ) );
    }
}
