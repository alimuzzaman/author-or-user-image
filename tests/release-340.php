<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.4.0.
/**
 * 3.4.0 integration tests: the data upgrade without an administrator visit (WP-Cron and
 * `wp zmai upgrade`), the Site Health tests and info section, and the Plugins screen link.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-340.php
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

$zmai_340_checks   = 0;
$zmai_340_failures = array();

$expect = static function ( $condition, $label ) use ( &$zmai_340_checks, &$zmai_340_failures ) {
	++$zmai_340_checks;
	if ( ! $condition ) {
		$zmai_340_failures[] = $label;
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
	wp_set_current_user( 1 );
	delete_option( 'zmai_upload_policy' );
	$has_feature = class_exists( Site_Health::class ) && method_exists( $plugin, 'schedule_data_upgrade' );
	$expect( $has_feature, 'the 3.4.0 upgrade scheduler and Site Health class are present' );
	if ( ! $has_feature ) {
		throw new RuntimeException( 'Candidate predates 3.4.0.' );
	}

	$login = 'zmai340-' . wp_generate_uuid4();
	$owner = wp_insert_user(
		array(
			'user_login' => $login,
			'user_email' => $login . '@example.invalid',
			'user_pass'  => 'public-local-test-fixture',
			'role'       => 'subscriber',
		)
	);
	$created_users[] = (int) $owner;
	$path            = $uploads['path'] . '/zmai340-' . wp_generate_uuid4() . '.png';
	$img             = imagecreatetruecolor( 400, 300 );
	imagefill( $img, 0, 0, imagecolorallocate( $img, 200, 80, 40 ) );
	imagepng( $img, $path );
	$temp_files[]   = $path;
	$_FILES['a340'] = array(
		'name'     => 'avatar.png',
		'tmp_name' => $path,
		'size'     => filesize( $path ),
		'error'    => UPLOAD_ERR_OK,
	);
	$attachment     = $store->save_upload( 'a340', $owner, true );
	$expect( is_int( $attachment ) && 'private' === $status( $attachment ), 'fixture avatar is stored and private' );
	if ( ! is_int( $attachment ) ) {
		throw new RuntimeException( 'Fixture upload failed.' );
	}
	$store->make_owned_attachments_private();
	$set_version( ZMAI_VERSION );

	// =========================================================================
	// Counting attachments that are still public.
	// =========================================================================
	$expect( 0 === $store->count_public_owned_attachments(), 'no avatar attachment is counted as public on an upgraded site' );
	$make_public( $attachment );
	$expect( 1 === $store->count_public_owned_attachments(), 'an avatar attachment with the old status is counted' );

	// =========================================================================
	// The upgrade is queued for WP-Cron when the data is behind.
	// =========================================================================
	$reset_schedule();
	$plugin->schedule_data_upgrade();
	$expect( false === wp_next_scheduled( Plugin::UPGRADE_HOOK ), 'nothing is scheduled while the data version is current' );

	$set_version( '3.3.0' );
	$before = time();
	$plugin->schedule_data_upgrade();
	$first  = wp_next_scheduled( Plugin::UPGRADE_HOOK );
	$expect( is_int( $first ) && $first >= $before && $first <= time() + 5, 'data behind the installed version queues an immediate WP-Cron pass' );
	$plugin->schedule_data_upgrade();
	$events = 0;
	foreach ( (array) _get_cron_array() as $hooks ) {
		$events += isset( $hooks[ Plugin::UPGRADE_HOOK ] ) ? count( $hooks[ Plugin::UPGRADE_HOOK ] ) : 0;
	}
	$expect( 1 === $events, 'a second request does not queue a duplicate pass' );
	$expect( false !== has_action( 'init', array( $plugin, 'schedule_data_upgrade' ) ) && false !== has_action( Plugin::UPGRADE_HOOK, array( $plugin, 'run_scheduled_data_upgrade' ) ), 'the scheduler runs on init and the pass is hooked to its WP-Cron event' );

	// =========================================================================
	// The WP-Cron pass upgrades without any signed-in user.
	// =========================================================================
	// One pass is bounded, so a site with many legacy files needs several.
	wp_set_current_user( 0 );
	for ( $pass = 0; $pass < 10 && ZMAI_VERSION !== $data_version(); $pass++ ) {
		do_action( Plugin::UPGRADE_HOOK );
	}
	wp_set_current_user( 1 );
	$expect( 'private' === $status( $attachment ), 'the WP-Cron pass makes an older avatar attachment private with nobody signed in' );
	$expect( ZMAI_VERSION === $data_version(), 'the WP-Cron pass records the installed data version' );
	$expect( false === get_option( Plugin::UPGRADE_ATTEMPTS_OPTION ), 'a finished upgrade leaves no attempt counter behind' );

	// A pass that cannot finish is retried later, and only a bounded number of times.
	$reset_schedule();
	$make_public( $attachment );
	$set_version( '3.3.0' );
	$held_lock = $store->get_lock()->acquire_lock( 'zmai_avatar_lock_migration' );
	$expect( ! is_wp_error( $held_lock ), 'fixture holds the upgrade lock' );
	do_action( Plugin::UPGRADE_HOOK );
	$attempts = get_option( Plugin::UPGRADE_ATTEMPTS_OPTION );
	$expect( '3.3.0' === $data_version() && 'inherit' === $status( $attachment ), 'a pass that cannot take the upgrade lock changes nothing' );
	$expect( is_array( $attempts ) && ZMAI_VERSION === $attempts['version'] && 1 === $attempts['attempts'], 'the unfinished pass is counted for the installed version' );
	$before = time();
	$plugin->schedule_data_upgrade();
	$retry  = wp_next_scheduled( Plugin::UPGRADE_HOOK );
	$expect( is_int( $retry ) && $retry >= $before + Plugin::UPGRADE_RETRY_DELAY, 'the next pass is queued after the retry delay, not immediately' );

	$reset_schedule();
	update_option(
		Plugin::UPGRADE_ATTEMPTS_OPTION,
		array(
			'version'  => ZMAI_VERSION,
			'attempts' => Plugin::UPGRADE_MAX_ATTEMPTS,
		)
	);
	$plugin->schedule_data_upgrade();
	$expect( false === wp_next_scheduled( Plugin::UPGRADE_HOOK ), 'no further pass is queued once the attempt limit is reached' );
	update_option(
		Plugin::UPGRADE_ATTEMPTS_OPTION,
		array(
			'version'  => '0.0.1',
			'attempts' => Plugin::UPGRADE_MAX_ATTEMPTS,
		)
	);
	$plugin->schedule_data_upgrade();
	$expect( false !== wp_next_scheduled( Plugin::UPGRADE_HOOK ), 'attempts counted for an older plugin version do not block a new upgrade' );

	Plugin::deactivate();
	$expect( false === wp_next_scheduled( Plugin::UPGRADE_HOOK ), 'deactivation removes the queued pass' );
	$store->get_lock()->release_lock( $held_lock );
	$held_lock = null;
	$reset_schedule();

	// =========================================================================
	// Site Health.
	// =========================================================================
	$health = new Site_Health( $store, $migration );
	$tests  = apply_filters(
		'site_status_tests',
		array(
			'direct' => array(),
			'async'  => array(),
		)
	);
	$expect( isset( $tests['direct']['zmai_image_support']['test'], $tests['direct']['zmai_data_upgrade']['test'] ) && is_callable( $tests['direct']['zmai_image_support']['test'] ) && is_callable( $tests['direct']['zmai_data_upgrade']['test'] ), 'both Site Health tests are registered as direct tests' );

	$shape = static function ( $result ) {
		return is_array( $result ) && array( 'actions', 'badge', 'description', 'label', 'status', 'test' ) === ( static function ( $keys ) {
			sort( $keys );
			return $keys;
		} )( array_keys( $result ) ) && '' !== $result['label'] && '' !== $result['description'] && in_array( $result['status'], array( 'good', 'recommended', 'critical' ), true );
	};

	$support = $health->test_image_support();
	$formats = $health->supported_formats();
	$expect( $shape( $support ) && array( 'JPEG', 'PNG', 'WebP' ) === array_keys( $formats ), 'the image support test returns a complete Site Health result for JPEG, PNG and WebP' );
	$expect( ( ! in_array( false, $formats, true ) ) === ( 'good' === $support['status'] ), 'the image support test passes exactly when every format is supported' );
	add_filter( 'wp_image_editors', '__return_empty_array', PHP_INT_MAX );
	$none = $health->test_image_support();
	remove_filter( 'wp_image_editors', '__return_empty_array', PHP_INT_MAX );
	$expect( $shape( $none ) && 'critical' === $none['status'] && false !== strpos( $none['description'], 'JPEG, PNG, WebP' ), 'no image editor at all is reported as critical and names the formats' );

	// The attachment is public and the version is behind at this point.
	$stale = $health->test_data_upgrade();
	$expect( $shape( $stale ) && 'recommended' === $stale['status'] && false !== strpos( $stale['description'], '1 avatar attachment still has' ) && false !== strpos( $stale['description'], 'wp zmai upgrade' ), 'a public avatar attachment is reported with its count and the command that fixes it' );
	$store->make_owned_attachments_private();
	$behind = $health->test_data_upgrade();
	$expect( $shape( $behind ) && 'recommended' === $behind['status'] && false === strpos( $behind['description'], 'publicly' ), 'an unfinished upgrade with nothing public is reported as unfinished' );
	update_option( Migration::RELEASE_FAILED_OPTION, 1, false );
	$failed = $health->test_data_upgrade();
	delete_option( Migration::RELEASE_FAILED_OPTION );
	$expect( $shape( $failed ) && 'critical' === $failed['status'] && false !== strpos( $failed['description'], 'wp zmai locks unlock' ), 'an interrupted upgrade lock is reported as critical' );
	$set_version( ZMAI_VERSION );
	$good = $health->test_data_upgrade();
	$expect( $shape( $good ) && 'good' === $good['status'], 'upgraded data with every attachment private passes' );

	$info   = apply_filters( 'debug_information', array() );
	$fields = isset( $info['author-or-user-image']['fields'] ) ? $info['author-or-user-image']['fields'] : array();
	$expect( array( 'version', 'data_version', 'avatar_size', 'formats', 'local_only', 'public_attachments', 'upgrade_lock' ) === array_keys( $fields ), 'the Site Health Info section lists the plugin fields' );
	$expect( ZMAI_VERSION === ( $fields['version']['value'] ?? '' ) && ZMAI_VERSION === ( $fields['data_version']['value'] ?? '' ) && '0' === ( $fields['public_attachments']['value'] ?? '' ), 'the info section reports versions and the public attachment count' );
	$leaks = false;
	foreach ( $fields as $field ) {
		$leaks = $leaks || ! is_string( $field['value'] ) || false !== strpos( $field['value'], '@' ) || false !== strpos( $field['value'], '/' );
	}
	$expect( ! $leaks, 'the info section holds no address, path or other personal data' );

	// =========================================================================
	// Plugins screen link.
	// =========================================================================
	$admin = new Admin( $store );
	$links = $admin->add_plugin_action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
	$expect( array( 'zmai_settings', 'deactivate' ) === array_keys( $links ) && false !== strpos( $links['zmai_settings'], 'users.php?page=author-or-user-image-manage&#038;tab=settings' ), 'administrators get a Settings link first on the Plugins screen' );
	wp_set_current_user( $owner );
	$expect( array( 'deactivate' ) === array_keys( $admin->add_plugin_action_links( array( 'deactivate' => 'x' ) ) ), 'people who cannot manage options get no Settings link' );
	wp_set_current_user( 1 );
	$expect( false !== has_filter( 'plugin_action_links_' . plugin_basename( ZMAI_FILE ), array( $admin, 'add_plugin_action_links' ) ), 'the link is attached to this plugin row only' );

	// =========================================================================
	// wp zmai upgrade.
	// =========================================================================
	$make_public( $attachment );
	$set_version( '3.3.0' );
	$ran    = $run_cli( array( 'zmai', 'upgrade', '--format=json' ) );
	$report = $json_line( $ran['stdout'] );
	$expect( 0 === $ran['code'] && true === ( $report['complete'] ?? null ) && 0 === ( $report['public_attachments'] ?? null ) && ( $report['passes'] ?? 0 ) >= 1 && ZMAI_VERSION === ( $report['data_version'] ?? '' ), 'wp zmai upgrade finishes the upgrade and reports it' );
	$expect( 'private' === $status( $attachment ) && ZMAI_VERSION === $data_version(), 'wp zmai upgrade made the attachment private and recorded the version' );
	$again  = $run_cli( array( 'zmai', 'upgrade', '--format=json' ) );
	$report = $json_line( $again['stdout'] );
	$expect( 0 === $again['code'] && 0 === ( $report['passes'] ?? null ) && is_array( json_decode( trim( $again['stdout'] ), true ) ), 'a second wp zmai upgrade does nothing, and its JSON output is one document' );
	$again = $run_cli( array( 'zmai', 'upgrade' ) );
	$expect( 0 === $again['code'] && false !== strpos( $again['stdout'], 'already up to date' ), 'in table format a second wp zmai upgrade says the data was already up to date' );
	$bad = $run_cli( array( 'zmai', 'upgrade', '--passes=0' ) );
	$expect( 0 !== $bad['code'] && false !== strpos( $bad['stderr'], 'positive integer' ), 'wp zmai upgrade rejects a pass count of zero' );

	$set_version( '3.3.0' );
	$held_lock = $store->get_lock()->acquire_lock( 'zmai_avatar_lock_migration' );
	$stuck     = $run_cli( array( 'zmai', 'upgrade', '--passes=2', '--format=json' ) );
	$report    = $json_line( $stuck['stdout'] );
	$store->get_lock()->release_lock( $held_lock );
	$held_lock = null;
	$expect( 0 !== $stuck['code'] && false === ( $report['complete'] ?? null ) && 2 === ( $report['passes'] ?? null ), 'wp zmai upgrade fails after its pass limit when the lock is held elsewhere' );
	update_option( Migration::RELEASE_FAILED_OPTION, 1, false );
	$refused = $run_cli( array( 'zmai', 'upgrade' ) );
	delete_option( Migration::RELEASE_FAILED_OPTION );
	$expect( 0 !== $refused['code'] && false !== strpos( $refused['stderr'], 'wp zmai locks unlock' ) && '3.3.0' === $data_version(), 'wp zmai upgrade refuses to run over an interrupted upgrade lock' );
} finally {
	wp_set_current_user( 1 );
	if ( $held_lock && ! is_wp_error( $held_lock ) ) {
		$store->get_lock()->release_lock( $held_lock );
	}
	delete_option( Migration::RELEASE_FAILED_OPTION );
	wp_clear_scheduled_hook( Plugin::UPGRADE_HOOK );
	delete_option( Plugin::UPGRADE_ATTEMPTS_OPTION );
	$store->make_owned_attachments_private();
	foreach ( $created_users as $uid ) {
		wp_delete_user( $uid );
	}
	foreach ( $temp_files as $path ) {
		if ( is_file( $path ) ) {
			unlink( $path );
		}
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
		'checks'   => $zmai_340_checks,
		'failures' => $zmai_340_failures,
	)
) . "\n";
WP_CLI::halt( $zmai_340_failures ? 1 : 0 );
