<?php

namespace PDEV\ImageOptimizer\Conversion;

final class AttachmentFiles {

	/** @return string[] */
	public function get( int $attachment_id, ?array $metadata = null ): array {
		$metadata = $metadata ?? wp_get_attachment_metadata( $attachment_id );
		$attached = get_attached_file( $attachment_id );

		if ( ! is_array( $metadata ) || ! is_string( $attached ) || '' === $attached ) {
			return array();
		}

		$files = array( wp_normalize_path( $attached ) );
		$dir   = trailingslashit( wp_normalize_path( dirname( $attached ) ) );

		foreach ( $metadata['sizes'] ?? array() as $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) ) {
				$files[] = $dir . wp_basename( (string) $size['file'] );
			}
		}

		if ( ! empty( $metadata['original_image'] ) ) {
			$files[] = $dir . wp_basename( (string) $metadata['original_image'] );
		}

		return array_values( array_unique( array_filter( $files, 'is_file' ) ) );
	}
}
