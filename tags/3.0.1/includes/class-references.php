<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ERDO_References — veritabanındaki görsel URL'lerini güvenle değiştirir
 *
 * Ham SQL REPLACE() serileştirilmiş veride uzunluk önekini bozar (s:42:"…"),
 * JSON'da kaçışlı "http:\/\/" biçimini kaçırır ve object cache'i bayat
 * bırakır. Bu sınıf:
 *   - post_content / post_excerpt, postmeta, terim açıklaması ve meta'sı, kullanıcı
 *     meta'sı ve options satırlarını PHP tarafında işler;
 *   - serileştirilmiş değeri açıp içteki string'leri değiştirip yeniden serileştirir
 *     (iç içe serileştirme dahil);
 *   - "/" ve "\/" ayraçlı URL'lerin ikisini de bulur, kaçış biçimini korur;
 *   - her değişiklikten sonra ilgili cache'i temizler.
 *
 * Eşleme, uploads altındaki göreli yol üzerinden yapılır ("2026/10/foto.jpg");
 * alan adı / şema kısmına dokunulmaz, böylece http/https ve CDN farkları sorun olmaz.
 */
class ERDO_References {

    /** Görsel uzantıları — yalnızca bunlarla biten yollar callback'e gider. */
    const EXT = 'jpe?g|png|gif|webp|avif';

    /**
     * $map_fn( string $rel_path ): ?string — yeni göreli yol ya da değişmeyecekse null.
     * $needle — aday satırları daraltmak için LIKE araması (ör. dosya adı gövdesi).
     * Döner: array( 'posts' => n, 'meta' => n, 'options' => n, 'terms' => n, 'users' => n ) değişen satır sayısı.
     */
    public static function replace( callable $map_fn, $needle, $dry_run = false ) {
        global $wpdb;
        $count = array( 'posts' => 0, 'meta' => 0, 'options' => 0, 'terms' => 0, 'users' => 0 );
        $like  = self::like( $needle );

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        // 1. İçerik — revizyonlar geçmiş kaydıdır, dokunulmaz.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE post_type <> 'revision' AND ( post_content LIKE %s OR post_excerpt LIKE %s )",
            $like,
            $like
        ) );
        foreach ( $rows as $row ) {
            $new = array(
                'post_content' => self::replace_in_value( $row->post_content, $map_fn ),
                'post_excerpt' => self::replace_in_value( $row->post_excerpt, $map_fn ),
            );
            if ( $new['post_content'] !== $row->post_content || $new['post_excerpt'] !== $row->post_excerpt ) {
                $count['posts']++;
                if ( ! $dry_run ) {
                    $wpdb->update( $wpdb->posts, $new, array( 'ID' => $row->ID ) );
                    clean_post_cache( (int) $row->ID );
                }
            }
        }

        // 2. Post meta (sayfa oluşturucular, ACF, slider'lar…)
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_value LIKE %s",
            $like
        ) );
        foreach ( $rows as $row ) {
            $new = self::replace_in_value( $row->meta_value, $map_fn );
            if ( $new !== $row->meta_value ) {
                $count['meta']++;
                if ( ! $dry_run ) {
                    $wpdb->update( $wpdb->postmeta, array( 'meta_value' => $new ), array( 'meta_id' => $row->meta_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
                    wp_cache_delete( (int) $row->post_id, 'post_meta' );
                }
            }
        }

        // 3. Seçenekler (theme_mods, widget'lar, builder global ayarları…) — geçici veriler ve kendi ayarlarımız hariç.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT option_id, option_name, option_value FROM {$wpdb->options}
             WHERE option_value LIKE %s
             AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s",
            $like,
            $wpdb->esc_like( '_transient' ) . '%',
            $wpdb->esc_like( '_site_transient' ) . '%',
            $wpdb->esc_like( 'erdo_' ) . '%'
        ) );
        foreach ( $rows as $row ) {
            $new = self::replace_in_value( $row->option_value, $map_fn );
            if ( $new !== $row->option_value ) {
                $count['options']++;
                if ( ! $dry_run ) {
                    $wpdb->update( $wpdb->options, array( 'option_value' => $new ), array( 'option_id' => $row->option_id ) );
                    wp_cache_delete( $row->option_name, 'options' );
                    wp_cache_delete( 'alloptions', 'options' );
                    wp_cache_delete( 'notoptions', 'options' );
                }
            }
        }

        // 4. Terimler: açıklama ve meta
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT term_taxonomy_id, term_id, taxonomy, description FROM {$wpdb->term_taxonomy} WHERE description LIKE %s", $like ) );
        foreach ( $rows as $row ) {
            $new = self::replace_in_value( $row->description, $map_fn );
            if ( $new !== $row->description ) {
                $count['terms']++;
                if ( ! $dry_run ) {
                    $wpdb->update( $wpdb->term_taxonomy, array( 'description' => $new ), array( 'term_taxonomy_id' => $row->term_taxonomy_id ) );
                    clean_term_cache( (int) $row->term_id, $row->taxonomy, false );
                }
            }
        }
        $count['terms'] += self::replace_in_meta_table( 'term', $like, $map_fn, $dry_run );

        // 5. Kullanıcı meta'sı (profil görselleri)
        $count['users'] += self::replace_in_meta_table( 'user', $like, $map_fn, $dry_run );

        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return $count;
    }

    /**
     * Aday satırları bulan LIKE kalıbı. ASCII dışı harfler içerikte düz, yüzde kodlu (%D0%BA) ya da
     * JSON kaçışlı (\u043a) durabilir: yerlerine joker konur, kesin eşleşmeye callback karar verir.
     */
    private static function like( $needle ) {
        global $wpdb;
        $parts = preg_split( '/(?:[^\x20-\x7E]|%[0-9a-f]{2})+/i', (string) $needle, -1, PREG_SPLIT_NO_EMPTY );
        if ( array( $needle ) !== $parts && strlen( implode( '', $parts ) ) < 4 ) {
            $parts = array_filter( explode( '/', self::uploads_path() ), 'strlen' ); // ayırt edici ASCII parça yok: uploads geçen her satır
        }
        return '%' . implode( '%', array_map( array( $wpdb, 'esc_like' ), $parts ) ) . '%';
    }

    /** Bir adın veritabanında durabileceği yazımlar: düz, yüzde kodlu, JSON kaçışlı. */
    public static function spellings( $name ) {
        return array_values( array_unique( array( $name, rawurlencode( $name ), substr( (string) wp_json_encode( $name ), 1, -1 ) ) ) );
    }

    /** termmeta / usermeta satırları. Döner: değişen satır sayısı. */
    private static function replace_in_meta_table( $type, $like, callable $map_fn, $dry_run ) {
        global $wpdb;
        $n     = 0;
        $table = 'user' === $type ? $wpdb->usermeta : $wpdb->termmeta;
        $pk    = 'user' === $type ? 'umeta_id' : 'meta_id';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS pk, %i AS object_id, meta_value FROM %i WHERE meta_value LIKE %s', $pk, $type . '_id', $table, $like ) );
        foreach ( $rows as $row ) {
            $new = self::replace_in_value( $row->meta_value, $map_fn );
            if ( $new !== $row->meta_value ) {
                $n++;
                if ( ! $dry_run ) {
                    $wpdb->update( $table, array( 'meta_value' => $new ), array( $pk => $row->pk ) );
                    wp_cache_delete( (int) $row->object_id, $type . '_meta' );
                }
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery
        return $n;
    }

    /**
     * Ham DB değerinde (serileştirilmiş olabilir) URL değiştirir ve yine ham
     * değer döndürür. Değişiklik yoksa girdiyi aynen döndürür.
     */
    public static function replace_in_value( $raw, callable $map_fn ) {
        if ( ! is_string( $raw ) || '' === $raw ) {
            return $raw;
        }

        if ( is_serialized( $raw ) ) {
            $data = @unserialize( $raw, array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors
            if ( false === $data && 'b:0;' !== $raw ) {
                return $raw; // Zaten bozuk ya da bilinmeyen sınıf içeriyor — dokunma.
            }
            $changed = false;
            $data    = self::walk( $data, $map_fn, $changed );
            return $changed ? serialize( $data ) : $raw; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
        }

        return self::replace_in_string( $raw, $map_fn );
    }

    private static function walk( $value, callable $map_fn, &$changed ) {
        if ( is_string( $value ) ) {
            $new = self::replace_in_value( $value, $map_fn ); // iç içe serileştirme
            if ( $new !== $value ) {
                $changed = true;
            }
            return $new;
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $k => $v ) {
                $value[ $k ] = self::walk( $v, $map_fn, $changed );
            }
            return $value;
        }
        if ( $value instanceof stdClass ) {
            foreach ( get_object_vars( $value ) as $k => $v ) {
                $value->$k = self::walk( $v, $map_fn, $changed );
            }
        }
        return $value;
    }

    /**
     * Düz metindeki (HTML, JSON, CSS) uploads URL'lerini değiştirir.
     * Hem "/wp-content/uploads/2026/10/a.jpg" hem "\/wp-content\/uploads\/2026\/10\/a.jpg".
     */
    public static function replace_in_string( $text, callable $map_fn ) {
        $pattern = self::pattern();
        if ( ! $pattern || false === strpos( str_replace( '\\/', '/', $text ), self::uploads_path() ) ) {
            return $text;
        }

        $out = preg_replace_callback( $pattern, function ( $m ) use ( $map_fn ) {
            $escaped = false !== strpos( $m[0], '\\' );
            $rel     = self::unescape( $m['rel'] );
            $new     = $map_fn( $rel );
            if ( null === $new || $new === $rel ) {
                return $m[0];
            }
            $new = $escaped ? substr( (string) wp_json_encode( $new ), 1, -1 ) : $new;
            return $m['prefix'] . $new;
        }, $text );
        return null === $out ? $text : $out; // PCRE hatası: içeriği boşaltma, olduğu gibi bırak
    }

    /** Metindeki uploads görsel yolları (göreli, "/" ayraçlı): array( "2026/10/a-300x200.jpg", … ) */
    public static function find_rel_paths( $text ) {
        $pattern = self::pattern();
        if ( ! is_string( $text ) || ! $pattern || false === strpos( str_replace( '\\/', '/', $text ), self::uploads_path() ) ) {
            return array();
        }
        if ( ! preg_match_all( $pattern, $text, $m ) ) {
            return array();
        }
        return array_values( array_unique( array_map( function ( $rel ) {
            return rawurldecode( self::unescape( $rel ) );
        }, $m['rel'] ) ) );
    }

    /** JSON kaçışlarını çözer: "2026\/10\/\u043a.jpg" → "2026/10/к.jpg". */
    private static function unescape( $rel ) {
        if ( false === strpos( $rel, '\\u' ) ) {
            return str_replace( '\\/', '/', $rel );
        }
        $plain = json_decode( '"' . $rel . '"' );
        return is_string( $plain ) ? $plain : str_replace( '\\/', '/', $rel );
    }

    /** Uploads URL yolu, ör. "/wp-content/uploads/" */
    public static function uploads_path() {
        $path = wp_parse_url( wp_upload_dir()['baseurl'], PHP_URL_PATH );
        return trailingslashit( $path ? $path : '/' );
    }

    private static function pattern() {
        static $cache = array();
        $upath = self::uploads_path();
        if ( isset( $cache[ $upath ] ) ) {
            return $cache[ $upath ];
        }
        $sep   = '(?:\\\\/|/)';
        $parts = array_map( function ( $p ) {
            return preg_quote( $p, '~' );
        }, array_filter( explode( '/', $upath ), 'strlen' ) );
        $prefix = $sep . implode( $sep, $parts ) . $sep;
        // Dosya yolu: ayraçlar dışında boşluk, tırnak, <>, () ve ters bölü içermez; JSON'da \uXXXX olabilir.
        // Seçenekli tekrar "(?:a|b)+" yerine açılmış biçim: uzun metinde PCRE yığınını taşırmaz.
        $chr = '[^\s"\'<>()\\\\/?#]*';
        $seg = $chr . '(?:\\\\u[0-9a-f]{4}' . $chr . ')*';
        // Ayraç "~": karakter sınıfında "#" geçtiği için "#" ayraç olarak kullanılamaz.
        $cache[ $upath ] = '~(?P<prefix>' . $prefix . ')(?P<rel>(?:' . $seg . $sep . ')*' . $seg . '\.(?:' . self::EXT . '))(?![\w.])~i';
        return $cache[ $upath ];
    }

    /**
     * Yol uploads klasörünün içinde mi? Dosya henüz olmayabilir, bu yüzden
     * klasörün gerçek yolu (realpath: "..", sembolik bağ, sürücü harfi çözülmüş)
     * karşılaştırılır. Diskteki her taşıma/silme/yazma işleminden önce çağrılır.
     */
    public static function in_uploads( $path ) {
        $base = realpath( wp_upload_dir()['basedir'] );
        $dir  = $path ? realpath( dirname( (string) $path ) ) : false;
        if ( ! $base || ! $dir || false !== strpos( wp_basename( (string) $path ), '..' ) ) {
            return false;
        }
        $base = trailingslashit( wp_normalize_path( $base ) );
        $dir  = trailingslashit( wp_normalize_path( $dir ) );
        return 0 === strpos( $dir, $base );
    }

    /** Uzantısız dosya adı. pathinfo(), yerel ayar "C" iken ASCII dışı ilk kelimeyi atar. */
    public static function stem( $path ) {
        return preg_replace( '/\.[^.]*$/', '', wp_basename( (string) $path ) );
    }

    /** "2026/10/foto.jpg" → mutlak yol */
    public static function rel_to_path( $rel ) {
        return trailingslashit( wp_upload_dir()['basedir'] ) . rawurldecode( $rel );
    }
}
