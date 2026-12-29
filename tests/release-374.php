<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.7.4.
/**
 * 3.7.4 integration tests: `wp zmai avatar export`.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-374.php
 *
 * @package AuthorOrUserImage
 */

require_once __DIR__ . '/fixture-release.php';

$t      = new ZMAI_Release_Fixture( 'zmai374' );
$inside = array();
try {
	$a     = $t->user();
	$b     = $t->user();
	$none  = $t->user();
	$odd   = get_userdata( wp_insert_user( array( 'user_login' => '@zmai374 ' . wp_generate_uuid4(), 'user_email' => wp_generate_uuid4() . '@example.invalid', 'user_pass' => 'public-local-test-fixture', 'role' => 'subscriber' ) ) );
	$t->users[] = (int) $odd->ID;
	$ida   = $t->store->save_local_file( $t->png( 'a.png', 400, 300, 200 ), $a->ID );
	$idb   = $t->store->save_local_file( $t->png( 'b.png', 300, 300, 20 ), $b->ID );
	$ido   = $t->store->save_local_file( $t->png( 'o.png', 320, 240, 90 ), $odd->ID );
	if ( ! $t->expect( is_int( $ida ) && is_int( $idb ) && is_int( $ido ), 'three users have an avatar to start with' ) ) {
		throw new RuntimeException( 'Fixture avatars could not be stored.' );
	}
	$out = $t->dir . '/export';
	mkdir( $out );
	$run = static function ( $dir, array $flags = array() ) use ( $t ) {
		$ran           = $t->cli( array_merge( array( 'zmai', 'avatar', 'export', $dir, '--format=json' ), $flags ) );
		$ran['report'] = $t->json( $ran['stdout'] );
		return $ran;
	};
	$manifest = static function ( $dir ) {
		$rows = array();
		$h    = fopen( $dir . '/avatars.csv', 'rb' );
		while ( false !== ( $row = fgetcsv( $h, 0, ',', '"', '\\' ) ) ) {
			$rows[] = $row;
		}
		fclose( $h );
		return $rows;
	};
	$count = (int) trim( $t->cli( array( 'zmai', 'avatar', 'list', '--format=count' ) )['stdout'] );

	// Export.
	$ran = $run( $out );
	$r   = $ran['report'];
	$t->expect( 0 === $ran['code'] && realpath( $out ) === ( $r['directory'] ?? '' ) && $count === ( $r['exported'] ?? 0 ) && 0 === ( $r['missing'] ?? 1 ) && 0 === ( $r['failed'] ?? 1 ), 'export writes one image for every user who has an avatar' );
	$rows = $manifest( $out );
	$map  = array();
	foreach ( array_slice( $rows, 1 ) as $row ) {
		$map[ 0 === strpos( $row[0], 'login:' ) ? substr( $row[0], 6 ) : 'bad:' . $row[0] ] = $row[1];
	}
	$t->expect( array( 'user', 'file' ) === $rows[0] && count( $rows ) === $count + 1, 'avatars.csv has a header and one line per exported user' );
	$file_a = $out . '/' . ( $map[ $a->user_login ] ?? 'missing' );
	$t->expect( isset( $map[ $a->user_login ], $map[ $b->user_login ] ) && ! isset( $map[ $none->user_login ] ) && is_file( $file_a ), 'users with an avatar are listed by login, a user without one is not' );
	$t->expect( 0 === strpos( basename( $file_a ), $a->ID . '-' ) && '.png' === substr( $file_a, -4 ) && hash_file( 'sha256', $file_a ) === hash_file( 'sha256', get_attached_file( $ida, true ) ), 'the exported file is a copy of the stored original, named after the user ID and login' );
	$t->expect( isset( $map[ $odd->user_login ] ) && 1 === preg_match( '/^[0-9]+-[A-Za-z0-9._-]+\.png$/D', $map[ $odd->user_login ] ), 'every user is written as login:<login>, so no cell starts like a spreadsheet formula, and the file name is plain' );
	$t->expect( array() === glob( $out . '/*.tmp' ) && is_array( json_decode( trim( $ran['stdout'] ), true ) ) && false !== strpos( $ran['stderr'], 'does not serve files' ), 'no partial list is left, the JSON output is one document and the warning about the folder goes to the error stream' );
	$t->expect( false === strpos( (string) file_get_contents( $out . '/avatars.csv' ), '@example.invalid' ), 'the CSV file holds no email address' );
	$t->expect( $ida === $t->current( $a->ID ) && 'private' === get_post_status( $ida ) && is_file( get_attached_file( $ida, true ) ), 'the site is not changed' );

	// Not over existing files unless forced.
	$ran = $run( $out );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'already holds avatars.csv' ), 'a second export into the same folder is refused' );
	unlink( $out . '/avatars.csv' );
	file_put_contents( $file_a, 'older file' );
	$ran = $run( $out );
	$t->expect( 0 !== $ran['code'] && 1 <= ( $ran['report']['failed'] ?? 0 ) && 'older file' === file_get_contents( $file_a ), 'an existing image of the same name is not replaced and is reported' );
	$ran = $run( $out, array( '--force' ) );
	$t->expect( 0 === $ran['code'] && $count === ( $ran['report']['exported'] ?? 0 ) && hash_file( 'sha256', $file_a ) === hash_file( 'sha256', get_attached_file( $ida, true ) ), '--force replaces the files' );

	// Review round 2: a forced export that cannot write every image keeps the earlier, complete list.
	$list_before = (string) file_get_contents( $out . '/avatars.csv' );
	unlink( $file_a );
	mkdir( $file_a );
	$ran = $run( $out, array( '--force' ) );
	$list_now = (string) file_get_contents( $out . '/avatars.csv' );
	$t->expect( 0 !== $ran['code'] && 1 === ( $ran['report']['failed'] ?? 0 ) && 0 === ( $ran['report']['kept'] ?? 1 ) && false === strpos( $list_now, basename( $file_a ) ) && substr_count( $list_now, "\n" ) === substr_count( $list_before, "\n" ) - 1 && array() === glob( $out . '/*.tmp' ), 'a forced export that fails for one image lists the others, drops the row whose file is gone and leaves no staging file' );
	rmdir( $file_a );
	$victim = $t->dir . '/victim.txt';
	file_put_contents( $victim, 'victim' );
	if ( function_exists( 'symlink' ) && @symlink( $victim, $file_a ) ) {
		$ran = $run( $out, array( '--force' ) );
		$t->expect( 0 !== $ran['code'] && 'victim' === file_get_contents( $victim ) && array() === glob( $out . '/*.tmp' ), 'an image is not written through a symbolic link, even with --force' );
		unlink( $file_a );
	}
	$ran = $run( $out, array( '--force' ) );
	$t->expect( 0 === $ran['code'] && is_file( $file_a ) && ! is_link( $file_a ), 'the next forced export is complete again' );

	// Review round 3: the files are private, a missing photo keeps the earlier list, and the
	// photo as stored is exported, not a scaled copy.
	if ( '\\' !== DIRECTORY_SEPARATOR ) {
		clearstatcache();
		$t->expect( 0600 === ( fileperms( $file_a ) & 0777 ) && 0600 === ( fileperms( $out . '/avatars.csv' ) & 0777 ), 'the exported images and avatars.csv can be read only by the account that ran the command' );
	}
	// Round 5: the files are private from the moment they exist, also under an open process
	// mask, and no working file is left in the folder.
	if ( '\\' !== DIRECTORY_SEPARATOR ) {
		$born_dir = $t->dir . '/born';
		mkdir( $born_dir );
		$mask = umask( 0 );
		$ran  = $run( $born_dir );
		umask( $mask );
		clearstatcache();
		$modes = array();
		foreach ( scandir( $born_dir ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$modes[ $entry ] = fileperms( $born_dir . '/' . $entry ) & 0777;
			}
		}
		$t->expect( 0 === $ran['code'] && count( $modes ) === $count + 1 && isset( $modes['avatars.csv'] ) && array( 0600 ) === array_values( array_unique( $modes ) ), 'under an open process mask every exported image and avatars.csv is private, and nothing else is left in the folder' );
	}
	// Round 4: an "original" name in the attachment's metadata that leads out of the uploads
	// folder is not followed; the attached file is exported.
	$secret = $t->png( 'elsewhere.png', 90, 90, 5 );
	$meta_a = wp_get_attachment_metadata( $ida, true );
	wp_update_attachment_metadata( $ida, array_merge( (array) $meta_a, array( 'original_image' => $secret ) ) );
	$seen = wp_get_original_image_path( $ida, true );
	$ran  = $run( $out, array( '--force' ) );
	wp_update_attachment_metadata( $ida, $meta_a );
	$t->expect( $seen === $secret && 0 === $ran['code'] && is_file( $secret ) && hash_file( 'sha256', $file_a ) === hash_file( 'sha256', get_attached_file( $ida, true ) ) && hash_file( 'sha256', $file_a ) !== hash_file( 'sha256', $secret ), 'an original that resolves outside the uploads folder is not exported; the attached file is' );
	$list_before = (string) file_get_contents( $out . '/avatars.csv' );
	$source_a    = get_attached_file( $ida, true );
	rename( $source_a, $source_a . '.away' );
	$ran = $run( $out, array( '--force' ) );
	$sorted = static function ( $text ) {
		$rows = array_filter( explode( "\n", $text ) );
		sort( $rows );
		return $rows;
	};
	$t->expect( 0 === $ran['code'] && 1 === ( $ran['report']['missing'] ?? 0 ) && 1 === ( $ran['report']['kept'] ?? 0 ) && $sorted( (string) file_get_contents( $out . '/avatars.csv' ) ) === $sorted( $list_before ) && false !== strpos( $ran['stderr'], 'earlier export' ), 'a user whose photo is missing on the site keeps the image and the row of the earlier export' );
	// Round 4: the list still follows the site for everyone else.
	$joined    = $t->user();
	$joined_id = $t->store->save_local_file( $t->png( 'joined.png' ), $joined->ID );
	$ran       = $run( $out, array( '--force' ) );
	$list_now  = (string) file_get_contents( $out . '/avatars.csv' );
	$t->expect( is_int( $joined_id ) && 1 === ( $ran['report']['kept'] ?? 0 ) && false !== strpos( $list_now, 'login:' . $joined->user_login . ',' ) && false !== strpos( $list_now, basename( $file_a ) ), 'with a photo missing, a later export still adds a new user to the list' );
	$t->store->delete_user_avatar( $joined->ID );
	$ran      = $run( $out, array( '--force' ) );
	$list_now = (string) file_get_contents( $out . '/avatars.csv' );
	$t->expect( false === strpos( $list_now, 'login:' . $joined->user_login . ',' ) && false !== strpos( $list_now, basename( $file_a ) ), 'and drops a user who removed their avatar' );
	rename( $source_a . '.away', $source_a );
	$run( $out, array( '--force' ) );
	$large      = $t->user();
	$large_id   = $t->store->save_local_file( $t->png( 'large.png', 2700, 2700, 90 ), $large->ID );
	$large_out  = $t->dir . '/large-out';
	mkdir( $large_out );
	$ran        = $run( $large_out );
	$large_file = glob( $large_out . '/' . $large->ID . '-*' );
	$large_size = $large_file ? getimagesize( $large_file[0] ) : array( 0 );
	$t->expect( is_int( $large_id ) && 0 === $ran['code'] && 2700 === (int) $large_size[0], 'a photo above the WordPress scaling threshold is exported at its stored size' );
	$t->store->delete_user_avatar( $large->ID );

	// Round trip through import-csv.
	$t->store->delete_user_avatar( $a->ID );
	$t->store->delete_user_avatar( $odd->ID );
	$ran = $t->cli( array( 'zmai', 'avatar', 'import-csv', $out . '/avatars.csv', '--skip-existing', '--format=json' ) );
	$r   = $t->json( $ran['stdout'] );
	$t->expect( 0 === $ran['code'] && 2 === ( $r['set'] ?? 0 ) && $count - 2 === ( $r['skipped'] ?? -1 ) && $t->current( $a->ID ) > 0 && $t->current( $odd->ID ) > 0, 'wp zmai avatar import-csv restores the removed avatars from the export' );

	// A missing original is counted, not fatal.
	$gone = get_attached_file( $idb, true );
	rename( $gone, $gone . '.away' );
	$second = $t->dir . '/second';
	mkdir( $second );
	$ran = $run( $second );
	rename( $gone . '.away', $gone );
	$t->expect( 0 === $ran['code'] && 1 === ( $ran['report']['missing'] ?? 0 ) && $count - 1 === ( $ran['report']['exported'] ?? 0 ), 'an avatar whose file is gone is counted as missing and the rest are exported' );

	// Folders that are refused.
	$uploads = wp_get_upload_dir();
	foreach ( array( 'the uploads folder' => $uploads['basedir'], 'the WordPress folder' => untrailingslashit( ABSPATH ), 'the content folder' => WP_CONTENT_DIR ) as $label => $public ) {
		$ran = $run( $public );
		$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'outside the WordPress folder' ) && ! file_exists( $public . '/avatars.csv' ), 'export into ' . $label . ' is refused' );
	}
	$deep     = $uploads['basedir'] . '/zmai374-' . wp_generate_uuid4();
	$inside[] = $deep;
	mkdir( $deep );
	$ran = $run( $deep );
	$t->expect( 0 !== $ran['code'] && array( '.', '..' ) === scandir( $deep ), 'a folder below the uploads folder is refused and stays empty' );
	$link = $t->dir . '/link';
	if ( function_exists( 'symlink' ) && @symlink( $deep, $link ) ) {
		$ran = $run( $link );
		$t->expect( 0 !== $ran['code'] && array( '.', '..' ) === scandir( $deep ), 'a symbolic link to a folder is refused' );
		unlink( $link );
	}
	$ran = $run( $t->dir . '/nowhere' );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'existing folder' ), 'a folder that does not exist is refused, not created' );
	$ran = $run( 'file://' . $out );
	$t->expect( 0 !== $ran['code'], 'a stream wrapper is refused' );
	$third = $t->dir . '/third';
	mkdir( $third );
	if ( function_exists( 'symlink' ) && @symlink( $t->dir . '/elsewhere.csv', $third . '/avatars.csv' ) ) {
		$ran = $run( $third, array( '--force' ) );
		$t->expect( 0 !== $ran['code'] && ! file_exists( $t->dir . '/elsewhere.csv' ), 'avatars.csv is not written through a symbolic link, even with --force' );
		unlink( $third . '/avatars.csv' );
	}

	// A login made of digits only must come back to the same user, not to the user with that ID.
	$digits     = '9' . wp_rand( 100000000, 999999999 );
	$digit_id   = (int) wp_insert_user( array( 'user_login' => $digits, 'user_email' => $digits . '@example.invalid', 'user_pass' => 'public-local-test-fixture', 'role' => 'subscriber' ) );
	$t->users[] = $digit_id;
	$t->store->save_local_file( $t->png( 'd.png', 300, 300, 60 ), $digit_id );
	$fourth = $t->dir . '/fourth';
	mkdir( $fourth );
	$run( $fourth );
	$t->store->delete_user_avatar( $digit_id );
	$ran = $t->cli( array( 'zmai', 'avatar', 'import-csv', $fourth . '/avatars.csv', '--skip-existing', '--format=json' ) );
	$t->expect( 0 === $ran['code'] && 1 === ( $t->json( $ran['stdout'] )['set'] ?? 0 ) && $t->current( $digit_id ) > 0, 'a user whose login is all digits is restored by login' );

	// WordPress in a subfolder: the folder of the site address is public as well.
	$roots  = new ReflectionMethod( 'AuthorOrUserImage\\CLI', 'export_public_roots' );
	$roots->setAccessible( true );
	$cli    = ( new ReflectionClass( 'AuthorOrUserImage\\CLI' ) )->newInstanceWithoutConstructor();
	$parent = wp_normalize_path( (string) realpath( dirname( untrailingslashit( ABSPATH ) ) ) );
	$sub    = static function () {
		return untrailingslashit( get_option( 'home' ) ) . '/' . basename( untrailingslashit( ABSPATH ) );
	};
	$t->expect( ! in_array( $parent, $roots->invoke( $cli ), true ), 'the parent folder is not refused on an ordinary install' );
	add_filter( 'option_siteurl', $sub );
	$found = $roots->invoke( $cli );
	remove_filter( 'option_siteurl', $sub );
	$t->expect( in_array( $parent, $found, true ), 'with WordPress in a subfolder, the folder of the site address is refused too' );

	// Table output.
	$ran = $t->cli( array( 'zmai', 'avatar', 'export', $third ) );
	$t->expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], 'exported' ) && false !== strpos( $ran['stdout'], 'import-csv' ), 'the table output reports the count and names the import command' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'export', $third, '--format=csv' ) );
	$t->expect( 0 !== $ran['code'], 'an unknown output format is refused' );
} finally {
	foreach ( $inside as $dir ) {
		if ( is_dir( $dir ) ) {
			array_map( 'unlink', glob( $dir . '/*' ) );
			rmdir( $dir );
		}
	}
	$t->cleanup();
}
$t->finish();
