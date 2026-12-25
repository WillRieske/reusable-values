<?php
/**
 * The values other plugins' code registered during this request.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Registry;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\InvalidLimits;
use ReusableValues\Core\LabelRules;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Name;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Store\ValueStore;

/**
 * Collects registrations while the `reusable_values_init` action runs and refuses everything else.
 */
final class Registry {

	/**
	 * The settings a registration may hold.
	 */
	private const KEYS = array( 'type', 'default', 'min', 'max', 'max_length', 'label', 'description' );

	/**
	 * What was registered, by name.
	 *
	 * @var array<string,Registration>
	 */
	private array $registrations = array();

	/**
	 * Whether the init action is running.
	 *
	 * @var bool
	 */
	private bool $isOpen = false;

	/**
	 * Whether the init action has run, so that the registrations are complete.
	 *
	 * @var bool
	 */
	private bool $opened = false;

	/**
	 * Creates the registry.
	 *
	 * @param ValueStore $store     The store, which learns which values are required.
	 * @param Validator  $validator Checks defaults.
	 */
	public function __construct( private readonly ValueStore $store, private readonly Validator $validator ) {
	}

	/**
	 * Tells whether the init action is running or has run, so that a read of a registered value finds its registration.
	 */
	public function hasOpened(): bool {
		return $this->isOpen || $this->opened;
	}

	/**
	 * Gives every registration.
	 *
	 * @return array<string,Registration>
	 */
	public function all(): array {
		return $this->registrations;
	}

	/**
	 * Gives one registration, or null.
	 *
	 * @param string $name The name.
	 */
	public function get( string $name ): ?Registration {
		return $this->registrations[ $name ] ?? null;
	}

	/**
	 * Runs the init action, in the site's language, and tells the store which values are required.
	 *
	 * A label that code gives with a translation function is then the site's language, not that of the person whose
	 * page it is, so two people with different languages never cause an update each.
	 */
	public function open(): void {
		$switched     = determine_locale() !== get_locale() && switch_to_locale( get_locale() );
		$this->isOpen = true;
		try {
			do_action( 'reusable_values_init' );
		} finally {
			$this->isOpen = false;
			$this->opened = true;
			if ( $switched ) {
				restore_previous_locale();
			}
		}
		$this->store->setRequired( $this->all() );
	}

	/**
	 * Registers one value. It fails with a developer warning when the init action is not running or the settings cannot be used.
	 *
	 * @param string               $name The name.
	 * @param array<string, mixed> $args The settings.
	 * @return bool Whether the value is registered with exactly these settings.
	 */
	public function register( string $name, array $args ): bool {
		if ( ! $this->isOpen ) {
			return $this->refuse( $name, 'Values can only be registered inside the reusable_values_init action.' );
		}
		$registration = $this->build( $name, $args );
		if ( is_string( $registration ) ) {
			return $this->refuse( $name, $registration );
		}
		$first = $this->registrations[ $name ] ?? null;
		if ( null === $first ) {
			$this->registrations[ $name ] = $registration;
			return true;
		}
		if ( $this->same( $first, $registration ) ) {
			return true;
		}
		return $this->refuse( $name, 'It was already registered with other settings, and the first ones are kept.' );
	}

	/**
	 * For tests only: drops every registration.
	 */
	public function clear(): void {
		$this->registrations = array();
		$this->store->setRequired( array() );
	}

	/**
	 * Checks the settings and builds the registration.
	 *
	 * @param string               $name The name.
	 * @param array<string, mixed> $args The settings.
	 * @return Registration|string The registration, or what is wrong.
	 */
	private function build( string $name, array $args ): Registration|string {
		if ( ! Name::isValid( $name ) ) {
			return 'The name is not valid.';
		}
		foreach ( array_keys( $args ) as $key ) {
			if ( ! in_array( $key, self::KEYS, true ) ) {
				return 'The setting "' . $key . '" is not known.';
			}
		}
		$type = is_string( $args['type'] ?? null ) ? Type::tryFrom( $args['type'] ) : null;
		if ( null === $type ) {
			return 'The type is missing or unknown.';
		}
		try {
			$limits = Limits::fromArray( $type, array_intersect_key( $args, array_flip( array( 'min', 'max', 'max_length' ) ) ) );
		} catch ( InvalidLimits $e ) {
			return 'The limits cannot be used (' . $e->reason . ' in ' . $e->field . ').';
		}
		$label       = $this->text( 'label', $args['label'] ?? null );
		$description = $this->text( 'description', $args['description'] ?? null );
		if ( null === $label || null === $description ) {
			return 'The label and the description are required, and may be at most ' . LabelRules::LABEL_LENGTH . ' and ' . LabelRules::DESCRIPTION_LENGTH . ' characters.';
		}
		try {
			$checked = $this->validator->check( $type, $limits, $this->validator->fromNative( $type, $args['default'] ?? null ) );
		} catch ( \InvalidArgumentException ) {
			return 'The default does not suit the type.';
		}
		if ( ! $checked->isValid() ) {
			return 'The default does not meet the type and its limits (' . (string) $checked->error . ').';
		}
		return new Registration( $name, $type, (string) $checked->value, $limits, $label, $description );
	}

	/**
	 * Trims a label or description and checks it against the rule the store uses.
	 *
	 * @param string $field `label` or `description`.
	 * @param mixed  $text  What the code gave.
	 */
	private function text( string $field, mixed $text ): ?string {
		return is_string( $text ) ? LabelRules::clean( $field, $text ) : null;
	}

	/**
	 * Whether two registrations of one name say the same.
	 *
	 * @param Registration $a One registration.
	 * @param Registration $b Another.
	 */
	private function same( Registration $a, Registration $b ): bool {
		return $a->type === $b->type
			&& $a->default === $b->default
			&& $a->label === $b->label
			&& $a->description === $b->description
			&& $a->limits->toJson() === $b->limits->toJson();
	}

	/**
	 * Warns the developer and gives false.
	 *
	 * @param string $name    The name.
	 * @param string $message What is wrong.
	 */
	private function refuse( string $name, string $message ): bool {
		// 0.1.0 is the version that introduced this message, which is what WordPress wants here, not the running version.
		_doing_it_wrong( 'reusable_values_register', esc_html( 'The value "' . $name . '" was not registered. ' . $message ), '0.1.0' );
		return false;
	}
}
