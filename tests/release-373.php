<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.7.3.
/**
 * 3.7.3 integration tests: `wp zmai avatar import-csv`.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-373.php
 *
 * @package AuthorOrUserImage
 */

require_once __DIR__ . '/fixture-release.php';

$t = new ZMAI_Release_Fixture( 'zmai373' );
try {
	$a       = $t->user();
	$b       = $t->user();
	$c       = $t->user();
	$d       = $t->user();
	$blocked = $t->user();
	$t->store->set_blocked( $blocked->ID, true );
	mkdir( $t->dir . '/photos' );
	$one   = $t->png( 'photos/one.png', 400, 300, 200 );
	$two   = $t->png( 'photos/two, with comma.png', 300, 300, 20 );
	$three = $t->png( 'three.png', 320, 240, 90 );
	$hash  = hash_file( 'sha256', $one );
	file_put_contents( $t->dir . '/notes.png', 'plain text' );
	$csv = static function ( $name, $text ) use ( $t ) {
		$path = $t->dir . '/' . $name;
		file_put_contents( $path, $text );
		return $path;
	};
	$run = static function ( $file, array $flags = array() ) use ( $t ) {
		$ran           = $t->cli( array_merge( array( 'zmai', 'avatar', 'import-csv', $file, '--format=json' ), $flags ) );
		$ran['report'] = $t->json( $ran['stdout'] );
		return $ran;
	};

	// Dry run.
	$good = $csv( 'good.csv', "user,file\n{$a->user_login},photos/one.png\n{$b->user_email},\"photos/two, with comma.png\"\n\n{$c->ID},{$three}\n" );
	$ran  = $run( $good, array( '--dry-run' ) );
	$r    = $ran['report'];
	$t->expect( 0 === $ran['code'] && true === ( $r['dry_run'] ?? null ) && 3 === ( $r['lines'] ?? 0 ) && 3 === ( $r['set'] ?? 0 ) && 0 === ( $r['failed'] ?? 1 ) && array() === ( $r['failures'] ?? null ), 'a dry run counts three usable lines, skipping the header and the empty line' );
	$t->expect( 0 === $t->current( $a->ID ) && 0 === $t->current( $b->ID ) && 0 === $t->current( $c->ID ), 'a dry run stores nothing' );

	// Real run: login, email and ID; relative, quoted and absolute paths.
	$ran = $run( $good );
	$r   = $ran['report'];
	$ia  = $t->current( $a->ID );
	$t->expect( 0 === $ran['code'] && false === ( $r['dry_run'] ?? null ) && 3 === ( $r['set'] ?? 0 ) && 0 === ( $r['failed'] ?? 1 ), 'the run sets three avatars' );
	$t->expect( $ia > 0 && $t->current( $b->ID ) > 0 && $t->current( $c->ID ) > 0 && 'private' === get_post_status( $ia ) && array( $ia ) === $t->owned( $a->ID ), 'users found by login, email and ID each have a private avatar' );
	$t->expect( is_file( $one ) && hash_equals( $hash, hash_file( 'sha256', $one ) ), 'the source images are left in place and unchanged' );

	// --skip-existing and replacement.
	$more = $csv( 'more.csv', "{$a->user_login},photos/one.png\n{$d->user_login},photos/one.png\n" );
	$ran  = $run( $more, array( '--skip-existing' ) );
	$r    = $ran['report'];
	$t->expect( 0 === $ran['code'] && 1 === ( $r['skipped'] ?? 0 ) && 1 === ( $r['set'] ?? 0 ) && $ia === $t->current( $a->ID ) && $t->current( $d->ID ) > 0, '--skip-existing leaves a user with an avatar alone and sets the other' );
	$ran = $run( $more );
	clean_post_cache( $ia );
	$t->expect( 0 === $ran['code'] && 2 === ( $ran['report']['set'] ?? 0 ) && $t->current( $a->ID ) > 0 && $ia !== $t->current( $a->ID ) && null === get_post( $ia ) && 1 === count( $t->owned( $a->ID ) ), 'without the flag the avatar is replaced and the old attachment is deleted' );

	// Bad lines are reported and the rest still run.
	$t->store->delete_user_avatar( $d->ID );
	$keep  = $t->current( $a->ID );
	$mixed = $csv(
		'mixed.csv',
		"zmai373-nobody,photos/one.png\n" .
		"{$a->user_login},photos/missing.png\n" .
		"{$b->user_login},notes.png\n" .
		"{$blocked->user_login},photos/one.png\n" .
		"{$c->user_login}\n" .
		"{$d->user_login},photos/one.png\n" .
		"{$d->user_email},three.png\n" .
		"{$c->user_login},file://{$one}\n"
	);
	$kb  = $t->current( $b->ID );
	$ran = $run( $mixed );
	$r   = $ran['report'];
	$by  = array();
	foreach ( (array) ( $r['failures'] ?? array() ) as $failure ) {
		$by[ $failure['line'] ] = $failure;
	}
	$t->expect( 0 !== $ran['code'] && 8 === ( $r['lines'] ?? 0 ) && 1 === ( $r['set'] ?? 0 ) && 7 === ( $r['failed'] ?? 0 ) && false !== strpos( $ran['stderr'], '7 of 8 lines' ), 'seven bad lines are counted, the one good line is still set, and the command exits with an error' );
	$t->expect( array( 1, 2, 3, 4, 5, 7, 8 ) === array_keys( $by ), 'each failure names its line' );
	$t->expect( false !== strpos( $by[1]['reason'] ?? '', 'No user' ) && 'zmai373-nobody' === ( $by[1]['user'] ?? '' ), 'an unknown user is named' );
	$t->expect( false !== strpos( $by[4]['reason'] ?? '', 'disabled' ), 'a blocked account is refused' );
	$t->expect( false !== strpos( $by[5]['reason'] ?? '', 'needs a user and a file' ), 'a line with no file is refused' );
	$t->expect( false !== strpos( $by[7]['reason'] ?? '', 'line 6' ), 'a user listed twice is used once and the second line is refused' );
	$t->expect( false !== strpos( $by[8]['reason'] ?? '', 'path on this server' ), 'a stream wrapper path is refused' );
	$t->expect( $keep === $t->current( $a->ID ) && $kb === $t->current( $b->ID ) && $t->current( $d->ID ) > 0 && array() === $t->owned( $blocked->ID ), 'users on bad lines keep what they had' );

	// A dry run finds the same problems without storing.
	$t->store->delete_user_avatar( $d->ID );
	$ran = $run( $mixed, array( '--dry-run' ) );
	$r   = $ran['report'];
	$t->expect( 0 !== $ran['code'] && 7 === ( $r['failed'] ?? 0 ) && 1 === ( $r['set'] ?? 0 ) && 0 === $t->current( $d->ID ), 'a dry run reports the same seven lines and stores nothing' );

	// Review round 3: a quoted name that starts with a space means that file, not its trimmed twin.
	$spaced_user = $t->user();
	$plain_png   = $t->png( 'twin.png', 300, 300, 10 );
	$spaced_png  = $t->png( 'twin-src.png', 320, 320, 200 );
	copy( $spaced_png, $t->dir . '/ twin.png' );
	$ran    = $run( $csv( 'spaced.csv', $spaced_user->user_login . ',"' . $t->dir . '/ twin.png"' . "\n" ) );
	$stored = get_attached_file( $t->current( $spaced_user->ID ), true );
	$size   = is_string( $stored ) && is_file( $stored ) ? getimagesize( $stored ) : array( 0 );
	$t->expect( 0 === $ran['code'] && is_file( $plain_png ) && 320 === (int) $size[0], 'a quoted file name that starts with a space is read as written' );
	$ran = $run( $csv( 'padded.csv', $spaced_user->user_login . ', ' . $plain_png . " \n" ) );
	$stored = get_attached_file( $t->current( $spaced_user->ID ), true );
	$size   = is_string( $stored ) && is_file( $stored ) ? getimagesize( $stored ) : array( 0 );
	$t->expect( 0 === $ran['code'] && 300 === (int) $size[0], 'spaces around a path are still dropped when no file has that exact name' );

	// --base-dir, BOM, CRLF.
	$bom = $csv( 'bom.csv', "\xEF\xBB\xBFUser,File\r\n{$d->user_login},one.png\r\n" );
	$ran = $run( $bom, array( '--base-dir=' . $t->dir . '/photos' ) );
	$t->expect( 0 === $ran['code'] && 1 === ( $ran['report']['set'] ?? 0 ) && 1 === ( $ran['report']['lines'] ?? 0 ) && $t->current( $d->ID ) > 0, '--base-dir, a byte order mark, a capitalised header and Windows line ends are handled' );
	$ran = $run( $bom, array( '--base-dir=' . $t->dir . '/nowhere' ) );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], '--base-dir' ), 'a base folder that does not exist is refused' );

	// Review round 1.
	$quoted = $csv( 'quoted-bom.csv', "\xEF\xBB\xBF\"user\",\"file\"\n\"{$d->user_login}\",\"photos/one.png\"\n" );
	$ran    = $run( $quoted, array( '--dry-run' ) );
	$t->expect( 0 === $ran['code'] && 1 === ( $ran['report']['lines'] ?? 0 ) && 1 === ( $ran['report']['set'] ?? 0 ), 'a byte order mark in front of a quoted header is handled' );
	$t->expect( is_array( json_decode( trim( $ran['stdout'] ), true ) ), 'with --format=json the whole output is one JSON document' );
	$digits    = '9' . wp_rand( 100000000, 999999999 );
	$digit_id  = wp_insert_user( array( 'user_login' => $digits, 'user_email' => $digits . '@example.invalid', 'user_pass' => 'public-local-test-fixture', 'role' => 'subscriber' ) );
	$t->users[] = (int) $digit_id;
	$ran        = $run( $csv( 'digits.csv', "{$digits},photos/one.png\n" ), array( '--dry-run' ) );
	$t->expect( 0 !== $ran['code'] && 1 === ( $ran['report']['failed'] ?? 0 ), 'a login made of digits only is read as a user ID without the login: prefix' );
	$ran = $run( $csv( 'digits2.csv', "login:{$digits},photos/one.png\nlogin:{$a->user_login},photos/one.png\n" ) );
	$t->expect( 0 === $ran['code'] && 2 === ( $ran['report']['set'] ?? 0 ) && $t->current( $digit_id ) > 0, 'login: in front names the user by login, also when the login is all digits' );
	$ran = $run( $csv( 'digits3.csv', "login:{$b->user_email},photos/one.png\n" ), array( '--dry-run' ) );
	$t->expect( 0 !== $ran['code'] && 1 === ( $ran['report']['failed'] ?? 0 ), 'login: does not match an email address' );
	$old      = $t->user();
	$old_path = $t->store->get_legacy_user_path( $old->ID );
	if ( '' !== $old_path && wp_mkdir_p( dirname( $old_path ) ) && copy( $t->dir . '/photos/one.png', $old_path ) ) {
		\AuthorOrUserImage\Image_Store::reset_request_cache();
		$ran = $run( $csv( 'old.csv', "{$old->user_login},photos/one.png\n" ), array( '--skip-existing' ) );
		$t->expect( 0 === $ran['code'] && 1 === ( $ran['report']['skipped'] ?? 0 ) && 0 === $t->current( $old->ID ) && is_file( $old_path ), '--skip-existing leaves a user alone who has a picture from before 3.0' );
		unlink( $old_path );
	} else {
		$t->expect( false, 'a pre-3.0 picture could be put in place for the test' );
	}

	// The file itself.
	$ran = $run( $t->dir . '/none.csv' );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'readable CSV file' ), 'a missing CSV file is refused' );
	$ran = $run( 'file://' . $good );
	$t->expect( 0 !== $ran['code'], 'a stream wrapper is refused for the CSV file' );
	$ran = $run( $csv( 'empty.csv', "user,file\n\n" ) );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'holds no lines' ), 'a CSV file with only a header is refused' );
	$big = $csv( 'big.csv', str_repeat( "x,y\n", 600000 ) );
	$ran = $run( $big );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], '2 MB' ), 'a CSV file over 2 MB is refused before it is read' );
	unlink( $big );

	// Table output.
	$ran = $t->cli( array( 'zmai', 'avatar', 'import-csv', $mixed, '--dry-run' ) );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stdout'], 'reason' ) && false !== strpos( $ran['stdout'], 'zmai373-nobody' ), 'the table output lists the failures' );
	$ran = $t->cli( array( 'zmai', 'avatar', 'import-csv', $good, '--format=csv' ) );
	$t->expect( 0 !== $ran['code'], 'an unknown output format is refused' );
	$t->expect( 0 === count( glob( get_temp_dir() . 'zmai-cli*' ) ), 'no working copy is left behind' );

	if ( is_multisite() ) {
		$outsider = $t->user();
		remove_user_from_blog( $outsider->ID, get_current_blog_id() );
		$ran = $run( $csv( 'ms.csv', "{$outsider->user_login},photos/one.png\n" ) );
		$t->expect( 0 !== $ran['code'] && array() === $t->owned( $outsider->ID ), 'a network user who is not a member of this site is refused' );
	}
} finally {
	$t->cleanup();
}
$t->finish();
