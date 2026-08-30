<?php

namespace PDEV\ImageOptimizer\Conversion;

use InvalidArgumentException;

final class SidecarPath {

	public function for( string $source, string $format ): string {
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			throw new InvalidArgumentException( 'Unsupported sidecar format.' );
		}

		return $this->normalize( $source ) . '.pio.' . $format;
	}

	/** @return array{source:string,format:string}|null */
	public function parse( string $output ): ?array {
		$output = $this->normalize( $output );
		if ( 1 !== preg_match( '/^(.+)\\.pio\\.(webp|avif)$/D', $output, $matches ) ) {
			return null;
		}

		return array(
			'source' => $matches[1],
			'format' => $matches[2],
		);
	}

	private function normalize( string $path ): string {
		return str_replace( '\\', '/', $path );
	}
}
