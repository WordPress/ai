# Topic Pages

Topic Pages adds a guide to existing category archives in block themes. Enable the experiment in **Settings → AI** after connecting a text-generation provider. Generation runs only when an editor clicks Generate or Regenerate; provider charges may apply.

Categories qualify with **at least five public, password-free posts**, including posts in child categories. Enabling the experiment makes no AI requests.

## At a Glance

- **Type:** Experiment; may change or be removed. Try it on a staging site first.
- **Runs without a user action:** No AI requests. Eligible archives show a database-generated timeline automatically.
- **When it runs:** When an editor clicks Generate or Regenerate in a category-specific template in the Site Editor.
- **Sent to your AI provider:** The category name and selected public post IDs, titles, dates, and excerpts (up to 20 posts and 60 KB), plus site and copy guidelines when configured.
- **Requests and data:** One text-generation request per regenerated section, using up to 20 posts and 60 KB of article text.
- **Good to know:** Publish section is required to publish a preview. Discard preview keeps the published text. Provider charges may apply.

## Sections

| Section | Sources | Display |
| --- | --- | --- |
| Summary | Latest five posts | One short paragraph about the current situation, without source links |
| Narrative overview | Up to 20 posts sampled across publication dates | Two connected paragraphs, without internal headings |
| Timeline | Up to ten real posts sampled across publication dates; no AI | Publication date and linked title, oldest first |
| Latest posts | Theme's existing Query Loop | Normal archive list and pagination |

Each AI request receives at most 60 KB of post text. Sampling includes the first and latest posts; it shows coverage over time, not an AI ranking of importance. The overview and timeline disclose that they use selected posts.

## Review replacements

From **Posts → Categories**, edit an eligible category and follow the **Topic Pages** link to its template in the Site Editor. If the category has no template yet, the link opens **Templates**. Choose **Add Template → Category Archives → For a specific item** and select the category. You can also open **Templates** from **Appearance → Editor**.

A new empty template for an eligible category starts with the theme’s archive layout and the **Topic Summary**, **Topic Overview**, and **Topic Timeline** blocks. This only happens during creation; existing templates and supplied non-empty layouts are preserved. If you already have a category-specific template, add the Topic blocks where they fit your layout.

Select Summary or Overview and open **Settings → Block → Topic content**. The category is taken from the template. The canvas shows the pending preview, or the published text when no preview exists. The Timeline block shows real posts without an AI request.

- **Generate summary** or **Generate overview** creates a private preview. Each button changes to **Regenerate summary** or **Regenerate overview** once that section has content. Only the requested section shows a spinner during generation.
- **Publish section** publishes the selected section immediately.
- **Discard preview** removes the preview and keeps the published text.
- The Site Editor toolbar’s **Save** button saves the template layout. It does not publish pending topic text.

Generation and publishing stay in the Site Editor. Users need Site Editor access and permission to manage the category. Shared archive templates can display topic blocks on the public site, but generation and canvas previews require a template for a specific category. There is no category picker in this version.

In a standard WordPress installation, Administrators have Site Editor access; Editors do not. This starter interface does not change role permissions. Editors who can manage categories can still use the REST endpoint and generation ability through other tools.

Previews survive a page reload. An invalid preview cannot be published. Its source warning explains why, and the canvas shows the valid published version when one exists. Regenerate or discard the invalid preview to continue. Returning to a category template reloads its review state. A failed action’s error stays with its section. Provider failures leave saved content unchanged. If another editor changes the guide, load the latest version before continuing.

If topic content fails to reload, choose **Load latest version** before generating, publishing, or discarding a preview. The template layout can still be saved.

Creating a category template makes its initial layout public immediately, following WordPress’s native template flow. Later layout changes still need toolbar Save. Category slugs that would make the template slug longer than WordPress’s 200-byte limit must be shortened before creation.

The preset archive template keeps the theme's header, footer, and post list. Category-specific templates take priority. Blocks can also be placed manually in archive templates. They inherit the current archive’s term and render nothing outside a supported term archive. There is no category selector or search endpoint. Classic themes require a separate block placement; the preset applies only to block themes. Some pattern-only archive layouts still require placing the blocks manually.

## Developer notes

`Sources` selects bounded public excerpts. `Topic_Overview` makes and validates provider requests. `Store` keeps approved text and private previews in `_wpai_topic_page` term metadata. `Controller` provides authenticated REST actions. `Template` registers the preset through WordPress's template API.

The starter Site Editor interface and automatic template setup support categories only. `wpai_topic_pages_taxonomies` still extends the source layer, generation ability, REST endpoint, and public Topic blocks to other public taxonomies, but it does not add a Site Editor interface or preset for them. That broader interface remains V1 follow-up work.

`GET /ai/v1/topic-pages/<id>` returns review state, including `can_publish` and `publish_error` for each section. These use the same source and content checks as publication. `POST` accepts `action` (`generate`, `save`, `discard`), `section` (`summary`, `overview`), and `revision`. Writes require category-management permission; browser requests use REST nonces.

Every generation creates a private preview, including the first one. Publish section is always required to publish AI text. Public rendering makes no provider requests. The timeline appears immediately for eligible categories and needs no AI generation. Cached samples contain only post IDs and are invalidated when sources change. Every post supplied to the provider remains tracked, including uncited context. Withdrawn sources hide affected text without deleting it.

Explicit topic selection and search, embeddings, editable AI prose, and automatic generation are outside this first version.
