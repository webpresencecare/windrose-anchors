<?php
/**
 * The HTML API's tag processor with what Windrose Anchors reads in content: the attachment a tag is marked with, and
 * the inserter's placeholder classes. Class lists and attributes only, never text, and every way of writing an
 * attribute (quotes, spaces, a `>` inside a value) is understood.
 *
 * @package Windrose\Anchors
 */

declare( strict_types=1 );

namespace Windrose\Anchors;

use WP_HTML_Tag_Processor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tag processor for media markers.
 */
final class Tags extends WP_HTML_Tag_Processor {

	/** Markers WordPress writes on inserted media: the class `wp-image-<ID>`, the id `wp-attachment-<ID>`. */
	private const MARKERS = array( 'wp-image-', 'wp-attachment-' );

	/** Class of a picture whose ID is a placeholder: `wp-image--<hub ID>`. */
	private const PLACEHOLDER = 'wp-image--';

	/**
	 * Attachment IDs the current tag is marked with, in its classes or its `id`.
	 *
	 * @return list<int>
	 */
	public function marked_ids(): array {
		$names = iterator_to_array( $this->class_list(), false );
		$id    = $this->get_attribute( 'id' );
		if ( is_string( $id ) ) {
			$names[] = $id;
		}
		$ids = array();
		foreach ( $names as $name ) {
			foreach ( self::MARKERS as $marker ) {
				$marked = self::number_after( $name, $marker );
				if ( $marked > 0 ) {
					$ids[] = $marked;
				}
			}
		}
		return $ids;
	}

	/**
	 * Replaces the current tag's placeholder classes: `wp-image--<hub ID>` becomes `wp-image-<ID>` with the ID the
	 * callback gives for that hub ID, or goes when it gives 0 (core's tag processor removes a class attribute left
	 * empty).
	 *
	 * @param callable(int): int $local Hub attachment ID => attachment ID on this site, or 0.
	 * @return void
	 */
	public function replace_placeholders( callable $local ): void {
		foreach ( iterator_to_array( $this->class_list(), false ) as $class ) {
			$hub_id = self::number_after( $class, self::PLACEHOLDER );
			if ( $hub_id <= 0 ) {
				continue;
			}
			$this->remove_class( $class );
			$id = $local( $hub_id );
			if ( $id > 0 ) {
				$this->add_class( self::MARKERS[0] . $id );
			}
		}
	}

	/**
	 * The number a name consists of after a prefix, or 0.
	 *
	 * @param string $name   Class name or id.
	 * @param string $prefix Prefix.
	 * @return int
	 */
	private static function number_after( string $name, string $prefix ): int {
		if ( ! str_starts_with( $name, $prefix ) ) {
			return 0;
		}
		$number = substr( $name, strlen( $prefix ) );
		return ctype_digit( $number ) ? (int) $number : 0;
	}
}
