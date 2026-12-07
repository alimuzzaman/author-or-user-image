<?php
/**
 * Local-only avatar fallback policy and SVG initials generator.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

use WP_Comment;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Prevents external Gravatar requests when local-only mode is enabled.
 */
final class Local_Fallback {
	/**
	 * Site-local non-autoloaded option name.
	 */
	const OPTION = 'zmai_local_only_mode';

	/**
	 * Allowed persisted modes.
	 */
	const MODES = array( 'off', 'default', 'initials' );

	/**
	 * Curated 12-color palette with >= 5.0:1 WCAG AA contrast against #ffffff text.
	 */
	const PALETTE = array(
		'#1d4ed8',
		'#0f766e',
		'#047857',
		'#b45309',
		'#c2410c',
		'#b91c1c',
		'#be185d',
		'#7e22ce',
		'#4338ca',
		'#0369a1',
		'#4d7c0f',
		'#334155',
	);

	/**
	 * Shared image storage service for authoritative option writes.
	 *
	 * @var Image_Store
	 */
	private $store;

	/**
	 * Construct local fallback service.
	 *
	 * @param Image_Store|null $store Optional image store.
	 */
	public function __construct( ?Image_Store $store = null ) {
		$this->store = null !== $store ? $store : new Image_Store();
	}

	/**
	 * Return the active local-only mode for the current site.
	 *
	 * @return string One of 'off', 'default', or 'initials'.
	 */
	public function get_mode() {
		$value = get_option( self::OPTION, 'off' );
		return is_string( $value ) && in_array( $value, self::MODES, true ) ? $value : 'off';
	}

	/**
	 * Whether Gravatar requests are blocked on the current site.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return 'off' !== $this->get_mode();
	}

	/**
	 * Strictly validate and persist the local-only mode as a non-autoloaded site option.
	 *
	 * @param mixed $mode Candidate mode string.
	 * @return true|WP_Error
	 */
	public function save_mode( $mode ) {
		if ( ! is_string( $mode ) || ! in_array( $mode, self::MODES, true ) ) {
			return new WP_Error( 'zmai_invalid_setting', __( 'Choose a valid local-only avatar mode.', 'author-or-user-image' ) );
		}
		global $wpdb;
		$written = $this->store->write_value( 0, '', self::OPTION, $mode );
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( array( self::OPTION => false ) );
		}
		$autoload = $this->store->database_values( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) );
		if ( function_exists( 'wp_autoload_values_to_autoload' ) ) {
			return 1 === count( $autoload ) && ! in_array( $autoload[0], wp_autoload_values_to_autoload(), true ) ? true : $this->store->storage_error();
		}
		return 1 === count( $autoload ) ? true : $this->store->storage_error();
	}

	/**
	 * Return the static bundled neutral silhouette SVG URL.
	 *
	 * @return string
	 */
	public function get_silhouette_url() {
		return add_query_arg( 'ver', ZMAI_VERSION, ZMAI_URL . 'assets/img/default-avatar.svg' );
	}

	/**
	 * Resolve a local-only fallback URL for an avatar request without ever contacting Gravatar.
	 *
	 * @param mixed         $id_or_email Avatar identifier.
	 * @param WP_User|false $user        Resolved user object when available.
	 * @param array         $args        Core avatar arguments.
	 * @return string
	 */
	public function get_fallback_url( $id_or_email, $user, array $args ) {
		if ( isset( $args['default'] ) && 'blank' === $args['default'] ) {
			return includes_url( 'images/blank.gif' );
		}

		if ( 'initials' === $this->get_mode() ) {
			$initials_url = $this->get_initials_url( $id_or_email, $user );
			if ( '' !== $initials_url ) {
				return $initials_url;
			}
		}

		return $this->get_silhouette_url();
	}

	/**
	 * Build a stateless local SVG initials avatar URL from public display names only.
	 *
	 * Private data such as email addresses and login names is never inspected or emitted.
	 * Returns empty string when no public display/comment author name is available.
	 *
	 * @param mixed         $id_or_email Avatar identifier.
	 * @param WP_User|false $user        Resolved user object when available.
	 * @return string
	 */
	public function get_initials_url( $id_or_email, $user = false ) {
		$name = $this->extract_public_name( $id_or_email, $user );
		if ( '' === $name ) {
			return '';
		}
		$initials = $this->extract_initials( $name );
		if ( '' === $initials ) {
			return '';
		}
		$color_index = $this->color_index_for_seed( $name );
		return add_query_arg(
			array(
				'i' => $initials,
				'c' => (string) $color_index,
				'v' => ZMAI_VERSION,
			),
			rest_url( REST_API::REST_NAMESPACE . '/initials' )
		);
	}

	/**
	 * Validate a canonical initials token received by the SVG endpoint.
	 *
	 * @param mixed $raw Candidate initials string.
	 * @return bool
	 */
	public static function is_valid_initials( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > 8 ) {
			return false;
		}
		if ( wp_check_invalid_utf8( $raw ) !== $raw ) {
			return false;
		}
		$matched = @preg_match( '/^[\p{Lu}\p{Lo}\p{Nd}]{1,2}$/uD', $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Fallback handles environments lacking PCRE UTF-8 properties.
		if ( 1 === $matched ) {
			return true;
		}
		if ( false === $matched ) {
			return 1 === preg_match( '/^[A-Z0-9]{1,2}$/D', $raw );
		}
		return false;
	}

	/**
	 * Validate a canonical palette index (0..11, no leading zeros).
	 *
	 * @param mixed $raw Candidate color index.
	 * @return bool
	 */
	public static function is_valid_color_index( $raw ) {
		if ( is_int( $raw ) ) {
			return $raw >= 0 && $raw < count( self::PALETTE );
		}
		if ( is_string( $raw ) && 1 === preg_match( '/^(?:[0-9]|1[01])$/D', $raw ) ) {
			$idx = (int) $raw;
			return $idx >= 0 && $idx < count( self::PALETTE );
		}
		return false;
	}

	/**
	 * Render a safe, presentation-attribute-only SVG for validated initials and color index.
	 *
	 * Contains zero style attributes or <style> elements so strict CSP (default-src 'none'; sandbox)
	 * renders it cleanly.
	 *
	 * @param string $initials    Validated 1-2 character initials string.
	 * @param int    $color_index Validated palette index (0..11).
	 * @return string
	 */
	public static function render_initials_svg( $initials, $color_index ) {
		$hex  = self::PALETTE[ $color_index ] ?? self::PALETTE[0];
		$text = htmlspecialchars( $initials, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128" role="img" aria-hidden="true">'
			. '<rect width="128" height="128" fill="' . $hex . '"/>'
			. '<text x="64" y="64" dy="0.35em" text-anchor="middle" fill="#ffffff" font-family="-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif" font-size="52" font-weight="600">'
			. $text
			. '</text></svg>';
	}

	/**
	 * Check whether a URL points to a Gravatar host.
	 *
	 * @param mixed $url Candidate URL.
	 * @return bool
	 */
	public static function is_gravatar_url( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		$host = strtolower( $host );
		return 'gravatar.com' === $host || '.gravatar.com' === substr( $host, -13 );
	}

	/**
	 * Extract only public display or comment author names, never private emails or logins.
	 *
	 * @param mixed         $id_or_email Avatar identifier.
	 * @param WP_User|false $user        Resolved user object when available.
	 * @return string
	 */
	private function extract_public_name( $id_or_email, $user ) {
		if ( $user instanceof WP_User ) {
			$display = trim( (string) $user->display_name );
			if ( '' !== $display && ! is_email( $display ) ) {
				return $display;
			}
			$full = trim( (string) $user->first_name . ' ' . (string) $user->last_name );
			if ( '' !== $full && ! is_email( $full ) ) {
				return $full;
			}
			return '';
		}

		if ( $id_or_email instanceof WP_Comment ) {
			$author = trim( (string) $id_or_email->comment_author );
			return '' !== $author && ! is_email( $author ) ? $author : '';
		}

		if ( is_object( $id_or_email ) && ! empty( $id_or_email->comment_author ) && is_string( $id_or_email->comment_author ) ) {
			$author = trim( $id_or_email->comment_author );
			return '' !== $author && ! is_email( $author ) ? $author : '';
		}

		return '';
	}

	/**
	 * Extract 1 to 2 uppercase letters or digits from a public display name.
	 *
	 * Guards mb_* functions for hosts that omit or disable mbstring.
	 *
	 * @param string $name Public display name.
	 * @return string
	 */
	private function extract_initials( $name ) {
		$name = wp_check_invalid_utf8( trim( $name ) );
		if ( '' === $name ) {
			return '';
		}

		$parts = @preg_split( '/[\s\-_.]+/u', $name, -1, PREG_SPLIT_NO_EMPTY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Falls back cleanly if PCRE UTF-8 fails.
		if ( ! is_array( $parts ) ) {
			$parts = preg_split( '/[\s\-_.]+/', $name, -1, PREG_SPLIT_NO_EMPTY );
		}
		if ( ! is_array( $parts ) || ! $parts ) {
			return '';
		}

		$tokens = array();
		foreach ( $parts as $part ) {
			$clean = @preg_replace( '/[^\p{L}\p{N}]+/u', '', $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Falls back cleanly if PCRE UTF-8 fails.
			if ( ! is_string( $clean ) ) {
				$clean = (string) preg_replace( '/[^A-Za-z0-9]+/', '', $part );
			}
			if ( '' !== $clean ) {
				$tokens[] = $clean;
			}
		}

		if ( ! $tokens ) {
			return '';
		}

		$first = $this->first_char( $tokens[0] );
		$last  = count( $tokens ) > 1 ? $this->first_char( $tokens[ count( $tokens ) - 1 ] ) : '';
		$raw   = $this->to_upper( $first . $last );

		return self::is_valid_initials( $raw ) ? $raw : '';
	}

	/**
	 * Return the first character of a non-empty string safely without requiring mbstring.
	 *
	 * @param string $value Non-empty UTF-8 string.
	 * @return string
	 */
	private function first_char( $value ) {
		if ( function_exists( 'mb_substr' ) ) {
			return (string) mb_substr( $value, 0, 1, 'UTF-8' );
		}
		if ( 1 === @preg_match( '/^./u', $value, $matches ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- ASCII fallback below.
			return $matches[0];
		}
		return substr( $value, 0, 1 );
	}

	/**
	 * Uppercase a short UTF-8 string safely without requiring mbstring.
	 *
	 * @param string $value Input string.
	 * @return string
	 */
	private function to_upper( $value ) {
		if ( function_exists( 'mb_strtoupper' ) ) {
			return (string) mb_strtoupper( $value, 'UTF-8' );
		}
		return strtoupper( $value );
	}

	/**
	 * Deterministically map a public seed string to a palette index (0..11).
	 *
	 * @param string $seed Public seed string.
	 * @return int
	 */
	private function color_index_for_seed( $seed ) {
		$normalized = function_exists( 'mb_strtolower' ) ? (string) mb_strtolower( $seed, 'UTF-8' ) : strtolower( $seed );
		return (int) ( hexdec( substr( md5( $normalized ), 0, 8 ) ) % count( self::PALETTE ) );
	}
}
