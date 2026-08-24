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
	 * Absolute path of the SFILE_ERROR_IMAGE file, '' when the placeholder is generated.
	 *
	 * @var string
	 */
	private $error_image;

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
	 * @var FileCookie
	 */
	private $f_cookie;    // FileCookie Class.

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
	 * @param string $abs_path The absolute path to the requested file.
	 */
	public function __construct( $abs_path ) {

		require_once 'class-sfile-logger.php';

		$this->logger = new SFile_Logger( $this );

		$this->error_image = $this->find_error_image();

		/**
		 * Having UPLOADS defined does not really make sense with this. Plugin Security revolves around subfolders.
		 * Defining UPLOADS puts everything in a single folder...
		 */
		if ( defined( 'UPLOADS' ) ) {
			self::$upload_dir = trailingslashit( ABSPATH ) . UPLOADS;
		} else {
			// same as the default set in default-constants.php.
			self::$upload_dir = WP_CONTENT_DIR . '/uploads';
		}

		/**
		 * Apply strict path security sequence: Transform -> Normalize -> Sanitize -> Use.
		 */
		// 1. Transform: clean obvious traversal patterns and trim.
		$relative_path    = ltrim( str_replace( '..', '', $abs_path ), '/' );
		$constructed_path = rtrim( self::$upload_dir, '/' ) . '/' . $relative_path;

		// Known before the path is vetted, because go_away() needs it to pick its answer.
		$this->filename = basename( $relative_path );

		// 2. Normalize: resolve canonical paths.
		$normalized_target_dir = realpath( rtrim( self::$upload_dir, '/' ) );
		$normalized_file_path  = realpath( $constructed_path );

		// 3. Sanitize: Validate boundaries using strict suffix checking.
		// Ensure the directory check explicitly prevents partial match vulnerabilities (e.g. /uploads_malicious/).
		if ( false === $normalized_target_dir ) {
			$this->go_away( 'The uploads directory does not exist.', 500 );
		}
		// realpath() also fails for a path that is simply not there, which is a 404 and not a refusal.
		if ( false === $normalized_file_path ) {
			$this->go_away( '404 - File not found.', 404 );
		}

		$secured_target_dir = rtrim( $normalized_target_dir, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		if ( strpos( $normalized_file_path, $secured_target_dir ) !== 0 ) {
			$this->go_away( 'Path traversal detected.', 403 );
		}

		// 4. Use: Assigned the completely vetted file.
		$this->abs_path = $normalized_file_path;

		$arr_path = explode( '/', $relative_path );

		if ( ! is_file( $this->abs_path ) ) {
			$this->go_away( '404 - File not found.', 404 );
		}
		array_pop( $arr_path );
		$this->upload_subdir_arr = $arr_path; // the last element is the file.

		if ( ! count( $this->upload_subdir_arr ) ) {
			$this->go_away( 'Looks like you added a file directly to the uploads dir. don\'t like that. Make a subfolder ;)' );
		}

		$this->f_cookie = new SFile_Cookie( $this->abs_path, $this->upload_subdir_arr );
	}

	/**
	 * Serve a file (or a stream) to a user if she has the access rights.
	 *
	 * @return void
	 */
	public function maybe_serve_file() {

		$this->logger->log( "Check if user can access $this->filename" );

		if ( $this->f_cookie->has_valid_cookie() ) {
			/**
			 * The user has a valid cookie. No need to start WP
			 */
			$server = new ServeFile( $this->abs_path );
			$server->serve();
			die();

		} else {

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
			/**
			 * The user does not have a valid cookie
			 */
			$server = new ServeFile( $this->abs_path );
			$server->serve();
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
			$image = new SFile_Error_Image( $status, $html_msg, $this->error_image );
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
