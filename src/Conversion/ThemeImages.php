<?php

namespace PDEV\ImageOptimizer\Conversion;

use FilesystemIterator;
use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Diagnostics\ErrorLog;
use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Storage\SidecarRegistry;
use PDEV\ImageOptimizer\Storage\StorageStats;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

final class ThemeImages {

	private Converter $converter;

	public function __construct( Converter $converter ) {
		$this->converter = $converter;
	}

	public function directory(): string {
		return wp_normalize_path( get_stylesheet_directory() );
	}

	/** @return string[] */
	public function scan(): array {
		if ( ! Settings::get()['optimize_theme_images'] ) {
			return array();
		}

		$root       = $this->directory();
		$filesystem = Filesystem::instance();
		if ( ! $filesystem->is_dir( $root ) || ! $filesystem->is_readable( $root ) ) {
			return array();
		}

		$excluded = array( '.git', '.svn', 'node_modules', 'vendor' );
		$source   = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS );
		$filter   = new RecursiveCallbackFilterIterator(
			$source,
			static function ( \SplFileInfo $item ) use ( $excluded ): bool {
				return ! $item->isDir() || ! in_array( $item->getFilename(), $excluded, true );
			}
		);
		$iterator = new RecursiveIteratorIterator( $filter );
		$settings = Settings::get();
		$paths    = array();

		foreach ( $iterator as $item ) {
			if ( ! $item instanceof \SplFileInfo || ! $item->isFile() ) {
				continue;
			}

			$path = wp_normalize_path( $item->getPathname() );
			if ( null !== ( new SidecarPath() )->parse( $path ) ) {
				continue;
			}
			$extension = strtolower( $item->getExtension() );
			$sourceKey = in_array( $extension, array( 'jpg', 'jpeg' ), true ) ? 'jpeg' : $extension;

			if ( ! in_array( $sourceKey, $settings['source_formats'], true ) ) {
				continue;
			}

			$paths[] = $path;
		}

		sort( $paths, SORT_NATURAL | SORT_FLAG_CASE );

		return $paths;
	}

	public function startJob(): void {
		$paths = array_map( array( $this, 'relativePath' ), $this->scan() );

		update_option(
			Settings::THEME_SCAN_OPTION,
			array(
				'signature' => $this->scanSignature(),
				'paths'     => $paths,
			),
			false
		);
	}

	public function finishJob(): void {
		delete_option( Settings::THEME_SCAN_OPTION );
	}

	/** @return array{enabled:bool,total:int,optimized:int,pending:int,directory:string,writable:bool} */
	public function status( bool $use_job_snapshot = false ): array {
		$settings   = Settings::get();
		$root       = $this->directory();
		$paths      = $settings['optimize_theme_images']
			? ( $use_job_snapshot ? $this->jobPaths() : $this->scan() )
			: array();
		$manifest   = $this->manifest();
		$signature  = Settings::signature();
		$optimized  = 0;
		$filesystem = Filesystem::instance();

		foreach ( $paths as $path ) {
			$relative = $this->relativePath( $path );
			$entry    = $manifest[ $relative ] ?? array();

			if (
				( $entry['signature'] ?? '' ) === $signature
				&& (int) ( $entry['mtime'] ?? 0 ) === (int) $filesystem->mtime( $path )
			) {
				++$optimized;
			}
		}

		return array(
			'enabled'   => (bool) $settings['optimize_theme_images'],
			'total'     => count( $paths ),
			'optimized' => $optimized,
			'pending'   => max( 0, count( $paths ) - $optimized ),
			'directory' => $root,
			'writable'  => $filesystem->is_dir( $root ) && $filesystem->is_writable( $root ),
		);
	}

	/** @return array<string,mixed> */
	public function convertBatch( int $offset, int $limit ): array {
		$paths         = $this->jobPaths();
		$manifest      = $this->manifest();
		$filesystem    = Filesystem::instance();
		$signature     = Settings::signature();
		$path_count    = count( $paths );
		$cursor        = min( $offset, $path_count );
		$batch         = array();
		$batch_count   = 0;
		$result        = array(
			'offset'            => $cursor,
			'total'             => $path_count,
			'done'              => false,
			'optimized'         => 0,
			'failed'            => 0,
			'converted'         => 0,
			'skipped'           => 0,
			'already_optimized' => 0,
			'items'             => array(),
			'errors'            => array(),
			'storage'           => StorageStats::emptyMeasurement(),
		);
		$already_paths = array();

		while ( $cursor < $path_count && $batch_count < $limit ) {
			$path     = $paths[ $cursor ];
			$relative = $this->relativePath( $path );
			$entry    = $manifest[ $relative ] ?? array();
			++$cursor;

			if (
				( $entry['signature'] ?? '' ) === $signature
				&& (int) ( $entry['mtime'] ?? 0 ) === (int) $filesystem->mtime( $path )
			) {
				++$result['already_optimized'];
				$already_paths[] = $path;
				continue;
			}

			$batch[] = $path;
			++$batch_count;
		}

		$conversion = $this->convertPaths( $batch );
		foreach ( array( 'optimized', 'failed', 'converted', 'skipped', 'items', 'errors' ) as $key ) {
			$result[ $key ] = $conversion[ $key ];
		}
		$result['storage'] = StorageStats::combine(
			$conversion['storage'],
			StorageStats::measurePaths( $already_paths )
		);

		$result['offset'] = $cursor;
		$result['done']   = $cursor >= $result['total'];

		return $result;
	}

	/** @param string[] $relative_paths
	 *  @return array<string,mixed>
	 */
	public function convertSelected( array $relative_paths ): array {
		$available = array();
		foreach ( $this->scan() as $path ) {
			$available[ $this->relativePath( $path ) ] = $path;
		}

		$paths    = array();
		$resolved = array();
		foreach ( array_unique( $relative_paths ) as $relative_path ) {
			$relative_path = ltrim( wp_normalize_path( $relative_path ), '/' );
			if ( isset( $available[ $relative_path ] ) ) {
				$paths[] = $available[ $relative_path ];
			} else {
				$resolved[] = array(
					'type'      => 'theme',
					'name'      => $relative_path,
					'optimized' => true,
					'converted' => 0,
					'skipped'   => 0,
					'errors'    => array(),
				);
			}
		}

		$result               = $this->convertPaths( $paths );
		$result['optimized'] += count( $resolved );
		$result['items']      = array_merge( $result['items'], $resolved );

		return $result;
	}

	/**
	 * @param string[] $paths
	 * @return array<string,mixed>
	 */
	private function convertPaths( array $paths ): array {
		$manifest        = $this->manifest();
		$result          = array(
			'optimized' => 0,
			'failed'    => 0,
			'converted' => 0,
			'skipped'   => 0,
			'items'     => array(),
			'errors'    => array(),
			'storage'   => StorageStats::emptyMeasurement(),
		);
		$signature       = Settings::signature();
		$filesystem      = Filesystem::instance();
		$measured_paths  = array();
		$converted_paths = array();

		foreach ( $paths as $path ) {
			$converted   = false;
			$optimized   = false;
			$item_errors = array();
			try {
				$converted = $this->converter->convertFile( $path, true );
				if ( $converted ) {
					$output = ( new SidecarPath() )->for( $path, Settings::get()['output_format'] );
					try {
						( new SidecarRegistry() )->record( $path, $output, 'theme', null );
					} catch ( Throwable $exception ) {
						if ( $filesystem->is_file( $output ) ) {
							$filesystem->delete( $output );
						}
						throw $exception;
					}
				}
				++$result[ $converted ? 'converted' : 'skipped' ];
				$manifest[ $this->relativePath( $path ) ] = array(
					'signature' => $signature,
					'mtime'     => (int) $filesystem->mtime( $path ),
				);
				$optimized                                = true;
				++$result['optimized'];
				$measured_paths[] = $path;
				if ( $converted ) {
					$converted_paths[] = $path;
				}
			} catch ( Throwable $exception ) {
				++$result['failed'];
				$item_errors[]      = $exception->getMessage();
				$result['errors'][] = $this->relativePath( $path ) . ': ' . $exception->getMessage();
				if ( $exception instanceof ResourceLimitException ) {
					ErrorLog::recordThrowable( $exception, 'image_resource_limit' );
				}
			}

			$result['items'][] = array(
				'type'      => 'theme',
				'name'      => $this->relativePath( $path ),
				'optimized' => $optimized,
				'converted' => $converted ? 1 : 0,
				'skipped'   => $optimized && ! $converted ? 1 : 0,
				'errors'    => $item_errors,
			);
		}
		$result['storage'] = StorageStats::measurePaths( $measured_paths, $converted_paths );

		update_option( Settings::THEME_MANIFEST_OPTION, $manifest, false );

		return $result;
	}

	/** @return array<string,array{signature:string,mtime:int}> */
	private function manifest(): array {
		$value = get_option( Settings::THEME_MANIFEST_OPTION, array() );

		return is_array( $value ) ? $value : array();
	}

	/** @return string[] */
	private function jobPaths(): array {
		$snapshot = get_option( Settings::THEME_SCAN_OPTION, array() );
		if (
			! is_array( $snapshot )
			|| ! isset( $snapshot['signature'], $snapshot['paths'] )
			|| ! is_array( $snapshot['paths'] )
			|| ! hash_equals( $this->scanSignature(), (string) $snapshot['signature'] )
		) {
			$this->startJob();
			$snapshot = get_option( Settings::THEME_SCAN_OPTION, array() );
		}

		$root  = trailingslashit( $this->directory() );
		$paths = array();
		foreach ( is_array( $snapshot['paths'] ?? null ) ? $snapshot['paths'] : array() as $relative_path ) {
			if ( ! is_string( $relative_path ) ) {
				continue;
			}

			$relative_path = ltrim( wp_normalize_path( $relative_path ), '/' );
			if ( '' === $relative_path || str_contains( $relative_path, '../' ) ) {
				continue;
			}

			$paths[] = $root . $relative_path;
		}

		return $paths;
	}

	private function scanSignature(): string {
		$settings = Settings::get();
		$sources  = $settings['source_formats'];
		sort( $sources );

		$encoded = wp_json_encode(
			array(
				'directory'      => $this->directory(),
				'enabled'        => $settings['optimize_theme_images'],
				'source_formats' => $sources,
			)
		);

		return hash( 'sha256', is_string( $encoded ) ? $encoded : '' );
	}

	private function relativePath( string $path ): string {
		$root = trailingslashit( $this->directory() );

		return ltrim( str_replace( $root, '', wp_normalize_path( $path ) ), '/' );
	}
}
