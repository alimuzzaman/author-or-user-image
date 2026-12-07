<?php
/**
 * REST API controller for avatar management and settings.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;
use WP_User_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes site-scoped avatar, block-list, bulk, and settings REST endpoints.
 */
final class REST_API {
	/**
	 * REST API namespace.
	 */
	const REST_NAMESPACE = 'author-or-user-image/v1';

	/**
	 * Image storage service.
	 *
	 * @var Image_Store
	 */
	private $store;

	/**
	 * Shared upload policy.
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
	 * Register REST API initialization hook.
	 *
	 * @param Image_Store $store Image storage service.
	 */
	public function __construct( Image_Store $store ) {
		$this->store    = $store;
		$this->policy   = new Upload_Policy( $store );
		$this->fallback = new Local_Fallback( $store );

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_initials_svg' ), 10, 4 );
	}

	/**
	 * Register all plugin REST routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/avatars',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_avatars' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
				'args'                => array(
					'role'     => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'page'     => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'validate_callback' => 'rest_validate_request_arg',
					),
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 50,
						'validate_callback' => 'rest_validate_request_arg',
					),
					'size'     => $this->size_arg(),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/avatars/(?P<user_id>[1-9][0-9]*)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_user_avatar' ),
					'permission_callback' => array( $this, 'check_user_read_permission' ),
					'args'                => array(
						'user_id' => $this->user_id_arg(),
						'size'    => $this->size_arg(),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_user_avatar' ),
					'permission_callback' => array( $this, 'check_user_upload_permission' ),
					'args'                => array(
						'user_id' => $this->user_id_arg(),
						'size'    => $this->size_arg(),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_user_avatar' ),
					'permission_callback' => array( $this, 'check_user_remove_permission' ),
					'args'                => array(
						'user_id' => $this->user_id_arg(),
						'size'    => $this->size_arg(),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/default',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_default_avatar' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'size' => $this->size_arg(),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_default_avatar' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'size' => $this->size_arg(),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_default_avatar' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'size' => $this->size_arg(),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/blocked',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_blocked' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'validate_callback' => 'rest_validate_request_arg',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 50,
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'block_user' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'user_id' => $this->user_id_arg(),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/blocked/(?P<user_id>[1-9][0-9]*)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'unblock_user' ),
				'permission_callback' => array( $this, 'check_admin_user_param_permission' ),
				'args'                => array(
					'user_id' => $this->user_id_arg(),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/bulk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_bulk' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
				'args'                => array(
					'action'   => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array( 'delete', 'block', 'unblock' ),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'user_ids' => array(
						'required'          => true,
						'type'              => 'array',
						'minItems'          => 1,
						'maxItems'          => 50,
						'items'             => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'validate_callback' => array( $this, 'validate_bulk_user_ids' ),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/role-defaults',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_role_defaults' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
				'args'                => array(
					'size' => $this->size_arg(),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/role-defaults/(?P<role>[a-z0-9_-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_role_default_avatar' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'size' => $this->size_arg(),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_role_default_avatar' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'size' => $this->size_arg(),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/initials',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_initials_svg' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'i' => array(
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => array( Local_Fallback::class, 'is_valid_initials' ),
					),
					'c' => array(
						'required'          => true,
						'validate_callback' => array( Local_Fallback::class, 'is_valid_color_index' ),
					),
					'v' => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
	}

	/**
	 * Require site-administrator capabilities.
	 *
	 * @return bool
	 */
	public function check_admin_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Authorize self read or site-administrator read for a target user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public function check_user_read_permission( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user_id = $this->path_user_id( $request );
		if ( get_current_user_id() === $user_id ) {
			return $this->can_self_access( $user_id );
		}
		return $this->check_target_user_admin( $user_id );
	}

	/**
	 * Authorize self upload (subject to site policy) or site-administrator upload.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public function check_user_upload_permission( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user_id = $this->path_user_id( $request );
		if ( get_current_user_id() === $user_id ) {
			return $this->can_self_access( $user_id ) && $this->policy->can_upload( $user_id );
		}
		return $this->check_target_user_admin( $user_id );
	}

	/**
	 * Authorize self removal (even when role-excluded) or site-administrator removal.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public function check_user_remove_permission( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user_id = $this->path_user_id( $request );
		if ( get_current_user_id() === $user_id ) {
			return $this->can_self_access( $user_id );
		}
		return $this->check_target_user_admin( $user_id );
	}

	/**
	 * Authorize admin mutations targeting a supplied user_id path parameter.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public function check_admin_user_param_permission( WP_REST_Request $request ) {
		return $this->check_target_user_admin( $this->path_user_id( $request ) );
	}

	/**
	 * List current-site users who have a local avatar.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_avatars( WP_REST_Request $request ) {
		$role     = $request->get_param( 'role' );
		$page     = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page = min( 50, max( 1, absint( $request->get_param( 'per_page' ) ) ) );
		$size     = $this->requested_size( $request );

		$args = array(
			'number'      => $per_page,
			'offset'      => ( $page - 1 ) * $per_page,
			'orderby'     => 'display_name',
			'order'       => 'ASC',
			'count_total' => true,
			'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin-only paginated avatar listing.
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
			),
		);

		if ( is_string( $role ) && '' !== $role ) {
			$known = wp_roles()->roles;
			if ( sanitize_key( $role ) !== $role || ! is_array( $known ) || ! isset( $known[ $role ] ) ) {
				return new WP_Error( 'zmai_invalid_role', __( 'Unknown role filter.', 'author-or-user-image' ), array( 'status' => 400 ) );
			}
			$args['role'] = $role;
		}

		$query = new WP_User_Query( $args );
		$items = array();
		foreach ( $query->get_results() as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$uid     = (int) $user->ID;
			$blocked = $this->store->is_blocked( $uid );
			$url     = $blocked ? '' : $this->store->get_url( $uid, $size, false );
			$items[] = array(
				'user_id'          => $uid,
				'user_login'       => $user->user_login,
				'display_name'     => $user->display_name,
				'attachment_id'    => $blocked ? 0 : $this->store->get_user_attachment_id( $uid ),
				'url'              => $url,
				'blocked'          => $blocked,
				'has_local_avatar' => '' !== $url,
			);
		}

		return $this->paginated_response( $items, (int) $query->get_total(), $per_page );
	}

	/**
	 * Read avatar state for one user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_user_avatar( WP_REST_Request $request ) {
		$user_id = $this->path_user_id( $request );
		$size    = $this->requested_size( $request );
		return new WP_REST_Response( $this->build_avatar_payload( $user_id, $size ), 200 );
	}

	/**
	 * Upload or replace one user's avatar via multipart request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_user_avatar( WP_REST_Request $request ) {
		$user_id = $this->path_user_id( $request );
		$crop    = $this->parse_request_crop( $request );
		if ( is_wp_error( $crop ) ) {
			return $this->map_error( $crop );
		}
		$field = $this->detect_file_field( $request, array( 'file', 'user_avatar' ) );
		if ( is_wp_error( $field ) ) {
			return $field;
		}

		$by_admin = get_current_user_id() !== $user_id;
		$result   = $this->store->save_upload( $field, $user_id, $by_admin, $crop );
		if ( is_wp_error( $result ) ) {
			return $this->map_error( $result );
		}

		return new WP_REST_Response( $this->build_avatar_payload( $user_id, $this->requested_size( $request ) ), 200 );
	}

	/**
	 * Remove one user's local avatar.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_user_avatar( WP_REST_Request $request ) {
		$user_id = $this->path_user_id( $request );
		$result  = $this->store->delete_user_avatar( $user_id );
		if ( is_wp_error( $result ) ) {
			return $this->map_error( $result );
		}

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'avatar'  => $this->build_avatar_payload( $user_id, $this->requested_size( $request ) ),
			),
			200
		);
	}

	/**
	 * Read the site default avatar state.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_default_avatar( WP_REST_Request $request ) {
		return new WP_REST_Response( $this->build_default_payload( $this->requested_size( $request ) ), 200 );
	}

	/**
	 * Upload or replace the site default avatar via multipart request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_default_avatar( WP_REST_Request $request ) {
		$crop = $this->parse_request_crop( $request );
		if ( is_wp_error( $crop ) ) {
			return $this->map_error( $crop );
		}
		$field = $this->detect_file_field( $request, array( 'file', 'default_avatar' ) );
		if ( is_wp_error( $field ) ) {
			return $field;
		}

		$result = $this->store->save_upload( $field, 0, false, $crop );
		if ( is_wp_error( $result ) ) {
			return $this->map_error( $result );
		}

		return new WP_REST_Response( $this->build_default_payload( $this->requested_size( $request ) ), 200 );
	}

	/**
	 * Remove the site default avatar.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_default_avatar( WP_REST_Request $request ) {
		$result = $this->store->delete_default_avatar();
		if ( is_wp_error( $result ) ) {
			return $this->map_error( $result );
		}

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'default' => $this->build_default_payload( $this->requested_size( $request ) ),
			),
			200
		);
	}

	/**
	 * List blocked users on the current site.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function list_blocked( WP_REST_Request $request ) {
		$page     = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page = min( 50, max( 1, absint( $request->get_param( 'per_page' ) ) ) );

		$query = new WP_User_Query(
			array(
				'number'      => $per_page,
				'offset'      => ( $page - 1 ) * $per_page,
				'orderby'     => 'display_name',
				'order'       => 'ASC',
				'count_total' => true,
				'meta_key'    => Image_Store::user_meta_key( Image_Store::BLOCKED_META ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin-only paginated blocked-user listing.
				'meta_value'  => 1, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin-only paginated blocked-user listing.
			)
		);

		$items = array();
		foreach ( $query->get_results() as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}
			$items[] = array(
				'user_id'      => (int) $user->ID,
				'user_login'   => $user->user_login,
				'display_name' => $user->display_name,
				'blocked'      => true,
			);
		}

		return $this->paginated_response( $items, (int) $query->get_total(), $per_page );
	}

	/**
	 * Block local avatar uploads for a user and remove any existing avatar.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function block_user( WP_REST_Request $request ) {
		$user_id    = absint( $request['user_id'] );
		$authorized = $this->check_target_user_admin( $user_id );
		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}
		if ( true !== $authorized ) {
			return new WP_Error( 'zmai_forbidden', Admin::upload_error_message( 'zmai_forbidden' ), array( 'status' => 403 ) );
		}

		$result = $this->store->set_blocked( $user_id, true );
		if ( is_wp_error( $result ) ) {
			return $this->map_error( $result );
		}

		return new WP_REST_Response(
			array(
				'user_id' => $user_id,
				'blocked' => true,
			),
			200
		);
	}

	/**
	 * Unblock local avatar uploads for a user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function unblock_user( WP_REST_Request $request ) {
		$user_id = $this->path_user_id( $request );
		$result  = $this->store->set_blocked( $user_id, false );
		if ( is_wp_error( $result ) ) {
			return $this->map_error( $result );
		}

		return new WP_REST_Response(
			array(
				'user_id' => $user_id,
				'blocked' => false,
			),
			200
		);
	}

	/**
	 * Validate bulk user_ids arrays strictly before running mutations.
	 *
	 * @param mixed $value Untrusted parameter value.
	 * @return bool
	 */
	public function validate_bulk_user_ids( $value ) {
		if ( ! is_array( $value ) || count( $value ) < 1 || count( $value ) > 50 || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( is_int( $item ) ) {
				if ( $item < 1 ) {
					return false;
				}
			} elseif ( is_string( $item ) && preg_match( '/^[1-9][0-9]*$/D', $item ) ) {
				if ( (int) $item < 1 ) {
					return false;
				}
			} else {
				return false;
			}
		}
		return true;
	}

	/**
	 * Perform bounded bulk avatar delete/block/unblock actions.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_bulk( WP_REST_Request $request ) {
		$action   = sanitize_key( (string) $request->get_param( 'action' ) );
		$raw_ids  = $request->get_param( 'user_ids' );
		$user_ids = is_array( $raw_ids ) ? array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) ) : array();
		if ( ! in_array( $action, array( 'delete', 'block', 'unblock' ), true ) || ! $user_ids || count( $user_ids ) > 50 ) {
			return new WP_Error( 'zmai_invalid_request', __( 'Provide an allowed bulk action and between 1 and 50 user IDs.', 'author-or-user-image' ), array( 'status' => 400 ) );
		}

		$succeeded = array();
		$failed    = array();
		$blog_id   = get_current_blog_id();

		foreach ( $user_ids as $uid ) {
			if ( ! get_userdata( $uid ) || ( is_multisite() && ! is_user_member_of_blog( $uid, $blog_id ) ) ) {
				$failed[] = array(
					'user_id' => $uid,
					'code'    => 'zmai_user_not_found',
				);
				continue;
			}
			if ( ! current_user_can( 'edit_user', $uid ) ) {
				$failed[] = array(
					'user_id' => $uid,
					'code'    => 'zmai_forbidden',
				);
				continue;
			}

			if ( 'delete' === $action ) {
				$result = $this->store->delete_user_avatar( $uid );
			} else {
				$result = $this->store->set_blocked( $uid, 'block' === $action );
			}

			if ( is_wp_error( $result ) ) {
				$failed[] = array(
					'user_id' => $uid,
					'code'    => $result->get_error_code(),
				);
			} else {
				$succeeded[] = $uid;
			}
		}

		return new WP_REST_Response(
			array(
				'action'    => $action,
				'succeeded' => $succeeded,
				'failed'    => $failed,
			),
			200
		);
	}

	/**
	 * Read current-site plugin settings.
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings() {
		return new WP_REST_Response( $this->build_settings_payload(), 200 );
	}

	/**
	 * Validate and persist updated current-site plugin settings.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_settings( WP_REST_Request $request ) {
		$has_size       = $request->has_param( 'avatar_size' );
		$has_uninstall  = $request->has_param( 'delete_data_on_uninstall' );
		$has_policy     = $request->has_param( 'upload_policy' );
		$has_local_mode = $request->has_param( 'local_only_mode' );

		$parsed_size = 0;
		if ( $has_size ) {
			$raw_size = $request->get_param( 'avatar_size' );
			if ( is_int( $raw_size ) ) {
				$parsed_size = $raw_size;
			} elseif ( is_string( $raw_size ) && preg_match( '/^[0-9]+$/D', $raw_size ) ) {
				$parsed_size = (int) $raw_size;
			} else {
				return new WP_Error( 'zmai_invalid_size', __( 'Avatar size must be an integer between 32 and 1024.', 'author-or-user-image' ), array( 'status' => 400 ) );
			}
			if ( $parsed_size < 32 || $parsed_size > 1024 ) {
				return new WP_Error( 'zmai_invalid_size', __( 'Avatar size must be an integer between 32 and 1024.', 'author-or-user-image' ), array( 'status' => 400 ) );
			}
		}

		$parsed_uninstall = false;
		if ( $has_uninstall ) {
			$raw_uninstall = $request->get_param( 'delete_data_on_uninstall' );
			if ( ! is_bool( $raw_uninstall ) ) {
				return new WP_Error( 'zmai_invalid_setting', __( 'Uninstall cleanup flag must be a boolean.', 'author-or-user-image' ), array( 'status' => 400 ) );
			}
			$parsed_uninstall = $raw_uninstall;
		}

		$parsed_local_mode = '';
		if ( $has_local_mode ) {
			$raw_local_mode = $request->get_param( 'local_only_mode' );
			if ( ! is_string( $raw_local_mode ) || ! in_array( $raw_local_mode, Local_Fallback::MODES, true ) ) {
				return new WP_Error( 'zmai_invalid_setting', __( 'Choose a valid local-only avatar mode.', 'author-or-user-image' ), array( 'status' => 400 ) );
			}
			$parsed_local_mode = $raw_local_mode;
		}

		if ( $has_policy ) {
			$raw_policy = $request->get_param( 'upload_policy' );
			if ( ! is_array( $raw_policy ) ) {
				return new WP_Error( 'zmai_invalid_policy', __( 'Choose a valid upload policy and known site roles.', 'author-or-user-image' ), array( 'status' => 400 ) );
			}
			$saved = $this->policy->save_policy( $raw_policy );
			if ( is_wp_error( $saved ) ) {
				if ( 'zmai_storage' === $saved->get_error_code() ) {
					return new WP_Error( 'zmai_storage', __( 'Settings could not be saved completely. Please retry.', 'author-or-user-image' ), array( 'status' => 500 ) );
				}
				return $this->map_error( $saved );
			}
		}

		if ( $has_local_mode ) {
			$saved_local = $this->fallback->save_mode( $parsed_local_mode );
			if ( is_wp_error( $saved_local ) ) {
				return new WP_Error( 'zmai_storage', __( 'Settings could not be saved completely. Please retry.', 'author-or-user-image' ), array( 'status' => 500 ) );
			}
		}

		if ( $has_size ) {
			$this->store->update_size( $parsed_size );
		}
		if ( $has_uninstall ) {
			update_option( Image_Store::DELETE_DATA_OPTION, $parsed_uninstall ? 1 : 0, false );
		}

		return new WP_REST_Response( $this->build_settings_payload(), 200 );
	}

	/**
	 * List per-role default avatars for the current site.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function list_role_defaults( WP_REST_Request $request ) {
		$size     = $this->requested_size( $request );
		$roles    = wp_roles()->roles;
		$defaults = $this->store->get_role_defaults();
		$items    = array();
		$seen     = array();

		if ( is_array( $roles ) ) {
			foreach ( $roles as $slug => $info ) {
				if ( ! $this->store->is_valid_role_slug( $slug ) ) {
					continue;
				}
				$seen[ $slug ] = true;
				$items[]       = $this->build_role_default_payload( $slug, isset( $info['name'] ) ? translate_user_role( $info['name'] ) : $slug, $size );
			}
		}

		foreach ( array_keys( $defaults ) as $slug ) {
			if ( isset( $seen[ $slug ] ) ) {
				continue;
			}
			$items[] = $this->build_role_default_payload( $slug, $slug, $size );
		}

		return new WP_REST_Response( $items, 200 );
	}

	/**
	 * Upload or replace a per-role default avatar via multipart request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_role_default_avatar( WP_REST_Request $request ) {
		$role = $this->path_role( $request );
		if ( '' === $role ) {
			return new WP_Error( 'zmai_invalid_role', Admin::upload_error_message( 'zmai_invalid_role' ), array( 'status' => 400 ) );
		}
		$crop = $this->parse_request_crop( $request );
		if ( is_wp_error( $crop ) ) {
			return $this->map_error( $crop );
		}
		$field = $this->detect_file_field( $request, array( 'file', 'role_avatar' ) );
		if ( is_wp_error( $field ) ) {
			return $field;
		}
		$result = $this->store->save_role_default_upload( $field, $role, $crop );
		if ( is_wp_error( $result ) ) {
			return $this->map_error( $result );
		}
		$roles = wp_roles()->roles;
		$label = is_array( $roles ) && isset( $roles[ $role ]['name'] ) ? translate_user_role( $roles[ $role ]['name'] ) : $role;
		return new WP_REST_Response( $this->build_role_default_payload( $role, $label, $this->requested_size( $request ) ), 200 );
	}

	/**
	 * Remove a per-role default avatar.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_role_default_avatar( WP_REST_Request $request ) {
		$role = $this->path_role( $request );
		if ( '' === $role ) {
			return new WP_Error( 'zmai_invalid_role', Admin::upload_error_message( 'zmai_invalid_role' ), array( 'status' => 400 ) );
		}
		$result = $this->store->delete_role_default_avatar( $role );
		if ( is_wp_error( $result ) ) {
			return $this->map_error( $result );
		}
		$roles = wp_roles()->roles;
		$label = is_array( $roles ) && isset( $roles[ $role ]['name'] ) ? translate_user_role( $roles[ $role ]['name'] ) : $role;
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'role'    => $this->build_role_default_payload( $role, $label, $this->requested_size( $request ) ),
			),
			200
		);
	}

	/**
	 * Build a stateless SVG initials avatar response with strict security and cache headers.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_initials_svg( WP_REST_Request $request ) {
		$initials = (string) $request->get_param( 'i' );
		$color    = (int) $request->get_param( 'c' );
		$svg      = Local_Fallback::render_initials_svg( $initials, $color );
		$response = new WP_REST_Response( $svg, 200 );
		$response->header( 'Content-Type', 'image/svg+xml; charset=utf-8' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Content-Security-Policy', "default-src 'none'; sandbox" );
		$response->header( 'Cache-Control', is_user_logged_in() ? 'private, max-age=3600' : 'public, max-age=31536000, immutable' );
		return $response;
	}

	/**
	 * Emit raw SVG bytes for the initials route instead of JSON-encoding the response string.
	 *
	 * Preserves errors, non-200 responses, already-served responses, and HEAD body suppression.
	 *
	 * @param bool              $served  Whether the request has already been served.
	 * @param \WP_HTTP_Response $result  Response to send.
	 * @param WP_REST_Request   $request Incoming request.
	 * @param \WP_REST_Server   $server  REST server instance.
	 * @return bool
	 */
	public function serve_initials_svg( $served, $result, $request, $server ) {
		unset( $server );
		if ( $served || ! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request ) {
			return $served;
		}
		if ( '/' . self::REST_NAMESPACE . '/initials' !== $request->get_route() || $result->is_error() || 200 !== $result->get_status() ) {
			return $served;
		}
		$headers = $result->get_headers();
		$ctype   = isset( $headers['Content-Type'] ) ? (string) $headers['Content-Type'] : '';
		$data    = $result->get_data();
		if ( 'image/svg+xml; charset=utf-8' !== $ctype || ! is_string( $data ) ) {
			return $served;
		}
		if ( 'HEAD' !== $request->get_method() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed SVG template with validated hex color and ENT_XML1-escaped 1-2 character initials.
			echo $data;
		}
		return true;
	}

	/**
	 * Extract the validated path role slug without allowing query or body shadowing.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return string
	 */
	private function path_role( WP_REST_Request $request ) {
		$url_params = $request->get_url_params();
		$role       = isset( $url_params['role'] ) && is_string( $url_params['role'] ) ? $url_params['role'] : '';
		return $this->store->is_valid_role_slug( $role ) ? $role : '';
	}

	/**
	 * Parse optional focal-point and zoom crop parameters from a REST upload request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return array{x:float,y:float,zoom:float}|null|WP_Error
	 */
	private function parse_request_crop( WP_REST_Request $request ) {
		$raw_x    = $request->has_param( 'crop_x' ) ? $request->get_param( 'crop_x' ) : null;
		$raw_y    = $request->has_param( 'crop_y' ) ? $request->get_param( 'crop_y' ) : null;
		$raw_zoom = $request->has_param( 'crop_zoom' ) ? $request->get_param( 'crop_zoom' ) : null;
		return Image_Processor::parse_crop( $raw_x, $raw_y, $raw_zoom );
	}

	/**
	 * Build one role-default avatar payload.
	 *
	 * @param string $role  Role slug.
	 * @param string $label Translated role label.
	 * @param int    $size  Requested preview size.
	 * @return array
	 */
	private function build_role_default_payload( $role, $label, $size ) {
		$attachment_id = $this->store->get_role_default_attachment_id( $role );
		$url           = $attachment_id ? $this->store->get_role_default_url( $role, $size ) : '';
		return array(
			'role'               => $role,
			'name'               => $label,
			'attachment_id'      => $attachment_id,
			'url'                => $url,
			'has_default_avatar' => '' !== $url,
		);
	}

	/**
	 * Extract the validated path user_id without allowing query or body shadowing.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return int
	 */
	private function path_user_id( WP_REST_Request $request ) {
		$url_params = $request->get_url_params();
		return isset( $url_params['user_id'] ) ? absint( $url_params['user_id'] ) : 0;
	}

	/**
	 * Shared route argument definition for user_id parameters.
	 *
	 * @return array
	 */
	private function user_id_arg() {
		return array(
			'required'          => true,
			'type'              => 'integer',
			'minimum'           => 1,
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'absint',
		);
	}

	/**
	 * Shared route argument definition for optional preview size parameters.
	 *
	 * @return array
	 */
	private function size_arg() {
		return array(
			'type'              => 'integer',
			'minimum'           => 16,
			'maximum'           => 1024,
			'validate_callback' => 'rest_validate_request_arg',
		);
	}

	/**
	 * Check whether the logged-in user can act on their own site-scoped avatar.
	 *
	 * @param int $user_id Current user ID.
	 * @return bool
	 */
	private function can_self_access( $user_id ) {
		if ( ! current_user_can( 'read' ) ) {
			return false;
		}
		if ( is_multisite() && ! is_user_member_of_blog( $user_id, get_current_blog_id() ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Check admin permissions, target existence, edit_user capability, and site membership.
	 *
	 * @param int $user_id Target user ID.
	 * @return bool|WP_Error
	 */
	private function check_target_user_admin( $user_id ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( $user_id < 1 || ! get_userdata( $user_id ) || ( is_multisite() && ! is_user_member_of_blog( $user_id, get_current_blog_id() ) ) ) {
			return new WP_Error( 'zmai_user_not_found', __( 'The requested user was not found.', 'author-or-user-image' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Find the uploaded multipart field name from allowlisted candidates.
	 *
	 * @param WP_REST_Request   $request    Incoming request.
	 * @param array<int,string> $candidates Allowed field names.
	 * @return string|WP_Error
	 */
	private function detect_file_field( WP_REST_Request $request, array $candidates ) {
		$files = $request->get_file_params();
		foreach ( $candidates as $candidate ) {
			if ( isset( $files[ $candidate ] ) && is_array( $files[ $candidate ] ) ) {
				return $candidate;
			}
		}
		if ( $this->is_oversized_post_body( $request, $files ) ) {
			return new WP_Error( 'zmai_upload_size', Admin::upload_error_message( 'zmai_upload_size' ), array( 'status' => 400 ) );
		}
		return new WP_Error( 'zmai_upload_missing', __( 'Choose an image file to upload.', 'author-or-user-image' ), array( 'status' => 400 ) );
	}

	/**
	 * Detect whether PHP discarded an oversized multipart request body before populating files.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @param array           $files   Uploaded file parameters.
	 * @return bool
	 */
	private function is_oversized_post_body( WP_REST_Request $request, array $files ) {
		$post_max = function_exists( 'ini_get' ) ? (string) ini_get( 'post_max_size' ) : '';
		$limit    = '' !== $post_max ? wp_convert_hr_to_bytes( $post_max ) : 0;
		if ( $limit <= 0 || $files || $request->get_body_params() ) {
			return false;
		}
		$header = $request->get_header( 'content-length' );
		if ( is_string( $header ) && '' !== $header ) {
			$length = trim( $header );
		} else {
			$length = isset( $_SERVER['CONTENT_LENGTH'] ) && is_string( $_SERVER['CONTENT_LENGTH'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) ) : '';
		}
		return '' !== $length && ctype_digit( $length ) && (float) $length > $limit;
	}

	/**
	 * Clamp requested preview size or fall back to the configured default.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return int
	 */
	private function requested_size( WP_REST_Request $request ) {
		$size = $request->get_param( 'size' );
		if ( null === $size || '' === $size ) {
			return $this->store->get_size();
		}
		return min( 1024, max( 16, absint( $size ) ) );
	}

	/**
	 * Build a user avatar state payload.
	 *
	 * @param int $user_id Target user ID.
	 * @param int $size    Requested image size.
	 * @return array
	 */
	private function build_avatar_payload( $user_id, $size ) {
		$blocked      = $this->store->is_blocked( $user_id );
		$url          = $blocked ? '' : $this->store->get_url( $user_id, $size, false );
		$fallback_url = $blocked ? '' : $this->store->get_url( $user_id, $size, true );
		return array(
			'user_id'          => $user_id,
			'attachment_id'    => $blocked ? 0 : $this->store->get_user_attachment_id( $user_id ),
			'url'              => $url,
			'fallback_url'     => $fallback_url,
			'blocked'          => $blocked,
			'can_upload'       => $this->policy->can_upload( $user_id ),
			'has_local_avatar' => '' !== $url,
		);
	}

	/**
	 * Build the site default avatar payload.
	 *
	 * @param int $size Requested image size.
	 * @return array
	 */
	private function build_default_payload( $size ) {
		$url = $this->store->get_url( 0, $size );
		return array(
			'attachment_id'      => $this->store->get_default_attachment_id(),
			'url'                => $url,
			'has_default_avatar' => '' !== $url,
		);
	}

	/**
	 * Build the current-site settings payload.
	 *
	 * @return array
	 */
	private function build_settings_payload() {
		return array(
			'upload_policy'            => $this->policy->get_policy(),
			'local_only_mode'          => $this->fallback->get_mode(),
			'avatar_size'              => $this->store->get_size(),
			'delete_data_on_uninstall' => (bool) get_option( Image_Store::DELETE_DATA_OPTION, false ),
		);
	}

	/**
	 * Wrap paginated items with standard WordPress pagination headers.
	 *
	 * @param array $items    Page items.
	 * @param int   $total    Total matching items.
	 * @param int   $per_page Page size.
	 * @return WP_REST_Response
	 */
	private function paginated_response( array $items, $total, $per_page ) {
		$total_pages = $total > 0 ? (int) ceil( $total / $per_page ) : 0;
		$response    = new WP_REST_Response( $items, 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $total_pages );
		return $response;
	}

	/**
	 * Map internal plugin errors onto typed HTTP status codes.
	 *
	 * @param WP_Error $error Internal error.
	 * @return WP_Error
	 */
	private function map_error( WP_Error $error ) {
		$code   = $error->get_error_code();
		$status = 500;
		if ( 'zmai_rate_limited' === $code ) {
			$status = 429;
		} elseif ( in_array( $code, array( 'zmai_blocked', 'zmai_forbidden' ), true ) ) {
			$status = 403;
		} elseif ( 'zmai_busy' === $code ) {
			$status = 409;
		} elseif ( in_array( $code, array( 'zmai_invalid_user', 'zmai_user_not_found' ), true ) ) {
			$status = 404;
		} elseif ( in_array(
			$code,
			array(
				'zmai_invalid_image',
				'zmai_invalid_image_container',
				'zmai_animated_image',
				'zmai_upload_size',
				'zmai_invalid_dimensions',
				'zmai_metadata_failed',
				'zmai_metadata_cmyk',
				'zmai_jpeg_exif_unavailable',
				'zmai_image_format',
				'zmai_upload_failed',
				'zmai_upload_provenance',
				'zmai_upload_missing',
				'upload_error',
				'zmai_invalid_policy',
				'zmai_invalid_role',
				'zmai_invalid_crop',
				'zmai_invalid_size',
				'zmai_invalid_setting',
			),
			true
		) ) {
			$status = 400;
		}
		return new WP_Error( $code, Admin::upload_error_message( $code ), array( 'status' => $status ) );
	}
}
