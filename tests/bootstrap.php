<?php
/**
 * Loads the classes under test. They run before WordPress is loaded, so the tests need no WordPress either.
 *
 * @package sfile
 */

$sfile_includes = dirname( __DIR__ ) . '/includes';
require_once $sfile_includes . '/class-sfile-logger.php';
require_once $sfile_includes . '/class-sfile-status-codes.php';
require_once $sfile_includes . '/class-sfile-cookie.php';
require_once $sfile_includes . '/class-sfile-serve.php';
require_once $sfile_includes . '/class-sfile-manager.php';
