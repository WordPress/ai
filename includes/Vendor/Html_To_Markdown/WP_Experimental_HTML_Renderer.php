<?php

namespace WordPress\AI\Vendor\Html_To_Markdown;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_Experimental_HTML_Renderer {
	/**
	 * Input HTML document which will be rendered.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var string
	 */
	private $html;

	/**
	 * Buffer holding the partial output while rendering, or
	 * the complete output once done rendering.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var string
	 */
	private $output = '';

	/**
	 * Configured options for this rendering.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var WP_Experimental_HTML_Renderer_Options
	 */
	private $options;

	/**
	 * Builds a line buffer while compiling block.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var WP_Experimental_HTML_Renderer_Line_Buffer
	 */
	private $line_buffer;

	/**
	 * Maintains track of the number of open elements in the stack
	 * of each given type.
	 *
	 * @since {WP_VERSION}
	 *
	 * @var Array<string,int> $depths
	 */
	private $depths = array(
		'PRE' => 0,
		'OL'  => 0,
		'UL'  => 0,
	);

	/**
	 * Tracks open block containers.
	 *
	 * @var Array<WP_Experimental_HTML_Renderer_Block>
	 */
	private $stack = array();

	/**
	 * Source scopes outlive individual output blocks. A null descriptor
	 * consumes its own closer without applying a format (e.g. A without href).
	 *
	 * @var array<array{string, ?WP_Experimental_HTML_Renderer_Format}>
	 */
	private array $active_formats = array();

	/** Number of source frames already considered for this buffer. */
	private int $applied_depth = 0;

	/** Keep one space per collapsed token until more inline content arrives. */
	private int $pending_spaces = 0;

	public function __construct( string $html, ?WP_Experimental_HTML_Renderer_Options $options = null ) {
		$this->html        = $html;
		$this->options     = $options ?? new WP_Experimental_HTML_Renderer_Options();
	}

	public function to_markdown() {
		$p            = \WP_HTML_Processor::create_fragment( $this->html );
		$soft_limit   = $this->options->soft_line_wrap;
		$this->output = '';
		$this->line_buffer    = new WP_Experimental_HTML_Renderer_Line_Buffer();
		$this->active_formats = array();
		$this->pending_spaces = 0;
		$this->applied_depth  = 0;

		$node_finder = \apply_filters( 'html_to_markdown_starting_node_finder', null );
		if ( \is_callable( $node_finder ) ) {
			// If it failed to find something, show everything.
			if ( ! \call_user_func( $node_finder, $p ) ) {
				$p = \WP_HTML_Processor::create_fragment( $this->html );
			};
		}
		$main_depth = $p->get_current_depth();

		$base_url_confidence = isset( $this->options->base_url ) ? PHP_INT_MAX : 0;

		while ( $p->get_current_depth() >= $main_depth && $p->next_token() ) {
			$token_name = $p->get_token_name();
			$is_closer  = $p->is_tag_closer();

			if ( $this->skip_hidden_content( $p ) ) {
				continue;
			}

			switch ( $token_name ) {
				case '#text':
					$this->accept_text( $p->get_modifiable_text() );
					break;

				case 'LINK':
					if ( $base_url_confidence < 2 && 'canonical' === $p->get_attribute( 'rel' ) ) {
						$this->options->base_url = $p->get_attribute( 'href' );
						if ( true === $this->options->base_url ) {
							$this->options->base_url = null;
						} else {
							$base_url_confidence = 2;
						}
					}
					break;

				case 'META':
					if ( $base_url_confidence < 1 && 'og:url' === $p->get_attribute( 'property' ) ) {
						$this->options->base_url = $p->get_attribute( 'content' );
						if ( true === $this->options->base_url ) {
							$this->options->base_url = null;
						} else {
							$base_url_confidence = 1;
						}
					}
					break;

				case 'BR':
					// A break has no closer. Never push it onto the format stack.
					$this->pending_spaces = 0;
					$this->line_buffer->append_text( "\n" );
					break;

				case 'A':
				case 'B':
				case 'CODE':
				case 'EM':
				case 'I':
				case 'Q':
				case 'S':
				case 'STRONG':
				case 'SUB':
				case 'SUP':
					if ( $is_closer ) {
						$this->close_format( $token_name );
						break;
					}

					if ( 'CODE' === $token_name && $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_Code ) {
						$this->innermost_block()->infer_language( $p );
					}

					if ( 'A' === $token_name ) {
						$href   = $p->get_attribute( 'href' );
						$format = \is_string( $href ) ? new WP_Experimental_HTML_Renderer_Format_Link( $href ) : null;
					} else {
						$format = WP_Experimental_HTML_Renderer_Format_Generic::from_html_tag( $token_name );
					}
					$this->active_formats[] = array( $token_name, $format );
					break;

				case 'BLOCKQUOTE':
					$this->close_a_paragraph();

					if ( $is_closer ) {
						$this->flush_block();
					} else {
						$this->enter_block( new WP_Experimental_HTML_Renderer_Block_Blockquote() );
					}
					break;

				case 'H1':
				case 'H2':
				case 'H3':
				case 'H4':
				case 'H5':
				case 'H6':
					$this->close_a_paragraph();

					if ( $is_closer ) {
						$this->flush_block();
					} else {
						$heading = new WP_Experimental_HTML_Renderer_Block_ATX( (int) $token_name[1] );
						$heading->append_line( $this->line_buffer );
						$this->enter_block( $heading );
					}

					break;

				/*
				 * For simplicity’s sake, adding a thematic break is considered
				 * equivalent here to adding a new paragraph whose contents is
				 * the break syntax. Note that this syntax can be quite colorful
				 * and there are other options, but three dashes are very popular
				 * forms of the break, so will likely be among the most familiar.
				 */
				case 'HR':
					$this->close_a_paragraph();
					$break = new WP_Experimental_HTML_Renderer_Block_Paragraph();
					$this->line_buffer = new WP_Experimental_HTML_Renderer_Line_Buffer();
					$this->line_buffer->append_text( '---' );
					$break->append_line( $this->line_buffer );
					$this->enter_block( $break );
					$this->close_a_paragraph();
					break;

				case 'IMG':
					$src = $p->get_attribute( 'src' );
					if ( ! \is_string( $src ) || empty( \trim( $src ) ) ) {
						// Only consider images which contain some content.
						break;
					}

					$alt = $p->get_attribute( 'alt' );
					$alt = \is_string( $alt ) ? $alt : '';

					$title = $p->get_attribute( 'title' );
					$title = \is_string( $title ) ? $title : '';

					$this->prepare_content();
					$this->line_buffer->require_format( new WP_Experimental_HTML_Renderer_Format_Image( $src, $alt, $title ) );
					$this->line_buffer->release_format();
					$this->ensure_paragraph();
					break;

				case 'LI':
					$this->close_a_paragraph();
					if ( ! ( $is_closer || $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_List ) ) {
						$this->enter_block( new WP_Experimental_HTML_Renderer_Block_List( '' ) );
					}
					break;

				// @todo This group all deserves special attention, to be replaced later.
				case 'CENTER':
				case 'DETAILS':
				case 'DIALOG':
				case 'FIGURE':
				case 'FIGCAPTION':
				case 'FORM':
				case 'LEGEND':
				case 'NAV':
				case 'PLAINTEXT':
				case 'SEARCH':
				case 'SUMMARY':
				case 'XMP':
					$this->close_a_paragraph();
					break;

				case 'ADDRESS':
				case 'ARTICLE':
				case 'ASIDE':
				case 'DIV':
				case 'FOOTER':
				case 'HEADER':
				case 'HGROUP':
				case 'MAIN':
				case 'P':
				case 'SECTION':
					$this->close_a_paragraph();
					break;

				case 'PRE':
					$this->close_a_paragraph();
					if ( $is_closer ) {
						$this->flush_block();
					} else {
						$this->enter_block( new WP_Experimental_HTML_Renderer_Block_Code() );
						$this->innermost_block()->infer_language( $p );
					}
					$this->depths['PRE'] += $is_closer ? -1 : 1;
					break;

				case 'OL':
				case 'UL':
					$this->close_a_paragraph();

					if ( $is_closer ) {
						if ( $this->line_buffer->has_non_whitespace_content() ) {
							if ( $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_List ) {
								$item = new WP_Experimental_HTML_Renderer_Block_Paragraph();
								$item->append_line( $this->line_buffer );
							} else {
								$item = $this->close_innermost_block();
							}

							$this->innermost_block()->append( $item );
						}

						$this->line_buffer = new WP_Experimental_HTML_Renderer_Line_Buffer();
						$this->flush_block();
					} else {
						if ( ! $this->line_buffer->has_non_whitespace_content() ) {
							$this->line_buffer = new WP_Experimental_HTML_Renderer_Line_Buffer();
						}

						$type  = $p->get_attribute( 'type' );

						if ( 'UL' === $token_name ) {
							$type = \is_string( $type ) ? \strtolower( \trim( $type, " \t\f\r\n" ) ) : '';
							$bullets_syntax = array(
								'circle'   => '*',
								'disc'     => '-',
							);
							$bullets_presentational = array(
								'circle'   => '•',
								'disc'     => '◦',
								'square'   => '▪',
								'triangle' => '‣',
								'dash'     => '⁃',
							);
							$bullets = 'syntax' === $this->options->display_mode
								? $bullets_syntax
								: $bullets_presentational;
							$style = $bullets_presentational[ $type ] ?? null;
							$style = $style ?? \array_values( $bullets )[ $this->depths['UL'] % \count( $bullets ) ];
						} elseif ( 'OL' === $token_name ) {
							$style = \in_array( $type, [ '1', 'a', 'A', 'i', 'I' ], true )
								? $type
								: [ '1', 'a', 'A', 'i', 'I' ][ $this->depths['OL'] % 5 ];

							$start = $p->get_attribute( 'start' );
							if (
								\is_string( $start ) &&
								\strspn( $start, '0123456789' ) === \strlen( $start )
							) {
								$start = (int) $start;
							} else {
								$start = 1;
							}

							// @todo this would be better communicated structurally.
							$style = "{$style}.{$start}";
						}

						$this->enter_block( new WP_Experimental_HTML_Renderer_Block_List( $style ) );
					}
					$this->depths[ $token_name ] += $is_closer ? -1 : 1;
					break;

				/*
				 * Tables deserve their own block type which maintains
				 * consistent widths for the cells, handles colspan
				 * widths, rowspan, etc. This gets very complicated so
				 * the current implementation does little more than to
				 * draw borders around the cells so they are visually
				 * separated.
				 */
				case 'TABLE':
					$this->close_a_paragraph();
					$this->options->soft_line_wrap = $is_closer ? $soft_limit : PHP_INT_MAX;
					break;

				case 'TD':
				case 'TH':
					$this->finish_formats();
					if ( $is_closer ) {
						$this->line_buffer->append_text( ' | ' );
					}
					break;

				case 'TR':
					$this->finish_formats();
					if ( $is_closer ) {
						$this->line_buffer->append_text( "\n" );
					} else {
						$this->line_buffer->append_text( '| ' );
					}
					break;
			}
		}

		// Handle parsing failures.
		if ( $p->paused_at_incomplete_token() || null !== $p->get_last_error() ) {
			switch ( $this->options->recovery_mode ) {
				// @todo: Add default 'reduced-fidelity' mode continuing with Tag Processor.

				case 'abort':
				default:
					/*
					 * @todo Returning `null` would be a clearer signature, but also requiring
					 *       typing the function as `?string`, and that calling code check the
					 *       output for nullity. This could be resolved with different public
					 *       interfaces that wrap the conditional response, for example, with
					 *       `wp_html_to_markdown()` and `wp_try_html_to_markdown()`, but with
					 *       better names.
					 */
					return '';
			}
		}

		$this->finish_formats();
		while ( \count( $this->stack ) > 0 ) {
			$this->flush_block();
		}

		return $this->output;
	}

	private function flush_block() {
		$block = $this->close_innermost_block();
		if ( null === $block || $block->is_empty() ) {
			return;
		}

		$parent = $this->innermost_block();
		if ( $parent instanceof WP_Experimental_HTML_Renderer_Block ) {
			$parent->append( $block );
		} else {
			if ( '' !== $this->output ) {
				$this->output .= "\n" === $this->output[ \strlen( $this->output ) - 1 ] ? "\n" : "\n\n";
			}
			$this->output .= \ltrim( $block->flush( $this->options ), "\n" );
		}
	}

	/**
	 * Only visible text starts a local span. The processor may split leading
	 * whitespace into a token of its own, including decoded character references.
	 */
	private function accept_text( string $chunk ): void {
		if ( '' === $chunk ) {
			return;
		}

		// PRE uses the raw buffer, including whitespace-only tokens.
		if ( $this->depths['PRE'] <= 0 ) {
			$chunk = \preg_replace( '~[ \t\f\r\n]+~', ' ', $chunk );
			if ( ' ' === $chunk[0] ) {
				++$this->pending_spaces;
				$chunk = \substr( $chunk, 1 );
				if ( '' === $chunk ) {
					return;
				}
			}

			$this->prepare_content();
			if ( ' ' === $chunk[-1] ) {
				++$this->pending_spaces;
				$chunk = \substr( $chunk, 0, -1 );
			}
		}

		$this->line_buffer->append_text( $chunk );
		$this->ensure_paragraph();
	}

	private function ensure_paragraph(): void {
		if (
			! ( $this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_Paragraph ) &&
			$this->line_buffer->has_non_whitespace_content()
		) {
			$paragraph = new WP_Experimental_HTML_Renderer_Block_Paragraph();
			$paragraph->append_line( $this->line_buffer );
			$this->enter_block( $paragraph );
		}
	}

	/** Spaces belong inside continuing spans, but outside newly opened ones. */
	private function prepare_content(): void {
		if ( $this->pending_spaces > 0 ) {
			// Moving several leading spaces outside a link can produce indented code.
			// Preserve per-token spaces between words, and one at the block edge.
			$count = $this->line_buffer->has_non_whitespace_content() ? $this->pending_spaces : 1;
			$this->line_buffer->append_text( \str_repeat( ' ', $count ) );
			$this->pending_spaces = 0;
		}

		while ( $this->applied_depth < \count( $this->active_formats ) ) {
			$format = $this->active_formats[ $this->applied_depth++ ][1];
			if ( null !== $format ) {
				$this->line_buffer->require_format( $format );
			}
		}
	}

	private function close_format( string $tag ): void {
		$last = \count( $this->active_formats ) - 1;
		if ( $last < 0 || $this->active_formats[ $last ][0] !== $tag ) {
			return;
		}

		$this->release_to_depth( $last );
		\array_pop( $this->active_formats );
	}

	private function release_to_depth( int $depth ): void {
		while ( $this->applied_depth > $depth ) {
			if ( null !== $this->active_formats[ --$this->applied_depth ][1] ) {
				$this->line_buffer->release_format();
			}
		}
	}

	/** End the Markdown spans, retaining HTML context for the next block. */
	private function finish_formats(): void {
		$this->pending_spaces = 0;
		$this->release_to_depth( 0 );
	}

	private function close_a_paragraph() {
		$this->finish_formats();
		if (
			$this->innermost_block() instanceof WP_Experimental_HTML_Renderer_Block_Paragraph &&
			$this->line_buffer->has_non_whitespace_content()
		) {
			$this->flush_block();
		} elseif ( $this->line_buffer->has_non_whitespace_content() ) {
			$paragraph = new WP_Experimental_HTML_Renderer_Block_Paragraph();
			$paragraph->append_line( $this->line_buffer );
			$this->enter_block( $paragraph );
			$this->flush_block();
		}
		$this->line_buffer = new WP_Experimental_HTML_Renderer_Line_Buffer();
	}

	private function skip_hidden_content( $p ) {
		$token_name = $p->get_token_name();
		switch ( $token_name ) {
			case 'BUTTON':
			case 'DATALIST':
			case 'IFRAME':
			case 'INPUT':
			case 'OPTION':
			case 'PARAM':
			case 'SELECT':
			case 'SVG':
			case 'TEMPLATE':
			case 'TEXTAREA':
			case 'TITLE':
				goto skip;
		}

		$hidden = $p->get_attribute( 'hidden' );
		if (
			isset( $hidden ) &&
			!( \is_string( $hidden ) && 0 === \strcasecmp( $hidden, 'until-found' ) )
		) {
			goto skip;
		}

		$hidden = $p->get_attribute( 'aria-hidden' );
		if ( \is_string( $hidden ) && 0 === \strcasecmp( $hidden, 'true' ) ) {
			goto skip;
		}

		return false;

		skip:
		if ( !$p->expects_closer() ) {
			return true;
		}

		$depth = $p->get_current_depth();
		while ( $p->next_token() && $depth <= $p->get_current_depth() ) {
			continue;
		}
		return true;
	}

	private function enter_block( WP_Experimental_HTML_Renderer_Block $block ) {
		$this->stack[] = $block;
	}

	private function close_innermost_block(): ?WP_Experimental_HTML_Renderer_Block {
		return \array_pop( $this->stack );
	}

	private function innermost_block(): ?WP_Experimental_HTML_Renderer_Block {
		$stack_size = \count( $this->stack );

		return $stack_size > 0 ? $this->stack[ $stack_size - 1 ] : null;
	}
}