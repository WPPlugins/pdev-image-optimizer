<?php

namespace PDEV\ImageOptimizer\Rest;

use PDEV\ImageOptimizer\Cleanup\CleanupService;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class CleanupRoute {

	private CleanupService $cleanup;

	public function __construct( ?CleanupService $cleanup = null ) {
		$this->cleanup = $cleanup ?? new CleanupService();
	}

	public function register(): void {
		$namespace = 'pdev-image-optimizer/v1';
		register_rest_route(
			$namespace,
			'/cleanup',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			$namespace,
			'/cleanup/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'scan' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'run_id' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'mode'   => array(
						'type'              => 'string',
						'required'          => false,
						'enum'              => array( 'obsolete', 'all' ),
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
		register_rest_route(
			$namespace,
			'/cleanup/delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'delete' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'run_id'  => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'confirm' => array(
						'type'              => 'boolean',
						'required'          => true,
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => static fn( $value ): bool => true === rest_sanitize_boolean( $value ),
					),
				),
			)
		);
	}

	public function canManage(): bool {
		return current_user_can( 'manage_options' );
	}

	/** On multisite the active theme directory is shared by every site using it. */
	private function limitToSiteRoots(): void {
		if ( is_multisite() && ! current_user_can( 'manage_network_options' ) ) {
			$theme = wp_normalize_path( get_stylesheet_directory() );
			add_filter( 'pdev_image_optimizer_generated_roots', static fn( $roots ) => array_diff( (array) $roots, array( $theme ) ), 99 );
		}
	}

	public function status(): WP_REST_Response {
		return new WP_REST_Response( $this->cleanup->current() );
	}

	public function scan( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$run_id = sanitize_text_field( (string) $request->get_param( 'run_id' ) );
		$this->limitToSiteRoots();
		try {
			if ( '' === $run_id ) {
				$mode   = 'all' === sanitize_key( (string) $request->get_param( 'mode' ) ) ? 'all' : 'obsolete';
				$result = $this->cleanup->startScan( $mode );
			} else {
				$result = $this->cleanup->scanBatch( $run_id );
			}

			return new WP_REST_Response( $result );
		} catch ( RuntimeException $exception ) {
			return new WP_Error( 'pdev_cleanup_conflict', $exception->getMessage(), array( 'status' => 409 ) );
		}
	}

	public function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( true !== rest_sanitize_boolean( $request->get_param( 'confirm' ) ) ) {
			return new WP_Error( 'pdev_cleanup_confirmation_required', __( 'Cleanup deletion requires explicit confirmation.', 'pdev-image-optimizer' ), array( 'status' => 400 ) );
		}

		$this->limitToSiteRoots();
		try {
			return new WP_REST_Response( $this->cleanup->deleteBatch( sanitize_text_field( (string) $request->get_param( 'run_id' ) ) ) );
		} catch ( RuntimeException $exception ) {
			return new WP_Error( 'pdev_cleanup_conflict', $exception->getMessage(), array( 'status' => 409 ) );
		}
	}
}
