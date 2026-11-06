<?php
/**
 * Stubs for the store plugins Alpha Chat reads product facts from, for PHPStan only.
 *
 * @package AlphaChat
 */

// phpcs:ignoreFile

class WC_DateTime extends DateTimeImmutable {
	public function date_i18n( string $format = 'Y-m-d' ): string { return ''; }
}

class WC_Product {
	public function get_id(): int { return 0; }
	public function get_parent_id(): int { return 0; }
	public function get_type(): string { return ''; }
	public function get_status(): string { return ''; }
	public function is_type( string $type ): bool { return false; }
	public function is_virtual(): bool { return false; }
	public function is_downloadable(): bool { return false; }
	public function is_on_sale(): bool { return false; }
	public function get_price(): string { return ''; }
	public function get_regular_price(): string { return ''; }
	public function get_date_on_sale_to(): ?WC_DateTime { return null; }
	public function get_sku(): string { return ''; }
	public function get_stock_status(): string { return ''; }
	public function get_short_description(): string { return ''; }
	/** @return array<string, WC_Product_Attribute|string> */
	public function get_attributes(): array { return []; }
	public function has_weight(): bool { return false; }
	public function get_weight(): string { return ''; }
	public function has_dimensions(): bool { return false; }
	/** @return array<string, string> */
	public function get_dimensions( bool $context = true ): array { return []; }
	/** @return list<int> */
	public function get_children(): array { return []; }
	public function get_meta( string $key = '', bool $single = true ): mixed { return ''; }
}
class WC_Product_Variation extends WC_Product {}
class WC_Product_Variable extends WC_Product {
	public function get_variation_price( string $min_or_max = 'min' ): string { return ''; }
}
class WC_Product_External extends WC_Product {
	public function get_product_url(): string { return ''; }
}
class WC_Product_Attribute {
	public function get_name(): string { return ''; }
	public function get_visible(): bool { return false; }
	public function is_taxonomy(): bool { return false; }
	/** @return list<string> */
	public function get_options(): array { return []; }
}
function wc_get_product( int $id ): WC_Product|false|null { return null; }
/**
 * @param array<string, mixed> $args
 * @return list<string>
 */
function wc_get_product_terms( int $id, string $taxonomy, array $args = [] ): array { return []; }
function wc_attribute_label( string $name, ?WC_Product $product = null ): string { return $name; }
function wc_format_weight( float $weight ): string { return ''; }
/** @param array<string, string> $dimensions */
function wc_format_dimensions( array $dimensions ): string { return ''; }
function wc_get_formatted_variation( WC_Product $variation, bool $flat = false, bool $include_names = true, bool $skip_attributes_in_name = false ): string { return ''; }
/** @param array<string, mixed> $args */
function wc_price( float $price, array $args = [] ): string { return ''; }

function edd_currency_filter( string $price, string $currency = '' ): string { return $price; }
function edd_format_amount( float $amount ): string { return ''; }
/** @return array<int, array<string, mixed>> */
function edd_get_variable_prices( int $id ): array { return []; }

class ActionScheduler_Store {
	public const STATUS_PENDING = 'pending';
}
class ActionScheduler_Action {
	/** @return array<int|string, mixed> */
	public function get_args(): array { return []; }
}
