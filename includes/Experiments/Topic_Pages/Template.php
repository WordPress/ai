<?php
/**
 * Preset category archive template.
 *
 * @package WordPress\AI
 * @since x.x.x
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\Topic_Pages;

/**
 * Reuses the theme's archive layout and WordPress's template registry.
 *
 * @since x.x.x
 */
final class Template {

	/**
	 * Preset category archive template slug.
	 *
	 * @since x.x.x
	 *
	 * @var string
	 */
	public const SLUG = 'topic-category';

	/**
	 * Starts a new eligible category template with the existing public layout.
	 *
	 * @since x.x.x
	 *
	 * @param \stdClass|\WP_Error $prepared Template changes prepared by WordPress.
	 * @param \WP_REST_Request $request Template creation request.
	 * @return \stdClass|\WP_Error Unchanged input or the initial archive layout.
	 */
	public function prepare_new_template( $prepared, \WP_REST_Request $request ) {
		if (
			is_wp_error( $prepared ) ||
			'POST' !== $request->get_method() ||
			! empty( $request['id'] ) ||
			! empty( $prepared->ID ) ||
			'' !== trim( $prepared->post_content ?? '' ) ||
			! wp_is_block_theme() ||
			( isset( $request['theme'] ) && get_stylesheet() !== $request['theme'] )
		) {
			return $prepared;
		}

		$slug = (string) $request['slug'];
		if ( 0 !== strpos( $slug, 'category-' ) ) {
			return $prepared;
		}
		$suffix = sanitize_title( substr( $slug, strlen( 'category-' ) ) );
		$slug   = 'category-' . $suffix;
		$term   = get_term_by( 'slug', $suffix, 'category' );
		if ( ! $term && ctype_digit( $suffix ) ) {
			$term = get_term( (int) $suffix, 'category' );
		}

		if ( ! $term instanceof \WP_Term || ! ( new Sources() )->eligible( $term->term_id ) ) {
			return $prepared;
		}
		// WordPress truncates post slugs to 200 bytes, losing the target category.
		if ( strlen( $slug ) > 200 ) {
			return new \WP_Error( 'topic_template_slug_too_long', __( 'Shorten this category’s slug before creating its Topic Page template.', 'ai' ), array( 'status' => 400 ) );
		}
		if ( get_block_template( get_stylesheet() . '//' . $slug ) ) {
			return $prepared;
		}

		$preset = get_block_template( get_stylesheet() . '//' . self::SLUG );
		if ( $preset ) {
			$prepared->post_content = $preset->content;
		}

		return $prepared;
	}

	/**
	 * Adds the Topic blocks to a copy of the current theme's archive template.
	 *
	 * @since x.x.x
	 */
	public function register(): void {
		if ( ! wp_is_block_theme() ) {
			return;
		}

		$base = null;

		foreach ( array( 'category', 'archive', 'index' ) as $slug ) {
			$base = get_block_template( get_stylesheet() . '//' . $slug );

			if ( $base ) {
				break;
			}
		}

		if ( ! $base ) {
			return;
		}

		$content = $base->content;
		$guide   = '';

		foreach ( Store::ALL_SECTIONS as $section ) {
			if ( has_block( 'ai/topic-' . $section, $content ) ) {
				continue;
			}

			$guide .= '<!-- wp:ai/topic-' . $section . ' /-->';
		}

		if ( '' !== $guide ) {
			$count   = 0;
			$content = (string) preg_replace_callback(
				'/<!-- wp:(?:query-title|term-description)\b[^>]*\/-->/',
				static fn( $matches ) => $matches[0] . $guide,
				$content,
				1,
				$count
			);

			if ( ! $count ) {
				$content = (string) preg_replace_callback(
					'/<!-- wp:(?:query(?:\s|>)|pattern\s[^>]*query)[^>]*>/',
					static fn( $matches ) => $guide . $matches[0],
					$content,
					1,
					$count
				);
			}

			if ( ! $count ) {
				return;
			}
		}

		register_block_template(
			'ai//' . self::SLUG,
			array(
				'title'       => __( 'Topic category', 'ai' ),
				'description' => __( 'A category guide with a summary, overview, timeline, and the theme’s post list.', 'ai' ),
				'content'     => $content,
			)
		);
	}

	/**
	 * Finds the category-specific template in the same order as the archive hierarchy.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Term $term Category being edited or viewed.
	 * @return \WP_Block_Template|null The matching template, if any.
	 */
	private function category_template( \WP_Term $term ): ?\WP_Block_Template {
		foreach ( array( $term->slug, $term->term_id ) as $suffix ) {
			$template = get_block_template( get_stylesheet() . '//category-' . $suffix );
			if ( $template ) {
				return $template;
			}
		}

		return null;
	}

	/**
	 * Links the category edit screen to the Site Editor without creating a public template.
	 *
	 * @since x.x.x
	 *
	 * @param \WP_Term $term Category being edited.
	 */
	public function render_editor_link( \WP_Term $term ): void {
		$sources = new Sources();
		if (
			! wp_is_block_theme() ||
			! current_user_can( 'edit_theme_options' ) ||
			! $sources->can_manage_term( $term ) ||
			! $sources->eligible( $term->term_id )
		) {
			return;
		}

		$template = $this->category_template( $term );
		$url      = $template
			? admin_url( 'site-editor.php?p=' . rawurlencode( '/wp_template/' . $template->id ) . '&canvas=edit' )
			: admin_url( 'site-editor.php?p=/template' );
		?>
		<tr class="form-field">
			<th scope="row"><?php esc_html_e( 'Topic Pages', 'ai' ); ?></th>
			<td>
				<a href="<?php echo esc_url( $url ); ?>">
					<?php echo $template ? esc_html__( 'Edit category template in the Site Editor', 'ai' ) : esc_html__( 'Open Templates in the Site Editor', 'ai' ); ?>
				</a>
				<?php if ( ! $template ) : ?>
					<p class="description"><?php esc_html_e( 'Choose Add Template, then Category Archives and select this category.', 'ai' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Applies the preset only to qualifying categories; preserves specific category templates.
	 *
	 * @since x.x.x
	 *
	 * @param list<string> $templates Template hierarchy.
	 * @return list<string> Filtered hierarchy.
	 */
	public function hierarchy( array $templates ): array {
		$term = get_queried_object();

		if ( ! wp_is_block_theme() || ! $term instanceof \WP_Term || ! ( new Sources() )->eligible( $term->term_id ) ) {
			return $templates;
		}

		if ( $this->category_template( $term ) ) {
			return $templates;
		}

		array_unshift( $templates, self::SLUG . '.php' );

		return $templates;
	}
}
