<?php
/**
 * Helpers that build backup files for the backup tests.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Tests\Integration\Backup;

/**
 * Builds the text of a backup file, as the exporter would write it, so that a test can change one part of it.
 */
trait BackupFixtures {

	/**
	 * Gives the text of a backup file.
	 *
	 * @param list<array<string,mixed>> $values The rows of the `values` list.
	 * @param array<string,mixed>       $header Keys that replace or add to the top level of the file.
	 */
	protected function fileOf( array $values, array $header = array() ): string {
		return (string) json_encode(
			array_merge(
				array(
					'format'         => 'reusable-values-backup',
					'format_version' => 1,
					'created_at'     => '2026-12-24T12:00:00Z',
					'plugin_version' => '0.1.0',
					'values'         => $values,
					'woocommerce'    => array(),
					'history'        => array(),
				),
				$header
			)
		);
	}

	/**
	 * Gives one row of the `values` list.
	 *
	 * @param string                     $name        The name.
	 * @param string                     $type        The type's code.
	 * @param string                     $value       The value as stored.
	 * @param array<string,mixed>|string $limits      The limits.
	 * @param string                     $label       The label.
	 * @param string                     $description The description.
	 * @return array<string,mixed>
	 */
	protected function rowOf( string $name, string $type, string $value, array|string $limits = array(), string $label = 'A label', string $description = 'A description.' ): array {
		return array(
			'name'        => $name,
			'type'        => $type,
			'value'       => $value,
			'limits'      => $limits,
			'label'       => $label,
			'description' => $description,
		);
	}
}
