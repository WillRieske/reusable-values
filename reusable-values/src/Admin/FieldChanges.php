<?php
/**
 * Prints the fields that a restore would change, for the Backup preview and the History confirmation.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a list of changed fields, each with the text before and the text after, into HTML.
 *
 * A text longer than the window shows a window around the place where the two texts first differ, and a details element with the whole text, so that a person
 * can see everything a restore writes.
 */
final class FieldChanges {

	/**
	 * How many characters of a text one window shows.
	 */
	public const SHORT = 200;

	/**
	 * How many characters before the first difference a cut text still shows.
	 */
	private const CONTEXT = 40;

	/**
	 * Gives the heading of a field, with its colon.
	 *
	 * @param string $field The field: value, type, limits, label or description.
	 */
	public static function name( string $field ): string {
		return match ( $field ) {
			'value'  => __( 'Value:', 'reusable-values' ),
			'type'   => __( 'Type:', 'reusable-values' ),
			'limits' => __( 'Limits:', 'reusable-values' ),
			'label'  => __( 'Label:', 'reusable-values' ),
			default  => __( 'Description:', 'reusable-values' ),
		};
	}

	/**
	 * Gives the HTML of one side of a list of changes: a line for each field with the text on that side.
	 *
	 * @param list<array{field:string,old:string,new:string}> $changes The changes.
	 * @param string                                          $side    `old` for the text on the site, `new` for the text a restore writes.
	 * @return string HTML, escaped.
	 */
	public static function side( array $changes, string $side ): string {
		$html = '';
		foreach ( $changes as $change ) {
			$texts = self::excerpts( $change['old'], $change['new'] );
			$short = 'old' === $side ? $texts[0] : $texts[1];
			$full  = 'old' === $side ? $change['old'] : $change['new'];
			$html .= sprintf( '<div><strong>%s</strong> %s%s</div>', esc_html( self::name( $change['field'] ) ), reusable_values_escape_text( $short ), self::details( $short !== $full, $full ) );
		}

		return $html;
	}

	/**
	 * Gives the HTML of a list of changes where each line shows the text before and the text after.
	 *
	 * @param list<array{field:string,old:string,new:string}> $changes The changes.
	 * @return string HTML, escaped.
	 */
	public static function lines( array $changes ): string {
		$html = '';
		foreach ( $changes as $change ) {
			$texts = self::excerpts( $change['old'], $change['new'] );
			$more  = $texts[0] !== $change['old'] || $texts[1] !== $change['new'];
			$html .= sprintf(
				'<div class="rv-field-change"><strong>%1$s</strong> <span class="rv-before">%2$s</span> &rarr; <span class="rv-after">%3$s</span>%4$s</div>',
				esc_html( self::name( $change['field'] ) ),
				self::shown( $texts[0] ),
				self::shown( $texts[1] ),
				self::details( $more, $change['old'], $change['new'] )
			);
		}

		return $html;
	}

	/**
	 * Cuts two texts that differ for the table, around the place where they first differ, so that the difference is always in view.
	 *
	 * @param string $old The text on the site.
	 * @param string $new The text a restore writes.
	 * @return array{0:string,1:string}
	 */
	public static function excerpts( string $old, string $new ): array { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.newFound -- Old and new are the plain names.
		$longest = max( mb_strlen( $old, 'UTF-8' ), mb_strlen( $new, 'UTF-8' ) );
		if ( $longest <= self::SHORT ) {
			return array( $old, $new );
		}
		// Find the first byte that differs, then step back to the start of its character. Comparing character by character takes seconds on a long text.
		$byte = strspn( $old ^ $new, "\0" );
		while ( $byte > 0 && ( self::isInsideCharacter( $old, $byte ) || self::isInsideCharacter( $new, $byte ) ) ) {
			--$byte;
		}
		$start = max( 0, mb_strlen( substr( $old, 0, $byte ), 'UTF-8' ) - self::CONTEXT );

		return array( self::window( $old, $start ), self::window( $new, $start ) );
	}

	/**
	 * Gives a text escaped for HTML, or "(none)" in italics when it is empty.
	 *
	 * @param string $text The text.
	 */
	private static function shown( string $text ): string {
		return '' === $text ? '<em>' . esc_html( EntryView::NONE ) . '</em>' : reusable_values_escape_text( $text );
	}

	/**
	 * Gives a details element that holds whole texts, or nothing when the windows already show them whole.
	 *
	 * @param bool        $needed Whether a window left something out.
	 * @param string      $first  The first text, or the only one.
	 * @param string|null $second The second text, or null when the element holds one text.
	 * @return string HTML, escaped.
	 */
	private static function details( bool $needed, string $first, ?string $second = null ): string {
		if ( ! $needed ) {
			return '';
		}
		$body = '<div class="rv-full-text">' . reusable_values_escape_text( $first ) . '</div>';
		if ( null !== $second ) {
			$body .= '<div class="rv-full-text">' . reusable_values_escape_text( $second ) . '</div>';
		}

		return '<details class="rv-full"><summary>' . esc_html__( 'Show the whole text', 'reusable-values' ) . '</summary>' . $body . '</details>';
	}

	/**
	 * Tells whether a byte of a UTF-8 text continues a character that began before it.
	 *
	 * @param string $text The text.
	 * @param int    $at   The position of the byte.
	 */
	private static function isInsideCharacter( string $text, int $at ): bool {
		return $at < strlen( $text ) && 0x80 === ( ord( $text[ $at ] ) & 0xC0 );
	}

	/**
	 * Gives one window of a text, with dots where text was left out.
	 *
	 * @param string $text  The text.
	 * @param int    $start The first character.
	 */
	private static function window( string $text, int $start ): string {
		$part = mb_substr( $text, $start, self::SHORT, 'UTF-8' );

		return ( $start > 0 ? '...' : '' ) . $part . ( mb_strlen( $text, 'UTF-8' ) > $start + self::SHORT ? '...' : '' );
	}
}
