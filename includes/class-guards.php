<?php
/**
 * Guards that keep the hubs' files safe.
 *
 * 1. **Deleting a proxy never deletes a hub file.** Two protections: the proxy's virtual path (see Proxy), and a guard
 *    on the deletion itself. The same guard covers attachments linked to another site's attachment (`_msls_linked`).
 *    - What it refuses: only the files of the hub item concerned (its file, original, sizes, other formats and backup
 *      sizes, read from the hub's own metadata), and whatever the deletion aims at outside the site's own uploads
 *      folder. Every other file deletion goes through: the item's own local files, other attachments deleted in the
 *      same request.
 *    - Where it starts: `delete_attachment`, the only place core announces an attachment deletion
 *      (`wp_delete_attachment()`; `wp_delete_post()` hands attachments over to it before any hook of its own).
 *    - Where it ends: core deletes the files after `deleted_post` and fires nothing afterwards but the
 *      `clean_post_cache` of the deleted post. `clean_post_cache` also fires earlier in the same deletion (comment
 *      counts) and anywhere else a post changes, so it ends the guard only once `deleted_post` ran for that attachment.
 *    - When that end never comes (the database refuses the deletion, so `deleted_post` never fires; cache invalidation
 *      is suspended, so `clean_post_cache` never fires), the guard stays until `shutdown`. It holds nothing else back
 *      meanwhile, because it refuses only the files of the item it protects; and it ends as soon as that item itself
 *      is deleted on its own site, whose files are then that deletion's to delete. Nothing cleverer is needed to tell
 *      a deletion that has returned from one still running (a deletion inside another has its own guard and end).
 * 2. **A hub item that other sites use cannot be deleted, trashed or edited in the image editor** (on any hub, and on a
 *    former hub while its items are used): the capability is
 *    refused (no Delete links), `pre_delete_attachment` and `pre_trash_post` refuse, the REST API answers with the
 *    list of sites.
 * 3. **Proxies are not edited in the image editor** (the editor would write files next to the virtual path).
 * 4. **Site deletion** removes the site from every hub item's usage and from the allowed sites.
 *
 * @package Windrose\Anchors
 */

declare( strict_types=1 );

namespace Windrose\Anchors;

use WP_Error;
use WP_Post;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guards.
 */
final class Guards {

	/** Metadata keys naming a file next to the attached file, as wp_delete_attachment_files() deletes them. */
	private const COMPANIONS = array( 'thumb', 'original_image', 'source_image', 'animated_video', 'animated_video_poster' );

	/**
	 * Deletions under the guard, by "<site ID>:<attachment ID>".
	 *
	 * - `blog`: the site of the attachment being deleted;
	 * - `hub`, `site`: the hub item it shows and its hub (0 for MSLS links), for the usage record;
	 * - `sources`: the items whose files it protects, as "<site ID>:<attachment ID>";
	 * - `files`: the paths the guard refuses to delete (as keys);
	 * - `deleted`: whether `deleted_post` ran.
	 *
	 * @var array<string, array{blog: int, hub: int, site: int, sources: list<string>, files: array<string, true>, deleted: bool}>
	 */
	private static array $guarded = array();

	/**
	 * Hooks the guards.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'delete_attachment', array( __CLASS__, 'start_guard' ), 1 );
		add_action( 'deleted_post', array( __CLASS__, 'row_deleted' ), 1 );
		add_filter( 'wp_delete_file', array( __CLASS__, 'block_file_deletion' ), PHP_INT_MAX );
		add_action( 'clean_post_cache', array( __CLASS__, 'end_guard' ), 1 );
		add_action( 'shutdown', array( __CLASS__, 'end_all_guards' ) );
		add_filter( 'pre_delete_attachment', array( __CLASS__, 'refuse_hub_delete' ), 10, 2 );
		add_filter( 'pre_trash_post', array( __CLASS__, 'refuse_hub_trash' ), 10, 2 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 4 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'refuse_rest_delete' ), 10, 3 );
		add_action( 'wp_ajax_image-editor', array( __CLASS__, 'refuse_image_editor' ), 0 );
		add_action( 'wp_validate_site_deletion', array( __CLASS__, 'refuse_hub_site_deletion' ), 10, 2 );
		add_action( 'wp_delete_site', array( __CLASS__, 'site_deleted' ) );
	}

	/**
	 * Starts the guard when a proxy (or an MSLS-linked attachment) is deleted.
	 *
	 * @param int|string $post_id Attachment ID.
	 * @return void
	 */
	public static function start_guard( $post_id ): void {
		$post_id = (int) $post_id;
		// An item deleted on its own site owns its files: a guard that protects them (left on by a deletion that never
		// ended) no longer does.
		$item = get_current_blog_id() . ':' . $post_id;
		foreach ( self::$guarded as $key => $entry ) {
			if ( in_array( $item, $entry['sources'], true ) ) {
				self::finish( $key );
			}
		}

		$hub_id   = Proxy::hub_of( $post_id );
		$hub_site = $hub_id > 0 ? Proxy::hub_site_of( $post_id ) : 0;
		$sources  = array();
		if ( $hub_id > 0 ) {
			$sources[ $hub_site . ':' . $hub_id ] = array( $hub_site, $hub_id );
		}
		$link = get_post_meta( $post_id, Proxy::MSLS_META, true );
		if ( is_array( $link ) && (int) ( $link['blog'] ?? 0 ) > 0 && get_current_blog_id() !== (int) $link['blog'] ) {
			$sources[ (int) $link['blog'] . ':' . (int) ( $link['post'] ?? 0 ) ] = array( (int) $link['blog'], (int) ( $link['post'] ?? 0 ) );
		}
		if ( array() === $sources ) {
			return;
		}

		// What core is about to aim at: the same reads as wp_delete_attachment(), other plugins' filters included.
		$file  = get_attached_file( $post_id );
		$meta  = wp_get_attachment_metadata( $post_id );
		$own   = self::normalized( (string) wp_get_upload_dir()['basedir'] );
		$aimed = is_string( $file ) && '' !== $file
			? self::paths( $file, is_array( $meta ) ? $meta : array(), get_post_meta( $post_id, '_wp_attachment_backup_sizes', true ), $own )
			: array();
		$files = array();
		foreach ( $sources as [ $site, $source_id ] ) {
			if ( ! get_site( $site ) instanceof \WP_Site ) {
				continue;
			}
			$files += self::files_of( $site, $source_id );
			// Whatever lies in that site's uploads folder and not in this site's is not this attachment's to delete,
			// also when the link is out of date (the item it names is gone, or has other files now).
			$theirs = self::normalized( Hub::basedir( $site ) );
			foreach ( $aimed as $path ) {
				if ( ! self::inside( $path, $own ) || ( self::inside( $theirs, $own ) && self::inside( $path, $theirs ) ) ) {
					$files[ $path ] = true;
				}
			}
		}
		self::$guarded[ get_current_blog_id() . ':' . $post_id ] = array(
			'blog'    => get_current_blog_id(),
			'hub'     => $hub_id,
			'site'    => $hub_site,
			'sources' => array_keys( $sources ),
			'files'   => $files,
			'deleted' => false,
		);
	}

	/**
	 * Notes that the database row is gone (core deletes the files next, then cleans the cache).
	 *
	 * @param int|string $post_id Post ID.
	 * @return void
	 */
	public static function row_deleted( $post_id ): void {
		$key = get_current_blog_id() . ':' . (int) $post_id;
		if ( isset( self::$guarded[ $key ] ) ) {
			self::$guarded[ $key ]['deleted'] = true;
		}
	}

	/**
	 * Filter: a file a guarded deletion protects is not deleted. Any other file is.
	 *
	 * @param mixed $file Path core is about to delete.
	 * @return mixed Empty to skip the deletion.
	 */
	public static function block_file_deletion( $file ) {
		if ( array() === self::$guarded || ! is_string( $file ) || '' === $file ) {
			return $file;
		}
		$path = self::normalized( $file );
		foreach ( self::$guarded as $entry ) {
			if ( isset( $entry['files'][ $path ] ) ) {
				return '';
			}
		}
		return $file;
	}

	/**
	 * Ends the guard once core is done with the files, and updates the hub item's usage.
	 *
	 * @param int|string $post_id Post ID.
	 * @return void
	 */
	public static function end_guard( $post_id ): void {
		$key = get_current_blog_id() . ':' . (int) $post_id;
		if ( isset( self::$guarded[ $key ] ) && self::$guarded[ $key ]['deleted'] ) {
			self::finish( $key );
		}
	}

	/**
	 * Ends every guard: at `shutdown` no deletion goes on.
	 *
	 * @return void
	 */
	public static function end_all_guards(): void {
		foreach ( array_keys( self::$guarded ) as $key ) {
			self::finish( $key );
		}
	}

	/**
	 * Whether a guard is on (for tests).
	 *
	 * @return bool
	 */
	public static function guarding(): bool {
		return array() !== self::$guarded;
	}

	/**
	 * Ends one guard; when the attachment was deleted, its site leaves the hub item's usage record (unless it holds
	 * another network item of it).
	 *
	 * @param string $key Key in the guarded deletions.
	 * @return void
	 */
	private static function finish( string $key ): void {
		$entry = self::$guarded[ $key ];
		unset( self::$guarded[ $key ] );
		if ( ! $entry['deleted'] || $entry['hub'] <= 0 || ! get_site( $entry['site'] ) instanceof \WP_Site || ! get_site( $entry['blog'] ) instanceof \WP_Site ) {
			return;
		}
		// On the attachment's own site (a guard that ends late can be ended from another one).
		Hub::on_hub(
			static function () use ( $entry ): void {
				if ( 0 === Proxy::find( $entry['hub'], $entry['site'] ) ) {
					Hub::remove_usage( $entry['hub'], $entry['blog'], $entry['site'] );
				}
			},
			$entry['blog']
		);
	}

	/**
	 * The files of an attachment of a site, as paths (keys): what deleting it there would delete.
	 *
	 * @param int $site Site ID (an existing site).
	 * @param int $id   Attachment ID on that site.
	 * @return array<string, true>
	 */
	private static function files_of( int $site, int $id ): array {
		if ( $id <= 0 ) {
			return array();
		}
		return Hub::on_hub(
			static function () use ( $id ): array {
				// The stored values, without other plugins' filters: the item's own files.
				$file = 'attachment' === get_post_type( $id ) ? get_attached_file( $id, true ) : false;
				if ( ! is_string( $file ) || '' === $file ) {
					return array();
				}
				$meta = wp_get_attachment_metadata( $id, true );
				return array_fill_keys(
					self::paths( $file, is_array( $meta ) ? $meta : array(), get_post_meta( $id, '_wp_attachment_backup_sizes', true ), (string) wp_get_upload_dir()['basedir'] ),
					true
				);
			},
			$site
		);
	}

	/**
	 * Every path core deletes with an attachment (wp_delete_attachment_files()): the file, the files its metadata
	 * names next to it (sizes, original, companions, other formats of each) and its backup sizes.
	 *
	 * @param string               $file    Attached file.
	 * @param array<string, mixed> $meta    Attachment metadata.
	 * @param mixed                $backup  Backup sizes.
	 * @param string               $basedir Uploads folder of the attachment's site.
	 * @return list<string> Normalized paths.
	 */
	private static function paths( string $file, array $meta, $backup, string $basedir ): array {
		$file    = path_join( $basedir, $file );
		$folders = array( dirname( $file ) );
		if ( is_string( $meta['file'] ?? null ) && '' !== $meta['file'] ) {
			// Core looks for backup sizes next to the file the metadata names.
			$folders[] = dirname( path_join( $basedir, $meta['file'] ) );
		}
		$names = array();
		foreach ( self::COMPANIONS as $key ) {
			$names[] = $meta[ $key ] ?? null;
		}
		$entries = array_merge(
			array( $meta ),
			is_array( $meta['sizes'] ?? null ) ? array_values( $meta['sizes'] ) : array(),
			is_array( $backup ) ? array_values( $backup ) : array()
		);
		foreach ( $entries as $index => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( $index > 0 ) {
				$names[] = $entry['file'] ?? null;
			}
			foreach ( is_array( $entry['sources'] ?? null ) ? $entry['sources'] : array() as $source ) {
				$names[] = is_array( $source ) ? ( $source['file'] ?? null ) : null;
			}
		}
		$paths = array( self::normalized( $file ) );
		foreach ( $names as $name ) {
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}
			foreach ( $folders as $folder ) {
				$paths[] = self::normalized( $folder . '/' . $name );
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * A path as it is compared: the real path when it exists (links and `..` resolved), with forward slashes.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function normalized( string $path ): string {
		$real = wp_is_stream( $path ) ? false : realpath( $path );
		return untrailingslashit( wp_normalize_path( false === $real ? $path : $real ) );
	}

	/**
	 * Whether a normalized path is inside a normalized folder.
	 *
	 * @param string $path   Path.
	 * @param string $folder Folder.
	 * @return bool
	 */
	private static function inside( string $path, string $folder ): bool {
		return str_starts_with( $path, $folder . '/' );
	}

	/**
	 * Filter: a hub item that sites use is not deleted.
	 *
	 * @param mixed   $check Short-circuit value.
	 * @param WP_Post $post  Attachment.
	 * @return mixed False to refuse.
	 */
	public static function refuse_hub_delete( $check, $post ) {
		if ( null !== $check || ! $post instanceof WP_Post ) {
			return $check;
		}
		return self::used_hub_item( (int) $post->ID ) ? false : $check;
	}

	/**
	 * Filter: a hub item that sites use is not trashed (when media trash is on).
	 *
	 * @param mixed   $check Short-circuit value.
	 * @param WP_Post $post  Post.
	 * @return mixed False to refuse.
	 */
	public static function refuse_hub_trash( $check, $post ) {
		if ( null !== $check || ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return $check;
		}
		return self::used_hub_item( (int) $post->ID ) ? false : $check;
	}

	/**
	 * Filter: nobody, super admins included, may delete a hub item that sites use.
	 *
	 * @param array<string> $caps    Primitive capabilities.
	 * @param string        $cap     Meta capability.
	 * @param int           $user_id User ID.
	 * @param array<mixed>  $args    Arguments (post ID first).
	 * @return array<string>
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		unset( $user_id );
		if ( ! in_array( $cap, array( 'delete_post', 'delete_site' ), true ) || ! isset( $args[0] ) || ! is_numeric( $args[0] ) ) {
			return $caps;
		}
		// A site whose items other sites use: core's Sites screen (WordPress 7.2) then shows no "Delete Permanently" link
		// for it, and answers a delete request made anyway with its "not allowed to delete that site" message.
		if ( 'delete_site' === $cap ? Hub::in_use( (int) $args[0] ) : self::used_hub_item( (int) $args[0] ) ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	}

	/**
	 * Filter: a clear REST answer (with the sites) when someone tries to delete a hub item that sites use.
	 *
	 * @param mixed           $response Response so far.
	 * @param array<mixed>    $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function refuse_rest_delete( $response, $handler, $request ) {
		unset( $handler );
		if ( is_wp_error( $response ) || ! $request instanceof WP_REST_Request || 'DELETE' !== $request->get_method() ) {
			return $response;
		}
		if ( ! preg_match( '#^/wp/v2/media/(\d+)$#', $request->get_route(), $match ) || ! self::used_hub_item( (int) $match[1] ) ) {
			return $response;
		}
		return new WP_Error( 'windrose_anchors_in_use', Hub::in_use_message( Hub::usage( (int) $match[1], get_current_blog_id() ) ), array( 'status' => 409 ) );
	}

	/**
	 * The classic image editor (Edit Image): refused for proxies and for hub items that sites use.
	 *
	 * @return void
	 */
	public static function refuse_image_editor(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only refuses; core checks the nonce when it goes on.
		$id = isset( $_POST['postid'] ) ? absint( wp_unslash( $_POST['postid'] ) ) : 0;
		// Core refuses on its own; nothing is said about items the user cannot edit.
		if ( $id <= 0 || ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		if ( Proxy::hub_of( $id ) > 0 ) {
			$message = __( 'This image comes from the network: it cannot be edited here. Cropping it in the block editor creates a copy on this site.', 'windrose-anchors' );
		} elseif ( self::used_hub_item( $id ) ) {
			$message = __( 'Other sites use this image: editing it would change it there too.', 'windrose-anchors' ) . ' ' . Hub::in_use_message( Hub::usage( $id, get_current_blog_id() ) );
		} else {
			return;
		}
		$html = wp_get_admin_notice(
			esc_html( $message ),
			array(
				'type'               => 'error',
				'additional_classes' => array( 'inline' ),
			)
		);
		wp_send_json_error(
			array(
				'error'   => $message,
				'html'    => $html,
				'message' => array( 'error' => $message ),
			)
		);
	}

	/**
	 * Refuses to delete a site whose media items other sites use (`wp_validate_site_deletion`): WordPress would
	 * delete its uploads folder, and with it the files those sites show. This is for code that deletes a site without
	 * asking for the `delete_site` capability first (core's Sites screen asks: see map_meta_cap()). `wp_delete_site()`
	 * returns the message; `wpmu_delete_blog()` (WordPress 7.2) does not pass it on, so code that calls that function
	 * can report a deletion while the site and its files stay.
	 *
	 * @param mixed $errors   Errors so far.
	 * @param mixed $old_site Site to delete.
	 * @return void
	 */
	public static function refuse_hub_site_deletion( $errors, $old_site ): void {
		if ( $errors instanceof WP_Error && $old_site instanceof \WP_Site && Hub::in_use( (int) $old_site->blog_id ) ) {
			$errors->add( 'windrose_anchors_hub_in_use', Hub::site_in_use_message( (int) $old_site->blog_id ) );
		}
	}

	/**
	 * A deleted site no longer uses any hub item and is no longer allowed.
	 *
	 * @param \WP_Site $old_site Deleted site.
	 * @return void
	 */
	public static function site_deleted( $old_site ): void {
		if ( ! $old_site instanceof \WP_Site ) {
			return;
		}
		Hub::forget_site( (int) $old_site->blog_id );
		Settings::forget_site( (int) $old_site->blog_id );
	}

	/**
	 * Whether an attachment is a hub item that other sites use. Read from the item's own usage record, so it also
	 * holds on a site that is no longer a hub while its items are still used.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function used_hub_item( int $post_id ): bool {
		if ( $post_id <= 0 || 'attachment' !== get_post_type( $post_id ) ) {
			return false;
		}
		return array() !== Hub::usage( $post_id, get_current_blog_id() );
	}
}
