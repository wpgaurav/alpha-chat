<?php

declare(strict_types=1);

namespace AlphaChat\KnowledgeBase;

use WP_Post;

/**
 * What a post says outside its content: its excerpt, its terms and its custom fields. Post types
 * without an editor, such as a site's tools or testimonials, are mostly this, and Chat would learn
 * nothing from them without it.
 *
 * Custom fields come from Advanced Custom Fields (or Secure Custom Fields), in the order the field
 * groups show them, and from meta registered for the post type with register_post_meta(). Fields
 * whose names start with an underscore are never read, nor images, files and passwords. When a
 * field group tab opens with an on/off field that is off (a "Black Friday deal active" switch),
 * the rest of that tab is left out, so a switched-off offer is never quoted. Alpha Chat → Settings
 * lists other fields to leave out.
 *
 * @phpstan-type Field array{name: string, label: string, value: string}
 */
final class PostFields {

	public const MAX_VALUE  = 1000;
	private const MAX_LINES = 60;
	private const MAX_TERMS = 10;
	private const MAX_ROWS  = 20;

	/** ACF field types whose stored values read as text. */
	private const TEXT   = [ 'text', 'textarea', 'number', 'range', 'email', 'url', 'wysiwyg', 'date_picker', 'date_time_picker', 'time_picker' ];
	private const CHOICE = [ 'select', 'checkbox', 'radio', 'button_group' ];
	private const POSTS  = [ 'post_object', 'relationship', 'page_link' ];

	/**
	 * The passage text: a "Summary:" line from the excerpt, then "Details:" with the terms and
	 * fields, or '' when the post has none. $content is the post's content as plain text, so an
	 * excerpt the content already contains is not repeated.
	 *
	 * @param list<string> $hidden Field names to leave out.
	 */
	public static function text( WP_Post $post, string $content = '', array $hidden = [] ): string {
		$parts   = [];
		$excerpt = self::plain( $post->post_excerpt );
		if ( '' !== $excerpt && ! str_contains( self::fold( $content ), self::fold( mb_substr( $excerpt, 0, 120 ) ) ) ) {
			$parts[] = 'Summary: ' . $excerpt;
		}
		$lines = [];
		foreach ( self::terms( $post ) as $label => $names ) {
			$lines[] = $label . ': ' . implode( ', ', $names );
		}
		foreach ( self::fields( $post, $hidden ) as $field ) {
			$lines[] = $field['label'] . ': ' . $field['value'];
		}
		if ( [] !== $lines ) {
			$parts[] = "Details:\n- " . implode( "\n- ", array_slice( $lines, 0, self::MAX_LINES ) );
		}
		return implode( "\n\n", $parts );
	}

	/** @return array<string, list<string>> Taxonomy name => the post's terms, for taxonomies people see. */
	public static function terms( WP_Post $post ): array {
		$out = [];
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( 'post_format' === $taxonomy->name || ( ! $taxonomy->public && ! $taxonomy->show_ui ) ) {
				continue;
			}
			$terms = get_the_terms( $post, $taxonomy->name );
			if ( ! is_array( $terms ) || [] === $terms ) {
				continue;
			}
			$names = array_values( array_filter( array_map( static fn ( \WP_Term $term ): string => self::plain( $term->name ), $terms ), static fn ( string $name ): bool => '' !== $name ) );
			if ( [] !== $names ) {
				$out[ self::plain( (string) $taxonomy->labels->name ) ] = array_slice( $names, 0, self::MAX_TERMS );
			}
		}
		return $out;
	}

	/**
	 * The post's custom fields with something in them, through the alpha_chat_post_fields
	 * filter.
	 *
	 * @param list<string> $hidden Field names to leave out.
	 * @return list<Field>
	 */
	public static function fields( WP_Post $post, array $hidden = [] ): array {
		$fields = self::acf_fields( $post );
		$seen   = array_flip( array_column( $fields, 'name' ) );
		foreach ( get_registered_meta_keys( 'post', $post->post_type ) as $key => $args ) {
			$key = (string) $key;
			if ( isset( $seen[ $key ] ) || str_starts_with( $key, '_' ) ) {
				continue;
			}
			$value = get_post_meta( $post->ID, $key, true );
			$value = is_scalar( $value ) && ! is_bool( $value ) ? self::value( (string) $value ) : '';
			if ( '' !== $value ) {
				$description = is_string( $args['description'] ?? null ) ? self::plain( $args['description'] ) : '';
				$fields[]    = [ 'name' => $key, 'label' => '' !== $description && mb_strlen( $description ) <= 60 ? $description : self::humanize( $key ), 'value' => $value ];
			}
		}
		$hidden = array_flip( array_map( 'strtolower', $hidden ) );
		$fields = array_values( array_filter( $fields, static fn ( array $field ): bool => ! isset( $hidden[ strtolower( $field['name'] ) ] ) ) );

		/**
		 * Filter the custom fields Chat learns from a post.
		 *
		 * @param list<array{name: string, label: string, value: string}> $fields Name, label and plain-text value of each field.
		 * @param WP_Post                                                  $post   The post being learned.
		 */
		$out = [];
		foreach ( apply_filters( 'alpha_chat_post_fields', $fields, $post ) as $field ) {
			// Values a filter added are cleaned the same way as the fields read here.
			$value = self::value( (string) $field['value'] );
			$label = self::plain( (string) $field['label'] );
			if ( '' !== $value && '' !== $label ) {
				$out[] = [ 'name' => (string) $field['name'], 'label' => $label, 'value' => $value ];
			}
		}
		return $out;
	}

	/** @return list<string> Field names from the "leave out" setting: one per line or separated by commas. */
	public static function names( string $setting ): array {
		$names = preg_split( '/[\s,]+/', strtolower( $setting ) ) ?: [];
		return array_values( array_unique( array_filter( array_map( static fn ( string $name ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', $name ), $names ), static fn ( string $name ): bool => '' !== $name ) ) );
	}

	/** @return list<Field> */
	private static function acf_fields( WP_Post $post ): array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) || ! function_exists( 'get_field' ) ) {
			return [];
		}
		$fields = [];
		$groups = acf_get_field_groups( [ 'post_id' => $post->ID ] );
		foreach ( is_array( $groups ) ? $groups : [] as $group ) {
			$off   = false;
			$opens = false;
			$list  = is_array( $group ) ? acf_get_fields( $group ) : false;
			foreach ( is_array( $list ) ? $list : [] as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$type = (string) ( $field['type'] ?? '' );
				if ( 'tab' === $type ) {
					$off   = false;
					$opens = true;
					continue;
				}
				if ( in_array( $type, [ 'message', 'accordion' ], true ) || ! is_string( $field['key'] ?? null ) ) {
					continue;
				}
				$raw = get_field( $field['key'], $post->ID, false );
				// A tab that opens with an on/off field that is off is switched off as a whole.
				if ( $opens && 'true_false' === $type ) {
					$off = ! self::truthy( $raw );
				}
				$opens = false;
				if ( ! $off ) {
					array_push( $fields, ...self::acf( $field, $raw, '' ) );
				}
			}
		}
		return $fields;
	}

	/**
	 * One ACF field as name, label and value; groups and repeaters give a field per part.
	 *
	 * @param array<mixed> $field
	 * @return list<Field>
	 */
	private static function acf( array $field, mixed $raw, string $prefix ): array {
		$type  = is_string( $field['type'] ?? null ) ? $field['type'] : '';
		$name  = is_string( $field['name'] ?? null ) ? $field['name'] : '';
		$label = self::plain( is_string( $field['label'] ?? null ) ? $field['label'] : '' );
		$label = $prefix . ( '' !== $label ? $label : self::humanize( $name ) );
		if ( '' === $name || str_starts_with( $name, '_' ) || null === $raw || '' === $raw || [] === $raw || false === $raw ) {
			return [];
		}
		$subs = is_array( $field['sub_fields'] ?? null ) ? $field['sub_fields'] : [];
		if ( 'group' === $type && is_array( $raw ) ) {
			$out = [];
			foreach ( $subs as $sub ) {
				if ( is_array( $sub ) ) {
					array_push( $out, ...self::acf( $sub, self::part( $raw, $sub ), $label . ' › ' ) );
				}
			}
			return $out;
		}
		if ( 'repeater' === $type && is_array( $raw ) ) {
			$out = [];
			foreach ( array_slice( array_values( $raw ), 0, self::MAX_ROWS ) as $index => $row ) {
				$parts = [];
				foreach ( $subs as $sub ) {
					foreach ( is_array( $sub ) && is_array( $row ) ? self::acf( $sub, self::part( $row, $sub ), '' ) : [] as $part ) {
						$parts[] = $part['label'] . ': ' . $part['value'];
					}
				}
				if ( [] !== $parts ) {
					$out[] = [ 'name' => $name, 'label' => $label . ' ' . ( $index + 1 ), 'value' => implode( '; ', $parts ) ];
				}
			}
			return $out;
		}
		$choices = is_array( $field['choices'] ?? null ) ? $field['choices'] : [];
		$value   = match ( true ) {
			// A number left at 0 ("Maximum discount: 0") is a default, not a fact.
			in_array( $type, [ 'number', 'range' ], true ) => is_numeric( $raw ) && 0.0 !== (float) $raw ? self::value( (string) $raw ) : '',
			in_array( $type, self::TEXT, true ) => is_scalar( $raw ) ? self::value( (string) $raw ) : '',
			in_array( $type, self::CHOICE, true ) => implode(
				', ',
				array_map(
					static function ( $choice ) use ( $choices ): string {
						$choice = (string) $choice;
						$label  = $choices[ $choice ] ?? null;
						// phpcs:ignore PHPCompatibility.Operators.RemovedTernaryAssociativity.Found -- One ternary; the sniff reads the match arms above as one chain.
						return self::plain( is_scalar( $label ) ? (string) $label : $choice );
					}, array_filter( (array) $raw, 'is_scalar' )
				)
			),
			'true_false' === $type => self::truthy( $raw ) ? 'Yes' : '',
			'link' === $type => self::link( $raw ),
			in_array( $type, self::POSTS, true ) => implode( ', ', array_filter( array_map( static fn ( $id ): string => is_numeric( $id ) && get_post_status( (int) $id ) === 'publish' ? self::plain( get_the_title( (int) $id ) ) : '', (array) $raw ) ) ),
			'taxonomy' === $type => implode(
				', ',
				array_filter(
					array_map(
						static function ( $id ): string {
							if ( ! is_numeric( $id ) ) {
								return '';
							}
							$term = get_term( (int) $id );
							return $term instanceof \WP_Term ? self::plain( $term->name ) : '';
						}, (array) $raw
					)
				)
			),
			default => '',
		};
		return '' === $value ? [] : [ [ 'name' => $name, 'label' => $label, 'value' => mb_substr( $value, 0, self::MAX_VALUE ) ] ];
	}

	/**
	 * A sub-field's value in a group or repeater row, stored by field key or by name.
	 *
	 * @param array<mixed> $row
	 * @param array<mixed> $sub
	 */
	private static function part( array $row, array $sub ): mixed {
		foreach ( [ 'key', 'name' ] as $id ) {
			if ( is_string( $sub[ $id ] ?? null ) && array_key_exists( $sub[ $id ], $row ) ) {
				return $row[ $sub[ $id ] ];
			}
		}
		return null;
	}

	private static function link( mixed $raw ): string {
		if ( is_string( $raw ) ) {
			return self::value( $raw );
		}
		if ( ! is_array( $raw ) || ! is_string( $raw['url'] ?? null ) || '' === $raw['url'] ) {
			return '';
		}
		$title = is_string( $raw['title'] ?? null ) ? self::plain( $raw['title'] ) : '';
		return '' !== $title ? $title . ' (' . $raw['url'] . ')' : $raw['url'];
	}

	private static function truthy( mixed $raw ): bool {
		return in_array( $raw, [ true, 1, '1' ], true );
	}

	/** A field value as plain text, or '' for one that is not worth reading: an ID or a hash. */
	private static function value( string $value ): string {
		$value = self::plain( $value );
		if ( preg_match( '/^[a-f0-9]{32,}$/iD', $value ) === 1 ) {
			return '';
		}
		return mb_substr( $value, 0, self::MAX_VALUE );
	}

	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	private static function fold( string $text ): string {
		return strtolower( trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
	}

	/** "normal_price" as "Normal price". */
	private static function humanize( string $name ): string {
		$text = trim( (string) preg_replace( '/[_\-\s]+/', ' ', $name ) );
		return '' === $text ? '' : ucfirst( $text );
	}
}
