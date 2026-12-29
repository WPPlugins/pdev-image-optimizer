<?php

namespace PDEV\ImageOptimizer\Rest;

use PDEV\ImageOptimizer\Cloudflare\CloudflareConfig;
use PDEV\ImageOptimizer\Cloudflare\CloudflareIntegration;
use PDEV\ImageOptimizer\Conversion\Converter;
use PDEV\ImageOptimizer\Conversion\AttachmentFiles;
use PDEV\ImageOptimizer\Conversion\ThemeImages;
use PDEV\ImageOptimizer\Failures\FailureStore;
use PDEV\ImageOptimizer\Optimization\OptimizationJob;
use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Storage\StorageStats;
use WP_Error;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

final class BulkRoute {
	private const TARGET_BATCH_SECONDS = 7.0;
	private const SLOW_BATCH_SECONDS   = 8.0;
	private const HIGH_MEMORY_BYTES    = 201326592; // 192 MB.
	private const SCAN_SIZE            = 50;

	/*
	 * How many times one attachment may be started before it is skipped as a
	 * crash risk. A batch records the attachment it is about to convert before
	 * the encode runs; if a later batch finds that mark still set for the same
	 * id, the previous request died mid-encode (an AVIF encode via libheif can
	 * outrun this server's memory or time ceiling and take the PHP worker with
	 * it, before convertAttachment() can report a normal failure). Retrying only
	 * reproduces the crash and strands the job lock, so the attachment is failed
	 * and the batch moves on. Adjustable through
	 * pdev_image_optimizer_max_attachment_attempts.
	 */
	private const DEFAULT_MAX_ATTACHMENT_ATTEMPTS = 1;

	private Converter $converter;
	private ThemeImages $theme_images;
	private FailureStore $failures;
	private StorageStats $storage;
	private OptimizationJob $job;

	public function __construct( Converter $converter ) {
		$this->converter    = $converter;
		$this->theme_images = new ThemeImages( $converter );
		$this->failures     = new FailureStore();
		$this->storage      = new StorageStats();
		$this->job          = new OptimizationJob();
	}

	public function register(): void {
		register_rest_route(
			'pdev-image-optimizer/v1',
			'/library',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'libraryStatus' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'convertBatch' ),
					'permission_callback' => array( $this, 'canManage' ),
					'args'                => array(
						'run_id' => array(
							'type' => 'string',
							'default' => '',
							'validate_callback' => static fn( $value ): bool => is_string( $value ) && ( '' === $value || 1 === preg_match( '/^[a-zA-Z0-9-]{16,64}$/D', $value ) ),
						),
						'new_run'   => array(
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						'force_all' => array(
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
			)
		);

		register_rest_route(
			'pdev-image-optimizer/v1',
			'/retry',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'retryBatch' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'items' => array(
						'type'     => 'array',
						'required' => true,
					),
				),
			)
		);
	}

	public function canManage(): bool {
		return current_user_can( 'manage_options' );
	}

	/** On multisite the active theme directory is shared by every site using it. */
	private function canManageThemeImages(): bool {
		return ! is_multisite() || current_user_can( 'manage_network_options' );
	}

	public function libraryStatus(): WP_REST_Response {
		return new WP_REST_Response( $this->statusData() );
	}

	public function convertBatch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$lock = $this->job->acquireLock();
		if ( false === $lock ) {
			return new WP_Error(
				'pdev_image_optimizer_job_busy',
				__( 'Another optimization request is already running. PIO will retry automatically.', 'pdev-image-optimizer' ),
				array( 'status' => 409 )
			);
		}

		// Finish the batch even if the browser navigates away mid-request, so the
		// lock is released cleanly instead of being stranded by a killed worker.
		ignore_user_abort( true );

		try {
			return $this->runConversionBatch( $request, $lock );
		} catch ( \RuntimeException $exception ) {
			return new WP_Error( 'pdev_image_operation_busy', $exception->getMessage(), array( 'status' => 409 ) );
		} finally {
			$this->job->releaseLock( $lock );
		}
	}

	private function runConversionBatch( WP_REST_Request $request, string $lock ): WP_REST_Response|WP_Error {
		$force_all = rest_sanitize_boolean( $request->get_param( 'force_all' ) );
		$new_run   = $force_all || rest_sanitize_boolean( $request->get_param( 'new_run' ) );
		$state     = $this->job->current();
		$run_id    = (string) $request->get_param( 'run_id' );
		if ( $new_run && '' === $run_id ) {
			return new WP_Error( 'pdev_run_id_required', __( 'Reload this page before starting optimization.', 'pdev-image-optimizer' ), array( 'status' => 400 ) );
		}
		if ( '' !== $run_id ) {
			$completed = $this->job->completedResponse( $run_id );
			if ( null !== $completed ) {
				return new WP_REST_Response( $completed );
			}
			if ( null !== $state && $state['run_id'] === $run_id ) {
				$new_run = false;
				$force_all = false;
			} elseif ( ! $new_run || $this->job->wasStarted( $run_id ) ) {
				return new WP_Error( 'pdev_run_replaced', __( 'This optimization run was replaced or its settings changed. Reload the page.', 'pdev-image-optimizer' ), array( 'status' => 409 ) );
			}
		}

		if ( $force_all ) {
			// Re-optimize everything: drop the per-attachment and theme
			// "already optimized" markers so no source is skipped this run.
			delete_post_meta_by_key( Settings::ATTACHMENT_SIGNATURE_META );
			delete_option( Settings::THEME_MANIFEST_OPTION );
			update_option( Settings::REOPTIMIZE_OPTION, true, false );
			Settings::startRepair();
			$state = null;
		}

		if ( $new_run || null === $state ) {
			$snapshot = $this->librarySnapshot();
			$this->failures->reset();
			$this->theme_images->startJob();
			$this->storage->startRun();
			$state = $this->job->start( $snapshot['total'], $snapshot['max_id'], $run_id );
		}

		$batch_started = microtime( true );
		$base_scanned  = (int) $state['scanned'];
		$max_attempts  = $this->maxAttachmentAttempts();
		$batch_limit   = max( 1, min( (int) $state['batch_limit'], $this->maxBatchLimit() ) );
		$batch         = $this->pendingBatch(
			(int) $state['cursor_id'],
			(int) $state['max_attachment_id'],
			$batch_limit
		);
		$result        = array(
			'attachments'           => 0,
			'optimized_attachments' => 0,
			'failed_attachments'    => 0,
			'converted'             => 0,
			'skipped'               => 0,
			'already_optimized'     => 0,
			'items'                 => array(),
			'errors'                => array(),
			'storage'               => StorageStats::emptyMeasurement(),
		);
		$processed_ids = array();

		foreach ( $batch['ids'] as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if (
				array() !== $processed_ids
				&& microtime( true ) - $batch_started >= self::TARGET_BATCH_SECONDS
			) {
				break;
			}

			$checkpoint = $batch['checkpoints'][ $attachment_id ];

			if ( $this->attachmentCrashedBefore( $state, $attachment_id, $max_attempts ) ) {
				$file    = get_attached_file( $attachment_id );
				$name    = $file ? wp_basename( $file ) : get_the_title( $attachment_id );
				$message = __( 'PIO skipped this image because converting it stopped the optimization process before it finished. The image is most likely too large to encode within this server’s memory or time limit. Try “Retry failed images”, lower the pixel ceiling with the pdev_image_optimizer_max_pixels filter, or set the output format to WebP.', 'pdev-image-optimizer' );

				++$result['attachments'];
				++$result['failed_attachments'];
				$result['errors'][] = $name . ': ' . $message;
				$result['items'][]  = array(
					'type'      => 'attachment',
					'id'        => $attachment_id,
					'name'      => $name,
					'optimized' => false,
					'converted' => 0,
					'skipped'   => 0,
					'errors'    => array( $message ),
				);
				delete_post_meta( $attachment_id, Settings::ATTACHMENT_SIGNATURE_META );

				$processed_ids[]        = $attachment_id;
				$state['cursor_id']     = $checkpoint['cursor_id'];
				$state['scanned']       = $base_scanned + $checkpoint['scanned'];
				$state['attempt_id']    = 0;
				$state['attempt_count'] = 0;
				$this->job->save( $state );
				continue;
			}

			// Record the attachment as being attempted before the encode runs so
			// a request the web server kills mid-conversion leaves a marker the
			// next batch can see and skip instead of looping on the same file.
			// Only once the lock is confirmed, so a lost lock is not mistaken for a crash.
			$this->job->refreshLock( $lock );
			$state['attempt_count'] = (int) $state['attempt_id'] === $attachment_id ? (int) $state['attempt_count'] + 1 : 1;
			$state['attempt_id']    = $attachment_id;
			$this->job->save( $state );

			$conversion = $this->converter->convertAttachment( $attachment_id, true );
			++$result['attachments'];
			$result['converted'] += $conversion['converted'];
			$result['skipped']   += $conversion['skipped'];
			$result['errors']     = array_merge( $result['errors'], $conversion['errors'] );
			$result['storage']    = StorageStats::combine( $result['storage'], $conversion['storage'] );

			$optimized = $conversion['files'] > 0 && array() === $conversion['errors'];
			++$result[ $optimized ? 'optimized_attachments' : 'failed_attachments' ];

			$file              = get_attached_file( $attachment_id );
			$result['items'][] = array(
				'type'      => 'attachment',
				'id'        => $attachment_id,
				'name'      => $file ? wp_basename( $file ) : get_the_title( $attachment_id ),
				'optimized' => $optimized,
				'converted' => $conversion['converted'],
				'skipped'   => $conversion['skipped'],
				'errors'    => $conversion['errors'],
			);

			$processed_ids[]        = $attachment_id;
			$state['cursor_id']     = $checkpoint['cursor_id'];
			$state['scanned']       = $base_scanned + $checkpoint['scanned'];
			$state['attempt_id']    = 0;
			$state['attempt_count'] = 0;
			$state['changed']      += $conversion['converted'] + $conversion['skipped'];
			$this->job->save( $state );
		}

		$all_selected_processed = count( $processed_ids ) === count( $batch['ids'] );
		if ( $all_selected_processed ) {
			$state['cursor_id'] = $batch['cursor_id'];
			$state['scanned']   = $base_scanned + $batch['scanned'];
			$this->job->save( $state );
		}

		$effective_cursor            = (int) $state['cursor_id'];
		$already_ids                 = array_values(
			array_filter(
				$batch['already_ids'],
				static fn( int $attachment_id ): bool => $attachment_id <= $effective_cursor
			)
		);
		$result['already_optimized'] = count( $already_ids );

		$already_paths    = array();
		$attachment_files = new AttachmentFiles();
		foreach ( $already_ids as $attachment_id ) {
			$already_paths = array_merge( $already_paths, $attachment_files->get( $attachment_id ) );
		}
		$result['storage'] = StorageStats::combine( $result['storage'], StorageStats::measurePaths( $already_paths ) );

		$attachments_done = $all_selected_processed && $batch['done'];
		$theme            = $this->themeIdleBatch( (int) $state['theme_offset'] );
		if ( $attachments_done && 0 === $result['attachments'] && ! $theme['done'] ) {
			$theme                 = $this->theme_images->convertBatch( (int) $state['theme_offset'], (int) $state['batch_limit'] );
			$state['theme_offset'] = $theme['offset'];
			$state['changed']     += $theme['converted'] + $theme['skipped'];
			$this->job->save( $state );
		}

		$result['converted'] += $theme['converted'];
		$result['skipped']   += $theme['skipped'];
		$result['errors']     = array_merge( $result['errors'], $theme['errors'] );
		$result['theme']      = $theme;
		$result['storage']    = StorageStats::combine( $result['storage'], $theme['storage'] );
		$result['offset']     = (int) $state['scanned'];
		$result['total']      = (int) $state['total'];

		$this->failures->update( array_merge( $result['items'], $theme['items'] ) );
		$result['done']     = $attachments_done && $theme['done'];
		$result['failures'] = $this->failures->summary();
		$this->storage->addBatch( $result['storage'] );

		$duration_ms           = max( 1, (int) round( ( microtime( true ) - $batch_started ) * 1000 ) );
		$state                 = $this->adjustLoad( $state, $duration_ms, memory_get_peak_usage( true ) );
		$result['performance'] = array(
			'duration_ms'       => $duration_ms,
			'peak_memory_bytes' => (int) $state['last_peak_memory'],
			'batch_limit'       => (int) $state['batch_limit'],
			'cooldown_ms'       => (int) $state['cooldown_ms'],
			'scanned'           => (int) $state['scanned'],
			'driver'            => $this->converter->activeDriverName( Settings::get()['output_format'] ),
		);

		if ( $result['done'] ) {
			$current_snapshot = $this->librarySnapshot();
			$library_changed  = $current_snapshot['total'] !== (int) $state['total']
				|| $current_snapshot['max_id'] !== (int) $state['max_attachment_id'];
			if ( $library_changed ) {
				update_option( Settings::REOPTIMIZE_OPTION, true, false );
			} else {
				delete_option( Settings::REOPTIMIZE_OPTION );
			}
			if ( ! $this->failures->hasConvertible() ) {
				Settings::completeRepair();
			}
			$this->storage->finishRun();
			$final_status = $this->completedStatus( $state, $theme, $result['failures'], $library_changed );
			$this->theme_images->finishJob();
			$result['status'] = $final_status;

			// Converted and skipped encodes both count: a re-encode that is not
			// smaller still removes the previous output.
			$cloudflare = new CloudflareConfig();
			if ( $state['changed'] > 0 && $cloudflare->hasCredentials() ) {
				( new CloudflareIntegration( $cloudflare ) )->purgeAll();
			}
		} else {
			$this->job->save( $state );
			$result['status'] = null;
		}

		$result['job'] = $this->publicJobState( $result['done'] ? null : $state );
		if ( $result['done'] ) {
			$this->job->finish( $result );
		}

		return new WP_REST_Response( $result );
	}

	public function retryBatch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			return \PDEV\ImageOptimizer\Optimization\OperationLock::run( fn(): WP_REST_Response => $this->runRetryBatch( $request ) );
		} catch ( \RuntimeException $exception ) {
			return new WP_Error( 'pdev_image_operation_busy', $exception->getMessage(), array( 'status' => 409 ) );
		}
	}

	private function runRetryBatch( WP_REST_Request $request ): WP_REST_Response {
		$requested   = $request->get_param( 'items' );
		$items       = $this->failures->allowed( is_array( $requested ) ? $requested : array() );
		$items       = array_slice( $items, 0, 2 );
		$result      = array(
			'optimized' => 0,
			'failed'    => 0,
			'converted' => 0,
			'skipped'   => 0,
			'items'     => array(),
			'errors'    => array(),
		);
		$theme_paths = array();

		foreach ( $items as $item ) {
			if ( 'theme' === ( $item['type'] ?? '' ) ) {
				if ( $this->canManageThemeImages() ) {
					$theme_paths[] = (string) ( $item['name'] ?? '' );
				} else {
					$result['errors'][] = __( 'Only network administrators can optimize the shared theme images.', 'pdev-image-optimizer' );
				}
				continue;
			}

			$attachment_id = absint( $item['id'] ?? 0 );
			$attachment    = get_post( $attachment_id );
			if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
				$result['items'][] = array(
					'type'      => 'attachment',
					'id'        => $attachment_id,
					'name'      => (string) ( $item['name'] ?? '' ),
					'optimized' => true,
					'converted' => 0,
					'skipped'   => 0,
					'errors'    => array(),
				);
				++$result['optimized'];
				continue;
			}

			$conversion = $this->converter->convertAttachment( $attachment_id, true );
			$optimized  = $conversion['files'] > 0 && array() === $conversion['errors'];
			$file       = get_attached_file( $attachment_id );

			$result['converted'] += $conversion['converted'];
			$result['skipped']   += $conversion['skipped'];
			$result['errors']     = array_merge( $result['errors'], $conversion['errors'] );
			++$result[ $optimized ? 'optimized' : 'failed' ];
			$result['items'][] = array(
				'type'      => 'attachment',
				'id'        => $attachment_id,
				'name'      => $file ? wp_basename( $file ) : (string) ( $item['name'] ?? '' ),
				'optimized' => $optimized,
				'converted' => $conversion['converted'],
				'skipped'   => $conversion['skipped'],
				'errors'    => $conversion['errors'],
			);
		}

		if ( array() !== $theme_paths ) {
			$theme                = $this->theme_images->convertSelected( $theme_paths );
			$result['optimized'] += $theme['optimized'];
			$result['failed']    += $theme['failed'];
			$result['converted'] += $theme['converted'];
			$result['skipped']   += $theme['skipped'];
			$result['items']      = array_merge( $result['items'], $theme['items'] );
			$result['errors']     = array_merge( $result['errors'], $theme['errors'] );
		}

		$this->failures->update( $result['items'] );
		$result['failures'] = $this->failures->summary();
		if ( null === $this->job->current() && ! $this->failures->hasConvertible() ) {
			$snapshot = $this->librarySnapshot();
			if ( $this->countOptimized( $snapshot['max_id'] ) + $result['failures']['count'] >= $snapshot['total'] ) {
				Settings::completeRepair();
			}
		}

		return new WP_REST_Response( $result );
	}

	/** @return array<string,mixed> */
	private function statusData( bool $use_theme_snapshot = false ): array {
		$snapshot  = $this->librarySnapshot();
		$total     = $snapshot['total'];
		$optimized = $this->countOptimized( $snapshot['max_id'] );
		$pending   = max( 0, $total - $optimized );
		$theme     = $this->theme_images->status( $use_theme_snapshot );

		if ( 0 === $total && 0 === $theme['total'] ) {
			delete_option( Settings::REOPTIMIZE_OPTION );
		}

		return array(
			'total'                   => $total,
			'optimized'               => $optimized,
			'pending'                 => $pending,
			'reoptimization_required' => (bool) get_option( Settings::REOPTIMIZE_OPTION, false ),
			'theme'                   => $theme,
			'failures'                => $this->failures->summary(),
			'storage'                 => $this->storage->current(),
			'job'                     => $this->publicJobState( $this->job->current() ),
		);
	}

	/** @return array{total:int,max_id:int} */
	private function librarySnapshot(): array {
		$query = new WP_Query(
			array_merge(
				$this->queryArgs(),
				array(
					'posts_per_page' => 1,
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'no_found_rows'  => false,
				)
			)
		);

		return array(
			'total'  => (int) $query->found_posts,
			'max_id' => empty( $query->posts ) ? 0 : (int) $query->posts[0],
		);
	}

	private function countOptimized( int $max_attachment_id ): int {
		global $wpdb;

		$mime_types = Settings::sourceMimeTypes();
		if ( array() === $mime_types ) {
			return 0;
		}

		// Same rows as queryArgs(). Only the first signature row counts, as with
		// get_post_meta( ..., true ), and the binary cast keeps the match case-sensitive.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One aggregate read instead of walking the library.
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} m ON m.meta_id = (
				SELECT MIN(meta_id) FROM {$wpdb->postmeta} WHERE post_id = p.ID AND meta_key = %s
			)
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.ID <= %d
			AND p.post_mime_type IN (" . implode( ',', array_fill( 0, count( $mime_types ), '%s' ) ) . ')
			AND CAST(m.meta_value AS BINARY) = %s',
			array_merge( array( Settings::ATTACHMENT_SIGNATURE_META, $max_attachment_id ), $mime_types, array( Settings::signature() ) )
		) );
	}

	/**
	 * @return array{ids:int[],already_ids:int[],checkpoints:array<int,array{cursor_id:int,scanned:int}>,cursor_id:int,scanned:int,done:bool}
	 */
	private function pendingBatch( int $cursor_id, int $max_attachment_id, int $limit ): array {
		$query       = $this->queryAfterId( $cursor_id, $max_attachment_id, self::SCAN_SIZE );
		$ids         = array();
		$already_ids = array();
		$checkpoints = array();
		$cursor      = $cursor_id;
		$scanned     = 0;
		$signature   = Settings::signature();
		$limit_hit   = false;

		if ( ! empty( $query->posts ) ) {
			update_meta_cache( 'post', $query->posts );
		}

		foreach ( $query->posts as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			$cursor        = $attachment_id;
			++$scanned;
			$stored_signature = (string) get_post_meta( $attachment_id, Settings::ATTACHMENT_SIGNATURE_META, true );

			if ( '' !== $stored_signature && hash_equals( $signature, $stored_signature ) ) {
				$already_ids[] = $attachment_id;
				continue;
			}

			$ids[]                         = $attachment_id;
			$checkpoints[ $attachment_id ] = array(
				'cursor_id' => $cursor,
				'scanned'   => $scanned,
			);

			if ( count( $ids ) >= $limit ) {
				$limit_hit = true;
				break;
			}
		}

		return array(
			'ids'         => $ids,
			'already_ids' => $already_ids,
			'checkpoints' => $checkpoints,
			'cursor_id'   => $cursor,
			'scanned'     => $scanned,
			'done'        => 0 === $max_attachment_id
				|| $cursor >= $max_attachment_id
				|| ( ! $limit_hit && count( $query->posts ) < self::SCAN_SIZE ),
		);
	}

	private function queryAfterId( int $cursor_id, int $max_attachment_id, int $limit ): WP_Query {
		global $wpdb;

		$where_filter = static function ( string $where ) use ( $wpdb, $cursor_id, $max_attachment_id ): string {
			return $where . $wpdb->prepare(
				" AND {$wpdb->posts}.ID > %d AND {$wpdb->posts}.ID <= %d",
				$cursor_id,
				$max_attachment_id
			);
		};

		add_filter( 'posts_where', $where_filter );
		try {
			return new WP_Query(
				array_merge(
					$this->queryArgs(),
					array(
						'posts_per_page' => max( 1, $limit ),
						'orderby'        => 'ID',
						'order'          => 'ASC',
						'no_found_rows'  => true,
					)
				)
			);
		} finally {
			remove_filter( 'posts_where', $where_filter );
		}
	}

	/** @return array<string,mixed> */
	private function queryArgs(): array {
		$mime_types = Settings::sourceMimeTypes();

		if ( array() === $mime_types ) {
			$mime_types = array( 'application/x-pdev-no-image-selected' );
		}

		return array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'post_mime_type'         => $mime_types,
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);
	}

	/** @return array<string,mixed> */
	private function themeIdleBatch( int $offset ): array {
		$status = $this->theme_images->status( true );

		return array(
			'total'     => (int) $status['total'],
			'offset'    => min( $offset, (int) $status['total'] ),
			'done'      => $offset >= (int) $status['total'] || ! $this->canManageThemeImages(),
			'optimized' => 0,
			'failed'    => 0,
			'converted' => 0,
			'skipped'   => 0,
			'items'     => array(),
			'errors'    => array(),
			'storage'   => StorageStats::emptyMeasurement(),
		);
	}

	/**
	 * Upper bound on how many times one attachment may be started before it is
	 * skipped as a crash risk.
	 */
	private function maxAttachmentAttempts(): int {
		return max(
			1,
			(int) apply_filters( 'pdev_image_optimizer_max_attachment_attempts', self::DEFAULT_MAX_ATTACHMENT_ATTEMPTS )
		);
	}

	/**
	 * Whether the attachment about to be processed already started (and never
	 * finished) in an earlier batch enough times to be treated as a file that
	 * crashes the worker rather than one that merely fails.
	 *
	 * @param array<string,mixed> $state
	 */
	private function attachmentCrashedBefore( array $state, int $attachment_id, int $max_attempts ): bool {
		return (int) ( $state['attempt_id'] ?? 0 ) === $attachment_id
			&& (int) ( $state['attempt_count'] ?? 0 ) >= $max_attempts;
	}

	/**
	 * AVIF encoding is far slower and heavier than WebP and cannot be safely
	 * interrupted, so only ever attempt one image per request for it.
	 */
	private function singleImageBatches(): bool {
		return 'avif' === Settings::get()['output_format'];
	}

	/**
	 * How many images the adaptive throttle may ramp to per request. Comes from
	 * the chosen optimization speed, overridable with the
	 * `pdev_image_optimizer_max_batch_limit` filter. AVIF is always one.
	 */
	private function maxBatchLimit(): int {
		if ( $this->singleImageBatches() ) {
			return 1;
		}

		return max( 1, min( 16, (int) apply_filters( 'pdev_image_optimizer_max_batch_limit', Settings::speedProfile()['max_batch'] ) ) );
	}

	/**
	 * The shortest cooldown the throttle may settle on between requests once the
	 * server keeps proving itself fast. From the optimization speed, overridable
	 * with `pdev_image_optimizer_min_cooldown_ms`.
	 */
	private function minCooldownMs(): int {
		return max( 0, min( 5000, (int) apply_filters( 'pdev_image_optimizer_min_cooldown_ms', Settings::speedProfile()['min_cooldown_ms'] ) ) );
	}

	/** @param array<string,mixed> $state
	 *  @return array<string,mixed>
	 */
	private function adjustLoad( array $state, int $duration_ms, int $peak_memory ): array {
		$slow            = $duration_ms >= (int) ( self::SLOW_BATCH_SECONDS * 1000 )
			|| $peak_memory >= self::HIGH_MEMORY_BYTES;
		$memory_headroom = $peak_memory < (int) ( self::HIGH_MEMORY_BYTES * 0.6 );
		$max_batch       = $this->maxBatchLimit();
		$min_cooldown    = $this->minCooldownMs();

		if ( $slow ) {
			// A batch that ran long or hit the memory ceiling: back off hard.
			$state['batch_limit']  = 1;
			$state['cooldown_ms']  = 2000;
			$state['fast_batches'] = 0;
		} elseif ( $duration_ms > 6000 ) {
			$state['batch_limit']  = 1;
			$state['cooldown_ms']  = 1500;
			$state['fast_batches'] = 0;
		} elseif ( $duration_ms <= 2500 && $memory_headroom ) {
			// The server keeps handling batches quickly with memory to spare —
			// grow the batch one step per two consecutive fast batches and let
			// the cooldown fall toward the speed profile's floor.
			$state['fast_batches'] = min( 20, (int) $state['fast_batches'] + 1 );
			if ( (int) $state['fast_batches'] >= 2 && 0 === (int) $state['fast_batches'] % 2 ) {
				$state['batch_limit'] = min( $max_batch, (int) $state['batch_limit'] + 1 );
			}
			$state['cooldown_ms'] = $duration_ms <= 1200 ? $min_cooldown : max( $min_cooldown, 600 );
		} else {
			// Steady (2.5–6 s) or fast but memory-tight: hold position.
			$state['batch_limit']  = min( (int) $state['batch_limit'], $max_batch );
			$state['cooldown_ms']  = 1000;
			$state['fast_batches'] = 0;
		}

		$state['batch_limit']      = max( 1, min( $max_batch, (int) $state['batch_limit'] ) );
		$state['last_batch_ms']    = $duration_ms;
		$state['last_peak_memory'] = max( 0, $peak_memory );

		return $state;
	}

	/** @param array<string,mixed> $state
	 *  @param array<string,mixed> $theme
	 *  @param array<string,mixed> $failures
	 *  @return array<string,mixed>
	 */
	private function completedStatus( array $state, array $theme, array $failures, bool $library_changed ): array {
		$attachment_failures = 0;
		$theme_failures      = 0;
		foreach ( $failures['items'] ?? array() as $item ) {
			if ( 'theme' === ( $item['type'] ?? '' ) ) {
				++$theme_failures;
			} else {
				++$attachment_failures;
			}
		}

		$theme_status = $this->theme_images->status( true );
		if ( $this->canManageThemeImages() ) {
			$theme_status['optimized'] = max( 0, (int) $theme['total'] - $theme_failures );
			$theme_status['pending']   = $theme_failures;
		}

		return array(
			'total'                   => (int) $state['total'],
			'optimized'               => max( 0, (int) $state['total'] - $attachment_failures ),
			'pending'                 => $attachment_failures,
			'reoptimization_required' => $library_changed,
			'theme'                   => $theme_status,
			'failures'                => $failures,
			'storage'                 => $this->storage->current(),
			'job'                     => $this->publicJobState( null ),
		);
	}

	/** @param array<string,mixed>|null $state
	 *  @return array<string,mixed>
	 */
	private function publicJobState( ?array $state ): array {
		if ( null === $state ) {
			return array(
				'active'      => false,
				'batch_limit' => 1,
				'cooldown_ms' => 1000,
			);
		}

		return array(
			'active'           => true,
			'run_id'           => (string) $state['run_id'],
			'scanned'          => (int) $state['scanned'],
			'total'            => (int) $state['total'],
			'batch_limit'      => (int) $state['batch_limit'],
			'cooldown_ms'      => (int) $state['cooldown_ms'],
			'last_batch_ms'    => (int) $state['last_batch_ms'],
			'last_peak_memory' => (int) $state['last_peak_memory'],
			'started_at_utc'   => (string) $state['started_at_utc'],
			'updated_at_utc'   => (string) $state['updated_at_utc'],
		);
	}
}
