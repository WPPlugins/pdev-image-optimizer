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
	private const THREAD_LIMIT       = 1;
	// Imagick passes limits as floats: PHP_INT_MAX rounds up to 2^63, which ImageMagick reads as a negative limit.
	private const NO_LIMIT = PHP_INT_MAX >> 1;
	private const CODERS   = array(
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

	public static function usesImageMagick6(): bool {
		return class_exists( '\Imagick' ) && \Imagick::getVersion()['versionNumber'] < 0x700;
	}

	/**
	 * Whether the server's policy.xml sets a time limit on ImageMagick 6. The limit counts from the first
	 * use in the PHP process and cannot be lifted, so later conversions would silently lose pixels.
	 */
	public static function hasPolicyTimeLimit(): bool {
		if ( ! self::usesImageMagick6() ) {
			return false;
		}

		$limit = \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_TIME );
		if ( $limit >= self::NO_LIMIT ) {
			return false;
		}

		\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_TIME, self::NO_LIMIT );
		$limited = \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_TIME ) < self::NO_LIMIT;
		\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_TIME, self::restorableLimit( $limit ) );

		return $limited;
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
		$image = null;

		try {
			if ( self::hasPolicyTimeLimit() || empty( \Imagick::queryFormats( strtoupper( $format ) ) ) ) {
				return false;
			}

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
			if ( self::usesImageMagick6() ) {
				// Another plugin may have set a time limit earlier in this PHP process.
				$previous_limits[ \Imagick::RESOURCETYPE_TIME ] = \Imagick::getResourceLimit( \Imagick::RESOURCETYPE_TIME );
				\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_TIME, self::NO_LIMIT );
			}
			// An explicit coder stops ImageMagick from sniffing the content into MSL, PostScript or SVG (VU#580079).
			$image = new \Imagick( $coder . ':' . $source );

			if ( $image->getNumberImages() > 1 ) {
				throw new RuntimeException( esc_html__( 'Animated images are not supported.', 'pdev-image-optimizer' ) );
			}

			if ( method_exists( $image, 'autoOrient' ) ) {
				$image->autoOrient();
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
	 * past the web server timeout, which stalls a bulk batch long enough for the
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
				\Imagick::RESOURCETYPE_THREAD => self::THREAD_LIMIT,
			),
			$source
		);
		$limits = is_array( $limits ) ? $limits : array();

		// Never set a time limit: ImageMagick 6 counts it from the first use in the PHP process, and once it
		// expires the WebP encoder reports success with missing pixels. See https://core.trac.wordpress.org/ticket/58202.
		unset( $limits[ \Imagick::RESOURCETYPE_TIME ] );

		foreach ( $limits as $type => $requested_limit ) {
			$type            = (int) $type;
			$requested_limit = max( 1, (int) $requested_limit );
			$current_limit   = \Imagick::getResourceLimit( $type );
			$enforced_limit  = $current_limit > 0 ? min( $current_limit, $requested_limit ) : $requested_limit;

			$previous_limits[ $type ] = $current_limit;
			if ( ! \Imagick::setResourceLimit( $type, self::restorableLimit( $enforced_limit ) ) ) {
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

	/** ImageMagick reports "no limit" as a float at or above PHP_INT_MAX, which (int) turns into 0 or a negative number. */
	private static function restorableLimit( int|float $limit ): int {
		return $limit >= self::NO_LIMIT ? self::NO_LIMIT : (int) $limit;
	}
}
