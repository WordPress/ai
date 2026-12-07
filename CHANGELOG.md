# Changelog

All notable changes to this project will be documented in this file, per [the Keep a Changelog standard](http://keepachangelog.com/), and will adhere to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased] - TBD

## [1.6.0] - 2026-12-07
### Added
- New Experiment: Content Gap Suggestions, that adds a dashboard widget that surfaces AI-generated post topic ideas from anonymized site search patterns (via Jetpack Stats), with a draft-only workflow requiring human review before publishing ([#929](https://github.com/WordPress/ai/pull/929)).
- New Experiment: AI Workspace. A dedicated **Workspace** admin screen where you can hold a multi-step conversation about your own site. The assistant searches and reads your content under your own capabilities, answers questions about the site, links the admin screen for a task, and writes nothing until you approve a proposal showing the exact values that will be written: new drafts and templates, or changes to a post's title, excerpt or content, or to the site title and tagline. Chats are saved until you delete them, and can be renamed and archived. Administrators only by default; its access controls can open it to other roles or users ([#282](https://github.com/WordPress/ai/issues/282), [#1287](https://github.com/WordPress/ai/issues/1287), [#1004](https://github.com/WordPress/ai/pull/1004)).
- New abilities used by the Workspace and registered through it, so its access controls apply: `ai/search-content` (full-text search returning excerpts), `ai/read-content-bodies` (up to five posts by ID), `ai/get-site-info` (site details without admin email, database or plugin list) and `ai/find-admin-screens` (links to matching admin screens the user can open, filterable through `wpai_admin_screens`). They are also available over REST and MCP ([#1004](https://github.com/WordPress/ai/pull/1004)).
- With AI Workspace on, the Command Palette suggests admin screens with AI when a search finds nothing, and offers "Ask in AI Workspace: `<search>`" to carry the question into the Workspace, unsent ([#1250](https://github.com/WordPress/ai/pull/1250), [#1004](https://github.com/WordPress/ai/pull/1004)).
- An "Open in AI Workspace" item in the block editor's Options menu opens the Workspace with the current post as context ([#1004](https://github.com/WordPress/ai/pull/1004)).
- An assistant question can be dismissed without a model request ([#1004](https://github.com/WordPress/ai/pull/1004)).
- Workspace tool calls and proposal events are recorded in the AI Request Log under a new `agent` type, with a `denied` status. No row records post content or option values ([#1004](https://github.com/WordPress/ai/pull/1004)).
- Saved Workspace chats are included in personal data export and erasure ([#1004](https://github.com/WordPress/ai/pull/1004)).
- The Abilities Explorer shows which abilities the AI Workspace uses, with the description it is given, and lets a site owner remove or restore one ([#1003](https://github.com/WordPress/ai/issues/1003), [#1004](https://github.com/WordPress/ai/pull/1004)).
- New filter, `wpai_c2pa_public_verify_url`, that lets sites with publicly reachable uploads pre-fill the Content Authenticity Initiative verify tool with an image's URL from the Content Verification experiment. Private media, and media attached to draft, private or password-protected posts, is never pre-filled ([#1162](https://github.com/WordPress/ai/pull/1162)).
- In Content Verification, record the claim generator, digital source type and action history from an image's active C2PA manifest. These are unverified claims read from the file ([#1178](https://github.com/WordPress/ai/pull/1178)).
- Name other active Markdown-serving plugins in the Markdown Feeds experiment description ([#1238](https://github.com/WordPress/ai/pull/1238)).
- Similarity matching (embeddings) mode for Content Classification, which suggests existing tags and categories by comparing the post against pre-generated term embeddings. When enabled, you'll be prompted to generate embeddings for all existing terms so those can be used for matching ([#1252](https://github.com/WordPress/ai/pull/1252)).
- Surface enabled AI experiments on the Available Tools screen ([#1278](https://github.com/WordPress/ai/pull/1278)).
- Role and user based access controls for features and experiments ([#1297](https://github.com/WordPress/ai/pull/1297)).
- A Get started guide on Settings > AI that walks new sites through connecting a provider, choosing use cases and trying a tool ([#1365](https://github.com/WordPress/ai/pull/1365)).
- New setting that when turned on, allows comments to be checked for sentiment and toxicity prior to being submitted, giving users feedback quicker ([#1392](https://github.com/WordPress/ai/pull/1392)).
- Support The SEO Framework plugin in the Meta Description Generation feature ([#1425](https://github.com/WordPress/ai/pull/1425)).

### Changed
- The plugin's copies of the `core/settings-get`, `core/users-query` and `core/content-query` abilities are only registered when WordPress does not provide them ([#1251](https://github.com/WordPress/ai/pull/1251)).
- The WordPress.org Live Preview runs on PHP 8.3 ([#1259](https://github.com/WordPress/ai/pull/1259)).
- The core-facing abilities are now provided by the `wordpress/abilities` package and registered through its Registrar when the Custom Abilities experiment is enabled. Core's own copies take precedence on WordPress 7.2+. **Breaking change**: the `wpai_gated_abilities` filter can no longer remove or replace core-facing package abilities (additions still work). Use `wpai_register_wordpress_abilities` to skip the entire package registration ([#1333](https://github.com/WordPress/ai/pull/1333)).
- Use `gpt-image-2.6-flare` as our default OpenAI image generation model ([#1339](https://github.com/WordPress/ai/pull/1339)).
- Pull in the latest version of the Secrets API. These changes now require the `WP_SECRETS_KEY` constant be set ([#1362](https://github.com/WordPress/ai/pull/1362)).
- Keep the stored key when the Secrets API does not store a new one ([#1378](https://github.com/WordPress/ai/pull/1378)).
- The `link` output of `core/content-query` declares the `uri` format ([#1381](https://github.com/WordPress/ai/pull/1381)).
- Deleting the plugin now removes the Text to Speech post meta ([#1385](https://github.com/WordPress/ai/pull/1385)).
- The manual suggestion shortcut for Type-ahead is now Ctrl + Option + G on macOS and Shift + Alt + G on Windows and Linux ([#1395](https://github.com/WordPress/ai/pull/1395)).

### Removed
- The deprecated `ai/get-post-terms` ability. Use the `core/content-query` with `where.ids` instead ([#1349](https://github.com/WordPress/ai/pull/1349)).
- The `ai_experiments_*` hooks, deprecated since 0.6.0. Use their `wpai_*` replacements ([#1350](https://github.com/WordPress/ai/pull/1350)).
- `AI_Service` class and `get_ai_service()` helper, deprecated since 1.3.0. Use `wp_ai_client_prompt()` instead ([#1351](https://github.com/WordPress/ai/pull/1351)).
- The redirect from the old `admin.php?page=ai` settings URL. Ensure you access the settings page at `options-general.php?page=ai-wp-admin` ([#1352](https://github.com/WordPress/ai/pull/1352)).
- The deprecated `wpai_summarization_min_content_length` filter (use `wpai_min_content_length`) and the unused `wpai_meta_description_result_temperature` filter ([#1353](https://github.com/WordPress/ai/pull/1353)).

### Fixed
- Editorial Notes and Updates now support multiple comments/notes per block ([#1222](https://github.com/WordPress/ai/pull/1222)).
- An array `output_format` query arg no longer triggers a PHP warning in a markdown feed request ([#1232](https://github.com/WordPress/ai/pull/1232)).
- Retrying the embedding sync now releases content held by a pause on a model the site no longer uses ([#1242](https://github.com/WordPress/ai/pull/1242)).
- The generate excerpt buttons show again in the WordPress 7.2 post inspector ([#1244](https://github.com/WordPress/ai/pull/1244)).
- Text to Speech generation failing on Windows because the temporary audio file path was stored with its directory separators stripped ([#1256](https://github.com/WordPress/ai/pull/1256)).
- Leave the "Protected:" and "Private:" title prefixes out of Text to Speech audio and its attachment title ([#1265](https://github.com/WordPress/ai/pull/1265)).
- Keep the Text to Speech player label out of excerpts generated from the post content ([#1267](https://github.com/WordPress/ai/pull/1267)).
- Keep text colors set with the Highlight format when translating content ([#1269](https://github.com/WordPress/ai/pull/1269)).
- Keep percentages such as %50 in generated text ([#1273](https://github.com/WordPress/ai/pull/1273)).
- Suggest Reply button now shows a complete focus outline, and Tab stays within the open tone dropdown ([#1277](https://github.com/WordPress/ai/pull/1277)).
- Keep text colors set with the Highlight format when resizing content ([#1282](https://github.com/WordPress/ai/pull/1282)).
- Show the Text to Speech audio title in the Media Library without HTML character references ([#1284](https://github.com/WordPress/ai/pull/1284)).
- Show and apply non-Latin slug suggestions as written instead of percent-encoded ([#1286](https://github.com/WordPress/ai/pull/1286)).
- Split Text to Speech audio at sentence ends in Hindi, Urdu, Arabic, Chinese and Japanese, and between words in long sentences ([#1292](https://github.com/WordPress/ai/pull/1292)).
- Removed duplicate Description column and missing SlotFillProvider warning in Abilities Explorer ([#1295](https://github.com/WordPress/ai/pull/1295)).
- Explicitly set an ability category on each of our abilities to satisfy a new check in WordPress Core ([#1311](https://github.com/WordPress/ai/pull/1311)).
- Keep the words of adjacent elements, like table cells or a quote and its citation, apart in the text sent to AI features ([#1320](https://github.com/WordPress/ai/pull/1320)).
- Bulk Generate Summary works for custom post types without a `rest_base` or with a custom REST namespace ([#1323](https://github.com/WordPress/ai/pull/1323)).
- Excerpt Generation no longer clears the excerpt when the model returns no text ([#1325](https://github.com/WordPress/ai/pull/1325)).
- Content Classification marks existing terms as existing and drops duplicate suggestions when new terms are allowed ([#1327](https://github.com/WordPress/ai/pull/1327)).
- Content Gap Suggestions keep percentages such as %50 in the suggested outline ([#1329](https://github.com/WordPress/ai/pull/1329)).
- Generated meta descriptions are now saved when Rank Math is active ([#1330](https://github.com/WordPress/ai/pull/1330)).
- The "Apply Editorial Updates" button being hidden, and refinement finding no blocks, when "Show template" mode is enabled in the block editor ([#1340](https://github.com/WordPress/ai/pull/1340)).
- Keep links and inline formatting when applying Editorial Updates ([#1344](https://github.com/WordPress/ai/pull/1344)).
- On Multisite, the MCP Access experiment no longer installs the MCP Adapter plugin automatically; a network administrator installs it instead ([#1348](https://github.com/WordPress/ai/pull/1348)).
- Alt Text Generation reads an image URL from the server's disk only when it belongs to an attachment the user can edit ([#1354](https://github.com/WordPress/ai/pull/1354)).
- Keep Text to Speech audio for unpublished posts out of the Media Library for users who can't read those posts ([#1355](https://github.com/WordPress/ai/pull/1355)).
- Skip blocks that are removed, replaced, or edited mid-request in Editorial Notes and Editorial Updates ([#1358](https://github.com/WordPress/ai/pull/1358)).
- Content Classification no longer drops a term when several suggestions are accepted in quick succession ([#1360](https://github.com/WordPress/ai/pull/1360)).
- Key Encryption now recovers API keys stored without a `WP_SECRETS_KEY`, which the Secrets API now requires, and warns when the key is missing ([#1362](https://github.com/WordPress/ai/pull/1362)).
- Maintain keyboard focus while navigating through Text To Speech panel ([#1367](https://github.com/WordPress/ai/pull/1367)).
- The bulk Alt Text Generation action no longer erases existing alt text when an image is identified as decorative ([#1368](https://github.com/WordPress/ai/pull/1368)).
- Use proper replacement in a `sprintf` call ([#1372](https://github.com/WordPress/ai/pull/1372)).
- One click on the alt text Generate button in the media modal could send several requests ([#1375](https://github.com/WordPress/ai/pull/1375)).
- Make the AI buttons in the Post sidebar fill the row when the sidebar is wide ([#1376](https://github.com/WordPress/ai/pull/1376)).
- The `slugs` and `usernames` filters of `core/users-query` reject an empty string ([#1380](https://github.com/WordPress/ai/pull/1380)).
- Only run Type-ahead on supported blocks, so nested paragraphs send one request and other blocks no longer insert hidden suggestions ([#1388](https://github.com/WordPress/ai/pull/1388)).
- Ensure status labels in the AI Request Logs are translatable ([#1389](https://github.com/WordPress/ai/pull/1389)).
- A failed Block Container Label Generation request no longer stops the bulk run; the remaining blocks are still labeled and the failures are reported ([#1391](https://github.com/WordPress/ai/pull/1391)).
- Keep keyboard focus on the "Save changes" button after saving in the MCP Access screen ([#1398](https://github.com/WordPress/ai/pull/1398)).
- Extend the API key revalidation timeout when the settings REST route is requested with different casing ([#1400](https://github.com/WordPress/ai/pull/1400)).
- Type-ahead no longer adds a space before suggestions in Japanese, Chinese, Thai and other languages written without spaces ([#1405](https://github.com/WordPress/ai/pull/1405)).
- Keep keyboard focus on the alt text Generate button while alt text is being generated ([#1407](https://github.com/WordPress/ai/pull/1407)).
- Announce the Media Library bulk alt text notices and result to screen readers ([#1408](https://github.com/WordPress/ai/pull/1408)).
- A whitespace-only slug or username in `core/users-query` fails as an invalid filter instead of returning an empty list ([#1421](https://github.com/WordPress/ai/pull/1421)).
- WordPress admin notices now appear below the AI Request Logs header ([#1427](https://github.com/WordPress/ai/pull/1427)).
- Show the Alt Text Generation button in Gutenberg's Media Editor modal and route ([#1433](https://github.com/WordPress/ai/pull/1433)).
- Title Generation toolbar not shown after switching to the Code editor and back ([#1444](https://github.com/WordPress/ai/pull/1444)).
- Excerpt Generation, Slug Generation, Type-ahead Text and the Editorial Updates "Review in Revisions" action in the block editor on WordPress 7.2 ([#1453](https://github.com/WordPress/ai/pull/1453)).
- Type-ahead not working while the List View is open ([#1455](https://github.com/WordPress/ai/pull/1455)).
- Use the `--wpds-color-foreground-*` design token on WordPress 7.1+, and add a fallback for the excerpt placeholder color ([#1461](https://github.com/WordPress/ai/pull/1461)).
- Show alt text generation errors inline in the experimental Media Editor ([#1480](https://github.com/WordPress/ai/pull/1480)).
- Prevent `Undefined array key` warning in `AI_Request_Log_Repository` when filtering by `operation` with a leading comma ([#1487](https://github.com/WordPress/ai/pull/1487)).
- Fatal error when activating a plugin with WP-CLI 2.8 or older while the AI plugin is active ([#1495](https://github.com/WordPress/ai/pull/1495)).
- Block Container Label Generation now works when "Show template" is enabled ([#1500](https://github.com/WordPress/ai/pull/1500)).

### Security
- The `core/content-query` ability no longer reveals an author through their posts in a post type that is not publicly viewable ([#1310](https://github.com/WordPress/ai/pull/1310)).
- Resolved GHSA-6g2v-547r-c67c ([GHSA-6g2v-547r-c67c](https://github.com/WordPress/ai/security/advisories/GHSA-6g2v-547r-c67c)).
- Resolved GHSA-hhjm-xmvv-463f ([GHSA-hhjm-xmvv-463f](https://github.com/WordPress/ai/security/advisories/GHSA-hhjm-xmvv-463f)).

### Developer
- Add Repo Automator workflow file ([#765](https://github.com/WordPress/ai/pull/765)).
- New filters: `wpai_workspace_tool_candidates`, `wpai_workspace_max_rounds`, `wpai_workspace_replay_messages`, `wpai_workspace_max_output_tokens`, `wpai_workspace_request_timeout`, `wpai_workspace_system_instruction`, `wpai_workspace_stream_emitter`, `wpai_has_function_calling_support`, `wpai_workspace_write_proposals_enabled`, `wpai_workspace_proposal_kinds`, `wpai_workspace_withheld_abilities` and `wpai_admin_screens` ([#1004](https://github.com/WordPress/ai/pull/1004)).
- New `wpai_agent_event` action, fired for every Workspace agent event ([#1004](https://github.com/WordPress/ai/pull/1004)).
- Declaration-based tool admission is off until [#354](https://github.com/WordPress/ai/issues/354); `wpai_workspace_tool_admission_enabled` or the `WPAI_WORKSPACE_TOOL_ADMISSION` constant turns it on to try it ([#1004](https://github.com/WordPress/ai/pull/1004)).
- The Workspace's own abilities (`ai/propose-*`, `ai/ask-user`) are not exposed over REST or MCP and refuse to run outside a Workspace turn ([#1004](https://github.com/WordPress/ai/pull/1004)).
- Add an `AGENTS.example.md` file and update docblock guidance ([#1195](https://github.com/WordPress/ai/pull/1195)).
- Updated `block-container-label-generation` E2E selectors to use Playwright user-facing attributes ([#1258](https://github.com/WordPress/ai/pull/1258)).
- Remove the `showdown` dependency ([#1271](https://github.com/WordPress/ai/pull/1271)).
- Updated `suggest-reply` E2E selectors to use Playwright user-facing attributes ([#1272](https://github.com/WordPress/ai/pull/1272)).
- Keep the ability registration tests independent of other tests ([#1275](https://github.com/WordPress/ai/pull/1275)).
- Updated `mcp-access` E2E selectors to use Playwright user-facing attributes ([#1279](https://github.com/WordPress/ai/pull/1279)).
- Fix typos and documentation issues in C2PA Monitor docs ([#1290](https://github.com/WordPress/ai/pull/1290)).
- Updated `ai-request-logging` E2E selectors to use Playwright user-facing attributes ([#1293](https://github.com/WordPress/ai/pull/1293)).
- Updated `no-provider-degradation` E2E selectors to use Playwright user-facing attributes ([#1312](https://github.com/WordPress/ai/pull/1312)).
- Updated Content Translation, Text to Speech, and WebMCP E2E tests to use user-facing locators ([#1313](https://github.com/WordPress/ai/pull/1313)).
- Update our test to use `prepare_input` instead of `coerce_input` ([#1343](https://github.com/WordPress/ai/pull/1343)).
- Add an E2E test that checks the "Apply Editorial Updates" button shows and refines post blocks when "Show template" is enabled ([#1347](https://github.com/WordPress/ai/pull/1347)).
- Fix JS lint warnings flagged by `eslint-plugin-jsdoc` ([#1357](https://github.com/WordPress/ai/pull/1357)).
- Updated Content Summarization and Bulk Content Summarization E2E tests to use user-facing locators ([#1361](https://github.com/WordPress/ai/pull/1361)).
- New `wpai_onboarding_use_cases` filter for the use cases offered by the Get started guide ([#1365](https://github.com/WordPress/ai/pull/1365)).
- Updated Content Resizing and Slug Generation E2E tests to use user-facing locators ([#1383](https://github.com/WordPress/ai/pull/1383)).
- Type the Content Resizing ability request with `ContentResizingAbilityInput`, which was previously unused ([#1396](https://github.com/WordPress/ai/pull/1396)).
- Updated Connector Approval E2E tests to use user-facing locators ([#1403](https://github.com/WordPress/ai/pull/1403)).
- Add sample content from "Milestones: The Story of WordPress" to the WordPress.org Live Preview and PR Playground previews ([#1406](https://github.com/WordPress/ai/pull/1406)).
- Updated Comment Moderation E2E tests to use user-facing locators ([#1409](https://github.com/WordPress/ai/pull/1409)).
- Updated Image Generation E2E to use user-facing attributes ([#1410](https://github.com/WordPress/ai/pull/1410)).
- Updated Meta Description E2E tests to use user-facing locators ([#1420](https://github.com/WordPress/ai/pull/1420)).
- Updated Image Editing E2E to use user-facing attributes ([#1426](https://github.com/WordPress/ai/pull/1426)).
- Updated Editorial Notes and Editorial Updates E2E tests to use user-facing locators ([#1431](https://github.com/WordPress/ai/pull/1431)).
- Updated Admin Navigation, Connectors, and Dashboard E2E tests to use user-facing locators ([#1435](https://github.com/WordPress/ai/pull/1435)).
- Updated Abilities Explorer E2E tests to use user-facing locators ([#1436](https://github.com/WordPress/ai/pull/1436)).
- Updated Content Gap Suggestions and Settings Import/Export E2E tests to use user-facing locators ([#1437](https://github.com/WordPress/ai/pull/1437)).
- Updated shared E2E helpers to use user-facing locators where appropriate ([#1438](https://github.com/WordPress/ai/pull/1438)).
- Fix new PHPStan errors flagged after updating `php-stubs/wp-cli-stubs` ([#1440](https://github.com/WordPress/ai/pull/1440)).
- Updated Settings E2E tests to use user-facing locators where appropriate ([#1445](https://github.com/WordPress/ai/pull/1445)).
- Update Dependabot config to handle bundled and extracted `@wordpress/*` packages ([#1456](https://github.com/WordPress/ai/pull/1456)).
- Lock `@wordpress/*` production NPM deps to wp-7.0 versions, and upgrade others to latest SemVer-compatible versions ([#1457](https://github.com/WordPress/ai/pull/1457)).
- Lock `@wordpress/*` production NPM deps to wp-7.0 versions, and upgrade to Typescript v6.x ([#1458](https://github.com/WordPress/ai/pull/1458)).
- Bump `wp-prettier` to ^3.9.6 and format existing files ([#1462](https://github.com/WordPress/ai/pull/1462)).
- Update Composer dev-deps to latest compatible versions ([#1463](https://github.com/WordPress/ai/pull/1463)).
- Updated Alt Text Generation E2E tests to use user-facing locators ([#1465](https://github.com/WordPress/ai/pull/1465)).
- Remediate various PHPStan errors ([#1467](https://github.com/WordPress/ai/pull/1467)).
- Run Plugin Check against the packaged plugin, fixing CI failures caused by the WP-CLI 3.0 memory limit change ([#1471](https://github.com/WordPress/ai/pull/1471)).
- Updated the Excerpt Generation E2E summary check to use user-facing locators ([#1474](https://github.com/WordPress/ai/pull/1474)).
- Bump `actions/dependency-review-action` from 5.0.0 to 5.0.1 ([#1441](https://github.com/WordPress/ai/pull/1441)).
- Bump `concurrently` from 10.0.6 to 10.0.7 ([#1397](https://github.com/WordPress/ai/pull/1397)).
- Bump `cross-spawn` from 7.0.6 to 7.1.2 ([#1454](https://github.com/WordPress/ai/pull/1454)).
- Bump `fast-uri` from 3.1.8 to 3.1.9 ([#1262](https://github.com/WordPress/ai/pull/1262)).
- Bump `fast-xml-parser` from 5.10.1 to 5.12.0 ([#1356](https://github.com/WordPress/ai/pull/1356)).
- Bump `follow-redirects` from 1.16.0 to 1.16.2 ([#1263](https://github.com/WordPress/ai/pull/1263)).
- Bump `php-stubs/wp-cli-stubs` from 2.12.0 to 2.12.0.1 ([#1440](https://github.com/WordPress/ai/pull/1440)).
- Bump `phpcompatibility/phpcompatibility-wp` from 3.0.0-alpha2 to 3.0.0-alpha3 ([#1401](https://github.com/WordPress/ai/pull/1401)).
- Bump `phpstan/php-8-stubs` from 0.4.43 to 0.4.47 ([#1308](https://github.com/WordPress/ai/pull/1308), [#1439](https://github.com/WordPress/ai/pull/1439), [#1463](https://github.com/WordPress/ai/pull/1463)).
- Bump `phpstan/phpstan` from 2.3.1 to 2.3.7 ([#1308](https://github.com/WordPress/ai/pull/1308), [#1369](https://github.com/WordPress/ai/pull/1369), [#1411](https://github.com/WordPress/ai/pull/1411)).
- Bump `phpstan/phpstan-phpunit` from 2.1.1 to 2.1.6 ([#1411](https://github.com/WordPress/ai/pull/1411), [#1463](https://github.com/WordPress/ai/pull/1463)).
- Bump `@playwright/test` from 1.64.1 to 1.65.1 ([#1377](https://github.com/WordPress/ai/pull/1377), [#1442](https://github.com/WordPress/ai/pull/1442)).
- Bump `postcss-selector-parser` from 7.1.4 to 7.1.7 and from 6.1.4 to 6.1.5 ([#1261](https://github.com/WordPress/ai/pull/1261)).
- Bump `seroval` from 1.6.9 to 1.7.7 ([#1260](https://github.com/WordPress/ai/pull/1260)).
- Bump `softprops/action-gh-release` from 3.0.3 to 3.0.4 ([#1370](https://github.com/WordPress/ai/pull/1370)).
- Bump `@types/node` from 24.19.4 to 26.6.11 ([#1472](https://github.com/WordPress/ai/pull/1472), [#1481](https://github.com/WordPress/ai/pull/1481)).
- Bump `vite` from 8.3.5 to 8.4.0 ([#1481](https://github.com/WordPress/ai/pull/1481)).
- Bump `vitest` from 5.1.0 to 5.1.2 ([#1481](https://github.com/WordPress/ai/pull/1481)).
- Bump `@wordpress/admin-ui` from 2.12.0 to 3.2.0 ([#1393](https://github.com/WordPress/ai/pull/1393), [#1443](https://github.com/WordPress/ai/pull/1443)).
- Bump `@wordpress/build` from 0.25.0 to 0.28.0 ([#1248](https://github.com/WordPress/ai/pull/1248), [#1377](https://github.com/WordPress/ai/pull/1377), [#1442](https://github.com/WordPress/ai/pull/1442)).
- Bump `@wordpress/dataviews` from 19.0.0 to 22.1.0 ([#1393](https://github.com/WordPress/ai/pull/1393), [#1443](https://github.com/WordPress/ai/pull/1443)).
- Bump `@wordpress/e2e-test-utils-playwright` from 2.1.0 to 3.3.0 ([#1373](https://github.com/WordPress/ai/pull/1373), [#1377](https://github.com/WordPress/ai/pull/1377), [#1442](https://github.com/WordPress/ai/pull/1442)).
- Bump `@wordpress/env` from 11.15.0 to 12.2.0 ([#1416](https://github.com/WordPress/ai/pull/1416), [#1442](https://github.com/WordPress/ai/pull/1442)).
- Bump `@wordpress/icons` from 12.2.0 to 20.0.0 ([#1457](https://github.com/WordPress/ai/pull/1457), [#1458](https://github.com/WordPress/ai/pull/1458), [#1473](https://github.com/WordPress/ai/pull/1473), [#1482](https://github.com/WordPress/ai/pull/1482)).
- Bump `@wordpress/prettier-config` from 4.57.0 to 5.2.0 ([#1412](https://github.com/WordPress/ai/pull/1412), [#1442](https://github.com/WordPress/ai/pull/1442)).
- Bump `@wordpress/scripts` from 36.1.0 to 37.2.0 ([#1417](https://github.com/WordPress/ai/pull/1417), [#1442](https://github.com/WordPress/ai/pull/1442)).
- Bump `@wordpress/ui` from 0.24.0 to 0.27.0 ([#1249](https://github.com/WordPress/ai/pull/1249), [#1372](https://github.com/WordPress/ai/pull/1372), [#1443](https://github.com/WordPress/ai/pull/1443)).
- Bump `wp-phpunit/wp-phpunit` from 7.1.1 to 7.1.3 ([#1247](https://github.com/WordPress/ai/pull/1247)).

## [1.5.0] - 2026-10-29
### Added
- New Experiment: Content Verification, that adds read-only detection of C2PA Content Credentials in uploaded JPEG/PNG/WebP images ([#459](https://github.com/WordPress/ai/pull/459)).
- New Experiment: Text to Speech, that allows you to generate audio for a specific post and then render audio controls on the frontend ([#888](https://github.com/WordPress/ai/pull/888)).
- New Experiment: MCP Access, which installs and activates the MCP Adapter plugin from WordPress.org when enabled and adds a `Tools → MCP Access` screen to control which abilities are exposed to AI agents over MCP ([#992](https://github.com/WordPress/ai/pull/992)).
- New Experiment: WebMCP, that lets an agent browser work in the block editor through `document.modelContext`, with tools that set the title, insert and edit blocks, save and publish, with every change visible on the page as it happens ([#1081](https://github.com/WordPress/ai/pull/1081)).
- New Experiment: Revision Change Summary, that summarizes what changed between two revisions of a post on the visual and classic revisions screens ([#1159](https://github.com/WordPress/ai/pull/1159)).
- New Experiment: Block Container Label Generation, that generates concise block container labels in List View and the block Rename modal ([#1175](https://github.com/WordPress/ai/pull/1175), [#1218](https://github.com/WordPress/ai/pull/1218)).
- A post's Markdown document (`?output_format=markdown`) has approved comments appended ([#1121](https://github.com/WordPress/ai/pull/1121)).
- New background sync processing to handle generating embeddings for posts and terms ([#1135](https://github.com/WordPress/ai/pull/1135)).
- "Generate title" button in the post Rename modal ([#1140](https://github.com/WordPress/ai/pull/1140)).
- Learn WordPress AI course links to the plugin readmes and the AI settings header for easier access to course resources ([#1154](https://github.com/WordPress/ai/pull/1154)).
- A neutral badge icon to thumbnails of images with C2PA data detected in the Media Library grid view ([#1164](https://github.com/WordPress/ai/pull/1164)).
- An `ai.abilitiesExplorer.fields` JavaScript filter for adding read-only table columns to the Abilities Explorer page ([#1181](https://github.com/WordPress/ai/pull/1181)).
- Clarified which parts of the plugin are stable Features vs Experiments, flag Experiments that run automatically in `Settings > AI`, and show when each runs, what it sends to your AI provider, and how many requests it makes from an info icon, the readme, and docs ([#1190](https://github.com/WordPress/ai/pull/1190)).
- Featured Connector plugins (Mistral and Vercel AI Gateway) on `Settings > Connectors`, sorted by name, plus a `wpai_featured_connectors` filter to change the list ([#1212](https://github.com/WordPress/ai/pull/1212)).

### Changed
- Update the wording in our capability check notice and change that from an error to a warning ([#935](https://github.com/WordPress/ai/pull/935)).
- Content Translation now translates any block that has rich text instead of just paragraphs and headings ([#1009](https://github.com/WordPress/ai/pull/1009)).
- Move the Key Encryption experiment onto the new Secrets API feature plugin with backward-compatible fallback and migration ([#1107](https://github.com/WordPress/ai/pull/1107)).
- The `/<post>/feed/markdown/` no longer works and serves a 404 ([#1121](https://github.com/WordPress/ai/pull/1121)).
- The `core/content-query`, `core/settings-get`, and `core/users-query` abilities now set the `public` meta flag added in WordPress 7.1 ([#1122](https://github.com/WordPress/ai/pull/1122)).
- Summarize enabled and disabled experiments in the AI Status dashboard widget to keep it compact as more experiments are added ([#1155](https://github.com/WordPress/ai/pull/1155)).
- Rebuilt the Abilities Explorer on DataViews and added three `ai/v1` REST routes to retrieve and run abilities ([#1181](https://github.com/WordPress/ai/pull/1181)).
- Replace the "Purge All Logs" button in the AI Request Logs screen with a control to delete logs older than 30 days, 90 days or 1 year, or all logs, and add a `before_days` argument to `DELETE /ai/v1/logs` ([#1182](https://github.com/WordPress/ai/pull/1182)).
- The `core/settings-get` ability now matches WordPress core. Settings use their REST API names (for example, `title` instead of `blogname`), and a value that does not match its schema is left out. **Breaking changes**: Some schema fields have changed so ensure you are using the correct field names in your ability calls; the `core/read-settings` alias was also removed ([#1206](https://github.com/WordPress/ai/pull/1206)).
- The `core/users-query` ability now matches WordPress core. The input is now `where`, `fields`, and `pagination`, and the output is always `items` and `pagination`. Users are looked up through the `ids`, `slugs`, or `usernames` lists in `where`, and lookup by email is no longer supported. Results are ordered by username, a filter that cannot be used is rejected, and a page after the last one returns an error. **Breaking changes**: Some schema fields have changed so ensure you are using the correct field names in your ability calls; the `core/read-users` alias was also removed ([#1207](https://github.com/WordPress/ai/pull/1207)).
- The `core/content-query` ability now matches WordPress core. The input is now `where`, `fields`, and `pagination`, and the output is always `items` and `pagination`. Posts are looked up through the `ids` or `slugs` lists in `where`, which also requires the post type in `type`. Posts are filtered by author through `where.author`, with the author `id` or `slug`. Fields are nested, such as `title.rendered`. A filter that cannot be used is rejected, and a page after the last one returns an error. The author name and slug are only returned to users who may see the author. Only a `show_in_abilities` value of `true` exposes a post type. **Breaking changes**: Some schema fields have changed so ensure you are using the correct field names in your ability calls; the `core/read-content` alias was also removed ([#1208](https://github.com/WordPress/ai/pull/1208)).
- The `date` and `modified` fields of `core/content-query` return `site` and `gmt` dates instead of `local` and `gmt`. **Breaking change**: Ensure you are using the correct field names in your ability calls ([#1235](https://github.com/WordPress/ai/pull/1235)).
- The `registered_date` field of `core/users-query` is replaced by a `registered` object with `site` and `gmt` dates. Note that all 3 core abilities have now identical shape like these shipping in WordPress 7.2. **Breaking change**: Ensure you are using the correct field names in your ability calls ([#1237](https://github.com/WordPress/ai/pull/1237)).

### Removed
- The deprecated `core/read-settings` ability alias. Use `core/settings-get` with REST API field names (for example, `title` instead of `blogname`). The alias could not keep the old field names or response shape after the sync with WordPress core ([#1206](https://github.com/WordPress/ai/pull/1206)).
- The deprecated `core/read-users` ability alias. Use `core/users-query` with the new `where`, `fields`, and `pagination` input. The alias could not keep the old input and response shape after the sync with WordPress core ([#1207](https://github.com/WordPress/ai/pull/1207)).
- The deprecated `core/read-content` ability alias. Use `core/content-query` with the new `where`, `fields`, and `pagination` input. The alias could not keep the old input and response shape after the sync with WordPress core ([#1208](https://github.com/WordPress/ai/pull/1208)).

### Fixed
- AI Request Logging now captures successful generations from providers that use a custom transport, not only those routed through the SDK HTTP transporter ([#757](https://github.com/WordPress/ai/pull/757)).
- Display a clear, context-aware error notice during Ability execution when the configured AI connector is pending approval ([#759](https://github.com/WordPress/ai/pull/759)).
- Remove the text generation capability check from the alt text generation WP-CLI command ([#935](https://github.com/WordPress/ai/pull/935)).
- Feature toggles are loaded with one database query instead of one per feature on sites without a persistent object cache ([#1113](https://github.com/WordPress/ai/pull/1113)).
- Content Translation: Translate the blocks inside Post Content when "Show template" is enabled ([#1116](https://github.com/WordPress/ai/pull/1116)).
- On multisite, network deactivation restores API keys on every site, and uninstall no longer deletes keys that were still encrypted ([#1118](https://github.com/WordPress/ai/pull/1118)).
- The Markdown Feeds and Key Encryption flags are loaded together with the feature toggles instead of with one query each on every request ([#1119](https://github.com/WordPress/ai/pull/1119)).
- The site-wide comment markdown feed lists comments instead of the post list ([#1121](https://github.com/WordPress/ai/pull/1121)).
- Feed requests are no longer served the post's Markdown by Accept negotiation or `?output_format=markdown` ([#1121](https://github.com/WordPress/ai/pull/1121)).
- Accept-header negotiation now follows the header's quality values and order, so a request that prefers HTML gets HTML and one that prefers Markdown gets Markdown ([#1125](https://github.com/WordPress/ai/pull/1125)).
- Ensure canceling meta description generation stops the loading state. Note the actual request won't be cancelled but the result from that will be discarded ([#1128](https://github.com/WordPress/ai/pull/1128)).
- Show an error when a Note fails to save, in place of a "suggestions added" message, and keep reviewing the other blocks when one fails ([#1131](https://github.com/WordPress/ai/pull/1131)).
- Skip blocks that are removed, replaced or edited mid-translation ([#1137](https://github.com/WordPress/ai/pull/1137)).
- Ensure all strings can be translated in the Abilities Explorer pages ([#1146](https://github.com/WordPress/ai/pull/1146)).
- Ensure all strings can be translated in the Content Classification experiment ([#1147](https://github.com/WordPress/ai/pull/1147)).
- A comment reply suggestion is no longer inserted into the reply form of a different comment ([#1158](https://github.com/WordPress/ai/pull/1158)).
- Match existing terms whose names contain "&" or non-ASCII letters, and add them from suggestions ([#1168](https://github.com/WordPress/ai/pull/1168)).
- A non-string term or parent in the AI response no longer fails the whole request when running content classification ([#1171](https://github.com/WordPress/ai/pull/1171)).
- Add missing title attribute to singular alternate Markdown discovery link ([#1177](https://github.com/WordPress/ai/pull/1177)).
- Show “Regenerate Reply” after a reply suggestion has been generated ([#1179](https://github.com/WordPress/ai/pull/1179)).
- Checkbox icon color on the AI settings page ([#1183](https://github.com/WordPress/ai/pull/1183)).
- Ensure success and error notices show on the AI Request Logs screen ([#1184](https://github.com/WordPress/ai/pull/1184)).
- Key Encryption no longer causes a fatal error when stored API keys can't be decrypted ([#1186](https://github.com/WordPress/ai/pull/1186)).
- Suggest Reply no longer sends the title or excerpt of private or password-protected posts to the AI provider ([#1192](https://github.com/WordPress/ai/pull/1192)).
- Comment Moderation no longer automatically analyzes pingbacks, trackbacks or block editor notes ([#1192](https://github.com/WordPress/ai/pull/1192)).
- Uninstalling the plugin now removes Comment Moderation analysis data ([#1192](https://github.com/WordPress/ai/pull/1192)).
- Omit Author meta line in Markdown feeds when a post has no assigned author ([#1210](https://github.com/WordPress/ai/pull/1210)).
- Preserve line-level diff granularity for multi-line blocks like tables and quotes in Revision Change Summary ([#1216](https://github.com/WordPress/ai/pull/1216)).
- Markdown Feeds now apply the core `the_content_feed` and `the_excerpt_rss` filters, matching RSS and Atom feed output ([#1224](https://github.com/WordPress/ai/pull/1224)).
- Ensure the "Serve Markdown via the Accept header" setting can now be saved ([#1229](https://github.com/WordPress/ai/pull/1229)).
- The Guidelines prompt no longer contains the HTML entity `&#39;` ([#1230](https://github.com/WordPress/ai/pull/1230)).
- The permission error for a post now mentions image prompts instead of excerpts when running image prompt generation ([#1234](https://github.com/WordPress/ai/pull/1234)).

### Security
- Resolved GHSA-7mwf-4ppp-cxmp ([GHSA-7mwf-4ppp-cxmp](https://github.com/WordPress/ai/security/advisories/GHSA-7mwf-4ppp-cxmp)).
- Resolved GHSA-g94j-h78j-rr2j ([GHSA-g94j-h78j-rr2j](https://github.com/WordPress/ai/security/advisories/GHSA-g94j-h78j-rr2j)).

### Developer
- Sync the `core/content-query` ability with the fixes from its core review ([#1123](https://github.com/WordPress/ai/pull/1123)).
- Added unit and integration test coverage for Connector Approval `Admin_Page` and extended `Admin_Notice` tests ([#1134](https://github.com/WordPress/ai/pull/1134)).
- Fixed PHPUnit test failures in `Show_In_AbilitiesTest` on WordPress trunk ([#1165](https://github.com/WordPress/ai/pull/1165)).
- Fixed PHPUnit test failures in `Image_GenerationTest` on WordPress trunk ([#1172](https://github.com/WordPress/ai/pull/1172)).
- Added a post-release step to update the AI plugin handbook page ([#1189](https://github.com/WordPress/ai/pull/1189)).
- Fix PHPUnit tests failing when WordPress core natively declares `show_in_abilities` ([#1204](https://github.com/WordPress/ai/pull/1204)).
- Bump `actions/setup-node` from 7.0.0 to 7.1.0 ([#1198](https://github.com/WordPress/ai/pull/1198)).
- Bump `actions/upload-artifact` from 7.0.1 to 7.0.2 ([#1198](https://github.com/WordPress/ai/pull/1198)).
- Bump `compression` from 1.8.1 to 1.8.2 ([#1152](https://github.com/WordPress/ai/pull/1152)).
- Bump `concurrently` from 10.0.5 to 10.0.6 ([#1151](https://github.com/WordPress/ai/pull/1151)).
- Bump `launch-editor` from 2.14.1 to 2.14.2 ([#1225](https://github.com/WordPress/ai/pull/1225)).
- Bump `markdown-it` from 14.3.2 to 14.3.3 ([#1226](https://github.com/WordPress/ai/pull/1226)).
- Bump `moment` from 2.30.1 to 2.31.0 ([#1114](https://github.com/WordPress/ai/pull/1114)).
- Bump `phpstan/phpstan` from 2.2.15 to 2.3.1 ([#1141](https://github.com/WordPress/ai/pull/1141)).
- Bump `phpstan/phpstan-phpunit` from 2.0.18 to 2.1.1 ([#1141](https://github.com/WordPress/ai/pull/1141), [#1197](https://github.com/WordPress/ai/pull/1197)).
- Bump `@playwright/test` from 1.63.0 to 1.64.1 ([#1199](https://github.com/WordPress/ai/pull/1199), [#1217](https://github.com/WordPress/ai/pull/1217)).
- Bump `proxy-addr` from 2.0.7 to 2.0.8 ([#1149](https://github.com/WordPress/ai/pull/1149)).
- Bump `seroval` from 1.5.5 to 1.6.9 ([#1148](https://github.com/WordPress/ai/pull/1148)).
- Bump `shell-quote` from 1.9.0 to 1.12.0 ([#1151](https://github.com/WordPress/ai/pull/1151)).
- Bump `shivammathur/setup-php` from 2.37.2 to 2.40.0 ([#1198](https://github.com/WordPress/ai/pull/1198)).
- Bump `source-map-js` from 1.2.1 to 1.2.2 ([#1150](https://github.com/WordPress/ai/pull/1150)).
- Bump `@wordpress/admin-ui` from 2.10.0 to 2.12.0 ([#1142](https://github.com/WordPress/ai/pull/1142), [#1205](https://github.com/WordPress/ai/pull/1205)).
- Bump `@wordpress/block-library` from 9.48.1 to 11.2.0 ([#1143](https://github.com/WordPress/ai/pull/1143), [#1201](https://github.com/WordPress/ai/pull/1201), [#1205](https://github.com/WordPress/ai/pull/1205)).
- Bump `@wordpress/build` from 0.24.0 to 0.25.0 ([#1199](https://github.com/WordPress/ai/pull/1199)).
- Bump `@wordpress/e2e-test-utils-playwright` from 1.54.0 to 2.1.0 ([#1202](https://github.com/WordPress/ai/pull/1202), [#1217](https://github.com/WordPress/ai/pull/1217)).
- Bump `@wordpress/prettier-config` from 4.56.0 to 4.57.0 ([#1199](https://github.com/WordPress/ai/pull/1199)).
- Bump `@wordpress/scripts` from 36.0.0 to 36.1.0 ([#1199](https://github.com/WordPress/ai/pull/1199)).
- Bump `@wordpress/ui` from 0.22.0 to 0.24.0 ([#1142](https://github.com/WordPress/ai/pull/1142), [#1205](https://github.com/WordPress/ai/pull/1205)).

## [1.4.0] - 2026-10-05
### Added
- When comment moderation is run, calculate a value score, providing a relevance signal (0–1) for each comment based on how substantive and on-topic it is relative to the post it was left on. Show this score in a new column on the comment screen ([#681](https://github.com/WordPress/ai/pull/681)).
- New experiment, Markdown Feeds, that creates markdown feeds at `/feed/markdown/` (available in every feed context) and of individual posts and pages via `?output_format=markdown` ([#855](https://github.com/WordPress/ai/pull/855)).
- User-triggered retry for Content Translation if it fails ([#941](https://github.com/WordPress/ai/pull/941)).
- Limit comment moderation bulk analysis queue size ([#972](https://github.com/WordPress/ai/pull/972)).
- Storage and CRUD layer for embedding vectors (new `wpai_embeddings` table) that can be used to recording the provider and model alongside every vector ([#976](https://github.com/WordPress/ai/pull/976)).
- 9 new default target languages to the Content Translation experiment ([#986](https://github.com/WordPress/ai/pull/986)).
- Guideline categories support to the Content Translation Ability ([#987](https://github.com/WordPress/ai/pull/987)).
- New `Vector_Math` and `Vector_Ranker` classes, allowing users to run similarity and ranking queries against vectors ([#993](https://github.com/WordPress/ai/pull/993)).
- Loading indicator for type-ahead suggestion requests ([#1029](https://github.com/WordPress/ai/pull/1029)).
- Integrate Alt Text Generation with the Image block’s decorative setting ([#1031](https://github.com/WordPress/ai/pull/1031)).

### Changed
- Bump minimum supported WordPress version to 7.0.3 ([#1011](https://github.com/WordPress/ai/pull/1011)).
- Display specific taxonomy labels in Content Classification notice error messages instead of generic terminology ([#916](https://github.com/WordPress/ai/pull/916)).
- Show a notice and disable title translation when the post title is too short ([#967](https://github.com/WordPress/ai/pull/967)).
- Update to the latest version of the embedding code from the
PHP AI Client ([#975](https://github.com/WordPress/ai/pull/975)).
- Our `generate_embeddings` helper function now requires a
specific embedding model. Pass `model` (a model ID or a `ModelInterface`
instance) and, for a model ID, the `provider` that offers it. This is a
breaking change for anyone that happened to start using this function ([#975](https://github.com/WordPress/ai/pull/975)).
- Update Settings vertical ellipsis icon to tool icon ([#1001](https://github.com/WordPress/ai/pull/1001)).
- The `core/read-content` and `core/read-users` abilities are renamed to `core/content-query` and `core/users-query`. The old names keep working as deprecated aliases for now ([#1002](https://github.com/WordPress/ai/pull/1002)).
- Use `gpt-image-2.5-flare` as our default OpenAI image generation model ([#1023](https://github.com/WordPress/ai/pull/1023)).
- The `core/read-settings` ability has been renamed to `core/settings-get`. The old name keeps working as a deprecated alias for now ([#1087](https://github.com/WordPress/ai/pull/1087)).

### Deprecated
- The `ai/get-post-details` ability. Use the single-post mode of `core/content-query` instead ([#1002](https://github.com/WordPress/ai/pull/1002)).

### Removed
- Unnecessary URL validation that is now handled by WordPress core ([#1011](https://github.com/WordPress/ai/pull/1011)).
- The `Enable AI` header toggle from the AI settings page ([#985](https://github.com/WordPress/ai/pull/985)).

### Fixed
- Ensure focus moves to the Accept button when content generation completes in the Content Resizing modal ([#917](https://github.com/WordPress/ai/pull/917)).
- Increase the default request timeout from 5 seconds to 30 seconds when Core revalidates API keys. If this validation request times out, Core will delete the API key so this is an attempt to fix that ([#947](https://github.com/WordPress/ai/pull/947)).
- Cached the active SEO plugin detection - with a TTL and immediate invalidation on any plugin activation/deactivation - so meta description meta-key lookups no longer re-scan active plugins on every request ([#973](https://github.com/WordPress/ai/pull/973)).
- Improves the Content Translation loading animation to preserve existing text and background colors ([#977](https://github.com/WordPress/ai/pull/977)).
- Settings page failing to render on Gutenberg 23.9+ after `@wordpress/dataviews` was removed from the private-apis allowlist ([#989](https://github.com/WordPress/ai/pull/989)).
- Ensure our guidelines integration reads published guideline rows from the `wp_knowledge` post type instead of the removed `wp_guideline` so those work with the latest version of Gutenberg. We don't migrate data from the old post type and taxonomy to the new so anyone that had previously set guidelines in an older version of Gutenberg will need to re-add those ([#988](https://github.com/WordPress/ai/pull/988)).
- Import core's prefixed PSR `EventDispatcher` in the vendored `EmbeddingBuilder` ([#1005](https://github.com/WordPress/ai/pull/1005)).
- Reserve space for type-ahead text generation when caret is at the end ([#1008](https://github.com/WordPress/ai/pull/1008)).
- Updated the settings page container `min-height` so that it spans the full viewport height ([#1013](https://github.com/WordPress/ai/pull/1013)).
- Fix focus style on collapsible card by updating the `@wordpress/dataviews` package to latest version ([#1035](https://github.com/WordPress/ai/pull/1035)).
- AI Request Logs now records HTTP error responses (4xx/5xx) from providers as `error` with the status code and message, instead of `success`; Gemini text generation requests are no longer mislabeled as `Metadata` ([#1040](https://github.com/WordPress/ai/pull/1040)).
- Hide the "Suggest Reply" button when the inline comment form is in Quick Edit mode ([#1049](https://github.com/WordPress/ai/pull/1049)).
- Editorial Notes only reviewing template blocks when "Show template" mode is enabled in the block editor ([#1053](https://github.com/WordPress/ai/pull/1053)).
- Insert the generated summary into the post content when Show template is enabled ([#1055](https://github.com/WordPress/ai/pull/1055)).
- Aligned the focus styles of Content Classification suggestion pills with the core Button component ([#1060](https://github.com/WordPress/ai/pull/1060)).
- Connector Approvals no longer blocks core's connector key check by attributing it to the provider plugin or to Gutenberg ([#1070](https://github.com/WordPress/ai/pull/1070)).
- Abilities Explorer no longer crashes when an ability's input property lists several types ([#1073](https://github.com/WordPress/ai/pull/1073)).
- Preserve HTML entities and text between shortcodes when normalizing content, while still encoding entity-encoded tags ([#1077](https://github.com/WordPress/ai/pull/1077)).
- Prevent `options.php` validation error when saving general settings with abilities active ([#1080](https://github.com/WordPress/ai/pull/1080)).
- Ensure post titles, the site tagline and excerpts no longer contain HTML entities in the markdown feeds ([#1086](https://github.com/WordPress/ai/pull/1086)).
- Ensure markdown feeds don't 404 when the rewrite rules were rebuilt without the feed in place ([#1110](https://github.com/WordPress/ai/pull/1110)).

### Security
- Ensure we check for the `moderate_comments` capability before we allow bulk comment moderation and then check for the `edit_comment` capability for each individual comment that is being moderated ([GHSA-pjw7-q94g-4q34](https://github.com/WordPress/ai/security/advisories/GHSA-pjw7-q94g-4q34)).
- Harden the Playground preview publishing workflow to derive pull request and commit metadata from the triggering workflow run ([#978](https://github.com/WordPress/ai/pull/978)).
- Harden JSON data parsing on admin screen ([#991](https://github.com/WordPress/ai/pull/991)).

### Developer
- Credits updates ([#959](https://github.com/WordPress/ai/pull/959)).
- Update plugin screenshots ([#960](https://github.com/WordPress/ai/pull/960)).
- Update documentation ([#969](https://github.com/WordPress/ai/pull/969), [#990](https://github.com/WordPress/ai/pull/990), [#1057](https://github.com/WordPress/ai/pull/1057), [#1078](https://github.com/WordPress/ai/pull/1078), [#1082](https://github.com/WordPress/ai/pull/1082), [#1088](https://github.com/WordPress/ai/pull/1088)).
- Add multisite PHPUnit coverage to CI ([#974](https://github.com/WordPress/ai/pull/974)).
- Stop measuring vendored SDK code as this plugin's test coverage ([#1007](https://github.com/WordPress/ai/pull/1007)).
- Added unit test coverage for `Admin\Deactivation`, `Admin\Upgrades\Abstract_Upgrade`, `Logging\AI_Request_Log_Page`, `Logging\AI_Request_Log_Schema`, and `Logging\Logging_Integration` ([#1022](https://github.com/WordPress/ai/pull/1022), [#1033](https://github.com/WordPress/ai/pull/1033), [#1038](https://github.com/WordPress/ai/pull/1038), [#1051](https://github.com/WordPress/ai/pull/1051), [#1056](https://github.com/WordPress/ai/pull/1056)).
- Update the Playground artifact helper to v4 ([#1043](https://github.com/WordPress/ai/pull/1043)).
- Updated minimum Node.js version to 24.18 and npm to 11.16, matching WordPress Core and Gutenberg ([#1067](https://github.com/WordPress/ai/pull/1067)).
- Shard the E2E suite across three CI jobs and cache `node_modules` ([#1076](https://github.com/WordPress/ai/pull/1076)).
- Bump `brace-expansion` from 2.1.2 to 2.1.7, `brace-expansion` from 1.1.16 to 1.1.21, `brace-expansion` from 5.0.9 to 5.0.12, `brace-expansion` from 2.1.4 to 2.1.7 and `brace-expansion` from 5.0.7 to 5.0.12 ([#1097](https://github.com/WordPress/ai/pull/1097)).
- Bump `codecov/codecov-action` from 7.0.0 to 7.1.1 ([#1039](https://github.com/WordPress/ai/pull/1039)).
- Bump `colord` from 2.9.3 to 2.10.0 ([#1093](https://github.com/WordPress/ai/pull/1093)).
- Bump `concurrently` from 10.0.4 to 10.0.5 ([#983](https://github.com/WordPress/ai/pull/983)).
- Bump `fast-uri` from 3.1.5 to 3.1.8 ([#1091](https://github.com/WordPress/ai/pull/1091)).
- Bump `filenamify` from 7.0.2 to 7.0.3 ([#1020](https://github.com/WordPress/ai/pull/1020)).
- Bump `ip-address` from 10.5.0 to 10.7.2 ([#1094](https://github.com/WordPress/ai/pull/1094)).
- Bump `js-yaml` from 4.3.0 to 4.3.2 and `js-yaml` from 3.15.0 to 3.15.2 ([#1090](https://github.com/WordPress/ai/pull/1090)).
- Bump `markdown-it` from 12.3.2 to 14.3.2 ([#1096](https://github.com/WordPress/ai/pull/1096)).
- Bump `phpstan/php-8-stubs` from 0.4.36 to 0.4.43 ([#1044](https://github.com/WordPress/ai/pull/1044), [#1059](https://github.com/WordPress/ai/pull/1059), [#1101](https://github.com/WordPress/ai/pull/1101)).
- Bump `phpstan/phpstan` from 2.2.9 to 2.2.15 ([#1018](https://github.com/WordPress/ai/pull/1018), [#1059](https://github.com/WordPress/ai/pull/1059), [#1101](https://github.com/WordPress/ai/pull/1101)).
- Bump `@playwright/test` from 1.62.1 to 1.63.0 ([#1045](https://github.com/WordPress/ai/pull/1045)).
- Bump `softprops/action-gh-release` from 3.0.2 to 3.0.3 ([#1019](https://github.com/WordPress/ai/pull/1019)).
- Bump `svgo` from 3.3.4 to 3.3.5 ([#1089](https://github.com/WordPress/ai/pull/1089)).
- Bump `szepeviktor/phpstan-wordpress` from 2.0.3 to 2.0.4 ([#982](https://github.com/WordPress/ai/pull/982)).
- Bump `WordPress/action-wp-playground-pr-preview` from 3.0.0 to 4.0.0 ([#1039](https://github.com/WordPress/ai/pull/1039)).
- Bump `@wordpress/admin-ui` from 2.7.0 to 2.10.0 ([#966](https://github.com/WordPress/ai/pull/966), [#998](https://github.com/WordPress/ai/pull/998), [#1046](https://github.com/WordPress/ai/pull/1046)).
- Bump `@wordpress/build` from 0.20.0 to 0.24.0 ([#965](https://github.com/WordPress/ai/pull/965), [#997](https://github.com/WordPress/ai/pull/997), [#1045](https://github.com/WordPress/ai/pull/1045), [#1102](https://github.com/WordPress/ai/pull/1102)).
- Bump `@wordpress/data` from 10.44.0 to 10.55.0 ([#1035](https://github.com/WordPress/ai/pull/1035)).
- Bump `@wordpress/dataviews` from 14.1.0 to 19.0.0 ([#1035](https://github.com/WordPress/ai/pull/1035)).
- Bump `@wordpress/e2e-test-utils-playwright` from 1.52.0 to 1.54.0 ([#965](https://github.com/WordPress/ai/pull/965), [#997](https://github.com/WordPress/ai/pull/997)).
- Bump `@wordpress/env` from 11.10.0 to 11.15.0 ([#1020](https://github.com/WordPress/ai/pull/1020)).
- Bump `wordpress/plugin-check-action` from 1.1.7 to 1.1.9 ([#964](https://github.com/WordPress/ai/pull/964)).
- Bump `@wordpress/prettier-config` from 4.52.0 to 4.56.0 ([#965](https://github.com/WordPress/ai/pull/965), [#997](https://github.com/WordPress/ai/pull/997), [#1045](https://github.com/WordPress/ai/pull/1045), [#1102](https://github.com/WordPress/ai/pull/1102)).
- Bump `@wordpress/scripts` from 33.0.0 to 36.0.0 ([#999](https://github.com/WordPress/ai/pull/999), [#1020](https://github.com/WordPress/ai/pull/1020), [#1096](https://github.com/WordPress/ai/pull/1096)).
- Bump `@wordpress/ui` from 0.19.0 to 0.22.0 ([#966](https://github.com/WordPress/ai/pull/966), [#998](https://github.com/WordPress/ai/pull/998), [#1046](https://github.com/WordPress/ai/pull/1046)).
- Bump `wp-phpunit/wp-phpunit` from 7.0.2 to 7.1.1 ([#963](https://github.com/WordPress/ai/pull/963), [#982](https://github.com/WordPress/ai/pull/982), [#1044](https://github.com/WordPress/ai/pull/1044)).

## [1.3.0] - 2026-08-18
### Added
- New Experiment: Content Translation; translates Paragraph and Heading blocks—and optionally the post title—into a selected language directly from the post editor ([#747](https://github.com/WordPress/ai/pull/747)).
- New Experiment: Slug Generation; suggest SEO-friendly permalinks that can be set as the slug ([#897](https://github.com/WordPress/ai/pull/897), [#932](https://github.com/WordPress/ai/pull/932)).
- New Experiment: Custom Abilities. Gates the plugin's custom WordPress Abilities (`ai/get-post-details`, `ai/get-post-terms`, `core/read-settings`, `core/read-users`, `core/read-content`) behind a single opt-in toggle, so enabling it exposes all of them at once via the Abilities API. Note for anyone that is using these Abilities, you'll need to enable this new experiment first for those to be available ([#881](https://github.com/WordPress/ai/pull/881)).
- New Developer Tool: Import/Export functionality for non-sensitive AI settings ([#734](https://github.com/WordPress/ai/pull/734)).
- Cleanup plugin data when the plugin is deleted ([#692](https://github.com/WordPress/ai/pull/692)).
- AI-specific Site Health integration and status tests ([#734](https://github.com/WordPress/ai/pull/734)).
- New filters, `wpai_content_classification_available_terms`, `wpai_content_classification_min_confidence` and `wpai_content_classification_candidate_pool_size`, to allow more control over Content Classification ([#633](https://github.com/WordPress/ai/pull/633)).
- Prompt template extension points, making it easy for others to filter prompts and prompt builders ([#770](https://github.com/WordPress/ai/pull/770)).
- Brought the embedding code over from the PHP AI Client and load that conditionally so those using the AI plugin can start to take advantage of embedding generation ([#892](https://github.com/WordPress/ai/pull/892), [#946](https://github.com/WordPress/ai/pull/946)).
- Public `WordPress\AI\log_ai_request()` API so MCP servers and ability consumers can record requests in the AI Request Log ([#914](https://github.com/WordPress/ai/pull/914)).

### Changed
- Updated all meta keys to use the `wpai_` prefix instead of just `ai_`. Note this changes the prefix on the `ai_generated`, `ai_generated_summary` and `ai_note` meta so if you are directly using those, update to using the `wpai_` names ([#867](https://github.com/WordPress/ai/pull/867)).
- Updated preferred models to more recent ones for the three default providers ([#913](https://github.com/WordPress/ai/pull/913)).
- Bump WordPress tested-up-to version 7.1 ([#934](https://github.com/WordPress/ai/pull/934)).
- Improve the relevance of category and tag suggestions produced by the
Content Classification experiment ([#633](https://github.com/WordPress/ai/pull/633)).
- Editorial Updates now links to the visual revisions screen when reviewing refined content, falling back to the classic revisions screen when visual revisions are unavailable ([#861](https://github.com/WordPress/ai/pull/861)).
- Reordered setting experiments list; grouped linked experiments and sorted editor experiments alphabetically ([#871](https://github.com/WordPress/ai/pull/871)).
- Improved keyboard focus handling when generating, accepting, or dismissing classification suggestions ([#873](https://github.com/WordPress/ai/pull/873)).
- The Abilities Explorer provider filter dropdown now includes custom providers, and the overview statistics count abilities by origin so custom-provider abilities remain in their Core/Plugins/Theme bucket ([#884](https://github.com/WordPress/ai/pull/884)).
- Set focus to the generated title textarea when generating a title ([#901](https://github.com/WordPress/ai/pull/901)).
- The `core/read-users` ability now returns collections ordered by display name, A to Z ([#948](https://github.com/WordPress/ai/pull/948)).

### Deprecated
- The `AI_Service` class and the `get_ai_service()` helper introduced in 0.2.1 will be removed in the next major release. Neither is used anywhere in the plugin; experiments and abilities call `wp_ai_client_prompt()` directly ([#905](https://github.com/WordPress/ai/pull/905)).
- Filter `wpai_meta_description_result_temperature` is no longer being used and will be removed in the next release ([#913](https://github.com/WordPress/ai/pull/913)).

### Removed
- No longer set custom temperature values on any of our requests ([#913](https://github.com/WordPress/ai/pull/913)).

### Fixed
- The AI Request Log REST endpoint now registers its `operation` filter parameter, so it appears in the REST schema and a non-string value returns a 400 instead of causing a fatal error ([#758](https://github.com/WordPress/ai/pull/758)).
- Inline reply textarea not receiving focus after generating a suggested reply ([#877](https://github.com/WordPress/ai/pull/877)).
- Meta Description suggestions applied on pages and custom post types were lost on save when Yoast SEO was active ([#886](https://github.com/WordPress/ai/pull/886)).
- Improved accessibility and keyboard usability for the request logs provider/model details ([#889](https://github.com/WordPress/ai/pull/889)).
- Improved keyboard and focus handling for the Suggest Reply tone dropdown ([#907](https://github.com/WordPress/ai/pull/907)).
- Synchronized generating state across the inline and modal excerpt generation buttons ([#908](https://github.com/WordPress/ai/pull/908)).
- Ensure caller detection in the encryption experiment properly matches the calling plugin, not the host plugin ([#909](https://github.com/WordPress/ai/pull/909)).
- Synchronized loading state between the sidebar and block toolbar regenerate summary buttons ([#912](https://github.com/WordPress/ai/pull/912)).
- Preserve inline HTML when resizing content ([#915](https://github.com/WordPress/ai/pull/915)).
- Bulk actions no longer re-run when sorting or paginating the list after the action completes ([#928](https://github.com/WordPress/ai/pull/928)).
- Apply editorial updates to blocks that store editable text in the `value` attribute ([#930](https://github.com/WordPress/ai/pull/930)).

### Security
- Ensure any content we render from the LLM or content we send to the LLM is properly sanitized ([#950](https://github.com/WordPress/ai/pull/950)).
- Add proper nonce check prior to bulk alt text and summarization generation ([GHSA-hfp9-55vw-ccjc](https://github.com/WordPress/ai/security/advisories/GHSA-hfp9-55vw-ccjc)).
- When passing a custom image URL to the Alt Text Generation Ability, ensure that URL is public, that it points to an allowed image type and that the final URL we download matches the initial one we verify ([GHSA-v2wx-9j88-4rqq](https://github.com/WordPress/ai/security/advisories/GHSA-v2wx-9j88-4rqq)).

### Developer
- New filter, `wpai_bulk_action_max_items`, allowing you to control how many items are processed in a single bulk action ([GHSA-hfp9-55vw-ccjc](https://github.com/WordPress/ai/security/advisories/GHSA-hfp9-55vw-ccjc)).
- New filters, `wpai_alt_text_allowed_image_mime_types`, `wpai_alt_text_image_download_timeout` and `wpai_alt_text_image_max_download_bytes`, that allow more fine-grained control when a custom image URL is passed to the Alt Text Generation Ability ([GHSA-v2wx-9j88-4rqq](https://github.com/WordPress/ai/security/advisories/GHSA-v2wx-9j88-4rqq)).
- Removed unnecessary `any` casts to improve TypeScript type safety ([#878](https://github.com/WordPress/ai/pull/878)).
- Update plugin screenshots ([#882](https://github.com/WordPress/ai/pull/882)).
- Documented the Key Encryption threat model: what encrypting API keys at rest does and does not protect against, and why the caller-supplied `plugin` context is a namespace-collision guard rather than an isolation boundary between plugins ([#909](https://github.com/WordPress/ai/pull/909)).
- The `secrets_accessed` and `secrets_{$operation}` actions now receive a backtrace-derived `detected_plugin` alongside the caller-asserted `plugin` value, so audit consumers can attribute operations and flag a mismatch ([#909](https://github.com/WordPress/ai/pull/909)).
- Ensure our IPv4-in-IPv6 address check works for PHP <8.3 ([#952](https://github.com/WordPress/ai/pull/952)).
- Bump `actions/checkout` from 7.0.0 to 7.0.1 ([#894](https://github.com/WordPress/ai/pull/894)).
- Bump `actions/setup-node` from 6.4.0 to 7.0.0 ([#894](https://github.com/WordPress/ai/pull/894)).
- Bump `automattic/vipwpcs` from 3.0.1 to 3.1.0 ([#919](https://github.com/WordPress/ai/pull/919)).
- Bump `concurrently` from 10.0.3 to 10.0.4 ([#902](https://github.com/WordPress/ai/pull/902)).
- Bump `fast-uri` from 3.1.3 to 3.1.5 ([#904](https://github.com/WordPress/ai/pull/904), [#927](https://github.com/WordPress/ai/pull/927)).
- Bump `fast-xml-parser` from 5.10.0 to 5.10.1 ([#903](https://github.com/WordPress/ai/pull/903)).
- Bump `ip-address` from 10.2.0 to 10.5.0 ([#925](https://github.com/WordPress/ai/pull/925)).
- Bump `phpstan/phpstan` from 2.2.5 to 2.2.8 ([#910](https://github.com/WordPress/ai/pull/910), [#936](https://github.com/WordPress/ai/pull/936)).
- Bump `phpstan/phpstan-deprecation-rules` from 2.0.4 to 2.0.5 ([#910](https://github.com/WordPress/ai/pull/910)).
- Bump `phpstan/phpstan-phpunit` from 2.0.17 to 2.0.18 ([#879](https://github.com/WordPress/ai/pull/879)).
- Bump `@playwright/test` from 1.61.1 to 1.62.1 ([#920](https://github.com/WordPress/ai/pull/920)).
- Bump `postcss` from 8.5.19 to 8.5.26 ([#926](https://github.com/WordPress/ai/pull/926)).
- Bump `shell-quote` from 1.8.4 to 1.9.0 ([#902](https://github.com/WordPress/ai/pull/902)).
- Bump `softprops/action-gh-release` from 3.0.1 to 3.0.2 ([#894](https://github.com/WordPress/ai/pull/894)).
- Bump `@wordpress/admin-ui` from 2.4.0 to 2.7.0 ([#880](https://github.com/WordPress/ai/pull/880), [#896](https://github.com/WordPress/ai/pull/896), [#921](https://github.com/WordPress/ai/pull/921)).
- Bump `@wordpress/build` from 0.18.0 to 0.20.0 ([#895](https://github.com/WordPress/ai/pull/895), [#920](https://github.com/WordPress/ai/pull/920)).
- Bump `@wordpress/e2e-test-utils-playwright` from 1.50.0 to 1.52.0 ([#895](https://github.com/WordPress/ai/pull/895), [#920](https://github.com/WordPress/ai/pull/920)).
- Bump `@wordpress/prettier-config` from 4.50.0 to 4.52.0 ([#895](https://github.com/WordPress/ai/pull/895), [#920](https://github.com/WordPress/ai/pull/920)).
- Bump `@wordpress/scripts` from 32.6.0 to 33.0.0 ([#939](https://github.com/WordPress/ai/pull/939)).
- Bump `@wordpress/ui` from 0.15.1 to 0.19.0 ([#880](https://github.com/WordPress/ai/pull/880), [#896](https://github.com/WordPress/ai/pull/896), [#921](https://github.com/WordPress/ai/pull/921)).
- Bump `wp-coding-standards/wpcs` from 3.3.0 to 3.4.1 ([#893](https://github.com/WordPress/ai/pull/893), [#899](https://github.com/WordPress/ai/pull/899)).
- Bump `wp-phpunit/wp-phpunit` from 7.0.0 to 7.0.2 ([#879](https://github.com/WordPress/ai/pull/879), [#893](https://github.com/WordPress/ai/pull/893)).

## [1.2.0] - 2026-07-14
### Added
- New Experiment: Suggest Reply; gives comment moderators a quick way to generate a reply to a comment through the admin ([#724](https://github.com/WordPress/ai/pull/724)).
- New "Advanced settings" option in Developer Tools to show/hide additional configuration options for features and experiments ([#842](https://github.com/WordPress/ai/pull/842)).
- Bulk "Generate AI Summary" action to the posts and pages list table, enabling summary generation for multiple posts at once ([#650](https://github.com/WordPress/ai/pull/650)).
- New `core/read-content` Ability with secure single-post and query modes (including include and opt-in fields) to enable read-only content access ([#739](https://github.com/WordPress/ai/pull/739)).
- New `core/read-users` Ability that retrieves a single user by ID, email, login, or nicename, or a filtered and paginated users collection, with sensitive fields opt-in and permission-gated ([#774](https://github.com/WordPress/ai/pull/774)).
- An inline admin notice when Connector Approvals are enabled and no AI connectors are yet approved, prompting admins to approve the AI plugin for use ([#830](https://github.com/WordPress/ai/pull/830)).
- Introduce new `wp_ai_client_default_request_timeout` filter to make the default request timeout configurable. Use this for the image generation request timeout ([#862](https://github.com/WordPress/ai/pull/862)).

### Changed
- Content Summary block detection now checks within nested blocks ([#810](https://github.com/WordPress/ai/pull/810)).
- Move all existing configuration options into a new "Advanced settings" section which is hidden by default ([#842](https://github.com/WordPress/ai/pull/842)).

### Fixed
- Focus restoration after AI setting saves ([#812](https://github.com/WordPress/ai/pull/812)).
- Added descriptive alt text to AI Home feature card images for improved screen reader accessibility ([#819](https://github.com/WordPress/ai/pull/819)).
- Prevent Type-Ahead assets from loading on the front end ([#820](https://github.com/WordPress/ai/pull/820)).
- Dismissing a type-ahead suggestion with escape should not trigger a new suggestion request ([#840](https://github.com/WordPress/ai/pull/840)).
- Type-ahead ghost text placement and stale suggestions overlapping empty-block placeholders ([#847](https://github.com/WordPress/ai/pull/847)).
- `MutationObserver` crash when editor iframe body isn't ready when using Title Generation ([#849](https://github.com/WordPress/ai/pull/849)).
- Respect an explicit `show_in_abilities` value on curated settings, and leave the flag to WordPress core once core declares it ([#852](https://github.com/WordPress/ai/pull/852)).
- Register initial settings before `core/read-settings` snapshots them ([#856](https://github.com/WordPress/ai/pull/856)).

### Developer
- Increased test timeout from 20m to 30m ([#811](https://github.com/WordPress/ai/pull/811)).
- Updated Excerpt Generation E2E selectors to use Playwright user-facing attributes ([#813](https://github.com/WordPress/ai/pull/813)).
- Fix feature request issue template formatting ([#814](https://github.com/WordPress/ai/pull/814)).
- Update type-ahead E2E selectors to use Playwright user-facing attributes ([#817](https://github.com/WordPress/ai/pull/817)).
- Update Alt Text Generation E2E selectors to use Playwright user-facing attributes ([#828](https://github.com/WordPress/ai/pull/828)).
- Pin NPM package versions and update dev-dependencies ([#831](https://github.com/WordPress/ai/pull/831)).
- Updated and added screenshots/casts ([#838](https://github.com/WordPress/ai/pull/838)).
- Updated Meta Description E2E selectors to use Playwright user-facing attributes ([#843](https://github.com/WordPress/ai/pull/843)).
- Updated Connector Approvals E2E selectors to use Playwright user-facing attributes ([#850](https://github.com/WordPress/ai/pull/850)).
- Register core ability categories once in the bootstrap test file ([#854](https://github.com/WordPress/ai/pull/854)).
- Added docs on becoming a Maintainer ([#857](https://github.com/WordPress/ai/pull/857)).
- Updated Content Classification E2E selectors to use Playwright user-facing attributes ([#859](https://github.com/WordPress/ai/pull/859)).
- Standardize E2E snackbar locators to use `data-test-id` ([#860](https://github.com/WordPress/ai/pull/860)).
- Bump `actions/cache` from 5.0.5 to 6.1.0 ([#821](https://github.com/WordPress/ai/pull/821)).
- Bump `phpstan/phpstan-phpunit` from 2.0.16 to 2.0.17 and `phpstan/phpstan` from 2.2.2 to 2.2.5 ([#836](https://github.com/WordPress/ai/pull/836)).
- Bump `@wordpress/admin-ui` from 2.0.0 to 2.4.0 and `@wordpress/ui` from 0.12.0 to 0.15.1 ([#837](https://github.com/WordPress/ai/pull/837)).

## [1.1.0] - 2026-06-30
### Added
- New Experiment: Type Ahead; automatically suggests ghost text at the end of paragraphs, can be manually triggered within a paragraph ([#151](https://github.com/WordPress/ai/pull/151), [#776](https://github.com/WordPress/ai/pull/776)).
- New Experiment: Key Encryption; encrypts AI Connector API keys before storing them in the database ([#560](https://github.com/WordPress/ai/pull/560)).
- Ensure all Features that rely on utilizing content are disabled until minimum content thresholds are met ([#581](https://github.com/WordPress/ai/pull/581)).
- New `core/read-settings` Ability ([#691](https://github.com/WordPress/ai/pull/691), [#806](https://github.com/WordPress/ai/pull/806)).
- New `wpai_has_image_generation_support` filter that allows 3rd parties to claim support for Image Generation, for example if authenticating without an API key ([#748](https://github.com/WordPress/ai/pull/748)).
- New setting to choose if guest comments should be moderated or not, defaulting to `yes` ([#751](https://github.com/WordPress/ai/pull/751)).
- Explicit save button to developer settings panel, requiring a user to click save before the Provider and Model settings are saved ([#761](https://github.com/WordPress/ai/pull/761)).
- Documentation callouts that the plugin has targeted support for the Block Editor only ([#766](https://github.com/WordPress/ai/pull/766)).

### Changed
- Note prompting the user to save after running Editorial Notes ([#682](https://github.com/WordPress/ai/pull/682)).
- Use `__next40pxDefaultSize` for buttons consistently ([#702](https://github.com/WordPress/ai/pull/702)).
- Skip Comment Analysis and Moderation when comment has already been flagged as spam/trash ([#743](https://github.com/WordPress/ai/pull/743)).
- Replace developer mode settings CSS with Stack component ([#785](https://github.com/WordPress/ai/pull/785)).
- Use character-based count instead of word-based to determine when features are available to use ([#802](https://github.com/WordPress/ai/pull/802)).
- Use `Notice` component to display warnings within experiment modals ([#803](https://github.com/WordPress/ai/pull/803)).
- Added success snackbar when saving or resetting developer settings ([#807](https://github.com/WordPress/ai/pull/807)).

### Fixed
- Add `wordCountType` to check for user's locale and update to count character or words when detecting minimum content length ([#581](https://github.com/WordPress/ai/pull/581)).
- Restrict Content Resizing to REST-exposed post types when a post ID is provided ([#658](https://github.com/WordPress/ai/pull/658)).
- Only show Editorial Updates button when pending Notes are linked to current blocks ([#682](https://github.com/WordPress/ai/pull/682)).
- Hide developer settings on stable Features when AI is disabled ([#737](https://github.com/WordPress/ai/pull/737)).
- Improve readability of Ability Explorer schema output by preventing unicode escaping for non‑ASCII characters ([#740](https://github.com/WordPress/ai/pull/740)).
- The "Last 30 Days" summary period in the AI Requests Logs page now uses a fixed 30-day window so the summary cards and logs table cover the same span ([#753](https://github.com/WordPress/ai/pull/753)).
- Developer Tools popover overlapping the WP admin bar ([#756](https://github.com/WordPress/ai/pull/756)).
- Persistence of suggested terms when running the Content Classification experiment ([#769](https://github.com/WordPress/ai/pull/769)).
- Restored term suggestion pills to their original positions if the backend term assignment API fails, resolving stale state race conditions ([#772](https://github.com/WordPress/ai/pull/772)).
- Preserve omitted `runAbility()` input so ability schema defaults can apply when abilities are invoked without input ([#775](https://github.com/WordPress/ai/pull/775)).
- Ensure scalar input schemas are allowed in the Abilities Explorer validation ([#787](https://github.com/WordPress/ai/pull/787)).
- Standardize the Title Generation button text ([#790](https://github.com/WordPress/ai/pull/790)).
- Scope the Editorial Note generation loading spinner only to the block currently being reviewed ([#794](https://github.com/WordPress/ai/pull/794)).
- Snackbar notifications no longer overlap the settings content; they are pinned to the bottom-left of the content area ([#801](https://github.com/WordPress/ai/issues/801)).

### Developer
- Skip push-triggered CI workflows on forks ([#722](https://github.com/WordPress/ai/pull/722)).
- Remove `any` type assertions from notices store dispatches ([#725](https://github.com/WordPress/ai/pull/725)).
- Fix link to AI plugin roadmap view on the GitHub Project board ([#742](https://github.com/WordPress/ai/pull/742)).
- Updated Content Summarization E2E selectors to use Playwright user-facing attributes ([#762](https://github.com/WordPress/ai/pull/762)).
- Updated Title Generation and Editorial Notes E2E selectors to use Playwright user-facing attributes ([#773](https://github.com/WordPress/ai/pull/773)).
- Extracts repeated inline Developer Tools menu interactions for E2E tests into reusable utility functions ([#786](https://github.com/WordPress/ai/pull/786)).
- Update Issue templates ([#796](https://github.com/WordPress/ai/pull/796), [#804](https://github.com/WordPress/ai/pull/804)).
- Playground PR link now redirects users to `/wp-admin/admin.php?page=ai-wp-admin` ([#797](https://github.com/WordPress/ai/pull/797)).
- Bump `phpstan/phpstan` from 2.2.1 to 2.2.2 and `phpstan/php-8-stubs` from 0.4.35 to 0.4.36 ([#744](https://github.com/WordPress/ai/pull/744)).
- Bumps `shivammathur/setup-php` from 2.37.1 to 2.37.2 and `codecov/codecov-action` from 6.0.1 to 7.0.0 ([#745](https://github.com/WordPress/ai/pull/745)).
- Bump `@wordpress/build` from 0.16.0 to 0.16.1 ([#754](https://github.com/WordPress/ai/pull/754)).
- Bump `wp-phpunit/wp-phpunit` from 6.9.4 to 7.0.0 ([#779](https://github.com/WordPress/ai/pull/779)).
- Bump `actions/checkout` from 6.0.3 to 7.0.0 and `softprops/action-gh-release` from 3.0.0 to 3.0.1 ([#780](https://github.com/WordPress/ai/pull/780)).

## [1.0.2] - 2026-06-16
### Added
- Manual refresh button to the AI Request Logs table header ([#687](https://github.com/WordPress/ai/pull/687)).
- New `ai_generated` param on our Image Import Ability to set if the imported image was AI generated or not ([GHSA-42mg-ffvx-4xff](https://github.com/WordPress/ai/security/advisories/GHSA-42mg-ffvx-4xff)).

### Changed
- Ensure Editorial Notes and Editorial Updates controls stay grouped together in the post editor sidebar ([#605](https://github.com/WordPress/ai/pull/605)).
- Use explicit UTF-8 encoding for generated Meta Description character counts ([#655](https://github.com/WordPress/ai/pull/655)).
- Return a consistent decorative flag from Alt Text Generation results ([#659](https://github.com/WordPress/ai/pull/659)).
- Show an error message immediately in the Image Generation UI when there's no AI Connector in place that supports image generation ([#679](https://github.com/WordPress/ai/pull/679)).
- Use a neutral icon for disabled Features and Experiments in the AI Status widget ([#720](https://github.com/WordPress/ai/pull/720)).

### Fixed
- Abilities Explorer schema validation ([#612](https://github.com/WordPress/ai/pull/612)).
- Alt Text Generation button becomes unresponsive after using Next/Previous in the media modal ([#631](https://github.com/WordPress/ai/pull/631)).
- Add descriptive accessible labels to approval matrix toggle controls ([#637](https://github.com/WordPress/ai/pull/637)).
- Added accessible labels to the Provider and Category filter dropdowns on the Abilities Explorer page ([#642](https://github.com/WordPress/ai/pull/642)).
- Lost focus after generating a Title ([#644](https://github.com/WordPress/ai/pull/644)).
- Lost focus when generating Alt Text in Image block inspector controls ([#645](https://github.com/WordPress/ai/pull/645)).
- Lost focus when toggling the Connector Approval state ([#646](https://github.com/WordPress/ai/pull/646)).
- Lost focus after generating Images ([#647](https://github.com/WordPress/ai/pull/647)).
- Added an accessible label to the ability test payload textarea in the Abilities Explorer ([#649](https://github.com/WordPress/ai/pull/649)).
- Excerpt generation post context payload ([#651](https://github.com/WordPress/ai/pull/651)).
- Clear out the Meta Description suggestion when the modal closes ([#653](https://github.com/WordPress/ai/pull/653)).
- Lost focus after running Content Resizing actions ([#663](https://github.com/WordPress/ai/pull/663)).
- Column reordering and hiding in the AI Request Logs table now persists instead of resetting to the default ([#669](https://github.com/WordPress/ai/pull/669)).
- Summary statistics showing zero for short time periods on non-UTC MySQL servers ([#671](https://github.com/WordPress/ai/pull/671)).
- UI inconsistency on AI Request Logs page ([#676](https://github.com/WordPress/ai/pull/676)).
- Ensure thinking tokens are counted in AI Request Logs ([#680](https://github.com/WordPress/ai/pull/680)).
- Ensure the Ability schemas and outputs are valid JSON Schema for strict REST and MCP consumers ([#688](https://github.com/WordPress/ai/pull/688)).
- Title Generation button disappears after toggling off "Show template" ([#694](https://github.com/WordPress/ai/pull/694)).
- Prevent accidental interactions and stale feedback in the Meta Description Generation modal and improve focus handling ([#696](https://github.com/WordPress/ai/pull/696)).
- Ensure focus isn't lost after generating an Excerpt inline ([#698](https://github.com/WordPress/ai/pull/698)).
- AI Request Logs: "Copy Log ID" gives no feedback when copied ([#700](https://github.com/WordPress/ai/pull/700)).
- AI Request Logs: main header overlapping table header ([#705](https://github.com/WordPress/ai/pull/705)).
- Allow users to clear an applied Meta Description while preventing whitespace-only descriptions ([#706](https://github.com/WordPress/ai/pull/706)).
- Rename unforwarded `MaskCanvas` component function to `InnerMaskCanvas` to avoid duplicate declarations ([#713](https://github.com/WordPress/ai/pull/713)).

### Security
- Remove the `meta` param from our Image Import Ability ([GHSA-42mg-ffvx-4xff](https://github.com/WordPress/ai/security/advisories/GHSA-42mg-ffvx-4xff)).
- Check the current user's capabilities and the comment type before setting an Editorial Note ([GHSA-j7hg-vqpw-f98f](https://github.com/WordPress/ai/security/advisories/GHSA-j7hg-vqpw-f98f)).

### Developer
- Clarify AI Connector provider setup documentation ([#638](https://github.com/WordPress/ai/pull/638)).
- Add `@WordPress/ai-maintainers` team ([#677](https://github.com/WordPress/ai/pull/677)).
- Removes the `ready_for_review` pull request event from the Test and Plugin Check GitHub Actions workflows ([#703](https://github.com/WordPress/ai/pull/703)).
- Bump `tmp` from 0.2.5 to 0.2.7 ([#630](https://github.com/WordPress/ai/pull/630)).
- Bump `phpstan/php-8-stubs` from 0.4.34 to 0.4.35 ([#635](https://github.com/WordPress/ai/pull/635)).
- Bump `phpstan/phpstan` from 2.1.54 to 2.2.1 ([#635](https://github.com/WordPress/ai/pull/635), [#672](https://github.com/WordPress/ai/pull/672)).
- Bump `codecov/codecov-action` from 6.0.0 to 6.0.1 ([#636](https://github.com/WordPress/ai/pull/636)).
- Bump `WordPress/action-wp-playground-pr-preview` to latest version ([#673](https://github.com/WordPress/ai/pull/673)).
- Bump `actions/checkout` from 6.0.2 to 6.0.3 ([#707](https://github.com/WordPress/ai/pull/707)).
- Bump `wordpress/plugin-check-action` from v1.1.6 to v1.1.7 ([#726](https://github.com/WordPress/ai/pull/726)).
- Update NPM dev-dependencies ([#712](https://github.com/WordPress/ai/pull/712)).

## [1.0.1] - 2026-05-27
### Added
- New helper functions that are used to determine if we have valid AI Connector credentials ([#603](https://github.com/WordPress/ai/pull/603)).
- New helper methods, `is_globally_enabled` and `is_individually_enabled` to help tell if a feature is enabled individually or if features are globally enabled ([#604](https://github.com/WordPress/ai/pull/604)).

### Changed
- Removed the description from the Abilities listing within the Abilities Explorer ([#592](https://github.com/WordPress/ai/pull/592)).
- Filter Guideline queries by the guideline type content ([#593](https://github.com/WordPress/ai/pull/593)).
- Use the new `has_connector_authentication` instead of `is_connector_configured` to avoid unnecessary API requests ([#603](https://github.com/WordPress/ai/pull/603)).

### Removed
- Deprecated `__nextHasNoMarginBottom` prop ([#609](https://github.com/WordPress/ai/pull/609)).

### Fixed
- Utilize a new `is_connector_configured` function to properly determine if a connector is configured, whether via an API key, constant or ENV var ([#537](https://github.com/WordPress/ai/pull/537)).
- "Generate Editorial Note" button appearing in the block settings menu during post revisions ([#591](https://github.com/WordPress/ai/pull/591)).
- If the Connector Approvals experiment is turned on, ensure we don't over-aggressively block functionality in the AI plugin that isn't actually making requests, like Request Logging ([#595](https://github.com/WordPress/ai/pull/595)).
- Better matching of the originating code when the Connector Approvals experiment is on ([#595](https://github.com/WordPress/ai/pull/595)).
- Focus loss issues when interacting with Purge actions in the Request Logs experiments page ([#599](https://github.com/WordPress/ai/pull/599)).
- Disable the "Purge All" button when no logs are available to purge ([#599](https://github.com/WordPress/ai/pull/599)).
- AI Status feature checklist properly shows if an individual feature is enabled even if globally features are disabled ([#604](https://github.com/WordPress/ai/pull/604)).
- Ensure focus isn't lost when buttons enter disabled state during Alt Text Generation, Content Classification, Content Summarization, Excerpt Generation, Featured Image Generation, and Title Generation ([#608](https://github.com/WordPress/ai/pull/608), [#611](https://github.com/WordPress/ai/pull/611)).
- Settings page strings, which are enqueued as script modules, are now localized at runtime ([#613](https://github.com/WordPress/ai/pull/613)).
- Connector Approvals "Dismiss" button failing for pending requests whose key contains a slash ([#615](https://github.com/WordPress/ai/pull/615)).
- Hide empty provider capabilities section in the dashboard widget ([#616](https://github.com/WordPress/ai/pull/616)).
- Playground and test configs now target the latest WordPress release instead of the beta release ([#626](https://github.com/WordPress/ai/pull/626)).
- Connector Approvals notice no longer overlaps the page header on the AI Request Logs screen ([#628](https://github.com/WordPress/ai/pull/628)).

### Developer
- Corrected installation instructions in readme ([#620](https://github.com/WordPress/ai/pull/620)).
- Bump `@wordpress/build` from 0.13.0 to 0.14.0 ([#606](https://github.com/WordPress/ai/pull/606)).
- Bump `@wordpress/scripts` from 32.1.0 to 32.2.0 ([#606](https://github.com/WordPress/ai/pull/606)).

## [1.0.0] - 2026-05-19
### Added
- New Experiment: Request Logging that provides observability for all AI operations ([#437](https://github.com/WordPress/ai/pull/437)).
- New Experiment: Connector Approvals that allows administrators the ability to determine which plugins can access which AI connectors ([#467](https://github.com/WordPress/ai/pull/467)).
- Integrate Alt Text generation into the experimental media editor ([#446](https://github.com/WordPress/ai/pull/446)).
- Sorting and filtering in Comments screen by Toxicity and/or Sentiment ([#518](https://github.com/WordPress/ai/pull/518)).
- Toxicity and Sentiment labelling in admin dashboard for comments ([#518](https://github.com/WordPress/ai/pull/518)).

### Changed
- Disable the Summarization button until content reaches a certain length ([#492](https://github.com/WordPress/ai/pull/492)).
- Refined image generation loading state ([#512](https://github.com/WordPress/ai/pull/512)).
- Featured image button now hides when image is already set ([#512](https://github.com/WordPress/ai/pull/512)).
- When no AI provider is configured and a feature is triggered, show actionable guidance directing users to configure an AI Connector ([#523](https://github.com/WordPress/ai/pull/523)).
- Update Meta Description loading state and remove duplicate heading in modal ([#527](https://github.com/WordPress/ai/pull/527)).
- Rename "Review Notes" experiment to "Editorial Notes" and "Refine from Notes" experiment to "Editorial Updates" ([#528](https://github.com/WordPress/ai/pull/528)).
- Keep comments without moderation metadata visible when sorting by Comment Moderation columns ([#538](https://github.com/WordPress/ai/pull/538)).
- Updated plugin banner and icons ([#546](https://github.com/WordPress/ai/pull/546)).
- Show a notice when a user has chosen a provider that no longer exists ([#552](https://github.com/WordPress/ai/pull/552)).
- When no provider is configured, show an error notice instead of an admin notice for alt text generation ([#561](https://github.com/WordPress/ai/pull/561)).
- Standardize error message text ([#562](https://github.com/WordPress/ai/pull/562)).
- Abilities Explorer page heading ([#585](https://github.com/WordPress/ai/pull/585)).

### Fixed
- Ensure we properly use the new client-side Abilities API ([#482](https://github.com/WordPress/ai/pull/482)).
- Keep keyboard focus on the Provider select when resetting per-feature developer settings to default ([#532](https://github.com/WordPress/ai/pull/532)).
- Deduplicate provider API requests on the settings page when developer mode is toggled on ([#542](https://github.com/WordPress/ai/pull/542)).
- Update the Playground Preview workflow to use `pluginData` instead of `pluginZipFile` ([#548](https://github.com/WordPress/ai/pull/548)).
- Empty space shown for Model field when saved provider no longer exists in developer settings ([#552](https://github.com/WordPress/ai/pull/552)).
- Prevent analyzing newly inserted comments when no provider is configured ([#554](https://github.com/WordPress/ai/pull/554)).
- Ensure the meta description modal doesn't open if no provider is configured ([#558](https://github.com/WordPress/ai/pull/558)).
- False error for alt text generation on decorative images in media library ([#559](https://github.com/WordPress/ai/pull/559)).
- Show a failed badge when comment analysis fails ([#568](https://github.com/WordPress/ai/pull/568)).
- Correct RTL rendering of directional icons, runtime-set styles, and inline styles in the admin UI ([#573](https://github.com/WordPress/ai/pull/573)).
- Add notice to standalone image generation when there is no provider connected ([#575](https://github.com/WordPress/ai/pull/575)).
- Ensure we show a more specific error message when no valid AI connector is in place and we try to generate a featured image ([#576](https://github.com/WordPress/ai/pull/576)).
- Improve keyboard focus visibility for suggested term actions in content classification ([#580](https://github.com/WordPress/ai/pull/580)).
- User-facing text in several experiments is now fully translatable, and JS-side translations are loaded at runtime ([#582](https://github.com/WordPress/ai/pull/582)).
- Make title generation and content classification UI react to current editor state ([#584](https://github.com/WordPress/ai/pull/584)).
- Ensure global AI enabled options are migrated properly ([#586](https://github.com/WordPress/ai/pull/586)).

### Developer
- Various documentation updates ([#475](https://github.com/WordPress/ai/pull/475), [#501](https://github.com/WordPress/ai/pull/501), [#540](https://github.com/WordPress/ai/pull/540), [#550](https://github.com/WordPress/ai/pull/550), [#569](https://github.com/WordPress/ai/pull/569)).
- Add an `.npmrc` config file ([#535](https://github.com/WordPress/ai/pull/535)).
- Add a 7 day cooldown period for GitHub Action updates triggered by Dependabot ([#553](https://github.com/WordPress/ai/pull/553)).
- Bump `phpstan/phpstan` from 2.1.51 to 2.1.54 ([#524](https://github.com/WordPress/ai/pull/524)).
- Bump `@wordpress/build` from 0.12.0 to 0.13.0 ([#525](https://github.com/WordPress/ai/pull/525)).
- Bump `@wordpress/scripts` from 32.0.0 to 32.1.0 ([#525](https://github.com/WordPress/ai/pull/525)).
- Bump `dealerdirect/phpcodesniffer-composer-installer` from 1.2.0 to 1.2.1 ([#555](https://github.com/WordPress/ai/pull/555)).
- Bump `shivammathur/setup-php` from 2.37.0 to 2.37.1 ([#556](https://github.com/WordPress/ai/pull/556)).
- Bump `actions/dependency-review-action` from 4.9.0 to 5.0.0 ([#556](https://github.com/WordPress/ai/pull/556)).
- Bump `wordpress/plugin-check-action` from 1.1.5 to 1.1.6 ([#556](https://github.com/WordPress/ai/pull/556)).

## [0.9.0] - 2026-05-07
### Added
- New Experiment: Comment Moderation to automatically moderate comments based on toxicity detection and sentiment analysis ([#155](https://github.com/WordPress/ai/pull/155), [#516](https://github.com/WordPress/ai/pull/516)).
- New Experiment: Content Resizing to shorten, expand, or rephrase selected block content ([#331](https://github.com/WordPress/ai/pull/331)).
- Developer Mode settings page toggle to set the desired provider and model per feature ([#486](https://github.com/WordPress/ai/pull/486)).
- WP-CLI command, `wp ai alt-text generate`, for bulk alt text generation ([#436](https://github.com/WordPress/ai/pull/436)).
- Basic styles for the Content Summary block ([#510](https://github.com/WordPress/ai/pull/510)).

### Changed
- Compress the AI settings page by moving the global AI toggle into the header with an infotip ([#455](https://github.com/WordPress/ai/pull/455)).
- Update AI settings page to use `@wordpress/ui` components and related UI adjustments ([#472](https://github.com/WordPress/ai/pull/472), [#488](https://github.com/WordPress/ai/pull/488), [#490](https://github.com/WordPress/ai/pull/490), [#491](https://github.com/WordPress/ai/pull/491), [#505](https://github.com/WordPress/ai/pull/505), [#519](https://github.com/WordPress/ai/pull/519)).
- AI-generated images are now saved with descriptive, slugified filenames derived from the post title or prompt instead of `ai-generated-image-<timestamp>` ([#471](https://github.com/WordPress/ai/pull/471)).
- For image generation, set guidelines as part of the prompt instead of system instructions ([#497](https://github.com/WordPress/ai/pull/497)).
- Update the Content Summary experiment to render the summary in a Group variation block instead of a Paragraph variation block ([#510](https://github.com/WordPress/ai/pull/510)).

### Fixed
- Standards compliance switch from the custom `$builder->is_text_generation_supported()` method with the abstract `ensure_text_generation_supported()` method ([#465](https://github.com/WordPress/ai/pull/465)).
- Ability schema JSON viewer now stays LTR under RTL admin languages ([#485](https://github.com/WordPress/ai/pull/485)).
- Ensure the Generate Image button doesn't render in contexts that aren't valid ([#489](https://github.com/WordPress/ai/pull/489)).
- Localize several user-facing fallback error strings in image-generation and summarization flows ([#500](https://github.com/WordPress/ai/pull/500)).

### Security
- Bump `serialize-javascript` from 6.0.2 to 7.0.5 ([#503](https://github.com/WordPress/ai/pull/503)).
- Bump `postcss` from 8.5.10 to 8.5.14 ([#503](https://github.com/WordPress/ai/pull/503)).
- Bump `minimatch` from 3.0.8 to 3.1.4 ([#503](https://github.com/WordPress/ai/pull/503)).

### Developer
- Ignore `/.wp-env.test.override.json` so local test-only `wp-env` overrides stay untracked ([#484](https://github.com/WordPress/ai/pull/484)).
- Add E2E coverage for Dashboard Widgets ([#498](https://github.com/WordPress/ai/pull/498)).
- Add custom experiment reference documentation for developers extending the plugin ([#499](https://github.com/WordPress/ai/pull/499)).
- Add squash merge commit approach to developer guide ([#504](https://github.com/WordPress/ai/pull/504), [#511](https://github.com/WordPress/ai/pull/511), [#521](https://github.com/WordPress/ai/pull/521)).
- Bump `phpstan/phpstan` from 2.1.46 to 2.1.51 ([#468](https://github.com/WordPress/ai/pull/468), [#493](https://github.com/WordPress/ai/pull/493)).
- Bump `actions/setup-node` from 6.3.0 to 6.4.0 ([#469](https://github.com/WordPress/ai/pull/469)).

## [0.8.0] - 2026-04-23
### Added
- New Experiment: Refine from Notes, automatically apply editorial notes to content ([#289](https://github.com/WordPress/ai/pull/289)).
- AI Status and AI Capabilities dashboard widgets, plus framework for registering new dashboard widgets ([#311](https://github.com/WordPress/ai/pull/311)).
- Integrates Gutenberg's Guidelines allowing abilities to respect site-wide editorial standards ([#359](https://github.com/WordPress/ai/pull/359)).
- Check `wp_supports_ai()` before initializing experiments ([#268](https://github.com/WordPress/ai/pull/268)).
- Admin redirect from the old `ai` page to the new `ai-wp-admin` page ([#424](https://github.com/WordPress/ai/pull/424)).
- Set the new `gpt-image-2` model for our preferred model list ([#456](https://github.com/WordPress/ai/pull/456)).

### Changed
- Promote Image Generation from an Experiment to a Feature ([#418](https://github.com/WordPress/ai/pull/418)).
- Title Generation now utilizes a modal for editing and regeneration before applying changes to the Post Title ([#290](https://github.com/WordPress/ai/pull/290)).
- Update feature descriptions to include AI provider model supports ([#377](https://github.com/WordPress/ai/pull/377)).
- Update button loading states to match the standard loading pattern ([#382](https://github.com/WordPress/ai/pull/382), [#389](https://github.com/WordPress/ai/pull/389), [#396](https://github.com/WordPress/ai/pull/396), [#433](https://github.com/WordPress/ai/pull/433), [#449](https://github.com/WordPress/ai/pull/449)).
- Refactor `Main` bootstrap class ([#404](https://github.com/WordPress/ai/pull/404)).
- Allow bulk enabling/disabling Experiments in groups ([#422](https://github.com/WordPress/ai/pull/422)).
- Improve visual hierarchy on the AI settings page so card titles are more prominent than the toggle labels ([#431](https://github.com/WordPress/ai/pull/431)).
- Reduce the context we send when running Review Notes to decrease the amount of tokens used ([#434](https://github.com/WordPress/ai/pull/434)).
- Refactor `strpos` to `str_starts_with` and `str_contains` ([#438](https://github.com/WordPress/ai/pull/438)).
- Render Review Notes only on post types that support `editor.notes` ([#444](https://github.com/WordPress/ai/pull/444)).
- Improve accessibility of the Meta Description modal: inline "Copied!" confirmation on the copy button and accessibleWhenDisabled on disabled controls ([#445](https://github.com/WordPress/ai/pull/445)).
- Refactor `Asset_Loader` class and add error checking when dependencies are missing ([#458](https://github.com/WordPress/ai/pull/458)).

### Removed
- Remove references to DALL·E image models ([#414](https://github.com/WordPress/ai/pull/414)).

### Fixed
- Excerpt and Title generation no longer include conversational preambles, wrapper quotes, markdown, or meta-commentary when using smaller language models ([#440](https://github.com/WordPress/ai/pull/440)).
- Defer failed `Requirements` messages until translation functions are available ([#453](https://github.com/WordPress/ai/pull/453)).

### Developer
- Align testing docs with current test setup ([#393](https://github.com/WordPress/ai/pull/393)).
- Add `dependabot.yml` config file with cooldowns and groupings ([#405](https://github.com/WordPress/ai/pull/405)).
- Bump `actions/checkout` from 5.0.0 to 6.0.2 ([#407](https://github.com/WordPress/ai/pull/407)).
- Bump `shivammathur/setup-php` from 2.35.4 to 2.37.0 ([#407](https://github.com/WordPress/ai/pull/407)).
- Bump `actions/setup-node` from 5.0.0 to 6.3.0 ([#407](https://github.com/WordPress/ai/pull/407)).
- Bump `ramsey/composer-install` from 3.1.1 to 4.0.0 ([#407](https://github.com/WordPress/ai/pull/407)).
- Bump `actions/upload-artifact` from 4.6.2 to 7.0.1 ([#407](https://github.com/WordPress/ai/pull/407), [#442](https://github.com/WordPress/ai/pull/442)).
- Bump `actions/dependency-review-action` from 4.8.2 to 4.9.0 ([#407](https://github.com/WordPress/ai/pull/407)).
- Bump `actions/github-script` from 7.0.1 to 8.0.0 ([#407](https://github.com/WordPress/ai/pull/407)).
- Bump `actions/cache` from 4.2.4 to 5.0.5 ([#407](https://github.com/WordPress/ai/pull/407), [#442](https://github.com/WordPress/ai/pull/442)).
- Bump `actions/github-script` from 8.0.0 to 9.0.0 ([#415](https://github.com/WordPress/ai/pull/415)).
- Update `blueprint.json` to use WordPress beta version ([#423](https://github.com/WordPress/ai/pull/423)).
- Bump `basic-ftp` from 5.2.1 to 5.2.2 ([#426](https://github.com/WordPress/ai/pull/426)).
- Update PR template sections ([#429](https://github.com/WordPress/ai/pull/429)).
- Ensure our JS lint script excludes the `build-scripts` directory ([#432](https://github.com/WordPress/ai/pull/432)).
- Bump `softprops/action-gh-release` from 2.6.1 to 3.0.0 ([#442](https://github.com/WordPress/ai/pull/442)).
- Update all NPM dependencies and migrate configs ([#447](https://github.com/WordPress/ai/pull/447)).
- Add `npm run format`, and apply repo-wide formatting ([#463](https://github.com/WordPress/ai/pull/463)).

## [0.7.0] - 2026-04-09
### Added
- New Experiment: Content Classification to generate taxonomy terms based on post content ([#313](https://github.com/WordPress/ai/pull/313)).
- New Experiment: SEO Descriptions that provides AI-generated meta description support ([#318](https://github.com/WordPress/ai/pull/318)).
- Added a bulk "Generate Alt Text" action to Media Library to generate alt text for multiple images at once ([#330](https://github.com/WordPress/ai/pull/330)).
- Added Category filtering to the Abilities table to improve organization and discoverability ([#355](https://github.com/WordPress/ai/pull/355)).
- Added extensibility hooks for customizing system instructions, and post context during AI operations ([#304](https://github.com/WordPress/ai/pull/304)).
- Added a new `wpai_has_ai_credentials` filter to allow 3rd parties to modify the credential detection logic, for instance to support non-API-key connectors to report their configured status ([#337](https://github.com/WordPress/ai/pull/337)).

### Changed
- Adjust Alt Text Generation to better align with the W3C Alt Text decision tree guidance ([#374](https://github.com/WordPress/ai/pull/374)).
- Updated AI settings page leveraging modern `wp-build` DataForm route ([#340](https://github.com/WordPress/ai/pull/340), [#376](https://github.com/WordPress/ai/pull/376)).
- Revised Feature and Experiment Lifecycle and other documentation updates ([#326](https://github.com/WordPress/ai/pull/326), [#329](https://github.com/WordPress/ai/pull/329)).
- Update some of our system instructions to prompt the LLM to return content in the same language as the original content they were given ([#357](https://github.com/WordPress/ai/pull/357)).
- Updated end-to-end tests to resolve flaky failures and account for markup changes in the Connectors screen ([#360](https://github.com/WordPress/ai/pull/360)).
- Updated preferred models to more recent ones for the three default providers ([#361](https://github.com/WordPress/ai/pull/361)).
- Updated provider compatibility checks to use the AI Client's built-in `is_supported_*` methods for improved validation and error reporting ([#362](https://github.com/WordPress/ai/pull/362)).
- Updated the PR preview workflow to use a preferred WordPress version for improved consistency during testing ([#366](https://github.com/WordPress/ai/pull/366)).
- Switch to using a `Button` component instead of a `ToolbarButton` component within the Title Generation Experiment when in normal editing mode (non-template mode) ([#375](https://github.com/WordPress/ai/pull/375)).

### Removed
- Unneeded `function_exists` checks ([#378](https://github.com/WordPress/ai/pull/378)).

### Fixed
- Improved error messages when Image Generation or Editing fails due to incompatible providers ([#332](https://github.com/WordPress/ai/pull/332)).
- Fixed an issue where Title Generation could fail when using the Anthropic provider ([#341](https://github.com/WordPress/ai/pull/341)).
- Invalid schema type in the summarization ability that prevented proper execution in some environments ([#347](https://github.com/WordPress/ai/pull/347)).
- Fixed an issue where the Generate Alt Text button could appear when an Image block was not selected, particularly when working with Patterns ([#356](https://github.com/WordPress/ai/pull/356)).
- Fixed an issue where repeated calls to load system instructions could return empty content ([#358](https://github.com/WordPress/ai/pull/358)).
- Fixed an issue where retrieving post content did not always return the most recently edited version ([#367](https://github.com/WordPress/ai/pull/367)).

### Developer
- Bump `flatted` from 3.3.3 to 3.4.2 ([#328](https://github.com/WordPress/ai/pull/328)).
- Bump `lodash-es` from 4.17.23 to 4.18.1 ([#369](https://github.com/WordPress/ai/pull/369)).
- Bump `lodash` from 4.17.23 to 4.18.1 ([#370](https://github.com/WordPress/ai/pull/370)).
- Bump `node-forge` from 1.3.3 to 1.4.0 ([#371](https://github.com/WordPress/ai/pull/371)).
- Bump `picomatch` from 2.3.1 to 2.3.2 and from 4.0.3 to 4.0.4 ([#372](https://github.com/WordPress/ai/pull/372)).
- Bump `yaml` from 1.10.2 to 1.10.3 and from 2.8.2 to 2.8.3 ([#373](https://github.com/WordPress/ai/pull/373)).
- Updates Composer & NPM to their latest (semver-compatible) versions ([#401](https://github.com/WordPress/ai/pull/401)).

## [0.6.0] - 2026-03-20
**There are Breaking Changes in this release.**

### Breaking Changes
- Refactor `Experiments` to be a type of `Feature`, improving how functionality is organized and surfaced ([#316](https://github.com/WordPress/ai/pull/316)).

The following classes have been removed. Anyone that was directly using these will need to make updates to utilize the correct replacements: `Abstract_Experiment`, `Invalid_Experiment_Metadata_Exception`, `Invalid_Experiment_Exception`, `Experiment_Loader`, `Experiment_Registry`.

- Standardize the Title Generation Ability to align with other registered Abilities ([#227](https://github.com/WordPress/ai/pull/227)).

The `ai/title-generation` Ability now uses a `context` argument instead of a `post_id` argument in the `input_schema`. Anyone directly using this Ability will need to make updates to account for that.

### Added
- New Experiment: Image Editing via prompt-based image refining in the Post Editor and Media Library ([#292](https://github.com/WordPress/ai/pull/292)).
- New Experiment: Image Editing via expanding or removing background and removing or replacing items in the Media Library ([#305](https://github.com/WordPress/ai/pull/305), [#312](https://github.com/WordPress/ai/pull/312)).

### Changed
- Rename the plugin from "AI Experiments" to "AI" ([#287](https://github.com/WordPress/ai/pull/287)).
- Replace `Invalid_Experiment_Exception` with `_doing_it_wrong()` ([#303](https://github.com/WordPress/ai/pull/303)).
- Rename hook prefixes in `helpers.php` ([#315](https://github.com/WordPress/ai/pull/315)).
- Rename plugin constants to `WPAI_*` ([#317](https://github.com/WordPress/ai/pull/317)).
- Refactor the upgrade routine and add v0.6.0 migrations ([#321](https://github.com/WordPress/ai/pull/321)).
- Move the Generate Alt Text button to the new Content tab for improved discoverability ([#306](https://github.com/WordPress/ai/pull/306)).
- Remove stray "AI" references from UI for improved consistency ([#320](https://github.com/WordPress/ai/pull/320)).
- Update documentation ([#314](https://github.com/WordPress/ai/pull/314)).

### Fixed
- Remove duplicate error display in the Generate Alt Text flow ([#255](https://github.com/WordPress/ai/pull/255)).

## [0.5.0] - 2026-03-12
**Note this version bumps the WordPress minimum supported version from 6.9 to 7.0.**

### Added
- Switch to using AI Client bundled in WordPress 7.0 ([#275](https://github.com/WordPress/ai/pull/275), [#301](https://github.com/WordPress/ai/pull/301)).

### Changed
- Bump WordPress minimum supported version from 6.9 to 7.0 ([#272](https://github.com/WordPress/ai/pull/272)).
- Bump WordPress tested-up-to version 7.0 ([#272](https://github.com/WordPress/ai/pull/272)).
- Migrate credentials from the AI Credentials to the new Connectors screen ([#286](https://github.com/WordPress/ai/pull/286)).
- Improve documentation and plugin assets ([#280](https://github.com/WordPress/ai/pull/280), [#281](https://github.com/WordPress/ai/pull/281), [#291](https://github.com/WordPress/ai/pull/291), [#293](https://github.com/WordPress/ai/pull/293), [#296](https://github.com/WordPress/ai/pull/296)).

### Removed
- No longer using AI Client via Composer package ([#271](https://github.com/WordPress/ai/pull/271)).

### Developer
- Bump `simple-git` from 3.30.0 to 3.33.0 ([#295](https://github.com/WordPress/ai/pull/295)).

## [0.4.1] - 2026-03-06
### Fixed
- Issues with 0.4.0 release merge and deploy ([#266](https://github.com/WordPress/ai/pull/266)).

### Developer
- Bump `immutable` from 5.1.4 to 5.1.5 ([#273](https://github.com/WordPress/ai/pull/273)).
- Bump `svgo` from 3.3.2 to 3.3.3 ([#274](https://github.com/WordPress/ai/pull/274)).
- Updated Release Instructions documentation ([#277](https://github.com/WordPress/ai/pull/277)).

## [0.4.0] - 2026-03-05
### Added
- Inline Image Generation directly in the post editor, enabling users to generate images without leaving authoring/editing flows ([#235](https://github.com/WordPress/ai/pull/235)).
- Generate Image within the Media Library with prompt-based image generation workflows ([#258](https://github.com/WordPress/ai/pull/258)).
- Generate Review Notes experiment to analyze post content or individual blocks and suggest refinements via Notes comments in the editor ([#260](https://github.com/WordPress/ai/pull/260), [#267](https://github.com/WordPress/ai/pull/267)).
- Split editor and admin experiments within the settings page ([#232](https://github.com/WordPress/ai/pull/232)).
- Contextual help text to the Abilities Explorer screen to assist users in understanding what Abilities are and how to use them ([#243](https://github.com/WordPress/ai/pull/243)).

### Changed
- Update “Generate Summary” button style to use consistent UI with other buttons in the editor ([#253](https://github.com/WordPress/ai/pull/253)).
- Standardize Abilities invocation using the `runAbility` helper to improve consistency across API calls ([#228](https://github.com/WordPress/ai/pull/228)).
- Make provider labels in the Abilities Explorer translatable and adjust badge styling for clarity ([#247](https://github.com/WordPress/ai/pull/247)).
- Improve Abilities Explorer table layout by aligning spacing and styles with WordPress admin table conventions ([#248](https://github.com/WordPress/ai/pull/248)).
- Improve the Ability test page with better internationalization and add copy-to-clipboard functionality ([#256](https://github.com/WordPress/ai/pull/256)).

### Removed
- Remove unused checkbox column from the Abilities Explorer table, as it was not tied to any bulk actions ([#246](https://github.com/WordPress/ai/pull/246)).

### Fixed
- Fix the position and behavior of the “Copy” button in code blocks within the Abilities Explorer ([#245](https://github.com/WordPress/ai/pull/245)).

### Developer
- Bump `basic-ftp` from 5.1.0 to 5.2.0 ([#259](https://github.com/WordPress/ai/pull/259)).

## [0.3.1] - 2026-02-18
### Fixed
- Increased image generation request timeout from 30s to 90s to reduce failed generations on slower providers/models ([#226](https://github.com/WordPress/ai/pull/226)).

### Developer
- Added Experiment lifecycle and contribution criteria documentation, plus general doc tidy-ups to better explain how experiments land in (and could eventually graduate from) the plugin ([#219](https://github.com/WordPress/ai/pull/219)).
- Updated the Pull Request template to include an “AI tools usage” disclosure section, aligned with the [equivalent change in core](https://github.com/WordPress/wordpress-develop/pull/10850) ([#217](https://github.com/WordPress/ai/pull/217)).
- Bump `qs` from 6.14.1 to 6.14.2 ([#229](https://github.com/WordPress/ai/pull/229)).

## [0.3.0] - 2026-02-09
### Added
- Content Summarization Experiment, allowing authors to generate and store AI-powered summaries directly in the post editor ([#147](https://github.com/WordPress/ai/pull/147)).
- Featured Image Generation Experiment, enabling AI-generated featured images from the editor sidebar with optional alt text and AI attribution metadata ([#146](https://github.com/WordPress/ai/pull/146)).
- Alt Text Generation Experiment, supporting images within Image blocks and Media Library workflows ([#156](https://github.com/WordPress/ai/pull/156)).
- “Experiments” and “Credentials” quick action links to the Installed Plugins screen for faster configuration ([#206](https://github.com/WordPress/ai/pull/206)).

### Changed
- Replace the global “Enable Experiments” checkbox with an auto-submitting enable/disable button to reduce friction when toggling experiments ([#168](https://github.com/WordPress/ai/pull/168)).

### Fixed
- Improve robustness of asset loading to handle missing or invalid built files and prevent admin and editor warnings ([#175](https://github.com/WordPress/ai/pull/175)).
- Add missing strict typing declarations in the Abilities Explorer to ensure consistency and correctness ([#208](https://github.com/WordPress/ai/pull/208)).

### Developer
- Streamline and clarify Contributor and Developer documentation to improve onboarding and reduce duplication ([#169](https://github.com/WordPress/ai/pull/169)).
- Fix inline documentation issues, including missing `@global` tags, non-standard hook tags, and incomplete `@return` descriptions ([#207](https://github.com/WordPress/ai/pull/207), [#210](https://github.com/WordPress/ai/pull/210)).
- Bump `phpunit/phpunit` from 9.6.31 to 9.6.33 as part of ongoing test and tooling maintenance ([#209](https://github.com/WordPress/ai/pull/209)).
- Expand and align allowed open source licenses in dependency configuration to better match Gutenberg and ecosystem tooling ([#212](https://github.com/WordPress/ai/pull/212), [#213](https://github.com/WordPress/ai/pull/213), [#214](https://github.com/WordPress/ai/pull/214)).

## [0.2.1] - 2026-01-26
### Added
- Introduced a shared `AI_Service` layer to standardize provider access across experiments ([#101](https://github.com/WordPress/ai/pull/101)).

### Changed
- Documentation updates ([#195](https://github.com/WordPress/ai/pull/195)).

### Fixed
- Guarded against `preg_replace()` returning `null` to prevent content corruption in `normalize_content()` ([#177](https://github.com/WordPress/ai/pull/177)).

### Security
- Change our user permission checks to use `edit_post` instead of `read_post` ([GHSA-mxf5-gp98-93wv](https://github.com/WordPress/ai/security/advisories/GHSA-mxf5-gp98-93wv)).

### Developer
- Bumped `diff` from 4.0.2 to 4.0.4 ([#196](https://github.com/WordPress/ai/pull/196)).
- Bumped `lodash-es` from 4.17.22 to 4.17.23 ([#198](https://github.com/WordPress/ai/pull/198)).
- Bumped `lodash` from 4.17.21 to 4.17.23 ([#199](https://github.com/WordPress/ai/pull/199)).

## [0.2.0] – 2026-01-20
### Added
- Core excerpt generation support for AI-powered summaries, including a new Excerpt Generation Experiment with editor UI ([#96](https://github.com/WordPress/ai/pull/96), [#143](https://github.com/WordPress/ai/pull/143)).
- Abilities Explorer - a new admin screen to view and interact with registered AI abilities in the plugin ([#63](https://github.com/WordPress/ai/pull/63)).
- Introduce foundational backend support for Content Summarization and Image Generation experiments (API-only; no UI yet) ([#134](https://github.com/WordPress/ai/pull/134), [#136](https://github.com/WordPress/ai/pull/136)).
- Improve plugin documentation and onboarding with expanded WP.org readme content ([#135](https://github.com/WordPress/ai/pull/135)).
- Add Playground preview support to build and PR workflows using the official WordPress action ([#144](https://github.com/WordPress/ai/pull/144)).

### Changed
- Rely on the Abilities API bundled with WordPress 6.9 and remove the previously bundled dependency (minimum WP version updated) ([#107](https://github.com/WordPress/ai/pull/107)).
- Reorganize Playground blueprints and update demo paths to align with WordPress.org conventions ([#137](https://github.com/WordPress/ai/pull/137)).
- Improve and clarify plugin documentation, descriptions, screenshots, and in-context messaging ([#69](https://github.com/WordPress/ai/pull/69), [#158](https://github.com/WordPress/ai/pull/158), [#161](https://github.com/WordPress/ai/pull/161), [#162](https://github.com/WordPress/ai/pull/162), [#164](https://github.com/WordPress/ai/pull/164)).
- Update and align runtime and development dependencies, including `preact`, `qs`, `express`, and React overrides ([#165](https://github.com/WordPress/ai/pull/165), [#166](https://github.com/WordPress/ai/pull/166), [#171](https://github.com/WordPress/ai/pull/171)).
- Replace custom Plugin Check setup with the official GitHub workflow for more reliable enforcement ([#139](https://github.com/WordPress/ai/pull/139)).

### Fixed
- Resolve UI and messaging issues on the AI Experiments settings screen ([#130](https://github.com/WordPress/ai/pull/130), [#132](https://github.com/WordPress/ai/pull/132)).
- Ensure AI Experiments are visible even when no credentials are configured ([#173](https://github.com/WordPress/ai/pull/173)).
- Fix Plugin Check, linting, and CI failures introduced by updated tooling and workflows ([#150](https://github.com/WordPress/ai/pull/150), [#163](https://github.com/WordPress/ai/pull/163), [#167](https://github.com/WordPress/ai/pull/167), [#176](https://github.com/WordPress/ai/pull/176)).

### Developer
- Cleanup and standardize scaffold, linting, TypeScript, and CI configuration to better align with WordPress Coding Standards ([#172](https://github.com/WordPress/ai/pull/172)).

## [0.1.1] - 2025-12-01
### Added
- Link to the plugin settings screen from the plugin list table ([#98](https://github.com/WordPress/ai/pull/98)).
- WordPress Playground live preview integration ([#85](https://github.com/WordPress/ai/pull/85)).
- RTL language support and inlining for performance ([#113](https://github.com/WordPress/ai/pull/113)).

### Changed
- Updated namespace to `ai_experiments` ([#111](https://github.com/WordPress/ai/pull/111)).
- Bumped WP AI Client from `dev-trunk` to 0.2.0 ([#118](https://github.com/WordPress/ai/pull/118), [#122](https://github.com/WordPress/ai/pull/122), [#125](https://github.com/WordPress/ai/pull/125)).

### Removed
- Valid AI credentials check from the Experiment `is_enabled` check ([#120](https://github.com/WordPress/ai/pull/120)).
- Example Experiment registration ([#121](https://github.com/WordPress/ai/pull/121)).

### Fixed
- Bug in asset loader causing missing dependencies ([#113](https://github.com/WordPress/ai/pull/113)).

### Developer
- Bumped `js-yaml` from 3.14.1 to 3.14.2 ([#105](https://github.com/WordPress/ai/pull/105)).
- Updated format script to only format JS to avoid random JSON file changes ([#114](https://github.com/WordPress/ai/pull/114)).
- Updated documentation ([#108](https://github.com/WordPress/ai/pull/108), [#112](https://github.com/WordPress/ai/pull/112)).

## [0.1.0] - 2025-11-26
First public release of the AI Experiments plugin, introducing a framework for exploring experimental AI-powered features in WordPress. 🎉

### Added
- Experiment registry and loader system for managing AI features
- Abstract experiment base class for consistent feature development
- Experiment: Title Generation
- Basic admin settings screen with toggle support
- Initial integration with WP AI Client SDK and Abilities API
- Utilities Ability for common AI tasks and testing

[Unreleased]: https://github.com/WordPress/ai/compare/trunk...develop
[1.6.0]: https://github.com/WordPress/ai/compare/1.5.0...1.6.0
[1.5.0]: https://github.com/WordPress/ai/compare/1.4.0...1.5.0
[1.4.0]: https://github.com/WordPress/ai/compare/1.3.0...1.4.0
[1.3.0]: https://github.com/WordPress/ai/compare/1.2.0...1.3.0
[1.2.0]: https://github.com/WordPress/ai/compare/1.1.0...1.2.0
[1.1.0]: https://github.com/WordPress/ai/compare/1.0.2...1.1.0
[1.0.2]: https://github.com/WordPress/ai/compare/1.0.1...1.0.2
[1.0.1]: https://github.com/WordPress/ai/compare/1.0.0...1.0.1
[1.0.0]: https://github.com/WordPress/ai/compare/0.9.0...1.0.0
[0.9.0]: https://github.com/WordPress/ai/compare/0.8.0...0.9.0
[0.8.0]: https://github.com/WordPress/ai/compare/0.7.0...0.8.0
[0.7.0]: https://github.com/WordPress/ai/compare/0.6.0...0.7.0
[0.6.0]: https://github.com/WordPress/ai/compare/0.5.0...0.6.0
[0.5.0]: https://github.com/WordPress/ai/compare/0.4.1...0.5.0
[0.4.1]: https://github.com/WordPress/ai/compare/0.4.0...0.4.1
[0.4.0]: https://github.com/WordPress/ai/compare/0.3.1...0.4.0
[0.3.1]: https://github.com/WordPress/ai/compare/0.3.0...0.3.1
[0.3.0]: https://github.com/WordPress/ai/compare/0.2.1...0.3.0
[0.2.1]: https://github.com/WordPress/ai/compare/0.2.0...0.2.1
[0.2.0]: https://github.com/WordPress/ai/compare/0.1.1...0.2.0
[0.1.1]: https://github.com/WordPress/ai/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/WordPress/ai/tree/0.1.0
