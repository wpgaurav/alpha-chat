<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;
use AlphaChat\KnowledgeBase\PostHooks;
use AlphaChat\KnowledgeBase\ProductFacts;

final class ProductFactsTest extends ChatTestCase {

	public function test_every_reads_like_a_billing_period(): void {
		$this->assertSame( 'every month', ProductFacts::every( 1, 'month' ) );
		$this->assertSame( 'every 3 months', ProductFacts::every( 3, 'months' ) );
		$this->assertSame( 'every year', ProductFacts::every( 0, 'YEAR' ) );
	}

	public function test_plain_decodes_store_price_markup(): void {
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $text ): string => strip_tags( $text ) );
		$this->assertSame( '$39.00', ProductFacts::plain( '<span class="amount"><bdi><span>&#36;</span>39.00</bdi></span>' ) );
		$this->assertSame( '₹1,999', ProductFacts::plain( '&#8377;1,999' ) );
	}

	public function test_fluent_cart_subscription_terms(): void {
		$terms = new \ReflectionMethod( ProductFacts::class, 'fluent_cart_terms' );
		$this->assertSame( '$39.00 every year until cancelled', $terms->invoke( null, [ 'repeat_interval' => 'yearly', 'times' => '' ], '$39.00' ) );
		$this->assertSame( '$9.00 every 3 months for 4 payments, 14-day free trial', $terms->invoke( null, [ 'repeat_interval' => 'quarterly', 'times' => '4', 'trial_days' => '14' ], '$9.00' ) );
	}

	public function test_fluent_cart_product_id_from_either_payload_shape(): void {
		$this->assertSame( 12, PostHooks::fluent_cart_product( [ 'product' => (object) [ 'ID' => 12 ] ] ) );
		$this->assertSame( 13, PostHooks::fluent_cart_product( [ 'product' => [ 'id' => 13 ] ] ) );
		$this->assertSame( 14, PostHooks::fluent_cart_product( [ 'data' => [ 'ID' => 14 ] ] ) );
		$this->assertSame( 0, PostHooks::fluent_cart_product( 'nothing' ) );
	}

	public function test_stackless_edd_subscription_terms(): void {
		$money = static fn ( $amount ): string => '$' . number_format( (float) $amount, 2 );
		$this->assertSame(
			[ 'Subscription: billed every year until cancelled', 'Free trial: 14 days', 'Sign-up fee: $10.00' ],
			ProductFacts::subscription_terms( [ 'period' => 'year', 'interval' => 1, 'trial_length' => 14, 'trial_period' => 'day', 'signup_fee' => 10.0, 'times' => 0 ], $money ),
		);
		$this->assertSame(
			[ 'billed every 3 months for 4 payments' ],
			ProductFacts::subscription_terms( [ 'period' => 'month', 'interval' => 3, 'trial_length' => 0, 'signup_fee' => 0, 'times' => 4 ], $money, true ),
		);
		$this->assertSame( [], ProductFacts::subscription_terms( [ 'period' => '' ], $money ) );
	}

	public function test_stackless_edd_license_terms(): void {
		$terms = [ 'activation_limit' => 5, 'validity' => 'days', 'validity_days' => 365, 'version' => '2.4.1', 'requires_wp' => '6.6', 'tested_wp' => '', 'requires_php' => '8.0' ];
		$this->assertSame(
			[ 'License: 5 sites', 'License validity: 365 days', 'Current version: 2.4.1', 'Requires WordPress: 6.6', 'Requires PHP: 8.0' ],
			ProductFacts::license_terms( $terms ),
		);
		$this->assertSame( [ 'license for unlimited sites', 'lifetime license' ], ProductFacts::license_terms( [ 'activation_limit' => 0, 'validity' => 'lifetime' ], true ) );
		$this->assertSame( [ 'license for 1 site', 'license valid while the subscription is active' ], ProductFacts::license_terms( [ 'activation_limit' => 1, 'validity' => 'subscription' ], true ) );
	}
}
