<?php

namespace PDEV\ImageOptimizer\Admin;

use PDEV\ImageOptimizer\Cloudflare\CloudflareConfig;
use PDEV\ImageOptimizer\Cloudflare\CloudflareIntegration;
use PDEV\ImageOptimizer\Conflicts\ImageConflictDetector;
use PDEV\ImageOptimizer\Conversion\Converter;
use PDEV\ImageOptimizer\Conversion\ImagickDriver;
use PDEV\ImageOptimizer\Delivery\ApacheRules;
use PDEV\ImageOptimizer\Delivery\DeliveryTest;
use PDEV\ImageOptimizer\Delivery\NginxRules;
use PDEV\ImageOptimizer\Diagnostics\DiagnosticReport;
use PDEV\ImageOptimizer\Diagnostics\ErrorLog;
use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Settings;

final class Page {



	public const  SLUG                        = 'pdev-image-optimizer';
	private const PARENT_SLUG                 = 'tools.php';
	private const AUTO_START_TRANSIENT_PREFIX = 'pdev_image_optimizer_auto_start_';

	private Converter $converter;

	public function __construct( Converter $converter ) {
		$this->converter = $converter;
	}

	public function registerMenu(): void {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Image Optimizer', 'pdev-image-optimizer' ),
			__( 'Image Optimizer', 'pdev-image-optimizer' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			PHP_INT_MAX - 1
		);
	}

	public function enqueueAssets( string $hook ): void {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}

		$css = PDEV_IMAGE_OPTIMIZER_PATH . 'assets/css/admin.css';
		$js  = PDEV_IMAGE_OPTIMIZER_PATH . 'assets/js/admin.js';

		wp_enqueue_style( 'pdev-image-optimizer-admin', PDEV_IMAGE_OPTIMIZER_URL . 'assets/css/admin.css', array(), is_file( $css ) ? (string) filemtime( $css ) : PDEV_IMAGE_OPTIMIZER_VERSION );
		wp_enqueue_script( 'pdev-image-optimizer-admin', PDEV_IMAGE_OPTIMIZER_URL . 'assets/js/admin.js', array(), is_file( $js ) ? (string) filemtime( $js ) : PDEV_IMAGE_OPTIMIZER_VERSION, true );
		wp_localize_script(
			'pdev-image-optimizer-admin',
			'pdevImageOptimizerAdmin',
			array(
				'endpoint'          => esc_url_raw( rest_url( 'pdev-image-optimizer/v1/library' ) ),
				'retryEndpoint'     => esc_url_raw( rest_url( 'pdev-image-optimizer/v1/retry' ) ),
				'thumbnailEndpoint' => esc_url_raw( rest_url( 'pdev-image-optimizer/v1/thumbnails' ) ),
				'cleanupEndpoint'   => esc_url_raw( rest_url( 'pdev-image-optimizer/v1/cleanup' ) ),
				'nonce'             => wp_create_nonce( 'wp_rest' ),
				'i18n'              => array(
					'working'           => __( 'Optimizing…', 'pdev-image-optimizer' ),
					'scanning'          => __( 'Checking which images still need optimization…', 'pdev-image-optimizer' ),
					'complete'          => __( 'Optimization complete.', 'pdev-image-optimizer' ),
					'failed'            => __( 'The request failed. You can safely try again.', 'pdev-image-optimizer' ),
					'retrying'          => __( 'Retrying failed images…', 'pdev-image-optimizer' ),
					'retryComplete'     => __( 'Retry complete.', 'pdev-image-optimizer' ),
					'thumbnailScan'     => __( 'Scanning thumbnail sizes…', 'pdev-image-optimizer' ),
					'thumbnailDone'     => __( 'Thumbnail operation complete.', 'pdev-image-optimizer' ),
					/* translators: 1: number of files, 2: total file size. */
					'cleanupConfirm'    => __( 'Delete the %1$d previewed optimized files and free %2$s? Original images will not be deleted.', 'pdev-image-optimizer' ),
					/* translators: 1: number of files, 2: total file size. */
					'cleanupConfirmAll' => __( 'Delete all %1$d generated optimized files (%2$s)? Original images are kept and will be re-optimized on the next Media Library run.', 'pdev-image-optimizer' ),
					'cleanupFailed'     => __( 'Cleanup request failed. No source images were deleted.', 'pdev-image-optimizer' ),
				),
			)
		);
	}

	/** Versions before 1.5.1 could save damaged files on ImageMagick 6; updating does not replace them. */
	public function renderRepairNotice(): void {
		$screen = get_current_screen();
		if (
			! $screen
			|| ! in_array( $screen->id, array( 'dashboard', 'plugins', 'tools_page_' . self::SLUG ), true )
			|| ! current_user_can( 'manage_options' )
			|| 1 === (int) get_option( Settings::REPAIR_NOTICE_DONE_OPTION, 0 )
			|| ! ImagickDriver::usesImageMagick6()
			|| ( 'Imagick' !== $this->converter->activeDriverName( Settings::get()['output_format'] ) && ! ImagickDriver::hasPolicyTimeLimit() )
		) {
			return;
		}

		$action = Settings::REPAIR_RUNNING === get_option( Settings::REPAIR_NOTICE_DONE_OPTION, false )
			? __( 'To replace the damaged files, open the Media library tab and finish optimizing all images.', 'pdev-image-optimizer' )
			: __( 'To replace the damaged files, open the Media library tab and run “Force optimize all” once.', 'pdev-image-optimizer' );

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong></p><p>%2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a class="button" href="%5$s">%6$s</a></p></div>',
			esc_html__( 'PDEV Image Optimizer: some optimized images may be damaged', 'pdev-image-optimizer' ),
			esc_html( __( 'Versions before 1.5.1 could save optimized files with black areas or noise on servers with ImageMagick 6, like this one. The bug is fixed and your original images are intact.', 'pdev-image-optimizer' ) . ' ' . $action ),
			esc_url( admin_url( 'tools.php?page=' . self::SLUG . '&tab=library' ) ),
			esc_html__( 'Open Media library tab', 'pdev-image-optimizer' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pdev_image_optimizer_dismiss_repair_notice' ), 'pdev_image_optimizer_dismiss_repair_notice' ) ),
			esc_html__( 'Dismiss', 'pdev-image-optimizer' )
		);
	}

	public function dismissRepairNotice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'pdev-image-optimizer' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'pdev_image_optimizer_dismiss_repair_notice' );
		update_option( Settings::REPAIR_NOTICE_DONE_OPTION, 1, false );
		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : admin_url() );
		exit;
	}

	public function downloadDiagnosticReport(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to download this report.', 'pdev-image-optimizer' ) );
		}

		check_admin_referer( 'pdev_image_optimizer_download_diagnostic' );

		$report   = new DiagnosticReport( $this->converter );
		$content  = $report->toJson();
		$filename = 'pdev-image-optimizer-diagnostic-' . gmdate( 'Y-m-d-His' ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated JSON download.
		exit;
	}

	/** @param string[] $links
	 * @return string[]
	 */
	public function pluginLinks( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'pdev-image-optimizer' ) . '</a>' );

		return $links;
	}

	public function saveSettings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'pdev-image-optimizer' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'pdev_image_optimizer_save_settings' );
		try {
			\PDEV\ImageOptimizer\Optimization\OperationLock::run( fn() => $this->persistSettings() );
		} catch ( \RuntimeException $exception ) {
			wp_die( esc_html( $exception->getMessage() ), '', array( 'response' => 409, 'back_link' => true ) );
		}
	}

	private function persistSettings(): void {
		$input = isset( $_POST['settings'] ) && is_array( $_POST['settings'] )
			? map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_text_field' )
			: array();

		$old_settings = Settings::get();
		if ( ! $this->canManageShared() ) {
			$input['optimize_theme_images'] = $old_settings['optimize_theme_images'];
		}
		$new_settings = Settings::sanitize( $input );
		$changed      = Settings::optimizationSignature( $old_settings ) !== Settings::optimizationSignature( $new_settings );
		$optimize_now = isset( $_POST['optimize_after_save'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['optimize_after_save'] ) );

		update_option( Settings::OPTION_NAME, $new_settings, false );
		if ( $changed ) {
			update_option( Settings::REOPTIMIZE_OPTION, true, false );
			Settings::resetOptimizationJob();
			$cloudflare = new CloudflareConfig();
			if ( $cloudflare->hasCredentials() && $this->canManageShared() ) {
				( new CloudflareIntegration( $cloudflare ) )->configure();
			}
		}
		$rules_saved = $this->syncRules();
		if ( $optimize_now ) {
			set_transient( $this->autoStartTransientKey(), '1', 5 * MINUTE_IN_SECONDS );
		}
		$redirect = add_query_arg(
			array(
				'page'    => self::SLUG,
				'tab'     => $optimize_now ? 'library' : 'settings',
				'updated' => '1',
				'rules'   => $rules_saved ? '1' : '0',
			),
			admin_url( 'tools.php' )
		);

		wp_safe_redirect( $redirect );
		exit;
	}

	private function syncRules(): bool {
		$rules = new ApacheRules();
		$saved = $rules->sync();
		DeliveryTest::clear();
		if ( $saved && $rules->usesRootFile() ) {
			// Rules in the site root file sit next to someone else's; confirm at once that they are applied.
			( new DeliveryTest() )->run();
		}

		return $saved;
	}

	public function saveCloudflare(): void {
		$this->checkCloudflareAction( 'pdev_image_optimizer_save_cloudflare' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by checkCloudflareAction() above.
		$zone_id = isset( $_POST['cloudflare_zone_id'] ) ? sanitize_text_field( wp_unslash( $_POST['cloudflare_zone_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by checkCloudflareAction() above.
		$token  = isset( $_POST['cloudflare_api_token'] ) ? sanitize_text_field( wp_unslash( $_POST['cloudflare_api_token'] ) ) : '';
		$config = new CloudflareConfig();

		if ( ! $config->save( $zone_id, $token ) ) {
			$this->redirectCloudflare( 'invalid_zone' );
		}

		$result = 'saved';
		if ( $config->hasCredentials() ) {
			$configured = ( new CloudflareIntegration( $config ) )->configure();
			if ( $configured['success'] ) {
				$result = $config->status()['last_purge_success'] ? 'configured' : 'configured_purge_failed';
			} else {
				$result = $config->status()['purge_only_available'] ? 'purge_only' : 'configuration_failed';
			}
		}

		$this->syncRules();
		$this->redirectCloudflare( $result );
	}

	public function disconnectCloudflare(): void {
		$this->checkCloudflareAction( 'pdev_image_optimizer_disconnect_cloudflare' );
		$config = new CloudflareConfig();
		if ( $config->credentialsFromConstants() ) {
			$this->redirectCloudflare( 'constants_active' );
		}

		$config->disconnect();
		$this->syncRules();
		$this->redirectCloudflare( 'disconnected' );
	}

	public function testCloudflare(): void {
		$this->checkCloudflareAction( 'pdev_image_optimizer_test_cloudflare' );
		$result = ( new CloudflareIntegration() )->testDelivery();
		$this->redirectCloudflare( ! empty( $result['success'] ) ? 'test_passed' : 'test_failed' );
	}

	public function purgeCloudflare(): void {
		$this->checkCloudflareAction( 'pdev_image_optimizer_purge_cloudflare' );
		$config = new CloudflareConfig();
		if ( ! $config->hasCredentials() ) {
			$this->redirectCloudflare( 'credentials_required' );
		}

		$result = ( new CloudflareIntegration( $config ) )->purgeAll();
		$this->redirectCloudflare( $result['success'] ? 'purged' : 'purge_failed' );
	}

	public function testDelivery(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to test image delivery.', 'pdev-image-optimizer' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'pdev_image_optimizer_test_delivery' );
		$result = ( new DeliveryTest() )->run();

		// Stay on the tab the reader ran the test from — never switch tabs.
		$tab     = 'settings';
		$referer = wp_get_referer();
		if ( is_string( $referer ) ) {
			$query = (string) wp_parse_url( $referer, PHP_URL_QUERY );
			parse_str( $query, $referer_args );
			if ( isset( $referer_args['tab'] ) && in_array( $referer_args['tab'], array( 'settings', 'status' ), true ) ) {
				$tab = $referer_args['tab'];
			}
		}

		try {
			$has_conflict = ( new ImageConflictDetector() )->detect()['confirmed_count'] > 0;
		} catch ( \Throwable $exception ) {
			$has_conflict = false;
		}
		$anchor = $has_conflict ? '#pdev-image-optimizer-conflict-details' : '#pdev-image-optimizer-overview-title';

		$redirect = add_query_arg(
			array(
				'page'          => self::SLUG,
				'tab'           => $tab,
				'delivery_test' => ! empty( $result['success'] ) ? 'passed' : 'failed',
			),
			admin_url( 'tools.php' )
		);

		wp_safe_redirect( $redirect . $anchor );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab routing.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$tab = in_array( $tab, array( 'settings', 'library', 'thumbnails', 'cleanup', 'cloudflare', 'status' ), true ) ? $tab : 'settings';
		$tab = 'cloudflare' !== $tab || $this->canManageShared() ? $tab : 'settings';

		echo '<div class="wrap pdev-image-optimizer-screen-title"><h1 class="screen-reader-text">' . esc_html__( 'Image Optimizer', 'pdev-image-optimizer' ) . '</h1><hr class="wp-header-end"></div>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Notice after a verified redirect.
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="pdev-image-optimizer-admin-notice is-success" role="status" data-pdev-image-optimizer-admin-notice>';
			echo '<p>' . esc_html__( 'Settings saved.', 'pdev-image-optimizer' ) . '</p>';
			echo '<button type="button" class="pdev-image-optimizer-admin-notice-dismiss" data-pdev-image-optimizer-dismiss-notice>';
			echo '<span class="screen-reader-text">' . esc_html__( 'Dismiss this notice.', 'pdev-image-optimizer' ) . '</span>';
			echo '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>';
			echo '</button></div>';
		}

		echo '<div class="wrap pdev-image-optimizer-wrap">';
		$this->renderHeader();
		echo '<div class="pdev-image-optimizer-layout">';
		$this->renderTabs( $tab );
		echo '<main class="pdev-image-optimizer-main">';

		if ( 'library' === $tab ) {
			$this->renderLibrary();
		} elseif ( 'thumbnails' === $tab ) {
			$this->renderThumbnails();
		} elseif ( 'cleanup' === $tab ) {
			$this->renderCleanup();
		} elseif ( 'cloudflare' === $tab ) {
			$this->renderCloudflare();
		} elseif ( 'status' === $tab ) {
			$this->renderStatus();
		} else {
			$this->renderSettings();
		}

		echo '</main></div>';
		printf(
			'<footer class="pdev-image-optimizer-footer"><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></footer>',
			esc_url( 'https://puszka.dev' ),
			esc_html( 'puszka.dev' )
		);
		echo '</div>';
	}

	private function renderHeader(): void {
		$settings = Settings::get();
		$driver   = $this->converter->activeDriverName( $settings['output_format'] );
		$active   = __( 'Unavailable', 'pdev-image-optimizer' ) !== $driver;

		echo '<header class="pdev-image-optimizer-header"><div class="pdev-image-optimizer-brand"><img class="pdev-image-optimizer-brand-mark" src="' . esc_url( add_query_arg( 'ver', PDEV_IMAGE_OPTIMIZER_VERSION, PDEV_IMAGE_OPTIMIZER_URL . 'assets/img/logo.svg' ) ) . '" alt="" aria-hidden="true"><div><h2>' . esc_html__(
			'Image Optimizer',
			'pdev-image-optimizer'
		) . '</h2><p>' . esc_html__( 'Fast, local image conversion for WordPress.', 'pdev-image-optimizer' ) . '</p></div></div>';
		printf(
			'<div class="pdev-image-optimizer-header-meta"><span>%1$s · %2$s</span><span class="pdev-image-optimizer-status %3$s">%4$s</span></div>',
			esc_html( strtoupper( $settings['output_format'] ) ),
			esc_html( $driver ),
			$active ? 'is-active' : 'is-error',
			esc_html( $active ? __( 'Ready', 'pdev-image-optimizer' ) : __( 'Unavailable', 'pdev-image-optimizer' ) )
		);
		echo '</header>';
	}

	private function renderTabs( string $current ): void {
		$tabs = array(
			'settings'   => array( __( 'Settings', 'pdev-image-optimizer' ), 'dashicons-admin-generic' ),
			'library'    => array( __( 'Media library', 'pdev-image-optimizer' ), 'dashicons-images-alt2' ),
			'thumbnails' => array( __( 'Thumbnail tools', 'pdev-image-optimizer' ), 'dashicons-format-gallery' ),
			'cleanup'    => array( __( 'Optimized file cleanup', 'pdev-image-optimizer' ), 'dashicons-trash' ),
			'cloudflare' => array( __( 'Cloudflare', 'pdev-image-optimizer' ), 'dashicons-cloud' ),
			'status'     => array( __( 'System status', 'pdev-image-optimizer' ), 'dashicons-info-outline' ),
		);
		if ( ! $this->canManageShared() ) {
			unset( $tabs['cloudflare'] );
		}

		echo '<nav class="pdev-image-optimizer-nav" aria-label="' . esc_attr__( 'Optimizer sections', 'pdev-image-optimizer' ) . '">';
		foreach ( $tabs as $slug => $item ) {
			printf(
				'<a class="%1$s" href="%2$s"><span class="dashicons %3$s" aria-hidden="true"></span><span>%4$s</span></a>',
				$current === $slug ? 'is-current' : '',
				esc_url(
					add_query_arg(
						array(
							'page' => self::SLUG,
							'tab'  => $slug,
						),
						admin_url( 'tools.php' )
					)
				),
				esc_attr( $item[1] ),
				esc_html( $item[0] )
			);
		}
		printf(
			'<a class="pdev-image-optimizer-support-link" href="%1$s" target="_blank" rel="noopener noreferrer"><img src="%2$s" alt="" aria-hidden="true"><span>%3$s</span></a>',
			esc_url( 'https://ko-fi.com/puszkadev' ),
			esc_url( add_query_arg( 'ver', PDEV_IMAGE_OPTIMIZER_VERSION, PDEV_IMAGE_OPTIMIZER_URL . 'assets/img/coffee.svg' ) ),
			esc_html__( 'Support this project', 'pdev-image-optimizer' )
		);
		echo '</nav>';
	}

	private function renderSettings(): void {
		$settings                = Settings::get();
		$reoptimization_required = (bool) get_option( Settings::REOPTIMIZE_OPTION, false );

		try {
			$conflicts = ( new ImageConflictDetector() )->detect();
		} catch ( \Throwable $exception ) {
			ErrorLog::recordThrowable( $exception, 'overview_conflict_check_failed' );
			$conflicts = array(
				'confirmed_count' => 0,
				'potential_count' => 0,
				'confirmed'       => array(),
				'potential'       => array(),
			);
		}

		echo '<section class="pdev-image-optimizer-page-heading"><div><h2>' . esc_html__( 'Conversion settings', 'pdev-image-optimizer' ) . '</h2><p>' . esc_html__( 'Choose one modern output format. PDEV Image Optimizer automatically uses Imagick first and GD as a fallback.', 'pdev-image-optimizer' ) . '</p></div></section>';
		$delivery_confirmed = $this->deliveryConfirmedWorking();

		// The main panel stays readable: only a one-line "delivery works" note
		// when everything is healthy, or the failing checks when it is not. The
		// full diagnostic Overview lives at the top of System status.
		$this->renderOverview( $settings, $conflicts, $delivery_confirmed, 'compact' );
		$this->renderConflictBlocks( $conflicts, $delivery_confirmed, false );

		echo '<form id="pdev-image-optimizer-settings-form" class="pdev-image-optimizer-settings-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
		wp_nonce_field( 'pdev_image_optimizer_save_settings' );
		echo '<input type="hidden" name="action" value="pdev_image_optimizer_save_settings">';
		echo '<section class="pdev-image-optimizer-card">';
		$this->formatField( $settings );
		$this->toggleField( $settings );
		if ( $this->canManageShared() ) {
			$this->themeImagesField( $settings );
		}
		$this->sourcesField( $settings );
		$this->qualityField( $settings );
		$this->speedField( $settings );
		echo '</section>';
		echo '<section class="pdev-image-optimizer-page-heading"><div><h2>' . esc_html__( 'Uninstall', 'pdev-image-optimizer' ) . '</h2><p>' . esc_html__( 'Decide what happens to the generated files when the plugin is removed.', 'pdev-image-optimizer' ) . '</p></div></section>';
		echo '<section class="pdev-image-optimizer-card">';
		$this->uninstallField( $settings );
		echo '</section>';
		echo '<div class="pdev-image-optimizer-alert is-warning pdev-image-optimizer-settings-reoptimization" data-pdev-image-optimizer-settings-reoptimization' . ( $reoptimization_required ? ' data-pdev-image-optimizer-reoptimization-required' : ' hidden' ) . '><span class="dashicons dashicons-update"></span><div class="pdev-image-optimizer-settings-reoptimization-copy"><strong>' . esc_html__(
			'These changes require optimization',
			'pdev-image-optimizer'
		) . '</strong><p>' . esc_html__( 'Save the new settings and optimize existing media so the generated files use the selected format and quality.', 'pdev-image-optimizer' ) . '</p></div><button class="button button-primary" type="submit" name="optimize_after_save" value="1">' . esc_html__(
			'Save and optimize now',
			'pdev-image-optimizer'
		) . '</button></div>';
		echo '<div class="pdev-image-optimizer-save-bar"><span data-pdev-image-optimizer-dirty>' . esc_html__( 'No unsaved changes', 'pdev-image-optimizer' ) . '</span><button id="pdev-image-optimizer-save-settings" class="button button-primary button-hero" type="submit">' . esc_html__( 'Save settings', 'pdev-image-optimizer' ) . '</button></div>';
		echo '</form>';
	}

	/**
	 * The diagnostic Overview. In 'full' mode (System status) it renders the
	 * encoder panel and every installation check. In 'compact' mode (the main
	 * Settings panel) a healthy result collapses to a single green line and a
	 * problem shows only the failing checks.
	 *
	 * @param array<string,mixed> $settings
	 * @param array<string,mixed> $conflicts
	 * @param bool                $delivery_confirmed Whether the last live delivery test for the current settings passed.
	 * @param string              $mode 'full' or 'compact'.
	 */
	private function renderOverview( array $settings, array $conflicts, bool $delivery_confirmed = false, string $mode = 'full' ): void {
		$capabilities     = $this->converter->capabilities();
		$selected_format  = (string) $settings['output_format'];
		$selected_label   = strtoupper( $selected_format );
		$selected_drivers = array();
		$wordpress_ready  = version_compare( get_bloginfo( 'version' ), '6.4', '>=' );
		$php_ready        = version_compare( PHP_VERSION, '8.1', '>=' );
		$sources_ready    = ! empty( $settings['source_formats'] );
		$uploads_ready    = false;
		$temporary_ready  = false;
		$filesystem_error = false;

		foreach ( $capabilities as $driver => $formats ) {
			if ( ! empty( $formats[ $selected_format ] ) ) {
				$selected_drivers[] = $driver;
			}
		}

		$upload         = wp_upload_dir();
		$uploads_path   = empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ? wp_normalize_path( (string) $upload['basedir'] ) : '';
		$temporary_path = wp_normalize_path( get_temp_dir() );
		try {
			$filesystem      = Filesystem::instance();
			$uploads_ready   = '' !== $uploads_path && $filesystem->is_dir( $uploads_path ) && $filesystem->is_writable( $uploads_path );
			$temporary_ready = '' !== $temporary_path && $filesystem->is_dir( $temporary_path ) && $filesystem->is_writable( $temporary_path );
		} catch ( \Throwable $exception ) {
			$filesystem_error = true;
			ErrorLog::recordThrowable( $exception, 'overview_filesystem_check_failed' );
		}

		$encoder_ready    = array() !== $selected_drivers;
		$rules            = new ApacheRules();
		$status_url       = add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => 'status',
			),
			admin_url( 'tools.php' )
		);
		$settings_url     = add_query_arg( 'page', self::SLUG, admin_url( 'tools.php' ) );
		$delivery_test    = ( new DeliveryTest() )->current();
		$delivery_code    = 'verification_failed';
		$delivery_type    = 'error';
		$delivery_text    = __( 'PDEV Image Optimizer could not read or verify the delivery configuration. Open System status and check Delivery and Recent plugin errors. Also verify that the uploads .htaccess file can be read by PHP.', 'pdev-image-optimizer' );
		$delivery_actions = array(
			array(
				'type'  => 'link',
				'label' => __( 'Open System status', 'pdev-image-optimizer' ),
				'url'   => $status_url,
			),
		);

		try {
			$delivery_code = $rules->statusCode();
			switch ( $delivery_code ) {
				case 'nginx':
					$delivery_type    = 'warning';
					$delivery_text    = __( 'Nginx requires manual configuration. Open System status, copy the generated blocks into the appropriate http and server contexts, reload Nginx, then run the delivery test.', 'pdev-image-optimizer' );
					$delivery_actions = array(
						array(
							'type'  => 'link',
							'label' => __( 'Open Nginx configuration', 'pdev-image-optimizer' ),
							'url'   => $status_url . '#pdev-image-optimizer-nginx-configuration',
						),
						$this->deliveryTestAction(),
					);
					break;
				case 'apache_rules_missing':
					$delivery_text    = __( 'Apache delivery rules are missing. Click Save settings below to create the PDEV Image Optimizer rules in the uploads .htaccess file. If this message remains visible, check whether the file is writable or contact your hosting provider.', 'pdev-image-optimizer' );
					$delivery_actions = array( $this->saveSettingsAction() );
					break;
				case 'root_rules_conflict':
					$delivery_type    = 'warning';
					$delivery_text    = __( 'The site root .htaccess file has rewrite rules for the uploads or theme folder, for example from a media protection plugin. PIO rules in that folder would disable them, so they belong at the end of the root file, but PIO could not write to it (the file is read-only or shared by a multisite network). Open System status, copy the Apache rules to the end of the site root .htaccess file, then run the delivery test.', 'pdev-image-optimizer' );
					$delivery_actions = array(
						array(
							'type'  => 'link',
							'label' => __( 'Open Apache configuration', 'pdev-image-optimizer' ),
							'url'   => $status_url . '#pdev-image-optimizer-apache-configuration',
						),
						$this->deliveryTestAction(),
					);
					break;
				case 'theme_rules_missing':
					$delivery_text    = __( 'Delivery rules for active theme images are missing. Click Save settings to create the PDEV Image Optimizer block in the active theme .htaccess file. If this message remains visible, check whether the theme directory is writable.', 'pdev-image-optimizer' );
					$delivery_actions = array( $this->saveSettingsAction() );
					break;
				default:
					$delivery_type    = 'ready';
					$delivery_text    = __( 'Apache delivery rules are in place. Run the live delivery test to confirm that the server applies them.', 'pdev-image-optimizer' );
					$delivery_actions = array( $this->deliveryTestAction() );
					break;
			}
		} catch ( \Throwable $exception ) {
			ErrorLog::recordThrowable( $exception, 'delivery_status_check_failed' );
		}

		if ( null !== $delivery_test && in_array( $delivery_code, array( 'nginx', 'root_rules_conflict', 'apache_rules_active' ), true ) ) {
			$tested_timestamp = strtotime( $delivery_test['tested_at_utc'] );
			$tested_label     = false !== $tested_timestamp
				? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $tested_timestamp )
				: $delivery_test['tested_at_utc'];
			$delivery_type    = $delivery_test['success'] ? 'ready' : 'error';
			$delivery_text    = $delivery_test['success']
				? sprintf(
				/* translators: 1: delivery test result, 2: local test date and time. */
					__( '%1$s Last tested: %2$s.', 'pdev-image-optimizer' ),
					$delivery_test['message'],
					$tested_label
				)
				: sprintf(
				/* translators: 1: delivery test error message, 2: local test date and time. */
					__( 'The last live delivery test failed: %1$s Last tested: %2$s. Review the server configuration, then run the test again.', 'pdev-image-optimizer' ),
					$delivery_test['message'],
					$tested_label
				);
		}

		// A confirmed competing rewrite rule stops being a warning once the live
		// delivery test proves visitors still receive the optimized images; a
		// potential plugin overlap is not cleared that way.
		$conflict_verified = $delivery_confirmed && $conflicts['confirmed_count'] > 0 && empty( $conflicts['potential_count'] );

		$core_ready  = $wordpress_ready && $php_ready && $sources_ready && $uploads_ready && $temporary_ready && $encoder_ready;
		$has_warning = 'ready' !== $delivery_type
			|| ( ! empty( $conflicts['confirmed_count'] ) && ! $delivery_confirmed )
			|| ! empty( $conflicts['potential_count'] );

		if ( ! $core_ready ) {
			$summary_type  = 'error';
			$summary_title = __( 'PDEV Image Optimizer is not ready yet', 'pdev-image-optimizer' );
			$summary_text  = __( 'One or more required checks have failed. Follow the instructions next to each red check below, then reload this page.', 'pdev-image-optimizer' );
		} elseif ( $has_warning ) {
			$summary_type  = 'warning';
			$summary_title = __( 'Images can be converted, but delivery needs configuration', 'pdev-image-optimizer' );
			$summary_text  = sprintf(
			/* translators: 1: selected image format, 2: image processing driver names. */
				__( 'PDEV Image Optimizer can create %1$s images with %2$s, but they may not be served to visitors yet. Follow the Image delivery or Conflicts instructions below.', 'pdev-image-optimizer' ),
				$selected_label,
				implode( ' / ', $selected_drivers )
			);
		} elseif ( $conflict_verified ) {
			// The live delivery test passed, so this is a healthy state shown in
			// green: the leftover competing rule is optional cleanup, not a problem.
			$summary_type  = 'ready';
			$summary_title = __( 'Images are converted and served', 'pdev-image-optimizer' );
			$summary_text  = __( 'A competing WebP or AVIF rewrite rule from another plugin was found, but the live delivery test confirms visitors receive PDEV Image Optimizer’s optimized images. Removing the competing rule under Conflicts is optional.', 'pdev-image-optimizer' );
		} else {
			$summary_type  = 'ready';
			$summary_title = __( 'Ready to optimize images', 'pdev-image-optimizer' );
			$summary_text  = sprintf(
			/* translators: 1: selected image format, 2: image processing driver names. */
				__( 'This installation can create and automatically serve %1$s images using %2$s.', 'pdev-image-optimizer' ),
				$selected_label,
				implode( ' / ', $selected_drivers )
			);
		}

		$compact     = 'compact' === $mode;
		$show_checks = ! $compact || 'ready' !== $summary_type;
		$offer_test  = $compact && $conflicts['confirmed_count'] > 0 && ! $delivery_confirmed;

		echo '<section class="pdev-image-optimizer-overview is-' . esc_attr( $summary_type ) . ( $compact ? ' is-compact' : '' ) . '" aria-labelledby="pdev-image-optimizer-overview-title">';
		echo '<div class="pdev-image-optimizer-overview-summary"><span class="pdev-image-optimizer-overview-summary-icon dashicons ' . esc_attr(
			'ready' === $summary_type ? 'dashicons-yes-alt' : ( 'warning' === $summary_type ? 'dashicons-warning' : 'dashicons-dismiss' )
		) . '" aria-hidden="true"></span><div><h3 id="pdev-image-optimizer-overview-title">' . esc_html__( 'Overview', 'pdev-image-optimizer' ) . '</h3><strong>' . esc_html( $summary_title ) . '</strong><p>' . esc_html( $summary_text );
		if ( $compact ) {
			echo ' <a href="' . esc_url( $status_url ) . '">' . esc_html__( 'Open System status for the full report.', 'pdev-image-optimizer' ) . '</a>';
		}
		echo '</p></div>';
		if ( $offer_test ) {
			echo '<div class="pdev-image-optimizer-overview-summary-action">';
			$this->renderDeliveryTestButton( 'button button-primary button-hero' );
			echo '</div>';
		}
		echo '</div>';

		if ( ! $show_checks ) {
			echo '</section>';
			return;
		}

		echo '<div class="pdev-image-optimizer-overview-grid">';
		if ( ! $compact ) {
			echo '<div class="pdev-image-optimizer-overview-panel"><h4>' . esc_html__( 'Image format support', 'pdev-image-optimizer' ) . '</h4><p>' . esc_html__( 'A working encoder test is performed, not just an extension check.', 'pdev-image-optimizer' ) . '</p><div class="pdev-image-optimizer-capability-list" role="list">';
			$this->renderEncoderCapability( 'Imagick', extension_loaded( 'imagick' ) && class_exists( '\Imagick' ), $capabilities['Imagick'] ?? array(), $selected_format, $encoder_ready );
			$this->renderEncoderCapability( 'GD', extension_loaded( 'gd' ) && function_exists( 'imagecreatetruecolor' ), $capabilities['GD'] ?? array(), $selected_format, $encoder_ready );
			echo '</div></div>';
		}

		echo '<div class="pdev-image-optimizer-overview-panel"><h4>' . esc_html__( 'Installation checks', 'pdev-image-optimizer' ) . '</h4><p>' . esc_html( $compact ? __( 'These checks still need attention.', 'pdev-image-optimizer' ) : __( 'Green checks are ready. Yellow or red checks include the next action.', 'pdev-image-optimizer' ) ) . '</p><div class="pdev-image-optimizer-requirement-list" role="list">';
		$this->overviewRequirement(
			$mode,
			__( 'Selected output format', 'pdev-image-optimizer' ),
			$encoder_ready
				? sprintf(
			/* translators: 1: selected image format, 2: available image driver names. */
					__( '%1$s passed the encoding test with %2$s.', 'pdev-image-optimizer' ),
					$selected_label,
					implode( ' / ', $selected_drivers )
				)
				: sprintf(
			/* translators: %s: selected image format. */
					__( 'Neither Imagick nor GD passed the %s encoding test. Select the other output format below if it is available, or ask your hosting provider to enable the required encoder.', 'pdev-image-optimizer' ),
					$selected_label
				),
			$encoder_ready ? 'ready' : 'error',
			$encoder_ready ? array() : array(
				array(
					'type'  => 'link',
					'label' => __( 'Choose output format', 'pdev-image-optimizer' ),
					'url'   => '#pdev-image-optimizer-output-format',
				),
			)
		);
		$this->overviewRequirement(
			$mode,
			__( 'WordPress', 'pdev-image-optimizer' ),
			$wordpress_ready
				? sprintf(
			/* translators: %s: installed WordPress version. */
					__( 'Version %s is installed and meets the requirement.', 'pdev-image-optimizer' ),
					get_bloginfo( 'version' )
				)
				: sprintf(
			/* translators: %s: installed WordPress version. */
					__( 'WordPress %s is installed, but version 6.4 or newer is required. Create a backup, update WordPress from Dashboard > Updates, then reload this page.', 'pdev-image-optimizer' ),
					get_bloginfo( 'version' )
				),
			$wordpress_ready ? 'ready' : 'error',
			$wordpress_ready ? array() : array(
				array(
					'type'  => 'link',
					'label' => __( 'Open WordPress updates', 'pdev-image-optimizer' ),
					'url'   => admin_url( 'update-core.php' ),
				),
			)
		);
		$this->overviewRequirement(
			$mode,
			__( 'PHP', 'pdev-image-optimizer' ),
			$php_ready
				? sprintf(
			/* translators: %s: installed PHP version. */
					__( 'Version %s is installed and meets the requirement.', 'pdev-image-optimizer' ),
					PHP_VERSION
				)
				: sprintf(
			/* translators: %s: installed PHP version. */
					__( 'PHP %s is installed, but version 8.1 or newer is required. Change the PHP version in your hosting control panel or contact your hosting provider, then reload this page.', 'pdev-image-optimizer' ),
					PHP_VERSION
				),
			$php_ready ? 'ready' : 'error'
		);
		$this->overviewRequirement(
			$mode,
			__( 'Source formats', 'pdev-image-optimizer' ),
			$sources_ready ? __( 'At least one source image format is selected.', 'pdev-image-optimizer' ) : __( 'No source formats are selected. Select at least one format in Source formats below, for example JPEG, then click Save settings.', 'pdev-image-optimizer' ),
			$sources_ready ? 'ready' : 'error',
			$sources_ready ? array() : array(
				array(
					'type'  => 'link',
					'label' => __( 'Choose source formats', 'pdev-image-optimizer' ),
					'url'   => '#pdev-image-optimizer-source-formats',
				),
			)
		);

		if ( $filesystem_error ) {
			$uploads_text = __( 'WordPress could not initialize filesystem access. Check the WordPress filesystem configuration and file ownership, or contact your hosting provider. PDEV Image Optimizer must be able to write files inside wp-content/uploads.', 'pdev-image-optimizer' );
		} elseif ( ! empty( $upload['error'] ) ) {
			$uploads_text = sprintf(
			/* translators: %s: WordPress uploads directory error. */
				__( 'WordPress reported an uploads directory error: %s Check Settings > Media and the server configuration, then reload this page.', 'pdev-image-optimizer' ),
				sanitize_text_field( (string) $upload['error'] )
			);
		} elseif ( $uploads_ready ) {
			$uploads_text = sprintf(
			/* translators: %s: uploads directory path. */
				__( 'The uploads directory is writable: %s', 'pdev-image-optimizer' ),
				$uploads_path
			);
		} else {
			$uploads_text = sprintf(
			/* translators: %s: uploads directory path. */
				__( 'WordPress cannot write to the uploads directory: %s Check its permissions and ownership, or ask your hosting provider to make it writable by PHP.', 'pdev-image-optimizer' ),
				'' !== $uploads_path ? $uploads_path : __( 'path unavailable', 'pdev-image-optimizer' )
			);
		}
		$this->overviewRequirement( $mode, __( 'Uploads directory', 'pdev-image-optimizer' ), $uploads_text, $uploads_ready ? 'ready' : 'error' );

		$temporary_text = $temporary_ready
			? sprintf(
			/* translators: %s: PHP temporary directory path. */
				__( 'The temporary directory is writable: %s', 'pdev-image-optimizer' ),
				$temporary_path
			)
			: sprintf(
			/* translators: %s: PHP temporary directory path. */
				__( 'PHP cannot write to its temporary directory: %s Check upload_tmp_dir and directory permissions, or contact your hosting provider.', 'pdev-image-optimizer' ),
				'' !== $temporary_path ? $temporary_path : __( 'path unavailable', 'pdev-image-optimizer' )
			);
		$this->overviewRequirement( $mode, __( 'Temporary directory', 'pdev-image-optimizer' ), $temporary_text, $temporary_ready ? 'ready' : 'error' );
		$this->overviewRequirement( $mode, __( 'Image delivery', 'pdev-image-optimizer' ), $delivery_text, $delivery_type, $delivery_actions );
		$conflict_count = (int) $conflicts['confirmed_count'] + (int) $conflicts['potential_count'];
		$conflict_type  = ( 0 === $conflict_count || $conflict_verified ) ? 'ready' : 'warning';
		if ( 0 === $conflict_count ) {
			$conflict_text    = __( 'No conflicting image delivery rules or optimization plugins were detected.', 'pdev-image-optimizer' );
			$conflict_actions = array();
		} elseif ( $conflict_verified ) {
			$conflict_text = sprintf(
			/* translators: %d: number of competing rewrite rules found. */
				_n(
					'PDEV Image Optimizer delivery is confirmed working despite %d competing rewrite rule. Removing it is optional cleanup — see the note above.',
					'PDEV Image Optimizer delivery is confirmed working despite %d competing rewrite rules. Removing them is optional cleanup — see the note above.',
					$conflict_count,
					'pdev-image-optimizer'
				),
				$conflict_count
			);
			$conflict_actions = array(
				array(
					'type'  => 'link',
					'label' => __( 'Review competing rules', 'pdev-image-optimizer' ),
					'url'   => '#pdev-image-optimizer-conflict-details',
				),
			);
		} elseif ( ! empty( $conflicts['confirmed_count'] ) ) {
			$conflict_text = sprintf(
			/* translators: %d: number of detected conflicts. */
				_n(
					'%d competing delivery rule was found alongside the PIO rules. PIO delivery still works; remove that rule, or turn off WebP, AVIF, CDN, offload, HTML replacement, or rewrite delivery in the plugin that created it, then run the live delivery test.',
					'%d competing delivery rules were found alongside the PIO rules. PIO delivery still works; remove those rules, or turn off WebP, AVIF, CDN, offload, HTML replacement, or rewrite delivery in the plugins that created them, then run the live delivery test.',
					$conflict_count,
					'pdev-image-optimizer'
				),
				$conflict_count
			);
			$conflict_actions = array(
				array(
					'type'  => 'link',
					'label' => __( 'Review conflicts', 'pdev-image-optimizer' ),
					'url'   => '#pdev-image-optimizer-conflict-details',
				),
				$this->deliveryTestAction(),
			);
		} else {
			$conflict_text = sprintf(
			/* translators: %d: number of detected potential plugin conflicts. */
				_n(
					'%d active image-related plugin may overlap with PDEV Image Optimizer. Review it below and disable overlapping delivery features. No action is required if it only compresses original images.',
					'%d active image-related plugins may overlap with PDEV Image Optimizer. Review them below and disable overlapping delivery features. No action is required if they only compress original images.',
					$conflict_count,
					'pdev-image-optimizer'
				),
				$conflict_count
			);
			$conflict_actions = array(
				array(
					'type'  => 'link',
					'label' => __( 'Review detected plugins', 'pdev-image-optimizer' ),
					'url'   => '#pdev-image-optimizer-conflict-details',
				),
			);
		}
		$this->overviewRequirement( $mode, __( 'Conflicts', 'pdev-image-optimizer' ), $conflict_text, $conflict_type, $conflict_actions );
		echo '</div></div></div></section>';
	}

	/**
	 * Gate a requirement row: in compact mode only failing checks are shown; in
	 * full mode every check renders.
	 *
	 * @param array<int,array<string,string>> $actions
	 */
	private function overviewRequirement( string $mode, string $label, string $description, string $type, array $actions = array() ): void {
		if ( 'compact' === $mode && 'ready' === $type ) {
			return;
		}

		$this->renderRequirement( $label, $description, $type, $actions );
	}

	/**
	 * The "Test image delivery" admin-post form. `wp_nonce_field()` adds the
	 * `_wp_http_referer` field, so testDelivery() can return the reader to the
	 * tab they ran it from instead of forcing a tab switch.
	 */
	private function renderDeliveryTestButton( string $classes = 'button button-secondary button-small' ): void {
		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
		wp_nonce_field( 'pdev_image_optimizer_test_delivery' );
		echo '<input type="hidden" name="action" value="pdev_image_optimizer_test_delivery">';
		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html__( 'Test image delivery', 'pdev-image-optimizer' ) . '</button>';
		echo '</form>';
	}

	/**
	 * The competing-rule notices. The green "delivery still works" note is only
	 * included on System status ($include_success); the main Settings panel shows
	 * just the actionable problems.
	 *
	 * @param array<string,mixed> $conflicts
	 */
	private function renderConflictBlocks( array $conflicts, bool $delivery_confirmed, bool $include_success ): void {
		if ( $conflicts['confirmed_count'] > 0 && ! $delivery_confirmed ) {
			echo '<div id="pdev-image-optimizer-conflict-details" class="pdev-image-optimizer-alert is-warning"><span class="dashicons dashicons-warning"></span><div><strong>' . esc_html__( 'Competing delivery rules found', 'pdev-image-optimizer' ) . '</strong><p>' . esc_html__(
				'PDEV Image Optimizer delivery rules are active, but another plugin also left WebP or AVIF rewrite rules in a server configuration file, and those rules may take precedence. Remove the ones listed below (or turn delivery off in that plugin if it is still installed), then run the live delivery test to confirm visitors receive the optimized images.',
				'pdev-image-optimizer'
			) . '</p>';
			$this->renderDeliveryTestResult();
			$this->renderConflictItems( $conflicts['confirmed'] );
			echo '</div></div>';
		} elseif ( $conflicts['confirmed_count'] > 0 && $include_success ) {
			$test         = ( new DeliveryTest() )->current();
			$tested_label = null !== $test ? $this->formatTestedAt( $test['tested_at_utc'] ) : '';
			echo '<div id="pdev-image-optimizer-conflict-details" class="pdev-image-optimizer-alert is-success"><span class="dashicons dashicons-yes-alt"></span><div><strong>' . esc_html__( 'Competing rule found — delivery still works', 'pdev-image-optimizer' ) . '</strong><p>' . esc_html(
				sprintf(
					/* translators: %s: local date and time of the last delivery test. */
					__( 'Another plugin left a WebP or AVIF rewrite rule in a server configuration file, but the live delivery test on %s confirmed that visitors receive PDEV Image Optimizer’s optimized images. Removing the competing rule is optional cleanup.', 'pdev-image-optimizer' ),
					$tested_label
				)
			) . '</p><details class="pdev-image-optimizer-conflict-toggle"><summary>' . esc_html__( 'Show which rule to remove', 'pdev-image-optimizer' ) . '</summary>';
			$this->renderConflictItems( $conflicts['confirmed'] );
			echo '</details></div></div>';
		}

		if ( $conflicts['potential_count'] > 0 ) {
			echo '<div' . ( 0 === $conflicts['confirmed_count'] ? ' id="pdev-image-optimizer-conflict-details"' : '' ) . ' class="pdev-image-optimizer-alert is-warning"><span class="dashicons dashicons-info-outline"></span><div><strong>' . esc_html__( 'Potential image plugin conflict', 'pdev-image-optimizer' ) . '</strong><p>' . esc_html__(
				'Active image-related plugins were found. They may be compatible when they only compress images, but overlapping WebP, AVIF, CDN, offload, HTML replacement, or rewrite delivery should be disabled.',
				'pdev-image-optimizer'
			) . '</p>';
			$this->renderConflictItems( $conflicts['potential'] );
			echo '</div></div>';
		}
	}

	/** @param array<string,bool> $formats */
	private function renderEncoderCapability( string $driver, bool $installed, array $formats, string $selected_format, bool $fallback_available ): void {
		$selected_available = ! empty( $formats[ $selected_format ] );
		if ( ! $installed ) {
			$note = $fallback_available
				? __( 'Not installed; another available driver will be used automatically.', 'pdev-image-optimizer' )
				: sprintf(
				/* translators: %s: PHP extension name. */
					__( 'Ask your hosting provider to enable the PHP %s extension.', 'pdev-image-optimizer' ),
					$driver
				);
		} elseif ( ! $selected_available ) {
			$note = $fallback_available
				? sprintf(
				/* translators: %s: selected image format. */
					__( '%s encoding failed; another available driver will be used automatically.', 'pdev-image-optimizer' ),
					strtoupper( $selected_format )
				)
				: ( 'Imagick' === $driver
					? sprintf(
					/* translators: %s: selected image format. */
						__( 'Ask your hosting provider to enable the %s encoder or delegate in ImageMagick.', 'pdev-image-optimizer' ),
						strtoupper( $selected_format )
					)
					: sprintf(
					/* translators: %s: selected image format. */
						__( 'Ask your hosting provider to enable GD with %s encoding support.', 'pdev-image-optimizer' ),
						strtoupper( $selected_format )
					) );
		} else {
			$note = __( 'The selected format passed the encoding test.', 'pdev-image-optimizer' );
		}

		echo '<div class="pdev-image-optimizer-capability" role="listitem"><div><strong>' . esc_html( $driver ) . '</strong><span>' . esc_html( $installed ? __( 'Installed', 'pdev-image-optimizer' ) : __( 'Not installed', 'pdev-image-optimizer' ) ) . '</span><p>' . esc_html( $note ) . '</p></div><div class="pdev-image-optimizer-capability-formats">';
		foreach (
			array(
				'webp' => 'WebP',
				'avif' => 'AVIF',
			) as $format => $label
		) {
			$available   = ! empty( $formats[ $format ] );
			$is_selected = $format === $selected_format;
			if ( $available ) {
				$type   = 'ready';
				$status = $is_selected ? __( 'Available — selected', 'pdev-image-optimizer' ) : __( 'Available', 'pdev-image-optimizer' );
			} elseif ( ! $is_selected ) {
				$type   = 'neutral';
				$status = __( 'Not available — not selected', 'pdev-image-optimizer' );
			} elseif ( $fallback_available ) {
				$type   = 'warning';
				$status = __( 'Unavailable — fallback available', 'pdev-image-optimizer' );
			} else {
				$type   = 'error';
				$status = __( 'Unavailable — selected', 'pdev-image-optimizer' );
			}
			echo '<span class="pdev-image-optimizer-check-badge is-' . esc_attr( $type ) . '"><span class="dashicons ' . esc_attr( $available ? 'dashicons-yes-alt' : ( 'warning' === $type ? 'dashicons-warning' : 'dashicons-no-alt' ) ) . '" aria-hidden="true"></span>' . esc_html( $label . ': ' . $status ) . '</span>';
		}
		echo '</div></div>';
	}

	/** @param array<int,array<string,string>> $actions */
	private function renderRequirement( string $label, string $description, string $type, array $actions = array() ): void {
		$status = 'ready' === $type ? __( 'Ready', 'pdev-image-optimizer' ) : ( 'warning' === $type ? __( 'Review', 'pdev-image-optimizer' ) : __( 'Action required', 'pdev-image-optimizer' ) );
		$icon   = 'ready' === $type ? 'dashicons-yes-alt' : ( 'warning' === $type ? 'dashicons-warning' : 'dashicons-dismiss' );

		echo '<div class="pdev-image-optimizer-requirement is-' . esc_attr( $type ) . '" role="listitem"><span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span><div><strong>' . esc_html( $label ) . '</strong><p>' . esc_html( $description ) . '</p>';
		$this->renderRequirementActions( $actions );
		echo '</div><span class="pdev-image-optimizer-requirement-status">' . esc_html( $status ) . '</span></div>';
	}

	/** @param array<int,array<string,string>> $actions */
	private function renderRequirementActions( array $actions ): void {
		if ( array() === $actions ) {
			return;
		}

		echo '<div class="pdev-image-optimizer-requirement-actions">';
		foreach ( $actions as $action ) {
			if ( 'post' === ( $action['type'] ?? '' ) ) {
				echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post"><input type="hidden" name="action" value="' . esc_attr( $action['action'] ?? '' ) . '">';
				wp_nonce_field( $action['nonce'] ?? '' );
				echo '<button class="button button-secondary button-small" type="submit">' . esc_html( $action['label'] ?? '' ) . '</button></form>';
				continue;
			}

			echo '<a class="button button-secondary button-small" href="' . esc_url( $action['url'] ?? '' ) . '">' . esc_html( $action['label'] ?? '' ) . '</a>';
		}
		echo '</div>';
	}

	/** @return array<string,string> */
	private function deliveryTestAction(): array {
		return array(
			'type'   => 'post',
			'label'  => __( 'Test image delivery', 'pdev-image-optimizer' ),
			'action' => 'pdev_image_optimizer_test_delivery',
			'nonce'  => 'pdev_image_optimizer_test_delivery',
		);
	}

	private function saveSettingsAction(): array {
		return array(
			'type'  => 'link',
			'label' => __( 'Go to Save settings', 'pdev-image-optimizer' ),
			'url'   => '#pdev-image-optimizer-save-settings',
		);
	}

	/**
	 * Whether the Apache upload rules are installed and the most recent live
	 * delivery test for the current settings succeeded. When visitors verifiably
	 * receive the optimized images, a leftover rewrite rule from another plugin
	 * is optional cleanup rather than a blocking warning.
	 */
	private function deliveryConfirmedWorking(): bool {
		try {
			if ( 'apache_rules_active' !== ( new ApacheRules() )->statusCode() ) {
				return false;
			}
		} catch ( \Throwable $exception ) {
			ErrorLog::recordThrowable( $exception, 'delivery_status_check_failed' );
			return false;
		}

		$test = ( new DeliveryTest() )->current();

		return null !== $test && ! empty( $test['success'] );
	}

	private function formatTestedAt( string $tested_at_utc ): string {
		$timestamp = strtotime( $tested_at_utc );

		return false !== $timestamp
			? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp )
			: $tested_at_utc;
	}

	/**
	 * A one-line pass/fail summary of the most recent delivery test, shown next
	 * to the "Test image delivery" button so the reader sees the outcome where
	 * they clicked instead of scrolling to the Image delivery row.
	 */
	private function renderDeliveryTestResult(): void {
		$test = ( new DeliveryTest() )->current();
		if ( null === $test ) {
			return;
		}

		$tested_label = $this->formatTestedAt( $test['tested_at_utc'] );
		if ( ! empty( $test['success'] ) ) {
			echo '<p class="pdev-image-optimizer-delivery-result is-ready"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>' . esc_html(
				sprintf(
					/* translators: %s: local date and time of the last delivery test. */
					__( 'Live delivery test passed on %s — visitors receive the optimized images.', 'pdev-image-optimizer' ),
					$tested_label
				)
			) . '</p>';
			return;
		}

		echo '<p class="pdev-image-optimizer-delivery-result is-error"><span class="dashicons dashicons-warning" aria-hidden="true"></span>' . esc_html(
			sprintf(
				/* translators: 1: local date and time of the last delivery test, 2: failure message. */
				__( 'Live delivery test failed on %1$s: %2$s', 'pdev-image-optimizer' ),
				$tested_label,
				$test['message']
			)
		) . '</p>';
	}

	/** @param array<string,mixed> $settings */
	private function formatField( array $settings ): void {
		echo '<div id="pdev-image-optimizer-output-format" class="pdev-image-optimizer-field"><div><h3>' . esc_html__( 'Output format', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__( 'The selected format will be served when the browser supports it.', 'pdev-image-optimizer' ) . '</p></div><div class="pdev-image-optimizer-segments">';
		foreach (
			array(
				'webp' => 'WebP',
				'avif' => 'AVIF',
			) as $value => $label
		) {
			printf( '<label><input type="radio" name="settings[output_format]" value="%1$s" %2$s><span>%3$s</span></label>', esc_attr( $value ), checked( $settings['output_format'], $value, false ), esc_html( $label ) );
		}
		echo '</div></div>';
	}

	/** @param array<string,mixed> $settings */
	private function toggleField( array $settings ): void {
		echo '<div class="pdev-image-optimizer-field"><div><h3>' . esc_html__( 'Automatic conversion', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'Automatically convert newly uploaded images to the selected format and quality.',
			'pdev-image-optimizer'
		) . '</p></div><label class="pdev-image-optimizer-toggle"><input type="checkbox" name="settings[auto_conversion]" value="1" ' . checked( ! empty( $settings['auto_conversion'] ), true, false ) . '><span></span><em>' . esc_html(
			! empty( $settings['auto_conversion'] ) ? __( 'Enabled', 'pdev-image-optimizer' ) : __( 'Disabled', 'pdev-image-optimizer' )
		) . '</em></label></div>';
	}

	/** @param array<string,mixed> $settings */
	private function themeImagesField( array $settings ): void {
		echo '<div class="pdev-image-optimizer-field"><div><h3>' . esc_html__( 'Active theme images', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'Detect and optimize supported images inside the active theme directory during bulk optimization.',
			'pdev-image-optimizer'
		) . '</p></div><label class="pdev-image-optimizer-toggle"><input type="checkbox" name="settings[optimize_theme_images]" value="1" ' . checked( ! empty( $settings['optimize_theme_images'] ), true, false ) . '><span></span><em>' . esc_html(
			! empty( $settings['optimize_theme_images'] ) ? __( 'Enabled', 'pdev-image-optimizer' ) : __( 'Disabled', 'pdev-image-optimizer' )
		) . '</em></label></div>';
	}

	/** @param array<string,mixed> $settings */
	private function uninstallField( array $settings ): void {
		echo '<div class="pdev-image-optimizer-field"><div><h3>' . esc_html__( 'Delete generated files on uninstall', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'When the plugin is uninstalled, also delete every generated file named like image.jpg.pio.webp or image.jpg.pio.avif in the uploads and active theme folders. Original images and legacy sidecars are never removed. Leave this off to keep the optimized files after uninstalling.',
			'pdev-image-optimizer'
		) . '</p></div><label class="pdev-image-optimizer-toggle"><input type="checkbox" name="settings[delete_generated_on_uninstall]" value="1" ' . checked( ! empty( $settings['delete_generated_on_uninstall'] ), true, false ) . '><span></span><em>' . esc_html(
			! empty( $settings['delete_generated_on_uninstall'] ) ? __( 'Enabled', 'pdev-image-optimizer' ) : __( 'Disabled', 'pdev-image-optimizer' )
		) . '</em></label></div>';
	}

	/** @param array<string,mixed> $settings */
	private function sourcesField( array $settings ): void {
		$options = array(
			'jpeg' => 'JPEG / JPG',
			'png'  => 'PNG',
			'gif'  => __( 'GIF (static)', 'pdev-image-optimizer' ),
			'webp' => 'WebP → AVIF',
		);

		echo '<div id="pdev-image-optimizer-source-formats" class="pdev-image-optimizer-field"><div><h3>' . esc_html__( 'Source formats', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__( 'Only selected image types are converted automatically and in bulk.', 'pdev-image-optimizer' ) . '</p></div><div class="pdev-image-optimizer-check-grid">';
		foreach ( $options as $value => $label ) {
			$disabled = 'webp' === $value && 'webp' === $settings['output_format'];
			printf(
				'<label%1$s><input type="checkbox" name="settings[source_formats][]" value="%2$s" %3$s %4$s><span>%5$s</span></label>',
				'webp' === $value ? ' data-pdev-image-optimizer-webp-source' : '',
				esc_attr( $value ),
				checked( in_array( $value, $settings['source_formats'], true ), true, false ),
				$disabled ? 'disabled' : '',
				esc_html( $label )
			);
		}
		echo '</div></div>';
	}

	/** @param array<string,mixed> $settings */
	private function qualityField( array $settings ): void {
		printf(
			'<div class="pdev-image-optimizer-field"><div><h3>%1$s</h3><p>%2$s</p></div><div class="pdev-image-optimizer-range"><input type="range" name="settings[quality]" min="1" max="100" value="%3$d" data-pdev-image-optimizer-quality><output data-pdev-image-optimizer-quality-output>%3$d%%</output></div></div>',
			esc_html__( 'Conversion quality', 'pdev-image-optimizer' ),
			esc_html__( '75% is a good balance between visual quality and file size.', 'pdev-image-optimizer' ),
			(int) $settings['quality']
		);
	}

	/** @param array<string,mixed> $settings */
	private function speedField( array $settings ): void {
		$options = array(
			'conservative' => array(
				__( 'Conservative', 'pdev-image-optimizer' ),
				__( 'One or two images per request with longer pauses. Use it if your host times out or kills the optimization.', 'pdev-image-optimizer' ),
			),
			'balanced'     => array(
				__( 'Balanced', 'pdev-image-optimizer' ),
				__( 'Speeds up while the server keeps up and backs off automatically when a batch runs long or memory gets tight. Recommended.', 'pdev-image-optimizer' ),
			),
			'fast'         => array(
				__( 'Fast', 'pdev-image-optimizer' ),
				__( 'Larger batches and very short pauses. Best on a VPS or dedicated server.', 'pdev-image-optimizer' ),
			),
		);
		$current = in_array( (string) $settings['optimization_speed'], Settings::OPTIMIZATION_SPEEDS, true )
			? (string) $settings['optimization_speed']
			: 'balanced';

		echo '<div class="pdev-image-optimizer-field pdev-image-optimizer-field-stacked"><div><h3>' . esc_html__( 'Optimization speed', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'How hard bulk optimization pushes the server. AVIF always converts one image per request regardless of this setting.',
			'pdev-image-optimizer'
		) . '</p></div><div class="pdev-image-optimizer-speed-options">';
		foreach ( $options as $value => $copy ) {
			printf(
				'<label class="pdev-image-optimizer-speed-option"><input type="radio" name="settings[optimization_speed]" value="%1$s" %2$s><span><strong>%3$s</strong><em>%4$s</em></span></label>',
				esc_attr( $value ),
				checked( $current, $value, false ),
				esc_html( $copy[0] ),
				esc_html( $copy[1] )
			);
		}
		echo '</div></div>';
	}

	private function renderLibrary(): void {
		$settings       = Settings::get();
		$auto_start_key = $this->autoStartTransientKey();
		$auto_start     = '1' === get_transient( $auto_start_key );
		if ( $auto_start ) {
			delete_transient( $auto_start_key );
		}

		echo '<section class="pdev-image-optimizer-page-heading"><div><h2>' . esc_html__( 'Optimize media library', 'pdev-image-optimizer' ) . '</h2><p>' . esc_html__( 'Process existing WordPress attachments in small, restartable batches.', 'pdev-image-optimizer' ) . '</p></div></section>';
		if ( get_option( Settings::REOPTIMIZE_OPTION, false ) ) {
			echo '<div class="pdev-image-optimizer-alert is-warning" data-pdev-image-optimizer-reoptimization-notice><span class="dashicons dashicons-update"></span><div><strong>' . esc_html__( 'Images need to be optimized', 'pdev-image-optimizer' ) . '</strong><p>' . esc_html__(
				'The settings or image files have changed, or a full optimization has not finished. Run the optimization below to generate current WebP or AVIF files. Original images are never changed.',
				'pdev-image-optimizer'
			) . '</p></div></div>';
		}
		echo '<section class="pdev-image-optimizer-card pdev-image-optimizer-library" data-pdev-image-optimizer-library' . ( $auto_start ? ' data-pdev-image-optimizer-auto-start' : '' ) . '><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__(
			'Library progress',
			'pdev-image-optimizer'
		) . '</h3><p data-pdev-image-optimizer-library-summary>' . esc_html__( 'Loading image count…', 'pdev-image-optimizer' ) . '</p></div><div class="pdev-image-optimizer-library-actions"><button type="button" class="button button-secondary" data-pdev-image-optimizer-force-all data-confirm="' . esc_attr__( 'Re-optimize every image from scratch? Existing optimized files are replaced and this can take a long time.', 'pdev-image-optimizer' ) . '" disabled>' . esc_html__( 'Force optimize all', 'pdev-image-optimizer' ) . '</button><button type="button" class="button button-secondary" data-pdev-image-optimizer-stop hidden>' . esc_html__( 'Stop optimization', 'pdev-image-optimizer' ) . '</button><button type="button" class="button button-primary button-hero" data-pdev-image-optimizer-start disabled>' . esc_html__( 'Optimize library', 'pdev-image-optimizer' ) . '</button></div></div>';
		echo '<div class="pdev-image-optimizer-progress"><span data-pdev-image-optimizer-progress style="width:0%"></span></div><div class="pdev-image-optimizer-stats"><div><span>' . esc_html__( 'All attachments', 'pdev-image-optimizer' ) . '</span><strong data-pdev-image-optimizer-total>0</strong></div><div><span>' . esc_html__(
			'Optimized',
			'pdev-image-optimizer'
		) . '</span><strong data-pdev-image-optimizer-optimized>0</strong></div><div><span>' . esc_html__( 'Waiting', 'pdev-image-optimizer' ) . '</span><strong data-pdev-image-optimizer-pending>0</strong></div><div><span>' . esc_html__(
			'Errors in latest run',
			'pdev-image-optimizer'
		) . '</span><strong data-pdev-image-optimizer-errors>0</strong></div></div>';
		echo '<div class="pdev-image-optimizer-log" data-pdev-image-optimizer-log hidden></div>';
		echo '<div class="pdev-image-optimizer-error-tools" data-pdev-image-optimizer-error-tools hidden><button type="button" class="pdev-image-optimizer-error-toggle" data-pdev-image-optimizer-error-toggle data-show-label="' . esc_attr__( 'Show errors', 'pdev-image-optimizer' ) . '" data-hide-label="' . esc_attr__(
			'Hide errors',
			'pdev-image-optimizer'
		) . '" aria-expanded="false" aria-controls="pdev-image-optimizer-error-log">' . esc_html__( 'Show errors', 'pdev-image-optimizer' ) . '</button></div>';
		echo '<div id="pdev-image-optimizer-error-log" class="pdev-image-optimizer-error-log" data-pdev-image-optimizer-error-log hidden><ol></ol><div class="pdev-image-optimizer-error-actions"><button type="button" class="button button-secondary" data-pdev-image-optimizer-retry-errors hidden>' . esc_html__(
			'Retry failed images',
			'pdev-image-optimizer'
		) . '</button></div></div></section>';

		if ( $settings['optimize_theme_images'] && $this->canManageShared() ) {
			echo '<section class="pdev-image-optimizer-card pdev-image-optimizer-theme-library" data-pdev-image-optimizer-theme-library><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Active theme images', 'pdev-image-optimizer' ) . '</h3><p data-pdev-image-optimizer-theme-summary>' . esc_html__(
				'Scanning the active theme directory…',
				'pdev-image-optimizer'
			) . '</p></div></div>';
			echo '<div class="pdev-image-optimizer-stats pdev-image-optimizer-stats-three"><div><span>' . esc_html__( 'Detected images', 'pdev-image-optimizer' ) . '</span><strong data-pdev-image-optimizer-theme-total>0</strong></div><div><span>' . esc_html__(
				'Optimized',
				'pdev-image-optimizer'
			) . '</span><strong data-pdev-image-optimizer-theme-optimized>0</strong></div><div><span>' . esc_html__( 'Waiting', 'pdev-image-optimizer' ) . '</span><strong data-pdev-image-optimizer-theme-pending>0</strong></div></div></section>';
		}

		echo '<section class="pdev-image-optimizer-card pdev-image-optimizer-storage" data-pdev-image-optimizer-storage><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Storage savings', 'pdev-image-optimizer' ) . '</h3><p data-pdev-image-optimizer-storage-summary>' . esc_html__(
			'Complete a Media Library optimization to calculate file-size statistics.',
			'pdev-image-optimizer'
		) . '</p></div></div>';
		echo '<div class="pdev-image-optimizer-stats"><div><span>' . esc_html__( 'Source files', 'pdev-image-optimizer' ) . '</span><strong data-pdev-image-optimizer-storage-source>&mdash;</strong></div><div><span>' . esc_html__(
			'Optimized files',
			'pdev-image-optimizer'
		) . '</span><strong data-pdev-image-optimizer-storage-optimized>&mdash;</strong></div><div><span>' . esc_html__( 'Estimated transfer reduction', 'pdev-image-optimizer' ) . '</span><strong data-pdev-image-optimizer-storage-reduction>&mdash;</strong></div><div><span>' . esc_html__(
			'Average reduction',
			'pdev-image-optimizer'
		) . '</span><strong data-pdev-image-optimizer-storage-percent>&mdash;</strong></div></div>';
		echo '<p class="pdev-image-optimizer-storage-details" data-pdev-image-optimizer-storage-details>' . esc_html__( 'Original files are preserved. Generated sidecars use additional server storage while reducing the file size sent to compatible browsers.', 'pdev-image-optimizer' ) . '</p></section>';
	}

	private function autoStartTransientKey(): string {
		return self::AUTO_START_TRANSIENT_PREFIX . get_current_user_id();
	}

	private function renderThumbnails(): void {
		$optimization_required = (bool) get_option( Settings::REOPTIMIZE_OPTION, false );

		echo '<div data-pdev-image-optimizer-thumbnails>';
		echo '<section class="pdev-image-optimizer-page-heading"><div><h2>' . esc_html__( 'Thumbnail tools', 'pdev-image-optimizer' ) . '</h2><p>' . esc_html__( 'Find missing and obsolete WordPress image sizes, then repair or rebuild them in small batches.', 'pdev-image-optimizer' ) . '</p></div></section>';

		echo '<section class="pdev-image-optimizer-card pdev-image-optimizer-thumbnail-report">';
		echo '<div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Thumbnail scan', 'pdev-image-optimizer' ) . '</h3><p data-pdev-thumbnail-summary>' . esc_html__( 'Loading image count…', 'pdev-image-optimizer' ) . '</p></div><button type="button" class="button button-primary" data-pdev-thumbnail-action="scan" disabled>' . esc_html__(
			'Scan thumbnails',
			'pdev-image-optimizer'
		) . '</button></div>';
		echo '<div class="pdev-image-optimizer-progress"><span data-pdev-thumbnail-progress style="width:0%"></span></div>';
		echo '<div class="pdev-image-optimizer-stats pdev-image-optimizer-thumbnail-stats">';
		echo '<div><span>' . esc_html__( 'Image attachments', 'pdev-image-optimizer' ) . '</span><strong data-pdev-thumbnail-total>0</strong></div>';
		echo '<div><span>' . esc_html__( 'Scanned', 'pdev-image-optimizer' ) . '</span><strong data-pdev-thumbnail-scanned>0</strong></div>';
		echo '<div><span>' . esc_html__( 'Missing thumbnails', 'pdev-image-optimizer' ) . '</span><strong data-pdev-thumbnail-missing>0</strong><small data-pdev-thumbnail-missing-attachments>0 ' . esc_html__( 'attachments', 'pdev-image-optimizer' ) . '</small></div>';
		echo '<div><span>' . esc_html__( 'Obsolete thumbnails', 'pdev-image-optimizer' ) . '</span><strong data-pdev-thumbnail-obsolete>0</strong><small data-pdev-thumbnail-obsolete-attachments>0 ' . esc_html__( 'attachments', 'pdev-image-optimizer' ) . '</small></div>';
		echo '<div><span>' . esc_html__( 'Errors', 'pdev-image-optimizer' ) . '</span><strong data-pdev-thumbnail-errors>0</strong></div>';
		echo '</div>';
		echo '<div class="pdev-image-optimizer-log" data-pdev-thumbnail-log hidden></div>';
		echo '</section>';

		echo '<div class="pdev-image-optimizer-thumbnail-actions">';
		echo '<section class="pdev-image-optimizer-card"><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Generate missing thumbnails', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'Create only image sizes that are currently registered in WordPress but missing from attachment metadata.',
			'pdev-image-optimizer'
		) . '</p></div><button type="button" class="button button-secondary" data-pdev-thumbnail-action="missing" disabled>' . esc_html__( 'Generate missing', 'pdev-image-optimizer' ) . '</button></div></section>';
		echo '<section class="pdev-image-optimizer-card"><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Force regenerate all thumbnails', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'Rebuild every registered size and remove old thumbnail files no longer present in attachment metadata.',
			'pdev-image-optimizer'
		) . '</p></div><button type="button" class="button button-secondary" data-pdev-thumbnail-action="force" data-confirm="' . esc_attr__( 'Regenerating all thumbnails can take a long time and will replace existing generated image sizes. Continue?', 'pdev-image-optimizer' ) . '" disabled>' . esc_html__(
			'Force regenerate',
			'pdev-image-optimizer'
		) . '</button></div></section>';
		echo '</div>';

		echo '<div class="pdev-image-optimizer-alert is-warning pdev-image-optimizer-settings-reoptimization pdev-image-optimizer-thumbnail-optimization" data-pdev-thumbnail-optimization-required' . ( $optimization_required ? '' : ' hidden' ) . '><span class="dashicons dashicons-update"></span><div class="pdev-image-optimizer-settings-reoptimization-copy"><strong>' . esc_html__(
			'Thumbnail optimization is required',
			'pdev-image-optimizer'
		) . '</strong><p>' . esc_html__( 'Thumbnail files changed and their previous WebP or AVIF sidecars were removed. Run Media Library optimization to generate current optimized files.', 'pdev-image-optimizer' ) . '</p></div><a class="button button-primary" href="' . esc_url(
			add_query_arg(
				array(
					'page' => self::SLUG,
					'tab'  => 'library',
				),
				admin_url( 'tools.php' )
			)
		) . '">' . esc_html__( 'Open Media Library optimizer', 'pdev-image-optimizer' ) . '</a></div>';
		echo '<div class="pdev-image-optimizer-alert is-warning pdev-image-optimizer-thumbnail-note"><span class="dashicons dashicons-info-outline"></span><div><strong>' . esc_html__( 'Original images are preserved', 'pdev-image-optimizer' ) . '</strong><p>' . esc_html__(
			'Thumbnail regeneration only manages generated WordPress image sizes. It does not convert images to WebP or AVIF.',
			'pdev-image-optimizer'
		) . '</p></div></div>';
		echo '</div>';
	}

	private function renderCleanup(): void {
		echo '<section class="pdev-image-optimizer-card pdev-image-optimizer-cleanup" data-pdev-image-optimizer-cleanup>';
		echo '<div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Optimized file cleanup', 'pdev-image-optimizer' ) . '</h3><p data-pdev-cleanup-summary>' . esc_html__(
			'Scan the uploads and active theme folders for generated optimized files before deciding whether to delete anything.',
			'pdev-image-optimizer'
		) . '</p></div><div class="pdev-image-optimizer-cleanup-actions"><button type="button" class="button button-secondary" data-pdev-cleanup-scan>' . esc_html__( 'Scan obsolete files', 'pdev-image-optimizer' ) . '</button><button type="button" class="button button-secondary" data-pdev-cleanup-scan-all>' . esc_html__(
			'Scan all generated files',
			'pdev-image-optimizer'
		) . '</button><button type="button" class="button button-secondary pdev-image-optimizer-delete" data-pdev-cleanup-delete disabled>' . esc_html__( 'Delete previewed files', 'pdev-image-optimizer' ) . '</button></div></div>';
		echo '<div class="pdev-image-optimizer-progress"><span data-pdev-cleanup-progress style="width:0%"></span></div>';
		echo '<div class="pdev-image-optimizer-stats"><div><span>' . esc_html__( 'Files scanned', 'pdev-image-optimizer' ) . '</span><strong data-pdev-cleanup-scanned>0</strong></div><div><span>' . esc_html__( 'Candidates', 'pdev-image-optimizer' ) . '</span><strong data-pdev-cleanup-candidates>0</strong></div><div><span>' . esc_html__(
			'Preview size',
			'pdev-image-optimizer'
		) . '</span><strong data-pdev-cleanup-bytes>0 B</strong></div><div><span>' . esc_html__( 'Deleted', 'pdev-image-optimizer' ) . '</span><strong data-pdev-cleanup-deleted>0</strong></div></div>';
		echo '<div class="pdev-image-optimizer-cleanup-reasons"><span>' . esc_html__( 'Current format:', 'pdev-image-optimizer' ) . ' <strong data-pdev-cleanup-current>0</strong></span><span>' . esc_html__( 'Missing source:', 'pdev-image-optimizer' ) . ' <strong data-pdev-cleanup-missing>0</strong></span><span>' . esc_html__(
			'Inactive format:',
			'pdev-image-optimizer'
		) . ' <strong data-pdev-cleanup-inactive>0</strong></span><span>' . esc_html__( 'Skipped:', 'pdev-image-optimizer' ) . ' <strong data-pdev-cleanup-skipped>0</strong></span></div>';
		echo '<div class="pdev-image-optimizer-log" data-pdev-cleanup-log hidden></div>';

		echo '<div class="pdev-image-optimizer-cleanup-notes">';
		echo '<div class="pdev-image-optimizer-alert is-info"><span class="dashicons dashicons-filter"></span><div><strong>' . esc_html__( 'Two scan modes', 'pdev-image-optimizer' ) . '</strong>';
		echo '<p><strong>' . esc_html__( 'Scan obsolete files', 'pdev-image-optimizer' ) . '</strong> ' . esc_html__( 'previews only outdated outputs — a format that is no longer selected, or one whose source image is gone.', 'pdev-image-optimizer' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Scan all generated files', 'pdev-image-optimizer' ) . '</strong> ' . esc_html__( 'also previews current outputs; deleting those clears the optimization state so the Media Library and theme are re-optimized on the next run.', 'pdev-image-optimizer' ) . '</p></div></div>';
		echo '<div class="pdev-image-optimizer-alert is-info"><span class="dashicons dashicons-shield"></span><div><strong>' . esc_html__( 'What is protected', 'pdev-image-optimizer' ) . '</strong>';
		echo '<p>' . esc_html__( 'Only files named like image.jpg.pio.webp or image.png.pio.avif inside the uploads or active theme folders are ever deleted. Original images, legacy sidecars, and any file without a source extension before “.pio.” are always excluded.', 'pdev-image-optimizer' ) . '</p></div></div>';
		echo '<div class="pdev-image-optimizer-alert is-info"><span class="dashicons dashicons-info-outline"></span><div><strong>' . esc_html__( 'After uninstalling', 'pdev-image-optimizer' ) . '</strong>';
		echo '<p>' . esc_html__( 'Removing the plugin does not delete the generated files. Run “Scan all generated files” here first, or enable “Delete generated files on uninstall” in Settings.', 'pdev-image-optimizer' ) . '</p></div></div>';
		echo '</div>';

		echo '</section>';
	}

	private function renderCloudflare(): void {
		$config         = new CloudflareConfig();
		$settings       = $config->settings();
		$status         = $config->status();
		$test           = $status['delivery_test'];
		$has_token      = '' !== $config->token();
		$use_constants  = $config->credentialsFromConstants();
		$zone_constant  = $config->zoneFromConstant();
		$token_constant = $config->tokenFromConstant();

		echo '<section class="pdev-image-optimizer-page-heading"><div><h2>' . esc_html__( 'Cloudflare', 'pdev-image-optimizer' ) . '</h2><p>' . esc_html__( 'Configure safe Accept-based image caching and clear stale Cloudflare cache after image changes.', 'pdev-image-optimizer' ) . '</p></div></section>';
		$this->renderCloudflareNotice();

		if ( $status['detected'] && ! $status['shared_cache_safe'] ) {
			if ( $status['purge_only_available'] ) {
				$protection_text = __( 'The API token can purge cache, but the WordPress token preset cannot manage Cache Rules. PIO safely keeps negotiated image responses private. Add Cache Settings: Edit to enable automatic shared caching.', 'pdev-image-optimizer' );
			} elseif ( ! $status['credentials_configured'] ) {
				$protection_text = __( 'No API connection is required. PIO keeps negotiated image responses private so Cloudflare cannot cache the wrong format, while optimized images continue to work normally from your server.', 'pdev-image-optimizer' );
			} else {
				$protection_text = __( 'Automatic Cloudflare configuration is not complete, so PIO keeps negotiated image responses private. Check the connection summary below or disconnect the optional integration.', 'pdev-image-optimizer' );
			}
			$safe_default = $status['purge_only_available'] || ! $status['credentials_configured'];
			echo '<div class="pdev-image-optimizer-alert ' . ( $safe_default ? 'is-info' : 'is-warning' ) . '"><span class="dashicons dashicons-shield"></span><div><strong>' . esc_html__( 'Safe cache fallback is active', 'pdev-image-optimizer' ) . '</strong><p>' . esc_html( $protection_text ) . '</p></div></div>';
		}

		echo '<section class="pdev-image-optimizer-card"><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Cloudflare status', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'The API connection is optional. No credentials or media files are included in diagnostics.',
			'pdev-image-optimizer'
		) . '</p></div></div><dl class="pdev-image-optimizer-details">';
		/* translators: %s: credential storage source, such as wp-config.php or database. */
		$credentials_status = sprintf( __( 'Configured via %s', 'pdev-image-optimizer' ), $status['credentials_source'] );
		$operating_mode     = $status['shared_cache_safe']
			? __( 'Automatic shared caching', 'pdev-image-optimizer' )
			: ( $status['detected'] ? __( 'Safe origin-only mode', 'pdev-image-optimizer' ) : __( 'Local delivery; Cloudflare not detected', 'pdev-image-optimizer' ) );
		$checks             = array(
			__( 'Cloudflare detected', 'pdev-image-optimizer' ) => $status['detected'] ? __( 'Yes', 'pdev-image-optimizer' ) : __( 'Not detected', 'pdev-image-optimizer' ),
			__( 'Operating mode', 'pdev-image-optimizer' ) => $operating_mode,
			__( 'API connection', 'pdev-image-optimizer' ) => $status['credentials_configured'] ? $credentials_status : __( 'Not connected (optional)', 'pdev-image-optimizer' ),
		);
		if ( $status['credentials_configured'] ) {
			$checks[ __( 'API token', 'pdev-image-optimizer' ) ]                = $status['token_verified'] ? __( 'Verified', 'pdev-image-optimizer' ) : __( 'Not verified', 'pdev-image-optimizer' );
			$checks[ __( 'PIO Cache Rule', 'pdev-image-optimizer' ) ]          = $status['cache_rule_configured'] ? __( 'Configured', 'pdev-image-optimizer' ) : __( 'Not configured', 'pdev-image-optimizer' );
			$checks[ __( 'Cache purge access', 'pdev-image-optimizer' ) ]       = $status['purge_only_available'] || $status['last_purge_success'] ? __( 'Available', 'pdev-image-optimizer' ) : __( 'Not verified', 'pdev-image-optimizer' );
			$checks[ __( 'Latest API configuration', 'pdev-image-optimizer' ) ] = $status['last_config_utc'] ? ( $status['cache_rule_configured'] ? __( 'Successful', 'pdev-image-optimizer' ) : __( 'Action required', 'pdev-image-optimizer' ) ) . ' (HTTP ' . $status['last_config_code'] . ') — ' . $status['last_config_utc'] : __( 'Not run', 'pdev-image-optimizer' );
			$checks[ __( 'Configuration summary', 'pdev-image-optimizer' ) ]    = $status['configuration_summary'] ? $status['configuration_summary'] : __( 'Not available', 'pdev-image-optimizer' );
			$checks[ __( 'Latest cache purge', 'pdev-image-optimizer' ) ]       = $status['last_purge_utc'] ? ( $status['last_purge_success'] ? __( 'Successful', 'pdev-image-optimizer' ) : __( 'Failed', 'pdev-image-optimizer' ) ) . ' — ' . $status['last_purge_utc'] : __( 'Not run', 'pdev-image-optimizer' );
		}
		if ( ! empty( $test['available'] ) ) {
			$checks[ __( 'Latest delivery test', 'pdev-image-optimizer' ) ] = ( ! empty( $test['success'] ) ? __( 'Passed', 'pdev-image-optimizer' ) : __( 'Failed', 'pdev-image-optimizer' ) ) . ' — ' . ( $test['tested_at_utc'] ?? '' );
		}
		foreach ( $checks as $label => $value ) {
			printf( '<div><dt>%1$s</dt><dd>%2$s</dd></div>', esc_html( $label ), esc_html( $value ) );
		}
		echo '</dl></section>';

		echo '<form class="pdev-image-optimizer-card pdev-image-optimizer-cloudflare-card" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
		wp_nonce_field( 'pdev_image_optimizer_save_cloudflare' );
		echo '<input type="hidden" name="action" value="pdev_image_optimizer_save_cloudflare">';
		echo '<div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Optional API connection', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'PIO works without an API connection. To enable automatic shared caching and cache purge, create a token in the Cloudflare dashboard, then enter its Zone ID and zone-scoped token with Cache Settings: Edit and Cache Purge: Purge. The standard WordPress preset supports purge only.',
			'pdev-image-optimizer'
		) . '</p></div></div>';
		echo '<div class="pdev-image-optimizer-field"><div><h3>' . esc_html__( 'Zone ID', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__( 'The 32-character Zone ID from the Cloudflare domain overview.', 'pdev-image-optimizer' ) . '</p></div><input class="regular-text" type="text" name="cloudflare_zone_id" value="' . esc_attr(
			$settings['zone_id']
		) . '" maxlength="32" autocomplete="off"' . ( $zone_constant ? ' readonly' : '' ) . '></div>';
		echo '<div class="pdev-image-optimizer-field"><div><h3>' . esc_html__( 'API token', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'Leave blank to keep the currently saved token. The token is never displayed again or exported.',
			'pdev-image-optimizer'
		) . '</p></div><input class="regular-text" type="password" name="cloudflare_api_token" value="" placeholder="' . esc_attr( $has_token ? __( 'Token saved', 'pdev-image-optimizer' ) : __( 'Paste API token', 'pdev-image-optimizer' ) ) . '" autocomplete="new-password"' . ( $token_constant ? ' readonly' : '' ) . '></div>';
		echo '<div class="pdev-image-optimizer-cloudflare-actions"><button type="submit" class="button button-primary"' . ( $status['credentials_configured'] ? ' data-pdev-confirm="' . esc_attr__(
			'This updates the PIO Cache Rule and purges the entire configured zone cache. Other Cache Rules are preserved. Continue?',
			'pdev-image-optimizer'
		) . '"' : '' ) . '>' . esc_html__( 'Save Cloudflare connection', 'pdev-image-optimizer' ) . '</button></div></form>';

		echo '<section class="pdev-image-optimizer-card pdev-image-optimizer-cloudflare-card"><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Compatibility test and cache actions', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'The test requests one existing optimized image with modern and original Accept headers. It stores only response types and cache status.',
			'pdev-image-optimizer'
		) . '</p></div></div><div class="pdev-image-optimizer-cloudflare-actions">';
		$this->cloudflareActionForm( 'pdev_image_optimizer_test_cloudflare', __( 'Run compatibility test', 'pdev-image-optimizer' ) );
		$this->cloudflareActionForm( 'pdev_image_optimizer_purge_cloudflare', __( 'Purge entire Cloudflare cache', 'pdev-image-optimizer' ), ! $status['credentials_configured'], __( 'This removes every cached resource in the configured Cloudflare zone. Continue?', 'pdev-image-optimizer' ) );
		if ( $status['credentials_configured'] ) {
			$this->cloudflareActionForm( 'pdev_image_optimizer_disconnect_cloudflare', __( 'Disconnect integration', 'pdev-image-optimizer' ), $use_constants, __( 'Disconnect Cloudflare integration and restore private-cache protection?', 'pdev-image-optimizer' ) );
		}
		echo '</div>';
		if ( ! empty( $test['available'] ) ) {
			echo '<dl class="pdev-image-optimizer-details">';
			$test_checks = array(
				__( 'Result', 'pdev-image-optimizer' ) => $test['message'] ?? '',
				__( 'Vary: Accept', 'pdev-image-optimizer' ) => ! empty( $test['vary_accept'] ) ? __( 'Present', 'pdev-image-optimizer' ) : __( 'Missing', 'pdev-image-optimizer' ),
				__( 'Modern response', 'pdev-image-optimizer' ) => $test['modern_content_type'] ?? '',
				__( 'Original response', 'pdev-image-optimizer' ) => $test['original_content_type'] ?? '',
				__( 'Modern CF cache status', 'pdev-image-optimizer' ) => $test['modern_cache_status'] ? $test['modern_cache_status'] : __( 'Not returned', 'pdev-image-optimizer' ),
				__( 'Original CF cache status', 'pdev-image-optimizer' ) => $test['original_cache_status'] ? $test['original_cache_status'] : __( 'Not returned', 'pdev-image-optimizer' ),
			);
			foreach ( $test_checks as $label => $value ) {
				printf( '<div><dt>%1$s</dt><dd>%2$s</dd></div>', esc_html( $label ), esc_html( $value ) );
			}
			echo '</dl>';
		}
		echo '</section>';
	}

	private function renderCloudflareNotice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Result of a nonce-protected admin-post action.
		$result   = isset( $_GET['cloudflare_result'] ) ? sanitize_key( wp_unslash( $_GET['cloudflare_result'] ) ) : '';
		$messages = array(
			'configured'              => array( 'success', __( 'The Free-compatible PIO Cache Rule was configured and the zone cache was purged.', 'pdev-image-optimizer' ) ),
			'configured_purge_failed' => array( 'warning', __( 'The PIO Cache Rule was configured, but the cache purge needs attention. Check Cache Purge: Purge permission and the status below.', 'pdev-image-optimizer' ) ),
			'purge_only'              => array( 'warning', __( 'The token is valid and cache purge works, but the WordPress preset does not include Cache Settings: Edit. PIO will continue in safe origin-only mode.', 'pdev-image-optimizer' ) ),
			'saved'                   => array( 'success', __( 'Cloudflare settings were saved.', 'pdev-image-optimizer' ) ),
			'disconnected'            => array( 'success', __( 'Cloudflare integration was disconnected.', 'pdev-image-optimizer' ) ),
			'test_passed'             => array( 'success', __( 'Cloudflare delivery compatibility test passed.', 'pdev-image-optimizer' ) ),
			'purged'                  => array( 'success', __( 'Cloudflare zone cache was purged.', 'pdev-image-optimizer' ) ),
			'invalid_zone'            => array( 'warning', __( 'Enter a valid 32-character Cloudflare Zone ID.', 'pdev-image-optimizer' ) ),
			'configuration_failed'    => array( 'warning', __( 'Cloudflare could not configure the Cache Rule. Make sure the token has Cache Settings: Edit and Cache Purge: Purge permissions for this zone, then review the API response below.', 'pdev-image-optimizer' ) ),
			'test_failed'             => array( 'warning', __( 'The delivery compatibility test failed. Review the response details below.', 'pdev-image-optimizer' ) ),
			'purge_failed'            => array( 'warning', __( 'Cloudflare cache purge failed. Check the API credentials and token permissions.', 'pdev-image-optimizer' ) ),
			'credentials_required'    => array( 'warning', __( 'Cloudflare API credentials are required for cache purge.', 'pdev-image-optimizer' ) ),
			'constants_active'        => array( 'warning', __( 'Cloudflare credentials are defined in wp-config.php and cannot be disconnected from this screen.', 'pdev-image-optimizer' ) ),
		);
		if ( ! isset( $messages[ $result ] ) ) {
			return;
		}

		[$type, $message] = $messages[ $result ];
		echo '<div class="pdev-image-optimizer-alert is-' . esc_attr( $type ) . '"><span class="dashicons dashicons-cloud"></span><div><strong>' . esc_html( $message ) . '</strong></div></div>';
	}

	private function cloudflareActionForm( string $action, string $label, bool $disabled = false, string $confirmation = '' ): void {
		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		echo '<button type="submit" class="button"' . ( $disabled ? ' disabled' : '' ) . ( '' !== $confirmation ? ' data-pdev-confirm="' . esc_attr( $confirmation ) . '"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * The Cloudflare zone and the theme directory are shared by every site in a
	 * network, so only network admins may manage them on multisite.
	 */
	private function canManageShared(): bool {
		return ! is_multisite() || current_user_can( 'manage_network_options' );
	}

	private function checkCloudflareAction( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) || ! $this->canManageShared() ) {
			wp_die( esc_html__( 'You are not allowed to manage Cloudflare integration.', 'pdev-image-optimizer' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( $action );
	}

	private function redirectCloudflare( string $result ): void {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'              => self::SLUG,
					'tab'               => 'cloudflare',
					'cloudflare_result' => sanitize_key( $result ),
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	private function renderStatus(): void {
		$report      = new DiagnosticReport( $this->converter );
		$report_data = $report->data();
		$rules       = new ApacheRules();
		$errors      = $report_data['plugin_errors']['entries'] ?? array();
		$sections    = array(
			__( 'Report and plugin', 'pdev-image-optimizer' ) => array_merge( $report_data['report'], $report_data['plugin'] ),
			__( 'WordPress', 'pdev-image-optimizer' )      => $report_data['wordpress'],
			__( 'Server and PHP', 'pdev-image-optimizer' ) => array(
				'server' => $report_data['server'],
				'php'    => $report_data['php'],
			),
			__( 'Image processing', 'pdev-image-optimizer' ) => $report_data['image_processing'],
			__( 'Plugin settings', 'pdev-image-optimizer' ) => $report_data['settings'],
			__( 'Image delivery', 'pdev-image-optimizer' ) => $report_data['delivery'],
			__( 'Directories', 'pdev-image-optimizer' )    => $report_data['directories'],
			__( 'Optimization', 'pdev-image-optimizer' )   => array(
				'optimization' => $report_data['optimization'],
				'thumbnails'   => $report_data['thumbnails'],
			),
			__( 'Cloudflare', 'pdev-image-optimizer' )     => $report_data['cloudflare'],
			__( 'Conflicts', 'pdev-image-optimizer' )      => $report_data['conflicts'],
		);

		echo '<section class="pdev-image-optimizer-page-heading"><div><h2>' . esc_html__( 'System status', 'pdev-image-optimizer' ) . '</h2><p>' . esc_html__( 'Detailed, read-only diagnostics for WordPress, PHP, image libraries, delivery rules, and plugin operations.', 'pdev-image-optimizer' ) . '</p></div></section>';

		$settings = Settings::get();
		try {
			$conflicts = ( new ImageConflictDetector() )->detect();
		} catch ( \Throwable $exception ) {
			ErrorLog::recordThrowable( $exception, 'overview_conflict_check_failed' );
			$conflicts = array(
				'confirmed_count' => 0,
				'potential_count' => 0,
				'confirmed'       => array(),
				'potential'       => array(),
			);
		}
		$delivery_confirmed = $this->deliveryConfirmedWorking();
		$this->renderOverview( $settings, $conflicts, $delivery_confirmed, 'full' );
		$this->renderConflictBlocks( $conflicts, $delivery_confirmed, true );

		$risky_coders = $report_data['image_processing']['imagick']['risky_coders_allowed'] ?? array();
		if ( ! empty( $risky_coders ) ) {
			echo '<div class="pdev-image-optimizer-alert is-warning"><span class="dashicons dashicons-warning"></span><div><strong>' . esc_html__( 'ImageMagick allows risky coders on this server', 'pdev-image-optimizer' ) . '</strong><p>' . esc_html(
				sprintf(
					/* translators: %s: comma-separated list of ImageMagick coder names. */
					__( 'The ImageMagick security policy does not block: %s. PDEV Image Optimizer only ever opens files with the JPEG, PNG, GIF or WebP decoder, but WordPress and other plugins can still be exposed to the VU#580079 vulnerability. Ask your hosting provider to disable these coders in the ImageMagick policy.xml file.', 'pdev-image-optimizer' ),
					implode( ', ', $risky_coders )
				)
			) . '</p></div></div>';
		}

		if ( ! empty( $report_data['image_processing']['imagick']['policy_time_limit'] ) ) {
			echo '<div class="pdev-image-optimizer-alert is-warning"><span class="dashicons dashicons-warning"></span><div><strong>' . esc_html__( 'Imagick is not used on this server', 'pdev-image-optimizer' ) . '</strong><p>' . esc_html__( 'The ImageMagick 6 policy.xml file sets a time limit. When it expires, ImageMagick saves damaged images without reporting an error, so PDEV Image Optimizer uses GD instead when it is available. To use Imagick, ask your hosting provider to remove the "time" resource limit from policy.xml.', 'pdev-image-optimizer' ) . '</p></div></div>';
		}

		$download_url = admin_url( 'admin-post.php' );
		$nonce        = wp_create_nonce( 'pdev_image_optimizer_download_diagnostic' );
		echo '<section class="pdev-image-optimizer-card pdev-image-optimizer-diagnostic"><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'System report', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'Copy the report or export it when asking for support. It contains technical information only and excludes site URLs, personal data, full server paths, credentials, and media content.',
			'pdev-image-optimizer'
		) . '</p></div><div class="pdev-image-optimizer-diagnostic-actions"><button type="button" class="button" data-pdev-diagnostic-copy data-copied-label="' . esc_attr__( 'Copied', 'pdev-image-optimizer' ) . '">' . esc_html__( 'Copy report', 'pdev-image-optimizer' ) . '</button><a class="button" href="' . esc_url(
			add_query_arg(
				array(
					'action'   => 'pdev_image_optimizer_download_diagnostic',
					'_wpnonce' => $nonce,
				),
				$download_url
			)
		) . '">' . esc_html__(
			'Export JSON',
			'pdev-image-optimizer'
		) . '</a></div></div><textarea class="screen-reader-text" readonly data-pdev-diagnostic-report aria-label="' . esc_attr__( 'Diagnostic report contents', 'pdev-image-optimizer' ) . '">' . esc_textarea( $report->toText() ) . '</textarea><div class="pdev-image-optimizer-diagnostic-sections">';
		foreach ( $sections as $title => $data ) {
			$this->renderDiagnosticSection( $title, is_array( $data ) ? $data : array() );
		}
		echo '</div></section>';

		echo '<section class="pdev-image-optimizer-card pdev-image-optimizer-diagnostic-errors"><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Recent plugin errors', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
			'Only errors from the last 24 hours are shown, up to a maximum of 50 entries. The list is included in copied and exported reports.',
			'pdev-image-optimizer'
		) . '</p></div><span class="pdev-image-optimizer-error-count">' . esc_html( (string) count( $errors ) ) . '</span></div>';
		if ( empty( $errors ) ) {
			echo '<p class="pdev-image-optimizer-diagnostic-empty">' . esc_html__( 'No plugin errors were recorded during the last 24 hours.', 'pdev-image-optimizer' ) . '</p>';
		} else {
			echo '<ol class="pdev-image-optimizer-diagnostic-error-list">';
			foreach ( $errors as $error ) {
				$location = (string) ( $error['component'] ?? 'plugin' );
				if ( ! empty( $error['line'] ) ) {
					$location .= ':' . absint( $error['line'] );
				}
				echo '<li><div><time>' . esc_html( (string) ( $error['timestamp_utc'] ?? '' ) ) . '</time><strong>' . esc_html( strtoupper( (string) ( $error['severity'] ?? 'error' ) ) . ' · ' . (string) ( $error['code'] ?? 'plugin_error' ) ) . '</strong></div><p>' . esc_html( (string) ( $error['message'] ?? '' ) ) . '</p><code>' . esc_html( $location ) . '</code></li>';
			}
			echo '</ol>';
		}
		echo '</section>';

		if ( 'root_rules_conflict' === $rules->statusCode() ) {
			echo '<section id="pdev-image-optimizer-apache-configuration" class="pdev-image-optimizer-card pdev-image-optimizer-nginx"><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Apache configuration', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
				'The site root .htaccess file has its own rewrite rules for the uploads or theme folder. A separate .htaccess in that folder would silently disable them and could expose protected files, so PIO keeps its rules at the end of the root file instead, but it could not write to that file. Add this block at the end of the site root .htaccess file, below every other rule, then run the delivery test.',
				'pdev-image-optimizer'
			) . '</p></div><button type="button" class="button" data-pdev-image-optimizer-copy>' . esc_html__( 'Copy configuration', 'pdev-image-optimizer' ) . '</button></div><pre data-pdev-image-optimizer-nginx>' . esc_html( $rules->rootRules() ) . '</pre></section>';
		}

		if ( $rules->isNginx() ) {
			echo '<section id="pdev-image-optimizer-nginx-configuration" class="pdev-image-optimizer-card pdev-image-optimizer-nginx"><div class="pdev-image-optimizer-card-heading"><div><h3>' . esc_html__( 'Nginx configuration', 'pdev-image-optimizer' ) . '</h3><p>' . esc_html__(
				'Add these blocks to the appropriate http and server contexts, then reload Nginx.',
				'pdev-image-optimizer'
			) . '</p></div><button type="button" class="button" data-pdev-image-optimizer-copy>' . esc_html__( 'Copy configuration', 'pdev-image-optimizer' ) . '</button></div><pre data-pdev-image-optimizer-nginx>' . esc_html( ( new NginxRules() )->generate() ) . '</pre></section>';
		}
	}

	/** @param array<string,mixed> $data */
	private function renderDiagnosticSection( string $title, array $data ): void {
		echo '<section class="pdev-image-optimizer-diagnostic-section"><h4>' . esc_html( $title ) . '</h4><dl class="pdev-image-optimizer-details">';
		foreach ( $this->flattenDiagnosticData( $data ) as $label => $value ) {
			printf( '<div><dt>%s</dt><dd>%s</dd></div>', esc_html( $label ), esc_html( $value ) );
		}
		echo '</dl></section>';
	}

	/** @param array<string,mixed> $data
	 * @return array<string,string>
	 */
	private function flattenDiagnosticData( array $data, string $prefix = '' ): array {
		$rows = array();
		foreach ( $data as $key => $value ) {
			$label = is_int( $key ) ? '#' . ( $key + 1 ) : ucwords( str_replace( '_', ' ', (string) $key ) );
			$label = '' !== $prefix ? $prefix . ' · ' . $label : $label;
			if ( is_array( $value ) ) {
				if ( array() === $value ) {
					$rows[ $label ] = __( 'None', 'pdev-image-optimizer' );
					continue;
				}
				$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
				if ( $is_list && count( array_filter( $value, static fn( $item ): bool => is_scalar( $item ) || null === $item ) ) === count( $value ) ) {
					$rows[ $label ] = implode( ', ', array_map( static fn( $item ): string => null === $item ? 'null' : (string) $item, $value ) );
					continue;
				}
				$rows += $this->flattenDiagnosticData( $value, $label );
				continue;
			}
			if ( is_bool( $value ) ) {
				$rows[ $label ] = $value ? __( 'Yes', 'pdev-image-optimizer' ) : __( 'No', 'pdev-image-optimizer' );
			} elseif ( null === $value || '' === $value ) {
				$rows[ $label ] = __( 'Not available', 'pdev-image-optimizer' );
			} else {
				$rows[ $label ] = (string) $value;
			}
		}

		return $rows;
	}

	private function yesNo( bool $value ): string {
		return $value ? __( 'Available', 'pdev-image-optimizer' ) : __( 'Unavailable', 'pdev-image-optimizer' );
	}

	/** @param array<int,array<string,string>> $items */
	private function renderConflictItems( array $items ): void {
		echo '<ul class="pdev-image-optimizer-conflicts">';
		foreach ( $items as $item ) {
			echo '<li><strong>' . esc_html( $item['name'] ?? '' ) . '</strong> &mdash; ' . esc_html( $item['reason'] ?? '' );

			$marker = isset( $item['marker'] ) ? (string) $item['marker'] : '';
			if ( 'stale' === ( $item['state'] ?? '' ) && '' !== $marker ) {
				printf(
					' %s <code>%s</code> &hellip; <code>%s</code>',
					esc_html__( 'Remove the block:', 'pdev-image-optimizer' ),
					esc_html( $marker ),
					esc_html( str_replace( '# BEGIN ', '# END ', $marker ) )
				);
			}

			echo ' <span>(' . esc_html( $item['source'] ?? '' ) . ')</span></li>';
		}
		echo '</ul>';
	}
}
