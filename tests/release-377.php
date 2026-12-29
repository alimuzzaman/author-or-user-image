<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.7.7.
/**
 * 3.7.7 integration tests: the zmai_avatar_saved, zmai_avatar_removed and
 * zmai_avatar_block_changed actions.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-377.php
 *
 * @package AuthorOrUserImage
 */

require_once __DIR__ . '/fixture-release.php';

$t       = new ZMAI_Release_Fixture( 'zmai377' );
$calls   = array();
$inside  = array();
$staged  = array();
$on_save = static function ( $user_id, $attachment_id, $source ) use ( &$calls, &$inside, $t ) {
	$calls[]  = array( 'saved', $user_id, $attachment_id, $source );
	$inside[] = $t->store->regenerate_avatar( $user_id, false, true );
};
$on_remove = static function ( $user_id ) use ( &$calls ) {
	$calls[] = array( 'removed', $user_id );
};
$on_block = static function ( $user_id, $blocked ) use ( &$calls ) {
	$calls[] = array( 'block', $user_id, $blocked );
};
add_action( 'zmai_avatar_saved', $on_save, 10, 3 );
add_action( 'zmai_avatar_removed', $on_remove, 10, 1 );
add_action( 'zmai_avatar_block_changed', $on_block, 10, 2 );
$take = static function () use ( &$calls ) {
	$seen  = $calls;
	$calls = array();
	return $seen;
};
try {
	$a     = $t->user();
	$b     = $t->user();
	$c     = $t->user();
	$gone  = $t->user();
	$image = $t->png( 'a.png' );

	// Saved.
	$ida = $t->store->save_local_file( $image, $a->ID );
	$t->expect( is_int( $ida ) && array( array( 'saved', $a->ID, $ida, 'file' ) ) === $take(), 'storing an avatar from a file fires zmai_avatar_saved once with the user, the attachment and "file"' );
	$t->expect( 1 === count( $inside ) && is_array( $inside[0] ) && 'skipped' === ( $inside[0]['status'] ?? '' ), 'the action fires after the plugin has finished: a listener can work on the avatar' );
	$ida2 = $t->store->save_local_file( $t->png( 'a2.png', 300, 300, 10 ), $a->ID );
	$t->expect( is_int( $ida2 ) && $ida2 !== $ida && array( array( 'saved', $a->ID, $ida2, 'file' ) ) === $take(), 'replacing an avatar fires zmai_avatar_saved and not zmai_avatar_removed' );
	file_put_contents( $t->dir . '/bad.png', 'not an image' );
	$bad = $t->store->save_local_file( $t->dir . '/bad.png', $b->ID );
	$t->expect( is_wp_error( $bad ) && array() === $take(), 'a file that is refused fires nothing' );

	// Imported.
	$uploads  = wp_upload_dir();
	$source   = $uploads['path'] . '/zmai377-' . wp_generate_uuid4() . '.png';
	$staged[] = $source;
	copy( $image, $source );
	$resolve = static function () use ( $source ) {
		return array( 'path' => $source, 'name' => basename( $source ) );
	};
	$got = $t->store->import_local_image( $resolve, $b->ID );
	$t->expect( is_array( $got ) && 'imported' === ( $got['status'] ?? '' ) && array( array( 'saved', $b->ID, (int) $got['attachment_id'], 'import' ) ) === $take(), 'an imported avatar fires zmai_avatar_saved with "import"' );
	$again = $t->store->import_local_image( $resolve, $b->ID );
	$t->expect( is_array( $again ) && 'imported' !== ( $again['status'] ?? '' ) && array() === $take(), 'an import that stores nothing fires nothing' );

	// Removed.
	$t->expect( ! is_wp_error( $t->store->delete_user_avatar( $a->ID ) ) && array( array( 'removed', $a->ID ) ) === $take() && 0 === $t->current( $a->ID ), 'removing an avatar fires zmai_avatar_removed once with the user' );
	$t->expect( ! is_wp_error( $t->store->delete_user_avatar( $a->ID ) ) && array() === $take(), 'removing when there is no avatar fires nothing' );
	$t->expect( ! is_wp_error( $t->store->delete_user_avatar( $c->ID ) ) && array() === $take(), 'removing for a user who never had an avatar fires nothing' );

	// Round 4: a picture from before 3.0 behind a choice that points at a deleted attachment
	// is still an avatar, and its removal is announced.
	$old      = $t->user();
	$old_path = $t->store->get_legacy_user_path( $old->ID );
	wp_mkdir_p( dirname( $old_path ) );
	copy( $t->png( 'old-377.png' ), $old_path );
	update_user_meta( $old->ID, \AuthorOrUserImage\Image_Store::user_meta_key( \AuthorOrUserImage\Image_Store::USER_META ), 987654321 );
	\AuthorOrUserImage\Image_Store::reset_request_cache();
	$had = $t->store->has_avatar( $old->ID );
	$t->expect( $had && ! is_wp_error( $t->store->delete_user_avatar( $old->ID ) ) && array( array( 'removed', $old->ID ) ) === $take() && ! $t->store->has_avatar( $old->ID ), 'removing a pre-3.0 picture behind a dangling choice fires zmai_avatar_removed' );
	// A second removal that still holds the user's old meta in its cache reads the stored
	// zero from the database and announces nothing.
	if ( ! is_file( $old_path ) ) {
		copy( $t->png( 'old-377b.png' ), $old_path );
	}
	wp_cache_delete( $old->ID, 'user_meta' );
	get_user_meta( $old->ID );
	$cached = wp_cache_get( $old->ID, 'user_meta' );
	if ( is_array( $cached ) ) {
		$cached[ \AuthorOrUserImage\Image_Store::user_meta_key( \AuthorOrUserImage\Image_Store::USER_META ) ] = array( '987654321' );
		wp_cache_set( $old->ID, $cached, 'user_meta' );
	}
	$take();
	$t->expect( ! is_wp_error( $t->store->delete_user_avatar( $old->ID ) ) && array() === $take(), 'a removal that is already recorded is not announced again from a stale cache' );
	// The other way round: the database holds a choice that points at a deleted attachment,
	// the cache still holds an older zero. The picture is shown again, so its removal counts.
	global $wpdb;
	$key_377 = \AuthorOrUserImage\Image_Store::user_meta_key( \AuthorOrUserImage\Image_Store::USER_META );
	if ( ! is_file( $old_path ) ) {
		copy( $t->png( 'old-377c.png' ), $old_path );
	}
	$wpdb->update( $wpdb->usermeta, array( 'meta_value' => '987654321' ), array( 'user_id' => $old->ID, 'meta_key' => $key_377 ) ); // phpcs:ignore WordPress.DB
	wp_cache_delete( $old->ID, 'user_meta' );
	get_user_meta( $old->ID );
	$cached = wp_cache_get( $old->ID, 'user_meta' );
	if ( is_array( $cached ) ) {
		$cached[ $key_377 ] = array( '0' );
		wp_cache_set( $old->ID, $cached, 'user_meta' );
	}
	$take();
	$t->expect( ! is_wp_error( $t->store->delete_user_avatar( $old->ID ) ) && array( array( 'removed', $old->ID ) ) === $take(), 'a removal is announced when only a stale cache says the picture was already removed' );
	if ( is_file( $old_path ) ) {
		unlink( $old_path );
	}

	// Blocked and allowed.
	$idb = $t->current( $b->ID );
	$t->expect( $idb > 0 && ! is_wp_error( $t->store->set_blocked( $b->ID, true ) ) && array( array( 'removed', $b->ID ), array( 'block', $b->ID, true ) ) === $take(), 'disabling uploads fires zmai_avatar_removed, then zmai_avatar_block_changed with true' );
	$t->expect( ! is_wp_error( $t->store->set_blocked( $b->ID, true ) ) && array() === $take(), 'disabling uploads a second time fires nothing' );
	$refused = $t->store->save_local_file( $image, $b->ID );
	$t->expect( is_wp_error( $refused ) && array() === $take(), 'a refused avatar for a user with uploads disabled fires nothing' );
	$t->expect( ! is_wp_error( $t->store->set_blocked( $b->ID, false ) ) && array( array( 'block', $b->ID, false ) ) === $take(), 'allowing uploads again fires zmai_avatar_block_changed with false only' );
	$t->expect( ! is_wp_error( $t->store->set_blocked( $b->ID, false ) ) && array() === $take(), 'allowing uploads that are already allowed fires nothing' );
	$t->expect( ! is_wp_error( $t->store->set_blocked( $c->ID, true ) ) && array( array( 'block', $c->ID, true ) ) === $take(), 'disabling uploads for a user without an avatar fires zmai_avatar_block_changed only' );
	// Review round 2: when a later step of the block fails, nothing fires.
	$half    = $t->user();
	$id_half = $t->store->save_local_file( $image, $half->ID );
	$take();
	$refuse = static function ( $value, $old ) {
		unset( $value );
		return $old;
	};
	add_filter( 'pre_update_option_' . AuthorOrUserImage\Image_Store::LEGACY_BLOCK_OPTION, $refuse, 10, 2 );
	$failed = $t->store->set_blocked( $half->ID, true );
	remove_filter( 'pre_update_option_' . AuthorOrUserImage\Image_Store::LEGACY_BLOCK_OPTION, $refuse, 10 );
	$t->expect( is_int( $id_half ) && is_wp_error( $failed ) && array() === $take(), 'a block that fails after the avatar was deleted fires no action' );
	$t->expect( ! is_wp_error( $t->store->set_blocked( $half->ID, true ) ) && $t->blocked( $half->ID ) && array() === $t->owned( $half->ID ) && array() === $take(), 'the attempt that finishes the block finds nothing left to report' );
	$t->expect( ! is_wp_error( $t->store->set_blocked( $c->ID, 1 ) ) && array() === $take() && ! is_wp_error( $t->store->set_blocked( $c->ID, 0 ) ) && array( array( 'block', $c->ID, false ) ) === $take(), 'the blocked value is passed as a boolean whatever the caller gave' );

	// A deleted account.
	$idg = $t->store->save_local_file( $image, $gone->ID );
	$take();
	if ( is_multisite() ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		wpmu_delete_user( $gone->ID );
	} else {
		wp_delete_user( $gone->ID );
	}
	$t->expect( is_int( $idg ) && ! get_userdata( $gone->ID ) && array() === $take(), 'deleting a user account does not fire zmai_avatar_removed' );

	// From the commands, in another process.
	$log    = $t->dir . '/hooks.log';
	$listen = '--exec=foreach ( array( "zmai_avatar_saved", "zmai_avatar_removed", "zmai_avatar_block_changed" ) as $h ) { WP_CLI::add_wp_hook( $h, function () use ( $h ) { file_put_contents( ' . var_export( $log, true ) . ', $h . " " . implode( ",", array_map( "strval", array_map( "intval", func_get_args() ) ) ) . "\n", FILE_APPEND ); }, 10, 3 ); }';
	$ran    = $t->cli( array( $listen, 'zmai', 'avatar', 'set', (string) $a->ID, $image ) );
	$ida3   = $t->current( $a->ID );
	$t->expect( 0 === $ran['code'] && $ida3 > 0 && "zmai_avatar_saved {$a->ID},{$ida3},0\n" === (string) @file_get_contents( $log ), '"wp zmai avatar set" fires zmai_avatar_saved' );
	@unlink( $log );
	$ran = $t->cli( array( $listen, 'zmai', 'avatar', 'block', (string) $a->ID, '--yes' ) );
	$t->expect( 0 === $ran['code'] && "zmai_avatar_removed {$a->ID}\nzmai_avatar_block_changed {$a->ID},1\n" === (string) @file_get_contents( $log ), '"wp zmai avatar block" fires zmai_avatar_removed and zmai_avatar_block_changed' );
	@unlink( $log );
	$ran = $t->cli( array( $listen, 'zmai', 'avatar', 'unblock', (string) $a->ID ) );
	$t->expect( 0 === $ran['code'] && "zmai_avatar_block_changed {$a->ID},0\n" === (string) @file_get_contents( $log ), '"wp zmai avatar unblock" fires zmai_avatar_block_changed' );
	@unlink( $log );
	$t->store->save_local_file( $image, $a->ID );
	$take();
	$ran = $t->cli( array( $listen, 'zmai', 'avatar', 'remove', (string) $a->ID, '--yes' ) );
	$t->expect( 0 === $ran['code'] && "zmai_avatar_removed {$a->ID}\n" === (string) @file_get_contents( $log ), '"wp zmai avatar remove" fires zmai_avatar_removed' );

	// Review round 1: a personal data erasure removes the avatar and lifts the block.
	$erased = $t->user();
	$t->store->save_local_file( $image, $erased->ID );
	$take();
	update_user_meta( $erased->ID, \AuthorOrUserImage\Image_Store::user_meta_key( \AuthorOrUserImage\Image_Store::BLOCKED_META ), 1 );
	$cleanup = new \AuthorOrUserImage\User_Cleanup( $t->store );
	$done    = $cleanup->erase_user_data( $erased->ID );
	$t->expect( ! is_wp_error( $done ) && array( array( 'removed', $erased->ID ), array( 'block', $erased->ID, false ) ) === $take() && 0 === $t->current( $erased->ID ) && ! $t->blocked( $erased->ID ), 'a personal data erasure fires zmai_avatar_removed, then zmai_avatar_block_changed with false' );
	$done = $cleanup->erase_user_data( $erased->ID );
	$t->expect( ! is_wp_error( $done ) && array() === $take(), 'an erasure with nothing to erase fires nothing' );

	// The upload path is exercised in a browser by the Playwright suite; here only that it announces.
	$code = (string) file_get_contents( ( defined( 'ZMAI_TEST_CANDIDATE' ) ? ZMAI_TEST_CANDIDATE : dirname( __DIR__ ) ) . '/includes/class-image-store.php' );
	$t->expect( 1 === substr_count( $code, "do_action( 'zmai_avatar_saved', \$user_id, \$result, 'upload' );" ) && 3 === substr_count( $code, "do_action( 'zmai_avatar_saved'," ) && 2 === substr_count( $code, "do_action( 'zmai_avatar_removed'," ) && 1 === substr_count( $code, "do_action( 'zmai_avatar_block_changed'," ), 'the upload path announces with "upload", and each action has the expected number of call sites' );
} finally {
	remove_action( 'zmai_avatar_saved', $on_save, 10 );
	remove_action( 'zmai_avatar_removed', $on_remove, 10 );
	remove_action( 'zmai_avatar_block_changed', $on_block, 10 );
	foreach ( $staged as $file ) {
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}
	$t->cleanup();
}
$t->finish();
