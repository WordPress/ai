# Content Translation

## Summary

The Content Translation experiment adds AI-powered block translation to the WordPress post editor. It provides a "Generate Translation" button in the post status panel, lets users choose a target language, and translates eligible blocks in the post one batch at a time. The experiment registers a WordPress Ability (`ai/content-translation`) that can be called from the editor UI or directly through the REST API.

## At a Glance

- **Type:** Experiment (may change or be removed in any release; try it on a staging site first)
- **Runs without a user action:** No, only when you ask
- **When it runs:** When you click Translate
- **Sent to your AI provider:** Each paragraph and heading block, and optionally the title
- **Requests and data:** One request per block
- **Good to know:** Translated text replaces the original blocks (and title, if selected) in the editor without a preview. The post isn't saved until you save it.

## Overview

### For End Users

When enabled, the Content Translation experiment adds a "Generate Translation" button to the post status panel in the WordPress post editor. Clicking the button opens a modal where users choose the target language and can optionally translate the post title. The experiment then translates supported text blocks and applies the translated content back to each block.

**Key Features:**

- One-click access from the post status panel
- Language picker for supported target languages
- Languages that administrators can add, remove and reorder in **Settings -> AI**
- Optional post title translation
- Translation of every rich text attribute in a block, so core and third-party blocks built with `RichText` are supported without being listed
- Batch processing with progress shown in the button label
- Partial success handling: failed blocks are counted and reported without discarding successful translations
- User-initiated retries for failed title and block translations; only failed translations are retried
- No minimum length by default, so one-word values such as button labels and table cells are translated

### For Developers

The experiment consists of three main components:

1. **Experiment Class** (`WordPress\AI\Experiments\Content_Translation\Content_Translation`): handles registration, asset enqueuing, localized editor settings, and ability registration.
2. **Ability Class** (`WordPress\AI\Abilities\Content_Translation\Content_Translation`): implements the translation logic through the WordPress Abilities API.
3. **Languages Class** (`WordPress\AI\Experiments\Content_Translation\Languages`): defines the default target language list, reads the saved list from settings, and exposes it to both PHP and JavaScript.

The ability is block-agnostic: it translates any content string sent to it. The editor UI decides what to send by reading each block type's registered attribute schema: every attribute with `source: 'rich-text'` is translated, including rich text nested inside `query` attributes such as table cells. Each rich text value is sent as its own request (a *segment*) and written back to the same attribute path. No list of supported blocks is maintained; the only exclusions are `TRANSLATION_EXCLUDED_BLOCK_TYPES` (currently `core/code`, since it holds source code). Plain-string attributes, such as an image's `alt` text, are not rich text and are not translated.

## Architecture & Implementation

### Input Schema

```php
array(
    'type'       => 'object',
    'properties' => array(
        'post_id'         => array(
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
            'description'       => 'The ID of the post to translate content for.',
        ),
        'content'         => array(
            'type'        => 'string',
            'description' => 'The block content to translate.',
        ),
        'target_language' => array(
            'type'              => 'string',
            'enum'              => Languages::get_codes(),
            'default'           => Languages::get_default_target_language(),
            'sanitize_callback' => 'sanitize_key',
            'description'       => 'The target language for translation.',
        ),
    ),
)
```

### Output Schema

The ability returns a string with translated content:

```php
array(
    'type'        => 'string',
    'description' => 'The translated content.',
)
```

### Supported Languages

The default target language is `en-us` (English US), or the first language in the list when English (US) has been removed. By default the supported language list is the eight most spoken languages:

- `ar` - Arabic
- `bn` - Bengali
- `zh-cn` - Chinese (Simplified)
- `en-us` - English (US)
- `fr` - French
- `hi` - Hindi
- `pt-br` - Portuguese (Brazil)
- `es` - Spanish

The list is filterable with `wpai_content_translation_languages`.

### Customizing Languages

Administrators can add, remove and reorder languages in the **Available Languages** field of the experiment's settings in **Settings -> AI** (shown when **Advanced settings** is on). Rows can be dragged or moved with the up and down buttons, and **Reset to default languages** restores the list above. The editor's **Translate to** picker follows this order and preselects the first language. Each language has a name, which is sent to the model, and a code. The list is shared by everyone on the site and must keep at least one language. Users who can manage options also see a link to these settings below **Translate to**.

Languages are stored in the `wpai_feature_content-translation_field_languages` option as an ordered list of `{ code, name }` objects, saved through `/wp/v2/settings`. Codes are normalized with `sanitize_key()`, names with `sanitize_text_field()`, and the list is capped at 50 entries. An empty or missing option falls back to the defaults.

### Permissions

The ability checks permissions based on the input:

- **If `post_id` is provided:**
  - Verifies the post exists; returns `post_not_found` otherwise.
  - Checks `current_user_can( 'edit_post', $post_id )`.
  - Requires the post type to have `show_in_rest` enabled.

- **If `post_id` is not provided:**
  - Checks `current_user_can( 'edit_posts' )`.

## Using the Ability via REST API

### Endpoint

```text
POST /wp-json/wp-abilities/v1/abilities/ai/content-translation/run
```

### Authentication

You can authenticate using either:

1. **Application Password** (Recommended)
2. **Cookie Authentication with Nonce**

See [TESTING_REST_API.md](../TESTING_REST_API.md) for detailed authentication instructions.

### Request Examples

#### Example 1: Translate a paragraph to French

```bash
curl -X POST "https://yoursite.com/wp-json/wp-abilities/v1/abilities/ai/content-translation/run" \
  -u "username:application-password" \
  -H "Content-Type: application/json" \
  -d '{
    "input": {
      "content": "Our new platform helps teams collaborate more effectively, share files securely, and track progress in real time.",
      "target_language": "fr",
      "post_id": 123
    }
  }'
```

#### Example 2: Translate content with inline HTML

```bash
curl -X POST "https://yoursite.com/wp-json/wp-abilities/v1/abilities/ai/content-translation/run" \
  -u "username:application-password" \
  -H "Content-Type: application/json" \
  -d '{
    "input": {
      "content": "Read the <a href=\"https://example.com\">launch notes</a> before publishing.",
      "target_language": "es"
    }
  }'
```

The system instruction tells the model to preserve inline HTML such as links, emphasis, and code.

#### Example 3: Use the default target language

```bash
curl -X POST "https://yoursite.com/wp-json/wp-abilities/v1/abilities/ai/content-translation/run" \
  -u "username:application-password" \
  -H "Content-Type: application/json" \
  -d '{
    "input": {
      "content": "Translate this sentence using the default target language."
    }
  }'
```

When `target_language` is omitted, the ability uses `en-us`, or the first supported language if `en-us` has been removed.

#### Example 4: Using JavaScript (Fetch API)

```javascript
const response = await fetch(
    '/wp-json/wp-abilities/v1/abilities/ai/content-translation/run',
    {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': wpApiSettings.nonce, // If using cookie auth
        },
        credentials: 'include', // Include cookies for authentication
        body: JSON.stringify( {
            input: {
                content: blockContent,
                target_language: 'pt-br',
                post_id: postId,
            },
        } ),
    }
);
```

#### Example 5: Using WordPress API Fetch (in Gutenberg/Admin)

```javascript
import apiFetch from '@wordpress/api-fetch';

const translated = await apiFetch({
    path: '/wp-abilities/v1/abilities/ai/content-translation/run',
    method: 'POST',
    data: {
        input: {
            content: blockContent,
            target_language: 'pt-br',
            post_id: postId,
        },
    },
});
```

### Error Responses

The ability may return the following error codes:

- `content_not_provided` - `content` was missing or empty.
- `content_too_short` - Content has fewer than the minimum number of characters, counted excluding whitespace and after stripping HTML. Defaults to 1 character, so only content with no visible text is rejected; see [Adjusting the Minimum Content Length](#adjusting-the-minimum-content-length).
- `invalid_target_language` - `target_language` is not in the supported language list.
- `post_not_found` - A `post_id` was supplied but the post does not exist.
- `insufficient_permissions` - Caller lacks `edit_post` (with `post_id`) or `edit_posts` (without).
- `no_results` - The AI client did not return translated text.
- A WP_Error from `ensure_text_generation_supported()` if no connected provider supports text generation.

## Extending the Experiment

### Customizing Supported Languages

Use the `wpai_content_translation_languages` filter to replace or extend the target language list:

```php
add_filter( 'wpai_content_translation_languages', function ( array $languages ): array {
    $languages['sv'] = __( 'Swedish', 'my-plugin' );
    return $languages;
} );
```

The filtered list is used for the ability schema, PHP validation, and the editor language picker. The filter receives the languages saved in settings (or the defaults), and languages it adds or removes are not reflected on the settings page.

Language codes are normalized with `sanitize_key()`, and entries whose label is not a non-empty string are discarded. A filter that returns something other than an array is ignored.

### Adjusting the Minimum Content Length

The ability rejects content below a minimum character count (excluding whitespace, after stripping HTML). The default is 1 character: any visible text is worth translating, including a one-word button label or table cell. Because the shared `wpai_min_content_length` filter applies to every feature, branch on the feature ID to change it for translation alone:

```php
add_filter( 'wpai_min_content_length', function ( int $length, string $feature_id ): int {
    return 'content-translation' === $feature_id ? 20 : $length;
}, 10, 2 );
```

The same value is passed to the editor, which uses it to decide whether the **Generate Translation** button is available and which blocks to send. Raising it means short values are skipped instead of translated.

### Customizing the Prompt

The ability uses the standard prompt filters:

- `wpai_content_translation_prompt` — filters the assembled user prompt. Receives the prompt and the resolved target language name.
- `wpai_content_translation_prompt_builder` — filters the configured prompt builder before generation support is verified. Receives the builder, the prompt, and the resolved target language name.

```php
add_filter( 'wpai_content_translation_prompt_builder', function ( $builder, $prompt, $language ) {
    return $builder->using_temperature( 0.2 );
}, 10, 3 );
```

See [PROMPT_CUSTOMIZATION.md](../PROMPT_CUSTOMIZATION.md) for details.

Note that this ability deliberately does not inject the site's editorial guidelines. Translation must reproduce the source faithfully, and copy guidelines would instruct the model to restyle the text rather than translate it.

## Testing

### Manual Testing

1. **Enable the experiment:**
   - Go to `Settings -> AI`
   - Toggle **Content Translation** to enabled
   - Ensure you have valid AI credentials configured

2. **Test in the editor:**
   - Create or edit a post with enough post content to meet the minimum length
   - Open the post sidebar and click **Generate Translation**
   - Choose a target language
   - Toggle **Also translate the title** and click **Translate**
   - Verify the title updates when the toggle is enabled
   - Verify block text is replaced with translated text, including secondary rich text such as a pullquote citation, a button label, an image caption, and table cells
   - Verify the button shows progress while content is translating

3. **Test customizing languages:**
   - Go to `Settings -> AI`, turn on **Advanced settings**, and find **Available Languages** under Content Translation
   - Try adding a listed code such as `fr`; verify the "already in use" error
   - Add a language (for example `Marathi` with code `mr`), drag it to the top, remove a default such as Arabic, and save; in the editor verify **Translate to** preselects Marathi, no longer lists Arabic, and translates into Marathi
   - Click **Reset to default languages** and save; verify the default list returns

4. **Test disabled states:**
   - Disable all experiments and verify the translation UI is hidden
   - Disable only Content Translation and verify the translation UI is hidden
   - Raise the minimum with the filter above, use content shorter than it, and verify the button is disabled

5. **Test short and unsupported content:**
   - Add a one-word button (for example `Buy`) and verify it is translated
   - With the minimum raised, add a heading shorter than it (for example `FAQ`) alongside a long paragraph, then translate; verify the heading is left untouched and reported as skipped rather than failed
   - Translate a post whose only content is an excluded block type (a Code block, say); verify the "No translatable content found in the post." notice
   - Open the modal with an empty or short title; verify the informational notice appears and "Also translate the title" is disabled. Close the modal, lengthen the title, reopen it, and verify the notice is absent and the option is enabled.

6. **Test REST API:**
   - Use curl or Postman to test the REST endpoint
   - Test each supported language code
   - Verify `invalid_target_language` for an unsupported code
   - Verify `post_not_found` and permission errors when using invalid or inaccessible posts

## Notes & Considerations

### Requirements

- The experiment requires a configured AI connector/provider that supports text generation.
- Users must have `edit_post` when invoking with a `post_id`, or `edit_posts` when invoking without one.

### Content Processing

- The content sent to the model is wrapped in `<content>` tags.
- The result is sanitized with `wp_kses_post()`.
- Values below the minimum content length (1 character by default) are filtered out in the editor before any request is made, so they do not cost a request or get reported as failures. The post title is checked the same way when title translation is enabled.
- The post-level check that enables the **Generate Translation** button measures the whole post, while the minimum applies per rich text value. A long post can therefore contain individual blocks that are skipped.

### System Instruction

The system instruction guides the AI to:

- Translate into the selected target language.
- Return only the translated text.
- Avoid preamble, explanation, or commentary.
- Preserve inline HTML and the original format where possible.
- Maintain the original perspective and voice.

### Limitations

- The editor UI only translates rich text attributes. Text stored in plain-string attributes (an image's `alt` text, or a third-party block that doesn't use `RichText`) is left untouched, as are blocks in `TRANSLATION_EXCLUDED_BLOCK_TYPES`.
- Each rich text value is translated in its own request, so blocks with many values (a large table) take many requests.
- There is no batch REST endpoint; the editor performs multiple ability calls in batches of 4.
- Translations are generated in real time and are not cached.
- Failed block translations are skipped; successful blocks remain applied. Failures and length skips are reported together in a single warning notice, and the progress counter reflects blocks actually translated.
- The UI replaces the current block content directly, so users should review changes before saving.
- Each block update is its own undo step, so reverting a whole translation takes multiple undos.
