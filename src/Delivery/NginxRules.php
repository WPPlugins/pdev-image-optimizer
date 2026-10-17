<?php

namespace PDEV\ImageOptimizer\Delivery;

use PDEV\ImageOptimizer\Cloudflare\CloudflareConfig;
use PDEV\ImageOptimizer\Settings;

final class NginxRules {

	public function generate(): string {
		$settings         = Settings::get();
		$format           = $settings['output_format'];
		$mime             = 'avif' === $format ? 'image/avif' : 'image/webp';
		$map              = array(
			'jpeg' => 'jpe?g',
			'png'  => 'png',
			'gif'  => 'gif',
			'webp' => 'webp',
		);
		$types            = implode( '|', array_intersect_key( $map, array_flip( $settings['source_formats'] ) ) );
		$type_lines       = array(
			'jpeg' => '        image/jpeg jpg jpeg;',
			'png'  => '        image/png png;',
			'gif'  => '        image/gif gif;',
			'webp' => '        image/webp webp;',
		);
		$location_types   = array_intersect_key( $type_lines, array_flip( $settings['source_formats'] ) );
		$location_types[] = "        {$mime} {$format};";
		$location_types   = implode( PHP_EOL, array_unique( $location_types ) );

		if ( '' === $types ) {
			return __( 'Select at least one source format first.', 'pdev-image-optimizer' );
		}

		$location_headers = array( '    add_header Vary Accept always;' );
		$cloudflare       = new CloudflareConfig();
		if ( ! $cloudflare->sharedCacheSafe() ) {
			$location_headers[] = '    add_header Cache-Control "private" always;';
		}

		$upload_path = (string) wp_parse_url( (string) wp_upload_dir()['baseurl'], PHP_URL_PATH );
		$theme_path  = (string) wp_parse_url( get_theme_root_uri(), PHP_URL_PATH );
		// One server block serves every site of a network, so use the shared uploads root.
		$upload_path = (string) preg_replace( '~/sites/\d+$~', '', $upload_path );
		$prefixes    = preg_quote( untrailingslashit( $upload_path ) ) . '|' . preg_quote( untrailingslashit( $theme_path ) );

		return implode(
			PHP_EOL,
			array(
				'# Add the map block inside the http context:',
				'map $http_accept $pdev_image_optimizer_suffix {',
				'    default "";',
				"    ~*{$mime} \".pio.{$format}\";",
				'}',
				'',
				'# Add the location block inside the website server context:',
				'# Server-level add_header directives (HSTS, CORS) are not inherited here; repeat them inside it.',
				'# Deny rules for private upload folders must use "location ^~ /path/" so this block cannot bypass them.',
				"location ~* ^(?:{$prefixes})/.+\\.({$types})$ {",
				implode( PHP_EOL, $location_headers ),
				'    types {',
				$location_types,
				'    }',
				'    if (!-f $request_filename) {',
				'        return 404;',
				'    }',
				'    try_files $uri$pdev_image_optimizer_suffix $uri =404;',
				'}',
			)
		);
	}
}
