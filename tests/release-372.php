<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.7.2.
/**
 * 3.7.2 integration tests: `wp zmai status` and the Site Health local-only field.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-372.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Image_Store;
use AuthorOrUserImage\Local_Fallback;
use AuthorOrUserImage\Migration;
use AuthorOrUserImage\Site_Health;

require_once __DIR__ . '/fixture-release.php';

$t    = new ZMAI_Release_Fixture( 'zmai372', array( Image_Store::LEGACY_SIZE_OPTION, Local_Fallback::OPTION ) );
$lock = null;
try {
	delete_option( Local_Fallback::OPTION );
	$status = static function () use ( $t ) {
		$ran = $t->cli( array( 'zmai', 'status', '--format=json' ) );
		return array( $ran, $t->json( $ran['stdout'] ) );
	};
	list( $ran, $before ) = $status();
	$keys                 = array( 'plugin_version', 'data_version', 'upgrade_complete', 'users_with_avatar', 'blocked_users', 'site_default', 'role_defaults', 'avatar_size', 'upload_policy', 'upload_roles', 'local_only_mode', 'image_formats', 'public_attachments', 'locks', 'interrupted_lock' );
	$t->expect( 0 === $ran['code'] && $keys === array_keys( $before ), 'status --format=json reports the fifteen fields in order' );
	$t->expect( ZMAI_VERSION === $before['plugin_version'] && ZMAI_VERSION === $before['data_version'] && 'yes' === $before['upgrade_complete'], 'versions match and the upgrade is reported complete' );
	$t->expect( is_int( $before['users_with_avatar'] ) && is_int( $before['blocked_users'] ) && is_int( $before['role_defaults'] ) && is_int( $before['avatar_size'] ) && is_int( $before['public_attachments'] ) && is_int( $before['locks'] ), 'counts are numbers in JSON' );
	$t->expect( $t->store->get_size() === $before['avatar_size'] && 'all' === $before['upload_policy'] && 'off' === $before['local_only_mode'] && 'no' === $before['interrupted_lock'], 'settings are reported as wp zmai settings list reports them' );
	$t->expect( false !== strpos( $before['image_formats'], 'PNG' ), 'the formats this server can process are listed' );
	$t->expect( 0 === $before['locks'], 'the command does not count a lock of its own' );

	// Counts follow the data.
	$a     = $t->user();
	$b     = $t->user();
	$c     = $t->user();
	$image = $t->png( 'a.png' );
	$ida   = $t->store->save_local_file( $image, $a->ID );
	$t->store->save_local_file( $image, $b->ID );
	$t->store->set_blocked( $c->ID, true );
	list( $ran, $now ) = $status();
	$t->expect( $before['users_with_avatar'] + 2 === $now['users_with_avatar'] && $before['blocked_users'] + 1 === $now['blocked_users'], 'two new avatars and one new block are counted' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'list', '--format=count' ) );
	$t->expect( (string) $now['users_with_avatar'] === trim( $ran['stdout'] ), 'users_with_avatar equals wp zmai avatar list --format=count' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'blocked', '--format=count' ) );
	$t->expect( (string) $now['blocked_users'] === trim( $ran['stdout'] ), 'blocked_users equals wp zmai avatar blocked --format=count' );
	$t->store->set_blocked( $b->ID, true );
	list( $ran, $now ) = $status();
	$t->expect( $before['users_with_avatar'] + 1 === $now['users_with_avatar'] && $before['blocked_users'] + 2 === $now['blocked_users'], 'blocking a user with an avatar moves them from one count to the other' );

	// Upgrade state, public attachments, locks.
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'inherit' ), array( 'ID' => $ida ) );
	clean_post_cache( $ida );
	update_option( Image_Store::VERSION_OPTION, '3.3.0', false );
	$lock = $t->store->get_lock()->acquire_lock( 'zmai_avatar_lock_user_' . $a->ID );
	list( $ran, $now ) = $status();
	$t->expect( 0 === $ran['code'] && '3.3.0' === $now['data_version'] && 'no' === $now['upgrade_complete'], 'an unfinished upgrade is reported and the command still succeeds' );
	$t->expect( $before['public_attachments'] + 1 === $now['public_attachments'], 'an avatar attachment that is still public is counted' );
	$t->expect( 1 === $now['locks'], 'a held avatar lock is counted' );
	$t->store->get_lock()->release_lock( $lock );
	$lock = null;
	$t->expect( '3.3.0' === get_option( Image_Store::VERSION_OPTION ) && 'inherit' === $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d', $wpdb->posts, $ida ) ), 'status only reads: it does not run the upgrade' );
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'private' ), array( 'ID' => $ida ) );
	clean_post_cache( $ida );
	update_option( Image_Store::VERSION_OPTION, ZMAI_VERSION, false );

	// Settings show through.
	$t->cli( array( 'zmai', 'settings', 'set', 'local_only_mode', 'initials' ) );
	$t->cli( array( 'zmai', 'settings', 'set', 'avatar_size', '180' ) );
	list( $ran, $now ) = $status();
	$t->expect( 'initials' === $now['local_only_mode'] && 180 === $now['avatar_size'], 'changed settings show in the status' );

	// Table output and formats.
	$ran = $t->cli( array( 'zmai', 'status' ) );
	$t->expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], 'plugin_version' ) && false !== strpos( $ran['stdout'], 'users_with_avatar' ) && false !== strpos( $ran['stdout'], ZMAI_VERSION ), 'the table lists names and values' );
	$t->expect( false === strpos( $ran['stdout'], '@example.invalid' ) && false === strpos( $ran['stdout'], $a->user_login ), 'the status holds no login and no email address' );
	$ran = $t->cli( array( 'zmai', 'status', '--format=csv' ) );
	$t->expect( 0 !== $ran['code'], 'status rejects a format other than table and json' );

	// Site Health: the local-only field.
	$health = new Site_Health( $t->store, new Migration( $t->store ) );
	$field  = static function () use ( $health, $t ) {
		$t->store->clear_option_cache( Local_Fallback::OPTION );
		$info = $health->add_debug_information( array() );
		return $info['author-or-user-image']['fields']['local_only']['value'];
	};
	$t->expect( 'Yes' === $field(), 'Site Health reports local-only mode as on when it is on' );
	$t->cli( array( 'zmai', 'settings', 'set', 'local_only_mode', 'off' ) );
	$t->expect( 'off' === get_option( Local_Fallback::OPTION ) && 'No' === $field(), 'Site Health reports local-only mode as off after it was saved as off' );
	delete_option( Local_Fallback::OPTION );
	$t->expect( 'No' === $field(), 'Site Health reports local-only mode as off when it was never saved' );
} finally {
	if ( $lock && ! is_wp_error( $lock ) ) {
		$t->store->get_lock()->release_lock( $lock );
	}
	$t->cleanup();
}
$t->finish();
