<?php
/**
 * Main plugin integration.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

use WP_Comment;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Connects avatar storage to WordPress.
 */
final class Plugin {
	/** WP-Cron hook that runs the data upgrade without an administrator visit. */
	const UPGRADE_HOOK = 'zmai_data_upgrade';

	/** Per-version count of scheduled upgrade passes. */
	const UPGRADE_ATTEMPTS_OPTION = 'zmai_data_upgrade_attempts';

	/** Scheduled passes allowed for one plugin version. */
	const UPGRADE_MAX_ATTEMPTS = 20;

	/** Seconds between scheduled passes after the first. */
	const UPGRADE_RETRY_DELAY = 600;

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance;

	/**
	 * Image storage service.
	 *
	 * @var Image_Store
	 */
	private $store;

	/**
	 * Legacy import coordinator.
	 *
	 * @var Migration
	 */
	private $migration;

	/**
	 * Account and privacy cleanup.
	 *
	 * @var User_Cleanup
	 */
	private $cleanup;

	/**
	 * Local-only fallback service.
	 *
	 * @var Local_Fallback
	 */
	private $fallback;

	/**
	 * User IDs found by email during this request, with zero for an email no user has.
	 *
	 * @var array<string,int>
	 */
	private $users_by_email = array();

	/**
	 * Return the plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Activation callback.
	 *
	 * @return void
	 */
	public static function activate() {
		$store = new Image_Store();
		( new Migration( $store ) )->maybe_migrate();
	}

	/**
	 * Deactivation callback.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::UPGRADE_HOOK );
	}

	/**
	 * Register runtime hooks.
	 */
	private function __construct() {
		$this->store     = new Image_Store();
		$this->migration = new Migration( $this->store );
		$this->cleanup   = new User_Cleanup( $this->store );
		$this->fallback  = new Local_Fallback( $this->store );

		add_filter( 'pre_get_avatar_data', array( $this, 'filter_avatar_data' ), 10, 2 );
		add_filter( 'get_avatar_url', array( $this, 'enforce_local_only_url' ), PHP_INT_MAX, 3 );
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_ajax_media_library' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_list_media_library' ) );
		add_filter( 'rest_attachment_query', array( $this, 'filter_rest_media_library' ), 10, 2 );
		add_filter( 'wp_untrash_post_status', array( $this, 'filter_untrash_status' ), PHP_INT_MAX, 2 );
		add_action( 'user_register', array( $this, 'forget_email_lookups' ) );
		add_action( 'profile_update', array( $this, 'forget_email_lookups' ) );
		add_action( 'clean_user_cache', array( $this, 'forget_email_lookups' ) );
		add_action( 'delete_user', array( $this, 'delete_user_data' ) );
		add_action( 'wpmu_delete_user', array( $this, 'delete_network_user_data' ) );
		add_action( 'deleted_user', array( $this, 'finish_user_deletion' ) );
		add_action( 'init', array( $this, 'schedule_data_upgrade' ) );
		add_action( self::UPGRADE_HOOK, array( $this, 'run_scheduled_data_upgrade' ) );

		if ( is_admin() ) {
			new Admin( $this->store );
			if ( ! is_network_admin() && ! is_user_admin() ) {
				new Profile_Admin( $this->store );
			}
			( new Import_Admin( $this->migration ) )->register();
			add_action( 'admin_init', array( $this, 'maybe_migrate' ) );
			add_action( 'admin_notices', array( $this->migration, 'migration_notice' ) );
		}

		new Front_End( $this->store );
		new Site_Health( $this->store, $this->migration );
		new Privacy( $this->store, $this->cleanup );
		new REST_API( $this->store );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			CLI::register( $this->store, $this->migration );
		}
	}

	/**
	 * Hide plugin-owned avatar attachments from the Media Library Grid and Media Modal by default.
	 *
	 * @param array $query WP_Query arguments.
	 * @return array
	 */
	public function filter_ajax_media_library( $query ) {
		if ( ! is_array( $query ) || ! $this->should_hide_media_library_avatars() ) {
			return $query;
		}
		$query['meta_query'] = self::merge_hide_avatars_meta_query( $query['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Media Library exclusion of plugin-owned avatar attachments.
		return $query;
	}

	/**
	 * Hide plugin-owned avatar attachments from the Media Library List screen (upload.php) by default.
	 *
	 * @param \WP_Query $query Current query instance.
	 * @return void
	 */
	public function filter_list_media_library( $query ) {
		if ( ! $query instanceof \WP_Query || ! is_admin() || ! $query->is_main_query() || $query->get( 'zmai_include_avatars' ) ) {
			return;
		}
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_upload = ( $screen && 'upload' === $screen->id ) || ( isset( $GLOBALS['pagenow'] ) && 'upload.php' === $GLOBALS['pagenow'] && 'attachment' === $query->get( 'post_type' ) );
		if ( ! $is_upload || ! $this->should_hide_media_library_avatars() ) {
			return;
		}
		$query->set( 'meta_query', self::merge_hide_avatars_meta_query( $query->get( 'meta_query' ) ) );
	}

	/**
	 * Hide plugin-owned avatar attachments from /wp/v2/media collection listings.
	 *
	 * Always hides avatar attachments from unauthenticated or non-upload_files callers
	 * (preventing anonymous user-ID enumeration via attachment titles) unless explicit
	 * attachment IDs were requested via `include`.
	 *
	 * @param array            $args    WP_Query arguments.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return array
	 */
	public function filter_rest_media_library( $args, $request ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		if ( $request instanceof \WP_REST_Request ) {
			$include = $request->get_param( 'include' );
			if ( ! empty( $include ) ) {
				return $args;
			}
		}
		$can_upload = current_user_can( 'upload_files' );
		if ( $can_upload && ! $this->should_hide_media_library_avatars() ) {
			return $args;
		}
		$args['meta_query'] = self::merge_hide_avatars_meta_query( $args['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- REST Media collection exclusion of plugin-owned avatar attachments.
		return $args;
	}

	/**
	 * Whether plugin-owned avatar attachments should be hidden from the Media Library.
	 *
	 * @return bool
	 */
	private function should_hide_media_library_avatars() {
		/**
		 * Filter whether plugin-owned avatar attachments appear in the WordPress Media Library.
		 *
		 * @param bool $show Whether to display avatar attachments in the Media Library. Default false.
		 */
		return ! apply_filters( 'zmai_show_avatars_in_media_library', false );
	}

	/**
	 * Non-destructively wrap an existing meta_query with an AND exclusion for _zmai_avatar_owner.
	 *
	 * @param mixed $existing Existing meta_query value.
	 * @return array
	 */
	public static function merge_hide_avatars_meta_query( $existing ) {
		$exclude = array(
			'key'     => Image_Store::ATTACHMENT_OWNER_META,
			'compare' => 'NOT EXISTS',
		);
		if ( ! is_array( $existing ) || ! $existing ) {
			return array( $exclude );
		}
		return array(
			'relation' => 'AND',
			$existing,
			$exclude,
		);
	}

	/**
	 * Keep an avatar attachment private when it is restored from the trash.
	 *
	 * Core restores every attachment with the inherit status.
	 *
	 * @param string $status  Status core is about to restore.
	 * @param int    $post_id Restored post ID.
	 * @return string
	 */
	public function filter_untrash_status( $status, $post_id ) {
		if ( 'attachment' === get_post_type( $post_id ) && metadata_exists( 'post', $post_id, Image_Store::ATTACHMENT_OWNER_META ) ) {
			return Image_Store::ATTACHMENT_STATUS;
		}
		return $status;
	}

	/**
	 * Upgrade legacy data only from an authorized admin request.
	 *
	 * @return void
	 */
	public function maybe_migrate() {
		if ( current_user_can( 'manage_options' ) ) {
			$this->migration->maybe_migrate();
		}
	}

	/**
	 * Queue the data upgrade for WP-Cron when this site's data is behind the installed version.
	 *
	 * Without this, a site waits for an administrator to open wp-admin. Attempts are
	 * counted per version so a site whose upgrade cannot finish stops retrying.
	 *
	 * @return void
	 */
	public function schedule_data_upgrade() {
		if ( version_compare( (string) get_option( Image_Store::VERSION_OPTION, '0' ), ZMAI_VERSION, '>=' ) || wp_next_scheduled( self::UPGRADE_HOOK ) ) {
			return;
		}
		$attempts = $this->data_upgrade_attempts();
		if ( $attempts >= self::UPGRADE_MAX_ATTEMPTS ) {
			return;
		}
		wp_schedule_single_event( time() + ( $attempts > 0 ? self::UPGRADE_RETRY_DELAY : 0 ), self::UPGRADE_HOOK );
	}

	/**
	 * WP-Cron callback: run one bounded pass of the data upgrade.
	 *
	 * @return void
	 */
	public function run_scheduled_data_upgrade() {
		if ( version_compare( (string) get_option( Image_Store::VERSION_OPTION, '0' ), ZMAI_VERSION, '>=' ) ) {
			delete_option( self::UPGRADE_ATTEMPTS_OPTION );
			return;
		}
		update_option(
			self::UPGRADE_ATTEMPTS_OPTION,
			array(
				'version'  => ZMAI_VERSION,
				'attempts' => $this->data_upgrade_attempts() + 1,
			)
		);
		$this->migration->maybe_migrate();
		if ( version_compare( (string) get_option( Image_Store::VERSION_OPTION, '0' ), ZMAI_VERSION, '>=' ) ) {
			delete_option( self::UPGRADE_ATTEMPTS_OPTION );
		}
	}

	/**
	 * Return how many scheduled upgrade passes have run for the installed version.
	 *
	 * @return int
	 */
	private function data_upgrade_attempts() {
		$state = get_option( self::UPGRADE_ATTEMPTS_OPTION, array() );
		if ( ! is_array( $state ) || ! isset( $state['version'], $state['attempts'] ) || ZMAI_VERSION !== $state['version'] ) {
			return 0;
		}
		return absint( $state['attempts'] );
	}

	/**
	 * Supply a local avatar URL to WordPress's normal avatar renderer.
	 *
	 * @param array $args        Avatar data.
	 * @param mixed $id_or_email User ID, email, user, or comment object.
	 * @return array
	 */
	public function filter_avatar_data( $args, $id_or_email ) {
		$local_only = $this->fallback->is_enabled();

		// This early filter must preserve core's exclusions for comment types.
		if ( is_object( $id_or_email ) && isset( $id_or_email->comment_ID ) ) {
			$id_or_email = get_comment( $id_or_email );
			$allowed     = $id_or_email && ( function_exists( 'is_avatar_comment_type' ) ? is_avatar_comment_type( get_comment_type( $id_or_email ) ) : in_array( get_comment_type( $id_or_email ), (array) apply_filters( 'get_avatar_comment_types', array( 'comment' ) ), true ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- This is an existing WordPress core filter.
			if ( ! $allowed ) {
				return $args;
			}
		}

		$size = isset( $args['size'] ) ? min( 1024, max( 16, absint( $args['size'] ) ) ) : 96;

		if ( ! empty( $args['force_default'] ) ) {
			if ( ! $local_only ) {
				return $args;
			}
			$args['url']          = $this->fallback->get_silhouette_url();
			$args['found_avatar'] = false;
			return $args;
		}

		$user    = $this->resolve_user( $id_or_email );
		$blocked = $user && $this->store->is_blocked( $user->ID );
		if ( $user && ! $blocked ) {
			$url = $this->store->get_url( $user->ID, $size, true );
			if ( $url ) {
				$args['url']          = $url;
				$args['found_avatar'] = true;
				return $args;
			}
		}

		if ( ! $local_only ) {
			return $args;
		}

		// Local-only mode: guests can use the site default; blocked users skip personal uploads.
		if ( ! $user ) {
			$default_url = $this->store->get_url( 0, $size, true );
			if ( $default_url ) {
				$args['url']          = $default_url;
				$args['found_avatar'] = true;
				return $args;
			}
		}

		$args['url']          = $this->fallback->get_fallback_url( $id_or_email, $blocked ? false : $user, is_array( $args ) ? $args : array() );
		$args['found_avatar'] = false;
		return $args;
	}

	/**
	 * Late safety net: when local-only mode is active, replace any remaining Gravatar URL.
	 *
	 * @param string $url         Resolved avatar URL.
	 * @param mixed  $id_or_email Avatar identifier.
	 * @param array  $args        Avatar arguments.
	 * @return string
	 */
	public function enforce_local_only_url( $url, $id_or_email, $args ) {
		if ( ! $this->fallback->is_enabled() || ! Local_Fallback::is_gravatar_url( $url ) ) {
			return $url;
		}
		$user = $this->resolve_user( $id_or_email );
		if ( $user && $this->store->is_blocked( $user->ID ) ) {
			$user = false;
		}
		return $this->fallback->get_fallback_url( $id_or_email, $user, is_array( $args ) ? $args : array() );
	}

	/**
	 * Normalize the values accepted by WordPress avatar functions.
	 *
	 * @param mixed $id_or_email User ID, email, user, or comment object.
	 * @return WP_User|false
	 */
	private function resolve_user( $id_or_email ) {
		if ( $id_or_email instanceof WP_User ) {
			return $id_or_email;
		}

		if ( $id_or_email instanceof WP_Post ) {
			return get_user_by( 'id', $id_or_email->post_author );
		}

		if ( $id_or_email instanceof WP_Comment ) {
			if ( $id_or_email->user_id ) {
				return get_user_by( 'id', $id_or_email->user_id );
			}

			return $this->user_by_email( $id_or_email->comment_author_email );
		}

		if ( is_object( $id_or_email ) ) {
			if ( ! empty( $id_or_email->user_id ) ) {
				return get_user_by( 'id', absint( $id_or_email->user_id ) );
			}
			if ( ! empty( $id_or_email->comment_author_email ) ) {
				return $this->user_by_email( $id_or_email->comment_author_email );
			}
		}

		if ( is_numeric( $id_or_email ) ) {
			return get_user_by( 'id', absint( $id_or_email ) );
		}

		if ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			return $this->user_by_email( $id_or_email );
		}

		return false;
	}

	/**
	 * Look up a registered user by email once per request.
	 *
	 * Core does not cache a failed lookup, and it asks for every avatar twice (1x and 2x).
	 * Without this, each guest comment costs two database queries. Only the ID is kept,
	 * so the returned object always belongs to the current site.
	 *
	 * @param mixed $email Comment author or caller-supplied email address.
	 * @return WP_User|false
	 */
	private function user_by_email( $email ) {
		$email = sanitize_email( is_string( $email ) ? $email : '' );
		if ( ! array_key_exists( $email, $this->users_by_email ) ) {
			if ( count( $this->users_by_email ) >= 500 ) {
				$this->users_by_email = array();
			}
			$user                           = get_user_by( 'email', $email );
			$this->users_by_email[ $email ] = $user ? (int) $user->ID : 0;
			return $user;
		}
		return $this->users_by_email[ $email ] ? get_user_by( 'id', $this->users_by_email[ $email ] ) : false;
	}

	/**
	 * Drop remembered email lookups when an account is created, changed or deleted.
	 *
	 * @return void
	 */
	public function forget_email_lookups() {
		$this->users_by_email = array();
	}

	/**
	 * Remove plugin-owned data when WordPress deletes a user.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function delete_user_data( $user_id ) {
		$result = $this->cleanup->begin_user_deletion( $user_id );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 409 ) );
		}
	}

	/**
	 * Abort network account deletion if any site's owned cleanup is incomplete.
	 *
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return void
	 */
	public function delete_network_user_data( $user_id ) {
		$result = $this->cleanup->begin_network_user_deletion( $user_id );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 409 ) );
		}
	}

	/**
	 * Release the request-owned fence after core has finished user deletion.
	 *
	 * @param int $user_id User ID, or zero for the default avatar.
	 * @return void
	 */
	public function finish_user_deletion( $user_id ) {
		$result = $this->cleanup->finish_user_deletion( $user_id );
		if ( is_wp_error( $result ) && function_exists( 'error_log' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Core already deleted the user; retain the fence for recovery without aborting bulk deletion.
			error_log( 'Author or User Image: deletion fence release failed; administrator recovery required.' );
		}
	}
}
