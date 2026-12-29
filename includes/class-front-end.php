<?php
/**
 * Current-user avatar forms for published content.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

defined( 'ABSPATH' ) || exit;

/** Shares one native form between the block and shortcode. */
final class Front_End {
	/** Block name from blocks/avatar-upload/block.json. */
	const BLOCK_NAME = 'author-or-user-image/avatar-upload';

	/** Shortcode tag registered in register(). */
	const SHORTCODE = 'author_or_user_image_upload';

	/** Shortcode that displays a user's avatar. */
	const DISPLAY_SHORTCODE = 'author_or_user_image';

	/**
	 * Avatar storage.
	 *
	 * @var Image_Store
	 */
	private $store;

	/**
	 * Upload eligibility.
	 *
	 * @var Upload_Policy
	 */
	private $policy;

	/**
	 * Whether the crop picker settings were added to the page.
	 *
	 * @var bool
	 */
	private $crop_settings_added = false;

	/**
	 * Register integration hooks.
	 *
	 * @param Image_Store $store Avatar storage.
	 */
	public function __construct( Image_Store $store ) {
		$this->store  = $store;
		$this->policy = new Upload_Policy( $store );
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'template_redirect', array( $this, 'prevent_cache' ), 0 );
	}

	/**
	 * Labels and upload limits for the crop picker script.
	 *
	 * The limits let the script replace a photo the server would refuse with a smaller copy
	 * before it is sent. The server checks every upload again.
	 *
	 * @return array<string,string|int>
	 */
	public static function crop_picker_settings() {
		return array(
			'heading'       => __( 'Adjust square crop', 'author-or-user-image' ),
			'instructions'  => __( 'Click, drag, or use arrow keys to choose the focal point.', 'author-or-user-image' ),
			'zoomLabel'     => __( 'Zoom', 'author-or-user-image' ),
			'resetLabel'    => __( 'Reset to center', 'author-or-user-image' ),
			'previewLabel'  => __( 'Square preview', 'author-or-user-image' ),
			/* translators: 1: width in pixels, 2: height in pixels. */
			'resizedNotice' => __( 'This photo is larger than the site accepts. A smaller copy (%1$s × %2$s pixels) will be uploaded instead.', 'author-or-user-image' ),
			'maxDimension'  => Image_Processor::MAX_DIMENSION,
			'maxBytes'      => min( (int) wp_max_upload_size(), Image_Processor::MAX_FILE_SIZE ),
		);
	}

	/**
	 * Register metadata, the editor placeholder and shared stylesheet.
	 *
	 * @return void
	 */
	public function register() {
		wp_register_style( 'zmai-front-end', ZMAI_URL . 'assets/css/front-end.css', array(), ZMAI_VERSION );
		wp_register_script( 'zmai-crop-picker', ZMAI_URL . 'assets/js/crop-picker.js', array(), ZMAI_VERSION, true );
		wp_register_script( 'zmai-avatar-upload-editor', ZMAI_URL . 'assets/js/avatar-upload-editor.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ), ZMAI_VERSION, true );
		wp_set_script_translations( 'zmai-avatar-upload-editor', 'author-or-user-image' );
		register_block_type( ZMAI_PATH . 'blocks/avatar-upload', array( 'render_callback' => array( $this, 'render_form' ) ) );
		add_shortcode( 'author_or_user_image_upload', array( $this, 'render_form' ) );
		add_shortcode( self::DISPLAY_SHORTCODE, array( $this, 'render_avatar' ) );
	}

	/**
	 * Render the display shortcode: the avatar of the post author or of a named user.
	 *
	 * Attributes: `user` (ID or login, default the author of the current post), `size` in pixels
	 * (16 to 512, default 96), `link="author"` to link to the user's posts, and `class`.
	 * A user is never looked up by email address. Shows nothing when there is no such user or avatars are off.
	 *
	 * @param array|string $attributes Shortcode attributes.
	 * @return string
	 */
	public function render_avatar( $attributes = array() ) {
		$attributes = shortcode_atts(
			array(
				'user'  => '',
				'size'  => 96,
				'link'  => '',
				'class' => '',
			),
			is_array( $attributes ) ? $attributes : array(),
			self::DISPLAY_SHORTCODE
		);
		$wanted     = is_scalar( $attributes['user'] ) ? trim( (string) $attributes['user'] ) : '';
		$user       = false;
		if ( '' === $wanted ) {
			$post = get_post();
			$user = $post instanceof \WP_Post && $post->post_author ? get_userdata( (int) $post->post_author ) : false;
		} elseif ( 1 === preg_match( '/^[1-9][0-9]{0,9}$/D', $wanted ) ) {
			$user = get_userdata( (int) $wanted );
		} else {
			// Looked up as a login only, never as an email address. A login may itself contain "@".
			$user = get_user_by( 'login', $wanted );
		}
		if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) ) {
			return '';
		}

		$size    = is_numeric( $attributes['size'] ) ? max( 16, min( 512, (int) $attributes['size'] ) ) : 96;
		$classes = array( 'zmai-avatar' );
		foreach ( preg_split( '/\s+/', is_scalar( $attributes['class'] ) ? (string) $attributes['class'] : '', -1, PREG_SPLIT_NO_EMPTY ) as $class ) {
			$class = sanitize_html_class( $class );
			if ( '' !== $class ) {
				$classes[] = $class;
			}
		}
		$avatar = get_avatar( $user->ID, $size, '', $user->display_name, array( 'class' => array_slice( array_unique( $classes ), 0, 6 ) ) );
		if ( ! is_string( $avatar ) || '' === $avatar ) {
			return '';
		}
		if ( 'author' === $attributes['link'] ) {
			$avatar = '<a class="zmai-avatar-link" href="' . esc_url( get_author_posts_url( $user->ID ) ) . '">' . $avatar . '</a>';
		}
		return $avatar;
	}

	/**
	 * Early no-cache headers for queried content that contains the upload block or shortcode.
	 *
	 * Page caches must also exclude pages containing these forms. A callback
	 * cannot bypass a cache that served the request before WordPress loaded.
	 * Other signed-in pages stay cacheable; rendered forms mark themselves.
	 *
	 * @return void
	 */
	public function prevent_cache() {
		if ( is_user_logged_in() && self::queried_content_has_form() ) {
			$this->mark_uncacheable();
		}
	}

	/**
	 * Whether the main query's post contains the block or shortcode, directly or inside synced patterns.
	 *
	 * @return bool
	 */
	private static function queried_content_has_form() {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		$budget = 20;
		$stack  = array();
		return self::content_has_form( $post->post_content, $stack, 0, $budget );
	}

	/**
	 * Recursively inspect post or synced-pattern content for the upload block or shortcode.
	 *
	 * Uses branch-local cycle detection matching WordPress core's synced pattern renderer and
	 * fails safe (returns true so signed-in responses stay uncacheable) if depth or ref budgets
	 * are exhausted before finishing the scan.
	 *
	 * @param string          $content Post or pattern content.
	 * @param array<int,bool> $stack   Active pattern ancestor stack for branch-local cycle detection.
	 * @param int             $depth   Current synced-pattern nesting depth.
	 * @param int             $budget  Remaining pattern inspection budget across the scan.
	 * @return bool
	 */
	public static function content_has_form( $content, array &$stack = array(), $depth = 0, &$budget = 20 ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return false;
		}
		if ( has_block( self::BLOCK_NAME, $content ) || has_shortcode( $content, self::SHORTCODE ) ) {
			return true;
		}
		if ( ! has_block( 'core/block', $content ) ) {
			return false;
		}
		if ( $depth >= 5 ) {
			// Depth budget reached while synced patterns remain: fail safe as uncacheable.
			return true;
		}
		$refs = array();
		self::collect_synced_pattern_refs( parse_blocks( $content ), $refs );
		foreach ( $refs as $ref_id ) {
			if ( isset( $stack[ $ref_id ] ) ) {
				continue;
			}
			if ( $budget <= 0 ) {
				// Ref budget exhausted while uninspected synced patterns remain: fail safe.
				return true;
			}
			--$budget;
			$pattern = get_post( $ref_id );
			if ( ! $pattern instanceof \WP_Post || 'wp_block' !== $pattern->post_type || 'publish' !== $pattern->post_status || '' !== $pattern->post_password ) {
				continue;
			}
			$stack[ $ref_id ] = true;
			$found            = self::content_has_form( $pattern->post_content, $stack, $depth + 1, $budget );
			unset( $stack[ $ref_id ] );
			if ( $found ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Collect canonical positive integer synced-pattern refs from parsed blocks and innerBlocks.
	 *
	 * @param array<int,array> $blocks Parsed block tree.
	 * @param array<int,int>   $refs   Collected pattern post IDs.
	 * @return void
	 */
	private static function collect_synced_pattern_refs( array $blocks, array &$refs ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( isset( $block['blockName'] ) && 'core/block' === $block['blockName'] && isset( $block['attrs']['ref'] ) ) {
				$raw_ref = $block['attrs']['ref'];
				if ( ( is_int( $raw_ref ) && $raw_ref > 0 ) || ( is_string( $raw_ref ) && 1 === preg_match( '/^[1-9][0-9]*$/D', $raw_ref ) ) ) {
					$refs[] = (int) $raw_ref;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				self::collect_synced_pattern_refs( $block['innerBlocks'], $refs );
			}
		}
	}

	/**
	 * Mark the response uncacheable for page caches and send no-cache headers.
	 *
	 * @return void
	 */
	private function mark_uncacheable() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- This is the established page-cache interoperability constant.
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Validate against this site's origin and path, independently of host filters.
	 *
	 * @param mixed $url Untrusted absolute return URL.
	 * @return string Safe return URL, or the site's home page.
	 */
	public static function safe_return_url( $url ) {
		$home = home_url( '/' );
		if ( ! is_string( $url ) || '' === $url || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return $home;
		}
		$decoded = $url;
		for ( $i = 0; $i < 3; ++$i ) {
			$decoded = rawurldecode( $decoded );
		}
		if ( preg_match( '/[\x00-\x1f\x7f\\\\]/', $decoded ) ) {
			return $home;
		}
		$base   = wp_parse_url( $home );
		$target = wp_parse_url( $url );
		if ( ! is_array( $target ) || isset( $target['user'] ) || isset( $target['pass'] ) || empty( $target['scheme'] ) || empty( $target['host'] ) ) {
			return $home;
		}
		foreach ( array( 'scheme', 'host' ) as $part ) {
			if ( strtolower( $base[ $part ] ) !== strtolower( $target[ $part ] ) ) {
				return $home;
			}
		}
		$base_port   = isset( $base['port'] ) ? $base['port'] : ( 'https' === $base['scheme'] ? 443 : 80 );
		$target_port = isset( $target['port'] ) ? $target['port'] : ( 'https' === strtolower( $target['scheme'] ) ? 443 : 80 );
		if ( $base_port !== $target_port ) {
			return $home;
		}
		$path   = isset( $target['path'] ) ? $target['path'] : '/';
		$prefix = isset( $base['path'] ) ? $base['path'] : '/';
		for ( $i = 0; $i < 3; ++$i ) {
			$path   = rawurldecode( $path );
			$prefix = rawurldecode( $prefix );
		}
		$prefix = trailingslashit( $prefix );
		if ( 0 !== strpos( trailingslashit( $path ), $prefix ) || preg_match( '~(?:^|/)(?:\.{1,2}|wp-admin|wp-login\.php)(?:/|$)~i', $path ) || false !== strpos( $path, '%' ) || false !== strpos( $path, '//' ) ) {
			return $home;
		}
		$query = array();
		if ( isset( $target['query'] ) ) {
			wp_parse_str( $target['query'], $query );
		}
		if ( isset( $query['action'] ) || isset( $query['_wpnonce'] ) || isset( $query['redirect_to'] ) ) {
			return $home;
		}
		return remove_query_arg( array( 'zmai_status', 'zmai_error' ), $url );
	}

	/**
	 * Map only fixed result codes to translated text.
	 *
	 * @param mixed $status Result code.
	 * @return string Notice or empty string.
	 */
	public static function status_message( $status ) {
		$messages = array(
			'uploaded'         => __( 'The image was uploaded.', 'author-or-user-image' ),
			'removed'          => __( 'The image was removed.', 'author-or-user-image' ),
			'denied'           => __( 'Local avatar uploads are disabled for your account.', 'author-or-user-image' ),
			'rate-limited'     => __( 'Too many avatar uploads. Please wait before trying again.', 'author-or-user-image' ),
			'upload-error'     => __( 'The image could not be saved. Check the file and try again. If the problem continues, contact an administrator.', 'author-or-user-image' ),
			'remove-error'     => __( 'The image could not be removed. Please retry. If the problem continues, contact an administrator.', 'author-or-user-image' ),
			'upload-too-large' => __( 'The upload exceeds the server request limit. Choose a smaller image.', 'author-or-user-image' ),
		);
		return is_string( $status ) && isset( $messages[ $status ] ) ? $messages[ $status ] : '';
	}

	/**
	 * Whether the current execution is serving a WordPress REST API request.
	 *
	 * @return bool
	 */
	private function is_rest_preview_request() {
		if ( function_exists( 'wp_is_serving_rest_request' ) ) {
			return wp_is_serving_rest_request();
		}
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * Render for the current visitor using allowlisted presentation attributes only.
	 *
	 * @param mixed $attributes Block or shortcode attributes.
	 * @return string Escaped form markup.
	 */
	public function render_form( $attributes = array() ) {
		$is_rest = $this->is_rest_preview_request();

		// Widgets and templates render after the early hook, so the form marks its own page.
		if ( is_user_logged_in() && ! $is_rest ) {
			$this->mark_uncacheable();
		}
		wp_enqueue_style( 'zmai-front-end' );
		ob_start();
		// Shortcodes in widgets/templates may run after the theme printed its head.
		if ( ! $is_rest && did_action( 'wp_head' ) && ! wp_style_is( 'zmai-front-end', 'done' ) ) {
			wp_print_styles( array( 'zmai-front-end' ) );
		}
		$opts          = $this->normalize_attributes( $attributes );
		$wrapper_class = 'zmai-front-end' . ( '' !== $opts['alignment'] ? ' zmai-align-' . $opts['alignment'] : '' );
		$home          = wp_parse_url( home_url( '/' ) );
		$origin        = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The strict origin/path allowlist below validates this URL before use.
		$request = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$return  = $is_rest ? home_url( '/' ) : self::safe_return_url( $origin . $request );
		?>
		<div class="<?php echo esc_attr( $wrapper_class ); ?>">
		<?php if ( ! is_user_logged_in() ) : ?>
			<p><a href="<?php echo esc_url( wp_login_url( $return ) ); ?>"><?php echo esc_html( $opts['loginLabel'] ); ?></a></p>
		<?php elseif ( $is_rest ) : ?>
			<?php
			// Inert preview markup for REST block-renderer and rendered post responses: no live nonces or action URLs.
			$user_id      = get_current_user_id();
			$id           = wp_unique_id( 'zmai-avatar-' );
			$preview_size = $opts['previewSize'] > 0 ? $opts['previewSize'] : $this->store->get_size();
			$blocked      = $this->store->is_blocked( $user_id );
			$url          = $blocked ? '' : $this->store->get_url( $user_id, $preview_size, false );
			?>
			<?php if ( $url && $opts['showPreview'] ) : ?>
				<img class="zmai-avatar-preview" src="<?php echo esc_url( $url ); ?>" alt="<?php esc_attr_e( 'Your current avatar', 'author-or-user-image' ); ?>" width="<?php echo absint( $preview_size ); ?>" height="<?php echo absint( $preview_size ); ?>">
			<?php endif; ?>
			<?php if ( $blocked ) : ?>
				<p><?php esc_html_e( 'An administrator has disabled local avatar uploads for your account.', 'author-or-user-image' ); ?></p>
			<?php elseif ( $this->policy->can_upload( $user_id ) ) : ?>
				<div class="zmai-upload-form">
					<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Choose your avatar image', 'author-or-user-image' ); ?></label>
					<input type="file" id="<?php echo esc_attr( $id ); ?>" accept="image/jpeg,image/png,image/webp" disabled>
					<p>
					<?php
						printf(
							/* translators: %s: Maximum upload file size supported by this site. */
							esc_html__( 'Choose a JPEG, PNG or WebP image up to %s and 4096 by 4096 pixels. Animated images are not supported. You can adjust the square crop before uploading.', 'author-or-user-image' ),
							esc_html( size_format( min( wp_max_upload_size(), Image_Processor::MAX_FILE_SIZE ) ) )
						);
					?>
					</p>
					<button type="button" disabled><?php echo esc_html( $opts['uploadLabel'] ); ?></button>
				</div>
			<?php else : ?>
				<p><?php esc_html_e( 'Your role is not allowed to upload a new avatar on this site. You can still remove your avatar.', 'author-or-user-image' ); ?></p>
			<?php endif; ?>
			<?php if ( $url && ! $blocked && current_user_can( 'read' ) ) : ?>
				<div class="zmai-remove-form">
					<button type="button" disabled><?php echo esc_html( $opts['removeLabel'] ); ?></button>
				</div>
			<?php endif; ?>
		<?php else : ?>
			<?php
			$user_id      = get_current_user_id();
			$id           = wp_unique_id( 'zmai-avatar-' );
			$preview_size = $opts['previewSize'] > 0 ? $opts['previewSize'] : $this->store->get_size();
			$blocked      = $this->store->is_blocked( $user_id );
			$url          = $blocked ? '' : $this->store->get_url( $user_id, $preview_size, false );
			$can_upload   = ! $blocked && $this->policy->can_upload( $user_id );
			if ( $can_upload ) {
				wp_enqueue_script( 'zmai-crop-picker' );
				// The settings are added here, not when the script is registered: the upload limit
				// can be costly to work out on a network with a space quota, and most page views
				// show no upload form.
				if ( ! $this->crop_settings_added ) {
					$this->crop_settings_added = true;
					wp_localize_script( 'zmai-crop-picker', 'zmaiCropPicker', self::crop_picker_settings() );
				}
			}
			$action = add_query_arg(
				array(
					'action'       => 'zmai_save_avatar',
					'zmai_context' => 'front',
					'zmai_return'  => $return,
				),
				admin_url( 'admin-post.php' )
			);
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only fixed-code notice; raw text is never rendered.
			$status = isset( $_GET['zmai_status'] ) ? wp_unslash( $_GET['zmai_status'] ) : '';
			?>
			<div class="zmai-status" role="status" aria-live="polite"><p><?php echo esc_html( self::status_message( $status ) ); ?></p></div>
			<?php if ( $url && $opts['showPreview'] ) : ?>
				<img class="zmai-avatar-preview" src="<?php echo esc_url( $url ); ?>" alt="<?php esc_attr_e( 'Your current avatar', 'author-or-user-image' ); ?>" width="<?php echo absint( $preview_size ); ?>" height="<?php echo absint( $preview_size ); ?>">
			<?php endif; ?>
			<?php if ( $blocked ) : ?>
				<p><?php esc_html_e( 'An administrator has disabled local avatar uploads for your account.', 'author-or-user-image' ); ?></p>
			<?php elseif ( $can_upload ) : ?>
				<form class="zmai-upload-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url( $action ); ?>">
					<input type="hidden" name="action" value="zmai_save_avatar">
					<input type="hidden" name="avatar_type" value="user">
					<input type="hidden" name="zmai_context" value="front">
					<input type="hidden" name="zmai_return" value="<?php echo esc_url( $return ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'zmai_save_avatar' ) ); ?>">
					<input type="hidden" name="zmai_crop_x" value="">
					<input type="hidden" name="zmai_crop_y" value="">
					<input type="hidden" name="zmai_crop_zoom" value="">
					<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Choose your avatar image', 'author-or-user-image' ); ?></label>
					<input type="file" id="<?php echo esc_attr( $id ); ?>" name="user_avatar" accept="image/jpeg,image/png,image/webp" aria-describedby="<?php echo esc_attr( $id . '-help' ); ?>" data-zmai-crop-input required>
					<p id="<?php echo esc_attr( $id . '-help' ); ?>">
					<?php
						printf(
							/* translators: %s: Maximum upload file size supported by this site. */
							esc_html__( 'Choose a JPEG, PNG or WebP image up to %s and 4096 by 4096 pixels. Animated images are not supported. You can adjust the square crop before uploading.', 'author-or-user-image' ),
							esc_html( size_format( min( wp_max_upload_size(), Image_Processor::MAX_FILE_SIZE ) ) )
						);
					?>
					</p>
					<div class="zmai-crop-mount" data-zmai-crop-mount hidden></div>
					<button type="submit"><?php echo esc_html( $opts['uploadLabel'] ); ?></button>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'Your role is not allowed to upload a new avatar on this site. You can still remove your avatar.', 'author-or-user-image' ); ?></p>
			<?php endif; ?>
			<?php if ( $url && ! $blocked && current_user_can( 'read' ) ) : ?>
				<form class="zmai-remove-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="zmai_remove_avatar">
					<input type="hidden" name="avatar_type" value="user">
					<input type="hidden" name="zmai_context" value="front">
					<input type="hidden" name="zmai_return" value="<?php echo esc_url( $return ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'zmai_remove_avatar' ) ); ?>">
					<button type="submit"><?php echo esc_html( $opts['removeLabel'] ); ?></button>
				</form>
			<?php endif; ?>
		<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Strictly normalize allowlisted presentation attributes for both block and shortcode callers.
	 *
	 * @param mixed $attributes Untrusted caller attributes.
	 * @return array{showPreview:bool,previewSize:int,alignment:string,uploadLabel:string,removeLabel:string,loginLabel:string}
	 */
	private function normalize_attributes( $attributes ) {
		$attrs = is_array( $attributes ) ? $attributes : array();

		$raw_show     = $this->pick_attribute( $attrs, 'showPreview', 'show_preview', true );
		$show_preview = true;
		if ( is_bool( $raw_show ) ) {
			$show_preview = $raw_show;
		} elseif ( is_int( $raw_show ) ) {
			$show_preview = 0 !== $raw_show;
		} elseif ( is_string( $raw_show ) ) {
			$lower = strtolower( trim( $raw_show ) );
			if ( in_array( $lower, array( 'false', '0', 'no' ), true ) ) {
				$show_preview = false;
			} elseif ( in_array( $lower, array( 'true', '1', 'yes' ), true ) ) {
				$show_preview = true;
			}
		}

		$raw_size     = $this->pick_attribute( $attrs, 'previewSize', 'preview_size', 0 );
		$preview_size = 0;
		if ( ( is_int( $raw_size ) || ( is_string( $raw_size ) && preg_match( '/^[0-9]+$/D', trim( $raw_size ) ) ) ) && (int) $raw_size > 0 ) {
			$preview_size = min( 512, max( 32, (int) $raw_size ) );
		}

		$raw_align = $attrs['alignment'] ?? '';
		$alignment = is_string( $raw_align ) && in_array( $raw_align, array( 'left', 'center', 'right' ), true ) ? $raw_align : '';

		return array(
			'showPreview' => $show_preview,
			'previewSize' => $preview_size,
			'alignment'   => $alignment,
			'uploadLabel' => $this->sanitize_label(
				$this->pick_attribute( $attrs, 'uploadLabel', 'upload_label', '' ),
				80,
				__( 'Upload image', 'author-or-user-image' )
			),
			'removeLabel' => $this->sanitize_label(
				$this->pick_attribute( $attrs, 'removeLabel', 'remove_label', '' ),
				80,
				__( 'Remove image', 'author-or-user-image' )
			),
			'loginLabel'  => $this->sanitize_label(
				$this->pick_attribute( $attrs, 'loginLabel', 'login_label', '' ),
				120,
				__( 'Log in to manage your avatar.', 'author-or-user-image' )
			),
		);
	}

	/**
	 * Read an attribute supporting block camelCase, shortcode snake_case, and lowercased shortcode keys.
	 *
	 * @param array<string,mixed> $attrs   Caller attribute map.
	 * @param string              $camel   CamelCase attribute key.
	 * @param string              $snake   Snake_case attribute key.
	 * @param mixed               $fallback Default value when unset.
	 * @return mixed
	 */
	private function pick_attribute( array $attrs, $camel, $snake, $fallback ) {
		if ( array_key_exists( $camel, $attrs ) ) {
			return $attrs[ $camel ];
		}
		if ( array_key_exists( $snake, $attrs ) ) {
			return $attrs[ $snake ];
		}
		$lower = strtolower( $camel );
		if ( array_key_exists( $lower, $attrs ) ) {
			return $attrs[ $lower ];
		}
		return $fallback;
	}

	/**
	 * Sanitize and bound a plain-text UI label attribute.
	 *
	 * @param mixed  $value    Raw attribute value.
	 * @param int    $max_len  Maximum length.
	 * @param string $fallback Default translated label.
	 * @return string
	 */
	private function sanitize_label( $value, $max_len, $fallback ) {
		if ( ! is_string( $value ) ) {
			return $fallback;
		}
		$clean = trim( sanitize_text_field( $value ) );
		if ( '' === $clean ) {
			return $fallback;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, $max_len ) : substr( $clean, 0, $max_len );
	}
}
