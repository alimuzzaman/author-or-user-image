<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.7.6.
/**
 * 3.7.6 integration tests: the search box on the Users > Avatar Management tables.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-376.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Admin;

require_once __DIR__ . '/fixture-release.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$t   = new ZMAI_Release_Fixture( 'zmai376' );
$die = static function () {
	return static function ( $message ) {
		throw new RuntimeException( 'wp_die: ' . ( is_scalar( $message ) ? $message : 'error' ) );
	};
};
add_filter( 'wp_die_handler', $die );
$saved_get = $_GET;
try {
	$admin_user = $t->user( 'administrator' );
	$editor     = $t->user( 'editor' );
	$a          = $t->user();
	$b          = $t->user();
	$plain      = $t->user();
	$blocked    = $t->user();
	$tag        = 'q' . substr( md5( wp_generate_uuid4() ), 0, 10 );
	wp_update_user( array( 'ID' => $a->ID, 'display_name' => 'Zofia ' . $tag . ' Quill' ) );
	$image = $t->png( 'a.png' );
	$ida   = $t->store->save_local_file( $image, $a->ID );
	$idb   = $t->store->save_local_file( $image, $b->ID );
	if ( ! $t->expect( is_int( $ida ) && is_int( $idb ), 'two users have an avatar to start with' ) ) {
		throw new RuntimeException( 'Fixture avatars could not be stored.' );
	}
	$t->store->set_blocked( $blocked->ID, true );
	$admin = new Admin( $t->store );
	$page  = static function ( array $get ) use ( $admin ) {
		$_GET = array_merge( array( 'page' => 'author-or-user-image-manage' ), $get );
		ob_start();
		try {
			$admin->render_management_page();
			return (string) ob_get_clean();
		} catch ( RuntimeException $e ) {
			ob_end_clean();
			return $e->getMessage();
		}
	};
	$has = static function ( $html, $user ) {
		return false !== strpos( $html, 'id="user-' . $user->ID . '"' );
	};

	wp_set_current_user( $admin_user->ID );

	// The form.
	$html = $page( array() );
	$t->expect( $has( $html, $a ) && $has( $html, $b ) && ! $has( $html, $plain ), 'without a search the table lists the users who have an avatar' );
	$t->expect( 1 === preg_match( '#<form method="get" action="[^"]*users\.php"[^>]*>\s*<input type="hidden" name="page" value="author-or-user-image-manage">\s*<input type="hidden" name="tab" value="images">#', $html ) && false !== strpos( $html, 'type="search" id="zmai-user-search-input" name="s" value=""' ), 'the table has a search form that returns to the same screen and tab' );
	$t->expect( false !== strpos( $html, '<label class="screen-reader-text" for="zmai-user-search-input">Search users</label>' ) && false === strpos( $html, 'zmai-search-summary' ), 'the search field has a label, and no search summary shows without a search' );
	$t->expect( strpos( $html, 'class="zmai-user-search"' ) < strpos( $html, 'name="action" value="zmai_manage_users"' ) && 1 === preg_match( '#</form>\s*<form method="post"#', $html ), 'the search form is not nested in the bulk action form' );

	// Matching.
	$html = $page( array( 's' => substr( $a->user_login, 9, 20 ) ) );
	$t->expect( $has( $html, $a ) && ! $has( $html, $b ), 'part of a login finds that user only' );
	$html = $page( array( 's' => strtoupper( $b->user_login ) . '@EXAMPLE' ) );
	$t->expect( $has( $html, $b ) && ! $has( $html, $a ), 'part of an email address finds the user, in any letter case' );
	$html = $page( array( 's' => 'Zofia ' . $tag ) );
	$t->expect( $has( $html, $a ) && ! $has( $html, $b ) && false !== strpos( $html, 'value="Zofia ' . $tag . '"' ) && false !== strpos( $html, 'Search results for: Zofia ' . $tag ), 'part of a display name finds the user, and the search text stays in the field' );
	$t->expect( 1 === preg_match( '#class="zmai-search-summary">.*?<a href="([^"]+)">Show all</a>#s', $html, $m ) && false === strpos( $m[1], 's=' ) && false !== strpos( $m[1], 'tab=images' ), 'a "Show all" link drops the search' );
	$html = $page( array( 's' => $plain->user_login ) );
	$t->expect( ! $has( $html, $plain ) && false !== strpos( $html, 'No users match your search.' ) && false === strpos( $html, 'No user images were found.' ), 'a search does not list a user without an avatar, and says nothing matched' );

	// Input handling.
	$html = $page( array( 's' => '*' ) );
	$t->expect( $has( $html, $a ) && $has( $html, $b ) && false === strpos( $html, 'zmai-search-summary' ), 'an asterisk alone is not a search' );
	// Review round 2: an asterisk inside the text is matched as typed; only the ends are trimmed.
	wp_update_user( array( 'ID' => $b->ID, 'display_name' => 'Star*' . $tag . ' Bell' ) );
	$html = $page( array( 's' => 'Star*' . $tag ) );
	$t->expect( $has( $html, $b ) && ! $has( $html, $a ) && false !== strpos( $html, 'value="Star*' . $tag . '"' ), 'an asterisk inside the search text is matched as an asterisk' );
	$html = $page( array( 's' => 'Star' . $tag ) );
	$t->expect( ! $has( $html, $b ), 'the same text without the asterisk does not match' );
	$html = $page( array( 's' => '** Star*' . $tag . ' *' ) );
	$t->expect( $has( $html, $b ) && false !== strpos( $html, 'value="Star*' . $tag . '"' ), 'asterisks at the ends are dropped' );
	$html = $page( array( 's' => '%' ) );
	$t->expect( ! $has( $html, $a ) && ! $has( $html, $b ), 'a percent sign is matched as text, not as a wildcard' );
	$html = $page( array( 's' => '_' ) );
	$t->expect( ! $has( $html, $a ) && ! $has( $html, $b ), 'an underscore is matched as text, not as a wildcard' );
	$html = $page( array( 's' => wp_slash( 'x" onfocus="alert(1)<script>alert(2)</script>' ) ) );
	$t->expect( false === strpos( $html, 'onfocus="alert' ) && false === strpos( $html, '<script>alert(2)' ) && false !== strpos( $html, 'value="x&quot; onfocus=&quot;alert(1)' ), 'search text is escaped where it is shown' );
	// Review round 1: a percent sign followed by two hex digits is part of the search.
	$html = $page( array( 's' => '50%ab ' . $tag ) );
	$t->expect( false !== strpos( $html, 'value="50%ab ' . $tag . '"' ) && false !== strpos( $html, 'Search results for: 50%ab ' . $tag ), 'a percent sign followed by two hex digits stays in the search text that is shown back' );
	$html = $page( array( 's' => str_repeat( 'ż', 120 ) ) );
	$t->expect( false !== strpos( $html, 'value="' . str_repeat( 'ż', 100 ) . '"' ) && false === strpos( $html, str_repeat( 'ż', 101 ) ), 'long text in another script is cut at a character, not in the middle of one' );
	$html = $page( array( 's' => "Zofia\n\t  " . $tag ) );
	$t->expect( $has( $html, $a ) && false !== strpos( $html, 'value="Zofia ' . $tag . '"' ), 'line breaks and runs of spaces in the search text become one space' );
	$html = $page( array( 's' => array( $a->user_login ) ) );
	$t->expect( $has( $html, $a ) && $has( $html, $b ) && false === strpos( $html, 'zmai-search-summary' ), 'a search sent as a list is ignored' );
	$html = $page( array( 's' => str_repeat( 'k', 300 ) ) );
	$t->expect( false !== strpos( $html, 'value="' . str_repeat( 'k', 100 ) . '"' ) && false === strpos( $html, str_repeat( 'k', 101 ) ), 'search text is cut to 100 characters' );
	$html = $page( array( 's' => "  \t " ) );
	$t->expect( $has( $html, $a ) && false === strpos( $html, 'zmai-search-summary' ), 'blank search text is not a search' );

	// The blocked tab.
	$html = $page( array( 'tab' => 'blocked' ) );
	$t->expect( $has( $html, $blocked ) && ! $has( $html, $a ) && false !== strpos( $html, 'name="tab" value="blocked"' ), 'the blocked tab has the search form too' );
	$html = $page( array( 'tab' => 'blocked', 's' => $blocked->user_login ) );
	$t->expect( $has( $html, $blocked ), 'a search on the blocked tab finds a blocked user' );
	$html = $page( array( 'tab' => 'blocked', 's' => $a->user_login ) );
	$t->expect( ! $has( $html, $a ) && false !== strpos( $html, 'No users match your search.' ) && false === strpos( $html, 'No users are blocked.' ), 'a search on the blocked tab does not list a user who is not blocked' );
	$html = $page( array( 'tab' => 'settings', 's' => $a->user_login ) );
	$t->expect( false === strpos( $html, 'zmai-user-search' ), 'the settings tab has no search form' );

	// Page links keep the search.
	$many = array();
	for ( $i = 0; $i < 52; $i++ ) {
		$u      = $t->user();
		$many[] = $u;
		wp_update_user( array( 'ID' => $u->ID, 'display_name' => sprintf( 'Pat %s %02d', $tag, $i ) ) );
		update_user_meta( $u->ID, AuthorOrUserImage\Image_Store::user_meta_key( AuthorOrUserImage\Image_Store::BLOCKED_META ), 1 );
	}
	$html = $page( array( 'tab' => 'blocked', 's' => 'Pat ' . $tag ) );
	$t->expect( 50 === substr_count( $html, 'name="user_ids[]"' ) && $has( $html, $many[0] ) && ! $has( $html, $many[51] ), 'a search with more than 50 matches shows the first 50' );
	$ok = 1 === preg_match( '#<a class="page-numbers" href="([^"]+)">2</a>#', $html, $m );
	$q  = array();
	wp_parse_str( (string) wp_parse_url( html_entity_decode( $ok ? $m[1] : '' ), PHP_URL_QUERY ), $q );
	$t->expect( $ok && 'Pat ' . $tag === ( $q['s'] ?? '' ) && '2' === ( $q['paged'] ?? '' ) && 'blocked' === ( $q['tab'] ?? '' ) && 'author-or-user-image-manage' === ( $q['page'] ?? '' ), 'the link to page 2 keeps the search, the tab and the screen' );
	$html = $page( array( 'tab' => 'blocked', 's' => 'Pat ' . $tag, 'paged' => '2' ) );
	$t->expect( 2 === substr_count( $html, 'name="user_ids[]"' ) && $has( $html, $many[51] ) && ! $has( $html, $many[0] ), 'page 2 of a search shows the rest' );
	$html = $page( array( 'tab' => 'blocked', 's' => sprintf( 'Pat %s 07', $tag ) ) );
	$t->expect( 1 === substr_count( $html, 'name="user_ids[]"' ) && $has( $html, $many[7] ) && false === strpos( $html, 'class="page-numbers"' ), 'a narrow search has no page links' );

	// Access.
	wp_set_current_user( $editor->ID );
	$html = $page( array( 's' => $a->user_login ) );
	$t->expect( 0 === strpos( $html, 'wp_die:' ) && ! $has( $html, $a ), 'an editor still cannot open the screen' );
} finally {
	$_GET = $saved_get;
	remove_filter( 'wp_die_handler', $die );
	$t->cleanup();
}
$t->finish();
