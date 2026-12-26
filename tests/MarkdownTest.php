<?php
/**
 * Tests the Markdown renderer used for release notes.
 *
 * @package PluginHub
 */

namespace {
	if ( ! function_exists( 'esc_url' ) ) {
		function esc_url( $url ) {
			return (string) $url;
		}
	}
}

namespace PluginHub {
	require_once __DIR__ . '/wp-api-stubs.php';
	require_once dirname( __DIR__ ) . '/includes/class-markdown.php';
}

namespace PluginHub\Tests {
	use PHPUnit\Framework\Attributes\DataProvider;
	use PHPUnit\Framework\TestCase;
	use PluginHub\Markdown;

	final class MarkdownTest extends TestCase {

		public static function blocks(): array {
			return array(
				'heading below the version heading' => array( "## What's Changed", "<h5>What's Changed</h5>" ),
				'deep headings stop at h6'          => array( '#### Notes ###', '<h6>Notes</h6>' ),
				'bullet list'                       => array( "* one\n- two\n+ three", '<ul><li>one</li><li>two</li><li>three</li></ul>' ),
				'ordered list'                      => array( "1. first\n2) second", '<ol><li>first</li><li>second</li></ol>' ),
				'task list'                         => array( "- [x] done\n- [ ] open", '<ul><li>done</li><li>open</li></ul>' ),
				'list item continued'               => array( "- long\n  item", '<ul><li>long item</li></ul>' ),
				'paragraph with soft breaks'        => array( "line one\nline two", "<p>line one<br>\nline two</p>" ),
				'rule'                              => array( "a\n\n---\n\nb", "<p>a</p>\n<hr>\n<p>b</p>" ),
				'quote'                             => array( '> **Note** read', '<blockquote><p><strong>Note</strong> read</p></blockquote>' ),
				'fenced code is literal'            => array( "```php\n<?php echo '**x**';\n```", "<pre><code>&lt;?php echo &#039;**x**&#039;;</code></pre>" ),
				'list then paragraph'               => array( "- a\n\nafter", "<ul><li>a</li></ul>\n<p>after</p>" ),
				'list type change'                  => array( "- a\n1. b", "<ul><li>a</li></ul>\n<ol><li>b</li></ol>" ),
			);
		}

		#[DataProvider( 'blocks' )]
		public function test_blocks( string $markdown, string $html ): void {
			$this->assertSame( $html, Markdown::to_html( $markdown ) );
		}

		public static function inlines(): array {
			return array(
				'bold and italic'      => array( '**bold** and *it* and _it2_ and __b2__', '<strong>bold</strong> and <em>it</em> and <em>it2</em> and <strong>b2</strong>' ),
				'snake_case untouched' => array( 'use my_function_name here', 'use my_function_name here' ),
				'code span literal'    => array( 'run `wp **x** <b>`', 'run <code>wp **x** &lt;b&gt;</code>' ),
				'link'                 => array( 'see [the PR](https://github.com/o/r/pull/1).', 'see <a href="https://github.com/o/r/pull/1" target="_blank" rel="noopener noreferrer">the PR</a>.' ),
				'bare url'             => array( 'at https://example.com/x.', 'at <a href="https://example.com/x" target="_blank" rel="noopener noreferrer">https://example.com/x</a>.' ),
				'image becomes link'   => array( '![shot](https://example.com/a.png)', '<a href="https://example.com/a.png" target="_blank" rel="noopener noreferrer">shot</a>' ),
				'strikethrough'        => array( '~~old~~', '<del>old</del>' ),
				'javascript link kept as text' => array( '[x](javascript:alert(1))', '[x](javascript:alert(1))' ),
			);
		}

		#[DataProvider( 'inlines' )]
		public function test_inline( string $markdown, string $html ): void {
			$this->assertSame( $html, Markdown::inline( $markdown ) );
		}

		public function test_scripts_are_removed(): void {
			$this->assertStringNotContainsString( '<script', Markdown::to_html( "hello\n\n<script>alert(1)</script>" ) );
		}

		public function test_empty_input(): void {
			$this->assertSame( '', Markdown::to_html( '' ) );
			$this->assertSame( '', Markdown::to_html( "\n\n  \n" ) );
		}
	}
}
