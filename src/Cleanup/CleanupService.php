<?php

namespace PDEV\ImageOptimizer\Cleanup;

use PDEV\ImageOptimizer\Conversion\AttachmentFiles;
use PDEV\ImageOptimizer\Conversion\SidecarPath;
use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Storage\SidecarRegistry;

final class CleanupService {

	private SidecarRegistry $registry;
	private CleanupJob $job;

	public function __construct( ?SidecarRegistry $registry = null, ?CleanupJob $job = null ) {
		$this->registry = $registry ?? new SidecarRegistry();
		$this->job      = $job ?? new CleanupJob();
	}

	/** @return array<string,mixed> */
	public function startScan( string $mode = 'obsolete' ): array {
		return $this->publicState( $this->job->start( $mode ) );
	}

	/** @return array<string,mixed> */
	public function current(): array {
		$state = $this->job->current();

		return null === $state ? array(
			'phase' => 'idle',
			'done'  => true,
		) : $this->publicState( $state );
	}

	/** @return array<string,mixed> */
	public function scanBatch( string $run_id ): array {
		$state = $this->job->requireRun( $run_id );
		if ( 'scanning' !== (string) ( $state['phase'] ?? '' ) ) {
			return $this->publicState( $state );
		}

		$rows = $this->registry->recordsAfter( (int) $state['cursor'], 200 );
		foreach ( $rows as $record ) {
			$state['cursor']  = max( (int) $state['cursor'], (int) ( $record['id'] ?? 0 ) );
			$state['scanned'] = (int) $state['scanned'] + 1;
			$output           = (string) ( $record['output_path'] ?? '' );
			$hash             = (string) ( $record['output_hash'] ?? '' );

			if ( ! $this->isConsistentRecord( $record ) ) {
				$this->addError( $state, __( 'An inconsistent generated-file registry record was retained.', 'pdev-image-optimizer' ) );
				continue;
			}

			$filesystem = Filesystem::instance();
			if ( ! $filesystem->is_file( $output ) ) {
				$this->registry->forgetHash( $hash );
				$state['skipped'] = (int) $state['skipped'] + 1;
				continue;
			}

			$reason = $this->candidateReason( $record, Settings::get()['output_format'] );
			if ( null === $reason ) {
				continue;
			}

			$state[ $reason ] = (int) $state[ $reason ] + 1;

			// A current output is a candidate only in an "all" scan; otherwise it is
			// counted for transparency but kept.
			if ( 'current_format' === $reason && 'all' !== (string) ( $state['mode'] ?? 'obsolete' ) ) {
				continue;
			}

			$state['candidate_hashes'][] = $hash;
			$state['candidates']         = (int) $state['candidates'] + 1;
			$state['bytes']              = (int) $state['bytes'] + max( 0, (int) $filesystem->size( $output ) );
		}

		if ( count( $rows ) < 200 ) {
			$state['phase'] = 'preview';
			$state['done']  = true;
		}
		$this->job->save( $state );

		return $this->publicState( $state );
	}

	/** @return array<string,mixed> */
	public function deleteBatch( string $run_id ): array {
		$state = $this->job->requireRun( $run_id );
		if ( ! in_array( (string) ( $state['phase'] ?? '' ), array( 'preview', 'deleting' ), true ) ) {
			throw new \RuntimeException( esc_html__( 'Cleanup requires a completed preview.', 'pdev-image-optimizer' ) );
		}

		$state['phase'] = 'deleting';
		$hashes         = is_array( $state['candidate_hashes'] ?? null ) ? $state['candidate_hashes'] : array();
		$end            = min( count( $hashes ), (int) $state['delete_cursor'] + 100 );
		$filesystem     = Filesystem::instance();
		for ( $index = (int) $state['delete_cursor']; $index < $end; ++$index ) {
			$record = $this->registry->recordForHash( (string) $hashes[ $index ] );
			if ( null === $record ) {
				$state['skipped'] = (int) $state['skipped'] + 1;
				continue;
			}

			$output = (string) $record['output_path'];
			if ( ! $this->isConsistentRecord( $record ) ) {
				$this->addError( $state, __( 'An inconsistent generated-file registry record was retained.', 'pdev-image-optimizer' ) );
				continue;
			}
			if ( ! $filesystem->is_file( $output ) ) {
				$this->registry->forgetHash( (string) $record['output_hash'] );
				$state['skipped'] = (int) $state['skipped'] + 1;
				continue;
			}
			$reason = $this->candidateReason( $record, Settings::get()['output_format'] );
			if ( null === $reason ) {
				$state['skipped'] = (int) $state['skipped'] + 1;
				continue;
			}

			$bytes = max( 0, (int) $filesystem->size( $output ) );
			if ( $filesystem->delete( $output, false, 'f' ) ) {
				$this->registry->forgetHash( (string) $record['output_hash'] );
				$state['deleted']     = (int) $state['deleted'] + 1;
				$state['freed_bytes'] = (int) $state['freed_bytes'] + $bytes;
				if ( 'current_format' === $reason ) {
					$this->requireRegeneration( $record );
				}
			} else {
				$this->addError( $state, __( 'An optimized file could not be deleted and remains registered.', 'pdev-image-optimizer' ) );
			}
		}

		$state['delete_cursor'] = $end;
		$state['done']          = $end >= count( $hashes );
		if ( $state['done'] ) {
			$state['phase'] = 'deleted';
		}
		$this->job->save( $state );

		return $this->publicState( $state );
	}

	/** @param array<string,mixed>|null $record */
	public function candidateReason( ?array $record, string $active_format ): ?string {
		if ( null === $record || ! $this->isConsistentRecord( $record ) ) {
			return null;
		}

		$source = (string) $record['source_path'];
		if ( ! Filesystem::instance()->is_file( $source ) ) {
			return 'missing_source';
		}
		if ( (string) $record['format'] !== $active_format ) {
			return 'inactive_format';
		}
		if ( 'attachment' === (string) $record['scope'] ) {
			$attachment_id = (int) ( $record['attachment_id'] ?? 0 );
			$post          = $attachment_id > 0 ? get_post( $attachment_id ) : null;
			if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
				return 'stale_owner';
			}
			$known = array_map( 'wp_normalize_path', ( new AttachmentFiles() )->get( $attachment_id ) );
			if ( ! in_array( wp_normalize_path( $source ), $known, true ) ) {
				return 'stale_owner';
			}
		}

		return 'current_format';
	}

	/**
	 * Force the owner of a still-valid deleted output to regenerate it.
	 *
	 * @param array<string,mixed> $record
	 */
	private function requireRegeneration( array $record ): void {
		if ( 'attachment' === (string) $record['scope'] ) {
			$attachment_id = (int) ( $record['attachment_id'] ?? 0 );
			if ( $attachment_id > 0 ) {
				delete_post_meta( $attachment_id, Settings::ATTACHMENT_SIGNATURE_META );
			}
		} else {
			delete_option( Settings::THEME_MANIFEST_OPTION );
		}

		update_option( Settings::REOPTIMIZE_OPTION, true, false );
	}

	/** @param array<string,mixed> $record */
	private function isConsistentRecord( array $record ): bool {
		$output = wp_normalize_path( (string) ( $record['output_path'] ?? '' ) );
		$source = wp_normalize_path( (string) ( $record['source_path'] ?? '' ) );
		$format = (string) ( $record['format'] ?? '' );
		$parsed = ( new SidecarPath() )->parse( $output );

		return null !== $parsed
			&& $source === $parsed['source']
			&& $format === $parsed['format']
			&& hash( 'sha256', $output ) === (string) ( $record['output_hash'] ?? '' )
			&& hash( 'sha256', $source ) === (string) ( $record['source_hash'] ?? '' )
			&& $this->registry->isOwnedOutput( $source, $output, $format );
	}

	/** @param array<string,mixed> $state */
	private function addError( array &$state, string $message ): void {
		$errors = is_array( $state['errors'] ?? null ) ? $state['errors'] : array();
		if ( count( $errors ) < 20 ) {
			$errors[] = $message;
		}
		$state['errors'] = $errors;
	}

	/** @param array<string,mixed> $state
	 *  @return array<string,mixed>
	 */
	private function publicState( array $state ): array {
		unset( $state['candidate_hashes'], $state['cursor'], $state['delete_cursor'] );

		return $state;
	}
}
