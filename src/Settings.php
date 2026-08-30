<?php

namespace PDEV\ImageOptimizer;

final class Settings {


	public const OPTION_NAME               = 'pdev_image_optimizer_settings';
	public const REOPTIMIZE_OPTION         = 'pdev_image_optimizer_reoptimization_required';
	public const ATTACHMENT_SIGNATURE_META = '_pdev_image_optimizer_optimized_signature';
	public const THEME_MANIFEST_OPTION     = 'pdev_image_optimizer_theme_manifest';
	public const THEME_SCAN_OPTION         = 'pdev_image_optimizer_theme_scan';
	public const FAILURES_OPTION           = 'pdev_image_optimizer_last_failures';
	public const THUMBNAIL_REPORT_OPTION   = 'pdev_image_optimizer_thumbnail_report';
	public const ERROR_LOG_OPTION          = 'pdev_image_optimizer_error_log';
	public const STORAGE_STATS_OPTION      = 'pdev_image_optimizer_storage_stats';
	public const STORAGE_RUN_OPTION        = 'pdev_image_optimizer_storage_run';
	public const OPTIMIZATION_JOB_OPTION   = 'pdev_image_optimizer_job';
	public const OPTIMIZATION_LOCK_OPTION  = 'pdev_image_optimizer_job_lock';
	public const DELIVERY_TEST_OPTION      = 'pdev_image_optimizer_delivery_test';
	public const SIDECAR_UPGRADE_OPTION    = 'pdev_image_optimizer_sidecar_upgrade';
	public const SIDECAR_NAMING_VERSION    = 'pio-v1';
	public const CLEANUP_JOB_OPTION        = 'pdev_image_optimizer_cleanup_job';

	/** @return array{output_format:string,source_formats:string[],quality:int,auto_conversion:bool,optimize_theme_images:bool,delete_generated_on_uninstall:bool} */
	public static function defaults(): array {
		return array(
			'output_format'                 => 'webp',
			'source_formats'                => array( 'jpeg', 'png' ),
			'quality'                       => 75,
			'auto_conversion'               => true,
			'optimize_theme_images'         => false,
			'delete_generated_on_uninstall' => false,
		);
	}

	/** @return array{output_format:string,source_formats:string[],quality:int,auto_conversion:bool,optimize_theme_images:bool,delete_generated_on_uninstall:bool} */
	public static function get(): array {
		$value = get_option( self::OPTION_NAME, array() );

		return self::sanitize( is_array( $value ) ? $value : array() );
	}

	/** @param array<string,mixed> $input */
	public static function sanitize( array $input ): array {
		$defaults = self::defaults();
		$output   = isset( $input['output_format'] ) ? sanitize_key( (string) $input['output_format'] ) : $defaults['output_format'];
		$output   = in_array( $output, array( 'webp', 'avif' ), true ) ? $output : $defaults['output_format'];
		$sources  = isset( $input['source_formats'] ) && is_array( $input['source_formats'] )
			? array_map( 'sanitize_key', $input['source_formats'] )
			: array();
		$sources  = array_values( array_intersect( array( 'jpeg', 'png', 'gif', 'webp' ), array_unique( $sources ) ) );

		if ( 'webp' === $output ) {
			$sources = array_values( array_diff( $sources, array( 'webp' ) ) );
		}

		return array(
			'output_format'                 => $output,
			'source_formats'                => $sources,
			'quality'                       => max( 1, min( 100, absint( $input['quality'] ?? $defaults['quality'] ) ) ),
			'auto_conversion'               => ! empty( $input['auto_conversion'] ),
			'optimize_theme_images'         => ! empty( $input['optimize_theme_images'] ),
			'delete_generated_on_uninstall' => ! empty( $input['delete_generated_on_uninstall'] ),
		);
	}

	/** @return string[] */
	public static function sourceMimeTypes(): array {
		$map = array(
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
		);

		return array_values( array_intersect_key( $map, array_flip( self::get()['source_formats'] ) ) );
	}

	/** @param array<string,mixed>|null $settings */
	public static function signature( ?array $settings = null ): string {
		$settings = self::sanitize( $settings ?? self::get() );
		$sources  = $settings['source_formats'];
		sort( $sources );

		$encoded = wp_json_encode(
			array(
				'output_format'  => $settings['output_format'],
				'source_formats' => $sources,
				'quality'        => $settings['quality'],
			)
		);

		return hash( 'sha256', self::SIDECAR_NAMING_VERSION . '|' . ( is_string( $encoded ) ? $encoded : '' ) );
	}

	/** @param array<string,mixed>|null $settings */
	public static function optimizationSignature( ?array $settings = null ): string {
		$settings = self::sanitize( $settings ?? self::get() );

		return hash(
			'sha256',
			self::signature( $settings ) . '|' . ( $settings['optimize_theme_images'] ? 'theme-on' : 'theme-off' )
		);
	}

	public static function resetOptimizationJob(): void {
		delete_option( self::OPTIMIZATION_JOB_OPTION );
		delete_option( self::OPTIMIZATION_LOCK_OPTION );
	}
}
