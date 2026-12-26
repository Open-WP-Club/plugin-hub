<?php
/**
 * Minimal Markdown renderer for GitHub release notes.
 *
 * @package    PluginHub
 * @subpackage PluginHub/includes
 * @since      1.9.0
 */

namespace PluginHub;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Markdown class.
 *
 * Release notes on GitHub are Markdown. This renders the parts release notes
 * use (headings, lists, quotes, code, emphasis, links, rules) and passes the
 * result through wp_kses_post(), so HTML that GitHub allows in notes still
 * works while scripts and unsafe attributes are removed.
 *
 * @since 1.9.0
 */
class Markdown {

	/**
	 * Convert Markdown to safe HTML.
	 *
	 * @since 1.9.0
	 * @param string $markdown Markdown source.
	 * @return string
	 */
	public static function to_html( $markdown ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $markdown );
		$lines = is_array( $lines ) ? $lines : array();
		$count = count( $lines );
		$state = array(
			'html'  => array(),
			'para'  => array(),
			'list'  => '',
			'items' => array(),
			'quote' => array(),
		);

		$i = 0;
		while ( $i < $count ) {
			$line = $lines[ $i ];
			++$i;

			// Fenced code block: everything up to the closing fence is literal.
			if ( preg_match( '/^\s*(```|~~~)/', $line, $fence ) ) {
				self::flush( $state, 'all' );
				$code = array();
				while ( $i < $count && ! preg_match( '/^\s*' . preg_quote( $fence[1], '/' ) . '\s*$/', $lines[ $i ] ) ) {
					$code[] = $lines[ $i ];
					++$i;
				}
				++$i; // Skip the closing fence.
				$state['html'][] = '<pre><code>' . esc_html( implode( "\n", $code ) ) . '</code></pre>';
				continue;
			}

			if ( '' === trim( $line ) ) {
				self::flush( $state, 'all' );
				continue;
			}

			if ( preg_match( '/^\s*>\s?(.*)$/', $line, $match ) ) {
				self::flush( $state, 'para' );
				self::flush( $state, 'list' );
				$state['quote'][] = $match[1];
				continue;
			}
			self::flush( $state, 'quote' );

			if ( preg_match( '/^\s{0,3}(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $match ) ) {
				self::flush( $state, 'all' );
				// Release notes sit under an <h4> per version, so start below it.
				$level           = min( 6, strlen( $match[1] ) + 3 );
				$state['html'][] = '<h' . $level . '>' . self::inline( $match[2] ) . '</h' . $level . '>';
				continue;
			}

			if ( preg_match( '/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line ) ) {
				self::flush( $state, 'all' );
				$state['html'][] = '<hr>';
				continue;
			}

			if ( preg_match( '/^\s*([-*+]|\d+[.)])\s+(.*)$/', $line, $match ) ) {
				self::flush( $state, 'para' );
				$type = ctype_digit( rtrim( $match[1], '.)' ) ) ? 'ol' : 'ul';
				if ( $type !== $state['list'] ) {
					self::flush( $state, 'list' );
					$state['list'] = $type;
				}
				$state['items'][] = self::inline( (string) preg_replace( '/^\[( |x|X)\]\s+/', '', $match[2] ) );
				continue;
			}

			// An indented line continues the previous list item.
			if ( '' !== $state['list'] && $state['items'] && preg_match( '/^\s{2,}\S/', $line ) ) {
				$state['items'][ count( $state['items'] ) - 1 ] .= ' ' . self::inline( trim( $line ) );
				continue;
			}

			self::flush( $state, 'list' );
			$state['para'][] = trim( $line );
		}

		self::flush( $state, 'all' );

		return wp_kses_post( implode( "\n", $state['html'] ) );
	}

	/**
	 * Close an open paragraph, list or quote.
	 *
	 * @param array  $state Renderer state.
	 * @param string $what  para, list, quote or all.
	 */
	private static function flush( array &$state, $what ) {
		if ( ( 'para' === $what || 'all' === $what ) && $state['para'] ) {
			$state['html'][] = '<p>' . implode( "<br>\n", array_map( array( __CLASS__, 'inline' ), $state['para'] ) ) . '</p>';
			$state['para']   = array();
		}

		if ( ( 'list' === $what || 'all' === $what ) && '' !== $state['list'] ) {
			$state['html'][] = '<' . $state['list'] . '><li>' . implode( '</li><li>', $state['items'] ) . '</li></' . $state['list'] . '>';
			$state['list']   = '';
			$state['items']  = array();
		}

		if ( ( 'quote' === $what || 'all' === $what ) && $state['quote'] ) {
			$state['html'][] = '<blockquote>' . self::to_html( implode( "\n", $state['quote'] ) ) . '</blockquote>';
			$state['quote']  = array();
		}
	}

	/**
	 * Render inline Markdown: code, links, bold, italic and bare URLs.
	 *
	 * @since 1.9.0
	 * @param string $text Line of text.
	 * @return string
	 */
	public static function inline( $text ) {
		$tokens = array();
		$stash  = static function ( $html ) use ( &$tokens ) {
			$tokens[] = $html;
			return "\x1A" . ( count( $tokens ) - 1 ) . "\x1A";
		};

		// Code spans are literal: escape and protect them first.
		$text = preg_replace_callback(
			'/(`+)(.+?)\1/',
			static function ( $m ) use ( $stash ) {
				return $stash( '<code>' . esc_html( trim( $m[2] ) ) . '</code>' );
			},
			(string) $text
		);

		// Images become links: release notes are shown in a small modal.
		$text = preg_replace_callback(
			'/!?\[([^\]]+)\]\(\s*(https?:\/\/[^\s)]+)(?:\s+"[^"]*")?\s*\)/',
			static function ( $m ) use ( $stash ) {
				return $stash( '<a href="' . esc_url( $m[2] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $m[1] ) . '</a>' );
			},
			$text
		);

		$text = preg_replace_callback(
			'/(?<!["\'=])\bhttps?:\/\/[^\s<>()]+[^\s<>().,;:!?\'"]/',
			static function ( $m ) use ( $stash ) {
				return $stash( '<a href="' . esc_url( $m[0] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $m[0] ) . '</a>' );
			},
			$text
		);

		$text = preg_replace( '/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/', '<strong>$2</strong>', $text );
		$text = preg_replace( '/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?![\w*])/', '<em>$1</em>', $text );
		$text = preg_replace( '/(?<![\w_])_(?=\S)(.+?)(?<=\S)_(?![\w_])/', '<em>$1</em>', $text );
		$text = preg_replace( '/~~(?=\S)(.+?)(?<=\S)~~/', '<del>$1</del>', $text );

		return preg_replace_callback(
			'/\x1A(\d+)\x1A/',
			static function ( $m ) use ( $tokens ) {
				return $tokens[ (int) $m[1] ];
			},
			$text
		);
	}
}
