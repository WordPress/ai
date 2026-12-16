# Getting Started with the AI Plugin

This guide is for site owners and administrators setting up the AI plugin for the first time. If you want to build on the plugin, see the [Developer Guide](DEVELOPER_GUIDE.md) instead.

## What the Plugin Is

The AI plugin is where the WordPress Core AI team builds and tests AI tools for WordPress with the community. It is a separate plugin, not part of WordPress core, and it does nothing until you install it, activate it, and turn on the items you want.

Everything in `Settings -> AI` is one of two kinds:

- **Features** are stable and supported. Changes to them avoid breaking existing behavior. Image Generation and Editing is currently the only Feature.
- **Experiments** are early-stage and actively being developed. They may change significantly or be removed in any release.

Both are off by default. The [Feature and Experiment Lifecycle](FEATURE_EXPERIMENT_LIFECYCLE.md) explains how Experiments are evaluated and how they can become Features.

> [!IMPORTANT]
> Try Experiments on a staging site before you enable them on a live site, and re-check them after each plugin update.

## Before You Start

You need:

- WordPress with the Block Editor. The Classic Editor is not supported.
- An AI Connector plugin, such as [Anthropic](https://wordpress.org/plugins/ai-provider-for-anthropic), [Google](https://wordpress.org/plugins/ai-provider-for-google), or [OpenAI](https://wordpress.org/plugins/ai-provider-for-openai). [More connectors](https://wordpress.org/plugins/tags/connector/) are available, including local options such as [Ollama](https://wordpress.org/plugins/ai-provider-for-ollama/).
- An account and API key with that AI provider. Your provider bills you for each request.

## Setup

1. Install and activate the AI plugin.
2. Install and activate an AI Connector plugin.
3. Go to `Settings -> Connectors` and add your API key.
4. Go to `Settings -> AI`. If the page asks you to connect an AI provider or shows an error about AI Connectors, the key is missing or couldn't be verified; see [Troubleshooting](#troubleshooting).
5. Choose what you want help with in the Get started guide at the top of the page, or read the description of each Feature or Experiment below it and turn on the ones you want one by one.

### The Get started guide

On a new install, a guide at the top of `Settings -> AI` walks you through three steps: connect an AI provider, choose what AI helps with, and try a tool. Wapuu leads each step.

The first step sends you to `Settings -> Connectors`. While you are there, a line in the toolbar keeps your place in the guide, and it changes as soon as a provider is connected so you can go straight to the second step.

In the second step you pick one or more use cases, and each one turns on a group of tools together:

| Use case | Turns on | Optional add-on that runs on its own |
| --- | --- | --- |
| Write and publish | Title Generation, Excerpt Generation, Meta Description Generation, Slug Generation, Content Summarization, Block Container Label Generation, and Content Gap Suggestions when an analytics source is connected | Type-ahead Text |
| Edit and translate | Content Resizing, Content Classification, Editorial Notes, Editorial Updates, Revision Change Summary, Content Translation | |
| Images and audio | Image Generation and Editing, Alt Text Generation, Text to Speech | |
| Comments | Suggest Reply | Comment Moderation |
| Chat about your site | AI Workspace, MCP Access | |

Nothing is turned on until you choose it. The first time through, Wapuu suggests one use case to start with: "Images and audio" when your provider can generate images, because Image Generation and Editing is the plugin's stable Feature, and "Write and publish" otherwise. The suggestion is a badge on the card, and the box stays unticked until you tick it.

"Chat about your site" turns on the AI Workspace (a screen where you ask questions about your site and approve any change before it is made) and MCP Access, which exposes your enabled abilities to AI agents over MCP. MCP Access installs and activates the MCP Adapter plugin when it can; on multisite, or where plugin installs aren't allowed, an administrator needs to install it. It needs a provider with a model that can call functions; when yours has none, the card says it needs another provider and cannot be ticked.

Content Gap Suggestions works from the search terms your analytics plugin reports (currently Jetpack Stats), and its Dashboard widget only appears once one is connected. On a site without one, "Write and publish" leaves it out, and you can still turn it on in the list below the guide.

The two add-ons run automatically once enabled, so each is a separate box that starts unticked. Changing your use cases later only turns off tools the guide turned on; tools you enabled yourself are left alone. Once you switch a tool on or off yourself in the list below the guide, it stays as you set it when your use cases change. A use case whose tools you turned on yourself says so on its card ("Already on", or "2 of 6 already on" when only some are), and its box stays unticked until you choose it in the guide.

The third step picks one tool to start with and links to the screen where you can try it. Your other tools are listed below it, along with any add-ons that are now running on their own. If you add a use case after finishing the guide, the third step comes back to show you where to try it.

Select "Hide guide" to put the guide away. It is hidden for your user only, and on a multisite network for that site only. A short line at the top of the page lets you open it again. A site that already has tools turned on starts with the guide collapsed.

## Choosing What to Enable

The info icon next to each item's name in `Settings -> AI`, and the "At a Glance" section of its doc in [`docs/experiments`](experiments/) or [`docs/features`](features/), tells you three things:

- **When it runs.** Most items only send a request to your AI provider when you click a button. A few run on their own once enabled.
- **What it sends.** The content that goes to your AI provider, such as post content, an image, or a comment.
- **How many requests it makes.** This drives your provider bill.

These Experiments run automatically once enabled:

| Experiment | What happens without a click |
| --- | --- |
| [Comment Moderation](experiments/comment-moderation.md) | Every new comment, including comments from site visitors and spam your spam filter hasn't caught, is sent to your AI provider. It can hold comments for moderation. |
| [Type-ahead Text](experiments/type-ahead.md) | Suggestions are requested each time you pause typing in a paragraph. |
| [Content Verification](experiments/c2pa-monitor.md) | Each new JPEG, PNG, or WebP upload is checked for Content Credentials. Nothing is sent to your AI provider. |

Some Experiments change content without a preview after you click their button. [Editorial Updates](experiments/editorial-updates.md) rewrites blocks and saves the post, [Content Translation](experiments/content-translation.md) replaces block text in the editor, and the bulk actions for [Alt Text Generation](experiments/alt-text-generation.md) and [Content Summarization](experiments/summarization.md) save their results directly. Use revisions to review or undo saved changes.

Some Experiments don't call your AI provider but still change how your site behaves. For example, [Markdown Feeds](experiments/markdown-feeds.md) publishes Markdown versions of your public content, and [AI Request Logging](experiments/ai-request-logging.md) stores previews of each AI prompt and response.

## Keeping an Eye on Usage

- Turn on [AI Request Logging](experiments/ai-request-logging.md) to see every AI request made on your site, with the operation, provider, model, and tokens used. Logs are kept until you delete them from `Tools -> AI Request Logs`.
- Check your AI provider's usage dashboard after enabling an Experiment, especially one that runs automatically.
- To stop all requests from one Experiment, turn it off in `Settings -> AI`.

## Troubleshooting

### Features don't appear in the editor

- Check that the item is turned on in `Settings -> AI`.
- Check that an AI Connector is set up in `Settings -> Connectors`. Some items also need a provider that supports a specific capability, such as image generation or vision. The item's description says which.
- Check that you're using the Block Editor.

### My API key is rejected

- Re-enter the key in `Settings -> Connectors` and check for extra spaces.
- Make sure your provider account has billing or credits set up.
- If the key works elsewhere but not on your site, ask in the support forum or GitHub repository for that connector plugin, for example [Anthropic](https://github.com/WordPress/ai-provider-for-anthropic), [Google](https://github.com/WordPress/ai-provider-for-google), or [OpenAI](https://github.com/WordPress/ai-provider-for-openai).

### Something broke and I need to turn the plugin off

- **From the admin:** Go to `Plugins` and deactivate AI. To turn off just one Experiment, disable it in `Settings -> AI`.
- **With WP-CLI:** Run `wp plugin deactivate ai`.
- **Without admin access:** Rename the `wp-content/plugins/ai` folder using FTP or your host's file manager.

`Tools -> Site Health -> Info -> AI Plugin` shows the plugin version, connector status, and which items are enabled. Include it when you ask for help.

## Getting Help

- **Questions and help:** The [plugin's support forum](https://wordpress.org/support/plugin/ai/) or the [#core-ai channel](https://wordpress.slack.com/archives/C08TJ8BPULS) on WordPress Slack.
- **Bugs and feature requests:** [GitHub issues](https://github.com/WordPress/ai/issues).
- **Connector or API key problems:** The support forum or GitHub repository for that AI Connector plugin.
