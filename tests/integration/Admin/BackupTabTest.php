<?php
/**
 * Tests for the Backup tab: the download, the upload, the preview and the restore.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Admin;

use ReusableValues\Admin\BackupTab;
use ReusableValues\Backup\BackupFile;
use ReusableValues\Backup\Exporter;
use ReusableValues\Core\Type;
use ReusableValues\Plugin;
use ReusableValues\RouteDetector;
use ReusableValues\Source\Sources;
use ReusableValues\Store\Db;
use ReusableValues\Tests\Integration\Backup\BackupFixtures;

// The tests read and clear the previews the tab keeps, and put files in the temporary folder.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.WP.AlternativeFunctions

/**
 * Posts the tab's forms with a stand-in for PHP's upload check, and reads the HTML and the redirects it gives.
 */
final class BackupTabTest extends AdminTestCase {

	use BackupFixtures;
	use HistoryFixtures;

	/**
	 * The header lines the tab sent.
	 *
	 * @var list<string>
	 */
	private array $headers = array();

	/**
	 * How many times the tab ended the request.
	 *
	 * @var int
	 */
	private int $finished = 0;

	/**
	 * The files the test made.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Whether the stand-in accepts a file as uploaded.
	 *
	 * @var bool
	 */
	private bool $uploaded = true;

	/**
	 * Signs in a manager and clears what the recorders saw.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->asManager();
		$this->headers  = array();
		$this->finished = 0;
		$this->uploaded = true;
		$this->forgetPreviews();
	}

	/**
	 * Removes the previews and the files.
	 */
	protected function tearDown(): void {
		$_FILES = array();
		$this->forgetPreviews();
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		$this->files = array();
		parent::tearDown();
	}

	// region handle

	/**
	 * When a person lacks the permission, or the token is missing or wrong, handle should stop the request for every action and change nothing.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_every_action_needs_the_permission_and_a_token(): void {
		// Arrange.
		$json = $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'x' ) ) );

		foreach ( array( 'backup-upload', 'backup-confirm', 'backup-download' ) as $action ) {
			foreach ( array( 'missing', 'wrong', 'no permission' ) as $case ) {
				$this->headers = array();
				$label         = $action . ' ' . $case;
				if ( 'no permission' === $case ) {
					$this->asRole( 'editor' );
				}
				$nonce = 'wrong' === $case ? 'abcdef1234' : ( 'missing' === $case ? null : wp_create_nonce( 'reusable-values-' . $action ) );
				$this->request( $action, array( 'rv_token' => 'aaaaaaaaaaaaaaaaaaaa' ), $this->uploadOf( $json ), $nonce );

				// Act.
				$died = false;
				try {
					$this->submit();
				} catch ( DieException ) {
					$died = true;
				}

				// Assert.
				$this->assertTrue( $died, $label );
				$this->assertSame( array(), $this->headers, $label );
				$this->assertSame( 0, $this->finished, $label );
				$this->assertSame( array(), $this->previews(), $label );
				$this->assertNull( Plugin::store()->find( 'phone' ), $label );
				if ( 'no permission' === $case ) {
					$this->asManager();
				}
			}
		}
	}

	/**
	 * When no file is sent, handle should show a message, and keep no preview.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_it_asks_for_a_file_when_none_is_sent(): void {
		// Arrange.
		$this->request( 'backup-upload', array() );

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertStringContainsString( 'Choose a backup file first.', $html );
		$this->assertSame( array(), $this->previews() );
	}

	/**
	 * When the upload failed, handle should say so, and name the server's limit when the file was too big.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_it_explains_an_upload_error(): void {
		foreach ( array(
			UPLOAD_ERR_NO_FILE   => 'Choose a backup file first.',
			UPLOAD_ERR_INI_SIZE  => 'The file is larger than this server accepts. The limit is ' . (string) ini_get( 'upload_max_filesize' ),
			UPLOAD_ERR_FORM_SIZE => 'The file is larger than this server accepts. The limit is ' . (string) ini_get( 'upload_max_filesize' ),
			UPLOAD_ERR_PARTIAL   => 'The file could not be read.',
		) as $error => $expected ) {
			// Arrange.
			$this->request( 'backup-upload', array() );
			$_FILES = array(
				'rv_backup_file' => array(
					'name'     => 'backup.json',
					'type'     => '',
					'tmp_name' => '',
					'error'    => $error,
					'size'     => 0,
				),
			);

			// Act.
			$html = $this->submit();

			// Assert. Only the notice counts: the upload form below it always names the limit.
			$alert = (string) $this->textAt( $this->xpath( $html ), '//*[@role="alert"]' );
			$this->assertStringContainsString( $expected, $alert, 'Error ' . $error );
			$this->assertSame( array(), $this->previews() );
		}
	}

	/**
	 * When PHP threw a post away for being larger than post_max_size, handle should say the file is too large.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_it_explains_a_post_that_php_threw_away(): void {
		// Arrange. Both $_POST and $_FILES arrive empty, with a body length.
		$_GET                      = wp_slash( array( 'page' => 'reusable-values', 'tab' => 'backup' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		$_POST                     = array();
		$_FILES                    = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['CONTENT_LENGTH'] = '99999999';

		// Act.
		try {
			$html = $this->submit();
		} finally {
			unset( $_SERVER['CONTENT_LENGTH'] );
		}

		// Assert.
		$alert = (string) $this->textAt( $this->xpath( $html ), '//*[@role="alert"]' );
		$this->assertStringContainsString( 'The file is larger than this server accepts. The limit is ', $alert );
	}

	/**
	 * When the preview shows a row that would change, it should print what differs in each field, even when only the label differs or the change is far into a long text.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_the_preview_shows_what_differs(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555', 'Old label' );
		$this->createValue( 'essay', Type::FormattedText, str_repeat( 'a', 300 ) . 'OLDEND' );
		$json = $this->fileOf(
			array(
				$this->rowOf( 'phone', 'short-text', '555', array(), 'New label' ),
				$this->rowOf( 'essay', 'formatted-text', str_repeat( 'a', 300 ) . 'NEWEND' ),
			)
		);
		$this->request( 'backup-upload', array(), $this->uploadOf( $json ) );

		// Act.
		$html = $this->submit();

		// Assert.
		$rows = $this->xpath( $html );
		$this->assertStringContainsString( 'Old label', (string) $this->textAt( $rows, '//tr[@data-name="phone"]/td[3]' ) );
		$this->assertStringContainsString( 'New label', (string) $this->textAt( $rows, '//tr[@data-name="phone"]/td[4]' ) );
		$this->assertStringContainsString( 'OLDEND', (string) $this->textAt( $rows, '//tr[@data-name="essay"]/td[3]' ) );
		$this->assertStringContainsString( 'NEWEND', (string) $this->textAt( $rows, '//tr[@data-name="essay"]/td[4]' ) );
	}

	/**
	 * When the preview shows a value that would be added, it should show the type and the limits as well as the value, the label and the description.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_the_preview_of_an_added_value_shows_its_type_and_limits(): void {
		// Arrange.
		$json = $this->fileOf( array( $this->rowOf( 'seats', 'whole-number', '5', array( 'max' => 9 ), 'Seats', 'How many seats.' ) ) );
		$this->request( 'backup-upload', array(), $this->uploadOf( $json ) );

		// Act.
		$html = $this->submit();

		// Assert.
		$new = (string) $this->textAt( $this->xpath( $html ), '//tr[@data-name="seats"]/td[4]' );
		$this->assertStringContainsString( 'Type: whole-number', $new );
		$this->assertStringContainsString( 'Limits: {"max":9}', $new );
		$this->assertStringContainsString( 'Value: 5', $new );
		$this->assertStringContainsString( 'Label: Seats', $new );
		$this->assertStringContainsString( 'Description: How many seats.', $new );
	}

	/**
	 * When a text is longer than the window of the preview, the row should hold the full old and new text in a details element, escaped, so that every difference can be seen.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_a_long_text_is_in_full_in_a_details_element(): void {
		// Arrange. Two differences, one near the start and one far away from it.
		$old = 'AAA ' . str_repeat( 'x', 400 ) . ' old end';
		$new = 'BBB ' . str_repeat( 'x', 400 ) . ' new end';
		$this->createValue( 'essay', Type::FormattedText, $old );
		$json = $this->fileOf( array( $this->rowOf( 'essay', 'formatted-text', $new ), $this->rowOf( 'fresh', 'formatted-text', $new ) ) );
		$this->request( 'backup-upload', array(), $this->uploadOf( $json ) );

		// Act.
		$html = $this->submit();

		// Assert.
		$path = $this->xpath( $html );
		foreach ( array( 'essay' => 'old', 'fresh' => 'new' ) as $name => $side ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
			$cell    = 'old' === $side ? 3 : 4;
			$details = $path->query( '//tr[@data-name="' . $name . '"]/td[' . $cell . ']//details' );
			$this->assertNotFalse( $details, $name );
			$this->assertSame( 1, $details->length, $name );
			$node = $details->item( 0 );
			$text = $node instanceof \DOMNode ? (string) $node->textContent : '';
			$this->assertStringContainsString( 'old' === $side ? 'old end' : 'new end', $text, $name );
		}
		$newCell = (string) $this->textAt( $path, '//tr[@data-name="essay"]/td[4]//details' );
		$this->assertStringContainsString( 'BBB', $newCell );
	}

	/**
	 * When two very long texts differ near the end, inside characters that share their first byte, the preview should show whole characters.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_the_preview_of_long_texts_keeps_characters_whole(): void {
		// Arrange. The letters é and è share their first byte.
		$start = str_repeat( 'é', 9000 );
		$this->createValue( 'essay', Type::FormattedText, $start . 'é-old' );
		$json = $this->fileOf( array( $this->rowOf( 'essay', 'formatted-text', $start . 'è-new' ) ) );
		$this->request( 'backup-upload', array(), $this->uploadOf( $json ) );

		// Act.
		$html = $this->submit();

		// Assert. The window starts 40 characters before the first difference.
		$rows = $this->xpath( $html );
		$this->assertStringContainsString( '...' . str_repeat( 'é', 41 ) . '-old', (string) $this->textAt( $rows, '//tr[@data-name="essay"]/td[3]' ) );
		$this->assertStringContainsString( '...' . str_repeat( 'é', 40 ) . 'è-new', (string) $this->textAt( $rows, '//tr[@data-name="essay"]/td[4]' ) );
	}

	/**
	 * When the file is not one PHP received as an upload, handle should refuse it and read nothing.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_it_refuses_a_file_that_was_not_uploaded(): void {
		// Arrange.
		$this->uploaded = false;
		$this->request( 'backup-upload', array(), $this->uploadOf( $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'x' ) ) ) ) );

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertStringContainsString( 'The file could not be read.', $html );
		$this->assertSame( array(), $this->previews() );
	}

	/**
	 * When the file is not a backup, handle should say why, and keep no preview.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_it_says_why_a_file_is_not_a_backup(): void {
		// Arrange.
		$this->request( 'backup-upload', array(), $this->uploadOf( 'this is not JSON' ) );

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertStringContainsString( 'The file is not a backup file', $html );
		$this->assertSame( array(), $this->previews() );
	}

	/**
	 * When a file is uploaded, the tab should print a preview that escapes every text from the file, and keep it for one hour for this person.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_the_preview_escapes_what_the_file_holds(): void {
		// Arrange.
		$hostile = '<script>alert(1)</script>';
		$json    = $this->fileOf(
			array(
				$this->rowOf( 'phone', 'short-text', $hostile, array(), $hostile, $hostile ),
				$this->rowOf( $hostile, 'short-text', 'a' ),
			)
		);
		$this->request( 'backup-upload', array(), $this->uploadOf( $json, '<i>backup</i>.json' ) );

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<i>', $html );
		$this->assertGreaterThanOrEqual( 4, substr_count( $html, '&lt;script&gt;' ), 'Name, label, description and value.' );
		$this->assertCount( 1, $this->previews() );
		$token = $this->tokenIn( $html );
		$this->assertMatchesRegularExpression( '/\A[A-Za-z0-9]{20}\z/', $token );
		$this->assertSame( 'reusable_values_preview_' . get_current_user_id() . '_' . $token, $this->previews()[0] );
		$this->assertGreaterThan( time() + HOUR_IN_SECONDS - 60, (int) get_option( '_transient_timeout_' . $this->previews()[0] ) );
	}

	/**
	 * When a file holds entity-like text, the preview should show the typed characters in the label, description and values.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_the_preview_shows_entity_like_text_as_typed(): void {
		// Arrange.
		$typed = 'Tom &amp; Jo &#91;x&#93;';
		$json  = $this->fileOf( array( $this->rowOf( 'phone', 'short-text', $typed, array(), $typed, $typed ) ) );
		$this->request( 'backup-upload', array(), $this->uploadOf( $json, 'backup.json' ) );

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertGreaterThanOrEqual( 3, substr_count( (string) $this->textAt( $this->xpath( $html ), '//tr[@data-name="phone"]' ), $typed ) );
		$this->assertStringNotContainsString( '[x]', $html );
	}

	/**
	 * When the tab is shown, it should say that the file holds the names of users, and state the server's upload limit.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_the_tab_warns_about_the_file_and_states_the_upload_limit(): void {
		// Arrange & Act.
		$html = $this->show();

		// Assert.
		$this->assertStringContainsString( 'Store this file privately: it contains the names of users.', $html );
		$this->assertStringContainsString( (string) ini_get( 'upload_max_filesize' ), $html );
		$path = $this->xpath( $html );
		$this->assertSame( 'multipart/form-data', $this->attributeAt( $path, '//form[.//input[@type="file"]]', 'enctype' ) );
		$this->assertSame( 1, $this->countAt( $path, '//input[@name="rv_action"][@value="backup-download"]' ) );
	}

	/**
	 * When a site limits the size of media uploads, the tab should still state its own limit, because it never applies that one.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_the_stated_limit_ignores_the_media_limit(): void {
		// Arrange.
		$plain = $this->show();
		$none  = static fn(): int => 0;
		add_filter( 'upload_size_limit', $none );

		// Act.
		try {
			$limited = $this->show();
		} finally {
			remove_filter( 'upload_size_limit', $none );
		}

		// Assert.
		$sentence = '/This server accepts files of up to [^<]+/';
		$this->assertSame( 1, preg_match( $sentence, $plain, $before ) );
		$this->assertSame( 1, preg_match( $sentence, $limited, $after ) );
		$this->assertSame( $before, $after );
	}

	/**
	 * When the token is not 20 letters and digits, or names no preview, confirm should ignore it and ask for the file again.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_confirm_ignores_a_token_that_does_not_fit(): void {
		// Arrange. A real preview, copied under each wrong token, so that only the shape of the token can keep it from being used.
		$real = 'reusable_values_preview_' . get_current_user_id() . '_' . $this->preview( $this->fileOf( array( $this->rowOf( 'phone', 'short-text', 'x' ) ) ) );
		$kept = get_transient( $real );
		$this->assertIsArray( $kept );
		foreach ( array( 'short', str_repeat( 'a', 21 ), 'aaaaaaaaaaaaaaaaaaa!', '../../etc/passwd/xx' ) as $token ) {
			$key = 'reusable_values_preview_' . get_current_user_id() . '_' . $token;
			set_transient( $key, $kept, HOUR_IN_SECONDS );
			$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'phone' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

			// Act.
			$html = $this->submit();

			// Assert.
			$this->assertStringContainsString( 'ask for the file again', $html, $token );
			$this->assertNull( Plugin::store()->find( 'phone' ), $token );
			$this->assertIsArray( get_transient( $key ), 'The preview under the wrong token was used: ' . $token );
			delete_transient( $key );
		}
		foreach ( array( 'aaaaaaaaaaaaaaaaaaaa' ) as $token ) {
			// Arrange.
			$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'phone' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

			// Act.
			$html = $this->submit();

			// Assert.
			$this->assertStringContainsString( 'ask for the file again', $html, $token );
			$this->assertNull( Plugin::store()->find( 'phone' ) );
		}
	}

	/**
	 * When only names are posted that are not add or change rows of the stored preview, confirm should ignore them and say there is nothing to restore.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_confirm_ignores_names_that_are_not_add_or_change_rows(): void {
		// Arrange.
		$this->createValue( 'same-one', Type::ShortText, 'a' );
		$this->createValue( 'other', Type::ShortText, 'o' );
		$json  = $this->fileOf(
			array(
				$this->rowOf( 'same-one', 'short-text', 'a' ),
				$this->rowOf( 'Not Valid', 'short-text', 'a' ),
				$this->rowOf( 'other', 'whole-number', '5' ),
			)
		);
		$token = $this->preview( $json );
		$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'same-one', 'Not Valid', 'other', 'not-in-file', '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertStringContainsString( 'There is nothing to restore.', $html );
		$this->assertSame( 'o', Plugin::store()->find( 'other' )?->value );
		$this->assertNull( Plugin::store()->find( 'not-in-file' ) );
	}

	/**
	 * When the checked names are posted, confirm should restore only the add and change rows among them, and redirect with the notice and the count.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_confirm_restores_the_checked_rows_and_redirects(): void {
		// Arrange.
		$this->createValue( 'same-one', Type::ShortText, 'a' );
		$this->createValue( 'change-one', Type::ShortText, 'a' );
		$json  = $this->fileOf(
			array(
				$this->rowOf( 'fresh', 'short-text', 'new' ),
				$this->rowOf( 'change-one', 'short-text', 'b' ),
				$this->rowOf( 'same-one', 'short-text', 'a' ),
				$this->rowOf( 'Not Valid', 'short-text', 'a' ),
				$this->rowOf( 'left-out', 'short-text', 'a' ),
			)
		);
		$token = $this->preview( $json, 'my backup.json' );
		$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'fresh', 'change-one', 'same-one', 'Not Valid', 'not-in-file' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

		// Act.
		$url = $this->redirectOf();

		// Assert.
		$this->assertSame( 'backup-restored', $this->queryArgOf( $url, 'notice' ) );
		$this->assertSame( '2', $this->queryArgOf( $url, 'count' ) );
		$this->assertSame( 'backup', $this->queryArgOf( $url, 'tab' ) );
		Plugin::store()->forget();
		$this->assertSame( 'new', Plugin::store()->find( 'fresh' )?->value );
		$this->assertSame( 'b', Plugin::store()->find( 'change-one' )?->value );
		$this->assertSame( 'a', Plugin::store()->find( 'same-one' )?->value );
		$this->assertNull( Plugin::store()->find( 'left-out' ) );
		$entry = $this->historyReader()->latest( new \ReusableValues\Store\ItemKey( 'value', 'fresh' ) );
		$this->assertSame( 'new', $entry['value'] );
		global $wpdb;
		$this->assertSame( 'my-backup.json', $wpdb->get_var( $wpdb->prepare( 'SELECT restore_file FROM %i WHERE item = %s AND field = %s', ( new Db( $wpdb ) )->table( 'history' ), 'fresh', 'value' ) ) );
	}

	/**
	 * When the page that the redirect leads to is shown, it should say how many values were restored.
	 *
	 * Method under test: {@see BackupTab::render()}
	 */
	public function test_the_notice_after_a_restore_says_how_many(): void {
		// Arrange & Act.
		$one  = $this->show( array( 'notice' => 'backup-restored', 'count' => '1' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		$many = $this->show( array( 'notice' => 'backup-restored', 'count' => '3' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

		// Assert.
		$this->assertStringContainsString( '1 value was restored from the backup file.', $one );
		$this->assertStringContainsString( '3 values were restored from the backup file.', $many );
	}

	/**
	 * When a preview has been confirmed, confirm should have deleted it, so that the same form sent again asks for the file again.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_a_preview_is_used_once(): void {
		// Arrange.
		$token = $this->preview( $this->fileOf( array( $this->rowOf( 'fresh', 'short-text', 'new' ) ) ) );
		$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'fresh' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		$this->redirectOf();

		// Act.
		$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'fresh' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		$html = $this->submit();

		// Assert.
		$this->assertStringContainsString( 'ask for the file again', $html );
		$this->assertSame( array(), $this->previews() );
		$this->assertCount( 5, $this->entriesOf( 'fresh' ), 'It was restored once.' );
	}

	/**
	 * When the hour has passed since the preview, confirm should not find it, and should ask for the file again.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_an_expired_preview_asks_for_the_file_again(): void {
		// Arrange.
		$token = $this->preview( $this->fileOf( array( $this->rowOf( 'fresh', 'short-text', 'new' ) ) ) );
		update_option( '_transient_timeout_reusable_values_preview_' . get_current_user_id() . '_' . $token, time() - 10 );
		$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'fresh' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertStringContainsString( 'ask for the file again', $html );
		$this->assertNull( Plugin::store()->find( 'fresh' ) );
	}

	/**
	 * When another person sends the form, confirm should not find the preview, and should restore nothing.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_a_preview_cannot_be_confirmed_by_another_person(): void {
		// Arrange.
		$token = $this->preview( $this->fileOf( array( $this->rowOf( 'fresh', 'short-text', 'new' ) ) ) );
		$this->asManager();
		$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'fresh' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertStringContainsString( 'ask for the file again', $html );
		$this->assertNull( Plugin::store()->find( 'fresh' ) );
		$this->assertCount( 1, $this->previews(), 'The first person still has their preview.' );
	}

	/**
	 * When no row is checked, confirm should say there is nothing to restore, and show the preview again.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_confirm_with_no_row_checked_says_nothing_to_restore(): void {
		// Arrange.
		$token = $this->preview( $this->fileOf( array( $this->rowOf( 'fresh', 'short-text', 'new' ) ) ) );
		$this->request( 'backup-confirm', array( 'rv_token' => $token ) );

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertStringContainsString( 'There is nothing to restore.', $html );
		$this->assertNull( Plugin::store()->find( 'fresh' ) );
		$new = $this->tokenIn( $html );
		$this->assertNotSame( $token, $new );
		$this->assertCount( 1, $this->previews() );
	}

	/**
	 * When the checked rows would make values contain each other, confirm should show a new preview with those rows unchecked and marked.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_a_refused_loop_shows_a_new_preview_with_the_rows_marked(): void {
		// Arrange.
		$json  = $this->fileOf(
			array(
				$this->rowOf( 'a', 'formatted-text', 'See [reusable_value name="b"]' ),
				$this->rowOf( 'b', 'formatted-text', 'See [reusable_value name="a"]' ),
			)
		);
		$token = $this->preview( $json );
		$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'a', 'b' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertNull( Plugin::store()->find( 'a' ) );
		$this->assertStringContainsString( 'This would make a value contain itself: a, b, a.', $html );
		$path = $this->xpath( $html );
		$this->assertSame( 2, $this->countAt( $path, '//input[@name="rv_names[]"]' ) );
		$this->assertSame( 0, $this->countAt( $path, '//input[@name="rv_names[]"][@checked]' ) );
		$this->assertStringContainsString( 'with: b', (string) $this->textAt( $path, '//tr[@data-name="a"]//span[contains(@class,"rv-note")]' ) );
		$this->assertNotSame( $token, $this->tokenIn( $html ) );
		$this->assertCount( 1, $this->previews() );
	}

	/**
	 * When a value changed after the preview, confirm should restore nothing and show a new preview.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_a_change_after_the_preview_shows_a_new_preview(): void {
		// Arrange.
		$token = $this->preview( $this->fileOf( array( $this->rowOf( 'fresh', 'short-text', 'new' ) ) ) );
		$this->createValue( 'late', Type::ShortText, 'a' );
		$this->request( 'backup-confirm', array( 'rv_token' => $token, 'rv_names' => array( 'fresh' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.

		// Act.
		$html = $this->submit();

		// Assert.
		$this->assertNull( Plugin::store()->find( 'fresh' ) );
		$this->assertStringContainsString( 'changed after', $html );
		$this->assertNotSame( $token, $this->tokenIn( $html ) );
	}

	/**
	 * When a manager asks for the backup, handle should send the file with its headers, and end the request.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_download_sends_the_backup_file(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555' );
		$this->request( 'backup-download', array() );
		ob_start();
		$tab = $this->tab();

		// Act.
		try {
			$tab->handle();
		} finally {
			$out = (string) ob_get_clean();
		}

		// Assert.
		$data = json_decode( $out, true );
		$this->assertIsArray( $data );
		$this->assertSame( 'reusable-values-backup', $data['format'] );
		$this->assertSame( array( 'phone' ), array_column( $data['values'], 'name' ) );
		$this->assertSame( 1, $this->finished );
		$this->assertContains( 'Content-Type: application/json; charset=utf-8', $this->headers );
		$this->assertMatchesRegularExpression( '/^Content-Disposition: attachment; filename="reusable-values-backup-\d{8}-\d{6}\.json"$/m', implode( "\n", $this->headers ) );
		$this->assertInstanceOf( BackupFile::class, BackupFile::parse( $out ) );
	}

	/**
	 * When the values cannot be read, handle should send no file, and the page should say why.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_download_shows_an_error_when_the_values_cannot_be_read(): void {
		// Arrange.
		global $wpdb;
		$this->createValue( 'phone', Type::ShortText, '555' );
		$this->request( 'backup-download', array() );
		$table = ( new Db( $wpdb ) )->table( 'values' );
		$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table, $table . '_away' ) );

		// Act.
		try {
			$html = $this->submit();
		} finally {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table . '_away', $table ) );
		}

		// Assert.
		$this->assertSame( array(), $this->headers );
		$this->assertSame( 0, $this->finished );
		$this->assertStringContainsString( 'The values could not be read.', (string) $this->textAt( $this->xpath( $html ), '//*[@role="alert"]' ) );
	}

	/**
	 * When the file is built, the headers should say its length, and the length should be the file's.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_download_says_the_length_of_the_file(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555' );
		$this->request( 'backup-download', array() );
		ob_start();
		$tab = $this->tab();

		// Act.
		try {
			$tab->handle();
		} finally {
			$out = (string) ob_get_clean();
		}

		// Assert.
		$this->assertContains( 'Content-Length: ' . strlen( $out ), $this->headers );
	}

	/**
	 * When the server's temporary storage refuses a write, handle should send no file, and the page should blame the storage, not the database.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_download_blames_the_storage_when_a_write_is_refused(): void {
		// Arrange.
		stream_wrapper_register( 'rvfull', RefusingStream::class );
		$this->createValue( 'phone', Type::ShortText, '555' );
		$this->request( 'backup-download', array() );
		ob_start();
		$tab = $this->tab( static fn() => fopen( 'rvfull://file', 'w+' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A stream that refuses.

		// Act.
		try {
			$tab->handle();
			$sent = (string) ob_get_contents();
			ob_clean();
			$tab->render();
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			stream_wrapper_unregister( 'rvfull' );
		}

		// Assert.
		$this->assertSame( '', $sent );
		$this->assertSame( array(), $this->headers );
		$this->assertSame( 0, $this->finished );
		$this->assertStringContainsString( 'temporary storage', (string) $this->textAt( $this->xpath( $html ), '//*[@role="alert"]' ) );
	}

	/**
	 * When the history cannot be read after the values were read, handle should send no file at all, so that a cut backup is never offered, and the page should say so.
	 *
	 * Method under test: {@see BackupTab::handle()}
	 */
	public function test_download_sends_nothing_when_the_history_fails_after_the_values(): void {
		// Arrange.
		$this->createValue( 'phone', Type::ShortText, '555' );
		$this->request( 'backup-download', array() );
		$break = static function ( string $query ): string {
			if ( str_contains( $query, 'reusable_values_history' ) && str_contains( $query, 'ORDER BY' ) && str_contains( $query, 'LIMIT' ) ) {
				return 'SELECT * FROM reusable_values_does_not_exist';
			}
			return $query;
		};
		add_filter( 'query', $break );
		ob_start();
		$tab = $this->tab();

		// Act.
		try {
			$tab->handle();
			$sent = (string) ob_get_contents();
			ob_clean();
			$tab->render();
			$html = (string) ob_get_contents();
		} finally {
			remove_filter( 'query', $break );
			ob_end_clean();
		}

		// Assert.
		$this->assertSame( '', $sent );
		$this->assertSame( array(), $this->headers );
		$this->assertSame( 0, $this->finished );
		$this->assertStringContainsString( 'The history could not be read.', (string) $this->textAt( $this->xpath( $html ), '//*[@role="alert"]' ) );
	}

	// endregion handle

	/**
	 * Makes a tab whose upload check, headers and end of request are recorded.
	 *
	 * @param callable():mixed|null $openStream Opens the stream that holds the file, or null for the default.
	 */
	private function tab( ?callable $openStream = null ): BackupTab {
		return new BackupTab(
			Plugin::store(),
			$this->historyReader(),
			new Exporter( Plugin::store(), $this->historyReader(), static fn(): Sources => Plugin::sources() ),
			new RouteDetector(),
			function (): void {
				++$this->finished;
			},
			function ( string $line ): void {
				$this->headers[] = $line;
			},
			fn(): bool => $this->uploaded,
			$openStream
		);
	}

	/**
	 * Sets the request variables of a posted action. The files stay as they are.
	 *
	 * @param string              $action The `rv_action` value.
	 * @param array<string,mixed> $fields The other fields.
	 * @param array<string,mixed> $files  What to put in `$_FILES`.
	 * @param string|null         $nonce  The token, or null for none. By default a genuine one.
	 */
	private function request( string $action, array $fields, array $files = array(), ?string $nonce = '' ): void {
		$post = array_merge( array( 'rv_action' => $action ), $fields );
		if ( null !== $nonce ) {
			$post['_wpnonce'] = '' === $nonce ? wp_create_nonce( 'reusable-values-' . $action ) : $nonce;
		}
		$_GET                      = wp_slash( array( 'page' => 'reusable-values', 'tab' => 'backup' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		$_POST                     = wp_slash( $post );
		$_REQUEST                  = array_merge( $_GET, $_POST );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_FILES                    = $files;
	}

	/**
	 * Handles the request, and gives the HTML the tab prints after it.
	 */
	private function submit(): string {
		$tab = $this->tab();
		$tab->handle();
		ob_start();
		try {
			$tab->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Handles the request and gives the address it redirects to.
	 */
	private function redirectOf(): string {
		try {
			$this->submit();
		} catch ( RedirectException $e ) {
			return $e->url;
		}
		$this->fail( 'The request did not redirect.' );
	}

	/**
	 * Prints the tab for a plain request.
	 *
	 * @param array<string,string> $get The query string.
	 */
	private function show( array $get = array() ): string {
		$_GET                      = wp_slash( array_merge( array( 'page' => 'reusable-values', 'tab' => 'backup' ), $get ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short line.
		$_POST                     = array();
		$_REQUEST                  = $_GET;
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_FILES                    = array();
		ob_start();
		try {
			$tab = $this->tab();
			$tab->handle();
			$tab->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Uploads a file's text as the tab receives it and gives the `$_FILES` for it.
	 *
	 * @param string $json The file's text.
	 * @param string $name The name the browser sent.
	 * @return array<string,mixed>
	 */
	private function uploadOf( string $json, string $name = 'backup.json' ): array {
		$path = (string) tempnam( sys_get_temp_dir(), 'rvb' );
		file_put_contents( $path, $json );
		$this->files[] = $path;

		return array(
			'rv_backup_file' => array(
				'name'     => $name,
				'type'     => 'application/json',
				'tmp_name' => $path,
				'error'    => UPLOAD_ERR_OK,
				'size'     => strlen( $json ),
			),
		);
	}

	/**
	 * Uploads a file and gives the token of the preview the tab made.
	 *
	 * @param string $json The file's text.
	 * @param string $name The name the browser sent.
	 */
	private function preview( string $json, string $name = 'backup.json' ): string {
		$this->request( 'backup-upload', array(), $this->uploadOf( $json, $name ) );
		$html = $this->submit();

		return $this->tokenIn( $html );
	}

	/**
	 * Gives the token in the confirm form of a page.
	 *
	 * @param string $html The page.
	 */
	private function tokenIn( string $html ): string {
		return (string) $this->attributeAt( $this->xpath( $html ), '//input[@name="rv_token"]', 'value' );
	}

	/**
	 * Gives the names of the previews that are kept.
	 *
	 * @return list<string>
	 */
	private function previews(): array {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $wpdb->esc_like( '_transient_reusable_values_preview_' ) . '%' ) );

		return array_values( array_map( static fn( $name ): string => substr( (string) $name, strlen( '_transient_' ) ), $names ) );
	}

	/**
	 * Removes every preview.
	 */
	private function forgetPreviews(): void {
		foreach ( $this->previews() as $name ) {
			delete_transient( $name );
		}
		wp_cache_flush();
	}

	/**
	 * Gives the entries of one value, oldest first.
	 *
	 * @param string $name The value's name.
	 * @return list<\ReusableValues\Store\HistoryEntry>
	 */
	private function entriesOf( string $name ): array {
		return array_reverse( $this->historyReader()->page( new \ReusableValues\Store\HistoryQuery( array( 'value' ), $name ), 100 ) );
	}
}
