<?php
// phpcs:ignoreFile -- Disposable WP-CLI fixture builder for the browser tests.
/**
 * Build the browser-test fixture on a marked, disposable, single-site install.
 *
 * wp --path=<disposable> eval-file <plugin>/tests/e2e/fixture-setup.php <absolute E2E_ARTIFACT_DIR>
 *
 * Creates the three synthetic users, the posts the specs open, and a must-use
 * helper plugin, then writes fixture.json and front-fixture.json to the artifact
 * directory. Run it once on a fresh site. The password is the public fixture
 * password from README.md and must never be used anywhere else.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! is_file( ABSPATH . '.zmai-test-instance' ) || is_multisite() ) {
	throw new RuntimeException( 'Use only a disposable local single-site WordPress test instance.' );
}
$dir = isset( $args[0] ) ? realpath( $args[0] ) : false;
if ( ! $dir || ! is_dir( $dir ) || 0 === strpos( $dir, realpath( ABSPATH ) ) ) {
	throw new RuntimeException( 'Pass an existing artifact directory outside the WordPress install.' );
}
if ( username_exists( 'mayachen' ) ) {
	throw new RuntimeException( 'The fixture already exists. Start from a fresh site.' );
}

$helper = <<<'PHP'
<?php
// Browser-test helpers for the disposable fixture. Test infrastructure, not plugin code.
add_shortcode(
	'aoui_e2e_author',
	static function () {
		return '<div class="aoui-e2e-author-card">' . get_avatar( get_the_author_meta( 'ID' ), 96 ) . '</div>';
	}
);
add_filter( 'pre_wp_mail', '__return_false' );
add_filter(
	'pre_http_request',
	static function () {
		return new WP_Error( 'aoui_e2e_blocked', 'Outbound HTTP is blocked on the browser-test fixture.' );
	}
);
PHP;
wp_mkdir_p( WPMU_PLUGIN_DIR );
if ( false === file_put_contents( WPMU_PLUGIN_DIR . '/aoui-e2e.php', $helper . "\n" ) ) {
	throw new RuntimeException( 'Could not write the must-use helper.' );
}

$make_user = static function ( $login, $first, $last, $role ) {
	$id = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_pass'    => 'Local-avatar-demo-2026!',
			'user_email'   => $login . '@example.invalid',
			'first_name'   => $first,
			'last_name'    => $last,
			'display_name' => $first . ' ' . $last,
			'role'         => $role,
		)
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'Could not create ' . $login . ': ' . $id->get_error_message() );
	}
	return (int) $id;
};
$make_post = static function ( array $post ) {
	$id = wp_insert_post( $post + array( 'post_status' => 'publish' ), true );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'Could not create a fixture post: ' . $id->get_error_message() );
	}
	return (int) $id;
};

$maya   = $make_user( 'mayachen', 'Maya', 'Chen', 'subscriber' );
$morgan = $make_user( 'morganreed', 'Morgan', 'Reed', 'administrator' );
$riley  = $make_user( 'rileyfront', 'Riley', 'Front', 'subscriber' );

update_option( 'show_avatars', 1 );
update_option( 'default_comment_status', 'open' );

// avatar.spec.js: get_avatar() in a shortcode card and in the theme's comment template.
$post = $make_post(
	array(
		'post_title'     => 'Local avatars on this site',
		'post_author'    => $maya,
		'comment_status' => 'open',
		'post_content'   => "<!-- wp:paragraph --><p>Fixture post for avatar output.</p><!-- /wp:paragraph -->\n<!-- wp:shortcode -->[aoui_e2e_author]<!-- /wp:shortcode -->",
	)
);
wp_insert_comment(
	array(
		'comment_post_ID'      => $post,
		'user_id'              => $maya,
		'comment_author'       => 'Maya Chen',
		'comment_author_email' => 'mayachen@example.invalid',
		'comment_content'      => 'A comment from the fixture subscriber.',
		'comment_approved'     => 1,
	)
);

// front-end.spec.js: one post with the upload block and one page with two shortcodes.
$form_post = $make_post(
	array(
		'post_title'   => 'Manage your avatar',
		'post_author'  => $morgan,
		'post_content' => '<!-- wp:author-or-user-image/avatar-upload /-->',
	)
);
$form_page = $make_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Two avatar forms',
		'post_author'  => $morgan,
		'post_content' => "<!-- wp:shortcode -->[author_or_user_image_upload]<!-- /wp:shortcode -->\n<!-- wp:shortcode -->[author_or_user_image_upload]<!-- /wp:shortcode -->",
	)
);

$written = file_put_contents(
	$dir . '/fixture.json',
	wp_json_encode(
		array(
			'post'       => array( 'id' => $post ),
			'subscriber' => array( 'id' => $maya ),
			'admin'      => array( 'id' => $morgan ),
		)
	) . "\n"
) && file_put_contents(
	$dir . '/front-fixture.json',
	wp_json_encode(
		array(
			'user'  => $riley,
			'post'  => $form_post,
			'page'  => $form_page,
			'login' => 'rileyfront',
		)
	) . "\n"
);
if ( ! $written ) {
	throw new RuntimeException( 'Could not write the fixture JSON files.' );
}
echo "PREPARED browser fixture: users $maya, $morgan, $riley; posts $post, $form_post; page $form_page\n";
