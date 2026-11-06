<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;
use AlphaChat\Providers\VectorStore\DatabaseVectorStore;
use AlphaChat\Tests\Support\SqliteWpdb;

/**
 * Chat storage tests against SQLite through a $wpdb stand-in, with options and the object
 * cache kept in memory. The object cache serializes what it stores, like a persistent one.
 */
abstract class ChatStorageTestCase extends ChatTestCase {

	protected SqliteWpdb $db;
	/** @var array<string, mixed> */
	protected array $options = [];
	/** @var array<string, string> */
	protected array $cache           = [];
	protected bool $persistent_cache = false;

    // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions -- Mimics a persistent object cache, which serializes what it stores.
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/stubs/wp-post.php';
		$this->db = new SqliteWpdb();
		$this->db->install();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test database.

		Functions\when( 'get_option' )->alias( fn ( string $name, mixed $default = false ): mixed => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, mixed $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'wp_using_ext_object_cache' )->alias( fn (): bool => $this->persistent_cache );
		Functions\when( 'wp_cache_get' )->alias(
			fn ( string $key, string $group = '' ): mixed => isset( $this->cache[ $group . ':' . $key ] )
			? unserialize( $this->cache[ $group . ':' . $key ] ) : false
		);
		Functions\when( 'wp_cache_set' )->alias(
			function ( string $key, mixed $value, string $group = '' ): bool {
				$this->cache[ $group . ':' . $key ] = serialize( $value );
				return true;
			}
		);
		Functions\when( 'wp_cache_delete' )->alias(
			function ( string $key, string $group = '' ): bool {
				unset( $this->cache[ $group . ':' . $key ] );
				return true;
			}
		);
		Functions\when( 'wp_cache_get_multiple' )->alias(
			function ( array $keys, string $group = '' ): array {
				$found = [];
				foreach ( $keys as $key ) {
					$found[ $key ] = isset( $this->cache[ $group . ':' . $key ] ) ? unserialize( $this->cache[ $group . ':' . $key ] ) : false;
				}
				return $found;
			}
		);
	}

    // phpcs:enable WordPress.PHP.DiscouragedPHPFunctions

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Stores passages of one source with the given vectors.
	 *
	 * @param array<int, list<float>> $vectors By chunk number.
	 */
	protected function store( int $source_id, string $model, array $vectors, string $content = 'Passage' ): void {
		$chunks = [];
		foreach ( $vectors as $index => $vector ) {
			$chunks[ $index ] = [ 'vector' => $vector, 'content' => $content . ' ' . $index, 'token_count' => 3, 'content_hash' => 'h' ];
		}
		$this->assertTrue( ( new DatabaseVectorStore() )->replace_source( 'post', $source_id, $model, $chunks ) );
	}

	/** @return list<array<string, mixed>> */
	protected function chunk_rows( string $where = '1 = 1' ): array {
		return $this->db->rows( 'SELECT id, source_id, chunk_index, embedding_model, content FROM wp_alpha_chat_chunks WHERE ' . $where . ' ORDER BY id' );
	}
}
