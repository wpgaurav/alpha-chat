<?php

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Stackless answers its own filters. Read-only lookups in FluentCart's tables; FluentCart offers no stable read API for these.

namespace AlphaChat\KnowledgeBase;

use WP_Post;

/**
 * Store data that lives outside the post content, so Chat can answer about prices, plans,
 * variations, stock, license limits and requirements. WooCommerce products, Easy Digital
 * Downloads (both with Stackless subscription and licensing terms) and FluentCart products are
 * read from their own data; any plugin can add lines with the alpha_chat_product_facts filter.
 * The facts are learned with the post and re-learned when the store data changes.
 */
final class ProductFacts {

	private const MAX_LINES      = 80;
	private const MAX_VARIATIONS = 30;

	/** @return array<string, string> Post types with built-in facts: name => store. */
	public static function types(): array {
		$types = [];
		if ( function_exists( 'wc_get_product' ) ) {
			$types['product'] = 'WooCommerce';
		}
		if ( class_exists( \FluentCart\App\Models\Product::class ) ) {
			$types['fluent-products'] = 'FluentCart';
		}
		if ( function_exists( 'edd_get_download' ) ) {
			$types['download'] = 'Easy Digital Downloads';
		}
		return $types;
	}

	/** The facts block added to what Chat learns from a post, or '' when it has none. */
	public static function text( WP_Post $post ): string {
		$lines = self::lines( $post );
		return [] === $lines ? '' : "Product facts (from the store):\n- " . implode( "\n- ", $lines );
	}

	/** @return list<string> "Label: value" lines. */
	public static function lines( WP_Post $post ): array {
		$lines = [];
		try {
			$lines = match ( true ) {
				'product' === $post->post_type && function_exists( 'wc_get_product' ) => self::woo_commerce( $post ),
				'fluent-products' === $post->post_type && class_exists( \FluentCart\App\Models\Product::class ) => self::fluent_cart( $post ),
				'download' === $post->post_type && function_exists( 'edd_get_download' ) => self::edd( $post ),
				default => [],
			};
		} catch ( \Throwable ) {
			$lines = [];
		}
		if ( [] !== $lines ) {
			// The store's own categories and tags, by their labels ("Product categories: Plugins").
			foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
				$names = $taxonomy->public && 'product_type' !== $taxonomy->name && 'product_visibility' !== $taxonomy->name ? wp_get_post_terms( $post->ID, $taxonomy->name, [ 'fields' => 'names' ] ) : [];
				if ( is_array( $names ) && [] !== $names ) {
					$lines[] = $taxonomy->labels->name . ': ' . implode( ', ', array_slice( array_map( 'strval', $names ), 0, 12 ) );
				}
			}
		}

		/**
		 * Filter the store facts Chat learns with a post. Return "Label: value" lines; add lines
		 * for your own product data or post types.
		 *
		 * @param list<string> $lines Facts for this post.
		 * @param WP_Post      $post  The post being learned.
		 */
		/** @var mixed $filtered Lines from other plugins, checked one by one. */
		$filtered = apply_filters( 'alpha_chat_product_facts', $lines, $post );

		$clean = [];
		foreach ( is_array( $filtered ) ? $filtered : [] as $line ) {
			$line = trim( (string) preg_replace( '/\s+/u', ' ', self::plain( is_scalar( $line ) ? (string) $line : '' ) ) );
			if ( '' !== $line && ! in_array( $line, $clean, true ) ) {
				$clean[] = mb_substr( $line, 0, 400 );
			}
		}
		return array_slice( $clean, 0, self::MAX_LINES );
	}

	/** Text from formatted store output: tags removed, entities such as &#36; decoded. */
	public static function plain( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/** "every month", "every 3 months", "every year". */
	public static function every( int $interval, string $period ): string {
		$period = rtrim( strtolower( $period ), 's' );
		return $interval > 1 ? sprintf( 'every %d %ss', $interval, $period ) : 'every ' . $period;
	}

	/** @return list<string> */
	private static function woo_commerce( WP_Post $post ): array {
		$product = wc_get_product( $post->ID );
		if ( ! $product instanceof \WC_Product ) {
			return [];
		}
		$money = static fn ( $amount ): string => self::plain( (string) wc_price( (float) $amount ) );
		$lines = [ 'Product type: ' . $product->get_type() . ( $product->is_virtual() ? ', virtual' : '' ) . ( $product->is_downloadable() ? ', downloadable' : '' ) ];
		if ( $product instanceof \WC_Product_Variable ) {
			$min     = $product->get_variation_price( 'min' );
			$max     = $product->get_variation_price( 'max' );
			$lines[] = 'Price: ' . ( $min === $max ? $money( $min ) : $money( $min ) . ' to ' . $money( $max ) );
		} elseif ( '' !== $product->get_price() ) {
			$lines[] = 'Price: ' . $money( $product->get_price() ) . ( $product->is_on_sale() && '' !== $product->get_regular_price() ? ' (on sale, regular price ' . $money( $product->get_regular_price() ) . ')' : '' );
			$ends    = $product->get_date_on_sale_to();
			if ( $product->is_on_sale() && $ends ) {
				$lines[] = 'Sale ends: ' . $ends->date_i18n( 'F j, Y' );
			}
		}
		if ( '' !== $product->get_sku() ) {
			$lines[] = 'SKU: ' . $product->get_sku();
		}
		$lines[] = 'Availability: ' . self::woo_stock( $product );
		if ( '' !== $product->get_short_description() ) {
			$lines[] = 'Summary: ' . mb_substr( self::plain( $product->get_short_description() ), 0, 300 );
		}
		foreach ( $product->get_attributes() as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute && $attribute->get_visible() ) {
				$values  = $attribute->is_taxonomy() ? wc_get_product_terms( $post->ID, $attribute->get_name(), [ 'fields' => 'names' ] ) : $attribute->get_options();
				$lines[] = wc_attribute_label( $attribute->get_name(), $product ) . ': ' . implode( ', ', array_map( 'strval', (array) $values ) );
			}
		}
		if ( $product->has_weight() ) {
			$lines[] = 'Weight: ' . self::plain( wc_format_weight( (float) $product->get_weight() ) );
		}
		if ( $product->has_dimensions() ) {
			$lines[] = 'Dimensions: ' . self::plain( wc_format_dimensions( $product->get_dimensions( false ) ) );
		}
		if ( $product instanceof \WC_Product_External && '' !== $product->get_product_url() ) {
			$lines[] = 'Sold at: ' . $product->get_product_url();
		}
		array_push( $lines, ...self::stackless( $product ) );
		if ( $product->is_type( 'variable' ) ) {
			foreach ( array_slice( $product->get_children(), 0, self::MAX_VARIATIONS ) as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( ! $variation instanceof \WC_Product_Variation || 'publish' !== $variation->get_status() ) {
					continue;
				}
				$parts   = [ '' !== $variation->get_price() ? $money( $variation->get_price() ) : '' ];
				$parts[] = $variation->is_on_sale() && '' !== $variation->get_regular_price() ? 'on sale, regular price ' . $money( $variation->get_regular_price() ) : '';
				$parts[] = '' !== $variation->get_sku() && $variation->get_sku() !== $product->get_sku() ? 'SKU ' . $variation->get_sku() : '';
				$parts[] = 'instock' !== $variation->get_stock_status() ? strtolower( self::woo_stock( $variation ) ) : '';
				$terms   = self::stackless( $variation, true );
				$lines[] = 'Option "' . self::plain( wc_get_formatted_variation( $variation, true, false, false ) ) . '": ' . implode( ', ', array_filter( [ ...$parts, ...$terms ] ) );
			}
		}
		return $lines;
	}

	private static function woo_stock( \WC_Product $product ): string {
		return match ( $product->get_stock_status() ) {
			'outofstock' => 'Out of stock',
			'onbackorder' => 'Available on backorder',
			default => 'In stock',
		};
	}

	/**
	 * Stackless subscription and software licensing terms kept on a WooCommerce product or
	 * variation. Read only while the Stackless module is active, so stale meta never shows.
	 *
	 * @return list<string>
	 */
	private static function stackless( \WC_Product $product, bool $short = false ): array {
		if ( ! function_exists( 'stackless_module_active' ) ) {
			return [];
		}
		$lines = [];
		$meta  = static fn ( string $key ): string => (string) $product->get_meta( $key, true );
		if ( stackless_module_active( 'subscriptions' ) && in_array( $meta( '_stackless_subscription' ), [ 'yes', '1' ], true ) && $meta( '_stackless_sub_period' ) !== '' ) {
			$billing  = 'billed ' . self::every( max( 1, (int) $meta( '_stackless_sub_interval' ) ), $meta( '_stackless_sub_period' ) );
			$length   = (int) $meta( '_stackless_sub_length' );
			$billing .= $length > 0 ? sprintf( ' for %d payments', $length ) : ' until cancelled';
			$lines[]  = ( $short ? '' : 'Subscription: ' ) . $billing;
			if ( (int) $meta( '_stackless_sub_trial_length' ) > 0 ) {
				$lines[] = ( $short ? '' : 'Free trial: ' ) . sprintf( '%d %s%s', (int) $meta( '_stackless_sub_trial_length' ), $meta( '_stackless_sub_trial_period' ) ?: 'day', (int) $meta( '_stackless_sub_trial_length' ) > 1 ? 's' : '' ) . ( $short ? ' free trial' : '' );
			}
			if ( (float) $meta( '_stackless_sub_signup_fee' ) > 0 ) {
				$lines[] = ( $short ? 'sign-up fee ' : 'Sign-up fee: ' ) . self::plain( (string) wc_price( (float) $meta( '_stackless_sub_signup_fee' ) ) );
			}
		}
		// Newer Stackless for WooCommerce versions answer license terms through a filter; older ones keep them in product meta.
		$terms = stackless_module_active( 'software_licensing' ) ? apply_filters( 'stackless_license_product_terms', null, $product ) : null;
		if ( is_array( $terms ) ) {
			return [ ...$lines, ...( $short ? self::license_terms( $terms, true ) : self::license_terms( $terms ) ) ];
		}
		if ( stackless_module_active( 'software_licensing' ) ) {
			$parent = $product instanceof \WC_Product_Variation ? wc_get_product( $product->get_parent_id() ) : null;
			$field  = static function ( string $key ) use ( $product, $parent ): string {
				$own = (string) $product->get_meta( '_stackless_sl_' . $key, true );
				return '' !== $own || ! $parent instanceof \WC_Product ? $own : (string) $parent->get_meta( '_stackless_sl_' . $key, true );
			};
			if ( in_array( $field( 'enabled' ), [ 'yes', '1' ], true ) ) {
				$limit    = (int) ( $field( 'activation_limit' ) !== '' ? $field( 'activation_limit' ) : 1 );
				$lines[]  = ( $short ? '' : 'License: ' ) . ( $limit > 0 ? sprintf( '%d site%s', $limit, $limit > 1 ? 's' : '' ) : 'unlimited sites' );
				$validity = $field( 'validity' ) ?: 'lifetime';
				$lines[]  = ( $short ? '' : 'License validity: ' ) . match ( $validity ) {
					'days' => sprintf( '%d days', max( 1, (int) ( $field( 'validity_days' ) ?: 365 ) ) ),
					'subscription' => 'while the subscription is active',
					default => 'lifetime',
				};
				if ( ! $short ) {
					foreach ( [ 'version' => 'Current version', 'requires_wp' => 'Requires WordPress', 'tested_wp' => 'Tested up to WordPress', 'requires_php' => 'Requires PHP' ] as $key => $label ) {
						if ( $field( $key ) !== '' ) {
							$lines[] = $label . ': ' . $field( $key );
						}
					}
				}
			}
		}
		return $lines;
	}

	/** @return list<string> */
	private static function fluent_cart( WP_Post $post ): array {
		global $wpdb;
		$details    = $wpdb->get_row( $wpdb->prepare( 'SELECT fulfillment_type, stock_availability FROM %i WHERE post_id = %d', $wpdb->prefix . 'fct_product_details', $post->ID ), ARRAY_A );
		$variations = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, variation_title, sku, payment_type, item_price, compare_price, manage_stock, stock_status, other_info FROM %i WHERE post_id = %d AND item_status = %s ORDER BY serial_index, id LIMIT %d',
				$wpdb->prefix . 'fct_product_variations',
				$post->ID,
				'active',
				self::MAX_VARIATIONS
			),
			ARRAY_A
		);
		$license    = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE object_id = %d AND meta_key = %s', $wpdb->prefix . 'fct_product_meta', $post->ID, 'license_settings' ) ), true );
		$license    = is_array( $license ) && ( $license['enabled'] ?? '' ) === 'yes' ? $license : [];

		$lines = [];
		if ( is_array( $details ) ) {
			$lines[] = 'Delivery: ' . ( 'physical' === (string) $details['fulfillment_type'] ? 'physical, shipped' : 'digital download' );
			$lines[] = 'Availability: ' . ( 'out-of-stock' === (string) $details['stock_availability'] ? 'Out of stock' : 'In stock' );
		}
		foreach ( is_array( $variations ) ? $variations : [] as $variation ) {
			$info  = json_decode( (string) $variation['other_info'], true );
			$info  = is_array( $info ) ? $info : [];
			$price = self::cents( (int) $variation['item_price'] );
			$terms = 'subscription' === $variation['payment_type'] ? self::fluent_cart_terms( $info, $price ) : $price . ' one-time';
			$parts = [ $terms ];
			if ( (int) $variation['compare_price'] > (int) $variation['item_price'] ) {
				$parts[] = 'regular price ' . self::cents( (int) $variation['compare_price'] );
			}
			if ( (string) ( $info['description'] ?? '' ) !== '' ) {
				$parts[] = self::plain( (string) $info['description'] );
			}
			$limits = is_array( $license['variations'][ (string) $variation['id'] ] ?? null ) ? $license['variations'][ (string) $variation['id'] ] : [];
			if ( [] !== $license ) {
				$sites    = (int) ( $limits['activation_limit'] ?? 0 );
				$parts[]  = $sites > 0 ? sprintf( 'license for %d site%s', $sites, $sites > 1 ? 's' : '' ) : 'license for unlimited sites';
				$validity = is_array( $limits['validity'] ?? null ) ? $limits['validity'] : [];
				$unit     = (string) ( $validity['unit'] ?? 'lifetime' );
				$parts[]  = 'lifetime' === $unit || '' === $unit ? 'lifetime license' : sprintf( 'valid for %d %s%s', max( 1, (int) ( $validity['value'] ?? 1 ) ), rtrim( $unit, 's' ), (int) ( $validity['value'] ?? 1 ) > 1 ? 's' : '' );
			}
			if ( '1' === (string) $variation['manage_stock'] && 'out-of-stock' === (string) $variation['stock_status'] ) {
				$parts[] = 'out of stock';
			}
			if ( '' !== (string) $variation['sku'] ) {
				$parts[] = 'SKU ' . $variation['sku'];
			}
			$lines[] = 'Option "' . (string) $variation['variation_title'] . '": ' . implode( ', ', array_filter( $parts ) );
		}
		if ( [] !== $license ) {
			$wp = is_array( $license['wp'] ?? null ) ? $license['wp'] : [];
			foreach ( [ 'version' => [ 'Current version', $license ], 'required_wp' => [ 'Requires WordPress', $wp ], 'required_php' => [ 'Requires PHP', $wp ] ] as $key => [$label, $source] ) {
				if ( (string) ( $source[ $key ] ?? '' ) !== '' ) {
					$lines[] = $label . ': ' . $source[ $key ];
				}
			}
		}
		return $lines;
	}

	/**
	 * FluentCart subscription terms from a variation's settings.
	 *
	 * @param array<string, mixed> $info
	 */
	private static function fluent_cart_terms( array $info, string $price ): string {
		$period = match ( (string) ( $info['repeat_interval'] ?? 'yearly' ) ) {
			'daily' => 'every day',
			'weekly' => 'every week',
			'monthly' => 'every month',
			'quarterly' => 'every 3 months',
			'half_yearly' => 'every 6 months',
			default => 'every year',
		};
		$times = (int) ( $info['times'] ?? 0 );
		$terms = $price . ' ' . $period . ( $times > 0 ? sprintf( ' for %d payments', $times ) : ' until cancelled' );
		if ( (int) ( $info['trial_days'] ?? 0 ) > 0 ) {
			$terms .= sprintf( ', %d-day free trial', (int) $info['trial_days'] );
		}
		if ( ( $info['manage_setup_fee'] ?? 'no' ) === 'yes' && (int) ( $info['signup_fee'] ?? 0 ) > 0 ) {
			$terms .= ', ' . (string) ( ( $info['signup_fee_name'] ?? '' ) !== '' ? $info['signup_fee_name'] : 'sign-up fee' ) . ' ' . self::cents( (int) $info['signup_fee'] );
		}
		return $terms;
	}

	/** A FluentCart amount in cents, in the store's currency and format. */
	private static function cents( int $cents ): string {
		if ( class_exists( \FluentCart\App\Helpers\Helper::class ) ) {
			return self::plain( (string) \FluentCart\App\Helpers\Helper::toDecimal( $cents ) );
		}
		return number_format( $cents / 100, 2 );
	}

	/** @return list<string> */
	private static function edd( WP_Post $post ): array {
		$money = static fn ( $amount ): string => self::plain( (string) edd_currency_filter( edd_format_amount( (float) $amount ) ) );
		$lines = [];
		if ( function_exists( 'edd_has_variable_prices' ) && edd_has_variable_prices( $post->ID ) ) {
			foreach ( array_slice( (array) edd_get_variable_prices( $post->ID ), 0, self::MAX_VARIATIONS, true ) as $price_id => $price ) {
				$parts = [ $money( $price['amount'] ?? 0 ) ];
				if ( ( $price['recurring'] ?? 'no' ) === 'yes' && (string) ( $price['period'] ?? '' ) !== '' ) {
					$parts[0] .= ' ' . self::every( 1, (string) $price['period'] );
				}
				if ( isset( $price['license_limit'] ) ) {
					$parts[] = (int) $price['license_limit'] > 0 ? sprintf( 'license for %d site%s', (int) $price['license_limit'], (int) $price['license_limit'] > 1 ? 's' : '' ) : 'license for unlimited sites';
				}
				array_push( $parts, ...self::stackless_edd( $post->ID, (int) $price_id, $money, true ) );
				$lines[] = 'Option "' . (string) ( $price['name'] ?? '' ) . '": ' . implode( ', ', $parts );
			}
			// Software details (version, requirements) belong to the download, not to each option.
			$software = function_exists( 'stackless_edd_module_active' ) && stackless_edd_module_active( 'software_licensing' )
				? apply_filters( 'stackless_edd_license_product_terms', null, $post->ID, null ) : null;
			if ( is_array( $software ) ) {
				array_push( $lines, ...self::software_terms( $software ) );
			}
		} else {
			if ( function_exists( 'edd_get_download_price' ) ) {
				$lines[] = 'Price: ' . $money( edd_get_download_price( $post->ID ) );
			}
			array_push( $lines, ...self::stackless_edd( $post->ID, null, $money ) );
		}
		if ( get_post_meta( $post->ID, '_edd_sl_enabled', true ) ) {
			$version = (string) get_post_meta( $post->ID, '_edd_sl_version', true );
			$lines[] = get_post_meta( $post->ID, 'edd_sl_download_lifetime', true ) ? 'License validity: lifetime' : 'License validity: ' . trim( (int) get_post_meta( $post->ID, '_edd_sl_exp_length', true ) . ' ' . (string) get_post_meta( $post->ID, '_edd_sl_exp_unit', true ) );
			if ( '' !== $version ) {
				$lines[] = 'Current version: ' . $version;
			}
		}
		return $lines;
	}

	/**
	 * Stackless for EDD subscription and license terms of a download or one of its price options,
	 * from the filters Stackless answers. Read only while each module is active.
	 *
	 * @param callable(float|int|string): string $money
	 * @return list<string>
	 */
	private static function stackless_edd( int $download_id, ?int $price_id, callable $money, bool $short = false ): array {
		if ( ! function_exists( 'stackless_edd_module_active' ) ) {
			return [];
		}
		$lines        = [];
		$subscription = stackless_edd_module_active( 'subscriptions' ) ? apply_filters( 'stackless_edd_subscription_product_terms', null, $download_id, $price_id ) : null;
		if ( is_array( $subscription ) ) {
			$lines = [ ...$lines, ...self::subscription_terms( $subscription, $money, $short ) ];
		}
		$license = stackless_edd_module_active( 'software_licensing' ) ? apply_filters( 'stackless_edd_license_product_terms', null, $download_id, $price_id ) : null;
		if ( is_array( $license ) ) {
			$lines = [ ...$lines, ...self::license_terms( $license, $short ) ];
		}
		return $lines;
	}

	/**
	 * Lines for the stackless_edd_subscription_product_terms answer (period, interval, trial_length,
	 * trial_period, signup_fee, times).
	 *
	 * @param array<mixed> $terms
	 * @param callable(float|int|string): string $money
	 * @return list<string>
	 */
	public static function subscription_terms( array $terms, callable $money, bool $short = false ): array {
		$period = is_string( $terms['period'] ?? null ) ? $terms['period'] : '';
		if ( '' === $period ) {
			return [];
		}
		$times   = is_numeric( $terms['times'] ?? null ) ? (int) $terms['times'] : 0;
		$billing = 'billed ' . self::every( is_numeric( $terms['interval'] ?? null ) ? max( 1, (int) $terms['interval'] ) : 1, $period )
			. ( $times > 0 ? sprintf( ' for %d payments', $times ) : ' until cancelled' );
		$lines   = [ ( $short ? '' : 'Subscription: ' ) . $billing ];
		$trial   = is_numeric( $terms['trial_length'] ?? null ) ? (int) $terms['trial_length'] : 0;
		if ( $trial > 0 ) {
			$unit    = is_string( $terms['trial_period'] ?? null ) && '' !== $terms['trial_period'] ? rtrim( $terms['trial_period'], 's' ) : 'day';
			$lines[] = ( $short ? '' : 'Free trial: ' ) . sprintf( '%d %s%s', $trial, $unit, $trial > 1 ? 's' : '' ) . ( $short ? ' free trial' : '' );
		}
		$fee = is_numeric( $terms['signup_fee'] ?? null ) ? (float) $terms['signup_fee'] : 0.0;
		if ( $fee > 0 ) {
			$lines[] = ( $short ? 'sign-up fee ' : 'Sign-up fee: ' ) . $money( $fee );
		}
		return $lines;
	}

	/**
	 * Lines for the stackless_edd_license_product_terms answer.
	 *
	 * @param array<mixed> $terms
	 * @return list<string>
	 */
	public static function license_terms( array $terms, bool $short = false ): array {
		$limit   = is_numeric( $terms['activation_limit'] ?? null ) ? (int) $terms['activation_limit'] : 1;
		$lines   = [ ( $short ? 'license for ' : 'License: ' ) . ( $limit > 0 ? sprintf( '%d site%s', $limit, $limit > 1 ? 's' : '' ) : 'unlimited sites' ) ];
		$days    = is_numeric( $terms['validity_days'] ?? null ) ? max( 1, (int) $terms['validity_days'] ) : 365;
		$lines[] = ( $short ? '' : 'License validity: ' ) . match ( $terms['validity'] ?? 'lifetime' ) {
			'days' => $short ? sprintf( 'license valid %d days', $days ) : sprintf( '%d days', $days ),
			'subscription' => $short ? 'license valid while the subscription is active' : 'while the subscription is active',
			default => $short ? 'lifetime license' : 'lifetime',
		};
		return $short ? $lines : [ ...$lines, ...self::software_terms( $terms ) ];
	}

	/**
	 * Version and requirement lines from a stackless_edd_license_product_terms answer.
	 *
	 * @param array<mixed> $terms
	 * @return list<string>
	 */
	public static function software_terms( array $terms ): array {
		$lines = [];
		foreach ( [ 'version' => 'Current version', 'requires_wp' => 'Requires WordPress', 'tested_wp' => 'Tested up to WordPress', 'requires_php' => 'Requires PHP' ] as $key => $label ) {
			if ( is_scalar( $terms[ $key ] ?? null ) && '' !== (string) $terms[ $key ] ) {
				$lines[] = $label . ': ' . (string) $terms[ $key ];
			}
		}
		return $lines;
	}
}
