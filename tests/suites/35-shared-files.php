<?php
/**
 * Two attachments, one file (PLAN-3.1 A3). WPML and Polylang create a copy of
 * the attachment row per language that points at the same file. Nothing done to
 * one row may take the file away from the other.
 */

et_index_rebuild();
$m = et_fixtures();
et_options( array( 'erdo_convert_format' => 'webp' ) );

$a    = $m['img']['attached_only'];
$file = get_attached_file( $a );
$dup  = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'translation', 'post_status' => 'inherit' ), $file );
update_post_meta( $dup, ET_FIXTURE_META, 1 );
wp_update_attachment_metadata( $dup, wp_get_attachment_metadata( $a ) );
set_post_thumbnail( $m['post']['featured'], $a );

$all_there = function ( $id ) {
    foreach ( et_attachment_files( $id ) as $f ) {
        et_assert( file_exists( $f ), 'missing: ' . basename( $f ) );
    }
};

et_test( 'the unused translation of a used image counts as used', function () use ( $dup ) {
    et_eq( true, et_is_used( $dup ) );
    et_assert( ! in_array( $dup, et_unused_ids(), true ), 'offered for cleanup' );
    et_assert( count( et_usage_labels( $dup ) ) > 0, 'detail panel lists no place' );
} );

et_test( 'quarantine never moves a shared file, not even on explicit request', function () use ( $a, $dup, $all_there ) {
    foreach ( array( true, false ) as $strict ) {
        $r = et_quarantine( $dup, $strict );
        et_assert( is_wp_error( $r ), 'moved (strict=' . (int) $strict . ')' );
        $all_there( $a );
    }
} );

et_test( 'renaming updates every row that shares the file, undo too', function () use ( $a, $dup, $all_there ) {
    et_convert( $a, 'webp' );
    $old = get_attached_file( $a );
    et_not_error( et_rename( $a, 'shared-renamed' ) );
    et_assert( get_attached_file( $a ) !== $old, 'not renamed' );
    et_eq( get_attached_file( $a ), get_attached_file( $dup ) );
    et_eq( wp_get_attachment_metadata( $a )['sizes'], wp_get_attachment_metadata( $dup )['sizes'] );
    $all_there( $a );
    $all_there( $dup );
    et_not_error( et_rename_undo_last( $a ) );
    et_eq( $old, get_attached_file( $dup ) );
    $all_there( $dup );
} );

et_test( 'removing the copies of one row does not leave the other pointing at missing files', function () use ( $a, $dup, $m ) {
    et_convert( $a, 'webp' );
    et_convert( $dup, 'webp' );
    et_options( array( 'erdo_serve_webp' => 1, 'erdo_webp_serve_method' => 'picture' ) );
    et_restore( $dup );
    $left = et_picture( wp_get_attachment_image_src( $a, 'full' )[0], $a );
    et_assert( false === strpos( $left, '<source' ), '<source> still points at deleted copies' );
} );

et_test( 'deleting one row keeps the WebP copies of the other', function () use ( $a, $dup ) {
    et_convert( $a, 'webp' );
    $sib = get_attached_file( $a ) . '.webp';
    et_assert( file_exists( $sib ), 'precondition: copy exists' );
    // WPML / Polylang keep the shared files when a translation is deleted.
    $keep = function ( $f ) {
        return preg_match( '/\.(webp|avif)$/', $f ) ? $f : '';
    };
    add_filter( 'wp_delete_file', $keep );
    wp_delete_attachment( $dup, true );
    remove_filter( 'wp_delete_file', $keep );
    clearstatcache();
    et_assert( file_exists( $sib ), 'copy deleted with the translation' );
} );
