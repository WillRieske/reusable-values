<?php
/**
 * The plugin's tables.
 *
 * @package ReusableValues
 */

declare( strict_types=1 );

namespace ReusableValues\Store;

defined( 'ABSPATH' ) || exit;

use ReusableValues\Log;

/**
 * Creates the three tables and tells whether they can be trusted.
 */
final class Schema {

	/**
	 * The version of the tables' layout, stored in the option `reusable_values_db_version`.
	 */
	public const VERSION = 1;

	/**
	 * The option that holds the installed version.
	 */
	private const OPTION = 'reusable_values_db_version';

	/**
	 * The answer of {@see self::isReady()}, remembered for the request.
	 *
	 * @var bool|null
	 */
	private ?bool $ready = null;

	/**
	 * Whether {@see self::installIfNeeded()} tried and failed in this request. It does not try again, because each try runs failing statements and writes a log line.
	 *
	 * @var bool
	 */
	private bool $installFailed = false;

	/**
	 * Creates the schema helper.
	 *
	 * @param Db $db The database.
	 */
	public function __construct( private readonly Db $db ) {
	}

	/**
	 * Tells whether all three tables exist and are InnoDB. The answer is remembered for the request.
	 */
	public function isReady(): bool {
		if ( null !== $this->ready ) {
			return $this->ready;
		}
		$names = array();
		foreach ( self::definitions() as $which => $unused ) {
			$names[ $which ] = $this->db->table( $which );
		}
		try {
			$rows = $this->db->rows(
				'SELECT TABLE_NAME AS name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s)',
				...array_values( $names )
			);
		} catch ( DbError ) {
			return false;
		}
		$innodb = array();
		foreach ( $rows as $row ) {
			if ( 0 === strcasecmp( (string) $row['engine'], 'InnoDB' ) ) {
				$innodb[] = strtolower( (string) $row['name'] );
			}
		}
		$this->ready = array() === array_diff( array_map( 'strtolower', $names ), $innodb );
		return $this->ready;
	}

	/**
	 * Creates the tables, moves any other kind to InnoDB, and stores the version. It is safe to run twice.
	 *
	 * @return bool Whether the tables are ready afterwards.
	 */
	public function install(): bool {
		$this->ready = null;
		try {
			foreach ( self::definitions() as $which => $sql ) {
				$table = $this->db->table( $which );
				$this->db->run( $sql, $table );
				$engine = $this->db->single( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table );
				if ( null !== $engine && 0 !== strcasecmp( $engine, 'InnoDB' ) ) {
					$this->db->run( 'ALTER TABLE %i ENGINE=InnoDB', $table );
				}
			}
		} catch ( DbError $e ) {
			Log::event( 'write_failed', array( 'message' => $e->getMessage() ) );
			return false;
		}
		if ( ! $this->isReady() ) {
			return false;
		}
		update_option( self::OPTION, self::VERSION );
		return true;
	}

	/**
	 * Installs when the stored version is older or a table is missing. It checks the tables again, unless an install already failed in this request: then it does nothing, so that each admin request makes one try at most.
	 * {@see self::install()} itself always tries.
	 */
	public function installIfNeeded(): void {
		if ( $this->installFailed ) {
			return;
		}
		$this->ready = null;
		if ( ( (int) get_option( self::OPTION, 0 ) < self::VERSION || ! $this->isReady() ) && ! $this->install() ) {
			$this->installFailed = true;
		}
	}

	/**
	 * Gives each table's creation statement, with `%i` for the table name.
	 *
	 * @return array<string, string>
	 */
	private static function definitions(): array {
		return array(
			'values'  => <<<'SQL'
CREATE TABLE IF NOT EXISTS %i (
  name VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  type VARCHAR(32) NOT NULL,
  value LONGTEXT NOT NULL,
  limits TEXT NOT NULL,
  label TEXT NOT NULL,
  description TEXT NOT NULL,
  version BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
  modified_at DATETIME NOT NULL,
  modified_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL
			,
			'history' => <<<'SQL'
CREATE TABLE IF NOT EXISTS %i (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  item VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  field VARCHAR(32) NOT NULL,
  old_value LONGTEXT NULL,
  new_value LONGTEXT NULL,
  change_type VARCHAR(32) NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  user_name VARCHAR(250) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  reason TEXT NOT NULL,
  route VARCHAR(20) NOT NULL,
  restore_id BIGINT UNSIGNED NULL,
  restore_file VARCHAR(255) NULL,
  PRIMARY KEY (id),
  KEY item_field (source, item, field, id),
  KEY by_time (created_at),
  KEY by_type (change_type, id),
  KEY by_user (user_id, id),
  KEY by_restore (restore_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL
			,
			'items'   => <<<'SQL'
CREATE TABLE IF NOT EXISTS %i (
  source VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  item VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  saving_at BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (source, item)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL
			,
		);
	}
}
