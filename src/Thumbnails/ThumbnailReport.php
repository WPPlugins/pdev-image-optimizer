<?php

namespace PDEV\ImageOptimizer\Thumbnails;

use PDEV\ImageOptimizer\Settings;

final class ThumbnailReport {

	private const MAX_ITEMS = 100;

	/** @return array<string,mixed>|null */
	public static function get(): ?array {
		$report = get_option( Settings::THUMBNAIL_REPORT_OPTION, array() );

		if ( ! is_array( $report ) || empty( $report['complete'] ) ) {
			return null;
		}

		return $report;
	}

	public static function invalidate(): void {
		delete_option( Settings::THUMBNAIL_REPORT_OPTION );
	}

	/**
	 * Invalidates a completed report when WordPress updates attachment metadata.
	 *
	 * @param array<string,mixed>|mixed $metadata Attachment metadata, unchecked by core.
	 * @return array<string,mixed>|mixed
	 */
	public static function invalidateForMetadata( mixed $metadata ): mixed {
		self::invalidate();

		return $metadata;
	}

	/** @param array<string,mixed> $batch */
	public static function addBatch( array $batch ): void {
		$offset = isset( $batch['request_offset'] ) ? absint( $batch['request_offset'] ) : 0;
		$report = 0 === $offset ? self::emptyReport( absint( $batch['total'] ?? 0 ) ) : get_option( Settings::THUMBNAIL_REPORT_OPTION, array() );

		if ( ! is_array( $report ) || ! isset( $report['processed'] ) ) {
			$report = self::emptyReport( absint( $batch['total'] ?? 0 ) );
		}

		foreach (
			array(
				'processed',
				'attachments_missing',
				'missing',
				'attachments_obsolete',
				'obsolete',
				'failed',
			) as $key
		) {
			$report[ $key ] = absint( $report[ $key ] ?? 0 ) + absint( $batch[ $key ] ?? 0 );
		}

		$report['total'] = absint( $batch['total'] ?? $report['total'] );
		$items           = isset( $batch['items'] ) && is_array( $batch['items'] ) ? $batch['items'] : array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! self::hasIssue( $item ) || count( $report['items'] ) >= self::MAX_ITEMS ) {
				continue;
			}

			$report['items'][] = $item;
		}

		$report['complete'] = ! empty( $batch['done'] );
		if ( $report['complete'] ) {
			$report['generated_at'] = current_time( 'mysql' );
		}

		update_option( Settings::THUMBNAIL_REPORT_OPTION, $report, false );
	}

	/** @return array<string,mixed> */
	private static function emptyReport( int $total ): array {
		return array(
			'complete'             => false,
			'generated_at'         => '',
			'total'                => $total,
			'processed'            => 0,
			'attachments_missing'  => 0,
			'missing'              => 0,
			'attachments_obsolete' => 0,
			'obsolete'             => 0,
			'failed'               => 0,
			'items'                => array(),
		);
	}

	/** @param array<string,mixed> $item */
	private static function hasIssue( array $item ): bool {
		return ! empty( $item['missing'] ) || ! empty( $item['obsolete'] ) || ! empty( $item['errors'] );
	}
}
