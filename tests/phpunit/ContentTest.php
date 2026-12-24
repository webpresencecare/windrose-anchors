<?php
/**
 * The save-time safety net for the inserter's placeholder IDs (minus the hub ID).
 *
 * @package Windrose\Anchors
 */

use Windrose\Anchors\Content;
use Windrose\Anchors\Hub;
use Windrose\Anchors\Proxy;

/**
 * Placeholder IDs in saved content.
 */
class ContentTest extends Anchors_TestCase {

	/** Image block markup as the inserter leaves it before the swap. */
	private function image_block( int $id, string $url = 'https://example.org/wp-content/uploads/canola.jpg', string $attrs = '' ): string {
		$json = '' === $attrs ? '{"id":' . $id . ',"sizeSlug":"large"}' : $attrs;
		return '<!-- wp:image ' . $json . ' --><figure class="wp-block-image size-large"><img src="' . $url . '" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
	}

	private function save_on( int $site, string $content, int $post_id = 0 ): int {
		switch_to_blog( $site );
		$id = $post_id > 0
			? wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => $content,
					)
				)
			)
			: wp_insert_post(
				wp_slash(
					array(
						'post_title'   => 'Placeholder test',
						'post_content' => $content,
						'post_status'  => 'draft',
					)
				)
			);
		restore_current_blog();
		$this->assertIsInt( $id );
		return $id;
	}

	private function content_on( int $site, int $post_id ): string {
		switch_to_blog( $site );
		clean_post_cache( $post_id );
		$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
		restore_current_blog();
		return $content;
	}

	public function test_a_placeholder_becomes_the_sites_network_item(): void {
		$hub = $this->hub_image();
		wp_set_current_user( self::$editor );
		$post = $this->save_on( self::$fr, 'Intro' );
		$this->save_on( self::$fr, $this->image_block( -$hub ), $post );

		switch_to_blog( self::$fr );
		$proxy           = Proxy::find( $hub );
		$this->proxies[] = array( self::$fr, $proxy );
		$this->assertGreaterThan( 0, $proxy );
		$this->assertSame( $post, (int) get_post_field( 'post_parent', $proxy ), 'Attached to the post, as from the media dialog.' );
		restore_current_blog();

		// KSES (editors have no unfiltered_html on a network) may reorder the img attributes.
		$saved = $this->content_on( self::$fr, $post );
		$this->assertStringStartsWith( '<!-- wp:image {"id":' . $proxy . ',"sizeSlug":"large"} -->', $saved );
		$this->assertStringContainsString( 'class="wp-image-' . $proxy . '"', $saved );
		$this->assertStringNotContainsString( '"id":-', $saved );
		$this->assertStringNotContainsString( 'wp-image--', $saved );
		$this->assertSame( array( self::$fr ), Hub::usage( $hub ) );

		// Saving again (for example a revision or autosave with the old content) reuses it.
		$this->save_on( self::$fr, $this->image_block( -$hub ), $post );
		switch_to_blog( self::$fr );
		$this->assertCount(
			1,
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'meta_key'    => Proxy::HUB_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Test.
					'meta_value'  => $hub, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test.
					'fields'      => 'ids',
				)
			)
		);
		restore_current_blog();
	}

	public function test_attribute_positions_and_a_gallery(): void {
		$hub    = $this->hub_image();
		$second = $this->hub_image();
		wp_set_current_user( self::$editor );
		switch_to_blog( self::$fr );
		$first_proxy     = Proxy::create( $hub )['id'];
		$second_proxy    = Proxy::create( $second )['id'];
		$this->proxies[] = array( self::$fr, $first_proxy );
		$this->proxies[] = array( self::$fr, $second_proxy );

		$gallery = '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images">'
			. $this->image_block( -$hub, 'u1', '{"id":-' . $hub . '}' )
			. $this->image_block( -$second, 'u2', '{"sizeSlug":"large","id":-' . $second . ',"linkDestination":"none"}' )
			. '</figure><!-- /wp:gallery -->';
		$fixed   = Content::fix( $gallery );
		restore_current_blog();

		$this->assertStringContainsString( '<!-- wp:image {"id":' . $first_proxy . '} -->', $fixed );
		$this->assertStringContainsString( '<!-- wp:image {"sizeSlug":"large","id":' . $second_proxy . ',"linkDestination":"none"} -->', $fixed );
		$this->assertStringContainsString( 'class="wp-image-' . $first_proxy . '"', $fixed );
		$this->assertStringContainsString( 'class="wp-image-' . $second_proxy . '"', $fixed );
		$this->assertStringNotContainsString( '"id":-', $fixed );
		$this->assertStringNotContainsString( 'wp-image--', $fixed );
	}

	public function test_placeholders_are_removed_where_no_network_item_can_be_made(): void {
		$hub        = $this->hub_image();
		$not_shared = $this->hub_image( false );
		wp_set_current_user( self::$editor );

		// Social is not allowed to use network media.
		$post  = $this->save_on( self::$social, $this->image_block( -$hub, 'u', '{"sizeSlug":"large","id":-' . $hub . ',"linkDestination":"none"}' ) );
		$saved = $this->content_on( self::$social, $post );
		$this->assertStringStartsWith( '<!-- wp:image {"sizeSlug":"large","linkDestination":"none"} -->', $saved, 'Attribute removed, commas right.' );
		$this->assertStringNotContainsString( 'wp-image-', $saved, 'The placeholder class is gone.' );
		$this->assertStringContainsString( 'src="u"', $saved, 'The image is kept.' );

		// An item that is not shared.
		$post = $this->save_on( self::$fr, $this->image_block( -$not_shared, 'u', '{"id":-' . $not_shared . '}' ) );
		$this->assertStringStartsWith( '<!-- wp:image -->', $this->content_on( self::$fr, $post ), 'No attribute left, as core writes it.' );
		$this->assertSame( array(), Hub::usage( $not_shared ) );

		// A contributor may not add media.
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		add_user_to_blog( self::$fr, $contributor, 'contributor' );
		wp_set_current_user( $contributor );
		$post = $this->save_on( self::$fr, $this->image_block( -$hub, 'u', '{"id":-' . $hub . ',"sizeSlug":"large"}' ) );
		$this->assertStringStartsWith( '<!-- wp:image {"sizeSlug":"large"} -->', $this->content_on( self::$fr, $post ) );
		$this->assertSame( array(), Hub::usage( $hub ) );
	}

	public function test_on_the_main_site_the_item_is_its_own(): void {
		$hub = $this->hub_image();
		wp_set_current_user( self::$editor );
		$this->assertSame( $this->image_block( $hub ), Content::fix( $this->image_block( -$hub ) ) );
	}

	public function test_content_without_placeholders_is_left_alone(): void {
		$content = '<!-- wp:image {"id":12} --><figure class="wp-block-image"><img src="u" class="wp-image-12"/></figure><!-- /wp:image --><!-- wp:paragraph --><p>Temperature -5 "id":-3 in text stays.</p><!-- /wp:paragraph -->';
		$this->assertSame( $content, Content::fix( $content ) );
	}

	public function test_the_same_words_in_text_or_in_other_attributes_are_not_placeholders(): void {
		$hub = $this->hub_image();
		wp_set_current_user( self::$editor );
		$content = '<!-- wp:paragraph --><p>The inserter writes wp-image--' . $hub . ' and "id":-' . $hub . ' before the swap.</p><!-- /wp:paragraph -->'
			. '<!-- wp:image {"id":12} --><figure class="wp-block-image"><img src="u" alt="wp-image--' . $hub . '" class="wp-image-12"/><figcaption class="wp-element-caption">{"id":-' . $hub . '} and wp-image--' . $hub . '</figcaption></figure><!-- /wp:image -->'
			. '<!-- wp:acme/card {"id":-' . $hub . '} --><div class="wp-block-acme-card" data-note="wp-image--' . $hub . '">A card</div><!-- /wp:acme/card -->'
			. '<!-- wp:image {"metadata":{"id":-' . $hub . '}} --><figure class="wp-block-image"><img src="u" alt=""/></figure><!-- /wp:image -->';

		switch_to_blog( self::$fr );
		$this->assertSame( $content, Content::fix( $content ) );
		restore_current_blog();
		$post = $this->save_on( self::$fr, $content );

		$this->assertSame( array(), Hub::usage( $hub ), 'No network item is made for words in a text.' );
		$saved = $this->content_on( self::$fr, $post );
		$this->assertStringContainsString( 'writes wp-image--' . $hub . ' and "id":-' . $hub . ' before', $saved );
		$this->assertStringContainsString( '<!-- wp:acme/card {"id":-' . $hub . '} -->', $saved );
		$this->assertStringContainsString( '{"metadata":{"id":-' . $hub . '}}', $saved );
	}

	public function test_every_way_of_writing_the_tag_and_the_delimiter(): void {
		$hub = $this->hub_image();
		wp_set_current_user( self::$editor );
		switch_to_blog( self::$fr );
		$proxy           = Proxy::create( $hub )['id'];
		$this->proxies[] = array( self::$fr, $proxy );

		// A ">" inside an attribute value, single quotes, other classes around, the tag written in capitals.
		$fixed = Content::fix( "<p><IMG alt=\"5 > 3\" class='alignleft wp-image--" . $hub . " size-full' src='u'>wp-image--" . $hub . '</p>' );
		$tags  = new WP_HTML_Tag_Processor( $fixed );
		$this->assertTrue( $tags->next_tag( 'IMG' ) );
		$this->assertSame( '5 > 3', $tags->get_attribute( 'alt' ) );
		$this->assertEqualsCanonicalizing( array( 'alignleft', 'size-full', 'wp-image-' . $proxy ), iterator_to_array( $tags->class_list(), false ) );
		$this->assertStringEndsWith( '>wp-image--' . $hub . '</p>', $fixed, 'The text after the tag stays.' );

		// A block without content, the core/ prefix, attributes with a nested ID and an empty object: only "id" changes.
		$void = '<!-- wp:core/image {"metadata":{"id":-' . $hub . '},"style":{},"id":-' . $hub . ',"url":"https://example.org/a--b.jpg"} /-->';
		$this->assertSame( str_replace( ',"id":-' . $hub . ',', ',"id":' . $proxy . ',', str_replace( 'a--b', 'a\\u002d\\u002db', $void ) ), Content::fix( $void ), 'Written as core writes block attributes.' );
		$this->assertSame( array( 'id' => -$hub ), parse_blocks( Content::fix( $void ) )[0]['attrs']['metadata'] );
		$this->assertSame( 'https://example.org/a--b.jpg', parse_blocks( Content::fix( $void ) )[0]['attrs']['url'] );

		// Everything around a change stays byte for byte, unusual spacing included.
		$around = "<!-- wp:paragraph {\"align\" : \"center\"} -->\n<p  class='has-text-align-center'>A &amp; B</p>\n<!-- /wp:paragraph -->\n\n";
		$this->assertSame( $around . $this->image_block( $proxy ) . $around, Content::fix( $around . $this->image_block( -$hub ) . $around ) );

		// Content that ends inside a comment: what can be read is fixed, the rest is kept.
		$this->assertSame( '<img class="wp-image-' . $proxy . '" src="u"><!-- wp:image {"id":-' . $hub, Content::fix( '<img class="wp-image--' . $hub . '" src="u"><!-- wp:image {"id":-' . $hub ) );
		restore_current_blog();
	}

	/**
	 * Attributes of a media block, as JSON with %s for the `id`, each with what they must still be after the rewrite.
	 *
	 * @return array<string, array{0: string, 1: bool}> JSON, and whether it is written as core writes attributes.
	 */
	private function attribute_shapes(): array {
		return array(
			'plain'                    => array( '{"id":%s,"sizeSlug":"large","linkDestination":"none"}', true ),
			'id last'                  => array( '{"sizeSlug":"large","id":%s}', true ),
			'id alone'                 => array( '{"id":%s}', true ),
			'nested objects'           => array( '{"id":%s,"style":{"border":{"radius":"4px","width":"1px"},"color":{"duotone":["#000","#fff"]}},"metadata":{"id":-7,"name":"Hero"}}', true ),
			'empty object and array'   => array( '{"style":{},"id":%s,"ids":[],"layout":{"type":"default","inner":{}}}', true ),
			'lists'                    => array( '{"id":%s,"tags":["a","b"],"matrix":[[1,2],[3,[4,{"k":null}]]],"mixed":[true,false,null,0,-3,1.5,"x"]}', true ),
			'numbers and literals'     => array( '{"id":%s,"width":640,"scale":0.75,"offset":-12,"ratio":1.5e-7,"lightbox":true,"alt":null,"zero":0,"empty":""}', true ),
			'unicode'                  => array( '{"id":%s,"alt":"Été à Zürich, 日本語, العربية 🙂","caption":"“quoted” ‘text’ … €"}', true ),
			'characters core escapes'  => array( '{"id":%s,"alt":"a \u002d\u002d b \u003c c \u003e d \u0026 e \u0022 f","url":"https://example.org/wp-content/uploads/a\u002d\u002db.jpg?x=1\u0026y=2"}', true ),
			'backslashes and controls' => array( '{"id":%s,"path":"C:\u005cdir\u005cfile","text":"line\\nbreak\\ttab","className":"is-style-a b"}', true ),
			'backslashes as typed'     => array( '{"id":%s,"path":"C:\\\\dir\\\\file","quote":"say \\"hi\\""}', false ),
			'numeric names'            => array( '{"id":%s,"0":"zero","10":{"1":"one"}}', true ),
			'escaped unicode'          => array( '{"id":%s,"alt":"caf\u00e9 \ud83d\ude42","url":"https:\/\/example.org\/a.jpg"}', false ),
			'spaces in the JSON'       => array( '{ "sizeSlug" : "large" , "id":%s , "style" : { } }', false ),
			'a broken byte'            => array( "{\"id\":%s,\"sizeSlug\":\"large\",\"alt\":\"caf\xE9\"}", false ),
			'a second id'              => array( '{"id":7,"id":%s,"sizeSlug":"large"}', false ),
		);
	}

	public function test_a_rewritten_block_keeps_every_other_attribute(): void {
		$hub = $this->hub_image();
		wp_set_current_user( self::$editor );
		switch_to_blog( self::$fr );
		$proxy           = Proxy::create( $hub )['id'];
		$this->proxies[] = array( self::$fr, $proxy );
		restore_current_blog();

		foreach ( $this->attribute_shapes() as $shape => [ $json, $as_core_writes ] ) {
			foreach ( array( 'image', 'core/video', 'audio', 'file' ) as $block ) {
				$html     = '<figure class="wp-block-' . $block . '">' . $shape . '</figure>';
				$original = '<!-- wp:' . $block . ' ' . sprintf( $json, -$hub ) . ' -->' . $html . '<!-- /wp:' . $block . ' -->';
				$expected = parse_blocks( $original )[0]['attrs'];
				$this->assertSame( -$hub, $expected['id'], "$shape: the test's own block is read." );

				// Replaced on a site that uses network media, removed on one that does not.
				foreach ( array(
					self::$fr     => $proxy,
					self::$social => 0,
				) as $site => $local ) {
					switch_to_blog( $site );
					$fixed = Content::fix( $original );
					restore_current_blog();
					$case = "$shape, $block, " . ( $local > 0 ? 'replaced' : 'removed' );

					$wanted = $expected;
					if ( $local > 0 ) {
						$wanted['id'] = $local;
					} else {
						unset( $wanted['id'] );
					}
					$parsed = parse_blocks( $fixed );
					$this->assertCount( 1, $parsed, $case );
					$this->assertSame( $wanted, $parsed[0]['attrs'], $case );
					$this->assertSame( $html, $parsed[0]['innerHTML'], $case );
					$this->assertStringEndsWith( '-->' . $html . '<!-- /wp:' . $block . ' -->', $fixed, $case );
					$this->assertStringStartsWith( '<!-- wp:' . $block . ' ', $fixed, $case );
					$this->assertSame( $fixed, Content::fix( $fixed ), "$case: nothing left to change." );
					if ( $as_core_writes && $local > 0 ) {
						$this->assertSame( str_replace( '"id":-' . $hub, '"id":' . $local, $original ), $fixed, "$case: only the ID changes, byte for byte." );
					}
					// (Core's own parser reads an empty object as an empty array, so it cannot say how to write one.)
					if ( $as_core_writes && ! str_contains( $json, '{}' ) ) {
						$this->assertSame( array() === $wanted ? '<!-- wp:' . $block . ' -->' : '<!-- wp:' . $block . ' ' . serialize_block_attributes( $wanted ) . ' -->', substr( $fixed, 0, (int) strpos( $fixed, '<figure' ) ), "$case: written as core writes it." );
					}
				}
			}
		}
	}

	public function test_empty_objects_and_arrays_stay_what_they_are(): void {
		$hub = $this->hub_image();
		wp_set_current_user( self::$editor );
		// Core reads both as an empty array: only the text tells them apart, and the block editor needs the object.
		$block = '<!-- wp:image {"style":{},"id":-' . $hub . ',"ids":[],"layout":{"inner":{}}} /-->';
		switch_to_blog( self::$social );
		$this->assertSame( '<!-- wp:image {"style":{},"ids":[],"layout":{"inner":{}}} /-->', Content::fix( $block ) );
		restore_current_blog();
	}

	public function test_blocks_without_placeholder_stay_byte_for_byte(): void {
		$hub = $this->hub_image();
		wp_set_current_user( self::$editor );
		// However they are written: only a block that holds a placeholder is written again.
		$others = "<!-- wp:image { \"id\" : 12 , \"alt\":\"caf\\u00e9\", \"url\":\"https:\\/\\/example.org\\/a.jpg\", \"style\":{} } -->\n<figure  class='wp-block-image'><img src=\"u\" class=\"wp-image-12\"/></figure>\n<!-- /wp:image -->"
			. "<!-- wp:video {\"id\":34,\"note\":\"caf\xE9\"} --><figure class=\"wp-block-video\"></figure><!-- /wp:video -->"
			. '<!-- wp:file {"id":-0.5,"href":"u"} --><div class="wp-block-file"></div><!-- /wp:file -->'
			. '<!-- wp:audio {"id":"-' . $hub . '"} --><figure class="wp-block-audio"></figure><!-- /wp:audio -->'
			. '<!-- wp:image {"id":-' . $hub . ' --><p>Not closed: no block.</p>'
			. '<!-- wp:gallery {"ids":[-' . $hub . ',5],"id":-' . $hub . '} --><figure class="wp-block-gallery"></figure><!-- /wp:gallery -->';
		foreach ( array( self::$fr, self::$social ) as $site ) {
			switch_to_blog( $site );
			$fixed = Content::fix( $others . $this->image_block( -$hub ) . $others );
			restore_current_blog();
			$this->assertStringStartsWith( $others . '<!-- wp:image ', $fixed );
			$this->assertStringEndsWith( '<!-- /wp:image -->' . $others, $fixed );
			$this->assertSame( $others, Content::fix( $others ) );
		}
		switch_to_blog( self::$fr );
		$this->proxies[] = array( self::$fr, Proxy::find( $hub ) );
		restore_current_blog();
	}

	public function test_attributes_that_cannot_be_written_back_are_left_alone(): void {
		$hub = $this->hub_image();
		wp_set_current_user( self::$editor );
		// Without its "id", this object would be written as a list: the block is left as it is.
		$block = '<!-- wp:image {"id":-' . $hub . ',"0":"a","1":"b"} /-->';
		switch_to_blog( self::$social );
		$this->assertSame( $block, Content::fix( $block ) );
		restore_current_blog();
	}
}
