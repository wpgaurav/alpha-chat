<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use AlphaChat\Support\Mutex;

/** One process at a time runs the schema upgrade and queues a relearn. */
final class MutexTest extends ChatStorageTestCase {

	public function test_only_the_first_claim_wins_until_released(): void {
		$this->assertTrue( Mutex::claim( 'alpha_chat_test_lock' ) );
		$this->assertFalse( Mutex::claim( 'alpha_chat_test_lock' ), 'A second process backs off.' );

		Mutex::release( 'alpha_chat_test_lock' );
		$this->assertTrue( Mutex::claim( 'alpha_chat_test_lock' ) );
	}

	public function test_a_stale_lock_is_taken_over(): void {
		$this->db->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('alpha_chat_test_lock', '" . ( time() - 3600 ) . "', 'no')" );

		$this->assertTrue( Mutex::claim( 'alpha_chat_test_lock', 600 ), 'A holder that crashed an hour ago does not block forever.' );
		$this->assertFalse( Mutex::claim( 'alpha_chat_test_lock', 600 ) );
	}
}
