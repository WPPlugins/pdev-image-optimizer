<?php

namespace PDEV\ImageOptimizer;

use PDEV\ImageOptimizer\Admin\Page;
use PDEV\ImageOptimizer\Conversion\Converter;
use PDEV\ImageOptimizer\Delivery\ApacheRules;
use PDEV\ImageOptimizer\Delivery\DeliveryTest;
use PDEV\ImageOptimizer\Diagnostics\ErrorLog;
use PDEV\ImageOptimizer\Rest\BulkRoute;
use PDEV\ImageOptimizer\Rest\CleanupRoute;
use PDEV\ImageOptimizer\Rest\ThumbnailRoute;
use PDEV\ImageOptimizer\Storage\SidecarRegistry;
use PDEV\ImageOptimizer\Thumbnails\ThumbnailReport;
use PDEV\ImageOptimizer\Thumbnails\ThumbnailService;

final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;
		ErrorLog::registerFatalHandler();

		$converter       = new Converter();
		$page            = new Page( $converter );
		$route           = new BulkRoute( $converter );
		$thumbnail_route = new ThumbnailRoute( new ThumbnailService( $converter ) );
		$cleanup_route   = new CleanupRoute();

		add_action( 'admin_menu', array( $page, 'registerMenu' ), PHP_INT_MAX - 1 );
		add_action( 'init', array( self::class, 'maybeUpgrade' ), 1 );
		add_action( 'admin_enqueue_scripts', array( $page, 'enqueueAssets' ) );
		add_action( 'admin_post_pdev_image_optimizer_save_settings', array( $page, 'saveSettings' ) );
		add_action( 'admin_post_pdev_image_optimizer_download_diagnostic', array( $page, 'downloadDiagnosticReport' ) );
		add_action( 'admin_post_pdev_image_optimizer_save_cloudflare', array( $page, 'saveCloudflare' ) );
		add_action( 'admin_post_pdev_image_optimizer_disconnect_cloudflare', array( $page, 'disconnectCloudflare' ) );
		add_action( 'admin_post_pdev_image_optimizer_test_cloudflare', array( $page, 'testCloudflare' ) );
		add_action( 'admin_post_pdev_image_optimizer_purge_cloudflare', array( $page, 'purgeCloudflare' ) );
		add_action( 'admin_post_pdev_image_optimizer_test_delivery', array( $page, 'testDelivery' ) );
		add_action( 'rest_api_init', array( $route, 'register' ) );
		add_action( 'rest_api_init', array( $thumbnail_route, 'register' ) );
		add_action( 'rest_api_init', array( $cleanup_route, 'register' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PDEV_IMAGE_OPTIMIZER_FILE ), array( $page, 'pluginLinks' ) );
		add_action( 'add_attachment', array( ThumbnailReport::class, 'invalidate' ) );
		add_action( 'edit_attachment', array( ThumbnailReport::class, 'invalidate' ) );
		add_action( 'delete_attachment', array( ThumbnailReport::class, 'invalidate' ) );
		add_filter( 'wp_update_attachment_metadata', array( ThumbnailReport::class, 'invalidateForMetadata' ), 5 );
		add_action(
			'init',
			static function () use ( $converter ): void {
				if ( Settings::get()['auto_conversion'] ) {
					add_filter( 'wp_update_attachment_metadata', array( $converter, 'convertUpdatedAttachment' ), 20, 2 );
				}
			},
			2
		);

		add_filter( 'wp_delete_file', array( $converter, 'deleteSidecars' ) );
		add_action( 'switch_theme', array( self::class, 'handleThemeSwitch' ), 10, 3 );
	}

	public static function activate(): void {
		if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
			deactivate_plugins( plugin_basename( PDEV_IMAGE_OPTIMIZER_FILE ) );
			wp_die( esc_html__( 'PDEV Image Optimizer requires PHP 8.0 or newer.', 'pdev-image-optimizer' ) );
		}

		if ( false === get_option( Settings::OPTION_NAME, false ) ) {
			add_option( Settings::OPTION_NAME, Settings::defaults(), '', false );
		}

		SidecarRegistry::install();
		update_option( Settings::SIDECAR_UPGRADE_OPTION, Settings::SIDECAR_NAMING_VERSION, false );
		( new ApacheRules() )->sync();
	}

	public static function maybeUpgrade(): void {
		if ( Settings::SIDECAR_NAMING_VERSION === get_option( Settings::SIDECAR_UPGRADE_OPTION, '' ) ) {
			return;
		}

		SidecarRegistry::install();
		( new ApacheRules() )->sync();
		DeliveryTest::clear();
		update_option( Settings::REOPTIMIZE_OPTION, true, false );
		Settings::resetOptimizationJob();
		update_option( Settings::SIDECAR_UPGRADE_OPTION, Settings::SIDECAR_NAMING_VERSION, false );
	}

	public static function deactivate(): void {
		delete_option( Settings::THEME_SCAN_OPTION );
		delete_option( Settings::CLEANUP_JOB_OPTION );
		Settings::resetOptimizationJob();
		DeliveryTest::clear();
		( new ApacheRules() )->remove();
	}

	public static function handleThemeSwitch( string $new_name, \WP_Theme $new_theme, \WP_Theme $old_theme ): void {
		unset( $new_name, $new_theme );

		$rules = new ApacheRules();
		$rules->removeFromDirectory( wp_normalize_path( $old_theme->get_stylesheet_directory() ) );
		delete_option( Settings::THEME_MANIFEST_OPTION );
		delete_option( Settings::THEME_SCAN_OPTION );
		Settings::resetOptimizationJob();
		DeliveryTest::clear();
		$rules->sync();
	}
}
