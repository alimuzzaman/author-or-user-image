<?php
/**
 * Copies a user's Gravatar image into the site as a local avatar.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only code in the plugin that contacts an external service. Nothing here runs unless a
 * server operator starts it with `wp zmai gravatar import`.
 */
final class Gravatar_Import {

	const ENDPOINT = 'https://secure.gravatar.com/avatar/';
	const SIZE     = 512;
	const RATINGS  = array( 'g', 'pg', 'r', 'x' );

	/**
	 * Avatar store.
	 *
	 * @var Image_Store
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param Image_Store $store Avatar store.
	 */
	public function __construct( Image_Store $store ) {
		$this->store = $store;
	}

	/**
	 * Whether a user would be asked about at Gravatar. Makes no request.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function is_candidate( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user || '' === $this->email_hash( $user->user_email ) || ! $this->is_site_user( $user_id ) ) {
			return false;
		}
		// An avatar from before 3.0 that has not been upgraded yet counts as an avatar.
		if ( $this->store->is_blocked( $user_id ) || $this->store->has_avatar( $user_id ) ) {
			return false;
		}
		// A stored choice, including "no avatar" after a removal, is the user's decision.
		return ! metadata_exists( 'user', $user_id, Image_Store::user_meta_key( Image_Store::USER_META ) );
	}

	/**
	 * Fetch one user's Gravatar image and store it as their avatar.
	 *
	 * The request is made only for a user who has no avatar, has made no choice and is not
	 * blocked. It is made before the owner lock is taken, so a slow answer from Gravatar never
	 * holds up an upload by that user; the store checks the same three things again under the
	 * lock before it keeps the image.
	 *
	 * @param int    $user_id User ID.
	 * @param string $rating  Highest Gravatar rating to accept (g, pg, r, x).
	 * @return array{status:string,attachment_id:int}|WP_Error Status is imported, none, already_present,
	 *                                                         explicit_choice, blocked, gone or no_email.
	 */
	public function import_user( $user_id, $rating = 'g' ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( $rating, self::RATINGS, true ) ) {
			return new WP_Error( 'zmai_gravatar_invalid', __( 'Choose an existing user and a rating of g, pg, r or x.', 'author-or-user-image' ) );
		}
		if ( ! $this->is_site_user( $user_id ) ) {
			// Nothing is sent to Gravatar about a network user who is not a member of this site.
			return array(
				'status'        => 'gone',
				'attachment_id' => 0,
			);
		}
		$hash = $this->email_hash( $user->user_email );
		if ( '' === $hash ) {
			return array(
				'status'        => 'no_email',
				'attachment_id' => 0,
			);
		}
		$state = '';
		if ( $this->store->is_blocked( $user_id ) ) {
			$state = 'blocked';
		} elseif ( metadata_exists( 'user', $user_id, Image_Store::user_meta_key( Image_Store::USER_META ) ) ) {
			$state = 'explicit_choice';
		} elseif ( $this->store->has_avatar( $user_id ) ) {
			$state = 'already_present';
		}
		if ( '' !== $state ) {
			return array(
				'status'        => $state,
				'attachment_id' => 0,
			);
		}
		$file = $this->download( $hash, $rating );
		if ( is_wp_error( $file ) ) {
			return 'zmai_gravatar_none' !== $file->get_error_code() ? $file : array(
				'status'        => 'none',
				'attachment_id' => 0,
			);
		}
		try {
			return $this->store->import_local_image(
				static function () use ( $file ) {
					return $file;
				},
				(int) $user_id
			);
		} finally {
			if ( is_file( $file['path'] ) ) {
				wp_delete_file( $file['path'] );
			}
		}
	}

	/**
	 * Whether the user belongs to the current site. Always true on a single site.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function is_site_user( $user_id ) {
		return ! is_multisite() || is_user_member_of_blog( (int) $user_id, get_current_blog_id() );
	}

	/**
	 * The address hash Gravatar expects, or an empty string without a usable address.
	 *
	 * @param mixed $email Email address.
	 * @return string
	 */
	private function email_hash( $email ) {
		$email = is_string( $email ) ? strtolower( trim( $email ) ) : '';
		return '' !== $email && is_email( $email ) ? hash( 'sha256', $email ) : '';
	}

	/**
	 * Whether a URL is an HTTPS address at gravatar.com.
	 *
	 * @param mixed $url URL.
	 * @return bool
	 */
	private static function is_gravatar_url( $url ) {
		$parts = is_string( $url ) ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		return 'gravatar.com' === $host || '.gravatar.com' === substr( $host, -13 );
	}

	/**
	 * Request the image and stage it inside uploads for the store to copy.
	 *
	 * Gravatar receives the address hash, the size, the rating and this server's IP address.
	 * The site address is left out of the User-Agent header.
	 *
	 * @param string $hash   SHA-256 hash of the email address.
	 * @param string $rating Highest rating to accept.
	 * @return array{path:string,name:string}|WP_Error
	 */
	private function download( $hash, $rating ) {
		$url         = add_query_arg(
			array(
				's' => self::SIZE,
				'd' => '404',
				'r' => $rating,
			),
			self::ENDPOINT . $hash
		);
		$unreachable = new WP_Error( 'zmai_gravatar_unreachable', __( 'Gravatar could not be reached.', 'author-or-user-image' ) );
		// Redirects are followed here, not by WordPress, so the request never leaves gravatar.com.
		for ( $hop = 0; ; $hop++ ) {
			if ( ! self::is_gravatar_url( $url ) ) {
				return $unreachable;
			}
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 10,
					'redirection'         => 0,
					'limit_response_size' => Image_Processor::MAX_FILE_SIZE + 1,
					'user-agent'          => 'WordPress/' . get_bloginfo( 'version' ),
					'headers'             => array( 'Accept' => 'image/jpeg, image/png, image/webp' ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return $unreachable;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 300 || $code > 399 ) {
				break;
			}
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( $hop >= 2 || ! is_string( $location ) || '' === $location ) {
				return $unreachable;
			}
			$url = \WP_Http::make_absolute_url( $location, $url );
		}
		if ( 404 === $code ) {
			return new WP_Error( 'zmai_gravatar_none', __( 'This address has no Gravatar image.', 'author-or-user-image' ) );
		}
		if ( 429 === $code ) {
			return new WP_Error( 'zmai_gravatar_rate_limited', __( 'Gravatar is limiting requests from this server. Try again later.', 'author-or-user-image' ) );
		}
		if ( 200 !== $code ) {
			return new WP_Error( 'zmai_gravatar_unreachable', __( 'Gravatar could not be reached.', 'author-or-user-image' ) );
		}
		$types     = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		);
		$type      = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );
		$body      = wp_remote_retrieve_body( $response );
		$too_large = ! is_string( $body ) || strlen( $body ) > Image_Processor::MAX_FILE_SIZE;
		if ( ! isset( $types[ $type ] ) || $too_large || '' === $body ) {
			return new WP_Error( 'zmai_gravatar_unsupported', __( 'Gravatar returned an image this plugin cannot store.', 'author-or-user-image' ) );
		}
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || ! wp_mkdir_p( $uploads['path'] ) ) {
			return $this->store->storage_error();
		}
		// The file sits in the uploads folder for a moment, so its name must not be guessable.
		$name = 'zmai-gravatar-' . strtolower( wp_generate_password( 32, false ) ) . '.' . $types[ $type ];
		$path = trailingslashit( $uploads['path'] ) . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A short-lived local staging file; the store validates and copies it, then it is deleted.
		if ( file_put_contents( $path, $body ) !== strlen( $body ) ) {
			wp_delete_file( $path );
			return $this->store->storage_error();
		}
		return array(
			'path' => $path,
			'name' => $name,
		);
	}
}
