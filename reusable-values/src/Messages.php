<?php
/**
 * The messages for every error code.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an error code into a sentence, and hands the browser the sentences that its own checks need.
 */
final class Messages {

	/**
	 * Every code that has a message: the validation table, the refusals of the value store, the backup checks, and the problems of stored values.
	 *
	 * @var list<string>
	 */
	public const CODES = array(
		'blank',
		'number_any',
		'number_min',
		'number_max',
		'number_between',
		'range_order',
		'one_line',
		'too_long',
		'email',
		'web_link',
		'not_text',
		'html_removed',
		'name_invalid',
		'name_taken',
		'type_fixed',
		'type_differs_from_deleted',
		'type_unknown',
		'limits_exclude_value',
		'limits_order',
		'limits_invalid',
		'label_blank',
		'label_too_long',
		'description_blank',
		'description_too_long',
		'changed_since',
		'gone',
		'required',
		'in_use',
		'nothing_to_restore',
		'not_saved',
		'loop',
		'damaged',
		'missing',
		'type_mismatch',
		'value_invalid',
		'backup_not_json',
		'backup_wrong_format',
		'backup_newer',
		'backup_missing',
		'backup_wrong_types',
		'backup_duplicate',
		'backup_too_big',
		'backup_cut_short',
		'backup_low_memory',
		'backup_expired',
		'backup_changed',
		'upload_none',
		'upload_too_large',
		'upload_failed',
	);

	/**
	 * The codes whose sentences the browser needs: the checks it repeats, and the loop message it shows when the server reports one.
	 */
	private const FOR_BROWSER = array(
		'blank',
		'number_any',
		'number_min',
		'number_max',
		'number_between',
		'range_order',
		'one_line',
		'too_long',
		'email',
		'web_link',
		'name_invalid',
		'limits_order',
		'limits_invalid',
		'label_blank',
		'label_too_long',
		'description_blank',
		'description_too_long',
		'loop',
	);

	/**
	 * Gives the message for a code, with its numbers and names filled in.
	 *
	 * The result is plain text: callers escape it where they print it.
	 *
	 * @param string                   $code   The error code.
	 * @param array<string,int|string> $params The numbers and names for the placeholders `{min}`, `{max}`, `{max_length}` and `{names}`.
	 */
	public static function text( string $code, array $params = array() ): string {
		$template = self::all()[ $code ] ?? __( 'Something went wrong. Try again.', 'reusable-values' );
		$map      = array();
		foreach ( $params as $key => $value ) {
			$map[ '{' . $key . '}' ] = (string) $value;
		}

		// One pass over the template, so that a name that looks like a placeholder is never filled in a second time.
		return strtr( $template, $map );
	}

	/**
	 * Gives the sentences the browser needs, with their placeholders left in.
	 *
	 * @return array<string,string> Code to sentence.
	 */
	public static function templates(): array {
		$all = self::all();
		$out = array();
		foreach ( self::FOR_BROWSER as $code ) {
			$out[ $code ] = $all[ $code ];
		}

		return $out;
	}

	/**
	 * Gives every sentence, with its placeholders.
	 *
	 * @return array<string,string>
	 */
	private static function all(): array {
		return array(
			'blank'                     => __( 'Enter a value.', 'reusable-values' ),
			'number_any'                => __( 'Enter a whole number, such as 25.', 'reusable-values' ),
			'number_min'                => __( 'Enter a whole number of {min} or more.', 'reusable-values' ),
			'number_max'                => __( 'Enter a whole number of {max} or less.', 'reusable-values' ),
			'number_between'            => __( 'Enter a whole number from {min} to {max}.', 'reusable-values' ),
			'range_order'               => __( 'The first number must be no higher than the second.', 'reusable-values' ),
			'one_line'                  => __( 'Use one line of text, with no line breaks.', 'reusable-values' ),
			'too_long'                  => __( 'Use {max_length} characters or fewer.', 'reusable-values' ),
			'email'                     => __( 'Enter one email address, such as name@example.com.', 'reusable-values' ),
			'web_link'                  => __( 'Enter a full web address that starts with https:// or http://.', 'reusable-values' ),
			'not_text'                  => __( 'This text is not valid. Use plain text.', 'reusable-values' ),
			'html_removed'              => __( 'Some formatting is not allowed here and was removed. Check the text below, then save again.', 'reusable-values' ),
			'name_invalid'              => __( 'Use lowercase letters, digits and hyphens, start with a letter, and keep it to 64 characters or fewer.', 'reusable-values' ),
			'name_taken'                => __( 'A value with this name already exists.', 'reusable-values' ),
			'type_fixed'                => __( 'The type of a value cannot be changed. Create a new value instead.', 'reusable-values' ),
			'type_differs_from_deleted' => __( 'A deleted value had this name with another type. Use that type, or choose another name.', 'reusable-values' ),
			'type_unknown'              => __( 'Choose one of the types in the list.', 'reusable-values' ),
			'limits_exclude_value'      => __( 'These limits would rule out the current value. Change the value first, or choose wider limits.', 'reusable-values' ),
			'limits_order'              => __( 'The minimum must be no higher than the maximum.', 'reusable-values' ),
			'limits_invalid'            => __( 'Enter whole numbers for the limits. A maximum length must be at least 1.', 'reusable-values' ),
			'label_blank'               => __( 'Enter a label.', 'reusable-values' ),
			'label_too_long'            => __( 'Use 200 characters or fewer for the label.', 'reusable-values' ),
			'description_blank'         => __( 'Enter a description.', 'reusable-values' ),
			'description_too_long'      => __( 'Use 1,000 characters or fewer for the description.', 'reusable-values' ),
			'changed_since'             => __( 'Someone else saved this value after you opened it. The form shows what you typed, and under each field they changed, what they saved. Check them, then save again.', 'reusable-values' ),
			'gone'                      => __( 'This value no longer exists.', 'reusable-values' ),
			'required'                  => __( 'Plugin code depends on this value, so it cannot be deleted.', 'reusable-values' ),
			'in_use'                    => __( 'This value is still used, so it cannot be deleted. See the list under Where it is used.', 'reusable-values' ),
			'nothing_to_restore'        => __( 'There is nothing to restore.', 'reusable-values' ),
			'not_saved'                 => __( 'The change could not be saved. Try again, and check the database if it keeps happening.', 'reusable-values' ),
			'loop'                      => __( 'This would make a value contain itself: {names}.', 'reusable-values' ),
			'damaged'                   => __( 'The stored value is damaged, so the plugin does not use it.', 'reusable-values' ),
			'missing'                   => __( 'The value is gone from the database, so the plugin does not use it.', 'reusable-values' ),
			'type_mismatch'             => __( 'The stored type is not the type the code expects, so the plugin does not use it.', 'reusable-values' ),
			'value_invalid'             => __( 'The value does not fit the type and limits of this value.', 'reusable-values' ),
			'backup_not_json'           => __( 'The file is not a backup file. It could not be read as JSON.', 'reusable-values' ),
			'backup_wrong_format'       => __( 'The file is not a backup file of this plugin.', 'reusable-values' ),
			'backup_newer'              => __( 'The file was made by a newer version of this plugin. Update the plugin, then try again.', 'reusable-values' ),
			'backup_missing'            => __( 'The file is not a whole backup file: a part that every backup has is missing.', 'reusable-values' ),
			'backup_wrong_types'        => __( 'The file is not a whole backup file: a part of it holds the wrong kind of data.', 'reusable-values' ),
			'backup_duplicate'          => __( 'The file lists the same value name more than once, so it cannot be trusted.', 'reusable-values' ),
			'backup_too_big'            => __( 'The file is too big to restore. The most this plugin reads is 32 MB.', 'reusable-values' ),
			'backup_cut_short'          => __( 'The file is cut short: it stops before the end of a backup file. It was probably not saved or sent in full. Download the backup again, then use the new file.', 'reusable-values' ),
			'backup_low_memory'         => __( 'This file is too big to read in the memory this server gives the plugin. Use the file as it was downloaded: a file that was reformatted or edited needs much more memory.', 'reusable-values' ),
			'backup_expired'            => __( 'This preview expired or was already used, so you need to ask for the file again: choose it and select Show the preview.', 'reusable-values' ),
			'backup_changed'            => __( 'Values changed after the preview was made, so nothing was restored. Check the new preview below, then restore again.', 'reusable-values' ),
			'upload_none'               => __( 'Choose a backup file first.', 'reusable-values' ),
			'upload_too_large'          => __( 'The file is larger than this server accepts. The limit is {limit}.', 'reusable-values' ),
			'upload_failed'             => __( 'The file could not be read. Try uploading it again.', 'reusable-values' ),
		);
	}
}
