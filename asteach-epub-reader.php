<?php
/**
 * Plugin Name: asTeach EPUB Reader
 * Description: Import and display reflowable and fixed-layout EPUB 3 books.
 * Version: 0.1.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: asteach-epub-reader
 */

defined( 'ABSPATH' ) || exit;
if ( defined( 'ASTEACH_EPUB_READER_VERSION' ) ) {
	return;
}
define( 'ASTEACH_EPUB_READER_VERSION', '0.1.0' );
require_once __DIR__ . '/archive.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/reader.php';
