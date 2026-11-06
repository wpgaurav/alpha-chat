<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use AlphaChat\Text\PlainText;

final class PlainTextTest extends ChatTestCase {

	public function test_emphasis_markers_are_removed(): void {
		$this->assertSame(
			'Open Settings, then choose Chat and save. Done.',
			PlainText::from_markdown( 'Open **Settings**, then choose __Chat__ and *save*. _Done._' ),
		);
	}

	public function test_code_links_and_headings_keep_their_text(): void {
		$this->assertSame(
			"Setup\nRun wp core-support status, then read the guide (https://example.com/docs/).",
			PlainText::from_markdown( "## Setup\nRun `wp core-support status`, then read [the guide](https://example.com/docs/)." ),
		);
	}

	public function test_lists_and_plain_asterisks_stay(): void {
		$text = "* First step\n* Second step\n\n1. Pay 2 * 3 seats\n2. snake_case_name stays";
		$this->assertSame( $text, PlainText::from_markdown( $text ) );
	}
}
