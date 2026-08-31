<?php

namespace PDEV\ImageOptimizer\Conversion;

use RuntimeException;

final class GdDriver implements DriverInterface {

	/** @var array<string,bool> */
	private array $support_cache = array();

	public function name(): string {
		return 'GD';
	}

	public function supports( string $format ): bool {
		if ( ! extension_loaded( 'gd' ) || ! function_exists( 'imagecreatetruecolor' ) ) {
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
		$encoder = 'avif' === $format ? 'imageavif' : 'imagewebp';
		if ( ! function_exists( $encoder ) ) {
			return false;
		}

		$image        = imagecreatetruecolor( 1, 1 );
		$buffer_level = ob_get_level();
		if ( false === $image || ! ob_start() ) {
			if ( false !== $image ) {
				imagedestroy( $image );
			}

			return false;
		}

		try {
			$white = imagecolorallocate( $image, 255, 255, 255 );
			imagefill( $image, 0, 0, $white );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed capability probe is handled as an unavailable encoder.
			$saved = @$encoder( $image, null, 50 );
			$blob  = ob_get_clean();
			if ( true !== $saved || ! is_string( $blob ) || '' === $blob ) {
				return false;
			}

			$info          = getimagesizefromstring( $blob );
			$expected_mime = 'avif' === $format ? 'image/avif' : 'image/webp';

			return is_array( $info ) && ( $info['mime'] ?? '' ) === $expected_mime;
		} catch ( \Throwable $exception ) {
			unset( $exception );

			return false;
		} finally {
			while ( $buffer_level < ob_get_level() ) {
				ob_end_clean();
			}
			imagedestroy( $image );
		}
	}

	public function convert( string $source, string $destination, string $format, int $quality ): void {
		$info = wp_getimagesize( $source );
		$mime = is_array( $info ) ? (string) ( $info['mime'] ?? '' ) : '';

		$image = match ( $mime ) {
			'image/jpeg' => function_exists( 'imagecreatefromjpeg' ) ? @imagecreatefromjpeg( $source ) : false,
			'image/png' => function_exists( 'imagecreatefrompng' ) ? @imagecreatefrompng( $source ) : false,
			'image/gif' => function_exists( 'imagecreatefromgif' ) ? @imagecreatefromgif( $source ) : false,
			'image/webp' => function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $source ) : false,
			default => false,
		};

		if ( false === $image ) {
			throw new RuntimeException( esc_html__( 'GD could not read the source image.', 'pdev-image-optimizer' ) );
		}

		if ( 'image/jpeg' === $mime ) {
			$image = $this->applyExifOrientation( $image, $source );
		}

		if ( function_exists( 'imagepalettetotruecolor' ) && ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}

		imagealphablending( $image, false );
		imagesavealpha( $image, true );

		try {
			$saved = 'webp' === $format
				? imagewebp( $image, $destination, $quality )
				: imageavif( $image, $destination, $quality, self::avifSpeed() );
		} finally {
			imagedestroy( $image );
		}

		if ( ! $saved ) {
			throw new RuntimeException( esc_html__( 'GD could not save the converted image.', 'pdev-image-optimizer' ) );
		}
	}

	/**
	 * AVIF encoder speed for GD's imageavif(): 0 (slow, small) to 10 (fast).
	 *
	 * Mirrors the Imagick driver so a slow encode cannot stall a bulk batch long
	 * enough for the web server to drop the connection. Shares the
	 * `pdev_image_optimizer_avif_speed` filter (0-9 there, clamped to 0-10 here).
	 */
	private static function avifSpeed(): int {
		return max( 0, min( 10, (int) apply_filters( 'pdev_image_optimizer_avif_speed', 7 ) ) );
	}

	/** @param \GdImage|resource $image
	 * @return \GdImage|resource
	 */
	private function applyExifOrientation( $image, string $source ) {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return $image;
		}

		$exif        = @exif_read_data( $source );
		$orientation = is_array( $exif ) ? absint( $exif['Orientation'] ?? 1 ) : 1;

		switch ( $orientation ) {
			case 2:
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				break;
			case 3:
				$image = imagerotate( $image, 180, 0 );
				break;
			case 4:
				imageflip( $image, IMG_FLIP_VERTICAL );
				break;
			case 5:
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				$image = imagerotate( $image, -90, 0 );
				break;
			case 6:
				$image = imagerotate( $image, -90, 0 );
				break;
			case 7:
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				$image = imagerotate( $image, 90, 0 );
				break;
			case 8:
				$image = imagerotate( $image, 90, 0 );
				break;
		}

		return $image;
	}
}
