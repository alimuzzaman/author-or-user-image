<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.3.0 features and bug fixes.
/**
 * Comprehensive 3.3.0 integration tests covering all 3 bug fixes, 4 improvements, and 4 new features.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-330.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Admin;
use AuthorOrUserImage\Front_End;
use AuthorOrUserImage\Image_Processor;
use AuthorOrUserImage\Image_Store;
use AuthorOrUserImage\Local_Fallback;
use AuthorOrUserImage\Migration;
use AuthorOrUserImage\Plugin;
use AuthorOrUserImage\REST_API;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! is_file( ABSPATH . '.zmai-test-instance' ) ) {
	throw new RuntimeException( 'Use only a disposable local WordPress test instance.' );
}

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once __DIR__ . '/migration-upload-transport.php';

$zmai_330_checks   = 0;
$zmai_330_failures = array();

$expect = static function ( $condition, $label ) use ( &$zmai_330_checks, &$zmai_330_failures ) {
	++$zmai_330_checks;
	if ( ! $condition ) {
		$zmai_330_failures[] = $label;
	}
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
};

$store    = new Image_Store();
$fallback = new Local_Fallback( $store );
$uploads  = wp_upload_dir();
wp_mkdir_p( $uploads['path'] );

$created_users       = array();
$created_attachments = array();
$created_posts       = array();
$temp_files          = array();
$old_size            = $store->get_size();
$old_local_mode      = get_option( Local_Fallback::OPTION, null );
$old_role_defaults   = get_option( Image_Store::ROLE_DEFAULTS_OPTION, null );
$old_default         = get_option( Image_Store::DEFAULT_OPTION, null );
$old_policy          = get_option( 'zmai_upload_policy', null );

$make_user = static function ( $role, $display_name ) use ( &$created_users ) {
	$login = 'zmai330-' . wp_generate_uuid4();
	$uid   = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_email'   => $login . '@example.invalid',
			'user_pass'    => 'public-local-test-fixture',
			'display_name' => $display_name,
			'role'         => $role,
		)
	);
	if ( is_wp_error( $uid ) ) {
		throw new RuntimeException( 'Failed to create user: ' . $uid->get_error_message() );
	}
	$created_users[] = (int) $uid;
	return (int) $uid;
};

$make_split_png = static function ( $w, $h ) use ( $uploads, &$temp_files ) {
	$path = $uploads['path'] . '/zmai330-split-' . wp_generate_uuid4() . '.png';
	$img  = imagecreatetruecolor( $w, $h );
	$red  = imagecolorallocate( $img, 220, 20, 20 );
	$blue = imagecolorallocate( $img, 20, 20, 220 );
	imagefilledrectangle( $img, 0, 0, (int) floor( $w / 2 ) - 1, $h - 1, $red );
	imagefilledrectangle( $img, (int) floor( $w / 2 ), 0, $w - 1, $h - 1, $blue );
	imagepng( $img, $path );
	if ( PHP_VERSION_ID < 80000 ) {
		imagedestroy( $img );
	}
	$temp_files[] = $path;
	return $path;
};

$make_center_green_png = static function ( $side ) use ( $uploads, &$temp_files ) {
	$path  = $uploads['path'] . '/zmai330-center-' . wp_generate_uuid4() . '.png';
	$img   = imagecreatetruecolor( $side, $side );
	$red   = imagecolorallocate( $img, 220, 20, 20 );
	$green = imagecolorallocate( $img, 20, 200, 20 );
	imagefill( $img, 0, 0, $red );
	$q = (int) floor( $side / 4 );
	imagefilledrectangle( $img, $q, $q, $side - $q - 1, $side - $q - 1, $green );
	imagepng( $img, $path );
	if ( PHP_VERSION_ID < 80000 ) {
		imagedestroy( $img );
	}
	$temp_files[] = $path;
	return $path;
};

$pixel_rgb = static function ( $png_path, $x, $y ) {
	$img = imagecreatefrompng( $png_path );
	$rgb = imagecolorsforindex( $img, imagecolorat( $img, $x, $y ) );
	if ( PHP_VERSION_ID < 80000 ) {
		imagedestroy( $img );
	}
	return $rgb;
};

try {
	wp_set_current_user( 1 );
	delete_option( 'zmai_upload_policy' );
	$store->update_size( 150 );

	// =========================================================================
	// BUG 1: No global zmai-avatar size for unrelated uploads; clean avatar uploads.
	// =========================================================================
	$expect( ! has_image_size( 'zmai-avatar' ), 'Bug 1: zmai-avatar is not registered globally on init' );

	$regular_file = $make_split_png( 600, 400 );
	$regular_id   = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => 'Unrelated post image',
			'post_status'    => 'inherit',
		),
		$regular_file
	);
	$created_attachments[] = $regular_id;
	$regular_meta          = wp_generate_attachment_metadata( $regular_id, $regular_file );
	wp_update_attachment_metadata( $regular_id, $regular_meta );
	$expect(
		is_array( $regular_meta ) && ! isset( $regular_meta['sizes']['zmai-avatar'] ) && ! isset( $regular_meta['sizes']['zmai-avatar-2x'] ),
		'Bug 1: unrelated Media Library upload receives no zmai-avatar or zmai-avatar-2x crops'
	);

	// =========================================================================
	// BUG 2: High-DPI 2x square generation & selection without falling back to full/rectangle.
	// =========================================================================
	$u_retina  = $make_user( 'subscriber', 'Retina Tester' );
	$src_600   = $make_split_png( 600, 400 );
	$up_copy   = $uploads['path'] . '/zmai330-up-' . wp_generate_uuid4() . '.png';
	copy( $src_600, $up_copy );
	$temp_files[]      = $up_copy;
	$_FILES['u_av']    = array(
		'name'     => 'retina.png',
		'tmp_name' => $up_copy,
		'size'     => filesize( $up_copy ),
		'error'    => UPLOAD_ERR_OK,
	);
	$att_retina = $store->save_upload( 'u_av', $u_retina, true );
	$expect( is_int( $att_retina ) && $att_retina > 0, 'Bug 2: upload 600x400 avatar succeeds' );
	$meta_retina = wp_get_attachment_metadata( $att_retina, true );
	$expect(
		isset( $meta_retina['sizes']['zmai-avatar'], $meta_retina['sizes']['zmai-avatar-2x'] )
		&& 150 === (int) $meta_retina['sizes']['zmai-avatar']['width']
		&& 300 === (int) $meta_retina['sizes']['zmai-avatar-2x']['width']
		&& ! isset( $meta_retina['sizes']['thumbnail'] )
		&& ! isset( $meta_retina['sizes']['medium'] ),
		'Bug 1 & 2: avatar gets 150px 1x and 300px 2x squares with zero unused core subsizes'
	);
	$url_96  = $store->get_url( $u_retina, 96, false );
	$url_192 = $store->get_url( $u_retina, 192, false );
	$expect(
		'' !== $url_96 && '' !== $url_192 && $url_96 !== $url_192
		&& basename( $meta_retina['sizes']['zmai-avatar']['file'] ) === basename( wp_parse_url( $url_96, PHP_URL_PATH ) )
		&& basename( $meta_retina['sizes']['zmai-avatar-2x']['file'] ) === basename( wp_parse_url( $url_192, PHP_URL_PATH ) ),
		'Bug 2: 96px uses 1x square and 192px retina request uses 2x square'
	);
	$avatar_html = get_avatar( $u_retina, 96 );
	$expect(
		false !== strpos( $avatar_html, $url_96 ) && false !== strpos( $avatar_html, $url_192 ),
		'Bug 2: get_avatar() renders distinct 1x src and 2x srcset URLs'
	);

	// 600x600 square original at size 150 must serve 300px 2x (NOT 600px full original).
	$u_sq    = $make_user( 'subscriber', 'Square Original' );
	$src_sq  = $make_center_green_png( 600 );
	$sq_copy = $uploads['path'] . '/zmai330-sq-' . wp_generate_uuid4() . '.png';
	copy( $src_sq, $sq_copy );
	$temp_files[]   = $sq_copy;
	$_FILES['u_sq'] = array(
		'name'     => 'square.png',
		'tmp_name' => $sq_copy,
		'size'     => filesize( $sq_copy ),
		'error'    => UPLOAD_ERR_OK,
	);
	$att_sq  = $store->save_upload( 'u_sq', $u_sq, true );
	$meta_sq = wp_get_attachment_metadata( $att_sq, true );
	$url_512 = $store->get_url( $u_sq, 512, false );
	$expect(
		is_int( $att_sq ) && basename( $meta_sq['sizes']['zmai-avatar-2x']['file'] ) === basename( wp_parse_url( $url_512, PHP_URL_PATH ) ),
		'Bug 2: large 512px request uses 2x square derivative rather than raw full original'
	);

	// =========================================================================
	// BUG 3: Legacy directory cache & migration retry preservation.
	// =========================================================================
	$legacy_dir = WP_CONTENT_DIR . '/uploads/author-image';
	$had_legacy = is_dir( $legacy_dir );
	if ( ! $had_legacy ) {
		Image_Store::reset_request_cache();
		$expect( false === $store->has_legacy_directory(), 'Bug 3: absent legacy dir detected and cached' );
		update_option( Image_Store::MIGRATION_RETRY_OPTION, 1, false );
		$mig_method = new ReflectionMethod( Migration::class, 'migrate_legacy_images' );
		if ( PHP_VERSION_ID < 80100 ) {
			$mig_method->setAccessible( true );
		}
		$mig_done = $mig_method->invoke( new Migration( $store ) );
		$expect( false === $mig_done && false === get_option( Image_Store::MIGRATION_RETRY_OPTION, false ), 'Bug 3: absent legacy dir still respects MIGRATION_RETRY_OPTION' );
	} else {
		$expect( true === $store->has_legacy_directory(), 'Bug 3: existing legacy dir detected' );
	}

	// =========================================================================
	// IMPROVEMENT 4: Media Library hiding (Grid AJAX, List, REST) + filter opt-in.
	// =========================================================================
	$plugin     = Plugin::instance();
	$orig_mq    = array( 'relation' => 'OR', array( 'key' => 'custom_a', 'value' => '1' ), array( 'key' => 'custom_b', 'value' => '2' ) );
	$ajax_args  = $plugin->filter_ajax_media_library( array( 'meta_query' => $orig_mq ) );
	$expect(
		isset( $ajax_args['meta_query']['relation'] ) && 'AND' === $ajax_args['meta_query']['relation']
		&& $orig_mq === $ajax_args['meta_query'][0]
		&& Image_Store::ATTACHMENT_OWNER_META === $ajax_args['meta_query'][1]['key']
		&& 'NOT EXISTS' === $ajax_args['meta_query'][1]['compare'],
		'Imp 4: ajax_query_attachments_args wraps existing OR meta_query safely under AND'
	);

	$hidden_query = new WP_Query(
		$plugin->filter_ajax_media_library(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'post__in'       => array( $regular_id, $att_retina ),
			)
		)
	);
	$expect(
		in_array( $regular_id, $hidden_query->posts, true ) && ! in_array( $att_retina, $hidden_query->posts, true ),
		'Imp 4: plugin-owned avatar is excluded from Media Library query while regular image stays visible'
	);

	add_filter( 'zmai_show_avatars_in_media_library', '__return_true' );
	$shown_args = $plugin->filter_ajax_media_library( array( 'post_type' => 'attachment' ) );
	$expect( ! isset( $shown_args['meta_query'] ), 'Imp 4: zmai_show_avatars_in_media_library filter restores Media Library visibility' );

	// Anonymous REST /wp/v2/media collection STILL hides avatars even when filter is true!
	wp_set_current_user( 0 );
	$rest_anon = $plugin->filter_rest_media_library( array(), new WP_REST_Request( 'GET', '/wp/v2/media' ) );
	$expect( isset( $rest_anon['meta_query'] ), 'Imp 4: anonymous /wp/v2/media collection always hides avatar attachments' );
	$rest_inc_req = new WP_REST_Request( 'GET', '/wp/v2/media' );
	$rest_inc_req->set_param( 'include', array( $att_retina ) );
	$rest_inc = $plugin->filter_rest_media_library( array(), $rest_inc_req );
	$expect( ! isset( $rest_inc['meta_query'] ), 'Imp 4: explicit include= param in /wp/v2/media is preserved' );
	remove_filter( 'zmai_show_avatars_in_media_library', '__return_true' );
	wp_set_current_user( 1 );

	// =========================================================================
	// FEATURE 9: Focal-point & zoom crop validation and pixel-verified crops.
	// =========================================================================
	$expect( null === Image_Processor::parse_crop( '', '', '' ), 'Feature 9: empty crop fields parse as null' );
	$expect( null === Image_Processor::parse_crop( '0.5', '0.5', '1.0' ), 'Feature 9: exact center default parses as null' );
	$expect( is_wp_error( Image_Processor::parse_crop( '0.2', '', '1.0' ) ), 'Feature 9: partial crop triple is rejected' );
	$expect( is_wp_error( Image_Processor::parse_crop( '1e500', '0.5', '1.0' ) ), 'Feature 9: scientific notation overflow is rejected' );
	$expect( is_wp_error( Image_Processor::parse_crop( array( '0.5' ), '0.5', '1.0' ) ), 'Feature 9: array crop input is rejected' );
	$expect( is_wp_error( Image_Processor::parse_crop( '0.5', '0.5', '4.0' ) ), 'Feature 9: zoom > 3.0 is rejected' );

	$left_crop  = Image_Processor::parse_crop( '0.1', '0.5', '1.0' );
	$right_crop = Image_Processor::parse_crop( '0.9', '0.5', '1.0' );
	$zoom_crop  = Image_Processor::parse_crop( '0.5', '0.5', '2.0' );
	$expect( is_array( $left_crop ) && 0.1 === $left_crop['x'], 'Feature 9: valid left crop parsed cleanly' );

	$sq_left  = Image_Processor::create_square( $src_600, 100, $left_crop );
	$sq_right = Image_Processor::create_square( $src_600, 100, $right_crop );
	$sq_zoom  = Image_Processor::create_square( $src_sq, 100, $zoom_crop );
	$expect( ! is_wp_error( $sq_left ) && ! is_wp_error( $sq_right ) && ! is_wp_error( $sq_zoom ), 'Feature 9: custom left, right, and zoomed squares succeed' );
	if ( ! is_wp_error( $sq_left ) && ! is_wp_error( $sq_right ) && ! is_wp_error( $sq_zoom ) ) {
		$temp_files[] = $sq_left['path'];
		$temp_files[] = $sq_right['path'];
		$temp_files[] = $sq_zoom['path'];
		$px_left  = $pixel_rgb( $sq_left['path'], 10, 50 );
		$px_right = $pixel_rgb( $sq_right['path'], 90, 50 );
		$px_zoom  = $pixel_rgb( $sq_zoom['path'], 5, 5 );
		$expect( $px_left['red'] > 180 && $px_left['blue'] < 50, 'Feature 9: left focal point crops red left region' );
		$expect( $px_right['blue'] > 180 && $px_right['red'] < 50, 'Feature 9: right focal point crops blue right region' );
		$expect( $px_zoom['green'] > 160 && $px_zoom['red'] < 50, 'Feature 9: 2x zoom crops inner green square' );
	}

	// Upload with left crop and verify _zmai_avatar_crop persistence + regeneration preservation!
	$u_crop    = $make_user( 'subscriber', 'Crop User' );
	$crop_copy = $uploads['path'] . '/zmai330-crop-' . wp_generate_uuid4() . '.png';
	copy( $src_600, $crop_copy );
	$temp_files[]     = $crop_copy;
	$_FILES['u_crop'] = array(
		'name'     => 'crop.png',
		'tmp_name' => $crop_copy,
		'size'     => filesize( $crop_copy ),
		'error'    => UPLOAD_ERR_OK,
	);
	$att_crop = $store->save_upload( 'u_crop', $u_crop, true, $left_crop );
	$expect( is_int( $att_crop ) && $left_crop === get_post_meta( $att_crop, Image_Store::CROP_META, true ), 'Feature 9: custom crop saved on attachment metadata' );

	// =========================================================================
	// IMPROVEMENT 5: Safe regeneration + shared thumbnail protection + CLI --user-ids.
	// =========================================================================
	$store->update_size( 200 );
	$dry = $store->regenerate_avatar( $u_crop, false, true );
	$expect( is_array( $dry ) && 'would_regenerate' === $dry['status'], 'Imp 5: dry-run detects size change without mutating' );

	// Simulate pre-3.3.0 shared filename between thumbnail and zmai-avatar!
	$crop_meta      = wp_get_attachment_metadata( $att_crop, true );
	$shared_file    = $crop_meta['sizes']['zmai-avatar']['file'];
	$shared_path    = dirname( get_attached_file( $att_crop, true ) ) . '/' . $shared_file;
	$old_2x_file    = $crop_meta['sizes']['zmai-avatar-2x']['file'];
	$old_2x_path    = dirname( get_attached_file( $att_crop, true ) ) . '/' . $old_2x_file;
	$crop_meta['sizes']['thumbnail'] = $crop_meta['sizes']['zmai-avatar'];
	wp_update_attachment_metadata( $att_crop, $crop_meta );

	$regen = $store->regenerate_avatar( $u_crop, false, false );
	$new_meta = wp_get_attachment_metadata( $att_crop, true );
	$new_1x_path = dirname( get_attached_file( $att_crop, true ) ) . '/' . ( $new_meta['sizes']['zmai-avatar']['file'] ?? '' );
	$expect(
		is_array( $regen ) && 'regenerated' === $regen['status']
		&& 200 === (int) ( $new_meta['sizes']['zmai-avatar']['width'] ?? 0 )
		&& 400 === (int) ( $new_meta['sizes']['zmai-avatar-2x']['width'] ?? 0 )
		&& is_file( $shared_path )
		&& ! is_file( $old_2x_path ),
		'Imp 5: regenerate builds 200/400 squares, deletes unreferenced old 2x, and preserves shared thumbnail file'
	);
	$regen_px = $pixel_rgb( $new_1x_path, 10, 100 );
	$expect( $regen_px['red'] > 180 && $regen_px['blue'] < 50, 'Imp 5: regenerate preserves saved focal-point crop pixels' );

	$skip_again = $store->regenerate_avatar( $u_crop, false, false );
	$expect( is_array( $skip_again ) && 'skipped' === $skip_again['status'], 'Imp 5: second regenerate skips already-matching avatar' );

	// CLI test via real subprocess for --user-ids (no WP-CLI --user global flag collision!).
	$repo_root = defined( 'ZMAI_TEST_CANDIDATE' ) ? ZMAI_TEST_CANDIDATE : dirname( __DIR__ );
	$bootstrap = $repo_root . '/tests/candidate-bootstrap.php';
	$run_cli   = static function ( array $subargs ) use ( $bootstrap ) {
		$cmd  = array_merge( array( PHP_BINARY, '/usr/local/bin/wp', '--path=' . ABSPATH, '--require=' . $bootstrap ), $subargs );
		$proc = proc_open( $cmd, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, ABSPATH );
		fclose( $pipes[0] );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array( 'code' => proc_close( $proc ), 'stdout' => $out, 'stderr' => $err );
	};
	$cli_one = $run_cli( array( 'zmai', 'regenerate', '--user-ids=' . $u_retina, '--dry-run', '--format=json' ) );
	$cli_dec = json_decode( $cli_one['stdout'], true );
	$expect(
		0 === $cli_one['code'] && is_array( $cli_dec ) && 1 === ( $cli_dec['inspected'] ?? 0 ) && 1 === ( $cli_dec['would_regenerate'] ?? 0 ),
		'Imp 5: wp zmai regenerate --user-ids=<id> --dry-run inspects only the targeted user'
	);
	$cli_conflict = $run_cli( array( 'zmai', 'regenerate', '--user-ids=' . $u_retina, '--default-only' ) );
	$expect( 0 !== $cli_conflict['code'], 'Imp 5: conflicting CLI scope flags fail non-zero' );
	$store->update_size( 150 );

	// =========================================================================
	// FEATURE 10: Per-role default avatars, post_author=0, precedence, locks, REST.
	// =========================================================================
	$u_editor = $make_user( 'editor', 'Editor One' );
	$u_sub    = $make_user( 'subscriber', 'Sub One' );
	$role_cp  = $uploads['path'] . '/zmai330-role-' . wp_generate_uuid4() . '.png';
	copy( $src_sq, $role_cp );
	$temp_files[]          = $role_cp;
	$_FILES['role_avatar'] = array(
		'name'     => 'editor-default.png',
		'tmp_name' => $role_cp,
		'size'     => filesize( $role_cp ),
		'error'    => UPLOAD_ERR_OK,
	);
	$role_att = $store->save_role_default_upload( 'role_avatar', 'editor' );
	$expect(
		is_int( $role_att ) && $role_att > 0
		&& 0 === (int) get_post_field( 'post_author', $role_att )
		&& $store->owns_attachment_by_owner( $role_att, 'role:editor' )
		&& 0 === $store->get_default_attachment_id(),
		'Feature 10: role default sets post_author=0, exact role:editor owner, and does not touch site default'
	);
	$expect(
		'' === $store->get_url( $u_editor, 96, false )
		&& '' !== $store->get_url( $u_editor, 96, true )
		&& $store->get_role_default_url( 'editor', 96 ) === $store->get_url( $u_editor, 96, true )
		&& '' === $store->get_url( $u_sub, 96, true ),
		'Feature 10: allow_default=false stays personal-only while allow_default=true serves matching role default'
	);

	// Inspect roles lock scope.
	$roles_lock = $store->get_lock()->acquire_lock( Image_Store::ROLES_LOCK );
	$inspected  = $store->get_lock()->inspect_locks();
	$store->get_lock()->release_lock( $roles_lock );
	$found_roles_lock = false;
	foreach ( is_array( $inspected ) ? $inspected : array() as $lk ) {
		if ( Image_Store::ROLES_LOCK === $lk['name'] && 'roles' === $lk['scope'] && 0 === $lk['owner_id'] ) {
			$found_roles_lock = true;
		}
	}
	$expect( $found_roles_lock, 'Feature 10: Lock::inspect_locks() classifies zmai_avatar_lock_roles with scope=roles and owner_id=0' );

	// REST role-defaults list + delete + body-shadowing defense.
	$rest_api = new REST_API( $store );
	$list_res = $rest_api->list_role_defaults( new WP_REST_Request( 'GET', '/author-or-user-image/v1/role-defaults' ) );
	$list_arr = $list_res->get_data();
	$editor_entry = null;
	foreach ( $list_arr as $item ) {
		if ( 'editor' === ( $item['role'] ?? '' ) ) {
			$editor_entry = $item;
		}
	}
	$expect( is_array( $editor_entry ) && $role_att === $editor_entry['attachment_id'], 'Feature 10: REST GET /role-defaults returns editor default' );

	$del_req = new WP_REST_Request( 'DELETE', '/author-or-user-image/v1/role-defaults/editor' );
	$del_req->set_url_params( array( 'role' => 'editor' ) );
	$del_req->set_body_params( array( 'role' => 'administrator' ) ); // Attempt body-param shadowing!
	$del_req->set_query_params( array( 'role' => 'administrator' ) ); // Attempt query-param shadowing!
	$del_res = $rest_api->delete_role_default_avatar( $del_req );
	$expect(
		! is_wp_error( $del_res ) && 200 === $del_res->get_status()
		&& 0 === $store->get_role_default_attachment_id( 'editor' )
		&& ! get_post( $role_att ),
		'Feature 10: REST DELETE /role-defaults/editor uses path param only and removes attachment'
	);

	// =========================================================================
	// IMPROVEMENT 6: Core Users list column, views, and users_list_table_query_args.
	// =========================================================================
	$u_blocked = $make_user( 'subscriber', 'Blocked Person' );
	$store->set_blocked( $u_blocked, true );
	$admin_ctl = new Admin( $store );
	$cols      = $admin_ctl->add_users_column( array( 'username' => 'Username' ) );
	$expect( isset( $cols['zmai_avatar_status'] ), 'Imp 6: manage_users_columns adds Local Avatar column' );
	$expect( false !== strpos( $admin_ctl->render_users_column( '', 'zmai_avatar_status', $u_retina ), 'Local' ), 'Imp 6: column shows Local for uploaded user' );
	$expect( false !== strpos( $admin_ctl->render_users_column( '', 'zmai_avatar_status', $u_blocked ), 'Blocked' ), 'Imp 6: column shows Blocked for blocked user (admin)' );
	$_GET['zmai_avatar_filter'] = 'blocked';
	$views = $admin_ctl->add_users_views( array( 'all' => '<a href="users.php" class="current" aria-current="page">All</a>' ) );
	$expect(
		isset( $views['zmai_local'], $views['zmai_blocked'] )
		&& false === strpos( $views['all'], 'class="current"' )
		&& false !== strpos( $views['zmai_blocked'], 'class="current"' ),
		'Imp 6: views_users adds avatar views and moves active class off All'
	);
	$filtered_args = $admin_ctl->filter_users_list_query( array( 'meta_query' => array( array( 'key' => 'foo', 'value' => 'bar' ) ) ) );
	$expect( isset( $filtered_args['meta_query']['relation'] ) && 'AND' === $filtered_args['meta_query']['relation'], 'Imp 6: users_list_table_query_args merges meta_query non-destructively' );
	unset( $_GET['zmai_avatar_filter'] );

	// =========================================================================
	// IMPROVEMENT 7: Synced patterns (core/block) in Front_End::content_has_form().
	// =========================================================================
	$p_form = wp_insert_post(
		array(
			'post_type'    => 'wp_block',
			'post_status'  => 'publish',
			'post_title'   => 'Pattern with upload block',
			'post_content' => '<!-- wp:author-or-user-image/avatar-upload /-->',
		)
	);
	$p_outer = wp_insert_post(
		array(
			'post_type'    => 'wp_block',
			'post_status'  => 'publish',
			'post_title'   => 'Outer pattern',
			'post_content' => '<!-- wp:group --><div><!-- wp:block {"ref":' . $p_form . '} /--></div><!-- /wp:group -->',
		)
	);
	$p_cycle_a = wp_insert_post(
		array(
			'post_type'    => 'wp_block',
			'post_status'  => 'publish',
			'post_title'   => 'Cycle A',
			'post_content' => '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->',
		)
	);
	$p_cycle_b = wp_insert_post(
		array(
			'post_type'    => 'wp_block',
			'post_status'  => 'publish',
			'post_title'   => 'Cycle B',
			'post_content' => '<!-- wp:block {"ref":' . $p_cycle_a . '} /-->',
		)
	);
	wp_update_post(
		array(
			'ID'           => $p_cycle_a,
			'post_content' => '<!-- wp:block {"ref":' . $p_cycle_b . '} /-->',
		)
	);
	$p_pw = wp_insert_post(
		array(
			'post_type'     => 'wp_block',
			'post_status'   => 'publish',
			'post_password' => 'secret',
			'post_title'    => 'Protected pattern',
			'post_content'  => '<!-- wp:author-or-user-image/avatar-upload /-->',
		)
	);
	$created_posts = array( $p_form, $p_outer, $p_cycle_a, $p_cycle_b, $p_pw );

	$expect( true === Front_End::content_has_form( '<!-- wp:block {"ref":' . $p_outer . '} /-->' ), 'Imp 7: nested synced pattern containing upload block is detected' );
	$expect( false === Front_End::content_has_form( '<!-- wp:block {"ref":' . $p_cycle_a . '} /-->' ), 'Imp 7: cyclic synced patterns terminate cleanly without false positive' );
	$expect( false === Front_End::content_has_form( '<!-- wp:block {"ref":' . $p_pw . '} /-->' ), 'Imp 7: password-protected synced pattern is skipped' );

	// =========================================================================
	// FEATURE 8: Local-only mode (default, initials, SVG REST, Gravatar blocking).
	// =========================================================================
	$expect( true === $fallback->save_mode( 'initials' ), 'Feature 8: save_mode("initials") succeeds' );
	$u_public = $make_user( 'subscriber', 'Jane Doe' );
	$u_email_display = $make_user( 'subscriber', 'private@example.invalid' );

	$av_public = get_avatar_data( $u_public, array( 'size' => 96 ) );
	$expect(
		! Local_Fallback::is_gravatar_url( $av_public['url'] )
		&& false !== strpos( $av_public['url'], 'i=JD' )
		&& false === $av_public['found_avatar'],
		'Feature 8: public display name gets JD initials SVG URL with found_avatar=false and no Gravatar'
	);

	$av_email_only = get_avatar_data( 'secret.guest@example.invalid', array( 'size' => 96 ) );
	$expect(
		! Local_Fallback::is_gravatar_url( $av_email_only['url'] )
		&& false !== strpos( $av_email_only['url'], 'default-avatar.svg' )
		&& false === strpos( $av_email_only['url'], 'secret' ),
		'Feature 8: raw email guest gets neutral silhouette SVG with zero email PII derived'
	);

	$av_email_disp = get_avatar_data( $u_email_display, array( 'size' => 96 ) );
	$expect(
		false !== strpos( $av_email_disp['url'], 'default-avatar.svg' ),
		'Feature 8: user whose display_name is an email address gets silhouette instead of leaking email initials'
	);

	$av_blank = get_avatar_data( $u_public, array( 'size' => 96, 'default' => 'blank' ) );
	$expect( false !== strpos( $av_blank['url'], 'blank.gif' ), 'Feature 8: default=blank returns local WordPress blank.gif' );

	$av_blocked = get_avatar_data( $u_blocked, array( 'size' => 96 ) );
	$expect( ! Local_Fallback::is_gravatar_url( $av_blocked['url'] ), 'Feature 8: blocked user gets local fallback, never Gravatar' );

	$av_forced = get_avatar_data( $u_retina, array( 'size' => 96, 'force_default' => true ) );
	$expect( ! Local_Fallback::is_gravatar_url( $av_forced['url'] ) && false !== strpos( $av_forced['url'], 'default-avatar.svg' ), 'Feature 8: force_default under local-only mode never calls Gravatar' );

	// REST /initials SVG output & validation & HEAD suppression.
	$svg_req = new WP_REST_Request( 'GET', '/author-or-user-image/v1/initials' );
	$svg_req->set_param( 'i', 'JD' );
	$svg_req->set_param( 'c', '3' );
	$svg_res = $rest_api->get_initials_svg( $svg_req );
	$svg_hdr = $svg_res->get_headers();
	$svg_xml = $svg_res->get_data();
	$expect(
		200 === $svg_res->get_status()
		&& 'image/svg+xml; charset=utf-8' === ( $svg_hdr['Content-Type'] ?? '' )
		&& 'nosniff' === ( $svg_hdr['X-Content-Type-Options'] ?? '' )
		&& "default-src 'none'; sandbox" === ( $svg_hdr['Content-Security-Policy'] ?? '' )
		&& false !== strpos( $svg_xml, '>JD</text>' )
		&& false === strpos( $svg_xml, 'style=' ),
		'Feature 8: /initials returns strict SVG with CSP/nosniff headers and presentation attributes only'
	);
	$expect( ! Local_Fallback::is_valid_initials( '<script>' ) && ! Local_Fallback::is_valid_color_index( '01' ) && ! Local_Fallback::is_valid_color_index( '12' ), 'Feature 8: /initials rejects XSS payloads and non-canonical color indices' );

	$head_req = new WP_REST_Request( 'HEAD', '/author-or-user-image/v1/initials' );
	$head_req->set_route( '/author-or-user-image/v1/initials' );
	ob_start();
	$head_served = $rest_api->serve_initials_svg( false, $svg_res, $head_req, rest_get_server() );
	$head_body   = ob_get_clean();
	$expect( true === $head_served && '' === $head_body, 'Feature 8: serve_initials_svg suppresses response body on HEAD' );

	// Atomic settings validation in REST API.
	$bad_settings = new WP_REST_Request( 'POST', '/author-or-user-image/v1/settings' );
	$bad_settings->set_param( 'upload_policy', array( 'mode' => 'roles', 'roles' => array( 'administrator' ) ) );
	$bad_settings->set_param( 'local_only_mode', 'bogus' );
	$bad_res = $rest_api->update_settings( $bad_settings );
	$expect(
		is_wp_error( $bad_res ) && 400 === ( $bad_res->get_error_data()['status'] ?? 0 ) && false === get_option( 'zmai_upload_policy', false ),
		'Feature 8: invalid local_only_mode fails atomically before writing upload_policy'
	);

	// =========================================================================
	// FEATURE 11: Live block preview dependency and inert REST preview markup.
	// =========================================================================
	$editor_deps = wp_scripts()->registered['zmai-avatar-upload-editor']->deps ?? array();
	$expect( in_array( 'wp-server-side-render', (array) $editor_deps, true ), 'Feature 11: editor script depends on wp-server-side-render' );

	$front = new Front_End( $store );
	if ( ! defined( 'REST_REQUEST' ) ) {
		define( 'REST_REQUEST', true );
	}
	wp_set_current_user( $u_retina );
	$preview_html = $front->render_form(
		array(
			'showPreview' => true,
			'previewSize' => 128,
			'alignment'   => 'center',
			'uploadLabel' => 'Pick Photo',
		)
	);
	$expect(
		false !== strpos( $preview_html, 'zmai-align-center' )
		&& false !== strpos( $preview_html, 'Pick Photo' )
		&& false !== strpos( $preview_html, 'zmai-avatar-preview' )
		&& false === strpos( $preview_html, '_wpnonce' )
		&& false === strpos( $preview_html, 'admin-post.php' ),
		'Feature 11: REST preview renders live form attributes without leaking nonces or admin-post action URLs'
	);
} finally {
	wp_set_current_user( 1 );
	foreach ( $created_users as $uid ) {
		$store->set_blocked( $uid, false );
		$store->delete_user_avatar( $uid );
		wp_delete_user( $uid );
	}
	foreach ( $created_attachments as $aid ) {
		wp_delete_attachment( $aid, true );
	}
	foreach ( $created_posts as $pid ) {
		wp_delete_post( $pid, true );
	}
	foreach ( $temp_files as $tf ) {
		if ( is_file( $tf ) ) {
			wp_delete_file( $tf );
		}
	}
	$store->update_size( $old_size );
	if ( null === $old_local_mode ) {
		delete_option( Local_Fallback::OPTION );
	} else {
		update_option( Local_Fallback::OPTION, $old_local_mode, false );
	}
	if ( null === $old_role_defaults ) {
		delete_option( Image_Store::ROLE_DEFAULTS_OPTION );
	} else {
		update_option( Image_Store::ROLE_DEFAULTS_OPTION, $old_role_defaults, false );
	}
	if ( null === $old_default ) {
		delete_option( Image_Store::DEFAULT_OPTION );
	} else {
		update_option( Image_Store::DEFAULT_OPTION, $old_default, false );
	}
	if ( null === $old_policy ) {
		delete_option( 'zmai_upload_policy' );
	} else {
		update_option( 'zmai_upload_policy', $old_policy, false );
	}
}

echo wp_json_encode(
	array(
		'checks'   => $zmai_330_checks,
		'failures' => $zmai_330_failures,
	)
) . "\n";
WP_CLI::halt( $zmai_330_failures ? 1 : 0 );
