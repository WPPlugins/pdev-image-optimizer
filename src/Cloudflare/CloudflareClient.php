<?php

namespace PDEV\ImageOptimizer\Cloudflare;

use WP_Error;

final class CloudflareClient {

	private const API_BASE = 'https://api.cloudflare.com/client/v4';

	private CloudflareConfig $config;

	public function __construct( ?CloudflareConfig $config = null ) {
		$this->config = $config ?? new CloudflareConfig();
	}

	/** @return array{success:bool,code:int,message:string,result:mixed} */
	public function verifyToken(): array {
		return $this->request( '/user/tokens/verify', 'GET' );
	}

	/** @return array{success:bool,code:int,message:string,result:mixed} */
	public function getCacheRuleset(): array {
		$zone_id = $this->config->settings()['zone_id'];

		return $this->request( '/zones/' . rawurlencode( $zone_id ) . '/rulesets/phases/http_request_cache_settings/entrypoint', 'GET' );
	}

	/** @param array<string,mixed> $rule
	 *  @return array{success:bool,code:int,message:string,result:mixed}
	 */
	public function createCacheRuleset( array $rule ): array {
		$zone_id = $this->config->settings()['zone_id'];

		return $this->request(
			'/zones/' . rawurlencode( $zone_id ) . '/rulesets',
			'POST',
			array(
				'name'        => 'PDEV Image Optimizer cache settings',
				'description' => 'Cache settings managed by PDEV Image Optimizer.',
				'kind'        => 'zone',
				'phase'       => 'http_request_cache_settings',
				'rules'       => array( $rule ),
			)
		);
	}

	/** @param array<string,mixed> $rule
	 *  @return array{success:bool,code:int,message:string,result:mixed}
	 */
	public function addCacheRule( string $ruleset_id, array $rule ): array {
		$zone_id = $this->config->settings()['zone_id'];

		return $this->request( '/zones/' . rawurlencode( $zone_id ) . '/rulesets/' . rawurlencode( $ruleset_id ) . '/rules', 'POST', $rule );
	}

	/** @param array<string,mixed> $rule
	 *  @return array{success:bool,code:int,message:string,result:mixed}
	 */
	public function updateCacheRule( string $ruleset_id, string $rule_id, array $rule ): array {
		$zone_id = $this->config->settings()['zone_id'];

		return $this->request( '/zones/' . rawurlencode( $zone_id ) . '/rulesets/' . rawurlencode( $ruleset_id ) . '/rules/' . rawurlencode( $rule_id ), 'PATCH', $rule );
	}

	/** @return array{success:bool,code:int,message:string,result:mixed} */
	public function purgeAll(): array {
		$zone_id = $this->config->settings()['zone_id'];

		return $this->request( '/zones/' . rawurlencode( $zone_id ) . '/purge_cache', 'POST', array( 'purge_everything' => true ) );
	}

	/** @param string[] $urls
	 *  @return array{success:bool,code:int,message:string,result:mixed}
	 */
	public function purgeFiles( array $urls ): array {
		$zone_id = $this->config->settings()['zone_id'];

		return $this->request( '/zones/' . rawurlencode( $zone_id ) . '/purge_cache', 'POST', array( 'files' => array_values( $urls ) ) );
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @return array{success:bool,code:int,message:string,result:mixed}
	 */
	private function request( string $path, string $method, ?array $body = null ): array {
		if ( ! $this->config->hasCredentials() ) {
			return array(
				'success' => false,
				'code'    => 0,
				'message' => 'Cloudflare credentials are not configured.',
				'result'  => null,
			);
		}

		$args = array(
			'method'      => $method,
			'timeout'     => 15,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $this->config->token(),
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::API_BASE . $path, $args );
		if ( $response instanceof WP_Error ) {
			return array(
				'success' => false,
				'code'    => 0,
				'message' => sanitize_text_field( $response->get_error_message() ),
				'result'  => null,
			);
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		$success = $code >= 200 && $code < 300 && ! empty( $decoded['success'] );
		$message = $success ? 'Cloudflare API request completed successfully.' : $this->errorMessage( $decoded, $code );

		return array(
			'success' => $success,
			'code'    => $code,
			'message' => $message,
			'result'  => $decoded['result'] ?? null,
		);
	}

	/** @param array<string,mixed> $response */
	private function errorMessage( array $response, int $code ): string {
		$errors = isset( $response['errors'] ) && is_array( $response['errors'] ) ? $response['errors'] : array();
		$first  = $errors[0] ?? array();
		if ( is_array( $first ) && ! empty( $first['message'] ) ) {
			return sanitize_text_field( (string) $first['message'] );
		}

		return sprintf( 'Cloudflare API returned HTTP %d.', $code );
	}
}
