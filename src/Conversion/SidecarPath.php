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

	/**
	 * Whether a path is a file this plugin generates and may therefore delete.
	 *
	 * Deletion is gated on the full canonical shape `<name>.<source-ext>.pio.<output-ext>`
	 * — a real supported source extension must sit before the reserved `.pio.`
	 * infix. A user file that merely happens to be named `something.pio.webp`
	 * (no source extension) is never recognised and never removed. This is the
	 * sole authority for every delete path: cleanup, the wp_delete_file hook,
	 * and uninstall. `parse()` is only for building paths and skipping files
	 * from conversion, never for authorising a deletion.
	 */
	public function isGeneratedName( string $path ): bool {
		return 1 === preg_match( '/\\.(jpe?g|png|gif|webp)\\.pio\\.(webp|avif)$/iD', $this->normalize( $path ) );
	}

	/**
	 * Whether a path is a conversion temp file (`<name>.<source-ext>.pio-XXXXXX.tmp`
	 * from wp_tempnam()), which a killed request can leave behind.
	 */
	public function isTempName( string $path ): bool {
		return 1 === preg_match( '/\\.(jpe?g|png|gif|webp)\\.pio-[a-z0-9]{6}\\.tmp$/iD', $this->normalize( $path ) );
	}

	private function normalize( string $path ): string {
		return str_replace( '\\', '/', $path );
	}
}
