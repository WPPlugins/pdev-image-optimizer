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
		$path     = wp_normalize_path( $path );
		$subsites = $this->subsitesDir();
		if ( '' !== $subsites && str_starts_with( $path, $subsites . '/' ) ) {
			return false;
		}

		foreach ( $this->roots() as $root ) {
			if ( str_starts_with( $path, trailingslashit( $root ) ) ) {
				return true;
			}
		}

		return false;
	}

	/** On a multisite main site, `uploads/sites/` holds the other sites' files. */
	private function subsitesDir(): string {
		if ( ! is_multisite() || ! is_main_site() ) {
			return '';
		}

		$upload = wp_upload_dir();

		return empty( $upload['basedir'] ) ? '' : wp_normalize_path( trailingslashit( (string) $upload['basedir'] ) . 'sites' );
	}

	/**
	 * Resume a directory walk. The server-owned stack contains directory offsets,
	 * not file lists. Directory changes between requests may require another scan.
	 *
	 * @param array<int,array{path:string,offset:int}> $stack
	 * @return array{paths:string[],visited:int,unreadable:int}
	 */
	public function scanBatch( array &$stack, int $limit = 500, int $max_paths = 500 ): array {
		$result = array( 'paths' => array(), 'visited' => 0, 'unreadable' => 0 );
		$deadline = microtime( true ) + 1.0;
		$sidecars = new SidecarPath();
		$roots = $this->roots();
		$subsites = $this->subsitesDir();
		$open = array();
		while ( $stack && $result['visited'] < $limit && count( $result['paths'] ) < $max_paths && microtime( true ) < $deadline ) {
			$key = array_key_last( $stack );
			$frame = $stack[ $key ];
			// A symlinked root (e.g. shared uploads) is allowed; links below it are not.
			if ( is_link( $frame['path'] ) && ! in_array( $frame['path'], $roots, true ) ) {
				array_pop( $stack );
				++$result['visited'];
				continue;
			}
			try {
				if ( ! isset( $open[ $frame['path'] ] ) ) {
					$iterator = new \DirectoryIterator( $frame['path'] );
					$iterator->seek( $frame['offset'] );
					$open[ $frame['path'] ] = $iterator;
				}
				$iterator = $open[ $frame['path'] ];
			} catch ( \UnexpectedValueException $exception ) {
				array_pop( $stack );
				++$result['unreadable'];
				++$result['visited'];
				continue;
			} catch ( \OutOfBoundsException $exception ) {
				array_pop( $stack );
				continue;
			}
			$descend = false;
			while ( $iterator->valid() && $result['visited'] < $limit && count( $result['paths'] ) < $max_paths && ( 0 === $result['visited'] || microtime( true ) < $deadline ) ) {
				++$result['visited'];
				$stack[ $key ]['offset'] = $iterator->key() + 1;
				if ( ! $iterator->isDot() && ! $iterator->isLink() ) {
					$path = wp_normalize_path( $iterator->getPathname() );
					if ( $iterator->isDir() && ! in_array( $iterator->getFilename(), self::EXCLUDED_DIRS, true ) && $path !== $subsites ) {
						$stack[] = array( 'path' => $path, 'offset' => 0 );
						$descend = true;
						$iterator->next();
						break;
					}
					if ( $iterator->isFile() && ( $sidecars->isGeneratedName( $path ) || $sidecars->isTempName( $path ) ) ) {
						$result['paths'][] = $path;
					}
				}
				$iterator->next();
			}
			if ( ! $descend && ! $iterator->valid() ) {
				unset( $open[ $frame['path'] ] );
				array_pop( $stack );
			}
		}
		return $result;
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
