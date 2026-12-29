<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.6.1.
/**
 * 3.6.1 integration tests: `wp zmai avatar block`, `unblock` and `blocked`.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-361.php
 *
 * @package AuthorOrUserImage
 */

require_once __DIR__ . '/fixture-release.php';

$t = new ZMAI_Release_Fixture( 'zmai361' );
try {
	$maya  = $t->user();
	$other = $t->user();
	$image = $t->png( 'maya.png' );
	$set   = $t->store->save_local_file( $image, $maya->ID );
	$keep  = $t->store->save_local_file( $image, $other->ID );
	if ( ! $t->expect( is_int( $set ) && is_int( $keep ), 'two users have an avatar to start with' ) ) {
		throw new RuntimeException( 'Fixture avatars could not be stored.' );
	}
	$file = get_attached_file( $set, true );

	// wp zmai avatar block.
	$ran = $t->cli( array( 'zmai', 'avatar', 'block', $maya->user_login ) );
	$t->expect( ! $t->blocked( $maya->ID ) && $set === $t->current( $maya->ID ), 'block without --yes and without an answer changes nothing' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'block', $maya->user_login ), "n\n" );
	$t->expect( ! $t->blocked( $maya->ID ) && $set === $t->current( $maya->ID ), 'answering no changes nothing' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'block', $maya->user_login, '--yes' ) );
	clean_post_cache( $set );
	$t->expect( 0 === $ran['code'] && $t->blocked( $maya->ID ) && false !== strpos( $ran['stdout'], 'Avatar uploads disabled for' ), 'block --yes disables uploads for the user' );
	$t->expect( 0 === $t->current( $maya->ID ) && array() === $t->owned( $maya->ID ) && ! is_file( $file ), 'blocking deletes the avatar and its file' );
	$t->expect( ! $t->blocked( $other->ID ) && $keep === $t->current( $other->ID ), 'another user is not touched' );
	$bad = $t->store->save_local_file( $image, $maya->ID );
	$t->expect( is_wp_error( $bad ) && 'zmai_blocked' === $bad->get_error_code(), 'a blocked user cannot be given an avatar' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'block', $maya->user_email, '--yes' ) );
	$t->expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], 'already disabled' ), 'blocking again reports the state and succeeds' );
	// A block that was interrupted after the flag was stored: the avatar is still there.
	$half  = $t->user();
	$stuck = $t->store->save_local_file( $image, $half->ID );
	update_user_meta( $half->ID, \AuthorOrUserImage\Image_Store::user_meta_key( \AuthorOrUserImage\Image_Store::BLOCKED_META ), 1 );
	\AuthorOrUserImage\Image_Store::reset_request_cache();
	$ran = $t->cli( array( 'zmai', 'avatar', 'block', $half->user_login, '--yes' ) );
	clean_post_cache( (int) $stuck );
	$t->expect( is_int( $stuck ) && 0 === $ran['code'] && $t->blocked( $half->ID ) && array() === $t->owned( $half->ID ) && false === strpos( $ran['stdout'], 'already disabled' ), 'blocking again finishes a block that left the avatar behind' );
	// Review round 2: the deletion can also fail after "no avatar" was stored, which leaves only the files.
	$files = $t->user();
	$kept  = $t->store->save_local_file( $image, $files->ID );
	update_user_meta( $files->ID, AuthorOrUserImage\Image_Store::user_meta_key( AuthorOrUserImage\Image_Store::BLOCKED_META ), 1 );
	update_user_meta( $files->ID, AuthorOrUserImage\Image_Store::user_meta_key( AuthorOrUserImage\Image_Store::USER_META ), 0 );
	AuthorOrUserImage\Image_Store::reset_request_cache();
	$ran = $t->cli( array( 'zmai', 'avatar', 'block', $files->user_login, '--yes' ) );
	$t->expect( is_int( $kept ) && 0 === $ran['code'] && $t->blocked( $files->ID ) && array() === $t->owned( $files->ID ) && false === strpos( $ran['stdout'], 'already disabled' ), 'blocking again deletes avatar files that an earlier block left behind' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'block', 'zmai361-nobody', '--yes' ) );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'No user of this site' ), 'block fails for an unknown user' );

	// wp zmai avatar blocked.
	$third = $t->user();
	$ran   = $t->cli( array( 'zmai', 'avatar', 'block', (string) $third->ID, '--yes' ) );
	$t->expect( 0 === $ran['code'] && $t->blocked( $third->ID ), 'block accepts a user ID and a user with no avatar' );
	$ran  = $t->cli( array( 'zmai', 'avatar', 'blocked', '--format=json' ) );
	$rows = $t->json( $ran['stdout'] );
	$ids  = array_map( 'intval', wp_list_pluck( $rows, 'user_id' ) );
	$t->expect( 0 === $ran['code'] && in_array( $maya->ID, $ids, true ) && in_array( $third->ID, $ids, true ) && ! in_array( $other->ID, $ids, true ), 'blocked lists the blocked users only' );
	$t->expect( $rows && array( 'user_id', 'user_login' ) === array_keys( $rows[0] ), 'the list holds IDs and logins but no email address' );
	$sorted = $ids;
	sort( $sorted );
	$t->expect( $sorted === $ids, 'the list is ordered by user ID' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'blocked', '--format=count' ) );
	$t->expect( 0 === $ran['code'] && (string) count( $rows ) === trim( $ran['stdout'] ), 'blocked --format=count matches the list' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'blocked', '--format=ids' ) );
	$t->expect( 0 === $ran['code'] && implode( ' ', $ids ) === trim( $ran['stdout'] ), 'blocked --format=ids prints the user IDs' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'blocked' ) );
	$t->expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], $maya->user_login ) && false === strpos( $ran['stdout'], '@example.invalid' ), 'the table lists the login and no email address' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'blocked', '--format=xml' ) );
	$t->expect( 0 !== $ran['code'], 'blocked rejects an unknown format' );
	$legacy = get_option( 'zm_ai_ban_id', array() );
	$t->expect( is_array( $legacy ) && in_array( $maya->user_login, $legacy, true ), 'the block is mirrored in the legacy block option like a block from wp-admin' );

	// wp zmai avatar unblock.
	$ran = $t->cli( array( 'zmai', 'avatar', 'unblock', $maya->user_login ) );
	$t->expect( 0 === $ran['code'] && ! $t->blocked( $maya->ID ) && false !== strpos( $ran['stdout'], 'allowed again' ), 'unblock allows uploads again' );
	$t->expect( 0 === $t->current( $maya->ID ), 'unblocking does not bring the deleted avatar back' );
	$again = $t->store->save_local_file( $image, $maya->ID );
	$t->expect( is_int( $again ) && $again === $t->current( $maya->ID ), 'the user can have an avatar again' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'unblock', $maya->user_login ) );
	$t->expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], 'not disabled' ) && $again === $t->current( $maya->ID ), 'unblocking again reports the state and keeps the avatar' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'unblock', 'zmai361-nobody' ) );
	$t->expect( 0 !== $ran['code'], 'unblock fails for an unknown user' );
	$ran  = $t->cli( array( 'zmai', 'avatar', 'blocked', '--format=ids' ) );
	$left = array_map( 'intval', preg_split( '/\s+/', trim( $ran['stdout'] ), -1, PREG_SPLIT_NO_EMPTY ) );
	$t->expect( ! in_array( $maya->ID, $left, true ) && in_array( $third->ID, $left, true ), 'the unblocked user leaves the list' );

	if ( is_multisite() ) {
		$outsider = $t->user();
		remove_user_from_blog( $outsider->ID, get_current_blog_id() );
		$ran = $t->cli( array( 'zmai', 'avatar', 'block', $outsider->user_login, '--yes' ) );
		$t->expect( 0 !== $ran['code'] && ! $t->blocked( $outsider->ID ), 'a network user who is not a member of this site is refused' );
	}
} finally {
	$t->cleanup();
}
$t->finish();
