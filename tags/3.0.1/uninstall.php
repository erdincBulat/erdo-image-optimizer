<?php
/**
 * Uninstall — eklenti silindiğinde çalışır.
 * Ayarlar, meta verisi, kullanım tablosu ve .htaccess kuralları temizlenir.
 * Orijinal görseller olduğu gibi kalır. Ayarlardaki "kaldırırken" tercihleri:
 *   erdo_uninstall_siblings   — 'delete' (varsayılan) üretilen WebP/AVIF kopyalarını siler, 'keep' bırakır;
 *   erdo_uninstall_quarantine — 'restore' (varsayılan) karantinadakileri geri koyar, 'delete' kalıcı siler.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

require_once __DIR__ . '/includes/class-webp-server.php';

/**
 * Yalnızca bu eklentinin seçenekleri. "erdo_%" ile silmek diğer Erdo eklentilerinin
 * ayarlarını da götürüyordu; yeni bir seçenek eklenince buraya da yazılır (test: 80-uninstall).
 */
$erdo_options = array(
    'erdo_activity',
    'erdo_ai_on_upload',
    'erdo_allow_svg',
    'erdo_append_original_filename',
    'erdo_auto_sanitize',
    'erdo_auto_webp',
    'erdo_bunny_api_key',
    'erdo_bunny_enabled',
    'erdo_bunny_hostname',
    'erdo_bunny_storage_zone',
    'erdo_convert_format',
    'erdo_db_version',
    'erdo_encoder_caps',
    'erdo_image_sitemap',
    'erdo_keep_original',
    'erdo_lazy_loading',
    'erdo_legacy_present',
    'erdo_library_version',
    'erdo_lossless',
    'erdo_max_width',
    'erdo_quality',
    'erdo_quarantine_days',
    'erdo_queue_action',
    'erdo_queue_current',
    'erdo_queue_done',
    'erdo_queue_errors',
    'erdo_queue_ids',
    'erdo_queue_lock',
    'erdo_queue_skipped',
    'erdo_queue_started',
    'erdo_queue_status',
    'erdo_queue_total',
    'erdo_queue_undo_ids',
    'erdo_recheck_quarantine',
    'erdo_remove_exif',
    'erdo_rename_batches',
    'erdo_restored_notice',
    'erdo_serve_webp',
    'erdo_setup_done',
    'erdo_smart_quality',
    'erdo_total_saved_bytes',
    'erdo_uninstall_quarantine',
    'erdo_uninstall_siblings',
    'erdo_upgrade_notice',
    'erdo_usage_index',
    'erdo_webp_serve_method',
);

/** Geçerli sitenin verisini temizler. */
$erdo_clean_site = function () use ( $erdo_options ) {
    global $wpdb;

    wp_clear_scheduled_hook( 'erdo_bg_process' );

    // WebP .htaccess kurallarını kaldır
    ERDO_WebP_Server::remove_htaccess_rules();


    $erdo_siblings_choice   = get_option( 'erdo_uninstall_siblings', 'delete' );
    $erdo_quarantine_choice = get_option( 'erdo_uninstall_quarantine', 'restore' );
    $erdo_uploads           = realpath( wp_upload_dir()['basedir'] );

    /** Yalnızca uploads içindeki yollar (meta değiştirilmiş olsa bile dışarıya dokunulmaz). */
    $erdo_in_uploads = function ( $path ) use ( $erdo_uploads ) {
        $dir = $path ? realpath( dirname( (string) $path ) ) : false;
        return $erdo_uploads && $dir && 0 === strpos( trailingslashit( wp_normalize_path( $dir ) ), trailingslashit( wp_normalize_path( $erdo_uploads ) ) );
    };

    /** Taşı; rename başarısızsa (Windows'ta kilitli dosya, farklı birim) kopyala + sil. */
    $erdo_move = function ( $from, $to ) {
        if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
            return true;
        }
        if ( @copy( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
            wp_delete_file( $from );
            return true;
        }
        return false;
    };

    /**
     * Kayıttaki karantina yolu; 3.0 öncesi Windows kayıtlarında ters eğik çizgiler silinmiş
     * olabilir ("C:Users…"), o zaman dosya görselin karantina klasöründe adıyla aranır.
     */
    $erdo_qdir   = wp_normalize_path( trailingslashit( wp_upload_dir()['basedir'] ) . '_erdo_quarantine/' );
    $erdo_locate = function ( $path, $id ) use ( $erdo_qdir ) {
        if ( file_exists( $path ) ) {
            return $path;
        }
        $found = glob( $erdo_qdir . (int) $id . '-*/' . wp_basename( wp_normalize_path( (string) $path ) ) );
        return $found ? $found[0] : $path;
    };

    // Karantina: eklenti olmadan özel durum tanınmaz, görseller medya kütüphanesinde
    // görünmez kalırdı — ya geri konur ya da (açıkça seçildiyse) kalıcı silinir.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $erdo_quarantined = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_erdo_quarantine'" );
    foreach ( $erdo_quarantined as $erdo_q ) {
        $erdo_data = maybe_unserialize( $erdo_q->meta_value );
        $erdo_id   = (int) $erdo_q->post_id;
        if ( 'delete' === $erdo_quarantine_choice ) {
            foreach ( (array) ( $erdo_data['files'] ?? array() ) as $erdo_path ) {
                $erdo_path = $erdo_locate( $erdo_path, $erdo_id );
                if ( file_exists( $erdo_path ) && $erdo_in_uploads( $erdo_path ) ) {
                    wp_delete_file( $erdo_path );
                }
            }
            if ( ! empty( $erdo_data['dir'] ) ) {
                @rmdir( $erdo_data['dir'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
            }
            wp_delete_attachment( $erdo_id, true );
            continue;
        }
        foreach ( (array) ( $erdo_data['files'] ?? array() ) as $erdo_orig => $erdo_path ) {
            $erdo_path = $erdo_locate( $erdo_path, $erdo_id );
            if ( file_exists( $erdo_path ) && ! file_exists( $erdo_orig ) && $erdo_in_uploads( $erdo_path ) && $erdo_in_uploads( $erdo_orig ) ) {
                $erdo_move( $erdo_path, $erdo_orig );
            }
        }
        if ( ! empty( $erdo_data['dir'] ) ) {
            @rmdir( $erdo_data['dir'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
        }
        // Bir dosya taşınamamış olsa bile görsel kütüphanede görünür kalsın (kırık görünür, kaybolmaz).
        $wpdb->update( $wpdb->posts, array( 'post_status' => 'inherit' ), array( 'ID' => $erdo_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        clean_post_cache( $erdo_id );
    }

    // Kullanım indeksi tablosu ve zamanlanmış işler
    $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}erdo_usage" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    wp_clear_scheduled_hook( 'erdo_usage_build' );
    wp_clear_scheduled_hook( 'erdo_quarantine_purge' );
    wp_unschedule_hook( 'erdo_ai_suggest' );
    wp_unschedule_hook( 'erdo_convert_upload' );
    wp_unschedule_hook( 'erdo_upgrade_task' );
    delete_transient( 'erdo_ai_status' );

    // Üretilen kardeş dosyalar ("foto.jpg.webp" vb.). 2.x'ten kalan eski
    // .webp dosyalarına (_erdo_legacy_files) dokunulmaz: içerikte kullanılıyor olabilirler.
    if ( 'keep' !== $erdo_siblings_choice ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $erdo_rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_erdo_formats'" );
        foreach ( $erdo_rows as $erdo_row ) {
            $erdo_record = maybe_unserialize( $erdo_row->meta_value );
            $erdo_file   = get_attached_file( (int) $erdo_row->post_id );
            if ( ! $erdo_file || empty( $erdo_record['formats'] ) || ! is_array( $erdo_record['formats'] ) ) {
                continue;
            }
            foreach ( $erdo_record['formats'] as $erdo_fmt => $erdo_list ) {
                foreach ( array_keys( (array) $erdo_list ) as $erdo_base ) {
                    $erdo_path = dirname( $erdo_file ) . '/' . wp_basename( $erdo_base ) . '.' . sanitize_key( $erdo_fmt );
                    if ( file_exists( $erdo_path ) && $erdo_in_uploads( $erdo_path ) ) {
                        wp_delete_file( $erdo_path );
                    }
                }
            }
        }
    }

    foreach ( $erdo_options as $erdo_option ) {
        delete_option( $erdo_option );
    }
    delete_transient( 'erdo_setup_rec' );

    $erdo_meta_keys = array(
        '_erdo_audit_cache',
        '_erdo_formats',
        '_erdo_saved_bytes',
        '_erdo_exif_stripped',
        '_erdo_migrated',
        '_erdo_legacy_files',
        '_erdo_quarantine',
        '_erdo_savings_bytes',
        '_erdo_original_size',
        '_erdo_backup_path',
        '_erdo_cdn_url',
        '_erdo_seo_score',
        '_erdo_decorative',
        '_erdo_redirects',
        '_erdo_old_rel',
        '_erdo_rename_log',
        '_erdo_ai_suggestion',
    );

    foreach ( $erdo_meta_keys as $erdo_meta_key ) {
        delete_metadata( 'post', 0, $erdo_meta_key, '', true );
    }
};

if ( is_multisite() ) {
    foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $erdo_blog ) {
        switch_to_blog( $erdo_blog );
        $erdo_clean_site();
        restore_current_blog();
    }
} else {
    $erdo_clean_site();
}
