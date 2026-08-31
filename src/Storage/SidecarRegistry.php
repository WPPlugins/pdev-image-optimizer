<?php

namespace PDEV\ImageOptimizer\Storage;

use PDEV\ImageOptimizer\Conversion\SidecarPath;

/*
 * This class is the persistence layer for the plugin's custom generated-file
 * ownership table. Every method queries that table directly by its trusted,
 * prefix-derived name, and the table is the sole authority on which optimized
 * files PDEV created, so an object-cache layer would risk acting on stale
 * ownership data during conversion and cleanup.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

final class SidecarRegistry {

	private const TABLE_SUFFIX = 'pdev_image_optimizer_sidecars';

	public static function install(): void {
		global $wpdb;

		if ( ! isset( $wpdb ) ) {
			return;
		}

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			output_hash char(64) NOT NULL,
			output_path text NOT NULL,
			source_hash char(64) NOT NULL,
			source_path text NOT NULL,
			format varchar(4) NOT NULL,
			scope varchar(16) NOT NULL,
			attachment_id bigint(20) unsigned NULL,
			created_at_utc datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY output_hash (output_hash),
			KEY source_hash (source_hash),
			KEY attachment_id (attachment_id)
		) {$charset};";

		dbDelta( $sql );
	}

	public function record( string $source, string $output, string $scope, ?int $attachment_id = null ): void {
		global $wpdb;

		$parsed = ( new SidecarPath() )->parse( $output );
		$source = self::normalize( $source );
		$output = self::normalize( $output );
		if (
			null === $parsed
			|| $source !== $parsed['source']
			|| ! in_array( $scope, array( 'attachment', 'theme' ), true )
			|| ( 'attachment' === $scope && ( null === $attachment_id || $attachment_id <= 0 ) )
		) {
			throw new \InvalidArgumentException( 'Invalid PDEV generated-sidecar registry record.' );
		}

		$row     = array(
			'output_hash'    => hash( 'sha256', $output ),
			'output_path'    => $output,
			'source_hash'    => hash( 'sha256', $source ),
			'source_path'    => $source,
			'format'         => $parsed['format'],
			'scope'          => $scope,
			'attachment_id'  => 'attachment' === $scope ? $attachment_id : null,
			'created_at_utc' => gmdate( 'Y-m-d H:i:s' ),
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' );

		if ( false === $wpdb->replace( self::table(), $row, $formats ) ) {
			// The ownership table can be missing after a database migration or a
			// restore that did not carry custom tables. Recreate it once and retry
			// before giving up.
			self::install();

			if ( false === $wpdb->replace( self::table(), $row, $formats ) ) {
				throw new \RuntimeException( esc_html__( 'PDEV could not register the generated optimized file.', 'pdev-image-optimizer' ) );
			}
		}
	}

	public function isOwnedOutput( string $source, string $output, string $format ): bool {
		global $wpdb;

		$source = self::normalize( $source );
		$output = self::normalize( $output );
		$format = sanitize_key( $format );
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			return false;
		}

		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT output_hash FROM ' . self::table() . ' WHERE output_hash = %s AND source_hash = %s AND format = %s LIMIT 1',
				hash( 'sha256', $output ),
				hash( 'sha256', $source ),
				$format
			)
		);

		return is_string( $found ) && '' !== $found;
	}

	/** @return array<int,array<string,mixed>> */
	public function recordsForSource( string $source ): array {
		global $wpdb;

		$source = self::normalize( $source );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE source_hash = %s ORDER BY id ASC',
				hash( 'sha256', $source )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	public function forgetOutput( string $output ): void {
		global $wpdb;

		$wpdb->delete( self::table(), array( 'output_hash' => hash( 'sha256', self::normalize( $output ) ) ), array( '%s' ) );
	}

	/** @return array<string,mixed>|null */
	public function recordForOutput( string $output ): ?array {
		return $this->recordForHash( hash( 'sha256', self::normalize( $output ) ) );
	}

	/** @return array<string,mixed>|null */
	public function recordForHash( string $output_hash ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE output_hash = %s LIMIT 1',
				$output_hash
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/** @return array<int,array<string,mixed>> */
	public function recordsAfter( int $id, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE id > %d ORDER BY id ASC LIMIT %d',
				max( 0, $id ),
				max( 1, min( 200, $limit ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	public function forgetHash( string $output_hash ): void {
		global $wpdb;

		$wpdb->delete( self::table(), array( 'output_hash' => $output_hash ), array( '%s' ) );
	}

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	private static function normalize( string $path ): string {
		return str_replace( '\\', '/', $path );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
