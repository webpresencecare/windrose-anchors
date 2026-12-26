<?php
/**
 * Save-time safety net for the block inserter's "Network" source.
 *
 * Network items in the inserter carry a placeholder ID: minus the hub ID. The editor script (src/inserter) swaps it
 * for the site's own network item right after insertion. If a placeholder still reaches the database (the swap
 * failed, the editor was closed too early, content pasted from elsewhere), this filter fixes it when it saves:
 *
 * - on a site allowed to use network media, for a user who may upload files there, and when the hub item is still
 *   shared and visible to other sites: the site's network item (created once, then reused) takes its place;
 * - otherwise the placeholder ID is removed (the block keeps its URL and shows the image, without an attachment).
 *
 * Only the `id` attribute of image, video, audio and file blocks and the `wp-image--<n>` class of a tag are touched,
 * found with core's block processor and HTML API: the same words typed in a text, or in another block's attributes,
 * are left alone. Each changed block delimiter and tag is rewritten on its own; everything else, and content with
 * nothing to change, stays byte for byte as it was.
 *
 * @package Windrose\Anchors
 */

declare( strict_types=1 );

namespace Windrose\Anchors;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Placeholder IDs in saved content.
 */
final class Content {

	/** Blocks whose `id` attribute can hold a placeholder. */
	private const BLOCKS = array( 'core/image', 'core/video', 'core/audio', 'core/file' );

	/**
	 * Hooks the filter.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'filter_post_data' ), 10, 2 );
	}

	/**
	 * Filter: fixes placeholder IDs in the content being saved (slashed, as core passes it).
	 *
	 * @param array<string, mixed> $data    Post data about to be saved.
	 * @param array<string, mixed> $postarr Post data as given to wp_insert_post().
	 * @return array<string, mixed>
	 */
	public static function filter_post_data( $data, $postarr ) {
		if ( ! is_array( $data ) || ! is_string( $data['post_content'] ?? null ) || 'attachment' === ( $data['post_type'] ?? '' ) ) {
			return $data;
		}
		$content = wp_unslash( $data['post_content'] );
		// The post the network items are attached to: the post itself, or the revision's post.
		$parent_id = 'revision' === ( $data['post_type'] ?? '' ) ? (int) ( $data['post_parent'] ?? 0 ) : (int) ( is_array( $postarr ) ? ( $postarr['ID'] ?? 0 ) : 0 );
		$fixed     = self::fix( $content, $parent_id );
		if ( $fixed !== $content ) {
			$data['post_content'] = wp_slash( $fixed );
		}
		return $data;
	}

	/**
	 * Replaces or removes the placeholder IDs of content: goes through it block delimiter by block delimiter and tag
	 * by tag.
	 *
	 * @param string $content   Block content.
	 * @param int    $parent_id Post the network items are attached to (0 for none).
	 * @return string The content, the same string when nothing changed.
	 */
	public static function fix( string $content, int $parent_id = 0 ): string {
		// Nothing below can match without one of these (the block editor writes attributes without spaces).
		if ( ! str_contains( $content, 'wp-image--' ) && ! str_contains( $content, '"id":-' ) ) {
			return $content;
		}
		$map   = array();
		$local = static function ( int $hub_id ) use ( &$map, $parent_id ): int {
			$map[ $hub_id ] ??= self::local_id( $hub_id, $parent_id );
			return $map[ $hub_id ];
		};

		$blocks = new \WP_Block_Processor( $content );
		$fixed  = '';
		$at     = 0;
		while ( $blocks->next_token() ) {
			$span = $blocks->get_span();
			if ( null === $span ) {
				break;
			}
			$token  = substr( $content, $span->start, $span->length );
			$fixed .= substr( $content, $at, $span->start - $at );
			$fixed .= $blocks->is_html() ? self::fix_html( $token, $local ) : self::fix_delimiter( $blocks, $token, $local );
			$at     = $span->start + $span->length;
		}
		// What the block processor did not visit (content ending inside a comment) is HTML too.
		$fixed .= self::fix_html( substr( $content, $at ), $local );
		return $fixed === $content ? $content : $fixed;
	}

	/**
	 * The placeholder classes of the tags of some HTML, replaced.
	 *
	 * @param string             $html  HTML between two block delimiters.
	 * @param callable(int): int $local Hub attachment ID => attachment ID on this site, or 0.
	 * @return string
	 */
	private static function fix_html( string $html, callable $local ): string {
		if ( ! str_contains( $html, 'wp-image--' ) ) {
			return $html;
		}
		$tags = new Tags( $html );
		while ( $tags->next_tag() ) {
			$tags->replace_placeholders( $local );
		}
		return $tags->get_updated_html();
	}

	/**
	 * The placeholder `id` of a media block's delimiter, replaced. Only the attributes are written again, as core
	 * writes them (serialize_block_attributes()), and only when they read back as the same attributes with the new
	 * `id`: in any other case the delimiter is returned as it was, placeholder included (a block that keeps a wrong ID
	 * shows its picture; a block that lost its other attributes is broken).
	 *
	 * @param \WP_Block_Processor $blocks    Block processor, on the delimiter.
	 * @param string              $delimiter The delimiter's text.
	 * @param callable(int): int  $local     Hub attachment ID => attachment ID on this site, or 0.
	 * @return string
	 */
	private static function fix_delimiter( \WP_Block_Processor $blocks, string $delimiter, callable $local ): string {
		if ( \WP_Block_Processor::CLOSER === $blocks->get_delimiter_type() || ! array_any( self::BLOCKS, static fn( string $block ): bool => $blocks->is_block_type( $block ) ) ) {
			return $delimiter;
		}
		$wanted = $blocks->allocate_and_return_parsed_attributes();
		if ( ! is_int( $wanted['id'] ?? null ) || $wanted['id'] >= 0 ) {
			return $delimiter;
		}
		// The attributes are the delimiter's JSON object. Read once more the way core read them (a broken byte is
		// replaced, not refused), but with objects kept as objects: an empty one must be written back as `{}`.
		$from  = strpos( $delimiter, '{' );
		$to    = strrpos( $delimiter, '}' );
		$json  = false === $from || false === $to ? '' : substr( $delimiter, $from, $to - $from + 1 );
		$attrs = json_decode( $json, false, 512, JSON_INVALID_UTF8_SUBSTITUTE );
		if ( ! $attrs instanceof \stdClass || json_decode( $json, true, 512, JSON_INVALID_UTF8_SUBSTITUTE ) !== $wanted ) {
			return $delimiter;
		}
		$attrs = get_object_vars( $attrs );
		$id    = $local( -$wanted['id'] );
		if ( $id > 0 ) {
			$attrs['id']  = $id;
			$wanted['id'] = $id;
		} else {
			unset( $attrs['id'], $wanted['id'] );
		}
		$json = '';
		if ( array() !== $attrs ) {
			$json = serialize_block_attributes( $attrs );
			// Names that are all numbers would be written as a list, and nothing may be lost on the way.
			if ( array_is_list( $attrs ) || json_decode( $json, true, 512, JSON_INVALID_UTF8_SUBSTITUTE ) !== $wanted ) {
				return $delimiter;
			}
			$json .= ' ';
		}
		return substr( $delimiter, 0, (int) $from ) . $json . ltrim( substr( $delimiter, (int) $to + 1 ) );
	}

	/**
	 * This site's attachment for a hub item, or 0 when the placeholder must be removed.
	 *
	 * @param int $hub_id    Hub attachment ID.
	 * @param int $parent_id Post to attach a new network item to.
	 * @return int
	 */
	private static function local_id( int $hub_id, int $parent_id ): int {
		if ( Settings::is_hub() ) {
			// On a media hub, the item is the hub's own.
			return 'attachment' === get_post_type( $hub_id ) ? $hub_id : 0;
		}
		if ( ! Settings::site_allowed() || ! current_user_can( 'upload_files' ) ) {
			return 0;
		}
		if ( $parent_id > 0 && ( ! get_post( $parent_id ) || ! current_user_can( 'edit_post', $parent_id ) ) ) {
			$parent_id = 0;
		}
		$result = Proxy::create( $hub_id, $parent_id );
		return is_array( $result ) ? $result['id'] : 0;
	}
}
