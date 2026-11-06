<?php

declare(strict_types=1);

namespace AlphaChat\Tests\Unit\Chat;

use AlphaChat\Text\Chunker;
use AlphaChat\Text\TokenCounter;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

final class ChunkerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();
		// As in WordPress: with $remove_breaks, line breaks, tabs and spaces become one space.
		Functions\when( 'wp_strip_all_tags' )->alias(
			static fn ( string $text, bool $remove_breaks = false ): string => trim( $remove_breaks ? (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $text ) ) : strip_tags( $text ) )
		);
	}

	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	public function test_empty_text_returns_empty(): void {
		$chunker = new Chunker( new TokenCounter(), 400, 50 );
		$this->assertSame( [], $chunker->split( '' ) );
	}

	public function test_short_text_returns_single_chunk(): void {
		$chunker = new Chunker( new TokenCounter(), 400, 50 );
		$chunks  = $chunker->split( 'Hello world. How are you today?' );
		$this->assertCount( 1, $chunks );
		$this->assertStringContainsString( 'Hello world', $chunks[0] );
	}

	public function test_long_text_splits_into_multiple_chunks(): void {
		$sentence = str_repeat( 'This is a short sentence. ', 200 );
		$chunker  = new Chunker( new TokenCounter(), 100, 20 );
		$chunks   = $chunker->split( $sentence );
		$this->assertGreaterThan( 1, count( $chunks ) );
	}

	public function test_html_is_stripped(): void {
		$chunker = new Chunker( new TokenCounter(), 400, 50 );
		$chunks  = $chunker->split( '<p>Hello <strong>world</strong>.</p>' );
		$this->assertCount( 1, $chunks );
		$this->assertStringNotContainsString( '<strong>', $chunks[0] );
		$this->assertStringContainsString( 'world', $chunks[0] );
	}

	public function test_oversize_sentence_is_force_split(): void {
		$chunker = new Chunker( new TokenCounter(), 50, 0 );
		$long    = str_repeat( 'word ', 400 );
		$chunks  = $chunker->split( $long );
		$this->assertGreaterThan( 1, count( $chunks ) );
	}

	/**
	 * Passages of an ordinary English doc never change, so posts like it keep their content hash
	 * and are not learned again. The hashes are of the passages as the indexer joins them.
	 */
	public function test_ordinary_english_passages_stay_byte_for_byte_the_same(): void {
		$sections = Chunker::sections( self::english_doc() );
		$hash     = static fn ( array $chunks ): string => hash( 'sha256', implode( "\n---\n", $chunks ) );

		$default = ( new Chunker( new TokenCounter(), 400, 50 ) )->split_sections( $sections, 'Core Forms › Build your first form' );
		$this->assertCount( 4, $default );
		$this->assertSame( '8489097d1be63d3dc040a13cba3c5bfdd7a725a48b98efa1889edf198bffc6bb', $hash( $default ), 'Captured before the overlap and long-word fixes.' );

		$small = ( new Chunker( new TokenCounter(), 120, 30 ) )->split_sections( $sections, 'Core Forms › Build your first form' );
		$this->assertCount( 12, $small );
		$this->assertSame( '1bb06fc49a47df6b9656b5baf56e0219b4e505cb35ecd593723fb9599eb2b5e7', $hash( $small ), 'Captured before the overlap and long-word fixes.' );
	}

	public function test_long_sentences_are_not_carried_into_a_chunk_they_would_overfill(): void {
		$counter   = new TokenCounter();
		$sentences = array_map( static fn ( int $i ): string => 'Sentence' . $i . ' ' . str_repeat( 'word ', 230 ) . 'end.', range( 1, 6 ) );
		$this->assertSame( 302, $counter->count( $sentences[0] ), 'Each sentence is about 300 tokens.' );

		$chunks = ( new Chunker( $counter, 400, 50 ) )->split( implode( ' ', $sentences ) );

		$this->assertSame( $sentences, $chunks, 'One sentence a chunk: none is repeated, and no chunk passes 400 tokens.' );
	}

	public function test_a_chinese_paragraph_is_split_at_its_sentence_ends(): void {
		$counter   = new TokenCounter();
		$paragraph = str_repeat( '请在设置页面中输入您的许可证密钥，然后点保存按钮。', 60 );
		$this->assertSame( 1500, mb_strlen( $paragraph ) );

		$chunks = ( new Chunker( $counter, 400, 50 ) )->split_sections( Chunker::sections( '<h2>许可证</h2><p>' . $paragraph . '</p>' ), '文档' );

		$this->assertCount( 4, $chunks );
		$this->assertStringStartsWith( "文档\n\n许可证 请在", $chunks[0], 'The heading opens the first passage instead of standing alone.' );
		$text = '';
		foreach ( $chunks as $index => $chunk ) {
			$this->assertLessThanOrEqual( 400, $counter->count( $chunk ) );
			$this->assertStringEndsWith( '保存按钮。', $chunk, 'Passages end at a sentence end.' );
			$text .= substr( $chunk, strlen( $index > 0 ? "文档 › 许可证\n\n" : "文档\n\n许可证 " ) );
		}
		$this->assertSame( $paragraph, $text, 'Nothing is lost or added between sentences.' );

		$unbroken = ( new Chunker( $counter, 400, 50 ) )->split( str_repeat( '许', 900 ) );
		$this->assertSame( [ 400, 400, 100 ], array_map( 'mb_strlen', $unbroken ), 'Without sentence ends, a paragraph is cut by length.' );
	}

	/** A doc as the_content renders it: paragraphs, H2 and H3 headings, a list and entities. */
	private static function english_doc(): string {
		$fields = [
			'Open Forms in the dashboard and choose Add new to start with a blank form.',
			'Every field you drag in gets a label, a name and an optional placeholder.',
			'The name is what you will see in the entry list, so keep it short and unique.',
			'Required fields show an asterisk, and the form won&#8217;t send until they are filled in.',
			'You can reorder fields at any time without losing the entries you already have.',
			'Use the email field for addresses, because it checks the format before the visitor submits.',
			'A dropdown suits a list of more than five choices, while radio buttons work better for two or three.',
			'Number fields accept a minimum and a maximum, which stops typos such as an extra zero.',
			'File uploads are stored outside the media library, so they never show up in a theme gallery.',
			'Each upload field has its own size limit and a list of allowed file types.',
			'Hidden fields carry values the visitor never sees, such as the campaign that brought them.',
			'Fill a hidden field from the page address with a query parameter like utm_source.',
			'Labels can be hidden from view while staying available to screen readers.',
			'Help text appears under a field and is the right place for formatting hints.',
			'Placeholders disappear as soon as someone types, so never put instructions there.',
			'Field names may use letters, numbers and underscores, and they must be unique in a form.',
			'Checkboxes let a visitor pick several answers, and each answer is saved as its own value.',
			'A date field shows a calendar on phones and accepts typed dates on a computer.',
			'Phone fields keep whatever the visitor types, because formats differ from country to country.',
			'Default values fill a field before anyone types, which saves time on forms people send often.',
			'Duplicate a field to copy its settings, then change only the label and the name.',
			'Delete a field and its column disappears from new exports, while old entries keep their answers.',
			'Fields can be grouped into steps, and a progress bar shows how far the visitor has come.',
			'Each step checks its own required fields before the visitor can move on to the next one.',
		];
		$html   = '<p>Core Forms sends every entry to your inbox and keeps a copy in WordPress. This guide covers building a form, adding logic and choosing who hears about new entries.</p>' . "\n";
		$html  .= '<h2 class="wp-block-heading" id="fields">Add fields</h2>' . "\n";
		foreach ( array_chunk( $fields, 4 ) as $paragraph ) {
			$html .= '<p>' . implode( ' ', $paragraph ) . '</p>' . "\n";
		}
		$html .= '<h3 class="wp-block-heading">Field types at a glance</h3>' . "\n";
		$html .= "<ul>\n<li>Text, email and number</li>\n<li>Dropdown, radio buttons and checkboxes</li>\n<li>File upload &amp; hidden field</li>\n</ul>\n";
		$html .= '<h2 class="wp-block-heading">Show fields only when they apply</h2>' . "\n";
		$html .= '<p>Conditional logic hides a field until another field has a certain value. For example, show a company name field only when someone picks Business as their account type. Rules can combine several conditions, and every condition must match unless you choose any.</p>' . "\n";
		$html .= '<p>Save the form often, since the builder does not save drafts on its own.</p>' . "\n";
		$html .= '<h2 class="wp-block-heading">Publish and get notified</h2>' . "\n";
		$html .= '<p>When the form is ready, copy its shortcode or add the Core Forms block to any page. Preview the page while signed out to see exactly what visitors will see.</p>' . "\n";
		$html .= '<h3 class="wp-block-heading">Who gets the email</h3>' . "\n";
		$html .= '<p>Notifications go to the site admin by default. Add more addresses separated by commas, or send each entry to an address picked in the form itself.</p>' . "\n";
		$html .= '<p>Spam protection is on by default and uses a hidden field and a time check. If you still get spam, turn on the honeypot log to see which submissions were blocked.</p>' . "\n";
		return $html;
	}
}
