<?php

namespace PDEV\ImageOptimizer\Conversion;

use PDEV\ImageOptimizer\Filesystem;

final class ResourceGuard {

	private const DEFAULT_MAX_SOURCE_BYTES = 67108864; // 64 MB.
	private const DEFAULT_MAX_DIMENSION    = 16384;
	private const DEFAULT_MAX_PIXELS       = 25000000;
	private const GD_BYTES_PER_PIXEL       = 8;
	private const MEMORY_RESERVE_BYTES     = 33554432; // 32 MB.
	private const GD_MEMORY_BUDGET_BYTES   = 268435456; // 256 MB.

	public function assertSafe( string $source, DriverInterface $driver ): void {
		$file_size        = max( 0, (int) Filesystem::instance()->size( $source ) );
		$max_source_bytes = max(
			1,
			(int) apply_filters(
				'pdev_image_optimizer_max_source_bytes',
				self::DEFAULT_MAX_SOURCE_BYTES,
				$source,
				$driver->name()
			)
		);

		if ( $file_size > $max_source_bytes ) {
			throw new ResourceLimitException(
				sprintf(
					/* translators: %s: maximum source image size in megabytes. */
					esc_html__( 'Image skipped: the source file exceeds the safe %s MB limit.', 'pdev-image-optimizer' ),
					esc_html( number_format_i18n( $max_source_bytes / MB_IN_BYTES, 0 ) )
				)
			);
		}

		$image_size = wp_getimagesize( $source );
		$width      = is_array( $image_size ) ? absint( $image_size[0] ?? 0 ) : 0;
		$height     = is_array( $image_size ) ? absint( $image_size[1] ?? 0 ) : 0;

		if ( 0 === $width || 0 === $height ) {
			throw new ResourceLimitException(
				esc_html__( 'Image skipped: its dimensions could not be read safely.', 'pdev-image-optimizer' )
			);
		}

		$max_dimension = max(
			1,
			(int) apply_filters(
				'pdev_image_optimizer_max_dimension',
				self::DEFAULT_MAX_DIMENSION,
				$source,
				$driver->name()
			)
		);

		if ( $width > $max_dimension || $height > $max_dimension ) {
			throw new ResourceLimitException(
				sprintf(
					/* translators: %s: maximum image width or height in pixels. */
					esc_html__( 'Image skipped: one dimension exceeds the safe %s pixel limit.', 'pdev-image-optimizer' ),
					esc_html( number_format_i18n( $max_dimension ) )
				)
			);
		}

		$max_pixels = max(
			1,
			(int) apply_filters(
				'pdev_image_optimizer_max_pixels',
				self::DEFAULT_MAX_PIXELS,
				$source,
				$driver->name()
			)
		);

		if ( $width > intdiv( $max_pixels, $height ) ) {
			$pixels = $width * $height;
			throw new ResourceLimitException(
				sprintf(
					/* translators: 1: image size in megapixels, 2: maximum image size in megapixels. */
					esc_html__( 'Image skipped: it contains %1$s megapixels; the safe limit is %2$s megapixels.', 'pdev-image-optimizer' ),
					esc_html( number_format_i18n( $pixels / 1000000, 1 ) ),
					esc_html( number_format_i18n( $max_pixels / 1000000, 1 ) )
				)
			);
		}

		if ( 'GD' === $driver->name() ) {
			$this->assertGdMemoryAvailable( $width * $height, $file_size, $source );
		}
	}

	private function assertGdMemoryAvailable( int $pixels, int $file_size, string $source ): void {
		$memory_limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $memory_limit <= 0 ) {
			return;
		}

		$bytes_per_pixel = max(
			4,
			(int) apply_filters( 'pdev_image_optimizer_gd_bytes_per_pixel', self::GD_BYTES_PER_PIXEL, $source )
		);
		$reserve         = max(
			0,
			(int) apply_filters( 'pdev_image_optimizer_memory_reserve_bytes', self::MEMORY_RESERVE_BYTES, $source )
		);
		$estimated       = ( $pixels * $bytes_per_pixel ) + $file_size;
		// Shared hosting can report a PHP limit much higher than the account's real
		// RAM allowance. Keep GD inside a conservative per-request memory budget.
		$effective_limit = min(
			$memory_limit,
			max(
				1,
				(int) apply_filters( 'pdev_image_optimizer_gd_memory_budget_bytes', self::GD_MEMORY_BUDGET_BYTES, $source )
			)
		);
		$available       = max( 0, $effective_limit - memory_get_usage( true ) - $reserve );

		if ( $estimated > $available ) {
			throw new ResourceLimitException(
				sprintf(
					/* translators: %s: estimated memory required in megabytes. */
					esc_html__( 'Image skipped: GD would require approximately %s MB and could exhaust the available PHP memory.', 'pdev-image-optimizer' ),
					esc_html( number_format_i18n( (int) ceil( $estimated / MB_IN_BYTES ) ) )
				)
			);
		}
	}
}
