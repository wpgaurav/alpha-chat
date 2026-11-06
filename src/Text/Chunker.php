<?php

declare(strict_types=1);

namespace AlphaChat\Text;

final class Chunker {

	public function __construct(
		private readonly TokenCounter $counter,
		private readonly int $chunk_size = 400,
		private readonly int $overlap = 50,
	) {
	}

	/**
	 * Sections of rendered HTML, split at every H2 and H3 before tags are removed. Each has its
	 * heading path (the H2, then the H3 under it) and its text, heading included.
	 *
	 * @return list<array{heading: string, text: string}>
	 */
	public static function sections( string $html ): array {
		// Block ends become line breaks, so text from neighbouring blocks never runs together.
		$blocks   = 'p|div|li|h[1-6]|tr|td|th|dt|dd|blockquote|pre|ul|ol|table|section|figure|figcaption';
		$html     = (string) preg_replace( '#</(' . $blocks . ')>|<br\s*/?>#i', "$0\n", $html );
		$parts    = preg_split( '/(?=<h[23][\s>])/i', $html ) ?: [ $html ];
		$sections = [];
		$h2       = '';
		foreach ( $parts as $part ) {
			$heading = '';
			$title   = '';
			if ( preg_match( '/^<h([23])[^>]*>(.*?)<\/h\1>/is', $part, $match ) === 1 ) {
				$title = html_entity_decode( wp_strip_all_tags( $match[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$title = trim( (string) preg_replace( '/\s+/u', ' ', $title ) );
				$part  = substr( $part, strlen( $match[0] ) );
				if ( '2' === $match[1] ) {
					$h2      = $title;
					$heading = $title;
				} else {
					$heading = '' !== $h2 && '' !== $title ? $h2 . ' › ' . $title : $title;
				}
			}
			$text = trim( ( '' !== $title ? $title . "\n" : '' ) . wp_strip_all_tags( $part ) );
			if ( '' !== $text ) {
				$sections[] = [ 'heading' => $heading, 'text' => $text ];
			}
		}
		return $sections;
	}

	/**
	 * Chunks that never start or end inside a section unless the section alone is longer than
	 * a chunk. Whole sections are packed together up to the chunk size; a longer section is
	 * split by sentence, and its later pieces repeat the section's heading path. Every chunk
	 * starts with $context (the doc title and product), which counts toward the chunk size.
	 *
	 * @param list<array{heading: string, text: string}> $sections
	 *
	 * @return list<string>
	 */
	public function split_sections( array $sections, string $context = '' ): array {
		$context = trim( $context );
		$budget  = max( 32, $this->chunk_size - ( '' !== $context ? $this->counter->count( $context ) : 0 ) );
		$inner   = new self( $this->counter, $budget, min( $this->overlap, intdiv( $budget, 2 ) ) );
		$bodies  = [];
		$buffer  = '';
		$tokens  = 0;

		foreach ( $sections as $section ) {
			$text  = $this->normalise( $section['text'] );
			$count = '' !== $text ? $this->counter->count( $text ) : 0;
			if ( 0 === $count ) {
				continue;
			}
			if ( $count <= $budget ) {
				if ( '' !== $buffer && $tokens + $count > $budget ) {
					$bodies[] = [ '', $buffer ];
					$buffer   = '';
					$tokens   = 0;
				}
				$buffer  = '' !== $buffer ? $buffer . "\n\n" . $text : $text;
				$tokens += $count;
				continue;
			}
			if ( '' !== $buffer ) {
				$bodies[] = [ '', $buffer ];
				$buffer   = '';
				$tokens   = 0;
			}
			foreach ( $inner->split( $text ) as $piece => $body ) {
				$bodies[] = [ $piece > 0 ? $section['heading'] : '', $body ];
			}
		}
		if ( '' !== $buffer ) {
			$bodies[] = [ '', $buffer ];
		}

		$chunks = [];
		foreach ( $bodies as [ $heading, $body ] ) {
			$label    = implode( ' › ', array_filter( [ $context, $heading ], static fn ( string $part ): bool => '' !== $part ) );
			$chunks[] = '' !== $label ? $label . "\n\n" . $body : $body;
		}
		return $chunks;
	}

	/**
	 * Split text into chunks aligned to paragraph/sentence boundaries.
	 *
	 * @return list<string>
	 */
	public function split( string $text ): array {
		$text = $this->normalise( $text );
		if ( '' === $text ) {
			return [];
		}

		$paragraphs = preg_split( '/\n{2,}/u', $text ) ?: [];
		$sentences  = [];
		foreach ( $paragraphs as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( '' === $paragraph ) {
				continue;
			}
			$parts = preg_split( '/(?<=[.!?])\s+(?=[A-Z\p{Lu}])/u', $paragraph ) ?: [ $paragraph ];
			foreach ( $parts as $part ) {
				$part = trim( $part );
				if ( '' !== $part ) {
					$sentences[] = $part;
				}
			}
		}

		$chunks       = [];
		$buffer       = [];
		$buffer_count = 0;

		foreach ( $sentences as $sentence ) {
			$tokens = $this->counter->count( $sentence );

			if ( $tokens >= $this->chunk_size ) {
				if ( $buffer_count > 0 ) {
					$chunks[]     = implode( ' ', $buffer );
					$buffer       = [];
					$buffer_count = 0;
				}
				foreach ( $this->force_split( $sentence ) as $hard_chunk ) {
					$chunks[] = $hard_chunk;
				}
				continue;
			}

			if ( $buffer_count + $tokens > $this->chunk_size && $buffer_count > 0 ) {
				$chunks[]     = implode( ' ', $buffer );
				$buffer       = $this->overlap_tail( $buffer );
				$buffer_count = $this->counter->count( implode( ' ', $buffer ) );
				// A long last sentence is carried whole; drop the overlap's oldest sentences until
				// this sentence fits, so the next chunk stays within the size.
				while ( [] !== $buffer && $buffer_count + $tokens > $this->chunk_size ) {
					array_shift( $buffer );
					$buffer_count = $this->counter->count( implode( ' ', $buffer ) );
				}
			}

			$buffer[]      = $sentence;
			$buffer_count += $tokens;
		}

		if ( $buffer_count > 0 ) {
			$chunks[] = implode( ' ', $buffer );
		}

		return array_values( array_filter( $chunks, static fn ( string $c ): bool => '' !== trim( $c ) ) );
	}

	/**
	 * @param list<string> $buffer
	 *
	 * @return list<string>
	 */
	private function overlap_tail( array $buffer ): array {
		if ( 0 === $this->overlap ) {
			return [];
		}
		$tail  = [];
		$count = 0;
		for ( $i = count( $buffer ) - 1; $i >= 0; $i-- ) {
			$tokens = $this->counter->count( $buffer[ $i ] );
			if ( $count + $tokens > $this->overlap && 0 !== $count ) {
				break;
			}
			array_unshift( $tail, $buffer[ $i ] );
			$count += $tokens;
		}
		return $tail;
	}

	/**
	 * Hard-split a sentence that is longer than chunk_size.
	 *
	 * @return list<string>
	 */
	private function force_split( string $sentence ): array {
		// Each part with what joins it to the one before: a space between words, nothing between
		// the pieces of one word longer than a chunk.
		$parts = [];
		foreach ( preg_split( '/\s+/u', $sentence ) ?: [] as $word ) {
			$pieces = $this->counter->count( $word ) > $this->chunk_size ? $this->split_word( $word ) : [ $word ];
			foreach ( $pieces as $index => $piece ) {
				$parts[] = [ 0 === $index ? ' ' : '', $piece ];
			}
		}

		$chunks = [];
		$buffer = '';
		$count  = 0;

		foreach ( $parts as [ $glue, $part ] ) {
			$tokens = $this->counter->count( $part );
			if ( $count + $tokens > $this->chunk_size && 0 !== $count ) {
				$chunks[] = $buffer;
				$buffer   = '';
				$count    = 0;
			}
			$buffer = 0 !== $count ? $buffer . $glue . $part : $part;
			$count += $tokens;
		}

		if ( 0 !== $count ) {
			$chunks[] = $buffer;
		}

		return $chunks;
	}

	/**
	 * A word longer than a chunk, such as Chinese or Japanese text, which has no spaces, or a long
	 * URL: split at 。！？ (a closing quote or bracket stays with its sentence), then any piece
	 * still too long by length.
	 *
	 * @return list<string>
	 */
	private function split_word( string $word ): array {
		$pieces = [];
		foreach ( preg_split( '/(?<=[。！？]|[。！？][」』）”’])(?![」』）”’])/u', $word, -1, PREG_SPLIT_NO_EMPTY ) ?: [ $word ] as $piece ) {
			while ( $this->counter->count( $piece ) > $this->chunk_size ) {
				// Characters for about a chunk, fewer until they fit.
				$size = max( 1, intdiv( mb_strlen( $piece ) * $this->chunk_size, $this->counter->count( $piece ) ) );
				while ( $size > 1 && $this->counter->count( mb_substr( $piece, 0, $size ) ) > $this->chunk_size ) {
					--$size;
				}
				$pieces[] = mb_substr( $piece, 0, $size );
				$piece    = mb_substr( $piece, $size );
			}
			if ( '' !== $piece ) {
				$pieces[] = $piece;
			}
		}
		return $pieces;
	}

	private function normalise( string $text ): string {
		$stripped = wp_strip_all_tags( $text, true );
		$stripped = html_entity_decode( $stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$stripped = preg_replace( '/\r\n?/', "\n", $stripped ) ?? $stripped;
		$stripped = preg_replace( "/[ \t]+/u", ' ', $stripped ) ?? $stripped;
		return trim( $stripped );
	}
}
