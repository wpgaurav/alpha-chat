<?php

declare(strict_types=1);

namespace AlphaChat\KnowledgeBase;

use AlphaChat\Scheduler\Recurring;
use AlphaChat\Scheduler\ReindexScheduler;
use AlphaChat\Settings\SettingsRepository;
use WP_Post;

/**
 * Keeps what Chat learned current. A change (a save, a store update, new terms or custom fields)
 * only marks the post; the 30-minute check learns marked posts again, and only when their
 * passages differ. Unpublishing, trashing, deleting and restricting (a password) forget a post
 * at once.
 */
final class PostHooks {

	/** @var list<string>|null Meta keys whose changes are watched, read once per request. */
	private ?array $watched = null;

	public function __construct(
		private readonly Indexer $indexer,
		private readonly ReindexScheduler $scheduler,
		private readonly SettingsRepository $settings,
	) {
	}

	public function register(): void {
		add_action( 'save_post', [ $this, 'on_save_post' ], 10, 3 );
		add_action( 'delete_post', [ $this, 'on_delete_post' ], 10, 1 );
		add_action( 'wp_trash_post', [ $this, 'on_trash_post' ], 10, 1 );
		add_action( 'untrashed_post', [ $this, 'on_untrash_post' ], 10, 1 );
		// Custom fields Chat learns, changed without a post save.
		foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
			add_action( $hook, [ $this, 'on_meta_change' ], 10, 3 );
		}
		// Terms are learned with the post.
		add_action( 'set_object_terms', [ $this, 'on_object_terms' ], 10, 4 );

		// Store data lives outside the post, so its own save hooks re-learn the product.
		add_action(
			'woocommerce_update_product',
			function ( $id ): void {
				$this->on_store_change( (int) $id );
			},
			20,
			1
		);
		add_action(
			'woocommerce_update_product_variation',
			function ( $id ): void {
				$this->on_store_change( (int) wp_get_post_parent_id( (int) $id ) );
			},
			20,
			1
		);
		add_action(
			'woocommerce_save_product_variation',
			function ( $id ): void {
				$this->on_store_change( (int) wp_get_post_parent_id( (int) $id ) );
			},
			20,
			1
		);
		add_action(
			'woocommerce_product_set_stock_status',
			function ( $id ): void {
				$this->on_store_change( (int) $id );
			},
			20,
			1
		);
		add_action(
			'woocommerce_variation_set_stock_status',
			function ( $id ): void {
				$this->on_store_change( (int) wp_get_post_parent_id( (int) $id ) );
			},
			20,
			1
		);
		add_action(
			'fluent_cart/product_updated',
			function ( $args ): void {
				$this->on_store_change( self::fluent_cart_product( $args ) );
			},
			20,
			1
		);
		add_action(
			'fluent_cart/product/variants_updated',
			function ( $args ): void {
				$this->on_store_change( is_array( $args ) ? (int) ( $args['post_id'] ?? 0 ) : 0 );
			},
			20,
			1
		);
		add_action(
			ReindexScheduler::PRODUCTS_HOOK,
			function (): void {
				$this->refresh_products();
			}
		);
		Recurring::ensure( ReindexScheduler::PRODUCTS_HOOK, DAY_IN_SECONDS );
	}

	/**
	 * Marks a product for the next 30-minute check after its price, options, stock status or
	 * license terms change. Returns whether it was marked.
	 */
	public function on_store_change( int $post_id ): bool {
		return $this->on_content_change( $post_id );
	}

	/**
	 * Marks a published post for the next 30-minute check when Chat is on and the post is (or
	 * should be) learned. Returns whether it was marked.
	 */
	public function on_content_change( int $post_id ): bool {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! (bool) $this->settings->get( 'chat_enabled', false ) ) {
			return false;
		}
		$automatic = in_array( $post->post_type, (array) $this->settings->get( 'knowledge_post_types', [] ), true );
		if ( ! $automatic && ! $this->indexer->is_indexed( $post_id ) ) {
			return false;
		}
		$this->indexer->mark_for_reindex( $post_id );
		return true;
	}

	/**
	 * Post meta changed, perhaps without a post save (an import, WP-CLI, the REST API). Marks the
	 * post when the key is a custom field Chat reads (an Advanced Custom Fields field or meta
	 * registered for the post type) or a key added with the alpha_chat_watched_meta filter. View
	 * counters and other plugin bookkeeping mark nothing.
	 */
	public function on_meta_change( mixed $meta_id, mixed $post_id, mixed $meta_key ): void {
		unset( $meta_id );
		if ( ! is_string( $meta_key ) || '' === $meta_key || ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			return;
		}
		/**
		 * Post meta whose changes change what Chat learns from a post, for text added through the
		 * alpha_chat_post_html filter.
		 *
		 * @param list<string> $keys Meta keys.
		 */
		$this->watched ??= array_values( array_filter( (array) apply_filters( 'alpha_chat_watched_meta', [] ), 'is_string' ) );
		if ( in_array( $meta_key, $this->watched, true ) || self::reads_field( (int) $post_id, $meta_key ) ) {
			$this->on_content_change( (int) $post_id );
		}
	}

	/**
	 * Whether PostFields reads this meta key: meta registered for the post type, or an Advanced
	 * Custom Fields value, which keeps its field key under the same name with an underscore
	 * ("_normal_price" holds "field_63779f8ca8a4e"). A new field's reference is written after its
	 * value, so the reference itself counts too.
	 */
	public static function reads_field( int $post_id, string $meta_key ): bool {
		$type = get_post_type( $post_id );
		if ( ! is_string( $type ) || '' === $type ) {
			return false;
		}
		if ( ! str_starts_with( $meta_key, '_' ) && registered_meta_key_exists( 'post', $meta_key, $type ) ) {
			return true;
		}
		$reference = get_post_meta( $post_id, str_starts_with( $meta_key, '_' ) ? $meta_key : '_' . $meta_key, true );
		return is_string( $reference ) && str_starts_with( $reference, 'field_' );
	}

	/**
	 * A post's terms changed: its categories, tags or other terms, which Chat learns with it.
	 *
	 * @param mixed $terms
	 */
	public function on_object_terms( mixed $object_id, mixed $terms, mixed $tt_ids, mixed $taxonomy ): void {
		unset( $terms, $tt_ids );
		if ( ! is_string( $taxonomy ) || 'post_format' === $taxonomy ) {
			return;
		}
		$this->on_content_change( (int) $object_id );
	}

	/**
	 * Forgets a learned post that is now for some readers only (see Indexer::restricted()), and
	 * marks it, like the indexer does, as having nothing to learn. Returns whether the post is
	 * restricted, learned or not. Costs one indexed lookup for a restricted post, none otherwise.
	 */
	public function forget_if_restricted( WP_Post $post ): bool {
		if ( ! Indexer::restricted( $post ) ) {
			return false;
		}
		$learned = $this->indexer->is_indexed( $post->ID );
		if ( $learned ) {
			$this->indexer->forget_post( $post->ID );
		}
		if ( $learned || in_array( $post->post_type, (array) $this->settings->get( 'knowledge_post_types', [] ), true ) ) {
			update_post_meta( $post->ID, Indexer::NOTHING, time() );
		}
		return true;
	}

	/**
	 * Daily: compares every learned store product with what Chat learned, for changes no hook
	 * reports (such as FluentCart license settings), and marks the changed ones for the next
	 * 30-minute check. Nothing is embedded here. Also queues posts the chosen search model still
	 * lacks, so a switch held back by a failed post, or a vector size changed in code, finishes.
	 *
	 * @return int Products marked.
	 */
	public function refresh_products(): int {
		if ( ! (bool) $this->settings->get( 'chat_enabled', false ) ) {
			return 0;
		}
		if ( 0 === $this->scheduler->queue_counts()['pending'] ) {
			$this->scheduler->queue_relearn();
		}
		$chosen = (array) $this->settings->get( 'knowledge_post_types', [] );
		$counts = $this->indexer->counts_by_type();
		$marked = 0;
		foreach ( array_keys( ProductFacts::types() ) as $type ) {
			if ( ! in_array( $type, $chosen, true ) && ( $counts[ $type ] ?? 0 ) === 0 ) {
				continue;
			}
			$automatic = in_array( $type, $chosen, true );
			$ids       = get_posts(
				[
					'post_type'      => $type,
					'post_status'    => 'publish',
					'posts_per_page' => 5000,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				]
			);
			foreach ( $ids as $id ) {
				$post  = get_post( (int) $id );
				$learn = $post instanceof WP_Post && ( $automatic || $this->indexer->is_indexed( $post->ID ) );
				if ( $learn && $this->indexer->changed( $post ) ) {
					$this->indexer->mark_for_reindex( $post->ID );
					++$marked;
				}
			}
		}
		return $marked;
	}

	/** The product ID in FluentCart's product_updated payload, whichever shape it has. */
	public static function fluent_cart_product( mixed $args ): int {
		$product = is_array( $args ) ? ( $args['product'] ?? null ) : null;
		return match ( true ) {
			is_object( $product ) => (int) ( $product->ID ?? $product->id ?? 0 ),
			is_array( $product ) => (int) ( $product['ID'] ?? $product['id'] ?? 0 ),
			default => (int) ( is_array( $args ) ? ( $args['data']['ID'] ?? $args['data']['id'] ?? 0 ) : 0 ),
		};
	}

	public function on_save_post( int $post_id, WP_Post $post, bool $update ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// A password set is forgotten at once, on every save path (Quick Edit and bulk edit too) and whether or not Chat is on: waiting
		// for the 30-minute check would let Chat keep quoting it meanwhile.
		if ( $this->forget_if_restricted( $post ) ) {
			return;
		}

		if ( isset( $_REQUEST['bulk_edit'] ) || isset( $_REQUEST['_inline_edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		// While Chat is off nothing is indexed; Knowledge → Reindex all catches up once it is on.
		if ( ! (bool) $this->settings->get( 'chat_enabled', false ) ) {
			return;
		}

		// Post types chosen under Knowledge are learned as they are published; other posts only
		// when someone added them to the knowledge base by hand.
		$automatic = in_array( $post->post_type, (array) $this->settings->get( 'knowledge_post_types', [] ), true );
		if ( ! $automatic && ! $this->indexer->is_indexed( $post_id ) ) {
			return;
		}

		if ( 'publish' !== $post->post_status ) {
			if ( $this->indexer->is_indexed( $post_id ) ) {
				$this->indexer->forget_post( $post_id );
			}
			return;
		}

		// Learned again by the 30-minute check, and only if what Chat learns from it changed.
		if ( $update || $automatic ) {
			$this->indexer->mark_for_reindex( $post_id );
		}
	}

	public function on_delete_post( int $post_id ): void {
		// delete_post also fires for every revision and autosave, which are never
		// indexed. Skipping them avoids a DELETE plus six meta deletes each time
		// WordPress prunes revision history.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$this->indexer->forget_post( $post_id );
	}

	/**
	 * Trashing drops the chunks but remembers that the post was in the knowledge
	 * base, so restoring it can put it back.
	 */
	public function on_trash_post( int $post_id ): void {
		if ( ! $this->indexer->is_indexed( $post_id ) ) {
			return;
		}

		$this->indexer->forget_post( $post_id );
		update_post_meta( $post_id, '_alpha_chat_restore_on_untrash', 1 );
	}

	public function on_untrash_post( int $post_id ): void {
		if ( ! get_post_meta( $post_id, '_alpha_chat_restore_on_untrash', true ) ) {
			return;
		}

		delete_post_meta( $post_id, '_alpha_chat_restore_on_untrash' );

		if ( 'publish' === get_post_status( $post_id ) ) {
			$this->indexer->mark_for_reindex( $post_id );
		}
	}
}
