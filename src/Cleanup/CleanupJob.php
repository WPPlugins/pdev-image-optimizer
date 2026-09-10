<?php

namespace PDEV\ImageOptimizer\Cleanup;

use PDEV\ImageOptimizer\Settings;
use RuntimeException;

final class CleanupJob {

	/** @return array<string,mixed> */
	public function start( string $mode = 'obsolete' ): array {
		$state = array(
			'run_id'               => wp_generate_uuid4(),
			'mode'                 => 'all' === $mode ? 'all' : 'obsolete',
			'phase'                => 'scanning',
			'done'                 => false,
			'delete_cursor'        => 0,
			'scanned'              => 0,
			'candidates'           => 0,
			'bytes'                => 0,
			'missing_source'       => 0,
			'inactive_format'      => 0,
			'current_format'       => 0,
			'deleted'              => 0,
			'freed_bytes'          => 0,
			'skipped'              => 0,
			'errors'               => array(),
			'candidate_paths'      => array(),
			'invalidate_on_finish' => false,
			'created_at_utc'       => gmdate( 'c' ),
		);
		$this->save( $state );

		return $state;
	}

	/** @return array<string,mixed>|null */
	public function current(): ?array {
		$state = get_option( Settings::CLEANUP_JOB_OPTION, null );

		return is_array( $state ) && ! empty( $state['run_id'] ) ? $state : null;
	}

	/** @return array<string,mixed> */
	public function requireRun( string $run_id ): array {
		$state = $this->current();
		if ( null === $state || '' === $run_id || ! hash_equals( (string) $state['run_id'], $run_id ) ) {
			throw new RuntimeException( esc_html__( 'The cleanup preview has expired or does not match this request.', 'pdev-image-optimizer' ) );
		}

		return $state;
	}

	/** @param array<string,mixed> $state */
	public function save( array $state ): void {
		update_option( Settings::CLEANUP_JOB_OPTION, $state, false );
	}

	public function clear(): void {
		delete_option( Settings::CLEANUP_JOB_OPTION );
	}
}
