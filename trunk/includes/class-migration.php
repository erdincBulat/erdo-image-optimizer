<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ERDO_Migration — 2.x → 3.0 yükseltme ve onarım
 *
 * 2.x dönüşümü orijinali silip attachment'ı .webp'ye çeviriyordu; içerikteki
 * .jpg/.png URL'leri güncellenmediği için bu görseller sitede kırık görünür.
 * Bu sınıf her etkilenen görseli iki yoldan biriyle onarır:
 *
 *   'restore' — _erdo_backup/ altında yedek varsa orijinal yerine geri konur,
 *               alt boyutlar yeniden üretilir (eski .jpg URL'leri tekrar çalışır),
 *               WebP kardeşleri 3.0 modeliyle yeniden oluşturulur.
 *   'repoint' — yedek yoksa WebP ana dosya olarak kalır; içerik, meta ve
 *               ayarlardaki eski .jpg/.png URL'leri WebP karşılıklarına çevrilir.
 *
 * Her iki yolda da eski .webp dosyaları silinmez (2.x sonrası içeriğe
 * eklenmiş olabilirler); attachment silinince temizlenmek üzere kaydedilir.
 * Onarım tamamlanana kadar ERDO_WebP_Server'ın kurtarma filtresi açık kalır.
 */
class ERDO_Migration {

    const DB_VERSION     = 8;
    const TASK_HOOK      = 'erdo_upgrade_task';
    const LEGACY_OPTION  = 'erdo_legacy_present';
    const LEGACY_MARKERS = array( '_erdo_savings_bytes', '_erdo_original_size', '_erdo_backup_path' );

    /* ------------------------------------------------------------------
       YÜKSELTME RUTİNİ — her yüklemede ucuz sürüm kontrolü
    ------------------------------------------------------------------ */

    public static function maybe_upgrade() {
        $from = (int) get_option( 'erdo_db_version', 0 );
        if ( $from >= self::DB_VERSION ) {
            return;
        }

        if ( $from < 3 ) {
            // 3.0'da kaldırılan ayarlar
            delete_option( 'erdo_keep_original' );
            delete_option( 'erdo_lazy_loading' );

            self::refresh_legacy_flag();

            // 2.x'in .htaccess kuralı yanlış dosya adını arıyordu — doğrusuyla değiştir.
            if ( get_option( 'erdo_serve_webp' ) && 'htaccess' === get_option( 'erdo_webp_serve_method' ) ) {
                ERDO_WebP_Server::write_htaccess_rules();
            }
        }

        if ( $from < 4 ) {
            // Kullanım indeksi tablosu + arka planda ilk kurulum
            ERDO_Usage::start_build();
        }

        if ( $from < 5 ) {
            // 0–100 SEO puanı: önbellekteki eski 0–6 sonuçları geçersiz.
            ERDO_Auditor::clear_all_cache();
        }

        if ( $from < 6 ) {
            // 3.0'da kaldırılan özellikler: SVG yükleme, BunnyCDN, sahte network ayarları.
            $had_svg   = (bool) get_option( 'erdo_allow_svg' );
            $had_bunny = (bool) get_option( 'erdo_bunny_enabled' );
            foreach ( array( 'erdo_allow_svg', 'erdo_bunny_enabled', 'erdo_bunny_api_key', 'erdo_bunny_storage_zone', 'erdo_bunny_hostname' ) as $opt ) {
                delete_option( $opt );
            }
            delete_site_option( 'erdo_network_quality' );
            delete_site_option( 'erdo_network_format' );
            delete_metadata( 'post', 0, '_erdo_cdn_url', '', true );

            // 2.x'ten gelen siteye bir kerelik "neler değişti" bildirimi (yeni kurulumda yok).
            if ( false !== get_option( 'erdo_quality' ) || $had_svg || $had_bunny ) {
                update_option( 'erdo_upgrade_notice', array( 'svg' => $had_svg, 'bunny' => $had_bunny ), false );
            }
        }

        if ( $from >= 4 && $from < 7 ) {
            // 3.0.1: indeks artık özetleri, terim açıklamalarını, yalnızca kimlik tutan ayarları ve
            // kullanıcı meta'sını da kapsıyor. Yeniden kurulur, bitince karantina bir kez denetlenir.
            if ( ERDO_Quarantine::ids() ) {
                update_option( 'erdo_recheck_quarantine', 1, false );
            }
            ERDO_Usage::start_build();
        }

        if ( $from < 8 ) {
            ERDO_Auditor::clear_all_cache(); // alt metin ve dosya adı kuralları değişti
            erdo_bump_library_version();
            wp_clear_scheduled_hook( self::TASK_HOOK );
            wp_schedule_single_event( time(), self::TASK_HOOK, array( 0 ) );
        }

        update_option( 'erdo_db_version', self::DB_VERSION );
    }

    /**
     * 3.0.1, arka planda: 3.0.0'ın bıraktığı iki hatayı düzeltir.
     *  1. Yön bilgisi yok sayılarak yan yatık üretilmiş kopyalar silinir (otomatik dönüştürme açıksa yeniden üretilir).
     *  2. "%d0%ba….jpg" diye kaydedilmiş dosyalar (sitede 404) okunur adlarına kavuşur, bağlantılar güncellenir.
     */
    public static function upgrade_task( $after = 0 ) {
        $until = microtime( true ) + 20;

        do {
            $ids = ERDO_Converter::sideways_ids();
            foreach ( $ids as $id ) {
                ERDO_Converter::revert( $id );
                if ( get_option( 'erdo_auto_webp' ) ) {
                    ERDO_Converter::convert( $id );
                }
            }
        } while ( $ids && microtime( true ) < $until );

        $after = (int) $after;
        $names = self::encoded_names( $after );
        $batch = ERDO_Renamer::new_batch_id();
        foreach ( $names as $id ) {
            if ( microtime( true ) >= $until ) {
                break;
            }
            $after = $id;
            self::repair_name( $id, $batch );
            array_shift( $names );
        }

        if ( $ids || $names ) {
            wp_schedule_single_event( time() + 30, self::TASK_HOOK, array( $after ) );
        }
    }

    /**
     * Imagick, yazdığı addaki "%d0"u sıra numarası sanır: böyle adlarda alt boyutlar diskte
     * hiç oluşmamıştır. Yeniden adlandırdıktan sonra eksikler üretilir, içerikteki
     * boyutlu bağlantılar da yeni ada çevrilir.
     */
    private static function repair_name( $id, $batch ) {
        $r = ERDO_Renamer::apply_items( array( $id => null ), $batch )[ $id ] ?? null;
        if ( ! is_array( $r ) ) {
            return;
        }
        $file = get_attached_file( $id );
        $dir  = dirname( $file );
        $lost = array_filter( (array) ( wp_get_attachment_metadata( $id )['sizes'] ?? array() ), function ( $s ) use ( $dir ) {
            return empty( $s['file'] ) || ! file_exists( $dir . '/' . $s['file'] );
        } );
        if ( ! $lost ) {
            return;
        }
        ERDO_Auditor::regenerate( $id, $file );
        if ( get_option( 'erdo_auto_webp' ) && ! ERDO_Converter::is_optimized( $id ) ) {
            ERDO_Converter::convert( $id );
        }

        $rel = trailingslashit( dirname( _wp_relative_upload_path( $file ) ) );
        $rel = './' === $rel ? '' : $rel;
        ERDO_References::replace( function ( $path ) use ( $rel, $r ) {
            foreach ( array( $path, rawurldecode( $path ) ) as $p ) {
                if ( 0 === stripos( $p, $rel . $r['old_stem'] ) ) {
                    $new = $rel . $r['new_stem'] . substr( $p, strlen( $rel . $r['old_stem'] ) );
                    return file_exists( ERDO_References::rel_to_path( $new ) ) ? $new : null;
                }
            }
            return null;
        }, $r['old_stem'] );
    }

    /** Adında yüzde kodu olan görseller (2.x onarımı bekleyenler hariç). */
    private static function encoded_names( $after ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value REGEXP %s AND post_id > %d ORDER BY post_id",
            '%[0-9a-f][0-9a-f]%[0-9a-f][0-9a-f]',
            $after
        ) ) );
        return $ids ? array_values( array_diff( $ids, self::find_legacy() ) ) : array();
    }

    /** Onarım bekleyen görsel sayısını yeniden hesaplar ve kurtarma filtresinin bayrağını günceller. */
    public static function refresh_legacy_flag() {
        $count = count( self::find_legacy() );
        if ( $count > 0 ) {
            update_option( self::LEGACY_OPTION, $count );
        } else {
            delete_option( self::LEGACY_OPTION );
        }
        return $count;
    }

    /* ------------------------------------------------------------------
       TESPİT
    ------------------------------------------------------------------ */

    /** 2.x'in yıkıcı biçimde dönüştürdüğü ve henüz onarılmamış attachment ID'leri. */
    public static function find_legacy( $limit = 0 ) {
        global $wpdb;
        $markers = implode( ',', array_fill( 0, count( self::LEGACY_MARKERS ), '%s' ) );
        $limit   = $limit > 0 ? (int) $limit : PHP_INT_MAX;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
             WHERE p.post_type = 'attachment'
             AND p.post_mime_type IN ('image/webp','image/avif')
             AND m.meta_key IN ($markers)
             ORDER BY p.ID LIMIT %d",
            ...array_merge( self::LEGACY_MARKERS, array( $limit ) )
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        return array_map( 'intval', $ids );
    }

    /** Tek görsel için ne yapılacağı (dry-run raporu). */
    public static function plan( $attachment_id ) {
        $backup = get_post_meta( $attachment_id, '_erdo_backup_path', true );
        $has    = $backup && file_exists( $backup ) && ERDO_References::in_uploads( $backup );
        return array(
            'id'       => $attachment_id,
            'file'     => wp_basename( (string) get_attached_file( $attachment_id ) ),
            'mode'     => $has ? 'restore' : 'repoint',
            'backup'   => $has ? wp_basename( $backup ) : '',
            'refs'     => self::count_references( $attachment_id ),
        );
    }

    /* ------------------------------------------------------------------
       ONARIM
    ------------------------------------------------------------------ */

    /**
     * Bir görseli onarır. Döner: array( 'mode' => ..., 'refs' => değişen satır sayısı ) | WP_Error
     */
    public static function migrate( $attachment_id ) {
        $plan = self::plan( $attachment_id );
        $old  = self::legacy_files( $attachment_id );

        if ( 'restore' === $plan['mode'] ) {
            $res = self::restore_from_backup( $attachment_id );
        } else {
            $res = self::repoint_references( $attachment_id );
        }

        if ( is_wp_error( $res ) ) {
            return $res;
        }

        // Eski .webp dosyalarını kaydet (silinmez, attachment silinince temizlenir).
        // İleri eğik çizgi: update_post_meta() ters eğik çizgileri siler (Windows yolları).
        $keep = array_map( 'wp_normalize_path', array_values( array_filter( $old, 'file_exists' ) ) );
        if ( 'restore' === $plan['mode'] && $keep ) {
            update_post_meta( $attachment_id, '_erdo_legacy_files', $keep );
        }

        foreach ( self::LEGACY_MARKERS as $key ) {
            delete_post_meta( $attachment_id, $key );
        }
        update_post_meta( $attachment_id, '_erdo_migrated', $plan['mode'] );
        ERDO_Auditor::clear_cache( $attachment_id );

        return array( 'mode' => $plan['mode'], 'refs' => $res );
    }

    /** $limit kadar görseli onarır (AJAX adımı / CLI). */
    public static function run_batch( $limit = 10 ) {
        $done   = array( 'restore' => 0, 'repoint' => 0, 'errors' => array() );
        foreach ( self::find_legacy( $limit ) as $id ) {
            $r = self::migrate( $id );
            if ( is_wp_error( $r ) ) {
                // Tekrar tekrar denenmesin: işaretleri kaldırıp hatayı kaydet.
                foreach ( self::LEGACY_MARKERS as $key ) {
                    delete_post_meta( $id, $key );
                }
                update_post_meta( $id, '_erdo_migrated', 'error: ' . $r->get_error_message() );
                $done['errors'][ $id ] = $r->get_error_message();
            } else {
                $done[ $r['mode'] ]++;
            }
        }
        $done['remaining'] = self::refresh_legacy_flag();
        ERDO_Auditor::flush_usage_cache();
        return $done;
    }

    private static function restore_from_backup( $attachment_id ) {
        $backup  = get_post_meta( $attachment_id, '_erdo_backup_path', true );
        $current = get_attached_file( $attachment_id );
        if ( ! $backup || ! file_exists( $backup ) || ! ERDO_References::in_uploads( $backup ) || ! ERDO_References::in_uploads( $current ) ) {
            return new WP_Error( 'backup_outside', __( 'The backup file is missing or outside the uploads folder.', 'erdo-image-optimizer' ) );
        }
        $target  = trailingslashit( dirname( $current ) ) . wp_basename( $backup );

        if ( file_exists( $target ) && filesize( $target ) !== filesize( $backup ) ) {
            $target = trailingslashit( dirname( $current ) ) . wp_unique_filename( dirname( $current ), wp_basename( $backup ) );
        }
        if ( ! file_exists( $target ) && ! copy( $backup, $target ) ) {
            return new WP_Error( 'copy_failed', __( 'Could not copy the backup back into place.', 'erdo-image-optimizer' ) );
        }

        $type = wp_check_filetype( $target );
        update_attached_file( $attachment_id, $target );
        wp_update_post( array( 'ID' => $attachment_id, 'post_mime_type' => $type['type'] ) );

        require_once ABSPATH . 'wp-admin/includes/image.php';
        ERDO_Converter::suspend_upload_hook();
        $meta = wp_generate_attachment_metadata( $attachment_id, $target );
        ERDO_Converter::resume_upload_hook();
        wp_update_attachment_metadata( $attachment_id, $meta );

        // Orijinal artık uploads'ta — yedek kopyaya gerek yok.
        if ( filesize( $target ) === filesize( $backup ) ) {
            wp_delete_file( $backup );
        }
        delete_post_meta( $attachment_id, '_erdo_backup_path' );

        // 2.x ile dönüştürülmüştü → kullanıcı modern format istiyor: kardeşleri üret.
        ERDO_Converter::convert( $attachment_id );

        // İçerikte 2.x sonrası eklenmiş .webp URL'leri olabilir; eski dosyalar yerinde kaldığı için çalışmaya devam ederler.
        return 0;
    }

    /**
     * Yedek yok: içerik/meta/ayarlardaki "foto(-300x200).jpg|png|gif" URL'lerini,
     * diskte var olan "foto(-300x200).webp" karşılıklarına çevirir.
     */
    private static function repoint_references( $attachment_id ) {
        $file = get_attached_file( $attachment_id );
        if ( ! $file || ! file_exists( $file ) ) {
            return new WP_Error( 'not_found', __( 'Converted file is missing.', 'erdo-image-optimizer' ) );
        }

        $stem    = ERDO_References::stem( $file );
        $new_ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
        $rel_dir = trailingslashit( dirname( _wp_relative_upload_path( $file ) ) );
        $rel_dir = './' === $rel_dir ? '' : $rel_dir;
        $regex   = '#^' . preg_quote( $rel_dir . $stem, '#' ) . '(-\d+x\d+)?\.(?:jpe?g|png|gif)$#i';

        $counts = ERDO_References::replace( function ( $rel ) use ( $regex, $new_ext ) {
            if ( ! preg_match( $regex, $rel, $m ) ) {
                return null;
            }
            $candidate = preg_replace( '#\.[^.]+$#', '.' . $new_ext, $rel );
            return file_exists( ERDO_References::rel_to_path( $candidate ) ) ? $candidate : null;
        }, $stem );

        return array_sum( $counts );
    }

    /** İçerikte bu görselin eski uzantılı URL'lerini içeren satır sayısı (rapor için, değişiklik yapmaz). */
    private static function count_references( $attachment_id ) {
        $file = get_attached_file( $attachment_id );
        if ( ! $file ) {
            return 0;
        }
        $stem   = ERDO_References::stem( $file );
        $counts = ERDO_References::replace( function ( $rel ) use ( $stem ) {
            return preg_match( '#/' . preg_quote( $stem, '#' ) . '(-\d+x\d+)?\.(?:jpe?g|png|gif)$#i', '/' . $rel ) ? $rel . '#' : null;
        }, $stem, true );
        return array_sum( $counts );
    }

    /** 2.x'in bıraktığı .webp/.avif ana dosya + alt boyut yolları. */
    private static function legacy_files( $attachment_id ) {
        $file = get_attached_file( $attachment_id );
        if ( ! $file ) {
            return array();
        }
        $meta  = wp_get_attachment_metadata( $attachment_id );
        $files = array( $file );
        foreach ( (array) ( $meta['sizes'] ?? array() ) as $s ) {
            if ( ! empty( $s['file'] ) ) {
                $files[] = dirname( $file ) . '/' . $s['file'];
            }
        }
        return $files;
    }
}
