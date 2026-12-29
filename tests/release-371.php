<?php
// phpcs:ignoreFile -- Disposable WP-CLI integration test suite for 3.7.1.
/**
 * 3.7.1 integration tests: `wp zmai settings list` and `wp zmai settings set`.
 *
 * Run with WP-CLI against a disposable local instance:
 * wp --path=<disposable> --require=<plugin>/tests/candidate-bootstrap.php eval-file <plugin>/tests/release-371.php
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Image_Store;
use AuthorOrUserImage\Local_Fallback;
use AuthorOrUserImage\Upload_Policy;

require_once __DIR__ . '/fixture-release.php';

$t = new ZMAI_Release_Fixture( 'zmai371', array( Image_Store::LEGACY_SIZE_OPTION, Local_Fallback::OPTION, Image_Store::DELETE_DATA_OPTION ) );
try {
	delete_option( Image_Store::LEGACY_SIZE_OPTION );
	delete_option( Local_Fallback::OPTION );
	delete_option( Image_Store::DELETE_DATA_OPTION );
	$values = static function () use ( $t ) {
		$ran = $t->cli( array( 'zmai', 'settings', 'list', '--format=json' ) );
		$out = array();
		foreach ( $t->json( $ran['stdout'] ) as $row ) {
			$out[ $row['name'] ] = $row['value'];
		}
		return $out;
	};
	$set = static function ( $name, $value ) use ( $t ) {
		return $t->cli( array( 'zmai', 'settings', 'set', $name, $value ) );
	};
	$fresh = static function ( $option ) use ( $t ) {
		$t->store->clear_option_cache( $option );
		return get_option( $option, null );
	};
	$autoload = static function ( $option ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
	};
	$defaults = array(
		'avatar_size'              => '150',
		'upload_policy'            => 'all',
		'upload_roles'             => '',
		'local_only_mode'          => 'off',
		'delete_data_on_uninstall' => 'no',
	);

	// list.
	$t->expect( $defaults === $values(), 'settings list shows the five settings with their defaults' );
	$ran = $t->cli( array( 'zmai', 'settings', 'list' ) );
	$t->expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], 'avatar_size' ) && false !== strpos( $ran['stdout'], 'local_only_mode' ), 'the table lists the setting names' );
	$ran = $t->cli( array( 'zmai', 'settings', 'list', '--format=csv' ) );
	$t->expect( 0 === $ran['code'] && false !== strpos( $ran['stdout'], "name,value\n" ) && false !== strpos( $ran['stdout'], "avatar_size,150\n" ), 'settings list --format=csv prints CSV' );
	$ran = $t->cli( array( 'zmai', 'settings', 'list', '--format=xml' ) );
	$t->expect( 0 !== $ran['code'], 'settings list rejects an unknown format' );

	// avatar_size.
	$ran = $set( 'avatar_size', '200' );
	$t->expect( 0 === $ran['code'] && '200' === $values()['avatar_size'] && 200 === $t->store->get_size() && false !== strpos( $ran['stdout'], 'avatar_size is now 200.' ) && false !== strpos( $ran['stdout'], 'wp zmai regenerate' ), 'avatar_size is changed and the output points to regenerate' );
	$t->expect( array( 'h' => 200, 'width' => 200 ) === $fresh( Image_Store::LEGACY_SIZE_OPTION ), 'the size is stored in the same option shape as the settings screen writes' );
	foreach ( array( '31', '1025', '0', '-5', '12.5', 'big', '200px', '' ) as $bad ) {
		$ran = $set( 'avatar_size', $bad );
		$t->expect( 0 !== $ran['code'] && '200' === $values()['avatar_size'], 'avatar_size refuses "' . $bad . '" and keeps the old value' );
	}
	$ran = $set( 'avatar_size', '32' );
	$t->expect( 0 === $ran['code'] && '32' === $values()['avatar_size'], 'avatar_size accepts the lower bound' );
	$ran = $set( 'avatar_size', '1024' );
	$t->expect( 0 === $ran['code'] && '1024' === $values()['avatar_size'], 'avatar_size accepts the upper bound' );

	// local_only_mode.
	$ran = $set( 'local_only_mode', 'initials' );
	$t->expect( 0 === $ran['code'] && 'initials' === $values()['local_only_mode'] && 'initials' === $fresh( Local_Fallback::OPTION ), 'local_only_mode is changed' );
	$t->expect( ! in_array( $autoload( Local_Fallback::OPTION ), array( 'yes', 'on', 'auto', 'auto-on' ), true ), 'the mode option is not autoloaded' );
	$ran = $set( 'local_only_mode', 'gravatar' );
	$t->expect( 0 !== $ran['code'] && 'initials' === $values()['local_only_mode'], 'local_only_mode refuses an unknown mode' );
	$ran = $set( 'local_only_mode', 'default' );
	$t->expect( 0 === $ran['code'] && 'default' === $values()['local_only_mode'], 'local_only_mode accepts default' );
	$set( 'local_only_mode', 'off' );

	// delete_data_on_uninstall.
	$ran = $set( 'delete_data_on_uninstall', 'yes' );
	$t->expect( 0 === $ran['code'] && 'yes' === $values()['delete_data_on_uninstall'] && 1 === (int) $fresh( Image_Store::DELETE_DATA_OPTION ), 'delete_data_on_uninstall can be turned on' );
	foreach ( array( '1', 'true', 'YES', '' ) as $bad ) {
		$set( 'delete_data_on_uninstall', 'no' );
		$ran = $set( 'delete_data_on_uninstall', $bad );
		$t->expect( 0 !== $ran['code'] && 'no' === $values()['delete_data_on_uninstall'], 'delete_data_on_uninstall refuses "' . $bad . '"' );
	}

	// upload_policy and upload_roles.
	$ran = $set( 'upload_roles', 'author, editor,author' );
	$now = $values();
	$t->expect( 0 === $ran['code'] && 'author,editor' === $now['upload_roles'] && 'all' === $now['upload_policy'] && false !== strpos( $ran['stdout'], 'not used while upload_policy is all' ), 'upload_roles stores the list without duplicates, keeps the policy and says the list is not in use' );
	$author = $t->user( 'author' );
	$sub    = $t->user( 'subscriber' );
	$policy = new Upload_Policy( $t->store );
	$t->expect( $policy->can_upload_fresh( $sub->ID ), 'while the policy is all, a subscriber can still upload' );
	$ran = $set( 'upload_policy', 'roles' );
	$now = $values();
	$t->expect( 0 === $ran['code'] && 'roles' === $now['upload_policy'] && 'author,editor' === $now['upload_roles'], 'upload_policy roles keeps the saved role list' );
	$t->expect( array( 'schema' => 1, 'mode' => 'roles', 'roles' => array( 'author', 'editor' ) ) === $fresh( Upload_Policy::OPTION ), 'the policy is stored in the shape the settings screen writes' );
	$t->expect( $policy->can_upload_fresh( $author->ID ) && ! $policy->can_upload_fresh( $sub->ID ), 'the policy takes effect: an author can upload, a subscriber cannot' );
	// A role deleted after the list was saved does not stop a later change.
	add_role( 'zmai371gone', 'ZMAI 371', array( 'read' => true ) );
	$set( 'upload_roles', 'author,editor,zmai371gone' );
	remove_role( 'zmai371gone' );
	$ran = $set( 'upload_policy', 'all' );
	$now = $values();
	$t->expect( 0 === $ran['code'] && 'all' === $now['upload_policy'] && 'author,editor' === $now['upload_roles'], 'a saved role that no longer exists is dropped instead of blocking the change' );
	$set( 'upload_policy', 'roles' );
	$ran = $set( 'upload_roles', 'author,zmai-no-such-role' );
	$t->expect( 0 !== $ran['code'] && 'author,editor' === $values()['upload_roles'] && false !== strpos( $ran['stderr'], 'zmai-no-such-role' ), 'an unknown role is refused and the list stays' );
	$ran = $set( 'upload_roles', 'Author' );
	$t->expect( 0 !== $ran['code'] && 'author,editor' === $values()['upload_roles'], 'a role slug in the wrong case is refused' );
	$ran = $set( 'upload_roles', '' );
	$now = $values();
	$t->expect( 0 === $ran['code'] && '' === $now['upload_roles'] && 'roles' === $now['upload_policy'] && false !== strpos( $ran['stdout'], 'upload_roles is now (empty).' ) && ! $policy->can_upload_fresh( $author->ID ), 'an empty role list is accepted and turns self-service uploads off' );
	$ran = $set( 'upload_policy', 'everyone' );
	$t->expect( 0 !== $ran['code'] && 'roles' === $values()['upload_policy'], 'upload_policy refuses an unknown value' );
	$ran = $set( 'upload_policy', 'all' );
	$t->expect( 0 === $ran['code'] && 'all' === $values()['upload_policy'] && $policy->can_upload_fresh( $sub->ID ), 'upload_policy all restores the default rule' );

	// A broken stored policy can be repaired.
	update_option( Upload_Policy::OPTION, 'broken', false );
	$t->expect( 'invalid' === $values()['upload_policy'], 'a stored policy that is not valid is reported as invalid' );
	$ran = $set( 'upload_policy', 'all' );
	$t->expect( 0 === $ran['code'] && 'all' === $values()['upload_policy'], 'setting upload_policy repairs an invalid stored policy' );

	// Names and arguments.
	$ran = $set( 'zmai_data_version', '1' );
	$t->expect( 0 !== $ran['code'] && false !== strpos( $ran['stderr'], 'Setting must be one of' ), 'an unknown setting name is refused' );
	$ran = $t->cli( array( 'zmai', 'settings', 'set', 'avatar_size' ) );
	$t->expect( 0 !== $ran['code'] && '1024' === $values()['avatar_size'], 'a missing value is refused' );
	$t->expect( ZMAI_VERSION === $fresh( Image_Store::VERSION_OPTION ), 'no other option was touched' );
} finally {
	$t->cleanup();
}
$t->finish();
