<?php

namespace PDEV\ImageOptimizer\Cloudflare;

final class CloudflareConfig {

	public const SETTINGS_OPTION = 'pdev_image_optimizer_cloudflare_settings';
	public const TOKEN_OPTION    = 'pdev_image_optimizer_cloudflare_token';
	public const STATUS_OPTION   = 'pdev_image_optimizer_cloudflare_status';

	public function isDetected(): bool {
		return $this->hasCredentials() || $this->cloudflarePluginActive() || $this->detectedInRequest();
	}

	/** @return array{zone_id:string} */
	public function settings(): array {
		$stored        = get_option( self::SETTINGS_OPTION, array() );
		$stored        = is_array( $stored ) ? $stored : array();
		$constant_zone = $this->zoneIdFromConstant();

		return array(
			'zone_id' => '' !== $constant_zone ? $constant_zone : sanitize_text_field( (string) ( $stored['zone_id'] ?? '' ) ),
		);
	}

	public function token(): string {
		if ( defined( 'PDEV_IMAGE_OPTIMIZER_CLOUDFLARE_API_TOKEN' ) ) {
			return sanitize_text_field( (string) constant( 'PDEV_IMAGE_OPTIMIZER_CLOUDFLARE_API_TOKEN' ) );
		}

		return sanitize_text_field( (string) get_option( self::TOKEN_OPTION, '' ) );
	}

	public function hasCredentials(): bool {
		return '' !== $this->settings()['zone_id'] && '' !== $this->token();
	}

	public function credentialsFromConstants(): bool {
		return $this->zoneFromConstant() || $this->tokenFromConstant();
	}

	public function zoneFromConstant(): bool {
		return defined( 'PDEV_IMAGE_OPTIMIZER_CLOUDFLARE_ZONE_ID' );
	}

	public function tokenFromConstant(): bool {
		return defined( 'PDEV_IMAGE_OPTIMIZER_CLOUDFLARE_API_TOKEN' );
	}

	public function sharedCacheSafe(): bool {
		$status = $this->status();

		return ! empty( $status['cache_rule_configured'] );
	}

	public function save( string $zone_id, string $token ): bool {
		$previous_zone = $this->settings()['zone_id'];
		$zone_id       = strtolower( preg_replace( '/[^a-f0-9]/i', '', $zone_id ) ?? '' );
		if ( '' !== $zone_id && 32 !== strlen( $zone_id ) ) {
			return false;
		}

		if ( ! $this->zoneFromConstant() ) {
			update_option(
				self::SETTINGS_OPTION,
				array( 'zone_id' => $zone_id ),
				false
			);
		}

		if ( '' !== $token && ! $this->tokenFromConstant() ) {
			update_option( self::TOKEN_OPTION, sanitize_text_field( $token ), false );
		}
		if ( $previous_zone !== $this->settings()['zone_id'] || '' !== $token || ! $this->hasCredentials() ) {
			$this->updateStatus(
				array(
					'cache_rule_configured' => false,
					'token_verified'        => false,
					'purge_only_available'  => false,
					'last_purge_success'    => false,
				)
			);
		}

		return true;
	}

	public function disconnect(): void {
		delete_option( self::SETTINGS_OPTION );
		delete_option( self::TOKEN_OPTION );
		update_option(
			self::STATUS_OPTION,
			array(
				'cache_rule_configured' => false,
				'token_verified'        => false,
				'purge_only_available'  => false,
			),
			false
		);
	}

	/** @param array<string,mixed> $values */
	public function updateStatus( array $values ): void {
		update_option( self::STATUS_OPTION, array_merge( $this->rawStatus(), $values ), false );
	}

	/** @return array<string,mixed> */
	public function status(): array {
		$status         = $this->rawStatus();
		$test           = isset( $status['delivery_test'] ) && is_array( $status['delivery_test'] ) ? $status['delivery_test'] : array();
		$config_message = (string) ( $status['last_config_message'] ?? '' );
		if ( str_contains( strtolower( $config_message ), 'not available for your plan type' ) ) {
			$config_message = 'The previous Cache Variants method is unavailable on this plan. Save the integration again to create the Free-compatible Cache Rule.';
		}
		$config_summary = $config_message;
		if ( ! empty( $status['purge_only_available'] ) ) {
			$config_summary = 'The token is verified and cache purge works. Automatic Cache Rule setup requires Cache Settings: Edit, which is not included in the WordPress token preset.';
		}

		return array(
			'detected'               => $this->isDetected(),
			'credentials_configured' => $this->hasCredentials(),
			'credentials_source'     => $this->credentialsFromConstants() ? 'wp-config.php' : 'database',
			'cache_rule_configured'  => ! empty( $status['cache_rule_configured'] ),
			'token_verified'         => ! empty( $status['token_verified'] ),
			'purge_only_available'   => ! empty( $status['purge_only_available'] ),
			'shared_cache_safe'      => $this->sharedCacheSafeWithoutRecursion( $status ),
			'last_config_utc'        => sanitize_text_field( (string) ( $status['last_config_utc'] ?? '' ) ),
			'last_config_code'       => absint( $status['last_config_code'] ?? 0 ),
			'last_config_message'    => $this->sanitizeStatusMessage( $config_message ),
			'configuration_summary'  => $this->sanitizeStatusMessage( $config_summary ),
			'last_purge_utc'         => sanitize_text_field( (string) ( $status['last_purge_utc'] ?? '' ) ),
			'last_purge_success'     => ! empty( $status['last_purge_success'] ),
			'last_purge_code'        => absint( $status['last_purge_code'] ?? 0 ),
			'last_purge_message'     => $this->sanitizeStatusMessage( (string) ( $status['last_purge_message'] ?? '' ) ),
			'delivery_test'          => $this->sanitizeTest( $test ),
		);
	}

	/** @return array<string,mixed> */
	private function rawStatus(): array {
		$status = get_option( self::STATUS_OPTION, array() );

		return is_array( $status ) ? $status : array();
	}

	private function detectedInRequest(): bool {
		$headers = array( 'HTTP_CF_RAY', 'HTTP_CF_CONNECTING_IP', 'HTTP_CF_VISITOR' );
		foreach ( $headers as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Presence-only Cloudflare detection.
				return true;
			}
		}

		$cdn_loop = isset( $_SERVER['HTTP_CDN_LOOP'] )
			? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CDN_LOOP'] ) ) )
			: '';

		return str_contains( $cdn_loop, 'cloudflare' );
	}

	private function zoneIdFromConstant(): string {
		if ( ! defined( 'PDEV_IMAGE_OPTIMIZER_CLOUDFLARE_ZONE_ID' ) ) {
			return '';
		}

		return strtolower( preg_replace( '/[^a-f0-9]/i', '', (string) constant( 'PDEV_IMAGE_OPTIMIZER_CLOUDFLARE_ZONE_ID' ) ) ?? '' );
	}

	private function cloudflarePluginActive(): bool {
		$active = get_option( 'active_plugins', array() );
		if ( is_array( $active ) && in_array( 'cloudflare/cloudflare.php', $active, true ) ) {
			return true;
		}

		$network = is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array();

		return is_array( $network ) && isset( $network['cloudflare/cloudflare.php'] );
	}

	/** @param array<string,mixed> $status */
	private function sharedCacheSafeWithoutRecursion( array $status ): bool {
		return ! empty( $status['cache_rule_configured'] );
	}

	/** @param array<string,mixed> $test
	 *  @return array<string,mixed>
	 */
	private function sanitizeTest( array $test ): array {
		if ( array() === $test ) {
			return array( 'available' => false );
		}

		return array(
			'available'             => true,
			'tested_at_utc'         => sanitize_text_field( (string) ( $test['tested_at_utc'] ?? '' ) ),
			'success'               => ! empty( $test['success'] ),
			'message'               => $this->sanitizeStatusMessage( (string) ( $test['message'] ?? '' ) ),
			'vary_accept'           => ! empty( $test['vary_accept'] ),
			'modern_content_type'   => sanitize_mime_type( (string) ( $test['modern_content_type'] ?? '' ) ),
			'original_content_type' => sanitize_mime_type( (string) ( $test['original_content_type'] ?? '' ) ),
			'modern_cache_status'   => sanitize_key( (string) ( $test['modern_cache_status'] ?? '' ) ),
			'original_cache_status' => sanitize_key( (string) ( $test['original_cache_status'] ?? '' ) ),
		);
	}

	private function sanitizeStatusMessage( string $message ): string {
		$message = wp_strip_all_tags( $message );
		$message = (string) preg_replace( '~https?://[^\s<>"\']+~i', '[url]', $message );
		$message = (string) preg_replace( '/\b[a-f0-9]{32}\b/i', '[zone]', $message );
		$message = sanitize_text_field( $message );

		return mb_strlen( $message ) > 500 ? mb_substr( $message, 0, 497 ) . '...' : $message;
	}
}
