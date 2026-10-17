<?php

namespace PDEV\ImageOptimizer\Delivery;

use PDEV\ImageOptimizer\Conversion\Converter;
use PDEV\ImageOptimizer\Conversion\SidecarPath;
use PDEV\ImageOptimizer\Diagnostics\ErrorLog;
use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Settings;
use RuntimeException;
use Throwable;

final class DeliveryTest {

	/** @return array{success:bool,message:string,response_code:int,content_type:string,tested_at_utc:string,signature:string} */
	public function run(): array {
		$settings      = Settings::get();
		$format        = $settings['output_format'];
		$source        = '';
		$sidecar       = '';
		$tested_at     = gmdate( 'c' );
		$upload        = wp_upload_dir();
		$response_code = 0;
		$content_type  = '';
		$extensions    = array(
			'jpeg' => 'jpg',
			'png'  => 'png',
			'gif'  => 'gif',
			'webp' => 'webp',
		);

		try {
			if ( empty( $settings['source_formats'] ) ) {
				throw new RuntimeException( __( 'Select and save at least one source format before running the delivery test.', 'pdev-image-optimizer' ) );
			}

			if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) || empty( $upload['baseurl'] ) ) {
				throw new RuntimeException( __( 'The WordPress uploads directory or URL is unavailable.', 'pdev-image-optimizer' ) );
			}

			$filesystem = Filesystem::instance();
			$directory  = wp_normalize_path( (string) $upload['basedir'] );
			if ( ! $filesystem->is_dir( $directory ) || ! $filesystem->is_writable( $directory ) ) {
				throw new RuntimeException( __( 'The WordPress uploads directory is not writable.', 'pdev-image-optimizer' ) );
			}

			$source_format = (string) $settings['source_formats'][0];
			$source_ext    = $extensions[ $source_format ] ?? '';
			if ( '' === $source_ext ) {
				throw new RuntimeException( __( 'The selected source format cannot be used for the delivery test.', 'pdev-image-optimizer' ) );
			}

			$filename = 'pdev-image-optimizer-delivery-test-' . strtolower( wp_generate_password( 10, false, false ) ) . '.' . $source_ext;
			$source   = trailingslashit( $directory ) . $filename;
			$sidecar  = ( new SidecarPath() )->for( $source, $format );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes a fixed, transparent one-pixel PNG used only for the local delivery test.
			$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC', true );

			if ( ! is_string( $png ) || ! $filesystem->put_contents( $source, $png, FS_CHMOD_FILE ) ) {
				throw new RuntimeException( __( 'PDEV Image Optimizer could not create the temporary delivery test image.', 'pdev-image-optimizer' ) );
			}

			$driver = ( new Converter() )->driverFor( $format );

			if ( null === $driver ) {
				throw new RuntimeException(
					sprintf(
						/* translators: %s: selected image format. */
						__( 'Neither Imagick nor GD can create %s images on this server.', 'pdev-image-optimizer' ),
						strtoupper( $format )
					)
				);
			}

			$driver->convert( $source, $sidecar, $format, 50 );
			if ( ! $filesystem->is_file( $sidecar ) || 0 === $filesystem->size( $sidecar ) ) {
				throw new RuntimeException( __( 'The temporary optimized image could not be created.', 'pdev-image-optimizer' ) );
			}

			$url      = trailingslashit( (string) $upload['baseurl'] ) . rawurlencode( $filename );
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 15,
					'redirection'         => 3,
					'limit_response_size' => 1048576,
					'sslverify'           => $this->shouldVerifySsl( $url ),
					'headers'             => array(
						'Accept'        => 'image/' . $format,
						'Cache-Control' => 'no-cache',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				throw new RuntimeException(
					sprintf(
						/* translators: %s: WordPress HTTP API error. */
						__( 'The HTTP delivery test could not reach the test image: %s', 'pdev-image-optimizer' ),
						$response->get_error_message()
					)
				);
			}

			$response_code = wp_remote_retrieve_response_code( $response );
			$content_type  = strtolower( trim( (string) wp_remote_retrieve_header( $response, 'content-type' ) ) );
			$expected_type = 'image/' . $format;
			if ( 200 !== $response_code ) {
				throw new RuntimeException(
					sprintf(
						/* translators: %d: HTTP response status code. */
						__( 'The test image returned HTTP status %d instead of 200.', 'pdev-image-optimizer' ),
						$response_code
					)
				);
			}

			if ( ! str_starts_with( $content_type, $expected_type ) ) {
				throw new RuntimeException(
					sprintf(
						/* translators: 1: expected MIME type, 2: received MIME type. */
						__( 'The server returned %2$s instead of %1$s. The optimized file exists, but the delivery rules are not being applied.', 'pdev-image-optimizer' ),
						$expected_type,
						'' !== $content_type ? $content_type : __( 'an unknown content type', 'pdev-image-optimizer' )
					)
				);
			}

			$vary = array_map( 'trim', explode( ',', strtolower( implode( ',', (array) wp_remote_retrieve_header( $response, 'vary' ) ) ) ) );
			if ( ! in_array( 'accept', $vary, true ) ) {
				throw new RuntimeException( __( 'The optimized image was served without a Vary: Accept header, so browser and CDN caches could store the wrong format. Make sure the server applies the PDEV header rules (mod_headers on Apache).', 'pdev-image-optimizer' ) );
			}

			$result = array(
				'success'       => true,
				'message'       => sprintf(
					/* translators: %s: selected image format. */
					__( 'A live HTTP request confirmed that %s images are served correctly.', 'pdev-image-optimizer' ),
					strtoupper( $format )
				),
				'response_code' => $response_code,
				'content_type'  => $content_type,
				'tested_at_utc' => $tested_at,
				'signature'     => Settings::optimizationSignature( $settings ),
			);
		} catch ( Throwable $exception ) {
			ErrorLog::recordThrowable( $exception, 'delivery_test_failed' );
			$message = html_entity_decode( wp_strip_all_tags( $exception->getMessage() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$message = (string) preg_replace( '~https?://[^\s<>"\']+~i', '[url]', $message );
			$message = wp_normalize_path( $message );
			foreach ( array_filter( array( $source, $sidecar, (string) ( $upload['basedir'] ?? '' ) ) ) as $private_value ) {
				$message = str_ireplace( wp_normalize_path( $private_value ), '[test resource]', $message );
			}
			$result = array(
				'success'       => false,
				'message'       => sanitize_text_field( $message ),
				'response_code' => $response_code,
				'content_type'  => $content_type,
				'tested_at_utc' => $tested_at,
				'signature'     => Settings::optimizationSignature( $settings ),
			);
		} finally {
			if ( isset( $filesystem ) ) {
				foreach ( array_filter( array( $sidecar, $source ) ) as $file ) {
					if ( $filesystem->is_file( $file ) ) {
						$filesystem->delete( $file );
					}
				}
			}
		}

		update_option( Settings::DELIVERY_TEST_OPTION, $result, false );

		return $result;
	}

	/**
	 * Skip TLS verification for a same-host loopback, as WordPress core does for
	 * its own loopback checks, so a self-signed local certificate does not make
	 * working delivery look broken. External uploads hosts are still verified.
	 */
	private function shouldVerifySsl( string $url ): bool {
		$target = wp_parse_url( $url, PHP_URL_HOST );
		$home   = wp_parse_url( home_url(), PHP_URL_HOST );

		return ! ( is_string( $target ) && is_string( $home ) && strtolower( $target ) === strtolower( $home ) );
	}

	/** @return array{success:bool,message:string,response_code:int,content_type:string,tested_at_utc:string,signature:string}|null */
	public function current(): ?array {
		$result = get_option( Settings::DELIVERY_TEST_OPTION, null );
		if ( ! is_array( $result ) || (string) ( $result['signature'] ?? '' ) !== Settings::optimizationSignature() ) {
			return null;
		}

		return array(
			'success'       => ! empty( $result['success'] ),
			'message'       => sanitize_text_field( (string) ( $result['message'] ?? '' ) ),
			'response_code' => absint( $result['response_code'] ?? 0 ),
			'content_type'  => sanitize_text_field( (string) ( $result['content_type'] ?? '' ) ),
			'tested_at_utc' => sanitize_text_field( (string) ( $result['tested_at_utc'] ?? '' ) ),
			'signature'     => sanitize_text_field( (string) ( $result['signature'] ?? '' ) ),
		);
	}

	public static function clear(): void {
		delete_option( Settings::DELIVERY_TEST_OPTION );
	}
}
