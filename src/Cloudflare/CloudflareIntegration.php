<?php

namespace PDEV\ImageOptimizer\Cloudflare;

use PDEV\ImageOptimizer\Conversion\AttachmentFiles;
use PDEV\ImageOptimizer\Conversion\SidecarPath;
use PDEV\ImageOptimizer\Settings;
use WP_Error;
use WP_Query;

final class CloudflareIntegration {
	private const RULE_REF = 'pdev_image_optimizer_vary_accept';

	private CloudflareConfig $config;
	private CloudflareClient $client;

	public function __construct( ?CloudflareConfig $config = null, ?CloudflareClient $client = null ) {
		$this->config = $config ?? new CloudflareConfig();
		$this->client = $client ?? new CloudflareClient( $this->config );
	}

	/** @return array{success:bool,code:int,message:string,result:mixed} */
	public function configure(): array {
		$verified = $this->client->verifyToken();
		if ( ! $verified['success'] ) {
			$this->config->updateStatus(
				array(
					'token_verified'       => false,
					'purge_only_available' => false,
				)
			);
			$this->saveConfigurationResult( $verified );
			return $verified;
		}
		$this->config->updateStatus( array( 'token_verified' => true ) );

		$current = $this->client->getCacheRuleset();
		$rule    = $this->cacheRule();
		if ( $current['success'] ) {
			$ruleset    = is_array( $current['result'] ) ? $current['result'] : array();
			$ruleset_id = sanitize_text_field( (string) ( $ruleset['id'] ?? '' ) );
			if ( '' === $ruleset_id ) {
				$configured = $this->invalidRulesetResult();
			} else {
				$existing_rule_id = $this->managedRuleId( $ruleset );
				$configured       = '' === $existing_rule_id
					? $this->client->addCacheRule( $ruleset_id, $rule )
					: $this->client->updateCacheRule( $ruleset_id, $existing_rule_id, $rule );
			}
		} elseif ( $this->rulesetDoesNotExist( $current ) ) {
			$configured = $this->client->createCacheRuleset( $rule );
		} else {
			$configured = $current;
		}
		$this->saveConfigurationResult( $configured );
		if ( $configured['success'] ) {
			$this->config->updateStatus( array( 'purge_only_available' => false ) );
			$this->purgeAll();
		} else {
			// Only probe the purge permission; a full purge here would wipe the
			// whole zone on every save while the Cache Rule cannot be configured.
			$probe = $this->client->purgeFiles( array( trailingslashit( (string) wp_upload_dir()['baseurl'] ) ) );
			$this->config->updateStatus( array( 'purge_only_available' => $probe['success'] ) );
		}

		return $configured;
	}

	/** @return array{success:bool,code:int,message:string,result:mixed} */
	public function purgeAll(): array {
		$result = $this->client->purgeAll();
		$this->config->updateStatus(
			array(
				'last_purge_utc'     => gmdate( 'c' ),
				'last_purge_success' => $result['success'],
				'last_purge_code'    => $result['code'],
				'last_purge_message' => $result['message'],
			)
		);

		return $result;
	}

	/** @return array<string,mixed> */
	public function testDelivery(): array {
		$sample = $this->sampleImage();
		if ( null === $sample ) {
			return $this->saveTest(
				array(
					'success' => false,
					'message' => 'No optimized Media Library image is available for the delivery test.',
				)
			);
		}

		$format   = Settings::get()['output_format'];
		$expected = 'avif' === $format ? 'image/avif' : 'image/webp';
		$modern   = $this->fetchImage( $sample['url'], $expected . ',image/webp,image/*;q=0.8,*/*;q=0.5' );
		$original = $this->fetchImage( $sample['url'], $this->originalAcceptHeader( $format ) );
		if ( $modern instanceof WP_Error || $original instanceof WP_Error ) {
			$error = $modern instanceof WP_Error ? $modern : $original;
			return $this->saveTest(
				array(
					'success' => false,
					'message' => sprintf( 'The public image request failed (%s).', sanitize_key( $error->get_error_code() ) ),
				)
			);
		}

		$modern_type    = $this->contentType( $modern );
		$original_type  = $this->contentType( $original );
		$modern_vary    = (string) wp_remote_retrieve_header( $modern, 'vary' );
		$original_vary  = (string) wp_remote_retrieve_header( $original, 'vary' );
		$has_accept     = static fn( string $vary ): bool => in_array( 'accept', array_map( 'trim', explode( ',', strtolower( $vary ) ) ), true );
		$vary_accept    = $has_accept( $modern_vary ) && $has_accept( $original_vary );
		$modern_correct = 200 === wp_remote_retrieve_response_code( $modern ) && $expected === $modern_type;
		$source_info    = wp_getimagesize( $sample['path'] );
		$source_mime    = is_array( $source_info ) ? (string) ( $source_info['mime'] ?? '' ) : '';
		$original_ok    = 200 === wp_remote_retrieve_response_code( $original ) && '' !== $source_mime && $source_mime === $original_type;
		$success        = $modern_correct && $original_ok && $vary_accept;

		return $this->saveTest(
			array(
				'success'               => $success,
				'message'               => $success
					? 'The original and optimized variants were returned correctly with Vary: Accept.'
					: 'The public image response did not return both expected variants with Vary: Accept.',
				'vary_accept'           => $vary_accept,
				'modern_content_type'   => $modern_type,
				'original_content_type' => $original_type,
				'modern_cache_status'   => strtolower( (string) wp_remote_retrieve_header( $modern, 'cf-cache-status' ) ),
				'original_cache_status' => strtolower( (string) wp_remote_retrieve_header( $original, 'cf-cache-status' ) ),
			)
		);
	}

	/** @return array<string,mixed> */
	private function cacheRule(): array {
		return array(
			'action'            => 'set_cache_settings',
			'expression'        => '(http.request.uri.path.extension in {"jpg" "jpeg" "png" "gif" "webp"})',
			'description'       => 'PDEV Image Optimizer - Vary Accept',
			'ref'               => self::RULE_REF,
			'enabled'           => true,
			'action_parameters' => array(
				'vary' => array(
					'default' => array( 'action' => 'bypass' ),
					'headers' => array(
						'accept'          => array(
							'action'      => 'normalize',
							'media_types' => array( 'image/avif', 'image/webp', 'image/jpeg', 'image/png', 'image/gif' ),
						),
						'accept-encoding' => array( 'action' => 'normalize' ),
					),
				),
			),
		);
	}

	/** @param array<string,mixed> $ruleset */
	private function managedRuleId( array $ruleset ): string {
		$rules = isset( $ruleset['rules'] ) && is_array( $ruleset['rules'] ) ? $ruleset['rules'] : array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || self::RULE_REF !== ( $rule['ref'] ?? '' ) ) {
				continue;
			}

			return sanitize_text_field( (string) ( $rule['id'] ?? '' ) );
		}

		return '';
	}

	/** @return array{success:bool,code:int,message:string,result:mixed} */
	private function invalidRulesetResult(): array {
		return array(
			'success' => false,
			'code'    => 0,
			'message' => 'Cloudflare returned an invalid Cache Rules response.',
			'result'  => null,
		);
	}

	/** @param array{success:bool,code:int,message:string,result:mixed} $result */
	private function rulesetDoesNotExist( array $result ): bool {
		$message = strtolower( $result['message'] );

		return 404 === $result['code']
			|| str_contains( $message, 'not found' )
			|| str_contains( $message, 'does not exist' )
			|| str_contains( $message, 'no entry point' );
	}

	/** @param array{success:bool,code:int,message:string,result:mixed} $result */
	private function saveConfigurationResult( array $result ): void {
		$this->config->updateStatus(
			array(
				'cache_rule_configured' => $result['success'],
				'last_config_utc'       => gmdate( 'c' ),
				'last_config_code'      => $result['code'],
				'last_config_message'   => $result['message'],
			)
		);
	}

	/** @return array{url:string,path:string}|null */
	private function sampleImage(): ?array {
		$mime_types = Settings::sourceMimeTypes();
		if ( array() === $mime_types ) {
			return null;
		}

		$query   = new WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => $mime_types,
				'posts_per_page'         => 50,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) || empty( $uploads['baseurl'] ) ) {
			return null;
		}

		$base_dir = trailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
		$base_url = trailingslashit( (string) $uploads['baseurl'] );
		$format   = Settings::get()['output_format'];
		$files    = new AttachmentFiles();
		foreach ( $query->posts as $attachment_id ) {
			foreach ( $files->get( (int) $attachment_id ) as $path ) {
				$path = wp_normalize_path( $path );
				if ( ! str_starts_with( $path, $base_dir ) || ! is_file( ( new SidecarPath() )->for( $path, $format ) ) ) {
					continue;
				}

				return array(
					'path' => $path,
					'url'  => $base_url . str_replace( '%2F', '/', rawurlencode( substr( $path, strlen( $base_dir ) ) ) ),
				);
			}
		}

		return null;
	}

	/** @return array<string,mixed>|WP_Error */
	private function fetchImage( string $url, string $accept ) {
		return wp_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 3,
				'sslverify'           => true,
				'headers'             => array(
					'Accept'     => $accept,
					'User-Agent' => 'PDEV Image Optimizer/' . PDEV_IMAGE_OPTIMIZER_VERSION,
				),
				'limit_response_size' => 1024,
			)
		);
	}

	/** @param array<string,mixed> $response */
	private function contentType( array $response ): string {
		$type = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );

		return sanitize_mime_type( trim( explode( ';', $type )[0] ) );
	}

	private function originalAcceptHeader( string $format ): string {
		return 'avif' === $format
			? 'image/webp,image/jpeg,image/png,image/gif,image/*;q=0.8,*/*;q=0.5'
			: 'image/jpeg,image/png,image/gif,image/*;q=0.8,*/*;q=0.5';
	}

	/** @param array<string,mixed> $test
	 *  @return array<string,mixed>
	 */
	private function saveTest( array $test ): array {
		$test['tested_at_utc'] = gmdate( 'c' );
		$this->config->updateStatus( array( 'delivery_test' => $test ) );

		return $test;
	}
}
