<?php
/**
 * Cookie handling for secure-file plugin.
 *
 * @package sfile
 *
 * @todo: somebody could have overlapping cookies and would always be blocked [ .kisd.de vs spaces.kisd.de ]? check all relevant cookies?
 */

if ( ! defined( 'FILE_SALT' ) ) {
	define( 'FILE_SALT', '' );
}

// Logger Class.
require_once __DIR__ . '/class-sfile-logger.php';

/**
 * This Class is created to work without WordPress (it can init wp though).
 * Reads, validates, and deletes Cookies.
 * Requires SFile_Logger class to work.
 *
 * Which side of the WordPress boundary a method runs on is decided by the caller
 * (SFile_Manager::maybe_serve_file), not by anything visible here:
 * - has_valid_cookie() and everything it reaches (incl. remove_client_cookie) run on the
 *   fast path, BEFORE wp-settings.php. No core functions exist there — not is_ssl(),
 *   esc_*(), __(), or any hook. Use plain PHP.
 * - make_cookie() runs only after this class requires wp-settings.php, so core is fair game.
 */
class SFile_Cookie {

	/**
	 * The prefix for the cookie (client side)
	 *
	 * @var string
	 */
	private static $prefix = 'pv_';

	/**
	 * Path to the requested file starting from uploads (exclusive) like
	 * array('sites', '999', '2018', ... )
	 *
	 * @var array
	 */
	private $upload_subdir_arr;

	/**
	 * Instance of the Logger Class
	 *
	 * @var SFile_Logger
	 */
	public $logger;

	/**
	 * Setup the SFile_Cookie Class.
	 *
	 * @param array $upload_subdir_arr Path segments from uploads dir.
	 */
	public function __construct( array $upload_subdir_arr = array() ) {
		$this->upload_subdir_arr = $upload_subdir_arr;
		$this->logger            = new SFile_Logger( $this );
	}

	/**
	 * Check if the client has a valid cookie.
	 *
	 * @return bool
	 */
	public function has_valid_cookie() {

		$cookie_username = $this->extract_username();

		if ( ! $cookie_username ) {
			$cookie_username = $this->get_anon_user();
		}

		$cookie_key = $this->get_client_cookie( $this->upload_subdir_arr );

		$readable_dir = implode( '/', $this->upload_subdir_arr );
		if ( $cookie_key ) {
			if ( $this->is_cookie_valid( $cookie_key, $cookie_username ) ) {
				$this->logger->log( "Vaid cookie [$cookie_key] found for user $cookie_username and dir: $readable_dir" );
				return true;
			} else {
				$this->remove_client_cookie( $cookie_key );
				$this->logger->log( "Your cookie [$cookie_key] was not valid. We destroyed it." );
			}
		}
		$this->logger->log( "No vaid cookie found for user '$cookie_username' and dir '$readable_dir'" );
		return false;
	}

	/**
	 * Create a Cookie for the user if she has access rights.
	 * You can access all WP-Functions after requiring wp-settings.php.
	 *
	 * @param array $dir the directory array.
	 * @param int   $valid_minutes The amount of minutes the cookie is valid.
	 * @return void
	 */
	public function make_cookie( $dir, $valid_minutes ) {

		require_once ABSPATH . 'wp-settings.php';

		if ( is_user_logged_in() ) {
			$username = wp_get_current_user()->data->user_login;
		} else {
			$username = $this->get_anon_user();
		}

		$key_name = $this->make_cookie_key( $dir );
		$expire   = time() + $valid_minutes * 60;
		$value    = $expire . '.' . $this->mac( $username, $key_name, $expire );

		$domain   = '';
		$secure   = self::is_secure_request();
		$samesite = 'Strict';
		$path     = '/';

		setcookie(
			$key_name,
			$value,
			array(
				'expires'  => $expire,
				'path'     => $path,
				'domain'   => $domain,
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => $samesite,
			)
		);
		$this->logger->log( "User $username receives a key for $valid_minutes mins for dir: " . implode( '/', $dir ) );
	}

	/**
	 * Validates an existing cookie: `<expiry>.<mac>`, see mac().
	 *
	 * @param string $key_name The key of the cookie.
	 * @param string $pretended_username The username of the login cookie, or the anonymous one.
	 * @return boolean
	 */
	private function is_cookie_valid( $key_name, $pretended_username ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked for its format and signature below.
		$parts = explode( '.', isset( $_COOKIE[ $key_name ] ) ? (string) $_COOKIE[ $key_name ] : '', 2 );

		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			$this->logger->log( "Your cookie [$key_name] is not in the expected format." );
			return false;
		}
		list( $expire, $mac ) = $parts;

		if ( (int) $expire < time() ) {
			$this->logger->log( 'Your cookie looks old. Old cookies are no good cookies. Nobody likes them.' );
			return false;
		}

		// The mac covers user, folder and expiry: changing any of them, or the cookie's owner, breaks it.
		if ( ! hash_equals( $this->mac( $pretended_username, $key_name, $expire ), $mac ) ) {
			$this->logger->log( "The signature of your cookie [$key_name] does not match." );
			return false;
		}

		return true;
	}

	/**
	 * The signature of a cookie: HMAC-SHA256 over user, cookie name and expiry, keyed by FILE_SALT.
	 *
	 * Nothing in the cookie is secret, so it is signed, not encrypted. Cut to 128 bits and
	 * base64url-encoded (22 characters), because every request to the host carries it.
	 *
	 * @param string     $username The username, or the anonymous one.
	 * @param string     $key_name The cookie name, which names the folder.
	 * @param int|string $expire   The expiry timestamp.
	 * @return string
	 */
	private function mac( $username, $key_name, $expire ) {
		$raw = hash_hmac( 'sha256', $username . '|' . $key_name . '|' . $expire, $this->file_salt(), true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- cookie transport encoding.
		return rtrim( strtr( base64_encode( substr( $raw, 0, 16 ) ), '+/', '-_' ), '=' );
	}

	/**
	 * Return a non-empty FILE_SALT, or fail loudly.
	 *
	 * FILE_SALT is the only secret keying the cookie signature. hash_hmac() accepts
	 * an empty key, so without this check a missing salt (e.g. not in .env) would let
	 * anyone sign a cookie. Validate it in one place, with an actionable message.
	 *
	 * @return string The validated salt.
	 */
	private function file_salt() {
		if ( ! defined( 'FILE_SALT' ) || '' === (string) FILE_SALT ) {
			$msg = 'FILE_SALT is undefined or empty — define a non-empty FILE_SALT (e.g. in your .env). '
				. 'Secure-file cannot serve files without it.';
			$this->logger->error( $msg );
			// Static internal message, no user input — runs on the no-WP fast path where esc_* may be absent.
			die( $msg ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return FILE_SALT;
	}

	/**
	 * The cookie name for a folder: `pv_` and its segments, like pv_sites_123.
	 *
	 * @param array $upload_subdir_arr The path segments.
	 * @return string
	 */
	private function make_cookie_key( $upload_subdir_arr ) {
		return self::$prefix . implode( '_', $upload_subdir_arr );
	}

	/**
	 * Get the most specific cookie key which matches the directory the user is trying to access.
	 * Searches from most specific to least specific, returning on first match.
	 *
	 * @param array $upload_subdir_arr the directory array [blogid, year, month, ...].
	 * @return string|false the key, which is saved in the client cookie or false.
	 */
	private function get_client_cookie( $upload_subdir_arr ) {
		$segments      = $upload_subdir_arr;
		$segment_count = count( $segments );
		while ( $segment_count ) {
			$key = $this->make_cookie_key( $segments );
			if ( isset( $_COOKIE[ $key ] ) ) {
				return $key;
			}
			array_pop( $segments );
			--$segment_count;
		}
		return false;
	}

	/**
	 * Remove all cookies that were created by this class.
	 *
	 * @return void
	 */
	public function remove_all_file_cookies() {
		$removed = array();
		foreach ( $_COOKIE as $key => $cookie_value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( strpos( $key, self::$prefix ) === 0 ) {
				$removed[] = $key;
				$this->remove_client_cookie( $key );
			}
		}
		if ( empty( $removed ) ) {
			$this->logger->log( 'Tried to remove all Cookies, but there were none.' );
		} else {
			$removed = implode( ', ', $removed );
			$this->logger->log( "User logged out. Removed all Cookies ($removed)" );
		}
	}

	/**
	 * Remove a cookie
	 *
	 * @param string $key The key name of the cookie you want to remove.
	 * @return void
	 */
	private function remove_client_cookie( $key ) {
		if ( isset( $_COOKIE[ $key ] ) ) {
			unset( $_COOKIE[ $key ] );
			setcookie(
				$key,
				'',
				array(
					'expires'  => time() - 3600,
					'path'     => '/',
					'secure'   => self::is_secure_request(),
					'httponly' => true,
					'samesite' => 'Strict',
				)
			);
		}
	}

	/**
	 * Whether the current request is over HTTPS.
	 *
	 * A copy of WordPress' is_ssl(), which does not exist on the fast path (see class
	 * docblock). Deliberately does not delegate to is_ssl() when core happens to be
	 * loaded: cookies are set on one path and cleared on the other, so both must agree
	 * on "secure" even if this copy and core ever drift apart.
	 *
	 * @return bool
	 */
	private static function is_secure_request() {
		if ( isset( $_SERVER['HTTPS'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against literals.
			$https = strtolower( $_SERVER['HTTPS'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return 'on' === $https || '1' === (string) $https;
		}
		if ( isset( $_SERVER['SERVER_PORT'] ) ) {
			return '443' === (string) $_SERVER['SERVER_PORT']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a literal.
		}
		return false;
	}

	/**
	 * If nobody is logged in, the user still gets a username.
	 *
	 * @return string
	 */
	public static function get_anon_user() {
		return 'anon';
	}

	/**
	 * Extract the username of the wp_logged in cookie
	 *
	 * @return string|false username or false
	 */
	public static function extract_username() {
		foreach ( $_COOKIE as $key => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( 'wordpress_logged_in_' === substr( $key, 0, 20 ) ) {
				$cookie_elements = explode( '|', $value );
				if ( count( $cookie_elements ) !== 4 ) {
					return false;
				}
				return $cookie_elements[0];
			}
		}

		return false;
	}
}
