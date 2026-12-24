<?php
/**
 * Deletion guards: deleting a proxy never deletes a hub file; a hub item that
 * sites use is not deleted; site deletion cleans the usage.
 *
 * @package Windrose\Anchors
 */

use Windrose\Anchors\Guards;
use Windrose\Anchors\Hub;
use Windrose\Anchors\Proxy;
use Windrose\Anchors\Settings;

/**
 * Deletion tests.
 */
class DeletionGuardTest extends Anchors_TestCase {

	/**
	 * Asserts that every file of a hub item is still there.
	 *
	 * @param list<string> $files Paths.
	 */
	private function assert_files_exist( array $files ): void {
		$this->assertGreaterThanOrEqual( 3, count( $files ), 'Original and at least two sizes.' );
		foreach ( $files as $file ) {
			$this->assertFileExists( $file );
		}
	}

	public function test_deleting_the_french_proxy_keeps_every_hub_file(): void {
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$fr    = $this->proxy_on( self::$fr, $hub );
		$this->proxy_on( self::$ar, $hub );

		$deleted = array();
		$spy     = static function ( $file ) use ( &$deleted ) {
			$deleted[] = $file;
			return $file;
		};
		add_filter( 'wp_delete_file', $spy, 1 );
		switch_to_blog( self::$fr );
		$fr_uploads = wp_get_upload_dir()['basedir'];
		wp_set_current_user( self::$editor );
		$this->assertTrue( current_user_can( 'delete_post', $fr ), 'An editor may delete the French item.' );
		$this->assertInstanceOf( WP_Post::class, wp_delete_attachment( $fr, true ) );
		$this->assertNull( get_post( $fr ) );
		restore_current_blog();
		remove_filter( 'wp_delete_file', $spy, 1 );

		$this->assert_files_exist( $files );
		foreach ( $deleted as $file ) {
			$this->assertStringStartsWith( $fr_uploads . '/', $file, 'Core only ever aims inside the French uploads.' );
		}
		$this->assertSame( array( self::$ar ), Hub::usage( $hub ), 'Only the Arabic site still uses it.' );
	}

	public function test_the_guard_alone_protects_the_hub_files(): void {
		// A plugin that hands core the hub's real path (as MSLS's linked images do) must not get the files deleted.
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$real  = get_attached_file( $hub );
		$fr    = $this->proxy_on( self::$fr, $hub );

		$hostile = static fn( $file, $id ) => (int) $id === $fr ? $real : $file;
		add_filter( 'get_attached_file', $hostile, 20, 2 );
		switch_to_blog( self::$fr );
		$this->assertSame( $real, get_attached_file( $fr ) );
		wp_delete_attachment( $fr, true );
		restore_current_blog();
		remove_filter( 'get_attached_file', $hostile, 20 );

		$this->assert_files_exist( $files );
		$this->assertSame( array(), Hub::usage( $hub ) );
	}

	public function test_the_guard_holds_when_comments_clean_the_cache_early(): void {
		// Deleting the item's comments runs clean_post_cache() before core deletes the files.
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$real  = get_attached_file( $hub );
		$fr    = $this->proxy_on( self::$fr, $hub );

		switch_to_blog( self::$fr );
		self::factory()->comment->create_post_comments( $fr, 2 );
		$hostile = static fn( $file, $id ) => (int) $id === $fr ? $real : $file;
		add_filter( 'get_attached_file', $hostile, 20, 2 );
		wp_delete_attachment( $fr, true );
		remove_filter( 'get_attached_file', $hostile, 20 );
		restore_current_blog();

		$this->assert_files_exist( $files );
	}

	public function test_a_linked_attachment_with_the_hubs_absolute_path_keeps_the_hub_files(): void {
		// An attachment linked to the hub item (`_msls_linked`) that stores the absolute path of the hub's file.
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$real  = get_attached_file( $hub );
		$meta  = wp_get_attachment_metadata( $hub, true );

		switch_to_blog( self::$fr );
		$linked = wp_insert_attachment(
			array(
				'post_title'     => 'Linked by MSLS',
				'post_mime_type' => 'image/jpeg',
			),
			false,
			0,
			true
		);
		$this->assertIsInt( $linked );
		update_post_meta( $linked, '_wp_attached_file', $real );
		update_post_meta( $linked, '_wp_attachment_metadata', $meta );
		update_post_meta(
			$linked,
			Proxy::MSLS_META,
			array(
				'blog' => Settings::hub_id(),
				'post' => $hub,
			)
		);
		wp_delete_attachment( $linked, true );
		restore_current_blog();

		$this->assert_files_exist( $files );
	}

	public function test_a_linked_attachment_with_its_own_files_loses_them_and_only_them(): void {
		// An attachment with files of its own that is linked to the hub item (`_msls_linked`).
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );

		switch_to_blog( self::$fr );
		$linked = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$own    = $this->hub_files( $linked );
		$this->assert_files_exist( $own );
		update_post_meta(
			$linked,
			Proxy::MSLS_META,
			array(
				'blog' => Settings::hub_id(),
				'post' => $hub,
			)
		);
		$this->assertInstanceOf( WP_Post::class, wp_delete_attachment( $linked, true ) );
		restore_current_blog();

		foreach ( $own as $file ) {
			$this->assertFileDoesNotExist( $file, 'Its own files go with it.' );
		}
		$this->assert_files_exist( $files );
	}

	public function test_a_linked_attachment_whose_link_is_out_of_date_keeps_the_other_sites_files(): void {
		// The link names an item that no longer exists, while the stored path still aims at the main site's files.
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$real  = get_attached_file( $hub );
		$meta  = wp_get_attachment_metadata( $hub, true );

		switch_to_blog( self::$fr );
		$linked = wp_insert_attachment(
			array(
				'post_title'     => 'Linked by MSLS',
				'post_mime_type' => 'image/jpeg',
			),
			false,
			0,
			true
		);
		$this->assertIsInt( $linked );
		update_post_meta( $linked, '_wp_attached_file', $real );
		update_post_meta( $linked, '_wp_attachment_metadata', $meta );
		update_post_meta(
			$linked,
			Proxy::MSLS_META,
			array(
				'blog' => Settings::hub_id(),
				'post' => $hub + 9999,
			)
		);
		wp_delete_attachment( $linked, true );
		restore_current_blog();

		$this->assert_files_exist( $files );
	}

	public function test_other_attachments_deleted_in_the_same_request_lose_their_files(): void {
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$real  = get_attached_file( $hub );
		$fr    = $this->proxy_on( self::$fr, $hub );

		switch_to_blog( self::$fr );
		$during       = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$after        = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$during_files = $this->hub_files( $during );
		$after_files  = $this->hub_files( $after );
		$this->assert_files_exist( $during_files );
		$this->assert_files_exist( $after_files );

		// Another plugin hands core the hub's real path, and deletes a local item while the network item goes.
		$hostile = static fn( $file, $id ) => (int) $id === $fr ? $real : $file;
		$nested  = static function ( $id ) use ( $fr, $during ): void {
			if ( (int) $id === $fr ) {
				wp_delete_attachment( $during, true );
			}
		};
		add_filter( 'get_attached_file', $hostile, 20, 2 );
		add_action( 'delete_attachment', $nested );
		// The bulk delete: the network item, then a local item.
		foreach ( array( $fr, $after ) as $id ) {
			$this->assertInstanceOf( WP_Post::class, wp_delete_attachment( $id, true ) );
		}
		remove_action( 'delete_attachment', $nested );
		remove_filter( 'get_attached_file', $hostile, 20 );
		$this->assertNull( get_post( $during ) );
		restore_current_blog();

		foreach ( array_merge( $during_files, $after_files ) as $file ) {
			$this->assertFileDoesNotExist( $file, 'Local files are deleted, also while a network item is being deleted.' );
		}
		$this->assert_files_exist( $files );
		$this->assertSame( array(), Hub::usage( $hub ) );
	}

	public function test_a_network_item_deleted_inside_another_deletion_does_not_end_the_outer_guard(): void {
		$hub        = $this->hub_image();
		$second     = $this->hub_image();
		$files      = array_merge( $this->hub_files( $hub ), $this->hub_files( $second ) );
		$real       = get_attached_file( $hub );
		$outer      = $this->proxy_on( self::$fr, $hub );
		$inner      = $this->proxy_on( self::$fr, $second );
		$guarded_in = null;

		switch_to_blog( self::$fr );
		$hostile = static fn( $file, $id ) => (int) $id === $outer ? $real : $file;
		$nested  = static function ( $id ) use ( $outer, $inner, &$guarded_in ): void {
			if ( (int) $id === $outer ) {
				wp_delete_attachment( $inner, true );
				$guarded_in = Guards::guarding();
			}
		};
		add_filter( 'get_attached_file', $hostile, 20, 2 );
		add_action( 'delete_attachment', $nested );
		wp_delete_attachment( $outer, true );
		remove_action( 'delete_attachment', $nested );
		remove_filter( 'get_attached_file', $hostile, 20 );
		$this->assertNull( get_post( $inner ) );
		restore_current_blog();

		$this->assertTrue( $guarded_in, 'The outer deletion is still guarded after the inner one ended.' );
		$this->assert_files_exist( $files );
		$this->assertFalse( Guards::guarding() );
	}

	/**
	 * Makes the database refuse to delete rows of the current site's posts table: core then returns false from
	 * wp_delete_attachment() and fires neither deleted_post nor clean_post_cache.
	 *
	 * @return callable The filter, to remove afterwards (`query`).
	 */
	private function refuse_row_deletions(): callable {
		global $wpdb;
		$posts  = $wpdb->posts;
		$refuse = static fn( $query ) => is_string( $query ) && str_starts_with( $query, 'DELETE FROM `' . $posts . '`' ) ? '' : $query;
		add_filter( 'query', $refuse );
		return $refuse;
	}

	public function test_a_deletion_the_database_refuses_holds_nothing_else_back(): void {
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$fr    = $this->proxy_on( self::$fr, $hub );

		switch_to_blog( self::$fr );
		$local       = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$local_files = $this->hub_files( $local );
		$this->assert_files_exist( $local_files );

		$refuse = $this->refuse_row_deletions();
		$this->assertFalse( wp_delete_attachment( $fr, true ) );
		remove_filter( 'query', $refuse );
		$this->assertInstanceOf( WP_Post::class, get_post( $fr ), 'The network item was not deleted.' );
		$this->assertTrue( Guards::guarding(), 'Nothing tells the guard that the deletion failed.' );

		// The rest of the request: a local item is deleted with its files.
		$this->assertInstanceOf( WP_Post::class, wp_delete_attachment( $local, true ) );
		restore_current_blog();
		foreach ( $local_files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
		$this->assert_files_exist( $files );
		$this->assertSame( array( self::$fr ), Hub::usage( $hub ), 'The site still holds the item.' );

		// The end of the request.
		Guards::end_all_guards();
		$this->assertFalse( Guards::guarding() );
		$this->assertSame( array( self::$fr ), Hub::usage( $hub ), 'Not deleted: the usage record stays.' );
	}

	public function test_a_guard_left_on_does_not_keep_the_item_it_protects_from_being_deleted(): void {
		// A media item of the main site, and a French item linked to it whose deletion the database refuses.
		$source = $this->hub_image( false );
		$files  = $this->hub_files( $source );
		$this->assert_files_exist( $files );

		switch_to_blog( self::$fr );
		$linked = wp_insert_attachment(
			array(
				'post_title'     => 'Linked by MSLS',
				'post_mime_type' => 'image/jpeg',
			),
			false,
			0,
			true
		);
		$this->assertIsInt( $linked );
		$this->proxies[] = array( self::$fr, $linked );
		update_post_meta(
			$linked,
			Proxy::MSLS_META,
			array(
				'blog' => Settings::hub_id(),
				'post' => $source,
			)
		);
		$refuse = $this->refuse_row_deletions();
		$this->assertFalse( wp_delete_attachment( $linked, true ) );
		remove_filter( 'query', $refuse );
		restore_current_blog();
		$this->assertTrue( Guards::guarding() );

		// Later in the same request the main site deletes its own item: its files go with it.
		$this->assertInstanceOf( WP_Post::class, wp_delete_attachment( $source, true ) );
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file, 'No file is left on disk without its media item.' );
		}
		$this->assertFalse( Guards::guarding() );
	}

	public function test_with_cache_invalidation_suspended_the_guard_ends_with_the_request(): void {
		// clean_post_cache() does nothing then, so the hook the guard normally ends on never fires.
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$real  = get_attached_file( $hub );
		$fr    = $this->proxy_on( self::$fr, $hub );

		switch_to_blog( self::$fr );
		$hostile = static fn( $file, $id ) => (int) $id === $fr ? $real : $file;
		add_filter( 'get_attached_file', $hostile, 20, 2 );
		wp_suspend_cache_invalidation( true );
		$deleted = wp_delete_attachment( $fr, true );
		wp_suspend_cache_invalidation( false );
		remove_filter( 'get_attached_file', $hostile, 20 );
		restore_current_blog();

		$this->assertInstanceOf( WP_Post::class, $deleted );
		$this->assert_files_exist( $files );
		$this->assertTrue( Guards::guarding(), 'Still on: core fired nothing after it deleted the files.' );
		$this->assertSame( array( self::$fr ), Hub::usage( $hub ), 'The usage record waits for the end of the guard.' );

		// The end of the request: the guard ends and the site leaves the usage record.
		Guards::end_all_guards();
		$this->assertFalse( Guards::guarding() );
		$this->assertSame( array(), Hub::usage( $hub ) );
		// The main site can then delete its item, with its files.
		$this->assertInstanceOf( WP_Post::class, wp_delete_attachment( $hub, true ) );
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
	}

	public function test_a_normal_local_attachment_is_still_deleted_with_its_files(): void {
		switch_to_blog( self::$fr );
		$id   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$file = get_attached_file( $id );
		$this->assertFileExists( $file );
		wp_delete_attachment( $id, true );
		$this->assertFileDoesNotExist( $file );
		restore_current_blog();
	}

	public function test_a_hub_item_that_sites_use_cannot_be_deleted(): void {
		$hub   = $this->hub_image();
		$files = $this->hub_files( $hub );
		$fr    = $this->proxy_on( self::$fr, $hub );

		$super = self::factory()->user->create();
		grant_super_admin( $super );
		wp_set_current_user( $super );
		$this->assertFalse( current_user_can( 'delete_post', $hub ), 'Not even a super admin.' );
		$this->assertFalse( wp_delete_attachment( $hub, true ) );
		$this->assertInstanceOf( WP_Post::class, get_post( $hub ) );

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/wp/v2/media/' . $hub ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'windrose_anchors_in_use', $response->get_data()['code'] );
		$this->assertStringContainsString( 'Français', $response->get_data()['message'] );
		$this->assert_files_exist( $files );

		// Trash (media trash on) is refused too.
		$this->assertFalse( apply_filters( 'pre_trash_post', null, get_post( $hub ), 'inherit' ) );

		// Once the French item is gone, the hub item can be deleted (with its files).
		switch_to_blog( self::$fr );
		wp_delete_attachment( $fr, true );
		restore_current_blog();
		$this->assertTrue( current_user_can( 'delete_post', $hub ) );
		$this->assertInstanceOf( WP_Post::class, wp_delete_attachment( $hub, true ) );
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
		revoke_super_admin( $super );
	}

	public function test_stop_sharing_is_refused_while_used(): void {
		$hub = $this->hub_image();
		$this->proxy_on( self::$fr, $hub );
		$result = Hub::set_shared( $hub, false );
		$this->assertWPError( $result );
		$this->assertSame( 'windrose_anchors_in_use', $result->get_error_code() );
		$this->assertTrue( Hub::is_shared( $hub ) );
	}

	public function test_site_deletion_removes_the_site_from_usage_and_allowed_sites(): void {
		$hub  = $this->hub_image();
		$site = self::factory()->blog->create( array( 'path' => '/temp/' ) );
		add_user_to_blog( $site, self::$editor, 'editor' );
		Settings::set_allowed( array( $site ), true );
		wp_set_current_user( self::$editor );
		switch_to_blog( $site );
		$this->assertIsArray( Proxy::create( $hub ) );
		restore_current_blog();
		$this->assertSame( array( $site ), Hub::usage( $hub ) );

		wp_delete_site( $site );

		$this->assertSame( array(), Hub::usage( $hub ) );
		$this->assertNotContains( $site, Settings::allowed_sites() );
	}
}
