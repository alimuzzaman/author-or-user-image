<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for the 3.3.1 fixes.
/**
 * 3.3.1 integration tests: private avatar attachments, the status backfill, and remembered email lookups.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-331.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Image_Store;
use AuthorOrUserImage\Migration;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! is_file( ABSPATH . '.zmai-test-instance' ) ) {
	throw new RuntimeException( 'Use only a disposable local WordPress test instance.' );
}

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once __DIR__ . '/migration-upload-transport.php';

$zmai_331_checks   = 0;
$zmai_331_failures = array();

$expect = static function ( $condition, $label ) use ( &$zmai_331_checks, &$zmai_331_failures ) {
	++$zmai_331_checks;
	if ( ! $condition ) {
		$zmai_331_failures[] = $label;
	}
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
};

global $wpdb;
$store   = new Image_Store();
$uploads = wp_upload_dir();
wp_mkdir_p( $uploads['path'] );

$created_users       = array();
$created_attachments = array();
$created_comments    = array();
$temp_files          = array();
$old_default         = get_option( Image_Store::DEFAULT_OPTION, null );
$old_role_defaults   = get_option( Image_Store::ROLE_DEFAULTS_OPTION, null );
$old_version         = get_option( Image_Store::VERSION_OPTION, null );
$old_policy          = get_option( 'zmai_upload_policy', null );

$make_user = static function ( $role, $email = '' ) use ( &$created_users ) {
	$login = 'zmai331-' . wp_generate_uuid4();
	$uid   = wp_insert_user(
		array(
			'user_login' => $login,
			'user_email' => '' !== $email ? $email : $login . '@example.invalid',
			'user_pass'  => 'public-local-test-fixture',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $uid ) ) {
		throw new RuntimeException( 'Failed to create user: ' . $uid->get_error_message() );
	}
	$created_users[] = (int) $uid;
	return (int) $uid;
};

$make_png = static function () use ( $uploads, &$temp_files ) {
	$path = $uploads['path'] . '/zmai331-' . wp_generate_uuid4() . '.png';
	$img  = imagecreatetruecolor( 400, 300 );
	imagefill( $img, 0, 0, imagecolorallocate( $img, 30, 120, 200 ) );
	imagepng( $img, $path );
	$temp_files[] = $path;
	return $path;
};

$stage_file = static function ( $field ) use ( $make_png ) {
	$path             = $make_png();
	$_FILES[ $field ] = array(
		'name'     => 'avatar.png',
		'tmp_name' => $path,
		'size'     => filesize( $path ),
		'error'    => UPLOAD_ERR_OK,
	);
};

$status = static function ( $id ) use ( $wpdb ) {
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d', $wpdb->posts, $id ) );
};

$make_public = static function ( $id ) use ( $wpdb ) {
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'inherit' ), array( 'ID' => $id ) );
	clean_post_cache( $id );
};

$rest_get = static function ( $route, array $params = array() ) {
	$request = new WP_REST_Request( 'GET', $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};

$has_backfill = method_exists( $store, 'make_owned_attachments_private' );

try {
	wp_set_current_user( 1 );
	delete_option( 'zmai_upload_policy' );

	// =========================================================================
	// New avatar attachments are private, on every path that stores one.
	// =========================================================================
	$u_owner = $make_user( 'subscriber' );
	$u_other = $make_user( 'subscriber' );
	$stage_file( 'u_av' );
	$att_user = $store->save_upload( 'u_av', $u_owner, true );
	$expect( is_int( $att_user ) && 'private' === $status( $att_user ), 'user avatar upload is stored with private status' );

	$stage_file( 'd_av' );
	$att_default = $store->save_upload( 'd_av', 0 );
	$expect( is_int( $att_default ) && 'private' === $status( $att_default ), 'site default upload is stored with private status' );

	$stage_file( 'role_avatar' );
	$att_role = $store->save_role_default_upload( 'role_avatar', 'editor' );
	$expect( is_int( $att_role ) && 'private' === $status( $att_role ), 'role default upload is stored with private status' );

	$unrelated_file = $make_png();
	$unrelated      = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => 'Unrelated post image',
		),
		$unrelated_file
	);
	$created_attachments[] = $unrelated;
	$expect( 'inherit' === $status( $unrelated ), 'an unrelated Media Library attachment keeps the core inherit status' );

	$avatar_url = is_int( $att_user ) ? $store->get_url( $u_owner, 96, false ) : '';
	$expect( '' !== $avatar_url && $avatar_url === get_avatar_url( $u_owner, array( 'size' => 96 ) ), 'a private avatar attachment still renders through get_avatar_url()' );

	// Core restores a trashed attachment as "inherit", which would publish the avatar again.
	if ( is_int( $att_user ) ) {
		wp_trash_post( $att_user );
		wp_untrash_post( $att_user );
		$expect( 'private' === $status( $att_user ), 'an avatar attachment restored from the trash stays private' );
		wp_trash_post( $unrelated );
		wp_untrash_post( $unrelated );
		$expect( 'inherit' === $status( $unrelated ), 'an unrelated attachment restored from the trash keeps the inherit status' );
	}

	// =========================================================================
	// Core routes no longer hand the original or its owner to other people.
	// =========================================================================
	if ( is_int( $att_user ) ) {
		wp_set_current_user( 0 );
		$single = $rest_get( '/wp/v2/media/' . $att_user );
		$expect( 401 === $single->get_status(), 'logged-out GET /wp/v2/media/<id> is refused' );
		$listed = $rest_get( '/wp/v2/media', array( 'include' => array( $att_user ) ) );
		$expect( 200 === $listed->get_status() && array() === $listed->get_data(), 'logged-out GET /wp/v2/media?include=<id> returns nothing' );
		$oembed = $rest_get( '/oembed/1.0/embed', array( 'url' => add_query_arg( 'attachment_id', $att_user, home_url( '/' ) ) ) );
		$expect( 404 === $oembed->get_status(), 'logged-out oEmbed lookup of the attachment URL finds nothing' );

		wp_set_current_user( $u_other );
		$expect( 403 === $rest_get( '/wp/v2/media/' . $att_user )->get_status(), 'another subscriber cannot read the attachment' );

		wp_set_current_user( $u_owner );
		$expect( 200 === $rest_get( '/wp/v2/media/' . $att_user )->get_status(), 'the owner can still read their own attachment' );
		wp_set_current_user( 1 );
	}

	// =========================================================================
	// Avatars stored by 3.3.0 and earlier are switched in bounded steps.
	// =========================================================================
	if ( $has_backfill && is_int( $att_user ) && is_int( $att_default ) && is_int( $att_role ) ) {
		$store->make_owned_attachments_private();
		$make_public( $att_user );
		$make_public( $att_default );
		$expect( false === $store->make_owned_attachments_private( 1 ), 'a backfill call that reaches its limit reports that work may remain' );
		$expect( 1 === (int) ( 'private' === $status( $att_user ) ) + (int) ( 'private' === $status( $att_default ) ), 'a limit of one changes exactly one attachment' );
		$expect( true === $store->make_owned_attachments_private(), 'a later backfill call finishes and reports completion' );
		$expect(
			'private' === $status( $att_user ) && 'private' === $status( $att_default ) && 'private' === get_post_status( $att_user ),
			'the backfill switches every owned attachment and clears the post cache'
		);
		$expect( 'inherit' === $status( $unrelated ), 'the backfill leaves unrelated attachments alone' );

		$make_public( $att_role );
		update_option( Image_Store::VERSION_OPTION, '3.3.0', false );
		( new Migration( $store ) )->maybe_migrate();
		$expect( 'private' === $status( $att_role ), 'the upgrade migration from 3.3.0 runs the backfill' );
	} else {
		$expect( false, 'backfill for attachments stored before 3.3.1 is available' );
	}

	// =========================================================================
	// Guest comment avatars: one registered-user lookup per email per request.
	// =========================================================================
	$emails = array();
	for ( $i = 0; $i < 6; $i++ ) {
		$emails[]           = 'zmai331-guest-' . wp_generate_uuid4() . '@example.invalid';
		$created_comments[] = wp_insert_comment(
			array(
				'comment_post_ID'      => 0,
				'comment_author'       => 'Guest ' . $i,
				'comment_author_email' => $emails[ $i ],
				'comment_content'      => 'zmai331',
				'comment_approved'     => 1,
			)
		);
	}
	$comments = array_map( 'get_comment', $created_comments );
	$render   = static function () use ( $comments, $wpdb ) {
		$before = $wpdb->num_queries;
		foreach ( $comments as $comment ) {
			get_avatar( $comment, 48 );
		}
		return $wpdb->num_queries - $before;
	};
	$first    = $render();
	$second   = $render();
	$expect( $first <= count( $comments ) + 2, 'six guest comment avatars cost about one lookup each, not two (queries: ' . $first . ')' );
	$expect( 0 === $second, 'rendering the same guest avatars again in the request costs no queries (queries: ' . $second . ')' );

	// A remembered miss must not hide an account registered later in the same request.
	$late_email = $emails[0];
	$u_late     = $make_user( 'subscriber', $late_email );
	$stage_file( 'late_av' );
	$att_late = $store->save_upload( 'late_av', $u_late, true );
	$late_url = is_int( $att_late ) ? $store->get_url( $u_late, 48, false ) : '';
	$expect( '' !== $late_url && $late_url === get_avatar_url( $late_email, array( 'size' => 48 ) ), 'an account registered after a remembered miss is found by its email' );

	$moved_email = 'zmai331-moved-' . wp_generate_uuid4() . '@example.invalid';
	wp_update_user(
		array(
			'ID'         => $u_late,
			'user_email' => $moved_email,
		)
	);
	$expect(
		$late_url !== get_avatar_url( $late_email, array( 'size' => 48 ) ) && $late_url === get_avatar_url( $moved_email, array( 'size' => 48 ) ),
		'a changed email address stops matching the old address and matches the new one'
	);
} finally {
	wp_set_current_user( 1 );
	foreach ( $created_comments as $comment_id ) {
		wp_delete_comment( $comment_id, true );
	}
	foreach ( $created_users as $uid ) {
		wp_delete_user( $uid );
	}
	$store->delete_default_avatar();
	$store->delete_role_default_avatar( 'editor' );
	foreach ( $created_attachments as $attachment_id ) {
		wp_delete_attachment( $attachment_id, true );
	}
	foreach ( $temp_files as $path ) {
		if ( is_file( $path ) ) {
			unlink( $path );
		}
	}
	foreach ( array(
		Image_Store::DEFAULT_OPTION       => $old_default,
		Image_Store::ROLE_DEFAULTS_OPTION => $old_role_defaults,
		Image_Store::VERSION_OPTION       => $old_version,
		'zmai_upload_policy'              => $old_policy,
	) as $option => $value ) {
		if ( null === $value ) {
			delete_option( $option );
		} else {
			update_option( $option, $value, false );
		}
	}
}

echo wp_json_encode(
	array(
		'checks'   => $zmai_331_checks,
		'failures' => $zmai_331_failures,
	)
) . "\n";
WP_CLI::halt( $zmai_331_failures ? 1 : 0 );
