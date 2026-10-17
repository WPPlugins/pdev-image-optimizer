<?php

namespace PDEV\ImageOptimizer\Rest;

use PDEV\ImageOptimizer\Settings;
use PDEV\ImageOptimizer\Thumbnails\ThumbnailReport;
use PDEV\ImageOptimizer\Thumbnails\ThumbnailService;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

final class ThumbnailRoute {

	private ThumbnailService $thumbnails;

	public function __construct( ThumbnailService $thumbnails ) {
		$this->thumbnails = $thumbnails;
	}

	public function register(): void {
		register_rest_route(
			'pdev-image-optimizer/v1',
			'/thumbnails',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'status' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'processBatch' ),
					'permission_callback' => array( $this, 'canManage' ),
					'args'                => array(
						'mode'   => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => static fn( string $value ): bool => in_array( $value, array( 'scan', 'missing', 'force' ), true ),
						),
						'cursor' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'limit'  => array(
							'type'              => 'integer',
							'default'           => 3,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
	}

	public function canManage(): bool {
		return current_user_can( 'manage_options' );
	}

	public function status(): WP_REST_Response {
		$total = (int) $this->query( 0, 1 )->found_posts;

		return new WP_REST_Response(
			array(
				'total'                 => $total,
				'registered_sizes'      => $this->thumbnails->registeredSizes(),
				'optimization_required' => (bool) get_option( Settings::REOPTIMIZE_OPTION, false ),
				'report'                => ThumbnailReport::get(),
			)
		);
	}

	public function processBatch( WP_REST_Request $request ): WP_REST_Response|\WP_Error {
		try {
			return \PDEV\ImageOptimizer\Optimization\OperationLock::run( fn(): WP_REST_Response => $this->runBatch( $request ) );
		} catch ( \RuntimeException $exception ) {
			return new \WP_Error( 'pdev_image_operation_busy', $exception->getMessage(), array( 'status' => 409 ) );
		}
	}

	private function runBatch( WP_REST_Request $request ): WP_REST_Response {
		$mode            = sanitize_key( (string) $request->get_param( 'mode' ) );
		$cursor          = absint( $request->get_param( 'cursor' ) );
		$requested_limit = $request->get_param( 'limit' );
		$limit           = 'scan' === $mode
			? max( 1, min( 5, absint( null !== $requested_limit ? $requested_limit : 5 ) ) )
			: 1;
		// Fetch one extra ID to know whether another batch follows; count only on the first batch.
		$query           = $this->query( $cursor, $limit + 1, 0 === $cursor );
		$ids             = array_slice( $query->posts, 0, $limit );
		$items           = array();
		$result          = array(
			'mode'                 => $mode,
			'cursor'               => array() === $ids ? $cursor : (int) end( $ids ),
			'done'                 => count( $query->posts ) <= $limit,
			'processed'            => 0,
			'attachments_missing'  => 0,
			'missing'              => 0,
			'attachments_obsolete' => 0,
			'obsolete'             => 0,
			'changed'              => 0,
			'created'              => 0,
			'removed'              => 0,
			'failed'               => 0,
			'items'                => array(),
		);

		if ( 0 === $cursor ) {
			$result['total'] = (int) $query->found_posts;
		}

		foreach ( $ids as $attachment_id ) {
			$item = $this->thumbnails->process( (int) $attachment_id, $mode );
			++$result['processed'];
			$result['missing']  += count( $item['missing'] );
			$result['obsolete'] += count( $item['obsolete'] );
			$result['created']  += $item['created'];
			$result['removed']  += $item['removed'];

			if ( array() !== $item['missing'] ) {
				++$result['attachments_missing'];
			}
			if ( array() !== $item['obsolete'] ) {
				++$result['attachments_obsolete'];
			}
			if ( $item['changed'] ) {
				++$result['changed'];
			}
			if ( ! $item['success'] ) {
				++$result['failed'];
			}

			$items[] = $item;
		}

		$result['items']                 = $items;
		$result['optimization_required'] = (bool) get_option( Settings::REOPTIMIZE_OPTION, false );

		if ( 'scan' === $mode ) {
			$result['request_offset'] = $cursor;
			ThumbnailReport::addBatch( $result );
			unset( $result['request_offset'] );
		} elseif ( 0 === $cursor ) {
			ThumbnailReport::invalidate();
		}

		return new WP_REST_Response( $result );
	}

	private function query( int $cursor, int $limit, bool $count_total = true ): WP_Query {
		global $wpdb;

		$mime_types = $this->thumbnails->supportedMimeTypes();
		if ( array() === $mime_types ) {
			$mime_types = array( 'application/x-pdev-no-thumbnail-format' );
		}

		$where_filter = static fn( string $where ): string => $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $cursor );

		add_filter( 'posts_where', $where_filter );
		try {
			return new WP_Query(
				array(
					'post_type'              => 'attachment',
					'post_status'            => 'inherit',
					'post_mime_type'         => $mime_types,
					'posts_per_page'         => $limit,
					'fields'                 => 'ids',
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => ! $count_total,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
		} finally {
			remove_filter( 'posts_where', $where_filter );
		}
	}
}
