<?php

declare(strict_types=1);

namespace AlphaChat\Text;

final class PlainText {

	/**
	 * Chat answers are Markdown, but a ticket transcript is plain text, so the
	 * emphasis markers would show up as literal asterisks. Keep the words, drop
	 * the inline markup, and leave list and paragraph structure alone.
	 */
	public static function from_markdown( string $markdown ): string {
		$text = preg_replace( '/^#{1,6}[ \t]+/m', '', $markdown ) ?? $markdown;
		$text = preg_replace( '/!?\[([^\]\n]+)\]\((\S+?)\)/', '$1 ($2)', $text ) ?? $text;
		$text = preg_replace( '/`([^`\n]+)`/', '$1', $text ) ?? $text;
		$text = preg_replace( '/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/', '$2', $text ) ?? $text;
		$text = preg_replace( '/(?<![\w*])\*(?=[^\s*])([^*\n]+?)(?<=\S)\*(?![\w*])/', '$1', $text ) ?? $text;

		return preg_replace( '/(?<!\w)_(?=\S)([^_\n]+?)(?<=\S)_(?!\w)/', '$1', $text ) ?? $text;
	}
}
