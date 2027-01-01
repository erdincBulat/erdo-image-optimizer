<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ERDO_Converter — orijinale dokunmayan ("kardeş dosya") dönüşüm
 *
 * Orijinal dosya hiçbir zaman silinmez veya değiştirilmez. Ana dosya ve her
 * alt boyut için yanına "foto.jpg.webp" / "foto.jpg.avif" yazılır; kardeş
 * dosya yalnızca kaynaktan küçükse tutulur. Geri alma = kardeşleri silmek.
 *
 * "x.jpg.webp" adlandırması: foto.jpg ile foto.png çakışmaz, nginx
 * "try_files $uri.webp" ve .htaccess "%{REQUEST_FILENAME}.webp" doğrudan
 * çalışır (EWWW / WebP Express ile aynı konvansiyon).
 *
 * Attachment meta:
 *   _erdo_formats     — array( 'formats' => fmt => basename => bytes,
 *                              'larger'  => fmt => basename[],
 *                              'time'    => int,
 *                              'sig'     => string — kodlama ayarları (3.0.1+),
 *                              'retry'   => int — eksik kopya kaldıysa kaçıncı deneme )
 *   _erdo_saved_bytes — tüm boyutlarda kaynak − en küçük kardeş toplamı
 */
class ERDO_Converter {

    const META         = '_erdo_formats';
    const SAVED_META   = '_erdo_saved_bytes';
    const UPLOAD_HOOK  = 'erdo_convert_upload';
    const SOURCE_MIMES = array( 'image/jpeg', 'image/png', 'image/gif' );
    const SOURCE_EXTS  = array( 'jpg', 'jpeg', 'jpe', 'png', 'gif' );

    public static function init() {
        add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate_metadata' ), 20, 3 );
        add_action( self::UPLOAD_HOOK, array( __CLASS__, 'convert_upload' ) );
        // WordPress yalnızca kendi bildiği dosyaları siler; kardeşler sahipsiz kalmasın.
        add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ) );
    }

    /* ------------------------------------------------------------------
       UPLOAD HATTI
       WP 7.1'de tarayıcıda işlenen yüklemelerde bu filtre iki kez çalışır
       ('create' ve /finalize sonrası 'update'). convert() idempotent:
       güncel kardeşleri yeniden kodlamaz, yalnızca eksikleri tamamlar.
    ------------------------------------------------------------------ */

    public static function on_generate_metadata( $metadata, $attachment_id, $context = 'create' ) {
        if ( ! is_array( $metadata ) ) {
            return $metadata;
        }

        if ( get_option( 'erdo_remove_exif' ) ) {
            $metadata = ERDO_Auditor::clean_metadata( $attachment_id, $metadata );
        }

        if ( get_option( 'erdo_auto_webp' ) && in_array( get_post_mime_type( $attachment_id ), self::SOURCE_MIMES, true ) ) {
            if ( self::should_defer( $attachment_id ) ) {
                self::schedule_upload( $attachment_id, $metadata, $context );
            } else {
                self::convert( $attachment_id, $metadata );
            }
        }

        return $metadata;
    }

    /**
     * Web isteğinde kodlama yüklemeyi bekletir (12 MP'de ~5 sn), bu yüzden arka plana
     * bırakılır. WP-CLI ve cron'da beklemenin zararı yok: hemen yapılır.
     */
    private static function should_defer( $attachment_id ) {
        $defer = ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && self::cron_alive();
        /**
         * Filters whether the WebP/AVIF copies of a new upload are made in the
         * background (true) or during the upload request (false).
         *
         * @param bool $defer
         * @param int  $attachment_id
         */
        return (bool) apply_filters( 'erdo_defer_upload_conversion', $defer, $attachment_id );
    }

    /** Zamanlanmış işler çalışıyor mu? Bir saatten uzun süredir bekleyen iş varsa hayır. */
    public static function cron_alive( $ready = null ) {
        $ready = null === $ready ? wp_get_ready_cron_jobs() : $ready;
        return ! $ready || time() - (int) min( array_keys( $ready ) ) < HOUR_IN_SECONDS;
    }

    private static function schedule_upload( $attachment_id, array $metadata, $context ) {
        $args = array( (int) $attachment_id );
        // WP 7.1+ tarayıcıda işlenen yükleme: 'create'te alt boyutlar henüz yok, /finalize 'update' ile
        // yeniden gelir. O zamana dek bekle; gelmezse (sekme kapandı) yine de dönüştürülür.
        $waiting = 'create' === $context && empty( $metadata['sizes'] ) && max( (int) ( $metadata['width'] ?? 0 ), (int) ( $metadata['height'] ?? 0 ) ) > 300;
        wp_clear_scheduled_hook( self::UPLOAD_HOOK, $args );
        wp_schedule_single_event( time() + ( $waiting ? 2 * MINUTE_IN_SECONDS : 0 ), self::UPLOAD_HOOK, $args );

        if ( ! $waiting && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ! ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) && ! has_action( 'shutdown', 'spawn_cron' ) ) {
            add_action( 'shutdown', 'spawn_cron', 10, 0 ); // sonraki sayfa görüntülemesini beklemeden başlat
        }
    }

    /** Arka plan: yeni yüklemenin kopyaları ya da sunucu yoğunken eksik kalanlar. */
    public static function convert_upload( $attachment_id ) {
        $wanted = get_option( 'erdo_auto_webp' ) || ! empty( self::record( $attachment_id )['retry'] );
        if ( $wanted && 'attachment' === get_post_type( $attachment_id ) ) {
            if ( function_exists( 'set_time_limit' ) ) {
                @set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions
            }
            self::convert( (int) $attachment_id );
        }
    }

    /** Dosya işlemi yapan iç akışlar (resize, rename, restore) sırasında yükleme hook'unu durdurur. */
    public static function suspend_upload_hook() {
        remove_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate_metadata' ), 20 );
    }

    public static function resume_upload_hook() {
        add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate_metadata' ), 20, 3 );
    }

    public static function on_delete_attachment( $post_id ) {
        if ( ERDO_Usage::shared_ids( array( $post_id ) ) ) {
            return; // dosya ve kopyaları başka bir dildeki kayıt tarafından kullanılıyor
        }
        self::revert( $post_id );
        // 2.x'ten kalan eski .webp dosyaları (geçişte yerinde bırakılmıştı)
        foreach ( (array) get_post_meta( $post_id, '_erdo_legacy_files', true ) as $f ) {
            if ( $f && file_exists( $f ) ) {
                wp_delete_file( $f );
            }
        }
    }

    /* ------------------------------------------------------------------
       HEDEF FORMATLAR
    ------------------------------------------------------------------ */

    /** Ayara göre ve sunucunun gerçekten kodlayabildiği formatlar (AVIF önce). */
    public static function target_formats() {
        $setting = get_option( 'erdo_convert_format', 'webp' );
        $wanted  = 'both' === $setting ? array( 'avif', 'webp' ) : array( $setting );
        $formats = array_values( array_filter( $wanted, array( 'ERDO_Encoder', 'supports' ) ) );

        // AVIF istendi ama sunucu desteklemiyor → WebP'ye düş.
        if ( empty( $formats ) && ERDO_Encoder::supports( 'webp' ) ) {
            $formats = array( 'webp' );
        }
        return $formats;
    }

    /* ------------------------------------------------------------------
       DÖNÜŞTÜR
    ------------------------------------------------------------------ */

    /**
     * Ana dosya + alt boyutların mutlak yolları (orijinal "-scaled" öncesi
     * dosya hariç: içerikte kullanılmaz, kodlaması pahalıdır).
     * $meta verilirse onu kullanır — upload sırasında metadata henüz DB'de değildir.
     */
    public static function renditions( $attachment_id, $meta = null ) {
        $file = get_attached_file( $attachment_id );
        if ( ! $file ) {
            return array();
        }
        $meta  = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $attachment_id );
        $dir   = dirname( $file );
        $files = array( $file );
        foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
            if ( ! empty( $size['file'] ) ) {
                $files[] = $dir . '/' . $size['file'];
            }
        }

        $out = array();
        foreach ( array_unique( $files ) as $f ) {
            if ( in_array( strtolower( pathinfo( $f, PATHINFO_EXTENSION ) ), self::SOURCE_EXTS, true ) && file_exists( $f ) ) {
                $out[] = $f;
            }
        }
        return $out;
    }

    /**
     * Döner:
     *   array( 'status' => 'ok'|'larger'|'skipped', 'reason' => '', 'created' => int,
     *          'reused' => int, 'larger' => int, 'before' => int, 'after' => int )
     *   veya WP_Error (hiçbir boyut kodlanamadıysa).
     *
     * 'skipped' nedenleri: 'format' (zaten modern format / desteklenmeyen tür),
     *                      'animated' (sunucu animasyonu koruyamıyor).
     */
    public static function convert( $attachment_id, $meta = null, $formats = null ) {
        $result = array( 'status' => 'ok', 'reason' => '', 'created' => 0, 'reused' => 0, 'larger' => 0, 'before' => 0, 'after' => 0 );

        if ( ! in_array( get_post_mime_type( $attachment_id ), self::SOURCE_MIMES, true ) ) {
            return array_merge( $result, array( 'status' => 'skipped', 'reason' => 'format' ) );
        }

        $formats = null === $formats ? self::target_formats() : $formats;
        if ( empty( $formats ) ) {
            return new WP_Error( 'no_encoder', __( 'This server cannot encode WebP or AVIF.', 'erdo-image-optimizer' ) );
        }

        $files = self::renditions( $attachment_id, $meta );
        if ( empty( $files ) ) {
            return new WP_Error( 'not_found', __( 'Image file not found.', 'erdo-image-optimizer' ) );
        }
        // Kardeş dosyalar yalnızca uploads içine yazılır (dışarıya taşınmış/offload edilmiş dosyalar atlanır).
        if ( ! ERDO_References::in_uploads( $files[0] ) ) {
            return array_merge( $result, array( 'status' => 'skipped', 'reason' => 'outside_uploads' ) );
        }

        // Animasyonlu GIF yalnızca animasyonu koruyan biçimlere çevrilir: durağan bir AVIF,
        // <picture>'da animasyonlu WebP'nin önüne geçerdi.
        if ( 'image/gif' === get_post_mime_type( $attachment_id ) && ERDO_Encoder::is_animated_gif( $files[0] ) ) {
            $animated = array_values( array_filter( $formats, array( 'ERDO_Encoder', 'supports_animated' ) ) );
            $formats  = $animated || ! ERDO_Encoder::supports_animated( 'webp' ) ? $animated : array( 'webp' );
            if ( ! $formats ) {
                return array_merge( $result, array( 'status' => 'skipped', 'reason' => 'animated' ) );
            }
        }

        $opts = array(
            'quality'  => (int) get_option( 'erdo_quality', 80 ),
            'lossless' => (bool) get_option( 'erdo_lossless', false ),
            'smart'    => (bool) get_option( 'erdo_smart_quality', false ),
        );

        // "Kaynaktan büyük çıktı" kararı yalnızca aynı ayarlar ve aynı kodlama sürümü için geçerlidir.
        $sig    = implode( '|', array( 2, $opts['quality'], (int) $opts['lossless'], (int) $opts['smart'] ) );
        $prev   = self::record( $attachment_id );
        $same   = $sig === ( $prev['sig'] ?? '' );
        $record = array( 'formats' => array(), 'larger' => array(), 'time' => time(), 'sig' => $sig );
        $errors = array();

        foreach ( $files as $src ) {
            $base     = wp_basename( $src );
            $src_size = (int) filesize( $src );
            $src_time = (int) filemtime( $src );
            $best     = $src_size;

            foreach ( $formats as $fmt ) {
                $dest = $src . '.' . $fmt;

                // Daha önce denendi ve kaynaktan büyük çıktı; kaynak değişmediyse tekrar deneme.
                if ( $same && in_array( $base, $prev['larger'][ $fmt ] ?? array(), true ) && $src_time <= (int) $prev['time'] ) {
                    $record['larger'][ $fmt ][] = $base;
                    $result['larger']++;
                    continue;
                }

                if ( file_exists( $dest ) && filemtime( $dest ) >= $src_time ) {
                    $bytes = (int) filesize( $dest );
                    $result['reused']++;
                } else {
                    $bytes = ERDO_Encoder::encode( $src, $dest, $fmt, $opts );
                    if ( is_wp_error( $bytes ) ) {
                        $errors[] = $bytes;
                        continue;
                    }
                    $result['created']++;
                }

                if ( $bytes >= $src_size ) {
                    wp_delete_file( $dest );
                    $record['larger'][ $fmt ][] = $base;
                    $result['larger']++;
                    continue;
                }

                $record['formats'][ $fmt ][ $base ] = $bytes;
                $best = min( $best, $bytes );
            }

            // Tarayıcı <picture>'da AVIF'i önce dener: WebP'den büyük bir AVIF
            // kopyası ziyaretçiye daha ağır dosya indirtir — tutma.
            $avif = $record['formats']['avif'][ $base ] ?? null;
            $webp = $record['formats']['webp'][ $base ] ?? null;
            if ( null !== $avif && null !== $webp && $avif >= $webp ) {
                wp_delete_file( $src . '.avif' );
                unset( $record['formats']['avif'][ $base ] );
                $record['larger']['avif'][] = $base;
                $result['larger']++;
            }

            $result['before'] += $src_size;
            $result['after']  += $best;
        }

        $record['formats'] = array_filter( $record['formats'] );

        // Artık bir boyuta karşılık gelmeyen eski kardeşler (ör. thumbnail'ler yeniden üretildi).
        $dir = dirname( $files[0] );
        foreach ( $prev['formats'] as $fmt => $list ) {
            foreach ( array_keys( $list ) as $old_base ) {
                if ( ! isset( $record['formats'][ $fmt ][ $old_base ] ) && file_exists( "$dir/$old_base.$fmt" ) && ! in_array( "$dir/$old_base", $files, true ) ) {
                    wp_delete_file( "$dir/$old_base.$fmt" );
                }
            }
        }

        if ( empty( $record['formats'] ) && ! empty( $errors ) && empty( $record['larger'] ) ) {
            return $errors[0];
        }

        // Bazı kopyalar üretilemedi (ör. paylaşımlı sunucuda iş parçacığı sınırı): hazır olanlar
        // kullanılır, eksikler 10 dakika arayla en çok üç kez daha denenir.
        $retry = $errors ? (int) ( $prev['retry'] ?? 0 ) + 1 : 0;
        if ( $retry && $retry <= 3 ) {
            $record['retry'] = $retry;
            if ( ! wp_next_scheduled( self::UPLOAD_HOOK, array( (int) $attachment_id ) ) ) {
                wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, self::UPLOAD_HOOK, array( (int) $attachment_id ) );
            }
        }

        update_post_meta( $attachment_id, self::META, $record );
        if ( ! empty( $record['formats'] ) ) {
            update_post_meta( $attachment_id, self::SAVED_META, max( 0, $result['before'] - $result['after'] ) );
        } else {
            delete_post_meta( $attachment_id, self::SAVED_META );
            $result['status'] = 'larger';
        }

        ERDO_Auditor::clear_cache( $attachment_id );
        ERDO_Auditor::flush_usage_cache();
        return $result;
    }

    /* ------------------------------------------------------------------
       GERİ AL — kardeş dosyaları sil, orijinal zaten yerinde
    ------------------------------------------------------------------ */

    public static function revert( $attachment_id ) {
        wp_clear_scheduled_hook( self::UPLOAD_HOOK, array( (int) $attachment_id ) );
        $record = self::record( $attachment_id );
        $files  = self::renditions( $attachment_id );
        $file   = get_attached_file( $attachment_id );
        $dir    = $file ? dirname( $file ) : '';

        $bases = array_map( 'wp_basename', $files );
        foreach ( $record['formats'] as $list ) {
            $bases = array_merge( $bases, array_keys( $list ) );
        }

        foreach ( array_unique( $bases ) as $base ) {
            foreach ( ERDO_Encoder::FORMATS as $fmt ) {
                if ( $dir && file_exists( "$dir/$base.$fmt" ) ) {
                    wp_delete_file( "$dir/$base.$fmt" );
                }
            }
        }

        // Aynı dosyayı gösteren kayıtlar (WPML / Polylang) silinmiş kopyaları "var" saymasın.
        $shared = ERDO_Usage::shared_ids( array( $attachment_id ) )[ (int) $attachment_id ] ?? array();
        foreach ( array_merge( array( (int) $attachment_id ), $shared ) as $id ) {
            delete_post_meta( $id, self::META );
            delete_post_meta( $id, self::SAVED_META );
            ERDO_Auditor::clear_cache( $id );
        }
        ERDO_Auditor::flush_usage_cache();
        return true;
    }

    /* ------------------------------------------------------------------
       DURUM SORGULARI
    ------------------------------------------------------------------ */

    public static function record( $attachment_id ) {
        $r = get_post_meta( $attachment_id, self::META, true );
        return wp_parse_args( is_array( $r ) ? $r : array(), array( 'formats' => array(), 'larger' => array(), 'time' => 0 ) );
    }

    /** Ziyaretçiye modern format sunulabiliyor mu (kardeş var ya da dosyanın kendisi WebP/AVIF). */
    public static function is_optimized( $attachment_id, $mime = null, $record = null ) {
        $mime = $mime ?? get_post_mime_type( $attachment_id );
        if ( 'image/webp' === $mime || 'image/avif' === $mime ) {
            return true;
        }
        $record = is_array( $record ) ? $record : self::record( $attachment_id );
        return ! empty( $record['formats'] );
    }

    /** Ana dosya için en küçük kardeş: array( 'format' => 'avif', 'bytes' => int ) | null */
    public static function best_main_sibling( $attachment_id, $record = null, $file = null ) {
        $record = is_array( $record ) ? $record : self::record( $attachment_id );
        $base   = wp_basename( $file ?? (string) get_attached_file( $attachment_id ) );
        $best   = null;
        foreach ( $record['formats'] ?? array() as $fmt => $list ) {
            if ( isset( $list[ $base ] ) && ( ! $best || $list[ $base ] < $best['bytes'] ) ) {
                $best = array( 'format' => $fmt, 'bytes' => (int) $list[ $base ] );
            }
        }
        return $best;
    }

    /** Kütüphane özeti — dashboard, widget, REST ve CLI aynı sayıları gösterir. */
    public static function library_stats() {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'erdo_quarantine' AND post_mime_type LIKE %s",
            $wpdb->esc_like( 'image/' ) . '%'
        ) );
        $optimized = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
             WHERE p.post_type = 'attachment' AND p.post_status <> 'erdo_quarantine' AND p.post_mime_type LIKE %s
             AND ( m.meta_id IS NOT NULL OR p.post_mime_type IN ('image/webp','image/avif') )",
            self::SAVED_META,
            $wpdb->esc_like( 'image/' ) . '%'
        ) );
        $saved = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT SUM(meta_value) FROM {$wpdb->postmeta} WHERE meta_key = %s",
            self::SAVED_META
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return array(
            'total'     => $total,
            'optimized' => $optimized,
            'rate'      => $total > 0 ? (int) round( $optimized / $total * 100 ) : 0,
            'saved'     => $saved,
        );
    }

    /** Henüz kardeşi olmayan dönüştürülebilir görseller (toplu işlem listesi). */
    public static function pending_ids( $limit = -1, $date_query = null ) {
        $args = array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'post_mime_type' => self::SOURCE_MIMES,
            'posts_per_page' => $limit,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
                array( 'key' => self::META, 'compare' => 'NOT EXISTS' ),
            ),
        );
        if ( $date_query ) {
            $args['date_query'] = $date_query;
        }
        $ids = array_map( 'intval', get_posts( $args ) );

        // 3.0.0, AVIF kopyaları hatalı kalite ölçeği yüzünden atıyordu: bir kez daha denenecekler.
        if ( in_array( 'avif', self::target_formats(), true ) ) {
            $args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
                array( 'key' => self::META, 'compare' => 'REGEXP', 'value' => '"larger";a:[12]:[{].*s:4:"avif"' ),
                array( 'key' => self::META, 'compare' => 'NOT LIKE', 'value' => '"sig"' ),
            );
            $ids = array_values( array_unique( array_merge( $ids, array_map( 'intval', get_posts( $args ) ) ) ) );
        }
        return $limit > 0 ? array_slice( $ids, 0, $limit ) : $ids;
    }

    /** 3.0.0'ın yön bilgisini yok sayarak yan yatık ürettiği kopyalara sahip görseller. */
    public static function sideways_ids( $limit = 50 ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT r.post_id FROM {$wpdb->postmeta} r
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = r.post_id AND m.meta_key = '_wp_attachment_metadata'
             WHERE r.meta_key = %s AND r.meta_value NOT LIKE %s AND m.meta_value REGEXP %s
             ORDER BY r.post_id LIMIT %d",
            self::META,
            '%' . $wpdb->esc_like( '"sig"' ) . '%',
            '"orientation";(i:|s:1:")[2-8]',
            $limit
        ) ) );
    }
}
