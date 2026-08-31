<?php

namespace PDEV\ImageOptimizer\Conflicts;

use PDEV\ImageOptimizer\Filesystem;

final class ImageConflictDetector {

	/** @var array<string,mixed>|null */
	private static ?array $cached = null;

	/**
	 * Rewrite-block markers mapped to the plugin file(s) that write them, so a
	 * detected block can be reported as an active competitor or as leftover rules
	 * from a plugin that is no longer installed.
	 *
	 * @var array<string,string[]>
	 */
	private const MARKER_PLUGINS = array(
		'# BEGIN Converter for Media'  => array( 'webp-converter-for-media/webp-converter-for-media.php' ),
		'# BEGIN WebP Converter'       => array( 'webp-converter-for-media/webp-converter-for-media.php' ),
		'# BEGIN WebP Express'         => array( 'webp-express/webp-express.php' ),
		'# BEGIN EWWWIO'               => array(
			'ewww-image-optimizer/ewww-image-optimizer.php',
			'ewww-image-optimizer-cloud/ewww-image-optimizer-cloud.php',
		),
		'# BEGIN EWWW Image Optimizer' => array(
			'ewww-image-optimizer/ewww-image-optimizer.php',
			'ewww-image-optimizer-cloud/ewww-image-optimizer-cloud.php',
		),
		'# BEGIN ShortPixel'           => array( 'shortpixel-image-optimiser/wp-shortpixel.php' ),
		'# BEGIN Imagify'              => array( 'imagify/imagify.php' ),
	);

	/** @return array{confirmed_count:int,potential_count:int,confirmed:array<int,array<string,string>>,potential:array<int,array<string,string>>} */
	public function detect( bool $refresh = false ): array {
		if ( ! $refresh && null !== self::$cached ) {
			return self::$cached;
		}

		$confirmed = $this->rewriteConflicts();
		$potential = $this->activeImagePlugins();

		self::$cached = array(
			'confirmed_count' => count( $confirmed ),
			'potential_count' => count( $potential ),
			'confirmed'       => $confirmed,
			'potential'       => $potential,
		);

		return self::$cached;
	}

	public function hasConfirmedConflict(): bool {
		return $this->detect()['confirmed_count'] > 0;
	}

	/** @return array<int,array<string,string>> */
	private function rewriteConflicts(): array {
		$markers   = array(
			'# BEGIN Converter for Media'  => 'Converter for Media rewrite rules',
			'# BEGIN WebP Converter'       => 'WebP Converter rewrite rules',
			'# BEGIN WebP Express'         => 'WebP Express rewrite rules',
			'# BEGIN EWWWIO'               => 'EWWW Image Optimizer rewrite rules',
			'# BEGIN EWWW Image Optimizer' => 'EWWW Image Optimizer rewrite rules',
			'# BEGIN ShortPixel'           => 'ShortPixel rewrite rules',
			'# BEGIN Imagify'              => 'Imagify rewrite rules',
		);
		$conflicts = array();

		foreach ( $this->rewriteSources() as $source => $file ) {
			$filesystem = Filesystem::instance();
			if ( ! $filesystem->is_readable( $file ) ) {
				continue;
			}

			$contents = $filesystem->get_contents( $file );
			if ( ! is_string( $contents ) || '' === trim( $contents ) ) {
				continue;
			}

			$contents = $this->withoutOwnRules( $contents );
			$matched  = false;
			foreach ( $markers as $marker => $name ) {
				if ( false === stripos( $contents, $marker ) ) {
					continue;
				}

				$active = $this->isAnyPluginActive( self::MARKER_PLUGINS[ $marker ] ?? array() );

				$conflicts[] = array(
					'type'   => 'rewrite_rules',
					'name'   => $name,
					'source' => $source,
					'marker' => $marker,
					'state'  => $active ? 'active' : 'stale',
					'reason' => $active
						? 'The plugin that owns these rules is still active and they may take precedence over PDEV delivery. Turn its WebP or AVIF delivery off, or use it instead of PDEV.'
						: 'Rules left behind by a plugin that is no longer active. They may take precedence over PDEV delivery until the block is removed.',
				);
				$matched     = true;
				break;
			}

			if ( ! $matched && $this->containsGenericModernImageRules( $contents ) ) {
				$conflicts[] = array(
					'type'   => 'rewrite_rules',
					'name'   => 'Custom WebP or AVIF rewrite rules',
					'source' => $source,
					'marker' => '',
					'state'  => 'active',
					'reason' => 'Rewrite rules outside the PDEV block negotiate a modern image format and may take precedence over PDEV delivery.',
				);
			}
		}

		return $conflicts;
	}

	/** @return array<int,array<string,string>> */
	private function activeImagePlugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$active = array_fill_keys( (array) get_option( 'active_plugins', array() ), true );
		if ( is_multisite() ) {
			$active += (array) get_site_option( 'active_sitewide_plugins', array() );
		}

		$self       = plugin_basename( PDEV_IMAGE_OPTIMIZER_FILE );
		$candidates = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( $self === $file || ! isset( $active[ $file ] ) ) {
				continue;
			}

			$name        = sanitize_text_field( (string) ( $data['Name'] ?? $file ) );
			$description = wp_strip_all_tags( (string) ( $data['Description'] ?? '' ) );
			$text_domain = sanitize_key( (string) ( $data['TextDomain'] ?? '' ) );
			$haystack    = strtolower( $file . ' ' . $name . ' ' . $description . ' ' . $text_domain );

			if ( ! $this->looksImageRelated( $haystack ) ) {
				continue;
			}

			$candidates[] = array(
				'type'   => 'active_plugin',
				'name'   => $name,
				'source' => 'active plugins',
				'reason' => 'This active plugin appears to optimize, convert, deliver, or offload images. Verify that overlapping WebP, AVIF, CDN, or rewrite delivery is disabled.',
			);
		}

		usort(
			$candidates,
			static fn( array $left, array $right ): int => strcasecmp( $left['name'], $right['name'] )
		);

		return $candidates;
	}

	/** @param string[] $plugins */
	private function isAnyPluginActive( array $plugins ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( $plugins as $plugin ) {
			if ( is_plugin_active( $plugin ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return array<string,string> */
	private function rewriteSources(): array {
		$upload = wp_upload_dir();
		$items  = array(
			'WordPress root'         => trailingslashit( ABSPATH ) . '.htaccess',
			'wp-content directory'   => trailingslashit( WP_CONTENT_DIR ) . '.htaccess',
			'active theme directory' => trailingslashit( get_stylesheet_directory() ) . '.htaccess',
		);

		if ( empty( $upload['error'] ) && ! empty( $upload['basedir'] ) ) {
			$items['uploads directory'] = trailingslashit( (string) $upload['basedir'] ) . '.htaccess';
		}

		/**
		 * Filters server rule files inspected for competing image delivery.
		 *
		 * @param array<string,string> $items Human-readable source labels and absolute file paths.
		 */
		$items = apply_filters( 'pdev_image_optimizer_conflict_rule_sources', $items );
		$items = is_array( $items ) ? $items : array();

		$unique = array();
		foreach ( $items as $label => $file ) {
			$normalized = wp_normalize_path( $file );
			if ( ! in_array( $normalized, $unique, true ) ) {
				$unique[ $label ] = $normalized;
			}
		}

		return $unique;
	}

	private function withoutOwnRules( string $contents ): string {
		$clean = preg_replace(
			'/^[ \t]*# BEGIN PDEV Image Optimizer.*?^[ \t]*# END PDEV Image Optimizer[^\r\n]*(?:\r?\n)?/ms',
			'',
			$contents
		);

		return is_string( $clean ) ? $clean : $contents;
	}

	private function containsGenericModernImageRules( string $contents ): bool {
		$accepts_modern = preg_match( '/RewriteCond[^\r\n]*(?:HTTP_ACCEPT|HTTP:Accept)[^\r\n]*image\/(?:avif|webp)/i', $contents );
		$serves_modern  = preg_match( '/RewriteRule[^\r\n]*\.(?:avif|webp)(?:[\s\[]|$)/i', $contents );

		return 1 === $accepts_modern && 1 === $serves_modern;
	}

	private function looksImageRelated( string $haystack ): bool {
		foreach (
			array(
				'webp',
				'avif',
				'image optimizer',
				'image optimisation',
				'image optimization',
				'image compression',
				'optimize images',
				'optimise images',
				'adaptive images',
				'image cdn',
				'media offload',
				'next-gen image',
			) as $keyword
		) {
			if ( str_contains( $haystack, $keyword ) ) {
				return true;
			}
		}

		return false;
	}
}
