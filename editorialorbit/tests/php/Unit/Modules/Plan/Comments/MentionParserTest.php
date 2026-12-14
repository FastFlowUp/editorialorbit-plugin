<?php
/**
 * Mention tokens and typed handles in comment bodies.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Modules\Plan\Comments;

use EditorialOrbit\Modules\Plan\Comments\MentionParser;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-WF-007: mentions stored as `@[user:ID]` tokens (security.md §3).
 */
final class MentionParserTest extends TestCase {

	/**
	 * The parser.
	 *
	 * @var MentionParser
	 */
	private MentionParser $parser;

	protected function set_up(): void {
		parent::set_up();
		$this->parser = new MentionParser();
	}

	/**
	 * Names for the fake users.
	 *
	 * @param int $id User ID.
	 */
	public static function name_of( int $id ): ?string {
		return array(
			7 => 'Priya Shah',
			9 => 'Carla <b>',
		)[ $id ] ?? null;
	}

	public function test_extracts_unique_ids_in_order(): void {
		$this->assertSame( array( 9, 7 ), $this->parser->extract( 'Hi @[user:9] and @[user:7], also @[user:9]. @[user:x] @[user:0]' ) );
		$this->assertSame( array(), $this->parser->extract( 'No mentions here.' ) );
	}

	/**
	 * Typed handles become tokens.
	 *
	 * @covers TC-WF-007d
	 */
	public function test_typed_handles_become_tokens(): void {
		$resolve = static fn( string $handle ): ?int => 'priya' === $handle ? 7 : null;

		$this->assertSame( '@[user:7] can you check?', $this->parser->tokenize_handles( '@priya can you check?', $resolve ) );
		$this->assertSame( 'Thanks @[user:7].', $this->parser->tokenize_handles( 'Thanks @priya.', $resolve ) );
		$this->assertSame( '<p>@[user:7]</p>', $this->parser->tokenize_handles( '<p>@priya</p>', $resolve ) );
		$this->assertSame( 'Mail priya@example.com', $this->parser->tokenize_handles( 'Mail priya@example.com', $resolve ) );
		$this->assertSame( '@nobody here', $this->parser->tokenize_handles( '@nobody here', $resolve ) );
	}

	/**
	 * Mentions of people who can't see the object become plain text.
	 *
	 * @covers TC-WF-007e
	 */
	public function test_tokens_for_users_who_cannot_see_become_plain_text(): void {
		$body = $this->parser->keep_only( '@[user:7] and @[user:9] and @[user:44]', array( 7 ), array( self::class, 'name_of' ) );

		$this->assertSame( '@[user:7] and @Carla <b> and @44', $body );
		$this->assertSame( array( 7 ), $this->parser->extract( $body ) );
	}

	/**
	 * Mention markup escapes names.
	 *
	 * @covers TC-WF-007j
	 */
	public function test_render_escapes_names(): void {
		$escape = static fn( string $text ): string => htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
		$html   = $this->parser->render( '<p>@[user:9] see @[user:7]</p>', array( self::class, 'name_of' ), $escape );

		$this->assertSame( '<p><span class="eo-mention" data-user-id="9">@Carla &lt;b&gt;</span> see <span class="eo-mention" data-user-id="7">@Priya Shah</span></p>', $html );
	}

	public function test_to_text(): void {
		$this->assertSame( 'Ask @Priya Shah', $this->parser->to_text( 'Ask @[user:7]', array( self::class, 'name_of' ) ) );
	}
}
