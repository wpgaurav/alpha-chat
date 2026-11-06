<?php

declare(strict_types=1);

namespace AlphaChat\Providers\VectorStore;

use AlphaChat\Providers\Contracts\VectorStore;
use AlphaChat\Providers\KeywordEmbeddings;
use AlphaChat\Database\Schema;
use AlphaChat\Text\Similarity;
use Generator;

/**
 * Passages in the site database, searched in PHP.
 *
 * Every passage of the search model is scored by meaning (a full scan of id and vector only, the
 * vectors cached in the object cache when the site has a persistent one), and that ranking is
 * fused with the FULLTEXT ranking by reciprocal rank fusion, so exact product names and error
 * codes still rise to the top. Only the top passages' text is read. Above the full-scan limit,
 * search scores a shortlist instead: the FULLTEXT top 50 and the current page's passages.
 */
final class DatabaseVectorStore implements VectorStore {

	/** Changes on every passage write or delete; cached vectors are keyed by it. */
	public const VERSION_OPTION = 'alpha_chat_index_version';
	public const CACHE_GROUP    = 'alpha_chat';
	/**
	 * Vector values (passages × dimensions) one search scans in full: 5,000 passages at 512
	 * dimensions, proportionally fewer for longer vectors. See tools/bench/chat-scan.php.
	 */
	public const FULL_SCAN_VALUES = 2_560_000;
	/** Keyword search without FULLTEXT reads every passage's text, which costs about 3 times as much. */
	public const KEYWORD_SCAN_MAX = 2000;
	/** Reciprocal rank fusion constant: a passage scores 1 / (k + rank) in each ranking. */
	public const RRF_K = 60;
	/** Rows read per query, and per cached segment, while scanning. */
	private const PAGE           = 250;
	private const CACHE_TTL      = 86400;
	private const FULLTEXT_LIMIT = 50;

	/**
	 * @param list<float>          $vector
	 * @param array<string, mixed> $metadata
	 */
	public function upsert( string $id, array $vector, array $metadata = [] ): void {
		global $wpdb;

		[ $source_type, $source_id, $chunk_index ] = self::parse_id( $id );

		$table = Schema::chunks_table();
		$model = (string) ( $metadata['embedding_model'] ?? '' );
		$data  = [
			'source_type'     => $source_type,
			'source_id'       => $source_id,
			'chunk_index'     => $chunk_index,
			'content'         => (string) ( $metadata['content'] ?? '' ),
			'token_count'     => (int) ( $metadata['token_count'] ?? 0 ),
			'content_hash'    => (string) ( $metadata['content_hash'] ?? '' ),
			'embedding'       => Similarity::pack( Similarity::normalize( $vector ) ),
			'embedding_model' => $model,
			'status'          => 'ready',
		];

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE source_type = %s AND source_id = %d AND embedding_model = %s AND chunk_index = %d',
				$table,
				$source_type,
				$source_id,
				$model,
				$chunk_index
			)
		);

		if ( $existing ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			$wpdb->update(
				$table,
				$data,
				[ 'id' => (int) $existing ],
				[ '%s', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s' ],
				[ '%d' ]
			);
		} else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			$wpdb->insert(
				$table,
				$data,
				[ '%s', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s' ]
			);
		}
		self::touch();
	}

	/**
	 * Replaces one search model's passages of a source in one transaction: the old passages stay
	 * searchable until the new ones are all written, and a failure leaves them untouched. Other
	 * models' passages of the source are kept. Returns whether the new passages were written.
	 *
	 * @param array<int, array{vector: list<float>, content: string, token_count: int, content_hash: string}> $chunks By chunk number.
	 */
	public function replace_source( string $source_type, int $source_id, string $embedding_model, array $chunks ): bool {
		global $wpdb;
		$table = Schema::chunks_table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$began = false !== $wpdb->query( 'START TRANSACTION' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$ok = false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_type = %s AND source_id = %d AND embedding_model = %s', $table, $source_type, $source_id, $embedding_model ) );
		// One INSERT per 50 passages keeps each statement well under max_allowed_packet.
		foreach ( array_chunk( $chunks, 50, true ) as $batch ) {
			if ( ! $ok ) {
				break;
			}
			$values = [];
			$args   = [ $table ];
			foreach ( $batch as $index => $chunk ) {
				$values[] = '(%s, %d, %d, %s, %d, %s, %s, %s, %s)';
				array_push( $args, $source_type, $source_id, (int) $index, $chunk['content'], $chunk['token_count'], Similarity::pack( Similarity::normalize( $chunk['vector'] ) ), $embedding_model, $chunk['content_hash'], 'ready' );
			}
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One value group per passage; every value is bound.
			$ok = false !== $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (source_type, source_id, chunk_index, content, token_count, embedding, embedding_model, content_hash, status) VALUES ' . implode( ', ', $values ), $args ) );
		}
		if ( $began && $ok ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			$wpdb->query( 'COMMIT' );
		} elseif ( $began ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			$wpdb->query( 'ROLLBACK' );
		}
		if ( $ok || ! $began ) {
			self::touch();
		}
		return $ok;
	}

	public function delete( string $id ): void {
		global $wpdb;

		[ $source_type, $source_id, $chunk_index ] = self::parse_id( $id );
		$table                                     = Schema::chunks_table();

		if ( -1 === $chunk_index ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			$wpdb->delete(
				$table,
				[
					'source_type' => $source_type,
					'source_id'   => $source_id,
				],
				[ '%s', '%d' ]
			);
			self::touch();
			return;
		}

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
		$wpdb->delete(
			$table,
			[
				'source_type' => $source_type,
				'source_id'   => $source_id,
				'chunk_index' => $chunk_index,
			],
			[ '%s', '%d', '%d' ]
		);
		self::touch();
	}

	/**
	 * @param list<float> $query
	 *
	 * @return list<array{id: string, score: float, metadata: array<string, mixed>}>
	 */
	public function search( array $query, int $limit = 5, float $threshold = 0.0, string $embedding_model = '', array $options = [] ): array {
		$text_query       = trim( (string) ( $options['text_query'] ?? '' ) );
		$prefer_source_id = (int) ( $options['prefer_source_id'] ?? 0 );
		$prefer_bonus     = (float) ( $options['prefer_bonus'] ?? 0.05 );
		$prefer_force     = (int) ( $options['prefer_force'] ?? 2 );
		$limit            = max( 1, $limit );
		// Posts left out of this search, such as docs a connected site's Chat does not answer from.
		$exclude = is_array( $options['exclude_sources'] ?? null ) ? $options['exclude_sources'] : [];
		if ( isset( $exclude[ $prefer_source_id ] ) ) {
			$prefer_source_id = 0;
		}

		if ( KeywordEmbeddings::MODEL === $embedding_model ) {
			return $this->keyword_search( $text_query, $limit, $threshold, $prefer_source_id, $prefer_bonus, $prefer_force, $exclude );
		}
		if ( [] === $query ) {
			return [];
		}

		if ( '' !== $embedding_model && $this->count( $embedding_model ) <= self::full_scan_max( $embedding_model, count( $query ) ) ) {
			[ $scores, $page ] = $this->scan( $query, $embedding_model, $threshold, $prefer_source_id, $prefer_bonus, $exclude );
			$lexical           = $this->fulltext_ids( $text_query, $embedding_model );
		} else {
			[ $scores, $page, $lexical ] = $this->score_candidates( $query, $text_query, $embedding_model, $threshold, $prefer_source_id, $prefer_bonus, $exclude );
		}

		/**
		 * Filter the reciprocal rank fusion constant. Lower values let the top of each ranking
		 * count for more; 60 is the usual choice.
		 *
		 * @param int $k Constant k in 1 / (k + rank).
		 */
		$k      = max( 1, (int) apply_filters( 'alpha_chat_rrf_k', self::RRF_K ) );
		$ranked = self::fuse( $scores, $lexical, $threshold, $page, $prefer_force, $limit, $k );

		$rows = $this->rows_by_id( array_column( $ranked, 'id' ) );
		$out  = [];
		foreach ( $ranked as $item ) {
			$row = $rows[ $item['id'] ] ?? null;
			if ( null === $row ) {
				continue;
			}
			$out[] = self::item( $row, $item['score'], $item['fused'] );
		}
		return $out;
	}

	/**
	 * Ranks passages by reciprocal rank fusion of the meaning ranking and the FULLTEXT ranking.
	 * Only passages whose meaning score reaches the threshold take part, so a question with no
	 * matching docs still finds nothing; up to $force passages of the current page take part
	 * whatever their score.
	 *
	 * @param array<int, float> $semantic Row id => meaning score, current-page bonus included.
	 * @param list<int>         $lexical  Row ids from FULLTEXT, best first.
	 * @param array<int, true>  $page     Row ids of the current page.
	 *
	 * @return list<array{id: int, score: float, fused: float}> Best first, at most $limit.
	 */
	public static function fuse( array $semantic, array $lexical, float $threshold, array $page, int $force, int $limit, int $k = self::RRF_K ): array {
		arsort( $semantic );
		$forced = [];
		foreach ( $semantic as $id => $score ) {
			if ( count( $forced ) >= $force ) {
				break;
			}
			if ( isset( $page[ $id ] ) ) {
				$forced[ $id ] = true;
			}
		}

		$fused = [];
		$rank  = 0;
		foreach ( $semantic as $id => $score ) {
			++$rank;
			if ( $score >= $threshold || isset( $forced[ $id ] ) ) {
				$fused[ $id ] = 1.0 / ( $k + $rank );
			}
		}
		foreach ( $lexical as $position => $id ) {
			if ( isset( $fused[ $id ] ) ) {
				$fused[ $id ] += 1.0 / ( $k + $position + 1 );
			}
		}

		$ids = array_keys( $fused );
		usort( $ids, static fn ( int $a, int $b ): int => [ $fused[ $b ], $semantic[ $b ] ] <=> [ $fused[ $a ], $semantic[ $a ] ] );

		$out = [];
		foreach ( array_slice( $ids, 0, max( 1, $limit ) ) as $id ) {
			$out[] = [ 'id' => $id, 'score' => $semantic[ $id ], 'fused' => $fused[ $id ] ];
		}
		return $out;
	}

	/**
	 * The most passages one search scans in full before it scores a shortlist instead: 5,000 at
	 * 512 dimensions, 2,500 at 1,024, 1,666 at 1,536; 2,000 for keyword search.
	 */
	public static function full_scan_max( string $embedding_model = '', int $dimensions = 512 ): int {
		$default = KeywordEmbeddings::MODEL === $embedding_model ? self::KEYWORD_SCAN_MAX : intdiv( self::FULL_SCAN_VALUES, max( 1, $dimensions ) );

		/**
		 * Filter how many passages are scanned in full on every question.
		 *
		 * Every passage's vector is read and scored in PHP while the visitor waits, so this is a
		 * latency budget. Above it, search scores the FULLTEXT top 50 and the current page.
		 *
		 * @param int    $max             Most passages to scan: 5,000 at 512 dimensions, fewer for longer vectors.
		 * @param string $embedding_model Search model id.
		 * @param int    $dimensions      Vector size.
		 */
		return max( 0, (int) apply_filters( 'alpha_chat_full_scan_max_chunks', $default, $embedding_model, $dimensions ) );
	}

	/** Marks every cached vector set stale. Called on every passage write and delete. */
	public static function touch(): void {
		update_option( self::VERSION_OPTION, bin2hex( random_bytes( 6 ) ), true );
	}

	public static function version(): string {
		$version = get_option( self::VERSION_OPTION, '' );
		return is_string( $version ) && '' !== $version ? $version : '0';
	}

	/**
	 * Scores every passage of a model by meaning, reading ids and vectors only.
	 *
	 * @param list<float>      $query
	 * @param array<int, true> $exclude Source posts to leave out.
	 *
	 * @return array{0: array<int, float>, 1: array<int, true>} Scores of passages that reach the threshold or are on the current page; current-page row ids.
	 */
	private function scan( array $query, string $embedding_model, float $threshold, int $prefer_source_id, float $prefer_bonus, array $exclude = [] ): array {
		$dims = count( $query );
		// Stored vectors have length 1, so with a unit-length query the dot product is the cosine.
		$q      = array_combine( range( 1, $dims ), Similarity::normalize( $query ) );
		$format = 'g' . $dims;
		$record = 8 + 4 * $dims;
		$scores = [];
		$page   = [];

		foreach ( $this->segments( $embedding_model ) as $segment ) {
			$header = unpack( 'V', $segment );
			if ( ! is_array( $header ) || (int) $header[1] !== $dims ) {
				continue; // Vectors of another size are never comparable.
			}
			$length = strlen( $segment );
			for ( $offset = 4; $offset + $record <= $length; $offset += $record ) {
				$head = unpack( 'Vid/Vsource', $segment, $offset );
				if ( ! is_array( $head ) || isset( $exclude[ (int) $head['source'] ] ) ) {
					continue;
				}
				$vector = unpack( $format, $segment, $offset + 8 );
				if ( ! is_array( $vector ) ) {
					continue;
				}
				$dot = 0.0;
				foreach ( $vector as $i => $value ) {
					$dot += $value * $q[ $i ];
				}
				$id = (int) $head['id'];
				if ( $prefer_source_id > 0 && (int) $head['source'] === $prefer_source_id ) {
					$dot          += $prefer_bonus;
					$page[ $id ]   = true;
					$scores[ $id ] = $dot;
				} elseif ( $dot >= $threshold ) {
					$scores[ $id ] = $dot;
				}
			}
		}
		return [ $scores, $page ];
	}

	/**
	 * A model's ids, source ids and vectors in segments of up to 250 passages: a 4-byte vector
	 * size, then per passage a 4-byte id, a 4-byte source id and the float32 vector. Segments
	 * come from the persistent object cache when there is one, otherwise from the database, a
	 * page at a time, so memory stays flat however many passages there are.
	 *
	 * @return Generator<int, string>
	 */
	private function segments( string $embedding_model ): Generator {
		$persistent = wp_using_ext_object_cache();
		$base       = 'vectors:' . md5( $embedding_model ) . ':' . self::version();
		$after      = 0;

		if ( $persistent ) {
			$meta = wp_cache_get( $base, self::CACHE_GROUP );
			if ( is_array( $meta ) && isset( $meta['segments'], $meta['last'] ) ) {
				$keys = [];
				for ( $i = 0; $i < (int) $meta['segments']; $i++ ) {
					$keys[] = $base . ':' . $i;
				}
				foreach ( array_chunk( $keys, 8 ) as $batch ) {
					$found = wp_cache_get_multiple( $batch, self::CACHE_GROUP );
					foreach ( $batch as $key ) {
						$segment = $found[ $key ] ?? false;
						if ( ! is_string( $segment ) || strlen( $segment ) < 4 ) {
							// An evicted segment: read the rest from the database and rebuild next time.
							wp_cache_delete( $base, self::CACHE_GROUP );
							yield from $this->database_segments( $embedding_model, $after, null, 0 );
							return;
						}
						$after = self::last_id( $segment );
						yield $segment;
					}
				}
				return;
			}
		}

		yield from $this->database_segments( $embedding_model, 0, $persistent ? $base : null, 0 );
	}

	/** @return Generator<int, string> */
	private function database_segments( string $embedding_model, int $after, ?string $cache_base, int $index ): Generator {
		global $wpdb;
		$table = Schema::chunks_table();
		$count = 0;
		$dims  = 0;
		do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; cached in the object cache when there is one.
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, source_id, embedding FROM %i WHERE embedding_model = %s AND status = 'ready' AND embedding IS NOT NULL AND id > %d ORDER BY id LIMIT %d", $table, $embedding_model, $after, self::PAGE ), ARRAY_N );
			$rows    = is_array( $rows ) ? $rows : [];
			$segment = '';
			foreach ( $rows as $row ) {
				$after = (int) $row[0];
				$blob  = (string) $row[2];
				$bytes = strlen( $blob );
				if ( 0 === $dims && $bytes > 0 && 0 === $bytes % 4 ) {
					$dims = intdiv( $bytes, 4 );
				}
				if ( 0 === $dims || $bytes !== $dims * 4 ) {
					continue;
				}
				$segment .= pack( 'VV', $after, (int) $row[1] ) . $blob;
				++$count;
			}
			if ( '' !== $segment ) {
				$segment = pack( 'V', $dims ) . $segment;
				if ( null !== $cache_base ) {
					wp_cache_set( $cache_base . ':' . $index, $segment, self::CACHE_GROUP, self::CACHE_TTL );
				}
				++$index;
				yield $segment;
			}
			$read = count( $rows );
		} while ( self::PAGE === $read );

		if ( null !== $cache_base ) {
			// Written last, so a half-built set is never read.
			wp_cache_set( $cache_base, [ 'segments' => $index, 'count' => $count, 'dims' => $dims, 'last' => $after ], self::CACHE_GROUP, self::CACHE_TTL );
		}
	}

	private static function last_id( string $segment ): int {
		$header = unpack( 'V', $segment );
		$dims   = is_array( $header ) ? (int) $header[1] : 0;
		$record = 8 + 4 * $dims;
		if ( $dims <= 0 || strlen( $segment ) < 4 + $record ) {
			return 0;
		}
		$head = unpack( 'V', $segment, strlen( $segment ) - $record );
		return is_array( $head ) ? (int) $head[1] : 0;
	}

	/** Passages a model has, from the cached set when it is warm. */
	private function count( string $embedding_model ): int {
		if ( wp_using_ext_object_cache() ) {
			$meta = wp_cache_get( 'vectors:' . md5( $embedding_model ) . ':' . self::version(), self::CACHE_GROUP );
			if ( is_array( $meta ) && isset( $meta['count'] ) ) {
				return (int) $meta['count'];
			}
		}
		global $wpdb;
		// Answered from the (embedding_model, status) index alone; passages without a vector are skipped by the scan.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; one indexed count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE embedding_model = %s AND status = 'ready'", Schema::chunks_table(), $embedding_model ) );
	}

	/**
	 * Above the full-scan limit: scores the FULLTEXT top 50, the current page's passages and,
	 * when both are empty, the newest passages.
	 *
	 * @param list<float>      $query
	 * @param array<int, true> $exclude Source posts to leave out.
	 *
	 * @return array{0: array<int, float>, 1: array<int, true>, 2: list<int>}
	 */
	private function score_candidates( array $query, string $text_query, string $embedding_model, float $threshold, int $prefer_source_id, float $prefer_bonus, array $exclude = [] ): array {
		$fulltext = '' !== $text_query ? $this->fulltext_rows( $text_query, $embedding_model, self::FULLTEXT_LIMIT ) : [];
		$rows     = $this->candidate_rows( $fulltext, $embedding_model, $prefer_source_id );

		/**
		 * Filter retrieval candidate rows before they are scored. Runs only above the full-scan
		 * limit (alpha_chat_full_scan_max_chunks), when search scores a shortlist.
		 *
		 * @param list<array<string, mixed>> $rows            Candidate chunk rows.
		 * @param string                     $text_query      Text used for FULLTEXT.
		 * @param string                     $embedding_model Active embedding model.
		 */
		$rows = (array) apply_filters( 'alpha_chat_retrieval_candidates', $rows, $text_query, $embedding_model );

		$scores = [];
		$page   = [];
		foreach ( $rows as $row ) {
			if ( isset( $exclude[ (int) ( $row['source_id'] ?? 0 ) ] ) ) {
				continue;
			}
			$vector = Similarity::unpack( (string) ( $row['embedding'] ?? '' ) );
			if ( empty( $vector ) ) {
				continue;
			}
			$id    = (int) ( $row['id'] ?? 0 );
			$score = Similarity::cosine( $query, $vector );
			if ( $prefer_source_id > 0 && (int) ( $row['source_id'] ?? 0 ) === $prefer_source_id ) {
				$score      += $prefer_bonus;
				$page[ $id ] = true;
			} elseif ( $score < $threshold ) {
				continue;
			}
			$scores[ $id ] = $score;
		}
		return [ $scores, $page, array_map( static fn ( array $row ): int => (int) $row['id'], $fulltext ) ];
	}

	/**
	 * Keyword search ranks passages by the share of the question's words they contain. Without
	 * FULLTEXT (SQLite) it reads every passage up to the full-scan limit.
	 *
	 * @param array<int, true> $exclude Source posts to leave out.
	 *
	 * @return list<array{id: string, score: float, metadata: array<string, mixed>}>
	 */
	private function keyword_search( string $text_query, int $limit, float $threshold, int $prefer_source_id, float $prefer_bonus, int $prefer_force, array $exclude = [] ): array {
		$model = KeywordEmbeddings::MODEL;
		if ( ! self::supports_fulltext() && $this->count( $model ) <= self::full_scan_max( $model, 1 ) ) {
			$rows = $this->all_rows( $model );
		} else {
			$fulltext = '' !== $text_query ? $this->fulltext_rows( $text_query, $model, self::FULLTEXT_LIMIT ) : [];
			/** This filter is documented in scoreCandidates(). */
			$rows = (array) apply_filters( 'alpha_chat_retrieval_candidates', $this->candidate_rows( $fulltext, $model, $prefer_source_id ), $text_query, $model );
		}

		// Word overlap scores lower than meaning; a passage sharing a third of the words is relevant.
		$threshold = min( $threshold, 0.3 );
		$terms     = self::terms( $text_query );
		$scored    = [];
		$preferred = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$source_id = (int) ( $row['source_id'] ?? 0 );
			if ( isset( $exclude[ $source_id ] ) ) {
				continue;
			}
			$score   = self::keyword_score( $terms, (string) ( $row['content'] ?? '' ) );
			$current = $prefer_source_id > 0 && $source_id === $prefer_source_id;
			if ( $current ) {
				$score += $prefer_bonus;
			}
			$item = self::item( $row, $score );
			if ( $current ) {
				$preferred[] = $item;
			}
			if ( $score >= $threshold ) {
				$scored[] = $item;
			}
		}

		usort( $preferred, static fn ( array $a, array $b ): int => $b['score'] <=> $a['score'] );
		$merged = [];
		foreach ( array_merge( array_slice( $preferred, 0, max( 0, $prefer_force ) ), $scored ) as $item ) {
			$merged[ $item['id'] ] = $item;
		}
		$ranked = array_values( $merged );
		usort( $ranked, static fn ( array $a, array $b ): int => $b['score'] <=> $a['score'] );

		return array_slice( $ranked, 0, $limit );
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return array{id: string, score: float, metadata: array<string, mixed>}
	 */
	private static function item( array $row, float $score, ?float $fused = null ): array {
		$source_id = (int) ( $row['source_id'] ?? 0 );
		$metadata  = [
			'source_type' => (string) ( $row['source_type'] ?? 'post' ),
			'source_id'   => $source_id,
			'chunk_index' => (int) ( $row['chunk_index'] ?? 0 ),
			'content'     => (string) ( $row['content'] ?? '' ),
			'token_count' => (int) ( $row['token_count'] ?? 0 ),
		];
		if ( null !== $fused ) {
			$metadata['fused'] = $fused;
		}
		return [
			'id'       => self::build_id( $metadata['source_type'], $source_id, $metadata['chunk_index'] ),
			'score'    => $score,
			'metadata' => $metadata,
		];
	}

	/**
	 * Share of the question's words found in a passage, 0 to 1.
	 *
	 * @param array<string, true> $terms
	 */
	public static function keyword_score( array $terms, string $content ): float {
		if ( [] === $terms ) {
			return 0.0;
		}
		// Question terms are already long words that are not stop words, so every word of the
		// passage can be looked up as it is, without filtering it first.
		$found = array_flip( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $content ) ) ?: [] );
		$hits  = 0;
		foreach ( array_keys( $terms ) as $term ) {
			if ( isset( $found[ $term ] ) ) {
				++$hits;
			}
		}
		return $hits / count( $terms );
	}

	/** @return array<string, true> Lower-case words of three or more letters, without common English words. */
	public static function terms( string $text ): array {
		static $stop = [
			'the',
			'and',
			'for',
			'are',
			'but',
			'not',
			'you',
			'your',
			'with',
			'can',
			'how',
			'what',
			'when',
			'where',
			'why',
			'who',
			'this',
			'that',
			'there',
			'from',
			'have',
			'has',
			'does',
			'did',
			'was',
			'were',
			'will',
			'would',
			'should',
			'could',
			'into',
			'about',
			'which',
			'their',
			'them',
			'they',
			'its',
			'any',
			'all',
			'our',
			'out',
			'use',
			'using',
			'get',
			'set',
			'need',
			'want',
			'like',
			'just',
		];
		$words       = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $text ) ) ?: [];
		$out         = [];
		foreach ( $words as $word ) {
			if ( mb_strlen( $word ) >= 3 && ! in_array( $word, $stop, true ) ) {
				$out[ $word ] = true;
			}
		}
		return $out;
	}

	/**
	 * @param list<array<string, mixed>> $fulltext
	 *
	 * @return list<array<string, mixed>>
	 */
	private function candidate_rows( array $fulltext, string $embedding_model, int $prefer_source_id ): array {
		$by_id = [];
		foreach ( $fulltext as $row ) {
			$by_id[ (int) $row['id'] ] = $row;
		}

		if ( $prefer_source_id > 0 ) {
			foreach ( $this->source_rows( 'post', $prefer_source_id, $embedding_model ) as $row ) {
				$by_id[ (int) $row['id'] ] = $row;
			}
		}

		if ( empty( $by_id ) ) {
			/**
			 * Filter how many chunks are scanned when FULLTEXT finds nothing, above the full-scan
			 * limit.
			 *
			 * Every candidate is unpacked and cosine-scored in PHP on the request
			 * that the visitor is waiting on, so this is a latency budget, not a
			 * recall setting.
			 *
			 * @param int $limit Maximum candidate rows.
			 */
			$limit = (int) apply_filters( 'alpha_chat_fallback_candidates', 400 );

			foreach ( $this->fallback_rows( $embedding_model, max( 1, $limit ) ) as $row ) {
				$by_id[ (int) $row['id'] ] = $row;
			}
		}

		return array_values( $by_id );
	}

	/**
	 * FULLTEXT matches with their text and vectors, most relevant first. Ranked by id first, so the
	 * sort never carries passage text or vectors.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function fulltext_rows( string $text_query, string $embedding_model, int $limit ): array {
		$ids = $this->fulltext_ids( $text_query, $embedding_model, $limit );
		if ( [] === $ids ) {
			return [];
		}
		$rows = $this->rows_by_id( $ids, true );
		$out  = [];
		foreach ( $ids as $id ) {
			if ( isset( $rows[ $id ] ) ) {
				$out[] = $rows[ $id ];
			}
		}
		return $out;
	}

	/**
	 * Row ids of the FULLTEXT matches, most relevant first.
	 *
	 * @return list<int>
	 */
	private function fulltext_ids( string $text_query, string $embedding_model, int $limit = self::FULLTEXT_LIMIT ): array {
		global $wpdb;
		if ( '' === $text_query || ! self::supports_fulltext() ) {
			return [];
		}

		$sql  = 'SELECT id, MATCH(content) AGAINST (%s IN NATURAL LANGUAGE MODE) AS relevance FROM %i WHERE status = \'ready\' AND embedding IS NOT NULL';
		$args = [ $text_query, Schema::chunks_table() ];
		if ( '' !== $embedding_model ) {
			$sql   .= ' AND embedding_model = %s';
			$args[] = $embedding_model;
		}
		$sql   .= ' AND MATCH(content) AGAINST (%s IN NATURAL LANGUAGE MODE) ORDER BY relevance DESC, id ASC LIMIT %d';
		$args[] = $text_query;
		$args[] = $limit;

		$show_errors = $wpdb->hide_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- columns are fixed; values are bound.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( $show_errors ) {
			$wpdb->show_errors();
		}
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return [];
		}

		return array_map( static fn ( array $row ): int => (int) $row['id'], self::arrays( $rows ) );
	}

	/**
	 * Text and details of the given rows, by id, with their vectors when asked.
	 *
	 * @param list<int> $ids
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function rows_by_id( array $ids, bool $vectors = false ): array {
		global $wpdb;
		if ( [] === $ids ) {
			return [];
		}
		$columns      = 'id, source_type, source_id, chunk_index, content, token_count' . ( $vectors ? ', embedding' : '' );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- fixed columns; one %d per id.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . $columns . ' FROM %i WHERE id IN (' . $placeholders . ')', Schema::chunks_table(), ...$ids ), ARRAY_A );
		$out  = [];
		foreach ( self::arrays( is_array( $rows ) ? $rows : [] ) as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Every passage of a model, for keyword search without FULLTEXT.
	 *
	 * @return Generator<int, array<string, mixed>>
	 */
	private function all_rows( string $embedding_model ): Generator {
		global $wpdb;
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Chat storage tables; nothing to cache.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, source_type, source_id, chunk_index, content, token_count FROM %i WHERE embedding_model = %s AND status = 'ready' AND id > %d ORDER BY id LIMIT %d", Schema::chunks_table(), $embedding_model, $after, self::PAGE ), ARRAY_A );
			$rows = self::arrays( is_array( $rows ) ? $rows : [] );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				yield $row;
			}
			$read = count( $rows );
		} while ( self::PAGE === $read );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function source_rows( string $source_type, int $source_id, string $embedding_model ): array {
		global $wpdb;

		$sql  = "SELECT id, source_type, source_id, chunk_index, content, token_count, embedding FROM %i WHERE status = 'ready' AND embedding IS NOT NULL AND source_type = %s AND source_id = %d";
		$args = [ Schema::chunks_table(), $source_type, $source_id ];
		if ( '' !== $embedding_model ) {
			$sql   .= ' AND embedding_model = %s';
			$args[] = $embedding_model;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- values are bound.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return self::arrays( is_array( $rows ) ? $rows : [] );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function fallback_rows( string $embedding_model, int $limit ): array {
		global $wpdb;

		$sql  = "SELECT id, source_type, source_id, chunk_index, content, token_count, embedding FROM %i WHERE status = 'ready' AND embedding IS NOT NULL";
		$args = [ Schema::chunks_table() ];
		if ( '' !== $embedding_model ) {
			$sql   .= ' AND embedding_model = %s';
			$args[] = $embedding_model;
		}
		$sql   .= ' ORDER BY id DESC LIMIT %d';
		$args[] = $limit;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- values are bound.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return self::arrays( is_array( $rows ) ? $rows : [] );
	}

	/**
	 * @param array<mixed> $rows
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function arrays( array $rows ): array {
		$out = [];
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * @return array{0: string, 1: int, 2: int} tuple of source_type, source_id, chunk_index. chunk_index = -1 wildcards all chunks.
	 */
	public static function parse_id( string $id ): array {
		$parts = explode( ':', $id );
		$type  = '' !== $parts[0] ? $parts[0] : 'post';
		$sid   = isset( $parts[1] ) ? (int) $parts[1] : 0;
		$cidx  = isset( $parts[2] ) ? (int) $parts[2] : -1;
		return [ $type, $sid, $cidx ];
	}

	public static function build_id( string $source_type, int $source_id, int $chunk_index ): string {
		return sprintf( '%s:%d:%d', $source_type, $source_id, $chunk_index );
	}

	private static function supports_fulltext(): bool {
		static $supported = null;
		if ( null !== $supported ) {
			return $supported;
		}

		global $wpdb;
		$driver    = strtolower( $wpdb::class );
		$supported = ! str_contains( $driver, 'sqlite' );

		return $supported;
	}
}
