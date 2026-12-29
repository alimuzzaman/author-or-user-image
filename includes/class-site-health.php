<?php
/**
 * Site Health integration.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

defined( 'ABSPATH' ) || exit;

/**
 * Reports image support and upgrade state on Tools > Site Health.
 */
final class Site_Health {
	/**
	 * Image storage service.
	 *
	 * @var Image_Store
	 */
	private $store;

	/**
	 * Migration coordinator.
	 *
	 * @var Migration
	 */
	private $migration;

	/**
	 * Register Site Health hooks.
	 *
	 * @param Image_Store $store     Image storage service.
	 * @param Migration   $migration Migration coordinator.
	 */
	public function __construct( Image_Store $store, Migration $migration ) {
		$this->store     = $store;
		$this->migration = $migration;
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'add_debug_information' ) );
	}

	/**
	 * Add this plugin's direct tests.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function add_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct']['zmai_image_support'] = array(
			'label' => __( 'Avatar image support', 'author-or-user-image' ),
			'test'  => array( $this, 'test_image_support' ),
		);
		$tests['direct']['zmai_data_upgrade']  = array(
			'label' => __( 'Avatar data upgrade', 'author-or-user-image' ),
			'test'  => array( $this, 'test_data_upgrade' ),
		);
		return $tests;
	}

	/**
	 * Return which upload formats this server can turn into avatars.
	 *
	 * JPEG also needs the EXIF extension, because the plugin refuses a JPEG whose
	 * orientation it cannot read.
	 *
	 * @return array<string,bool> Format label => supported.
	 */
	public function supported_formats() {
		$formats = array();
		$labels  = array(
			'image/jpeg' => 'JPEG',
			'image/png'  => 'PNG',
			'image/webp' => 'WebP',
		);
		foreach ( array_keys( Image_Processor::SUPPORTED_MIMES ) as $mime ) {
			$supported = wp_image_editor_supports( array( 'mime_type' => $mime ) );
			if ( 'image/jpeg' === $mime ) {
				$supported = $supported && function_exists( 'exif_read_data' );
			}
			$formats[ isset( $labels[ $mime ] ) ? $labels[ $mime ] : $mime ] = (bool) $supported;
		}
		return $formats;
	}

	/**
	 * Test whether the server can process each accepted upload format.
	 *
	 * @return array
	 */
	public function test_image_support() {
		$formats     = $this->supported_formats();
		$unsupported = array_keys(
			array_filter(
				$formats,
				static function ( $supported ) {
					return ! $supported;
				}
			)
		);
		$result      = $this->result( 'zmai_image_support' );
		if ( ! $unsupported ) {
			$result['label']       = __( 'This server can process every avatar format', 'author-or-user-image' );
			$result['description'] = '<p>' . esc_html__( 'Author or User Image can crop JPEG, PNG and WebP uploads on this server.', 'author-or-user-image' ) . '</p>';
			return $result;
		}
		$result['status'] = count( $unsupported ) === count( $formats ) ? 'critical' : 'recommended';
		$result['label']  = count( $unsupported ) === count( $formats )
			? __( 'This server cannot process avatar uploads', 'author-or-user-image' )
			: __( 'This server cannot process some avatar formats', 'author-or-user-image' );
		/* translators: %s: comma-separated image format names, for example "JPEG, WebP". */
		$description = sprintf( __( 'Author or User Image rejects uploads in these formats on this server: %s.', 'author-or-user-image' ), implode( ', ', $unsupported ) );
		$advice      = __( 'Ask your host to enable the GD or Imagick PHP extension with support for these formats.', 'author-or-user-image' );
		if ( in_array( 'JPEG', $unsupported, true ) && ! function_exists( 'exif_read_data' ) ) {
			$advice = __( 'JPEG uploads need the PHP EXIF extension, which is missing or disabled. Ask your host to enable it.', 'author-or-user-image' );
		}
		$result['description'] = '<p>' . esc_html( $description ) . '</p><p>' . esc_html( $advice ) . '</p>';
		return $result;
	}

	/**
	 * Test whether stored avatar data matches the installed version.
	 *
	 * @return array
	 */
	public function test_data_upgrade() {
		$result  = $this->result( 'zmai_data_upgrade' );
		$current = version_compare( (string) get_option( Image_Store::VERSION_OPTION, '0' ), ZMAI_VERSION, '>=' );
		$public  = $this->store->count_public_owned_attachments();
		$manage  = '<a href="' . esc_url( admin_url( 'users.php?page=author-or-user-image-manage&tab=settings' ) ) . '">' . esc_html__( 'Open the avatar settings', 'author-or-user-image' ) . '</a>';

		if ( $this->migration->has_release_failure() ) {
			$result['status']      = 'critical';
			$result['label']       = __( 'An avatar data upgrade was interrupted', 'author-or-user-image' );
			$result['description'] = '<p>' . esc_html__( 'Author or User Image could not release its upgrade lock, so the upgrade will not run again by itself. Confirm that no upgrade is still running, then remove the retained lock with "wp zmai locks unlock".', 'author-or-user-image' ) . '</p>';
			$result['actions']     = '<p>' . $manage . '</p>';
			return $result;
		}
		if ( is_wp_error( $public ) ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Avatar data could not be checked', 'author-or-user-image' );
			$result['description'] = '<p>' . esc_html__( 'Author or User Image could not read its attachment records from the database.', 'author-or-user-image' ) . '</p>';
			return $result;
		}
		if ( $public > 0 ) {
			$result['status'] = 'recommended';
			$result['label']  = __( 'Some avatar originals are still publicly readable', 'author-or-user-image' );
			/* translators: %s: number of avatar attachments. */
			$count                 = sprintf( _n( '%s avatar attachment still has the public status used before version 3.3.1.', '%s avatar attachments still have the public status used before version 3.3.1.', $public, 'author-or-user-image' ), number_format_i18n( $public ) );
			$result['description'] = '<p>' . esc_html( $count ) . ' ' . esc_html__( 'A logged-out visitor can read the owner ID and the address of the uncropped original. The upgrade normally finishes within minutes through WP-Cron. Run "wp zmai upgrade" to finish it now.', 'author-or-user-image' ) . '</p>';
			return $result;
		}
		if ( ! $current ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'The avatar data upgrade has not finished', 'author-or-user-image' );
			$result['description'] = '<p>' . esc_html__( 'Author or User Image is still moving data from an earlier version. It continues through WP-Cron and each time an administrator opens wp-admin. Run "wp zmai upgrade" to finish it now.', 'author-or-user-image' ) . '</p>';
			return $result;
		}
		$result['label']       = __( 'Avatar data is up to date', 'author-or-user-image' );
		$result['description'] = '<p>' . esc_html__( 'Stored avatar data matches the installed version of Author or User Image, and every avatar attachment is private.', 'author-or-user-image' ) . '</p>';
		return $result;
	}

	/**
	 * Add a section to the Site Health Info screen. It contains no personal data.
	 *
	 * @param array $info Debug information sections.
	 * @return array
	 */
	public function add_debug_information( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$formats = array_keys( array_filter( $this->supported_formats() ) );
		$public  = $this->store->count_public_owned_attachments();
		$yes     = __( 'Yes', 'author-or-user-image' );
		$no      = __( 'No', 'author-or-user-image' );

		$info['author-or-user-image'] = array(
			'label'  => __( 'Author or User Image', 'author-or-user-image' ),
			'fields' => array(
				'version'            => array(
					'label' => __( 'Plugin version', 'author-or-user-image' ),
					'value' => ZMAI_VERSION,
				),
				'data_version'       => array(
					'label' => __( 'Data version', 'author-or-user-image' ),
					'value' => (string) get_option( Image_Store::VERSION_OPTION, '0' ),
				),
				'avatar_size'        => array(
					'label' => __( 'Avatar size', 'author-or-user-image' ),
					'value' => (string) $this->store->get_size(),
				),
				'formats'            => array(
					'label' => __( 'Formats this server can process', 'author-or-user-image' ),
					'value' => $formats ? implode( ', ', $formats ) : __( 'None', 'author-or-user-image' ),
				),
				'local_only'         => array(
					'label' => __( 'Local-only mode', 'author-or-user-image' ),
					'value' => ( new Local_Fallback( $this->store ) )->is_enabled() ? $yes : $no,
				),
				'public_attachments' => array(
					'label' => __( 'Avatar attachments still public', 'author-or-user-image' ),
					'value' => is_wp_error( $public ) ? __( 'Unknown', 'author-or-user-image' ) : (string) $public,
				),
				'upgrade_lock'       => array(
					'label' => __( 'Interrupted upgrade lock', 'author-or-user-image' ),
					'value' => $this->migration->has_release_failure() ? $yes : $no,
				),
			),
		);
		return $info;
	}

	/**
	 * Return a passing result to fill in.
	 *
	 * @param string $test Test identifier.
	 * @return array
	 */
	private function result( $test ) {
		return array(
			'label'       => '',
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Author or User Image', 'author-or-user-image' ),
				'color' => 'blue',
			),
			'description' => '',
			'actions'     => '',
			'test'        => $test,
		);
	}
}
