<?php
declare(strict_types=1);

namespace AlphaChat\Database;

final class Schema {

	public const VERSION = '1.7.0';
	public const OPTION  = 'alpha_chat_db_version';
	/** Held while the schema is upgraded. */
	public const UPGRADE_LOCK = 'alpha_chat_upgrade_lock';

	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$from = (string) get_option( self::OPTION, '' );
		// Before 1.7.0 a post could hold duplicate passages; the unique key needs them gone.
		if ( '' !== $from && version_compare( $from, '1.7.0', '<' ) && self::table_exists( self::chunks_table() ) ) {
			self::dedupe_chunks();
		}

		$charset_collate = $wpdb->get_charset_collate();

		$chunks   = self::chunks_table();
		$threads  = self::threads_table();
		$messages = self::messages_table();
		$contacts = self::contacts_table();
		$faqs     = self::faqs_table();
		$logs     = self::logs_table();

		$sql = [
			self::chunks_ddl( $chunks, $charset_collate ),

			"CREATE TABLE $threads (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				uuid CHAR(36) NOT NULL,
				user_id BIGINT UNSIGNED NULL,
				session_hash CHAR(64) NOT NULL DEFAULT '',
				visitor_email VARCHAR(191) NOT NULL DEFAULT '',
				title VARCHAR(255) NOT NULL DEFAULT '',
				title_generated TINYINT(1) NOT NULL DEFAULT 0,
				origin_url VARCHAR(500) NOT NULL DEFAULT '',
				message_count INT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY user_id (user_id),
				KEY session_hash (session_hash),
				KEY visitor_email (visitor_email),
				KEY updated_at (updated_at)
			) $charset_collate;",

			"CREATE TABLE $messages (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				thread_id BIGINT UNSIGNED NOT NULL,
				role VARCHAR(16) NOT NULL,
				content LONGTEXT NOT NULL,
				token_count INT UNSIGNED NOT NULL DEFAULT 0,
				metadata LONGTEXT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY thread_id (thread_id),
				KEY created_at (created_at)
			) $charset_collate;",

			"CREATE TABLE $faqs (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				question VARCHAR(500) NOT NULL,
				answer LONGTEXT NOT NULL,
				sort_order INT UNSIGNED NOT NULL DEFAULT 0,
				enabled TINYINT(1) NOT NULL DEFAULT 1,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY sort_order (sort_order)
			) $charset_collate;",

			"CREATE TABLE $contacts (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				thread_uuid CHAR(36) NOT NULL DEFAULT '',
				name VARCHAR(191) NOT NULL DEFAULT '',
				email VARCHAR(191) NOT NULL,
				message LONGTEXT NOT NULL,
				user_id BIGINT UNSIGNED NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'new',
				user_agent VARCHAR(255) NOT NULL DEFAULT '',
				ip_hash CHAR(64) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY email (email),
				KEY status (status),
				KEY created_at (created_at)
			) $charset_collate;",

			"CREATE TABLE $logs (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				level VARCHAR(16) NOT NULL DEFAULT 'error',
				message TEXT NOT NULL,
				context LONGTEXT NULL,
				source VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY level (level),
				KEY created_at (created_at)
			) $charset_collate;",
		];

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		if ( '' !== $from && version_compare( $from, '1.7.0', '<' ) ) {
			// Every passage now starts with its post title and keeps its section, and vectors are
			// shorter, so every learned post is learned again. Search stays on the stored passages
			// until that is done.
			\AlphaChat\KnowledgeBase\SearchModel::adopt( '' );
			update_option( \AlphaChat\Scheduler\ReindexScheduler::RELEARN_OPTION, 1, true );
			self::keep_upgrade_behavior();
		}

		update_option( self::OPTION, self::VERSION );
	}

	/** The knowledge chunks table, shared with the tests. */
	public static function chunks_ddl( string $table, string $charset_collate ): string {
		return "CREATE TABLE $table (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				source_type VARCHAR(32) NOT NULL DEFAULT 'post',
				source_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				chunk_index INT UNSIGNED NOT NULL DEFAULT 0,
				content LONGTEXT NOT NULL,
				token_count INT UNSIGNED NOT NULL DEFAULT 0,
				embedding LONGBLOB NULL,
				embedding_model VARCHAR(64) NULL DEFAULT '',
				content_hash CHAR(64) NOT NULL DEFAULT '',
				status VARCHAR(16) NOT NULL DEFAULT 'pending',
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY source_chunk (source_type, source_id, embedding_model, chunk_index),
				KEY source (source_type, source_id),
				KEY model_status (embedding_model, status),
				KEY status (status),
				KEY content_hash (content_hash),
				FULLTEXT KEY content_ft (content)
			) $charset_collate;";
	}

	/**
	 * Sites upgrading to 1.7.0 keep what they had: conversations kept until deleted, and no daily
	 * token ceiling. New installs get the defaults (180 days, 500,000 tokens a day).
	 */
	private static function keep_upgrade_behavior(): void {
		$saved  = get_option( 'alpha_chat_settings', [] );
		$saved  = is_array( $saved ) ? $saved : [];
		$saved += [
			'retention_days'     => 0,
			'daily_token_budget' => 0,
		];
		update_option( 'alpha_chat_settings', $saved, false );
	}

	/**
	 * Before the unique key is added: a missing search model becomes '' (a unique key treats
	 * NULLs as all different), and of rows for the same post, model and chunk number only the
	 * newest is kept. Returns the rows removed.
	 */
	public static function dedupe_chunks(): int {
		global $wpdb;
		$table = self::chunks_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off migration of the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET embedding_model = %s WHERE embedding_model IS NULL', $table, '' ) );
		// The inner query is wrapped in a derived table so MySQL can read the table it deletes from.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-off migration of the plugin's own table.
		$removed = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE id NOT IN (SELECT keep_id FROM (SELECT MAX(id) AS keep_id FROM %i GROUP BY source_type, source_id, embedding_model, chunk_index) AS keep_rows)',
				$table,
				$table
			)
		);
		return is_int( $removed ) ? $removed : 0;
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema check.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/**
	 * The schema version the database is at. Read again after taking the upgrade lock, when
	 * another request may have finished the upgrade meanwhile.
	 *
	 * @phpstan-impure
	 */
	private static function installed_version(): string {
		$version = get_option( self::OPTION, '' );
		return is_string( $version ) ? $version : '';
	}

	/** The tables exist at the current version. */
	public static function ready(): bool {
		return get_option( self::OPTION ) === self::VERSION;
	}

	public static function chunks_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'alpha_chat_chunks';
	}

	public static function threads_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'alpha_chat_threads';
	}

	public static function messages_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'alpha_chat_messages';
	}

	public static function contacts_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'alpha_chat_contacts';
	}

	public static function faqs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'alpha_chat_faqs';
	}

	public static function logs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'alpha_chat_logs';
	}

	public static function maybe_upgrade(): void {
		if ( self::VERSION === self::installed_version() ) {
			return;
		}
		// Right after an update every request sees the old version. One runs the upgrade; the
		// others serve as before and find it done on a later request.
		if ( ! \AlphaChat\Support\Mutex::claim( self::UPGRADE_LOCK ) ) {
			return;
		}
		try {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::OPTION, 'options' );
			if ( self::VERSION !== self::installed_version() ) {
				self::install();
			}
		} finally {
			\AlphaChat\Support\Mutex::release( self::UPGRADE_LOCK );
		}
	}
}
