<?php
declare(strict_types=1);

namespace AlphaChat\Tests\Unit;

use AlphaChat\Licensing\LicenseManager;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

final class LicenseManagerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();
		if ( ! defined( 'ALPHA_CHAT_FILE' ) ) {
			define( 'ALPHA_CHAT_FILE', '/tmp/alpha-chat/alpha-chat.php' );
		}
		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant polyfill.
			define( 'HOUR_IN_SECONDS', 3600 );
		}
		Functions\when( 'plugin_basename' )->justReturn( 'alpha-chat/alpha-chat.php' );
	}

	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	public function test_clear_update_cache_survives_reentrant_deletion_hook(): void {
		$manager   = new LicenseManager();
		$deletions = 0;

		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'delete_site_transient' )->alias(
			function () use ( $manager, &$deletions ): bool {
				++$deletions;
				$this->assertLessThan( 10, $deletions, 'delete_site_transient() recursed through clear_update_cache().' );
				// WordPress fires delete_site_transient_update_plugins before
				// deleting, which invokes clear_update_cache() again.
				$manager->clear_update_cache();
				return true;
			}
		);

		$manager->clear_update_cache();

		$this->assertSame( 1, $deletions );
	}

	public function test_package_less_update_stops_with_license_message(): void {
		if ( ! class_exists( \WP_Error::class ) ) {
			require_once dirname( __DIR__, 2 ) . '/tests/Support/WpErrorStub.php';
		}
		$manager = new LicenseManager();
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( '__' )->returnArg();

		$error = $manager->refuse_download( false, '', null, [ 'plugin' => 'alpha-chat/alpha-chat.php' ] );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'alpha_chat_license_required', $error->get_error_code() );
		$this->assertStringStartsWith( 'Activate your Alpha Chat license to update.', $error->get_error_message() );

		// Other plugins, real packages and earlier short-circuits pass through.
		$this->assertFalse( $manager->refuse_download( false, '', null, [ 'plugin' => 'other/other.php' ] ) );
		$this->assertFalse( $manager->refuse_download( false, 'https://example.com/a.zip', null, [ 'plugin' => 'alpha-chat/alpha-chat.php' ] ) );
		$this->assertTrue( $manager->refuse_download( true, '', null, [ 'plugin' => 'alpha-chat/alpha-chat.php' ] ) );
	}

	public function test_package_less_update_never_auto_updates(): void {
		$manager = new LicenseManager();
		$this->assertFalse( $manager->auto_update( true, (object) [ 'plugin' => 'alpha-chat/alpha-chat.php', 'package' => '' ] ) );
		$this->assertTrue( $manager->auto_update( true, (object) [ 'plugin' => 'alpha-chat/alpha-chat.php', 'package' => 'https://example.com/a.zip' ] ) );
		$this->assertNull( $manager->auto_update( null, (object) [ 'plugin' => 'other/other.php', 'package' => '' ] ) );
	}
}
