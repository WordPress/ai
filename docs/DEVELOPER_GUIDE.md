# Developer Guide

Welcome to the AI plugin development guide. This document provides everything you need to know to contribute to the plugin or create your own AI-powered experiments.

## Creating a New Experiment

Experiments are the core building blocks of the AI plugin. Each experiment represents a distinct piece of functionality that may utilize AI capabilities.

### Key Design Principles

1. **Encapsulation**: Each experiment is self-contained and can be reviewed independently
2. **Modularity**: Experiments can be added/removed without affecting core functionality
3. **Extensibility**: Third-party developers can register custom experiments via hooks
4. **Standards Compliance**: All code follows WordPress coding standards

### Step 1: Create Experiment Directory

Create a new directory in `includes/Experiments/` for your experiment:

```bash
mkdir -p includes/Experiments/My_Experiment
```

### Step 2: Create Experiment Class

Create your experiment class by extending `Abstract_Feature`:

```php
<?php
/**
 * My Experiment implementation.
 *
 * @package WordPress\AI\Experiments
 */

namespace WordPress\AI\Experiments\My_Experiment;

use WordPress\AI\Abstracts\Abstract_Feature;
use WordPress\AI\Asset_Loader;

/**
 * My Experiment class.
 *
 * @since 0.1.0
 */
class My_Experiment extends Abstract_Feature {
  /**
   * {@inheritDoc}
   */
  public static function get_id(): string {
    return 'my-experiment';
  }

  /**
   * {@inheritDoc}
   */
  protected function load_metadata(): array {
    return array(
      'label'       => __( 'My Experiment', 'ai' ),
      'description' => __( 'Description of what my experiment does.', 'ai' ),
      // Optional, but recommended: shown under the toggle in Settings > AI.
      'usage'       => array(
        'trigger'  => 'on_demand', // 'automatic', 'on_demand', or 'none'.
        'runs'     => __( 'When you click Generate', 'ai' ),
        'sends'    => __( 'Post content', 'ai' ),
        'requests' => __( 'One request per click', 'ai' ),
      ),
    );
  }

  /**
   * Registers the experiment's hooks and functionality.
   *
   * @since 0.1.0
   */
  public function register(): void {
    // Register your hooks here
    add_action( 'init', array( $this, 'initialize' ) );
    add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
    add_filter( 'the_content', array( $this, 'filter_content' ) );
  }

  /**
   * Registers the experiment's UI hooks.
   *
   * Only runs for users allowed to use the experiment.
   *
   * @since x.x.x
   */
  public function register_ui(): void {
    add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
  }

  /**
   * Registers the experiment's abilities.
   *
   * @since x.x.x
   */
  public function register_abilities(): void {
    $this->register_feature_ability(
      'my-plugin/my-ability',
      array(
        'label'         => __( 'My Ability', 'ai' ),
        'description'   => __( 'Description of what my ability does.', 'ai' ),
        'ability_class' => My_Ability::class, // Your Abstract_Ability subclass.
      )
    );
  }

  /**
   * Initializes the experiment.
   *
   * @since 0.1.0
   */
  public function initialize(): void {
    // Experiment initialization logic
  }

  /**
   * Enqueues and localizes the admin script.
   *
   * @since 0.1.0
   *
   * @param string $hook_suffix The current admin page hook suffix.
   */
  public function enqueue_assets( string $hook_suffix ): void {
    Asset_Loader::enqueue_script( 'my-experiment', 'experiments/my-experiment' );
    Asset_Loader::localize_script(
      'my-experiment',
      'MyExperimentData',
      array(
        'enabled' => $this->is_enabled(),
      )
    );
  }

  /**
   * Filters content.
   *
   * @since 0.1.0
   *
   * @param string $content Post content.
   * @return string Modified content.
   */
  public function filter_content( string $content ): string {
    // Experiment logic here
    return $content;
  }
}
```

#### Describing When an Experiment Runs

The optional `usage` key in `load_metadata()` tells site owners, in short phrases, when the experiment runs, what it sends to the AI provider, and how many requests it makes. Settings > AI shows these phrases in a popover from an info icon next to the experiment's name, and marks experiments whose `trigger` is `automatic` with a "Runs automatically" badge.

- `trigger`: `automatic` if it runs without a user action once enabled (for example on a hook such as `wp_insert_comment`, on each upload, or while typing), even if it never calls an AI provider; `on_demand` if it only runs when a user clicks something; or `none` if it never calls an AI provider and doesn't run on its own.
- `runs`: When it runs, for example "When you click Generate" or "Automatically, on each new comment".
- `sends`: What content goes to the AI provider, for example "Post content, title, and author name". For `none`, use "Nothing".
- `requests`: How many requests it makes, for example "One request per click". Shown as "Requests".
- `details`: For `none`, use this instead of `requests` to describe what it stores or changes, for example "Stores Content Credentials data with each image". Shown as "Details".

Keep the "At a Glance" section of the experiment's doc in `docs/experiments` in sync with these values.

#### Access Control

`register()` is the only required method. `register_ui()` runs only for users allowed to use the feature, or for everyone when the feature does not opt in to access control. Put asset enqueues, columns, row or bulk actions, and admin menu items there. Abilities, meta, frontend output, cron, and REST routes stay in `register()`.

Register your feature's abilities with `register_feature_ability()` so its access control settings apply wherever the ability runs. Abilities registered directly with `wp_register_ability()` are not tied to any feature.

The optional `access_control` metadata key opts the feature in to access control settings. It is opt-in and defaults to `false`. Set `'access_control' => true` only once the feature registers its abilities with `register_feature_ability()` and its UI hooks in `register_ui()`. See [Access Controls](admin/access-controls.md).

If you want a complete end-to-end reference instead of a starter snippet, see the [Custom Experiment Reference](experiments/custom-experiment-reference.md). It points to the in-repo `Example_Experiment` implementation and shows a minimal third-party plugin example using the same extension points.

### Step 3: Register the Experiment

Register your experiment class via the `wpai_default_feature_classes` filter. The built-in experiments are registered through the `Experiments` class, but third-party experiments can be added the same way:

```php
add_filter( 'wpai_default_feature_classes', function( $classes ) {
  $classes[ My_Experiment::get_id() ] = My_Experiment::class;
  return $classes;
} );
```

### Step 4: Add Experiment Documentation

Create a `README.md` in your experiment directory:

```markdown
# My Experiment

Brief description of the experiment.

## At a Glance

- **Type:** Experiment (may change or be removed in any release; try it on a staging site first)
- **Runs without a user action:** Yes, once enabled / No, only when you ask / Doesn't call your AI provider
- **When it runs:** Matches `usage.runs`
- **Sent to your AI provider:** Matches `usage.sends`
- **Requests and data:** Matches `usage.requests` or `usage.details`

## Functionality

- What the experiment does
- How it works
- Any requirements

## Usage

Examples of how to use the experiment.

## Configuration

Any settings or filters available.
```

### Step 5: Decide Where It Sits in the Get Started Guide

The Get started guide on `Settings -> AI` turns tools on in groups called use cases, such as "Write and publish" or "Comments" (see [Getting Started](GETTING_STARTED.md#the-get-started-guide) for the full list). A new Feature or Experiment is in none of them until someone adds it, so decide where it belongs and say which of these applies in your issue or pull request:

- **It joins an existing use case.** Choose this when a site owner who picked that use case would expect the tool to come with it. Add its ID to that use case's `features` in `includes/Onboarding/Use_Cases.php`.
- **It runs on its own.** A tool whose `usage.trigger` is `automatic` never goes in a use case's `features`, because one broad tick should not start something that runs without a click. Offer it as the use case's `addon` instead, which is a separate box that starts unticked. Each use case has room for one add-on.
- **It needs a new use case.** Propose the card before building it: its name, its one-line description, and the tool the guide's third step ("Try it") should point to. Five cards sit as a row of three and a row of two, so a sixth changes the layout and needs a design check.
- **It stays out of the guide.** Tools for developers and for running the site, such as Abilities Explorer, MCP Adapter or AI Request Logging, are reached through "All settings" instead. Say so, so reviewers know it was a decision and not an oversight.

Then update the use case table in [Getting Started](GETTING_STARTED.md#the-get-started-guide) and the tests in `tests/Integration/Includes/Onboarding/`. If the tool needs more from a provider than its `capability` says, as the AI Workspace needs function calling, add that check to `Onboarding::is_feature_supported()` so its card can say it needs another provider. If the tool needs something from the site before it can do anything, as Content Gap Suggestions needs a connected analytics source, add that check to `Use_Cases::can_run_on_this_site()` so the guide only offers and counts the tool where it works.

Two more things to know. Wapuu suggests the first use case that holds a `stable` Feature the provider can run, so promoting an Experiment to a Feature can move the "Wapuu suggests" badge. And an Experiment registered by another plugin is not in the guide unless that plugin adds it with the `wpai_onboarding_use_cases` filter.

### Conditional Experiments

If your experiment has requirements (PHP extensions, other plugins, etc.), check them before attaching runtime hooks. `Abstract_Feature` owns a final constructor, so experiment classes should not implement their own constructor for validation:

```php
class My_Experiment extends Abstract_Feature {
	public function register(): void {
		if ( ! extension_loaded( 'gd' ) ) {
			// Optionally add an admin notice here.
			return;
		}

		add_action( 'init', array( $this, 'initialize' ) );
	}
}
```

`register_ui()` runs separately from `register()`, so if your experiment also implements `register_ui()`, repeat the requirement check there.

## Plugin API

The plugin provides a set of hooks and filters to allow third-party developers to extend its functionality.

### Registering a Custom Experiment

Developers can register their own experiments using the `wpai_register_features` action. This is the primary way to add new functionality to the plugin.

```php
add_action( 'wpai_register_features', function( $registry ) {
	$registry->register_feature( new My_Custom_Experiment() );
} );
```

### Filtering Default Experiments

Modify the list of default experiment classes before they are instantiated:

```php
add_filter( 'wpai_default_feature_classes', function( $feature_classes ) {
  // Add a custom experiment
  $feature_classes[ My_Custom_Experiment::get_id() ] = My_Custom_Experiment::class;

  // Remove a default experiment
  unset( $feature_classes['title-generation'] );

  return $feature_classes;
} );
```

### Disabling an Experiment

Experiments can be disabled using the `wpai_feature_{$feature_id}_enabled` filter:

```php
// Disable a specific experiment by its ID
add_filter( 'wpai_feature_title-generation_enabled', '__return_false' );

// Or with a custom callback
add_filter( 'wpai_feature_title-generation_enabled', function( $enabled ) {
  // Your custom logic here
  return false;
} );
```

### Disabling All Experiments

Disable all experiments at once with the code-level `wpai_features_enabled` filter:

```php
add_filter( 'wpai_features_enabled', '__return_false' );
```

### Preserving Data on Uninstall

Deleting the plugin removes all of its data: the `wpai_request_logs` and `wpai_embeddings` tables, every `wpai_*` option (including any encrypted connector API keys), the plugin's transients, its user meta, and its scheduled events. Deactivating the plugin changes nothing — cleanup only runs on deletion.

To keep that data, return `false` from the `wpai_remove_data_on_uninstall` filter from a plugin or must-use plugin that is still active when the AI plugin is deleted:

```php
add_filter( 'wpai_remove_data_on_uninstall', '__return_false' );
```

On multisite the filter runs once per site, so `get_current_blog_id()` can be used to preserve data for some sites while cleaning others:

```php
add_filter( 'wpai_remove_data_on_uninstall', function( $remove_data ) {
  return 1 !== get_current_blog_id();
} );
```

### Other Hooks

The plugin also includes the following action hooks:

- `wpai_register_features`: Fires after default features are registered, receives `$registry` parameter
- `wpai_features_initialized`: Fires after all enabled features have run `register()`. It does not fire if the loader-level `wpai_features_enabled` filter returns false.

The plugin also includes the following filters:

- `wpai_featured_connectors`: Filters the Connector plugins featured on `Settings -> Connectors`. See [Featured Connector Plugins](FEATURED_CONNECTORS.md#changing-the-featured-list).
- `wpai_onboarding_use_cases`: Filters the use cases offered by the Get started guide on `Settings -> AI`. Each use case has an `id`, `label`, `description`, a `sprite` pose, the `features` it turns on, an optional `addon` for tools that run on their own (with a short `status` phrase such as "comment checks"), an optional `try` pointer, and an optional `suggestion` sentence that Wapuu uses when suggesting the use case as a place to start. Features that are not registered are dropped.

### Editorial Guidelines

When the `wp_knowledge` post type is available, AI abilities can opt into site-wide editorial guidance for tone, copy, image, and other prompt constraints. Each guideline lives in its own published `wp_knowledge` row (for example `guideline-site` or `guideline-copy`) with the text in the post content. The plugin consumes those guidelines; it does not manage the guidelines UI.

Abilities opt in by returning the categories they support:

```php
protected function guideline_categories(): array {
  return array( 'site', 'copy' );
}
```

Supported categories are `site`, `copy`, `images`, and `additional`. Block-specific guidelines can also be included when a block name is supplied to the prompt formatter.

For code that generates prompts outside an ability, use the helper functions:

```php
$xml = WordPress\AI\format_guidelines_for_prompt(
  array( 'site', 'copy' ),
  'core/paragraph'
);

$guidelines = WordPress\AI\get_guidelines();
```

The `wpai_use_guidelines` filter can disable guideline injection, and `wpai_max_guideline_length` controls the per-category character limit.

### Asset Loading

The plugin provides a utility class for loading assets. This uses `wp-scripts` to build assets which are expected to live within the `src/` directory. They will then be built into the `build-scripts/` directory, where the asset loader will look for the files, pulling in the proper dependencies and versioning.

```php
use WordPress\AI\Asset_Loader;

/**
 * Enqueue a script.
 *
 * First argument is the script handle.
 * The second argument is the script file name.
 * The optional third argument is a boolean to include the core abilities script.
 * This script file name should be in the build-scripts/ directory.
 * The source script files should be in the src/ directory. If needed,
 * you can add the entry point to the webpack.config.js file.
 */
Asset_Loader::enqueue_script( 'my-experiment', 'experiments/my-experiment' );

/**
 * Enqueue a style.
 *
 * First argument is the style handle.
 * The second argument is the style file name.
 * This style file name should be in the build-scripts/ directory.
 * The source style files should be in the src/ directory. If needed,
 * you can add the entry point to the webpack.config.js file.
 */
Asset_Loader::enqueue_style( 'my-experiment', 'experiments/my-experiment' );

/**
 * Localize a script.
 *
 * First argument is the script handle.
 * The second argument is the data object name.
 * The third argument is the data to localize.
 * In this example, the data will be available in the script as `aiMyExperimentData`.
 */
Asset_Loader::localize_script(
  'my-experiment',
  'MyExperimentData',
  array(
    'my_data' => 'my data',
  )
);
```

## Development Workflow

### 1. Create a Feature Branch

```bash
git checkout -b feature/my-feature-name
```

### 2. Implement Your Experiment

Follow the steps in [Creating a New Experiment](#creating-a-new-experiment) above to build your experiment.

### 3. Write Tests

Add or update tests for your code in the existing test suite under `tests/Integration/`:

```php
<?php
namespace WordPress\AI\Tests\Integration\Experiments\My_Experiment;

use WordPress\AI\Experiments\My_Experiment\My_Experiment;
use WP_UnitTestCase;

class My_Experiment_Test extends WP_UnitTestCase {
  public function test_experiment_metadata() {
    $this->assertEquals( 'my-experiment', My_Experiment::get_id() );

    $experiment = new My_Experiment();
    $this->assertNotEmpty( $experiment->get_label() );
  }
}
```

### 4. Quality Checks & Testing

Before submitting, ensure all quality checks pass. See [CONTRIBUTING.md](../CONTRIBUTING.md) for the complete list of required checks including:
- Coding standards validation
- Static analysis
- Unit tests
- E2E tests

### 5. Submit Pull Request

Push your branch and create a pull request. Follow the contribution guidelines in [CONTRIBUTING.md](../CONTRIBUTING.md) for:
- Branch naming conventions
- Commit message format
- Pull request requirements
- Code review process

## Merge Strategy

### Squash Merging

This project makes use of squash merges from PR branches to the `develop` branch and as such we've disabled the "Allow merge commits" and "Allow rebase merging" in the repo so that anyone merging will be forced into the "Allow squash merging" approach.

An example of a squash merge from #359 can be seen in 4c9699f, while an example of the prior approach of a merge commit from #311 can be seen in e63d8c0.

### Squash Merge Commit Title and Description

As you squash merge a PR, where reasonable please update the title of the squash merge commit to be a good top-level summary of the change (removing extraneous `[WIP]`, `Fixes Issue ###`, and other non-helpful text).  The ideal format here would be like "New Experiment: Comment Moderation" so that reviewing the commit history on `develop` can quickly comprehend the changes happening.

Remove any commit messages from the PR that end up in the commit description, replacing them with the Changelog entry(ies) in the PR description.  If there's no Changelog entry in the PR description, then please do your best to generate that changelog entry from your perspective in what's happening in the PR.

With this approach, when we get into the [release process](RELEASE_INSTRUCTIONS.md) we can much more quickly build a release changelog by leveraging the squash merge commit titles.

A minute of your time when merging a PR to appropriately set the squash merge commit title and description will save many others even more time when reviewing changes in `develop` and when building a release.  Thanks for helping others save time!

### Merging PRs

All members of the [ai-maintainers team](https://github.com/orgs/WordPress/teams/ai-maintainers) within the WordPress org on GitHub have the ability to review and merge PRs.  If you are not a maintainer but have reviewed a PR and are confident in the code, approve the PR and comment pinging @wordpress/ai-maintainers or a specific maintainer who has been involved in the PR.  Once a maintainer confirms there are no objections, you are free to merge the PR into `develop`.

Most PRs will be automatically assigned a release milestone, but please make sure your merged PR was assigned one.  Doing so creates the historical legacy of what code landed when, and makes it possible for all project contributors (even non-technical ones) to access this information.

### Joining the ai-maintainers team

If you have 2-3 meaningful accepted contributions, ask in the [#core-ai Slack channel](https://wordpress.slack.com/archives/C08TJ8BPULS) to get added to a specific section of the CODEOWNERS file so you're auto-assigned for PR reviews.

If you have 3-5 meaningful PR reviews after being added to CODEOWNERS, ask in the [#core-ai Slack channel](https://wordpress.slack.com/archives/C08TJ8BPULS) to get added to the ai-maintainers team.

### Closing PRs

Sometimes, a PR may not be mergeable, no matter how much additional effort is applied to it (e.g. out of scope).  In these cases, it’s best to communicate with the contributor graciously while describing why the PR was closed, this encourages productive future involvement.

Make sure to:

1. Thank the contributor for their time and effort.
2. Fully explain the reasoning behind the decision to close the PR.
3. Link to as much supporting documentation as possible.

If you’d like a template to follow:

> Thanks \_\_\_\_ for the time you’ve spent on this PR.
>
> I’m closing this PR because \_\_\_\_. To clarify further, \_\_\_\_.
>
> For more details, please see \_\_\_\_ and \_\_\_\_.

---

## Additional Resources

For more detailed information on plugin architecture, creating experiments, and development workflows, see:

- [Contributing Guidelines](../CONTRIBUTING.md) - Code standards and contribution process
- [Architecture Overview](ARCHITECTURE_OVERVIEW.md) - Comprehensive guide to plugin architecture
- [Testing Strategy](TESTING.md) – Testing philosophy and guidelines
- [Testing REST API Strategy](TESTING_REST_API.md) – Guidelines specific to testing REST API integrations
- [Experiment Framework](experiments/experiment-framework.md) - How experiments are registered, toggled, and initialized
- [Multi-Provider Support](experiments/multi-provider-support.md) - Provider detection, model preference, and fallback behavior
- [Example Experiment](../includes/Experiments/Example_Experiment/README.md) - Reference implementation
- [Custom Experiment Reference](experiments/custom-experiment-reference.md) - Documented example for extending the plugin
- [Embeddings: Architecture and Developer API](experiments/embeddings.md) - Generating embeddings through the PHP AI Client, the storage/CRUD layer, and the comparison/ranking helpers built on top of them
- [Decisions](DECISIONS.md) - Asking an AI model typed questions (yes/no, one of a list, a score) and getting bounded answers
- [Release Instructions](RELEASE_INSTRUCTIONS.md) - Checklist steps for releasing versions of the plugin
- [WordPress Plugin Handbook](https://developer.wordpress.org/plugins/)
- [Feature and Experiment Lifecycle](FEATURE_EXPERIMENT_LIFECYCLE.md) - Defines how new Experiments land in the plugin and how they could graduate towards WordPress core
- [Featured Connector Plugins](FEATURED_CONNECTORS.md) - Connector authors may request consideration as a featured Connector.
- [WordPress AI Team](https://make.wordpress.org/ai/)

### Getting Help

- **GitHub Issues**: Report bugs or request features
- **WordPress Slack**: Join the `#core-ai` channel in Slack, see the [WordPress Slack page](https://make.wordpress.org/chat/) for signup information; it is free to join.
- **Make WordPress AI**: https://make.wordpress.org/ai/
