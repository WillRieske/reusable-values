<?php
/**
 * Tests for the reusable_value shortcode.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Shortcode;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Plugin;
use ReusableValues\Shortcode\ValueRenderer;
use ReusableValues\Shortcode\Warning;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Draft;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

// The loop tests damage a row on purpose, which only a direct query can do.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Checks what the shortcode shows for every type, every failure and every place WordPress runs shortcodes.
 */
final class ValueShortcodeTest extends IntegrationTestCase {

	/**
	 * Whoever saves values.
	 *
	 * @var Actor
	 */
	private Actor $actor;

	/**
	 * The shortcodes this test registered, removed afterwards.
	 *
	 * @var list<string>
	 */
	private array $probes = array();

	/**
	 * Makes sure the tables exist and the plugin's shortcode is registered.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->actor = new Actor( 7, 'Pat Example', Route::Admin );
		$this->assertTrue( shortcode_exists( 'reusable_value' ), 'The plugin did not register its shortcode.' );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $wpdb->prefix . 'reusable_values' ) ), 'The plugin tables are missing; run docker/setup.sh.' );
		Plugin::store()->forget();
	}

	/**
	 * Removes the shortcodes the test registered.
	 */
	protected function tearDown(): void {
		foreach ( $this->probes as $tag ) {
			remove_shortcode( $tag );
		}
		$this->probes = array();
		Plugin::store()->forget();
		parent::tearDown();
	}

	// region render

	/**
	 * When a value of each type is shown, the shortcode should give its text for people.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 *
	 * @param Type                $type     The type.
	 * @param string|list<string> $input    The text as typed.
	 * @param string              $expected The HTML.
	 */
	#[DataProvider( 'everyType' )]
	public function test_every_type_is_shown_for_people( Type $type, string|array $input, string $expected ): void {
		// Arrange.
		$this->save( 'a-value', $type, $input );

		// Act.
		$html = do_shortcode( '[reusable_value name="a-value"]' );

		// Assert.
		$this->assertSame( $expected, $html );
	}

	/**
	 * Gives one value of each type, and its HTML.
	 *
	 * @return array<string, array{0: Type, 1: string|list<string>, 2: string}>
	 */
	public static function everyType(): array {
		return array(
			'a whole number'                => array( Type::WholeNumber, '42', '42' ),
			'a negative number'             => array( Type::WholeNumber, '-7', '-7' ),
			'a range'                       => array( Type::NumberRange, array( '8', '10' ), '8–10' ),
			'a range with equal ends'       => array( Type::NumberRange, array( '10', '10' ), '10' ),
			'short text'                    => array( Type::ShortText, 'Hello there', 'Hello there' ),
			'short text with a tag'         => array( Type::ShortText, '<b>Hi</b> & bye', '&lt;b&gt;Hi&lt;/b&gt; &amp; bye' ),
			'formatted text, one paragraph' => array( Type::FormattedText, '<strong>Hi</strong>', '<strong>Hi</strong>' ),
			'an email'                      => array( Type::Email, 'office@example.com', 'office@example.com' ),
			'a web link'                    => array( Type::WebLink, 'https://example.com/page', 'https://example.com/page' ),
		);
	}

	/**
	 * When link="yes" is given, an email or web link should be shown as a link, and other types should ignore it.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 *
	 * @param Type   $type     The type.
	 * @param string $input    The text as typed.
	 * @param string $atts     The attributes after the name.
	 * @param string $expected The HTML.
	 */
	#[DataProvider( 'links' )]
	public function test_link_yes_makes_a_link_for_email_and_web_links_only( Type $type, string $input, string $atts, string $expected ): void {
		// Arrange.
		$this->save( 'a-value', $type, $input );

		// Act.
		$html = do_shortcode( '[reusable_value name="a-value" ' . $atts . ']' );

		// Assert.
		$this->assertSame( $expected, $html );
	}

	/**
	 * Gives the link cases.
	 *
	 * @return array<string, array{0: Type, 1: string, 2: string, 3: string}>
	 */
	public static function links(): array {
		return array(
			'an email'                  => array( Type::Email, 'office@example.com', 'link="yes"', '<a href="mailto:office@example.com">office@example.com</a>' ),
			'an email with text'        => array( Type::Email, 'office@example.com', 'link="yes" text="Write to us"', '<a href="mailto:office@example.com">Write to us</a>' ),
			'a web link'                => array( Type::WebLink, 'https://example.com/page', 'link="yes"', '<a href="https://example.com/page">https://example.com/page</a>' ),
			'a web link with text'      => array( Type::WebLink, 'https://example.com/page', 'link="yes" text="Our page"', '<a href="https://example.com/page">Our page</a>' ),
			'an upper-case scheme'      => array( Type::WebLink, 'HTTPS://Example.org/Page', 'link="yes"', '<a href="https://Example.org/Page">HTTPS://Example.org/Page</a>' ),
			'text is escaped'           => array( Type::WebLink, 'https://example.com/page', 'link="yes" text="<i>Our</i>"', '<a href="https://example.com/page">&lt;i&gt;Our&lt;/i&gt;</a>' ),
			'text without link="yes"'   => array( Type::Email, 'office@example.com', 'text="Write to us"', 'office@example.com' ),
			'another word than yes'     => array( Type::Email, 'office@example.com', 'link="no"', 'office@example.com' ),
			'short text ignores it'     => array( Type::ShortText, 'Hello', 'link="yes" text="Other"', 'Hello' ),
			'a whole number ignores it' => array( Type::WholeNumber, '12', 'link="yes"', '12' ),
			'formatted text ignores it' => array( Type::FormattedText, '<em>Hi</em>', 'link="yes"', '<em>Hi</em>' ),
		);
	}

	/**
	 * When text in square brackets is stored in a value that is not formatted text, the output should hold the brackets encoded.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_square_brackets_in_short_text_are_encoded(): void {
		// Arrange.
		$this->save( 'a-value', Type::ShortText, 'See [gallery]' );

		// Act. The callback's own output is checked.
		$html = $this->outputOf( array( 'name' => 'a-value' ) );

		// Assert.
		$this->assertSame( 'See &#x5B;gallery&#x5D;', $html );
	}

	/**
	 * When a web link with square brackets is shown as a link, the address should hold no bracket.
	 *
	 * The validator refuses such an address, so no stored value can reach this code. The private method is called
	 * directly to prove that the output stays safe if damaged data ever did.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_square_brackets_in_a_link_address_are_encoded(): void {
		// Arrange.
		$renderer = new ValueRenderer( Plugin::reader(), new WpHtmlCleaner() );
		$method   = new \ReflectionMethod( $renderer, 'address' );
		$address  = 'https://example.org/?a[]=1';

		// Act.
		$html = $method->invoke( $renderer, $address, $address, array( 'link' => 'yes' ) );

		// Assert.
		// esc_url() already encodes a bracket as %5B and %5D; the renderer's own encoding is a second safeguard.
		$this->assertStringContainsString( 'href="https://example.org/?a%5B%5D=1"', $html );
		$this->assertStringNotContainsString( '[', $html );
		$this->assertStringNotContainsString( ']', $html );
	}

	/**
	 * When the real result of do_shortcode() for a short-text value is processed by do_shortcode() again and again, the other plugin's shortcode in it should not run.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_a_value_never_runs_another_shortcode_when_the_output_is_processed_again(): void {
		// Arrange.
		$this->probe( 'rv_probe' );
		$this->save( 'a-value', Type::ShortText, 'Before [rv_probe] after' );

		// Act.
		$first  = do_shortcode( '[reusable_value name="a-value"]' );
		$second = do_shortcode( $first );
		$third  = do_shortcode( apply_filters( 'the_content', $second ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook.

		// Assert.
		$this->assertStringContainsString( 'Before ', $first );
		$this->assertStringNotContainsString( '[rv_probe]', $first );
		$this->assertStringNotContainsString( 'PROBE-RAN', $first );
		$this->assertStringNotContainsString( 'PROBE-RAN', $second );
		$this->assertStringNotContainsString( 'PROBE-RAN', $third );
	}

	/**
	 * When a plain-text value holds text that looks like an HTML entity, the output should encode the ampersand so that people see the typed characters.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 *
	 * @param Type   $type     The type.
	 * @param string $input    The text as typed.
	 * @param string $atts     The attributes after the name.
	 * @param string $expected The HTML.
	 */
	#[DataProvider( 'entityLikeText' )]
	public function test_text_that_looks_like_an_entity_is_shown_as_typed( Type $type, string $input, string $atts, string $expected ): void {
		// Arrange.
		$this->save( 'a-value', $type, $input );

		// Act.
		$html = do_shortcode( '[reusable_value name="a-value"' . $atts . ']' );

		// Assert.
		$this->assertSame( $expected, $html );
	}

	/**
	 * Gives plain-text values that hold entity-like text, and the HTML that shows them as typed.
	 *
	 * @return array<string, array{0: Type, 1: string, 2: string, 3: string}>
	 */
	public static function entityLikeText(): array {
		return array(
			'short text with an entity'       => array( Type::ShortText, 'Tom &amp; Jo', '', 'Tom &amp;amp; Jo' ),
			'short text with a bracket code'  => array( Type::ShortText, '&#91;x&#93;', '', '&amp;#91;x&amp;#93;' ),
			'a web link as text'              => array( Type::WebLink, 'https://example.org/?a=1&amp;b=2', '', 'https://example.org/?a=1&amp;amp;b=2' ),
			// The text attribute is written in the page, where an entity means its character.
			'an email with its own link text' => array( Type::Email, 'office@example.com', ' link="yes" text="Tom &amp; &#91;y&#93;"', '<a href="mailto:office@example.com">Tom &amp; &#x5B;y&#x5D;</a>' ),
		);
	}

	/**
	 * When a plain-text value holds an encoded bracket, the real result of do_shortcode() processed again and again should never run the shortcode inside it.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_an_encoded_bracket_in_plain_text_never_becomes_a_shortcode(): void {
		// Arrange.
		$this->probe( 'rv_probe' );
		$this->save( 'a-value', Type::ShortText, '&#91;rv_probe&#93;' );

		// Act.
		$first  = do_shortcode( '[reusable_value name="a-value"]' );
		$second = do_shortcode( $first );
		$third  = do_shortcode( apply_filters( 'the_content', $second ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook.

		// Assert.
		$this->assertSame( '&amp;#91;rv_probe&amp;#93;', $first );
		$this->assertStringNotContainsString( 'PROBE-RAN', $second );
		$this->assertStringNotContainsString( 'PROBE-RAN', $third );
	}

	// endregion render

	// region range_below

	/**
	 * When range_below is a usable number, the shortcode should show the range that ends at the value.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_range_below_shows_a_range_that_ends_at_the_value(): void {
		// Arrange.
		$this->save( 'prep-hours', Type::WholeNumber, '10' );

		// Act.
		$visitor = do_shortcode( '[reusable_value name="prep-hours" range_below="2"]' );
		$this->asManager();
		$manager = do_shortcode( '[reusable_value name="prep-hours" range_below="2"]' );

		// Assert.
		$this->assertSame( '8–10', $visitor );
		$this->assertSame( '8–10', $manager, 'A good range_below must not warn.' );
	}

	/**
	 * When range_below cannot be used, a visitor should see the plain value and a manager should also see a warning.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 *
	 * @param string $atts The attribute text.
	 */
	#[DataProvider( 'failingRangeBelow' )]
	public function test_a_range_below_that_fails_shows_the_plain_value_and_warns_a_manager( string $atts ): void {
		// Arrange.
		$this->save( 'prep-hours', Type::WholeNumber, '10', array( 'min' => 9 ) );

		// Act.
		$visitor = do_shortcode( '[reusable_value name="prep-hours" ' . $atts . ']' );
		$this->asManager();
		$manager = do_shortcode( '[reusable_value name="prep-hours" ' . $atts . ']' );

		// Assert.
		$this->assertSame( '10', $visitor );
		$this->assertStringStartsWith( '10', $manager );
		$this->assertStringContainsString( 'class="reusable-values-warning"', $manager );
	}

	/**
	 * Gives attribute text that range_below cannot use. The minimum is 9, so a value of 10 can go down by 1 only.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function failingRangeBelow(): array {
		return array(
			'present but empty' => array( 'range_below=""' ),
			'zero'              => array( 'range_below="0"' ),
			'negative'          => array( 'range_below="-1"' ),
			'not a number'      => array( 'range_below="two"' ),
			'a decimal'         => array( 'range_below="1.5"' ),
			'a leading zero'    => array( 'range_below="02"' ),
			'below the minimum' => array( 'range_below="2"' ),
			'below one'         => array( 'range_below="10"' ),
		);
	}

	/**
	 * When range_below is absent, a manager should see no warning.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_an_absent_range_below_gives_no_warning(): void {
		// Arrange.
		$this->save( 'prep-hours', Type::WholeNumber, '10' );
		$this->asManager();

		// Act.
		$html = do_shortcode( '[reusable_value name="prep-hours"]' );

		// Assert.
		$this->assertSame( '10', $html );
	}

	/**
	 * When range_below is given for a value that is not a whole number, the plain value should show and a manager should be warned.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_range_below_on_another_type_shows_the_plain_value_and_warns_a_manager(): void {
		// Arrange.
		$this->save( 'a-range', Type::NumberRange, array( '8', '10' ) );

		// Act.
		$visitor = do_shortcode( '[reusable_value name="a-range" range_below="2"]' );
		$this->asManager();
		$manager = do_shortcode( '[reusable_value name="a-range" range_below="2"]' );

		// Assert.
		$this->assertSame( '8–10', $visitor );
		$this->assertStringStartsWith( '8–10', $manager );
		$this->assertStringContainsString( 'reusable-values-warning', $manager );
	}

	// endregion range_below

	// region unknown names

	/**
	 * When the name is unknown or missing, a visitor should see nothing and a manager a warning.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 *
	 * @param string $shortcode The shortcode text.
	 */
	#[DataProvider( 'unknownNames' )]
	public function test_an_unknown_or_missing_name_shows_nothing_to_visitors_and_a_warning_to_managers( string $shortcode ): void {
		// Arrange. Nothing is stored.

		// Act.
		$visitor = do_shortcode( $shortcode );
		$this->asManager();
		$manager = do_shortcode( $shortcode );

		// Assert.
		$this->assertSame( '', $visitor );
		$this->assertStringContainsString( 'class="reusable-values-warning"', $manager );
	}

	/**
	 * Gives shortcodes whose name does not exist.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function unknownNames(): array {
		return array(
			'an unknown name' => array( '[reusable_value name="nothing-here"]' ),
			'no name'         => array( '[reusable_value]' ),
			'an empty name'   => array( '[reusable_value name=""]' ),
			'a bad name'      => array( '[reusable_value name="Not A Name!"]' ),
		);
	}

	/**
	 * When the name holds HTML, a manager should see it escaped in the warning.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_a_name_with_html_is_escaped_in_the_warning(): void {
		// Arrange.
		$this->asManager();

		// Act.
		$html = do_shortcode( '[reusable_value name="<b>x</b>"]' );

		// Assert.
		$this->assertStringContainsString( '&lt;b&gt;', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	// endregion unknown names

	// region formatted text

	/**
	 * When formatted text holds another value, that value should be shown with its own attributes.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_formatted_text_shows_included_values_with_their_attributes(): void {
		// Arrange.
		$this->save( 'prep-hours', Type::WholeNumber, '10' );
		$this->save( 'a-page', Type::FormattedText, 'We need [reusable_value name="prep-hours" range_below="2"] hours, or [reusable_value name="prep-hours"].' );

		// Act.
		$html = do_shortcode( '[reusable_value name="a-page"]' );

		// Assert.
		$this->assertSame( 'We need 8–10 hours, or 10.', $html );
	}

	/**
	 * When formatted text holds another plugin's shortcode, it should not run, even if the real result of do_shortcode() is processed again.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_formatted_text_runs_no_other_shortcode(): void {
		// Arrange.
		$this->probe( 'rv_probe' );
		$this->save( 'a-page', Type::FormattedText, 'Look [gallery] and [rv_probe] and [rv_probe]x[/rv_probe].' );

		// Act.
		$once  = $this->outputOf( array( 'name' => 'a-page' ) );
		$twice = do_shortcode( do_shortcode( '[reusable_value name="a-page"]' ) );

		// Assert.
		$this->assertStringNotContainsString( 'PROBE-RAN', $once );
		$this->assertStringContainsString( 'Look &#x5B;gallery&#x5D; and &#x5B;rv_probe&#x5D; and &#x5B;rv_probe&#x5D;x&#x5B;/rv_probe&#x5D;.', $once );
		$this->assertStringNotContainsString( 'PROBE-RAN', $twice );
	}

	/**
	 * When a shortcode stands inside a tag's attribute, it should not be replaced.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_a_shortcode_inside_a_tag_attribute_is_not_replaced(): void {
		// Arrange.
		$this->save( 'other', Type::ShortText, 'SECRET-TEXT' );
		$this->save( 'a-page', Type::FormattedText, '<a href="[reusable_value name=\'other\']">Go</a>' );

		// Act.
		$html = $this->outputOf( array( 'name' => 'a-page' ) );

		// Assert.
		$this->assertStringNotContainsString( 'SECRET-TEXT', $html );
		$this->assertStringContainsString( '&#x5B;reusable_value', $html );
		$this->assertStringContainsString( '>Go</a>', $html );
	}

	/**
	 * When formatted text holds one paragraph it should come without the paragraph tag, and two should come with them.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_one_paragraph_comes_without_its_tag_and_two_come_with_them(): void {
		// Arrange.
		$this->save( 'one', Type::FormattedText, 'Just one.' );
		$this->save( 'two', Type::FormattedText, "First.\n\nSecond." );

		// Act.
		$one = do_shortcode( '[reusable_value name="one"]' );
		$two = do_shortcode( '[reusable_value name="two"]' );

		// Assert.
		$this->assertSame( 'Just one.', $one );
		$this->assertStringContainsString( '<p>First.</p>', $two );
		$this->assertStringContainsString( '<p>Second.</p>', $two );
	}

	/**
	 * When stored data holds a loop of values, rendering should end, show the rest and warn a manager.
	 *
	 * Method under test: {@see ValueRenderer::render()}
	 */
	public function test_damaged_data_with_a_loop_ends_and_shows_the_rest(): void {
		// Arrange.
		global $wpdb;
		$this->save( 'loop-a', Type::FormattedText, 'Start' );
		$this->save( 'loop-b', Type::FormattedText, 'Middle' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => 'A [reusable_value name="loop-b"] a' ), array( 'name' => 'loop-a' ) );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => 'B [reusable_value name="loop-a"] b' ), array( 'name' => 'loop-b' ) );
		Plugin::store()->forget();

		// Act.
		$visitor = do_shortcode( '[reusable_value name="loop-a"]' );
		$this->asManager();
		$manager = do_shortcode( '[reusable_value name="loop-a"]' );

		// Assert.
		$this->assertSame( 'A B  b a', $visitor );
		$this->assertStringContainsString( 'A B ', $manager );
		$this->assertStringContainsString( 'reusable-values-warning', $manager );
	}

	// endregion formatted text

	// region plain

	/**
	 * When a stored value is turned into text for tables, the result should be plain text.
	 *
	 * Method under test: {@see ValueRenderer::plain()}
	 *
	 * @param Type   $type     The type.
	 * @param string $stored   The stored text.
	 * @param string $expected The plain text.
	 */
	#[DataProvider( 'plainTexts' )]
	public function test_plain_gives_the_text_people_see( Type $type, string $stored, string $expected ): void {
		// Arrange. The data provider gives the stored text.

		// Act.
		$text = ValueRenderer::plain( $type, $stored );

		// Assert.
		$this->assertSame( $expected, $text );
	}

	/**
	 * Gives stored text and the plain text for it.
	 *
	 * @return array<string, array{0: Type, 1: string, 2: string}>
	 */
	public static function plainTexts(): array {
		return array(
			'a list'                    => array( Type::FormattedText, '<ul><li>One</li><li>Two</li></ul>', 'One Two' ),
			'two paragraphs'            => array( Type::FormattedText, "<p>A</p>\n<p>B</p>", 'A B' ),
			'a line break'              => array( Type::FormattedText, 'A<br>B', 'A B' ),
			'an entity'                 => array( Type::FormattedText, 'Tom &amp; Jo', 'Tom & Jo' ),
			'tags are removed'          => array( Type::FormattedText, '<strong>Bold</strong> and <a href="https://example.com">link</a>', 'Bold and link' ),
			'short text stays as typed' => array( Type::ShortText, 'A & B <i>', 'A & B <i>' ),
			'a whole number'            => array( Type::WholeNumber, '42', '42' ),
			'a range'                   => array( Type::NumberRange, '[8,10]', '8–10' ),
			'a range with equal ends'   => array( Type::NumberRange, '[10,10]', '10' ),
			'an email'                  => array( Type::Email, 'office@example.com', 'office@example.com' ),
		);
	}

	// endregion plain

	// region where it works

	/**
	 * When the shortcode stands in post content, a text widget, a block widget or a product description, it should show the value.
	 *
	 * Method under test: {@see ValueShortcode::handle()}
	 *
	 * @param non-empty-string $filter The WordPress filter that prepares that content.
	 */
	#[DataProvider( 'places' )]
	public function test_the_shortcode_works_where_wordpress_runs_shortcodes( string $filter ): void {
		$this->assertShortcodeRunsInFilter( $filter );
	}

	/**
	 * When the shortcode stands in a product's short description, it should show the value.
	 *
	 * WooCommerce is what attaches the content filters to that hook, so this needs it active.
	 *
	 * Method under test: {@see ValueShortcode::handle()}
	 */
	#[Group( 'woocommerce' )]
	public function test_the_shortcode_works_in_a_product_short_description(): void {
		$this->assertShortcodeRunsInFilter( 'woocommerce_short_description' );
	}

	/**
	 * Checks that a filter turns the shortcode into the value.
	 *
	 * @param non-empty-string $filter The WordPress filter that prepares that content.
	 */
	private function assertShortcodeRunsInFilter( string $filter ): void {
		// Arrange.
		$this->save( 'prep-hours', Type::WholeNumber, '10' );

		// Act.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The test runs WordPress's own filters.
		$html = apply_filters( $filter, 'We need [reusable_value name="prep-hours" range_below="2"] hours.' );

		// Assert.
		$this->assertStringContainsString( 'We need 8–10 hours.', (string) $html );
		$this->assertStringNotContainsString( 'reusable_value', (string) $html );
	}

	/**
	 * Gives the filters that prepare content in each place.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function places(): array {
		return array(
			'post content'   => array( 'the_content' ),
			'a text widget'  => array( 'widget_text_content' ),
			'a block widget' => array( 'widget_block_content' ),
		);
	}

	/**
	 * Probe: when a legacy text widget (no visual editor) holds the shortcode, record whether the value shows.
	 *
	 * Core runs do_shortcode() itself for legacy instances, so the value shows. If a future core stops doing that,
	 * this test fails and the spec and help must say that old-style text widgets don't work.
	 *
	 * Method under test: {@see ValueShortcode::handle()}
	 */
	public function test_probe_a_legacy_text_widget_shows_the_value(): void {
		// Arrange.
		$this->save( 'prep-hours', Type::WholeNumber, '10' );
		$args = array(
			'before_widget' => '',
			'after_widget'  => '',
			'before_title'  => '',
			'after_title'   => '',
		);

		// Act.
		ob_start();
		the_widget(
			'WP_Widget_Text',
			array(
				'title'  => '',
				'text'   => 'We need [reusable_value name="prep-hours"] hours.',
				'filter' => false,
			),
			$args
		);
		$html = (string) ob_get_clean();

		// Assert.
		$this->assertStringContainsString( 'We need 10 hours.', $html );
	}

	// endregion where it works

	// region warning

	/**
	 * When a message is shown to people who may not manage values, the warning should be empty, and to managers it should be escaped.
	 *
	 * Method under test: {@see Warning::html()}
	 */
	public function test_a_warning_is_for_managers_only_and_escapes_its_message(): void {
		// Arrange.
		$message = 'Value <b>[x]</b> & more';

		// Act.
		$visitor = Warning::html( $message );
		$this->asManager();
		$manager = Warning::html( $message );

		// Assert.
		$this->assertSame( '', $visitor );
		$this->assertSame( '<span class="reusable-values-warning" role="note">Value &lt;b&gt;&#x5B;x&#x5D;&lt;/b&gt; &amp; more</span>', $manager );
	}

	// endregion warning

	/**
	 * Registers a shortcode that shows a marker when it runs.
	 *
	 * @param non-empty-string $tag The shortcode's tag.
	 */
	private function probe( string $tag ): void {
		add_shortcode(
			$tag,
			static function (): string {
				return 'PROBE-RAN';
			}
		);
		$this->probes[] = $tag;
	}

	/**
	 * Gives what the registered shortcode callback returns, before do_shortcode() restores any square brackets.
	 *
	 * @param array<string,string> $atts The attributes, including the name.
	 */
	private function outputOf( array $atts ): string {
		global $shortcode_tags;
		$this->assertIsCallable( $shortcode_tags['reusable_value'] );

		return (string) call_user_func( $shortcode_tags['reusable_value'], $atts, null, 'reusable_value' );
	}

	/**
	 * Creates a value.
	 *
	 * @param string              $name   The name.
	 * @param Type                $type   The type.
	 * @param string|list<string> $input  The text as typed.
	 * @param array<string,int>   $limits The limits.
	 */
	private function save( string $name, Type $type, string|array $input, array $limits = array() ): void {
		$draft   = new Draft( $name, $type, $input, Limits::fromArray( $type, $limits ), 'Label', 'Description.' );
		$outcome = Plugin::store()->create( $draft, $this->actor );
		$this->assertTrue( $outcome->saved, 'The test value was not saved: ' . wp_json_encode( array_keys( $outcome->errors ) ) );
	}
}
