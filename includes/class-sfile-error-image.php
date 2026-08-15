<?php
/**
 * SFile_Error_Image class
 *
 * @package sfile
 */

/**
 * The picture a refused image request gets instead of an error page.
 *
 * It is drawn as an SVG on the fly: no binary asset to ship, a few hundred bytes on the
 * wire, sharp in whatever box the page puts it in, and it can show the actual reason
 * rather than a generic apology. Define SFILE_ERROR_IMAGE to serve a file instead.
 *
 * This class is created to work without WordPress.
 * Requires the ServeFile class (only when SFILE_ERROR_IMAGE is used).
 */
class SFile_Error_Image {

	/**
	 * Canvas size. Also the intrinsic size of the <img>, which CSS may scale freely.
	 */
	const WIDTH  = 640;
	const HEIGHT = 480;

	/**
	 * Characters per line: at font-size 26 a sans-serif line this long fits the canvas.
	 */
	const LINE_LENGTH = 44;

	/**
	 * Lines of the message that fit under the lock. The rest is cut off.
	 */
	const MAX_LINES = 4;

	/**
	 * The HTTP status the image is sent with, drawn into the picture.
	 *
	 * @var int
	 */
	private $status;

	/**
	 * Why the request was refused. May contain HTML, it is reduced to plain text.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Absolute path to an image file to serve instead of the generated one.
	 *
	 * @var string
	 */
	private $file;

	/**
	 * Setup the image.
	 *
	 * @param int    $status  The HTTP status code of the refusal (403, 404, ...).
	 * @param string $message Why the request was refused.
	 * @param string $file    Optional absolute path of an image file to serve instead.
	 */
	public function __construct( $status, $message = '', $file = '' ) {
		$this->status  = (int) $status;
		$this->message = (string) $message;
		$this->file    = (string) $file;
	}

	/**
	 * Send the image. The caller has already sent the status header.
	 *
	 * Never cacheable: this lives under the URL of the real file, and access can be
	 * granted a minute later, so a cached refusal would outlive the reason for it.
	 *
	 * @return void
	 */
	public function serve() {
		if ( $this->file ) {
			$server = new ServeFile( $this->file, false );
			$server->serve();
			return;
		}

		header( 'Content-Type: image/svg+xml; charset=utf-8' );
		header( 'Cache-Control: no-store, max-age=0' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built below, every value goes through esc().
		echo $this->svg();
	}

	/**
	 * Draw the picture: a padlock, the status code and the reason.
	 *
	 * Mid-grey on purpose: the image cannot know the theme of the page embedding it,
	 * and a mid-tone stays readable on a light as well as on a dark background.
	 *
	 * The lock and the status sit in the middle band of the canvas, so they survive
	 * a slot that crops the image (a wide header, object-fit: cover); the message is
	 * the part that may be cut away.
	 *
	 * @return string
	 */
	private function svg() {
		$width  = self::WIDTH;
		$height = self::HEIGHT;
		$middle = $width / 2;
		$title  = $this->esc( $this->plain_message() ? $this->plain_message() : 'No access' );

		$message = '';
		foreach ( $this->lines() as $index => $line ) {
			$message .= '<tspan x="' . $middle . '" dy="' . ( 0 === $index ? 0 : 34 ) . '">' . $this->esc( $line ) . '</tspan>';
		}

		return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="$width" height="$height" viewBox="0 0 $width $height" role="img">
	<title>$title</title>
	<rect width="$width" height="$height" fill="#4a5259"/>
	<g opacity=".9">
		<path d="M296 195v-22a24 24 0 0 1 48 0v22" fill="none" stroke="#e8eaec" stroke-width="16"/>
		<rect x="272" y="195" width="96" height="76" rx="12" fill="#e8eaec"/>
	</g>
	<text x="$middle" y="320" fill="#e8eaec" font-family="sans-serif" font-size="34" font-weight="bold" text-anchor="middle" opacity=".9">{$this->status}</text>
	<text x="$middle" y="368" fill="#e8eaec" font-family="sans-serif" font-size="26" text-anchor="middle" opacity=".8">$message</text>
</svg>
SVG;
	}

	/**
	 * The message as plain text: no markup, no entities, no line breaks.
	 *
	 * @return string
	 */
	private function plain_message() {
		// strip_tags(), not wp_strip_all_tags(): refusals can happen before WordPress is loaded.
		$text = html_entity_decode( strip_tags( $this->message ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * The message broken into lines that fit the canvas.
	 *
	 * @return array
	 */
	private function lines() {
		$text = $this->plain_message();
		if ( '' === $text ) {
			return array();
		}

		$lines = explode( "\n", wordwrap( $text, self::LINE_LENGTH ) );
		if ( count( $lines ) > self::MAX_LINES ) {
			$lines                        = array_slice( $lines, 0, self::MAX_LINES );
			$lines[ self::MAX_LINES - 1 ] = rtrim( $lines[ self::MAX_LINES - 1 ], ' .,' ) . ' …';
		}
		return $lines;
	}

	/**
	 * Escape a value for XML content.
	 *
	 * @param string $value The value.
	 * @return string
	 */
	private function esc( $value ) {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}
}
