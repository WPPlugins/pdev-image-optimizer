<?php
/**
 * Removes data and delivery rules created by PDEV Image Optimizer.
 *
 * @package PDEVImageOptimizer
 */

defined( 'ABSPATH' ) || exit;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/** Removes one site's data, honouring that site's own choice about generated files. */
function pdev_image_optimizer_uninstall_site( int $pdev_image_optimizer_deadline ): void {
	global $wpdb, $wp_filesystem;

	$pdev_image_optimizer_settings         = get_option( 'pdev_image_optimizer_settings', array() );
	$pdev_image_optimizer_delete_generated = is_array( $pdev_image_optimizer_settings )
		&& ! empty( $pdev_image_optimizer_settings['delete_generated_on_uninstall'] );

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
	delete_option( 'pdev_image_optimizer_sidecar_upgrade' );
	delete_option( 'pdev_image_optimizer_sidecar_index_dropped' );
	delete_option( 'pdev_image_optimizer_cleanup_job' );
	delete_option( 'pdev_image_optimizer_cleanup_progress' );
	delete_option( 'pdev_image_optimizer_rules_version' );
	delete_option( 'pdev_image_optimizer_repair_notice_done' );
	delete_transient( 'pdevio_theme_status' );
	delete_option( 'pdev_image_optimizer_cloudflare_settings' );
	delete_option( 'pdev_image_optimizer_cloudflare_token' );
	delete_option( 'pdev_image_optimizer_cloudflare_status' );
	delete_post_meta_by_key( '_pdev_image_optimizer_optimized_signature' );

	/*
	 * Generated files are kept unless the operator opted in. Deletion is time-boxed
	 * and touches only files named like image.jpg.pio.webp, or temporary files of an
	 * interrupted conversion, inside the uploads or active theme folders, never
	 * originals or files without a source extension.
	 */
	if ( $pdev_image_optimizer_delete_generated ) {
		$pdev_image_optimizer_upload   = wp_upload_dir();
		$pdev_image_optimizer_roots    = array_filter(
			array(
				! empty( $pdev_image_optimizer_upload['basedir'] ) ? (string) $pdev_image_optimizer_upload['basedir'] : '',
				(string) get_stylesheet_directory(),
			),
			static function ( $pdev_image_optimizer_dir ): bool {
				return '' !== $pdev_image_optimizer_dir && is_dir( $pdev_image_optimizer_dir );
			}
		);

		// The main site's uploads hold every other site's files under sites/.
		$pdev_image_optimizer_subsites = is_multisite() && is_main_site() && ! empty( $pdev_image_optimizer_upload['basedir'] )
			? wp_normalize_path( trailingslashit( (string) $pdev_image_optimizer_upload['basedir'] ) . 'sites' )
			: '';

		foreach ( array_unique( $pdev_image_optimizer_roots ) as $pdev_image_optimizer_root ) {
			try {
				$pdev_image_optimizer_iterator = new RecursiveIteratorIterator(
					new RecursiveCallbackFilterIterator(
						new RecursiveDirectoryIterator( $pdev_image_optimizer_root, FilesystemIterator::SKIP_DOTS ),
						static function ( SplFileInfo $pdev_image_optimizer_item ) use ( $pdev_image_optimizer_subsites ): bool {
							return wp_normalize_path( $pdev_image_optimizer_item->getPathname() ) !== $pdev_image_optimizer_subsites;
						}
					),
					RecursiveIteratorIterator::LEAVES_ONLY,
					RecursiveIteratorIterator::CATCH_GET_CHILD
				);

				foreach ( $pdev_image_optimizer_iterator as $pdev_image_optimizer_file ) {
					if ( time() >= $pdev_image_optimizer_deadline ) {
						break 2;
					}
					if ( ! $pdev_image_optimizer_file instanceof SplFileInfo || ! $pdev_image_optimizer_file->isFile() ) {
						continue;
					}
					if ( preg_match( '/\.(jpe?g|png|gif|webp)\.(pio\.(webp|avif)|pio-[a-z0-9]{6}\.tmp)$/iD', $pdev_image_optimizer_file->getPathname() ) ) {
						wp_delete_file( $pdev_image_optimizer_file->getPathname() );
					}
				}
			} catch ( \Throwable $pdev_image_optimizer_e ) {
				continue;
			}
		}
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time removal of a table earlier versions created.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'pdev_image_optimizer_sidecars' );

	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	if ( ! WP_Filesystem() || ! $wp_filesystem instanceof WP_Filesystem_Base ) {
		return;
	}

	$pdev_image_optimizer_upload      = wp_upload_dir();
	$pdev_image_optimizer_directories = array_filter(
		array(
			! empty( $pdev_image_optimizer_upload['basedir'] ) ? (string) $pdev_image_optimizer_upload['basedir'] : '',
			get_stylesheet_directory(),
			// The block moves to the site root .htaccess when root rules guard uploads; a network shares that file.
			is_multisite() ? '' : get_home_path(),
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
}

$pdev_image_optimizer_deadline = time() + 15;
if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $pdev_image_optimizer_site_id ) {
		switch_to_blog( (int) $pdev_image_optimizer_site_id );
		pdev_image_optimizer_uninstall_site( $pdev_image_optimizer_deadline );
		restore_current_blog();
	}
} else {
	pdev_image_optimizer_uninstall_site( $pdev_image_optimizer_deadline );
}
