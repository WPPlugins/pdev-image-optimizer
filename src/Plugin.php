<?php

namespace PDEV\ImageOptimizer;

use PDEV\ImageOptimizer\Admin\Page;
use PDEV\ImageOptimizer\Conversion\Converter;
use PDEV\ImageOptimizer\Conversion\GeneratedFiles;
use PDEV\ImageOptimizer\Conversion\ImagickDriver;
use PDEV\ImageOptimizer\Delivery\ApacheRules;
use PDEV\ImageOptimizer\Delivery\DeliveryTest;
use PDEV\ImageOptimizer\Diagnostics\ErrorLog;
use PDEV\ImageOptimizer\Rest\BulkRoute;
use PDEV\ImageOptimizer\Rest\CleanupRoute;
use PDEV\ImageOptimizer\Rest\ThumbnailRoute;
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

		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			\WP_CLI::add_command( 'pdevio', Cli\Command::class );
		}

		$converter       = new Converter();
		$page            = new Page( $converter );
		$route           = new BulkRoute( $converter );
		$thumbnail_route = new ThumbnailRoute( new ThumbnailService( $converter ) );
		$cleanup_route   = new CleanupRoute();

		add_action( 'admin_menu', array( $page, 'registerMenu' ), PHP_INT_MAX - 1 );
		add_action( 'init', array( self::class, 'maybeUpgrade' ), 1 );
		add_action( 'init', array( self::class, 'maybeDropLegacyIndex' ), 1 );
		add_action( 'admin_enqueue_scripts', array( $page, 'enqueueAssets' ) );
		add_action( 'admin_notices', array( $page, 'renderRepairNotice' ) );
		add_action( 'admin_post_pdev_image_optimizer_dismiss_repair_notice', array( $page, 'dismissRepairNotice' ) );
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
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			deactivate_plugins( plugin_basename( PDEV_IMAGE_OPTIMIZER_FILE ) );
			wp_die( esc_html__( 'PDEV Image Optimizer requires PHP 8.1 or newer.', 'pdev-image-optimizer' ) );
		}

		if ( false === get_option( Settings::OPTION_NAME, false ) ) {
			add_option( Settings::OPTION_NAME, Settings::defaults(), '', false );
			// Uninstalling keeps generated files by default, so a reinstall can serve files damaged before 1.5.1.
			$repair = ImagickDriver::usesImageMagick6() && ( new GeneratedFiles() )->exist();
			update_option( Settings::REPAIR_NOTICE_DONE_OPTION, $repair ? Settings::REPAIR_RUNNING : 1, false );
		}

		self::dropLegacyIndexTable();
		update_option( Settings::SIDECAR_INDEX_DROPPED_OPTION, 1, false );
		update_option( Settings::SIDECAR_UPGRADE_OPTION, Settings::SIDECAR_NAMING_VERSION, false );
		update_option( Settings::RULES_VERSION_OPTION, Settings::RULES_VERSION, false );
		( new ApacheRules() )->sync();
	}

	public static function maybeUpgrade(): void {
		if ( Settings::RULES_VERSION !== get_option( Settings::RULES_VERSION_OPTION, '' ) ) {
			// Server rules changed shape (source check, mod_headers guard); rewrite them.
			( new ApacheRules() )->sync();
			update_option( Settings::RULES_VERSION_OPTION, Settings::RULES_VERSION, false );
		}

		if ( Settings::SIDECAR_NAMING_VERSION === get_option( Settings::SIDECAR_UPGRADE_OPTION, '' ) ) {
			return;
		}

		( new ApacheRules() )->sync();
		DeliveryTest::clear();
		update_option( Settings::REOPTIMIZE_OPTION, true, false );
		update_option( Settings::REPAIR_NOTICE_DONE_OPTION, 1, false );
		Settings::resetOptimizationJob();
		update_option( Settings::SIDECAR_UPGRADE_OPTION, Settings::SIDECAR_NAMING_VERSION, false );
	}

	/**
	 * One-shot removal of the generated-file ownership table used by earlier
	 * versions. Generated files are now identified by their canonical name and location,
	 * so the table only wastes space. Guarded by its own option so it never
	 * touches the schema more than once, and kept separate from maybeUpgrade()
	 * so it does not depend on the sidecar-naming version.
	 */
	public static function maybeDropLegacyIndex(): void {
		if ( get_option( Settings::SIDECAR_INDEX_DROPPED_OPTION, false ) ) {
			return;
		}

		self::dropLegacyIndexTable();
		// The cleanup job state changed shape with the index removal; drop any
		// in-progress preview from the previous version.
		delete_option( Settings::CLEANUP_JOB_OPTION );
		update_option( Settings::SIDECAR_INDEX_DROPPED_OPTION, 1, false );
	}

	private static function dropLegacyIndexTable(): void {
		global $wpdb;

		if ( ! isset( $wpdb ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time removal of a table this plugin no longer uses.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'pdev_image_optimizer_sidecars' );
	}

	public static function deactivate( bool $network_wide = false ): void {
		if ( ! $network_wide ) {
			// Other sites in a network may still use the theme directory rules.
			self::deactivateSite( ! is_multisite() );
			return;
		}

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::deactivateSite( true );
			restore_current_blog();
		}
	}

	private static function deactivateSite( bool $remove_theme_rules ): void {
		delete_option( Settings::THEME_SCAN_OPTION );
		delete_option( Settings::CLEANUP_JOB_OPTION );
		delete_option( Settings::CLEANUP_PROGRESS_OPTION );
		Settings::resetOptimizationJob();
		DeliveryTest::clear();
		( new ApacheRules() )->remove( $remove_theme_rules );
	}

	public static function handleThemeSwitch( string $new_name, \WP_Theme $new_theme, \WP_Theme $old_theme ): void {
		unset( $new_name, $new_theme );

		$rules = new ApacheRules();
		if ( ! is_multisite() ) {
			$rules->removeFromDirectory( wp_normalize_path( $old_theme->get_stylesheet_directory() ) );
		}
		delete_option( Settings::THEME_MANIFEST_OPTION );
		delete_option( Settings::THEME_SCAN_OPTION );
		Settings::resetOptimizationJob();
		DeliveryTest::clear();
		$rules->sync();
	}
}
