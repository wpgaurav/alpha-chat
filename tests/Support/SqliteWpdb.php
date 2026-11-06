<?php

declare(strict_types=1);

// phpcs:disable WordPress.DB.RestrictedClasses -- A stand-in for $wpdb over PDO, for tests.

namespace AlphaChat\Tests\Support;

use PDO;

/**
 * $wpdb over an in-memory SQLite database. Its class name contains "sqlite", so Chat treats it
 * like the SQLite Database Integration plugin: no FULLTEXT.
 */
final class SqliteWpdb extends PdoWpdb {

	public function __construct() {
		// PHP 8.4 added the SQLite driver subclass; its functions replace the deprecated PDO::sqlite*() methods.
		parent::__construct( class_exists( \Pdo\Sqlite::class ) ? \Pdo\Sqlite::connect( 'sqlite::memory:' ) : new PDO( 'sqlite::memory:' ) );
	}

	/** The chunks table and WordPress's options, posts and post meta tables, in SQLite's words. */
	public function install( bool $unique_key = true ): void {
		$this->pdo->exec(
			'CREATE TABLE wp_alpha_chat_chunks (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			source_type TEXT NOT NULL DEFAULT \'post\',
			source_id INTEGER NOT NULL DEFAULT 0,
			chunk_index INTEGER NOT NULL DEFAULT 0,
			content TEXT NOT NULL,
			token_count INTEGER NOT NULL DEFAULT 0,
			embedding BLOB NULL,
			embedding_model TEXT NULL DEFAULT \'\',
			content_hash TEXT NOT NULL DEFAULT \'\',
			status TEXT NOT NULL DEFAULT \'pending\',
			created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
		)'
		);
		if ( $unique_key ) {
			$this->add_unique_key();
		}
		$this->pdo->exec( 'CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT NOT NULL UNIQUE, option_value TEXT NOT NULL, autoload TEXT NOT NULL DEFAULT \'yes\')' );
		$this->pdo->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_status TEXT NOT NULL DEFAULT \'publish\', post_type TEXT NOT NULL DEFAULT \'post\', post_modified_gmt TEXT NOT NULL DEFAULT \'0000-00-00 00:00:00\')' );
		$this->pdo->exec( 'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT NULL)' );
	}

	/** The unique key Schema version 1.7.0 adds. Fails while duplicates remain. */
	public function add_unique_key(): void {
		$this->pdo->exec( 'CREATE UNIQUE INDEX source_chunk ON wp_alpha_chat_chunks (source_type, source_id, embedding_model, chunk_index)' );
	}

	protected function dialect( string $query ): string {
		return match ( true ) {
			preg_match( '/^START TRANSACTION$/i', $query ) === 1 => 'BEGIN',
			str_starts_with( $query, 'INSERT IGNORE' ) => 'INSERT OR IGNORE' . substr( $query, 13 ),
			default => $query,
		};
	}
}
