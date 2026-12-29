<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.4.1.
/**
 * 3.4.1 integration tests: setting an avatar from a local file, and the
 * `wp zmai avatar set|remove|list` commands.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-341.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Admin;
use AuthorOrUserImage\Image_Store;
use AuthorOrUserImage\Migration;
use AuthorOrUserImage\Plugin;
use AuthorOrUserImage\Site_Health;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! is_file( ABSPATH . '.zmai-test-instance' ) ) {
	throw new RuntimeException( 'Use only a disposable local WordPress test instance.' );
}

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once __DIR__ . '/migration-upload-transport.php';

$zmai_341_checks   = 0;
$zmai_341_failures = array();

$expect = static function ( $condition, $label ) use ( &$zmai_341_checks, &$zmai_341_failures ) {
	++$zmai_341_checks;
	if ( ! $condition ) {
		$zmai_341_failures[] = $label;
	}
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
};

global $wpdb;
$store     = new Image_Store();
$migration = new Migration( $store );
$plugin    = Plugin::instance();
$uploads   = wp_upload_dir();
wp_mkdir_p( $uploads['path'] );

$created_users = array();
$temp_files    = array();
$old_version   = get_option( Image_Store::VERSION_OPTION, null );
$old_policy    = get_option( 'zmai_upload_policy', null );
$held_lock     = null;

$status = static function ( $id ) use ( $wpdb ) {
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d', $wpdb->posts, $id ) );
};
$make_public = static function ( $id ) use ( $wpdb ) {
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'inherit' ), array( 'ID' => $id ) );
	clean_post_cache( $id );
};
$set_version = static function ( $version ) {
	update_option( Image_Store::VERSION_OPTION, $version, false );
};
$data_version = static function () use ( $store ) {
	$store->clear_option_cache( Image_Store::VERSION_OPTION );
	return (string) get_option( Image_Store::VERSION_OPTION, '0' );
};
$reset_schedule = static function () {
	wp_clear_scheduled_hook( Plugin::UPGRADE_HOOK );
	delete_option( Plugin::UPGRADE_ATTEMPTS_OPTION );
};

$repo_root = defined( 'ZMAI_TEST_CANDIDATE' ) ? ZMAI_TEST_CANDIDATE : dirname( __DIR__ );
$run_cli   = static function ( array $subargs ) use ( $repo_root ) {
	$cmd  = array_merge( array( PHP_BINARY, '/usr/local/bin/wp', '--path=' . ABSPATH, '--require=' . $repo_root . '/tests/candidate-bootstrap.php' ), $subargs );
	$proc = proc_open( $cmd, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, ABSPATH );
	if ( ! is_resource( $proc ) ) {
		return array( 'code' => -1, 'stdout' => '', 'stderr' => 'proc_open failed' );
	}
	fclose( $pipes[0] );
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $proc );
	wp_cache_flush();
	return array( 'code' => $code, 'stdout' => $stdout, 'stderr' => $stderr );
};
$json_line = static function ( $stdout ) {
	foreach ( explode( "\n", $stdout ) as $line ) {
		$decoded = json_decode( trim( $line ), true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}
	}
	return array();
};

try {
	wp_set_current_user( 0 );
	delete_option( 'zmai_upload_policy' );
	$has_feature = method_exists( $store, 'save_local_file' );
	$expect( $has_feature, 'the 3.4.1 local-file avatar method is present' );
	if ( ! $has_feature ) {
		throw new RuntimeException( 'Candidate predates 3.4.1.' );
	}
	$set_version( ZMAI_VERSION );

	$make_user = static function ( $prefix ) use ( &$created_users ) {
		$login           = $prefix . '-' . wp_generate_uuid4();
		$id              = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => $login . '@example.invalid',
				'user_pass'  => 'public-local-test-fixture',
				'role'       => 'subscriber',
			)
		);
		$created_users[] = (int) $id;
		return get_userdata( $id );
	};
	$outside = sys_get_temp_dir() . '/zmai341-' . wp_generate_uuid4();
	mkdir( $outside );
	$make_png = static function ( $name, $width, $height, $red ) use ( $outside, &$temp_files ) {
		$path = $outside . '/' . $name;
		$img  = imagecreatetruecolor( $width, $height );
		imagefill( $img, 0, 0, imagecolorallocate( $img, $red, 80, 40 ) );
		imagepng( $img, $path );
		$temp_files[] = $path;
		return $path;
	};
	$owned = static function ( $user_id ) use ( $wpdb, $store ) {
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY post_id', $wpdb->postmeta, '_zmai_avatar_owner', $store->owner_name( $user_id ) ) ) );
	};
	$current = static function ( $user_id ) use ( $store ) {
		Image_Store::reset_request_cache();
		wp_cache_delete( $user_id, 'user_meta' );
		return (int) $store->get_user_attachment_id( $user_id );
	};

	// =========================================================================
	// Image_Store::save_local_file().
	// =========================================================================
	$maya   = $make_user( 'zmai341a' );
	$first  = $make_png( 'first.png', 400, 300, 200 );
	$hash   = hash_file( 'sha256', $first );
	$set_id = $store->save_local_file( $first, $maya->ID );
	$expect( is_int( $set_id ) && $set_id > 0, 'a local file outside the uploads folder becomes the avatar with no signed-in user' );
	if ( ! is_int( $set_id ) ) {
		throw new RuntimeException( 'save_local_file failed: ' . ( is_wp_error( $set_id ) ? $set_id->get_error_code() : 'unknown' ) );
	}
	$expect( 'private' === $status( $set_id ) && array( $set_id ) === $owned( $maya->ID ) && $set_id === $current( $maya->ID ), 'the new attachment is private, owned by the user and current' );
	$expect( is_file( $first ) && hash_equals( $hash, hash_file( 'sha256', $first ) ), 'the source file is left in place and unchanged' );
	$file = get_attached_file( $set_id, true );
	$meta = wp_get_attachment_metadata( $set_id, true );
	$expect( 0 === strpos( basename( $file ), 'zmai-upload-' ) && 0 === strpos( realpath( $file ), realpath( $uploads['basedir'] ) ) && isset( $meta['sizes']['zmai-avatar'] ) && $meta['sizes']['zmai-avatar']['width'] === $meta['sizes']['zmai-avatar']['height'], 'the stored copy has a generated name inside uploads and a square rendition' );
	$expect( '' !== (string) $store->get_url( $maya->ID, $store->get_size(), false ), 'the avatar has a URL' );
	$expect( (string) $set_id === (string) get_user_meta( $maya->ID, Image_Store::user_meta_key( Image_Store::USER_META ), true ), 'the avatar is recorded as the explicit choice' );
	$expect( 0 === count( glob( get_temp_dir() . 'zmai-cli*' ) ), 'no private working copy is left behind' );

	$second    = $make_png( 'second.png', 640, 640, 20 );
	// The working copy sits in a temporary folder other accounts may share: it has to be
	// private from the moment it exists, whatever the process mask is.
	$zmai_341_mode = null;
	$zmai_341_spy  = static function ( $upload ) use ( &$zmai_341_mode ) {
		if ( is_array( $upload ) && isset( $upload['tmp_name'] ) && false !== strpos( basename( $upload['tmp_name'] ), 'zmai-cli' ) ) {
			clearstatcache( true, $upload['tmp_name'] );
			$zmai_341_mode = fileperms( $upload['tmp_name'] ) & 0777;
		}
		return $upload;
	};
	add_filter( 'wp_handle_sideload_prefilter', $zmai_341_spy );
	$zmai_341_mask = umask( 0 );
	$replaced      = $store->save_local_file( $second, $maya->ID );
	$zmai_341_kept = umask( $zmai_341_mask );
	remove_filter( 'wp_handle_sideload_prefilter', $zmai_341_spy );
	$expect( '\\' === DIRECTORY_SEPARATOR || 0600 === $zmai_341_mode, 'the working copy is readable by its owner only, even under an open process mask' );
	$expect( 0 === $zmai_341_kept, 'the process mask is left as it was' );
	$old_files = is_file( $file );
	$expect( is_int( $replaced ) && $replaced !== $set_id && array( $replaced ) === $owned( $maya->ID ) && $replaced === $current( $maya->ID ) && null === get_post( $set_id ) && ! $old_files, 'setting again replaces the avatar and deletes the old attachment and file' );

	$before = $owned( $maya->ID );
	$text   = $outside . '/not-an-image.png';
	file_put_contents( $text, 'plain text, not an image' );
	$temp_files[] = $text;
	$bad          = $store->save_local_file( $text, $maya->ID );
	$expect( is_wp_error( $bad ) && $before === $owned( $maya->ID ) && $replaced === $current( $maya->ID ), 'a file that is not an image is refused and the avatar stays' );
	$huge = $make_png( 'huge.png', 4100, 8, 10 );
	$bad  = $store->save_local_file( $huge, $maya->ID );
	$expect( is_wp_error( $bad ) && 'zmai_invalid_dimensions' === $bad->get_error_code(), 'an image wider than 4096 pixels is refused' );
	$bad = $store->save_local_file( 'file://' . $second, $maya->ID );
	$expect( is_wp_error( $bad ) && 'zmai_invalid_image' === $bad->get_error_code(), 'a stream wrapper path is refused' );
	$bad = $store->save_local_file( $outside . '/missing.png', $maya->ID );
	$expect( is_wp_error( $bad ) && 'zmai_invalid_image' === $bad->get_error_code(), 'a missing file is refused' );
	$link = $outside . '/link.png';
	if ( function_exists( 'symlink' ) && @symlink( $second, $link ) ) {
		$temp_files[] = $link;
		$bad          = $store->save_local_file( $link, $maya->ID );
		$expect( is_wp_error( $bad ), 'a symbolic link is refused' );
	}
	$bad = $store->save_local_file( $second, 0 );
	$expect( is_wp_error( $bad ), 'the site default cannot be set through this path' );
	$bad = $store->save_local_file( $second, 999999999 );
	$expect( is_wp_error( $bad ) && 'zmai_invalid_user' === $bad->get_error_code(), 'an unknown user ID is refused' );
	$expect( $before === $owned( $maya->ID ) && $replaced === $current( $maya->ID ) && 'private' === $status( $replaced ), 'refused files leave no attachment behind' );

	$blocked = $make_user( 'zmai341b' );
	$store->set_blocked( $blocked->ID, true );
	$bad = $store->save_local_file( $second, $blocked->ID );
	$expect( is_wp_error( $bad ) && 'zmai_blocked' === $bad->get_error_code() && array() === $owned( $blocked->ID ), 'an account with uploads disabled is refused' );

	$busy      = $make_user( 'zmai341c' );
	$held_lock = $store->get_lock()->acquire_lock( 'zmai_avatar_lock_user_' . $busy->ID );
	if ( $held_lock && ! is_wp_error( $held_lock ) ) {
		$bad = $store->save_local_file( $second, $busy->ID );
		$store->get_lock()->release_lock( $held_lock );
		$held_lock = null;
		$expect( is_wp_error( $bad ) && array() === $owned( $busy->ID ), 'a held owner lock stops the write' );
	} else {
		$held_lock = null;
		$expect( false, 'could take the owner lock for the busy check' );
	}

	// =========================================================================
	// wp zmai avatar set.
	// =========================================================================
	$cli_user = $make_user( 'zmai341d' );
	$ran      = $run_cli( array( 'zmai', 'avatar', 'set', $cli_user->user_login, $first, '--format=json' ) );
	$row      = $json_line( $ran['stdout'] );
	$cli_id   = $current( $cli_user->ID );
	$expect( is_array( json_decode( trim( $ran['stdout'] ), true ) ), 'with --format=json the whole output is one JSON document, with no "Success" line after it' );
	$expect( 0 === $ran['code'] && $cli_id > 0 && $cli_id === ( $row['attachment_id'] ?? 0 ) && $cli_user->ID === ( $row['user_id'] ?? 0 ) && $cli_user->user_login === ( $row['user_login'] ?? '' ) && '' !== ( $row['url'] ?? '' ) && 'private' === $status( $cli_id ), 'wp zmai avatar set by login stores a private avatar and reports it' );
	$ran    = $run_cli( array( 'zmai', 'avatar', 'set', $cli_user->user_email, $second ) );
	$by_mail = $current( $cli_user->ID );
	$expect( 0 === $ran['code'] && $by_mail > 0 && $by_mail !== $cli_id && array( $by_mail ) === $owned( $cli_user->ID ) && false !== strpos( $ran['stdout'], 'Avatar set for' ), 'wp zmai avatar set by email replaces the avatar' );
	$ran   = $run_cli( array( 'zmai', 'avatar', 'set', (string) $cli_user->ID, $first ) );
	$by_id = $current( $cli_user->ID );
	$expect( 0 === $ran['code'] && $by_id > 0 && $by_id !== $by_mail && array( $by_id ) === $owned( $cli_user->ID ), 'wp zmai avatar set by user ID replaces the avatar' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'set', 'zmai341-nobody', $first ) );
	$expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'No user of this site' ), 'wp zmai avatar set fails for an unknown user' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'set', $cli_user->user_login, $text ) );
	$expect( 0 !== $ran['code'] && $by_id === $current( $cli_user->ID ), 'wp zmai avatar set fails for a file that is not an image and keeps the avatar' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'set', $blocked->user_login, $first ) );
	$expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'disabled for this account' ), 'wp zmai avatar set fails for an account with uploads disabled' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'set', $cli_user->user_login, $first, '--format=xml' ) );
	$expect( 0 !== $ran['code'] && $by_id === $current( $cli_user->ID ), 'wp zmai avatar set rejects an unknown format before writing' );

	// =========================================================================
	// wp zmai avatar list.
	// =========================================================================
	$ran  = $run_cli( array( 'zmai', 'avatar', 'list', '--format=json' ) );
	$rows = $json_line( $ran['stdout'] );
	$by   = array();
	foreach ( $rows as $listed ) {
		$by[ (int) $listed['user_id'] ] = $listed;
	}
	$expect( 0 === $ran['code'] && isset( $by[ $maya->ID ], $by[ $cli_user->ID ] ) && ! isset( $by[ $blocked->ID ] ) && ! isset( $by[ $busy->ID ] ) && $by_id === $by[ $cli_user->ID ]['attachment_id'] && $replaced === $by[ $maya->ID ]['attachment_id'], 'wp zmai avatar list shows users with an avatar and nobody else' );
	$keys = $rows ? array_keys( $rows[0] ) : array();
	$expect( array( 'user_id', 'user_login', 'attachment_id', 'url' ) === $keys, 'the list holds IDs, logins and URLs but no email address' );
	$ran   = $run_cli( array( 'zmai', 'avatar', 'list', '--format=count' ) );
	$expect( 0 === $ran['code'] && (string) count( $rows ) === trim( $ran['stdout'] ), 'wp zmai avatar list --format=count matches the list' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'list', '--format=ids' ) );
	$ids = array_map( 'intval', preg_split( '/\s+/', trim( $ran['stdout'] ), -1, PREG_SPLIT_NO_EMPTY ) );
	$expect( 0 === $ran['code'] && in_array( $maya->ID, $ids, true ) && count( $ids ) === count( $rows ), 'wp zmai avatar list --format=ids prints the user IDs' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'list' ) );
	$expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], $maya->user_login ) && false === strpos( $ran['stdout'], '@example.invalid' ), 'the table lists the login and no email address' );

	// =========================================================================
	// wp zmai avatar remove.
	// =========================================================================
	$ran = $run_cli( array( 'zmai', 'avatar', 'remove', $cli_user->user_login ) );
	$expect( $by_id === $current( $cli_user->ID ) && null !== get_post( $by_id ), 'wp zmai avatar remove without --yes and without an answer removes nothing' );
	$kept = get_attached_file( $by_id, true );
	$ran  = $run_cli( array( 'zmai', 'avatar', 'remove', $cli_user->user_login, '--yes' ) );
	clean_post_cache( $by_id );
	$expect( 0 === $ran['code'] && 0 === $current( $cli_user->ID ) && array() === $owned( $cli_user->ID ) && ! is_file( $kept ) && false !== strpos( $ran['stdout'], 'Avatar removed for' ), 'wp zmai avatar remove --yes deletes the attachment and its file' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'remove', $cli_user->user_login, '--yes' ) );
	$expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], 'no avatar to remove' ), 'removing again reports that nothing is stored' );
	$fresh    = $make_user( 'zmai341f' );
	$meta_key = AuthorOrUserImage\Image_Store::user_meta_key( AuthorOrUserImage\Image_Store::USER_META );
	$ran      = $run_cli( array( 'zmai', 'avatar', 'remove', $fresh->user_login, '--yes' ) );
	wp_cache_delete( $fresh->ID, 'user_meta' );
	$expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], 'no avatar to remove' ) && ! metadata_exists( 'user', $fresh->ID, $meta_key ), 'removing for a user who never had an avatar says so and stores no "removed" choice' );
	// Review round 2: a removal that failed after "no avatar" was stored is finished by a second run, after asking.
	$stuck    = $make_user( 'zmai341stuck' );
	$stuck_id = $store->save_local_file( $make_png( 'stuck.png', 300, 300, 150 ), $stuck->ID );
	update_user_meta( $stuck->ID, $meta_key, 0 );
	AuthorOrUserImage\Image_Store::reset_request_cache();
	$expect( is_int( $stuck_id ) && ! $store->has_avatar( $stuck->ID ) && $store->has_avatar_leftovers( $stuck->ID ) && ! $store->has_avatar_leftovers( $fresh->ID ), 'has_avatar_leftovers() finds the files of a removal that did not finish' );
	// Review round 3: a failed lookup means "something may be left", not an uncaught exception.
	$break_query = static function ( $query ) {
		return false !== strpos( $query, AuthorOrUserImage\Image_Store::ATTACHMENT_OWNER_META ) && false !== strpos( $query, 'LIMIT 1' ) ? 'SELECT missing_column FROM zmai_missing_table' : $query;
	};
	$show_errors = $GLOBALS['wpdb']->suppress_errors( true );
	add_filter( 'query', $break_query );
	try {
		$answer = $store->has_avatar_leftovers( $fresh->ID );
	} catch ( Throwable $e ) {
		$answer = $e;
	}
	remove_filter( 'query', $break_query );
	$GLOBALS['wpdb']->suppress_errors( $show_errors );
	$GLOBALS['wpdb']->last_error = '';
	$expect( true === $answer, 'a leftovers lookup that fails answers true instead of throwing' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'remove', $stuck->user_login ) );
	clean_post_cache( (int) $stuck_id );
	$expect( null !== get_post( $stuck_id ), 'finishing an earlier removal asks first: without --yes nothing is deleted' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'remove', $stuck->user_login, '--yes' ) );
	clean_post_cache( (int) $stuck_id );
	$expect( 0 === $ran['code'] && null === get_post( $stuck_id ) && ! $store->has_avatar_leftovers( $stuck->ID ) && false !== strpos( $ran['stdout'], 'Avatar removed' ), 'a second run deletes the files that were left' );
	$expect( false === $store->has_avatar( $fresh->ID ) && true === $store->has_avatar( $maya->ID ) && false === $store->has_avatar( 0 ), 'has_avatar() is true only for a user with an avatar of their own' );
	$ran = $run_cli( array( 'zmai', 'avatar', 'remove', 'zmai341-nobody', '--yes' ) );
	$expect( 0 !== $ran['code'], 'wp zmai avatar remove fails for an unknown user' );
	$expect( $replaced === $current( $maya->ID ), 'removing one avatar leaves the others' );

	if ( is_multisite() ) {
		$outsider = $make_user( 'zmai341e' );
		remove_user_from_blog( $outsider->ID, get_current_blog_id() );
		$ran = $run_cli( array( 'zmai', 'avatar', 'set', $outsider->user_login, $first ) );
		$expect( 0 !== $ran['code'] && array() === $owned( $outsider->ID ), 'a network user who is not a member of this site is refused' );
		$bad = $store->save_local_file( $first, $outsider->ID );
		$expect( is_wp_error( $bad ) && 'zmai_invalid_user' === $bad->get_error_code(), 'the store refuses a non-member too' );
	}
} finally {
	wp_set_current_user( 1 );
	if ( $held_lock && ! is_wp_error( $held_lock ) ) {
		$store->get_lock()->release_lock( $held_lock );
	}
	foreach ( $created_users as $uid ) {
		$store->delete_user_avatar( $uid );
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			wpmu_delete_user( $uid );
		} else {
			wp_delete_user( $uid );
		}
	}
	foreach ( $temp_files as $path ) {
		if ( is_file( $path ) || is_link( $path ) ) {
			unlink( $path );
		}
	}
	if ( isset( $outside ) && is_dir( $outside ) ) {
		rmdir( $outside );
	}
	foreach ( array(
		Image_Store::VERSION_OPTION => $old_version,
		'zmai_upload_policy'        => $old_policy,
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
		'checks'   => $zmai_341_checks,
		'failures' => $zmai_341_failures,
	)
) . "\n";
WP_CLI::halt( $zmai_341_failures ? 1 : 0 );
