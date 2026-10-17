<?php

namespace PDEV\ImageOptimizer\Thumbnails;

use PDEV\ImageOptimizer\Conversion\Converter;
use PDEV\ImageOptimizer\Diagnostics\ErrorLog;
use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Optimization\OperationLock;
use RuntimeException;
use Throwable;

final class ThumbnailService {

	private Converter $converter;

	public function __construct( Converter $converter ) {
		$this->converter = $converter;
	}

	/** @return string[] */
	public function registeredSizes(): array {
		return array_keys( wp_get_registered_image_subsizes() );
	}

	/** @return string[] */
	public function supportedMimeTypes(): array {
		$candidates = array(
			'image/jpeg',
			'image/png',
			'image/gif',
			'image/webp',
			'image/avif',
			'image/heic',
			'image/bmp',
			'image/x-icon',
			'image/vnd.microsoft.icon',
		);

		return array_values(
			array_filter(
				$candidates,
				static fn( string $mime_type ): bool => wp_image_editor_supports( array( 'mime_type' => $mime_type ) )
			)
		);
	}

	/** @return array{id:int,name:string,missing:string[],obsolete:string[],errors:string[]} */
	public function inspect( int $attachment_id ): array {
		$this->ensureImageFunctions();

		$file   = get_attached_file( $attachment_id );
		$result = array(
			'id'       => $attachment_id,
			'name'     => is_string( $file ) && '' !== $file ? wp_basename( $file ) : get_the_title( $attachment_id ),
			'missing'  => array(),
			'obsolete' => array(),
			'errors'   => array(),
		);

		if ( ! in_array( get_post_mime_type( $attachment_id ), $this->supportedMimeTypes(), true ) ) {
			$result['errors'][] = __( 'This image format does not generate WordPress thumbnails.', 'pdev-image-optimizer' );
			return $result;
		}

		if ( ! is_string( $file ) || '' === $file || ! is_file( $file ) ) {
			$result['errors'][] = __( 'The attached image file cannot be found.', 'pdev-image-optimizer' );
			return $result;
		}

		if ( 'image/heic' !== get_post_mime_type( $attachment_id ) && ! file_is_displayable_image( $file ) ) {
			$result['errors'][] = __( 'This image file cannot be processed by the WordPress image editor.', 'pdev-image-optimizer' );
			return $result;
		}

		$metadata     = wp_get_attachment_metadata( $attachment_id );
		$registered   = wp_get_registered_image_subsizes();
		$stored_sizes = is_array( $metadata ) && isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] )
			? $metadata['sizes']
			: array();
		$directory    = trailingslashit( wp_normalize_path( dirname( $file ) ) );
		$missing      = array_keys( wp_get_missing_image_subsizes( $attachment_id ) );
		$obsolete     = array();

		foreach ( $stored_sizes as $size_name => $size ) {
			$size_file = is_array( $size ) && ! empty( $size['file'] )
				? $directory . wp_basename( (string) $size['file'] )
				: '';

			if ( isset( $registered[ $size_name ] ) && ( '' === $size_file || ! is_file( $size_file ) ) ) {
				$missing[] = (string) $size_name;
			}
			if ( ! isset( $registered[ $size_name ] ) && '' !== $size_file && is_file( $size_file ) ) {
				$obsolete[] = (string) $size_name;
			}
		}

		$result['missing']  = array_values( array_unique( $missing ) );
		$result['obsolete'] = array_values( array_unique( $obsolete ) );

		return $result;
	}

	/**
	 * @return array{
	 *     id:int,name:string,success:bool,changed:bool,created:int,removed:int,
	 *     missing:string[],obsolete:string[],errors:string[]
	 * }
	 */
	public function process( int $attachment_id, string $mode ): array {
		return OperationLock::run( fn(): array => $this->processImage( $attachment_id, $mode ) );
	}

	private function processImage( int $attachment_id, string $mode ): array {
		$this->ensureImageFunctions();

		$before = $this->inspect( $attachment_id );
		$result = array(
			'id'       => $attachment_id,
			'name'     => $before['name'],
			'success'  => array() === $before['errors'],
			'changed'  => false,
			'created'  => 0,
			'removed'  => 0,
			'missing'  => $before['missing'],
			'obsolete' => $before['obsolete'],
			'errors'   => $before['errors'],
		);

		if ( array() !== $result['errors'] || 'scan' === $mode ) {
			return $result;
		}

		if ( 'missing' === $mode && array() === $before['missing'] ) {
			return $result;
		}

		$old_metadata  = wp_get_attachment_metadata( $attachment_id );
		$old_files     = $this->intermediateFiles( $attachment_id, $old_metadata );
		$attached_meta = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$metadata      = array();

		$this->converter->suspendAutomaticConversion();
		try {
			if ( 'force' === $mode ) {
				// Regenerate from the original upload, not its -scaled/-rotated copy.
				$file = wp_get_original_image_path( $attachment_id );
				if ( ! is_string( $file ) || '' === $file || ! is_file( $file ) ) {
					$file = get_attached_file( $attachment_id );
				}
				if ( ! is_string( $file ) || '' === $file || ! is_file( $file ) ) {
					throw new RuntimeException( __( 'The attached image file cannot be found.', 'pdev-image-optimizer' ) );
				}

				$metadata = wp_generate_attachment_metadata( $attachment_id, $file );
				if ( array() === $metadata ) {
					throw new RuntimeException( __( 'WordPress could not regenerate attachment metadata.', 'pdev-image-optimizer' ) );
				}
				wp_update_attachment_metadata( $attachment_id, $metadata );

				// A failing image editor still returns metadata, just without sizes.
				if ( array() !== $this->inspect( $attachment_id )['missing'] ) {
					if ( is_array( $old_metadata ) ) {
						wp_update_attachment_metadata( $attachment_id, $old_metadata );
					}
					throw new RuntimeException( __( 'WordPress could not regenerate all image sizes. The existing thumbnails were kept.', 'pdev-image-optimizer' ) );
				}
			} else {
				if ( is_array( $old_metadata ) ) {
					foreach ( $before['missing'] as $missing_size ) {
						unset( $old_metadata['sizes'][ $missing_size ] );
					}
					wp_update_attachment_metadata( $attachment_id, $old_metadata );
				}
				$metadata = wp_update_image_subsizes( $attachment_id );
				if ( is_wp_error( $metadata ) ) {
					throw new RuntimeException( $metadata->get_error_message() );
				}
			}
		} catch ( Throwable $exception ) {
			$result['errors'][] = $exception->getMessage();
			ErrorLog::recordThrowable( $exception, 'thumbnail_operation_failed' );
		} finally {
			$this->converter->resumeAutomaticConversion();
		}

		if ( array() !== $result['errors'] || ! is_array( $metadata ) ) {
			$result['success'] = false;
			return $result;
		}

		$new_files = $this->intermediateFiles( $attachment_id, $metadata );
		if ( 'force' === $mode && ! $this->sharesAttachedFile( $attachment_id, $attached_meta ) ) {
			foreach ( array_diff( $old_files, $new_files ) as $obsolete_file ) {
				if ( is_file( $obsolete_file ) ) {
					wp_delete_file( $obsolete_file );
					++$result['removed'];
				}
			}
		}

		$after              = $this->inspect( $attachment_id );
		$result['created']  = 'force' === $mode
			? count( $new_files )
			: max( 0, count( $before['missing'] ) - count( $after['missing'] ) );
		$result['changed']  = $result['created'] > 0 || $result['removed'] > 0;
		$result['missing']  = $after['missing'];
		$result['obsolete'] = $after['obsolete'];
		$result['errors']   = array_merge( $result['errors'], $after['errors'] );

		if ( array() !== $after['missing'] ) {
			$result['errors'][] = sprintf(
				/* translators: %d: number of image sizes that WordPress could not generate. */
				_n(
					'WordPress could not generate %d image size.',
					'WordPress could not generate %d image sizes.',
					count( $after['missing'] ),
					'pdev-image-optimizer'
				),
				count( $after['missing'] )
			);
		}

		if ( $result['changed'] ) {
			foreach ( $new_files as $new_file ) {
				$this->converter->deleteSidecars( $new_file );
			}
			if ( $this->shouldOptimize( $attachment_id ) ) {
				delete_post_meta( $attachment_id, Settings::ATTACHMENT_SIGNATURE_META );
				update_option( Settings::REOPTIMIZE_OPTION, true, false );
				Settings::resetOptimizationJob();
			}
		}

		$result['success'] = array() === $result['errors'];

		return $result;
	}

	/** @param array<string,mixed>|false $metadata
	 *  @return string[]
	 */
	private function intermediateFiles( int $attachment_id, $metadata ): array {
		$attached = get_attached_file( $attachment_id );
		if ( ! is_string( $attached ) || '' === $attached || ! is_array( $metadata ) ) {
			return array();
		}

		$directory = trailingslashit( wp_normalize_path( dirname( $attached ) ) );
		$files     = array();
		foreach ( $metadata['sizes'] ?? array() as $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) ) {
				$files[] = $directory . wp_basename( (string) $size['file'] );
			}
		}

		return array_values( array_unique( $files ) );
	}

	// Duplicated attachments (e.g. WPML translations) point at the same files.
	private function sharesAttachedFile( int $attachment_id, string $attached_meta ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One bounded lookup before deleting shared files.
		return '' !== $attached_meta && null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1",
				$attached_meta,
				$attachment_id
			)
		);
	}

	private function shouldOptimize( int $attachment_id ): bool {
		return in_array( get_post_mime_type( $attachment_id ), Settings::sourceMimeTypes(), true );
	}

	private function ensureImageFunctions(): void {
		if ( ! function_exists( 'wp_update_image_subsizes' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
	}
}
