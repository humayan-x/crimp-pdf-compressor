<?php
/**
 * Plugin Name: Crimp - PDF Compression
 * Plugin URI: https://github.com/humayan-x/crimp-pdf-compressor
 * Description: Compress PDF files locally in your browser using Rust and WebAssembly. Zero cloud uploads, zero API keys, and zero server load.
 * Version: 1.0.0
 * Author: Humayan Al Rosid
 * Author URI: https://humayanx.exammint.in/
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: crimp-pdf
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CRIMP_PDF_VERSION', '1.0.0' );
define( 'CRIMP_PDF_FILE', __FILE__ );
define( 'CRIMP_PDF_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRIMP_PDF_URL', plugin_dir_url( __FILE__ ) );
define( 'CRIMP_PDF_OPTION', 'crimp_settings' );

$crimp_includes = array(
	CRIMP_PDF_DIR . 'includes/class-crimp-admin.php',
	CRIMP_PDF_DIR . 'includes/class-crimp-media-admin.php',
	CRIMP_PDF_DIR . 'includes/class-crimp-rest.php',
);

foreach ( $crimp_includes as $crimp_include ) {
	if ( is_readable( $crimp_include ) ) {
		require_once $crimp_include;
	}
}

/** Add Crimp defaults on first activation without overwriting site settings. */
function crimp_activate_plugin() {
	if ( class_exists( 'Crimp_Admin' ) ) {
		add_option( CRIMP_PDF_OPTION, Crimp_Admin::crimp_default_settings(), '', false );
	}
}
register_activation_hook( CRIMP_PDF_FILE, 'crimp_activate_plugin' );

if ( class_exists( 'Crimp_Admin' ) ) {
	$crimp_admin = new Crimp_Admin();
	$crimp_admin->crimp_register_hooks();
}

if ( class_exists( 'Crimp_Media_Admin' ) ) {
	$crimp_media_admin = new Crimp_Media_Admin();
	$crimp_media_admin->crimp_register_hooks();
}

if ( class_exists( 'Crimp_REST' ) ) {
	$crimp_rest = new Crimp_REST();
	if ( method_exists( $crimp_rest, 'crimp_register_hooks' ) ) {
		$crimp_rest->crimp_register_hooks();
	}
}
