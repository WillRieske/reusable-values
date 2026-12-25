<?php
/**
 * The form for adding and editing a value: what is posted, what is saved, and what is printed.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\InvalidLimits;
use ReusableValues\Core\Limits;
use ReusableValues\Core\Type;
use ReusableValues\Core\Validator;
use ReusableValues\Core\Validation;
use ReusableValues\Messages;
use ReusableValues\Registry\Registration;
use ReusableValues\Registry\Registry;
use ReusableValues\Shortcode\ValueRenderer;
use ReusableValues\Store\Actor;
use ReusableValues\Store\Draft;
use ReusableValues\Store\Outcome;
use ReusableValues\Store\StoredValue;
use ReusableValues\Store\ValueStore;

/**
 * Turns posted text into a draft for the store, and prints the form with its errors and its conflict notes.
 *
 * The typed fields travel as a map from the field's name, such as `label`, to the text as it was typed.
 *
 * @phpstan-type Report array{fields:array<string,string>,summary:list<array{id:?string,text:string}>,cleaned:bool,value_text:?string}
 */
final class ValueForm {

	/**
	 * The fields of the form. A posted field is `rv_` and its name.
	 *
	 * @var list<string>
	 */
	public const FIELDS = array( 'name', 'type', 'value', 'value_to', 'min', 'max', 'max_length', 'label', 'description', 'reason', 'version' );

	/**
	 * The fields that a person must fill in when the form has them.
	 *
	 * @var list<string>
	 */
	private const REQUIRED_FIELDS = array( 'name', 'value', 'label', 'description' );

	/**
	 * The buttons of the formatted editor, which are the only ones whose HTML the cleaner keeps.
	 */
	private const EDITOR_BUTTONS = array( 'bold', 'italic', 'link', 'bullist', 'numlist' );

	/**
	 * The id of the formatted editor.
	 */
	private const EDITOR_ID = 'rv-value';

	/**
	 * Creates the form.
	 *
	 * @param ValueStore $store    The store.
	 * @param Registry   $registry Tells which values are required.
	 */
	public function __construct(
		private readonly ValueStore $store,
		private readonly Registry $registry
	) {
	}

	/**
	 * Gives the types and their names, in the order of the list.
	 *
	 * @return array<string,string> Slug to name.
	 */
	public static function typeChoices(): array {
		$choices = array();
		foreach ( Type::cases() as $type ) {
			$choices[ $type->value ] = self::typeLabel( $type );
		}

		return $choices;
	}

	/**
	 * Gives the name of a type, such as "Whole number".
	 *
	 * @param Type $type The type.
	 */
	public static function typeLabel( Type $type ): string {
		return match ( $type ) {
			Type::WholeNumber   => __( 'Whole number', 'reusable-values' ),
			Type::NumberRange   => __( 'Number range', 'reusable-values' ),
			Type::ShortText     => __( 'Short text', 'reusable-values' ),
			Type::FormattedText => __( 'Formatted text', 'reusable-values' ),
			Type::Email         => __( 'Email', 'reusable-values' ),
			Type::WebLink       => __( 'Web link', 'reusable-values' ),
		};
	}

	/**
	 * Reads the typed fields from posted data that has already had its slashes removed.
	 *
	 * @param array<mixed> $posted The posted fields.
	 * @return array<string,string> Every field with its line breaks as line feeds, and an empty text for any that is missing or is not text.
	 */
	public static function typedFromPost( array $posted ): array {
		$typed = array();
		foreach ( self::FIELDS as $field ) {
			$raw = $posted[ 'rv_' . $field ] ?? '';
			// A browser posts each line break of a textarea as CRLF, though it counted it as one character. Keep one form, so that what is stored is what was counted.
			$typed[ $field ] = is_string( $raw ) ? (string) preg_replace( '/\r\n?/', "\n", $raw ) : '';
		}

		return $typed;
	}

	/**
	 * Gives the typed fields that a stored value would have been typed as.
	 *
	 * @param StoredValue $stored The stored value.
	 * @return array<string,string>
	 */
	public static function typedFromStored( StoredValue $stored ): array {
		$typed = array_fill_keys( self::FIELDS, '' );
		$type  = $stored->typeOrNull();

		$typed['name']        = $stored->name;
		$typed['type']        = $stored->type;
		$typed['value']       = $stored->value;
		$typed['label']       = $stored->label;
		$typed['description'] = $stored->description;
		$typed['version']     = (string) $stored->version;
		if ( Type::NumberRange === $type ) {
			$parts = json_decode( $stored->value, true );
			if ( is_array( $parts ) && 2 === count( $parts ) && is_int( $parts[0] ) && is_int( $parts[1] ) ) {
				$typed['value']    = (string) $parts[0];
				$typed['value_to'] = (string) $parts[1];
			}
		}
		$limits = $stored->limitsOrNull();
		if ( null !== $limits ) {
			$typed['min']        = null === $limits->min ? '' : (string) $limits->min;
			$typed['max']        = null === $limits->max ? '' : (string) $limits->max;
			$typed['max_length'] = null === $limits->maxLength ? '' : (string) $limits->maxLength;
		}

		return $typed;
	}

	/**
	 * Creates a value from the typed fields.
	 *
	 * @param array<string,string> $typed The typed fields.
	 * @param Actor                $actor Who saves it.
	 */
	public function create( array $typed, Actor $actor ): Outcome {
		$draft = $this->draft( $typed, null );
		if ( $draft instanceof Outcome ) {
			return $draft;
		}

		return $this->store->create( $draft, $actor, trim( $typed['reason'] ) );
	}

	/**
	 * Changes a value from the typed fields. A required value keeps the limits, label and description that its code gave.
	 *
	 * @param array<string,string> $typed The typed fields, with the version the form carried.
	 * @param Actor                $actor Who saves it.
	 */
	public function update( array $typed, Actor $actor ): Outcome {
		$draft = $this->draft( $typed, $this->registry->get( $typed['name'] ) );
		if ( $draft instanceof Outcome ) {
			return $draft;
		}

		return $this->store->update( $draft, (int) $typed['version'], $actor, trim( $typed['reason'] ) );
	}

	/**
	 * Prints the form: the fields for the type, the errors, and the conflict notes.
	 *
	 * @param string               $mode     `add` or `edit`.
	 * @param array<string,string> $typed    What to show in the fields.
	 * @param Outcome|null         $outcome  The refusal to show, if there was one.
	 * @param StoredValue|null     $stored   The value as stored, for an edit.
	 * @param int                  $version  The version the form carries.
	 * @param Registration|null    $required The registration, when plugin code requires the value.
	 */
	public function render( string $mode, array $typed, ?Outcome $outcome, ?StoredValue $stored, int $version, ?Registration $required ): void {
		$type = Type::tryFrom( $typed['type'] );
		if ( null === $type ) {
			return;
		}
		$report = $this->report( $outcome, $type );
		if ( $report['cleaned'] && null !== $report['value_text'] ) {
			$typed['value'] = $report['value_text'];
		}
		$conflict = null !== $outcome && null !== $outcome->current && isset( $outcome->errors['form'] ) && 'changed_since' === $outcome->errors['form'];
		$stale    = $conflict ? $this->stale( $outcome->current, $typed, null !== $required ) : array();

		$url = 'add' === $mode ? Page::url( array( 'add' => '1' ) ) : Page::url( array( 'edit' => $typed['name'] ) );
		printf(
			'<form method="post" action="%1$s" id="rv-form" class="rv-form" data-type="%2$s" data-required="%3$s" data-limits="%4$s">',
			esc_url( $url ),
			esc_attr( $type->value ),
			null === $required ? '0' : '1',
			esc_attr( null === $required ? '' : $required->limits->toJson() )
		);
		wp_nonce_field( 'reusable-values-' . $mode, '_wpnonce', false );
		printf( '<input type="hidden" name="rv_action" value="%s">', esc_attr( $mode ) );
		printf( '<input type="hidden" name="rv_type" value="%s">', esc_attr( $type->value ) );
		if ( 'edit' === $mode ) {
			printf( '<input type="hidden" name="rv_name" value="%s">', esc_attr( $typed['name'] ) );
			printf( '<input type="hidden" name="rv_version" value="%d">', (int) $version );
		}

		$this->summary( $report );
		self::requiredKey();
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->nameRow( $mode, $typed, $report );
		$this->typeRow( $type );
		$this->valueRow( $type, $typed, $report, $stale, $stored, $required );
		if ( null === $required ) {
			$this->limitsRow( $type, $typed, $report, $stale );
			$this->textRow( 'label', __( 'Label', 'reusable-values' ), $typed['label'], __( 'Names the value in lists and on this page.', 'reusable-values' ), $report, $stale );
			$this->textareaRow( 'description', __( 'Description', 'reusable-values' ), $typed['description'], __( 'Says what the value is for. It is shown under the value\'s field.', 'reusable-values' ), $report, $stale );
		} else {
			$this->requiredRows( $type, $required );
		}
		$this->textRow( 'reason', __( 'Reason', 'reusable-values' ), $typed['reason'], __( 'Optional. It is kept in the history with this change.', 'reusable-values' ), $report, array() );
		echo '</tbody></table>';

		submit_button(
			'add' === $mode ? __( 'Add value', 'reusable-values' ) : __( 'Save changes', 'reusable-values' ),
			'primary',
			'submit',
			false,
			array(
				'id'               => 'rv-save',
				'aria-describedby' => 'rv-save-status',
			)
		);
		echo ' <span id="rv-save-status" class="rv-save-status" role="status"></span>';
		if ( 'edit' === $mode ) {
			printf( ' <a class="button" href="%s">%s</a>', esc_url( Page::url() ), esc_html__( 'Cancel', 'reusable-values' ) );
		}
		echo '</form>';
	}

	/**
	 * Gives the limits and label and description that a draft is built from, or the refusal when the limits cannot be built.
	 *
	 * @param array<string,string> $typed    The typed fields.
	 * @param Registration|null    $required The registration, for a required value being edited.
	 */
	private function draft( array $typed, ?Registration $required ): Draft|Outcome {
		$type = Type::tryFrom( $typed['type'] );
		if ( null === $type ) {
			return Outcome::refused( array( 'type' => 'type_unknown' ) );
		}
		$value = Type::NumberRange === $type ? array( $typed['value'], $typed['value_to'] ) : $typed['value'];
		if ( null !== $required ) {
			return new Draft( $typed['name'], $type, $value, $required->limits, $required->label, $required->description );
		}
		try {
			$limits = Limits::fromTyped( $type, $typed );
		} catch ( InvalidLimits $e ) {
			return Outcome::refused( array( 'limits' => $e->reason ) );
		}

		return new Draft( $typed['name'], $type, $value, $limits, $typed['label'], $typed['description'] );
	}

	/**
	 * Works out what to show for a refusal.
	 *
	 * @param Outcome|null $outcome The refusal, or null for a fresh form.
	 * @param Type         $type    The form's type.
	 * @return Report
	 */
	private function report( ?Outcome $outcome, Type $type ): array {
		$report = array(
			'fields'     => array(),
			'summary'    => array(),
			'cleaned'    => false,
			'value_text' => null,
		);
		if ( null === $outcome || $outcome->saved ) {
			return $report;
		}
		foreach ( $outcome->errors as $key => $error ) {
			$key   = (string) $key;
			$text  = $this->messageFor( $error, $outcome );
			$field = match ( $key ) {
				'name', 'value', 'limits', 'label', 'description' => $key,
				default => null,
			};
			if ( $error instanceof Validation && 'html_removed' === $error->error ) {
				$report['cleaned']    = true;
				$report['value_text'] = $error->cleaned;
			}
			if ( null !== $field ) {
				$report['fields'][ $field ] = $text;
			}
			$report['summary'][] = array(
				'id'   => null === $field ? null : ( 'limits' === $field ? $this->firstLimitId( $type ) : 'rv-' . $field ),
				'text' => $text,
			);
		}

		return $report;
	}

	/**
	 * Gives the message for one refusal.
	 *
	 * @param Validation|string $error   The refusal: the validator's result, or a code.
	 * @param Outcome           $outcome The outcome, for the names of a loop.
	 */
	private function messageFor( Validation|string $error, Outcome $outcome ): string {
		if ( $error instanceof Validation ) {
			return Messages::text( $error->error ?? 'not_saved', $error->params );
		}
		if ( 'loop' === $error ) {
			return Messages::text( 'loop', array( 'names' => implode( ' → ', $outcome->loop ) ) );
		}

		return Messages::text( $error );
	}

	/**
	 * Gives the id of the first limits input, which the error summary links to.
	 *
	 * @param Type $type The type.
	 */
	private function firstLimitId( Type $type ): string {
		return $type->isNumeric() ? 'rv-min' : 'rv-max-length';
	}

	/**
	 * Finds the fields whose stored text differs from what was typed, after someone else saved.
	 *
	 * @param StoredValue          $current  The value as stored now.
	 * @param array<string,string> $typed    What was typed.
	 * @param bool                 $required Whether the value is required, which leaves out the fields the code sets.
	 * @return array<string,string> Field to the stored text, for the fields that differ.
	 */
	private function stale( StoredValue $current, array $typed, bool $required ): array {
		$now   = self::typedFromStored( $current );
		$type  = $current->typeOrNull();
		$stale = array();
		if ( Validator::trim( $typed['value'] ) !== Validator::trim( $now['value'] ) || Validator::trim( $typed['value_to'] ) !== Validator::trim( $now['value_to'] ) ) {
			// Formatted text is shown as stored, so a change of markup alone can be seen and copied.
			$stale['value'] = null === $type || Type::FormattedText === $type ? $current->value : ValueRenderer::plain( $type, $current->value );
		}
		if ( ! $required ) {
			foreach ( array( 'min', 'max', 'max_length' ) as $key ) {
				if ( Validator::trim( $typed[ $key ] ) !== $now[ $key ] ) {
					$stale['limits'] = $this->limitsText( $current );
					break;
				}
			}
			foreach ( array( 'label', 'description' ) as $key ) {
				if ( Validator::trim( $typed[ $key ] ) !== Validator::trim( $now[ $key ] ) ) {
					$stale[ $key ] = $now[ $key ];
				}
			}
		}

		return $stale;
	}

	/**
	 * Describes a value's limits in words.
	 *
	 * @param StoredValue $stored The stored value.
	 */
	private function limitsText( StoredValue $stored ): string {
		$limits = $stored->limitsOrNull();
		if ( null === $limits ) {
			return $stored->limits;
		}
		$parts = array();
		if ( null !== $limits->min ) {
			/* translators: %d: the lowest number allowed. */
			$parts[] = sprintf( __( 'minimum %d', 'reusable-values' ), $limits->min );
		}
		if ( null !== $limits->max ) {
			/* translators: %d: the highest number allowed. */
			$parts[] = sprintf( __( 'maximum %d', 'reusable-values' ), $limits->max );
		}
		if ( null !== $limits->maxLength ) {
			/* translators: %d: the longest text allowed, in characters. */
			$parts[] = sprintf( __( 'maximum length %d', 'reusable-values' ), $limits->maxLength );
		}

		return array() === $parts ? __( 'no limits', 'reusable-values' ) : implode( ', ', $parts );
	}

	/**
	 * Prints the error summary, which is an alert with a link to each field.
	 *
	 * @param Report $report What to show.
	 */
	private function summary( array $report ): void {
		if ( array() === $report['summary'] ) {
			return;
		}
		echo '<div class="notice notice-error rv-error-summary" id="rv-error-summary" role="alert" tabindex="-1"><p><strong>' . esc_html__( 'The value was not saved.', 'reusable-values' ) . '</strong></p><ul>';
		foreach ( $report['summary'] as $item ) {
			echo '<li>';
			if ( null === $item['id'] ) {
				echo esc_html( $item['text'] );
			} else {
				printf( '<a href="#%1$s">%2$s</a>', esc_attr( $item['id'] ), esc_html( $item['text'] ) );
			}
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Prints the name: an input when adding, and plain text afterwards.
	 *
	 * @param string               $mode   `add` or `edit`.
	 * @param array<string,string> $typed  What was typed.
	 * @param Report               $report What to show.
	 */
	private function nameRow( string $mode, array $typed, array $report ): void {
		if ( 'edit' === $mode ) {
			printf(
				'<tr><th scope="row">%1$s</th><td><code id="rv-name-text">%2$s</code><p class="description">%3$s</p></td></tr>',
				esc_html__( 'Name', 'reusable-values' ),
				esc_html( $typed['name'] ),
				esc_html__( 'The name is fixed once the value is created.', 'reusable-values' )
			);
			return;
		}
		$this->open( 'name', __( 'Name', 'reusable-values' ) );
		printf(
			'<input type="text" id="rv-name" name="rv_name" value="%s" class="regular-text" maxlength="64" autocapitalize="none" autocomplete="off" spellcheck="false"',
			esc_attr( $typed['name'] )
		);
		$this->describe( 'name', $report );
		echo '>';
		$this->close( 'name', __( 'Lowercase letters, digits and hyphens, starting with a letter. It goes in the shortcode, and it cannot be changed later.', 'reusable-values' ), $report, array() );
	}

	/**
	 * Prints the type as text, which is fixed.
	 *
	 * @param Type $type The type.
	 */
	private function typeRow( Type $type ): void {
		printf(
			'<tr><th scope="row">%1$s</th><td><span id="rv-type-text">%2$s</span></td></tr>',
			esc_html__( 'Type', 'reusable-values' ),
			esc_html( self::typeLabel( $type ) )
		);
	}

	/**
	 * Prints the value's input or inputs, or the editor.
	 *
	 * @param Type                 $type     The type.
	 * @param array<string,string> $typed    What was typed.
	 * @param Report               $report What to show.
	 * @param array<string,string> $stale    The stored text of the fields someone else changed.
	 * @param StoredValue|null     $stored   The stored value, for its description.
	 * @param Registration|null    $required The registration, for a required value.
	 */
	private function valueRow( Type $type, array $typed, array $report, array $stale, ?StoredValue $stored, ?Registration $required ): void {
		$help = null !== $stored ? $stored->description : ( null !== $required ? $required->description : $this->typeHelp( $type ) );
		if ( Type::NumberRange === $type ) {
			echo '<tr><th scope="row">' . esc_html__( 'Value', 'reusable-values' ) . ' ' . wp_kses_post( self::requiredMark() ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Value', 'reusable-values' ) . '</legend>';
			printf(
				'<label for="rv-value">%1$s</label> <input type="text" id="rv-value" name="rv_value" value="%2$s" class="small-text" inputmode="numeric" autocomplete="off"',
				esc_html__( 'From', 'reusable-values' ),
				reusable_values_escape_text( $typed['value'] )
			);
			$this->describe( 'value', $report );
			printf(
				'> <label for="rv-value-to">%1$s</label> <input type="text" id="rv-value-to" name="rv_value_to" value="%2$s" class="small-text" inputmode="numeric" autocomplete="off"',
				esc_html__( 'To', 'reusable-values' ),
				reusable_values_escape_text( $typed['value_to'] )
			);
			$this->describe( 'value', $report );
			echo '>';
			echo '</fieldset>';
			$this->close( 'value', $help, $report, $stale );
			return;
		}
		// The editor takes no attributes, so for formatted text the label itself says that the field is required.
		$this->open( 'value', __( 'Value', 'reusable-values' ), Type::FormattedText === $type ? __( '(required)', 'reusable-values' ) : '' );
		if ( Type::FormattedText === $type ) {
			$this->editor( $typed['value'] );
		} else {
			printf(
				'<input type="text" id="rv-value" name="rv_value" value="%1$s" class="regular-text"%2$s',
				reusable_values_escape_text( $typed['value'] ),
				match ( $type ) {
					Type::WholeNumber           => ' inputmode="numeric" autocomplete="off"',
					Type::Email, Type::WebLink  => ' autocapitalize="none" autocomplete="off" spellcheck="false"',
					default                     => '',
				}
			);
			$this->describe( 'value', $report );
			echo '>';
		}
		$this->close( 'value', $help, $report, $stale );
	}

	/**
	 * Prints the limits inputs for the types that have limits.
	 *
	 * @param Type                 $type  The type.
	 * @param array<string,string> $typed What was typed.
	 * @param Report               $report What to show.
	 * @param array<string,string> $stale The stored text of the fields someone else changed.
	 */
	private function limitsRow( Type $type, array $typed, array $report, array $stale ): void {
		if ( ! $type->isNumeric() && ! $type->isText() ) {
			return;
		}
		echo '<tr><th scope="row">' . esc_html__( 'Limits', 'reusable-values' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Limits', 'reusable-values' ) . '</legend>';
		if ( $type->isNumeric() ) {
			printf(
				'<label for="rv-min">%1$s</label> <input type="text" id="rv-min" name="rv_min" value="%2$s" class="small-text" inputmode="numeric" autocomplete="off"',
				esc_html__( 'Minimum', 'reusable-values' ),
				reusable_values_escape_text( $typed['min'] )
			);
			$this->describe( 'limits', $report );
			printf(
				'> <label for="rv-max">%1$s</label> <input type="text" id="rv-max" name="rv_max" value="%2$s" class="small-text" inputmode="numeric" autocomplete="off"',
				esc_html__( 'Maximum', 'reusable-values' ),
				reusable_values_escape_text( $typed['max'] )
			);
			$this->describe( 'limits', $report );
			echo '>';
			$help = __( 'Optional. Leave a box empty for no limit.', 'reusable-values' );
		} else {
			printf(
				'<label for="rv-max-length">%1$s</label> <input type="text" id="rv-max-length" name="rv_max_length" value="%2$s" class="small-text" inputmode="numeric" autocomplete="off"',
				esc_html__( 'Maximum length', 'reusable-values' ),
				reusable_values_escape_text( $typed['max_length'] )
			);
			$this->describe( 'limits', $report );
			echo '>';
			$help = __( 'The most characters the value may have.', 'reusable-values' );
		}
		echo '</fieldset>';
		$this->close( 'limits', $help, $report, $stale );
	}

	/**
	 * Prints a one-line text input with its label, help and error.
	 *
	 * @param string               $field  The field's name.
	 * @param string               $label  The label.
	 * @param string               $text   The text in the input.
	 * @param string               $help   The help text.
	 * @param Report               $report What to show.
	 * @param array<string,string> $stale  The stored text of the fields someone else changed.
	 */
	private function textRow( string $field, string $label, string $text, string $help, array $report, array $stale ): void {
		$this->open( $field, $label );
		printf(
			'<input type="text" id="rv-%1$s" name="rv_%1$s" value="%2$s" class="regular-text"',
			esc_attr( $field ),
			reusable_values_escape_text( $text )
		);
		$this->describe( $field, $report );
		echo '>';
		$this->close( $field, $help, $report, $stale );
	}

	/**
	 * Prints a text area with its label, help and error.
	 *
	 * @param string               $field The field's name.
	 * @param string               $label The label.
	 * @param string               $text  The text in the area.
	 * @param string               $help  The help text.
	 * @param Report               $report What to show.
	 * @param array<string,string> $stale The stored text of the fields someone else changed.
	 */
	private function textareaRow( string $field, string $label, string $text, string $help, array $report, array $stale ): void {
		$this->open( $field, $label );
		printf( '<textarea id="rv-%1$s" name="rv_%1$s" rows="3" class="large-text"', esc_attr( $field ) );
		$this->describe( $field, $report );
		echo '>' . esc_textarea( $text ) . '</textarea>';
		$this->close( $field, $help, $report, $stale );
	}

	/**
	 * Prints the limits, label and description of a required value as text, with the reason they cannot be edited.
	 *
	 * @param Type         $type     The type.
	 * @param Registration $required The registration.
	 */
	private function requiredRows( Type $type, Registration $required ): void {
		$limits = $required->limits;
		$parts  = array();
		if ( null !== $limits->min ) {
			/* translators: %d: the lowest number allowed. */
			$parts[] = sprintf( __( 'minimum %d', 'reusable-values' ), $limits->min );
		}
		if ( null !== $limits->max ) {
			/* translators: %d: the highest number allowed. */
			$parts[] = sprintf( __( 'maximum %d', 'reusable-values' ), $limits->max );
		}
		if ( $type->isText() && null !== $limits->maxLength ) {
			/* translators: %d: the longest text allowed, in characters. */
			$parts[] = sprintf( __( 'maximum length %d', 'reusable-values' ), $limits->maxLength );
		}
		if ( $type->isNumeric() || $type->isText() ) {
			printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html__( 'Limits', 'reusable-values' ), esc_html( array() === $parts ? __( 'No limits', 'reusable-values' ) : ucfirst( implode( ', ', $parts ) ) ) );
		}
		printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html__( 'Label', 'reusable-values' ), reusable_values_escape_text( $required->label ) );
		printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html__( 'Description', 'reusable-values' ), reusable_values_escape_text( $required->description ) );
		printf( '<tr><td colspan="2"><p class="description rv-required-note">%s</p></td></tr>', esc_html__( 'Plugin code sets these, so they can\'t be edited here. You can change the value.', 'reusable-values' ) );
	}

	/**
	 * Prints the formatted editor, limited to the buttons whose HTML the cleaner keeps.
	 *
	 * @param string $content The HTML to start with.
	 */
	private function editor( string $content ): void {
		add_filter( 'teeny_mce_buttons', array( self::class, 'editorButtons' ), 10, 2 );
		wp_editor(
			$content,
			self::EDITOR_ID,
			array(
				'textarea_name' => 'rv_value',
				'media_buttons' => false,
				'teeny'         => true,
				'textarea_rows' => 10,
				'quicktags'     => array( 'buttons' => 'strong,em,link,ul,ol,li' ),
			)
		);
	}

	/**
	 * Limits the formatted editor's toolbar, and leaves every other editor's alone.
	 *
	 * @param array<int,string> $buttons  The toolbar WordPress would use.
	 * @param string            $editorId The editor's id.
	 * @return array<int,string>
	 */
	public static function editorButtons( array $buttons, string $editorId ): array {
		return self::EDITOR_ID === $editorId ? self::EDITOR_BUTTONS : $buttons;
	}

	/**
	 * Gives the help text for a type, shown under the value when there is no description yet.
	 *
	 * @param Type $type The type.
	 */
	private function typeHelp( Type $type ): string {
		return match ( $type ) {
			Type::WholeNumber   => __( 'A whole number, such as 25.', 'reusable-values' ),
			Type::NumberRange   => __( 'Two whole numbers, the first no higher than the second.', 'reusable-values' ),
			Type::ShortText     => __( 'One line of plain text.', 'reusable-values' ),
			Type::FormattedText => __( 'Paragraphs, bold, italic, links and lists. Another value can be included with its shortcode.', 'reusable-values' ),
			Type::Email         => __( 'One email address.', 'reusable-values' ),
			Type::WebLink       => __( 'A full address that starts with https:// or http://.', 'reusable-values' ),
		};
	}

	/**
	 * Prints the attributes that tie an input to its help and its error, and mark it invalid when it is.
	 *
	 * @param string $field  The field's name.
	 * @param Report $report What to show.
	 */
	private function describe( string $field, array $report ): void {
		printf( ' aria-describedby="rv-%1$s-help rv-%1$s-error"', esc_attr( $field ) );
		if ( in_array( $field, self::REQUIRED_FIELDS, true ) ) {
			echo ' aria-required="true"';
		}
		if ( isset( $report['fields'][ $field ] ) ) {
			echo ' aria-invalid="true"';
		}
	}

	/**
	 * Opens a row: the label cell and the start of the input cell.
	 *
	 * @param string $field The field's name, which the label points to.
	 * @param string $label The label.
	 * @param string $aside Text after the label for screen readers only, or an empty text for none.
	 */
	private function open( string $field, string $label, string $aside = '' ): void {
		$mark  = in_array( $field, self::REQUIRED_FIELDS, true ) ? ' ' . self::requiredMark() : '';
		$aside = '' === $aside ? '' : ' <span class="screen-reader-text">' . esc_html( $aside ) . '</span>';
		printf( '<tr><th scope="row"><label for="rv-%1$s">%2$s%3$s</label>%4$s</th><td>', esc_attr( $field ), esc_html( $label ), wp_kses_post( $aside ), wp_kses_post( $mark ) );
	}

	/**
	 * Gives the asterisk that marks a required field. Screen readers skip it, because the input itself says that it is required.
	 */
	public static function requiredMark(): string {
		return '<span class="rv-required" aria-hidden="true">*</span>';
	}

	/**
	 * Prints the line that says what the asterisk means.
	 */
	public static function requiredKey(): void {
		printf(
			'<p class="rv-required-key">%s</p>',
			wp_kses_post(
				/* translators: %s: the asterisk that marks a required field. */
				sprintf( __( 'Fields marked %s are required.', 'reusable-values' ), '<span class="rv-required">*</span>' )
			)
		);
	}

	/**
	 * Prints the help, the error element and the conflict note, and closes the row.
	 *
	 * @param string               $field The field's name.
	 * @param string               $help  The help text.
	 * @param Report               $report What to show.
	 * @param array<string,string> $stale The stored text of the fields someone else changed.
	 */
	private function close( string $field, string $help, array $report, array $stale ): void {
		if ( '' !== $help ) {
			printf( '<p class="description" id="rv-%1$s-help">%2$s</p>', esc_attr( $field ), reusable_values_escape_text( $help ) );
		}
		printf( '<p class="rv-error" id="rv-%1$s-error">%2$s</p>', esc_attr( $field ), esc_html( $report['fields'][ $field ] ?? '' ) );
		if ( isset( $stale[ $field ] ) ) {
			printf(
				'<div class="rv-stored" data-stored-for="%1$s"><p><strong>%2$s</strong></p><p>%3$s <code>%4$s</code></p></div>',
				esc_attr( $field ),
				esc_html__( 'Someone else saved this field. Saving now replaces it.', 'reusable-values' ),
				esc_html__( 'What they saved:', 'reusable-values' ),
				reusable_values_escape_text( $stale[ $field ] )
			);
		}
		echo '</td></tr>';
	}
}
