<?php

namespace PDEV\ImageOptimizer\Diagnostics;

use PDEV\ImageOptimizer\Cloudflare\CloudflareConfig;
use PDEV\ImageOptimizer\Conflicts\ImageConflictDetector;
use PDEV\ImageOptimizer\Conversion\Converter;
use PDEV\ImageOptimizer\Conversion\ImagickDriver;
use PDEV\ImageOptimizer\Conversion\ThemeImages;
use PDEV\ImageOptimizer\Delivery\ApacheRules;
use PDEV\ImageOptimizer\Delivery\DeliveryTest;
use PDEV\ImageOptimizer\Failures\FailureStore;
use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Optimization\OptimizationJob;
use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Storage\StorageStats;
use PDEV\ImageOptimizer\Thumbnails\ThumbnailReport;

final class DiagnosticReport {

	private Converter $converter;
	/** @var array<string,mixed>|null */
	private ?array $cached_data = null;

	public function __construct( Converter $converter ) {
		$this->converter = $converter;
	}

	/** @return array<string,mixed> */
	public function data(): array {
		if ( null !== $this->cached_data ) {
			return $this->cached_data;
		}

		$settings            = Settings::get();
		$capabilities        = $this->converter->capabilities();
		$rules               = new ApacheRules();
		$rewrite_status_code = $rules->statusCode();
		$upload              = wp_upload_dir();
		$theme               = ( new ThemeImages( $this->converter ) )->status();
		$failures            = ( new FailureStore() )->summary();
		$thumbnail           = ThumbnailReport::get();
		$plugin_errors       = ErrorLog::entries();
		$filesystem          = Filesystem::instance();
		$conflicts           = ( new ImageConflictDetector() )->detect();
		$storage             = ( new StorageStats() )->current();
		$cloudflare          = ( new CloudflareConfig() )->status();
		$optimization_job    = ( new OptimizationJob() )->current();
		$delivery_test       = ( new DeliveryTest() )->current();
		$theme_data          = wp_get_theme();
		$plugins             = $this->pluginData();
		$uploads_dir         = empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ? (string) $upload['basedir'] : '';
		$uploads_rules       = '' !== $uploads_dir ? trailingslashit( $uploads_dir ) . '.htaccess' : '';
		$theme_directory     = (string) $theme['directory'];
		$theme_rules         = trailingslashit( $theme_directory ) . '.htaccess';

		$this->cached_data = array(
			'report'           => array(
				'generated_at_utc' => gmdate( 'c' ),
				'error_window'     => ErrorLog::retentionHours() . ' hours / maximum ' . ErrorLog::retainedLimit() . ' entries',
				'privacy'          => 'No site URL, personal data, full server paths, credentials, or media content is included.',
			),
			'plugin'           => array(
				'name'                  => 'PDEV Image Optimizer',
				'version'               => PDEV_IMAGE_OPTIMIZER_VERSION,
				'reoptimization_needed' => (bool) get_option( Settings::REOPTIMIZE_OPTION, false ),
				'filesystem_method'     => get_filesystem_method(),
			),
			'wordpress'        => array(
				'wordpress_version' => get_bloginfo( 'version' ),
				'environment_type'  => wp_get_environment_type(),
				'locale'            => get_locale(),
				'timezone'          => wp_timezone_string(),
				'multisite'         => is_multisite(),
				'cron_disabled'     => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'debug_mode'        => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'cache_enabled'     => defined( 'WP_CACHE' ) && WP_CACHE,
				'memory_limit'      => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : 'not defined',
				'max_memory_limit'  => defined( 'WP_MAX_MEMORY_LIMIT' ) ? WP_MAX_MEMORY_LIMIT : 'not defined',
				'permalink_mode'    => '' !== (string) get_option( 'permalink_structure', '' ) ? 'pretty permalinks' : 'plain permalinks',
				'active_theme'      => sanitize_text_field( $theme_data->get( 'Name' ) ),
				'theme_version'     => sanitize_text_field( $theme_data->get( 'Version' ) ),
				'database'          => $this->databaseData(),
				'active_plugins'    => $plugins['active'],
				'mu_plugins'        => $plugins['must_use'],
			),
			'server'           => array(
				'web_server'               => $this->serverValue( 'SERVER_SOFTWARE' ),
				'operating_system'         => sanitize_text_field( php_uname( 's' ) . ' ' . php_uname( 'r' ) ),
				'php_sapi'                 => PHP_SAPI,
				'https_request'            => is_ssl(),
				'temporary_dir_writable'   => $filesystem->is_writable( get_temp_dir() ),
				'apache_modules_available' => function_exists( 'apache_get_modules' ),
				'mod_rewrite_loaded'       => function_exists( 'apache_get_modules' ) ? in_array( 'mod_rewrite', apache_get_modules(), true ) : null,
			),
			'php'              => array(
				'version'             => PHP_VERSION,
				'memory_limit'        => (string) ini_get( 'memory_limit' ),
				'max_execution_time'  => (string) ini_get( 'max_execution_time' ),
				'max_input_time'      => (string) ini_get( 'max_input_time' ),
				'upload_max_filesize' => (string) ini_get( 'upload_max_filesize' ),
				'post_max_size'       => (string) ini_get( 'post_max_size' ),
				'max_file_uploads'    => (string) ini_get( 'max_file_uploads' ),
				'disabled_functions'  => (string) ini_get( 'disable_functions' ),
				'curl_available'      => extension_loaded( 'curl' ),
				'exif_available'      => extension_loaded( 'exif' ),
				'fileinfo_available'  => extension_loaded( 'fileinfo' ),
				'mbstring_available'  => extension_loaded( 'mbstring' ),
				'opcache_available'   => extension_loaded( 'Zend OPcache' ),
				'zip_available'       => extension_loaded( 'zip' ),
			),
			'image_processing' => array(
				'selected_driver' => $this->converter->activeDriverName( $settings['output_format'] ),
				'imagick'         => $this->imagickData( $capabilities ),
				'gd'              => $this->gdData( $capabilities ),
				'safety_limits'   => array(
					'max_source_size'  => '64 MB',
					'max_dimension'    => '16384 px',
					'max_pixels'       => '25 MP',
					'gd_memory_budget' => '256 MB',
					'imagick_memory'   => '256 MB',
					'imagick_threads'  => 1,
				),
			),
			'settings'         => array(
				'output_format'        => $settings['output_format'],
				'source_formats'       => $settings['source_formats'],
				'quality'              => $settings['quality'],
				'automatic_conversion' => $settings['auto_conversion'],
				'active_theme_images'  => $settings['optimize_theme_images'],
				'optimization_speed'   => $settings['optimization_speed'],
			),
			'delivery'         => array(
				'web_server_mode'           => $rules->isNginx() ? 'nginx' : 'apache-compatible',
				'rewrite_status_code'       => $rewrite_status_code,
				'rewrite_status'            => $rules->status( $rewrite_status_code ),
				'live_delivery_test'        => null === $delivery_test ? array( 'tested' => false ) : $delivery_test,
				'original_urls_unchanged'   => true,
				'sidecar_naming'            => 'original.ext.pio.' . $settings['output_format'],
				'accept_header_negotiation' => true,
				'nginx_manual_config'       => $rules->isNginx(),
			),
			'cloudflare'       => $cloudflare,
			'directories'      => array(
				'uploads'      => array(
					'available'             => '' !== $uploads_dir,
					'writable'              => '' !== $uploads_dir && $filesystem->is_writable( $uploads_dir ),
					'rewrite_file_present'  => '' !== $uploads_rules && $filesystem->is_file( $uploads_rules ),
					'rewrite_file_writable' => '' !== $uploads_rules && $filesystem->is_file( $uploads_rules )
						? $filesystem->is_writable( $uploads_rules )
						: ( '' !== $uploads_dir && $filesystem->is_writable( $uploads_dir ) ),
				),
				'active_theme' => array(
					'optimization_enabled'  => $theme['enabled'],
					'available'             => $filesystem->is_dir( $theme_directory ),
					'writable'              => $theme['writable'],
					'rewrite_file_present'  => $filesystem->is_file( $theme_rules ),
					'rewrite_file_writable' => $filesystem->is_file( $theme_rules )
						? $filesystem->is_writable( $theme_rules )
						: $filesystem->is_writable( $theme_directory ),
					'detected_images'       => $theme['total'],
					'optimized_images'      => $theme['optimized'],
					'pending_images'        => $theme['pending'],
				),
			),
			'optimization'     => array(
				'reoptimization_required' => (bool) get_option( Settings::REOPTIMIZE_OPTION, false ),
				'active_job'              => null === $optimization_job ? array( 'active' => false ) : $optimization_job,
				'storage_statistics'      => $storage,
				'unresolved_failures'     => array(
					'total'        => $failures['count'],
					'attachments'  => $this->countFailureType( $failures['items'], 'attachment' ),
					'theme_images' => $this->countFailureType( $failures['items'], 'theme' ),
					'reasons'      => $this->failureReasons( $failures['items'] ),
				),
			),
			'plugin_errors'    => array(
				'count'           => count( $plugin_errors ),
				'retention_hours' => ErrorLog::retentionHours(),
				'retained_limit'  => ErrorLog::retainedLimit(),
				'entries'         => $plugin_errors,
			),
			'thumbnails'       => $this->thumbnailData( $thumbnail ),
			'conflicts'        => $conflicts,
		);

		return $this->cached_data;
	}

	private function serverValue( string $key ): string {
		$value = isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ) : '';

		return '' !== $value ? $value : 'not available';
	}

	/** @return array<string,string> */
	private function databaseData(): array {
		global $wpdb;

		return array(
			'server_version' => method_exists( $wpdb, 'db_version' ) ? sanitize_text_field( (string) $wpdb->db_version() ) : 'not available',
			'client_version' => method_exists( $wpdb, 'db_client_info' ) ? sanitize_text_field( (string) $wpdb->db_client_info() ) : 'not available',
			'charset'        => sanitize_key( (string) $wpdb->charset ),
			'collation'      => sanitize_text_field( (string) $wpdb->collate ),
		);
	}

	/** @return array{active:array<int,string>,must_use:array<int,string>} */
	private function pluginData(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$installed = get_plugins();
		$active    = array_fill_keys( (array) get_option( 'active_plugins', array() ), true );
		if ( is_multisite() ) {
			$active += array_fill_keys( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ), true );
		}

		$active_plugins = array();
		foreach ( array_keys( $active ) as $basename ) {
			if ( ! isset( $installed[ $basename ] ) ) {
				continue;
			}
			$active_plugins[] = $this->pluginLabel( $installed[ $basename ], $basename );
		}
		sort( $active_plugins, SORT_NATURAL | SORT_FLAG_CASE );

		$must_use_plugins = array();
		foreach ( get_mu_plugins() as $basename => $data ) {
			$must_use_plugins[] = $this->pluginLabel( $data, $basename );
		}
		sort( $must_use_plugins, SORT_NATURAL | SORT_FLAG_CASE );

		return array(
			'active'   => $active_plugins,
			'must_use' => $must_use_plugins,
		);
	}

	/** @param array<string,mixed> $data */
	private function pluginLabel( array $data, string $fallback ): string {
		$name    = sanitize_text_field( (string) ( $data['Name'] ?? $fallback ) );
		$version = sanitize_text_field( (string) ( $data['Version'] ?? '' ) );

		return '' !== $version ? $name . ' ' . $version : $name;
	}

	/** @param array<string,array<string,bool>> $capabilities
	 *  @return array<string,mixed>
	 */
	private function imagickData( array $capabilities ): array {
		$data = array(
			'available' => extension_loaded( 'imagick' ) && class_exists( '\\Imagick' ),
			'webp'      => (bool) ( $capabilities['Imagick']['webp'] ?? false ),
			'avif'      => (bool) ( $capabilities['Imagick']['avif'] ?? false ),
		);

		if ( ! $data['available'] ) {
			return $data;
		}

		$version                   = \Imagick::getVersion();
		$extension_version         = phpversion( 'imagick' );
		$data['extension_version'] = false !== $extension_version ? $extension_version : 'unknown';
		$data['library_version']   = sanitize_text_field( (string) ( $version['versionString'] ?? 'unknown' ) );
		$data['resource_limits']   = array(
			'memory_bytes' => \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_MEMORY ),
			'map_bytes'    => \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_MAP ),
			'disk_bytes'   => \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_DISK ),
			'time_seconds' => \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_TIME ),
			'threads'      => \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_THREAD ),
		);

		$data['policy_time_limit']    = ImagickDriver::hasPolicyTimeLimit();
		$data['risky_coders_allowed'] = $this->riskyCodersAllowed();

		return $data;
	}

	/**
	 * Coders behind VU#580079 that the server's ImageMagick policy does not block.
	 * queryFormats() ignores the policy, so each coder is probed with a harmless
	 * blob: only a policy denial (code 499) counts as blocked.
	 *
	 * MSL is probed with a missing file instead, because ImageMagick 6 crashes the
	 * PHP process after reading any MSL content. The policy is checked before the
	 * file is opened; PS, EPS and PDF open the file first, so they need a blob.
	 *
	 * @return string[]
	 */
	private function riskyCodersAllowed(): array {
		$probes  = array(
			'MSL' => null,
			'PS'  => "%!PS\nshowpage\n",
			'EPS' => "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 1 1\nshowpage\n",
			'PDF' => "%PDF-1.0\n",
		);
		$allowed = array();

		foreach ( $probes as $coder => $blob ) {
			if ( empty( \Imagick::queryFormats( $coder ) ) ) {
				continue;
			}

			$image = new \Imagick();
			try {
				if ( null === $blob ) {
					$image->pingImage( $coder . ':' . __DIR__ . '/missing-file' );
				} else {
					$image->setFormat( $coder );
					$image->pingImageBlob( $blob );
				}
				$allowed[] = $coder;
			} catch ( \ImagickException $exception ) {
				if ( 499 !== $exception->getCode() ) {
					$allowed[] = $coder;
				}
			} finally {
				$image->clear();
			}
		}

		return $allowed;
	}

	/** @param array<string,array<string,bool>> $capabilities
	 *  @return array<string,mixed>
	 */
	private function gdData( array $capabilities ): array {
		$data = array(
			'available' => extension_loaded( 'gd' ),
			'webp'      => (bool) ( $capabilities['GD']['webp'] ?? false ),
			'avif'      => (bool) ( $capabilities['GD']['avif'] ?? false ),
		);

		if ( ! $data['available'] || ! function_exists( 'gd_info' ) ) {
			return $data;
		}

		$info                     = gd_info();
		$data['version']          = sanitize_text_field( (string) ( $info['GD Version'] ?? 'unknown' ) );
		$data['jpeg_support']     = ! empty( $info['JPEG Support'] );
		$data['png_support']      = ! empty( $info['PNG Support'] );
		$data['gif_read_support'] = ! empty( $info['GIF Read Support'] );

		return $data;
	}

	public function toJson(): string {
		$json = wp_json_encode( $this->data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		return is_string( $json ) ? $json . "\n" : "{}\n";
	}

	public function toText(): string {
		$lines = array( 'PDEV Image Optimizer - Diagnostic Report', '' );
		$this->appendText( $lines, $this->data() );

		return implode( "\n", $lines ) . "\n";
	}

	/** @param array<int,array<string,mixed>> $items */
	private function countFailureType( array $items, string $type ): int {
		return count(
			array_filter(
				$items,
				static fn( $item ): bool => is_array( $item ) && ( $item['type'] ?? '' ) === $type
			)
		);
	}

	/**
	 * Returns only broad failure categories. Raw messages can contain file paths
	 * emitted by an image library and therefore are intentionally excluded.
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @return array<string,int>
	 */
	private function failureReasons( array $items ): array {
		$reasons = array();

		foreach ( $items as $item ) {
			$errors = is_array( $item ) && isset( $item['errors'] ) && is_array( $item['errors'] )
				? $item['errors']
				: array();

			foreach ( $errors as $error ) {
				$category             = $this->failureCategory( (string) $error );
				$reasons[ $category ] = ( $reasons[ $category ] ?? 0 ) + 1;
			}
		}

		ksort( $reasons );

		return $reasons;
	}

	private function failureCategory( string $error ): string {
		$error = strtolower( $error );

		if ( str_contains( $error, 'no supported source' ) || str_contains( $error, 'cannot be found' ) ) {
			return 'source_file_unavailable';
		}
		if ( str_contains( $error, 'animated' ) ) {
			return 'animated_image_unsupported';
		}
		if ( str_contains( $error, 'read' ) ) {
			return 'source_file_unreadable';
		}
		if ( str_contains( $error, 'temporary' ) ) {
			return 'temporary_file_error';
		}
		if ( str_contains( $error, 'save' ) || str_contains( $error, 'moved' ) || str_contains( $error, 'replaced' ) ) {
			return 'output_file_write_error';
		}
		if ( str_contains( $error, 'empty' ) ) {
			return 'empty_output_file';
		}

		return 'image_library_error';
	}

	/** @param array<string,mixed>|null $report
	 *  @return array<string,mixed>
	 */
	private function thumbnailData( ?array $report ): array {
		if ( null === $report ) {
			return array( 'saved_report_available' => false );
		}

		return array(
			'saved_report_available' => true,
			'generated_at'           => sanitize_text_field( (string) ( $report['generated_at'] ?? '' ) ),
			'attachments_scanned'    => absint( $report['processed'] ?? 0 ),
			'missing_files'          => absint( $report['missing'] ?? 0 ),
			'obsolete_files'         => absint( $report['obsolete'] ?? 0 ),
			'failed_attachments'     => absint( $report['failed'] ?? 0 ),
		);
	}

	/** @param string[] $lines
	 *  @param array<string,mixed> $data
	 */
	private function appendText( array &$lines, array $data, int $depth = 0 ): void {
		foreach ( $data as $key => $value ) {
			$label = ucwords( str_replace( '_', ' ', (string) $key ) );

			if ( is_array( $value ) && $this->isScalarList( $value ) ) {
				$lines[] = str_repeat( '  ', $depth ) . $label . ': ' . implode( ', ', array_map( array( $this, 'scalarText' ), $value ) );
				continue;
			}

			if ( is_array( $value ) && $this->isList( $value ) ) {
				$lines[] = str_repeat( '  ', $depth ) . $label . ':';
				foreach ( $value as $index => $item ) {
					$lines[] = str_repeat( '  ', $depth + 1 ) . ( $index + 1 ) . ':';
					if ( is_array( $item ) ) {
						$this->appendText( $lines, $item, $depth + 2 );
					}
				}
				continue;
			}

			if ( is_array( $value ) ) {
				$lines[] = str_repeat( '  ', $depth ) . $label . ':';
				$this->appendText( $lines, $value, $depth + 1 );
				continue;
			}

			$lines[] = str_repeat( '  ', $depth ) . $label . ': ' . $this->scalarText( $value );
		}
	}

	/** @param array<mixed> $value */
	private function isList( array $value ): bool {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/** @param array<mixed> $value */
	private function isScalarList( array $value ): bool {
		if ( ! $this->isList( $value ) ) {
			return false;
		}

		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) && null !== $item ) {
				return false;
			}
		}

		return true;
	}

	/** @param mixed $value */
	private function scalarText( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}

		if ( null === $value ) {
			return 'null';
		}

		return is_scalar( $value ) ? (string) $value : '[unsupported value]';
	}
}
