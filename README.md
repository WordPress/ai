# WordPress AI

![AI](https://github.com/WordPress/ai/blob/trunk/.wordpress-org/banner-1544x500.png)

![Required PHP Version](https://img.shields.io/wordpress/plugin/required-php/ai?label=Requires%20PHP) ![Required WordPress Version](https://img.shields.io/wordpress/plugin/wp-version/ai?label=Requires%20WordPress) ![WordPress Tested Up To](https://img.shields.io/wordpress/plugin/tested/ai?label=WordPress) [![GPL-2.0-or-later License](https://img.shields.io/github/license/wordpress/ai.svg)](https://github.com/WordPress/ai/blob/trunk/LICENSE.md?label=License)

![WordPress.org Rating](https://img.shields.io/wordpress/plugin/rating/ai?label=WP.org%20Rating) ![WordPress Plugin Downloads](https://img.shields.io/wordpress/plugin/dt/ai?label=WP.org%20Downloads) ![WordPress Plugin Active Installs](https://img.shields.io/wordpress/plugin/installs/ai?label=WP.org%20Active%20Installs) [![WordPress Playground Demo](https://img.shields.io/wordpress/plugin/v/ai?logo=wordpress&logoColor=FFFFFF&label=Live%20Demo&labelColor=3858E9&color=3858E9)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/WordPress/ai/trunk/.wordpress-org/blueprints/blueprint.json)

[![Test](https://github.com/WordPress/ai/actions/workflows/test.yml/badge.svg)](https://github.com/WordPress/ai/actions/workflows/test.yml) [![Plugin Check](https://github.com/WordPress/ai/actions/workflows/plugin-check.yml/badge.svg)](https://github.com/WordPress/ai/actions/workflows/plugin-check.yml) [![Dependency Review](https://github.com/WordPress/ai/actions/workflows/dependency-review.yml/badge.svg)](https://github.com/WordPress/ai/actions/workflows/dependency-review.yml)

> AI features and experiments for WordPress. Modular framework for testing AI capabilities.

## Description

The AI plugin provides a set of opt-in AI features for authors, editors, and admins directly within WordPress. It serves as a reference implementation for developers, agencies, and hosts looking to build or extend AI-powered workflows using building blocks from the WordPress AI team (as [*part of the **AI Building Blocks for WordPress** initiative*](https://make.wordpress.org/ai/2025/07/17/ai-building-blocks)).

New to WordPress AI? Take the [AI-Powered WordPress course](https://learn.wordpress.org/course/ai-powered-wordpress/) to learn how to configure the plugin, use its features, and understand the building blocks behind them.

> [!NOTE]
> Nothing is enabled when you activate the plugin. Each item in `Settings -> AI` is either a stable **Feature** (currently Image Generation and Editing) or an **Experiment**. Experiments may change, move, or be removed in any release, and a few run automatically once enabled. Try Experiments in a staging environment before using them on a production site, and follow the plugin's development closely if adopting early. See the [Feature and Experiment Lifecycle](docs/FEATURE_EXPERIMENT_LIFECYCLE.md) for details, and the [Getting Started guide](docs/GETTING_STARTED.md) for setup and troubleshooting.

## Overview

* **Purpose:** Demonstrate and deliver AI features by combining the AI Building Blocks ([PHP AI Client SDK](https://github.com/WordPress/php-ai-client), [Abilities API](https://github.com/WordPress/abilities-api)) into a unified WordPress experience.
* **Scope:** Reference implementations, user-facing AI features, and experimental capabilities for testing and feedback.
* **Audience:** WordPress users, content creators, site administrators, and developers learning the AI APIs.

This [Canonical Plugin](https://make.wordpress.org/core/2022/09/11/canonical-plugins-revisited/) is built following the [Features as Plugins model](https://make.wordpress.org/core/handbook/about/release-cycle/features-as-plugins/). The community will help evaluate which features could evolve toward inclusion in WordPress core based on testing, feedback, and adoption.

### Editor Support

> [!IMPORTANT]
> The AI plugin is built exclusively for the Block Editor (aka Gutenberg).

The AI plugin does not currently support the Classic Editor plugin or other non-Block Editor editing experiences.

This is an intentional project decision.  The Block Editor has been the default WordPress editing experience since WordPress 5.0, released in December 2018, and continues to be the primary editor actively developed by the WordPress project.  Focusing on a single editing experience allows contributors to move faster, explore new AI-powered workflows, and build deeper integrations without the overhead of maintaining multiple editor implementations.

While the Classic Editor plugin remains widely used, the AI plugin is focused on the future direction of WordPress editing and content creation.  Contributors interested in bringing AI functionality to the Classic Editor are welcome to explore and maintain those integrations, but support for Classic Editor is not currently planned by the plugin's maintainers.

## Design Goals

1. **Showcase integration** – Demonstrate how all Building Blocks work together (e.g., connects to providers via PHP AI Client integration).
2. **User-focused** – Deliver practical AI features users can use today, integrated seamlessly into Gutenberg (block & site editors) and WordPress admin flows. Minimal setup required prioritizes user control, with manual review defaults before automation.
3. **Experimentation lab** – Test new AI capabilities and gather feedback.
4. **Path to core** – Explore which features should become part of WordPress.

## Features and Experiments

Everything is opt-in and off by default. Features are stable and supported; Experiments are early-stage and may change or be removed without notice. Experiments marked "runs automatically" can send requests to your AI provider without anyone clicking a button once they're enabled. Each doc below includes an "At a glance" summary of when it runs, what it sends to your AI provider, and how many requests it makes.

### Feature

* **[Image Generation and Editing](docs/features/image-generation.md)** - Create and edit images from post content in the editor, also via the Media Library.

### Experiments

* **[Abilities Explorer](docs/experiments/abilities-explorer.md)** – Discover, inspect, test, and document all abilities registered via the WordPress Abilities API.
* **[AI Request Logging and Usage Limits](docs/experiments/ai-request-logging.md)** – Logs AI requests for observability and debugging, and sets monthly token limits for the whole site or for each plugin and theme. A plugin or theme that exceeds its own limit has its AI requests blocked until the next month.
* **[AI Workspace](docs/experiments/ai-workspace.md)** - Hold a multi-step conversation about your own site from its own admin screen. The assistant searches and reads your content, answers questions about the site, links the admin screen for a task, and proposes new drafts and templates or changes to posts and the site title and tagline, which happen only once you approve them. It also adds an AI fallback and an "Ask in AI Workspace" row to the command palette.
* **[Alt Text Generation](docs/experiments/alt-text-generation.md)** - Generates descriptive alt text for images using AI vision models.
* **[Block Container Label Generation](docs/experiments/block-container-label-generation.md)** - Generates short List View labels for Group, Columns, and other container blocks.
* **[Comment Moderation](docs/experiments/comment-moderation.md)** (runs automatically) - Automatically moderate comments based on toxicity detection and sentiment analysis, and give each comment a value score. Includes guest comments by default. Optional draft checks send comment text after a pause or before submission so readers can revise it before posting.
* **[Connector Approval](docs/experiments/connector-approval.md)** - Require explicit administrator approval before plugins or themes can use AI connectors configured on this site.
* **[Content Classification](docs/experiments/content-classification.md)** – Suggests relevant tags and categories to organize content.
* **[Content Gap Suggestions](docs/experiments/content-gap-suggestions.md)** - Suggests new post ideas on the dashboard from search patterns in a connected analytics plugin (Jetpack Stats only for now), creating drafts for review.
* **[Content Resizing](docs/experiments/content-resizing.md)** - Shorten, expand, or rephrase selected block content.
* **[Content Summarization](docs/experiments/summarization.md)** - Summarizes long-form content into digestible overviews.
* **[Content Translation](docs/experiments/content-translation.md)** - Translates paragraph and heading blocks, and optionally the post title, into a selected language from the post editor.
* **[Content Verification](docs/experiments/c2pa-monitor.md)** (runs automatically) – Detects [C2PA Content Credentials](https://c2pa.org/) in uploaded images and stores the raw manifest plus a structured record alongside the attachment.
* **[Custom Abilities](docs/experiments/custom-abilities.md)** - Gates the plugin's general-purpose WordPress Abilities behind a single opt-in toggle.
* **[Editorial Notes](docs/experiments/editorial-notes.md)** - Reviews post content block-by-block and adds Notes with suggestions for Accessibility, Readability, Grammar, and SEO.
* **[Editorial Updates](docs/experiments/editorial-updates.md)** - Apply pending editorial notes to content and save the post, without a preview.
* **[Excerpt Generation](docs/experiments/excerpt-generation.md)** - Generates excerpt suggestions from content.
* **[Internal Link Suggestions](docs/experiments/internal-links.md)** – Suggests links to related published posts and pages using embeddings and AI-selected anchor text. Editors review and accept each link; configured content embeddings stay synchronized in the background.
* **[Key Encryption](docs/experiments/key-encryption.md)** - Encrypts AI provider API keys at rest using bundled libsodium encryption. Keys are transparently decrypted on read and re-encrypted on write. Requires `WP_SECRETS_KEY` in `wp-config.php`. Disabling the experiment or deactivating the plugin restores plaintext keys.
* **[Markdown Feeds](docs/experiments/markdown-feeds.md)** - Serves your public content as Markdown for AI agents and other machine readers.
* **[MCP Access](docs/experiments/mcp-adapter.md)** - Controls which abilities AI agents can use over the Model Context Protocol (MCP). Installs and activates the MCP Adapter plugin when enabled.
* **[Meta Description Generation](docs/experiments/meta-description.md)** - Generates meta description suggestions and integrates those with various SEO plugins.
* **[Revision Change Summary](docs/experiments/revision-change-summary.md)** - Summarizes what changed between two revisions of a post in plain language, on the visual and classic revisions screens.
* **[Slug Generation](docs/experiments/slug-generation.md)** - Suggests SEO-friendly permalink slugs from post title or content, in the permalink popover and the pre-publish panel.
* **[Suggest Reply](docs/experiments/suggest-reply.md)** - Adds a "Suggest Reply" action to the Comments screen and Activity widget, enabling moderators to quickly generate comment reply suggestions.
* **[Table Caption Generation](docs/experiments/table-caption-generation.md)** - Suggests a concise caption for a Table block using its cells and nearby post content, for you to review and edit before applying.
* **[Text to Speech](docs/experiments/text-to-speech.md)** - Generates an audio version of a post that visitors can listen to instead of reading.
* **[Title Generation](docs/experiments/title-generation.md)** -  Generates title suggestions from content.
* **[Type-ahead Text](docs/experiments/type-ahead.md)** (runs automatically) – Contextual type-ahead assistance for suggestions while typing.
* **[WebMCP](docs/experiments/webmcp.md)** - Lets an agent browser work in the block editor through WebMCP, with every change visible on the page as it happens.

### Under the Hood

These building blocks power the Features and Experiments above; they aren't toggled individually.

* **Dashboard Widgets** - AI Status and AI Capabilities widgets, plus framework for registering new ones.
* **[Experiment Framework](docs/experiments/experiment-framework.md)** - Opt-in system that lets you enable only the AI features you want to use.
* **Guidelines** - Allows abilities to respect site-wide editorial standards.
* **[Multi-Provider Support](docs/experiments/multi-provider-support.md)** - Works with AI Connector plugins for providers such as OpenAI, Google, and Anthropic.

## Provider Setup

The AI plugin does not include provider credentials or provider implementations by itself. To use AI-powered features, install and activate at least one AI Connector plugin, then configure its credentials in `Settings -> Connectors`. Features may appear unavailable until a connector is installed, authenticated, and capable of the required operation.

Provider connector plugins include [Anthropic](https://wordpress.org/plugins/ai-provider-for-anthropic), [Google](https://wordpress.org/plugins/ai-provider-for-google), [OpenAI](https://wordpress.org/plugins/ai-provider-for-openai), and [others](https://wordpress.org/plugins/tags/connector/).

Building a Connector plugin?  Review the [Featured Connector criteria and submission process](docs/FEATURED_CONNECTORS.md).

## Roadmap

You can view the active plugin roadmap in a filtered view in the WordPress AI [GitHub Project Board](https://github.com/orgs/WordPress/projects/240/views/1).

Overview of planned features:

* **AI Playground** – Experiment with different AI models and providers.
* **Content Assistant** – AI-powered writing and editing in Gutenberg.
* **Workflow Automation** – AI-driven task automation.

## Developer Experience

The AI plugin is meant to be studied, forked, and extended.  If you’re a host or agency, you can install and configure AI Connector plugins on behalf of your users so they don’t need to bring their own API keys.

If you’re a plugin developer, you’ll be able to:

* Read the [Contributing Guide](CONTRIBUTING.md) for detailed development information.
* Read the [Developer Guide](docs/DEVELOPER_GUIDE.md) to learn how to contribute to the plugin or create your own AI-powered experiments.
* Study the [Custom Experiment Reference](docs/experiments/custom-experiment-reference.md) for an end-to-end extension example.
* Register new AI abilities.
* Override default behavior with custom filters.
* Reuse the same building blocks in your own plugins.

## How to Get Involved

We want everyone's input! Whether you're an author, editor, educator, researcher, accessibility expert, user, or someone with strong feelings about AI, all are welcome.

Anyone contributing to the AI plugin is expected to conduct themselves in accordance with the WordPress project's [Code of Conduct](https://github.com/WordPress/.github/blob/trunk/CODE_OF_CONDUCT.md).

* **Discuss:** [`#core-ai` channel](https://wordpress.slack.com/archives/C08TJ8BPULS) on WordPress Slack.
* **Ideate:** Propose and comment on [GitHub discussions](https://github.com/WordPress/ai/discussions).
* **Design:** [Share feedback](https://github.com/WordPress/ai/issues) on UX flows and accessibility.
* **Test:** Try features as they're [released](https://github.com/WordPress/ai/releases) and [report feedback](https://github.com/WordPress/ai/issues).

### Maintainers

Maintainers for this repo are [Darin Kotter (@dkotter)](https://github.com/dkotter) and [Jeff Paul (@jeffpaul)](https://github.com/jeffpaul); all can be reached using the [@WordPress/ai-maintainers](https://github.com/orgs/WordPress/teams/ai-maintainers) team.

View the [Credits](CREDITS.md) file for a full list of maintainers, contributors, and libraries for the AI plugin.
