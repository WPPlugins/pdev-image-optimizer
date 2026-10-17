<?php

namespace PDEV\ImageOptimizer\Conversion;

use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Diagnostics\ErrorLog;
use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Storage\StorageStats;
use PDEV\ImageOptimizer\Optimization\OperationLock;
use RuntimeException;
use Throwable;

final class Converter {

	/** @var DriverInterface[] */
	private array $drivers;
	private bool $automatic_conversion_suspended = false;
	private int $automatic_attachment_id = 0;
	private array $automatic_files = array();

	public function __construct() {
		$this->drivers = array( new ImagickDriver(), new GdDriver() );
	}

	/** @param array<string,mixed>|mixed $metadata Core passes other filters' results unchecked.
	 *  @return array<string,mixed>|mixed
	 */
	public function convertUpdatedAttachment( mixed $metadata, int $attachment_id ): mixed {
		if ( ! is_array( $metadata ) || $this->automatic_conversion_suspended ) {
			return $metadata;
		}

		try {
			if ( $this->automatic_attachment_id !== $attachment_id ) {
				$this->automatic_files = array();
				$this->automatic_attachment_id = $attachment_id;
			}
			OperationLock::run( fn(): array => $this->convertAttachmentFiles( $attachment_id, false, $metadata, true ) );
		} catch ( RuntimeException $exception ) {
			delete_post_meta( $attachment_id, Settings::ATTACHMENT_SIGNATURE_META );
			update_option( Settings::REOPTIMIZE_OPTION, true, false );
		}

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
		return OperationLock::run( fn(): array => $this->convertAttachmentFiles( $attachment_id, $force, $metadata ) );
	}

	private function convertAttachmentFiles( int $attachment_id, bool $force, ?array $metadata, bool $automatic = false ): array {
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
				$fingerprint = $automatic && isset( $this->automatic_files[ $path ] ) ? $this->automaticFingerprint( $path ) : null;
				if ( null !== $fingerprint && ( $this->automatic_files[ $path ] ?? null ) === $fingerprint ) {
					++$result['skipped'];
					$measured_paths[] = $path;
					continue;
				}
				$converted = $this->convertFile( $path, $force );
				++$result[ $converted ? 'converted' : 'skipped' ];
				$measured_paths[] = $path;
				if ( $converted ) {
					$converted_paths[] = $path;
				}
				if ( $automatic ) {
					$this->automatic_files[ $path ] = $this->automaticFingerprint( $path );
				}
			} catch ( Throwable $exception ) {
				unset( $this->automatic_files[ $path ] );
				$result['errors'][] = wp_basename( $path ) . ': ' . $exception->getMessage();
				if ( $exception instanceof ResourceLimitException ) {
					ErrorLog::recordThrowable( $exception, 'image_resource_limit' );
				}
			}
		}
		OperationLock::assertOwned();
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

	/** Only remember sources with no smaller output; existing outputs already have a fast path. */
	private function automaticFingerprint( string $source ): ?array {
		$settings = Settings::get();
		$output = ( new SidecarPath() )->for( $source, $settings['output_format'] );
		$extension = strtolower( pathinfo( $source, PATHINFO_EXTENSION ) );
		$source_key = in_array( $extension, array( 'jpg', 'jpeg' ), true ) ? 'jpeg' : $extension;
		clearstatcache( true, $output );
		if ( ! in_array( $source_key, $settings['source_formats'], true ) || Filesystem::instance()->is_file( $output ) ) {
			return null;
		}
		// Streaming hash also detects rewrites with the same size and timestamp.
		$hash = hash_file( 'sha256', $source );
		return false === $hash ? null : array( Settings::signature( $settings ), $hash );
	}

	public function convertFile( string $source, bool $force = false ): bool {
		return OperationLock::run( fn(): bool => $this->convertSource( $source, $force ) );
	}

	private function convertSource( string $source, bool $force ): bool {
		$settings   = Settings::get();
		$filesystem = Filesystem::instance();
		$extension  = strtolower( pathinfo( $source, PATHINFO_EXTENSION ) );
		$sourceKey  = in_array( $extension, array( 'jpg', 'jpeg' ), true ) ? 'jpeg' : $extension;

		if ( ! $filesystem->is_file( $source ) || ! in_array( $sourceKey, $settings['source_formats'], true ) ) {
			return false;
		}

		// The `.pio.` infix is reserved for this plugin, so the canonical output
		// path derived from a real source file is always ours to write.
		$output = ( new SidecarPath() )->for( $source, $settings['output_format'] );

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

		if ( 'png' === $sourceKey && $this->isAnimatedPng( $source ) ) {
			throw new RuntimeException( esc_html__( 'Animated PNG was skipped.', 'pdev-image-optimizer' ) );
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
			OperationLock::assertOwned();

			if ( ! $filesystem->is_file( $temp ) || 0 === $filesystem->size( $temp ) ) {
				throw new RuntimeException( esc_html__( 'The converted file is empty.', 'pdev-image-optimizer' ) );
			}

			if ( $filesystem->size( $temp ) >= $filesystem->size( $source ) ) {
				if ( $filesystem->is_file( $output ) && ! $filesystem->delete( $output ) ) {
					throw new RuntimeException( esc_html__( 'The previous converted file could not be removed.', 'pdev-image-optimizer' ) );
				}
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

	/**
	 * Remove the optimized files generated from a source image WordPress is
	 * deleting. Hooked on `wp_delete_file`, so it must return the path unchanged.
	 *
	 * A file is only removed when it sits inside a managed root and its name
	 * matches the strict `<name>.<source-ext>.pio.<output-ext>` shape, so a user
	 * file merely named `something.pio.webp` is never touched.
	 */
	public function deleteSidecars( string $path ): string {
		$token = false;
		try {
			// Removing a deleted source's outputs is idempotent, so a busy lock must
			// not leave them being served.
			$token = OperationLock::acquire();
			$this->removeSidecars( $path );
		} catch ( RuntimeException $exception ) {
			// Never interrupt WordPress's own file deletion.
			unset( $exception );
		} finally {
			if ( false !== $token ) {
				OperationLock::release( $token );
			}
		}

		return $path;
	}

	private function removeSidecars( string $path ): void {
		$normalized = wp_normalize_path( (string) $path );
		$extension  = strtolower( pathinfo( $normalized, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ) {
			return;
		}

		if ( ! ( new GeneratedFiles() )->contains( $normalized ) ) {
			return;
		}

		$paths = new SidecarPath();

		foreach ( array( 'webp', 'avif' ) as $format ) {
			$output = $paths->for( $normalized, $format );
			if ( $paths->isGeneratedName( $output ) && is_file( $output ) ) {
				wp_delete_file( $output );
			}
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

	private function isAnimatedGif( string $path ): bool {
		$contents = Filesystem::instance()->get_contents( $path );
		if ( false === $contents ) {
			return false;
		}

		return preg_match_all( '#\x00\x21\xF9\x04.{4}\x00(?:\x2C|\x21)#s', $contents ) > 1;
	}

	/** APNG declares its animation in an `acTL` chunk before the first `IDAT`. */
	private function isAnimatedPng( string $path ): bool {
		$contents = Filesystem::instance()->get_contents( $path );
		if ( false === $contents ) {
			return false;
		}

		$offset = 8;
		while ( $offset + 8 <= strlen( $contents ) ) {
			$type = substr( $contents, $offset + 4, 4 );
			if ( 'acTL' === $type ) {
				return true;
			}
			if ( 'IDAT' === $type ) {
				return false;
			}
			$offset += 12 + unpack( 'N', $contents, $offset )[1];
		}

		return false;
	}
}
