<?php

namespace PDEV\ImageOptimizer\Cli;

use PDEV\ImageOptimizer\Cleanup\CleanupService;
use PDEV\ImageOptimizer\Cloudflare\CloudflareConfig;
use PDEV\ImageOptimizer\Cloudflare\CloudflareIntegration;
use PDEV\ImageOptimizer\Conversion\Converter;
use PDEV\ImageOptimizer\Conversion\ThemeImages;
use PDEV\ImageOptimizer\Delivery\ApacheRules;
use PDEV\ImageOptimizer\Delivery\DeliveryTest;
use PDEV\ImageOptimizer\Optimization\OptimizationJob;
use PDEV\ImageOptimizer\Settings;
use WP_CLI;
use WP_CLI\Utils;
use WP_Query;

/**
 * Optimize the media library, clean up generated files and check delivery from the command line.
 */
final class Command {

	private const LOCK_REFRESH_SECONDS = 20;

	/**
	 * Convert the media library (and active-theme images, when enabled) to the selected format.
	 *
	 * Shares the optimization lock with the admin screen: if a bulk run is in
	 * progress there, this command stops rather than converting the same images
	 * twice.
	 *
	 * Change the output format or speed first with "wp pdevio set".
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Reconvert every image, ignoring the "already optimized" markers.
	 *
	 * [--attachments-only]
	 * : Skip active-theme images.
	 *
	 * [--theme-only]
	 * : Only convert active-theme images.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pdevio optimize
	 *     wp pdevio optimize --force
	 *     wp pdevio optimize --attachments-only
	 *
	 * @param string[]              $args       Positional arguments (unused).
	 * @param array<string,mixed>   $assoc_args Flags.
	 */
	public function optimize( array $args, array $assoc_args ): void {
		unset( $args );

		$force            = (bool) Utils\get_flag_value( $assoc_args, 'force', false );
		$attachments_only = (bool) Utils\get_flag_value( $assoc_args, 'attachments-only', false );
		$theme_only       = (bool) Utils\get_flag_value( $assoc_args, 'theme-only', false );

		if ( $attachments_only && $theme_only ) {
			WP_CLI::error( 'Use only one of --attachments-only and --theme-only.' );
		}

		$settings = Settings::get();
		if ( array() === $settings['source_formats'] ) {
			WP_CLI::error( 'No source formats are selected. Set them on the plugin Settings screen first.' );
		}

		$converter = new Converter();
		if ( null === $converter->driverFor( $settings['output_format'] ) ) {
			WP_CLI::error( sprintf( 'Neither Imagick nor GD can encode %s on this server.', strtoupper( $settings['output_format'] ) ) );
		}

		$job   = new OptimizationJob();
		$token = $job->acquireLock();
		if ( false === $token ) {
			WP_CLI::error( 'An optimization run is already in progress (started on the admin screen). Wait for it to finish, then try again.' );
		}

		$this->last_lock_refresh = microtime( true );
		$totals                  = array(
			'converted'    => 0,
			'skipped'      => 0,
			'failed'       => 0,
			'missing'      => 0,
			'theme_done'   => 0,
			'theme_failed' => 0,
			'changed'      => 0,
		);
		$errors                  = array();

		try {
			try {
				if ( ! $theme_only ) {
					$this->optimizeAttachments( $converter, $job, $token, $force, $totals, $errors );
				}

				if ( ! $attachments_only ) {
					$this->optimizeTheme( $converter, $job, $token, $force, $totals, $errors );
				}

				if ( $force && ! $attachments_only && ! $theme_only ) {
					Settings::startRepair();
				}

				$this->finishOptimize( $converter, $attachments_only, $theme_only, count( $errors ) - $totals['missing'], $totals['missing'], $totals['changed'] > 0 );
			} finally {
				$job->releaseLock( $token );
			}
		} catch ( \RuntimeException $exception ) {
			$this->reportErrors( $errors );
			WP_CLI::error( $exception->getMessage() );
		}

		WP_CLI::log( '' );
		if ( ! $theme_only ) {
			WP_CLI::log(
				sprintf(
					'Attachments: %s converted, %s already optimal, %s failed.',
					number_format_i18n( $totals['converted'] ),
					number_format_i18n( $totals['skipped'] ),
					number_format_i18n( $totals['failed'] )
				)
			);
		}
		if ( ! $attachments_only && $settings['optimize_theme_images'] ) {
			WP_CLI::log(
				sprintf(
					'Theme images: %s processed, %s failed.',
					number_format_i18n( $totals['theme_done'] ),
					number_format_i18n( $totals['theme_failed'] )
				)
			);
		}

		$this->reportErrors( $errors );

		if ( array() === $errors ) {
			WP_CLI::success( 'Optimization complete.' );
		} else {
			WP_CLI::warning( sprintf( 'Optimization finished with %s error(s).', number_format_i18n( count( $errors ) ) ) );
		}
	}

	/**
	 * Convert one or more attachments by ID.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more attachment IDs.
	 *
	 * [--force]
	 * : Reconvert even when the optimized files already look current.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pdevio convert 42 51 60
	 *     wp pdevio convert 42 --force
	 *
	 * @param string[]            $args       Attachment IDs.
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function convert( array $args, array $assoc_args ): void {
		try {
			\PDEV\ImageOptimizer\Optimization\OperationLock::run( fn() => $this->convertSelected( $args, $assoc_args ) );
		} catch ( \RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	private function convertSelected( array $args, array $assoc_args ): void {
		$force     = (bool) Utils\get_flag_value( $assoc_args, 'force', false );
		$converter = new Converter();
		$converted = 0;
		$skipped   = 0;
		$failed    = 0;

		foreach ( $args as $raw_id ) {
			$id   = absint( $raw_id );
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post || 'attachment' !== $post->post_type ) {
				WP_CLI::warning( sprintf( '#%s is not an attachment — skipped.', $raw_id ) );
				continue;
			}

			$result     = $converter->convertAttachment( $id, $force );
			$converted += (int) $result['converted'];
			$skipped   += (int) $result['skipped'];
			if ( array() !== $result['errors'] ) {
				++$failed;
				foreach ( $result['errors'] as $message ) {
					WP_CLI::warning( sprintf( '#%d: %s', $id, $message ) );
				}
				continue;
			}

			WP_CLI::log( sprintf( '#%d: %d converted, %d already optimal.', $id, $result['converted'], $result['skipped'] ) );
		}

		$summary = sprintf(
			'%s file(s) converted, %s already optimal, %s attachment(s) failed.',
			number_format_i18n( $converted ),
			number_format_i18n( $skipped ),
			number_format_i18n( $failed )
		);
		if ( $failed > 0 ) {
			WP_CLI::warning( $summary );
		} else {
			WP_CLI::success( $summary );
		}
	}

	/**
	 * Delete generated optimized files that are no longer needed.
	 *
	 * Scans the uploads folder and the active theme for files named like
	 * image.jpg.pio.webp. Only those exact generated files are ever removed.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Also delete current-format outputs. The media library and theme are then
	 * re-optimized on the next run.
	 *
	 * [--dry-run]
	 * : Report what would be deleted without deleting anything.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pdevio cleanup --dry-run
	 *     wp pdevio cleanup
	 *     wp pdevio cleanup --all --yes
	 *
	 * @param string[]            $args       Positional arguments (unused).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function cleanup( array $args, array $assoc_args ): void {
		try {
			$this->runCleanup( $args, $assoc_args );
		} catch ( \RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	private function runCleanup( array $args, array $assoc_args ): void {
		unset( $args );

		$all     = (bool) Utils\get_flag_value( $assoc_args, 'all', false );
		$dry_run = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );

		$service = new CleanupService();
		$state   = $service->startScan( $all ? 'all' : 'obsolete' );
		while ( empty( $state['done'] ) ) {
			$state = $service->scanBatch( (string) $state['run_id'] );
		}

		WP_CLI::log(
			sprintf(
				'Scanned %s file(s): %s obsolete-format, %s missing-source, %s current-format.',
				number_format_i18n( (int) $state['scanned'] ),
				number_format_i18n( (int) $state['inactive_format'] ),
				number_format_i18n( (int) $state['missing_source'] ),
				number_format_i18n( (int) $state['current_format'] )
			)
		);

		$candidates = (int) $state['candidates'];
		if ( 0 === $candidates ) {
			WP_CLI::success( 'Nothing to delete.' );
			return;
		}

		WP_CLI::log( sprintf( '%s file(s) totalling %s can be removed.', number_format_i18n( $candidates ), size_format( (int) $state['bytes'] ) ) );

		if ( $dry_run ) {
			WP_CLI::success( 'Dry run — no files were deleted.' );
			return;
		}

		WP_CLI::confirm( sprintf( 'Delete %s generated file(s)?', number_format_i18n( $candidates ) ), $assoc_args );

		$progress = Utils\make_progress_bar( 'Deleting', $candidates );
		$previous = 0;
		do {
			$state = $service->deleteBatch( (string) $state['run_id'] );
			$done  = (int) $state['deleted'] + (int) $state['skipped'];
			$progress->tick( max( 0, $done - $previous ) );
			$previous = $done;
		} while ( empty( $state['done'] ) );
		$progress->finish();

		foreach ( array_slice( is_array( $state['errors'] ) ? $state['errors'] : array(), 0, 10 ) as $message ) {
			WP_CLI::warning( $message );
		}

		WP_CLI::success(
			sprintf(
				'Deleted %s file(s), freed %s.',
				number_format_i18n( (int) $state['deleted'] ),
				size_format( (int) $state['freed_bytes'] )
			)
		);
		if ( $all && (int) $state['current_format'] > 0 ) {
			WP_CLI::log( 'Current-format files were removed — run "wp pdevio optimize" to regenerate them.' );
		}
	}

	/**
	 * Show the optimizer's current state.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pdevio status
	 *
	 * @param string[]            $args       Positional arguments (unused).
	 * @param array<string,mixed> $assoc_args Flags (unused).
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		$settings  = Settings::get();
		$converter = new Converter();
		$total     = $this->attachmentTotal();
		$optimized = $this->optimizedAttachmentTotal();
		$theme     = ( new ThemeImages( $converter ) )->status();

		try {
			$delivery_code = ( new ApacheRules() )->statusCode();
			$delivery      = ( new ApacheRules() )->status( $delivery_code );
		} catch ( \Throwable $exception ) {
			$delivery = 'unknown (' . $exception->getMessage() . ')';
		}

		$test = ( new DeliveryTest() )->current();
		if ( null === $test ) {
			$test_line = 'not run for the current settings';
		} else {
			$test_line = ( $test['success'] ? 'passed' : 'failed' ) . ' — ' . $test['tested_at_utc'];
		}

		$rows = array(
			array(
				'field' => 'Output format',
				'value' => strtoupper( $settings['output_format'] ),
			),
			array(
				'field' => 'Encoder',
				'value' => $converter->activeDriverName( $settings['output_format'] ),
			),
			array(
				'field' => 'Optimization speed',
				'value' => $settings['optimization_speed'],
			),
			array(
				'field' => 'Attachments optimized',
				'value' => sprintf( '%s / %s (%s pending)', number_format_i18n( $optimized ), number_format_i18n( $total ), number_format_i18n( max( 0, $total - $optimized ) ) ),
			),
			array(
				'field' => 'Theme images',
				'value' => $theme['enabled']
					? sprintf( '%s / %s optimized', number_format_i18n( (int) $theme['optimized'] ), number_format_i18n( (int) $theme['total'] ) )
					: 'disabled',
			),
			array(
				'field' => 'Reoptimization pending',
				'value' => get_option( Settings::REOPTIMIZE_OPTION, false ) ? 'yes' : 'no',
			),
			array(
				'field' => 'Delivery rules',
				'value' => $delivery,
			),
			array(
				'field' => 'Live delivery test',
				'value' => $test_line,
			),
		);

		Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * Run the live HTTP image-delivery test.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pdevio test-delivery
	 *
	 * @subcommand test-delivery
	 *
	 * @param string[]            $args       Positional arguments (unused).
	 * @param array<string,mixed> $assoc_args Flags (unused).
	 */
	public function test_delivery( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		$result = ( new DeliveryTest() )->run();
		if ( ! empty( $result['success'] ) ) {
			WP_CLI::success( $result['message'] );
			return;
		}

		WP_CLI::error( $result['message'] );
	}

	/**
	 * Change the output format and/or the optimization speed.
	 *
	 * Both are persistent, exactly like the Settings screen. Switching the format
	 * rewrites the Apache/Nginx delivery rules, clears the last delivery test,
	 * reconfigures Cloudflare when connected, and marks every image for
	 * reoptimization — run "wp pdevio optimize" afterwards. Switching the speed
	 * only changes how far the adaptive throttle may ramp. Run without flags to
	 * print the current values.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : The output format.
	 * ---
	 * options:
	 *   - webp
	 *   - avif
	 * ---
	 *
	 * [--speed=<speed>]
	 * : How hard bulk conversion pushes the server.
	 * ---
	 * options:
	 *   - conservative
	 *   - balanced
	 *   - fast
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp pdevio set
	 *     wp pdevio set --format=avif
	 *     wp pdevio set --speed=fast
	 *     wp pdevio set --format=avif --speed=conservative
	 *
	 * @param string[]            $args       Positional arguments (unused).
	 * @param array<string,mixed> $assoc_args Flags.
	 */
	public function set( array $args, array $assoc_args ): void {
		try {
			\PDEV\ImageOptimizer\Optimization\OperationLock::run( fn() => $this->setOptions( $args, $assoc_args ) );
		} catch ( \RuntimeException $exception ) {
			WP_CLI::error( $exception->getMessage() );
		}
	}

	private function setOptions( array $args, array $assoc_args ): void {
		unset( $args );

		$format = (string) Utils\get_flag_value( $assoc_args, 'format', '' );
		$speed  = (string) Utils\get_flag_value( $assoc_args, 'speed', '' );

		if ( '' === $format && '' === $speed ) {
			$settings = Settings::get();
			WP_CLI::log( sprintf( 'Output format:      %s', strtoupper( $settings['output_format'] ) ) );
			WP_CLI::log( sprintf( 'Optimization speed: %s', $settings['optimization_speed'] ) );
			return;
		}

		if ( '' !== $format ) {
			$this->switchFormat( $format );
		}
		if ( '' !== $speed ) {
			$this->switchSpeed( $speed );
		}

		WP_CLI::success( 'Settings updated.' );
	}

	// ---------------------------------------------------------------------

	private float $last_lock_refresh = 0.0;

	/**
	 * Persist a new output format and run every side effect the Settings screen
	 * runs on a format change. No-op (with a note) when it is already selected.
	 */
	private function switchFormat( string $format ): void {
		$format = strtolower( trim( $format ) );
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			WP_CLI::error( 'Format must be "webp" or "avif".' );
		}

		$settings = Settings::get();
		if ( $format === $settings['output_format'] ) {
			WP_CLI::log( sprintf( 'Output format is already %s — no change.', strtoupper( $format ) ) );
			return;
		}

		if ( null === ( new Converter() )->driverFor( $format ) ) {
			WP_CLI::warning( sprintf( 'Neither Imagick nor GD can encode %s on this server yet — the format is set, but conversion will fail until an encoder is available.', strtoupper( $format ) ) );
		}

		$settings['output_format'] = $format;
		update_option( Settings::OPTION_NAME, Settings::sanitize( $settings ), false );
		update_option( Settings::REOPTIMIZE_OPTION, true, false );
		Settings::resetOptimizationJob();

		$cloudflare = new CloudflareConfig();
		if ( $cloudflare->hasCredentials() ) {
			( new CloudflareIntegration( $cloudflare ) )->configure();
		}

		$rules_written = ( new ApacheRules() )->sync();
		DeliveryTest::clear();

		WP_CLI::log( sprintf( 'Switched output format to %s. Every image is marked for reoptimization.', strtoupper( $format ) ) );
		WP_CLI::log(
			$rules_written
				? 'Delivery rules were rewritten for the new format.'
				: 'Delivery rules could not be written automatically — check the plugin System status screen.'
		);
	}

	/**
	 * Persist a new optimization speed. Nothing to re-sync — the throttle reads
	 * the profile on each batch. No-op (with a note) when already selected.
	 */
	private function switchSpeed( string $speed ): void {
		$speed = strtolower( trim( $speed ) );
		if ( ! in_array( $speed, Settings::OPTIMIZATION_SPEEDS, true ) ) {
			WP_CLI::error( 'Speed must be one of: ' . implode( ', ', Settings::OPTIMIZATION_SPEEDS ) . '.' );
		}

		$settings = Settings::get();
		if ( $speed === $settings['optimization_speed'] ) {
			WP_CLI::log( sprintf( 'Optimization speed is already %s — no change.', $speed ) );
			return;
		}

		$settings['optimization_speed'] = $speed;
		update_option( Settings::OPTION_NAME, Settings::sanitize( $settings ), false );

		$profile = Settings::speedProfile();
		WP_CLI::log(
			sprintf(
				'Optimization speed set to %s (up to %d images per request, %dms minimum cooldown).',
				$speed,
				$profile['max_batch'],
				$profile['min_cooldown_ms']
			)
		);
	}

	/**
	 * @param array<string,int> $totals
	 * @param string[]          $errors
	 */
	private function optimizeAttachments( Converter $converter, OptimizationJob $job, string $token, bool $force, array &$totals, array &$errors ): void {
		$total = $this->attachmentTotal();
		if ( 0 === $total ) {
			WP_CLI::log( 'No source attachments to convert.' );
			return;
		}

		$signature = Settings::signature();
		$mimes     = Settings::sourceMimeTypes();
		$progress  = Utils\make_progress_bar( 'Optimizing attachments', $total );
		$processed = 0;
		$cursor    = 0;
		$page_size = 200;
		$fetched   = $page_size;

		while ( $fetched === $page_size ) {
			$ids     = $this->attachmentIdsAfter( $cursor, $mimes, $page_size );
			$fetched = count( $ids );
			if ( 0 === $fetched ) {
				break;
			}
			update_meta_cache( 'post', $ids );

			foreach ( $ids as $id ) {
				$cursor = $id;
				++$processed;
				$progress->tick();

				if ( ! $force ) {
					$stored = (string) get_post_meta( $id, Settings::ATTACHMENT_SIGNATURE_META, true );
					if ( '' !== $stored && hash_equals( $signature, $stored ) ) {
						++$totals['skipped'];
						continue;
					}
				}

				$result               = $converter->convertAttachment( $id, true );
				$totals['converted'] += (int) $result['converted'];
				$totals['skipped']   += (int) $result['skipped'];
				$totals['changed']   += (int) $result['converted'] + (int) $result['skipped'];
				if ( array() !== $result['errors'] ) {
					++$totals['failed'];
					$totals['missing'] += 0 === $result['files'] ? 1 : 0;
					foreach ( $result['errors'] as $message ) {
						$errors[] = '#' . $id . ': ' . $message;
					}
				}

				$this->maybeRefreshLock( $job, $token );
				if ( 0 === $processed % 50 ) {
					$this->clearObjectCache();
				}
			}
		}

		$progress->finish();
	}

	/**
	 * @param array<string,int> $totals
	 * @param string[]          $errors
	 */
	private function optimizeTheme( Converter $converter, OptimizationJob $job, string $token, bool $force, array &$totals, array &$errors ): void {
		if ( ! Settings::get()['optimize_theme_images'] ) {
			return;
		}

		$theme = new ThemeImages( $converter );
		$total = count( $theme->scan() );
		if ( 0 === $total ) {
			WP_CLI::log( 'No theme images detected.' );
			return;
		}

		if ( $force ) {
			delete_option( Settings::THEME_MANIFEST_OPTION );
		}

		$theme->startJob();
		$progress = Utils\make_progress_bar( 'Optimizing theme images', $total );
		$offset   = 0;

		do {
			$batch    = $theme->convertBatch( $offset, 20 );
			$advanced = max( 0, (int) $batch['offset'] - $offset );
			$progress->tick( $advanced );
			$offset = (int) $batch['offset'];

			$totals['theme_done']   += (int) $batch['optimized'];
			$totals['theme_failed'] += (int) $batch['failed'];
			$totals['changed']      += (int) $batch['converted'] + (int) $batch['skipped'];
			foreach ( $batch['errors'] as $message ) {
				$errors[] = 'theme: ' . $message;
			}

			$this->maybeRefreshLock( $job, $token );
		} while ( empty( $batch['done'] ) );

		$progress->finish();
		$theme->finishJob();
	}

	private function finishOptimize( Converter $converter, bool $attachments_only, bool $theme_only, int $failures, int $missing, bool $changed ): void {
		$full = ! $attachments_only && ! $theme_only;
		if ( $full && 0 === $failures ) {
			$pending       = max( 0, $this->attachmentTotal() - $this->optimizedAttachmentTotal() - $missing );
			$theme_pending = Settings::get()['optimize_theme_images'] ? (int) ( new ThemeImages( $converter ) )->status()['pending'] : 0;
			if ( 0 === $pending && 0 === $theme_pending ) {
				delete_option( Settings::REOPTIMIZE_OPTION );
				Settings::completeRepair();
			}
		}

		// Converted and skipped encodes both count: a re-encode that is not
		// smaller still removes the previous output.
		$cloudflare = new CloudflareConfig();
		if ( $changed && $cloudflare->hasCredentials() ) {
			$purge = ( new CloudflareIntegration( $cloudflare ) )->purgeAll();
			WP_CLI::log( ! empty( $purge['success'] ) ? 'Purged the Cloudflare zone cache.' : 'Cloudflare cache purge did not complete — check the plugin Cloudflare screen.' );
		}

		if ( $full ) {
			Settings::resetOptimizationJob();
		}
	}

	private function maybeRefreshLock( OptimizationJob $job, string $token ): void {
		if ( microtime( true ) - $this->last_lock_refresh < self::LOCK_REFRESH_SECONDS ) {
			return;
		}

		$job->refreshLock( $token );
		$this->last_lock_refresh = microtime( true );
	}

	private function clearObjectCache(): void {
		if ( function_exists( 'WP_CLI\Utils\wp_clear_object_cache' ) ) {
			Utils\wp_clear_object_cache();
		}
	}

	private function attachmentTotal(): int {
		return (int) $this->attachmentQuery( array( 'posts_per_page' => 1 ) )->found_posts;
	}

	private function optimizedAttachmentTotal(): int {
		$query = $this->attachmentQuery(
			array(
				'posts_per_page' => 1,
				'meta_key'       => Settings::ATTACHMENT_SIGNATURE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => Settings::signature(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * @param string[] $mimes
	 * @return int[]
	 */
	private function attachmentIdsAfter( int $cursor, array $mimes, int $limit ): array {
		global $wpdb;

		$where = static function ( string $sql ) use ( $wpdb, $cursor ): string {
			return $sql . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $cursor );
		};

		add_filter( 'posts_where', $where );
		try {
			$query = $this->attachmentQuery(
				array(
					'post_mime_type' => $mimes,
					'fields'         => 'ids',
					'posts_per_page' => $limit,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				)
			);
		} finally {
			remove_filter( 'posts_where', $where );
		}

		return array_map( 'intval', $query->posts );
	}

	/** @param array<string,mixed> $args */
	private function attachmentQuery( array $args ): WP_Query {
		$mimes = Settings::sourceMimeTypes();

		return new WP_Query(
			array_merge(
				array(
					'post_type'              => 'attachment',
					'post_status'            => 'inherit',
					'post_mime_type'         => array() === $mimes ? array( 'application/x-pdev-none' ) : $mimes,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'no_found_rows'          => false,
				),
				$args
			)
		);
	}

	/** @param string[] $errors */
	private function reportErrors( array $errors ): void {
		if ( array() === $errors ) {
			return;
		}

		$shown = array_slice( $errors, 0, 15 );
		foreach ( $shown as $message ) {
			WP_CLI::warning( $message );
		}
		if ( count( $errors ) > count( $shown ) ) {
			WP_CLI::log( sprintf( '…and %s more.', number_format_i18n( count( $errors ) - count( $shown ) ) ) );
		}
	}
}
