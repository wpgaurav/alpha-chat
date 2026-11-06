<?php

declare(strict_types=1);

namespace AlphaChat\KnowledgeBase;

use AlphaChat\Providers\VectorStore\DatabaseVectorStore;
use AlphaChat\Database\Schema;

/**
 * Which stored passages questions are searched against. A new search model or vector size is
 * learned next to the old passages; search stays on the old ones until every post that has them
 * also has new ones, then switches and deletes the old passages. Chat keeps answering throughout.
 */
final class SearchModel {

	public const OPTION = 'alpha_chat_search_model';

	/** The model id ("text-embedding-3-small@512") search uses, or '' before anything is learned. */
	public static function active(): string {
		$value = get_option( self::OPTION, '' );
		return is_string( $value ) ? $value : '';
	}

	public static function set( string $id ): void {
		update_option( self::OPTION, $id, true );
	}

	/**
	 * Starts searching the model most passages were learned with, or $fallback when nothing is
	 * learned. Saves the choice once there is one. Returns the model id.
	 */
	public static function adopt( string $fallback ): string {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; read once, then kept in an option.
		$dominant = $wpdb->get_var( $wpdb->prepare( "SELECT embedding_model FROM %i WHERE status = 'ready' AND embedding_model <> '' GROUP BY embedding_model ORDER BY COUNT(*) DESC LIMIT 1", Schema::chunks_table() ) );
		$id       = is_string( $dominant ) && '' !== $dominant ? $dominant : $fallback;
		if ( '' !== $id ) {
			self::set( $id );
		}
		return $id;
	}

	/**
	 * Posts searched today that still need passages from the new model.
	 *
	 * @return array{missing: int, total: int} Posts without new passages, and posts with old ones.
	 */
	public static function progress( string $active, string $target ): array {
		if ( '' === $active || $active === $target ) {
			return [ 'missing' => 0, 'total' => 0 ];
		}
		global $wpdb;
		$table = Schema::chunks_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; counted fresh.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT source_id) FROM %i WHERE source_type = 'post' AND embedding_model = %s", $table, $active ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; counted fresh.
		$missing = 0 === $total ? 0 : (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT a.source_id) FROM %i a WHERE a.source_type = 'post' AND a.embedding_model = %s AND NOT EXISTS (SELECT 1 FROM %i b WHERE b.source_type = a.source_type AND b.source_id = a.source_id AND b.embedding_model = %s)",
				$table,
				$active,
				$table,
				$target
			)
		);
		return [ 'missing' => $missing, 'total' => $total ];
	}

	/**
	 * Posts that still need passages from the new model, oldest first.
	 *
	 * @return list<int>
	 */
	public static function missing( string $active, string $target, int $limit = 5000 ): array {
		if ( '' === $active || $active === $target ) {
			return [];
		}
		global $wpdb;
		$table = Schema::chunks_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT a.source_id FROM %i a WHERE a.source_type = 'post' AND a.embedding_model = %s AND NOT EXISTS (SELECT 1 FROM %i b WHERE b.source_type = a.source_type AND b.source_id = a.source_id AND b.embedding_model = %s) ORDER BY a.source_id LIMIT %d",
				$table,
				$active,
				$table,
				$target,
				max( 1, $limit )
			)
		);
		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : [] ) );
	}

	/**
	 * Switches search to $target once every searched post has its passages, and deletes the
	 * passages of every other model. Returns whether search now uses $target.
	 */
	public static function switch_if_ready( string $target ): bool {
		if ( '' === $target ) {
			return false;
		}
		$active = self::active();
		if ( '' === $active ) {
			$active = self::adopt( $target );
		}
		if ( $active !== $target && self::progress( $active, $target )['missing'] > 0 ) {
			return false;
		}
		if ( $active !== $target ) {
			self::set( $target );
			/**
			 * Search switched to a newly learned model; the old model's passages are deleted next.
			 *
			 * @param string $from Model id searched until now.
			 * @param string $to   Model id searched from now on.
			 */
			do_action( 'alpha_chat_search_model_switched', $active, $target );
		}
		self::delete_others( $target );
		return true;
	}

	/** Deletes the passages of every model except $keep. Returns the rows removed. */
	public static function delete_others( string $keep ): int {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$removed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE embedding_model <> %s OR embedding_model IS NULL', Schema::chunks_table(), $keep ) );
		if ( is_int( $removed ) && $removed > 0 ) {
			DatabaseVectorStore::touch();
		}
		return is_int( $removed ) ? $removed : 0;
	}
}
