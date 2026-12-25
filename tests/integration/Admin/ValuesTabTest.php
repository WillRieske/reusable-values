<?php
/**
 * Tests for the Values tab: the list, and adding, editing and deleting a value.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\Admin\ValuesTab;
use ReusableValues\ChangeLog;
use ReusableValues\Core\ChangeType;
use ReusableValues\Core\Type;
use ReusableValues\Messages;
use ReusableValues\Plugin;
use ReusableValues\Store\Db;
use ReusableValues\Store\History;
use ReusableValues\Store\HistoryQuery;
use ReusableValues\Store\ItemKey;
use ReusableValues\Tests\Integration\Registry\RegistersValues;

// The tests change a value's row directly, as another plugin could.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Posts the forms and reads the HTML the tab prints.
 */
final class ValuesTabTest extends AdminTestCase {

	use RegistersValues;

	/**
	 * The history, to read what was recorded.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * Signs in a manager and builds a history reader.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->asManager();
		$this->history = new History( new Db( $wpdb ), new ChangeLog() );
	}

	// region handle: permission and token

	/**
	 * When a visitor posts the add form, handle should stop the request and add nothing.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_post_without_permission_is_stopped(): void {
		// Arrange.
		$this->asVisitor();
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_value'       => '555 0100',
				'rv_label'       => 'Phone',
				'rv_description' => 'The phone number.',
			)
		);

		// Act & Assert.
		try {
			$this->open( array(), $post );
			$this->fail( 'The request was not stopped.' );
		} catch ( DieException ) {
			$this->assertNull( Plugin::store()->find( 'phone' ) );
		}
	}

	/**
	 * When the one-time token is missing or wrong, handle should stop the request and change nothing.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 *
	 * @param string|null $token The token to send, or null to send none.
	 */
	#[DataProvider( 'provide_bad_tokens' )]
	public function test_a_post_with_a_bad_token_changes_nothing( ?string $token ): void {
		// Arrange.
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_value'       => '555 0100',
				'rv_label'       => 'Phone',
				'rv_description' => 'The phone number.',
			)
		);
		unset( $post['_wpnonce'] );
		if ( null !== $token ) {
			$post['_wpnonce'] = $token;
		}

		// Act & Assert.
		try {
			$this->open( array(), $post );
			$this->fail( 'The request was not stopped.' );
		} catch ( DieException ) {
			$this->assertNull( Plugin::store()->find( 'phone' ) );
			$this->assertSame( array(), $this->history->page( new HistoryQuery(), 10 ) );
		}
	}

	/**
	 * A token for another action should not work for this one.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_token_made_for_another_action_is_refused(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$post                                      = $this->form( 'delete', array( 'rv_name' => 'phone' ) );
		$post[ ValuesTab::nonceField( 'delete' ) ] = wp_create_nonce( 'reusable-values-add' );
		$post['rv_version']                        = (string) $this->history->latestId( ItemKey::value( 'phone' ) );

		// Act & Assert.
		$this->expectException( DieException::class );
		$this->open( array(), $post );
	}

	/**
	 * When the delete or edit form is posted with a wrong token, handle should stop the request and leave the value alone.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 *
	 * @param string $action The action.
	 */
	#[DataProvider( 'provide_changing_actions' )]
	public function test_a_delete_or_edit_with_a_bad_token_changes_nothing( string $action ): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$post                                     = $this->form(
			$action,
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_version'     => (string) $this->history->latestId( ItemKey::value( 'phone' ) ),
				'rv_value'       => '555 0199',
				'rv_label'       => 'Phone',
				'rv_description' => 'A description.',
			)
		);
		$post[ ValuesTab::nonceField( $action ) ] = 'badtoken123';

		// Act & Assert.
		try {
			$this->open( array( 'edit' => 'phone' ), $post );
			$this->fail( 'The request was not stopped.' );
		} catch ( DieException ) {
			$this->assertSame( '555 0100', Plugin::store()->find( 'phone' )?->value );
		}
	}

	/**
	 * When the edit page is shown, its form and its delete window should carry differently named tokens, and no id should repeat.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_edit_page_has_no_repeated_id_for_its_tokens(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );

		// Act.
		$html = $this->open( array( 'edit' => 'phone' ) );
		$path = $this->xpath( $html );

		// Assert.
		$this->assertSame( 1, $this->countAt( $path, '//input[@name="_wpnonce"]' ) );
		$this->assertSame( 1, $this->countAt( $path, '//input[@name="rv_delete_nonce"]' ) );
		$this->assertSame( 1, preg_match_all( '/id="_wpnonce"/', $html ), 'The id of the form\'s token appears once.' );
		$this->assertSame( 1, $this->countAt( $path, '//dialog[@id="rv-delete-dialog"]//input[@name="rv_delete_nonce"]' ) );
	}

	/**
	 * When a delete is posted with the token in the field the edit form uses, handle should stop the request.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_delete_needs_the_delete_token_field(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$post             = $this->form(
			'delete',
			array(
				'rv_name'    => 'phone',
				'rv_version' => (string) $this->history->latestId( ItemKey::value( 'phone' ) ),
			)
		);
		$post['_wpnonce'] = $post[ ValuesTab::nonceField( 'delete' ) ];
		unset( $post[ ValuesTab::nonceField( 'delete' ) ] );

		// Act & Assert.
		try {
			$this->open( array( 'edit' => 'phone' ), $post );
			$this->fail( 'The request was not stopped.' );
		} catch ( DieException ) {
			$this->assertNotNull( Plugin::store()->find( 'phone' ) );
		}
	}

	/**
	 * When a row with a digit-only name is in the table, the list should still show it.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_list_survives_a_digit_only_name_written_directly(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'year', Type::ShortText, 'Twenty', 'Year' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'name' => '2024' ), array( 'name' => 'year' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Plugin::store()->forget();

		// Act.
		$path = $this->xpath( $this->open( array() ) );

		// Assert.
		$this->assertSame( 1, $this->countAt( $path, '//tr[@data-name="2024"]' ) );
	}

	// endregion handle: permission and token

	// region handle: add, edit and delete

	/**
	 * When a valid add form is posted, handle should create the value, record who did it, and redirect with the notice key.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_the_add_form_creates_a_value(): void {
		// Arrange.
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'processing-days',
				'rv_type'        => 'whole-number',
				'rv_value'       => ' 10 ',
				'rv_min'         => '0',
				'rv_max'         => '100',
				'rv_label'       => 'Processing days',
				'rv_description' => 'How long an order takes.',
				'rv_reason'      => 'First setup.',
			)
		);

		// Act.
		try {
			$this->open( array( 'add' => '1' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException $redirect ) {
			$url = $redirect->url;
		}

		// Assert.
		$stored = Plugin::store()->find( 'processing-days' );
		$this->assertNotNull( $stored );
		$this->assertSame( '10', $stored->value );
		$this->assertSame( '{"min":0,"max":100}', $stored->limits );
		$this->assertStringContainsString( 'notice=added', $url );
		$this->assertStringNotContainsString( 'Processing', $url, 'The address carries a key, never text.' );
		$entries = $this->history->page( new HistoryQuery( array( 'value' ), 'processing-days', array( ChangeType::Create ) ), 10 );
		$this->assertNotSame( array(), $entries );
		$this->assertSame( 'First setup.', $entries[0]->reason );
		$this->assertSame( get_current_user_id(), $entries[0]->userId );
	}

	/**
	 * When a browser posts a description with line breaks as CRLF, handle should count each break as one character, as the browser did, and store it with plain line feeds.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_description_with_crlf_breaks_is_counted_like_the_browser_counts_it(): void {
		// Arrange. A thousand characters as the browser counted them: 499 times "a" and a break, then "ab".
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_value'       => '555 0100',
				'rv_label'       => 'Phone',
				'rv_description' => str_repeat( "a\r\n", 499 ) . 'ab',
				'rv_reason'      => 'First setup.',
			)
		);

		// Act.
		try {
			$this->open( array( 'add' => '1' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException $redirect ) {
			$url = $redirect->url;
		}

		// Assert.
		$stored = Plugin::store()->find( 'phone' );
		$this->assertNotNull( $stored, 'The description is not too long.' );
		$this->assertSame( str_repeat( "a\n", 499 ) . 'ab', $stored->description );
		$this->assertStringContainsString( 'notice=added', $url );
	}

	/**
	 * When a number range is posted as two fields, handle should store it as one range.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_the_add_form_takes_a_range_as_two_fields(): void {
		// Arrange.
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'price-range',
				'rv_type'        => 'number-range',
				'rv_value'       => '8',
				'rv_value_to'    => '10',
				'rv_label'       => 'Price range',
				'rv_description' => 'The usual range.',
			)
		);

		// Act.
		try {
			$this->open( array( 'add' => '1' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException ) {
			$this->addToAssertionCount( 1 );
		}

		// Assert.
		$this->assertSame( '[8,10]', Plugin::store()->find( 'price-range' )?->value );
	}

	/**
	 * When a valid edit form is posted with the version it was opened with, handle should save and redirect.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_the_edit_form_saves_a_change(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$html = $this->open( array( 'edit' => 'phone' ) );
		$path = $this->xpath( $html );
		$post = $this->form(
			'edit',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_version'     => (string) $this->attributeAt( $path, '//input[@name="rv_version"]', 'value' ),
				'rv_value'       => '555 0199',
				'rv_max_length'  => '200',
				'rv_label'       => 'Phone',
				'rv_description' => 'A description.',
			)
		);

		// Act.
		try {
			$this->open( array( 'edit' => 'phone' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException $redirect ) {
			$url = $redirect->url;
		}

		// Assert.
		$this->assertSame( '555 0199', Plugin::store()->find( 'phone' )?->value );
		$this->assertStringContainsString( 'notice=saved', $url );
	}

	/**
	 * When the edit form is posted with nothing changed, handle should redirect with the unchanged notice and record nothing.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_an_edit_that_changes_nothing_says_so(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$before = count( $this->history->page( new HistoryQuery(), 50 ) );
		$post   = $this->form(
			'edit',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_version'     => (string) $this->history->latestId( ItemKey::value( 'phone' ) ),
				'rv_value'       => '555 0100',
				'rv_max_length'  => '200',
				'rv_label'       => 'Phone',
				'rv_description' => 'A description.',
			)
		);

		// Act.
		try {
			$this->open( array( 'edit' => 'phone' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException $redirect ) {
			$url = $redirect->url;
		}

		// Assert.
		$this->assertStringContainsString( 'notice=unchanged', $url );
		$this->assertCount( $before, $this->history->page( new HistoryQuery(), 50 ) );
	}

	/**
	 * When a delete form is posted for a value nothing uses, handle should delete it and redirect.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_the_delete_form_deletes_an_unused_value(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$post = $this->form(
			'delete',
			array(
				'rv_name'    => 'phone',
				'rv_version' => (string) $this->history->latestId( ItemKey::value( 'phone' ) ),
			)
		);

		// Act.
		try {
			$this->open( array( 'edit' => 'phone' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException $redirect ) {
			$url = $redirect->url;
		}

		// Assert.
		$this->assertNull( Plugin::store()->find( 'phone' ) );
		$this->assertStringContainsString( 'notice=deleted', $url );
		$this->assertNotSame( array(), $this->history->page( new HistoryQuery( array( 'value' ), 'phone', array( ChangeType::Delete ) ), 5 ) );
	}

	/**
	 * When the value is in use, the server should refuse the deletion even though the form was posted, and show why.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_the_server_refuses_to_delete_a_value_in_use(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->factoryPage( 'Contact', '<p>Call [reusable_value name="phone"].</p>' );
		$post = $this->form(
			'delete',
			array(
				'rv_name'    => 'phone',
				'rv_version' => (string) $this->history->latestId( ItemKey::value( 'phone' ) ),
			)
		);

		// Act.
		$html = $this->open( array( 'edit' => 'phone' ), $post );

		// Assert.
		$this->assertNotNull( Plugin::store()->find( 'phone' ) );
		$path = $this->xpath( $html );
		$this->assertStringContainsString( Messages::text( 'in_use' ), (string) $this->textAt( $path, '//*[@id="rv-error-summary"]' ) );
	}

	/**
	 * When the search for where a value is used fails, handle should keep the value, say that it is still used, and log the failure.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_failed_usage_search_keeps_the_value_and_is_logged(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$post   = $this->form(
			'delete',
			array(
				'rv_name'    => 'phone',
				'rv_version' => (string) $this->history->latestId( ItemKey::value( 'phone' ) ),
			)
		);
		$posts  = $wpdb->posts;
		$refuse = static function ( mixed $query ) use ( $posts ): mixed {
			if ( is_string( $query ) && str_contains( $query, 'post_content LIKE' ) && str_contains( $query, '`' . $posts . '`' ) ) {
				return 'SELECT * FROM rv_no_such_table';
			}
			return $query;
		};
		add_filter( 'query', $refuse );

		// Act.
		$events = array();
		try {
			$html = $this->loggedEvents( fn(): string => $this->open( array( 'edit' => 'phone' ), $post ), $events );
		} finally {
			remove_filter( 'query', $refuse );
		}

		// Assert.
		$this->assertNotNull( Plugin::store()->find( 'phone' ), 'A deletion is never allowed on a failed search.' );
		$this->assertStringContainsString( Messages::text( 'in_use' ), (string) $this->textAt( $this->xpath( $html ), '//*[@id="rv-error-summary"]' ) );
		$this->assertSame( array( 'usage_failed' ), array_column( $events, 'event' ) );
	}

	/**
	 * When the value is required by code, the server should refuse to delete it.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_the_server_refuses_to_delete_a_required_value(): void {
		// Arrange.
		$this->requireValue( 'processing-days' );
		$post = $this->form(
			'delete',
			array(
				'rv_name'    => 'processing-days',
				'rv_version' => (string) $this->history->latestId( ItemKey::value( 'processing-days' ) ),
			)
		);

		// Act.
		$html = $this->open( array( 'edit' => 'processing-days' ), $post );

		// Assert.
		$this->assertNotNull( Plugin::store()->find( 'processing-days' ) );
		$this->assertStringContainsString( Messages::text( 'required' ), (string) $this->textAt( $this->xpath( $html ), '//*[@id="rv-error-summary"]' ) );
	}

	/**
	 * When an action the tab does not know is posted, handle should ignore it.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_an_unknown_action_is_ignored(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );

		// Act.
		$html = $this->open( array(), $this->form( 'explode', array( 'rv_name' => 'phone' ) ) );

		// Assert.
		$this->assertNotNull( Plugin::store()->find( 'phone' ) );
		$this->assertStringContainsString( 'Phone', $html );
	}

	// endregion handle: add, edit and delete

	// region refusals

	/**
	 * When the add form is refused, render should show the message in the field's error element, tied to the field, and keep what was typed.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 *
	 * @param array<string,string> $fields The fields that differ from a valid form.
	 * @param string               $field  The field's id, without `rv-`.
	 * @param string               $code   The message code.
	 * @param string               $kept   The typed text that must still be in the field.
	 */
	#[DataProvider( 'provide_refusals' )]
	public function test_a_refusal_is_shown_at_its_field( array $fields, string $field, string $code, string $kept ): void {
		// Arrange.
		$this->createValue( 'taken', Type::ShortText, 'x', 'Taken' );
		$valid = array(
			'rv_name'        => 'phone',
			'rv_type'        => 'short-text',
			'rv_value'       => '555 0100',
			'rv_label'       => 'Phone',
			'rv_description' => 'The phone number.',
		);

		// Act.
		$html = $this->open( array( 'add' => '1' ), $this->form( 'add', array_merge( $valid, $fields ) ) );

		// Assert.
		$path = $this->xpath( $html );
		if ( 'taken' !== ( $fields['rv_name'] ?? '' ) ) {
			$this->assertNull( Plugin::store()->find( (string) ( $fields['rv_name'] ?? 'phone' ) ) );
		}
		$this->assertStringContainsString( Messages::text( $code ), (string) $this->textAt( $path, '//*[@id="rv-' . $field . '-error"]' ) );
		$this->assertSame( 'true', $this->attributeAt( $path, '//*[@id="rv-' . $field . '"]', 'aria-invalid' ) );
		$this->assertStringContainsString( 'rv-' . $field . '-error', (string) $this->attributeAt( $path, '//*[@id="rv-' . $field . '"]', 'aria-describedby' ) );
		$this->assertSame( 'alert', $this->attributeAt( $path, '//*[@id="rv-error-summary"]', 'role' ) );
		$this->assertSame( 1, $this->countAt( $path, '//*[@id="rv-error-summary"]//a[@href="#rv-' . $field . '"]' ) );
		if ( '' !== $kept ) {
			$this->assertSame( $kept, $this->attributeAt( $path, '//*[@id="rv-' . $field . '"]', 'value' ) );
		}
	}

	/**
	 * When a refusal is shown, the form should keep the other fields as they were typed.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_refusal_keeps_the_other_fields(): void {
		// Arrange.
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_value'       => "two\nlines",
				'rv_label'       => 'My phone',
				'rv_description' => 'The phone number.',
				'rv_reason'      => 'Because.',
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'add' => '1' ), $post ) );

		// Assert.
		$this->assertSame( 'phone', $this->attributeAt( $path, '//*[@id="rv-name"]', 'value' ) );
		$this->assertSame( 'My phone', $this->attributeAt( $path, '//*[@id="rv-label"]', 'value' ) );
		$this->assertSame( 'The phone number.', $this->textAt( $path, '//*[@id="rv-description"]' ) );
		$this->assertSame( 'Because.', $this->attributeAt( $path, '//*[@id="rv-reason"]', 'value' ) );
	}

	/**
	 * When the limits are wrong, the form should show the limits message under the limits and throw nothing.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 *
	 * @param array<string,string> $fields The limit fields.
	 * @param string               $code   The message code.
	 */
	#[DataProvider( 'provide_bad_limits' )]
	public function test_bad_limits_are_shown_under_the_limits( array $fields, string $code ): void {
		// Arrange.
		$post = $this->form(
			'add',
			array_merge(
				array(
					'rv_name'        => 'processing-days',
					'rv_type'        => 'whole-number',
					'rv_value'       => '10',
					'rv_label'       => 'Processing days',
					'rv_description' => 'How long an order takes.',
				),
				$fields
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'add' => '1' ), $post ) );

		// Assert.
		$this->assertNull( Plugin::store()->find( 'processing-days' ) );
		$this->assertStringContainsString( Messages::text( $code ), (string) $this->textAt( $path, '//*[@id="rv-limits-error"]' ) );
		$this->assertStringContainsString( 'rv-limits-error', (string) $this->attributeAt( $path, '//*[@id="rv-min"]', 'aria-describedby' ) );
	}

	/**
	 * When the text limit is zero or not a number, the form should show the invalid limits message.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 *
	 * @param string $length The posted maximum length.
	 */
	#[DataProvider( 'provide_bad_lengths' )]
	public function test_a_bad_maximum_length_is_shown_under_the_limits( string $length ): void {
		// Arrange.
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_value'       => '555 0100',
				'rv_max_length'  => $length,
				'rv_label'       => 'Phone',
				'rv_description' => 'The phone number.',
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'add' => '1' ), $post ) );

		// Assert.
		$this->assertStringContainsString( Messages::text( 'limits_invalid' ), (string) $this->textAt( $path, '//*[@id="rv-limits-error"]' ) );
	}

	/**
	 * When a create would make a value contain itself through another, the form should list the names in order.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_loop_on_create_shows_the_names_in_order(): void {
		// Arrange.
		$this->createValue( 'b', Type::FormattedText, '<p>See [reusable_value name="a"].</p>', 'B' );
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'a',
				'rv_type'        => 'formatted-text',
				'rv_value'       => '<p>See [reusable_value name="b"].</p>',
				'rv_label'       => 'A',
				'rv_description' => 'The first.',
			)
		);

		// Act.
		$path = $this->xpath(
			$this->open(
				array(
					'add'  => '1',
					'type' => 'formatted-text',
				),
				$post
			)
		);

		// Assert.
		$this->assertNull( Plugin::store()->find( 'a' ) );
		$this->assertSame( Messages::text( 'loop', array( 'names' => 'a → b → a' ) ), $this->textAt( $path, '//*[@id="rv-value-error"]' ) );
	}

	/**
	 * When an update would make a value contain itself, the form should list the names in order.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_loop_on_update_shows_the_names_in_order(): void {
		// Arrange.
		$this->createValue( 'a', Type::FormattedText, '<p>Plain.</p>', 'A' );
		$this->createValue( 'b', Type::FormattedText, '<p>See [reusable_value name="a"].</p>', 'B' );
		$post = $this->form(
			'edit',
			array(
				'rv_name'        => 'a',
				'rv_type'        => 'formatted-text',
				'rv_version'     => (string) $this->history->latestId( ItemKey::value( 'a' ) ),
				'rv_value'       => '<p>See [reusable_value name="b"].</p>',
				'rv_max_length'  => '10000',
				'rv_label'       => 'A',
				'rv_description' => 'A description.',
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'a' ), $post ) );

		// Assert.
		$this->assertSame( Messages::text( 'loop', array( 'names' => 'a → b → a' ) ), $this->textAt( $path, '//*[@id="rv-value-error"]' ) );
		$this->assertSame( '<p>Plain.</p>', Plugin::store()->find( 'a' )?->value );
	}

	/**
	 * When formatted text loses disallowed HTML, the form should show the cleaned text and say what to do.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_removed_html_is_shown_cleaned(): void {
		// Arrange.
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'intro',
				'rv_type'        => 'formatted-text',
				'rv_value'       => '<p>Hello <script>alert(1)</script><strong>there</strong></p>',
				'rv_label'       => 'Intro',
				'rv_description' => 'The introduction.',
			)
		);

		// Act.
		$html = $this->open(
			array(
				'add'  => '1',
				'type' => 'formatted-text',
			),
			$post
		);

		// Assert.
		$this->assertNull( Plugin::store()->find( 'intro' ) );
		$this->assertStringContainsString( Messages::text( 'html_removed' ), (string) $this->textAt( $this->xpath( $html ), '//*[@id="rv-value-error"]' ) );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertMatchesRegularExpression( '#<textarea[^>]*id="rv-value"[^>]*>[^<]*<p>Hello[^<]*<strong>there#', $html );
	}

	/**
	 * When an edit is refused for a wrong value, the form should carry the version it was opened with.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_refused_edit_keeps_the_version_it_was_opened_with(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$version = (string) $this->history->latestId( ItemKey::value( 'phone' ) );
		$post    = $this->form(
			'edit',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_version'     => $version,
				'rv_value'       => "two\nlines",
				'rv_max_length'  => '200',
				'rv_label'       => 'Phone',
				'rv_description' => 'A description.',
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'phone' ), $post ) );

		// Assert.
		$this->assertSame( $version, $this->attributeAt( $path, '//input[@name="rv_version"]', 'value' ) );
		$this->assertStringContainsString( Messages::text( 'one_line' ), (string) $this->textAt( $path, '//*[@id="rv-value-error"]' ) );
	}

	// endregion refusals

	// region conflicts

	/**
	 * When someone else saved a value after the form was opened, the form should show the stored text only under the fields that differ.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_conflict_shows_the_stored_text_only_where_it_differs(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$opened = (int) $this->history->latestId( ItemKey::value( 'phone' ) );
		$this->createOtherEdit( 'phone', '555 0111' );
		$latest = $this->history->latestId( ItemKey::value( 'phone' ) );
		$post   = $this->form(
			'edit',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_version'     => (string) $opened,
				'rv_value'       => '555 0199',
				'rv_max_length'  => '200',
				'rv_label'       => 'Phone',
				'rv_description' => 'A description.',
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'phone' ), $post ) );

		// Assert.
		$this->assertSame( '555 0199', $this->attributeAt( $path, '//*[@id="rv-value"]', 'value' ), 'The typed text stays in the field.' );
		$this->assertSame( 1, $this->countAt( $path, '//*[contains(@class,"rv-stored")]' ) );
		$this->assertStringContainsString( '555 0111', (string) $this->textAt( $path, '//*[@data-stored-for="value"]' ) );
		$this->assertStringContainsString( 'Someone else saved this field. Saving now replaces it.', (string) $this->textAt( $path, '//*[@data-stored-for="value"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//*[@data-stored-for="label"]' ) );
		$this->assertSame( (string) $latest, $this->attributeAt( $path, '//input[@name="rv_version"]', 'value' ), 'The form carries the new version.' );
		$this->assertStringContainsString( Messages::text( 'changed_since' ), (string) $this->textAt( $path, '//*[@id="rv-error-summary"]' ) );
	}

	/**
	 * When a conflict is shown, the form should trim the fields with the one rule of the browser and the store, so that a no-break space around unchanged text is not a difference.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_conflict_trims_fields_with_the_one_rule(): void {
		// Arrange.
		$nb = "\xc2\xa0";
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone', array( 'max_length' => 80 ), 'A description.' );
		$opened = (int) $this->history->latestId( ItemKey::value( 'phone' ) );
		$this->createOtherEdit( 'phone', '555 0111' );
		$post = $this->form(
			'edit',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_version'     => (string) $opened,
				'rv_value'       => '555 0199',
				'rv_max_length'  => $nb . '80' . $nb,
				'rv_label'       => $nb . 'Phone' . $nb,
				'rv_description' => $nb . 'A description.' . $nb,
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'phone' ), $post ) );

		// Assert.
		$this->assertSame( 1, $this->countAt( $path, '//*[contains(@class,"rv-stored")]' ), 'Only the value differs.' );
		$this->assertSame( 1, $this->countAt( $path, '//*[@data-stored-for="value"]' ) );
	}

	/**
	 * When another save lands right after the row was read, the form should carry the version of the value it shows, so that saving it reports a conflict.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_save_that_lands_after_the_row_was_read_does_not_change_the_forms_version(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$shown = (string) $this->history->latestId( ItemKey::value( 'phone' ) );
		$state = array(
			'armed' => false,
			'done'  => false,
		);
		$hook  = function ( string $sql ) use ( &$state ): string {
			if ( $state['done'] ) {
				return $sql;
			}
			if ( $state['armed'] ) {
				$state['done'] = true; // Before the edit, which runs queries of its own.
				$this->createOtherEdit( 'phone', '555 0111' );
				return $sql;
			}
			if ( str_contains( $sql, 'SELECT * FROM' ) && str_contains( $sql, 'reusable_values`' ) && str_contains( $sql, "'phone'" ) ) {
				$state['armed'] = true;
			}
			return $sql;
		};
		add_filter( 'query', $hook );

		// Act.
		try {
			$path = $this->xpath( $this->open( array( 'edit' => 'phone' ) ) );
		} finally {
			remove_filter( 'query', $hook );
		}

		// Assert.
		$this->assertTrue( $state['done'], 'The other save landed after the row was read.' );
		$this->assertSame( '555 0100', $this->attributeAt( $path, '//*[@id="rv-value"]', 'value' ) );
		$this->assertSame( $shown, $this->attributeAt( $path, '//input[@name="rv_version"]', 'value' ), 'The version is the one of the value shown.' );
	}

	/**
	 * When someone else changed the markup of a formatted value, the form should show the stored text with its tags, escaped.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_conflict_on_formatted_text_shows_the_stored_markup(): void {
		// Arrange.
		$this->createValue( 'intro', Type::FormattedText, '<p>Hello</p>', 'Intro', array( 'max_length' => 500 ) );
		$opened  = (int) $this->history->latestId( ItemKey::value( 'intro' ) );
		$current = Plugin::store()->find( 'intro' );
		$this->assertNotNull( $current );
		$outcome = Plugin::store()->update(
			new \ReusableValues\Store\Draft( 'intro', Type::FormattedText, '<p>Hello <strong>there</strong></p>', $current->limitsOrNull() ?? \ReusableValues\Core\Limits::fromArray( Type::FormattedText, array() ), $current->label, $current->description ),
			$current->version,
			\ReusableValues\Store\Actor::system( \ReusableValues\Core\Route::Admin )
		);
		$this->assertTrue( $outcome->changed );
		$post = $this->form(
			'edit',
			array(
				'rv_name'        => 'intro',
				'rv_type'        => 'formatted-text',
				'rv_version'     => (string) $opened,
				'rv_value'       => '<p>Hello world</p>',
				'rv_max_length'  => '500',
				'rv_label'       => 'Intro',
				'rv_description' => 'A description.',
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'intro' ), $post ) );

		// Assert.
		$this->assertStringContainsString( '<p>Hello <strong>there</strong></p>', (string) $this->textAt( $path, '//*[@data-stored-for="value"]//code' ) );
	}

	/**
	 * When another person changed the label and the limits, the form should show both stored texts.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_conflict_shows_each_differing_field(): void {
		// Arrange.
		$this->createValue( 'processing-days', Type::WholeNumber, '10', 'Processing days', array( 'max' => 100 ) );
		$opened = (int) $this->history->latestId( ItemKey::value( 'processing-days' ) );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'label' => 'Days to process' ), array( 'name' => 'processing-days' ) );
		Plugin::store()->forget();
		$post = $this->form(
			'edit',
			array(
				'rv_name'        => 'processing-days',
				'rv_type'        => 'whole-number',
				'rv_version'     => (string) $opened,
				'rv_value'       => '10',
				'rv_max'         => '100',
				'rv_label'       => 'Processing days',
				'rv_description' => 'A description.',
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'processing-days' ), $post ) );

		// Assert.
		$this->assertStringContainsString( 'Days to process', (string) $this->textAt( $path, '//*[@data-stored-for="label"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//*[@data-stored-for="value"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//*[@data-stored-for="limits"]' ) );
	}

	// endregion conflicts

	// region required values

	/**
	 * When a required value's edit form is shown, it should have no limits inputs, and say why they cannot be edited.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_required_value_shows_no_limits_inputs(): void {
		// Arrange.
		$this->requireValue( 'processing-days' );

		// Act.
		$html = $this->open( array( 'edit' => 'processing-days' ) );

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( 0, $this->countAt( $path, '//*[@id="rv-min" or @id="rv-max" or @id="rv-max-length"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//*[@id="rv-label" or @id="rv-description"]' ) );
		$this->assertStringContainsString( 'Processing days', $html );
		$this->assertStringContainsString( 'Plugin code sets these', $html );
		$this->assertSame( '1', $this->attributeAt( $path, '//form[@id="rv-form"]', 'data-required' ) );
		$this->assertStringContainsString( 'Delete is disabled. Plugin code depends on this value.', $html );
	}

	/**
	 * When limits are posted for a required value, they should be ignored, and the registered limits should judge the value.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_posted_limits_of_a_required_value_are_ignored(): void {
		// Arrange.
		$this->requireValue( 'processing-days' );
		$post = $this->form(
			'edit',
			array(
				'rv_name'        => 'processing-days',
				'rv_type'        => 'whole-number',
				'rv_version'     => (string) $this->history->latestId( ItemKey::value( 'processing-days' ) ),
				'rv_value'       => '50',
				'rv_min'         => '60',
				'rv_max'         => '70',
				'rv_label'       => 'Hacked',
				'rv_description' => 'Hacked.',
			)
		);

		// Act.
		try {
			$this->open( array( 'edit' => 'processing-days' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException ) {
			$this->addToAssertionCount( 1 );
		}

		// Assert.
		$stored = Plugin::store()->find( 'processing-days' );
		$this->assertNotNull( $stored );
		$this->assertSame( '50', $stored->value );
		$this->assertSame( '{"min":0,"max":100}', $stored->limits );
		$this->assertSame( 'Processing days', $stored->label );
	}

	/**
	 * When a required value is posted outside the registered limits, the form should show the message for those limits.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_required_value_is_judged_by_the_registered_limits(): void {
		// Arrange.
		$this->requireValue( 'processing-days' );
		$post = $this->form(
			'edit',
			array(
				'rv_name'    => 'processing-days',
				'rv_type'    => 'whole-number',
				'rv_version' => (string) $this->history->latestId( ItemKey::value( 'processing-days' ) ),
				'rv_value'   => '150',
			)
		);

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'processing-days' ), $post ) );

		// Assert.
		$this->assertSame(
			Messages::text(
				'number_between',
				array(
					'min' => 0,
					'max' => 100,
				)
			),
			$this->textAt( $path, '//*[@id="rv-value-error"]' )
		);
		$this->assertSame( '10', Plugin::store()->find( 'processing-days' )?->value );
	}

	// endregion required values

	// region add form

	/**
	 * When the add form is opened with no type, render should show only the name and the type with a Show fields button, and no editor.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_add_form_first_shows_only_name_and_type(): void {
		// Arrange & Act.
		$html = $this->open( array( 'add' => '1' ) );

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( 1, $this->countAt( $path, '//input[@id="rv-name"]' ) );
		$this->assertSame( 1, $this->countAt( $path, '//select[@id="rv-type"]' ) );
		$this->assertSame( 6, $this->countAt( $path, '//select[@id="rv-type"]/option[@value!=""]' ) );
		$this->assertSame( 1, $this->countAt( $path, '//button[normalize-space()="Show fields"] | //input[@value="Show fields"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//*[@id="rv-value" or @id="rv-label" or @id="rv-min"]' ) );
		$this->assertStringNotContainsString( 'wp-editor-wrap', $html );
		$this->assertSame( 0, $this->countAt( $path, '//select[@id="rv-type"][@onchange]' ), 'A change handler would submit the form while the arrow keys move through the list.' );
		$this->assertStringNotContainsString( 'onchange', $html );
		$this->assertSame( 'get', strtolower( (string) $this->attributeAt( $path, '//form[@id="rv-type-form"]', 'method' ) ) );
	}

	/**
	 * When the add form is shown, each required field should have an asterisk and say so to screen readers, and the optional ones should not.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 *
	 * @param string            $type     The type in the address, or an empty text for the first step.
	 * @param array<int,string> $required The ids of the required inputs.
	 * @param array<int,string> $optional The ids of the optional inputs.
	 */
	#[DataProvider( 'provide_required_fields' )]
	public function test_the_add_form_marks_the_required_fields( string $type, array $required, array $optional ): void {
		// Arrange & Act.
		$html = $this->open(
			array_filter(
				array(
					'add'  => '1',
					'type' => $type,
				)
			)
		);

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( 'Fields marked * are required.', $this->textAt( $path, '//*[contains(@class,"rv-required-key")]' ) );
		foreach ( $required as $id ) {
			$this->assertSame( 1, $this->countAt( $path, '//tr[.//*[@id="' . $id . '"]]/th//span[@class="rv-required"][@aria-hidden="true"][text()="*"]' ), $id );
			$this->assertSame( 'true', $this->attributeAt( $path, '//*[@id="' . $id . '"]', 'aria-required' ), $id );
		}
		foreach ( $optional as $id ) {
			$this->assertSame( 0, $this->countAt( $path, '//tr[.//*[@id="' . $id . '"]]/th//span[@class="rv-required"]' ), $id );
			$this->assertSame( 0, $this->countAt( $path, '//*[@id="' . $id . '"][@aria-required]' ), $id );
		}
	}

	/**
	 * Gives each form with its required and optional inputs.
	 *
	 * @return array<string,array{string,array<int,string>,array<int,string>}>
	 */
	public static function provide_required_fields(): array {
		return array(
			'first step'     => array( '', array( 'rv-name' ), array( 'rv-type' ) ),
			'whole number'   => array( 'whole-number', array( 'rv-name', 'rv-value', 'rv-label', 'rv-description' ), array( 'rv-min', 'rv-max', 'rv-reason' ) ),
			'number range'   => array( 'number-range', array( 'rv-name', 'rv-value', 'rv-value-to', 'rv-label', 'rv-description' ), array( 'rv-min', 'rv-reason' ) ),
			'formatted text' => array( 'formatted-text', array( 'rv-name', 'rv-label', 'rv-description' ), array( 'rv-max-length', 'rv-reason' ) ),
		);
	}

	/**
	 * When the value is formatted text, its label should say that it is required, because the editor takes no attribute for it.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_formatted_editor_is_marked_as_required(): void {
		// Arrange & Act.
		$html = $this->open(
			array(
				'add'  => '1',
				'type' => 'formatted-text',
			)
		);

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( 1, $this->countAt( $path, '//tr[.//*[@id="rv-value"]]/th//span[@class="rv-required"]' ) );
		$this->assertSame( 'Value (required)', $this->textAt( $path, '//label[@for="rv-value"]' ) );
	}

	/**
	 * When a value is edited, its value, label and description should be marked as required.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_edit_form_marks_the_required_fields(): void {
		// Arrange.
		$this->createValue( 'processing-days', Type::WholeNumber, '10', 'Processing days' );

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'processing-days' ) ) );

		// Assert.
		$this->assertSame( 3, $this->countAt( $path, '//th//span[@class="rv-required"]' ) );
		$this->assertSame( 'true', $this->attributeAt( $path, '//*[@id="rv-value"]', 'aria-required' ) );
	}

	/**
	 * When plugin code requires the value being edited, only the value should be marked, because the code sets the rest.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_edit_form_of_a_required_value_marks_only_the_value(): void {
		// Arrange.
		$this->requireValue( 'processing-days' );

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'processing-days' ) ) );

		// Assert.
		$this->assertSame( 1, $this->countAt( $path, '//th//span[@class="rv-required"]' ) );
		$this->assertSame( 'true', $this->attributeAt( $path, '//*[@id="rv-value"]', 'aria-required' ) );
	}

	/**
	 * When the add form is opened with the formatted type, render should print one editor and no field of another type.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_formatted_add_form_prints_one_editor(): void {
		// Arrange & Act.
		$html = $this->open(
			array(
				'add'  => '1',
				'type' => 'formatted-text',
			)
		);

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( 1, substr_count( $html, 'wp-editor-wrap' ) );
		$this->assertSame( 1, $this->countAt( $path, '//textarea[@id="rv-value"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//*[@id="rv-value-to" or @id="rv-min" or @id="rv-max"]' ) );
		$this->assertSame( 1, $this->countAt( $path, '//*[@id="rv-max-length"]' ) );
		$this->assertSame( 'formatted-text', $this->attributeAt( $path, '//input[@name="rv_type"]', 'value' ) );
	}

	/**
	 * When the add form is opened for each type, render should show that type's value inputs.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 *
	 * @param string $type     The type's slug.
	 * @param string $query    An XPath that must find one node.
	 * @param string $absent   An XPath that must find none.
	 */
	#[DataProvider( 'provide_type_inputs' )]
	public function test_the_add_form_shows_the_inputs_of_its_type( string $type, string $query, string $absent ): void {
		// Arrange & Act.
		$path = $this->xpath(
			$this->open(
				array(
					'add'  => '1',
					'type' => $type,
				)
			)
		);

		// Assert.
		$this->assertSame( 1, $this->countAt( $path, $query ) );
		$this->assertSame( 0, $this->countAt( $path, $absent ) );
	}

	/**
	 * When the type is unknown, the add form should go back to the first step.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_an_unknown_type_goes_back_to_the_first_step(): void {
		// Arrange & Act.
		$path = $this->xpath(
			$this->open(
				array(
					'add'  => '1',
					'type' => 'banana',
				)
			)
		);

		// Assert.
		$this->assertSame( 0, $this->countAt( $path, '//*[@id="rv-value"]' ) );
		$this->assertSame( 1, $this->countAt( $path, '//select[@id="rv-type"]' ) );
	}

	/**
	 * When the formatted editor is configured, its toolbar should hold only bold, italic, link and the two lists, and the other editors keep theirs.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_editor_toolbar_is_limited(): void {
		// Arrange & Act.
		$this->open(
			array(
				'add'  => '1',
				'type' => 'formatted-text',
			)
		);
		$ours   = apply_filters( 'teeny_mce_buttons', array( 'bold', 'strikethrough', 'underline', 'blockquote' ), 'rv-value' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		$others = apply_filters( 'teeny_mce_buttons', array( 'bold', 'strikethrough' ), 'content' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.

		// Assert.
		$this->assertSame( array( 'bold', 'italic', 'link', 'bullist', 'numlist' ), $ours );
		$this->assertSame( array( 'bold', 'strikethrough' ), $others );
	}

	/**
	 * When the editor is printed, the footer scripts should give it the five buttons and the matching quicktags.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_editor_is_given_only_the_five_buttons(): void {
		// Arrange. The command line has no browser, so WordPress would leave the visual editor out.
		add_filter( 'user_can_richedit', '__return_true' );
		try {
			$this->open(
				array(
					'add'  => '1',
					'type' => 'formatted-text',
				)
			);

			// Act.
			ob_start();
			\_WP_Editors::editor_js();
			$scripts = (string) ob_get_clean();
		} finally {
			remove_filter( 'user_can_richedit', '__return_true' );
		}

		// Assert.
		$compact = str_replace( array( '\'', ' ', "\t", "\n" ), array( '"', '', '', '' ), $scripts );
		$this->assertStringContainsString( 'toolbar1:"bold,italic,link,bullist,numlist"', $compact );
		$this->assertStringContainsString( 'buttons:"strong,em,link,ul,ol,li"', $compact );
		$this->assertStringNotContainsString( 'toolbar2:"', str_replace( 'toolbar2:""', '', $compact ), 'There is no second toolbar row.' );
	}

	/**
	 * When a value made only with the editor's five buttons is saved, it should be stored without a removal message.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_a_value_made_with_the_editor_buttons_saves(): void {
		// Arrange.
		$text = '<p>Hello <strong>bold</strong> and <em>italic</em>, <a href="https://example.test/">a link</a>.</p><ul><li>one</li></ul><ol><li>two</li></ol>';
		$post = $this->form(
			'add',
			array(
				'rv_name'        => 'intro',
				'rv_type'        => 'formatted-text',
				'rv_value'       => $text,
				'rv_label'       => 'Intro',
				'rv_description' => 'The introduction.',
			)
		);

		// Act.
		try {
			$this->open(
				array(
					'add'  => '1',
					'type' => 'formatted-text',
				),
				$post
			);
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException ) {
			$this->addToAssertionCount( 1 );
		}

		// Assert.
		$this->assertSame( $text, Plugin::store()->find( 'intro' )?->value );
	}

	// endregion add form

	// region edit form

	/**
	 * When the edit screen is shown, the version should travel in the form, and the description should be the help text under the value.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_edit_form_carries_the_version_and_the_help(): void {
		// Arrange.
		$this->createValue( 'processing-days', Type::WholeNumber, '10', 'Processing days', array(), 'How long an order takes.' );

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'processing-days' ) ) );

		// Assert.
		$this->assertSame( (string) $this->history->latestId( ItemKey::value( 'processing-days' ) ), $this->attributeAt( $path, '//input[@name="rv_version"]', 'value' ) );
		$this->assertSame( 'How long an order takes.', $this->textAt( $path, '//*[@id="rv-value-help"]' ) );
		$this->assertStringContainsString( 'rv-value-help', (string) $this->attributeAt( $path, '//*[@id="rv-value"]', 'aria-describedby' ) );
		$this->assertStringContainsString( 'rv-value-error', (string) $this->attributeAt( $path, '//*[@id="rv-value"]', 'aria-describedby' ) );
		$this->assertSame( 'rv-value', $this->attributeAt( $path, '//label[normalize-space()="Value"]', 'for' ) );
		$this->assertSame( 'processing-days', $this->textAt( $path, '//*[@id="rv-name-text"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//input[@id="rv-name"]' ), 'The name is fixed once the value is created.' );
	}

	/**
	 * When the edit screen is shown, the label and the description should carry no length attribute, because the browser counts characters and the script says when a text is too long.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_label_and_the_description_have_no_length_attribute(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'phone' ) ) );

		// Assert.
		$this->assertSame( 1, $this->countAt( $path, '//input[@id="rv-label"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//*[@id="rv-label" or @id="rv-description"][@maxlength]' ) );
	}

	/**
	 * When the edit screen is shown for a value, it should have the usage list, the delete button disabled, and the dialog.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_edit_screen_has_the_usage_list_and_the_delete_dialog(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );

		// Act.
		$html = $this->open( array( 'edit' => 'phone' ) );

		// Assert.
		$path = $this->xpath( $html );
		$this->assertSame( 'phone', $this->attributeAt( $path, '//*[@id="rv-usage"]', 'data-name' ) );
		$this->assertSame( 1, $this->countAt( $path, '//button[@id="rv-delete"][@disabled]' ) );
		$this->assertSame( 'rv-delete-title', $this->attributeAt( $path, '//dialog', 'aria-labelledby' ) );
		$this->assertSame( 'rv-delete-text', $this->attributeAt( $path, '//dialog', 'aria-describedby' ) );
		$this->assertSame( 1, $this->countAt( $path, '//dialog//button[@type="submit"][normalize-space()="Delete value"]' ) );
		$this->assertSame( 1, $this->countAt( $path, '//dialog//button[normalize-space()="Cancel"]' ) );
		$this->assertStringContainsString( 'its history is kept', strtolower( (string) $this->textAt( $path, '//dialog' ) ) );
		$this->assertStringContainsString( 'The search covers post content and excerpts of public content types, synced patterns, block theme templates and template parts, and text and block widgets. It cannot see shortcodes in theme settings or encoded page-builder fields.', (string) preg_replace( '/\s+/', ' ', (string) $this->textAt( $path, '//dialog' ) ) );
		$this->assertStringContainsString( 'The search covers post content and excerpts', (string) preg_replace( '/\s+/', ' ', (string) $this->textAt( $path, '//*[@id="rv-usage-limits"]' ) ) );
		$this->assertStringContainsString( 'Delete is disabled while the list above is not empty.', $html );
	}

	/**
	 * When the edit screen is shown for a value that does not exist, render should say so.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_editing_a_missing_value_says_so(): void {
		// Arrange & Act.
		$html = $this->open( array( 'edit' => 'nothing-here' ) );

		// Assert.
		$this->assertStringContainsString( Messages::text( 'gone' ), $html );
		$this->assertSame( 0, $this->countAt( $this->xpath( $html ), '//form[@id="rv-form"]' ) );
	}

	/**
	 * When reading the values fails, the edit screen should show a read error, and not say that the value no longer exists.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_failed_read_on_the_edit_screen_is_not_a_missing_value(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$refuse = $this->refuseValueReads();
		add_filter( 'query', $refuse );

		// Act.
		$events = array();
		try {
			$html = $this->loggedEvents( fn(): string => $this->open( array( 'edit' => 'phone' ) ), $events );
		} finally {
			remove_filter( 'query', $refuse );
		}

		// Assert.
		$this->assertStringNotContainsString( Messages::text( 'gone' ), $html );
		$this->assertStringContainsString( 'could not be read', (string) $this->textAt( $this->xpath( $html ), '//*[contains(@class,"notice-error")]' ) );
		$this->assertContains( 'read_failed', array_column( $events, 'event' ) );
	}

	// endregion edit form

	// region list

	/**
	 * When values exist, render should list label, value, type, last changed and a copy button, and tag required values.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_list_shows_each_value(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->createValue( 'price-range', Type::NumberRange, array( '8', '10' ), 'Price range' );
		$this->requireValue( 'processing-days' );
		$user = wp_get_current_user();

		// Act.
		$path = $this->xpath( $this->open( array() ) );

		// Assert.
		$this->assertSame( 3, $this->countAt( $path, '//table[contains(@class,"rv-values")]/tbody/tr' ) );
		$row = '//tr[@data-name="price-range"]';
		$this->assertSame( 'Price range', $this->textAt( $path, $row . '//a[contains(@class,"rv-edit-link")]' ) );
		$this->assertStringContainsString( 'edit=price-range', (string) $this->attributeAt( $path, $row . '//a[contains(@class,"rv-edit-link")]', 'href' ) );
		$this->assertStringContainsString( '8–10', (string) $this->textAt( $path, $row ) );
		$this->assertStringContainsString( 'Number range', (string) $this->textAt( $path, $row ) );
		$this->assertSame( '[reusable_value name="price-range"]', $this->attributeAt( $path, $row . '//button[contains(@class,"rv-copy")]', 'data-shortcode' ) );
		$this->assertStringContainsString( $user->display_name, (string) $this->textAt( $path, $row ) );
		$this->assertSame( 1, $this->countAt( $path, '//tr[@data-name="processing-days"]//*[contains(@class,"rv-tag-required")][normalize-space()="Required"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//tr[@data-name="phone"]//*[contains(@class,"rv-tag-required")]' ) );
	}

	/**
	 * When a value is longer than 100 characters, the list should shorten it.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_list_shortens_long_values(): void {
		// Arrange.
		$this->createValue( 'long', Type::ShortText, str_repeat( 'abcdefghij', 15 ), 'Long', array( 'max_length' => 500 ) );

		// Act.
		$text = (string) $this->textAt( $this->xpath( $this->open( array() ) ), '//tr[@data-name="long"]/td[1]' );

		// Assert.
		$this->assertSame( str_repeat( 'abcdefghij', 10 ) . '…', $text );
	}

	/**
	 * When a value is unusable, the list should tag it with a problem.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_list_tags_a_problem(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'amount', Type::WholeNumber, '5', 'Amount' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => 'five' ), array( 'name' => 'amount' ) );
		Plugin::store()->forget();

		// Act.
		$path = $this->xpath( $this->open( array() ) );

		// Assert.
		$this->assertSame( 1, $this->countAt( $path, '//tr[@data-name="amount"]//*[contains(@class,"rv-tag-problem")][normalize-space()="Problem"]' ) );
	}

	/**
	 * When a search is given, the list should filter by label, name and value on the server.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 *
	 * @param string       $search   The search text.
	 * @param list<string> $expected The names that should be listed.
	 */
	#[DataProvider( 'provide_searches' )]
	public function test_the_list_filters_by_search( string $search, array $expected ): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Office telephone' );
		$this->createValue( 'email-address', Type::Email, 'hello@example.test', 'Contact' );
		$this->createValue( 'processing-days', Type::WholeNumber, '10', 'Processing days' );

		// Act.
		$path  = $this->xpath( $this->open( array( 's' => $search ) ) );
		$names = array();
		$nodes = $path->query( '//table[contains(@class,"rv-values")]/tbody/tr' );
		foreach ( false === $nodes ? array() : $nodes as $node ) {
			$names[] = $node instanceof \DOMElement ? $node->getAttribute( 'data-name' ) : '';
		}
		sort( $names );

		// Assert.
		$this->assertSame( $expected, $names );
	}

	/**
	 * When there are no values, the list should explain how to add the first one.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_an_empty_list_explains_how_to_add_the_first_value(): void {
		// Arrange & Act.
		$path = $this->xpath( $this->open( array() ) );

		// Assert.
		$this->assertStringContainsString( 'Add value', (string) $this->textAt( $path, '//*[contains(@class,"rv-empty")]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//table[contains(@class,"rv-values")]' ) );
	}

	/**
	 * When reading the values fails, the list should show a read error, and not say that there are no values yet.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_failed_read_of_the_list_is_not_an_empty_site(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$refuse = $this->refuseValueReads();
		add_filter( 'query', $refuse );

		// Act.
		$events = array();
		try {
			$html = $this->loggedEvents( fn(): string => $this->open( array() ), $events );
		} finally {
			remove_filter( 'query', $refuse );
		}

		// Assert.
		$path = $this->xpath( $html );
		$this->assertStringContainsString( 'could not be read', (string) $this->textAt( $path, '//*[contains(@class,"notice-error")]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//*[contains(@class,"rv-empty")]' ) );
		$this->assertContains( 'read_failed', array_column( $events, 'event' ) );
	}

	/**
	 * When the list is printed, the page should read the values table once, so that the rows, the checks and the usage hints come from one result.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_list_reads_the_values_table_once(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$this->createValue( 'fax', Type::ShortText, '555 0101', 'Fax' );
		Plugin::store()->forget();
		$reads = 0;
		$count = static function ( string $sql ) use ( &$reads ): string {
			// Only the reads while the page prints: the check for outside changes, before it, reads once of its own.
			if ( str_contains( $sql, 'SELECT * FROM' ) && str_contains( $sql, 'reusable_values`' ) && str_contains( $sql, 'ORDER BY name' ) && str_contains( ( new \Exception() )->getTraceAsString(), 'Page->render(' ) ) {
				++$reads;
			}
			return $sql;
		};
		add_filter( 'query', $count );

		// Act.
		try {
			$path = $this->xpath( $this->open( array() ) );
		} finally {
			remove_filter( 'query', $count );
		}

		// Assert.
		$this->assertSame( 2, $this->countAt( $path, '//table[contains(@class,"rv-values")]/tbody/tr' ) );
		$this->assertSame( 1, $reads );
	}

	/**
	 * When a value was changed directly in the database, opening the page should record one outside change before the list is printed, and only once.
	 *
	 * Method under test: {@see ValuesTab::handle()}
	 */
	public function test_opening_the_page_records_an_outside_change_once(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );
		$wpdb->update( $wpdb->prefix . 'reusable_values', array( 'value' => '555 0999' ), array( 'name' => 'phone' ) );
		$query = new HistoryQuery( array( 'value' ), null, array( ChangeType::OutsideChange ) );

		// Act.
		$first  = $this->open( array() );
		$count1 = count( $this->history->page( $query, 10 ) );
		$second = $this->open( array() );
		$count2 = count( $this->history->page( $query, 10 ) );

		// Assert.
		$this->assertSame( 1, $count1 );
		$this->assertSame( 1, $count2 );
		$this->assertStringContainsString( '555 0999', $first );
		$this->assertStringContainsString( '555 0999', $second );
	}

	/**
	 * When the page is opened with a notice key, it should show the matching message, and ignore a key it does not know.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_notice_keys_show_messages(): void {
		// Arrange & Act.
		$added   = $this->open( array( 'notice' => 'added' ) );
		$unknown = $this->open( array( 'notice' => '<script>alert(1)</script>' ) );

		// Assert.
		$this->assertStringContainsString( 'The value was added.', $added );
		$this->assertStringNotContainsString( 'alert(1)', $unknown );
		$this->assertSame( 0, $this->countAt( $this->xpath( $unknown ), '//*[contains(@class,"notice-success")]' ) );
	}

	// endregion list

	// region escaping

	/**
	 * When every field holds script text, the list, the edit screen, the dialog and a refused form should print it only escaped.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_script_text_is_escaped_everywhere(): void {
		// Arrange.
		$script = '<script>alert("x")</script>';
		$this->createValue( 'phone', Type::ShortText, $script, $script, array(), $script );

		// Act.
		$list    = $this->open( array() );
		$edit    = $this->open( array( 'edit' => 'phone' ) );
		$post    = $this->form(
			'edit',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_version'     => '1',
				'rv_value'       => $script . "\n",
				'rv_max_length'  => '<script>',
				'rv_label'       => $script,
				'rv_description' => $script,
				'rv_reason'      => $script,
			)
		);
		$refused = $this->open( array( 'edit' => 'phone' ), $post );

		// Assert.
		foreach ( array( $list, $edit, $refused ) as $html ) {
			$this->assertStringNotContainsString( '<script>alert', $html );
			$this->assertStringContainsString( '&lt;script&gt;alert', $html );
		}
		$this->assertStringNotContainsString(
			'<script>',
			$this->open(
				array(
					'add'  => '1',
					'type' => 'short-text',
					'name' => $script,
				)
			)
		);
	}

	/**
	 * When a value, label and description hold entity-like text, the edit form, the list and the value's history should show the typed characters, and saving the form unchanged should change nothing.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_entity_like_text_shows_as_typed_and_saves_unchanged(): void {
		// Arrange.
		$typed = 'Tom &amp; Jo &#91;x&#93;';
		$this->createValue( 'phone', Type::ShortText, $typed, $typed, array(), $typed );
		$before = count( $this->history->page( new HistoryQuery(), 50 ) );

		// Act.
		$edit = $this->open( array( 'edit' => 'phone' ) );
		$path = $this->xpath( $edit );
		$list = $this->xpath( $this->open( array() ) );
		$post = $this->form(
			'edit',
			array(
				'rv_name'        => 'phone',
				'rv_type'        => 'short-text',
				'rv_version'     => (string) $this->attributeAt( $path, '//input[@name="rv_version"]', 'value' ),
				'rv_value'       => (string) $this->attributeAt( $path, '//input[@name="rv_value"]', 'value' ),
				'rv_max_length'  => '200',
				'rv_label'       => (string) $this->attributeAt( $path, '//input[@name="rv_label"]', 'value' ),
				'rv_description' => (string) $this->textAt( $path, '//textarea[@name="rv_description"]' ),
			)
		);
		try {
			$this->open( array( 'edit' => 'phone' ), $post );
			$this->fail( 'The request did not redirect.' );
		} catch ( RedirectException $redirect ) {
			$url = $redirect->url;
		}

		// Assert.
		$this->assertSame( $typed, $this->attributeAt( $path, '//input[@name="rv_value"]', 'value' ) );
		$this->assertSame( $typed, $this->attributeAt( $path, '//input[@name="rv_label"]', 'value' ) );
		$this->assertStringContainsString( $typed, (string) $this->textAt( $path, '//*[@id="rv-value-help"]' ) );
		$this->assertStringContainsString( $typed, (string) $this->textAt( $list, '//tr[@data-name="phone"]' ) );
		$this->assertStringContainsString( 'notice=unchanged', $url );
		$this->assertCount( $before, $this->history->page( new HistoryQuery(), 50 ) );
		$this->assertSame( $typed, Plugin::store()->find( 'phone' )?->value );
	}

	/**
	 * When the signed-in user's display name holds an ampersand, as WordPress stores it entity-encoded, the history and the value's own history should show a single ampersand.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_a_display_name_with_an_ampersand_shows_once(): void {
		// Arrange.
		$id = get_current_user_id();
		wp_update_user(
			array(
				'ID'           => $id,
				'display_name' => 'Smith & Sons',
			)
		);
		wp_set_current_user( 0 ); // Signing in the same user again would keep the old name.
		wp_set_current_user( $id );
		$this->createValue( 'phone', Type::ShortText, '555 0100', 'Phone' );

		// Act.
		$edit    = $this->textAt( $this->xpath( $this->open( array( 'edit' => 'phone' ) ) ), '//section[contains(@class,"rv-history-section")]' );
		$history = $this->xpath( $this->open( array( 'tab' => 'history' ) ) );
		$all     = $this->textAt( $history, '//table' );

		// Assert.
		$this->assertStringContainsString( 'Smith & Sons', (string) $edit );
		$this->assertStringNotContainsString( '&amp;', (string) $edit );
		$this->assertStringContainsString( 'Smith & Sons', (string) $all );
		$this->assertStringNotContainsString( '&amp;', (string) $all );
	}

	/**
	 * When a label and a value hold entity-like text, the edit heading and the delete window should show the typed characters.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 */
	public function test_the_heading_and_the_delete_window_show_entity_like_text_as_typed(): void {
		// Arrange.
		$typed = 'Tom &amp; Jo &#91;x&#93;';
		$this->createValue( 'phone', Type::ShortText, $typed, $typed );

		// Act.
		$path = $this->xpath( $this->open( array( 'edit' => 'phone' ) ) );

		// Assert.
		$this->assertSame( $typed, $this->textAt( $path, '//h2[contains(.,"Tom")]' ) );
		$this->assertStringContainsString( $typed, (string) $this->textAt( $path, '//dialog[@id="rv-delete-dialog"]//strong' ) );
		$this->assertSame( $typed, $this->textAt( $path, '//dialog[@id="rv-delete-dialog"]//span[@class="rv-delete-current"]' ) );
	}

	/**
	 * When the value field is for an email or a web link, it should stop a phone keyboard from capitalizing, and no other type's field should.
	 *
	 * Method under test: {@see ValuesTab::render()}
	 *
	 * @param string $type       The type's slug.
	 * @param bool   $stopsCaps  Whether the field carries autocapitalize="none".
	 */
	#[DataProvider( 'provide_capitalizing_types' )]
	public function test_the_value_field_stops_capitalizing_for_addresses( string $type, bool $stopsCaps ): void {
		// Arrange.
		$path = $this->xpath(
			$this->open(
				array(
					'add'  => '1',
					'type' => $type,
					'name' => 'a-value',
				)
			)
		);

		// Act.
		$found = $this->attributeAt( $path, '//input[@name="rv_value"]', 'autocapitalize' );

		// Assert.
		$this->assertSame( $stopsCaps ? 'none' : null, $found );
	}

	/**
	 * Gives a query filter that makes every read of the values table fail.
	 */
	private function refuseValueReads(): \Closure {
		global $wpdb;
		$table = $wpdb->prefix . 'reusable_values';

		return static function ( mixed $query ) use ( $table ): mixed {
			if ( is_string( $query ) && 1 === preg_match( '/^\s*SELECT .* FROM `' . preg_quote( $table, '/' ) . '`/s', $query ) ) {
				return 'SELECT * FROM rv_no_such_table';
			}
			return $query;
		};
	}

	/**
	 * Gives each type and whether its value field stops capitalizing.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function provide_capitalizing_types(): array {
		return array(
			'email'      => array( 'email', true ),
			'web link'   => array( 'web-link', true ),
			'short text' => array( 'short-text', false ),
			'number'     => array( 'whole-number', false ),
		);
	}

	// endregion escaping

	/**
	 * Gives posted values that are refused, with the field that shows the refusal.
	 *
	 * @return array<string, array{array<string,string>, string, string, string}>
	 */
	public static function provide_refusals(): array {
		return array(
			'a name with capitals'     => array( array( 'rv_name' => 'Phone' ), 'name', 'name_invalid', 'Phone' ),
			'a name already taken'     => array( array( 'rv_name' => 'taken' ), 'name', 'name_taken', 'taken' ),
			'a value with two lines'   => array( array( 'rv_value' => "a\nb" ), 'value', 'one_line', '' ),
			'a blank value'            => array( array( 'rv_value' => '  ' ), 'value', 'blank', '  ' ),
			'a blank label'            => array( array( 'rv_label' => '' ), 'label', 'label_blank', '' ),
			'a blank description'      => array( array( 'rv_description' => '' ), 'description', 'description_blank', '' ),
			'a label that is too long' => array( array( 'rv_label' => str_repeat( 'a', 201 ) ), 'label', 'label_too_long', str_repeat( 'a', 201 ) ),
		);
	}

	/**
	 * Gives limits that cannot be built.
	 *
	 * @return array<string, array{array<string,string>, string}>
	 */
	public static function provide_bad_limits(): array {
		return array(
			'a minimum above the maximum' => array(
				array(
					'rv_min' => '50',
					'rv_max' => '10',
				),
				'limits_order',
			),
			'text in the maximum'         => array( array( 'rv_max' => 'lots' ), 'limits_invalid' ),
			'text in the minimum'         => array( array( 'rv_min' => '1.5' ), 'limits_invalid' ),
		);
	}

	/**
	 * Gives maximum lengths that cannot be built.
	 *
	 * @return array<string, array{string}>
	 */
	public static function provide_bad_lengths(): array {
		return array(
			'zero'  => array( '0' ),
			'text'  => array( 'many' ),
			'a lot' => array( '2000' ),
		);
	}

	/**
	 * Gives the actions that change a value.
	 *
	 * @return array<string, array{string}>
	 */
	public static function provide_changing_actions(): array {
		return array(
			'edit'   => array( 'edit' ),
			'delete' => array( 'delete' ),
		);
	}

	/**
	 * Gives tokens that must not work.
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function provide_bad_tokens(): array {
		return array(
			'no token'    => array( null ),
			'a wrong one' => array( 'abcdef1234' ),
			'blank'       => array( '' ),
		);
	}

	/**
	 * Gives, for each type, an XPath for what must be there and one for what must not.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function provide_type_inputs(): array {
		return array(
			'whole number'   => array( 'whole-number', '//input[@id="rv-value"][@inputmode="numeric"]', '//*[@id="rv-value-to" or @id="rv-max-length"]' ),
			'number range'   => array( 'number-range', '//input[@id="rv-value-to"][@inputmode="numeric"]', '//*[@id="rv-max-length"]' ),
			'short text'     => array( 'short-text', '//input[@id="rv-value"][@type="text"]', '//*[@id="rv-value-to" or @id="rv-min"]' ),
			'email'          => array( 'email', '//input[@id="rv-value"][@type="text"]', '//*[@id="rv-max-length" or @id="rv-min"]' ),
			'web link'       => array( 'web-link', '//input[@id="rv-value"][@type="text"]', '//*[@id="rv-max-length" or @id="rv-min"]' ),
			'formatted text' => array( 'formatted-text', '//textarea[@id="rv-value"]', '//*[@id="rv-min"]' ),
		);
	}

	/**
	 * Gives searches and the names they should leave.
	 *
	 * @return array<string, array{string, list<string>}>
	 */
	public static function provide_searches(): array {
		return array(
			'by label'      => array( 'telephone', array( 'phone' ) ),
			'by name'       => array( 'email-add', array( 'email-address' ) ),
			'by value'      => array( 'hello@', array( 'email-address' ) ),
			'ignoring case' => array( 'OFFICE', array( 'phone' ) ),
			'no match'      => array( 'zzz', array() ),
			'a wildcard'    => array( '%', array() ),
			'everything'    => array( '', array( 'email-address', 'phone', 'processing-days' ) ),
		);
	}

	/**
	 * Registers a required whole number with limits 0 to 100 and the default 10, and lets the plugin create it.
	 *
	 * @param string $name The name.
	 */
	private function requireValue( string $name ): void {
		$this->listenForWarnings();
		$this->assertTrue(
			$this->registerInInit(
				Plugin::registry(),
				$name,
				array(
					'type'        => 'whole-number',
					'default'     => 10,
					'min'         => 0,
					'max'         => 100,
					'label'       => 'Processing days',
					'description' => 'How long an order takes.',
				)
			)
		);
		$this->stopListening();
		$sync = new \ReusableValues\Registry\Sync( Plugin::store(), Plugin::registry() );
		$sync->run( \ReusableValues\Store\Actor::system( \ReusableValues\Core\Route::Code ) );
	}

	/**
	 * Saves a new text for a short-text value, as another person would.
	 *
	 * @param string $name  The name.
	 * @param string $value The new text.
	 */
	private function createOtherEdit( string $name, string $value ): void {
		$current = Plugin::store()->find( $name );
		$this->assertNotNull( $current );
		$outcome = Plugin::store()->update(
			new \ReusableValues\Store\Draft( $name, Type::ShortText, $value, $current->limitsOrNull() ?? \ReusableValues\Core\Limits::fromArray( Type::ShortText, array() ), $current->label, $current->description ),
			$current->version,
			\ReusableValues\Store\Actor::system( \ReusableValues\Core\Route::Admin )
		);
		$this->assertTrue( $outcome->changed );
	}

	/**
	 * Creates a published page.
	 *
	 * @param string $title   The title.
	 * @param string $content The content.
	 */
	private function factoryPage( string $title, string $content ): int {
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
			)
		);
		$this->assertGreaterThan( 0, $id );

		return $id;
	}
}
