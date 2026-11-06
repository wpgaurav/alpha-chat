<?php

declare(strict_types=1);

namespace AlphaChat\KnowledgeBase;

use AlphaChat\Database\Schema;
use AlphaChat\Providers\ProviderFactory;
use AlphaChat\Providers\VectorStore\DatabaseVectorStore;
use AlphaChat\Settings\SettingsRepository;
use AlphaChat\Support\Logger;
use AlphaChat\Text\Chunker;
use AlphaChat\Text\TokenCounter;
use Throwable;
use WP_Post;

final class Indexer {

	/**
	 * Set on a post that has no text to learn, such as a page that only holds a form.
	 * The knowledge counts leave published ones out.
	 */
	public const NOTHING = '_alpha_chat_nothing_to_learn';

	public function __construct(
		private readonly ProviderFactory $providers,
		private readonly SettingsRepository $settings,
		private readonly TokenCounter $counter,
		private readonly Logger $logger,
	) {
	}

	public function index_post( int $post_id ): bool {
		$started = time();
		$post    = get_post( $post_id );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			// Passages of a deleted or unpublished post would also hold back a search model switch.
			$this->forget_post( $post_id );
			return false;
		}

		// Chat answers anyone, so it never learns text meant for some readers only.
		if ( self::restricted( $post ) ) {
			$this->forget_post( $post_id );
			update_post_meta( $post_id, self::NOTHING, time() );
			return false;
		}

		try {
			$chunks = $this->chunks( $post );
		} catch ( Throwable $e ) {
			// A shortcode, block or field filter that throws. Saved on the post like a provider
			// error, so the 30-minute check moves it behind the others instead of dying on it.
			$this->logger->error( 'Post could not be rendered', [ 'post_id' => $post_id, 'error' => $e->getMessage() ] );
			update_post_meta( $post_id, '_alpha_chat_index_error', '' !== $e->getMessage() ? $e->getMessage() : get_class( $e ) );
			return false;
		}
		if ( [] === $chunks ) {
			$this->forget_post( $post_id );
			update_post_meta( $post_id, self::NOTHING, time() );
			return false;
		}
		delete_post_meta( $post_id, self::NOTHING );

		if ( ! IndexLock::acquire( $post_id ) ) {
			// Another run is learning this post; learn it again after that, in case it changed since.
			$this->mark_for_reindex( $post_id );
			do_action( 'alpha_chat_post_index_busy', $post_id );
			return false;
		}
		try {
			return $this->write( $post_id, $chunks, $started );
		} finally {
			IndexLock::release( $post_id );
		}
	}

	/**
	 * The passages Chat learns from a post: its store facts first, then its excerpt, terms and
	 * custom fields, then its content in sections split at H2 and H3 headings, every passage
	 * starting with the post title.
	 *
	 * @return list<string>
	 */
	public function chunks( WP_Post $post ): array {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Applying WordPress core content filters intentionally.
		$rendered = (string) apply_filters( 'the_content', $post->post_content );
		/**
		 * Filter the HTML Chat learns from a post, after the_content.
		 *
		 * @param string  $rendered Rendered post content.
		 * @param WP_Post $post     The post being learned.
		 */
		$html     = (string) apply_filters( 'alpha_chat_post_html', $rendered, $post );
		$sections = Chunker::sections( $html );
		// Post types without an editor, such as tools, say everything in their excerpt and fields.
		$about = PostFields::text( $post, wp_strip_all_tags( $html ), PostFields::names( (string) $this->settings->get( 'knowledge_hidden_fields', '' ) ) );
		if ( '' !== $about ) {
			array_unshift( $sections, [ 'heading' => '', 'text' => $about ] );
		}
		// Store data (prices, options, plans, licenses) comes first, so it lands in the first passage.
		$facts = ProductFacts::text( $post );
		if ( '' !== $facts ) {
			array_unshift( $sections, [ 'heading' => '', 'text' => $facts ] );
		}
		$chunker = new Chunker(
			$this->counter,
			(int) $this->settings->get( 'chunk_size_tokens', 400 ),
			(int) $this->settings->get( 'chunk_overlap_tokens', 50 ),
		);
		return $chunker->split_sections( $sections, self::context( $post ) );
	}

	/**
	 * What every passage of a post starts with: its title, so a passage found on its own still
	 * says which page it came from.
	 */
	public static function context( WP_Post $post ): string {
		$context = trim( html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		/**
		 * Filter the line every passage of a post starts with, for search and for the model.
		 * Prefix a product or section name here ("Product › Install the plugin").
		 *
		 * @param string  $context The post title.
		 * @param WP_Post $post    The post being learned.
		 */
		return trim( (string) apply_filters( 'alpha_chat_chunk_context', $context, $post ) );
	}

	/**
	 * @param list<string> $chunks
	 * @param int          $started When learning began: the post is learned as of then.
	 */
	private function write( int $post_id, array $chunks, int $started ): bool {
		try {
			$embeddings = $this->providers->embeddings();
		} catch ( Throwable $e ) {
			// The chosen search model cannot be used, usually because its API key is missing. Saved
			// on the post like any other failure, so Knowledge and the 30-minute check report it
			// instead of a relearn that never moves.
			$this->logger->error( 'Search model unavailable', [ 'post_id' => $post_id, 'error' => $e->getMessage() ] );
			update_post_meta( $post_id, '_alpha_chat_index_error', $e->getMessage() );
			return false;
		}
		$model        = $embeddings->model();
		$content_hash = hash( 'sha256', implode( "\n---\n", $chunks ) );
		$stored_hash  = (string) get_post_meta( $post_id, '_alpha_chat_content_hash', true );
		$stored_model = (string) get_post_meta( $post_id, '_alpha_chat_embedding_model', true );

		if ( '' !== $stored_hash && $stored_hash === $content_hash && $stored_model === $model && $this->is_indexed( $post_id, $model ) ) {
			update_post_meta( $post_id, '_alpha_chat_indexed_at', $started );
			delete_post_meta( $post_id, '_alpha_chat_index_error' );
			$this->clear_changed( $post_id, $started );
			do_action( 'alpha_chat_post_index_skipped', $post_id );
			return true;
		}

		try {
			$vectors = $embeddings->embed( $chunks, [ 'input_type' => 'document' ] );
		} catch ( Throwable $e ) {
			$this->logger->error( 'Embedding generation failed', [ 'post_id' => $post_id, 'error' => $e->getMessage() ] );
			update_post_meta( $post_id, '_alpha_chat_index_error', $e->getMessage() );
			return false;
		}

		if ( count( $vectors ) !== count( $chunks ) ) {
			$this->logger->warning( 'Embedding count mismatch', [ 'post_id' => $post_id, 'chunks' => count( $chunks ), 'vectors' => count( $vectors ) ] );
			return false;
		}

		// The post may have been trashed or unpublished while it was being embedded.
		if ( ! self::published( $post_id ) ) {
			$this->forget_post( $post_id );
			return false;
		}

		$rows = [];
		foreach ( $chunks as $index => $chunk ) {
			$rows[ $index ] = [
				'vector'       => $vectors[ $index ],
				'content'      => $chunk,
				'token_count'  => $this->counter->count( $chunk ),
				'content_hash' => hash( 'sha256', $chunk ),
			];
		}

		$store = $this->providers->vector_store();
		if ( $store instanceof DatabaseVectorStore ) {
			// One transaction per post; other search models' passages of the post stay, so search
			// keeps working while a new model is learned.
			if ( ! $store->replace_source( 'post', $post_id, $model, $rows ) ) {
				$this->logger->error( 'Saving passages failed', [ 'post_id' => $post_id ] );
				update_post_meta( $post_id, '_alpha_chat_index_error', 'The passages could not be saved to the database.' );
				return false;
			}
		} else {
			$store->delete( DatabaseVectorStore::build_id( 'post', $post_id, -1 ) );
			foreach ( $rows as $index => $row ) {
				$store->upsert(
					DatabaseVectorStore::build_id( 'post', $post_id, $index ),
					$row['vector'],
					[
						'content'         => $row['content'],
						'token_count'     => $row['token_count'],
						'content_hash'    => $row['content_hash'],
						'embedding_model' => $model,
					]
				);
			}
		}

		update_post_meta( $post_id, '_alpha_chat_indexed_at', $started );
		update_post_meta( $post_id, '_alpha_chat_chunk_count', count( $chunks ) );
		update_post_meta( $post_id, '_alpha_chat_content_hash', $content_hash );
		update_post_meta( $post_id, '_alpha_chat_embedding_model', $model );
		delete_post_meta( $post_id, '_alpha_chat_index_error' );
		$this->clear_changed( $post_id, $started );

		do_action( 'alpha_chat_post_indexed', $post_id, count( $chunks ) );

		return true;
	}

	/** Clears the changed mark, unless the post changed again after learning began. */
	private function clear_changed( int $post_id, int $started ): void {
		$marked = (int) get_post_meta( $post_id, '_alpha_chat_needs_update', true );
		if ( $marked > 0 && $marked >= $started ) {
			return;
		}
		delete_post_meta( $post_id, '_alpha_chat_needs_update' );
	}

	/**
	 * Whether a post is for some readers only: password protected, or protected by another
	 * plugin through the alpha_chat_post_restricted filter. Chat never learns these, since anyone can ask it.
	 */
	public static function restricted( WP_Post $post ): bool {
		/**
		 * Filter whether a post is for some readers only, so Chat never learns it. Membership and
		 * course plugins can return true for their protected content.
		 *
		 * @param bool    $restricted True for password-protected posts.
		 * @param WP_Post $post       The post.
		 */
		return (bool) apply_filters( 'alpha_chat_post_restricted', '' !== $post->post_password, $post );
	}

	/**
	 * Forgets learned posts that are restricted (see restricted()), for passages learned before
	 * an earlier version or through a path that skipped the hooks. @return int Posts forgotten.
	 */
	public function forget_restricted( int $limit = 500 ): int {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$ids       = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT source_id FROM %i WHERE source_type = %s LIMIT %d',
				Schema::chunks_table(),
				'post',
				max( 1, $limit )
			)
		);
		$forgotten = 0;
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post instanceof WP_Post && self::restricted( $post ) ) {
				$this->forget_post( (int) $id );
				update_post_meta( (int) $id, self::NOTHING, time() );
				++$forgotten;
			}
		}
		return $forgotten;
	}

	/** The post's status read from the database, not the post cache another run may have outdated. */
	private static function published( int $post_id ): bool {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must not come from the post cache.
		return 'publish' === $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
	}

	/** The id new passages are stored with, or '' when the search model cannot be used (no key). */
	public function target_model(): string {
		try {
			return $this->providers->embeddings()->model();
		} catch ( Throwable ) {
			return '';
		}
	}

	/** After learning runs: moves search to the chosen model once every post has its passages. */
	public function switch_search_if_ready(): bool {
		$target = $this->target_model();
		return '' !== $target && SearchModel::switch_if_ready( $target );
	}

	/**
	 * Posts to learn again: every learned post ($all, after an upgrade that changes passages), or
	 * those still without passages from the chosen search model.
	 *
	 * @return list<int>
	 */
	public function posts_to_relearn( bool $all ): array {
		if ( ! $all ) {
			$target = $this->target_model();
			return '' === $target ? [] : SearchModel::missing( SearchModel::active(), $target );
		}
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT source_id FROM %i WHERE source_type = %s ORDER BY source_id LIMIT 20000', Schema::chunks_table(), 'post' ) );
		return array_values( array_map( 'intval', is_array( $ids ) ? $ids : [] ) );
	}

	public function forget_post( int $post_id ): void {
		$store = $this->providers->vector_store();
		$store->delete( DatabaseVectorStore::build_id( 'post', $post_id, -1 ) );

		delete_post_meta( $post_id, '_alpha_chat_indexed_at' );
		delete_post_meta( $post_id, '_alpha_chat_chunk_count' );
		delete_post_meta( $post_id, '_alpha_chat_content_hash' );
		delete_post_meta( $post_id, '_alpha_chat_embedding_model' );
		delete_post_meta( $post_id, '_alpha_chat_index_error' );
		delete_post_meta( $post_id, '_alpha_chat_needs_update' );

		do_action( 'alpha_chat_post_forgotten', $post_id );
	}

	/** Forgets every learned post of a type, read 2,000 at a time. @return int Posts forgotten. */
	public function forget_type( string $post_type ): int {
		global $wpdb;
		$page      = 2000;
		$after     = 0;
		$forgotten = 0;
		do {
			// Paged by post ID, so a store that keeps the rows (a filtered vector store) never repeats a page.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT c.source_id FROM %i c INNER JOIN %i p ON p.ID = c.source_id WHERE c.source_type = %s AND p.post_type = %s AND c.source_id > %d ORDER BY c.source_id LIMIT %d',
					Schema::chunks_table(),
					$wpdb->posts,
					'post',
					$post_type,
					$after,
					$page
				)
			);
			$ids = array_map( 'intval', is_array( $ids ) ? $ids : [] );
			foreach ( $ids as $id ) {
				$this->forget_post( $id );
				$after = $id;
			}
			$forgotten += count( $ids );
			$read       = count( $ids );
		} while ( $read === $page );
		return $forgotten;
	}

	/** @return array<string, int> Learned posts by post type. */
	public function counts_by_type(): array {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.post_type, COUNT(DISTINCT c.source_id) AS posts FROM %i c INNER JOIN %i p ON p.ID = c.source_id WHERE c.source_type = %s GROUP BY p.post_type',
				Schema::chunks_table(),
				$wpdb->posts,
				'post'
			),
			ARRAY_A
		);
		$counts = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$counts[ (string) $row['post_type'] ] = (int) $row['posts'];
		}
		return $counts;
	}

	/**
	 * Published posts with nothing to learn and no passages, by post type.
	 *
	 * @return array<string, int>
	 */
	public function nothing_by_type(): array {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Counts for the admin card; nothing to cache.
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.post_type, COUNT(DISTINCT p.ID) AS posts FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status = %s AND NOT EXISTS (SELECT 1 FROM %i c WHERE c.source_type = %s AND c.source_id = p.ID) GROUP BY p.post_type',
				$wpdb->postmeta,
				$wpdb->posts,
				self::NOTHING,
				'publish',
				Schema::chunks_table(),
				'post'
			),
			ARRAY_A
		);
		$counts = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$counts[ (string) $row['post_type'] ] = (int) $row['posts'];
		}
		return $counts;
	}

	/**
	 * Marks a post as changed since it was learned. The 30-minute check learns it again; the value
	 * is when it was first marked, so the oldest change is learned first.
	 */
	public function mark_for_reindex( int $post_id ): void {
		if ( (int) get_post_meta( $post_id, '_alpha_chat_needs_update', true ) <= 0 ) {
			update_post_meta( $post_id, '_alpha_chat_needs_update', time() );
		}
	}

	/**
	 * Whether what Chat would learn from a post now differs from what it learned: its passages, or
	 * the search model they were learned with. A post that was never learned has changed.
	 */
	public function changed( WP_Post $post ): bool {
		$model = $this->target_model();
		if ( '' === $model || ! $this->is_indexed( $post->ID, $model ) ) {
			return true;
		}
		$stored = (string) get_post_meta( $post->ID, '_alpha_chat_content_hash', true );
		return '' === $stored || hash( 'sha256', implode( "\n---\n", $this->chunks( $post ) ) ) !== $stored
			|| (string) get_post_meta( $post->ID, '_alpha_chat_embedding_model', true ) !== $model;
	}

	/**
	 * Forgets learned posts that are no longer published (trashed, drafted, deleted) by a path
	 * that skipped the hooks. @return int Posts forgotten.
	 */
	public function forget_unpublished( int $limit = 100 ): int {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT c.source_id FROM %i c LEFT JOIN %i p ON p.ID = c.source_id WHERE c.source_type = %s AND (p.ID IS NULL OR p.post_status <> %s) LIMIT %d',
				Schema::chunks_table(),
				$wpdb->posts,
				'post',
				'publish',
				max( 1, $limit )
			)
		);
		foreach ( $ids as $id ) {
			$this->forget_post( (int) $id );
		}
		return count( $ids );
	}

	/** Whether the post has passages, of the given search model when one is given. */
	public function is_indexed( int $post_id, string $model = '' ): bool {
		global $wpdb;
		$table = Schema::chunks_table();
		if ( '' === $model ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE source_type = %s AND source_id = %d LIMIT 1', $table, 'post', $post_id ) );
		}
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE source_type = %s AND source_id = %d AND embedding_model = %s LIMIT 1', $table, 'post', $post_id, $model ) );
	}

	/** @return array{chunks: int, posts: int} */
	public function stats(): array {
		global $wpdb;

		// Passages of the model search uses; while a new model is learned, both sit side by side.
		$active = SearchModel::active();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$chunks = '' === $active ? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::chunks_table() ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE embedding_model = %s', Schema::chunks_table(), $active ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$posts = $wpdb->get_var( 'SELECT COUNT(DISTINCT source_id) FROM ' . esc_sql( Schema::chunks_table() ) . " WHERE source_type = 'post'" );

		return [
			'chunks' => (int) $chunks,
			'posts'  => (int) $posts,
		];
	}
}
