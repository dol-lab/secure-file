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

		$owner = self::extract_owner( $_COOKIE );
		if ( ! $owner ) {
			$owner = self::get_anon_user();
		}
		$username = strtok( $owner, '|' ); // For the log: the session token stays out of it.

		$cookie_key = self::find_cookie_key( $this->upload_subdir_arr, $_COOKIE );

		$readable_dir = implode( '/', $this->upload_subdir_arr );
		if ( $cookie_key ) {
			// A name like `pv_x[a]` makes PHP read an array.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked for its format and signature.
			$value = is_string( $_COOKIE[ $cookie_key ] ) ? $_COOKIE[ $cookie_key ] : '';
			if ( self::is_valid( $value, $owner, $cookie_key, $this->file_salt(), time() ) ) {
				$this->logger->log( "Valid cookie [$cookie_key] found for user $username and dir: $readable_dir" );
				return true;
			} else {
				$this->remove_client_cookie( $cookie_key );
				$this->logger->log( "Your cookie [$cookie_key] was expired, malformed or signed for someone else. We destroyed it." );
			}
		}
		$this->logger->log( "No valid cookie found for user '$username' and dir '$readable_dir'" );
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
			// The token read from the login cookie, as extract_owner() will read it on the fast path.
			$owner = $username . '|' . wp_get_session_token();
		} else {
			$username = self::get_anon_user();
			$owner    = $username;
		}

		$key_name = self::cookie_key( $dir );
		if ( ! $key_name ) {
			$this->logger->log( 'No cookie: the folder name cannot be written unambiguously into one: ' . implode( '/', $dir ) );
			return;
		}
		$expire = time() + $valid_minutes * 60;
		$value  = $expire . '.' . self::mac( $owner, $key_name, $expire, $this->file_salt() );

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
	 * Whether a cookie value is valid: `<expiry>.<mac>`, not expired, signed for this user and cookie name.
	 *
	 * @param string $value    The cookie value.
	 * @param string $owner    Who presents it: extract_owner(), or the anonymous user.
	 * @param string $key_name The cookie name.
	 * @param string $salt     The signing key.
	 * @param int    $now      The current timestamp.
	 * @return bool
	 */
	public static function is_valid( $value, $owner, $key_name, $salt, $now ) {
		$parts = explode( '.', $value, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || (int) $parts[0] < $now ) {
			return false;
		}
		// The mac covers owner, folder and expiry: changing any of them breaks it.
		return hash_equals( self::mac( $owner, $key_name, $parts[0], $salt ), $parts[1] );
	}

	/**
	 * The signature of a cookie: HMAC-SHA256 over owner, cookie name and expiry.
	 *
	 * Nothing in the cookie is secret, so it is signed, not encrypted. Cut to 128 bits and
	 * base64url-encoded (22 characters), because every request to the host carries it.
	 *
	 * @param string     $owner    `<username>|<session token>`, or the anonymous user.
	 * @param string     $key_name The cookie name, which names the folder.
	 * @param int|string $expire   The expiry timestamp.
	 * @param string     $salt     The signing key (FILE_SALT).
	 * @return string
	 */
	public static function mac( $owner, $key_name, $expire, $salt ) {
		$raw = hash_hmac( 'sha256', $owner . '|' . $key_name . '|' . $expire, $salt, true );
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
	 * Only folders whose segments are letters, digits and `-` get one. `_` joins the
	 * segments, and PHP reads `.`, space and `[` in a cookie name as `_` or an array:
	 * allowing them would let a cookie for `a/b` unlock `a_b` or `a.b`.
	 *
	 * @param array $upload_subdir_arr The path segments.
	 * @return string|false The name, or false if the folder cannot have a cookie.
	 */
	public static function cookie_key( array $upload_subdir_arr ) {
		foreach ( $upload_subdir_arr as $segment ) {
			if ( ! preg_match( '/^[A-Za-z0-9-]+$/', (string) $segment ) ) {
				return false;
			}
		}
		return $upload_subdir_arr ? self::$prefix . implode( '_', $upload_subdir_arr ) : false;
	}

	/**
	 * The most specific cookie name the client sent for the folder or one of its parents.
	 *
	 * @param array $upload_subdir_arr The folder's segments, like array( 'sites', '123', '2018' ).
	 * @param array $cookies           The request's cookies.
	 * @return string|false The cookie name, or false.
	 */
	public static function find_cookie_key( array $upload_subdir_arr, array $cookies ) {
		for ( $segments = $upload_subdir_arr; $segments; array_pop( $segments ) ) {
			$key = self::cookie_key( $segments );
			if ( $key && isset( $cookies[ $key ] ) ) {
				return $key;
			}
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
	 * Who the wordpress_logged_in_* cookie is for: `<username>|<session token>`, unverified, as checking
	 * it needs the database. The token binds a folder cookie to the login it was minted for, so a
	 * stolen one is useless next to a hand-made login cookie that only names its user.
	 *
	 * @param array $cookies The request's cookies.
	 * @return string|false The owner, or false.
	 */
	public static function extract_owner( array $cookies ) {
		foreach ( $cookies as $key => $value ) {
			if ( 'wordpress_logged_in_' === substr( $key, 0, 20 ) && is_string( $value ) ) {
				$cookie_elements = explode( '|', $value );
				if ( count( $cookie_elements ) !== 4 ) {
					return false;
				}
				return $cookie_elements[0] . '|' . $cookie_elements[2]; // username|expiration|token|hmac.
			}
		}

		return false;
	}
}
