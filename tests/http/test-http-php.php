<?php
/**
 * The HTTP suite again, with PHP sending every file: on a server whose nginx sends them
 * (readme, "nginx sends the file"), Test_Http alone would no longer reach ServeFile's own sending.
 *
 * @package sfile
 */

require_once __DIR__ . '/test-http.php';

class Test_Http_Php extends Test_Http {

	/** @var bool Whether requests ask PHP to send the files itself. */
	protected static $php = true;
}
