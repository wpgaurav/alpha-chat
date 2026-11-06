<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use AlphaChat\KnowledgeBase\PostFields;

/** Excerpts, terms and custom fields: what post types without an editor, such as tools, say. */
final class PostFieldsTest extends ChatTestCase {

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/stubs/wp-post.php';
		WordPressDoubles::register();
		// A field group laid out like a tool's "Tool Hooks": pricing, then tabs that each open with a switch.
		$fields = [
			[ 'type' => 'tab', 'label' => 'Pricing', 'key' => 'tab_1', 'name' => '' ],
			[ 'type' => 'image', 'label' => 'Product Logo', 'key' => 'f_logo', 'name' => 'product_logo' ],
			[ 'type' => 'text', 'label' => 'Normal Price', 'key' => 'f_price', 'name' => 'normal_price' ],
			[ 'type' => 'number', 'label' => 'Maximum Discount', 'key' => 'f_max', 'name' => 'maximum_discount' ],
			[ 'type' => 'number', 'label' => 'Minimum Discount', 'key' => 'f_min', 'name' => 'minimum_discount' ],
			[ 'type' => 'select', 'label' => 'Billing', 'key' => 'f_bill', 'name' => 'billing', 'choices' => [ 'year' => 'Yearly', 'once' => 'One-time' ] ],
			[ 'type' => 'link', 'label' => 'Pricing page', 'key' => 'f_link', 'name' => 'pricing_link' ],
			[ 'type' => 'tab', 'label' => 'Halloween', 'key' => 'tab_2', 'name' => '' ],
			[ 'type' => 'true_false', 'label' => 'Halloween deal active', 'key' => 'f_h_on', 'name' => 'halloween_active' ],
			[ 'type' => 'text', 'label' => 'Halloween Deal', 'key' => 'f_h', 'name' => 'halloween_deal' ],
			[ 'type' => 'tab', 'label' => 'Black Friday', 'key' => 'tab_3', 'name' => '' ],
			[ 'type' => 'true_false', 'label' => 'Black Friday deal active', 'key' => 'f_bf_on', 'name' => 'bf_active' ],
			[ 'type' => 'textarea', 'label' => 'Black Friday Deal', 'key' => 'f_bf', 'name' => 'black_friday_deal' ],
			[ 'type' => 'tab', 'label' => 'More', 'key' => 'tab_4', 'name' => '' ],
			[ 'type' => 'text', 'label' => 'Offer hash', 'key' => 'f_hash', 'name' => 'offer_hash' ],
			[ 'type' => 'textarea', 'label' => 'Internal notes', 'key' => 'f_notes', 'name' => 'internal_notes' ],
			[ 'type' => 'password', 'label' => 'Password', 'key' => 'f_pass', 'name' => 'password' ],
			[
				'type'       => 'repeater',
				'label'      => 'Plans',
				'key'        => 'f_plans',
				'name'       => 'plans',
				'sub_fields' => [
					[ 'type' => 'text', 'label' => 'Name', 'key' => 'f_plan_name', 'name' => 'name' ],
					[ 'type' => 'text', 'label' => 'Sites', 'key' => 'f_plan_sites', 'name' => 'sites' ],
				],
			],
		];
		$values = [
			'f_logo'  => '1183734',
			'f_price' => '$69/yr',
			'f_max'   => '75',
			'f_min'   => '0',
			'f_bill'  => [ 'year', 'once' ],
			'f_link'  => [ 'url' => 'https://example.com/pricing', 'title' => 'Pricing' ],
			'f_h_on'  => '1',
			'f_h'     => 'Early adopter price',
			'f_bf_on' => '',
			'f_bf'    => 'Last year\'s deal',
			'f_hash'  => str_repeat( 'ab12', 16 ),
			'f_notes' => 'Ask the supplier',
			'f_pass'  => 'hunter2',
			'f_plans' => [ [ 'f_plan_name' => 'Starter', 'f_plan_sites' => '1' ], [ 'f_plan_name' => 'Agency', 'f_plan_sites' => 'Unlimited' ] ],
		];
		Functions\when( 'acf_get_field_groups' )->justReturn( [ [ 'key' => 'group_tool' ] ] );
		Functions\when( 'acf_get_fields' )->justReturn( $fields );
		Functions\when( 'get_field' )->alias( static fn ( string $key ): mixed => $values[ $key ] ?? null );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
	}

	public function test_reads_fields_in_order_and_skips_switched_off_tabs(): void {
		$post = new \WP_Post( (object) [ 'ID' => 3, 'post_type' => 'tool' ] );

		$this->assertSame(
			[
				'Normal Price: $69/yr',
				'Maximum Discount: 75',
				'Billing: Yearly, One-time',
				'Pricing page: Pricing (https://example.com/pricing)',
				'Halloween deal active: Yes',
				'Halloween Deal: Early adopter price',
				'Internal notes: Ask the supplier',
				'Plans 1: Name: Starter; Sites: 1',
				'Plans 2: Name: Agency; Sites: Unlimited',
			],
			array_map( static fn ( array $field ): string => $field['label'] . ': ' . $field['value'], PostFields::fields( $post ) )
		);
	}

	public function test_leaves_out_hidden_fields_by_name(): void {
		$post  = new \WP_Post( (object) [ 'ID' => 3, 'post_type' => 'tool' ] );
		$names = array_column( PostFields::fields( $post, PostFields::names( "Internal_Notes, plans\n" ) ), 'name' );

		$this->assertNotContains( 'internal_notes', $names );
		$this->assertNotContains( 'plans', $names );
		$this->assertContains( 'normal_price', $names );
	}

	public function test_filters_can_add_and_remove_fields(): void {
		Filters\expectApplied( 'alpha_chat_post_fields' )->andReturnUsing(
			static fn ( array $fields ): array => [
				...array_filter( $fields, static fn ( array $field ): bool => 'normal_price' !== $field['name'] ),
				[ 'name' => 'stock', 'label' => 'In stock', 'value' => '<b>Yes</b>' ],
				[ 'name' => 'blank', 'label' => 'Blank', 'value' => '' ],
			]
		);
		$fields = PostFields::fields( new \WP_Post( (object) [ 'ID' => 3, 'post_type' => 'tool' ] ) );

		$this->assertNotContains( 'normal_price', array_column( $fields, 'name' ) );
		$this->assertSame( [ 'name' => 'stock', 'label' => 'In stock', 'value' => 'Yes' ], end( $fields ) );
		$this->assertNotContains( 'blank', array_column( $fields, 'name' ) );
	}

	public function test_excerpt_is_not_repeated_when_the_content_has_it(): void {
		Functions\when( 'acf_get_field_groups' )->justReturn( [] );
		$post = new \WP_Post( (object) [ 'ID' => 4, 'post_type' => 'post', 'post_excerpt' => 'Renew from your account.' ] );

		$this->assertSame( 'Summary: Renew from your account.', PostFields::text( $post, 'Install it.' ) );
		$this->assertSame( '', PostFields::text( $post, "Install it.\nRenew   from your account. Then update." ) );
	}

	public function test_names_read_one_per_line_or_comma_separated(): void {
		$this->assertSame( [ 'bf_source_url', 'internal-notes', 'offer_hash', 'bad' ], PostFields::names( "BF_Source_URL, internal-notes\n\noffer_hash, \$bad!" ) );
	}
}
