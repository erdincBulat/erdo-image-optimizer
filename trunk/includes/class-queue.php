<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ERDO_Queue — Arka Plan İşleme Kuyruğu
 *
 * Toplu dönüşüm ve silme işlemlerini WP-Cron üzerinden yürütür.
 * Tarayıcı sekmesi kapatılsa dahi işlem devam eder.
 *
 * Kuyruk anatomisi (wp_options):
 *   erdo_queue_ids      — bekleyen ID dizisi
 *   erdo_queue_action   — 'convert' | 'delete'
 *   erdo_queue_total    — toplam ID sayısı (başlangıçta)
 *   erdo_queue_done     — işlenen ID sayısı
 *   erdo_queue_errors   — hatalı ID'ler dizisi
 *   erdo_queue_status   — 'idle' | 'running' | 'done' | 'cancelled'
 *   erdo_queue_started  — Unix timestamp
 *   erdo_queue_current  — şu an işlenen ID; sonraki partide hâlâ duruyorsa o görsel PHP'yi düşürmüştür
 */
class ERDO_Queue {

    const HOOK         = 'erdo_bg_process';
    const INTERVAL     = 'erdo_two_min';
    const BATCH_SIZE   = 25;
    /** Cron partisinin süresi (sn); tarayıcıdan gelen istekler START_SECONDS ile sınırlıdır. */
    const MAX_SECONDS   = 50;
    const START_SECONDS = 5;
    /** Sahibi yok olmuş kilit bu süre sonunda düşer; her görselden önce yenilenir. */
    const LOCK_SECONDS  = 180;

    const STATE = array( 'erdo_queue_ids', 'erdo_queue_action', 'erdo_queue_done', 'erdo_queue_errors', 'erdo_queue_skipped', 'erdo_queue_status', 'erdo_queue_started', 'erdo_queue_current' );

    private static $locked = false;

    /* ------------------------------------------------------------------
       CRON INTERVAL KAYDI
    ------------------------------------------------------------------ */

    public static function register_interval() {
        add_filter( 'cron_schedules', function ( $schedules ) {
            $schedules[ self::INTERVAL ] = array(
                'interval' => 120,
                'display'  => 'Every 2 minutes (Erdo)',
            );
            return $schedules;
        } );
    }

    /* ------------------------------------------------------------------
       BAŞLAT
    ------------------------------------------------------------------ */

    public static function start( array $ids, string $action = 'convert' ) {
        if ( empty( $ids ) ) {
            return false;
        }

        self::cancel(); // Önceki kuyruğu temizle

        update_option( 'erdo_queue_ids',     $ids,       false );
        update_option( 'erdo_queue_action',  $action,    false );
        update_option( 'erdo_queue_total',   count( $ids ), false );
        update_option( 'erdo_queue_done',    0,          false );
        update_option( 'erdo_queue_errors',  array(),    false );
        update_option( 'erdo_queue_skipped', 0,          false );
        update_option( 'erdo_queue_status',  'running',  false );
        update_option( 'erdo_queue_started', time(),     false );
        // "Geri al" için: yalnızca dönüştürme kuyruğunun kimlikleri saklanır.
        update_option( 'erdo_queue_undo_ids', 'convert' === $action ? array_map( 'intval', $ids ) : array(), false );

        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time(), self::INTERVAL, self::HOOK );
        }

        // İlk görselleri hemen işle: kısa kuyruklar bu istekte biter, uzunlar isteği bekletmez.
        self::process_batch( self::BATCH_SIZE, self::START_SECONDS );

        return true;
    }

    /* ------------------------------------------------------------------
       İPTAL
    ------------------------------------------------------------------ */

    public static function cancel() {
        wp_clear_scheduled_hook( self::HOOK );
        update_option( 'erdo_queue_status', 'cancelled', false );
        delete_option( 'erdo_queue_ids' );
        delete_option( 'erdo_queue_current' );
    }

    /* ------------------------------------------------------------------
       BATCH İŞLE (Cron hook'u tarafından tetiklenir)
    ------------------------------------------------------------------ */

    /**
     * Bir parti işler: $size görsel ya da $seconds saniye, hangisi önce dolarsa. Cron ve
     * (pencere açıkken) tarayıcı aynı anda çağırabilir; kilit görsellerin iki kez işlenmesini önler.
     */
    public static function process_batch( $size = self::BATCH_SIZE, $seconds = self::MAX_SECONDS ) {
        if ( ! add_option( 'erdo_queue_lock', time(), '', false ) ) {
            self::forget( array( 'erdo_queue_lock' ) );
            if ( time() - (int) get_option( 'erdo_queue_lock', 0 ) < self::LOCK_SECONDS ) {
                return;
            }
            update_option( 'erdo_queue_lock', time(), false );
        }
        // Bellek ya da süre sınırı PHP'yi düşürürse "finally" çalışmaz, kapanış işlevi çalışır.
        if ( ! self::$locked ) {
            register_shutdown_function( array( __CLASS__, 'unlock' ) );
        }
        self::$locked = true;
        try {
            // Cron, argümansız do_action ile boş dize geçirir: varsayılana düş.
            self::run_batch( (int) $size > 0 ? (int) $size : self::BATCH_SIZE, microtime( true ) + $seconds );
        } finally {
            self::unlock();
        }
    }

    public static function unlock() {
        if ( self::$locked ) {
            self::$locked = false;
            delete_option( 'erdo_queue_lock' );
        }
    }

    /** Başka bir isteğin (iptal, yeni kuyruk) yazdığı değerler görülsün. */
    private static function forget( array $names ) {
        foreach ( array_merge( $names, array( 'alloptions', 'notoptions' ) ) as $name ) {
            wp_cache_delete( $name, 'options' );
        }
    }

    private static function run_batch( $size, $until ) {
        for ( $i = 0; $i < $size && ( 0 === $i || microtime( true ) < $until ); $i++ ) {
            self::forget( self::STATE );
            if ( 'running' !== get_option( 'erdo_queue_status' ) ) {
                wp_clear_scheduled_hook( self::HOOK );
                return;
            }

            $ids     = (array) get_option( 'erdo_queue_ids', array() );
            $started = (int) get_option( 'erdo_queue_started', 0 );

            // Önceki istek bu görselde düştü (bellek, süre): bir daha denenmez, hata sayılır.
            $crashed = (int) get_option( 'erdo_queue_current', 0 );
            if ( $crashed ) {
                self::count( 'error', $crashed );
            }
            if ( ! $ids ) {
                self::finish();
                return;
            }

            $id = (int) array_shift( $ids );
            update_option( 'erdo_queue_current', $id, false );
            update_option( 'erdo_queue_ids', $ids, false );
            update_option( 'erdo_queue_lock', time(), false );
            if ( function_exists( 'set_time_limit' ) ) {
                @set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions
            }

            $outcome = self::process( $id, get_option( 'erdo_queue_action', 'convert' ) );

            self::forget( self::STATE );
            if ( (int) get_option( 'erdo_queue_started', 0 ) !== $started ) {
                continue; // bu sırada yeni bir kuyruk başlatıldı: sonuç ona yazılmaz
            }
            self::count( $outcome, $id );
            if ( ! $ids && 'running' === get_option( 'erdo_queue_status' ) ) {
                self::finish();
                return;
            }
        }
    }

    /** Döner: 'ok' | 'skipped' | 'error' */
    private static function process( $id, $action ) {
        try {
            if ( 'delete' === $action ) {
                // Toplu "silme" = sıkı denetimli karantina; kullanımda olabilecekler atlanır.
                $result = ERDO_Quarantine::quarantine( $id, true );
                if ( ! is_wp_error( $result ) ) {
                    return 'ok';
                }
                return in_array( $result->get_error_code(), array( 'in_use', 'maybe_in_use', 'already', 'shared' ), true ) ? 'skipped' : 'error';
            }
            $result = ERDO_Converter::convert( $id );
            if ( is_wp_error( $result ) ) {
                return 'error';
            }
            // Zaten modern formatta / animasyonlu / kopyası daha büyük çıkan görseller hata değil.
            return 'ok' === $result['status'] ? 'ok' : 'skipped';
        } catch ( Throwable $e ) {
            return 'error';
        }
    }

    private static function count( $outcome, $id ) {
        delete_option( 'erdo_queue_current' );
        update_option( 'erdo_queue_done', (int) get_option( 'erdo_queue_done', 0 ) + 1, false );
        if ( 'skipped' === $outcome ) {
            update_option( 'erdo_queue_skipped', (int) get_option( 'erdo_queue_skipped', 0 ) + 1, false );
        } elseif ( 'error' === $outcome ) {
            update_option( 'erdo_queue_errors', array_merge( (array) get_option( 'erdo_queue_errors', array() ), array( (int) $id ) ), false );
        }
    }

    /* ------------------------------------------------------------------
       BİTİŞ
    ------------------------------------------------------------------ */

    private static function finish() {
        wp_clear_scheduled_hook( self::HOOK );
        update_option( 'erdo_queue_status', 'done', false );
        delete_option( 'erdo_queue_ids' );

        if ( 'convert' === get_option( 'erdo_queue_action' ) ) {
            $made = (int) get_option( 'erdo_queue_done', 0 ) - (int) get_option( 'erdo_queue_skipped', 0 ) - count( (array) get_option( 'erdo_queue_errors', array() ) );
            ERDO_Activity::log( 'convert', $made, array( 'queue' => (int) get_option( 'erdo_queue_started', 0 ) ) );
        }

        // İstatistikleri güncelle
        ERDO_Auditor::clear_all_cache();
    }

    /* ------------------------------------------------------------------
       DURUM
    ------------------------------------------------------------------ */

    public static function get_status() {
        $status  = get_option( 'erdo_queue_status', 'idle' );
        $total   = (int) get_option( 'erdo_queue_total', 0 );
        $done    = (int) get_option( 'erdo_queue_done', 0 );
        $errors  = (array) get_option( 'erdo_queue_errors', array() );
        $skipped = (int) get_option( 'erdo_queue_skipped', 0 );

        $pct = ( $total > 0 ) ? round( ( $done / $total ) * 100 ) : 0;

        return array(
            'status'   => $status,
            'total'    => $total,
            'done'     => $done,
            'errors'   => count( $errors ),
            'skipped'  => $skipped,
            'percent'  => $pct,
            'running'  => ( 'running' === $status ),
            'action'   => get_option( 'erdo_queue_action', 'convert' ),
            'started'  => (int) get_option( 'erdo_queue_started', 0 ),
        );
    }

    /** Son dönüştürme kuyruğu (başlangıç zamanıyla tanınır) hâlâ geri alınabilir mi? */
    public static function can_undo( $started = 0 ) {
        return ! self::is_running()
            && get_option( 'erdo_queue_undo_ids' )
            && ( ! $started || (int) get_option( 'erdo_queue_started', 0 ) === $started );
    }

    /**
     * Son dönüştürme kuyruğunu geri alır: o kuyruktaki görsellerin WebP/AVIF
     * kopyaları silinir (orijinaller zaten hiç değişmedi). Döner: geri alınan sayı.
     */
    public static function undo() {
        if ( ! self::can_undo() ) {
            return 0;
        }
        $ids = array_map( 'intval', (array) get_option( 'erdo_queue_undo_ids', array() ) );
        foreach ( $ids as $id ) {
            ERDO_Converter::revert( $id );
        }
        delete_option( 'erdo_queue_undo_ids' );
        ERDO_Auditor::clear_all_cache();
        return count( $ids );
    }

    public static function is_running() {
        return get_option( 'erdo_queue_status' ) === 'running';
    }
}
