<?php

namespace PDEV\ImageOptimizer\Optimization;

use PDEV\ImageOptimizer\Settings;

final class OptimizationJob {

	/** @return array<string,mixed> */
	public function start( int $total, int $max_attachment_id, string $run_id = '' ): array {
		$state = array(
			'run_id'            => '' !== $run_id ? $run_id : wp_generate_uuid4(),
			'signature'         => Settings::optimizationSignature(),
			'active'            => true,
			'total'             => max( 0, $total ),
			'max_attachment_id' => max( 0, $max_attachment_id ),
			'cursor_id'         => 0,
			'scanned'           => 0,
			'attempt_id'        => 0,
			'attempt_count'     => 0,
			'theme_offset'      => 0,
			'changed'           => 0,
			'batch_limit'       => 1,
			'cooldown_ms'       => 1000,
			'fast_batches'      => 0,
			'last_batch_ms'     => 0,
			'last_peak_memory'  => 0,
			'started_at_utc'    => gmdate( 'c' ),
			'updated_at_utc'    => gmdate( 'c' ),
		);

		$this->save( $state );
		set_transient( 'pdevio_run_' . hash( 'sha256', $state['run_id'] ), true, DAY_IN_SECONDS );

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

	public function completedResponse( string $run_id ): ?array {
		$state = get_option( Settings::OPTIMIZATION_JOB_OPTION, array() );
		return is_array( $state ) && ( $state['run_id'] ?? '' ) === $run_id
			&& ( $state['signature'] ?? '' ) === Settings::optimizationSignature()
			&& empty( $state['active'] ) && is_array( $state['response'] ?? null )
			? $state['response'] : null;
	}

	public function wasStarted( string $run_id ): bool {
		return false !== get_transient( 'pdevio_run_' . hash( 'sha256', $run_id ) );
	}

	public function finish( array $response = array() ): void {
		$state = $this->current();
		if ( null === $state || array() === $response ) {
			delete_option( Settings::OPTIMIZATION_JOB_OPTION );
			return;
		}
		$state['active'] = false;
		$state['response'] = $response;
		update_option( Settings::OPTIMIZATION_JOB_OPTION, $state, false );
	}

	public function acquireLock(): string|false {
		return OperationLock::acquire();
	}

	public function releaseLock( string $token ): void {
		OperationLock::release( $token );
	}

	public function refreshLock( string $token ): void {
		OperationLock::assertOwned( $token );
	}

	/** @param array<string,mixed> $state
	 *  @return array<string,mixed>
	 */
	private function sanitize( array $state ): array {
		return array(
			'run_id'            => sanitize_text_field( (string) ( $state['run_id'] ?? '' ) ),
			'signature'         => sanitize_text_field( (string) ( $state['signature'] ?? '' ) ),
			'active'            => ! empty( $state['active'] ),
			'total'             => absint( $state['total'] ?? 0 ),
			'max_attachment_id' => absint( $state['max_attachment_id'] ?? 0 ),
			'cursor_id'         => absint( $state['cursor_id'] ?? 0 ),
			'scanned'           => absint( $state['scanned'] ?? 0 ),
			'attempt_id'        => absint( $state['attempt_id'] ?? 0 ),
			'attempt_count'     => max( 0, min( 9, absint( $state['attempt_count'] ?? 0 ) ) ),
			'theme_offset'      => absint( $state['theme_offset'] ?? 0 ),
			'changed'           => absint( $state['changed'] ?? 0 ),
			'batch_limit'       => max( 1, min( 16, absint( $state['batch_limit'] ?? 1 ) ) ),
			'cooldown_ms'       => max( 0, min( 5000, absint( $state['cooldown_ms'] ?? 1000 ) ) ),
			'fast_batches'      => max( 0, min( 20, absint( $state['fast_batches'] ?? 0 ) ) ),
			'last_batch_ms'     => absint( $state['last_batch_ms'] ?? 0 ),
			'last_peak_memory'  => absint( $state['last_peak_memory'] ?? 0 ),
			'started_at_utc'    => sanitize_text_field( (string) ( $state['started_at_utc'] ?? '' ) ),
			'updated_at_utc'    => sanitize_text_field( (string) ( $state['updated_at_utc'] ?? '' ) ),
		);
	}
}
