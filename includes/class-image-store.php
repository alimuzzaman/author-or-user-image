<?php
/**
 * Avatar media, mappings and legacy fallback lookup.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Stores avatars as Media Library attachments and reads legacy JPG files.
 */
final class Image_Store {
	const USER_META               = '_zmai_avatar_attachment_id';
	const MIGRATED_USER_META      = '_zmai_migrated_avatar_id';
	const BLOCKED_META            = '_zmai_avatar_blocked';
	const DEFAULT_OPTION          = 'zmai_default_avatar_id';
	const MIGRATED_DEFAULT_OPTION = 'zmai_migrated_default_avatar_id';
	const LEGACY_SIZE_OPTION      = 'author_image_size';
	const LEGACY_BLOCK_OPTION     = 'zm_ai_ban_id';
	const VERSION_OPTION          = 'zmai_data_version';
	const MIGRATION_OPTION        = 'zmai_migration_offset';
	const MIGRATION_RETRY_OPTION  = 'zmai_migration_retry';
	const DELETE_DATA_OPTION      = 'zmai_delete_data_on_uninstall';
	const ATTACHMENT_OWNER_META   = '_zmai_avatar_owner';
	const UPLOAD_RATE_META        = '_zmai_avatar_upload_rate';
	const SQUARE_VERSION_META     = '_zmai_avatar_square_version';
	const CROP_META               = '_zmai_avatar_crop';
	const ROLE_DEFAULTS_OPTION    = 'zmai_role_default_avatars';
	const ROLES_LOCK              = 'zmai_avatar_lock_roles';
	const ATTACHMENT_STATUS       = 'private';

	/**
	 * Site-scoped lifecycle mutex.
	 *
	 * @var Lock
	 */
	private $lock;

	/**
	 * Metadata-keyed URL decisions shared by store instances for this request.
	 *
	 * @var array
	 */
	private static $attachment_urls = array();

	/**
	 * Per-request memo of whether the legacy upload directory exists.
	 *
	 * @var array<string,bool>
	 */
	private static $legacy_dir_cache = array();

	/**
	 * Bounded per-request memo of legacy file modification times (int) or absence (false).
	 *
	 * @var array<string,int|false>
	 */
	private static $legacy_file_cache = array();

	/**
	 * Lifecycle mutex shared with cleanup and migration.
	 *
	 * @param Lock|null $lock Lifecycle mutex shared with cleanup and migration.
	 */
	public function __construct( ?Lock $lock = null ) {
		$this->lock = null !== $lock ? $lock : new Lock();
	}

	/**
	 * Shared lifecycle mutex.
	 *
	 * @internal
	 * @return Lock
	 */
	public function get_lock() {
		return $this->lock;
	}

	/**
	 * Scope user metadata to the site whose Media Library owns the attachment.
	 *
	 * @param string $key Base metadata key.
	 * @return string
	 */
	public static function user_meta_key( $key ) {
		return is_multisite() ? $key . '_' . get_current_blog_id() : $key;
	}

	/**
	 * Return the configured square avatar size.
	 *
	 * @return int
	 */
	public function get_size() {
		$legacy = get_option( self::LEGACY_SIZE_OPTION, array() );
		$width  = is_array( $legacy ) && isset( $legacy['width'] ) ? absint( $legacy['width'] ) : 150;
		$height = is_array( $legacy ) && isset( $legacy['h'] ) ? absint( $legacy['h'] ) : 150;

		return min( 1024, max( 32, max( $width, $height ) ) );
	}

	/**
	 * Update the generated avatar size while preserving the old option shape.
	 *
	 * @param int $size Image width and height.
	 * @return void
	 */
	public function update_size( $size ) {
		$size = min( 1024, max( 32, absint( $size ) ) );
		update_option(
			self::LEGACY_SIZE_OPTION,
			array(
				'h'     => $size,
				'width' => $size,
			),
			false
		);
	}

	/**
	 * Reset in-request URL and legacy filesystem caches.
	 *
	 * @internal
	 * @return void
	 */
	public static function reset_request_cache() {
		self::$attachment_urls   = array();
		self::$legacy_dir_cache  = array();
		self::$legacy_file_cache = array();
	}

	/**
	 * Retain backward-compatible method signature without registering a global site-wide image size.
	 *
	 * Avatar squares (1x and 2x) are generated explicitly for plugin-owned avatar attachments
	 * in prepare_owned_attachment() so unrelated Media Library uploads never receive avatar crops.
	 *
	 * @return void
	 */
	public function register_image_size() {
		// Intentionally a no-op since 3.3.0; avatars generate verified squares directly.
	}

	/**
	 * Store an uploaded image for a user or as the site default.
	 *
	 * @param string                                 $field    File input name.
	 * @param int                                    $user_id  User ID, or zero for the default avatar.
	 * @param bool                                   $by_admin Optional. Whether an authorized administrator is uploading for another user.
	 * @param array{x:float,y:float,zoom:float}|null $crop     Optional validated focal-point and zoom descriptor.
	 * @return int|WP_Error Attachment ID, or busy/storage/cleanup error; errors never mean success.
	 */
	public function save_upload( $field, $user_id = 0, $by_admin = false, $crop = null ) {
		if ( ! is_string( $field ) || ! is_scalar( $user_id ) ) {
			return $this->storage_error();
		}
		if ( null !== $crop ) {
			if ( ! is_array( $crop ) || ! isset( $crop['x'], $crop['y'], $crop['zoom'] ) ) {
				return new WP_Error( 'zmai_invalid_crop', __( 'Choose a valid crop focal point and zoom level.', 'author-or-user-image' ) );
			}
			$crop = Image_Processor::parse_crop( $crop['x'], $crop['y'], $crop['zoom'] );
			if ( is_wp_error( $crop ) ) {
				return $crop;
			}
		}
		$field    = sanitize_key( $field );
		$user_id  = absint( $user_id );
		$by_admin = (bool) $by_admin;

		$result = $this->with_owner_lock(
			$user_id,
			function () use ( $field, $user_id, $by_admin, $crop ) {
				$policy = new Upload_Policy( $this );
				if ( 0 === $user_id ) {
					if ( ! current_user_can( 'manage_options' ) ) {
						return new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
					}
				} elseif ( $by_admin ) {
					if ( ! current_user_can( 'manage_options' ) ) {
						return new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
					}
					if ( ! $this->user_exists_fresh( $user_id ) || ! $this->user_is_member_fresh( $user_id ) ) {
						return new WP_Error( 'zmai_invalid_user', __( 'The selected user account does not exist.', 'author-or-user-image' ) );
					}
					if ( ! current_user_can( 'edit_user', $user_id ) ) {
						return new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
					}
					if ( $this->is_blocked_fresh( $user_id ) ) {
						return new WP_Error( 'zmai_blocked', __( 'Local avatar uploads are disabled for this account.', 'author-or-user-image' ) );
					}
				} else {
					if ( ! $policy->can_upload_fresh( $user_id ) ) {
						return new WP_Error( 'zmai_blocked', __( 'Local avatar uploads are disabled for this account.', 'author-or-user-image' ) );
					}
					$rate = $this->consume_upload_attempt( $user_id );
					if ( is_wp_error( $rate ) ) {
						return $rate;
					}
				}
				// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authenticated handler verifies nonce; all file fields are strictly validated here and core checks HTTP provenance.
				$file = isset( $_FILES[ $field ] ) && is_array( $_FILES[ $field ] ) ? $_FILES[ $field ] : array();
				foreach ( array( 'tmp_name', 'name', 'size', 'error' ) as $key ) {
					if ( ! isset( $file[ $key ] ) || ! is_scalar( $file[ $key ] ) ) {
						return new WP_Error( 'zmai_upload_failed', __( 'The image upload did not complete.', 'author-or-user-image' ) );
					}
				}
				if ( in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
					return new WP_Error( 'zmai_upload_size', __( 'The image exceeds this site’s upload limit.', 'author-or-user-image' ) );
				}
				if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_string( $file['name'] ) ) {
					return new WP_Error( 'zmai_upload_failed', __( 'The image upload did not complete.', 'author-or-user-image' ) );
				}
				// Check before modifying bytes; core repeats its native upload check below.
				if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
					return new WP_Error( 'zmai_upload_provenance', __( 'Choose a newly uploaded image.', 'author-or-user-image' ) );
				}
				$processor = new Image_Processor();
				$validated = $processor->validate_local_image( $file['tmp_name'], $file['name'] );
				if ( is_wp_error( $validated ) ) {
					return $validated;
				}
				if ( 'image/jpeg' === $validated['type'] && ! function_exists( 'exif_read_data' ) ) {
					return new WP_Error( 'zmai_jpeg_exif_unavailable', __( 'JPEG processing requires server EXIF support.', 'author-or-user-image' ) );
				}
				$validated = Image_Metadata::sanitize(
					$file['tmp_name'],
					$file['name'],
					array(
						'owner'  => $user_id,
						'source' => $user_id ? 'upload' : 'default',
					)
				);
				if ( is_wp_error( $validated ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged -- This is a verified private PHP upload, not a media-deletion filter target.
					@unlink( $file['tmp_name'] );
					return $validated;
				}
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The authenticated handler checks its nonce; core needs the checked staging size.
				$_FILES[ $field ]['size'] = $validated['filesize'];
				$this->load_media_api();
				$this->lock->mark_mutation();
				$meta_input = array( self::ATTACHMENT_OWNER_META => $this->owner_name( $user_id ) );
				if ( null !== $crop ) {
					$meta_input[ self::CROP_META ] = $crop;
				}
				$attachment_id = $this->stage_media(
					function () use ( $field, $user_id, $meta_input ) {
						return media_handle_upload(
							$field,
							0,
							array(
								/* translators: %d: numeric WordPress user ID. */
								'post_title'  => $user_id ? sprintf( __( 'Avatar for user %d', 'author-or-user-image' ), $user_id ) : __( 'Default user avatar', 'author-or-user-image' ),
								'post_author' => $user_id,
								'meta_input'  => $meta_input,
							),
							array(
								'test_form'                => false,
								'unique_filename_callback' => static function ( $directory, $name, $extension ) {
									return wp_unique_filename( $directory, 'zmai-upload-' . wp_generate_uuid4() . $extension );
								},
							)
						);
					}
				);
				if ( is_wp_error( $attachment_id ) ) {
					return $attachment_id;
				}
				$ready = $this->prepare_attachment( $attachment_id, $user_id, $validated['type'], $validated, $crop );
				if ( ! is_wp_error( $ready ) ) {
					if ( 0 === $user_id ) {
						if ( ! current_user_can( 'manage_options' ) ) {
							$ready = new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
						}
					} elseif ( $by_admin ) {
						if ( ! current_user_can( 'manage_options' ) ) {
							$ready = new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
						} elseif ( ! $this->user_exists_fresh( $user_id ) || ! $this->user_is_member_fresh( $user_id ) ) {
							$ready = new WP_Error( 'zmai_invalid_user', __( 'The selected user account does not exist.', 'author-or-user-image' ) );
						} elseif ( ! current_user_can( 'edit_user', $user_id ) ) {
							$ready = new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
						} elseif ( $this->is_blocked_fresh( $user_id ) ) {
							$ready = new WP_Error( 'zmai_blocked', __( 'Local avatar uploads are disabled for this account.', 'author-or-user-image' ) );
						}
					} elseif ( ! $policy->can_upload_fresh( $user_id ) ) {
						$ready = new WP_Error( 'zmai_blocked', __( 'Local avatar uploads are disabled for this account.', 'author-or-user-image' ) );
					}
				}
				if ( ! is_wp_error( $ready ) ) {
					$ready = $this->replace_attachment( $attachment_id, $user_id );
				}
				return is_wp_error( $ready ) ? $this->rollback_unmapped( $attachment_id, $user_id, self::USER_META, self::DEFAULT_OPTION, $ready ) : $attachment_id;
			}
		);
		if ( is_int( $result ) && $result > 0 && $user_id > 0 ) {
			/**
			 * Fires after a user's avatar was stored, once the plugin has finished its own work.
			 *
			 * It does not fire for the site default or a role default.
			 *
			 * @since 3.7.7
			 *
			 * @param int    $user_id       User whose avatar was stored.
			 * @param int    $attachment_id The private attachment that holds the avatar.
			 * @param string $source        "upload" for an image sent through a form or the REST API,
			 *                              "file" for a file on the server (WP-CLI), "import" for an
			 *                              avatar copied from another plugin or from Gravatar.
			 */
			do_action( 'zmai_avatar_saved', $user_id, $result, 'upload' );
		}
		return $result;
	}

	/**
	 * Consume one authorized attempt under this owner's mutex, before decoding.
	 *
	 * @param int $user_id Current upload owner, never the default owner.
	 * @return true|WP_Error
	 */
	private function consume_upload_attempt( $user_id ) {
		$now    = time();
		$record = $this->read_value( $user_id, self::UPLOAD_RATE_META, '' );
		if ( null === $record ) {
			$record = array(
				'minute_start' => $now,
				'minute_count' => 0,
				'hour_start'   => $now,
				'hour_count'   => 0,
			);
		}
		if ( ! is_array( $record ) || count( $record ) !== 4 ) {
			return $this->storage_error();
		}
		foreach ( array( 'minute_start', 'minute_count', 'hour_start', 'hour_count' ) as $key ) {
			if ( ! isset( $record[ $key ] ) || ! is_int( $record[ $key ] ) || $record[ $key ] < 0 ) {
				return $this->storage_error();
			}
		}
		foreach ( array(
			'minute' => 60,
			'hour'   => 3600,
		) as $window => $seconds ) {
			if ( $now >= $record[ $window . '_start' ] + $seconds ) {
				$record[ $window . '_start' ] = $now;
				$record[ $window . '_count' ] = 0;
			}
		}
		if ( $record['minute_count'] >= 5 || $record['hour_count'] >= 20 ) {
			return new WP_Error( 'zmai_rate_limited', __( 'Too many avatar uploads. Please wait before trying again.', 'author-or-user-image' ) );
		}
		++$record['minute_count'];
		++$record['hour_count'];
		return $this->write_value( $user_id, self::UPLOAD_RATE_META, '', $record );
	}

	/**
	 * Load core media operations for both genuine upload and local-copy paths.
	 *
	 * @return void
	 */
	private function load_media_api() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
	}

	/**
	 * Journal this core media call before it can fail to return its attachment ID.
	 * Pin its validated format, suppress unrelated core/theme subsizes, and reconcile failed staging.
	 *
	 * @internal
	 * @param callable $callback Core upload or sideload operation.
	 * @return mixed
	 * @throws \Throwable When database state or the staged file cannot be reconciled.
	 */
	public function stage_media_call( $callback ) {
		return $this->stage_media( $callback );
	}

	/**
	 * Journal this core media call before it can fail to return its attachment ID.
	 * Pin its validated format and reconcile failed staging before releasing locks.
	 *
	 * @param callable $callback Core upload or sideload operation.
	 * @return mixed
	 * @throws \Throwable When database state or the staged file cannot be reconciled.
	 */
	private function stage_media( $callback ) {
		global $wpdb;
		$stage         = array(
			'file' => '',
			'url'  => '',
			'id'   => 0,
		);
		$pin_format    = static function () {
			return array();
		};
		$no_subsizes   = static function () {
			return array();
		};
		$remember_file = static function ( $upload ) use ( &$stage ) {
			if ( is_array( $upload ) && ! empty( $upload['file'] ) && ! empty( $upload['url'] ) && preg_match( '/^zmai-(upload|import|legacy|role)-[a-f0-9-]+\./D', basename( $upload['file'] ) ) ) {
				$stage['file'] = $upload['file'];
				$stage['url']  = $upload['url'];
			}
			return $upload;
		};
		$remember_id   = static function ( $id ) use ( &$stage ) {
			$post = get_post( $id );
			if ( $stage['file'] && $post && ( $post->guid === $stage['url'] || get_attached_file( $id, true ) === $stage['file'] ) ) {
				$stage['id'] = (int) $id;
			}
		};
		// Core serves an unattached "inherit" attachment to logged-out visitors through
		// /wp/v2/media, ?attachment_id= and oEmbed, which would publish the uncropped original.
		$private = static function ( $data, $postarr = array(), $unsanitized = array(), $update = false ) {
			if ( ! $update && is_array( $data ) ) {
				$data['post_status'] = self::ATTACHMENT_STATUS;
			}
			return $data;
		};
		add_filter( 'image_editor_output_format', $pin_format, PHP_INT_MAX );
		add_filter( 'intermediate_image_sizes_advanced', $no_subsizes, PHP_INT_MAX );
		add_filter( 'wp_insert_attachment_data', $private, PHP_INT_MAX, 4 );
		add_filter( 'wp_handle_upload', $remember_file, -99999 );
		add_action( 'add_attachment', $remember_id, -99999 );
		try {
			$result = Image_Processor::with_unique_filename_file_list( $callback );
		} catch ( \Throwable $error ) {
			if ( $wpdb->last_error || ! $stage['file'] ) {
				throw $error;
			}
			$result = $this->storage_error();
		} finally {
			remove_filter( 'image_editor_output_format', $pin_format, PHP_INT_MAX );
			remove_filter( 'intermediate_image_sizes_advanced', $no_subsizes, PHP_INT_MAX );
			remove_filter( 'wp_insert_attachment_data', $private, PHP_INT_MAX );
			remove_filter( 'wp_handle_upload', $remember_file, -99999 );
			remove_action( 'add_attachment', $remember_id, -99999 );
		}
		if ( ! is_wp_error( $result ) || ! $stage['file'] ) {
			return $result;
		}
		// The generated UUID and core GUID identify this call even if an insert hook
		// threw before add_attachment. A failed authoritative read retains the fence.
		if ( ! $stage['id'] ) {
			$ids = $this->database_values( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'attachment' AND guid = %s", $wpdb->posts, $stage['url'] ) );
			if ( count( $ids ) > 1 ) {
				return $this->storage_error( true );
			}
			$stage['id'] = $ids ? (int) $ids[0] : 0;
		}
		// Core may write subsizes before a metadata callback throws. The UUID stem
		// belongs only to this staging call, so its file inventory is still known.
		$stem  = pathinfo( $stage['file'], PATHINFO_FILENAME );
		$files = Image_Processor::list_directory( dirname( $stage['file'] ) );
		if ( false === $files ) {
			return $this->storage_error( true );
		}
		if ( $stage['id'] ) {
			$cleanup = $this->delete_attachment_checked( $stage['id'] );
			if ( is_wp_error( $cleanup ) && $this->database_values( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d', $wpdb->posts, $stage['id'] ) ) ) {
				return $cleanup;
			}
		}
		foreach ( $files as $filename ) {
			if ( ! preg_match( '/^' . preg_quote( $stem, '/' ) . '(?:-[0-9]+x[0-9]+|-scaled|-rotated)*\.[a-z0-9]+$/iD', $filename ) ) {
				continue;
			}
			$file = dirname( $stage['file'] ) . '/' . $filename;
			wp_delete_file( $file );
			clearstatcache( true, $file );
			if ( is_file( $file ) || Image_Processor::is_symlink_path( $file ) ) {
				// No attachment row remains to retain this file inventory for a retry.
				return $this->storage_error( true );
			}
		}
		return $result;
	}

	/**
	 * Copy a fresh current-site source under the owner mutex, preserving explicit intent.
	 * Authorization of the administrator-initiated operation belongs to its caller.
	 *
	 * @param callable $resolve_source Returns array{path:string,name:string}|WP_Error inside the owner mutex.
	 * @param int      $user_id Current-site subject, never the default owner.
	 * @return array{status:string,attachment_id:int}|WP_Error imported/already_present/explicit_choice/blocked/gone.
	 */
	public function import_local_image( $resolve_source, $user_id ) {
		if ( ! is_callable( $resolve_source ) || ! is_numeric( $user_id ) || (int) $user_id < 1 ) {
			return $this->storage_error();
		}
		$user_id = (int) $user_id;

		$result = $this->with_owner_lock(
			$user_id,
			function () use ( $resolve_source, $user_id ) {
				$state = $this->import_state( $user_id );
				if ( null !== $state ) {
					return $state;
				}
				$source = call_user_func( $resolve_source );
				if ( is_wp_error( $source ) ) {
					return $source;
				}
				if ( ! is_array( $source ) || ! isset( $source['path'], $source['name'] ) || ! is_string( $source['path'] ) || ! is_string( $source['name'] ) || ! $this->is_uploads_file( $source['path'] ) ) {
					return new WP_Error( 'zmai_invalid_source', __( 'A readable local uploads image is required.', 'author-or-user-image' ) );
				}
				$processor = new Image_Processor();
				$validated = $processor->validate_local_image( $source['path'], $source['name'] );
				if ( is_wp_error( $validated ) ) {
					return $validated;
				}
				if ( 'image/jpeg' === $validated['type'] && ! function_exists( 'exif_read_data' ) ) {
					return new WP_Error( 'zmai_jpeg_exif_unavailable', __( 'JPEG processing requires server EXIF support.', 'author-or-user-image' ) );
				}
				$this->load_media_api();
				$source['path'] = $validated['path'];
				$before         = stat( $source['path'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Copy only validated local bytes with a fixed maximum, even if the source grows.
				$bytes = file_get_contents( $source['path'], false, null, 0, $validated['filesize'] + 1 );
				if ( ! is_string( $bytes ) || strlen( $bytes ) !== $validated['filesize'] ) {
					return new WP_Error( 'zmai_source_changed', __( 'The source image changed. Please retry.', 'author-or-user-image' ) );
				}
				$temporary = wp_tempnam( 'zmai-import' );
				if ( ! $temporary ) {
					return $this->storage_error();
				}
				$this->lock->mark_mutation();
				$copy = null;
				try {
					$stage_copy = function () use ( $temporary, $bytes, $source, $before, $processor, $validated, $user_id, &$copy ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A bounded local byte copy is required for core sideload; no remote filesystem transport.
						if ( file_put_contents( $temporary, $bytes ) !== strlen( $bytes ) ) {
							return $this->storage_error();
						}
						clearstatcache( true, $source['path'] );
						$after = stat( $source['path'] );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Recheck only the bounded local source bytes copied above.
						$recheck = file_get_contents( $source['path'], false, null, 0, $validated['filesize'] + 1 );
						if ( ! $before || ! $after || $after['ino'] !== $before['ino'] || $after['dev'] !== $before['dev'] || $after['size'] !== $before['size'] || ! $this->is_uploads_file( $source['path'] ) || ! is_string( $recheck ) || ! hash_equals( hash( 'sha256', $bytes ), hash( 'sha256', $recheck ) ) ) {
							return new WP_Error( 'zmai_source_changed', __( 'The source image changed. Please retry.', 'author-or-user-image' ) );
						}
						$copy = $processor->validate_local_image( $temporary, $source['name'] );
						if ( is_wp_error( $copy ) ) {
							return $copy;
						}
						$copy = Image_Metadata::sanitize(
							$temporary,
							$source['name'],
							array(
								'owner'  => $user_id,
								'source' => 'import',
							)
						);
						if ( is_wp_error( $copy ) ) {
							return $copy;
						}
						return $this->stage_media(
							function () use ( $copy, $temporary, $user_id ) {
								return media_handle_sideload(
									array(
										'name'     => 'zmai-import-' . wp_generate_uuid4() . '.' . pathinfo( $copy['name'], PATHINFO_EXTENSION ),
										'tmp_name' => $temporary,
									),
									0,
									null,
									array(
										'post_author' => $user_id,
										'meta_input'  => array( self::ATTACHMENT_OWNER_META => $this->owner_name( $user_id ) ),
									)
								);
							}
						);
					};
					$id         = $stage_copy();
				} finally {
					clearstatcache( true, $temporary );
					if ( is_file( $temporary ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged -- wp_tempnam created this private local copy; media deletion filters must not retain it.
						@unlink( $temporary );
						clearstatcache( true, $temporary );
					}
				}
				if ( is_file( $temporary ) ) {
					$error = $this->storage_error();
					return is_int( $id ) && $id > 0 ? $this->rollback_unmapped( $id, $user_id, self::MIGRATED_USER_META, '', $error ) : $error;
				}
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$ready = $this->prepare_attachment( $id, $user_id, $copy['type'], $copy );
				if ( ! is_wp_error( $ready ) ) {
					$state = $this->import_state( $user_id, false );
					if ( null !== $state ) {
						$cleanup = $this->delete_attachment_checked( $id );
						return is_wp_error( $cleanup ) ? $cleanup : $state;
					}
					$ready = $this->write_value( $user_id, self::MIGRATED_USER_META, '', $id );
					if ( ! is_wp_error( $ready ) ) {
						$ready = $this->cleanup_owned( $user_id, $id );
					}
				}
				return is_wp_error( $ready ) ? $this->rollback_unmapped( $id, $user_id, self::MIGRATED_USER_META, '', $ready ) : array(
					'status'        => 'imported',
					'attachment_id' => $id,
				);
			}
		);
		if ( is_array( $result ) && isset( $result['status'], $result['attachment_id'] ) && 'imported' === $result['status'] && (int) $result['attachment_id'] > 0 ) {
			/** This action is documented in includes/class-image-store.php */
			do_action( 'zmai_avatar_saved', $user_id, (int) $result['attachment_id'], 'import' );
		}
		return $result;
	}

	/**
	 * Set a member's avatar from a local file chosen by the server operator (WP-CLI).
	 *
	 * The source is only read: a private copy is validated, stripped of metadata and stored the
	 * same way as an upload, and it replaces any avatar the user already has. Authorization of
	 * the operator belongs to the caller.
	 *
	 * @param string $path    Readable local image; stream wrappers are rejected.
	 * @param int    $user_id Current-site member, never the default owner.
	 * @return int|WP_Error Attachment ID, or a typed validation, busy or storage error.
	 */
	public function save_local_file( $path, $user_id ) {
		if ( ! is_string( $path ) || ! is_numeric( $user_id ) || (int) $user_id < 1 ) {
			return $this->storage_error();
		}
		$user_id = (int) $user_id;

		$result = $this->with_owner_lock(
			$user_id,
			function () use ( $path, $user_id ) {
				$subject = $this->local_file_subject( $user_id );
				if ( is_wp_error( $subject ) ) {
					return $subject;
				}
				$source = Image_Processor::validate_local_image( $path, wp_basename( $path ) );
				if ( is_wp_error( $source ) ) {
					return $source;
				}
				if ( 'image/jpeg' === $source['type'] && ! function_exists( 'exif_read_data' ) ) {
					return new WP_Error( 'zmai_jpeg_exif_unavailable', __( 'JPEG processing requires server EXIF support.', 'author-or-user-image' ) );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Copy only validated local bytes with a fixed maximum, even if the source grows.
				$bytes = file_get_contents( $source['path'], false, null, 0, $source['filesize'] + 1 );
				if ( ! is_string( $bytes ) || strlen( $bytes ) !== $source['filesize'] ) {
					return new WP_Error( 'zmai_source_changed', __( 'The source image changed. Please retry.', 'author-or-user-image' ) );
				}
				$this->load_media_api();
				// The temporary folder may be shared with other accounts on the server, and the
				// copy still holds the photo's metadata: nobody else may read it. PHP's own
				// tempnam() asks the system for a file that only its owner can open, from the
				// moment it exists and whatever the process mask or the folder's rules say;
				// wp_tempnam() creates an ordinary file instead. The mode is read back, and a
				// file others could open is not used.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam -- See above: the working copy must be private from creation.
				$temporary = tempnam( get_temp_dir(), 'zmai-cli' );
				if ( ! $temporary ) {
					return $this->storage_error();
				}
				clearstatcache( true, $temporary );
				if ( '\\' !== DIRECTORY_SEPARATOR && 0 !== ( (int) fileperms( $temporary ) & 0077 ) ) {
					wp_delete_file( $temporary );
					return $this->storage_error();
				}
				$this->lock->mark_mutation();
				$copy = null;
				$id   = null;
				try {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A bounded local byte copy is required for core sideload; no remote filesystem transport.
					if ( file_put_contents( $temporary, $bytes ) !== strlen( $bytes ) ) {
						return $this->storage_error();
					}
					// The copy is checked again: the source may have changed between the two reads.
					$copy = Image_Processor::validate_local_image( $temporary, $source['name'] );
					if ( is_wp_error( $copy ) ) {
						return $copy;
					}
					$copy = Image_Metadata::sanitize(
						$temporary,
						$source['name'],
						array(
							'owner'  => $user_id,
							'source' => 'upload',
						)
					);
					if ( is_wp_error( $copy ) ) {
						return $copy;
					}
					$id = $this->stage_media(
						function () use ( $copy, $temporary, $user_id ) {
							return media_handle_sideload(
								array(
									'name'     => 'zmai-upload-' . wp_generate_uuid4() . '.' . pathinfo( $copy['name'], PATHINFO_EXTENSION ),
									'tmp_name' => $temporary,
								),
								0,
								null,
								array(
									/* translators: %d: numeric WordPress user ID. */
									'post_title'  => sprintf( __( 'Avatar for user %d', 'author-or-user-image' ), $user_id ),
									'post_author' => $user_id,
									'meta_input'  => array( self::ATTACHMENT_OWNER_META => $this->owner_name( $user_id ) ),
								)
							);
						}
					);
				} finally {
					clearstatcache( true, $temporary );
					if ( is_file( $temporary ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged -- wp_tempnam created this private local copy; media deletion filters must not retain it.
						@unlink( $temporary );
						clearstatcache( true, $temporary );
					}
				}
				if ( is_file( $temporary ) ) {
					$error = $this->storage_error();
					return is_int( $id ) && $id > 0 ? $this->rollback_unmapped( $id, $user_id, self::USER_META, '', $error ) : $error;
				}
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$ready = $this->prepare_attachment( $id, $user_id, $copy['type'], $copy );
				if ( ! is_wp_error( $ready ) ) {
					$ready = $this->local_file_subject( $user_id );
				}
				if ( ! is_wp_error( $ready ) ) {
					$ready = $this->replace_attachment( $id, $user_id );
				}
				return is_wp_error( $ready ) ? $this->rollback_unmapped( $id, $user_id, self::USER_META, '', $ready ) : $id;
			}
		);
		if ( is_int( $result ) && $result > 0 && $user_id > 0 ) {
			/** This action is documented in includes/class-image-store.php */
			do_action( 'zmai_avatar_saved', $user_id, $result, 'file' );
		}
		return $result;
	}

	/**
	 * Whether an operator may set this account's avatar right now. Caller owns the mutex.
	 *
	 * @param int $user_id Subject user ID.
	 * @return true|WP_Error
	 */
	private function local_file_subject( $user_id ) {
		if ( ! $this->user_exists_fresh( $user_id ) || ! $this->user_is_member_fresh( $user_id ) ) {
			return new WP_Error( 'zmai_invalid_user', __( 'The selected user account does not exist.', 'author-or-user-image' ) );
		}
		if ( $this->is_blocked_fresh( $user_id ) ) {
			return new WP_Error( 'zmai_blocked', __( 'Local avatar uploads are disabled for this account.', 'author-or-user-image' ) );
		}
		return true;
	}

	/**
	 * Fresh import suppression. A valid migrated fallback retries old-media cleanup.
	 *
	 * @param int  $user_id Import subject.
	 * @param bool $cleanup Whether to retry cleanup of an existing fallback.
	 * @return array|WP_Error|null Null permits staging.
	 */
	private function import_state( $user_id, $cleanup = true ) {
		global $wpdb;
		if ( ! $this->user_exists_fresh( $user_id ) ) {
			return array(
				'status'        => 'gone',
				'attachment_id' => 0,
			);
		}
		if ( ! $this->user_is_member_fresh( $user_id ) ) {
			return array(
				'status'        => 'gone',
				'attachment_id' => 0,
			);
		}
		if ( $this->is_blocked_fresh( $user_id ) ) {
			return array(
				'status'        => 'blocked',
				'attachment_id' => 0,
			);
		}
		$explicit = $this->read_value( $user_id, self::USER_META, '' );
		if ( null !== $explicit ) {
			return array(
				'status'        => 'explicit_choice',
				'attachment_id' => 0,
			);
		}
		$id   = $this->validate_attachment_id( $this->read_value( $user_id, self::MIGRATED_USER_META, '' ) );
		$file = $id ? get_attached_file( $id, true ) : '';
		$meta = $id ? wp_get_attachment_metadata( $id, true ) : array();
		if ( $id && $this->owns_attachment( $id, $user_id ) && $this->is_uploads_file( $file ) && ( ! metadata_exists( 'post', $id, self::SQUARE_VERSION_META ) || $this->valid_square( $file, $meta['sizes']['zmai-avatar'] ?? null ) ) && $this->attachment_url( $id, $this->get_size() ) ) {
			$result = $cleanup ? $this->cleanup_owned( $user_id, $id ) : true;
			return is_wp_error( $result ) ? $result : array(
				'status'        => 'already_present',
				'attachment_id' => $id,
			);
		}
		return null;
	}

	/**
	 * Require a real regular file inside this site's real uploads root.
	 *
	 * @param string $path Local path.
	 * @return bool
	 */
	private function is_uploads_file( $path ) {
		if ( ! is_string( $path ) || false !== strpos( $path, '://' ) || false !== strpos( $path, "\0" ) ) {
			return false;
		}
		$uploads = wp_upload_dir();
		$root    = realpath( $uploads['basedir'] );
		$real    = realpath( $path );
		if ( $uploads['error'] || ! $root || ! $real || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) || ! is_file( $real ) || ! is_readable( $real ) ) {
			return false;
		}
		$relative = substr( $real, strlen( $root ) + 1 );
		return ! ( is_multisite() && is_main_site() && 0 === strpos( $relative, 'sites' . DIRECTORY_SEPARATOR ) );
	}

	/**
	 * Remove staged media only when a failed mapping is authoritatively uncommitted.
	 *
	 * @param int      $id Staged attachment.
	 * @param int      $user_id Owner.
	 * @param string   $meta Mapping key.
	 * @param string   $option Default mapping option.
	 * @param WP_Error $error Original error.
	 * @return WP_Error
	 */
	private function rollback_unmapped( $id, $user_id, $meta, $option, $error ) {
		$data = $error->get_error_data();
		if ( is_array( $data ) && ! empty( $data['recovery'] ) ) {
			return $error;
		}
		if ( (string) $id !== (string) $this->read_value( $user_id, $meta, $option ) ) {
			$cleanup = $this->delete_attachment_checked( $id );
			if ( is_wp_error( $cleanup ) ) {
				return $cleanup;
			}
		}
		return $error;
	}

	/**
	 * Confirm square file inventory and metadata for a legacy-migrated attachment.
	 *
	 * @internal
	 * @param int    $id      Staged attachment ID.
	 * @param int    $user_id Owner, zero for default.
	 * @param string $mime    Validated input MIME.
	 * @param array  $input   Incoming privacy decision and compatible color data.
	 * @return true|WP_Error
	 */
	public function prepare_migrated_attachment( $id, $user_id, $mime, array $input ) {
		return $this->prepare_attachment( $id, $user_id, $mime, $input, null );
	}

	/**
	 * Confirm square file inventory and metadata before publishing either mapping.
	 *
	 * @param int                                    $id      Staged attachment ID.
	 * @param int                                    $user_id Owner, zero for default.
	 * @param string                                 $mime    Validated input MIME; format conversion is not permitted.
	 * @param array                                  $input   Incoming privacy decision and compatible color data.
	 * @param array{x:float,y:float,zoom:float}|null $crop    Optional validated focal-point and zoom descriptor.
	 * @return true|WP_Error
	 * @throws \Throwable When a metadata operation reports a database failure.
	 */
	private function prepare_attachment( $id, $user_id, $mime, array $input, $crop = null ) {
		return $this->prepare_owned_attachment( $id, $this->owner_name( $user_id ), $mime, $input, $crop );
	}

	/**
	 * Confirm 1x and optional 2x square file inventory and metadata for an owned attachment.
	 *
	 * @param int                                    $id         Staged attachment ID.
	 * @param string                                 $owner_name Exact _zmai_avatar_owner marker.
	 * @param string                                 $mime       Validated input MIME; format conversion is not permitted.
	 * @param array                                  $input      Incoming privacy decision and compatible color data.
	 * @param array{x:float,y:float,zoom:float}|null $crop       Optional validated focal-point and zoom descriptor.
	 * @return true|WP_Error
	 * @throws \Throwable When a metadata operation reports a database failure.
	 */
	private function prepare_owned_attachment( $id, $owner_name, $mime, array $input, $crop = null ) {
		global $wpdb;
		if ( ! wp_attachment_is_image( $id ) || ! $this->owns_attachment_by_owner( $id, $owner_name ) ) {
			return $this->storage_error();
		}
		$file = get_attached_file( $id, true );
		if ( ! $this->is_uploads_file( $file ) ) {
			return $this->storage_error();
		}
		$original = Image_Processor::validate_local_image( $file, basename( $file ) );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		if ( $original['type'] !== $mime ) {
			return new WP_Error( 'zmai_image_format', __( 'The image editor changed the image format.', 'author-or-user-image' ) );
		}
		$meta = wp_get_attachment_metadata( $id, true );
		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			return $this->storage_error();
		}
		if ( ! isset( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
			$meta['sizes'] = array();
		}
		$box        = Image_Processor::compute_crop_box( $original['width'], $original['height'], $crop );
		$configured = $this->get_size();
		$target_1x  = min( $configured, $box['side'] );
		$target_2x  = min( min( 1024, $configured * 2 ), $box['side'] );
		$need_2x    = $target_2x > $target_1x;
		$square_1x  = isset( $meta['sizes']['zmai-avatar'] ) ? $meta['sizes']['zmai-avatar'] : null;
		$square_2x  = isset( $meta['sizes']['zmai-avatar-2x'] ) ? $meta['sizes']['zmai-avatar-2x'] : null;
		$has_valid  = null === $crop
			&& $this->valid_square( $file, $square_1x, $target_1x, $original['type'] )
			&& ( ! $need_2x || $this->valid_square( $file, $square_2x, $target_2x, $original['type'] ) );

		if ( ! $has_valid ) {
			$targets = array( 'zmai-avatar' => $target_1x );
			if ( $need_2x ) {
				$targets['zmai-avatar-2x'] = $target_2x;
			}
			$this->lock->mark_mutation();
			$saved = Image_Processor::create_squares( $file, $targets, $crop );
			if ( is_wp_error( $saved ) ) {
				$data = $saved->get_error_data();
				if ( is_array( $data ) && ! empty( $data['cleanup_files'] ) ) {
					foreach ( $data['cleanup_files'] as $index => $filename ) {
						$meta['sizes'][ 'zmai-avatar-failed-' . $index ] = array( 'file' => $filename );
					}
					wp_update_attachment_metadata( $id, $meta );
					if ( ! $this->confirm_post_meta( $id, '_wp_attachment_metadata', $meta ) ) {
						return $this->storage_error( true );
					}
				}
				return $saved;
			}
			if ( is_array( $square_1x ) ) {
				$meta['sizes']['zmai-avatar-previous'] = $square_1x;
			}
			foreach ( $saved as $size_key => $entry ) {
				$meta['sizes'][ $size_key ] = array(
					'file'      => $entry['file'],
					'width'     => $entry['width'],
					'height'    => $entry['height'],
					'mime-type' => $entry['mime-type'],
					'filesize'  => $entry['filesize'],
				);
			}
			$this->lock->mark_mutation();
			$failed = false;
			try {
				wp_update_attachment_metadata( $id, $meta );
			} catch ( \Throwable $error ) {
				if ( $wpdb->last_error ) {
					throw $error;
				}
				$failed = true;
			}
			$confirmed = $this->confirm_post_meta( $id, '_wp_attachment_metadata', $meta );
			if ( $failed || ! $confirmed ) {
				$any_remaining = false;
				foreach ( $saved as $entry ) {
					wp_delete_file( $entry['path'] );
					clearstatcache( true, $entry['path'] );
					if ( is_file( $entry['path'] ) ) {
						$any_remaining = true;
					}
				}
				return $this->storage_error( $any_remaining && ! $confirmed );
			}
		}
		$privacy = $this->sanitize_attachment_files_by_owner( $id, $owner_name, $input );
		if ( is_wp_error( $privacy ) ) {
			return $privacy;
		}
		$meta = wp_get_attachment_metadata( $id, true );
		if (
			! $this->confirm_post_meta( $id, '_wp_attachment_metadata', $meta )
			|| ! $this->valid_square( $file, $meta['sizes']['zmai-avatar'] ?? null, $target_1x, $original['type'] )
			|| ( $need_2x && ! $this->valid_square( $file, $meta['sizes']['zmai-avatar-2x'] ?? null, $target_2x, $original['type'] ) )
		) {
			return $this->storage_error();
		}
		if ( null !== $crop && ! $this->confirm_post_meta( $id, self::CROP_META, $crop ) ) {
			$this->lock->mark_mutation();
			try {
				update_post_meta( $id, self::CROP_META, $crop );
			} catch ( \Throwable $error ) {
				if ( $wpdb->last_error ) {
					throw $error;
				}
				$this->confirm_post_meta( $id, self::CROP_META, $crop );
				return $this->storage_error();
			}
			if ( ! $this->confirm_post_meta( $id, self::CROP_META, $crop ) ) {
				return $this->storage_error();
			}
		}
		$this->lock->mark_mutation();
		try {
			update_post_meta( $id, self::SQUARE_VERSION_META, 1 );
		} catch ( \Throwable $error ) {
			if ( $wpdb->last_error ) {
				throw $error;
			}
			$this->confirm_post_meta( $id, self::SQUARE_VERSION_META, 1 );
			return $this->storage_error();
		}
		return $this->confirm_post_meta( $id, self::SQUARE_VERSION_META, 1 ) ? true : $this->storage_error();
	}

	/**
	 * Verify and sanitize every file recorded for a newly owned attachment.
	 *
	 * Source staging is already clean. Editors can add their own JPEG comments
	 * or discard color data; reconcile those before publishing the mapping.
	 *
	 * @internal
	 * @param int   $id Newly staged attachment.
	 * @param int   $user_id Expected owner.
	 * @param array $input Incoming privacy decision and color data.
	 * @return true|WP_Error
	 */
	public function sanitize_attachment_files( $id, $user_id, array $input ) {
		return $this->sanitize_attachment_files_by_owner( $id, $this->owner_name( $user_id ), $input );
	}

	/**
	 * Verify and sanitize every file recorded for an attachment owned by an exact owner string.
	 *
	 * @param int    $id         Attachment ID.
	 * @param string $owner_name Exact _zmai_avatar_owner marker.
	 * @param array  $input      Incoming privacy decision and color data.
	 * @return true|WP_Error
	 */
	private function sanitize_attachment_files_by_owner( $id, $owner_name, array $input ) {
		if ( empty( $input['metadata_stripped'] ) ) {
			return true;
		}
		if ( ! $this->owns_attachment_by_owner( $id, $owner_name ) ) {
			return $this->storage_error();
		}
		$file = get_attached_file( $id, true );
		$meta = wp_get_attachment_metadata( $id, true );
		if ( ! $this->is_uploads_file( $file ) || ! is_array( $meta ) ) {
			return $this->storage_error();
		}
		$files = array( basename( $file ) );
		foreach ( array( 'original_image', 'source_image' ) as $key ) {
			if ( ! empty( $meta[ $key ] ) ) {
				$files[] = $meta[ $key ];
			}
		}
		foreach ( $meta['sizes'] ?? array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = $size['file'];
			}
		}
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		foreach ( is_array( $backups ) ? $backups : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = $size['file'];
			}
		}
		$icc   = ( $input['metadata_channels'] ?? 3 ) === 3 ? ( $input['metadata_icc'] ?? '' ) : '';
		$sizes = array();
		foreach ( array_unique( $files ) as $name ) {
			if ( ! is_string( $name ) || basename( $name ) !== $name ) {
				return $this->storage_error();
			}
			$path = dirname( $file ) . '/' . $name;
			if ( ! $this->is_uploads_file( $path ) || realpath( dirname( $path ) ) !== dirname( realpath( $path ) ) ) {
				return $this->storage_error();
			}
			$clean = Image_Metadata::sanitize_generated( $path, $icc );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$sizes[ $name ] = $clean['filesize'];
		}
		$meta['filesize'] = $sizes[ basename( $file ) ];
		foreach ( $meta['sizes'] ?? array() as $key => $size ) {
			if ( isset( $sizes[ $size['file'] ] ) ) {
				$meta['sizes'][ $key ]['filesize'] = $sizes[ $size['file'] ];
			}
		}
		$this->lock->mark_mutation();
		wp_update_attachment_metadata( $id, $meta );
		return $this->confirm_post_meta( $id, '_wp_attachment_metadata', $meta ) ? true : $this->storage_error();
	}

	/**
	 * Authoritative equality for every attachment metadata row.
	 *
	 * @param int    $id Attachment.
	 * @param string $key Metadata key.
	 * @param mixed  $expected Required value.
	 * @return bool
	 */
	private function confirm_post_meta( $id, $key, $expected ) {
		global $wpdb;
		wp_cache_delete( $id, 'post_meta' );
		$rows = $this->database_values( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $id, $key ) );
		return $rows && array( (string) maybe_serialize( $expected ) ) === array_values( array_unique( $rows ) );
	}

	/**
	 * Verify named derivative dimensions, MIME and same-directory containment.
	 *
	 * @param string     $original Effective attachment file.
	 * @param array|null $square Named subsize metadata.
	 * @param int        $target Expected side, zero accepts stored side.
	 * @param string     $mime Expected MIME.
	 * @return bool
	 */
	private function valid_square( $original, $square, $target = 0, $mime = '' ) {
		if ( ! is_array( $square ) || empty( $square['file'] ) || ! is_string( $square['file'] ) || basename( $square['file'] ) !== $square['file'] || ! isset( $square['width'], $square['height'], $square['filesize'] ) || ! is_int( $square['width'] ) || ! is_int( $square['height'] ) || $square['width'] < 1 || $square['width'] !== $square['height'] ) {
			return false;
		}
		$path = dirname( $original ) . '/' . $square['file'];
		$dir  = realpath( dirname( $original ) );
		$real = realpath( $path );
		if ( ! $real || ! $dir || dirname( $real ) !== $dir || ! $this->is_uploads_file( $real ) ) {
			return false;
		}
		clearstatcache( true, $real );
		$info = wp_getimagesize( $real );
		return filesize( $real ) === (int) $square['filesize'] && $info && $info[0] === $info[1] && $info[0] === (int) $square['width'] && ( ! $target || $target === $info[0] ) && isset( $info['mime'], $square['mime-type'] ) && $info['mime'] === $square['mime-type'] && ( ! $mime || $mime === $info['mime'] );
	}

	/**
	 * Check whether a stored subsize metadata entry describes a valid square derivative.
	 *
	 * Metadata-only helper used during rendering so offloaded files need no disk probes.
	 *
	 * @param mixed $square Subsize metadata entry.
	 * @return int Square width in pixels when valid, or 0.
	 */
	private function square_metadata_width( $square ) {
		if ( ! is_array( $square ) || empty( $square['file'] ) || ! is_string( $square['file'] ) || basename( $square['file'] ) !== $square['file'] ) {
			return 0;
		}
		$width  = $square['width'] ?? 0;
		$height = $square['height'] ?? 0;
		return is_int( $width ) && $width > 0 && $width === $height ? $width : 0;
	}

	/**
	 * Prefer verified square metadata (choosing 2x for larger/retina requests) and retain historical fallbacks.
	 *
	 * @param int $id   Attachment ID.
	 * @param int $size Requested display size in pixels.
	 * @return string
	 */
	private function attachment_url( $id, $size ) {
		$meta   = wp_get_attachment_metadata( $id );
		$marker = get_post_meta( $id, self::SQUARE_VERSION_META, true );
		$key    = get_current_blog_id() . ':' . $id . ':' . $size . ':' . md5( maybe_serialize( array( $marker, $meta ) ) );
		if ( array_key_exists( $key, self::$attachment_urls ) ) {
			return self::$attachment_urls[ $key ];
		}
		$width_1x = '1' === (string) $marker ? $this->square_metadata_width( $meta['sizes']['zmai-avatar'] ?? null ) : 0;
		if ( $width_1x > 0 ) {
			$width_2x = $this->square_metadata_width( $meta['sizes']['zmai-avatar-2x'] ?? null );
			$chosen   = ( $width_2x > $width_1x && (int) $size > $width_1x ) ? 'zmai-avatar-2x' : 'zmai-avatar';
			$url      = wp_get_attachment_image_url( $id, $chosen );
		} else {
			$url = wp_get_attachment_image_url( $id, array( $size, $size ) );
		}
		if ( count( self::$attachment_urls ) >= 500 ) {
			self::$attachment_urls = array();
		}
		self::$attachment_urls[ $key ] = $url ? $url : '';
		return self::$attachment_urls[ $key ];
	}

	/**
	 * Commit a replacement only while the caller holds the owner lock.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return true|WP_Error
	 */
	private function replace_attachment( $attachment_id, $user_id ) {
		$result = $this->write_value( $user_id, self::USER_META, self::DEFAULT_OPTION, $attachment_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result = $this->cleanup_owned( $user_id, $attachment_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->write_value( $user_id, self::MIGRATED_USER_META, self::MIGRATED_DEFAULT_OPTION, null );
	}

	/**
	 * Exact attachment owner marker.
	 *
	 * @internal
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return string
	 */
	public function owner_name( $user_id ) {
		return $user_id ? (string) $user_id : 'default';
	}

	/**
	 * Storage failure, optionally requiring operator recovery.
	 *
	 * @internal
	 * @param bool $recovery Whether operator recovery is required.
	 * @return WP_Error
	 */
	public function storage_error( $recovery = false ) {
		return Lock::storage_error( $recovery );
	}

	/**
	 * Invalidate convenience caches; decision reads still bypass them.
	 *
	 * @internal
	 * @param string $key Option or metadata key.
	 * @return void
	 */
	public function clear_option_cache( $key ) {
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Authoritative SQL values; a read error must never look like absence.
	 *
	 * @internal
	 * @param string $sql SQL prepared by the caller, including table identifiers.
	 * @return array
	 */
	public function database_values( $sql ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- All callers prepare SQL including identifiers; mutex decisions and write confirmations must bypass caches.
		$values = $wpdb->get_col( $sql );
		if ( $wpdb->last_error ) {
			$this->lock->read_error();
		}
		return $values;
	}

	/**
	 * Uncached first-row value, or null for an absent explicit choice.
	 *
	 * @internal
	 * @param int    $user_id User ID, or zero for the default avatar.
	 * @param string $meta_key Base user metadata key.
	 * @param string $option_key Site option key for the default owner.
	 * @return mixed
	 */
	public function read_value( $user_id, $meta_key, $option_key ) {
		global $wpdb;
		$values = $user_id
			? $this->database_values( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id', $wpdb->usermeta, $user_id, self::user_meta_key( $meta_key ) ) )
			: $this->database_values( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option_key ) );
		return $values ? maybe_unserialize( $values[0] ) : null;
	}

	/**
	 * Confirm all stored rows rather than trusting update_*'s bool.
	 *
	 * @internal
	 * @param int    $user_id User ID, or zero for the default avatar.
	 * @param string $meta_key Base user metadata key.
	 * @param string $option_key Site option key for the default owner.
	 * @param mixed  $value Value to write, or null to delete.
	 * @return true|WP_Error
	 */
	public function write_value( $user_id, $meta_key, $option_key, $value ) {
		global $wpdb;
		self::reset_request_cache();
		$this->lock->mark_mutation();
		if ( $user_id ) {
			$key = self::user_meta_key( $meta_key );
			wp_cache_delete( $user_id, 'user_meta' );
			if ( null === $value ) {
				delete_user_meta( $user_id, $key );
			} else {
				update_user_meta( $user_id, $key, $value );
			}
				wp_cache_delete( $user_id, 'user_meta' );
				$values = $this->database_values( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s', $wpdb->usermeta, $user_id, $key ) );
		} else {
			$this->clear_option_cache( $option_key );
			if ( null === $value ) {
				delete_option( $option_key );
			} else {
				update_option( $option_key, $value, false );
			}
				$this->clear_option_cache( $option_key );
				$values = $this->database_values( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option_key ) );
		}
		if ( null === $value ) {
			return empty( $values ) ? true : $this->storage_error();
		}
		if ( ! $values ) {
			return $this->storage_error();
		}
		foreach ( $values as $stored ) {
			if ( (string) maybe_serialize( $value ) !== (string) $stored ) {
				return $this->storage_error();
			}
		}
		return true;
	}

	/**
	 * Uncached ownership equality; ambiguous foreign markers are not ours.
	 *
	 * @internal
	 * @param int $id Attachment ID.
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return bool
	 */
	public function owns_attachment( $id, $user_id ) {
		return $this->owns_attachment_by_owner( $id, $this->owner_name( $user_id ) );
	}

	/**
	 * Uncached ownership equality for an exact owner marker string (numeric user ID, 'default', or 'role:<slug>').
	 *
	 * @internal
	 * @param int    $id         Attachment ID.
	 * @param string $owner_name Exact owner marker string.
	 * @return bool
	 */
	public function owns_attachment_by_owner( $id, $owner_name ) {
		global $wpdb;
		if ( ! is_string( $owner_name ) || '' === $owner_name ) {
			return false;
		}
		$owners = $this->database_values( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $id, self::ATTACHMENT_OWNER_META ) );
		return $owners && array( $owner_name ) === array_values( array_unique( $owners ) );
	}

	/**
	 * Reclaim historical orphans as well as superseded mappings.
	 *
	 * @internal
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @param int $keep Attachment to preserve, or zero to remove all owned media.
	 * @return true|WP_Error
	 */
	public function cleanup_owned( $user_id, $keep = 0 ) {
		return $this->cleanup_owned_by_owner( $this->owner_name( $user_id ), $keep );
	}

	/**
	 * Reclaim attachments matching an exact owner marker string.
	 *
	 * @internal
	 * @param string $owner_name Exact owner marker string.
	 * @param int    $keep       Attachment ID to preserve, or zero to remove all.
	 * @return true|WP_Error
	 */
	public function cleanup_owned_by_owner( $owner_name, $keep = 0 ) {
		global $wpdb;
		if ( ! is_string( $owner_name ) || '' === $owner_name ) {
			return $this->storage_error();
		}
		$ids = $this->database_values( $wpdb->prepare( "SELECT DISTINCT p.ID FROM %i p INNER JOIN %i m ON p.ID = m.post_id WHERE p.post_type = 'attachment' AND m.meta_key = %s AND m.meta_value = %s", $wpdb->posts, $wpdb->postmeta, self::ATTACHMENT_OWNER_META, $owner_name ) );
		foreach ( $ids as $id ) {
			if ( (int) $id === (int) $keep || ! $this->owns_attachment_by_owner( $id, $owner_name ) ) {
				continue;
			}
			$result = $this->delete_attachment_checked( (int) $id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return true;
	}

	/**
	 * Give attachments stored before 3.3.1 the private status that new avatars get.
	 *
	 * The change is one idempotent column write per attachment, so it needs no owner
	 * lock. A call stops after $limit attachments and a later call continues.
	 *
	 * @internal
	 * @param int $limit Most attachments to change in this call.
	 * @return bool|WP_Error True when none are left, false when more remain.
	 */
	public function make_owned_attachments_private( $limit = 2000 ) {
		global $wpdb;
		$limit  = max( 1, absint( $limit ) );
		$cursor = 0;
		while ( $limit > 0 ) {
			$ids = $this->database_values( $wpdb->prepare( "SELECT DISTINCT p.ID FROM %i p INNER JOIN %i m ON p.ID = m.post_id WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND m.meta_key = %s AND p.ID > %d ORDER BY p.ID ASC LIMIT %d", $wpdb->posts, $wpdb->postmeta, self::ATTACHMENT_OWNER_META, $cursor, min( 200, $limit ) ) );
			if ( ! $ids ) {
				return true;
			}
			foreach ( $ids as $id ) {
				$cursor = (int) $id;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- wp_update_post() would run every attachment-update hook and rewrite post_modified for a status-only change; the post cache is cleared below.
				$updated = $wpdb->update(
					$wpdb->posts,
					array( 'post_status' => self::ATTACHMENT_STATUS ),
					array(
						'ID'          => $cursor,
						'post_type'   => 'attachment',
						'post_status' => 'inherit',
					)
				);
				if ( false === $updated || $wpdb->last_error ) {
					return $this->storage_error();
				}
				clean_post_cache( $cursor );
			}
			$limit -= count( $ids );
		}
		return false;
	}

	/**
	 * Count avatar attachments that still have the public status used before 3.3.1.
	 *
	 * @internal
	 * @return int|WP_Error
	 */
	public function count_public_owned_attachments() {
		global $wpdb;
		try {
			$count = $this->database_values( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) FROM %i p INNER JOIN %i m ON p.ID = m.post_id WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND m.meta_key = %s", $wpdb->posts, $wpdb->postmeta, self::ATTACHMENT_OWNER_META ) );
		} catch ( \Throwable $error ) {
			return $this->storage_error();
		}
		return is_array( $count ) && isset( $count[0] ) ? (int) $count[0] : $this->storage_error();
	}

	/**
	 * Confirm core deleted the row and all recorded image files.
	 *
	 * @internal
	 * @param int $id Attachment ID.
	 * @return true|WP_Error
	 */
	public function delete_attachment_checked( $id ) {
		global $wpdb;
		clean_post_cache( $id );
		$file   = get_attached_file( $id, true );
		$meta   = wp_get_attachment_metadata( $id, true );
		$backup = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$files  = $file ? array( $file ) : array();
		if ( $file && is_array( $meta ) ) {
			foreach ( array( 'original_image', 'source_image', 'animated_video', 'animated_video_poster' ) as $key ) {
				if ( ! empty( $meta[ $key ] ) ) {
					$files[] = path_join( dirname( $file ), $meta[ $key ] );
				}
			}
			foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[] = path_join( dirname( $file ), $size['file'] );
				}
			}
		}
		foreach ( $file && is_array( $backup ) ? $backup : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = path_join( dirname( $file ), $size['file'] );
			}
		}
		$this->lock->mark_mutation();
		$deleted   = wp_delete_attachment( $id, true );
		$remaining = $this->database_values( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d', $wpdb->posts, $id ) );
		if ( $remaining ) {
			return $this->storage_error();
		}
		foreach ( array_unique( $files ) as $path ) {
			clearstatcache( true, $path );
			if ( is_file( $path ) ) {
				return $this->storage_error( true );
			}
		}
		return $deleted ? true : $this->storage_error();
	}

	/**
	 * Authoritative account existence after acquiring the owner lock.
	 *
	 * @internal
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return bool
	 */
	public function user_exists_fresh( $user_id ) {
		global $wpdb;
		return (bool) $this->database_values( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d', $wpdb->users, $user_id ) );
	}

	/**
	 * Authoritative current-site membership inside the owner critical section.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function user_is_member_fresh( $user_id ) {
		global $wpdb;
		clean_user_cache( $user_id );
		wp_cache_delete( $user_id, 'user_meta' );
		if ( ! is_multisite() ) {
			return true;
		}
		$membership = $this->database_values( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s', $wpdb->usermeta, $user_id, $wpdb->get_blog_prefix() . 'capabilities' ) );
		if ( ! $membership ) {
			return false;
		}
		$caps = maybe_unserialize( $membership[0] );
		return is_array( $caps ) && ! empty( $caps );
	}

	/**
	 * Authoritative block decision inside the owner critical section.
	 *
	 * @internal
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return bool
	 */
	public function is_blocked_fresh( $user_id ) {
		if ( $this->read_value( $user_id, self::BLOCKED_META, '' ) ) {
			return true;
		}
		$login   = $this->user_login_fresh( $user_id );
		$blocked = $this->read_value( 0, '', self::LEGACY_BLOCK_OPTION );
		return '' !== $login && is_array( $blocked ) && in_array( $login, $blocked, true );
	}

	/**
	 * Authoritative user_login inside critical sections without modifying user caches.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private function user_login_fresh( $user_id ) {
		global $wpdb;
		$values = $this->database_values( $wpdb->prepare( 'SELECT user_login FROM %i WHERE ID = %d', $wpdb->users, $user_id ) );
		return $values ? (string) $values[0] : '';
	}

	/**
	 * Get a valid user avatar attachment ID.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function get_user_attachment_id( $user_id ) {
		if ( $this->has_user_choice( $user_id ) ) {
			return $this->validate_attachment_id( get_user_meta( $user_id, self::user_meta_key( self::USER_META ), true ) );
		}
		return $this->get_migrated_attachment_id( $user_id );
	}

	/**
	 * Get a valid default avatar attachment ID.
	 *
	 * @return int
	 */
	public function get_default_attachment_id() {
		return $this->has_user_choice( 0 ) ? $this->validate_attachment_id( get_option( self::DEFAULT_OPTION, 0 ) ) : $this->get_migrated_attachment_id( 0 );
	}

	/**
	 * Whether an explicit upload or removal takes precedence over legacy data.
	 *
	 * @param int $user_id User ID, or zero for the site default.
	 * @return bool
	 */
	private function has_user_choice( $user_id ) {
		if ( $user_id ) {
			return metadata_exists( 'user', $user_id, self::user_meta_key( self::USER_META ) );
		}
		return null !== get_option( self::DEFAULT_OPTION, null );
	}

	/**
	 * Read the imported fallback independently of a user's explicit choice.
	 *
	 * @param int $user_id User ID, or zero for the site default.
	 * @return int
	 */
	private function get_migrated_attachment_id( $user_id ) {
		$id = $user_id ? get_user_meta( $user_id, self::user_meta_key( self::MIGRATED_USER_META ), true ) : get_option( self::MIGRATED_DEFAULT_OPTION, 0 );
		return $this->validate_attachment_id( $id );
	}

	/**
	 * Validate an attachment ID.
	 *
	 * @param mixed $attachment_id Possible attachment ID.
	 * @return int
	 */
	public function validate_attachment_id( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		return $attachment_id && wp_attachment_is_image( $attachment_id ) ? $attachment_id : 0;
	}

	/**
	 * Get an avatar URL, preferring managed media and falling back to legacy data.
	 *
	 * @param int  $user_id       User ID.
	 * @param int  $size          Requested size.
	 * @param bool $allow_default Whether the site default may be used.
	 * @return string
	 */
	public function get_url( $user_id, $size, $allow_default = true ) {
		$user_id = absint( $user_id );
		if ( $user_id > 0 ) {
			$attachment_id = $this->get_user_attachment_id( $user_id );
			if ( $attachment_id ) {
				return $this->attachment_url( $attachment_id, $size );
			}

			$legacy = $this->get_legacy_user_url( $user_id );
			if ( $legacy ) {
				return $legacy;
			}
		}

		if ( ! $allow_default ) {
			return '';
		}

		if ( $user_id > 0 ) {
			$role_attachment_id = $this->get_role_default_attachment_id_for_user( $user_id );
			if ( $role_attachment_id ) {
				return $this->attachment_url( $role_attachment_id, $size );
			}
		}

		$attachment_id = $this->get_default_attachment_id();
		if ( $attachment_id ) {
			return $this->attachment_url( $attachment_id, $size );
		}

		return $this->get_legacy_default_url();
	}

	/**
	 * Validate a role slug identity for storage and lock naming.
	 *
	 * @param mixed $role Candidate role slug.
	 * @return bool
	 */
	public function is_valid_role_slug( $role ) {
		return is_string( $role ) && '' !== $role && strlen( $role ) <= 64 && sanitize_key( $role ) === $role;
	}

	/**
	 * Exact attachment owner marker for a role default avatar.
	 *
	 * @internal
	 * @param string $role Validated role slug.
	 * @return string
	 */
	public function role_owner_name( $role ) {
		return 'role:' . $role;
	}

	/**
	 * Return validated role-default attachment mappings for the current site.
	 *
	 * @return array<string,int>
	 */
	public function get_role_defaults() {
		$raw = get_option( self::ROLE_DEFAULTS_OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$valid = array();
		foreach ( $raw as $role => $attachment_id ) {
			if ( ! $this->is_valid_role_slug( $role ) ) {
				continue;
			}
			$id = $this->validate_attachment_id( $attachment_id );
			if ( $id > 0 ) {
				$valid[ $role ] = $id;
			}
		}
		return $valid;
	}

	/**
	 * Return the validated default attachment ID for one role slug.
	 *
	 * @param string $role Role slug.
	 * @return int
	 */
	public function get_role_default_attachment_id( $role ) {
		if ( ! $this->is_valid_role_slug( $role ) ) {
			return 0;
		}
		$defaults = $this->get_role_defaults();
		return isset( $defaults[ $role ] ) ? (int) $defaults[ $role ] : 0;
	}

	/**
	 * Return the URL for one role's default avatar, or empty string.
	 *
	 * @param string $role Role slug.
	 * @param int    $size Requested display size in pixels.
	 * @return string
	 */
	public function get_role_default_url( $role, $size ) {
		$id = $this->get_role_default_attachment_id( $role );
		return $id ? $this->attachment_url( $id, $size ) : '';
	}

	/**
	 * Resolve a user's matching role-default attachment ID on the current site.
	 *
	 * Reads current-site capabilities directly so multisite blog switches never
	 * leak roles from another site, and matches in canonical wp_roles() order.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function get_role_default_attachment_id_for_user( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( $user_id < 1 ) {
			return 0;
		}
		$defaults = $this->get_role_defaults();
		if ( ! $defaults ) {
			return 0;
		}
		$caps = get_user_meta( $user_id, $wpdb->get_blog_prefix() . 'capabilities', true );
		if ( ! is_array( $caps ) || ! $caps ) {
			return 0;
		}
		$known_roles = wp_roles()->roles;
		if ( ! is_array( $known_roles ) ) {
			return 0;
		}
		foreach ( array_keys( $known_roles ) as $role_slug ) {
			if ( ! empty( $caps[ $role_slug ] ) && isset( $defaults[ $role_slug ] ) ) {
				return (int) $defaults[ $role_slug ];
			}
		}
		return 0;
	}

	/**
	 * Store an uploaded default avatar for a specific site role under the shared roles mutex.
	 *
	 * @param string                                 $field File input name.
	 * @param string                                 $role  Site role slug.
	 * @param array{x:float,y:float,zoom:float}|null $crop  Optional validated crop descriptor.
	 * @return int|WP_Error
	 */
	public function save_role_default_upload( $field, $role, $crop = null ) {
		if ( ! is_string( $field ) ) {
			return $this->storage_error();
		}
		if ( ! $this->is_valid_role_slug( $role ) ) {
			return new WP_Error( 'zmai_invalid_role', __( 'Choose a known site role.', 'author-or-user-image' ) );
		}
		$known = wp_roles()->roles;
		if ( ! is_array( $known ) || ! isset( $known[ $role ] ) ) {
			return new WP_Error( 'zmai_invalid_role', __( 'Choose a known site role.', 'author-or-user-image' ) );
		}
		if ( null !== $crop ) {
			if ( ! is_array( $crop ) || ! isset( $crop['x'], $crop['y'], $crop['zoom'] ) ) {
				return new WP_Error( 'zmai_invalid_crop', __( 'Choose a valid crop focal point and zoom level.', 'author-or-user-image' ) );
			}
			$crop = Image_Processor::parse_crop( $crop['x'], $crop['y'], $crop['zoom'] );
			if ( is_wp_error( $crop ) ) {
				return $crop;
			}
		}
		$field = sanitize_key( $field );

		return $this->lock->with_named_lock(
			self::ROLES_LOCK,
			function () use ( $field, $role, $crop ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
				}
				$known_fresh = wp_roles()->roles;
				if ( ! is_array( $known_fresh ) || ! isset( $known_fresh[ $role ] ) ) {
					return new WP_Error( 'zmai_invalid_role', __( 'Choose a known site role.', 'author-or-user-image' ) );
				}
				// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authenticated handler verifies role-specific nonce; file fields are strictly validated here.
				$file = isset( $_FILES[ $field ] ) && is_array( $_FILES[ $field ] ) ? $_FILES[ $field ] : array();
				foreach ( array( 'tmp_name', 'name', 'size', 'error' ) as $key ) {
					if ( ! isset( $file[ $key ] ) || ! is_scalar( $file[ $key ] ) ) {
						return new WP_Error( 'zmai_upload_failed', __( 'The image upload did not complete.', 'author-or-user-image' ) );
					}
				}
				if ( in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
					return new WP_Error( 'zmai_upload_size', __( 'The image exceeds this site’s upload limit.', 'author-or-user-image' ) );
				}
				if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_string( $file['name'] ) ) {
					return new WP_Error( 'zmai_upload_failed', __( 'The image upload did not complete.', 'author-or-user-image' ) );
				}
				if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
					return new WP_Error( 'zmai_upload_provenance', __( 'Choose a newly uploaded image.', 'author-or-user-image' ) );
				}
				$validated = Image_Processor::validate_local_image( $file['tmp_name'], $file['name'] );
				if ( is_wp_error( $validated ) ) {
					return $validated;
				}
				if ( 'image/jpeg' === $validated['type'] && ! function_exists( 'exif_read_data' ) ) {
					return new WP_Error( 'zmai_jpeg_exif_unavailable', __( 'JPEG processing requires server EXIF support.', 'author-or-user-image' ) );
				}
				$validated = Image_Metadata::sanitize(
					$file['tmp_name'],
					$file['name'],
					array(
						'owner'  => 0,
						'source' => 'role_default',
						'role'   => $role,
					)
				);
				if ( is_wp_error( $validated ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged -- Verified private PHP upload staging cleanup.
					@unlink( $file['tmp_name'] );
					return $validated;
				}
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authenticated handler verified nonce; core needs sanitized staging size.
				$_FILES[ $field ]['size'] = $validated['filesize'];
				$this->load_media_api();
				$this->lock->mark_mutation();
				$owner_name = $this->role_owner_name( $role );
				$meta_input = array( self::ATTACHMENT_OWNER_META => $owner_name );
				if ( null !== $crop ) {
					$meta_input[ self::CROP_META ] = $crop;
				}
				$attachment_id = $this->stage_media(
					function () use ( $field, $role, $meta_input ) {
						return media_handle_upload(
							$field,
							0,
							array(
								/* translators: %s: WordPress role slug. */
								'post_title'  => sprintf( __( 'Default avatar for role %s', 'author-or-user-image' ), $role ),
								'post_author' => 0,
								'meta_input'  => $meta_input,
							),
							array(
								'test_form'                => false,
								'unique_filename_callback' => static function ( $directory, $name, $extension ) {
									return wp_unique_filename( $directory, 'zmai-role-' . wp_generate_uuid4() . $extension );
								},
							)
						);
					}
				);
				if ( is_wp_error( $attachment_id ) ) {
					return $attachment_id;
				}
				$ready = $this->prepare_owned_attachment( $attachment_id, $owner_name, $validated['type'], $validated, $crop );
				if ( ! is_wp_error( $ready ) && ! current_user_can( 'manage_options' ) ) {
					$ready = new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
				}
				if ( ! is_wp_error( $ready ) ) {
					$current      = $this->read_value( 0, '', self::ROLE_DEFAULTS_OPTION );
					$map          = is_array( $current ) ? $current : array();
					$map[ $role ] = $attachment_id;
					$ready        = $this->write_value( 0, '', self::ROLE_DEFAULTS_OPTION, $map );
					if ( ! is_wp_error( $ready ) ) {
						$ready = $this->cleanup_owned_by_owner( $owner_name, $attachment_id );
					}
				}
				return is_wp_error( $ready ) ? $this->rollback_unmapped_role( $attachment_id, $role, $ready ) : $attachment_id;
			}
		);
	}

	/**
	 * Remove a role's default avatar and clean up all media owned by that role.
	 *
	 * Permits cleaning up slugs for roles that were previously removed.
	 *
	 * @param string $role Role slug.
	 * @return true|WP_Error
	 */
	public function delete_role_default_avatar( $role ) {
		if ( ! $this->is_valid_role_slug( $role ) ) {
			return new WP_Error( 'zmai_invalid_role', __( 'Choose a known site role.', 'author-or-user-image' ) );
		}
		return $this->lock->with_named_lock(
			self::ROLES_LOCK,
			function () use ( $role ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return new WP_Error( 'zmai_forbidden', __( 'You are not allowed to do that.', 'author-or-user-image' ) );
				}
				$current = $this->read_value( 0, '', self::ROLE_DEFAULTS_OPTION );
				$map     = is_array( $current ) ? $current : array();
				$known   = wp_roles()->roles;
				if ( ! array_key_exists( $role, $map ) && ( ! is_array( $known ) || ! isset( $known[ $role ] ) ) ) {
					return new WP_Error( 'zmai_invalid_role', __( 'Choose a known site role.', 'author-or-user-image' ) );
				}
				if ( array_key_exists( $role, $map ) ) {
					unset( $map[ $role ] );
					$written = $this->write_value( 0, '', self::ROLE_DEFAULTS_OPTION, $map ? $map : null );
					if ( is_wp_error( $written ) ) {
						return $written;
					}
				}
				return $this->cleanup_owned_by_owner( $this->role_owner_name( $role ) );
			}
		);
	}

	/**
	 * Remove a staged role attachment only when it was not committed into the role defaults map.
	 *
	 * @param int      $id    Staged attachment ID.
	 * @param string   $role  Role slug.
	 * @param WP_Error $error Original error.
	 * @return WP_Error
	 */
	private function rollback_unmapped_role( $id, $role, $error ) {
		$data = $error->get_error_data();
		if ( is_array( $data ) && ! empty( $data['recovery'] ) ) {
			return $error;
		}
		$current   = $this->read_value( 0, '', self::ROLE_DEFAULTS_OPTION );
		$committed = is_array( $current ) && isset( $current[ $role ] ) ? (int) $current[ $role ] : 0;
		if ( (int) $id !== $committed ) {
			$cleanup = $this->delete_attachment_checked( $id );
			if ( is_wp_error( $cleanup ) ) {
				return $cleanup;
			}
		}
		return $error;
	}

	/**
	 * Safely regenerate 1x and 2x square renditions for a user or site default avatar.
	 *
	 * Uses a metadata-before-delete protocol and protects any file still referenced
	 * by another WordPress size (such as pre-3.3.0 thumbnails sharing a filename).
	 *
	 * @param int  $user_id User ID, or zero for the site default.
	 * @param bool $force   Rebuild even when current squares already match configured size.
	 * @param bool $dry_run Inspect and report without mutating files or metadata.
	 * @return array{status:string,attachment_id:int}|WP_Error
	 */
	public function regenerate_avatar( $user_id, $force = false, $dry_run = false ) {
		$user_id = absint( $user_id );
		return $this->with_owner_lock(
			$user_id,
			function () use ( $user_id, $force, $dry_run ) {
				if ( $user_id > 0 && ( ! $this->user_exists_fresh( $user_id ) || $this->is_blocked_fresh( $user_id ) ) ) {
					return array(
						'status'        => 'skipped',
						'attachment_id' => 0,
					);
				}
				$explicit = $this->read_value( $user_id, self::USER_META, self::DEFAULT_OPTION );
				if ( null !== $explicit ) {
					$id = $this->validate_attachment_id( $explicit );
				} else {
					$id = $this->validate_attachment_id( $this->read_value( $user_id, self::MIGRATED_USER_META, self::MIGRATED_DEFAULT_OPTION ) );
				}
				if ( ! $id ) {
					return array(
						'status'        => 'none',
						'attachment_id' => 0,
					);
				}
				return $this->regenerate_attachment_locked( $id, $this->owner_name( $user_id ), $user_id, (bool) $force, (bool) $dry_run );
			}
		);
	}

	/**
	 * Safely regenerate 1x and 2x square renditions for one role's default avatar.
	 *
	 * @param string $role    Role slug.
	 * @param bool   $force   Rebuild even when current squares already match configured size.
	 * @param bool   $dry_run Inspect and report without mutating files or metadata.
	 * @return array{status:string,attachment_id:int}|WP_Error
	 */
	public function regenerate_role_default( $role, $force = false, $dry_run = false ) {
		if ( ! $this->is_valid_role_slug( $role ) ) {
			return new WP_Error( 'zmai_invalid_role', __( 'Choose a known site role.', 'author-or-user-image' ) );
		}
		return $this->lock->with_named_lock(
			self::ROLES_LOCK,
			function () use ( $role, $force, $dry_run ) {
				$current = $this->read_value( 0, '', self::ROLE_DEFAULTS_OPTION );
				$id      = is_array( $current ) && isset( $current[ $role ] ) ? $this->validate_attachment_id( $current[ $role ] ) : 0;
				if ( ! $id ) {
					return array(
						'status'        => 'none',
						'attachment_id' => 0,
					);
				}
				return $this->regenerate_attachment_locked( $id, $this->role_owner_name( $role ), 0, (bool) $force, (bool) $dry_run );
			}
		);
	}

	/**
	 * Regenerate square derivatives for one owned attachment under its active lock.
	 *
	 * @param int    $id            Attachment ID.
	 * @param string $owner_name    Exact owner marker string.
	 * @param int    $owner_user_id Numeric owner ID (0 for defaults/roles) for filter context.
	 * @param bool   $force         Force rebuild even when squares already match.
	 * @param bool   $dry_run       Report without modifying files or metadata.
	 * @return array{status:string,attachment_id:int}|WP_Error
	 * @throws \Throwable When a database failure occurs during metadata update.
	 */
	private function regenerate_attachment_locked( $id, $owner_name, $owner_user_id, $force, $dry_run ) {
		global $wpdb;
		if ( ! wp_attachment_is_image( $id ) || ! $this->owns_attachment_by_owner( $id, $owner_name ) ) {
			return array(
				'status'        => 'none',
				'attachment_id' => 0,
			);
		}
		$file = get_attached_file( $id, true );
		if ( ! $this->is_uploads_file( $file ) ) {
			return array(
				'status'        => 'missing_file',
				'attachment_id' => $id,
			);
		}
		$original = Image_Processor::validate_local_image( $file, basename( $file ) );
		if ( is_wp_error( $original ) ) {
			return $original;
		}
		$meta = wp_get_attachment_metadata( $id, true );
		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			return $this->storage_error();
		}
		if ( ! isset( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
			$meta['sizes'] = array();
		}
		$crop       = Image_Processor::normalize_stored_crop( get_post_meta( $id, self::CROP_META, true ) );
		$box        = Image_Processor::compute_crop_box( $original['width'], $original['height'], $crop );
		$configured = $this->get_size();
		$target_1x  = min( $configured, $box['side'] );
		$target_2x  = min( min( 1024, $configured * 2 ), $box['side'] );
		$need_2x    = $target_2x > $target_1x;
		$marker     = get_post_meta( $id, self::SQUARE_VERSION_META, true );
		$ok_1x      = $this->valid_square( $file, $meta['sizes']['zmai-avatar'] ?? null, $target_1x, $original['type'] );
		$ok_2x      = $need_2x
			? $this->valid_square( $file, $meta['sizes']['zmai-avatar-2x'] ?? null, $target_2x, $original['type'] )
			: ! isset( $meta['sizes']['zmai-avatar-2x'] );

		if ( ! $force && '1' === (string) $marker && $ok_1x && $ok_2x ) {
			return array(
				'status'        => 'skipped',
				'attachment_id' => $id,
			);
		}
		if ( $dry_run ) {
			return array(
				'status'        => 'would_regenerate',
				'attachment_id' => $id,
			);
		}

		$targets = array( 'zmai-avatar' => $target_1x );
		if ( $need_2x ) {
			$targets['zmai-avatar-2x'] = $target_2x;
		}
		$this->load_media_api();
		$saved = Image_Processor::create_squares( $file, $targets, $crop );
		if ( is_wp_error( $saved ) ) {
			$data = $saved->get_error_data();
			if ( is_array( $data ) && ! empty( $data['cleanup_files'] ) ) {
				foreach ( $data['cleanup_files'] as $index => $filename ) {
					$meta['sizes'][ 'zmai-avatar-failed-' . $index ] = array( 'file' => $filename );
				}
				$this->lock->mark_mutation();
				wp_update_attachment_metadata( $id, $meta );
				if ( ! $this->confirm_post_meta( $id, '_wp_attachment_metadata', $meta ) ) {
					return $this->storage_error( true );
				}
			}
			return $saved;
		}

		/**
		 * Opt out of metadata stripping for regenerated derivatives through trusted PHP only.
		 *
		 * @param bool  $strip   Remove descriptive metadata from generated squares. Default true.
		 * @param array $context Trusted owner ID and regenerate source.
		 */
		$strip = apply_filters(
			'zmai_strip_image_metadata',
			true,
			array(
				'owner'  => (int) $owner_user_id,
				'source' => 'regenerate',
			)
		);
		if ( $strip ) {
			$icc = Image_Metadata::extract_rgb_icc( $file );
			foreach ( $saved as $size_key => $entry ) {
				$clean = Image_Metadata::sanitize_generated( $entry['path'], $icc );
				if ( is_wp_error( $clean ) ) {
					foreach ( $saved as $cleanup_entry ) {
						wp_delete_file( $cleanup_entry['path'] );
					}
					return $clean;
				}
				$saved[ $size_key ]['filesize'] = $clean['filesize'];
			}
		}

		// Collect previously tracked square filenames before updating metadata.
		$old_files = array();
		foreach ( array( 'zmai-avatar', 'zmai-avatar-2x', 'zmai-avatar-previous' ) as $old_key ) {
			if ( ! empty( $meta['sizes'][ $old_key ]['file'] ) && is_string( $meta['sizes'][ $old_key ]['file'] ) ) {
				$old_files[] = $meta['sizes'][ $old_key ]['file'];
			}
		}
		foreach ( array_keys( $meta['sizes'] ) as $existing_key ) {
			if ( 0 === strpos( (string) $existing_key, 'zmai-avatar-superseded-' ) && ! empty( $meta['sizes'][ $existing_key ]['file'] ) && is_string( $meta['sizes'][ $existing_key ]['file'] ) ) {
				$old_files[] = $meta['sizes'][ $existing_key ]['file'];
				unset( $meta['sizes'][ $existing_key ] );
			}
		}
		unset( $meta['sizes']['zmai-avatar-previous'] );
		if ( ! $need_2x ) {
			unset( $meta['sizes']['zmai-avatar-2x'] );
		}
		foreach ( $saved as $size_key => $entry ) {
			$meta['sizes'][ $size_key ] = array(
				'file'      => $entry['file'],
				'width'     => $entry['width'],
				'height'    => $entry['height'],
				'mime-type' => $entry['mime-type'],
				'filesize'  => $entry['filesize'],
			);
		}

		// Compute live-reference set so shared filenames (e.g. pre-3.3.0 thumbnail) are never deleted.
		$live_refs = $this->attachment_live_filenames( $id, $file, $meta );
		$to_delete = array();
		foreach ( array_values( array_unique( $old_files ) ) as $old_name ) {
			if ( basename( $old_name ) === $old_name && ! isset( $live_refs[ $old_name ] ) ) {
				$to_delete[] = $old_name;
			}
		}

		// Metadata-before-delete: keep superseded filenames in metadata until deletion is confirmed.
		$superseded_keys = array();
		foreach ( $to_delete as $idx => $old_name ) {
			$skey                     = 'zmai-avatar-superseded-' . $idx;
			$meta['sizes'][ $skey ]   = array( 'file' => $old_name );
			$superseded_keys[ $skey ] = $old_name;
		}

		$this->lock->mark_mutation();
		$failed = false;
		try {
			wp_update_attachment_metadata( $id, $meta );
		} catch ( \Throwable $error ) {
			if ( $wpdb->last_error ) {
				throw $error;
			}
			$failed = true;
		}
		$confirmed = $this->confirm_post_meta( $id, '_wp_attachment_metadata', $meta );
		if ( $failed || ! $confirmed ) {
			// If uncertain whether the DB write landed, keep files and retain recovery fence.
			if ( $confirmed ) {
				return $this->storage_error( true );
			}
			$any_remaining = false;
			foreach ( $saved as $entry ) {
				wp_delete_file( $entry['path'] );
				clearstatcache( true, $entry['path'] );
				if ( is_file( $entry['path'] ) ) {
					$any_remaining = true;
				}
			}
			return $this->storage_error( $any_remaining );
		}

		if (
			! $this->valid_square( $file, $meta['sizes']['zmai-avatar'] ?? null, $target_1x, $original['type'] )
			|| ( $need_2x && ! $this->valid_square( $file, $meta['sizes']['zmai-avatar-2x'] ?? null, $target_2x, $original['type'] ) )
		) {
			return $this->storage_error( true );
		}

		try {
			update_post_meta( $id, self::SQUARE_VERSION_META, 1 );
		} catch ( \Throwable $error ) {
			if ( $wpdb->last_error ) {
				throw $error;
			}
			return $this->storage_error( true );
		}
		if ( ! $this->confirm_post_meta( $id, self::SQUARE_VERSION_META, 1 ) ) {
			return $this->storage_error( true );
		}

		// Delete unreferenced superseded files and prune confirmed deletions from metadata.
		$delete_failed = false;
		$dir           = dirname( $file );
		foreach ( $superseded_keys as $skey => $old_name ) {
			$old_path = $dir . '/' . $old_name;
			if ( is_file( $old_path ) && $this->is_uploads_file( $old_path ) ) {
				wp_delete_file( $old_path );
				clearstatcache( true, $old_path );
			}
			if ( is_file( $old_path ) ) {
				$delete_failed = true;
			} else {
				unset( $meta['sizes'][ $skey ] );
			}
		}

		if ( $superseded_keys ) {
			wp_update_attachment_metadata( $id, $meta );
			if ( ! $this->confirm_post_meta( $id, '_wp_attachment_metadata', $meta ) ) {
				return $this->storage_error( true );
			}
		}

		self::reset_request_cache();
		if ( $delete_failed ) {
			return $this->storage_error();
		}

		return array(
			'status'        => 'regenerated',
			'attachment_id' => $id,
		);
	}

	/**
	 * Collect all basenames currently referenced by an attachment outside superseded slots.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $file Effective original path.
	 * @param array  $meta Attachment metadata array.
	 * @return array<string,bool>
	 */
	private function attachment_live_filenames( $id, $file, array $meta ) {
		$refs = array( basename( $file ) => true );
		foreach ( array( 'original_image', 'source_image' ) as $key ) {
			if ( ! empty( $meta[ $key ] ) && is_string( $meta[ $key ] ) ) {
				$refs[ basename( $meta[ $key ] ) ] = true;
			}
		}
		foreach ( $meta['sizes'] ?? array() as $size_key => $size_entry ) {
			if ( 0 === strpos( (string) $size_key, 'zmai-avatar-superseded-' ) ) {
				continue;
			}
			if ( ! empty( $size_entry['file'] ) && is_string( $size_entry['file'] ) ) {
				$refs[ basename( $size_entry['file'] ) ] = true;
			}
		}
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		foreach ( is_array( $backups ) ? $backups : array() as $backup_entry ) {
			if ( ! empty( $backup_entry['file'] ) && is_string( $backup_entry['file'] ) ) {
				$refs[ basename( $backup_entry['file'] ) ] = true;
			}
		}
		return $refs;
	}

	/**
	 * Remove a user avatar attachment and its legacy fallback.
	 *
	 * @param int $user_id User ID.
	 * @return bool|WP_Error Shared-original retention on success, or a retryable busy/storage/cleanup error.
	 */
	public function delete_user_avatar( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return $this->storage_error();
		}
		$had    = false;
		$result = $this->with_owner_lock(
			$user_id,
			function () use ( $user_id, &$had ) {
				$had = $this->has_stored_avatar( $user_id );
				return $this->delete_avatar_locked( $user_id );
			}
		);
		if ( $had && ! is_wp_error( $result ) ) {
			/**
			 * Fires after a user's avatar was removed and the user is left without one.
			 *
			 * It fires when the user or an administrator removes the avatar, when uploads are
			 * disabled for the user, which removes it, and when the user's personal data is erased.
			 * It does not fire when one avatar replaces another, when the user account is deleted,
			 * or for the site and role defaults.
			 *
			 * @since 3.7.7
			 *
			 * @param int $user_id User whose avatar was removed.
			 */
			do_action( 'zmai_avatar_removed', $user_id );
		}
		return $result;
	}

	/**
	 * Whether a user has an avatar that a removal would take away. Caller owns the mutex.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function has_stored_avatar( $user_id ) {
		$explicit = $this->read_value( $user_id, self::USER_META, self::DEFAULT_OPTION );
		if ( null !== $explicit ) {
			if ( $this->validate_attachment_id( $explicit ) > 0 ) {
				return true;
			}
			if ( '0' === (string) $explicit ) {
				// A stored zero means the avatar was removed, and no older source is used then.
				return false;
			}
			// An explicit choice hides the imported attachment, as in get_user_attachment_id().
			// A picture from before 3.0 can still be shown, when the choice points at an
			// attachment that no longer exists; has_avatar() answers the same way.
		} elseif ( $this->validate_attachment_id( $this->read_value( $user_id, self::MIGRATED_USER_META, self::MIGRATED_DEFAULT_OPTION ) ) > 0 ) {
			return true;
		}
		// The stored zero was ruled out above from the database; the cached copy of the user's
		// meta, which may be older, is not asked again.
		$path = $this->get_legacy_user_path( $user_id, true );
		return is_string( $path ) && '' !== $path && is_file( $path );
	}

	/**
	 * Confirmed default removal, including historical default orphans.
	 *
	 * @return true|WP_Error
	 */
	public function delete_default_avatar() {
		$result = $this->with_owner_lock(
			0,
			function () {
				return $this->delete_avatar_locked( 0 );
			}
		);
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Shared legacy retention on success. Caller owns the mutex.
	 *
	 * @internal
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return bool|WP_Error
	 */
	public function delete_avatar_locked( $user_id ) {
		$path   = $user_id ? $this->get_legacy_user_path( $user_id, true ) : $this->get_legacy_default_path( true );
		$result = $this->write_value( $user_id, self::USER_META, self::DEFAULT_OPTION, 0 );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result = $this->cleanup_owned( $user_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result = $this->write_value( $user_id, self::MIGRATED_USER_META, self::MIGRATED_DEFAULT_OPTION, null );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $path && is_file( $path ) ) {
			if ( is_multisite() ) {
				self::reset_request_cache();
				return true;
			}
			wp_delete_file( $path );
			clearstatcache( true, $path );
			self::reset_request_cache();
			if ( is_file( $path ) ) {
				return $this->storage_error();
			}
		}
		return false;
	}

	/**
	 * Whether a user is blocked from using this plugin.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function is_blocked( $user_id ) {
		if ( get_user_meta( $user_id, self::user_meta_key( self::BLOCKED_META ), true ) ) {
			return true;
		}

		$user    = get_userdata( $user_id );
		$blocked = get_option( self::LEGACY_BLOCK_OPTION, array() );
		return $user && is_array( $blocked ) && in_array( $user->user_login, $blocked, true );
	}

	/**
	 * Set or remove the blocked state.
	 *
	 * @param int  $user_id User ID.
	 * @param bool $blocked Blocked state.
	 * @return true|WP_Error Confirmed block change and required cleanup, or an error.
	 */
	public function set_blocked( $user_id, $blocked ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return $this->storage_error();
		}
		$blocked = (bool) $blocked;
		$was     = $blocked;
		$had     = false;
		$result  = $this->with_owner_lock(
			$user_id,
			function () use ( $user_id, $blocked, &$was, &$had ) {
				$was    = (bool) $this->is_blocked_fresh( $user_id );
				$result = $this->write_value( $user_id, self::BLOCKED_META, '', $blocked ? 1 : null );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( $blocked ) {
					$had    = $this->has_stored_avatar( $user_id );
					$result = $this->delete_avatar_locked( $user_id );
					if ( is_wp_error( $result ) ) {
						$had = false;
						return $result;
					}
				}
				return $this->sync_legacy_block_option( $user_id );
			},
			true
		);
		// Fired only after the whole change went through: after a failure the block is half
		// done and the owner lock may still be held, so a listener could not work on the avatar.
		if ( $had && ! is_wp_error( $result ) ) {
			/** This action is documented in includes/class-image-store.php */
			do_action( 'zmai_avatar_removed', $user_id );
		}
		if ( ! is_wp_error( $result ) && $was !== $blocked ) {
			/**
			 * Fires after avatar uploads were disabled or allowed again for a user.
			 *
			 * It fires only when the setting changed. When uploads are disabled the user's avatar
			 * is removed first, and "zmai_avatar_removed" fires before this action. A personal data
			 * erasure allows uploads again and fires it with false.
			 *
			 * @since 3.7.7
			 *
			 * @param int  $user_id User the setting belongs to.
			 * @param bool $blocked True when uploads are now disabled, false when allowed.
			 */
			do_action( 'zmai_avatar_block_changed', $user_id, $blocked );
		}
		return $result;
	}

	/**
	 * Fresh canonical list, while holding the shared block-list mutex.
	 *
	 * @internal
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return true|WP_Error
	 */
	public function sync_legacy_block_option( $user_id ) {
		global $wpdb;
		$logins = $this->database_values( $wpdb->prepare( "SELECT DISTINCT u.user_login FROM %i u INNER JOIN %i m ON u.ID = m.user_id WHERE m.meta_key = %s AND m.meta_value = '1' ORDER BY u.ID", $wpdb->users, $wpdb->usermeta, self::user_meta_key( self::BLOCKED_META ) ) );
		// Preserve unrelated, possibly not-yet-imported legacy entries. Only this
		// owner's old login is replaced by its canonical state under both locks.
		$legacy = $this->read_value( 0, '', self::LEGACY_BLOCK_OPTION );
		if ( null === $legacy && ! $logins ) {
			return true;
		}
		$login  = $this->user_login_fresh( $user_id );
		$legacy = is_array( $legacy ) ? $legacy : array();
		if ( '' !== $login ) {
			$legacy = array_values( array_diff( $legacy, array( $login ) ) );
		}
		return $this->write_value( 0, '', self::LEGACY_BLOCK_OPTION, array_values( array_unique( array_merge( $legacy, $logins ) ) ) );
	}

	/**
	 * Return the legacy upload directory.
	 *
	 * @return array{path:string,url:string}
	 */
	private function get_legacy_directory() {
		// Version 2.0.2 wrote here even with custom uploads or on subsites.
		return array(
			'path' => WP_CONTENT_DIR . '/uploads/author-image',
			'url'  => content_url( '/uploads/author-image' ),
		);
	}

	/**
	 * Whether files of an avatar are still stored for a user who no longer has that avatar.
	 *
	 * A removal writes "no avatar" first and deletes the files after it. When the deletion
	 * fails, the user shows no avatar while the image is still on the server.
	 *
	 * @since 3.4.1
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has_avatar_leftovers( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return false;
		}
		try {
			$ids = $this->database_values( $wpdb->prepare( "SELECT p.ID FROM %i p INNER JOIN %i m ON p.ID = m.post_id WHERE p.post_type = 'attachment' AND m.meta_key = %s AND m.meta_value = %s LIMIT 1", $wpdb->posts, $wpdb->postmeta, self::ATTACHMENT_OWNER_META, $this->owner_name( $user_id ) ) );
		} catch ( \Throwable $error ) {
			// A failed query is treated as "something may be left", so the caller tries the
			// removal and reports the error that comes back from it.
			return true;
		}
		if ( $ids ) {
			return true;
		}
		$path = is_multisite() ? '' : $this->get_legacy_user_path( $user_id, true );
		return is_string( $path ) && '' !== $path && is_file( $path );
	}

	/**
	 * Whether a user has an avatar of their own: a stored attachment, or an image from before
	 * 3.0 that is still on disk and has not been removed.
	 *
	 * @since 3.4.1
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has_avatar( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return false;
		}
		if ( $this->get_user_attachment_id( $user_id ) > 0 ) {
			return true;
		}
		$path = $this->get_legacy_user_path( $user_id );
		return is_string( $path ) && '' !== $path && is_file( $path );
	}

	/**
	 * Return a legacy user-image path.
	 *
	 * @param int  $user_id         User ID.
	 * @param bool $include_removed Include a locally suppressed shared original.
	 * @return string
	 */
	public function get_legacy_user_path( $user_id, $include_removed = false ) {
		if ( ! $include_removed && '0' === (string) get_user_meta( $user_id, self::user_meta_key( self::USER_META ), true ) ) {
			return '';
		}
		$user = get_userdata( $user_id );
		if ( ! $user || false !== strpbrk( $user->user_login, '/\\' ) ) {
			return '';
		}

		$directory = $this->get_legacy_directory();
		$filename  = $user->user_login . '.jpg';
		return trailingslashit( $directory['path'] ) . $filename;
	}

	/**
	 * Whether the legacy upload directory currently exists (memoized once per request).
	 *
	 * @internal
	 * @return bool
	 */
	public function has_legacy_directory() {
		$directory = $this->get_legacy_directory();
		$dir_path  = $directory['path'];
		if ( ! array_key_exists( $dir_path, self::$legacy_dir_cache ) ) {
			self::$legacy_dir_cache[ $dir_path ] = is_dir( $dir_path );
		}
		return self::$legacy_dir_cache[ $dir_path ];
	}

	/**
	 * Return the legacy directory path for migration checks.
	 *
	 * @internal
	 * @return string
	 */
	public function get_legacy_directory_path() {
		$directory = $this->get_legacy_directory();
		return $directory['path'];
	}

	/**
	 * Memoized filemtime lookup for a legacy file inside uploads/author-image.
	 *
	 * Avoids per-user stat() storms when the legacy directory does not exist, and
	 * bounds per-path checks to 500 entries per request when it does exist.
	 *
	 * @param string $path Full legacy file path.
	 * @return int|false Modification timestamp, or false when absent.
	 */
	private function legacy_file_mtime( $path ) {
		if ( '' === $path || ! $this->has_legacy_directory() ) {
			return false;
		}
		if ( array_key_exists( $path, self::$legacy_file_cache ) ) {
			return self::$legacy_file_cache[ $path ];
		}
		$mtime = is_file( $path ) ? filemtime( $path ) : false;
		if ( count( self::$legacy_file_cache ) >= 500 ) {
			self::$legacy_file_cache = array();
		}
		self::$legacy_file_cache[ $path ] = false !== $mtime ? (int) $mtime : false;
		return self::$legacy_file_cache[ $path ];
	}

	/**
	 * Return a cache-busted legacy user-image URL when it exists.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private function get_legacy_user_url( $user_id ) {
		if ( ! $this->has_legacy_directory() ) {
			return '';
		}
		$user = get_userdata( $user_id );
		$path = $this->get_legacy_user_path( $user_id );
		if ( ! $user || ! $path ) {
			return '';
		}
		$mtime = $this->legacy_file_mtime( $path );
		if ( false === $mtime ) {
			return '';
		}

		$directory = $this->get_legacy_directory();
		$filename  = $user->user_login . '.jpg';
		return add_query_arg( 'ver', (string) $mtime, trailingslashit( $directory['url'] ) . rawurlencode( $filename ) );
	}

	/**
	 * Return the legacy default-image path.
	 *
	 * @param bool $include_removed Whether to include a locally suppressed legacy original.
	 * @return string
	 */
	public function get_legacy_default_path( $include_removed = false ) {
		if ( ! $include_removed && '0' === (string) get_option( self::DEFAULT_OPTION, null ) ) {
			return '';
		}
		$directory = $this->get_legacy_directory();
		return trailingslashit( $directory['path'] ) . 'author_default.jpg';
	}

	/**
	 * Return a cache-busted legacy default-image URL when it exists.
	 *
	 * @return string
	 */
	private function get_legacy_default_url() {
		if ( ! $this->has_legacy_directory() ) {
			return '';
		}
		$path  = $this->get_legacy_default_path();
		$mtime = $this->legacy_file_mtime( $path );
		if ( false === $mtime ) {
			return '';
		}

		$directory = $this->get_legacy_directory();
		return add_query_arg( 'ver', (string) $mtime, trailingslashit( $directory['url'] ) . 'author_default.jpg' );
	}

	/**
	 * Run a media or block mutation under its owner lock.
	 *
	 * @param int      $user_id User ID, or zero for the default avatar.
	 * @param callable $callback Lifecycle mutation callback.
	 * @param bool     $block_list Whether to acquire the shared block-list mutex first.
	 * @return mixed|WP_Error
	 */
	private function with_owner_lock( $user_id, $callback, $block_list = false ) {
		return $this->lock->with_owner_lock( $user_id, $callback, $block_list );
	}
}
