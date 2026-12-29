# Alt Text Generation

## Summary

The Alt Text Generation experiment adds an AI-powered "Generate Alt Text" experience across the Image block inspector, the media modal, the Media Library attachment edit screen, and a bulk action in the Media Library list view. When enabled, editors can generate or regenerate alt text from any of these surfaces via the shared `ai/alt-text-generation` ability. The ability uses AI vision models to analyze images and produce concise, accessible alt text. Editors can review the suggestion before applying it.

## At a Glance

- **Type:** Experiment (may change or be removed in any release; try it on a staging site first)
- **Runs without a user action:** Only when Image Generation is also on: alt text is generated automatically when you import a generated image. Otherwise only when you ask
- **When it runs:** When you click Generate Alt Text or run the bulk action, and automatically when you import an image made with Image Generation
- **Sent to your AI provider:** The image, plus post content when used in the editor
- **Requests and data:** One request per image
- **Good to know:** The bulk action and the `wp ai alt-text generate` WP-CLI command save alt text directly, without a preview. The bulk action skips images identified as decorative, so their existing alt text is kept.

## Overview

### For End Users

When enabled, the Alt Text Generation experiment adds "Generate/Regenerate Alt Text" controls wherever images are edited:

- **Block editor:** In the sidebar when an Image block is selected, an "AI Alternative Text" panel appears.
  - If the image is already marked decorative, Generate Alt Text is not shown and generation is skipped.
  - Otherwise, a button generates or regenerates alt text. After generation, a textarea shows the suggestion with "Apply" and "Dismiss".
  - If AI determines the image is decorative, the panel suggests marking it decorative instead of applying alt text, with a **Mark as decorative** action that enables the core Image block setting.
- **Media modal:** When inserting or editing an image via the media library modal (block editor, classic editor, or site editor), a Generate/Regenerate button appears next to the Alt Text field. Generated text is written into the field and core saves it when the modal is closed. If the AI identifies the image as decorative, the field is left unchanged.
- **Attachment edit screen:** When editing an individual attachment (`Media → Library → Edit`), an "AI Alt Text" meta box or field provides the same Generate/Regenerate button.
- **Bulk action (Media Library list view):** In the list view of the Media Library, a "Generate Alt Text" option appears in the Bulk Actions dropdown. Select multiple images, choose the action, and click Apply. A progress notice tracks generation for each image, and query args are automatically stripped from the URL after completion to prevent re-triggering on refresh. Images the AI identifies as decorative are not updated, so their existing alt text is kept. The final notice lists their attachment IDs, separately from any failures.

**Key Features:**

- Generate or regenerate alt text from the Image block inspector, media modal, or attachment edit screen
- Bulk generate alt text for multiple images at once from the Media Library list view
- Optional context can be passed (e.g., surrounding post content) to improve relevance
- Supports both attachment IDs (media library images) and image URLs (including external and data URIs)
- Output is trimmed and cleaned up (surrounding quotes and trailing periods removed)
- Single shared ability (`ai/alt-text-generation`) usable from the UI or directly via REST API
- Skip generation on Image blocks already marked decorative
- When AI detects a decorative image, suggest enabling the core "Mark as decorative" setting instead of applying alt text

### For Developers

The experiment consists of three main parts:

1. **Experiment Class** (`WordPress\AI\Experiments\Alt_Text_Generation\Alt_Text_Generation`): Handles registration, asset enqueuing, block editor and media UI integration, attachment meta box, media modal field, and bulk action registration/handling
2. **Alt Text Generation Ability** (`WordPress\AI\Abilities\Image\Alt_Text_Generation`): Validates input, resolves image references (attachment ID or URL) to a data URI, calls the AI client with a vision model and system instruction, and returns `{ alt_text: '...', is_decorative: true|false }`
3. **Frontend:** React components for the block editor (`AltTextGeneration`, `AltTextControls`, `AltTextDisabledNotice`, and `useAltTextFocus`), plus a DOM-based script (`media.ts`) for the media sidebar and attachment edit form that uses `runAbility` (REST when `wp.abilities.executeAbility` is unavailable)

The ability can be called directly via REST API for automation, bulk processing, or custom integrations.

## Architecture & Implementation

### Key Hooks & Entry Points

- `WordPress\AI\Experiments\Alt_Text_Generation\Alt_Text_Generation::register()` wires everything when the experiment is enabled:
  - `wp_abilities_api_init` → `register_abilities()` registers the `ai/alt-text-generation` ability
  - `enqueue_block_editor_assets` → `enqueue_editor_assets()` loads the React bundle (`experiments/alt-text-generation`) and localizes `window.aiAltTextGenerationData`; also enqueues the media script when needed
  - `wp_enqueue_media` → `enqueue_media_frame_assets()` runs `maybe_enqueue_media_script()` so the media modal gets the DOM-based integration
  - `admin_enqueue_scripts` → `maybe_enqueue_media_library_assets()` enqueues the media script on `upload.php`, `media-new.php`, and when the current screen is the attachment edit screen
  - `add_meta_boxes_attachment` → `setup_attachment_meta_box()` adds an "AI Alt Text" meta box for image attachments
  - `bulk_actions-upload` → `register_bulk_action()` adds "Generate Alt Text" to the Media Library list view bulk actions dropdown (gated by `is_enabled()`)
  - `handle_bulk_actions-upload` → `handle_bulk_action()` filters selected post IDs to image attachments, checks `upload_files` capability, and redirects with `wpai_bulk_alt_text`, `wpai_attachment_ids`, and a `_wpai_bulk_nonce` signature
  - `attachment_fields_to_edit` → `add_button_to_media_modal()` adds an "AI Alt Text" field with Generate/Regenerate button to the media modal
- `src/experiments/alt-text-generation/index.tsx` uses `addFilter( 'editor.BlockEdit', 'ai/alt-text-generation', ... )` to inject `<AltTextGeneration />` into every `core/image` block when the experiment is enabled
- `src/experiments/alt-text-generation/media.ts` finds `.ai-alt-text-media-actions` and the associated textarea (e.g. `#attachment-details-two-column-alt-text`, `#attachment-details-alt-text`, or `#attachment_alt`), wires the Generate button to `runAbility( 'ai/alt-text-generation', { attachment_id } )`, and updates the textarea value and button label on success
- Ability implementation: `includes/Abilities/Image/Alt_Text_Generation.php` (extends `Abstract_Ability`) handles input sanitization, permission checks, image reference resolution (attachment or URL → data URI), and calls `wp_ai_client_prompt()->with_file()->generate_text()` using the system instruction at `includes/Abilities/Image/alt-text-system-instruction.php`

### Assets & Data Flow

1. **PHP side:**
   - `enqueue_editor_assets()` loads the script handle for `experiments/alt-text-generation` (`src/experiments/alt-text-generation/index.tsx`) and localizes `window.aiAltTextGenerationData` with:
     - `enabled`: Whether the experiment is enabled
   - `maybe_enqueue_media_script()` loads `experiments/alt-text-generation-media` (`src/experiments/alt-text-generation/media.ts`) and localizes `window.aiAltTextGenerationMediaData` with `enabled`. This runs at most once per request (when the block editor loads, when the media modal is enqueued, or on upload/media/attachment screens).
   - `maybe_enqueue_bulk_script()` loads `experiments/alt-text-generation-bulk` (`src/experiments/alt-text-generation/bulk.ts`) when `wpai_bulk_alt_text` and `wpai_attachment_ids` query args are present, `_wpai_bulk_nonce` verifies against the `wpai_bulk_alt_text` action, and the user has `upload_files` capability. Localizes `window.aiAltTextGenerationBulkData` with `attachmentIds` and `truncatedCount`.

     Enqueueing this script *is* the trigger for the generation run, so the nonce check is load-bearing rather than advisory: without it, any authenticated user who loaded an attacker-supplied `upload.php` URL would start a run that overwrites alt text on attacker-chosen attachments. Alt text has no revision history, so that overwrite is unrecoverable. The per-attachment `edit_post` checks in the ability's permission callback and in the REST media controller still bound *what* a run can touch, but they cannot tell a wanted run from an unwanted one.

2. **Block editor (React):**
   - The `editor.BlockEdit` filter wraps the Image block with a component that renders `<AltTextGeneration />` when the experiment is enabled and the block is `core/image`.
   - If `attributes.isDecorative` is set, `AltTextGeneration` renders `<AltTextDisabledNotice />` and does not call the ability. Otherwise, it renders `<AltTextControls />` and calls the ability.
   - `AltTextControls` uses `runAbility( 'ai/alt-text-generation', params )` from `src/utils/run-ability.ts`. Params include `attachment_id` or `image_url` and optionally `context`. The helper uses `wp.abilities.executeAbility` when available, otherwise `apiFetch` to `POST /wp-abilities/v1/abilities/ai/alt-text-generation/run` with `{ input: params }`.
   - On success, if `is_decorative` is true, the component shows a notice suggesting the image be marked decorative, with **Mark as decorative** and **Dismiss** actions. **Mark as decorative** sets `isDecorative: true` and clears `alt`, `caption`, `href`, `linkDestination`, `linkTarget`, and `rel` so those values are not left behind, matching core.
   - Otherwise the component shows a textarea with the generated alt text and Apply/Dismiss buttons; Apply calls `setAttributes( { alt: generatedAlt } )`.

3. **Media modal & attachment edit (DOM):**
   - The media script waits for `.ai-alt-text-media-actions` and the corresponding alt textarea (injected by the PHP meta box or `attachment_fields_to_edit`). It attaches a click handler to the Generate button, reads `data-attachment-id`, and calls `runAbility( 'ai/alt-text-generation', { attachment_id } )`. On success it sets the textarea value and dispatches `input`/`change` so core persists the value.

4. **Bulk action (DOM):**
   - `src/experiments/alt-text-generation/bulk.ts` reads `window.aiAltTextGenerationBulkData.attachmentIds`, creates a dismissible admin notice, and iterates over each ID sequentially. For each ID it calls `runAbility( 'ai/alt-text-generation', { attachment_id } )`. If the result is decorative (`is_decorative: true`), the attachment is not updated, because saving the empty `alt_text` would erase the existing alt text; the ID is tracked as decorative instead. Otherwise it updates the attachment via `apiFetch( { path: '/wp/v2/media/{id}', method: 'POST', data: { alt_text } } )`. Failed and decorative IDs are reported separately in the final notice, and only saved images count as generated. When `truncatedCount` is non-zero the script also shows a warning notice naming how many images the batch cap dropped. After processing, `window.history.replaceState()` strips the query args (including `_wpai_bulk_nonce`) from the URL to prevent re-triggering on page refresh or browser navigation.

5. **Ability execution flow:**
   - **Resolve image:** If `attachment_id` is set, load the attachment file or image URL and convert to a data URI. If `image_url` is set, accept data URIs as-is, read local upload URLs from the filesystem only when they belong to an attachment the user can edit, otherwise download the URL to a temp file and convert to a data URI.
   - **Generate:** Build a short prompt (e.g. "Generate alt text for this image." plus optional "Context: …"). Call the AI client with the system instruction from `alt-text-system-instruction.php`, the image as a file reference, and preferred vision models. Trim and strip surrounding quotes and trailing periods.
   - **Return:** `array( 'alt_text' => sanitize_text_field( $result ) )`.

### Input Schemas

#### Alt Text Generation Ability

```php
array(
    'type'       => 'object',
    'properties' => array(
        'attachment_id' => array(
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
            'description'       => 'The attachment ID of the image to generate alt text for.',
        ),
        'image_url'     => array(
            'type'              => 'string',
            'sanitize_callback' => array( $this, 'sanitize_image_reference_input' ),
            'description'       => 'URL or data URI of the image to generate alt text for. Used if attachment_id is not provided.',
        ),
        'context'       => array(
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_textarea_field',
            'description'       => 'Optional context about the image or surrounding content to improve alt text relevance.',
        ),
    ),
)
```

At least one of `attachment_id` or `image_url` must be provided.

### Output Schemas

#### Alt Text Generation Ability Output

The ability returns an object with the generated alt text:

```php
array(
    'type'       => 'object',
    'properties' => array(
        'alt_text' => array(
            'type'        => 'string',
            'description' => 'Generated alt text for the image.',
        ),
        'is_decorative' => array(
            'type'        => 'boolean',
            'description' => 'Whether the image was determined to be decorative',
        ),
    ),
)
```

### Permissions

- **With `attachment_id`:** User must be able to edit the attachment (`current_user_can( 'edit_post', $attachment_id )`). If the attachment is not found, returns an error.
- **With `image_url` only:** User must have `upload_files` capability. An uploads URL is read from disk only when it belongs to an attachment the user can edit; any other URL is fetched over HTTP, so web server access rules still apply.

## Using the Abilities via REST API

The alt text generation ability can be called directly via REST API for automation, bulk processing, or custom integrations.

### Endpoints

```text
POST /wp-json/wp-abilities/v1/abilities/ai/alt-text-generation/run
```

### Authentication

You can authenticate using either:

1. **Application Password** (Recommended)
2. **Cookie Authentication with Nonce**

See [TESTING_REST_API.md](../TESTING_REST_API.md) for detailed authentication instructions.

### Request Examples

#### Example 1: Generate Alt Text by Attachment ID

```bash
curl -X POST "https://yoursite.com/wp-json/wp-abilities/v1/abilities/ai/alt-text-generation/run" \
  -u "username:application-password" \
  -H "Content-Type: application/json" \
  -d '{
    "input": {
      "attachment_id": 123
    }
  }'
```

**Response:**

```json
{
  "alt_text": "A red bicycle leaning against a wooden fence in a sunny park",
  "is_decorative": false
}
```

#### Example 2: Generate Alt Text by Image URL with Context

```bash
curl -X POST "https://yoursite.com/wp-json/wp-abilities/v1/abilities/ai/alt-text-generation/run" \
  -u "username:application-password" \
  -H "Content-Type: application/json" \
  -d '{
    "input": {
      "image_url": "https://yoursite.com/wp-content/uploads/2025/01/hero-image.jpg",
      "context": "This image appears in the hero section of our homepage, above the main headline."
    }
  }'
```

**Response:**

```json
{
  "alt_text": "Hero image of a team collaborating in a modern office",
  "is_decorative": false
}
```

#### Example 3: Using WordPress API Fetch (in Gutenberg/Admin)

```javascript
import apiFetch from '@wordpress/api-fetch';

async function generateAltText(attachmentId, imageUrl, context) {
  const input = {};
  if (attachmentId) input.attachment_id = attachmentId;
  else if (imageUrl) input.image_url = imageUrl;
  else throw new Error('attachment_id or image_url required');

  if (context) input.context = context;

  const result = await apiFetch({
    path: '/wp-abilities/v1/abilities/ai/alt-text-generation/run',
    method: 'POST',
    data: { input },
  });

  return result.alt_text;
}

// Usage
generateAltText(123).then((alt) => console.log('Generated alt:', alt));
```

### Error Responses

The ability may return the following error codes:

- `no_image_provided`: Neither `attachment_id` nor `image_url` was provided
- `invalid_attachment`: The given attachment ID was not found or is not an attachment
- `not_an_image`: The attachment is not an image
- `image_url_not_found`: Could not retrieve image URL from attachment
- `file_read_error`: Could not read the downloaded or local image file
- `no_results`: The AI client did not return any alt text
- `attachment_not_found`: (Permission check) Attachment not found when checking capabilities
- `insufficient_capabilities`: User cannot edit the given attachment, or (for URL-only requests) user does not have `upload_files`

Example error response:

```json
{
  "code": "no_image_provided",
  "message": "Either attachment_id or image_url must be provided.",
  "data": {
    "status": 400
  }
}
```

## Extending the Experiment

### Customizing the Alt Text System Instruction

The system instruction that guides alt text generation can be customized by modifying:

```text
includes/Abilities/Image/alt-text-system-instruction.php
```

This instruction defines how the AI should generate alt text (e.g., concise, descriptive, under 125 characters, no "Image of…" prefix, plain text only). You can change tone, length guidance, or rules for decorative images.

### Adjusting the Bulk Batch Cap

A bulk run costs one billed model call per image, so `maybe_enqueue_bulk_script()` caps how many IDs it will process in a single request. The default is 100; anything beyond the cap is dropped and reported to the user in an admin notice.

```php
add_filter( 'wpai_bulk_action_max_items', function ( int $max_items, string $feature_id ): int {
    return 'alt-text-generation' === $feature_id ? 25 : $max_items;
}, 10, 2 );
```

Values below 1 are clamped to 1. The same filter governs the bulk summarization and comment moderation caps, so check `$feature_id` when you only mean to change one.

### Adding Custom UI Elements

- **Block editor:** Edit `src/experiments/alt-text-generation/components/AltTextControls.tsx` to change labels, layout, or add context input. The block filter is in `src/experiments/alt-text-generation/index.tsx`.
- **Media modal / attachment edit:** The PHP experiment adds the button via `add_button_to_media_modal()` and `setup_attachment_meta_box()`; the behavior is implemented in `src/experiments/alt-text-generation/media.ts`. Adjust the selectors or class names in both PHP and `media.ts` if you change the markup.

## Testing

### Manual Testing

1. **Enable the experiment:**
   - Go to `Settings → AI`
   - Enable **Alt Text Generation**

2. **Block editor:**
   - Open the block editor for a post, insert or select an Image block (uploaded image or external URL)
   - In the sidebar, open the "AI Alternative Text" panel
   - Click **Generate Alt Text** (or **Regenerate Alt Text** if alt is already set). Confirm a spinner and then a textarea with generated text appear
   - Click **Apply** and verify the block’s alt attribute and sidebar Alt Text field update
   - Test an error path (e.g., remove the image URL) and confirm an error notice is shown

3. **Media modal:**
   - Open the media modal (Insert Media, block editor image picker, etc.), select an image
   - In the sidebar, find the Alt Text field and the **Generate Alt Text** (or **Regenerate**) button
   - Generate, confirm the textarea updates, then close the modal and verify the alt text is saved

4. **Attachment edit screen:**
   - Go to `Media → Library`, open an image, then edit the attachment
   - Locate the "AI Alt Text" meta box or field and the Generate/Regenerate button
   - Generate, confirm the Alternative Text field updates, then update the attachment and verify the value is saved

5. **Bulk action:**
   - Go to `Media → Library` and switch to list view
   - Select multiple images using the checkboxes
   - Choose "Generate Alt Text" from the Bulk Actions dropdown and click Apply
   - Confirm a progress notice appears ("Generating alt text: 0 / N…") and updates as each image is processed
   - After completion, verify the notice shows the final count and that the URL no longer contains `wpai_bulk_alt_text`, `wpai_attachment_ids`, or `_wpai_bulk_nonce` query args
   - If an image is identified as decorative, confirm its existing alt text is unchanged and the notice lists it as decorative with its attachment ID
   - Hand-editing those query args onto an `upload.php` URL (or following such a URL from another site) must *not* start a run, since the nonce will not verify
   - Refresh the page and confirm generation does not re-trigger

6. **REST API:**
   - Use curl or Postman to call `POST /wp-json/wp-abilities/v1/abilities/ai/alt-text-generation/run` with `input.attachment_id` or `input.image_url`
   - Verify authentication, success response shape, and error codes for invalid or unauthorized requests

### Automated Testing

Unit and integration tests are located in:

- `tests/Integration/Includes/Abilities/Alt_Text_GenerationTest.php`
- `tests/Integration/Includes/Experiments/Alt_Text_Generation/Alt_Text_GenerationTest.php`

E2E tests are located in:

- `tests/e2e/specs/experiments/alt-text-generation.spec.js` (single image generation and bulk action coverage)

Run tests with:

```bash
npm run test:php
npm run test:e2e
```

## Notes & Considerations

### Requirements

- The experiment requires valid AI credentials and vision-capable models (configured via `get_preferred_vision_models()`).
- Users need `edit_post` for the specific attachment when using `attachment_id`, or `upload_files` when using only `image_url`.
- The experiment is only active when the experiment option (`wpai_feature_alt-text-generation_enabled`) is enabled. Use the filter `wpai_feature_alt-text-generation_enabled` to override.

### Performance

- Each request sends the image (as a data URI) to the AI provider. Large images are not resized before sending; consider attachment size and provider limits.
- The UI shows a loading state while the ability runs. Timeouts follow the default AI client behavior.

### Accessibility

- The system instruction guides the AI to keep alt text concise (under 125 characters when possible) but no hard truncation is applied, so longer descriptions are preserved in full.
- The system instruction directs the model to avoid "Image of…" prefixes, to describe content objectively, and to return an empty string for decorative images.

### Limitations

- The bulk action processes images sequentially (one API call per image); there is no parallel batch API.
- Output is plain text only; no structured fields or language selection in the default ability.
- Media modal and attachment edit UI depend on DOM selectors (e.g. `#attachment_alt`, `.ai-alt-text-media-actions`); custom themes or plugins that change these may require adjustments.

### Security Considerations

- Input is sanitized (e.g. `absint`, `esc_url_raw`, `sanitize_textarea_field`; data URIs allowed for `image_url`).
- Permission checks run before processing; attachment edit permission is required when using `attachment_id`.
- Remote URLs are fetched server-side; ensure your environment allows outbound HTTP for external image URLs if used.
