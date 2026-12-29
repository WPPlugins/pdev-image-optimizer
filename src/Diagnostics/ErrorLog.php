<?php

namespace PDEV\ImageOptimizer\Diagnostics;

use PDEV\ImageOptimizer\Settings;
use Throwable;

final class ErrorLog {

	private const MAX_ENTRIES       = 50;
	private const RETENTION_SECONDS = 86400;
	private const FATAL_TYPES       = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
	private static bool $registered = false;
	private static bool $capturing  = false;

	public static function registerFatalHandler(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;
		add_filter( 'wp_php_error_message', array( self::class, 'captureWordPressFatal' ), 10, 2 );
		register_shutdown_function( array( self::class, 'captureFatalError' ) );
	}

	/**
	 * Records fatal errors before the WordPress Recovery Mode template handles
	 * them and returns the original public error message unchanged.
	 *
	 * @param string              $message Public WordPress error message.
	 * @param array<string,mixed> $error   Fatal error details.
	 */
	public static function captureWordPressFatal( string $message, array $error ): string {
		if (
			! self::$capturing
			&& in_array( (int) ( $error['type'] ?? 0 ), self::FATAL_TYPES, true )
			&& self::isPluginFile( (string) ( $error['file'] ?? '' ) )
		) {
			self::$capturing = true;
			self::record(
				'fatal',
				'php_fatal_error',
				(string) ( $error['message'] ?? 'Unknown fatal error.' ),
				(string) ( $error['file'] ?? '' ),
				absint( $error['line'] ?? 0 )
			);
		}

		return $message;
	}

	public static function captureFatalError(): void {
		$error = error_get_last();
		if (
			self::$capturing
			|| ! is_array( $error )
			|| ! in_array( (int) ( $error['type'] ?? 0 ), self::FATAL_TYPES, true )
			|| ! self::isPluginFile( (string) ( $error['file'] ?? '' ) )
		) {
			return;
		}

		self::$capturing = true;
		self::record(
			'fatal',
			'php_fatal_error',
			(string) ( $error['message'] ?? 'Unknown fatal error.' ),
			(string) ( $error['file'] ?? '' ),
			absint( $error['line'] ?? 0 )
		);
	}

	public static function recordThrowable( Throwable $exception, string $code ): void {
		self::record(
			'error',
			$code,
			$exception->getMessage(),
			$exception->getFile(),
			$exception->getLine()
		);
	}

	public static function record( string $severity, string $code, string $message, string $file = '', int $line = 0 ): void {
		$severity  = in_array( $severity, array( 'warning', 'error', 'fatal' ), true ) ? $severity : 'error';
		$entry     = array(
			'timestamp_utc' => gmdate( 'c' ),
			'severity'      => $severity,
			'code'          => sanitize_key( $code ),
			'message'       => self::sanitizeMessage( $message ),
			'component'     => self::component( $file ),
			'line'          => max( 0, $line ),
		);
		$entries   = self::entries();
		$entries[] = $entry;

		update_option( Settings::ERROR_LOG_OPTION, array_slice( $entries, -self::MAX_ENTRIES ), false );
	}

	/** @return array<int,array{timestamp_utc:string,severity:string,code:string,message:string,component:string,line:int}> */
	public static function entries(): array {
		$stored = get_option( Settings::ERROR_LOG_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$entries = array();
		$cutoff  = time() - self::RETENTION_SECONDS;
		foreach ( array_slice( $stored, -self::MAX_ENTRIES ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$timestamp = sanitize_text_field( (string) ( $entry['timestamp_utc'] ?? '' ) );
			$occurred  = strtotime( $timestamp );
			if ( false === $occurred || $occurred < $cutoff ) {
				continue;
			}

			$severity  = sanitize_key( (string) ( $entry['severity'] ?? 'error' ) );
			$entries[] = array(
				'timestamp_utc' => gmdate( 'c', $occurred ),
				'severity'      => in_array( $severity, array( 'warning', 'error', 'fatal' ), true ) ? $severity : 'error',
				'code'          => sanitize_key( (string) ( $entry['code'] ?? 'plugin_error' ) ),
				'message'       => self::sanitizeMessage( (string) ( $entry['message'] ?? '' ) ),
				'component'     => self::sanitizeComponent( (string) ( $entry['component'] ?? '' ) ),
				'line'          => absint( $entry['line'] ?? 0 ),
			);
		}

		return $entries;
	}

	public static function retainedLimit(): int {
		return self::MAX_ENTRIES;
	}

	public static function retentionHours(): int {
		return (int) ( self::RETENTION_SECONDS / HOUR_IN_SECONDS );
	}

	private static function isPluginFile( string $file ): bool {
		$file = wp_normalize_path( $file );
		$root = trailingslashit( wp_normalize_path( PDEV_IMAGE_OPTIMIZER_PATH ) );

		return '' !== $file && str_starts_with( $file, $root );
	}

	private static function component( string $file ): string {
		if ( ! self::isPluginFile( $file ) ) {
			return 'external-component';
		}

		$root = trailingslashit( wp_normalize_path( PDEV_IMAGE_OPTIMIZER_PATH ) );

		return self::sanitizeComponent( substr( wp_normalize_path( $file ), strlen( $root ) ) );
	}

	private static function sanitizeComponent( string $component ): string {
		$component = wp_normalize_path( sanitize_text_field( $component ) );
		if ( preg_match( '~^(?:[A-Z]:/|/)~i', $component ) ) {
			return 'plugin';
		}

		$component = ltrim( $component, '/' );

		return '' !== $component && ! str_contains( $component, '../' ) ? $component : 'plugin';
	}

	private static function sanitizeMessage( string $message ): string {
		$message = wp_strip_all_tags( $message );
		$message = (string) preg_replace( '~https?://[^\s<>"\']+~i', '[url]', $message );
		$message = (string) preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $message );
		$message = wp_normalize_path( $message );
		$roots   = array_filter(
			array(
				trailingslashit( wp_normalize_path( PDEV_IMAGE_OPTIMIZER_PATH ) ),
				defined( 'ABSPATH' ) ? trailingslashit( wp_normalize_path( ABSPATH ) ) : '',
				defined( 'WP_CONTENT_DIR' ) ? trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) : '',
			)
		);

		foreach ( $roots as $root ) {
			$message = str_ireplace( $root, '[path]/', $message );
		}

		$message = (string) preg_replace( '~\b[A-Z]:/[^\s<>"\']+~i', '[path]', $message );
		$message = (string) preg_replace( '/\b[^\s\/:]+\.(?:avif|gif|jpe?g|png|svg|webp)\b/i', '[image]', $message );
		$message = sanitize_text_field( $message );

		return mb_strlen( $message ) > 1000 ? mb_substr( $message, 0, 997 ) . '...' : $message;
	}
}
