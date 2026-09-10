<?php

namespace PDEV\ImageOptimizer\Conversion;

use FilesystemIterator;
use PDEV\ImageOptimizer\Filesystem;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Locates the optimized files this plugin generates.
 *
 * Since the ownership index was removed, a generated file is identified purely
 * by its canonical name (`<name>.<source-ext>.pio.<output-ext>`, see
 * SidecarPath::isGeneratedName()) and its location: only files inside the
 * uploads directory or the active theme directory are ever considered ours.
 */
final class GeneratedFiles {

	private const EXCLUDED_DIRS = array( '.git', '.svn', 'node_modules', 'vendor' );

	/** @return string[] Normalised, existing directories that may hold generated files. */
	public function roots(): array {
		$filesystem = Filesystem::instance();
		$roots      = array();

		$upload = wp_upload_dir();
		if ( empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ) {
			$roots[] = wp_normalize_path( (string) $upload['basedir'] );
		}

		$roots[] = wp_normalize_path( get_stylesheet_directory() );

		/**
		 * Directories scanned for generated optimized files. Add a path here if
		 * this site stores media outside the standard uploads and active theme
		 * folders.
		 *
		 * @param string[] $roots
		 */
		$roots = apply_filters( 'pdev_image_optimizer_generated_roots', $roots );
		$roots = is_array( $roots ) ? array_map( 'wp_normalize_path', array_filter( $roots, 'is_string' ) ) : array();

		return array_values(
			array_unique(
				array_filter(
					$roots,
					static fn( string $dir ): bool => '' !== $dir && $filesystem->is_dir( $dir )
				)
			)
		);
	}

	/** Whether a path sits inside one of the managed roots. */
	public function contains( string $path ): bool {
		$path = wp_normalize_path( $path );

		foreach ( $this->roots() as $root ) {
			if ( str_starts_with( $path, trailingslashit( $root ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every generated optimized file under the managed roots.
	 *
	 * @return \Generator<string>
	 */
	public function iterate(): \Generator {
		$paths = new SidecarPath();

		foreach ( $this->roots() as $root ) {
			$source   = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS );
			$filter   = new RecursiveCallbackFilterIterator(
				$source,
				static function ( \SplFileInfo $item ): bool {
					return ! $item->isDir() || ! in_array( $item->getFilename(), self::EXCLUDED_DIRS, true );
				}
			);
			$iterator = new RecursiveIteratorIterator( $filter );

			foreach ( $iterator as $item ) {
				if ( ! $item instanceof \SplFileInfo || ! $item->isFile() ) {
					continue;
				}

				$path = wp_normalize_path( $item->getPathname() );
				if ( $paths->isGeneratedName( $path ) ) {
					yield $path;
				}
			}
		}
	}
}
