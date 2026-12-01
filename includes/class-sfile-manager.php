<?php
/**
 * SFile_Manager class
 *
 * @package sfile
 */

/**
 * This class is created to work without WordPress.
 * Requires SFile_Cookie and SFile_Log class.
 *
 * Manages secure files.
 */
class SFile_Manager {

	/**
	 * Contains the subfolder names of the uploads dir e.c. array('sites', '123').
	 *
	 * @var array
	 */
	private $upload_subdir_arr;

	/**
	 * Stores the absolute path to the the file
	 *
	 * @var string
	 */
	private $abs_path;

	/**
	 * Stores the name of the requested file (e.c. test.jpg)
	 *
	 * @var string
	 */
	private $filename;

	/**
	 * The WordPress Upload directory.
	 * Absolute Server Path.
	 * WP_CONTENT_DIR/uploads.
	 *
	 * @var string
	 */
	private static $upload_dir;

	/**
	 * An instance of the FileCookie class.
	 *
	 * @var SFile_Cookie
	 */
	private $f_cookie;

	/**
	 * An instance of the SFile_Logger Class
	 *
	 * @var SFile_Logger
	 */
	private $logger;

	/**
	 * Set true if WordPress is loaded.
	 *
	 * @var boolean
	 */
	private $wp_initialized = false;

	/**
	 * Setup the SFileManger Class.
	 * WP_CONTENT_DIR in default-constants.php: define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' ).
	 * ABSPATH in wp_config.php (default): define('ABSPATH', dirname(__FILE__) . '/').
	 * UPLOADS in wp_config (maybe), relative to ABSPATH: define( 'UPLOADS', 'wp-content/media' ).
	 *
	 * @param mixed $path The requested path, relative to the uploads directory (the raw `sfile` query value).
	 */
	public function __construct( $path ) {

		require_once __DIR__ . '/class-sfile-logger.php';

		$this->logger = new SFile_Logger( $this );

		/**
		 * Having UPLOADS defined does not really make sense with this. Plugin Security revolves around subfolders.
		 * Defining UPLOADS puts everything in a single folder...
		 */
		if ( defined( 'UPLOADS' ) ) {
			self::$upload_dir = rtrim( ABSPATH, '/' ) . '/' . UPLOADS;
		} else {
			// same as the default set in default-constants.php.
			self::$upload_dir = WP_CONTENT_DIR . '/uploads';
		}

		// Not a string for odd queries like `sfile[]=`: those resolve to the uploads dir and are refused.
		$relative_path = is_string( $path ) ? $path : '';

		// Known before the path is vetted, because go_away() needs it to pick its answer.
		$this->filename = basename( $relative_path );

		try {
			list( $this->abs_path, $this->upload_subdir_arr ) = self::resolve_path( self::$upload_dir, $relative_path );
		} catch ( UnexpectedValueException $e ) {
			$this->go_away( $e->getMessage(), $e->getCode() );
		}

		$this->f_cookie = new SFile_Cookie( $this->upload_subdir_arr );
	}

	/**
	 * Resolves a requested path to a file inside the uploads directory.
	 *
	 * realpath() removes '..' and symlinks, so the folders the cookie is checked for are
	 * the folders the file is served from.
	 *
	 * @param string $upload_dir    The uploads directory.
	 * @param string $relative_path The requested path, relative to it.
	 * @return array The absolute path and its folder's segments below the uploads dir, like array( 'sites', '123' ).
	 * @throws UnexpectedValueException When refused, with the HTTP status as code.
	 */
	public static function resolve_path( $upload_dir, $relative_path ) {
		$uploads_dir = realpath( $upload_dir );
		if ( false === $uploads_dir ) {
			throw new UnexpectedValueException( 'The uploads directory does not exist.', 500 );
		}
		// The separator keeps a sibling like /uploads_malicious/ from passing as part of /uploads/.
		$uploads_dir .= DIRECTORY_SEPARATOR;

		// realpath() throws on a NUL byte and fails for a path that is not there: both are a 404, not a refusal.
		$relative_path = ltrim( $relative_path, '/' );
		$abs_path      = str_contains( $relative_path, "\0" ) ? false : realpath( $uploads_dir . $relative_path );
		if ( false === $abs_path ) {
			throw new UnexpectedValueException( '404 - File not found.', 404 );
		}
		if ( ! str_starts_with( $abs_path, $uploads_dir ) ) {
			throw new UnexpectedValueException( 'Path traversal detected.', 403 );
		}
		if ( ! is_file( $abs_path ) ) {
			throw new UnexpectedValueException( '404 - File not found.', 404 );
		}

		$segments = explode( DIRECTORY_SEPARATOR, substr( $abs_path, strlen( $uploads_dir ) ) );
		array_pop( $segments ); // The file itself.
		if ( ! $segments ) {
			throw new UnexpectedValueException( 'Files directly in the uploads directory are not served: access is granted per folder.', 403 );
		}
		return array( $abs_path, $segments );
	}

	/**
	 * Serve a file (or a stream) to a user if she has the access rights.
	 *
	 * @return void
	 */
	public function maybe_serve_file() {

		$this->logger->log( "Check if user can access $this->filename" );

		// A valid cookie unlocks the folder without loading WordPress.
		if ( ! $this->f_cookie->has_valid_cookie() ) {
			$this->ask_wordpress();
		}

		$server = new ServeFile( $this->abs_path );
		$server->serve( $this->x_accel_path() );
		die();
	}

	/**
	 * The file's path below the document root, for nginx to send it; '' to send it from PHP.
	 *
	 * Only a server whose rewrite says it has the location that sends files (`sfile_x_accel=1`,
	 * readme, "nginx sends the file") gets one, so Apache, or nginx without it, keeps PHP.
	 *
	 * @return string
	 */
	private function x_accel_path() {
		if ( '1' !== filter_input( INPUT_GET, 'sfile_x_accel' ) ) {
			return '';
		}
		$relative_path = implode( '/', $this->upload_subdir_arr ) . '/' . basename( $this->abs_path );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- set by the server; only resolved and compared.
		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? (string) $_SERVER['DOCUMENT_ROOT'] : '';
		return self::path_below_root( $document_root, self::$upload_dir, $relative_path );
	}

	/**
	 * A file's path below the document root, '' if the uploads directory is not below it.
	 *
	 * The uploads directory is compared as configured, not resolved: where it is a symlink out of
	 * the document root (Trellis: to shared/uploads), nginx follows that link just as PHP does.
	 *
	 * @param string $document_root The document root.
	 * @param string $upload_dir    The uploads directory.
	 * @param string $relative_path The file's path below the uploads directory.
	 * @return string Like /app/uploads/sites/1/a.jpg.
	 */
	public static function path_below_root( $document_root, $upload_dir, $relative_path ) {
		// Resolved, as the uploads directory is built from paths PHP has resolved (__DIR__).
		$root = '' === $document_root ? false : realpath( $document_root );
		if ( false === $root ) {
			return '';
		}
		$root = rtrim( $root, '/' );
		return str_starts_with( $upload_dir, $root . '/' ) ? substr( $upload_dir, strlen( $root ) ) . '/' . $relative_path : '';
	}

	/**
	 * Load WordPress and let the secure_file_cookie filter decide. Returns only if access is granted.
	 *
	 * @return void
	 */
	private function ask_wordpress() {
		global $table_prefix; // needs to be before require "wp-settings.php"!

		require_once ABSPATH . 'wp-settings.php';

		$this->wp_initialized = true;

		/** This is the core interface of the plugin:
		 * - A users asks you to give her access to a folder (the one with the file she wants)
		 * - the $upload_subdir_arr contains an array with all parent folders (the uploads folder is the last but excluded)
		 * - it looks like array('sites', 123, 2018, 08) for a file in sites subfolder, blogid 123, year 2018 month 08
		 * - if you don't filter anything, the cookie will give the user access to all files that were created August 2018 in blog 123 for 20mins.
		 * - if you remove 08 and 2018 from the array, the key will be valid for all files uploaded to the blog 123.
		 * - once the user has the cookie, this "key" will unlock folders without the need to load WordPress.
		 */
		$args        = array(
			'dir'           => $this->upload_subdir_arr,
			/**
			 * How long the cookie unlocks 'dir' without loading WordPress again.
			 * Set it to 0 when the decision is per file rather than per folder:
			 * no cookie is written and every request is filtered again.
			 */
			'valid_minutes' => 120,
			/**
			 * The requested file name, for filters that decide per file. The cookie
			 * only ever keys on folders (see SFile_Cookie::get_client_cookie), so a
			 * filter reading this must also set 'valid_minutes' => 0.
			 */
			'file'          => $this->filename,
			/**
			 * If you don't define a hook, you can not access any file.
			 * So if there is an error files are not accidentally served.
			 */
			'can_access'    => false,
			'message'       => 'Sorry, you can not access this file.',
		);
		$http_host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$file_url    = 'http' . ( isset( $_SERVER['HTTPS'] ) ? 's' : '' ) . '://' . $http_host . $request_uri;

		$args = apply_filters(
			'secure_file_cookie',
			$args, // the filtered value.
			$file_url,
			is_user_logged_in(),
			wp_get_current_user()
		);

		if ( ! isset( $args['can_access'] ) ) {
			// A broken filter is a server-side fault, not a refusal: 500, so it shows up as one.
			$msg = "Something went wrong with the filter 'secure_file_cookie'. The key 'can_access' needs to be defined.";
			$this->go_away( $msg, 500 );
		}

		if ( ! $args['can_access'] ) {
			// A refusal is a 403, not the 500 wp_die() defaults to: the request was
			// understood and answered, and monitoring should not read it as a bug.
			$this->go_away( $args['message'], 403 );
		}

		$this->logger->log( $args['message'] );

		/**
		 * A cookie unlocks a whole folder for everything that follows, so a filter
		 * that decided per file must be able to refuse one: 0 minutes means "ask me
		 * again next time" rather than "a cookie that is already expired".
		 */
		if ( (int) $args['valid_minutes'] > 0 ) {
			$this->f_cookie->make_cookie( $args['dir'], $args['valid_minutes'] );
		} else {
			$this->logger->log( 'No cookie: the filter decides this file on every request.' );
		}
	}

	/**
	 * Refuses the request: an error page, or the placeholder image if an image was asked for.
	 *
	 * @param string $html_msg the message the user receives, make sure it is safe.
	 * @param int    $status the status code to answer with (like 404).
	 * @return void
	 */
	private function go_away( $html_msg = '', $status = 403 ) {

		$this->logger->log( $html_msg, 'go_away' );

		header( StatusCodes::httpHeaderFor( $status ) );

		/**
		 * The answer follows what was requested: a sentence inside an <img> tag is a broken
		 * icon and tells the user nothing, so image requests get an image, with the same
		 * message drawn into it (see SFile_Error_Image).
		 */
		if ( $this->is_image_request() ) {
			$image = new SFile_Error_Image( $status, $html_msg, $this->find_error_image() );
			$image->serve();
			die();
		}

		if ( ! $html_msg ) {
			$html_msg = 'Please log in to access this file.';
		}
		if ( true === $this->wp_initialized ) {
			// Pass the status code through to wp_die(), otherwise it defaults to 500.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- we want to allow HTML in the message.
			wp_die( $html_msg, '', array( 'response' => (int) $status ) );
		} else {
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Content-Type-Options: nosniff' );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed pre-WordPress messages, served as non-sniffable plain text.
			die( $html_msg );
		}
	}

	/**
	 * Whether the browser expects image bytes rather than a page.
	 *
	 * Decided by the requested extension: it is known before the file is vetted (and
	 * even when the file does not exist), unlike a mime-type sniffed from disk.
	 *
	 * @return bool
	 */
	private function is_image_request() {
		$extension = strtolower( pathinfo( $this->filename, PATHINFO_EXTENSION ) );
		return in_array( $extension, array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp' ), true );
	}

	/**
	 * An image file to serve instead of the generated one, e.g. a branded placeholder.
	 *
	 * A filter is not an option here: refusals happen before (and usually without)
	 * WordPress, so the override has to be a constant from wp-config.php.
	 *
	 * @return string Absolute path, or '' to let SFile_Error_Image draw one.
	 */
	private function find_error_image() {
		if ( ! defined( 'SFILE_ERROR_IMAGE' ) ) {
			return '';
		}

		if ( ! is_file( SFILE_ERROR_IMAGE ) || ! is_readable( SFILE_ERROR_IMAGE ) ) {
			$this->logger->error( 'SFILE_ERROR_IMAGE is not a readable file: ' . SFILE_ERROR_IMAGE );
			return '';
		}
		return SFILE_ERROR_IMAGE;
	}
}
