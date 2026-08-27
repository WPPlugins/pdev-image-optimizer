<?php
/**
 * Removes data and delivery rules created by PDEV Image Optimizer.
 *
 * @package PDEVImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'pdev_image_optimizer_settings' );
delete_option( 'pdev_image_optimizer_reoptimization_required' );
delete_option( 'pdev_image_optimizer_theme_manifest' );
delete_option( 'pdev_image_optimizer_theme_scan' );
delete_option( 'pdev_image_optimizer_last_failures' );
delete_option( 'pdev_image_optimizer_thumbnail_report' );
delete_option( 'pdev_image_optimizer_error_log' );
delete_option( 'pdev_image_optimizer_storage_stats' );
delete_option( 'pdev_image_optimizer_storage_run' );
delete_option( 'pdev_image_optimizer_job' );
delete_option( 'pdev_image_optimizer_job_lock' );
delete_option( 'pdev_image_optimizer_delivery_test' );
delete_option( 'pdev_image_optimizer_cloudflare_settings' );
delete_option( 'pdev_image_optimizer_cloudflare_token' );
delete_option( 'pdev_image_optimizer_cloudflare_status' );
delete_post_meta_by_key( '_pdev_image_optimizer_optimized_signature' );

if ( ! function_exists( 'WP_Filesystem' ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
}

global $wp_filesystem;
if ( ! WP_Filesystem() || ! $wp_filesystem instanceof WP_Filesystem_Base ) {
	return;
}

$pdev_image_optimizer_upload      = wp_upload_dir();
$pdev_image_optimizer_directories = array_filter(
	array(
		! empty( $pdev_image_optimizer_upload['basedir'] ) ? (string) $pdev_image_optimizer_upload['basedir'] : '',
		get_stylesheet_directory(),
	)
);

foreach ( $pdev_image_optimizer_directories as $pdev_image_optimizer_directory ) {
	$pdev_image_optimizer_file = trailingslashit( $pdev_image_optimizer_directory ) . '.htaccess';
	if ( ! $wp_filesystem->is_readable( $pdev_image_optimizer_file ) || ! $wp_filesystem->is_writable( $pdev_image_optimizer_file ) ) {
		continue;
	}

	$pdev_image_optimizer_code = $wp_filesystem->get_contents( $pdev_image_optimizer_file );
	if ( ! is_string( $pdev_image_optimizer_code ) ) {
		continue;
	}

	$pdev_image_optimizer_updated = preg_replace(
		'/^[ \t]*# BEGIN PDEV Image Optimizer.*?^[ \t]*# END PDEV Image Optimizer[^\r\n]*(?:\r?\n)?/ms',
		'',
		$pdev_image_optimizer_code
	);
	if ( ! is_string( $pdev_image_optimizer_updated ) || $pdev_image_optimizer_updated === $pdev_image_optimizer_code ) {
		continue;
	}

	if ( '' === trim( $pdev_image_optimizer_updated ) ) {
		$wp_filesystem->delete( $pdev_image_optimizer_file );
	} else {
		$wp_filesystem->put_contents( $pdev_image_optimizer_file, ltrim( $pdev_image_optimizer_updated ), FS_CHMOD_FILE );
	}
}
