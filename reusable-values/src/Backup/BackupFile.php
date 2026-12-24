<?php
/**
 * A backup file that has been read.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Backup;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Core\Limits;
use ReusableValues\Core\Name;
use ReusableValues\Core\Type;

/**
 * The value rows of a backup file. A restore reads nothing else: the history and the store's entries in the file are for people.
 */
final class BackupFile {

	/**
	 * The most bytes a file may have. It is the only size limit.
	 */
	public const MAX_BYTES = 33554432;

	/**
	 * What separates the values from the rest in a file this plugin wrote: the exporter writes the values first and the store's entries after them.
	 *
	 * It cannot occur inside a JSON text, because a quote inside a text is written with a backslash.
	 */
	private const MARKER = '],"woocommerce":[';

	/**
	 * How many times the text's size PHP's memory may need to decode it as arrays. A long history, which has many short texts, is the worst case: about 20.
	 */
	private const MEMORY_FACTOR = 20;

	/**
	 * The name the file gives its format.
	 */
	public const FORMAT = 'reusable-values-backup';

	/**
	 * The newest version of the format this plugin reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The keys every value row must have, and that hold text.
	 */
	private const TEXT_KEYS = array( 'name', 'type', 'value', 'label', 'description' );

	/**
	 * Creates the file. Use {@see self::parse()} or {@see self::fromRows()}.
	 *
	 * @param list<array{name:string,type:string,value:string,limits:string,label:string,description:string,item:?RestoreItem,problem:?string}> $rows The value rows, each with its item when it can be restored, or with the reason it cannot.
	 */
	private function __construct( public readonly array $rows ) {
	}

	/**
	 * Reads a file's text.
	 *
	 * A row with an invalid name, an unknown type or damaged limits does not spoil the file: it becomes a row that cannot be restored.
	 *
	 * @param string $json The file's text.
	 * @return self|string The file, or the code of the message that says why it is refused.
	 */
	public static function parse( string $json ): self|string {
		if ( strlen( $json ) > self::MAX_BYTES ) {
			return 'backup_too_big';
		}
		wp_raise_memory_limit( 'admin' );
		$data = self::decode( $json );
		if ( is_string( $data ) ) {
			return $data;
		}
		foreach ( array( 'format', 'format_version', 'values' ) as $key ) {
			if ( ! array_key_exists( $key, $data ) ) {
				return 'backup_missing';
			}
		}
		if ( ! is_string( $data['format'] ) || ! is_int( $data['format_version'] ) || ! is_array( $data['values'] ) || ! array_is_list( $data['values'] ) ) {
			return 'backup_wrong_types';
		}
		if ( self::FORMAT !== $data['format'] ) {
			return 'backup_wrong_format';
		}
		if ( $data['format_version'] > self::VERSION ) {
			return 'backup_newer';
		}
		if ( $data['format_version'] < 1 ) {
			return 'backup_wrong_types';
		}

		$rows = array();
		$seen = array();
		foreach ( $data['values'] as $row ) {
			if ( ! is_array( $row ) ) {
				return 'backup_wrong_types';
			}
			$checked = self::rowOf( $row );
			if ( is_string( $checked ) ) {
				return $checked;
			}
			if ( isset( $seen[ $checked['name'] ] ) ) {
				return 'backup_duplicate';
			}
			$seen[ $checked['name'] ] = true;
			$rows[]                   = $checked;
		}

		return new self( $rows );
	}

	/**
	 * Decodes the part of the file that a restore reads.
	 *
	 * A file with the marker is decoded only up to it, closed with the end of the object, after a check that the whole file ends the way the plugin ends it. A file without the marker, which someone
	 * reformatted or edited, is decoded whole when enough memory is left.
	 *
	 * @param string $json The file's text.
	 * @return array<mixed>|string The decoded top level, or the code of the message that says why the file is refused.
	 */
	private static function decode( string $json ): array|string {
		$marker = strpos( $json, self::MARKER );
		if ( false !== $marker ) {
			if ( ! str_ends_with( rtrim( substr( $json, -8 ) ), ']}' ) ) {
				return 'backup_cut_short';
			}
			$json  = substr( $json, 0, $marker + 1 );
			$json .= '}';
		}
		if ( ! self::fitsInMemory( strlen( $json ) ) ) {
			return 'backup_low_memory';
		}
		$data = json_decode( $json, true );

		return is_array( $data ) ? $data : 'backup_not_json';
	}

	/**
	 * Tells whether PHP has the memory to decode a text of this size, so that a file never ends the request with a fatal error.
	 *
	 * @param int $bytes The text's size.
	 */
	private static function fitsInMemory( int $bytes ): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		return $limit <= 0 || $bytes * self::MEMORY_FACTOR <= $limit - memory_get_usage();
	}

	/**
	 * Builds a file from rows that {@see self::parse()} read earlier and a person's preview kept.
	 *
	 * @param array<mixed> $kept The kept rows, each with the six texts.
	 * @return self|null The file, or null when a kept row is not in the form that {@see self::rows} documents.
	 */
	public static function fromRows( array $kept ): ?self {
		$rows = array();
		foreach ( $kept as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}
			$built = self::build( $row );
			if ( null === $built ) {
				return null;
			}
			$rows[] = $built;
		}

		return new self( $rows );
	}

	/**
	 * Gives the rows as plain data that {@see self::fromRows()} reads, without the items.
	 *
	 * @return list<array{name:string,type:string,value:string,limits:string,label:string,description:string}>
	 */
	public function toKept(): array {
		return array_map(
			static fn( array $row ): array => array(
				'name'        => $row['name'],
				'type'        => $row['type'],
				'value'       => $row['value'],
				'limits'      => $row['limits'],
				'label'       => $row['label'],
				'description' => $row['description'],
			),
			$this->rows
		);
	}

	/**
	 * Checks one row of the file and builds it.
	 *
	 * @param array<mixed> $row The row as decoded.
	 * @return array{name:string,type:string,value:string,limits:string,label:string,description:string,item:?RestoreItem,problem:?string}|string The row, or the code that refuses the file.
	 */
	private static function rowOf( array $row ): array|string {
		foreach ( array_merge( self::TEXT_KEYS, array( 'limits' ) ) as $key ) {
			if ( ! array_key_exists( $key, $row ) ) {
				return 'backup_missing';
			}
		}
		foreach ( self::TEXT_KEYS as $key ) {
			if ( ! is_string( $row[ $key ] ) ) {
				return 'backup_wrong_types';
			}
		}
		if ( ! is_array( $row['limits'] ) && ! is_string( $row['limits'] ) ) {
			return 'backup_wrong_types';
		}
		$limits = is_array( $row['limits'] ) ? self::limitsText( $row['limits'] ) : $row['limits'];

		return self::build(
			array(
				'name'        => $row['name'],
				'type'        => $row['type'],
				'value'       => $row['value'],
				'limits'      => $limits,
				'label'       => $row['label'],
				'description' => $row['description'],
			)
		) ?? 'backup_wrong_types';
	}

	/**
	 * Gives limits that the file holds as a JSON object as the text of that object, without the bounds that are null.
	 *
	 * An empty list is an empty set of limits. Any other list is damaged, and stays a list so that it is refused later.
	 *
	 * @param array<mixed> $limits The decoded limits.
	 */
	private static function limitsText( array $limits ): string {
		$kept = array_filter( $limits, static fn( mixed $bound ): bool => null !== $bound );

		return (string) wp_json_encode( array() !== $kept && array_is_list( $kept ) ? $kept : (object) $kept );
	}

	/**
	 * Builds a row from its six texts, and decides whether it can be restored.
	 *
	 * @param array<mixed> $row The six texts.
	 * @return array{name:string,type:string,value:string,limits:string,label:string,description:string,item:?RestoreItem,problem:?string}|null Null when a text is missing or is not text.
	 */
	private static function build( array $row ): ?array {
		$texts = array();
		foreach ( array_merge( self::TEXT_KEYS, array( 'limits' ) ) as $key ) {
			if ( ! isset( $row[ $key ] ) || ! is_string( $row[ $key ] ) ) {
				return null;
			}
			$texts[ $key ] = $row[ $key ];
		}

		$item    = null;
		$problem = null;
		$type    = Type::tryFrom( $texts['type'] );
		if ( ! Name::isValid( $texts['name'] ) ) {
			$problem = 'name_invalid';
		} elseif ( null === $type ) {
			$problem = 'type_unknown';
		} else {
			$limits = Limits::fromJson( $type, $texts['limits'] );
			if ( null === $limits ) {
				$problem = 'limits_invalid';
			} else {
				$item = new RestoreItem( $texts['name'], $type, $texts['value'], $limits->toJson(), $texts['label'], $texts['description'] );
			}
		}

		return array_merge(
			$texts,
			array(
				'item'    => $item,
				'problem' => $problem,
			)
		);
	}
}
