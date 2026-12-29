<?php

namespace PDEV\ImageOptimizer\Failures;

use PDEV\ImageOptimizer\Conversion\AttachmentFiles;
use PDEV\ImageOptimizer\Settings;

final class FailureStore {

	/**
	 * @return array{
	 *     signature:string,
	 *     attachments:array<string,array{type:string,id:int,name:string,errors:string[]}>,
	 *     theme:array<string,array{type:string,name:string,errors:string[]}>
	 * }
	 */
	public function get(): array {
		$empty = $this->emptyState();
		$value = get_option( Settings::FAILURES_OPTION, $empty );

		if ( ! is_array( $value ) || ( $value['signature'] ?? '' ) !== Settings::optimizationSignature() ) {
			return $empty;
		}

		$attachments = isset( $value['attachments'] ) && is_array( $value['attachments'] )
			? $value['attachments']
			: array();
		$theme       = isset( $value['theme'] ) && is_array( $value['theme'] )
			? $value['theme']
			: array();

		return array(
			'signature'   => Settings::optimizationSignature(),
			'attachments' => $attachments,
			'theme'       => $theme,
		);
	}

	public function reset(): void {
		update_option( Settings::FAILURES_OPTION, $this->emptyState(), false );
	}

	/** @param array<int,array<string,mixed>> $items */
	public function update( array $items ): void {
		if ( array() === $items ) {
			return;
		}
		$state = $this->get();
		$changed = false;

		foreach ( $items as $item ) {
			$type      = 'theme' === ( $item['type'] ?? '' ) ? 'theme' : 'attachment';
			$name      = sanitize_text_field( (string) ( $item['name'] ?? '' ) );
			$optimized = ! empty( $item['optimized'] );
			$errors    = $this->sanitizeErrors( $item['errors'] ?? array() );

			if ( 'theme' === $type ) {
				$key = $this->sanitizeThemePath( $name );
				if ( '' === $key ) {
					continue;
				}

				if ( $optimized ) {
					if ( isset( $state['theme'][ $key ] ) ) {
						unset( $state['theme'][ $key ] );
						$changed = true;
					}
				} else {
					$failure = array(
						'type'   => 'theme',
						'name'   => $key,
						'errors' => $errors,
					);
					if ( ( $state['theme'][ $key ] ?? null ) !== $failure ) {
						$state['theme'][ $key ] = $failure;
						$changed = true;
					}
				}
				continue;
			}

			$id = absint( $item['id'] ?? 0 );
			if ( 0 === $id ) {
				continue;
			}

			$key = (string) $id;
			if ( $optimized ) {
				if ( isset( $state['attachments'][ $key ] ) ) {
					unset( $state['attachments'][ $key ] );
					$changed = true;
				}
			} else {
				$failure = array(
					'type'   => 'attachment',
					'id'     => $id,
					'name'   => $name,
					'errors' => $errors,
				);
				if ( ( $state['attachments'][ $key ] ?? null ) !== $failure ) {
					$state['attachments'][ $key ] = $failure;
					$changed = true;
				}
			}
		}

		if ( $changed ) {
			update_option( Settings::FAILURES_OPTION, $state, false );
		}
	}

	/** @return array{count:int,items:array<int,array<string,mixed>>} */
	public function summary(): array {
		$state = $this->get();
		$items = array_values( array_merge( $state['attachments'], $state['theme'] ) );

		return array(
			'count' => count( $items ),
			'items' => $items,
		);
	}

	/** Whether another run could still convert a failed image. Attachments without files on disk never can. */
	public function hasConvertible(): bool {
		$state = $this->get();
		if ( array() !== $state['theme'] ) {
			return true;
		}

		$files = new AttachmentFiles();
		foreach ( $state['attachments'] as $failure ) {
			if ( array() !== $files->get( (int) $failure['id'] ) ) {
				return true;
			}
		}

		return false;
	}

	/** @param array<int,array<string,mixed>> $requested
	 *  @return array<int,array<string,mixed>>
	 */
	public function allowed( array $requested ): array {
		$state   = $this->get();
		$allowed = array();

		foreach ( $requested as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			if ( 'theme' === ( $item['type'] ?? '' ) ) {
				$name = $this->sanitizeThemePath( (string) ( $item['name'] ?? '' ) );
				if ( '' !== $name && isset( $state['theme'][ $name ] ) ) {
					$allowed[] = $state['theme'][ $name ];
				}
				continue;
			}

			$id = absint( $item['id'] ?? 0 );
			if ( $id > 0 && isset( $state['attachments'][ (string) $id ] ) ) {
				$allowed[] = $state['attachments'][ (string) $id ];
			}
		}

		return $allowed;
	}

	/**
	 * @return array{
	 *     signature:string,
	 *     attachments:array<string,array{type:string,id:int,name:string,errors:string[]}>,
	 *     theme:array<string,array{type:string,name:string,errors:string[]}>
	 * }
	 */
	private function emptyState(): array {
		return array(
			'signature'   => Settings::optimizationSignature(),
			'attachments' => array(),
			'theme'       => array(),
		);
	}

	/** @param mixed $errors
	 *  @return string[]
	 */
	private function sanitizeErrors( $errors ): array {
		if ( ! is_array( $errors ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map(
					static fn( $error ): string => sanitize_text_field( (string) $error ),
					$errors
				)
			)
		);
	}

	private function sanitizeThemePath( string $path ): string {
		$path = ltrim( wp_normalize_path( sanitize_text_field( $path ) ), '/' );

		return '' === $path || str_contains( $path, '../' ) ? '' : $path;
	}
}
