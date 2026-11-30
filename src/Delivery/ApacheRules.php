<?php

namespace PDEV\ImageOptimizer\Delivery;

use PDEV\ImageOptimizer\Cloudflare\CloudflareConfig;
use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Settings;

final class ApacheRules {

	private const MARKER = 'PDEV Image Optimizer';

	public function sync(): bool {
		if ( $this->isNginx() ) {
			$this->remove();
			return false;
		}

		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return false;
		}

		if ( ! Settings::get()['optimize_theme_images'] && ! is_multisite() ) {
			// Other sites in a network may still use this theme directory.
			$this->removeFromDirectory( wp_normalize_path( get_stylesheet_directory() ) );
		}

		$saved      = true;
		$root_paths = array();
		foreach ( $this->directories() as $directory ) {
			$path = $this->rootPathFor( $directory );
			if ( '' === $path ) {
				$saved = $this->writeToDirectory( $directory ) && $saved;
				continue;
			}

			$this->removeFromDirectory( $directory );
			$root_paths[] = $path;
		}

		// A network shares one root file while formats are a per-site setting.
		return is_multisite() ? $saved : $this->writeRoot( $root_paths ) && $saved;
	}

	public function remove( bool $theme = true ): bool {
		$upload  = wp_upload_dir();
		$removed = is_multisite() || $this->writeRoot( array() );

		if ( ! empty( $upload['basedir'] ) ) {
			$removed = $this->removeFromDirectory( wp_normalize_path( (string) $upload['basedir'] ) ) && $removed;
		}

		if ( ! $theme ) {
			return $removed;
		}

		return $this->removeFromDirectory( wp_normalize_path( get_stylesheet_directory() ) ) && $removed;
	}

	public function removeFromDirectory( string $directory ): bool {
		$file       = trailingslashit( wp_normalize_path( $directory ) ) . '.htaccess';
		$filesystem = Filesystem::instance();
		if ( ! $filesystem->is_file( $file ) ) {
			return true;
		}

		$code = $filesystem->is_readable( $file ) ? $filesystem->get_contents( $file ) : false;
		if ( false === $code || ! $filesystem->is_writable( $file ) ) {
			return false;
		}

		// insert_with_markers() puts one blank line before an appended block; take it back out.
		$updated = preg_replace(
			'/(?:^[ \t]*\r?\n)?^[ \t]*# BEGIN PDEV Image Optimizer.*?^[ \t]*# END PDEV Image Optimizer[^\r\n]*(?:\r?\n)?/ms',
			'',
			$code
		);

		if ( ! is_string( $updated ) || $updated === $code ) {
			return true;
		}

		if ( '' === trim( $updated ) ) {
			$filesystem->delete( $file );
			return ! $filesystem->is_file( $file );
		}

		return $filesystem->put_contents( $file, ltrim( $updated ), FS_CHMOD_FILE );
	}

	public function status( ?string $code = null ): string {
		return match ( $code ?? $this->statusCode() ) {
			'nginx'               => __( 'Nginx configuration required', 'pdev-image-optimizer' ),
			'apache_rules_missing' => __( 'Apache rules are not active', 'pdev-image-optimizer' ),
			'root_rules_conflict' => __( 'Apache rules must be added to the site .htaccess manually', 'pdev-image-optimizer' ),
			'theme_rules_missing' => __( 'Upload rules active; theme rules missing', 'pdev-image-optimizer' ),
			default               => __( 'Apache rules active', 'pdev-image-optimizer' ),
		};
	}

	public function statusCode(): string {
		if ( $this->isNginx() ) {
			return 'nginx';
		}

		$upload  = wp_upload_dir();
		$uploads = ! empty( $upload['basedir'] ) ? $this->directoryState( wp_normalize_path( (string) $upload['basedir'] ) ) : 'missing';
		if ( 'active' !== $uploads ) {
			return 'conflict' === $uploads ? 'root_rules_conflict' : 'apache_rules_missing';
		}

		if ( Settings::get()['optimize_theme_images'] ) {
			$theme = $this->directoryState( wp_normalize_path( get_stylesheet_directory() ) );
			if ( 'active' !== $theme ) {
				return 'conflict' === $theme ? 'root_rules_conflict' : 'theme_rules_missing';
			}
		}

		return 'apache_rules_active';
	}

	public function isNginx(): bool {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] )
			? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) )
			: '';

		return str_contains( $software, 'nginx' );
	}

	/**
	 * Whether the site root .htaccess has rewrite rules for this directory or a
	 * parent of it (e.g. a media protection plugin guarding wp-content/uploads).
	 * A RewriteEngine in the directory's own .htaccess would stop Apache from
	 * applying those rules there, so PDEV must not write one.
	 */
	public function rootRulesCover( string $directory ): bool {
		$path = $this->relativePath( $directory );
		$code = '' !== $path ? $this->rootCode() : '';
		if ( '' === $code ) {
			return false;
		}

		$code = (string) preg_replace( '/^[ \t]*# BEGIN (WordPress|' . self::MARKER . ').*?^[ \t]*# END \1/ms', '', $code );
		preg_match_all( '/^[ \t]*Rewrite(?:Rule|Cond)[ \t].*$/mi', str_replace( '\\', '', $code ), $lines );

		do {
			foreach ( $lines[0] as $line ) {
				if ( false !== stripos( $line, $path ) ) {
					return true;
				}
			}
			$path = dirname( $path );
		} while ( str_contains( $path, '/' ) );

		return false;
	}

	public function rules(): string {
		return implode( PHP_EOL, $this->lines() );
	}

	public function usesRootFile(): bool {
		return ! is_multisite() && str_contains( $this->rootCode(), '# BEGIN ' . self::MARKER );
	}

	/** The marked block for the site root .htaccess, covering every folder the root rules guard. */
	public function rootRules(): string {
		$paths = array_filter( array_map( array( $this, 'relativePath' ), array_filter( $this->directories(), array( $this, 'rootRulesCover' ) ) ) );
		$lines = array() === $paths ? array() : $this->lines( $paths );

		return implode( PHP_EOL, array_merge( array( '# BEGIN ' . self::MARKER ), $lines, array( '# END ' . self::MARKER ) ) );
	}

	/**
	 * @param string[] $root_paths Folders relative to the site root; empty for a block that lives in the folder itself.
	 * @return string[]
	 */
	private function lines( array $root_paths = array() ): array {
		$settings   = Settings::get();
		$format     = $settings['output_format'];
		$mime       = 'avif' === $format ? 'image/avif' : 'image/webp';
		$extensions = $this->extensionPattern( $settings['source_formats'] );

		if ( '' === $extensions ) {
			return array();
		}

		$headers = array( 'Header merge Vary "Accept"' );
		if ( ! ( new CloudflareConfig() )->sharedCacheSafe() ) {
			$headers[] = 'Header always set Cache-Control "private"';
			$headers[] = 'Header always set X-LiteSpeed-Cache-Control "no-cache"';
		}

		if ( array() !== $root_paths ) {
			// The root file serves the whole site, so both the rewrite and the headers
			// name the folders. SetEnvIf runs again after the internal rewrite, which
			// is why the pattern also accepts the optimized file name.
			$folders = '(?:' . implode( '|', array_map( array( $this, 'quote' ), $root_paths ) ) . ')/';
			$base    = $this->quote( trailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) );

			return array_merge(
				array(
					'<IfModule mod_headers.c>',
					'  <IfModule mod_setenvif.c>',
					'    <IfModule mod_rewrite.c>',
					'      RewriteEngine On',
					"      RewriteCond %{HTTP_ACCEPT} {$mime}",
					'      RewriteCond %{REQUEST_FILENAME} -f',
					"      RewriteCond %{REQUEST_FILENAME}.pio.{$format} -f",
					"      RewriteRule ^({$folders}.+\\.({$extensions}))$ $1.pio.{$format} [NC,T={$mime},L]",
					'    </IfModule>',
					"    SetEnvIfNoCase Request_URI \"^{$base}{$folders}.+\\.({$extensions})(\\.pio\\.{$format})?$\" pdev_image_optimizer",
				),
				array_map( static fn( string $header ): string => "    {$header} env=pdev_image_optimizer", $headers ),
				array(
					'  </IfModule>',
					'</IfModule>',
					'<IfModule mod_mime.c>',
					"  AddType {$mime} .{$format}",
					'</IfModule>',
				)
			);
		}

		// Without mod_headers there is no Vary: Accept and caches could store the
		// wrong variant, so the rewrite only runs when both modules are loaded.
		return array_merge(
			array(
				'<IfModule mod_headers.c>',
				'  <IfModule mod_rewrite.c>',
				'    RewriteEngine On',
				"    RewriteCond %{HTTP_ACCEPT} {$mime}",
				'    RewriteCond %{REQUEST_FILENAME} -f',
				"    RewriteCond %{REQUEST_FILENAME}.pio.{$format} -f",
				"    RewriteRule ^(.+\\.({$extensions}))$ $1.pio.{$format} [NC,T={$mime},L]",
				'  </IfModule>',
				'</IfModule>',
				'<IfModule mod_mime.c>',
				"  AddType {$mime} .{$format}",
				'</IfModule>',
				'<IfModule mod_headers.c>',
				"  <FilesMatch \"(?i)\\.({$extensions})(\\.pio\\.{$format})?$\">",
			),
			array_map( static fn( string $header ): string => "    {$header}", $headers ),
			array(
				'  </FilesMatch>',
				'</IfModule>',
			)
		);
	}

	/** @return string[] Folders whose images PDEV serves: uploads, plus the active theme when enabled. */
	private function directories(): array {
		$upload      = wp_upload_dir();
		$directories = empty( $upload['basedir'] ) ? array() : array( wp_normalize_path( (string) $upload['basedir'] ) );
		if ( Settings::get()['optimize_theme_images'] ) {
			$directories[] = wp_normalize_path( get_stylesheet_directory() );
		}

		return $directories;
	}

	private function quote( string $path ): string {
		// phpcs:ignore WordPress.PHP.PregQuoteDelimiter.Missing -- Escapes for an Apache pattern, which has no delimiter.
		return preg_quote( $path );
	}

	private function homePath(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		return trailingslashit( wp_normalize_path( get_home_path() ) );
	}

	private function relativePath( string $directory ): string {
		$home = $this->homePath();

		return str_starts_with( $directory, $home ) ? trim( substr( $directory, strlen( $home ) ), '/' ) : '';
	}

	private function rootCode(): string {
		$file       = $this->homePath() . '.htaccess';
		$filesystem = Filesystem::instance();
		$code       = $filesystem->is_readable( $file ) ? $filesystem->get_contents( $file ) : '';

		return is_string( $code ) ? $code : '';
	}

	/** Root-relative path when this folder's rules belong in the site root .htaccess, otherwise ''. */
	private function rootPathFor( string $directory ): string {
		if ( is_multisite() || ! $this->rootRulesCover( $directory ) ) {
			return '';
		}

		$path = $this->relativePath( $directory );

		// A space or quote cannot be written into a rewrite pattern safely.
		return 1 === preg_match( '/[\s"]/', $path ) ? '' : $path;
	}

	/** @return string 'active', 'missing', or 'conflict' when the rules must go into the root file by hand. */
	private function directoryState( string $directory ): string {
		if ( $this->rootRulesCover( $directory ) ) {
			preg_match( '/^[ \t]*# BEGIN ' . self::MARKER . '.*?^[ \t]*# END ' . self::MARKER . '/ms', $this->rootCode(), $block );

			return str_contains( $block[0] ?? '', $this->quote( $this->relativePath( $directory ) ) ) ? 'active' : 'conflict';
		}

		$filesystem = Filesystem::instance();
		$file       = trailingslashit( $directory ) . '.htaccess';
		$code       = $filesystem->is_readable( $file ) ? $filesystem->get_contents( $file ) : '';

		return is_string( $code ) && str_contains( $code, '# BEGIN ' . self::MARKER ) ? 'active' : 'missing';
	}

	/** @param string[] $paths Root-relative folders; an empty list removes the block. */
	private function writeRoot( array $paths ): bool {
		$home = $this->homePath();
		if ( array() === $paths ) {
			return $this->removeFromDirectory( $home );
		}

		if ( ! Filesystem::instance()->is_writable( $home . '.htaccess' ) ) {
			return false;
		}

		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		return insert_with_markers( $home . '.htaccess', self::MARKER, $this->lines( $paths ) );
	}

	private function writeToDirectory( string $directory ): bool {
		if ( $this->rootRulesCover( $directory ) ) {
			$this->removeFromDirectory( $directory );
			return false;
		}

		$filesystem = Filesystem::instance();
		if ( ! $filesystem->is_dir( $directory ) || ! $filesystem->is_writable( $directory ) ) {
			return false;
		}

		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		return insert_with_markers( trailingslashit( $directory ) . '.htaccess', self::MARKER, explode( PHP_EOL, $this->rules() ) );
	}

	/** @param string[] $sources */
	private function extensionPattern( array $sources ): string {
		$map        = array(
			'jpeg' => 'jpe?g',
			'png'  => 'png',
			'gif'  => 'gif',
			'webp' => 'webp',
		);
		$extensions = array_intersect_key( $map, array_flip( $sources ) );

		return implode( '|', $extensions );
	}
}
