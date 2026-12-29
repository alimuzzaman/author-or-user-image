<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.6.2.
/**
 * 3.6.2 integration tests: avatar bulk actions on the site Users list.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-362.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Admin;

require_once __DIR__ . '/fixture-release.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$t = new ZMAI_Release_Fixture( 'zmai362' );
$die = static function () {
	return static function ( $message ) {
		throw new RuntimeException( 'wp_die: ' . ( is_scalar( $message ) ? $message : 'error' ) );
	};
};
add_filter( 'wp_die_handler', $die );
$redirect = static function ( $location ) {
	throw new RuntimeException( 'redirect: ' . $location );
};
add_filter( 'wp_redirect', $redirect, 1 );
$saved_get     = $_GET;
$saved_request = $_REQUEST;
try {
	$admin_user = $t->user( 'administrator' );
	$editor     = $t->user( 'editor' );
	$a          = $t->user();
	$b          = $t->user();
	$c          = $t->user();
	$image      = $t->png( 'a.png' );
	$ida        = $t->store->save_local_file( $image, $a->ID );
	$idb        = $t->store->save_local_file( $image, $b->ID );
	$idc        = $t->store->save_local_file( $image, $c->ID );
	if ( ! $t->expect( is_int( $ida ) && is_int( $idb ) && is_int( $idc ), 'three users have an avatar to start with' ) ) {
		throw new RuntimeException( 'Fixture avatars could not be stored.' );
	}
	$admin = new Admin( $t->store );
	$back  = admin_url( 'users.php?paged=2' );
	// Returns the address the browser is sent to, the wp_die exception, or null when the request is left to WordPress.
	$run   = static function ( $action, array $ids, $nonce = null, array $extra = array() ) use ( $admin, $back ) {
		$_REQUEST = array_merge(
			array(
				'action'           => $action,
				'users'            => array_map( 'strval', $ids ),
				'_wpnonce'         => null === $nonce ? wp_create_nonce( 'bulk-users' ) : $nonce,
				'_wp_http_referer' => $back,
			),
			$extra
		);
		try {
			$admin->run_users_bulk_action();
			return null;
		} catch ( RuntimeException $e ) {
			return 0 === strpos( $e->getMessage(), 'redirect: ' ) ? substr( $e->getMessage(), 10 ) : $e;
		}
	};
	$args = static function ( $url ) {
		$query = array();
		wp_parse_str( (string) wp_parse_url( is_string( $url ) ? $url : '', PHP_URL_QUERY ), $query );
		return $query;
	};

	// The menu. On a network the main checks run as a network administrator.
	wp_set_current_user( $admin_user->ID );
	if ( is_multisite() ) {
		grant_super_admin( $admin_user->ID );
	}
	$menu = $admin->add_users_bulk_actions( array( 'delete' => 'Delete' ) );
	$t->expect( array( 'delete', 'zmai_remove_avatar', 'zmai_block_avatar', 'zmai_unblock_avatar' ) === array_keys( $menu ), 'an administrator gets three avatar bulk actions after the core ones' );
	$t->expect( has_filter( 'bulk_actions-users', array( $admin, 'add_users_bulk_actions' ) ) && has_action( 'load-users.php', array( $admin, 'run_users_bulk_action' ) ) && false === has_filter( 'handle_bulk_actions-users', array( $admin, 'run_users_bulk_action' ) ), 'the actions are registered for the site Users list and run while the request still carries its nonce' );
	$t->expect( false === has_filter( 'bulk_actions-users-network', array( $admin, 'add_users_bulk_actions' ) ), 'nothing is registered for the network Users list' );
	wp_set_current_user( $editor->ID );
	$t->expect( array( 'delete' => 'Delete' ) === $admin->add_users_bulk_actions( array( 'delete' => 'Delete' ) ), 'a user who cannot manage options gets no avatar bulk actions' );

	// Refusals.
	$out = $run( 'zmai_remove_avatar', array( $a->ID ) );
	$t->expect( $out instanceof RuntimeException && $ida === $t->current( $a->ID ), 'a user who cannot manage options is stopped and nothing is removed' );
	wp_set_current_user( $admin_user->ID );
	$out = $run( 'zmai_remove_avatar', array( $a->ID ), 'not-a-nonce' );
	$t->expect( $out instanceof RuntimeException && $ida === $t->current( $a->ID ), 'a request without the Users list nonce is stopped and nothing is removed' );
	$out = $run( 'delete', array( $a->ID ) );
	$t->expect( null === $out && $ida === $t->current( $a->ID ), 'a bulk action of another plugin or of core is left to WordPress' );
	$out = $run( 'zmai_remove_avatar', array( $a->ID ), null, array( 'filter_action' => 'Filter' ) );
	$t->expect( null === $out && $ida === $t->current( $a->ID ), 'pressing Filter with an avatar action still selected runs nothing' );
	$out = $run( 'zmai_remove_avatar', array( $a->ID ), '' );
	$t->expect( $out instanceof RuntimeException && $ida === $t->current( $a->ID ), 'a request whose nonce was stripped is stopped' );
	$out = $run( 'zmai_remove_avatar', array( $a->ID ), 'not-a-nonce-either' );
	$t->expect( $out instanceof RuntimeException, 'the nonce is checked on every call' );

	// Remove.
	$file = get_attached_file( $ida, true );
	$out  = $run( 'zmai_remove_avatar', array( $a->ID, $b->ID, $a->ID, 0, 999999999 ) );
	$q    = $args( $out );
	clean_post_cache( $ida );
	$t->expect( 0 === $t->current( $a->ID ) && 0 === $t->current( $b->ID ) && array() === $t->owned( $a->ID ) && ! is_file( $file ), 'Remove local avatar deletes the avatars and files of the selected users' );
	$t->expect( $idc === $t->current( $c->ID ), 'a user who was not selected keeps their avatar' );
	$t->expect( 'zmai_remove_avatar' === ( $q['zmai_bulk'] ?? '' ) && '2' === ( $q['zmai_count'] ?? '' ) && '1' === ( $q['zmai_skipped'] ?? '' ) && '0' === ( $q['zmai_failed'] ?? '' ) && '2' === ( $q['paged'] ?? '' ), 'the redirect reports two users, counts a duplicate once, reports the unknown ID as skipped, and keeps the list page' );
	$q = $args( $run( 'zmai_remove_avatar', array( $a->ID, $b->ID ) ) );
	$t->expect( '0' === ( $q['zmai_count'] ?? '' ) && '2' === ( $q['zmai_skipped'] ?? '' ), 'users with no avatar are reported as skipped, not as removed' );
	$t->expect( ! $t->blocked( $a->ID ), 'removing does not block the user' );

	// Block and allow.
	$out = $run( 'zmai_block_avatar', array( $c->ID ) );
	$q   = $args( $out );
	$t->expect( $t->blocked( $c->ID ) && 0 === $t->current( $c->ID ) && '1' === ( $q['zmai_count'] ?? '' ), 'Block avatar uploads blocks the user and deletes their avatar' );
	$out = $run( 'zmai_unblock_avatar', array( $c->ID, $a->ID ) );
	$q   = $args( $out );
	$t->expect( ! $t->blocked( $c->ID ) && 'zmai_unblock_avatar' === ( $q['zmai_bulk'] ?? '' ) && '1' === ( $q['zmai_count'] ?? '' ) && '1' === ( $q['zmai_skipped'] ?? '' ), 'Allow avatar uploads unblocks the blocked user and skips the one who was not blocked' );
	$back  = admin_url( 'users.php?paged=2&zmai_bulk=zmai_remove_avatar&zmai_count=9&zmai_skipped=9' );
	$again = $run( 'zmai_block_avatar', array( $c->ID ) );
	$q     = $args( $again );
	$t->expect( 1 === substr_count( (string) $again, 'zmai_bulk=' ) && '1' === ( $q['zmai_count'] ?? '' ) && '0' === ( $q['zmai_skipped'] ?? '' ), 'an earlier result is replaced in the address, not added twice' );
	$q = $args( $run( 'zmai_block_avatar', array( $c->ID ) ) );
	$t->expect( '0' === ( $q['zmai_count'] ?? '' ) && '1' === ( $q['zmai_skipped'] ?? '' ), 'blocking a user who is already blocked is reported as skipped' );
	$run( 'zmai_unblock_avatar', array( $c->ID ) );

	// A busy user is counted as failed.
	$again = $t->store->save_local_file( $image, $a->ID );
	$t->store->save_local_file( $image, $b->ID );
	$lock  = $t->store->get_lock()->acquire_lock( 'zmai_avatar_lock_user_' . $a->ID );
	$out   = $run( 'zmai_remove_avatar', array( $a->ID, $b->ID ) );
	$t->store->get_lock()->release_lock( $lock );
	$q = $args( $out );
	$t->expect( is_int( $again ) && $again === $t->current( $a->ID ) && '1' === ( $q['zmai_failed'] ?? '' ) && '1' === ( $q['zmai_count'] ?? '' ), 'a user whose avatar data is locked is reported as failed and the rest still run' );

	// Review round 2: the lower "Change" button of the role control never runs an avatar action.
	$keep = $t->user();
	$kid  = $t->store->save_local_file( $image, $keep->ID );
	$out  = $run( 'zmai_block_avatar', array( $keep->ID ), null, array( 'changeit2' => 'Change', 'new_role2' => 'editor' ) );
	$t->expect( null === $out && is_int( $kid ) && $kid === $t->current( $keep->ID ) && ! $t->blocked( $keep->ID ), 'a role change sent with the lower Change button does not run the avatar action chosen in the list' );

	// Review round 2: files left by a removal that failed part-way are deleted by trying again.
	$stuck = $t->user();
	$kept  = $t->store->save_local_file( $image, $stuck->ID );
	update_user_meta( $stuck->ID, AuthorOrUserImage\Image_Store::user_meta_key( AuthorOrUserImage\Image_Store::USER_META ), 0 );
	AuthorOrUserImage\Image_Store::reset_request_cache();
	$q = $args( $run( 'zmai_remove_avatar', array( $stuck->ID ) ) );
	$t->expect( is_int( $kept ) && '1' === ( $q['zmai_count'] ?? '' ) && '0' === ( $q['zmai_skipped'] ?? '' ) && array() === $t->owned( $stuck->ID ), 'Remove avatar deletes files that an earlier removal left behind' );
	$kept = $t->store->save_local_file( $image, $stuck->ID );
	update_user_meta( $stuck->ID, AuthorOrUserImage\Image_Store::user_meta_key( AuthorOrUserImage\Image_Store::BLOCKED_META ), 1 );
	update_user_meta( $stuck->ID, AuthorOrUserImage\Image_Store::user_meta_key( AuthorOrUserImage\Image_Store::USER_META ), 0 );
	AuthorOrUserImage\Image_Store::reset_request_cache();
	$q = $args( $run( 'zmai_block_avatar', array( $stuck->ID ) ) );
	$t->expect( is_int( $kept ) && '1' === ( $q['zmai_count'] ?? '' ) && array() === $t->owned( $stuck->ID ) && $t->blocked( $stuck->ID ), 'blocking again deletes files that an earlier block left behind' );

	// The notice.
	$notice = static function ( array $get, $screen = 'users' ) use ( $admin ) {
		$_GET = $get;
		set_current_screen( $screen );
		ob_start();
		$admin->users_bulk_notice();
		return (string) ob_get_clean();
	};
	$html = $notice( array( 'zmai_bulk' => 'zmai_remove_avatar', 'zmai_count' => '2', 'zmai_failed' => '0' ) );
	$t->expect( false !== strpos( $html, 'notice-success' ) && false !== strpos( $html, 'Local avatars removed for 2 users.' ) && false === strpos( $html, 'notice-error' ), 'the Users list shows how many avatars were removed' );
	$html = $notice( array( 'zmai_bulk' => 'zmai_block_avatar', 'zmai_count' => '1', 'zmai_failed' => '0' ) );
	$t->expect( false !== strpos( $html, 'Avatar uploads blocked for 1 user. A local avatar they had was removed.' ), 'the notice uses the singular for one user and says the avatar was removed' );
	$html = $notice( array( 'zmai_bulk' => 'zmai_remove_avatar', 'zmai_count' => '0', 'zmai_skipped' => '2', 'zmai_failed' => '0' ) );
	$t->expect( false === strpos( $html, 'notice-success' ) && false !== strpos( $html, 'notice-warning' ) && false !== strpos( $html, 'Nothing was changed for 2 users' ), 'skipped users are reported and no success is claimed for them' );
	$html = $notice( array( 'zmai_bulk' => 'zmai_unblock_avatar', 'zmai_count' => '0', 'zmai_failed' => '3' ) );
	$t->expect( false !== strpos( $html, 'notice-error' ) && false !== strpos( $html, 'did not complete for 3 users' ) && false === strpos( $html, 'notice-success' ), 'failures are shown as an error and no success is claimed when nothing changed' );
	$html = $notice( array( 'zmai_bulk' => '<script>alert(1)</script>', 'zmai_count' => '2' ) );
	$t->expect( '' === $html, 'an unknown action value shows nothing' );
	$html = $notice( array( 'zmai_bulk' => 'zmai_remove_avatar', 'zmai_count' => '2<b>', 'zmai_failed' => array( 'x' ) ) );
	$t->expect( false === strpos( $html, '<b>' ) && false !== strpos( $html, 'for 2 users' ), 'the counts are reduced to numbers' );
	$html = $notice( array( 'zmai_bulk' => 'zmai_remove_avatar', 'zmai_count' => '2' ), 'dashboard' );
	$t->expect( '' === $html, 'no notice outside the Users list' );
	wp_set_current_user( $editor->ID );
	$html = $notice( array( 'zmai_bulk' => 'zmai_remove_avatar', 'zmai_count' => '2' ) );
	$t->expect( '' === $html, 'no notice for a user who cannot manage options' );
	$t->expect( in_array( 'zmai_bulk', $admin->removable_bulk_args( array( 'x' ) ), true ) && in_array( 'x', $admin->removable_bulk_args( array( 'x' ) ), true ), 'the result arguments are removable from the address' );

	if ( is_multisite() ) {
		revoke_super_admin( $admin_user->ID );
		// A site administrator cannot edit other users on a network, so is offered nothing.
		wp_set_current_user( $admin_user->ID );
		$t->expect( array( 'delete' => 'Delete' ) === $admin->add_users_bulk_actions( array( 'delete' => 'Delete' ) ), 'on a network a site administrator who cannot manage network users gets no avatar bulk actions' );
		$t->store->save_local_file( $image, $b->ID );
		$had = $t->current( $b->ID );
		$out = $run( 'zmai_remove_avatar', array( $b->ID ) );
		$t->expect( $out instanceof RuntimeException && $had > 0 && $had === $t->current( $b->ID ), 'and a request from that administrator is stopped' );
		grant_super_admin( $admin_user->ID );
		$t->expect( 4 === count( $admin->add_users_bulk_actions( array( 'delete' => 'Delete' ) ) ), 'a network administrator gets them' );
		$outsider = $t->user();
		$t->store->save_local_file( $image, $outsider->ID );
		$had = $t->current( $outsider->ID );
		remove_user_from_blog( $outsider->ID, get_current_blog_id() );
		$q = $args( $run( 'zmai_block_avatar', array( $outsider->ID ) ) );
		$t->expect( '0' === ( $q['zmai_count'] ?? '' ) && '1' === ( $q['zmai_skipped'] ?? '' ) && ! $t->blocked( $outsider->ID ), 'a network user who is not a member of this site is skipped' );
		revoke_super_admin( $admin_user->ID );
	}
} finally {
	$_GET     = $saved_get;
	$_REQUEST = $saved_request;
	remove_filter( 'wp_die_handler', $die );
	remove_filter( 'wp_redirect', $redirect, 1 );
	$t->cleanup();
}
$t->finish();
