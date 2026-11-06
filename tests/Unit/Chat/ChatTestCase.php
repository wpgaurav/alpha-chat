<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use PHPUnit\Framework\TestCase;

/** Chat tests ported from Alpha Chat run with Brain Monkey's WordPress function doubles. */
abstract class ChatTestCase extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();
	}

	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}
}
