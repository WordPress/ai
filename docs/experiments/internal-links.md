# Internal Link Suggestions

## Summary

The Internal Link Suggestions experiment finds related published posts and pages using embeddings, then asks a text-generation model to select existing phrases from the current post as link anchors. Suggestions appear in the post editor sidebar for editors to review, accept, or dismiss. Accepting a suggestion inserts a link in the editor; saving the post keeps the change.

## At a Glance

- **Type:** Experiment
- **Runs without a user action:** Suggestions run only when you ask. After you configure an embedding model and enable the experiment, changes to eligible posts and pages are synchronized in the background.
- **When it runs:** When you click Suggest Internal Links, when you start an embedding backfill, and when eligible posts and pages change while the experiment is enabled
- **Sent to your AI provider:** The embedding provider receives post titles and content. The text-generation provider receives the current post's plain-text content, related posts' titles and URLs, the requested suggestion count, and anchor text already linked in the post.
- **Requests and data:** Each suggestion request can make an embedding request, followed by a text-generation request if related targets are found. Stored vectors are reused for unchanged published content. Backfills and subsequent content changes make additional embedding requests in the background.
- **Good to know:** The embedding model is selected separately from the text-generation model. Embedding requests may incur costs. Links require editor acceptance and are saved only when you save the post.

## Overview

### For End Users

The experiment adds a **Suggest Internal Links** button to the post settings sidebar. Each suggestion shows the proposed anchor text, the target post or page, and a context snippet. Click **Accept** to insert the link or **Dismiss** to remove the suggestion from the list.

The button requires at least 75 characters of content by default and an embedding index with at least one published post or page available for the selected model. A notice explains when setup or embedding generation is still needed. Reload the editor after generating embeddings to refresh its readiness state.

### For Developers

The experiment registers the `ai/internal-links` ability. It embeds the latest editor content, including unsaved changes, and searches the shared embedding index for related posts and pages. Up to ten eligible candidates are passed to the text-generation model for anchor selection.

## Settings and Setup

1. Connect providers that support embedding generation and text generation under `Settings → AI`. These can be the same provider or different providers.
2. Enable **Internal Link Suggestions**.
3. Choose an **Embedding provider** and **Embedding model** directly beneath the feature toggle, then click **Save**. Advanced settings do not need to be enabled.
4. Click **Generate embeddings** and confirm the request. Existing eligible published posts and pages are processed in the background.
5. Check the progress panel. You can cancel generation or use **Re-run** to resume the backfill.
6. Open or reload a post with sufficient content, then click **Suggest Internal Links** in the post settings sidebar.
7. Review each suggestion, accept or dismiss it, and save the post to keep accepted links.

Embedding selection is stored in `wpai_feature_internal-links_field_embedding` as an object with `provider` and `model` properties. It is independent of the text-generation model selection. Vectors from different embedding models are not interchangeable; after changing the embedding model, generate embeddings for that model before requesting suggestions.

The background work uses the shared embedding sync infrastructure and WP-Cron. If progress stalls, check the panel's cron and provider-error notices. See [Embeddings](embeddings.md#keeping-embeddings-in-sync) for details about synchronization and WP-CLI commands.

## Using the Ability via REST API

Send an authenticated request using an application password or cookie authentication with a nonce. The caller must be allowed to edit the specified post, and its post type must be exposed through REST. The embedding model must be configured and have indexed link targets available.

```text
POST /wp-json/wp-abilities/v1/abilities/ai/internal-links/run
```

Example request body:

```json
{
  "input": {
    "post_id": 123,
    "post_content": "<p>Use custom post types to organize support articles.</p>",
    "max_suggestions": 5,
    "excluded_anchors": []
  }
}
```

Calling the ability returns suggestions; it does not insert links or save the post. See [REST API testing](../TESTING_REST_API.md) for authentication details.

The settings screen uses these administrator-only endpoints for background generation:

```text
GET    /wp-json/ai/v1/embeddings/consumers/internal-links
POST   /wp-json/ai/v1/embeddings/consumers/internal-links/backfill
DELETE /wp-json/ai/v1/embeddings/consumers/internal-links/backfill
```

## Extending the Experiment

Use `wpai_internal_links_max_suggestions` to change the editor's requested suggestion count. Values are clamped to 1–10:

```php
add_filter( 'wpai_internal_links_max_suggestions', function () {
    return 3;
} );
```

The text-generation system instruction is defined in `includes/Abilities/Internal_Links/system-instruction.php`.

## Testing

For manual testing, follow the setup steps above, verify that the button is unavailable before embeddings exist, and test accepting and dismissing suggestions after generation. Confirm that accepted links remain after saving and that the current post, unpublished posts, and password-protected posts are not offered as targets.

Integration tests cover the ability and experiment registration:

- `tests/Integration/Includes/Abilities/Internal_LinksTest.php`
- `tests/Integration/Includes/Experiments/Internal_Links/Internal_LinksTest.php`

Editor tests are in `tests/e2e/specs/experiments/internal-links.spec.js`.

```bash
npm run test:php -- --filter Internal_LinksTest
npm run test:e2e -- internal-links
```
