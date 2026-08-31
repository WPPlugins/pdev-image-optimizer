<?php

namespace PDEV\ImageOptimizer\Optimization;

use PDEV\ImageOptimizer\Settings;

final class OptimizationJob {

	/*
	 * A held lock is treated as stale after this many seconds without a refresh.
	 * The running batch calls refreshLock() before every attachment, so a live
	 * request keeps it fresh; a request the web server killed mid-batch (common
	 * on LiteSpeed when the browser tab is closed or reloaded) stops refreshing
	 * and the lock is reclaimable within this window instead of blocking every
	 * retry for a minute and a half.
	 */
	private const LOCK_TTL_SECONDS = 45;

	/** @return array<string,mixed> */
	public function start( int $total, int $max_attachment_id ): array {
		$state = array(
			'signature'         => Settings::optimizationSignature(),
			'active'            => true,
			'total'             => max( 0, $total ),
			'max_attachment_id' => max( 0, $max_attachment_id ),
			'cursor_id'         => 0,
			'scanned'           => 0,
			'attempt_id'        => 0,
			'attempt_count'     => 0,
			'theme_offset'      => 0,
			'batch_limit'       => 1,
			'cooldown_ms'       => 1000,
			'fast_batches'      => 0,
			'last_batch_ms'     => 0,
			'last_peak_memory'  => 0,
			'started_at_utc'    => gmdate( 'c' ),
			'updated_at_utc'    => gmdate( 'c' ),
		);

		$this->save( $state );

		return $state;
	}

	/** @return array<string,mixed>|null */
	public function current(): ?array {
		$state = get_option( Settings::OPTIMIZATION_JOB_OPTION, array() );
		if (
			! is_array( $state )
			|| empty( $state['active'] )
			|| ! isset( $state['signature'] )
			|| ! hash_equals( Settings::optimizationSignature(), (string) $state['signature'] )
		) {
			return null;
		}

		return $this->sanitize( $state );
	}

	/** @param array<string,mixed> $state */
	public function save( array $state ): void {
		$state                   = $this->sanitize( $state );
		$state['signature']      = Settings::optimizationSignature();
		$state['active']         = true;
		$state['updated_at_utc'] = gmdate( 'c' );
		update_option( Settings::OPTIMIZATION_JOB_OPTION, $state, false );
	}

	public function finish(): void {
		delete_option( Settings::OPTIMIZATION_JOB_OPTION );
	}

	public function acquireLock(): string|false {
		$token = wp_generate_uuid4();
		$value = array(
			'token'      => $token,
			'created_at' => time(),
		);

		if ( add_option( Settings::OPTIMIZATION_LOCK_OPTION, $value, '', false ) ) {
			return $token;
		}

		$current = get_option( Settings::OPTIMIZATION_LOCK_OPTION, array() );
		$created = is_array( $current ) ? absint( $current['created_at'] ?? 0 ) : 0;
		if ( 0 < $created && time() - $created <= self::LOCK_TTL_SECONDS ) {
			return false;
		}

		delete_option( Settings::OPTIMIZATION_LOCK_OPTION );

		return add_option( Settings::OPTIMIZATION_LOCK_OPTION, $value, '', false ) ? $token : false;
	}

	public function releaseLock( string $token ): void {
		$current = get_option( Settings::OPTIMIZATION_LOCK_OPTION, array() );
		if ( is_array( $current ) && hash_equals( $token, (string) ( $current['token'] ?? '' ) ) ) {
			delete_option( Settings::OPTIMIZATION_LOCK_OPTION );
		}
	}

	public function refreshLock( string $token ): void {
		$current = get_option( Settings::OPTIMIZATION_LOCK_OPTION, array() );
		if ( ! is_array( $current ) || ! hash_equals( $token, (string) ( $current['token'] ?? '' ) ) ) {
			return;
		}

		$current['created_at'] = time();
		update_option( Settings::OPTIMIZATION_LOCK_OPTION, $current, false );
	}

	/** @param array<string,mixed> $state
	 *  @return array<string,mixed>
	 */
	private function sanitize( array $state ): array {
		return array(
			'signature'         => sanitize_text_field( (string) ( $state['signature'] ?? '' ) ),
			'active'            => ! empty( $state['active'] ),
			'total'             => absint( $state['total'] ?? 0 ),
			'max_attachment_id' => absint( $state['max_attachment_id'] ?? 0 ),
			'cursor_id'         => absint( $state['cursor_id'] ?? 0 ),
			'scanned'           => absint( $state['scanned'] ?? 0 ),
			'attempt_id'        => absint( $state['attempt_id'] ?? 0 ),
			'attempt_count'     => max( 0, min( 9, absint( $state['attempt_count'] ?? 0 ) ) ),
			'theme_offset'      => absint( $state['theme_offset'] ?? 0 ),
			'batch_limit'       => max( 1, min( 2, absint( $state['batch_limit'] ?? 1 ) ) ),
			'cooldown_ms'       => max( 500, min( 3000, absint( $state['cooldown_ms'] ?? 1000 ) ) ),
			'fast_batches'      => max( 0, min( 3, absint( $state['fast_batches'] ?? 0 ) ) ),
			'last_batch_ms'     => absint( $state['last_batch_ms'] ?? 0 ),
			'last_peak_memory'  => absint( $state['last_peak_memory'] ?? 0 ),
			'started_at_utc'    => sanitize_text_field( (string) ( $state['started_at_utc'] ?? '' ) ),
			'updated_at_utc'    => sanitize_text_field( (string) ( $state['updated_at_utc'] ?? '' ) ),
		);
	}
}
