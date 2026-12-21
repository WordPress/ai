<?php

namespace WordPress\AI\Vendor\Html_To_Markdown;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores formatting information while building a line for rendering.
 */
class WP_Experimental_HTML_Renderer_Line_Buffer {
	/**
	 * Contains the plaintext content of the buffer, without any syntax.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * Byte offsets into buffer where the format for the given format index
	 * starts to apply or ends: nonnegative for opens, bitwise complement for closes.
	 * This distinguishes opening and closing at byte zero (e.g. an image).
	 *
	 * Example:
	 *
	 *     $buffer         = 'The dog did it!';
	 *     $format_offsets = array( 4, -8 );
	 *     $format_indices = array( 0, 0 );
	 *     $formats        = array( new InlineFormat_Generic( 'emphasizing' ) );
	 *
	 * @see self::$formats
	 *
	 * @var Array<int>
	 */
	private array $format_offsets = array();

	/**
	 * Format index for each opening or closing event in {@see self::$format_offsets}.
	 *
	 * @see self::$formats
	 *
	 * @var Array<int>
	 */
	private array $format_indices = array();

	/**
	 * Stack of indices into {@see self::$formats} for formats still open.
	 *
	 * @var int[]
	 */
	private array $open_formats = array();

	private int $image_count = 0;

	/**
	 * Number of registered formats when inline content last arrived.
	 *
	 * The monotonically increasing format index also tells us whether
	 * content arrived after a format opened. At closing, an index below
	 * this count means the format enclosed content.
	 *
	 * For <strong>Hello<em></em></strong> the comparison works as follows.
	 *
	 *     Event          Index   Count   Index < Count
	 *     Open STRONG      0       0
	 *     Append "Hello"   -       1
	 *     Open EM          1       1
	 *     Close EM         1       1     1 < 1  false
	 *     Close STRONG     0       1     0 < 1  true
	 */
	private int $format_count_at_last_content = 0;

	/**
	 * Spans that enclosed no inline content, keyed by format index.
	 *
	 * @var array<int, bool>
	 */
	private array $empty_inline_spans = array();

	private bool $contains_non_whitespace = false;

	/**
	 * Inline formats in registration order.
	 *
	 * @see self::$format_offsets
	 * @see self::$format_indices
	 *
	 * @var array<WP_Experimental_HTML_Renderer_Format>
	 */
	private array $formats = array();

	public function append_text( string $text ) {
		$this->buffer .= $text;
		if ( \strspn( $text, " \t\f\r\n" ) !== \strlen( $text ) ) {
			$this->contains_non_whitespace      = true;
			$this->format_count_at_last_content = \count( $this->formats );
		}
	}

	public function require_format( WP_Experimental_HTML_Renderer_Format $format ) {
		$next_format_at = \count( $this->formats );

		if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Image ) {
			++$this->image_count;

			// Alternative text contributes content to enclosing formats.
			if ( '' !== $format->alt_text ) {
				$this->format_count_at_last_content = $next_format_at;
			}
		}

		$this->formats[]      = $format;
		$this->open_formats[] = $next_format_at;

		$this->format_offsets[] = \strlen( $this->buffer );
		$this->format_indices[] = $next_format_at;
	}

	public function release_format() {
		// assert( ! empty( $this->open_formats ) );
		if ( empty( $this->open_formats ) ) {
			return;
		}

		$index              = \array_pop( $this->open_formats );
		$has_inline_content = $index < $this->format_count_at_last_content;
		$is_image           = $this->formats[ $index ] instanceof WP_Experimental_HTML_Renderer_Format_Image;

		if ( ! $has_inline_content && ! $is_image ) {
			// An image with empty alt contributes syntax only if it stands alone.
			$this->empty_inline_spans[ $index ] = true;
		}

		$this->format_offsets[] = ~\strlen( $this->buffer );
		$this->format_indices[] = $index;
	}

	public function raw_buffer(): string {
		return $this->buffer;
	}

	public function flush( WP_Experimental_HTML_Renderer_Options $options, bool $for_wrapping = false ): string {
		$offsets      = $this->format_offsets;
		$indices      = $this->format_indices;
		$formats      = $this->formats;
		$sole_image   = $this->is_sole_image();
		$was_at       = 0;
		$buffer       = '';
		$length       = \strlen( $this->buffer );
		/** @var Array<string, int> $effects */
		$effects      = array(
			'bolding'        => 0,
			'emphasizing'    => 0,
			'monospacing'    => 0,
			'quoting'        => 0,
			'striking-out'   => 0,
			'subscripting'   => 0,
			'superscripting' => 0,
		);
		$syntax       = array(
			'bolding'      => array( '**' ),
			'emphasizing'  => array( '_' ),
			'monospacing'  => array( '`' ),
			'quoting'      => array( '“', '”', '‘', '’' ),
			'striking-out' => array( '~' ),
		);
		$replacements = array(
			'bolding'      => array( '*' => '\*' ),
			'emphasizing'  => array( '_' => '\_' ),
			'monospacing'  => array( '`' => '\`' ),
			'striking-out' => array( '~' => '\~' ),
		);

		for ( $i = 0; $i < \count( $offsets ); $i++ ) {
			$at     = $offsets[ $i ];
			$state  = $at < 0 ? 'exiting' : 'entering';
			$at     = $at < 0 ? ~$at : $at;
			$index  = $indices[ $i ];
			$format = $formats[ $index ];

			if ( $at > $was_at && ! $sole_image ) {
				$chunk   = \substr( $this->buffer, $was_at, $at - $was_at );
				foreach ( $effects as $effect => $depth ) {
					if ( $depth > 0 && isset( $replacements[ $effect ] ) ) {
						$chunk = \strtr( $chunk, $replacements[ $effect ] );
					}
				}
				$buffer .= $chunk;
			}

			if ( ! $sole_image && isset( $this->empty_inline_spans[ $index ] ) ) {
				goto next;
			}

			if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Generic ) {
				$type  = $format->type;
				$depth = $effects[ $type ];

				if ( 'quoting' === $type ) {
					$quote   = 'entering' === $state ? ( $depth * 2 ) : ( ( $depth - 1 ) * 2 + 1 );
					$buffer .= $syntax['quoting'][ $quote % 4 ];
				} elseif ( 'subscripting' === $type ) {
					if ( 'entering' === $state && 0 === $depth ) {
						$buffer .= '_(';
					} elseif ( 'exiting' === $state && 1 === $depth) {
						$buffer .= ')';
					}
				} elseif ( 'superscripting' === $type ) {
					if ( 'entering' === $state && 0 === $depth ) {
						$buffer .= '^(';
					} elseif ( 'exiting' === $state && 1 === $depth) {
						$buffer .= ')';
					}
				} elseif ( ( 0 === $depth && 'entering' === $state ) || ( $depth === 1 && 'exiting' === $state ) ) {
					$buffer .= $syntax[ $type ][0];
				}

				$effects[ $type ] += 'entering' === $state ? 1 : -1;
			}

			if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Link ) {
				$url = WP_Experimental_HTML_Renderer_Format_Link::normalize( $format->url, $options->base_url );

				/*
				 * Only render absolute HTTP/S links. Any relative links
				 * should be expanded here by now. It may be worth rendering
				 * other special schemes, like `ftp://` and `sftp://` and
				 * more, but this implementation is currently limited to HTTP.
				 */
				if (
					! \str_starts_with( $url, 'http://' ) &&
					! \str_starts_with( $url, 'https://' )
				) {
					$formats[ $index ] = null;
					goto next;
				}

				if ( 'entering' === $state ) {
					$buffer .= $for_wrapping ? "\u{E0001}[" : '[';
				} else {
					$buffer .= "]({$url})" . ( $for_wrapping ? "\u{E007F}" : '' );
				}
			}

			if ( $format instanceof WP_Experimental_HTML_Renderer_Format_Image ) {
				// A sole image can still be surrounded by a link or other format.
				if ( 'entering' === $state ) {
					if ( $sole_image ) {
						$buffer .= '' !== $format->title
							? "![{$format->alt_text}]({$format->src_url} \"{$format->title}\")"
							: "![{$format->alt_text}]({$format->src_url})";
					} elseif ( '' !== $format->alt_text ) {
						$buffer .= "⌊{$format->alt_text}⌉";
					}
				}
			}

			next:
			$was_at = $at;
		}

		if ( $was_at < $length ) {
			$buffer .= \substr( $this->buffer, $was_at );
		}

		return \rtrim( $buffer, " \t\f\r\n" );
	}

	/** A single image may still be enclosed in a link or other format. */
	public function is_sole_image(): bool {
		return 1 === $this->image_count && ! $this->contains_non_whitespace;
	}

	public function is_empty(): bool {
		return ! $this->has_non_whitespace_content();
	}

	public function has_non_whitespace_content(): bool {
		return $this->contains_non_whitespace || $this->image_count > 0;
	}
}
