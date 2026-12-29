<?php
// phpcs:ignoreFile -- Shared fixture for the disposable WP-CLI release suites (3.6.1 and later).
/**
 * Fixture shared by tests/release-361.php and later suites: checks, throwaway users and images,
 * nested WP-CLI runs against the candidate, and cleanup.
 *
 * @package AuthorOrUserImage
 */

use AuthorOrUserImage\Image_Store;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! is_file( ABSPATH . '.zmai-test-instance' ) ) {
	throw new RuntimeException( 'Use only a disposable local WordPress test instance.' );
}

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ( ! class_exists( 'ZMAI_Release_Fixture' ) ) {
	final class ZMAI_Release_Fixture {
		public $store;
		public $checks   = 0;
		public $failures = array();
		public $users    = array();
		public $dir;
		private $prefix;
		private $options = array();
		private $root;

		public function __construct( $prefix, array $options = array() ) {
			$this->prefix = $prefix;
			$this->store  = new Image_Store();
			$this->root   = defined( 'ZMAI_TEST_CANDIDATE' ) ? ZMAI_TEST_CANDIDATE : dirname( __DIR__ );
			$this->dir    = sys_get_temp_dir() . '/' . $prefix . '-' . wp_generate_uuid4();
			mkdir( $this->dir );
			$uploads = wp_upload_dir();
			wp_mkdir_p( $uploads['path'] );
			foreach ( array_merge( array( Image_Store::VERSION_OPTION, 'zmai_upload_policy' ), $options ) as $name ) {
				$this->options[ $name ] = get_option( $name, null );
			}
			wp_set_current_user( 0 );
			delete_option( 'zmai_upload_policy' );
			update_option( Image_Store::VERSION_OPTION, ZMAI_VERSION, false );
		}

		public function expect( $condition, $label ) {
			++$this->checks;
			if ( ! $condition ) {
				$this->failures[] = $label;
			}
			echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
			return (bool) $condition;
		}

		public function user( $role = 'subscriber' ) {
			$login         = $this->prefix . '-' . wp_generate_uuid4();
			$id            = wp_insert_user(
				array(
					'user_login' => $login,
					'user_email' => $login . '@example.invalid',
					'user_pass'  => 'public-local-test-fixture',
					'role'       => $role,
				)
			);
			$this->users[] = (int) $id;
			return get_userdata( $id );
		}

		public function png( $name, $width = 400, $height = 300, $red = 200 ) {
			$path = $this->dir . '/' . $name;
			$img  = imagecreatetruecolor( $width, $height );
			imagefill( $img, 0, 0, imagecolorallocate( $img, $red, 80, 40 ) );
			imagepng( $img, $path );
			return $path;
		}

		public function owned( $user_id ) {
			global $wpdb;
			return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY post_id', $wpdb->postmeta, '_zmai_avatar_owner', $this->store->owner_name( $user_id ) ) ) );
		}

		public function current( $user_id ) {
			Image_Store::reset_request_cache();
			wp_cache_delete( $user_id, 'user_meta' );
			return (int) $this->store->get_user_attachment_id( $user_id );
		}

		public function blocked( $user_id ) {
			Image_Store::reset_request_cache();
			wp_cache_delete( $user_id, 'user_meta' );
			return (bool) $this->store->is_blocked( $user_id );
		}

		/** Run `wp <args>` against the candidate in a child process. $stdin answers a prompt. */
		public function cli( array $args, $stdin = '' ) {
			$cmd  = array_merge( array( PHP_BINARY, '/usr/local/bin/wp', '--path=' . ABSPATH, '--require=' . $this->root . '/tests/candidate-bootstrap.php' ), $args );
			$proc = proc_open( $cmd, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, ABSPATH );
			if ( ! is_resource( $proc ) ) {
				return array( 'code' => -1, 'stdout' => '', 'stderr' => 'proc_open failed' );
			}
			if ( '' !== $stdin ) {
				fwrite( $pipes[0], $stdin );
			}
			fclose( $pipes[0] );
			$stdout = (string) stream_get_contents( $pipes[1] );
			$stderr = (string) stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			$code = proc_close( $proc );
			wp_cache_flush();
			Image_Store::reset_request_cache();
			return array( 'code' => $code, 'stdout' => $stdout, 'stderr' => $stderr );
		}

		public function json( $stdout ) {
			foreach ( explode( "\n", $stdout ) as $line ) {
				$decoded = json_decode( trim( $line ), true );
				if ( is_array( $decoded ) ) {
					return $decoded;
				}
			}
			return array();
		}

		private function rmdir_recursive( $dir ) {
			foreach ( (array) scandir( $dir ) as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $dir . '/' . $entry;
				if ( is_dir( $path ) && ! is_link( $path ) ) {
					$this->rmdir_recursive( $path );
				} else {
					unlink( $path );
				}
			}
			rmdir( $dir );
		}

		public function cleanup() {
			wp_set_current_user( 1 );
			foreach ( $this->users as $uid ) {
				$this->store->set_blocked( $uid, false );
				$this->store->delete_user_avatar( $uid );
				if ( is_multisite() ) {
					require_once ABSPATH . 'wp-admin/includes/ms.php';
					wpmu_delete_user( $uid );
				} else {
					wp_delete_user( $uid );
				}
			}
			if ( is_dir( $this->dir ) ) {
				$this->rmdir_recursive( $this->dir );
			}
			foreach ( $this->options as $option => $value ) {
				if ( null === $value ) {
					delete_option( $option );
				} else {
					update_option( $option, $value, false );
				}
			}
		}

		public function finish() {
			echo wp_json_encode(
				array(
					'checks'   => $this->checks,
					'failures' => $this->failures,
				)
			) . "\n";
			WP_CLI::halt( $this->failures ? 1 : 0 );
		}
	}
}
