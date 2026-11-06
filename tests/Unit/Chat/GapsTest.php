<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use Brain\Monkey\Functions;
use AlphaChat\Chat\Gaps;

final class GapsTest extends ChatTestCase {

	public function test_decode_finds_the_object_inside_a_fence_or_sentence(): void {
		$this->assertSame( [ 'topics' => [] ], Gaps::decode( "Here you go:\n```json\n{\"topics\":[]}\n```" ) );
		$this->assertSame( [], Gaps::decode( 'No JSON at all.' ) );
		$this->assertSame( [], Gaps::decode( '{broken' ) );
	}

	public function test_topics_keep_known_fields_as_plain_text_within_limits(): void {
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $text ): string => trim( strip_tags( $text ) ) );
		$topics = Gaps::topics(
			[
				'topics' => [
					[ 'topic' => '<b>Refunds</b>', 'count' => '4', 'summary' => 'How refunds work.', 'doc' => 'Refund policy', 'examples' => [ 'Can I get a refund?', '', 'a', 'b', 'c' ], 'extra' => 'x' ],
					[ 'topic' => '', 'count' => 9 ],
					'not a topic',
				],
			]
		);
		$this->assertSame(
			[
				[
					'topic'    => 'Refunds',
					'count'    => 4,
					'summary'  => 'How refunds work.',
					'doc'      => 'Refund policy',
					'examples' => [ 'Can I get a refund?', 'a' ],
				],
			],
			$topics,
			'At most three examples are read, and empty ones are dropped.'
		);
		$this->assertSame( [], Gaps::topics( [ 'topics' => 'nope' ] ) );
		$many = Gaps::topics( [ 'topics' => array_fill( 0, 12, [ 'topic' => 'Same' ] ) ] );
		$this->assertCount( 8, $many );
	}
}
