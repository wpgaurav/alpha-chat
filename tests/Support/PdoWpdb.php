<?php

declare(strict_types=1);

// phpcs:disable WordPress.DB.RestrictedClasses -- A stand-in for $wpdb over PDO, for tests and the benchmark.

namespace AlphaChat\Tests\Support;

use PDO;
use PDOException;

/**
 * Just enough of $wpdb for Chat's storage code to run against a real database: prepare() with
 * %s, %d, %f and %i, query and read helpers, insert, update and delete. Binary values are sent
 * as hex literals. Every statement is logged; $fail_on makes matching statements fail.
 */
abstract class PdoWpdb {

	public string $prefix     = 'wp_';
	public string $posts      = 'wp_posts';
	public string $postmeta   = 'wp_postmeta';
	public string $options    = 'wp_options';
	public string $usermeta   = 'wp_usermeta';
	public string $last_error = '';
	public int $insert_id     = 0;
	public int $rows_affected = 0;
	/** @var list<string> */
	public array $log = [];
	/**
	 * Statements matching this pattern fail, as a database error would.
	 *
	 * @var string
	 */
	public string $fail_on         = '';
	private bool $show_errors_flag = true;

	public function __construct( public readonly PDO $pdo ) {
		$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$pdo->setAttribute( PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC );
	}

	public function prepare( string $query, mixed ...$args ): string {
		if ( count( $args ) === 1 && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$args  = array_values( $args );
		$index = 0;
		return (string) preg_replace_callback(
			'/%(%|s|d|f|i)/',
			function ( array $match ) use ( &$index, $args ): string {
				if ( '%' === $match[1] ) {
					return '%';
				}
				$value = $args[ $index++ ] ?? '';
				return match ( $match[1] ) {
					'd' => (string) (int) $value,
					'f' => (string) (float) $value,
					'i' => '`' . str_replace( '`', '``', (string) $value ) . '`',
					default => $this->literal( (string) $value ),
				};
			},
			$query
		);
	}

	public function esc_like( string $text ): string { // phpcs:ignore PSR1.Methods.CamelCapsMethodName -- wpdb's method name.
		return addcslashes( $text, '_%\\' );
	}

	public function query( string $query ): int|bool {
		$query            = $this->dialect( trim( $query ) );
		$this->log[]      = $query;
		$this->last_error = '';
		if ( '' !== $this->fail_on && preg_match( $this->fail_on, $query ) === 1 ) {
			$this->last_error = 'Simulated failure';
			return false;
		}
		try {
			$statement = $this->pdo->query( $query );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			if ( $this->show_errors_flag ) {
				throw $error;
			}
			return false;
		}
		if ( false === $statement ) {
			return false;
		}
		if ( preg_match( '/^(insert|update|delete|replace)\s/i', $query ) === 1 ) {
			$this->rows_affected = $statement->rowCount();
			$this->insert_id     = (int) $this->pdo->lastInsertId();
			return $this->rows_affected;
		}
		return preg_match( '/^(create|alter|drop|truncate)\s/i', $query ) === 1 ? true : 0;
	}

	/** @return list<array<string, mixed>> */
	public function rows( string $query ): array {
		$query            = $this->dialect( trim( $query ) );
		$this->log[]      = $query;
		$this->last_error = '';
		if ( '' !== $this->fail_on && preg_match( $this->fail_on, $query ) === 1 ) {
			$this->last_error = 'Simulated failure';
			return [];
		}
		try {
			$statement = $this->pdo->query( $query );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			if ( $this->show_errors_flag ) {
				throw $error;
			}
			return [];
		}
		/** @var list<array<string, mixed>> $rows */
		$rows = false === $statement ? [] : $statement->fetchAll( PDO::FETCH_ASSOC );
		return $rows;
	}

	/** @return list<array<string, mixed>>|list<list<mixed>>|list<object> */
	public function get_results( string $query, string $output = 'OBJECT' ): array { // phpcs:ignore PSR1.Methods.CamelCapsMethodName -- wpdb's method name.
		$rows = $this->rows( $query );
		return match ( $output ) {
			'ARRAY_A' => $rows,
			'ARRAY_N' => array_map( static fn ( array $row ): array => array_values( $row ), $rows ),
			default => array_map( static fn ( array $row ): object => (object) $row, $rows ),
		};
	}

	/** @return array<string, mixed>|list<mixed>|object|null */
	public function get_row( string $query, string $output = 'OBJECT', int $row = 0 ): array|object|null { // phpcs:ignore PSR1.Methods.CamelCapsMethodName -- wpdb's method name.
		$rows = $this->rows( $query );
		if ( ! isset( $rows[ $row ] ) ) {
			return null;
		}
		return match ( $output ) {
			'ARRAY_A' => $rows[ $row ],
			'ARRAY_N' => array_values( $rows[ $row ] ),
			default => (object) $rows[ $row ],
		};
	}

	public function get_var( string $query, int $column = 0, int $row = 0 ): mixed { // phpcs:ignore PSR1.Methods.CamelCapsMethodName -- wpdb's method name.
		$rows = $this->rows( $query );
		if ( ! isset( $rows[ $row ] ) ) {
			return null;
		}
		$value = array_values( $rows[ $row ] )[ $column ] ?? null;
		return null === $value ? null : ( is_scalar( $value ) ? (string) $value : $value );
	}

	/** @return list<string> */
	public function get_col( string $query, int $column = 0 ): array { // phpcs:ignore PSR1.Methods.CamelCapsMethodName -- wpdb's method name.
		return array_map( static fn ( array $row ): string => (string) ( array_values( $row )[ $column ] ?? '' ), $this->rows( $query ) );
	}

	/**
	 * @param array<string, mixed> $data
	 * @param list<string>|string  $format
	 */
	public function insert( string $table, array $data, array|string $format = [] ): int|false {
		$result = $this->query(
			$this->prepare(
				'INSERT INTO %i (' . implode( ', ', array_map( static fn ( string $column ): string => '`' . $column . '`', array_keys( $data ) ) ) . ') VALUES ('
				. implode( ', ', array_fill( 0, count( $data ), '%s' ) ) . ')',
				$table,
				...array_values( array_map( static fn ( mixed $value ): string => is_scalar( $value ) ? (string) $value : '', $data ) )
			)
		);
		return is_int( $result ) ? $result : false;
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $where
	 * @param list<string>|string  $format
	 * @param list<string>|string  $where_format
	 */
	public function update( string $table, array $data, array $where, array|string $format = [], array|string $where_format = [] ): int|false {
		$set    = implode( ', ', array_map( static fn ( string $column ): string => '`' . $column . '` = %s', array_keys( $data ) ) );
		$result = $this->query(
			$this->prepare(
				'UPDATE %i SET ' . $set . ' WHERE ' . $this->conditions( $where ),
				$table,
				...$this->scalars( $data ),
				...$this->scalars( $where )
			)
		);
		return is_int( $result ) ? $result : false;
	}

	/**
	 * @param array<string, mixed> $where
	 * @param list<string>|string  $where_format
	 */
	public function delete( string $table, array $where, array|string $where_format = [] ): int|false {
		$result = $this->query( $this->prepare( 'DELETE FROM %i WHERE ' . $this->conditions( $where ), $table, ...$this->scalars( $where ) ) );
		return is_int( $result ) ? $result : false;
	}

	public function hide_errors(): bool { // phpcs:ignore PSR1.Methods.CamelCapsMethodName -- wpdb's method name.
		$shown                  = $this->show_errors_flag;
		$this->show_errors_flag = false;
		return $shown;
	}

	public function show_errors( bool $show = true ): bool { // phpcs:ignore PSR1.Methods.CamelCapsMethodName -- wpdb's method name.
		$shown                  = $this->show_errors_flag;
		$this->show_errors_flag = $show;
		return $shown;
	}

	/** Statements logged since $from that match a pattern. */
	public function count( string $pattern, int $from = 0 ): int {
		return count( preg_grep( $pattern, array_slice( $this->log, $from ) ) ?: [] );
	}

	/** MySQL statements this database spells differently. */
	abstract protected function dialect( string $query ): string;

	private function literal( string $value ): string {
		if ( '' !== $value && ( str_contains( $value, "\0" ) || preg_match( '//u', $value ) !== 1 ) ) {
			return "X'" . bin2hex( $value ) . "'";
		}
		return $this->pdo->quote( $value );
	}

	/** @param array<string, mixed> $where */
	private function conditions( array $where ): string {
		return implode( ' AND ', array_map( static fn ( string $column ): string => '`' . $column . '` = %s', array_keys( $where ) ) );
	}

	/**
	 * @param array<string, mixed> $values
	 * @return list<string>
	 */
	private function scalars( array $values ): array {
		return array_values( array_map( static fn ( mixed $value ): string => is_scalar( $value ) ? (string) $value : '', $values ) );
	}
}
