<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.6.0.
/**
 * 3.6.0 integration tests: the opt-in Gravatar import and `wp zmai gravatar import`.
 * gravatar.com is replaced by tests/gravatar-stub.php; no request leaves the machine.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-360.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Admin;
use AuthorOrUserImage\Gravatar_Import;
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

$zmai_360_checks   = 0;
$zmai_360_failures = array();

$expect = static function ( $condition, $label ) use ( &$zmai_360_checks, &$zmai_360_failures ) {
	++$zmai_360_checks;
	if ( ! $condition ) {
		$zmai_360_failures[] = $label;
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
	$has_feature = class_exists( Gravatar_Import::class );
	$expect( $has_feature, 'the 3.6.0 Gravatar import class is present' );
	if ( ! $has_feature ) {
		throw new RuntimeException( 'Candidate predates 3.6.0.' );
	}
	$set_version( ZMAI_VERSION );

	$outside = sys_get_temp_dir() . '/zmai360-' . wp_generate_uuid4();
	mkdir( $outside );
	$map_file = $outside . '/map.json';
	$log_file = $map_file . '.log';
	putenv( 'ZMAI_GRAVATAR_STUB=' . $map_file );
	require __DIR__ . '/gravatar-stub.php';
	$temp_files[] = $map_file;
	$temp_files[] = $log_file;
	$png          = $outside . '/face.png';
	$img          = imagecreatetruecolor( 512, 512 );
	imagefill( $img, 0, 0, imagecolorallocate( $img, 30, 120, 200 ) );
	imagepng( $img, $png );
	$temp_files[] = $png;

	$map      = array();
	$set_map  = static function ( $hash, $entry ) use ( &$map, $map_file ) {
		$map[ $hash ] = $entry;
		file_put_contents( $map_file, wp_json_encode( $map ) );
	};
	$requests = static function () use ( $log_file ) {
		// WordPress itself may make requests (update checks, the WP-Cron loopback); only Gravatar ones count.
		$all = is_file( $log_file ) ? array_filter( array_map( static function ( $line ) { return json_decode( $line, true ); }, file( $log_file ) ) ) : array();
		return array_values( array_filter( $all, static function ( $row ) { return false !== stripos( (string) $row['url'], 'gravatar' ); } ) );
	};
	$clear    = static function () use ( $log_file ) {
		if ( is_file( $log_file ) ) {
			unlink( $log_file );
		}
	};
	$make_user = static function ( $prefix, $role = 'subscriber' ) use ( &$created_users ) {
		$login           = $prefix . '-' . wp_generate_uuid4();
		$id              = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => ucfirst( $login ) . '@Example.invalid',
				'user_pass'  => 'public-local-test-fixture',
				'role'       => $role,
			)
		);
		$created_users[] = (int) $id;
		return get_userdata( $id );
	};
	$hash_of  = static function ( $user ) {
		return hash( 'sha256', strtolower( trim( $user->user_email ) ) );
	};
	$owned    = static function ( $user_id ) use ( $wpdb, $store ) {
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY post_id', $wpdb->postmeta, '_zmai_avatar_owner', $store->owner_name( $user_id ) ) ) );
	};
	$current  = static function ( $user_id ) use ( $store ) {
		Image_Store::reset_request_cache();
		wp_cache_delete( $user_id, 'user_meta' );
		return (int) $store->get_user_attachment_id( $user_id );
	};
	$staging  = static function () use ( $uploads ) {
		return count( glob( $uploads['basedir'] . '/{,*/,*/*/}zmai-gravatar-*', GLOB_BRACE ) );
	};
	$importer = new Gravatar_Import( $store );
	file_put_contents( $map_file, '{}' );

	// =========================================================================
	// Gravatar_Import::import_user().
	// =========================================================================
	$has = $make_user( 'zmai360a' );
	$set_map( $hash_of( $has ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$expect( $importer->is_candidate( $has->ID ), 'a user with no avatar and no choice is a candidate' );
	$expect( array() === $requests(), 'checking a candidate sends nothing' );
	$result = $importer->import_user( $has->ID );
	$id     = is_array( $result ) ? (int) $result['attachment_id'] : 0;
	$expect( is_array( $result ) && 'imported' === $result['status'] && $id > 0 && $id === $current( $has->ID ) && array( $id ) === $owned( $has->ID ) && 'private' === $status( $id ), 'a Gravatar image becomes a private avatar owned by the user' );
	$sent  = $requests();
	$parts = $sent ? wp_parse_url( $sent[0]['url'] ) : array();
	parse_str( $parts['query'] ?? '', $query );
	$expect( 1 === count( $sent ) && 'https' === ( $parts['scheme'] ?? '' ) && 'secure.gravatar.com' === ( $parts['host'] ?? '' ) && '/avatar/' . $hash_of( $has ) === ( $parts['path'] ?? '' ), 'one HTTPS request goes to gravatar.com for the SHA-256 hash of the lower-cased address' );
	$expect( array( 's' => '512', 'd' => '404', 'r' => 'g' ) === $query, 'the request asks for 512 pixels, a 404 when there is no image, and rating g' );
	$whole = wp_json_encode( $sent );
	$expect( false === stripos( $whole, 'example.invalid' ) && false === strpos( $whole, $has->user_login ) && false === strpos( $sent[0]['ua'], '://' ) && 0 === strpos( $sent[0]['ua'], 'WordPress/' ), 'the request carries no email address, login or site address' );
	$expect( 0 === $staging(), 'the downloaded staging file is deleted' );
	$expect( ! metadata_exists( 'user', $has->ID, Image_Store::user_meta_key( Image_Store::USER_META ) ) && (string) $id === (string) get_user_meta( $has->ID, Image_Store::user_meta_key( Image_Store::MIGRATED_USER_META ), true ), 'the avatar is recorded as imported, not as the user\'s own choice' );

	$clear();
	$again = $importer->import_user( $has->ID );
	$expect( is_array( $again ) && 'already_present' === $again['status'] && array() === $requests() && ! $importer->is_candidate( $has->ID ), 'a user who already has the imported avatar is not asked about again' );

	$none   = $make_user( 'zmai360b' );
	$result = $importer->import_user( $none->ID );
	$expect( is_array( $result ) && 'none' === $result['status'] && 1 === count( $requests() ) && array() === $owned( $none->ID ) && 0 === $current( $none->ID ), 'a user without a Gravatar image gets nothing' );

	$clear();
	$removed = $make_user( 'zmai360c' );
	$set_map( $hash_of( $removed ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$store->delete_user_avatar( $removed->ID );
	$result = $importer->import_user( $removed->ID );
	$expect( ! $importer->is_candidate( $removed->ID ) && is_array( $result ) && 'explicit_choice' === $result['status'] && array() === $requests() && array() === $owned( $removed->ID ), 'a user who removed their avatar is left alone and not asked about' );

	$blocked = $make_user( 'zmai360d' );
	$set_map( $hash_of( $blocked ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$store->set_blocked( $blocked->ID, true );
	$result = $importer->import_user( $blocked->ID );
	$expect( ! $importer->is_candidate( $blocked->ID ) && is_array( $result ) && 'blocked' === $result['status'] && array() === $requests() && array() === $owned( $blocked->ID ), 'an account with uploads disabled is left alone and not asked about' );

	$uploaded = $make_user( 'zmai360e' );
	$set_map( $hash_of( $uploaded ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$own    = $store->save_local_file( $png, $uploaded->ID );
	$result = $importer->import_user( $uploaded->ID );
	$expect( is_int( $own ) && ! $importer->is_candidate( $uploaded->ID ) && is_array( $result ) && 'explicit_choice' === $result['status'] && array() === $requests() && $own === $current( $uploaded->ID ), 'a user with an uploaded avatar keeps it and is not asked about' );

	$limited = $make_user( 'zmai360f' );
	$set_map( $hash_of( $limited ), array( 'code' => 429 ) );
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_rate_limited' === $result->get_error_code() && array() === $owned( $limited->ID ), 'a 429 answer is reported as rate limiting' );
	$set_map( $hash_of( $limited ), array( 'code' => 200, 'error' => true ) );
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_unreachable' === $result->get_error_code(), 'a network failure is reported as unreachable' );
	$set_map( $hash_of( $limited ), array( 'code' => 500 ) );
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_unreachable' === $result->get_error_code(), 'a server error is reported as unreachable' );
	$set_map( $hash_of( $limited ), array( 'code' => 200, 'type' => 'image/gif', 'body' => 'GIF89a' ) );
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_unsupported' === $result->get_error_code(), 'an image type the plugin does not store is refused' );
	$set_map( $hash_of( $limited ), array( 'code' => 200, 'type' => 'image/png', 'body' => '<html>not an image</html>' ) );
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && array() === $owned( $limited->ID ) && 0 === $current( $limited->ID ) && 0 === $staging(), 'a body that is not the image it claims to be is refused and leaves nothing behind' );
	$set_map( $hash_of( $limited ), array( 'code' => 200, 'type' => 'image/png', 'body' => '' ) );
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_unsupported' === $result->get_error_code(), 'an empty body is refused' );
	// Redirects are followed only to an HTTPS address at gravatar.com.
	$moved_hash = str_repeat( 'ab', 32 );
	$set_map( $hash_of( $limited ), array( 'code' => 302, 'location' => 'https://evil.example/gravatar/' . $moved_hash ) );
	$clear();
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_unreachable' === $result->get_error_code() && 1 === count( $requests() ) && 0 === $current( $limited->ID ), 'a redirect to another site is not followed' );
	$set_map( $hash_of( $limited ), array( 'code' => 302, 'location' => 'http://secure.gravatar.com/avatar/' . $moved_hash ) );
	$clear();
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_unreachable' === $result->get_error_code() && 1 === count( $requests() ), 'a redirect to a plain HTTP address is not followed' );
	$set_map( $hash_of( $limited ), array( 'code' => 302, 'location' => 'https://gravatar.com.evil.example/avatar/' . $moved_hash ) );
	$clear();
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 1 === count( $requests() ), 'a redirect to a look-alike host is not followed' );
	$set_map( $hash_of( $limited ), array( 'code' => 301, 'location' => '/avatar/' . $hash_of( $limited ) ) );
	$clear();
	$result = $importer->import_user( $limited->ID );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_unreachable' === $result->get_error_code() && 3 === count( $requests() ), 'a redirect loop stops after two redirects' );
	$mover = $make_user( 'zmai360r' );
	$set_map( $hash_of( $mover ), array( 'code' => 302, 'location' => 'https://www.gravatar.com/avatar/' . $moved_hash . '?s=512' ) );
	$set_map( $moved_hash, array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$clear();
	$result = $importer->import_user( $mover->ID );
	$expect( is_array( $result ) && 'imported' === $result['status'] && 2 === count( $requests() ) && $current( $mover->ID ) > 0, 'a redirect inside gravatar.com is followed' );
	$clear();
	$result = $importer->import_user( $limited->ID, 'nc17' );
	$expect( is_wp_error( $result ) && 'zmai_gravatar_invalid' === $result->get_error_code(), 'an unknown rating is refused' );
	$clear();
	$result = $importer->import_user( 999999999 );
	$expect( is_wp_error( $result ) && array() === $requests(), 'an unknown user is refused without a request' );
	$set_map( $hash_of( $limited ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$result = $importer->import_user( $limited->ID, 'pg' );
	$sent   = $requests();
	$expect( is_array( $result ) && 'imported' === $result['status'] && 1 === count( $sent ) && false !== strpos( $sent[0]['url'], 'r=pg' ), 'the chosen rating is sent and a later success stores the avatar' );

	// =========================================================================
	// wp zmai gravatar import.
	// =========================================================================
	$stub_cli = static function ( array $subargs ) use ( $repo_root ) {
		$cmd  = array_merge( array( PHP_BINARY, '/usr/local/bin/wp', '--path=' . ABSPATH, '--require=' . $repo_root . '/tests/candidate-bootstrap.php', '--require=' . $repo_root . '/tests/gravatar-stub.php' ), $subargs );
		$proc = proc_open( $cmd, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, ABSPATH );
		fclose( $pipes[0] );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $proc );
		wp_cache_flush();
		return array( 'code' => $code, 'stdout' => $stdout, 'stderr' => $stderr );
	};
	$role = 'zmai360role';
	add_role( $role, 'ZMAI 360', array( 'read' => true ) );
	$one   = $make_user( 'zmai360g', $role );
	$two   = $make_user( 'zmai360h', $role );
	$three = $make_user( 'zmai360i', $role );
	$set_map( $hash_of( $one ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$set_map( $hash_of( $three ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$trio = $one->ID . ',' . $two->ID . ',' . $three->ID . ',' . $has->ID . ',' . $removed->ID . ',' . $blocked->ID;

	$clear();
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $trio, '--dry-run', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 === $ran['code'] && true === ( $report['dry_run'] ?? null ) && 6 === ( $report['users'] ?? 0 ) && 3 === ( $report['requests'] ?? 0 ) && 3 === ( $report['skipped'] ?? 0 ) && 0 === ( $report['imported'] ?? 1 ) && array() === $requests() && 0 === $current( $one->ID ), 'a dry run counts the users who would be asked about and sends nothing' );

	$ran = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $trio ) );
	$expect( array() === $requests() && 0 === $current( $one->ID ), 'without --yes and without an answer nothing is sent' );

	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $trio, '--limit=1', '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 === $ran['code'] && 1 === ( $report['requests'] ?? 0 ) && 'limit' === ( $report['stopped'] ?? '' ) && 1 === count( $requests() ) && $current( $one->ID ) > 0 && 0 === $current( $three->ID ), '--limit stops after that many requests' );

	$clear();
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--role=' . $role, '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 === $ran['code'] && 3 === ( $report['users'] ?? 0 ) && 2 === ( $report['requests'] ?? 0 ) && 1 === ( $report['imported'] ?? 0 ) && 1 === ( $report['no_gravatar'] ?? 0 ) && 1 === ( $report['skipped'] ?? 0 ) && '' === ( $report['stopped'] ?? 'x' ) && 2 === count( $requests() ), '--role imports for that role only and skips the user who already has an avatar' );
	$expect( $current( $three->ID ) > 0 && 'private' === $status( $current( $three->ID ) ) && 0 === $current( $two->ID ) && array() === $owned( $removed->ID ) && array() === $owned( $blocked->ID ), 'the command stored the found image and touched nobody else' );
	$expect( false === stripos( $ran['stdout'] . $ran['stderr'], 'example.invalid' ), 'the command prints no email address' );

	$fourth = $make_user( 'zmai360j', $role );
	$set_map( $hash_of( $fourth ), array( 'code' => 429 ) );
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $fourth->ID, '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 !== $ran['code'] && 'rate_limited' === ( $report['stopped'] ?? '' ) && false !== strpos( $ran['stderr'], 'limiting requests' ), 'the command stops with an error when Gravatar limits requests' );

	// Review round 1.
	$clear();
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $trio, '--limit=1', '--dry-run', '--format=json' ) );
	$report = json_decode( trim( $ran['stdout'] ), true );
	$expect( 0 === $ran['code'] && is_array( $report ) && true === $report['dry_run'] && 1 === $report['requests'], 'with --format=json the whole output is one JSON document' );
	$fifth = $make_user( 'zmai360k', $role );
	$sixth = $make_user( 'zmai360l', $role );
	$set_map( $hash_of( $sixth ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$pair   = $two->ID . ',' . $fifth->ID . ',' . $sixth->ID;
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $pair, '--limit=1', '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 === $ran['code'] && 'limit' === ( $report['stopped'] ?? '' ) && (int) $two->ID === ( $report['last_user_id'] ?? 0 ) && 1 === ( $report['no_gravatar'] ?? 0 ), 'a run that stops at the limit reports the last user it handled' );
	$clear();
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $pair, '--start-after=' . $two->ID, '--limit=1', '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$sent   = $requests();
	$expect( 0 === $ran['code'] && 1 === count( $sent ) && false !== strpos( $sent[0]['url'], $hash_of( $fifth ) ) && (int) $fifth->ID === ( $report['last_user_id'] ?? 0 ), '--start-after carries on with the next user instead of asking about the same one again' );
	$ran = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $pair, '--limit=1', '--dry-run' ) );
	$expect( false !== strpos( $ran['stdout'], '--start-after=' . $two->ID ), 'the table output names the --start-after value to carry on with' );
	$set_map( $hash_of( $fifth ), array( 'code' => 429 ) );
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $pair, '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 !== $ran['code'] && (int) $two->ID === ( $report['last_user_id'] ?? 0 ) && false !== strpos( $ran['stderr'], '--start-after=' . $two->ID ) && 0 === $current( $sixth->ID ), 'a run stopped by Gravatar restarts with the user it could not look up' );
	$seventh = $make_user( 'zmai360s', $role );
	foreach ( array( $fifth, $sixth, $seventh ) as $down ) {
		$set_map( $hash_of( $down ), array( 'code' => 200, 'error' => true ) );
	}
	$clear();
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $pair . ',' . $seventh->ID, '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 !== $ran['code'] && 'unreachable' === ( $report['stopped'] ?? '' ) && 3 === ( $report['failed'] ?? 0 ) && (int) $two->ID === ( $report['last_user_id'] ?? 0 ) && false !== strpos( $ran['stderr'], '--start-after=' . $two->ID ), 'a run stopped because Gravatar could not be reached restarts with the first user it could not look up' );
	$set_map( $hash_of( $fifth ), array( 'code' => 200, 'error' => true ) );
	$set_map( $hash_of( $sixth ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
	$set_map( $hash_of( $seventh ), array( 'code' => 404 ) );
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $pair . ',' . $seventh->ID, '--start-after=' . $two->ID, '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 === $ran['code'] && 1 === ( $report['failed'] ?? 0 ) && 1 === ( $report['imported'] ?? 0 ) && (int) $seventh->ID === ( $report['last_user_id'] ?? 0 ) && $current( $sixth->ID ) > 0, 'one lookup that fails does not stop the run' );
	// Review round 3: a skipped user between failed lookups does not move the place to carry on from.
	$eighth = $make_user( 'zmai360u', $role );
	foreach ( array( $fifth, $seventh, $eighth ) as $down ) {
		$set_map( $hash_of( $down ), array( 'code' => 200, 'error' => true ) );
	}
	$ran    = $stub_cli( array( 'zmai', 'gravatar', 'import', '--user-ids=' . $pair . ',' . $seventh->ID . ',' . $eighth->ID, '--start-after=' . $two->ID, '--yes', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 !== $ran['code'] && 'unreachable' === ( $report['stopped'] ?? '' ) && 1 === ( $report['skipped'] ?? 0 ) && (int) $two->ID === ( $report['last_user_id'] ?? 0 ), 'a user who is skipped between failed lookups does not move the place to carry on from' );
	$ran = $stub_cli( array( 'zmai', 'gravatar', 'import', '--start-after=abc', '--yes' ) );
	$expect( 0 !== $ran['code'], 'a --start-after that is not a user ID is refused' );

	if ( is_multisite() ) {
		$outsider = $make_user( 'zmai360t' );
		remove_user_from_blog( $outsider->ID, get_current_blog_id() );
		$set_map( $hash_of( $outsider ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
		$clear();
		$result = $importer->import_user( $outsider->ID );
		$expect( false === $importer->is_candidate( $outsider->ID ) && is_array( $result ) && 'gone' === $result['status'] && array() === $requests(), 'a network user who is not a member of this site is not asked about at Gravatar' );
	}

	// A picture from before 3.0 that was never upgraded is an avatar: Gravatar is not asked.
	$legacy      = $make_user( 'zmai360m', $role );
	$legacy_path = $store->get_legacy_user_path( $legacy->ID );
	if ( '' !== $legacy_path && wp_mkdir_p( dirname( $legacy_path ) ) && copy( $png, $legacy_path ) ) {
		$temp_files[] = $legacy_path;
		$set_map( $hash_of( $legacy ), array( 'code' => 200, 'type' => 'image/png', 'file' => $png ) );
		$clear();
		Image_Store::reset_request_cache();
		$result = $importer->import_user( $legacy->ID );
		$expect( false === $importer->is_candidate( $legacy->ID ) && is_array( $result ) && 'already_present' === $result['status'] && array() === $requests() && 0 === $current( $legacy->ID ), 'a user who still has a pre-3.0 picture is not asked about at Gravatar' );
	} else {
		$expect( false, 'a pre-3.0 picture could be put in place for the test' );
	}

	$clear();
	foreach ( array(
		'a rating outside g, pg, r, x' => array( '--rating=nc17', '--yes' ),
		'a limit of zero'              => array( '--limit=0', '--yes' ),
		'an unknown role'              => array( '--role=zmai360-no-such-role', '--yes' ),
		'a malformed ID list'          => array( '--user-ids=1,abc', '--yes' ),
		'both --role and --user-ids'   => array( '--role=' . $role, '--user-ids=' . $one->ID, '--yes' ),
		'an unknown format'            => array( '--format=xml', '--yes' ),
	) as $label => $flags ) {
		$ran = $stub_cli( array_merge( array( 'zmai', 'gravatar', 'import' ), $flags ) );
		$expect( 0 !== $ran['code'] && array() === $requests(), 'the command rejects ' . $label . ' before sending anything' );
	}
	$expect( 0 === $staging(), 'no staging file is left in uploads' );
} finally {
	wp_set_current_user( 1 );
	remove_role( 'zmai360role' );
	foreach ( $created_users as $uid ) {
		$store->set_blocked( $uid, false );
		$store->delete_user_avatar( $uid );
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			wpmu_delete_user( $uid );
		} else {
			wp_delete_user( $uid );
		}
	}
	foreach ( $temp_files as $path ) {
		if ( is_file( $path ) ) {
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
		'checks'   => $zmai_360_checks,
		'failures' => $zmai_360_failures,
	)
) . "\n";
WP_CLI::halt( $zmai_360_failures ? 1 : 0 );
