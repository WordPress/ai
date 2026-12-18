# Title Generation

## Summary

The Title Generation experiment adds AI-powered title suggestions to the WordPress post editor. It exposes a **Generate** / **Regenerate** button next to the post title and opens a modal where the suggestion can be edited before insertion. The experiment registers a WordPress Ability (`ai/title-generation`) that can be called both through the in-editor UI and directly via REST API. It is also the first built-in ability that opts into the editorial **Guidelines** service (`site`, `copy` categories), so per-site tone and brand guidance is automatically injected into every title prompt.

## At a Glance

- **Type:** Experiment (may change or be removed in any release; try it on a staging site first)
- **Runs without a user action:** No, only when you ask
- **When it runs:** When you click Generate
- **Sent to your AI provider:** Post content, current title, slug, author name, excerpt, content type, and assigned categories and tags
- **Requests and data:** One request per click

## Overview

### For End Users

When enabled, the Title Generation experiment surfaces a button next to the post title field that reads **Generate** when the title is empty and **Regenerate** when it already has text. Clicking it sends the post content to the AI and opens a modal showing the suggestion in an editable text area. Users can:

- **Edit** the suggested title inline before inserting.
- **Regenerate** to replace the current suggestion with a new one (without closing the modal).
- **Insert** to write the suggestion into the post title field.

**Key Features:**

- One-click title generation from the current post content
- Suggestions are constrained to ≤ 80 characters, plain text, no markdown or quotes
- Editable suggestion before insertion
- Regenerate without losing the modal context
- Works for any post type that supports titles
- Integrates with site Editorial Guidelines (`site`, `copy` categories) when configured

#### Set a site-wide title style

To guide the style of generated titles across your site, activate the Gutenberg plugin and enable its [Guidelines experiment](https://make.wordpress.org/ai/2026/03/23/guidelines-lands-in-gutenberg-22-7/) under **Settings > Gutenberg**.

1. Go to **Settings > Guidelines** and expand the **Copy** section.
2. Enter a rule such as "Use sentence case for English post titles." Then click **Save**.
3. Open a post with enough content, click its title field, and click **Generate** or **Regenerate**.

Title Generation includes the saved Copy guidelines in its request to the AI. The model may still return a title in a different style, so review and edit the suggestion as needed before inserting it. Title Generation also works when Gutenberg or its Guidelines experiment is disabled.

### For Developers

The experiment consists of two main components:

1. **Experiment Class** (`WordPress\AI\Experiments\Title_Generation\Title_Generation`): handles registration, asset enqueuing, and UI integration.
2. **Ability Class** (`WordPress\AI\Abilities\Title_Generation\Title_Generation`): implements the title generation logic via the WordPress Abilities API.

The ability can be called directly via REST API for automation, bulk back-fills, or custom UI integrations.

## Architecture & Implementation

### Input Schema

```php
array(
    'type'       => 'object',
    'properties' => array(
        'content' => array(
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'description'       => 'Content to generate title suggestions for.',
        ),
        'context' => array(
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'description'       => 'Additional context. Either a string of additional context, or a post ID (as a string) — when a numeric ID is supplied, the post content is fetched and used.',
        ),
    ),
)
```

### Output Schema

```php
array(
    'type'       => 'object',
    'properties' => array(
        'title' => array(
            'type'        => 'string',
            'description' => 'Generated title suggestion.',
        ),
    ),
)
```

### Permissions

- **If `context` is a numeric post ID:**
  - Verifies the post exists; returns `post_not_found` otherwise.
  - Checks `current_user_can( 'edit_post', $post_id )`.
  - Verifies the post type has `show_in_rest` enabled — otherwise the callback returns `false`.

- **If `context` is not a post ID:**
  - Checks `current_user_can( 'edit_posts' )`.

### Editorial Guidelines integration

`Title_Generation` declares:

```php
protected function guideline_categories(): array {
    return array( 'site', 'copy' );
}
```

When the `wp_knowledge` post type is registered (the Gutenberg Knowledge experiment) and published `guideline-site` / `guideline-copy` rows exist, `Abstract_Ability::get_system_instruction()` automatically prepends their content to the title-generation system prompt as `<guidelines><site-context>...</site-context><copy-guidelines>...</copy-guidelines></guidelines>`. See [Editorial Guidelines](../DEVELOPER_GUIDE.md#editorial-guidelines) in the Developer Guide for the shared Guidelines surface.

## Using the Ability via REST API

### Endpoint

```text
POST /wp-json/wp-abilities/v1/abilities/ai/title-generation/run
```

### Authentication

You can authenticate using either:

1. **Application Password** (Recommended)
2. **Cookie Authentication with Nonce**

See [TESTING_REST_API.md](../TESTING_REST_API.md) for detailed authentication instructions.

### Request Examples

#### Example 1: Generate a title from a post ID

```bash
curl -X POST "https://yoursite.com/wp-json/wp-abilities/v1/abilities/ai/title-generation/run" \
  -u "username:application-password" \
  -H "Content-Type: application/json" \
  -d '{
    "input": {
      "context": "123"
    }
  }'
```

**Response:**

```json
{ "title": "How Renewable Energy Is Reshaping the Modern Grid" }
```

#### Example 2: Generate a title from a content string

```bash
curl -X POST "https://yoursite.com/wp-json/wp-abilities/v1/abilities/ai/title-generation/run" \
  -u "username:application-password" \
  -H "Content-Type: application/json" \
  -d '{
    "input": {
      "content": "This article walks through how distributed teams can adopt asynchronous decision-making practices to reduce meeting load while preserving alignment."
    }
  }'
```

#### Example 3: Generate a title with extra hint context

```bash
curl -X POST "https://yoursite.com/wp-json/wp-abilities/v1/abilities/ai/title-generation/run" \
  -u "username:application-password" \
  -H "Content-Type: application/json" \
  -d '{
    "input": {
      "content": "Detailed walkthrough of the new caching layer.",
      "context": "Audience: senior backend engineers; tone: technical, no marketing fluff."
    }
  }'
```

#### Example 4: Using the JS helper inside the editor

```ts
import { runAbility } from '../../utils/run-ability';

const { title } = await runAbility< { title: string } >(
    'ai/title-generation',
    {
        context: String( postId ),
        content: editedContent,
    }
);
```

### Error Responses

- `post_not_found` — `context` was a numeric post ID but no such post exists.
- `content_not_provided` — Neither `content` nor a usable post `context` produced any text.
- `insufficient_capabilities` — Caller lacks `edit_post` (with a post ID) or `edit_posts` (without).
- `no_results` — The AI client did not return any text.
- A WP_Error from `ensure_text_generation_supported()` if no connected provider supports text generation.

Example:

```json
{
  "code": "content_not_provided",
  "message": "Content is required to generate title suggestions.",
  "data": { "status": 400 }
}
```

## Extending the Experiment

### Customizing the System Instruction

Edit `includes/Abilities/Title_Generation/system-instruction.php` to change the length cap, tone constraints, or output requirements.

For per-site tweaks without forking, register a `wpai_system_instruction` filter:

```php
add_filter( 'wpai_system_instruction', function ( string $instruction, string $name ): string {
    if ( 'ai/title-generation' !== $name ) {
        return $instruction;
    }
    return $instruction . "\nAvoid all-caps and exclamation marks.";
}, 10, 2 );
```

### Adjusting Editorial Guidelines

Because the ability declares `guideline_categories(): ['site', 'copy']`, publishing `wp_knowledge` rows with the slugs `guideline-site` and `guideline-copy` is enough to reshape every title generation prompt site-wide. Use `wpai_max_guideline_length` to cap how much of each category gets injected (default 5000 characters), and `wpai_use_guidelines` (`__return_false`) to disable injection on staging.

### Filtering Preferred Models

The ability uses `WordPress\AI\get_preferred_models_for_text_generation()`. Override the cross-cutting `wpai_preferred_text_models` filter:

```php
add_filter( 'wpai_preferred_text_models', function ( array $models ): array {
    return array(
        array( 'anthropic', 'claude-sonnet-4-6' ),
        array( 'openai',    'gpt-5.4-mini' ),
    );
} );
```

### Customizing Content Normalization

Content passed to the ability is run through `normalize_content()` (HTML stripped, shortcodes removed, etc.). Filter the result:

```php
add_filter( 'wpai_pre_normalize_content', function ( string $content ): string {
    // Pre-normalization tweak.
    return $content;
} );

add_filter( 'wpai_normalize_content', function ( string $content ): string {
    // Post-normalization tweak.
    return $content;
} );
```

### Adjusting Post Context

When the caller supplies a post ID, `get_post_context()` (`includes/helpers.php`) gathers post details and terms through the shared `Posts::get_post_details()` and `Posts::get_post_terms()` helpers. To shape that context, hook the corresponding filters:

```php
add_filter( 'wpai_get_post_details', function ( array $details, int $post_id, array $fields ): array {
    // Drop the slug, append computed reading time, etc.
    return $details;
}, 10, 3 );
```

## Testing

### Manual Testing

1. **Enable the experiment:**
   - Go to `Settings → AI`
   - Toggle **Title Generation** to enabled
   - Ensure you have valid AI credentials configured

2. **Test in normal editing mode (classic post editor):**
   - Create or edit a post; focus the title input
   - Verify the floating toolbar appears above the title field
   - With an empty title, click the button — it should read **Generate**
   - Verify the modal opens with a suggestion in an editable text area
   - Edit the suggestion, click **Insert**, verify the title updates
   - With a non-empty title, focus the title and click again — the button should read **Regenerate**
   - Open the modal and click **Regenerate** inside it — verify a new suggestion appears without closing the modal

3. **Test in block mode (template/site editor):**
   - Edit a template that contains a `core/post-title` block
   - Select the block and verify the toolbar appears in `BlockControls`
   - Generate, edit, and insert a suggestion as above

4. **Test with a non-title post type:**
   - Edit a post type that does not declare `title` support
   - Verify no toolbar / button appears (the asset enqueue is skipped)

5. **Test guideline injection:**
   - With published `wp_knowledge` rows slugged `guideline-site` and `guideline-copy`, verify generated titles reflect the configured tone
   - Set `add_filter( 'wpai_use_guidelines', '__return_false' )` and re-test — guidelines should no longer affect output

6. **Test REST API:**
   - Use curl or Postman to test the REST endpoint
   - Verify authentication works
   - Test with a valid post ID, with freeform content, and with both
   - Verify error handling for invalid inputs (`post_not_found`, `content_not_provided`)

## Notes & Considerations

### Requirements

- Requires valid AI credentials.
- Only runs on `post.php` and `post-new.php` admin screens.
- Only attaches when the post type supports `title` and is not an attachment.
- Users must have `edit_post` (with a `post_id` context) or `edit_posts` (without).

### Content Processing

- Content is normalized before being sent to the AI (HTML stripped, shortcodes removed).
- When a post ID is supplied as `context`, the post's title and assigned terms are appended as `<additional-context>` to help the model produce a more relevant suggestion.

### AI Model Selection

- The ability uses `get_preferred_models_for_text_generation()` to pick a model.
- Models are tried in order until one succeeds.
- Temperature is set to 0.7 for natural variation across regenerations.

### System Instruction

The system instruction guides the model to:

- Produce titles ≤ 80 characters.
- Output plain text only — no markdown, bullets, numbering, quotes, or code fences.
- Match the language of the input.
- Reflect the actual content rather than producing generic clickbait.
- Respond with **only** the title — no preamble, no closing remarks.

When the Editorial Guidelines service is configured, `<site-context>` and `<copy-guidelines>` blocks are prepended via `Abstract_Ability::get_system_instruction()`.

### Limitations

- One title per request — no batch endpoint.
- The `TitleToolbarWrapper` reaches into the editor iframe via DOM querying and a `MutationObserver`. It is resilient to late-loading editors but assumes the standard `editor-canvas` / `wp-block-editor-iframe__iframe` markup; heavily customized editors may need additional selectors.
- Suggestions are generated in real time and not cached.
- The output of the ability is sanitized with `sanitize_text_field()` and stripped of surrounding `"`/`'` characters; titles that legitimately need leading/trailing quotes will lose them.
