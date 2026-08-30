<?php

namespace PDEV\ImageOptimizer\Delivery;

use PDEV\ImageOptimizer\Cloudflare\CloudflareConfig;
use PDEV\ImageOptimizer\Conflicts\ImageConflictDetector;
use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Settings;

final class ApacheRules {

	private const MARKER = 'PDEV Image Optimizer';

	public function sync(): bool {
		if ( ( new ImageConflictDetector() )->hasConfirmedConflict() || $this->isNginx() ) {
			$this->remove();
			return false;
		}

		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			return false;
		}

		$saved    = $this->writeToDirectory( wp_normalize_path( (string) $upload['basedir'] ) );
		$settings = Settings::get();
		$theme    = wp_normalize_path( get_stylesheet_directory() );

		if ( $settings['optimize_theme_images'] ) {
			$saved = $this->writeToDirectory( $theme ) && $saved;
		} else {
			$this->removeFromDirectory( $theme );
		}

		return $saved;
	}

	public function remove(): bool {
		$upload  = wp_upload_dir();
		$removed = true;

		if ( ! empty( $upload['basedir'] ) ) {
			$removed = $this->removeFromDirectory( wp_normalize_path( (string) $upload['basedir'] ) );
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

		$updated = preg_replace(
			'/^[ \t]*# BEGIN PDEV Image Optimizer.*?^[ \t]*# END PDEV Image Optimizer[^\r\n]*(?:\r?\n)?/ms',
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
			'conflict'            => __( 'Conflict: competing image delivery rules detected', 'pdev-image-optimizer' ),
			'nginx'               => __( 'Nginx configuration required', 'pdev-image-optimizer' ),
			'apache_rules_missing' => __( 'Apache rules are not active', 'pdev-image-optimizer' ),
			'theme_rules_missing' => __( 'Upload rules active; theme rules missing', 'pdev-image-optimizer' ),
			default               => __( 'Apache rules active', 'pdev-image-optimizer' ),
		};
	}

	public function statusCode(): string {
		if ( ( new ImageConflictDetector() )->hasConfirmedConflict() ) {
			return 'conflict';
		}

		if ( $this->isNginx() ) {
			return 'nginx';
		}

		$upload         = wp_upload_dir();
		$filesystem     = Filesystem::instance();
		$file           = ! empty( $upload['basedir'] ) ? trailingslashit( (string) $upload['basedir'] ) . '.htaccess' : '';
		$code           = $file && $filesystem->is_readable( $file ) ? $filesystem->get_contents( $file ) : '';
		$uploads_active = is_string( $code ) && str_contains( $code, '# BEGIN ' . self::MARKER );

		if ( ! $uploads_active ) {
			return 'apache_rules_missing';
		}

		if ( Settings::get()['optimize_theme_images'] ) {
			$theme_file = trailingslashit( get_stylesheet_directory() ) . '.htaccess';
			$theme_code = $filesystem->is_readable( $theme_file ) ? $filesystem->get_contents( $theme_file ) : '';
			if ( ! is_string( $theme_code ) || ! str_contains( $theme_code, '# BEGIN ' . self::MARKER ) ) {
				return 'theme_rules_missing';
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

	public function rules(): string {
		return implode( PHP_EOL, $this->lines() );
	}

	/** @return string[] */
	private function lines(): array {
		$settings   = Settings::get();
		$format     = $settings['output_format'];
		$mime       = 'avif' === $format ? 'image/avif' : 'image/webp';
		$extensions = $this->extensionPattern( $settings['source_formats'] );

		if ( '' === $extensions ) {
			return array();
		}

		$lines = array(
			'<IfModule mod_rewrite.c>',
			'  RewriteEngine On',
			"  RewriteCond %{HTTP_ACCEPT} {$mime}",
			"  RewriteCond %{REQUEST_FILENAME}.pio.{$format} -f",
			"  RewriteRule ^(.+\\.({$extensions}))$ $1.pio.{$format} [NC,T={$mime},L]",
			'</IfModule>',
			'<IfModule mod_mime.c>',
			"  AddType {$mime} .{$format}",
			'</IfModule>',
			'<IfModule mod_headers.c>',
			"  <FilesMatch \"(?i)\\.({$extensions})(\\.{$format})?$\">",
			'    Header merge Vary "Accept"',
			'  </FilesMatch>',
			'</IfModule>',
		);

		$cloudflare = new CloudflareConfig();
		if ( ! $cloudflare->sharedCacheSafe() ) {
			array_splice(
				$lines,
				-2,
				0,
				array(
					'    Header always set Cache-Control "private"',
					'    Header always set X-LiteSpeed-Cache-Control "no-cache"',
				)
			);
		}

		return $lines;
	}

	private function writeToDirectory( string $directory ): bool {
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
