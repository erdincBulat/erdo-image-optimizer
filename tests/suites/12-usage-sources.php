<?php
/**
 * Usage sources 3.0.0 missed (PLAN-3.1 A1/A2): excerpts (WooCommerce short
 * descriptions), term descriptions, settings that hold only an attachment ID,
 * ACF options pages and term fields, user meta. Each one must be found both
 * live (hooks) and by a full rebuild, and must stop bulk quarantine.
 */

et_index_rebuild();
$dir = wp_upload_dir()['path'] . '/et' . gmdate( 'His' ) . wp_rand( 100, 999 );
wp_mkdir_p( $dir );
update_option( ET_FIXTURE_DIRS, array_merge( (array) get_option( ET_FIXTURE_DIRS, array() ), array( $dir ) ), false );

$mk = function ( $name ) use ( $dir ) {
    imagejpeg( et_noise( 500, 400, crc32( $name ) % 9999 ), "$dir/src-$name.jpg", 85 );
    return et_add_attachment( "$dir/src-$name.jpg", "src $name" );
};
$url  = 'wp_get_attachment_url';
$uid  = get_current_user_id();
$term = wp_insert_term( 'FX Sources ' . wp_rand(), 'category' );
$term = (int) $term['term_id'];
add_term_meta( $term, ET_FIXTURE_META, 1 );

$img = array();

$img['excerpt'] = $mk( 'excerpt' );
$p              = et_add_post( 'FX Product', '<p>Long text.</p>' );
wp_update_post( array( 'ID' => $p, 'post_excerpt' => '<p>Short.</p><img src="' . $url( $img['excerpt'] ) . '" alt="">' ) );

// WordPress strips <img> from term descriptions unless a plugin allows it; write it the way the editor plugins do.
$img['term_description'] = $mk( 'termdesc' );
remove_filter( 'pre_term_description', 'wp_filter_kses' );
wp_update_term( $term, 'category', array( 'description' => '<img src="' . $url( $img['term_description'] ) . '" alt="">' ) );
add_filter( 'pre_term_description', 'wp_filter_kses' );

$img['option_id'] = $mk( 'optid' );
update_option( 'fxsrc_placeholder_image', $img['option_id'] );

$img['option_array'] = $mk( 'optarr' );
update_option( 'fxsrc_theme_settings', array( 'header' => array( 'logo_id' => $img['option_array'], 'logo_width' => 120 ) ) );

$img['acf_option'] = $mk( 'acfopt' );
update_option( 'options_fxsrc_hero', $img['acf_option'] );
update_option( '_options_fxsrc_hero', 'field_64aa00bb11cc2' );

$img['acf_option_gallery'] = $mk( 'acfgal' );
update_option( 'options_fxsrc_shots', array( (string) $img['acf_option_gallery'] ) );
update_option( '_options_fxsrc_shots', 'field_64aa00bb11cc3' );

$img['acf_term'] = $mk( 'acfterm' );
update_term_meta( $term, 'fxsrc_visual', $img['acf_term'] );
update_term_meta( $term, '_fxsrc_visual', 'field_64aa00bb11cc4' );

$img['term_image_id'] = $mk( 'termimg' );
update_term_meta( $term, 'category-image-id', $img['term_image_id'] );

$img['user_url'] = $mk( 'userurl' );
update_user_meta( $uid, 'fxsrc_avatar', $url( $img['user_url'] ) );

$img['user_id'] = $mk( 'userid' );
update_user_meta( $uid, 'fxsrc_profile_photo', $img['user_id'] );

$img['post_image_id'] = $mk( 'postimg' );
update_post_meta( $p, '_fxsrc_banner_image_id', $img['post_image_id'] );

$not_used = $mk( 'dimensions' );

foreach ( $img as $name => $id ) {
    et_test( "live index: $name is used", function () use ( $id ) {
        et_eq( true, et_is_used( $id ) );
    } );
}

et_test( 'a number in a size setting is not taken for an image ID', function () use ( $p, $not_used ) {
    update_post_meta( $p, 'fxsrc_image_width', $not_used );
    update_option( 'fxsrc_logo_height', $not_used );
    et_eq( false, et_is_used( $not_used ) );
} );

et_index_rebuild();
foreach ( $img as $name => $id ) {
    et_test( "full rebuild: $name is used", function () use ( $id ) {
        et_eq( true, et_is_used( $id ) );
    } );
    et_test( "bulk quarantine refuses: $name", function () use ( $id ) {
        $r = et_quarantine( $id, true );
        if ( ! is_wp_error( $r ) ) {
            et_unquarantine( $id );
        }
        et_assert( is_wp_error( $r ), 'moved to quarantine although in use' );
    } );
}

et_test( 'every source is described with a label', function () use ( $img ) {
    foreach ( $img as $name => $id ) {
        $l = et_usage_labels( $id );
        et_assert( $l && '' !== trim( $l[0] ), "no label for $name" );
    }
} );

et_test( 'removing the reference frees the image again (option, user, term, excerpt)', function () use ( $img, $uid, $term, $p ) {
    delete_option( 'fxsrc_placeholder_image' );
    update_option( 'fxsrc_theme_settings', array( 'header' => array( 'logo_width' => 120 ) ) );
    delete_user_meta( $uid, 'fxsrc_avatar' );
    wp_update_term( $term, 'category', array( 'description' => '' ) );
    wp_update_post( array( 'ID' => $p, 'post_excerpt' => '' ) );
    foreach ( array( 'option_id', 'option_array', 'user_url', 'term_description', 'excerpt' ) as $n ) {
        et_eq( false, et_is_used( $img[ $n ] ), $n );
    }
} );

et_test( 'bulk quarantine refuses a file name found in a comment', function () use ( $p, $img, $url ) {
    $c = wp_insert_comment( array( 'comment_post_ID' => $p, 'comment_content' => 'See ' . $url( $img['excerpt'] ), 'comment_approved' => 1 ) );
    $r = et_quarantine( $img['excerpt'], true );
    wp_delete_comment( $c, true );
    if ( ! is_wp_error( $r ) ) {
        et_unquarantine( $img['excerpt'] );
    }
    et_assert( is_wp_error( $r ) && 'maybe_in_use' === $r->get_error_code(), 'not refused' );
} );

et_test( 'bulk quarantine refuses a file name found in a slider plugin table', function () use ( $img ) {
    global $wpdb;
    $t = $wpdb->prefix . 'nextend2_smartslider3_slides';
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
        et_skip( 'Smart Slider is installed here' );
    }
    $wpdb->query( "CREATE TABLE $t (id INT PRIMARY KEY, slide LONGTEXT, params LONGTEXT, thumbnail TEXT)" ); // phpcs:ignore
    $wpdb->insert( $t, array( 'id' => 1, 'slide' => '[]', 'params' => '{"backgroundImage":"$upload$\/x\/' . basename( get_attached_file( $img['user_url'] ) ) . '"}', 'thumbnail' => '' ) );
    $r = et_quarantine( $img['user_url'], true );
    $wpdb->query( "DROP TABLE $t" ); // phpcs:ignore
    if ( ! is_wp_error( $r ) ) {
        et_unquarantine( $img['user_url'] );
    }
    et_assert( is_wp_error( $r ) && 'maybe_in_use' === $r->get_error_code(), 'not refused' );
} );

et_test( 'renaming rewrites excerpts, term descriptions, term meta and user meta', function () use ( $img, $uid, $term, $p, $url ) {
    $id  = $img['term_image_id'];
    $old = $url( $id );
    wp_update_post( array( 'ID' => $p, 'post_excerpt' => '<img src="' . $old . '">' ) );
    remove_filter( 'pre_term_description', 'wp_filter_kses' );
    wp_update_term( $term, 'category', array( 'description' => '<img src="' . $old . '">' ) );
    add_filter( 'pre_term_description', 'wp_filter_kses' );
    update_term_meta( $term, 'fxsrc_bg', $old );
    update_user_meta( $uid, 'fxsrc_avatar', array( 'full' => $old ) );
    et_not_error( et_rename( $id, 'renamed-source-image' ) );
    $new = $url( $id );
    et_assert( $new !== $old, 'not renamed' );
    et_assert( false !== strpos( get_post( $p )->post_excerpt, $new ), 'excerpt' );
    et_assert( false !== strpos( get_term( $term )->description, $new ), 'term description' );
    et_eq( $new, get_term_meta( $term, 'fxsrc_bg', true ), 'term meta' );
    et_eq( $new, get_user_meta( $uid, 'fxsrc_avatar', true )['full'] ?? '', 'user meta' );
} );

/* 3.0.0 may already have moved such images: after the upgrade rebuild they come back. */
et_test( 'upgrade: images 3.0.0 wrongly quarantined are restored after the index rebuild', function () use ( $img ) {
    $wrong = $img['acf_option'];
    $right = $img['user_url']; // really unused by now
    delete_user_meta( get_current_user_id(), 'fxsrc_avatar' );
    foreach ( array( $wrong, $right ) as $id ) {
        et_not_error( et_quarantine( $id, false ) );
        et_set_quarantine_record( $id, array_merge( et_quarantine_record( $id ), array( 'in_use' => false ) ) ); // as 3.0.0 recorded it
    }
    et_simulate_upgrade_from( 6 );
    et_index_rebuild();
    et_assert( ! in_array( $wrong, et_quarantined_ids(), true ), 'still in quarantine' );
    et_assert( file_exists( get_attached_file( $wrong ) ), 'file not back' );
    et_assert( in_array( $right, et_quarantined_ids(), true ), 'an unused image was restored too' );
    et_not_error( et_unquarantine( $right ) );
} );

et_test( 'automatic emptying never deletes an image that is in use', function () use ( $img ) {
    $id = $img['acf_option'];
    et_not_error( et_quarantine( $id, false ) );
    et_set_quarantine_record( $id, array_merge( et_quarantine_record( $id ), array( 'in_use' => false, 'time' => time() - 90 * DAY_IN_SECONDS ) ) );
    update_option( 'erdo_quarantine_days', 30 );
    et_purge_expired();
    et_assert( (bool) get_post( $id ), 'deleted although in use' );
    et_assert( ! in_array( $id, et_quarantined_ids(), true ), 'left in quarantine' );
    et_assert( file_exists( get_attached_file( $id ) ), 'file not back' );
} );

foreach ( array( 'fxsrc_placeholder_image', 'fxsrc_theme_settings', 'options_fxsrc_hero', '_options_fxsrc_hero', 'options_fxsrc_shots', '_options_fxsrc_shots', 'fxsrc_logo_height' ) as $o ) {
    delete_option( $o );
}
delete_user_meta( $uid, 'fxsrc_avatar' );
delete_user_meta( $uid, 'fxsrc_profile_photo' );
