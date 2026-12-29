<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.7.5.
/**
 * 3.7.5 integration tests: `wp zmai avatar verify`.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-375.php
 *
 * @package AuthorOrUserImage
 */

require_once __DIR__ . '/fixture-release.php';

$t = new ZMAI_Release_Fixture( 'zmai375' );
try {
	$a    = $t->user();
	$b    = $t->user();
	$c    = $t->user();
	$fine = $t->user();
	$none = $t->user();
	$ids  = array();
	foreach ( array( 'a' => $a, 'b' => $b, 'c' => $c, 'fine' => $fine ) as $key => $user ) {
		$ids[ $key ] = $t->store->save_local_file( $t->png( $key . '.png', 400, 300, 60 ), $user->ID );
	}
	if ( ! $t->expect( 4 === count( array_filter( $ids, 'is_int' ) ), 'four users have an avatar to start with' ) ) {
		throw new RuntimeException( 'Fixture avatars could not be stored.' );
	}
	$run = static function ( array $flags = array() ) use ( $t ) {
		$ran           = $t->cli( array_merge( array( 'zmai', 'avatar', 'verify', '--format=json' ), $flags ) );
		$ran['report'] = $t->json( $ran['stdout'] );
		$ran['states'] = array();
		foreach ( (array) ( $ran['report']['avatars'] ?? array() ) as $row ) {
			if ( 'user' === $row['owner'] ) {
				$ran['states'][ $row['user_id'] ] = $row['state'];
			}
		}
		return $ran;
	};
	$mine = static function ( array $states ) use ( $t ) {
		return array_intersect_key( $states, array_flip( $t->users ) );
	};
	$square = static function ( $id ) {
		$meta = wp_get_attachment_metadata( $id, true );
		return dirname( get_attached_file( $id, true ) ) . '/' . $meta['sizes']['zmai-avatar']['file'];
	};

	// A healthy site.
	$base = $run();
	$t->expect( array() === $mine( $base['states'] ) && isset( $base['report']['checked'], $base['report']['problems'], $base['report']['fixed'], $base['report']['busy'] ), 'healthy avatars are not listed, and the report has the four counts' );
	$known = (int) $base['report']['problems'];
	$t->expect( ( 0 === $known ) === ( 0 === $base['code'] ), 'the exit code is zero only when no avatar has a problem' );
	$ran = $run( array( '--all' ) );
	$t->expect( array( $a->ID => 'ok', $b->ID => 'ok', $c->ID => 'ok', $fine->ID => 'ok' ) === $mine( $ran['states'] ), '--all lists the healthy avatars as ok and leaves out a user without one' );
	$row = current( array_filter( $ran['report']['avatars'], static function ( $row ) use ( $a ) { return $a->ID === $row['user_id']; } ) );
	$t->expect( array( 'owner', 'user_id', 'user_login', 'attachment_id', 'state' ) === array_keys( (array) $row ) && $a->user_login === $row['user_login'] && $ids['a'] === $row['attachment_id'], 'a row names the owner, the user, the attachment and the state' );
	$t->expect( $ran['report']['checked'] >= 4 && $ran['report']['checked'] === count( $ran['report']['avatars'] ), '--all lists every avatar that was checked' );

	// Break three avatars in three ways.
	$square_a = $square( $ids['a'] );
	$file_b   = get_attached_file( $ids['b'], true );
	$file_c   = get_attached_file( $ids['c'], true );
	$keep_b   = $t->dir . '/keep-b';
	$keep_c   = $t->dir . '/keep-c';
	copy( $file_b, $keep_b );
	copy( $file_c, $keep_c );
	$t->expect( is_file( $square_a ) && unlink( $square_a ) && unlink( $file_b ) && false !== file_put_contents( $file_c, 'not an image' ), 'fixture: one square copy removed, one original removed, one original overwritten' );
	$meta_a = wp_get_attachment_metadata( $ids['a'], true );
	$ran    = $run();
	$t->expect( array( $a->ID => 'needs_rebuild', $b->ID => 'missing_file', $c->ID => 'damaged' ) === $mine( $ran['states'] ), 'a missing square copy, a missing image and an unreadable image are each reported' );
	$t->expect( 0 !== $ran['code'] && $known + 3 === $ran['report']['problems'] && false !== strpos( $ran['stderr'], '--fix' ), 'problems give a non-zero exit code and point to --fix' );
	$t->expect( ! is_file( $square_a ) && $meta_a === wp_get_attachment_metadata( $ids['a'], true ) && 'not an image' === file_get_contents( $file_c ), 'without --fix nothing is changed' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'verify', '--format=count' ) );
	$t->expect( (string) ( $known + 3 ) === trim( $ran['stdout'] ) && 0 !== $ran['code'], '--format=count prints the number of avatars with a problem' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'verify' ) );
	$t->expect( false !== strpos( $ran['stdout'], 'needs_rebuild' ) && false !== strpos( $ran['stdout'], $b->user_login ) && false === strpos( $ran['stdout'], $fine->user_login ), 'the table lists the avatars with a problem only' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'verify', '--format=csv' ) );
	$t->expect( 0 === strpos( $ran['stdout'], 'owner,user_id,user_login,attachment_id,state' ) && false !== strpos( $ran['stdout'], 'user,' . $c->ID . ',' . $c->user_login . ',' . $ids['c'] . ',damaged' ), 'the CSV format has a header and one line per avatar' );

	// Repair.
	$ran = $run( array( '--fix' ) );
	$t->expect( array( $a->ID => 'fixed', $b->ID => 'missing_file', $c->ID => 'damaged' ) === $mine( $ran['states'] ) && 1 <= $ran['report']['fixed'], '--fix rebuilds the square copies and reports what it cannot repair' );
	$t->expect( 0 !== $ran['code'] && $known + 2 >= $ran['report']['problems'] && false === strpos( $ran['stderr'], 'Run again with --fix' ), 'what is left still gives a non-zero exit code' );
	// Review round 1: the --fix hint only appears when --fix could repair something.
	$ran   = $run();
	$needs = array_filter(
		(array) $ran['report']['avatars'],
		static function ( $row ) {
			return 'needs_rebuild' === $row['state'];
		}
	);
	$t->expect( 0 !== $ran['code'] && ( array() !== $needs || false === strpos( $ran['stderr'], '--fix' ) ), 'with nothing left to rebuild the message does not suggest --fix' );
	$t->expect( is_array( json_decode( trim( $ran['stdout'] ), true ) ), 'with --format=json the whole output is one JSON document' );
	\AuthorOrUserImage\Image_Store::reset_request_cache();
	wp_cache_flush();
	$t->expect( is_file( $square( $ids['a'] ) ) && $ids['a'] === $t->current( $a->ID ) && false !== strpos( (string) $t->store->get_url( $a->ID, 96, false ), 'http' ), 'the rebuilt avatar has its square copy again and still shows' );
	$t->expect( ! is_file( $file_b ) && 'not an image' === file_get_contents( $file_c ) && $ids['b'] === $t->current( $b->ID ) && $ids['c'] === $t->current( $c->ID ), '--fix does not remove or replace an avatar it cannot repair' );
	copy( $keep_b, $file_b );
	copy( $keep_c, $file_c );
	$ran = $run( array( '--all' ) );
	$t->expect( array( $a->ID => 'ok', $b->ID => 'ok', $c->ID => 'ok', $fine->ID => 'ok' ) === $mine( $ran['states'] ), 'once the images are back every avatar is ok again' );

	// A changed avatar size.
	$size = $t->store->get_size();
	$t->store->update_size( 150 === $size ? 140 : 150 );
	$ran = $run();
	$t->expect( 'needs_rebuild' === ( $ran['states'][ $fine->ID ] ?? '' ), 'after the avatar size changes the square copies need a rebuild' );
	$t->store->update_size( $size );
	$ran = $run();
	$t->expect( array() === $mine( $ran['states'] ), 'with the size back nothing needs a rebuild' );

	// An avatar that points to a media item that is gone.
	$key = \AuthorOrUserImage\Image_Store::user_meta_key( \AuthorOrUserImage\Image_Store::USER_META );
	update_user_meta( $a->ID, $key, 999999991 );
	$ran = $run();
	$t->expect( 0 !== $ran['code'] && 'missing_attachment' === ( $ran['states'][ $a->ID ] ?? '' ), 'an avatar whose media item no longer exists is reported as missing_attachment' );
	update_user_meta( $a->ID, $key, $ids['a'] );
	// Review round 2: a media item that is no longer marked as this user's avatar is a problem, not silence.
	$marker = get_post_meta( $ids['a'], \AuthorOrUserImage\Image_Store::ATTACHMENT_OWNER_META, true );
	delete_post_meta( $ids['a'], \AuthorOrUserImage\Image_Store::ATTACHMENT_OWNER_META );
	$ran = $run();
	$t->expect( 0 !== $ran['code'] && 'not_avatar' === ( $ran['states'][ $a->ID ] ?? '' ), 'an avatar whose media item lost its owner mark is reported as not_avatar' );
	$ran = $run( array( '--fix' ) );
	$t->expect( 0 !== $ran['code'] && 0 === ( $ran['report']['fixed'] ?? 1 ) && '' === get_post_meta( $ids['a'], \AuthorOrUserImage\Image_Store::ATTACHMENT_OWNER_META, true ), '--fix does not adopt a media item that is not marked as the avatar' );
	update_post_meta( $ids['a'], \AuthorOrUserImage\Image_Store::ATTACHMENT_OWNER_META, $marker );
	$big_file = get_attached_file( $ids['a'], true );
	$big_keep = (string) file_get_contents( $big_file );
	file_put_contents( $big_file, str_repeat( 'x', \AuthorOrUserImage\Image_Processor::MAX_FILE_SIZE + 1024 ) );
	clearstatcache();
	$ran = $run();
	$t->expect( 0 !== $ran['code'] && 'damaged' === ( $ran['states'][ $a->ID ] ?? '' ) && 0 === ( $ran['report']['unchecked'] ?? 1 ), 'a stored file above the plugin limit is damaged, not unchecked' );
	file_put_contents( $big_file, $big_keep );
	clearstatcache();
	// Review round 3: an existing media item that is not an image, and a blocked user who still has an avatar.
	$doc_id = wp_insert_attachment( array( 'post_title' => 'zmai375 doc', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit' ) );
	update_user_meta( $a->ID, $key, $doc_id );
	$ran = $run();
	$t->expect( $doc_id > 0 && 0 !== $ran['code'] && 'not_avatar' === ( $ran['states'][ $a->ID ] ?? '' ), 'an avatar that points to an existing media item which is not an image is reported as not_avatar' );
	update_user_meta( $a->ID, $key, $ids['a'] );
	wp_delete_attachment( $doc_id, true );
	$block_key = \AuthorOrUserImage\Image_Store::user_meta_key( \AuthorOrUserImage\Image_Store::BLOCKED_META );
	update_user_meta( $a->ID, $block_key, 1 );
	\AuthorOrUserImage\Image_Store::reset_request_cache();
	$ran = $run();
	$t->expect( 0 !== $ran['code'] && 'blocked_leftover' === ( $ran['states'][ $a->ID ] ?? '' ), 'a blocked user who still has an avatar is reported as blocked_leftover, not as ok' );
	delete_user_meta( $a->ID, $block_key );
	\AuthorOrUserImage\Image_Store::reset_request_cache();
	$other = $t->user();
	update_post_meta( $ids['a'], \AuthorOrUserImage\Image_Store::ATTACHMENT_OWNER_META, $t->store->owner_name( $other->ID ) );
	$ran = $run();
	$t->expect( 0 !== $ran['code'] && 'not_avatar' === ( $ran['states'][ $a->ID ] ?? '' ), 'an avatar whose media item is marked for another user is reported as not_avatar' );
	update_post_meta( $ids['a'], \AuthorOrUserImage\Image_Store::ATTACHMENT_OWNER_META, $marker );
	\AuthorOrUserImage\Image_Store::reset_request_cache();
	$roles_before = get_option( \AuthorOrUserImage\Image_Store::ROLE_DEFAULTS_OPTION, null );
	update_option( \AuthorOrUserImage\Image_Store::ROLE_DEFAULTS_OPTION, array_merge( is_array( $roles_before ) ? $roles_before : array(), array( 'editor' => 999999992 ) ), false );
	$ran  = $run();
	$lost = array_filter(
		(array) $ran['report']['avatars'],
		static function ( $row ) {
			return 'role:editor' === $row['owner'] && 'missing_attachment' === $row['state'] && 999999992 === $row['attachment_id'];
		}
	);
	if ( null === $roles_before ) {
		delete_option( \AuthorOrUserImage\Image_Store::ROLE_DEFAULTS_OPTION );
	} else {
		update_option( \AuthorOrUserImage\Image_Store::ROLE_DEFAULTS_OPTION, $roles_before, false );
	}
	$t->expect( 1 === count( $lost ) && 0 !== $ran['code'], 'a role default whose media item no longer exists is reported too' );

	// An avatar that is being changed cannot be checked; that is not a clean result.
	$clean = $run();
	$lock  = $t->store->get_lock()->acquire_lock( 'zmai_avatar_lock_user_' . $a->ID );
	$ran   = $run();
	$count = $t->cli( array( 'zmai', 'avatar', 'verify', '--format=count' ) );
	$t->store->get_lock()->release_lock( $lock );
	$t->expect( 'busy' === ( $ran['states'][ $a->ID ] ?? '' ) && 1 === ( $ran['report']['busy'] ?? 0 ) && false !== strpos( $ran['stderr'], 'could not be checked' ), 'an avatar that is being changed is reported as busy' );
	$t->expect( 0 === $clean['report']['problems'] ? 2 === $ran['code'] && 2 === $count['code'] && '0' === trim( $count['stdout'] ) && false !== strpos( $count['stderr'], 'could not be checked' ) : 0 !== $count['code'], 'a run with busy avatars does not end with exit code 0, also with --format=count' );

	// Blocked users and refusals.
	$t->store->set_blocked( $fine->ID, true );
	$ran = $run( array( '--all' ) );
	$t->expect( ! isset( $ran['states'][ $fine->ID ] ), 'a user with uploads disabled has no avatar to check' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'verify', '--format=yaml' ) );
	$t->expect( 0 !== $ran['code'] && '' === trim( $ran['stdout'] ), 'an unknown format is refused' );
	$ran = $t->cli( array( 'help', 'zmai', 'avatar', 'verify' ) );
	$t->expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], '--fix' ) && false !== strpos( $ran['stdout'], 'needs_rebuild' ), 'the command has help text that explains --fix and the states' );
} finally {
	$t->cleanup();
}
$t->finish();
