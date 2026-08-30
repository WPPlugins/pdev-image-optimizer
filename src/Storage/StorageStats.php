<?php

namespace PDEV\ImageOptimizer\Storage;

use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Conversion\SidecarPath;
use PDEV\ImageOptimizer\Settings;

final class StorageStats {

	/** @return array{files:int,source_bytes:int,optimized_bytes:int,reduction_bytes:int,converted_files:int,converted_source_bytes:int,converted_optimized_bytes:int,converted_reduction_bytes:int} */
	public static function emptyMeasurement(): array {
		return array(
			'files'                     => 0,
			'source_bytes'              => 0,
			'optimized_bytes'           => 0,
			'reduction_bytes'           => 0,
			'converted_files'           => 0,
			'converted_source_bytes'    => 0,
			'converted_optimized_bytes' => 0,
			'converted_reduction_bytes' => 0,
		);
	}

	/**
	 * @param string[] $paths
	 * @param string[] $converted_paths
	 * @return array{files:int,source_bytes:int,optimized_bytes:int,reduction_bytes:int,converted_files:int,converted_source_bytes:int,converted_optimized_bytes:int,converted_reduction_bytes:int}
	 */
	public static function measurePaths( array $paths, array $converted_paths = array() ): array {
		$measurement = self::emptyMeasurement();
		$filesystem  = Filesystem::instance();
		$format      = Settings::get()['output_format'];
		$converted   = array_fill_keys( array_map( 'wp_normalize_path', $converted_paths ), true );

		foreach ( array_unique( array_map( 'wp_normalize_path', $paths ) ) as $source ) {
			$output = ( new SidecarPath() )->for( $source, $format );
			if ( ! $filesystem->is_file( $source ) || ! $filesystem->is_file( $output ) ) {
				continue;
			}

			$source_bytes    = max( 0, (int) $filesystem->size( $source ) );
			$optimized_bytes = max( 0, (int) $filesystem->size( $output ) );
			$reduction       = max( 0, $source_bytes - $optimized_bytes );

			++$measurement['files'];
			$measurement['source_bytes']    += $source_bytes;
			$measurement['optimized_bytes'] += $optimized_bytes;
			$measurement['reduction_bytes'] += $reduction;

			if ( isset( $converted[ $source ] ) ) {
				++$measurement['converted_files'];
				$measurement['converted_source_bytes']    += $source_bytes;
				$measurement['converted_optimized_bytes'] += $optimized_bytes;
				$measurement['converted_reduction_bytes'] += $reduction;
			}
		}

		return $measurement;
	}

	/**
	 * @param array<string,int> ...$measurements
	 * @return array{files:int,source_bytes:int,optimized_bytes:int,reduction_bytes:int,converted_files:int,converted_source_bytes:int,converted_optimized_bytes:int,converted_reduction_bytes:int}
	 */
	public static function combine( array ...$measurements ): array {
		$total = self::emptyMeasurement();

		foreach ( $measurements as $measurement ) {
			foreach ( array_keys( $total ) as $key ) {
				$total[ $key ] += max( 0, (int) ( $measurement[ $key ] ?? 0 ) );
			}
		}

		return $total;
	}

	public function startRun(): void {
		update_option(
			Settings::STORAGE_RUN_OPTION,
			array_merge(
				array(
					'signature'     => Settings::optimizationSignature(),
					'output_format' => Settings::get()['output_format'],
					'started_at'    => gmdate( 'c' ),
				),
				self::emptyMeasurement()
			),
			false
		);
	}

	/** @param array<string,int> $measurement */
	public function addBatch( array $measurement ): void {
		$run = get_option( Settings::STORAGE_RUN_OPTION, array() );
		if ( ! is_array( $run ) || ( $run['signature'] ?? '' ) !== Settings::optimizationSignature() ) {
			$this->startRun();
			$run = get_option( Settings::STORAGE_RUN_OPTION, array() );
		}

		foreach ( array_keys( self::emptyMeasurement() ) as $key ) {
			$run[ $key ] = max( 0, (int) ( $run[ $key ] ?? 0 ) ) + max( 0, (int) ( $measurement[ $key ] ?? 0 ) );
		}

		update_option( Settings::STORAGE_RUN_OPTION, $run, false );
	}

	/** @return array<string,mixed> */
	public function finishRun(): array {
		$run = get_option( Settings::STORAGE_RUN_OPTION, array() );
		if ( ! is_array( $run ) || ( $run['signature'] ?? '' ) !== Settings::optimizationSignature() ) {
			$this->startRun();
			$run = get_option( Settings::STORAGE_RUN_OPTION, array() );
		}

		$stats                                    = array(
			'available'             => true,
			'signature'             => Settings::optimizationSignature(),
			'output_format'         => Settings::get()['output_format'],
			'completed_at'          => gmdate( 'c' ),
			'files'                 => max( 0, (int) ( $run['files'] ?? 0 ) ),
			'source_bytes'          => max( 0, (int) ( $run['source_bytes'] ?? 0 ) ),
			'optimized_bytes'       => max( 0, (int) ( $run['optimized_bytes'] ?? 0 ) ),
			'reduction_bytes'       => max( 0, (int) ( $run['reduction_bytes'] ?? 0 ) ),
			'additional_disk_bytes' => max( 0, (int) ( $run['optimized_bytes'] ?? 0 ) ),
			'latest_run'            => array(
				'converted_files' => max( 0, (int) ( $run['converted_files'] ?? 0 ) ),
				'source_bytes'    => max( 0, (int) ( $run['converted_source_bytes'] ?? 0 ) ),
				'optimized_bytes' => max( 0, (int) ( $run['converted_optimized_bytes'] ?? 0 ) ),
				'reduction_bytes' => max( 0, (int) ( $run['converted_reduction_bytes'] ?? 0 ) ),
			),
		);
		$stats['reduction_percent']               = $this->percentage( $stats['source_bytes'], $stats['reduction_bytes'] );
		$stats['latest_run']['reduction_percent'] = $this->percentage( $stats['latest_run']['source_bytes'], $stats['latest_run']['reduction_bytes'] );

		update_option( Settings::STORAGE_STATS_OPTION, $stats, false );
		delete_option( Settings::STORAGE_RUN_OPTION );

		return $stats;
	}

	/** @return array<string,mixed> */
	public function current(): array {
		$stats = get_option( Settings::STORAGE_STATS_OPTION, array() );
		if ( ! is_array( $stats ) || empty( $stats['available'] ) ) {
			return $this->emptyStats();
		}

		$latest = isset( $stats['latest_run'] ) && is_array( $stats['latest_run'] ) ? $stats['latest_run'] : array();

		return array(
			'available'             => true,
			'outdated'              => ( $stats['signature'] ?? '' ) !== Settings::optimizationSignature(),
			'output_format'         => in_array( $stats['output_format'] ?? '', array( 'webp', 'avif' ), true ) ? $stats['output_format'] : '',
			'completed_at'          => sanitize_text_field( (string) ( $stats['completed_at'] ?? '' ) ),
			'files'                 => max( 0, (int) ( $stats['files'] ?? 0 ) ),
			'source_bytes'          => max( 0, (int) ( $stats['source_bytes'] ?? 0 ) ),
			'optimized_bytes'       => max( 0, (int) ( $stats['optimized_bytes'] ?? 0 ) ),
			'reduction_bytes'       => max( 0, (int) ( $stats['reduction_bytes'] ?? 0 ) ),
			'reduction_percent'     => max( 0, min( 100, (float) ( $stats['reduction_percent'] ?? 0 ) ) ),
			'additional_disk_bytes' => max( 0, (int) ( $stats['additional_disk_bytes'] ?? 0 ) ),
			'latest_run'            => array(
				'converted_files'   => max( 0, (int) ( $latest['converted_files'] ?? 0 ) ),
				'source_bytes'      => max( 0, (int) ( $latest['source_bytes'] ?? 0 ) ),
				'optimized_bytes'   => max( 0, (int) ( $latest['optimized_bytes'] ?? 0 ) ),
				'reduction_bytes'   => max( 0, (int) ( $latest['reduction_bytes'] ?? 0 ) ),
				'reduction_percent' => max( 0, min( 100, (float) ( $latest['reduction_percent'] ?? 0 ) ) ),
			),
		);
	}

	/** @return array<string,mixed> */
	private function emptyStats(): array {
		return array(
			'available'             => false,
			'outdated'              => false,
			'output_format'         => Settings::get()['output_format'],
			'completed_at'          => '',
			'files'                 => 0,
			'source_bytes'          => 0,
			'optimized_bytes'       => 0,
			'reduction_bytes'       => 0,
			'reduction_percent'     => 0.0,
			'additional_disk_bytes' => 0,
			'latest_run'            => array(
				'converted_files'   => 0,
				'source_bytes'      => 0,
				'optimized_bytes'   => 0,
				'reduction_bytes'   => 0,
				'reduction_percent' => 0.0,
			),
		);
	}

	private function percentage( int $source_bytes, int $reduction_bytes ): float {
		return $source_bytes > 0 ? round( ( $reduction_bytes / $source_bytes ) * 100, 1 ) : 0.0;
	}
}
