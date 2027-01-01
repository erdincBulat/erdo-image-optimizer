<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ERDO_Metadata — EXIF yönü ve kamera/GPS verisinin temizlenmesi
 *
 * JPEG, PNG ve WebP'de veri yeniden kodlanmadan, yalnızca meta veri bölümleri
 * çıkarılarak temizlenir: pikseller, kalite, renk profili (ICC) ve animasyon
 * aynen kalır. Yön bilgisi 1'den farklıysa tek başına geri yazılır, yoksa görsel
 * yan dönerdi. Çözümlenemeyen (bozuk) dosyaya dokunulmaz.
 */
class ERDO_Metadata {

    /** JPEG'in EXIF yönü (1–8); bilgi yoksa 1. exif eklentisi gerekmez. */
    public static function orientation( $path ) {
        // EXIF, dosya başındaki en fazla 64 KB'lık bölümlerden birindedir.
        $d = (string) @file_get_contents( $path, false, null, 0, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
        if ( "\xFF\xD8" !== substr( $d, 0, 2 ) ) {
            return 1;
        }
        $pos = 2;
        while ( isset( $d[ $pos + 3 ] ) && "\xFF" === $d[ $pos ] ) {
            $marker = ord( $d[ $pos + 1 ] );
            if ( 0xFF === $marker ) {
                $pos++;
                continue;
            }
            if ( 0xDA === $marker || 0xD9 === $marker ) {
                break;
            }
            $len = unpack( 'n', $d, $pos + 2 )[1];
            if ( 0xE1 === $marker && "Exif\0\0" === substr( $d, $pos + 4, 6 ) ) {
                return self::tiff_orientation( substr( $d, $pos + 10, $len - 8 ) );
            }
            $pos += 2 + $len;
        }
        return 1;
    }

    /**
     * Dosyadaki kamera/GPS/metin verisini siler. Döner: true = dosya değişti,
     * false = silinecek bir şey yok, tür desteklenmiyor ya da dosya okunamadı.
     */
    public static function strip( $path ) {
        if ( ! $path || ! is_file( $path ) || ! ERDO_References::in_uploads( $path ) ) {
            return false;
        }
        $d = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
        if ( "\xFF\xD8" === substr( $d, 0, 2 ) ) {
            $new = self::strip_jpeg( $d );
        } elseif ( "\x89PNG\r\n\x1a\n" === substr( $d, 0, 8 ) ) {
            $new = self::strip_png( $d );
        } elseif ( 'RIFF' === substr( $d, 0, 4 ) && 'WEBP' === substr( $d, 8, 4 ) ) {
            $new = self::strip_webp( $d );
        } elseif ( 'ftypavif' === substr( $d, 4, 8 ) ) {
            return self::strip_avif( $path );
        } else {
            return false; // GIF: EXIF taşımaz; yeniden yazmak animasyonu bozar.
        }
        if ( null === $new || $new === $d ) {
            return false;
        }

        $tmp = $path . '.' . getmypid() . '.erdotmp';
        if ( strlen( $new ) !== @file_put_contents( $tmp, $new ) || ! @getimagesize( $tmp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
            file_exists( $tmp ) && wp_delete_file( $tmp );
            return false;
        }
        @chmod( $tmp, fileperms( $path ) & 0777 ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
        if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
            wp_delete_file( $tmp );
            return false;
        }
        clearstatcache( true, $path );
        return true;
    }

    /* ------------------------------------------------------------------
       BİÇİMLER — null: dosya beklenen yapıda değil, dokunma
    ------------------------------------------------------------------ */

    private static function strip_jpeg( $d ) {
        $head   = '';   // JFIF, varsa en başta kalmalı
        $out    = '';
        $orient = 1;
        $pos    = 2;
        $end    = false;
        $scan   = false;
        while ( isset( $d[ $pos + 1 ] ) ) {
            if ( "\xFF" !== $d[ $pos ] ) {
                return null;
            }
            $marker = ord( $d[ $pos + 1 ] );
            if ( 0xFF === $marker ) {
                $pos++;
                continue;
            }
            if ( 0xD9 === $marker ) {
                $end = true; // sonrası (gömülü önizleme, hareketli fotoğraf) kendi EXIF'ini taşıyabilir: atılır
                break;
            }
            if ( ! isset( $d[ $pos + 3 ] ) ) {
                return null;
            }
            $len = unpack( 'n', $d, $pos + 2 )[1];
            $seg = substr( $d, $pos, 2 + $len );
            if ( $len < 2 || strlen( $seg ) !== 2 + $len ) {
                return null;
            }
            $pos += 2 + $len;

            if ( 0xDA === $marker ) {
                $scan = true;
                // Sıkıştırılmış veri: FF'den sonra 00, RSTn ya da FF gelmeyen ilk yer sonraki işarettir.
                $found = preg_match( '/\xFF[^\x00\xD0-\xD7\xFF]/', $d, $m, PREG_OFFSET_CAPTURE, $pos );
                if ( ! $found ) {
                    return null;
                }
                $out .= $seg . substr( $d, $pos, $m[0][1] - $pos );
                $pos  = $m[0][1];
                continue;
            }

            $body = substr( $seg, 4, 12 );
            if ( 0xE0 === $marker && 0 === strpos( $body, "JFIF\0" ) ) {
                $head .= $seg;
            } elseif ( 0xE1 === $marker && 0 === strpos( $body, "Exif\0\0" ) ) {
                $orient = 1 === $orient ? self::tiff_orientation( substr( $seg, 10 ) ) : $orient;
            } elseif ( ( $marker < 0xE0 || $marker > 0xEF ) && 0xFE !== $marker ) {
                $out .= $seg; // tablolar, çerçeve
            } elseif ( 0xEE === $marker || ( 0xE2 === $marker && 0 === strpos( $body, 'ICC_PROFILE' ) ) ) {
                $out .= $seg; // Adobe renk dönüşümü ve ICC profili: renkler için gerekli
            }
        }
        if ( ! $end || ! $scan ) {
            return null;
        }
        if ( $orient > 1 ) {
            $exif  = "Exif\0\0" . self::tiff( $orient );
            $head .= "\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif;
        }
        return "\xFF\xD8" . $head . $out . "\xFF\xD9";
    }

    private static function strip_png( $d ) {
        $out    = substr( $d, 0, 8 );
        $pos    = 8;
        $orient = 1;
        while ( isset( $d[ $pos + 11 ] ) ) {
            $len   = unpack( 'N', $d, $pos )[1];
            $type  = substr( $d, $pos + 4, 4 );
            $chunk = substr( $d, $pos, 12 + $len );
            if ( strlen( $chunk ) !== 12 + $len ) {
                return null;
            }
            $pos += 12 + $len;
            if ( 'eXIf' === $type ) {
                $orient = self::tiff_orientation( substr( $chunk, 8, $len ) );
                if ( $orient > 1 ) {
                    $tiff = self::tiff( $orient );
                    $out .= pack( 'N', strlen( $tiff ) ) . 'eXIf' . $tiff . pack( 'N', crc32( 'eXIf' . $tiff ) );
                }
            } elseif ( ! in_array( $type, array( 'tEXt', 'zTXt', 'iTXt', 'tIME' ), true ) ) {
                $out .= $chunk;
            }
            if ( 'IEND' === $type ) {
                return $out;
            }
        }
        return null;
    }

    private static function strip_webp( $d ) {
        $out    = '';
        $pos    = 12;
        $total  = strlen( $d );
        $orient = 1;
        $vp8x   = null;
        while ( $pos + 8 <= $total ) {
            $type  = substr( $d, $pos, 4 );
            $len   = unpack( 'V', $d, $pos + 4 )[1];
            $chunk = substr( $d, $pos, 8 + $len );
            if ( strlen( $chunk ) !== 8 + $len ) {
                return null;
            }
            $pos += 8 + $len + ( $len & 1 );
            if ( 'EXIF' === $type ) {
                $orient = self::tiff_orientation( preg_replace( '/^Exif\x00\x00/', '', substr( $chunk, 8 ) ) );
            } elseif ( 'XMP ' !== $type ) {
                if ( 'VP8X' === $type ) {
                    $vp8x = strlen( $out );
                }
                $out .= $chunk . ( $len & 1 ? "\0" : '' );
            }
        }
        if ( null === $vp8x ) {
            return null; // basit WebP meta veri taşıyamaz
        }
        $flags = ord( $out[ $vp8x + 8 ] ) & ~0x0C; // EXIF ve XMP bayrakları
        if ( $orient > 1 ) {
            $tiff   = self::tiff( $orient );
            $out   .= 'EXIF' . pack( 'V', strlen( $tiff ) ) . $tiff;
            $flags |= 0x08;
        }
        $out[ $vp8x + 8 ] = chr( $flags );
        return 'RIFF' . pack( 'V', strlen( $out ) + 4 ) . 'WEBP' . $out;
    }

    /** AVIF'in kutu yapısı düzenlenmez; Imagick varsa yüksek kalitede yeniden yazılır. */
    private static function strip_avif( $path ) {
        if ( ! ERDO_Encoder::capabilities()['avif']['imagick'] ) {
            return false;
        }
        $tmp = $path . '.' . getmypid() . '.erdotmp';
        try {
            $im = new Imagick( $path );
            if ( ! array_intersect( (array) $im->getImageProfiles( '*', false ), array( 'exif', 'xmp', 'iptc' ) ) ) {
                $im->clear();
                return false;
            }
            $icc = $im->getImageProfiles( 'icc', true );
            $im->stripImage();
            if ( ! empty( $icc['icc'] ) ) {
                $im->profileImage( 'icc', $icc['icc'] );
            }
            $im->setCompressionQuality( 85 );
            $im->setImageCompressionQuality( 85 );
            $ok = $im->writeImage( 'avif:' . $tmp );
            $im->clear();
        } catch ( Exception $e ) {
            $ok = false;
        }
        $head = $ok && file_exists( $tmp ) ? (string) file_get_contents( $tmp, false, null, 0, 32 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
        if ( 'avif' === ERDO_Encoder::sniff( $head ) && @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
            clearstatcache( true, $path );
            return true;
        }
        file_exists( $tmp ) && wp_delete_file( $tmp );
        return false;
    }

    /* ------------------------------------------------------------------
       TIFF (EXIF gövdesi)
    ------------------------------------------------------------------ */

    private static function tiff_orientation( $t ) {
        $le = 'II' === substr( $t, 0, 2 );
        if ( strlen( $t ) < 14 || ( ! $le && 'MM' !== substr( $t, 0, 2 ) ) ) {
            return 1;
        }
        $s   = $le ? 'v' : 'n';
        $ifd = unpack( $le ? 'V' : 'N', $t, 4 )[1];
        if ( $ifd + 2 > strlen( $t ) ) {
            return 1;
        }
        $n = unpack( $s, $t, $ifd )[1];
        for ( $i = 0; $i < $n; $i++ ) {
            $at = $ifd + 2 + 12 * $i;
            if ( $at + 12 > strlen( $t ) ) {
                break;
            }
            if ( 0x0112 === unpack( $s, $t, $at )[1] ) {
                $o = unpack( $s, $t, $at + 8 )[1];
                return $o >= 1 && $o <= 8 ? $o : 1;
            }
        }
        return 1;
    }

    /** Yalnızca yön bilgisi taşıyan en küçük EXIF gövdesi. */
    private static function tiff( $orientation ) {
        return "MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01" . pack( 'nnN', $orientation, 0, 0 );
    }
}
