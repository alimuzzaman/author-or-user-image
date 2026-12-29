<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.7.0.
/**
 * 3.7.0 integration tests: the `[author_or_user_image]` display shortcode.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-370.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Front_End;

require_once __DIR__ . '/fixture-release.php';

$t           = new ZMAI_Release_Fixture( 'zmai370', array( 'show_avatars' ) );
$posts       = array();
$saved_post  = $GLOBALS['post'] ?? null;
try {
	update_option( 'show_avatars', 1 );
	$maya  = $t->user( 'author' );
	$plain = $t->user( 'author' );
	wp_update_user( array( 'ID' => $maya->ID, 'display_name' => 'Maya "M"' ) );
	$image = $t->png( 'maya.png' );
	$set   = $t->store->save_local_file( $image, $maya->ID );
	if ( ! $t->expect( is_int( $set ), 'one author has a local avatar' ) ) {
		throw new RuntimeException( 'Fixture avatar could not be stored.' );
	}
	$posts[] = wp_insert_post( array( 'post_title' => 'zmai370 a', 'post_status' => 'publish', 'post_author' => $maya->ID, 'post_content' => 'x' ) );
	$posts[] = wp_insert_post( array( 'post_title' => 'zmai370 b', 'post_status' => 'publish', 'post_author' => $plain->ID, 'post_content' => 'x' ) );
	$in_post = static function ( $post_id, $code ) {
		$GLOBALS['post'] = get_post( $post_id );
		setup_postdata( $GLOBALS['post'] );
		$html = do_shortcode( $code );
		wp_reset_postdata();
		return $html;
	};
	$src = static function ( $html ) {
		return preg_match( '/<img[^>]*\ssrc=[\'"]([^\'"]+)[\'"]/', $html, $m ) ? html_entity_decode( $m[1] ) : '';
	};
	$local = (string) $t->store->get_url( $maya->ID, 96, false );

	$t->expect( shortcode_exists( 'author_or_user_image' ) && shortcode_exists( 'author_or_user_image_upload' ) && 'author_or_user_image' === Front_End::DISPLAY_SHORTCODE, 'both shortcodes are registered' );

	// Default: the author of the current post.
	$html = $in_post( $posts[0], '[author_or_user_image]' );
	$t->expect( 1 === substr_count( $html, '<img' ) && '' !== $local && $local === $src( $html ), 'with no attributes it shows the local avatar of the post author' );
	$t->expect( false !== strpos( $html, 'zmai-avatar' ) && 1 === preg_match( '/width=[\'"]96[\'"]/', $html ) && 1 === preg_match( '/height=[\'"]96[\'"]/', $html ), 'the image is 96 pixels and has the zmai-avatar class' );
	$t->expect( 1 === preg_match( '/alt=[\'"]Maya &quot;M&quot;[\'"]/', $html ), 'the alternative text is the escaped display name' );
	$t->expect( false === strpos( $html, '<a ' ) && false === strpos( $html, '@example.invalid' ), 'no link and no email address by default' );
	$html = $in_post( $posts[1], '[author_or_user_image]' );
	$t->expect( 1 === substr_count( $html, '<img' ) && $local !== $src( $html ), 'an author with no local avatar gets the usual WordPress avatar' );

	// A named user.
	$html = $in_post( $posts[1], '[author_or_user_image user="' . $maya->ID . '"]' );
	$t->expect( $local === $src( $html ), 'user accepts a user ID' );
	$html = $in_post( $posts[1], '[author_or_user_image user="' . $maya->user_login . '"]' );
	$t->expect( $local === $src( $html ), 'user accepts a login' );
	$html = $in_post( $posts[0], '[author_or_user_image user="' . $maya->user_email . '"]' );
	$t->expect( '' === $html, 'user does not accept an email address' );
	$at_login = 'zmai370-' . wp_generate_password( 8, false ) . '@login.invalid';
	$at_id    = wp_insert_user(
		array(
			'user_login' => $at_login,
			'user_email' => 'other-' . wp_generate_password( 8, false ) . '@example.invalid',
			'user_pass'  => 'public-local-test-fixture',
			'role'       => 'author',
		)
	);
	if ( is_int( $at_id ) ) {
		$t->users[] = $at_id;
	}
	$html = $in_post( $posts[0], '[author_or_user_image user="' . $at_login . '"]' );
	$t->expect( is_int( $at_id ) && false !== strpos( $html, '<img' ), 'a login that contains @ is found' );
	$html = $in_post( $posts[0], '[author_or_user_image user="zmai370-nobody"]' );
	$t->expect( '' === $html, 'an unknown login shows nothing, not the post author' );
	$html = $in_post( $posts[0], '[author_or_user_image user="999999999"]' );
	$t->expect( '' === $html, 'an unknown ID shows nothing' );
	$html = $in_post( $posts[0], '[author_or_user_image user="0"]' );
	$t->expect( '' === $html, 'user ID zero shows nothing' );

	// Size.
	$expected = (string) $t->store->get_url( $maya->ID, 200, false );
	$html     = $in_post( $posts[0], '[author_or_user_image size="200"]' );
	$t->expect( 1 === preg_match( '/width=[\'"]200[\'"]/', $html ) && $expected === $src( $html ), 'size sets the pixel size' );
	$html = $in_post( $posts[0], '[author_or_user_image size="9000"]' );
	$t->expect( 1 === preg_match( '/width=[\'"]512[\'"]/', $html ), 'size is capped at 512' );
	$html = $in_post( $posts[0], '[author_or_user_image size="1"]' );
	$t->expect( 1 === preg_match( '/width=[\'"]16[\'"]/', $html ), 'size is at least 16' );
	$html = $in_post( $posts[0], '[author_or_user_image size="big"]' );
	$t->expect( 1 === preg_match( '/width=[\'"]96[\'"]/', $html ), 'a size that is not a number falls back to 96' );

	// Link and class.
	$html = $in_post( $posts[0], '[author_or_user_image link="author"]' );
	$t->expect( 0 === strpos( $html, '<a class="zmai-avatar-link" href="' . esc_url( get_author_posts_url( $maya->ID ) ) . '">' ) && '</a>' === substr( $html, -4 ), 'link="author" wraps the image in a link to the author posts' );
	$html = $in_post( $posts[0], '[author_or_user_image link="https://example.invalid/x"]' );
	$t->expect( false === strpos( $html, '<a ' ) && false === strpos( $html, 'example.invalid/x' ), 'any other link value is ignored' );
	$html = $in_post( $posts[0], '[author_or_user_image class="round big&quot;onload=&quot;x a b c d e f g"]' );
	$t->expect( 1 === preg_match( '/class=[\'"]([^\'"]*)[\'"]/', $html, $m ) && false !== strpos( $m[1], 'zmai-avatar' ) && false !== strpos( $m[1], 'round' ) && false === strpos( $html, 'onload="' ) && false === strpos( $html, "onload='" ), 'class adds sanitized class names and cannot add an attribute' );
	$t->expect( substr_count( $m[1], ' ' ) < 12, 'the number of extra classes is limited' );
	$html = $in_post( $posts[0], '[author_or_user_image onerror="alert(1)" src="https://example.invalid/a.png" email="x@example.invalid"]' );
	$t->expect( false === strpos( $html, 'onerror' ) && false === strpos( $html, 'example.invalid/a.png' ) && $local === $src( $html ), 'unknown attributes are ignored' );

	// Outside a post, blocked users, avatars off.
	$GLOBALS['post'] = null;
	$t->expect( '' === do_shortcode( '[author_or_user_image]' ), 'outside a post with no user it shows nothing' );
	$t->expect( $local === $src( do_shortcode( '[author_or_user_image user="' . $maya->ID . '"]' ) ), 'outside a post a named user still works' );
	$t->store->set_blocked( $maya->ID, true );
	$html = $in_post( $posts[0], '[author_or_user_image]' );
	$t->expect( 1 === substr_count( $html, '<img' ) && false === strpos( $html, basename( $local ) ), 'a blocked user shows the usual WordPress avatar, not the deleted image' );
	$t->store->set_blocked( $maya->ID, false );
	update_option( 'show_avatars', 0 );
	$t->expect( '' === $in_post( $posts[0], '[author_or_user_image]' ), 'it shows nothing when avatars are turned off in Settings > Discussion' );
	update_option( 'show_avatars', 1 );

	// The upload form detection is not confused by the display shortcode.
	$t->expect( ! Front_End::content_has_form( 'a [author_or_user_image] b' ) && Front_End::content_has_form( 'a [author_or_user_image_upload] b' ), 'a page with only the display shortcode is not treated as an upload form page' );
	$both = do_shortcode( '[author_or_user_image user="' . $plain->ID . '"]|[author_or_user_image_upload]' );
	$t->expect( 1 === substr_count( explode( '|', $both )[0], '<img' ) && false === strpos( explode( '|', $both )[0], '<form' ) && '' !== explode( '|', $both, 2 )[1], 'both shortcodes render side by side' );

	if ( is_multisite() ) {
		$outsider = $t->user();
		remove_user_from_blog( $outsider->ID, get_current_blog_id() );
		$t->expect( '' === do_shortcode( '[author_or_user_image user="' . $outsider->ID . '"]' ), 'a network user who is not a member of this site shows nothing' );
	}
} finally {
	$GLOBALS['post'] = $saved_post;
	foreach ( $posts as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	$t->cleanup();
}
$t->finish();
