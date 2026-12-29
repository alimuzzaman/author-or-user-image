<?php
/**
 * Administration screens and form handlers.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

defined( 'ABSPATH' ) || exit;

/**
 * Provides self-service and administrator avatar controls.
 */
final class Admin {
	/**
	 * Image storage service.
	 *
	 * @var Image_Store
	 */
	private $store;

	/**
	 * Shared self-service policy.
	 *
	 * @var Upload_Policy
	 */
	private $policy;

	/**
	 * Local-only fallback service.
	 *
	 * @var Local_Fallback
	 */
	private $fallback;

	/**
	 * Register admin hooks.
	 *
	 * @param Image_Store $store Image storage service.
	 */
	public function __construct( Image_Store $store ) {
		$this->store    = $store;
		$this->policy   = new Upload_Policy( $store );
		$this->fallback = new Local_Fallback( $store );

		add_action( 'admin_notices', array( $this, 'policy_notice' ) );
		add_action( 'admin_menu', array( $this, 'register_pages' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ZMAI_FILE ), array( $this, 'add_plugin_action_links' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_zmai_save_avatar', array( $this, 'save_avatar' ) );
		add_action( 'admin_post_zmai_remove_avatar', array( $this, 'remove_avatar' ) );
		add_action( 'admin_post_zmai_save_role_avatar', array( $this, 'save_role_avatar' ) );
		add_action( 'admin_post_zmai_remove_role_avatar', array( $this, 'remove_role_avatar' ) );
		add_action( 'admin_post_zmai_manage_users', array( $this, 'manage_users' ) );
		add_action( 'admin_post_zmai_save_settings', array( $this, 'save_settings' ) );

		if ( ! is_network_admin() && ! is_user_admin() ) {
			add_filter( 'manage_users_columns', array( $this, 'add_users_column' ) );
			add_filter( 'manage_users_custom_column', array( $this, 'render_users_column' ), 10, 3 );
			add_filter( 'views_users', array( $this, 'add_users_views' ) );
			add_filter( 'users_list_table_query_args', array( $this, 'filter_users_list_query' ) );
			add_filter( 'bulk_actions-users', array( $this, 'add_users_bulk_actions' ) );
			add_action( 'load-users.php', array( $this, 'run_users_bulk_action' ) );
			add_filter( 'removable_query_args', array( $this, 'removable_bulk_args' ) );
			add_action( 'admin_notices', array( $this, 'users_bulk_notice' ) );
		}
	}

	/**
	 * Register pages below Users.
	 *
	 * @return void
	 */
	public function register_pages() {
		$hook = add_users_page(
			__( 'Author or User Image', 'author-or-user-image' ),
			__( 'Author or User Image', 'author-or-user-image' ),
			'read',
			'author-or-user-image',
			array( $this, 'render_avatar_page' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'set_avatar_page_title' ) );
		}

		add_users_page(
			__( 'Avatar Management', 'author-or-user-image' ),
			__( 'Avatar Management', 'author-or-user-image' ),
			'manage_options',
			'author-or-user-image-manage',
			array( $this, 'render_management_page' )
		);
	}

	/**
	 * Add a Settings link to this plugin's row on the Plugins screen.
	 *
	 * @param array<string,string> $links Existing action links.
	 * @return array<string,string>
	 */
	public function add_plugin_action_links( $links ) {
		if ( ! is_array( $links ) || is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		$settings = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'users.php?page=author-or-user-image-manage&tab=settings' ) ),
			esc_html__( 'Settings', 'author-or-user-image' )
		);
		return array_merge( array( 'zmai_settings' => $settings ), $links );
	}

	/**
	 * Give the avatar page its title under either Users parent.
	 *
	 * Core finds the title only under the parent it files the page under, which is
	 * users.php for people who can list users and profile.php for everyone else. An address
	 * saved under the other parent would load with no title.
	 *
	 * @return void
	 */
	public function set_avatar_page_title() {
		global $title;
		if ( empty( $title ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core reads this screen title after the page's load hook.
			$title = __( 'Author or User Image', 'author-or-user-image' );
		}
	}

	/**
	 * Load plugin assets only on plugin pages.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( 'users.php' === $hook_suffix && ! is_network_admin() && ! is_user_admin() ) {
			wp_enqueue_style( 'zmai-admin', ZMAI_URL . 'assets/css/admin.css', array(), ZMAI_VERSION );
			return;
		}
		if ( ! in_array( $hook_suffix, array( 'users_page_author-or-user-image', 'profile_page_author-or-user-image', 'users_page_author-or-user-image-manage', 'profile_page_author-or-user-image-manage' ), true ) ) {
			return;
		}

		wp_enqueue_style( 'zmai-admin', ZMAI_URL . 'assets/css/admin.css', array(), ZMAI_VERSION );
		wp_enqueue_script( 'zmai-admin', ZMAI_URL . 'assets/js/admin.js', array(), ZMAI_VERSION, true );
		wp_localize_script(
			'zmai-admin',
			'zmaiAdmin',
			array(
				'confirmDelete' => __( 'Remove the selected avatar images? This cannot be undone.', 'author-or-user-image' ),
				'confirmBlock'  => __( 'Block the selected users and remove their avatar images?', 'author-or-user-image' ),
			)
		);
		if ( in_array( $hook_suffix, array( 'users_page_author-or-user-image', 'profile_page_author-or-user-image' ), true ) ) {
			wp_enqueue_script( 'zmai-crop-picker', ZMAI_URL . 'assets/js/crop-picker.js', array(), ZMAI_VERSION, true );
			wp_localize_script(
				'zmai-crop-picker',
				'zmaiCropPicker',
				Front_End::crop_picker_settings()
			);
		}
	}

	/**
	 * Add the Local Avatar column to the site Users list table.
	 *
	 * @param array<string,string> $columns Existing Users table columns.
	 * @return array<string,string>
	 */
	public function add_users_column( $columns ) {
		if ( is_network_admin() || is_user_admin() || ! is_array( $columns ) ) {
			return $columns;
		}
		$columns['zmai_avatar_status'] = __( 'Local Avatar', 'author-or-user-image' );
		return $columns;
	}

	/**
	 * Render one user's local avatar status badge in the site Users list table.
	 *
	 * @param string $output      Existing custom column HTML.
	 * @param string $column_name Column identifier.
	 * @param int    $user_id     Row user ID.
	 * @return string
	 */
	public function render_users_column( $output, $column_name, $user_id ) {
		if ( 'zmai_avatar_status' !== $column_name || is_network_admin() || is_user_admin() ) {
			return $output;
		}
		$uid = absint( $user_id );
		if ( $uid < 1 ) {
			return $output;
		}
		if ( current_user_can( 'manage_options' ) && $this->store->is_blocked( $uid ) ) {
			return '<span class="zmai-status-badge zmai-status-blocked">' . esc_html__( 'Blocked', 'author-or-user-image' ) . '</span>';
		}
		if ( '' !== $this->store->get_url( $uid, 32, false ) ) {
			return '<span class="zmai-status-badge zmai-status-local">' . esc_html__( 'Local', 'author-or-user-image' ) . '</span>';
		}
		if ( $this->store->get_role_default_attachment_id_for_user( $uid ) > 0 ) {
			return '<span class="zmai-status-badge zmai-status-role">' . esc_html__( 'Role default', 'author-or-user-image' ) . '</span>';
		}
		return '<span class="zmai-status-badge zmai-status-none">&mdash;</span>';
	}

	/**
	 * Add local-avatar and blocked-avatar filter views to users.php for site administrators.
	 *
	 * @param array<string,string> $views Existing Users list views.
	 * @return array<string,string>
	 */
	public function add_users_views( $views ) {
		if ( is_network_admin() || is_user_admin() || ! current_user_can( 'manage_options' ) || ! is_array( $views ) ) {
			return $views;
		}
		$active = $this->requested_users_avatar_filter();
		if ( '' !== $active && isset( $views['all'] ) ) {
			$views['all'] = str_replace( array( ' class="current"', ' aria-current="page"' ), '', $views['all'] );
		}

		$local_count   = $this->count_users_for_filter( 'local' );
		$blocked_count = $this->count_users_for_filter( 'blocked' );

		$local_url             = add_query_arg( 'zmai_avatar_filter', 'local', admin_url( 'users.php' ) );
		$views['zmai_local']   = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( $local_url ),
			'local' === $active ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Has local avatar', 'author-or-user-image' ),
			esc_html( number_format_i18n( $local_count ) )
		);
		$blocked_url           = add_query_arg( 'zmai_avatar_filter', 'blocked', admin_url( 'users.php' ) );
		$views['zmai_blocked'] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( $blocked_url ),
			'blocked' === $active ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Avatar blocked', 'author-or-user-image' ),
			esc_html( number_format_i18n( $blocked_count ) )
		);

		return $views;
	}

	/**
	 * Apply the optional avatar filter only to the core WP_Users_List_Table query.
	 *
	 * @param array $args WP_User_Query arguments from WP_Users_List_Table.
	 * @return array
	 */
	public function filter_users_list_query( $args ) {
		if ( is_network_admin() || is_user_admin() || ! current_user_can( 'manage_options' ) || ! is_array( $args ) ) {
			return $args;
		}
		$filter = $this->requested_users_avatar_filter();
		if ( '' === $filter ) {
			return $args;
		}
		$clause             = $this->users_filter_meta_query( $filter );
		$existing           = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
		$args['meta_query'] = $existing ? array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Administrator-only Users list view filter.
			'relation' => 'AND',
			$existing,
			$clause,
		) : $clause;
		return $args;
	}

	/**
	 * Return the allowlisted users.php avatar filter slug, or empty string.
	 *
	 * @return string
	 */
	private function requested_users_avatar_filter() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only users.php list filter view.
		$raw = isset( $_GET['zmai_avatar_filter'] ) && is_string( $_GET['zmai_avatar_filter'] ) ? sanitize_key( wp_unslash( $_GET['zmai_avatar_filter'] ) ) : '';
		return in_array( $raw, array( 'local', 'blocked' ), true ) ? $raw : '';
	}

	/**
	 * Build the site-scoped meta_query clause for one users.php avatar filter view.
	 *
	 * @param string $filter 'local' or 'blocked'.
	 * @return array
	 */
	private function users_filter_meta_query( $filter ) {
		$blocked_key  = Image_Store::user_meta_key( Image_Store::BLOCKED_META );
		$user_key     = Image_Store::user_meta_key( Image_Store::USER_META );
		$migrated_key = Image_Store::user_meta_key( Image_Store::MIGRATED_USER_META );

		if ( 'blocked' === $filter ) {
			return array(
				array(
					'key'   => $blocked_key,
					'value' => 1,
				),
			);
		}

		// Local avatar view: active explicit attachment OR (no explicit choice AND migrated attachment), excluding blocked users.
		return array(
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array(
					'key'     => $user_key,
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
				array(
					'relation' => 'AND',
					array(
						'key'     => $user_key,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => $migrated_key,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
				),
			),
			array(
				'relation' => 'OR',
				array(
					'key'     => $blocked_key,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => $blocked_key,
					'value'   => 1,
					'compare' => '!=',
				),
			),
		);
	}

	/**
	 * Count site members matching a users.php avatar filter view.
	 *
	 * @param string $filter 'local' or 'blocked'.
	 * @return int
	 */
	private function count_users_for_filter( $filter ) {
		$query = new \WP_User_Query(
			array(
				'blog_id'     => get_current_blog_id(),
				'fields'      => 'ID',
				'number'      => 1,
				'count_total' => true,
				'meta_query'  => $this->users_filter_meta_query( $filter ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Administrator-only Users list view badge count.
			)
		);
		return (int) $query->get_total();
	}

	/**
	 * Bulk actions this plugin adds to the site Users list.
	 *
	 * @var array<int,string>
	 */
	const USERS_BULK_ACTIONS = array( 'zmai_remove_avatar', 'zmai_block_avatar', 'zmai_unblock_avatar' );

	/**
	 * Query arguments that carry the result of a bulk action back to the Users list.
	 */
	const USERS_BULK_ARGS = array( 'zmai_bulk', 'zmai_count', 'zmai_skipped', 'zmai_failed' );

	/**
	 * Whether the current user may run avatar bulk actions on the site Users list.
	 *
	 * On a network WordPress lets only a user who can manage network users edit somebody else,
	 * so a site administrator without that right is not offered actions that would do nothing.
	 *
	 * @return bool
	 */
	private function can_run_users_bulk_actions() {
		return ! is_network_admin() && ! is_user_admin() && current_user_can( 'manage_options' ) && ( ! is_multisite() || current_user_can( 'manage_network_users' ) );
	}

	/**
	 * Add avatar bulk actions to the site Users list for administrators.
	 *
	 * @param array<string,mixed> $actions Existing bulk actions.
	 * @return array<string,mixed>
	 */
	public function add_users_bulk_actions( $actions ) {
		if ( ! $this->can_run_users_bulk_actions() || ! is_array( $actions ) ) {
			return $actions;
		}
		$actions['zmai_remove_avatar']  = __( 'Remove local avatar', 'author-or-user-image' );
		$actions['zmai_block_avatar']   = __( 'Block avatar uploads and remove local avatar', 'author-or-user-image' );
		$actions['zmai_unblock_avatar'] = __( 'Allow avatar uploads', 'author-or-user-image' );
		return $actions;
	}

	/**
	 * Run an avatar bulk action sent from the site Users list, then return to the list.
	 *
	 * This runs when users.php loads, not on the handle_bulk_actions-users filter: for an
	 * action WordPress does not know, users.php first redirects to an address without the
	 * nonce, so by the time that filter runs the request can no longer be verified.
	 *
	 * @return void
	 */
	public function run_users_bulk_action() {
		if ( is_network_admin() || is_user_admin() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only picks out this plugin's actions; the nonce is checked below before anything changes.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( ! in_array( $action, self::USERS_BULK_ACTIONS, true ) || ! empty( $_REQUEST['filter_action'] ) || ! empty( $_REQUEST['changeit'] ) || ! empty( $_REQUEST['changeit2'] ) ) {
			return;
		}
		$user_ids = isset( $_REQUEST['users'] ) && is_array( $_REQUEST['users'] ) ? array_map( 'absint', wp_unslash( $_REQUEST['users'] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! $this->can_run_users_bulk_actions() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bulk-users' );

		$counts   = $this->apply_users_bulk_action( $action, $user_ids );
		$sendback = wp_get_referer();
		$sendback = is_string( $sendback ) && '' !== $sendback ? $sendback : admin_url( 'users.php' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'zmai_bulk'    => $action,
					'zmai_count'   => $counts['done'],
					'zmai_skipped' => $counts['skipped'],
					'zmai_failed'  => $counts['failed'],
				),
				remove_query_arg( self::USERS_BULK_ARGS, $sendback )
			)
		);
		exit;
	}

	/**
	 * Apply one avatar bulk action to the selected users of this site.
	 *
	 * A user is skipped when they are not a member of this site, when the current user may not
	 * edit them, or when there is nothing to change for them.
	 *
	 * @param string         $action   One of USERS_BULK_ACTIONS.
	 * @param array<int,int> $user_ids Selected user IDs.
	 * @return array{done:int,skipped:int,failed:int}
	 */
	private function apply_users_bulk_action( $action, array $user_ids ) {
		$counts  = array(
			'done'    => 0,
			'skipped' => 0,
			'failed'  => 0,
		);
		$blog_id = get_current_blog_id();
		foreach ( array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) ) as $user_id ) {
			if ( ! get_userdata( $user_id ) || ( is_multisite() && ! is_user_member_of_blog( $user_id, $blog_id ) ) || ! current_user_can( 'edit_user', $user_id ) ) {
				++$counts['skipped'];
				continue;
			}
			Image_Store::reset_request_cache();
			$blocked = $this->store->is_blocked( $user_id );
			// Files that an earlier removal could not delete count, so trying again finishes the job.
			$has = $this->store->has_avatar( $user_id ) || $this->store->has_avatar_leftovers( $user_id );
			if ( 'zmai_remove_avatar' === $action ) {
				$result = $has ? $this->store->delete_user_avatar( $user_id ) : null;
			} elseif ( 'zmai_block_avatar' === $action ) {
				$result = ! $blocked || $has ? $this->store->set_blocked( $user_id, true ) : null;
			} else {
				$result = $blocked ? $this->store->set_blocked( $user_id, false ) : null;
			}
			if ( null === $result ) {
				++$counts['skipped'];
			} elseif ( is_wp_error( $result ) ) {
				++$counts['failed'];
			} else {
				++$counts['done'];
			}
		}
		return $counts;
	}

	/**
	 * Let WordPress drop the bulk result arguments from the address after the notice is shown.
	 *
	 * @param array<int,string> $args Removable query arguments.
	 * @return array<int,string>
	 */
	public function removable_bulk_args( $args ) {
		return is_array( $args ) ? array_merge( $args, self::USERS_BULK_ARGS ) : $args;
	}

	/**
	 * Report the result of an avatar bulk action on the site Users list.
	 *
	 * @return void
	 */
	public function users_bulk_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'users' !== $screen->id || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only result values from a redirect.
		$action  = isset( $_GET['zmai_bulk'] ) && is_string( $_GET['zmai_bulk'] ) ? sanitize_key( wp_unslash( $_GET['zmai_bulk'] ) ) : '';
		$done    = isset( $_GET['zmai_count'] ) ? absint( wp_unslash( $_GET['zmai_count'] ) ) : 0;
		$skipped = isset( $_GET['zmai_skipped'] ) ? absint( wp_unslash( $_GET['zmai_skipped'] ) ) : 0;
		$failed  = isset( $_GET['zmai_failed'] ) ? absint( wp_unslash( $_GET['zmai_failed'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $action, self::USERS_BULK_ACTIONS, true ) ) {
			return;
		}
		if ( 'zmai_remove_avatar' === $action ) {
			/* translators: %s: number of users. */
			$message = _n( 'Local avatar removed for %s user.', 'Local avatars removed for %s users.', $done, 'author-or-user-image' );
		} elseif ( 'zmai_block_avatar' === $action ) {
			/* translators: %s: number of users. */
			$message = _n( 'Avatar uploads blocked for %s user. A local avatar they had was removed.', 'Avatar uploads blocked for %s users. Local avatars they had were removed.', $done, 'author-or-user-image' );
		} else {
			/* translators: %s: number of users. */
			$message = _n( 'Avatar uploads allowed for %s user.', 'Avatar uploads allowed for %s users.', $done, 'author-or-user-image' );
		}
		if ( $done ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( $message, number_format_i18n( $done ) ) ) . '</p></div>';
		}
		if ( $skipped ) {
			/* translators: %s: number of users. */
			$message = _n( 'Nothing was changed for %s user: there was nothing to change, or you are not allowed to edit them.', 'Nothing was changed for %s users: there was nothing to change, or you are not allowed to edit them.', $skipped, 'author-or-user-image' );
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( sprintf( $message, number_format_i18n( $skipped ) ) ) . '</p></div>';
		}
		if ( $failed ) {
			/* translators: %s: number of users. */
			$message = _n( 'The change did not complete for %s user. Avatar data may be busy. Please retry.', 'The change did not complete for %s users. Avatar data may be busy. Please retry.', $failed, 'author-or-user-image' );
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( $message, number_format_i18n( $failed ) ) ) . '</p></div>';
		}
	}

	/**
	 * Render the current user's avatar page.
	 *
	 * @return void
	 */
	public function render_avatar_page() {
		if ( ! current_user_can( 'read' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}

		$user_id = get_current_user_id();
		$blocked = $this->store->is_blocked( $user_id );
		?>
		<div class="wrap zmai-wrap zmai-avatar-settings">
			<h1><?php esc_html_e( 'Author or User Image', 'author-or-user-image' ); ?></h1>
			<?php $this->render_status_notice(); ?>

			<?php if ( $blocked ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'An administrator has disabled local avatar uploads for your account.', 'author-or-user-image' ); ?></p></div>
			<?php else : ?>
				<div class="zmai-card">
					<h2><?php esc_html_e( 'Your avatar', 'author-or-user-image' ); ?></h2>
					<div class="zmai-avatar-controls">
						<div class="zmai-avatar-current">
							<?php $this->render_avatar_preview( $user_id, false ); ?>
							<?php if ( $this->store->get_url( $user_id, $this->store->get_size(), false ) ) : ?>
								<?php $this->render_remove_form( 'user' ); ?>
							<?php endif; ?>
						</div>
						<?php if ( $this->policy->can_upload( $user_id ) ) : ?>
							<?php $this->render_upload_form( 'user_avatar', false ); ?>
						<?php else : ?>
							<p><?php esc_html_e( 'Your role is not allowed to upload a new avatar on this site. You can still remove your avatar.', 'author-or-user-image' ); ?></p>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<div class="zmai-card">
					<h2><?php esc_html_e( 'Site default avatar', 'author-or-user-image' ); ?></h2>
					<div class="zmai-avatar-controls">
						<p><?php esc_html_e( 'This image is used when a registered user has not uploaded one and no role default matches.', 'author-or-user-image' ); ?></p>
						<div class="zmai-avatar-current">
							<?php $this->render_avatar_preview( 0, true ); ?>
							<?php if ( $this->store->get_url( 0, $this->store->get_size() ) ) : ?>
								<?php $this->render_remove_form( 'default' ); ?>
							<?php endif; ?>
						</div>
						<?php $this->render_upload_form( 'default_avatar', true ); ?>
					</div>
				</div>

				<?php $this->render_role_defaults_card(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render per-role default avatar upload and removal controls for administrators.
	 *
	 * @return void
	 */
	private function render_role_defaults_card() {
		$roles    = wp_roles()->roles;
		$defaults = $this->store->get_role_defaults();
		$size     = $this->store->get_size();
		if ( ! is_array( $roles ) ) {
			$roles = array();
		}
		?>
		<div class="zmai-card">
			<h2><?php esc_html_e( 'Default avatars by role', 'author-or-user-image' ); ?></h2>
			<div class="zmai-avatar-controls">
				<p><?php esc_html_e( 'Optional default images used for members of specific roles before falling back to the site default.', 'author-or-user-image' ); ?></p>
				<div class="zmai-role-defaults-list">
					<?php foreach ( $roles as $slug => $role_info ) : ?>
						<?php
						if ( ! $this->store->is_valid_role_slug( $slug ) ) {
							continue;
						}
						$role_label = isset( $role_info['name'] ) ? translate_user_role( $role_info['name'] ) : $slug;
						$role_url   = isset( $defaults[ $slug ] ) ? $this->store->get_role_default_url( $slug, $size ) : '';
						$input_id   = 'zmai-role-avatar-' . $slug;
						?>
						<div class="zmai-role-default-row">
							<h3><?php echo esc_html( $role_label ); ?></h3>
							<div class="zmai-avatar-current">
								<?php if ( $role_url ) : ?>
									<img class="zmai-avatar-preview" src="<?php echo esc_url( $role_url ); ?>" alt="<?php echo esc_attr( sprintf( /* translators: %s: WordPress role label. */ __( 'Default avatar for %s', 'author-or-user-image' ), $role_label ) ); ?>" width="<?php echo absint( $size ); ?>" height="<?php echo absint( $size ); ?>">
									<form class="zmai-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="zmai_remove_role_avatar">
										<input type="hidden" name="avatar_role" value="<?php echo esc_attr( $slug ); ?>">
										<?php wp_nonce_field( 'zmai_remove_role_avatar_' . $slug ); ?>
										<?php submit_button( __( 'Remove image', 'author-or-user-image' ), 'secondary', 'zmai_remove_role_' . $slug, false ); ?>
									</form>
								<?php else : ?>
									<p class="description"><?php esc_html_e( 'Uses site default.', 'author-or-user-image' ); ?></p>
								<?php endif; ?>
							</div>
							<form class="zmai-form zmai-upload-form" method="post" action="<?php echo esc_url( add_query_arg( 'action', 'zmai_save_role_avatar', admin_url( 'admin-post.php' ) ) ); ?>" enctype="multipart/form-data">
								<input type="hidden" name="action" value="zmai_save_role_avatar">
								<input type="hidden" name="avatar_role" value="<?php echo esc_attr( $slug ); ?>">
								<input type="hidden" name="zmai_crop_x" value="">
								<input type="hidden" name="zmai_crop_y" value="">
								<input type="hidden" name="zmai_crop_zoom" value="">
								<?php wp_nonce_field( 'zmai_save_role_avatar_' . $slug ); ?>
								<label for="<?php echo esc_attr( $input_id ); ?>"><?php esc_html_e( 'Choose an image', 'author-or-user-image' ); ?></label>
								<div class="zmai-upload-actions">
									<input id="<?php echo esc_attr( $input_id ); ?>" name="role_avatar" type="file" accept="image/jpeg,image/png,image/webp" data-zmai-crop-input required>
									<?php submit_button( __( 'Upload image', 'author-or-user-image' ), 'secondary', 'role_avatar_submit_' . $slug, false ); ?>
								</div>
								<div class="zmai-crop-mount" data-zmai-crop-mount hidden></div>
							</form>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render an avatar preview.
	 *
	 * @param int  $user_id   User ID.
	 * @param bool $is_default Whether this is the default avatar.
	 * @return void
	 */
	private function render_avatar_preview( $user_id, $is_default ) {
		$size = $this->store->get_size();
		$url  = $is_default ? $this->store->get_url( 0, $size ) : $this->store->get_url( $user_id, $size, false );

		if ( $url ) {
			printf(
				'<img class="zmai-avatar-preview" src="%1$s" alt="%2$s" width="%3$d" height="%3$d">',
				esc_url( $url ),
				esc_attr__( 'Current avatar image', 'author-or-user-image' ),
				absint( $size )
			);
		} else {
			echo '<p class="description">' . esc_html__( 'No image is set.', 'author-or-user-image' ) . '</p>';
		}
	}

	/**
	 * Render an upload form.
	 *
	 * @param string $field      Input name.
	 * @param bool   $is_default Whether this is the default avatar.
	 * @return void
	 */
	private function render_upload_form( $field, $is_default ) {
		?>
		<form class="zmai-form zmai-upload-form" method="post" action="<?php echo esc_url( add_query_arg( 'action', 'zmai_save_avatar', admin_url( 'admin-post.php' ) ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="zmai_save_avatar">
			<input type="hidden" name="avatar_type" value="<?php echo $is_default ? 'default' : 'user'; ?>">
			<input type="hidden" name="zmai_crop_x" value="">
			<input type="hidden" name="zmai_crop_y" value="">
			<input type="hidden" name="zmai_crop_zoom" value="">
			<?php wp_nonce_field( 'zmai_save_avatar' ); ?>
			<label for="<?php echo esc_attr( $field ); ?>"><?php esc_html_e( 'Choose an image', 'author-or-user-image' ); ?></label>
			<div class="zmai-upload-actions">
				<input id="<?php echo esc_attr( $field ); ?>" name="<?php echo esc_attr( $field ); ?>" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="<?php echo esc_attr( $field . '-limits' ); ?>" data-zmai-crop-input required>
				<?php submit_button( __( 'Upload image', 'author-or-user-image' ), 'primary', $field . '_submit', false ); ?>
			</div>
			<div class="zmai-crop-mount" data-zmai-crop-mount hidden></div>
			<p id="<?php echo esc_attr( $field . '-limits' ); ?>" class="description"><?php esc_html_e( 'Choose a JPEG, PNG or static WebP up to 4096 × 4096 pixels. The limit is 8 MiB or your site’s upload limit, whichever is lower.', 'author-or-user-image' ); ?></p>
			<details>
				<summary><?php esc_html_e( 'How images are processed', 'author-or-user-image' ); ?></summary>
				<p class="description"><?php esc_html_e( 'New avatars generate square 1× and 2× high-DPI renditions using your selected crop (centered by default), without upscaling. Sanitized uncropped originals are stored as WordPress attachments and hidden from the Media Library by default. New files remove photo metadata while retaining ICC color profiles. Previously uploaded originals keep metadata until re-uploaded. JPEG processing requires server EXIF support.', 'author-or-user-image' ); ?></p>
			</details>
		</form>
		<?php
	}

	/**
	 * Render an avatar removal form.
	 *
	 * @param string $type Avatar type.
	 * @return void
	 */
	private function render_remove_form( $type ) {
		?>
		<form class="zmai-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zmai_remove_avatar">
			<input type="hidden" name="avatar_type" value="<?php echo esc_attr( $type ); ?>">
			<?php wp_nonce_field( 'zmai_remove_avatar' ); ?>
			<?php submit_button( __( 'Remove image', 'author-or-user-image' ), 'secondary', 'zmai_remove_' . $type, false ); ?>
		</form>
		<?php
	}

	/**
	 * Process an avatar upload.
	 *
	 * @return void
	 */
	public function save_avatar() {
		$this->reject_oversized_upload();
		$type = $this->validate_avatar_request( 'zmai_save_avatar' );

		$crop = Image_Processor::parse_crop(
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by validate_avatar_request(); strictly validated by Image_Processor::parse_crop().
			isset( $_POST['zmai_crop_x'] ) ? wp_unslash( $_POST['zmai_crop_x'] ) : null,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by validate_avatar_request(); strictly validated by Image_Processor::parse_crop().
			isset( $_POST['zmai_crop_y'] ) ? wp_unslash( $_POST['zmai_crop_y'] ) : null,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by validate_avatar_request(); strictly validated by Image_Processor::parse_crop().
			isset( $_POST['zmai_crop_zoom'] ) ? wp_unslash( $_POST['zmai_crop_zoom'] ) : null
		);
		if ( is_wp_error( $crop ) ) {
			$this->redirect( 'upload-error', $crop->get_error_code() );
		}

		$user_id = get_current_user_id();
		if ( 'default' === $type ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to change the default avatar.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
			}
			$result = $this->store->save_upload( 'default_avatar', 0, false, $crop );
		} else {
			if ( ! $this->policy->can_upload( $user_id ) ) {
				if ( $this->is_front_request() ) {
					$this->redirect( 'denied' );
				}
				wp_die( esc_html__( 'Local avatar uploads are disabled for your account.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
			}
			$result = $this->store->save_upload( 'user_avatar', $user_id, false, $crop );
		}

		if ( is_wp_error( $result ) ) {
			if ( $this->is_front_request() && 'zmai_rate_limited' === $result->get_error_code() ) {
				$this->redirect( 'rate-limited' );
			}
			$this->redirect( 'upload-error', $result->get_error_code() );
		}
		$this->redirect( 'uploaded' );
	}

	/**
	 * Process a per-role default avatar upload for administrators.
	 *
	 * @return void
	 */
	public function save_role_avatar() {
		$this->reject_oversized_upload();
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'A POST request is required.', 'author-or-user-image' ), '', array( 'response' => 405 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Role slug is strictly validated by is_valid_role_slug() and identifies the role-specific nonce verified immediately below.
		$role = isset( $_POST['avatar_role'] ) && is_string( $_POST['avatar_role'] ) ? wp_unslash( $_POST['avatar_role'] ) : '';
		if ( ! $this->store->is_valid_role_slug( $role ) ) {
			wp_die( esc_html__( 'The avatar request is invalid.', 'author-or-user-image' ), '', array( 'response' => 400 ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! is_string( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'zmai_save_role_avatar_' . $role ) ) {
			wp_die( esc_html__( 'The security check failed. Reload the page and try again.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		$crop = Image_Processor::parse_crop(
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strictly validated by Image_Processor::parse_crop().
			isset( $_POST['zmai_crop_x'] ) ? wp_unslash( $_POST['zmai_crop_x'] ) : null,
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strictly validated by Image_Processor::parse_crop().
			isset( $_POST['zmai_crop_y'] ) ? wp_unslash( $_POST['zmai_crop_y'] ) : null,
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strictly validated by Image_Processor::parse_crop().
			isset( $_POST['zmai_crop_zoom'] ) ? wp_unslash( $_POST['zmai_crop_zoom'] ) : null
		);
		if ( is_wp_error( $crop ) ) {
			$this->redirect( 'upload-error', $crop->get_error_code() );
		}
		$result = $this->store->save_role_default_upload( 'role_avatar', $role, $crop );
		if ( is_wp_error( $result ) ) {
			$this->redirect( 'upload-error', $result->get_error_code() );
		}
		$this->redirect( 'uploaded' );
	}

	/**
	 * Process a per-role default avatar removal for administrators.
	 *
	 * @return void
	 */
	public function remove_role_avatar() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'A POST request is required.', 'author-or-user-image' ), '', array( 'response' => 405 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Role slug is strictly validated by is_valid_role_slug() and identifies the role-specific nonce verified immediately below.
		$role = isset( $_POST['avatar_role'] ) && is_string( $_POST['avatar_role'] ) ? wp_unslash( $_POST['avatar_role'] ) : '';
		if ( ! $this->store->is_valid_role_slug( $role ) ) {
			wp_die( esc_html__( 'The avatar request is invalid.', 'author-or-user-image' ), '', array( 'response' => 400 ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! is_string( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'zmai_remove_role_avatar_' . $role ) ) {
			wp_die( esc_html__( 'The security check failed. Reload the page and try again.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		$result = $this->store->delete_role_default_avatar( $role );
		if ( is_wp_error( $result ) ) {
			$this->redirect( 'remove-error', $result->get_error_code() );
		}
		$this->redirect( 'removed' );
	}

	/**
	 * Process an avatar removal.
	 *
	 * @return void
	 */
	public function remove_avatar() {
		$type = $this->validate_avatar_request( 'zmai_remove_avatar' );

		if ( 'default' === $type ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You are not allowed to change the default avatar.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
			}
			$result = $this->store->delete_default_avatar();
		} else {
			$result = $this->store->delete_user_avatar( get_current_user_id() );
		}

		if ( is_wp_error( $result ) ) {
			$this->redirect( 'remove-error', $result->get_error_code() );
		}
		$this->redirect( 'removed' );
	}

	/**
	 * Refuse a body PHP discarded before nonce validation, without changing data.
	 * Upload form URLs retain their action and safe return hint when POST is empty.
	 *
	 * @return void
	 */
	private function reject_oversized_upload() {
		$post_max = function_exists( 'ini_get' ) ? (string) ini_get( 'post_max_size' ) : '';
		$limit    = '' !== $post_max ? wp_convert_hr_to_bytes( $post_max ) : 0;
		$length   = isset( $_SERVER['CONTENT_LENGTH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only detect PHP's discarded body; no submitted data is processed and no state is changed.
		if ( ! current_user_can( 'read' ) || ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || $_POST || $_FILES || $limit <= 0 || ! ctype_digit( $length ) || (float) $length <= $limit ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- PHP discarded the nonce with the oversized body. This branch only redirects a refused request and never mutates data.
		$front = isset( $_GET['zmai_context'] ) && 'front' === $_GET['zmai_context'];
		if ( $front ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Refusal only; strict same-origin/path validation follows.
			$return = isset( $_GET['zmai_return'] ) ? wp_unslash( $_GET['zmai_return'] ) : '';
			wp_safe_redirect( add_query_arg( 'zmai_status', 'upload-too-large', Front_End::safe_return_url( $return ) ), 303 );
			exit;
		}
		$this->redirect( 'upload-error', 'zmai_upload_size' );
	}

	/**
	 * Recognize the strictly validated front-end context.
	 *
	 * @return bool
	 */
	private function is_front_request() {
		return isset( $_POST['zmai_context'] ) && 'front' === $_POST['zmai_context']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only in nonce-verified handlers and their redirect.
	}

	/**
	 * Reject malformed transport before touching avatar storage.
	 *
	 * @param string $action Nonce action.
	 * @return string Strict avatar type.
	 */
	private function validate_avatar_request( $action ) {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'A POST request is required.', 'author-or-user-image' ), '', array( 'response' => 405 ) );
		}
		if ( ! current_user_can( 'read' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! is_string( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), $action ) ) {
			wp_die( esc_html__( 'The security check failed. Reload the page and try again.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		if ( ! isset( $_POST['avatar_type'] ) || ! is_string( $_POST['avatar_type'] ) || ! in_array( $_POST['avatar_type'], array( 'user', 'default' ), true ) || ( isset( $_POST['zmai_context'] ) && 'front' !== $_POST['zmai_context'] ) || ( $this->is_front_request() && ( 'user' !== $_POST['avatar_type'] || ( isset( $_POST['zmai_return'] ) && ! is_string( $_POST['zmai_return'] ) ) ) ) ) {
			wp_die( esc_html__( 'The avatar request is invalid.', 'author-or-user-image' ), '', array( 'response' => 400 ) );
		}
		return wp_unslash( $_POST['avatar_type'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact allowlist validation above, no normalization of malformed values.
	}

	/**
	 * Render the management page and its tabs.
	 *
	 * @return void
	 */
	public function render_management_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'images'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection; state changes require a separate nonce-verified POST.
		if ( ! in_array( $tab, array( 'images', 'blocked', 'settings', 'migration' ), true ) ) {
			$tab = 'images';
		}
		?>
		<div class="wrap zmai-wrap">
			<h1><?php esc_html_e( 'Avatar Management', 'author-or-user-image' ); ?></h1>
			<?php $this->render_status_notice(); ?>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Avatar management sections', 'author-or-user-image' ); ?>">
				<?php $this->render_tab_link( 'images', __( 'User images', 'author-or-user-image' ), $tab ); ?>
				<?php $this->render_tab_link( 'blocked', __( 'Blocked users', 'author-or-user-image' ), $tab ); ?>
				<?php $this->render_tab_link( 'settings', __( 'Settings', 'author-or-user-image' ), $tab ); ?>
				<?php $this->render_tab_link( 'migration', __( 'Avatar Migration', 'author-or-user-image' ), $tab ); ?>
			</nav>
			<?php
			if ( 'settings' === $tab ) {
				$this->render_settings();
			} elseif ( 'migration' === $tab ) {
				( new Import_Admin( new Migration( $this->store ) ) )->render_page( true );
			} else {
				$this->render_user_table( $tab );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render a tab link.
	 *
	 * @param string $tab     Tab slug.
	 * @param string $label   Tab label.
	 * @param string $current Current tab.
	 * @return void
	 */
	private function render_tab_link( $tab, $label, $current ) {
		$url = add_query_arg(
			array(
				'page' => 'author-or-user-image-manage',
				'tab'  => $tab,
			),
			admin_url( 'users.php' )
		);
		printf(
			'<a class="nav-tab %1$s" href="%2$s">%3$s</a>',
			$current === $tab ? 'nav-tab-active' : '',
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/**
	 * Render a paginated user table.
	 *
	 * @param string $tab Current table type.
	 * @return void
	 */
	private function render_user_table( $tab ) {
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination value.
		$search = $this->user_search_term();
		$args   = array(
			'number'      => 50,
			'offset'      => ( $paged - 1 ) * 50,
			'orderby'     => 'display_name',
			'order'       => 'ASC',
			'count_total' => true,
		);
		if ( '' !== $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
		}
		if ( 'blocked' === $tab ) {
			$args['meta_key']   = Image_Store::user_meta_key( Image_Store::BLOCKED_META ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Required for an admin-only filtered list.
			$args['meta_value'] = 1; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Required for an admin-only filtered list.
		} else {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required for an admin-only filtered list.
				'relation' => 'OR',
				array(
					'key'     => Image_Store::user_meta_key( Image_Store::USER_META ),
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
				array(
					'key'     => Image_Store::user_meta_key( Image_Store::MIGRATED_USER_META ),
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
			);
		}

		$query = new \WP_User_Query( $args );
		$users = $query->get_results();
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'users.php' ) ); ?>" class="zmai-user-search">
			<input type="hidden" name="page" value="author-or-user-image-manage">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
			<p class="search-box">
				<label class="screen-reader-text" for="zmai-user-search-input"><?php esc_html_e( 'Search users', 'author-or-user-image' ); ?></label>
				<input type="search" id="zmai-user-search-input" name="s" value="<?php echo esc_attr( $search ); ?>" maxlength="100">
				<?php submit_button( __( 'Search users', 'author-or-user-image' ), '', '', false, array( 'id' => 'zmai-user-search-submit' ) ); ?>
			</p>
		</form>
		<?php if ( '' !== $search ) : ?>
			<p class="zmai-search-summary">
				<?php
				/* translators: %s: the text that was searched for. */
				echo esc_html( sprintf( __( 'Search results for: %s', 'author-or-user-image' ), $search ) );
				?>
				<a href="<?php echo esc_url( admin_url( 'users.php?page=author-or-user-image-manage&tab=' . $tab ) ); ?>"><?php esc_html_e( 'Show all', 'author-or-user-image' ); ?></a>
			</p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zmai_manage_users">
			<input type="hidden" name="return_tab" value="<?php echo esc_attr( $tab ); ?>">
			<?php wp_nonce_field( 'zmai_manage_users' ); ?>
			<div class="tablenav top">
				<div class="alignleft actions bulkactions">
					<label class="screen-reader-text" for="zmai-bulk-action"><?php esc_html_e( 'Bulk action', 'author-or-user-image' ); ?></label>
					<select id="zmai-bulk-action" name="user_action">
						<option value=""><?php esc_html_e( 'Bulk actions', 'author-or-user-image' ); ?></option>
						<?php if ( 'blocked' === $tab ) : ?>
							<option value="unblock"><?php esc_html_e( 'Unblock', 'author-or-user-image' ); ?></option>
						<?php else : ?>
							<option value="delete"><?php esc_html_e( 'Remove images', 'author-or-user-image' ); ?></option>
							<option value="block"><?php esc_html_e( 'Block and remove images', 'author-or-user-image' ); ?></option>
						<?php endif; ?>
					</select>
					<?php submit_button( __( 'Apply', 'author-or-user-image' ), 'secondary', 'submit', false ); ?>
				</div>
				<?php $this->render_pagination( $query->get_total(), $paged, $tab, $search ); ?>
			</div>
			<table class="wp-list-table widefat fixed striped table-view-list users">
				<thead><tr><td class="manage-column column-cb check-column"><input id="cb-select-all-1" type="checkbox"><label for="cb-select-all-1"><span class="screen-reader-text"><?php esc_html_e( 'Select all', 'author-or-user-image' ); ?></span></label></td><th scope="col"><?php esc_html_e( 'User', 'author-or-user-image' ); ?></th><th scope="col"><?php esc_html_e( 'Email', 'author-or-user-image' ); ?></th><th scope="col"><?php esc_html_e( 'Avatar', 'author-or-user-image' ); ?></th></tr></thead>
				<tbody>
				<?php if ( $users ) : ?>
					<?php foreach ( $users as $user ) : ?>
						<tr>
							<?php /* translators: %s: user display name. */ ?>
							<th scope="row" class="check-column"><input id="user-<?php echo esc_attr( $user->ID ); ?>" name="user_ids[]" type="checkbox" value="<?php echo esc_attr( $user->ID ); ?>"><label for="user-<?php echo esc_attr( $user->ID ); ?>"><span class="screen-reader-text"><?php echo esc_html( sprintf( __( 'Select %s', 'author-or-user-image' ), $user->display_name ) ); ?></span></label></th>
							<td><strong><?php echo esc_html( $user->display_name ); ?></strong><br><span class="description"><?php echo esc_html( $user->user_login ); ?></span></td>
							<td><?php echo esc_html( $user->user_email ); ?></td>
							<td><?php echo get_avatar( $user->ID, 48, '', $user->display_name ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_avatar() returns safe core-generated markup. ?></td>
						</tr>
					<?php endforeach; ?>
				<?php else : ?>
					<?php if ( '' !== $search ) : ?>
						<tr><td colspan="4"><?php esc_html_e( 'No users match your search.', 'author-or-user-image' ); ?></td></tr>
					<?php else : ?>
						<tr><td colspan="4"><?php echo 'blocked' === $tab ? esc_html__( 'No users are blocked.', 'author-or-user-image' ) : esc_html__( 'No user images were found.', 'author-or-user-image' ); ?></td></tr>
					<?php endif; ?>
				<?php endif; ?>
				</tbody>
			</table>
		</form>
		<?php
	}

	/**
	 * Read the search text for the user tables from the address.
	 *
	 * The text is matched against the login, email address and display name. An asterisk at
	 * either end is a wildcard to WP_User_Query, so those are taken out and the text is always
	 * matched anywhere; an asterisk inside the text is matched as typed.
	 *
	 * @return string Search text, at most 100 characters, or '' when there is none.
	 */
	private function user_search_term() {
		// sanitize_text_field() would drop a percent sign with two hex digits after it, and with
		// it part of what was typed, so the text is cleaned by hand; it is escaped on output.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only search text, cleaned on the next lines; state changes require a separate nonce-verified POST.
		$raw = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? wp_unslash( $_GET['s'] ) : '';
		$raw = wp_strip_all_tags( wp_check_invalid_utf8( $raw ) );
		// An asterisk at either end would be read as a wildcard by the user search; inside the
		// text it is an ordinary character.
		$raw = trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/', ' ', $raw ), '* ' );
		// Cut by characters, not bytes, also where the mbstring extension is missing.
		return 1 === preg_match( '/^.{0,100}/us', $raw, $cut ) ? $cut[0] : substr( $raw, 0, 100 );
	}

	/**
	 * Render table pagination.
	 *
	 * @param int    $total  Total matching users.
	 * @param int    $paged  Current page.
	 * @param string $tab    Current tab.
	 * @param string $search Search text that the page links keep.
	 * @return void
	 */
	private function render_pagination( $total, $paged, $tab, $search = '' ) {
		$total_pages = (int) ceil( $total / 50 );
		if ( $total_pages < 2 ) {
			return;
		}

		$query_args = array(
			'page' => 'author-or-user-image-manage',
			'tab'  => $tab,
		);
		if ( '' !== $search ) {
			$query_args['s'] = rawurlencode( $search );
		}
		$query_args['paged'] = '%#%';
		$base                = add_query_arg( $query_args, admin_url( 'users.php' ) );
		echo '<div class="tablenav-pages">';
		echo wp_kses_post(
			paginate_links(
				array(
					'base'    => $base,
					'format'  => '',
					'current' => $paged,
					'total'   => $total_pages,
				)
			)
		);
		echo '</div>';
	}

	/**
	 * Process administrator bulk actions.
	 *
	 * @return void
	 */
	public function manage_users() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'zmai_manage_users' );

		$action     = isset( $_POST['user_action'] ) ? sanitize_key( wp_unslash( $_POST['user_action'] ) ) : '';
		$return_tab = isset( $_POST['return_tab'] ) ? sanitize_key( wp_unslash( $_POST['return_tab'] ) ) : 'images';
		$raw_ids    = isset( $_POST['user_ids'] ) && is_array( $_POST['user_ids'] ) ? wp_unslash( $_POST['user_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Converted to absolute integers below.
		$user_ids   = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );
		if ( ! in_array( $action, array( 'delete', 'block', 'unblock' ), true ) || ! $user_ids ) {
			$this->redirect_manage( 'nothing-selected', $return_tab );
		}

		$blog_id = get_current_blog_id();
		foreach ( $user_ids as $user_id ) {
			if ( ! get_userdata( $user_id ) || ( is_multisite() && ! is_user_member_of_blog( $user_id, $blog_id ) ) ) {
				continue;
			}
			if ( ! current_user_can( 'edit_user', $user_id ) ) {
				continue;
			}
			if ( 'delete' === $action ) {
				$result = $this->store->delete_user_avatar( $user_id );
			} else {
				$result = $this->store->set_blocked( $user_id, 'block' === $action );
			}
			if ( is_wp_error( $result ) ) {
				$this->redirect_manage( 'operation-error', $return_tab );
			}
		}

		$this->redirect_manage( 'users-updated', $return_tab );
	}

	/**
	 * Render plugin settings.
	 *
	 * @return void
	 */
	private function render_settings() {
		$policy      = $this->policy->get_policy();
		$local_mode  = $this->fallback->get_mode();
		$delete_data = (bool) get_option( Image_Store::DELETE_DATA_OPTION, false );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zmai_save_settings">
			<?php wp_nonce_field( 'zmai_save_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Who can upload avatars', 'author-or-user-image' ); ?></th>
					<td>
						<label><input type="radio" name="upload_policy_mode" value="legacy" <?php checked( 'legacy', $policy['mode'] ); ?>> <?php esc_html_e( 'All users who can read', 'author-or-user-image' ); ?></label><br>
						<label><input type="radio" name="upload_policy_mode" value="roles" <?php checked( 'roles', $policy['mode'] ); ?>> <?php esc_html_e( 'Selected roles only', 'author-or-user-image' ); ?></label>
						<?php foreach ( wp_roles()->roles as $slug => $role ) : ?>
							<br><label><input type="checkbox" name="upload_policy_roles[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $policy['roles'], true ) ); ?>> <?php echo esc_html( translate_user_role( $role['name'] ) ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'An empty selected list disables uploads. Existing avatars and removal remain available. Individual blocks always win. Recreating a removed role with the same slug restores its match.', 'author-or-user-image' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Local-only mode (disable Gravatar)', 'author-or-user-image' ); ?></th>
					<td>
						<label><input type="radio" name="local_only_mode" value="off" <?php checked( 'off', $local_mode ); ?>> <?php esc_html_e( 'Off — allow WordPress / Gravatar fallback for guests and users without a local default', 'author-or-user-image' ); ?></label><br>
						<label><input type="radio" name="local_only_mode" value="default" <?php checked( 'default', $local_mode ); ?>> <?php esc_html_e( 'Local silhouette — never call Gravatar; serve role/site default or a local neutral silhouette SVG', 'author-or-user-image' ); ?></label><br>
						<label><input type="radio" name="local_only_mode" value="initials" <?php checked( 'initials', $local_mode ); ?>> <?php esc_html_e( 'Local initials — never call Gravatar; serve role/site default or a local SVG initials avatar from public display names', 'author-or-user-image' ); ?></label>
						<p class="description"><?php esc_html_e( 'When enabled, no requests are sent to Gravatar. Sites that restrict public REST API access should allowlist author-or-user-image/v1/initials or use Local silhouette.', 'author-or-user-image' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="zmai-avatar-size"><?php esc_html_e( 'Avatar image size', 'author-or-user-image' ); ?></label></th>
					<td><input id="zmai-avatar-size" name="avatar_size" type="number" class="small-text" min="32" max="1024" value="<?php echo esc_attr( $this->store->get_size() ); ?>"> <span><?php esc_html_e( 'pixels square', 'author-or-user-image' ); ?></span><p class="description"><?php esc_html_e( 'New uploads receive square 1× and 2× high-DPI renditions at up to this size (2× capped at 1024px), without upscaling. Run "wp zmai regenerate" via WP-CLI to rebuild existing avatars. Sanitized uncropped originals are hidden from the Media Library by default (filterable via zmai_show_avatars_in_media_library).', 'author-or-user-image' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Uninstall behavior', 'author-or-user-image' ); ?></th>
					<td><label><input name="delete_data" type="checkbox" value="1" <?php checked( $delete_data ); ?>> <?php esc_html_e( 'Permanently delete plugin settings and plugin-managed avatar attachments when the plugin is uninstalled.', 'author-or-user-image' ); ?></label><p class="description"><?php esc_html_e( 'This does not run on deactivation. Leave unchecked to preserve user data.', 'author-or-user-image' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'author-or-user-image' ) ); ?>
		</form>
		<?php
		$this->render_lock_diagnostics();
	}

	/**
	 * Render read-only lifecycle lock status without exposing lock tokens or unsafe clear actions.
	 *
	 * @return void
	 */
	private function render_lock_diagnostics() {
		$locks          = $this->store->get_lock()->inspect_locks();
		$release_failed = false;
		$status_error   = is_wp_error( $locks );
		try {
			$release_failed = (bool) $this->store->read_value( 0, '', Migration::RELEASE_FAILED_OPTION );
		} catch ( \Throwable $error ) {
			$status_error = true;
		}
		$scope_labels = array(
			'migration' => __( 'Migration coordinator', 'author-or-user-image' ),
			'blocks'    => __( 'Block list', 'author-or-user-image' ),
			'roles'     => __( 'Role default avatars', 'author-or-user-image' ),
			'default'   => __( 'Default avatar', 'author-or-user-image' ),
			'user'      => __( 'User avatar', 'author-or-user-image' ),
			'unknown'   => __( 'Unknown', 'author-or-user-image' ),
		);
		?>
		<div class="zmai-card">
			<h2><?php esc_html_e( 'Lifecycle lock status', 'author-or-user-image' ); ?></h2>
			<?php if ( $status_error ) : ?>
				<p class="description"><?php esc_html_e( 'Could not read lifecycle lock status from the database.', 'author-or-user-image' ); ?></p>
			<?php elseif ( ! $locks && ! $release_failed ) : ?>
				<p class="description"><?php esc_html_e( 'No active or retained avatar locks were found on this site.', 'author-or-user-image' ); ?></p>
			<?php else : ?>
				<?php if ( $release_failed ) : ?>
					<div class="notice notice-warning inline">
						<p><?php esc_html_e( 'A legacy migration lock release previously failed. Verify no migration process is active and follow the lifecycle recovery guide before retrying.', 'author-or-user-image' ); ?></p>
					</div>
				<?php endif; ?>
				<?php if ( $locks ) : ?>
					<p class="description"><?php esc_html_e( 'Active locks belong to running requests. Retained locks remain after an interrupted operation; confirm no worker is running and reconcile using the lifecycle recovery guide before removing any row.', 'author-or-user-image' ); ?></p>
					<table class="widefat striped">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Lock name', 'author-or-user-image' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Scope', 'author-or-user-image' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Owner ID', 'author-or-user-image' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $locks as $lock ) : ?>
								<tr>
									<td><code><?php echo esc_html( $lock['name'] ); ?></code></td>
									<td><?php echo esc_html( $scope_labels[ $lock['scope'] ] ?? $scope_labels['unknown'] ); ?></td>
									<td><?php echo esc_html( $lock['owner_id'] > 0 ? (string) $lock['owner_id'] : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Save plugin settings.
	 *
	 * @return void
	 */
	public function save_settings() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'A POST request is required.', 'author-or-user-image' ), '', array( 'response' => 405 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'author-or-user-image' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'zmai_save_settings' );

		$has_local_mode = isset( $_POST['local_only_mode'] );
		$local_mode     = '';
		if ( $has_local_mode ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict allowlist check follows immediately without coercion.
			$raw_local_mode = wp_unslash( $_POST['local_only_mode'] );
			if ( ! is_string( $raw_local_mode ) || ! in_array( $raw_local_mode, Local_Fallback::MODES, true ) ) {
				$this->redirect_manage( 'operation-error', 'settings' );
			}
			$local_mode = $raw_local_mode;
		}

		if ( isset( $_POST['upload_policy_mode'] ) || isset( $_POST['upload_policy_roles'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The policy service strictly validates the complete untrusted structure rather than normalizing malformed roles.
			$input  = array(
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict validation in Upload_Policy rejects malformed input without normalization.
				'mode'  => isset( $_POST['upload_policy_mode'] ) ? wp_unslash( $_POST['upload_policy_mode'] ) : null,
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each role is validated against the current site's known slugs.
				'roles' => isset( $_POST['upload_policy_roles'] ) ? wp_unslash( $_POST['upload_policy_roles'] ) : array(),
			);
			$result = $this->policy->save_policy( $input );
			if ( is_wp_error( $result ) ) {
				$this->redirect_manage( 'operation-error', 'settings' );
			}
		}

		if ( $has_local_mode ) {
			$saved_local = $this->fallback->save_mode( $local_mode );
			if ( is_wp_error( $saved_local ) ) {
				$this->redirect_manage( 'operation-error', 'settings' );
			}
		}

		$size = isset( $_POST['avatar_size'] ) ? absint( $_POST['avatar_size'] ) : 150;
		$this->store->update_size( $size );
		update_option( Image_Store::DELETE_DATA_OPTION, isset( $_POST['delete_data'] ) ? 1 : 0, false );
		$this->redirect_manage( 'settings-saved', 'settings' );
	}

	/**
	 * Corrupt persisted policy denies uploads until an administrator repairs it.
	 *
	 * @return void
	 */
	public function policy_notice() {
		$screen = get_current_screen();
		if ( ! current_user_can( 'manage_options' ) || ! $screen || ! in_array( $screen->id, array( 'users_page_author-or-user-image', 'users_page_author-or-user-image-manage' ), true ) ) {
			return;
		}
		$policy = $this->policy->get_policy();
		if ( 'invalid' === $policy['mode'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Author or User Image: the upload policy is invalid. Save a valid policy in Avatar Management settings to enable uploads.', 'author-or-user-image' ) . '</p></div>';
		}
	}

	/**
	 * Render a whitelisted status notice.
	 *
	 * @return void
	 */
	private function render_status_notice() {
		$status = isset( $_GET['zmai_status'] ) ? sanitize_key( wp_unslash( $_GET['zmai_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status value from a redirect.
		$error  = isset( $_GET['zmai_error'] ) ? sanitize_key( wp_unslash( $_GET['zmai_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status value from a redirect.
		$map    = array(
			'uploaded'         => __( 'The image was uploaded.', 'author-or-user-image' ),
			'removed'          => __( 'The image was removed.', 'author-or-user-image' ),
			'users-updated'    => __( 'The selected users were updated.', 'author-or-user-image' ),
			'nothing-selected' => __( 'Choose at least one user and an action.', 'author-or-user-image' ),
			'settings-saved'   => __( 'Settings saved.', 'author-or-user-image' ),
		);

		if ( 'operation-error' === $status ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The requested changes did not all complete. Avatar data may be busy or need administrator recovery. Please retry.', 'author-or-user-image' ) . '</p></div>';
		} elseif ( in_array( $status, array( 'upload-error', 'remove-error' ), true ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( self::upload_error_message( $error ) ) . '</p></div>';
		} elseif ( isset( $map[ $status ] ) ) {
			$class = 'nothing-selected' === $status ? 'notice-warning' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $map[ $status ] ) . '</p></div>';
		}
	}

	/**
	 * Redirect to the self-service page.
	 *
	 * @param string $status Status code.
	 * @param string $error  Optional typed error code.
	 * @return void
	 */
	private function redirect( $status, $error = '' ) {
		if ( $this->is_front_request() ) {
			$status = Front_End::status_message( $status ) ? $status : 'upload-error';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified by handler; strict origin/path validation follows.
			$return = isset( $_POST['zmai_return'] ) ? wp_unslash( $_POST['zmai_return'] ) : '';
			wp_safe_redirect( add_query_arg( 'zmai_status', $status, Front_End::safe_return_url( $return ) ), 303 );
			exit;
		}
		$args = array(
			'page'        => 'author-or-user-image',
			'zmai_status' => sanitize_key( $status ),
		);
		if ( $error ) {
			$args['zmai_error'] = sanitize_key( $error );
		}

		// Core keeps Users submenu pages under profile.php for people who cannot list users.
		wp_safe_redirect( add_query_arg( $args, admin_url( current_user_can( 'list_users' ) ? 'users.php' : 'profile.php' ) ) );
		exit;
	}

	/**
	 * Redirect to an administrator tab.
	 *
	 * @param string $status Status code.
	 * @param string $tab    Optional tab.
	 * @return void
	 */
	private function redirect_manage( $status, $tab = '' ) {
		$tab = $tab ? sanitize_key( $tab ) : 'images';
		if ( ! in_array( $tab, array( 'images', 'blocked', 'settings' ), true ) ) {
			$tab = 'images';
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'author-or-user-image-manage',
					'tab'         => $tab,
					'zmai_status' => sanitize_key( $status ),
				),
				admin_url( 'users.php' )
			)
		);
		exit;
	}

	/**
	 * Map a typed avatar operation error code to a fixed translated message.
	 *
	 * @param string $code Typed error code.
	 * @return string
	 */
	public static function upload_error_message( $code ) {
		$errors = array(
			'zmai_invalid_image'           => __( 'Choose a JPEG, PNG, or static WebP image.', 'author-or-user-image' ),
			'zmai_invalid_image_container' => __( 'Choose a JPEG, PNG, or static WebP image.', 'author-or-user-image' ),
			'zmai_animated_image'          => __( 'Animated images are not supported. Choose a static JPEG, PNG, or WebP image.', 'author-or-user-image' ),
			'zmai_upload_size'             => __( 'The image exceeds this site’s upload limit. Choose a smaller image.', 'author-or-user-image' ),
			'zmai_rate_limited'            => __( 'Too many avatar uploads. Please wait before trying again.', 'author-or-user-image' ),
			'zmai_blocked'                 => __( 'Local avatar uploads are disabled for this account.', 'author-or-user-image' ),
			'zmai_forbidden'               => __( 'You are not allowed to do that.', 'author-or-user-image' ),
			'zmai_metadata_failed'         => __( 'The image metadata could not be removed safely. Choose another image.', 'author-or-user-image' ),
			'zmai_metadata_cmyk'           => __( 'This server cannot safely normalize this CMYK JPEG. Convert it to RGB and try again.', 'author-or-user-image' ),
			'zmai_invalid_dimensions'      => __( 'Choose an image no larger than 4096 by 4096 pixels.', 'author-or-user-image' ),
			'zmai_jpeg_exif_unavailable'   => __( 'JPEG processing requires server EXIF support.', 'author-or-user-image' ),
			'zmai_upload_missing'          => __( 'Choose an image file to upload.', 'author-or-user-image' ),
			'zmai_upload_provenance'       => __( 'Choose a newly uploaded image.', 'author-or-user-image' ),
			'zmai_invalid_policy'          => __( 'Choose a valid upload policy and known site roles.', 'author-or-user-image' ),
			'zmai_invalid_role'            => __( 'Choose a known site role.', 'author-or-user-image' ),
			'zmai_invalid_crop'            => __( 'Choose a valid crop focal point and zoom level.', 'author-or-user-image' ),
			'zmai_busy'                    => __( 'Avatar data is busy or unavailable. Please retry.', 'author-or-user-image' ),
			'zmai_invalid_user'            => __( 'The selected user account does not exist.', 'author-or-user-image' ),
			'zmai_user_not_found'          => __( 'The requested user was not found.', 'author-or-user-image' ),
		);
		return $errors[ $code ] ?? __( 'The image change could not be completed. Please try again or contact an administrator.', 'author-or-user-image' );
	}
}
