<?php
/** Clean up plugin options when uninstalled; preserve attachment optimization stats. */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'crimp_settings' );
