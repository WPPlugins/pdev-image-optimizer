<?php
/**
 * Plugin Name: PDEV Image Optimizer
 * Description: Converts WordPress media images to WebP or AVIF and serves them with Apache or Nginx.
 * Version: 1.4.1
 * Author: Grzegorz Puszka
 * Author URI: https://puszka.dev
 * Text Domain: pdev-image-optimizer
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.4
 * Requires PHP: 8.0
 *
 * @package PDEVImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

define( 'PDEV_IMAGE_OPTIMIZER_VERSION', '1.4.1' );
define( 'PDEV_IMAGE_OPTIMIZER_FILE', __FILE__ );
define( 'PDEV_IMAGE_OPTIMIZER_PATH', plugin_dir_path( __FILE__ ) );
define( 'PDEV_IMAGE_OPTIMIZER_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'PDEV\\ImageOptimizer\\';

		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = PDEV_IMAGE_OPTIMIZER_PATH . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( \PDEV\ImageOptimizer\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \PDEV\ImageOptimizer\Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \PDEV\ImageOptimizer\Plugin::class, 'boot' ) );
add_filter( 'theme_image_optimizer_active', '__return_true' );
