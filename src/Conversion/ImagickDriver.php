<?php

namespace PDEV\ImageOptimizer\Conversion;

use RuntimeException;

final class ImagickDriver implements DriverInterface {

	/*
	 * Pixel-cache ceilings. ImageMagick fills memory first, then a memory-mapped
	 * temp file, then a plain disk file, and aborts with "cache resources
	 * exhausted" once all three are used up. A Q16-HDRI build needs 16 bytes per
	 * pixel, so one image at the plugin's 25 MP safe cap is ~400 MB of cache, and
	 * the orientation pass briefly holds a second copy. The map and disk tiers
	 * (both backed by files, not the PHP heap) are sized to cover that; memory
	 * stays conservative for shared hosting. All adjustable through the
	 * pdev_image_optimizer_imagick_resource_limits filter.
	 */
	private const MEMORY_LIMIT_BYTES = 268435456;  // 256 MB.
	private const MAP_LIMIT_BYTES    = 1073741824; // 1 GB.
	private const DISK_LIMIT_BYTES   = 3221225472; // 3 GB.
	private const TIME_LIMIT_SECONDS = 30;
	private const THREAD_LIMIT       = 1;
	private const CODERS             = array(
		'image/jpeg' => 'jpeg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
	);
	/** @var array<string,bool> */
	private array $support_cache = array();

	public function name(): string {
		return 'Imagick';
	}

	public function supports( string $format ): bool {
		if ( ! extension_loaded( 'imagick' ) || ! class_exists( '\Imagick' ) ) {
			return false;
		}

		$format = strtolower( $format );
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			return false;
		}

		if ( array_key_exists( $format, $this->support_cache ) ) {
			return $this->support_cache[ $format ];
		}

		$this->support_cache[ $format ] = $this->canEncode( $format );

		return $this->support_cache[ $format ];
	}

	private function canEncode( string $format ): bool {
		$image         = null;
		$previous_time = null;

		try {
			if ( empty( \Imagick::queryFormats( strtoupper( $format ) ) ) ) {
				return false;
			}

			$previous_time = \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_TIME );
			$probe_limit   = $previous_time > 0 ? min( $previous_time, 5 ) : 5;
			\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_TIME, (int) $probe_limit );

			$image = new \Imagick();
			$image->newImage( 1, 1, new \ImagickPixel( 'white' ) );
			$image->setImageFormat( strtoupper( $format ) );
			$image->setImageCompressionQuality( 50 );
			$blob = $image->getImageBlob();

			return is_string( $blob ) && '' !== $blob;
		} catch ( \Throwable $exception ) {
			unset( $exception );

			return false;
		} finally {
			if ( $image instanceof \Imagick ) {
				$image->clear();
				$image->destroy();
			}

			if ( null !== $previous_time ) {
				try {
					\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_TIME, self::restorableLimit( $previous_time ) );
				} catch ( \Throwable $exception ) {
					unset( $exception );
				}
			}
		}
	}

	public function convert( string $source, string $destination, string $format, int $quality ): void {
		$image           = null;
		$previous_limits = array();

		try {
			$info  = wp_getimagesize( $source );
			$coder = self::CODERS[ is_array( $info ) ? (string) ( $info['mime'] ?? '' ) : '' ] ?? '';
			if ( '' === $coder ) {
				throw new RuntimeException( esc_html__( 'Image skipped: the file content is not a supported image.', 'pdev-image-optimizer' ) );
			}

			$this->applyResourceLimits( $previous_limits, $source );
			// An explicit coder stops ImageMagick from sniffing the content into MSL, PostScript or SVG (VU#580079).
			$image = new \Imagick( $coder . ':' . $source );

			if ( $image->getNumberImages() > 1 ) {
				throw new RuntimeException( esc_html__( 'Animated images are not supported.', 'pdev-image-optimizer' ) );
			}

			if ( method_exists( $image, 'autoOrientImage' ) ) {
				$image->autoOrientImage();
			}

			$profiles = $image->getImageProfiles( '*', true );
			foreach ( array_keys( $profiles ) as $profile ) {
				if ( ! in_array( strtolower( $profile ), array( 'icc', 'icm' ), true ) ) {
					$image->removeImageProfile( $profile );
				}
			}

			// AVIF/HEIC reads the wand-level quality in some Imagick builds,
			// while WebP reads the image-level value. Set both deliberately.
			$image->setCompressionQuality( $quality );
			$image->setImageFormat( strtoupper( $format ) );
			$image->setImageCompressionQuality( $quality );

			if ( 'avif' === $format ) {
				$image->setOption( 'quality', (string) $quality );
				$image->setOption( 'heic:speed', (string) self::avifSpeed() );
			}

			if ( ! $image->writeImage( $destination ) ) {
				throw new RuntimeException( esc_html__( 'Imagick could not save the converted image.', 'pdev-image-optimizer' ) );
			}
		} catch ( \ImagickException $exception ) {
			throw new RuntimeException( esc_html( $exception->getMessage() ) );
		} finally {
			if ( $image instanceof \Imagick ) {
				$image->clear();
				$image->destroy();
			}
			$this->restoreResourceLimits( $previous_limits );
		}
	}

	/**
	 * AVIF encoder speed passed to libaom through Imagick's `heic:speed` option.
	 *
	 * Higher is faster. The encoder's slow default can push a single large image
	 * past the per-file time limit, which stalls a bulk batch long enough for the
	 * web server to drop the connection and leave the job lock held. 0-9.
	 */
	private static function avifSpeed(): int {
		return max( 0, min( 9, (int) apply_filters( 'pdev_image_optimizer_avif_speed', 7 ) ) );
	}

	/** @param array<int,int|float> $previous_limits */
	private function applyResourceLimits( array &$previous_limits, string $source ): void {
		$limits = apply_filters(
			'pdev_image_optimizer_imagick_resource_limits',
			array(
				\Imagick::RESOURCETYPE_MEMORY => self::MEMORY_LIMIT_BYTES,
				\Imagick::RESOURCETYPE_MAP    => self::MAP_LIMIT_BYTES,
				\Imagick::RESOURCETYPE_DISK   => self::DISK_LIMIT_BYTES,
				\Imagick::RESOURCETYPE_TIME   => self::TIME_LIMIT_SECONDS,
				\Imagick::RESOURCETYPE_THREAD => self::THREAD_LIMIT,
			),
			$source
		);

		foreach ( is_array( $limits ) ? $limits : array() as $type => $requested_limit ) {
			$type            = (int) $type;
			$requested_limit = max( 1, (int) $requested_limit );
			$current_limit   = \Imagick::getResourceLimit( $type );
			$enforced_limit  = $current_limit > 0 ? min( $current_limit, $requested_limit ) : $requested_limit;

			$previous_limits[ $type ] = $current_limit;
			if ( ! \Imagick::setResourceLimit( $type, $enforced_limit ) ) {
				throw new RuntimeException(
					esc_html__( 'Image skipped: Imagick could not enforce its safety limits.', 'pdev-image-optimizer' )
				);
			}
		}
	}

	/** @param array<int,int|float> $previous_limits */
	private function restoreResourceLimits( array $previous_limits ): void {
		foreach ( $previous_limits as $type => $limit ) {
			try {
				\Imagick::setResourceLimit( (int) $type, self::restorableLimit( $limit ) );
			} catch ( \ImagickException $exception ) {
				unset( $exception );
			}
		}
	}

	/** ImageMagick 6 reports "no limit" as a float above PHP_INT_MAX, which (int) turns into 0: an instantly expired time limit that kills the process. */
	private static function restorableLimit( int|float $limit ): int {
		return $limit > PHP_INT_MAX ? PHP_INT_MAX : (int) $limit;
	}
}
