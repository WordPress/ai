# AI Request Logging and Usage Limits

## Summary
Provides an opt-in observability surface that records every AI request (provider, model, duration, token counts, status, and request source) and exposes them through a React-powered dashboard under `Tools → AI Request Logs`. Because usage is counted from the logs, the experiment also adds `Tools → AI Usage Limits`, where administrators set monthly token limits for the whole site and for each plugin or theme. When enabled, the SDK's HTTP transporter is wrapped with a logging decorator using the public `setHttpTransporter()` API, and the AI Client generation events are used to log providers that send requests through their own transport.

## At a Glance

- **Type:** Experiment (may change or be removed in any release; try it on a staging site first)
- **Runs without a user action:** Doesn't call your AI provider
- **When it runs:** Records every AI request that filters through the WP AI Client
- **Sent to your AI provider:** Nothing
- **Requests and data:** Keeps prompt and response previews until you delete them. With a monthly token limit set, shows admin notices and emails the site admin as usage nears and passes it. A limit for a single plugin or theme also blocks its AI requests until the next month
- **Good to know:** Logs include the user who made each request and are kept until you delete them from Tools > AI Request Logs.

## Key Hooks & Entry Points
- `WordPress\AI\Experiments\AI_Request_Logging\AI_Request_Logging::register()`:
  - Calls `AI_Request_Log_Manager::init()` to ensure the log table schema is synchronized and the cleanup cron exists.
  - Calls `Logging_Integration::init()` so the SDK transporter is wrapped only while the feature is enabled.
  - `rest_api_init` → registers `WordPress\AI\Logging\REST\AI_Request_Log_Controller`, which exposes `/ai/v1/logs`, `/summary`, `/filters`, and per-log endpoints.
  - `admin_menu` → registers `WordPress\AI\Logging\AI_Request_Log_Page`, which adds the `Tools → AI Request Logs` submenu and enqueues assets, and `WordPress\AI\Logging\Usage_Limits_Page`, which adds `Tools → AI Usage Limits`.
- Database + cleanup are handled inside `AI_Request_Log_Manager::init()` (schema-version-gated table sync, cron scheduling, option storage).

## Architecture
The logging system uses the decorator pattern to wrap the SDK's HTTP transporter:

1. `Logging_Integration::init()` is called from the feature registration flow when the experiment is enabled.
2. On `wp_loaded` or `admin_init`, `Logging_Integration::wrap_transporter()`:
   - Gets the current transporter from `AiClient::defaultRegistry()`
   - Creates a `Logging_Http_Transporter` decorator around it
   - Uses `registry->setHttpTransporter()` to swap in the logging version
3. All subsequent AI requests go through the logging transporter, which records metrics before delegating to the underlying transporter.
4. `Logging_Http_Transporter` also inspects the PHP call stack to record whether the request was initiated by a plugin, mu-plugin, theme, or WordPress core file when that can be determined.
5. Data extraction is handled by `Log_Data_Extractor`, which parses request/response payloads and extracts provider, model, tokens, and previews.

Providers that send requests through their own transport (for example one that proxies to a localhost sidecar) never reach the transporter, so `Logging_Event_Listener` covers them using the core `wp_ai_client_{before,after}_generate_result` and `wp_ai_client_{before,after}_generate_embedding` actions, which fire for every provider:

1. The before-event starts tracking the generation (provider, capability, start time). Generations can nest, so they are tracked as a stack.
2. Whenever a row is written (`wpai_request_logged`) for the provider of the innermost generation, that generation is marked as logged. This covers the transporter and any provider that writes its own row via `log_ai_request()`. Rows for other providers, and writes that fail, do not count.
3. The after-event writes a row (with `context.logged_via` set to `generation_event`) only if nothing was logged for that generation.

Core only fires the after-events on success, so failed generations from custom-transport providers are not logged.

Transporter rows label `operation` as `{provider}:{endpoint}` (for example `openai:responses`). Rows written by `Logging_Event_Listener` have no request URL to derive an endpoint from, so they use `{provider}:{capability}` instead (for example `codex:text_generation`).

This approach uses the SDK's public API rather than reflection or internal hacks, making it resilient to SDK updates.

## Public API
Consumers that surface abilities themselves — an MCP server, or code invoking an ability directly — can record their own requests instead of shipping a parallel log.

### `WordPress\AI\log_ai_request()`
Writes an entry to the same log the experiment populates. Returns the log identifier on success, or `false` when the experiment is disabled or the write failed, so it is safe to call unconditionally.

```php
\WordPress\AI\log_ai_request( array(
    'type'        => 'mcp_tool',       // Required. One of AI_Request_Log_Manager::get_types().
    'operation'   => 'example/tool',   // Required. Non-empty string.
    'status'      => 'success',        // Required. Non-empty string.
    'provider'    => 'openai',
    'model'       => 'gpt-5-nano',
    'duration_ms' => 120,
    'context'     => array( 'input_preview' => '…' ),
) );
```

`type`, `operation`, and `status` are validated: anything else triggers `_doing_it_wrong()` and no row is written. `type` must be one of the values `AI_Request_Log_Manager::get_types()` returns — `ai_client` (generations made through the AI Client SDK), `mcp_tool`, `ability`, or `agent` (the AI Workspace agent's tool calls and proposal events; see [AI Workspace](ai-workspace.md#auditing-with-the-ai-request-log)). A row carrying an unlisted type could never be filtered through the REST API, and `operation` and `status` are stored in columns that cannot be null.

The REST `type` filter enum is derived from `get_types()`, so the read and write sides cannot drift apart.

## Action Hooks

### `wpai_request_logged`
Fires after an entry is written, with the log identifier and the stored row. Lets consumers react to logged requests without polling the REST endpoint.

```php
add_action( 'wpai_request_logged', function( $log_id, $data ) {
    if ( 'error' === $data['status'] ) {
        // Alert on failed AI requests.
    }
}, 10, 2 );
```

## Filter Hooks
The logging system exposes several filter hooks for extensibility:

### `wpai_request_log_providers`
Filters the provider detection patterns. The default map is derived from the connectors registry — every `ai_provider` connector contributes a host-substring pattern equal to its slug (with `google` matching `googleapis` since its API runs on a different domain). This filter is the extension point for non-connector providers or for connectors whose slug doesn't appear in their API host (for example, a connector whose API is served from an unrelated domain).

```php
add_filter( 'wpai_request_log_providers', function( $patterns ) {
    $patterns['my_provider'] = array( 'my-api.com', 'api.myprovider.io' );
    return $patterns;
} );
```

### `wpai_request_log_context`
Filters the log context data before it's stored. Allows adding custom context or removing sensitive data.

```php
add_filter( 'wpai_request_log_context', function( $context, $decoded, $log_data ) {
    $context['custom_field'] = 'custom_value';
    unset( $context['sensitive_field'] );
    return $context;
}, 10, 3 );
```

### `wpai_request_log_tokens`
Filters the extracted token usage. Allows custom providers to supply their own token extraction logic.

```php
add_filter( 'wpai_request_log_tokens', function( $tokens, $response ) {
    if ( isset( $response['my_token_field'] ) ) {
        $tokens['input'] = $response['my_token_field']['in'];
        $tokens['output'] = $response['my_token_field']['out'];
    }
    return $tokens;
}, 10, 2 );
```

### `wpai_request_log_kind`
Filters the detected request kind (text, image, embeddings, audio, metadata).

```php
add_filter( 'wpai_request_log_kind', function( $kind, $provider, $path, $payload ) {
    if ( false !== strpos( $path, '/my-custom-endpoint' ) ) {
        return 'custom';
    }
    return $kind;
}, 10, 4 );
```

### `wpai_request_log_retention_days`
Filters the time-based retention period in days. Logs are retained indefinitely by default (the filter returns `0`). Return a positive integer to delete entries older than that many days during the daily cleanup.

```php
add_filter( 'wpai_request_log_retention_days', function() {
    return 30;
} );
```

### `wpai_monthly_token_limit`
Filters the monthly token limit used for usage warnings. Defaults to the **Monthly token limit** setting. Return `0` to turn the warnings off. While this filter is in use, the AI Usage Limits screen shows its limit as read-only, and only the alert threshold can be changed there.

```php
add_filter( 'wpai_monthly_token_limit', function() {
    return 2000000;
} );
```

### `wpai_usage_limit_send_email`
Filters whether to email administrators when usage reaches the alert threshold or the monthly limit. Receives the usage status as the second argument. Return `false` to keep the admin notice but skip the email. Also covers the email sent when a plugin or theme is blocked by its own limit; that status has a `source` key.

### `wpai_usage_limit_block_requests`
Filters whether to block AI requests once this month's usage exceeds the monthly limit. Defaults to `false`, so exceeding the limit only sends warnings. Receives the usage status as the second argument. When it returns `true`, the monitor stops requests from the `wp_ai_client_before_generate_result` and `wp_ai_client_before_generate_embedding` actions until usage resets at the start of next month:

- `generate_*` calls on the prompt builder return a `prompt_token_limit_reached` `WP_Error` that says the monthly limit was exceeded and when requests resume.
- Embedding requests fail with the same message. Background embedding sync treats this as a provider error: it pauses the embedding model for an hour at a time and defers the queued content without using up its retry attempts, so syncing resumes once usage resets.
- `is_supported*` and credential checks are not affected, so AI features still show as available and fail with the limit message when used.

```php
add_filter( 'wpai_usage_limit_block_requests', '__return_true' );
```

Blocking is a soft cap: usage is cached for up to five minutes and the request that crosses the limit still completes, so usage can end slightly above the limit. Only logged requests count toward the limit, and usage is counted from the logs themselves: deleting logs from this month, or a `wpai_request_log_retention_days` value under a month, lowers the counted usage and can lift a block.

### `wpai_usage_limit_email_recipients`
Filters who receives usage limit emails. Defaults to the site admin email. Receives the usage status as the second argument.

### `wpai_source_token_limits`
Filters the monthly token limit for each source, keyed by source key (`plugin:{slug}`, `mu-plugin:{slug}`, `theme:{slug}` or `core:wordpress`). For a single-file mu-plugin, leave out `.php`: `mu-plugins/my-loader.php` is `mu-plugin:my-loader`. Defaults to the limits set on the AI Usage Limits screen. Remove a key, or set it to `0`, for no limit.

```php
add_filter( 'wpai_source_token_limits', function( $limits ) {
	$limits['plugin:my-chatbot'] = 200000;
	return $limits;
} );
```

### `wpai_role_token_limits`
Filters the monthly token limit for users in each role, keyed by role slug (`author`, `editor` and so on). Defaults to the limits set on the AI Usage Limits screen. Each user in the role gets the whole limit. Remove a key, or set it to `0`, for no limit.

### `wpai_user_token_limit`
Filters one user's monthly token limit. Receives the limit worked out from their roles (`0` for none) and the user ID. Use it to give a single user more or fewer tokens than their role allows.

```php
add_filter( 'wpai_user_token_limit', function( $limit, $user_id ) {
	return 42 === $user_id ? 1000000 : $limit;
}, 10, 2 );
```

### `wpai_enforce_role_limits`
Filters whether to block a request from a user who has exceeded their monthly limit. Receives the user ID and their usage status. Return `false` to let the request through.

## AI Usage Limits Screen
Every monthly token limit is set on `Tools → AI Usage Limits` (`Usage_Limits_Page`, `src/admin/ai-usage-limits`), not on the logs screen, so viewing logs and deciding which requests may run stay apart. The screen exists while AI Request Logging is on, because usage is counted from the logs. It has:

- **Site-wide monthly token limit**: this month's usage, and a form for the limit and the alert threshold. They are saved with `POST /wp/v2/settings`, so they have no fields on `Settings → AI`. With a limit set, a **Remove limit** button next to **Save** turns it off.
- **Monthly token limits by plugin or theme**: every plugin, mu-plugin, theme or core source that used tokens this month (from `Monthly_Usage`), plus any source with a limit, with this month's tokens and a limit for each.
- **Monthly token limits by role**: a limit per role, and the 20 users who used the most tokens this month.

The AI Request Logs screen stays read-only. Its monthly usage card and **Usage by source** table link to this screen, and so do the usage limit notices and emails.

## Monthly Token Limit
The experiment has two settings, edited on the AI Usage Limits screen:

- **Monthly token limit** (default `0`, off): the number of tokens AI requests may use in a calendar month, counted in the site's time zone. Each request adds its input and output tokens (`tokens_total`), so the limit is a token count, not a number of requests.
- **Alert threshold (% of the token limit)** (default `80`): the percentage of the monthly token limit at which to start warning. With a limit of 100,000 tokens, `80` warns at 80,000 tokens.

`Monthly_Usage` sums `tokens_total` for the current calendar month (`Usage_Month`). The total is cached for five minutes, topped up on `wpai_request_logged` (topping up does not extend the five minutes), and dropped when logs are deleted. `Usage_Limit_Monitor` compares it with the limit. Once usage reaches the threshold, administrators see a warning notice in wp-admin; once it exceeds the limit, the notice becomes an error. The notice is not shown on the **AI Request Logs** or **AI Usage Limits** screens, which have their own usage cards. Each state is also emailed once per month through `Usage_Alerts`, and exceeding the limit first suppresses the threshold email. An email that `wp_mail()` fails to send is tried again on the next logged request. The **AI Request Logs** and **AI Usage Limits** screens show this month's usage against the limit, the threshold and the reset date. Requests are not blocked unless the `wpai_usage_limit_block_requests` filter turns blocking on, in which case the notice, email and usage cards say that AI requests are paused until the reset date. To block a single plugin or theme instead, give it its own limit (see below).

## Per-Source Token Limits
On the **AI Usage Limits** screen, the **Monthly token limits by plugin or theme** table has a **Monthly token limit** column. An administrator can set a monthly token limit for any plugin, mu-plugin, theme or WordPress core. Like the site-wide limit, it counts the input and output tokens (`tokens_total`) of that source's requests, not the number of requests. A limit is removed with the **Remove limit** button in the edit form. Limits are stored in the `wpai_source_token_limits` option and set through `POST /ai/v1/logs/source-limits` (`source`, `limit`; `0` removes the limit), which returns each limited source's usage this month.

The `wpai_source_token_limits` filter can set or remove limits in code. The screen shows a limit the filter decides as **Set in code**, without an **Edit** button, and the REST route refuses (`409`, `wpai_source_limit_set_in_code`) a change the filter would replace.

Unlike the site-wide limit, which blocks only when the `wpai_usage_limit_block_requests` filter opts in, these limits **block requests**:

1. `Source_Limit_Enforcer` listens to the AI client's `wp_ai_client_before_generate_result` and `wp_ai_client_before_generate_embedding` actions at priority 1, like the site-wide limit. When one fires, `Request_Source_Detector` finds the plugin, theme or core file that is making the request.
2. If that source has a limit and has used at least that many tokens since the start of the month (site time zone), the request is stopped. Generation requests throw a `TokenLimitReachedException`, which core's prompt builder returns as a `prompt_token_limit_reached` `WP_Error` whose message names the source, its limit and the reset date. Embedding requests throw a provider-level `Embedding_Client_Exception`, so background embedding sync pauses the model instead of failing its content. Model support checks (`is_supported_*`) and credential checks are not affected, so features stay visible and show the error when they run.
3. The first blocked request from each source in a PHP request is logged as a failed `ai_client` row with the operation `blocked:{capability}` (for example `blocked:text_generation`), the provider and model, an error message naming the source and its limit, and `context.blocked_by` set to `source_token_limit`. Later blocked requests from the same source in that PHP request are not logged again.
4. Administrators see an error notice listing blocked sources and a warning for sources at or above the **Alert threshold (% of the token limit)** of their own token limit, except on the **AI Usage Limits** screen. The first time a source is blocked in a month, they also get an email through `Usage_Alerts` (tracked in the `wpai_source_limit_alerts` option). It uses the same `wpai_usage_limit_send_email` and `wpai_usage_limit_email_recipients` filters as the site-wide limit; the status passed to them has a `source` key.

Usage is checked before each request, so the request that crosses a limit still runs and the next one is blocked. Usage by source comes from the same `Monthly_Usage` cache as the site-wide limit, filled by one grouped query. Sources without a limit, requests with no detected source, and every source when no limits are set are never blocked. To stop a plugin from using AI connectors at all, use the Connector Approvals experiment; the AI Usage Limits screen links to it when that experiment is on.

## Per-Role Token Limits
The **Monthly token limits by role** card on the **AI Usage Limits** screen sets a monthly token limit for each role. Limits are stored in the `wpai_role_token_limits` option and set through `POST /ai/v1/logs/role-limits` (`role`, `limit`; `0` removes the limit). `GET /ai/v1/logs/role-limits` returns every role with its limit, the 20 users who used the most tokens this month with their limits, and the reset date.

- The limit is **per user**: each Author gets the Author limit to themselves, and one user cannot use up the others' tokens. Usage counts the input and output tokens of every request logged for that user this month.
- A user with several roles gets the highest limit, and no limit when any of their roles has none. `wpai_user_token_limit` can change one user's limit.
- Requests without a logged-in user (cron, WP-CLI, front-end visitors) are never blocked by role limits. Source limits still apply to them.
- `Role_Limit_Enforcer` is registered before `Source_Limit_Enforcer` on the same before-generation actions, so a user over their own limit is told about it. Either limit blocks the request; once one has thrown, the other does not run, so the request is logged once.
- Blocked requests are logged like source blocks, with `context.blocked_by` set to `role_token_limit` and the request's source kept. Administrators get an error notice for blocked users, a warning at the **Alert threshold**, and one email per user per month (tracked in `wpai_role_limit_alerts`).
- The `prompt_token_limit_reached` error tells the user they exceeded the monthly limit for their role and when it resets.

Both enforcers extend `Token_Limit_Enforcer`, which listens to the before-generation actions, blocks, logs once per PHP request, emails through `Usage_Alerts`, and renders the notices; each subclass only says what is limited and how to describe it. Both stores extend `Token_Limits`. Usage by user comes from the same grouped `Monthly_Usage` query as the total and the per-source counts (`GROUP BY source, user_id`), using the existing `user_id` column and index.

## Assets & Data Flow
1. When `AI Request Logs` is visited, `Asset_Loader` enqueues `admin/ai-request-logs` (`src/admin/ai-request-logs/index.tsx`) plus its stylesheet. The localized payload (`window.AiRequestLogsSettings`) includes REST routes, a nonce, and initial state (summary and filter metadata).
2. The React app:
   - Configures `@wordpress/api-fetch` with the nonce/root.
   - Fetches logs (`GET /ai/v1/logs` with search/filter params) and displays them in a table with pagination.
   - Uses a persisted operations multi-select that excludes `*:models` discovery calls by default so capability lookups do not drown out actual request traffic unless the user opts in.
   - Fetches summaries (`GET /ai/v1/logs/summary`) for the KPI cards, including `minute`, `hour`, `day`, `week`, `month`, and `all` periods, and filter metadata (`GET /ai/v1/logs/filters`).
   - Shows a collapsed-by-default **Usage by source** table from the summary's `by_source` list: requests, tokens, and failed requests for each plugin, theme, mu-plugin, or core source in the selected period (the top 20 by tokens). Requests with no detected source are grouped as "Unattributed". Select a source name or request count to see its requests in the selected period, or select the failed count to see its unsuccessful requests, including timeouts. The table links to the AI Usage Limits screen.
   - Sends `DELETE /ai/v1/logs` from the **Manage Logs** panel to delete logs. The optional `before_days` integer argument (minimum `0`, default `0`) deletes only entries older than that many days; omitting it or passing `0` deletes every log. The response is `{ success, deleted, message }`, where `deleted` is the number of entries removed. This is a one-off action and does not change the `wpai_request_log_retention_days` retention period.
3. When `AI Usage Limits` is visited, `Asset_Loader` enqueues `admin/ai-usage-limits` (`src/admin/ai-usage-limits/index.tsx`). The localized payload (`window.aiUsageLimitsSettings`) holds the site-wide limit, threshold and this month's usage with the option names to save them under, this month's usage by source, each limited source's status, and the reset date. It also holds every role's limit and the top users this month (`roleLimits`). The app saves the site-wide settings with `POST /wp/v2/settings`, source limits with `POST /ai/v1/logs/source-limits` and role limits with `POST /ai/v1/logs/role-limits`. The source and role tables share the `LimitCell` component.
4. On the backend, every AI HTTP request sent through the SDK transporter flows through `Logging_Http_Transporter`, which records metrics via `AI_Request_Log_Manager::log()` before returning the response to callers. Successful generations that bypass the transporter are recorded by `Logging_Event_Listener` instead. Logs are stored in the `wp_ai_request_logs` table alongside JSON-encoded context for later inspection. The detected source (found by `Request_Source_Detector`, for both the transporter and the generation-event path) is also stored in an indexed `source` column as `type:slug` (for example `plugin:my-plugin`) so usage can be grouped by source. `Request_Source_Detector` picks the innermost frame outside the AI Client, the logging code and provider plugins, and builds the key from the plugin or theme folder that file is in. A single-file plugin keeps its extension (`plugin:hello.php`), but an mu-plugin does not (`mu-plugin:my-loader`). Display names come from Connector Approval's `Caller_Identifier::get_name()`. Core files are attributed to `core:wordpress`. Rows logged before this column existed have no source and appear as "Unattributed". If the column cannot be added, logging continues without it, the breakdown stays empty, and the upgrade is retried on the next load.

## Testing
1. Toggle **AI Request Logging and Usage Limits** on, and ensure valid AI credentials exist.
2. Trigger an AI-powered feature (e.g., Type Ahead or Title Generation) so the system issues at least one completion request.
3. Navigate to `Tools → AI Request Logs`. Confirm the chart and table populate, and that `*:models` discovery calls only appear after you explicitly include them in the operations filter.
   - Check that **Usage by source** lists the plugin that made the request (for example "AI") with its request and token totals, and that changing the time period updates it.
4. In the **Manage Logs** panel, check that the delete dropdown defaults to "Older than 1 year". Choose "Older than 30 days", click "Delete", and confirm the prompt reads "Delete logs older than 30 days?". Click "Cancel" and check that nothing is deleted and focus returns to the "Delete" button.
5. Click "Delete" again and then "Yes, Delete". Confirm the success notice reports how many entries were deleted, and that logs from the last 30 days remain in the table (switch the time period to "All Time" to see older entries).
6. Choose "All logs", click "Delete", confirm the prompt reads "Delete all logs?", click "Yes, Delete", and check the table empties.
7. Go to `Tools → AI Usage Limits`. Set a site-wide monthly token limit and threshold below this month's usage, save, and check that the card shows the new state and that wp-admin shows a warning notice. Check that `Settings → AI` no longer shows these fields.
8. In **Monthly token limits by plugin or theme**, click **Set token limit** for the plugin that made the request and save a limit below the tokens it used this month. Check that the row shows "Limit exceeded", that wp-admin shows an error notice naming the plugin, and that the next request from it fails with "AI has exceeded its monthly AI limit of … tokens…". One email is sent to the admin address. The failure is logged with an operation that starts with `blocked:`. Click **Edit**, then **Remove limit**, and check that requests work again.
9. In **Monthly token limits by role**, set a limit for Author below what an author used this month. Log in as that author and check that AI features fail with "You have exceeded the monthly AI limit of … tokens for your role…", that **Top users this month** shows them as "Limit exceeded", and that administrators are not affected. Click **Edit**, then **Remove limit**, and check that the author's requests work again.
10. Disable the experiment and reload a front-end AI feature; no new rows should appear, and the logging integration should remain inactive.

## Notes
- Logs are retained indefinitely by default. Add a `wpai_request_log_retention_days` filter returning a positive integer if you want time-based cleanup. Site owners can also delete older logs by hand from the **Manage Logs** panel; that action is one-off and is not saved as a setting.
- REST endpoints require `manage_options`.
- Log entries are linked to the logged-in user who made the request. The plugin registers a personal data exporter and eraser for them, available while the log table exists. The eraser anonymizes a user's entries (clears the user ID, context and previews) and keeps them, so token usage totals stay accurate. See [Privacy](../PRIVACY.md).
