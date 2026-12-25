<?php
/**
 * Tests for registering required values from code.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Registry;

use PHPUnit\Framework\Attributes\DataProvider;
use ReusableValues\ChangeLog;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Route;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Plugin;
use ReusableValues\Registry\Registry;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Db;
use ReusableValues\Store\Draft;
use ReusableValues\Store\History;
use ReusableValues\Store\Schema;
use ReusableValues\Store\ValueStore;
use ReusableValues\Tests\Integration\IntegrationTestCase;
use ReusableValues\WpHtmlCleaner;

/**
 * Checks what a plugin may register, when, and how clashes are settled.
 */
final class RegistryTest extends IntegrationTestCase {

	use RegistersValues;

	/**
	 * The store.
	 *
	 * @var ValueStore
	 */
	private ValueStore $store;

	/**
	 * The registry under test.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Builds the objects, makes sure the tables exist and starts listening for developer warnings.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$this->installTables();
		$db             = new Db( $wpdb );
		$this->store    = new ValueStore( $db, new History( $db, new ChangeLog() ), new Schema( $db ), new Validator( new WpHtmlCleaner() ) );
		$this->registry = new Registry( $this->store, new Validator( new WpHtmlCleaner() ) );
		$this->listenForWarnings();
	}

	/**
	 * Stops listening and empties the plugin's own registry, which one test fills.
	 */
	protected function tearDown(): void {
		$this->stopListening();
		Plugin::registry()->clear();
		remove_all_filters( 'gettext' );
		parent::tearDown();
	}

	// region register

	/**
	 * When a plugin registers a value inside the init action, register should keep it with the default as stored text.
	 *
	 * Method under test: {@see Registry::register()}
	 */
	public function test_a_value_registered_in_the_init_action_is_kept(): void {
		// Arrange.
		$args = $this->settings( array( 'default' => 15 ) );

		// Act.
		$result = $this->registerInInit( $this->registry, 'processing-days', $args );

		// Assert.
		$registration = $this->registry->get( 'processing-days' );
		$this->assertTrue( $result );
		$this->assertSame( array(), $this->wrong );
		$this->assertNotNull( $registration );
		$this->assertSame( Type::WholeNumber, $registration->type );
		$this->assertSame( '15', $registration->default );
		$this->assertSame( '{"min":0,"max":100}', $registration->limits->toJson() );
		$this->assertSame( 'Processing days', $registration->label );
		$this->assertSame( array( 'processing-days' ), array_keys( $this->registry->all() ) );
	}

	/**
	 * When a range is registered with a list of two numbers, register should keep its default as the stored range text.
	 *
	 * Method under test: {@see Registry::register()}
	 */
	public function test_a_range_default_is_kept_as_stored_text(): void {
		// Arrange.
		$args = array(
			'type'        => 'number-range',
			'default'     => array( 8, 10 ),
			'label'       => 'Guests',
			'description' => 'The usual number of guests.',
		);

		// Act.
		$result = $this->registerInInit( $this->registry, 'usual-guests', $args );

		// Assert.
		$this->assertTrue( $result );
		$this->assertSame( '[8,10]', $this->registry->get( 'usual-guests' )?->default );
	}

	/**
	 * When register is called outside the init action, register should fail with a developer warning and keep nothing.
	 *
	 * Method under test: {@see Registry::register()}
	 */
	public function test_registering_outside_the_init_action_fails_with_a_warning(): void {
		// Arrange.
		$args = $this->settings();

		// Act.
		$result = $this->registry->register( 'processing-days', $args );

		// Assert.
		$this->assertFalse( $result );
		$this->assertSame( array( 'reusable_values_register' ), $this->wrong );
		$this->assertSame( array(), $this->registry->all() );
	}

	/**
	 * When the settings cannot be used, register should fail with a developer warning and keep nothing.
	 *
	 * Method under test: {@see Registry::register()}
	 *
	 * @param string               $name The name.
	 * @param array<string, mixed> $args The settings.
	 */
	#[DataProvider( 'unusableSettings' )]
	public function test_unusable_settings_fail_with_a_warning( string $name, array $args ): void {
		// Arrange. The provider built the settings.

		// Act.
		$result = $this->registerInInit( $this->registry, $name, $args );

		// Assert.
		$this->assertFalse( $result );
		$this->assertSame( array( 'reusable_values_register' ), $this->wrong );
		$this->assertSame( array(), $this->registry->all() );
	}

	/**
	 * Gives settings that must be refused.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	public static function unusableSettings(): array {
		$base = array(
			'type'        => 'whole-number',
			'default'     => 10,
			'min'         => 0,
			'max'         => 100,
			'label'       => 'Processing days',
			'description' => 'How long an order takes.',
		);
		return array(
			'an unknown type'                   => array( 'processing-days', array_merge( $base, array( 'type' => 'decimal' ) ) ),
			'a missing type'                    => array( 'processing-days', array_diff_key( $base, array( 'type' => 1 ) ) ),
			'limits in the wrong order'         => array(
				'processing-days',
				array_merge(
					$base,
					array(
						'min' => 50,
						'max' => 5,
					)
				),
			),
			'a limit the type does not have'    => array( 'processing-days', array_merge( $base, array( 'max_length' => 5 ) ) ),
			'a default that breaks its limits'  => array( 'processing-days', array_merge( $base, array( 'default' => 101 ) ) ),
			'a default of the wrong kind'       => array( 'processing-days', array_merge( $base, array( 'default' => 'ten' ) ) ),
			'a missing default'                 => array( 'processing-days', array_diff_key( $base, array( 'default' => 1 ) ) ),
			'a missing label'                   => array( 'processing-days', array_diff_key( $base, array( 'label' => 1 ) ) ),
			'a blank label'                     => array( 'processing-days', array_merge( $base, array( 'label' => '  ' ) ) ),
			'a missing description'             => array( 'processing-days', array_diff_key( $base, array( 'description' => 1 ) ) ),
			'a name that is not valid'          => array( 'Processing Days', $base ),
			'a label of 201 characters'         => array( 'processing-days', array_merge( $base, array( 'label' => str_repeat( 'a', 201 ) ) ) ),
			'a description of 1,001 characters' => array( 'processing-days', array_merge( $base, array( 'description' => str_repeat( 'a', 1001 ) ) ) ),
			'a setting nobody knows'            => array( 'processing-days', array_merge( $base, array( 'maximum' => 5 ) ) ),
		);
	}

	/**
	 * When the same settings are registered twice, register should succeed both times without a warning.
	 *
	 * Method under test: {@see Registry::register()}
	 */
	public function test_the_same_settings_twice_succeed_quietly(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );

		// Act.
		$again = $this->registerInInit( $this->registry, 'processing-days', $this->settings( array( 'label' => '  Processing days ' ) ) );

		// Assert.
		$this->assertTrue( $again );
		$this->assertSame( array(), $this->wrong );
	}

	/**
	 * When different settings are registered for one name, register should fail with a warning and keep the first.
	 *
	 * Method under test: {@see Registry::register()}
	 */
	public function test_different_settings_twice_fail_and_keep_the_first(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );

		// Act.
		$again = $this->registerInInit( $this->registry, 'processing-days', $this->settings( array( 'default' => 11 ) ) );

		// Assert.
		$this->assertFalse( $again );
		$this->assertSame( array( 'reusable_values_register' ), $this->wrong );
		$this->assertSame( '10', $this->registry->get( 'processing-days' )?->default );
	}

	/**
	 * When the person's language differs from the site's, a label given with the translation function should be the site's language.
	 *
	 * Method under test: {@see Registry::open()}
	 */
	public function test_the_label_is_in_the_site_language_not_the_persons(): void {
		// Arrange. The filter makes each translated text show the language it was translated into.
		$user = $this->asManager();
		update_user_meta( $user, 'locale', 'de_DE' );
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		set_current_screen( 'dashboard' );
		add_filter(
			'gettext',
			static fn( string $text ): string => $text . '@' . determine_locale()
		);
		$registry = $this->registry;
		add_action(
			'reusable_values_init',
			static function () use ( $registry ): void {
				$registry->register(
					'processing-days',
					array(
						'type'        => 'whole-number',
						'default'     => 10,
						// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- The test only needs a text that goes through the translation filter.
						'label'       => __( 'Processing days', 'reusable-values' ),
						'description' => 'How long an order takes.',
					)
				);
			}
		);

		// Act.
		try {
			$persons_language = determine_locale();
			$registry->open();
		} finally {
			unset( $GLOBALS['current_screen'] );
		}

		// Assert.
		$this->assertSame( 'de_DE', $persons_language );
		$this->assertSame( 'Processing days@en_US', $registry->get( 'processing-days' )?->label );
	}

	// endregion register

	// region open

	/**
	 * When the init action has run, open should tell the store which values are required, so that they cannot be deleted.
	 *
	 * Method under test: {@see Registry::open()}
	 */
	public function test_open_tells_the_store_which_values_are_required(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );
		$created = $this->store->create( new Draft( 'processing-days', Type::WholeNumber, '10', Limits::fromArray( Type::WholeNumber, array() ), 'Processing days', 'How long.' ), new Actor( 1, 'Pat', Route::Admin ) );

		// Act.
		$outcome = $this->store->delete( 'processing-days', (int) $created->current?->version, static fn(): array => array(), new Actor( 1, 'Pat', Route::Admin ) );

		// Assert.
		$this->assertSame( array( 'form' => 'required' ), $outcome->errors );
	}

	/**
	 * When registering is attempted after open has finished, register should fail again.
	 *
	 * Method under test: {@see Registry::open()}
	 */
	public function test_open_closes_registering_when_it_is_done(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );

		// Act.
		$late = $this->registry->register( 'other-value', $this->settings() );

		// Assert.
		$this->assertFalse( $late );
		$this->assertNull( $this->registry->get( 'other-value' ) );
	}

	// endregion open

	// region clear

	/**
	 * When registrations were made, clear should drop every one of them.
	 *
	 * Method under test: {@see Registry::clear()}
	 */
	public function test_clear_drops_every_registration(): void {
		// Arrange.
		$this->registerInInit( $this->registry, 'processing-days', $this->settings() );

		// Act.
		$this->registry->clear();

		// Assert.
		$this->assertSame( array(), $this->registry->all() );
		$this->assertNull( $this->registry->get( 'processing-days' ) );
	}

	// endregion clear

	// region reusable_values_register

	/**
	 * When the public function is called inside the init action, it should register in the plugin's own registry.
	 *
	 * Method under test: {@see reusable_values_register()}
	 */
	public function test_the_public_function_registers_in_the_plugins_registry(): void {
		// Arrange.
		$result = null;
		add_action(
			'reusable_values_init',
			function () use ( &$result ): void {
				$result = reusable_values_register( 'processing-days', $this->settings() );
			}
		);

		// Act.
		Plugin::registry()->open();

		// Assert.
		$this->assertTrue( $result );
		$this->assertNotNull( Plugin::registry()->get( 'processing-days' ) );
	}

	// endregion reusable_values_register
}
