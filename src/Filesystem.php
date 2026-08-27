<?php

namespace PDEV\ImageOptimizer;

use RuntimeException;
use WP_Filesystem_Base;

final class Filesystem {

	private static ?WP_Filesystem_Base $instance = null;

	public static function instance(): WP_Filesystem_Base {
		if ( self::$instance instanceof WP_Filesystem_Base ) {
			return self::$instance;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;

		if ( ! WP_Filesystem() || ! $wp_filesystem instanceof WP_Filesystem_Base ) {
			throw new RuntimeException( esc_html__( 'WordPress could not initialize the filesystem.', 'pdev-image-optimizer' ) );
		}

		self::$instance = $wp_filesystem;

		return self::$instance;
	}
}
