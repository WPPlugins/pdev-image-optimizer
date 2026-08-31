<?php

namespace PDEV\ImageOptimizer\Conversion;

use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Diagnostics\ErrorLog;
use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Storage\SidecarRegistry;
use PDEV\ImageOptimizer\Storage\StorageStats;
use RuntimeException;
use Throwable;

final class Converter {

	/** @var DriverInterface[] */
	private array $drivers;
	private bool $automatic_conversion_suspended = false;

	public function __construct() {
		$this->drivers = array( new ImagickDriver(), new GdDriver() );
	}

	/** @param array<string,mixed> $metadata
	 *  @return array<string,mixed>
	 */
	public function convertUpdatedAttachment( array $metadata, int $attachment_id ): array {
		if ( $this->automatic_conversion_suspended ) {
			return $metadata;
		}

		$this->convertAttachment( $attachment_id, false, $metadata );

		return $metadata;
	}

	public function suspendAutomaticConversion(): void {
		$this->automatic_conversion_suspended = true;
	}

	public function resumeAutomaticConversion(): void {
		$this->automatic_conversion_suspended = false;
	}

	/** @return array{files:int,converted:int,skipped:int,errors:string[],storage:array<string,int>} */
	public function convertAttachment( int $attachment_id, bool $force = false, ?array $metadata = null ): array {
		$result          = array(
			'files'     => 0,
			'converted' => 0,
			'skipped'   => 0,
			'errors'    => array(),
			'storage'   => StorageStats::emptyMeasurement(),
		);
		$measured_paths  = array();
		$converted_paths = array();

		foreach ( ( new AttachmentFiles() )->get( $attachment_id, $metadata ) as $path ) {
			++$result['files'];
			try {
				$converted = $this->convertFile( $path, $force );
				if ( $converted ) {
					$this->recordConvertedOutput( $path, 'attachment', $attachment_id );
				}
				++$result[ $converted ? 'converted' : 'skipped' ];
				$measured_paths[] = $path;
				if ( $converted ) {
					$converted_paths[] = $path;
				}
			} catch ( Throwable $exception ) {
				$result['errors'][] = wp_basename( $path ) . ': ' . $exception->getMessage();
				if ( $exception instanceof ResourceLimitException ) {
					ErrorLog::recordThrowable( $exception, 'image_resource_limit' );
				}
			}
		}
		$result['storage'] = StorageStats::measurePaths( $measured_paths, $converted_paths );

		if ( 0 === $result['files'] ) {
			$result['errors'][] = __( 'No supported source files were found for this attachment.', 'pdev-image-optimizer' );
		}

		if ( $result['files'] > 0 && array() === $result['errors'] ) {
			update_post_meta( $attachment_id, Settings::ATTACHMENT_SIGNATURE_META, Settings::signature() );
		} else {
			delete_post_meta( $attachment_id, Settings::ATTACHMENT_SIGNATURE_META );
		}

		return $result;
	}

	public function convertFile( string $source, bool $force = false ): bool {
		$settings   = Settings::get();
		$filesystem = Filesystem::instance();
		$extension  = strtolower( pathinfo( $source, PATHINFO_EXTENSION ) );
		$sourceKey  = in_array( $extension, array( 'jpg', 'jpeg' ), true ) ? 'jpeg' : $extension;

		if ( ! $filesystem->is_file( $source ) || ! in_array( $sourceKey, $settings['source_formats'], true ) ) {
			return false;
		}

		$output   = ( new SidecarPath() )->for( $source, $settings['output_format'] );
		$registry = new SidecarRegistry();
		if (
			$filesystem->is_file( $output )
			&& ! $registry->isOwnedOutput( $source, $output, $settings['output_format'] )
			&& ! $this->isReclaimableSidecar( $output, $settings['output_format'] )
		) {
			throw new RuntimeException( esc_html__( 'A file with PDEV’s reserved optimized-image name already exists and was not created by PDEV. It was not replaced.', 'pdev-image-optimizer' ) );
		}

		if ( ! $force && $filesystem->is_file( $output ) && $filesystem->mtime( $output ) >= $filesystem->mtime( $source ) ) {
			return false;
		}

		$driver = $this->driverFor( $settings['output_format'] );
		if ( ! $driver ) {
			throw new RuntimeException(
				sprintf(
					/* translators: %s: output image format. */
					esc_html__( 'Neither Imagick nor GD supports %s on this server.', 'pdev-image-optimizer' ),
					esc_html( strtoupper( $settings['output_format'] ) )
				)
			);
		}

		( new ResourceGuard() )->assertSafe( $source, $driver );

		if ( 'gif' === $sourceKey && $this->isAnimatedGif( $source ) ) {
			throw new RuntimeException( esc_html__( 'Animated GIF was skipped.', 'pdev-image-optimizer' ) );
		}

		if ( ! $force && $filesystem->is_file( $output ) && $filesystem->mtime( $output ) >= $filesystem->mtime( $source ) ) {
			return false;
		}

		return $this->writeConvertedFile( $driver, $source, $output, $settings['output_format'], $settings['quality'] );
	}

	private function writeConvertedFile( DriverInterface $driver, string $source, string $output, string $format, int $quality ): bool {
		$filesystem = Filesystem::instance();
		$temp       = wp_tempnam( wp_basename( $output ), dirname( $output ) );
		if ( false === $temp ) {
			throw new RuntimeException( esc_html__( 'Could not create a temporary output file.', 'pdev-image-optimizer' ) );
		}

		try {
			$driver->convert( $source, $temp, $format, $quality );

			if ( ! $filesystem->is_file( $temp ) || 0 === $filesystem->size( $temp ) ) {
				throw new RuntimeException( esc_html__( 'The converted file is empty.', 'pdev-image-optimizer' ) );
			}

			if ( $filesystem->size( $temp ) >= $filesystem->size( $source ) ) {
				$filesystem->delete( $temp );
				return false;
			}

			if ( $filesystem->is_file( $output ) ) {
				$filesystem->delete( $output );
				if ( $filesystem->is_file( $output ) ) {
					throw new RuntimeException( esc_html__( 'The previous converted file could not be replaced.', 'pdev-image-optimizer' ) );
				}
			}

			if ( ! $filesystem->move( $temp, $output, true ) ) {
				throw new RuntimeException( esc_html__( 'The converted file could not be moved into place.', 'pdev-image-optimizer' ) );
			}

			$permissions = $filesystem->getchmod( $source );
			if ( false !== $permissions && '' !== $permissions ) {
				$filesystem->chmod( $output, octdec( $permissions ) & 0000666 );
			}

			return true;
		} finally {
			if ( $filesystem->is_file( $temp ) ) {
				$filesystem->delete( $temp );
			}
		}
	}

	public function deleteSidecars( string $path ): string {
		$filesystem = Filesystem::instance();
		$registry   = new SidecarRegistry();
		$paths      = new SidecarPath();

		foreach ( $registry->recordsForSource( $path ) as $record ) {
			$output = (string) ( $record['output_path'] ?? '' );
			$parsed = $paths->parse( $output );
			if ( null === $parsed || wp_normalize_path( $path ) !== $parsed['source'] ) {
				continue;
			}

			if ( $filesystem->is_file( $output ) ) {
				wp_delete_file( $output );
			}
			if ( ! $filesystem->is_file( $output ) ) {
				$registry->forgetOutput( $output );
			}
		}

		return $path;
	}

	private function recordConvertedOutput( string $source, string $scope, ?int $attachment_id ): void {
		$output = ( new SidecarPath() )->for( $source, Settings::get()['output_format'] );
		try {
			( new SidecarRegistry() )->record( $source, $output, $scope, $attachment_id );
		} catch ( Throwable $exception ) {
			$filesystem = Filesystem::instance();
			if ( $filesystem->is_file( $output ) ) {
				$filesystem->delete( $output );
			}
			throw $exception;
		}
	}

	public function activeDriverName( string $format ): string {
		$driver = $this->driverFor( $format );

		return $driver ? $driver->name() : __( 'Unavailable', 'pdev-image-optimizer' );
	}

	/** @return array<string,array<string,bool>> */
	public function capabilities(): array {
		$result = array();

		foreach ( $this->drivers as $driver ) {
			$result[ $driver->name() ] = array(
				'webp' => $driver->supports( 'webp' ),
				'avif' => $driver->supports( 'avif' ),
			);
		}

		return $result;
	}

	public function driverFor( string $format ): ?DriverInterface {
		foreach ( $this->orderedDrivers() as $driver ) {
			if ( $driver->supports( $format ) ) {
				return $driver;
			}
		}

		return null;
	}

	/**
	 * Driver preference order. Imagick first, GD as a fallback, unless the
	 * `pdev_image_optimizer_preferred_driver` filter returns 'gd' or 'imagick',
	 * which moves that driver to the front. The capability probe still runs, so
	 * forcing a driver that cannot encode the format falls back to the other.
	 *
	 * @return DriverInterface[]
	 */
	private function orderedDrivers(): array {
		$preferred = sanitize_key( (string) apply_filters( 'pdev_image_optimizer_preferred_driver', '' ) );
		if ( 'gd' !== $preferred && 'imagick' !== $preferred ) {
			return $this->drivers;
		}

		$match = array();
		$rest  = array();
		foreach ( $this->drivers as $driver ) {
			if ( 0 === strcasecmp( $driver->name(), $preferred ) ) {
				$match[] = $driver;
			} else {
				$rest[] = $driver;
			}
		}

		return array_merge( $match, $rest );
	}

	/**
	 * Whether an unregistered file sitting at the canonical `.pio.<format>` path
	 * can be treated as an earlier PDEV conversion the registry lost track of,
	 * rather than a foreign file to protect.
	 *
	 * The `.pio.` infix is reserved for this plugin, so a file there that really
	 * is an image of the expected format is almost certainly ours, orphaned from
	 * the registry by a site move, database migration, or restore from backup.
	 * Re-converting it re-establishes the registry record. Anything that is not
	 * such an image keeps the hard refusal.
	 */
	private function isReclaimableSidecar( string $output, string $format ): bool {
		return wp_get_image_mime( $output ) === 'image/' . $format;
	}

	private function isAnimatedGif( string $path ): bool {
		$contents = Filesystem::instance()->get_contents( $path );
		if ( false === $contents ) {
			return false;
		}

		return preg_match_all( '#\x00\x21\xF9\x04.{4}\x00(?:\x2C|\x21)#s', $contents ) > 1;
	}
}
