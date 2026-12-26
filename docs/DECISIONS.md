# Decisions: Developer API

`WordPress\AI\decide()` asks an AI model typed questions about some content and returns bounded answers instead of text: a probability, one option from a list, or a position on a scale. The model supplies the judgement. Your code, or a person, decides what happens.

The terms and array shapes follow the decision capability proposed for the PHP AI Client in [WordPress/php-ai-client#300](https://github.com/WordPress/php-ai-client/pull/300) by the-hercules.

## Example

```php
use function WordPress\AI\decide;

$result = decide(
	array(
		'comment' => $comment->comment_content,
		'post'    => get_the_title( $comment->comment_post_ID ),
	),
	array(
		'abusive' => array(
			'type'             => 'binary',
			'instructions'     => 'Does the comment harass, threaten, or demean someone?',
			'trueDescription'  => 'It attacks a person or group.',
			'falseDescription' => 'It may be blunt, but it is about ideas.',
		),
		'tone'    => array(
			'type'         => 'choice',
			'instructions' => 'What is the tone of the comment?',
			'options'      => array( 'positive', 'neutral', 'negative' ),
		),
		'value'   => array(
			'type'         => 'score',
			'instructions' => 'How much does the comment add to the discussion?',
			'levels'       => array( 'Nothing', 'A little', 'A lot' ),
		),
	),
	'my-feature'
);

// Without an answer, take the cautious path: a person has to look at the comment.
$hold = true;

if ( ! is_wp_error( $result ) ) {
	$abusive = $result->get_answer( 'abusive' );
	$hold    = $abusive->is_refusal() || $abusive->get_probability() >= 0.8;
}

if ( $hold ) {
	wp_set_comment_status( $comment, 'hold' );
}
```

## Arguments

- **`$state`**: what to judge, as a string or an array of plain values. It may be untrusted. Files are not supported.
- **`$questions`**: one or more questions, keyed by a name you choose. Only use trusted text here, because questions are instructions to the model.
- **`$feature`**: optional ID of the feature that asks. Its saved provider and model are then used.

| Type | Extra keys | Read the answer with |
| --- | --- | --- |
| `binary` | `trueDescription`, `falseDescription` (both optional) | `get_probability()`: 0 to 1, the probability of yes |
| `choice` | `options`: at least two, each a string or an array with `value` and an optional `description` | `get_choice()`: the option value |
| `score` | `levels`: at least two descriptions, from lowest to highest | `get_score()`: 0 for the first level up to the number of levels minus one, possibly between two levels |

## Handle failures and refusals

A failure never looks like an answer:

- **`WP_Error`**: the request was invalid, no model is available, the request was blocked or failed, or any answer was missing or out of range. There are no partial results.
- **Refusal**: the model would not answer that question. If it declines the whole request, or completes without any text, every question is refused. Check `is_refusal()` first. Reading the value of a refusal, or using the getter of another type, throws a `RuntimeException`.

Do not turn either into 0 or a default. `decide()` only reports that there is no answer, so **your code must choose what happens then, for both cases**. Holding content on a refusal but returning early on a `WP_Error` lets it through whenever the provider is down, a limit is reached, or the content itself makes the model fail. The example above makes the cautious choice and holds the comment in both cases. If holding everything during an outage is not acceptable, choose that on purpose, and log the error or try again later.

Codes set by this API are `wpai_decision_invalid_request`, `wpai_decision_unavailable`, `wpai_decision_prevented`, `wpai_decision_failed`, and `wpai_decision_invalid_answer`. Errors from core's prompt builder keep their own codes.

## Which model answers

`decide()` asks a **text model** for JSON, unless a **decision model** was explicitly chosen and is available. Connecting a provider that has decision models changes nothing by itself. As of this writing no released client supports decision models, so a text model always answers.

| | Decision model | Text model |
| --- | --- | --- |
| `get_method()` | `decision_model` | `text_model` |
| `is_uncalibrated()` | `false` | `true` |
| `get_confidence()`, `get_probabilities()` | If the provider reports them | Never |

**Numbers from a text model are uncalibrated.** They are text the model wrote, not a measured probability. `false` only means that a decision model reported the numbers, not that they are accurate.

**A threshold only holds for the model it was tuned on.** Store `get_provider_id()`, `get_model_id()`, and `get_method()` with any number you keep, and do not compare numbers from different models. The text model that answers can still change when a site connects another provider, unless the feature has a saved model.

The model is chosen in this order:

1. The feature's saved model, whether it is a decision model or a text model.
2. The first available decision model in the `wpai_preferred_decision_models` filter (empty by default). If the feature has a saved provider, only models from that provider count. A saved provider alone does not turn on decision models.
3. A text model, chosen as for any other text request: from the saved provider if there is one, following the `wpai_preferred_text_models` filter.

To opt in for every feature that has no saved model or other provider:

```php
add_filter(
	'wpai_preferred_decision_models',
	static fn() => array( array( 'my-provider', 'my-decision-model' ) )
);
```

If a decision model fails, the result is an error. A text model is not asked instead, because its numbers mean something else.

## Do not let a verdict approve anything

The person who wrote the content can influence the answer. The text model prompt keeps the state apart from the instructions and escapes it, and answers are bounded, but text that argues for its own verdict can still work. A verdict may add scrutiny, such as holding a comment. It must never be the only reason to approve, publish, or skip another check.

## Limits, logging, and approval

Decisions follow the same rules as other AI requests: `wp_supports_ai()`, connected credentials, the `wp_ai_client_prevent_prompt` filter, connector approval, request logs, and monthly token limits. Logs and limits count a decision towards the plugin or theme that called `decide()`. Set a timeout with core's `wp_ai_client_default_request_timeout` filter.

`decide()` does not check user permissions. Do that before calling it.
