<?php

namespace PDEV\ImageOptimizer\Optimization;

use RuntimeException;

/** Connection-scoped lock: an encoder cannot outlive a lease or heartbeat. */
final class OperationLock {

	private static ?string $token = null;
	private static string $name = '';
	private static int $depth = 0;

	public static function acquire(): string|false {
		global $wpdb;
		if ( null !== self::$token ) {
			self::assertOwned();
			++self::$depth;
			return self::$token;
		}

		self::$name = 'pdevio:' . substr( hash( 'sha256', DB_NAME . '|' . $wpdb->base_prefix ), 0, 48 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A connection lock must bypass the object cache.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::$name ) ) ) {
			return false;
		}
		self::$token = wp_generate_uuid4();
		self::$depth = 1;
		return self::$token;
	}

	public static function assertOwned( ?string $token = null ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Detect a lost or reconnected database session.
		if ( null === self::$token || ( null !== $token && ! hash_equals( self::$token, $token ) ) || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::$name ) ) ) {
			throw new RuntimeException( __( 'The image operation lost its database lock. Please retry.', 'pdev-image-optimizer' ) );
		}
	}

	public static function release( string $token ): void {
		global $wpdb;
		if ( null === self::$token || ! hash_equals( self::$token, $token ) ) {
			return;
		}
		if ( --self::$depth > 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- RELEASE_LOCK only releases this connection's lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::$name ) );
		self::$token = null;
	}

	public static function run( callable $operation ) {
		$token = self::acquire();
		if ( false === $token ) {
			throw new RuntimeException( __( 'Another image operation is running, or the database lock is unavailable. Please retry.', 'pdev-image-optimizer' ) );
		}
		try {
			return $operation();
		} finally {
			self::release( $token );
		}
	}
}
