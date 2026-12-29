<?php

namespace PDEV\ImageOptimizer\Cleanup;

use PDEV\ImageOptimizer\Conversion\GeneratedFiles;
use PDEV\ImageOptimizer\Conversion\SidecarPath;
use PDEV\ImageOptimizer\Filesystem;
use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Optimization\OperationLock;

/**
 * Previews and deletes the optimized files this plugin generated.
 *
 * There is no ownership index: a file is a cleanup candidate only when it lives
 * under a managed root (uploads or the active theme) and its name matches the
 * strict `<name>.<source-ext>.pio.<output-ext>` shape. The scan walks those
 * roots in resumable batches; deletion runs over the completed preview list.
 */
final class CleanupService {

	private const MAX_CANDIDATES = 20000;
	private const DELETE_BATCH   = 100;

	private GeneratedFiles $generated;
	private CleanupJob $job;

	public function __construct( ?GeneratedFiles $generated = null, ?CleanupJob $job = null ) {
		$this->generated = $generated ?? new GeneratedFiles();
		$this->job       = $job ?? new CleanupJob();
	}

	/** @return array<string,mixed> */
	public function startScan( string $mode = 'obsolete' ): array {
		return OperationLock::run( fn(): array => $this->scan( $mode ) );
	}

	private function scan( string $mode ): array {
		$state = $this->job->start( $mode );
		$state['scan_format'] = Settings::get()['output_format'];
		$roots = $this->generated->roots();
		$state['scan_stack'] = array();
		foreach ( $roots as $root ) {
			$nested = false;
			foreach ( $roots as $other ) {
				if ( $root !== $other && str_starts_with( $root, trailingslashit( $other ) ) ) {
					$nested = true;
					break;
				}
			}
			if ( ! $nested ) {
				$state['scan_stack'][] = array( 'path' => $root, 'offset' => 0 );
			}
		}
		$this->job->save( $state );
		return $this->scanPreview( $state['run_id'] );
	}

	private function scanPreview( string $run_id ): array {
		$state = $this->job->requireRun( $run_id );
		if ( 'scanning' !== $state['phase'] ) {
			return $this->publicState( $state );
		}
		if ( ! isset( $state['scan_stack'] ) ) {
			throw new \RuntimeException( __( 'Start a new cleanup scan after updating the plugin.', 'pdev-image-optimizer' ) );
		}
		$active_format = Settings::get()['output_format'];
		if ( ( $state['scan_format'] ?? '' ) !== $active_format ) {
			throw new \RuntimeException( __( 'The output format changed. Start a new cleanup scan.', 'pdev-image-optimizer' ) );
		}
		$filesystem    = Filesystem::instance();
		$remaining     = self::MAX_CANDIDATES - count( $state['candidate_paths'] );
		$batch         = $this->generated->scanBatch( $state['scan_stack'], 500, $remaining );
		$state['visited'] = (int) ( $state['visited'] ?? 0 ) + $batch['visited'];
		if ( $batch['unreadable'] > 0 ) {
			$this->addError( $state, __( 'Some directories could not be read. The preview may be incomplete; scan again after checking directory permissions.', 'pdev-image-optimizer' ) );
		}

		foreach ( $batch['paths'] as $output ) {
			$state['scanned'] = (int) $state['scanned'] + 1;

			$reason = $this->candidateReason( $output, $active_format );
			if ( null === $reason ) {
				continue;
			}
			$state[ $reason ] = (int) $state[ $reason ] + 1;

			// A current-format output is only a candidate in an "all" scan; in an
			// "obsolete" scan it is counted for transparency but kept.
			if ( 'current_format' === $reason && 'all' !== (string) $state['mode'] ) {
				continue;
			}

			$state['candidate_paths'][] = $output;
			$state['candidates']        = (int) $state['candidates'] + 1;
			$state['bytes']             = (int) $state['bytes'] + max( 0, (int) $filesystem->size( $output ) );
		}

		$state['truncated'] = count( $state['candidate_paths'] ) >= self::MAX_CANDIDATES && ! empty( $state['scan_stack'] );
		if ( $state['truncated'] ) {
			$this->addError(
				$state,
				sprintf(
					/* translators: %d: maximum number of files previewed per run. */
					__( 'The preview limit of %d files was reached. More files may remain; delete this batch, then scan again.', 'pdev-image-optimizer' ),
					self::MAX_CANDIDATES
				)
			);
		}

		$state['done'] = empty( $state['scan_stack'] ) || $state['truncated'];
		if ( $state['done'] ) {
			$state['phase'] = 'preview';
			unset( $state['scan_stack'] );
		}
		OperationLock::assertOwned();
		$this->job->save( $state );

		return $this->publicState( $state );
	}

	/** @return array<string,mixed> */
	public function scanBatch( string $run_id ): array {
		return OperationLock::run( fn(): array => $this->scanPreview( $run_id ) );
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
	public function deleteBatch( string $run_id ): array {
		return OperationLock::run( fn(): array => $this->deletePreview( $run_id ) );
	}

	private function deletePreview( string $run_id ): array {
		$state = $this->job->requireRun( $run_id );
		if ( ! in_array( (string) ( $state['phase'] ?? '' ), array( 'preview', 'deleting' ), true ) ) {
			throw new \RuntimeException( esc_html__( 'Cleanup requires a completed preview.', 'pdev-image-optimizer' ) );
		}

		$state['phase'] = 'deleting';
		$paths          = is_array( $state['candidate_paths'] ?? null ) ? array_values( $state['candidate_paths'] ) : array();
		$active_format  = Settings::get()['output_format'];
		$filesystem     = Filesystem::instance();
		$sidecars       = new SidecarPath();
		$end            = min( count( $paths ), (int) $state['delete_cursor'] + self::DELETE_BATCH );
		$invalidated    = false;

		for ( $index = (int) $state['delete_cursor']; $index < $end; ++$index ) {
			$output = (string) $paths[ $index ];

			if ( ! ( $sidecars->isGeneratedName( $output ) || $sidecars->isTempName( $output ) ) || ! $this->generated->contains( $output ) || ! $filesystem->is_file( $output ) ) {
				$state['skipped'] = (int) $state['skipped'] + 1;
				continue;
			}

			$reason = $this->candidateReason( $output, $active_format );
			if ( null === $reason || ( 'current_format' === $reason && 'all' !== (string) $state['mode'] ) ) {
				$state['skipped'] = (int) $state['skipped'] + 1;
				continue;
			}

			OperationLock::assertOwned();
			if ( 'current_format' === $reason && ! $invalidated ) {
				// Invalidate before deleting: a killed request must never leave valid signatures.
				$this->invalidateOptimizationState();
				$invalidated = true;
			}
			$bytes = max( 0, (int) $filesystem->size( $output ) );
			if ( $filesystem->delete( $output, false, 'f' ) ) {
				$state['deleted']     = (int) $state['deleted'] + 1;
				$state['freed_bytes'] = (int) $state['freed_bytes'] + $bytes;
			} else {
				$this->addError( $state, __( 'An optimized file could not be deleted.', 'pdev-image-optimizer' ) );
			}
		}

		$state['delete_cursor'] = $end;
		$state['done']          = $end >= count( $paths );
		if ( $state['done'] ) {
			$state['phase'] = 'deleted';
		}
		$this->job->saveProgress( $state );

		return $this->publicState( $state );
	}

	/**
	 * Why a generated file is a cleanup candidate, or null when it is a current,
	 * still-needed output. `$output` has already passed isGeneratedName() or
	 * isTempName(); a temp file only counts once no conversion can still own it.
	 */
	public function candidateReason( string $output, string $active_format ): ?string {
		$sidecars = new SidecarPath();
		if ( $sidecars->isTempName( $output ) ) {
			return Filesystem::instance()->mtime( $output ) < time() - HOUR_IN_SECONDS ? 'stale_temp' : null;
		}

		$parsed = $sidecars->parse( $output );
		if ( null === $parsed ) {
			return null;
		}

		if ( ! Filesystem::instance()->is_file( $parsed['source'] ) ) {
			return 'missing_source';
		}
		if ( $parsed['format'] !== $active_format ) {
			return 'inactive_format';
		}

		return 'current_format';
	}

	/**
	 * Deleting a still-current output means the source must be optimized again.
	 * Without an ownership index we cannot target individual attachments, so the
	 * whole optimization state is cleared — which is what an "all" cleanup means.
	 */
	private function invalidateOptimizationState(): void {
		delete_post_meta_by_key( Settings::ATTACHMENT_SIGNATURE_META );
		delete_option( Settings::THEME_MANIFEST_OPTION );
		update_option( Settings::REOPTIMIZE_OPTION, true, false );
		Settings::resetOptimizationJob();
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
		unset( $state['candidate_paths'], $state['delete_cursor'], $state['invalidate_on_finish'], $state['scan_stack'], $state['scan_format'] );

		return $state;
	}
}
