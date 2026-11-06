# Alpha Chat — Hooks reference

Public hook surface for extensions. All hook names are prefixed with
`alpha_chat_`. Signatures are listed with their PHP types.

## Actions

### Lifecycle

| Hook | Fired when | Args |
| --- | --- | --- |
| `alpha_chat_activated` | Plugin activation finishes. | — |
| `alpha_chat_deactivated` | Plugin deactivation runs. | — |
| `alpha_chat_booted` | Plugin finishes wiring services. | `AlphaChat\Support\Container $container` |
| `alpha_chat_register_rest_routes` | REST namespace is about to register routes. | `string $namespace`, `AlphaChat\Support\Container $container` |

### Indexing

| Hook | Fired when | Args |
| --- | --- | --- |
| `alpha_chat_post_indexed` | A post is embedded and stored. | `int $post_id`, `int $chunk_count` |
| `alpha_chat_post_forgotten` | A post is removed from the knowledge base. | `int $post_id` |

### Chat

| Hook | Fired when | Args |
| --- | --- | --- |
| `alpha_chat_message_flagged` | A user message is flagged by moderation. | `string $message`, `array $moderation` |
| `alpha_chat_message_answered` | An assistant reply is persisted. | `int $thread_id`, `string $message`, `string $reply`, `array $sources` |
| `alpha_chat_unanswered_question` | A query produced no retrieved context. | `int $thread_id`, `string $message` |

## Filters

### Providers

| Hook | Purpose | Returns |
| --- | --- | --- |
| `alpha_chat_llm_provider` | Swap in a custom chat provider. | `AlphaChat\Providers\Contracts\LLMProvider` |
| `alpha_chat_embedding_provider` | Swap in a custom embedding provider. | `AlphaChat\Providers\Contracts\EmbeddingProvider` |
| `alpha_chat_moderation_provider` | Swap in a custom moderation provider. | `AlphaChat\Providers\Contracts\ModerationProvider` |
| `alpha_chat_vector_store` | Swap in a custom vector store. | `AlphaChat\Providers\Contracts\VectorStore` |
| `alpha_chat_model_catalog` | Replace or extend the admin model catalog (providers, models, presets, secret keys). | `array $catalog` |
| `alpha_chat_http_timeout` | HTTP timeout in seconds for provider requests. Default `60`. | `int $timeout` |
| `alpha_chat_retrieval_candidates` | Replace or trim chunk rows before cosine ranking. | `array $rows`, `string $text_query`, `string $embedding_model` |

| `alpha_chat_embedding_dimensions` | Vector size stored for a search model. Default `512` where the model can shorten its vectors. | `int $dimensions`, `string $provider`, `string $model` |
| `alpha_chat_full_scan_max_chunks` | Passages scored in full on every question before search scores a FULLTEXT shortlist instead. | `int $max`, `string $embedding_model`, `int $dimensions` |
| `alpha_chat_rrf_k` | Reciprocal rank fusion constant for combining meaning and keyword rankings. Default `60`. | `int $k` |
| `alpha_chat_search_model_switched` | Search moved to a newly learned model; the old model's passages are deleted next. | `string $previous`, `string $target` |
| `alpha_chat_ready` | Return `true` when a custom chat provider needs no built-in API key. | `bool\|null $ready` |

Public chat routes: `POST /alpha-chat/v1/chat` (JSON) and `POST /alpha-chat/v1/chat/stream` (SSE). Both require a `wp_rest` nonce in `X-WP-Nonce` (the same nonce WordPress cookie authentication checks). Some hosts buffer SSE; the widget retries on JSON `/chat`. The first reply carries a `token`; send it back with `thread` to continue that conversation. Only its hash is stored, and without it the conversation starts over.

### Knowledge

| Hook | Purpose | Args |
| --- | --- | --- |
| `alpha_chat_post_html` | The HTML learned from a post, after `the_content`. Add text kept outside the content. | `string $html`, `WP_Post $post` |
| `alpha_chat_chunk_context` | The line every passage of a post starts with. Default: the post title. | `string $context`, `WP_Post $post` |
| `alpha_chat_post_fields` | Custom fields learned with a post (ACF and registered meta). | `list<array{name:string,label:string,value:string}> $fields`, `WP_Post $post` |
| `alpha_chat_product_facts` | "Label: value" store facts learned with a product (WooCommerce, FluentCart, EDD built in). | `list<string> $lines`, `WP_Post $post` |
| `alpha_chat_post_restricted` | Return `true` to keep a post out of Chat (members-only content). Password-protected posts are always kept out. | `bool $restricted`, `WP_Post $post` |
| `alpha_chat_watched_meta` | Post meta whose changes mark a post to be learned again. | `list<string> $keys` |
| `alpha_chat_sweep_batch` / `alpha_chat_sweep_checks` / `alpha_chat_sweep_seconds` | Posts learned per 30-minute check (25), unchanged posts compared (10), and its time budget (20 s). | `int` |
| `alpha_chat_sweep_done` | After a 30-minute check. | `array{time:int, learned:int, unchanged:int, forgotten:int, waiting:int, failed:int} $result` |
| `alpha_chat_post_index_busy` | Another run was learning the post; it is queued again. | `int $post_id` |

### Conversations

| Hook | Purpose | Args |
| --- | --- | --- |
| `alpha_chat_handoff` | A visitor sent the contact form with their conversation attached. | `int $thread_id`, `string $email` |

### Retrieval and prompting

| Hook | Purpose | Args |
| --- | --- | --- |
| `alpha_chat_retrieved_chunks` | Modify the retrieved chunks before they are sent to the LLM. | `list<array> $chunks`, `string $message` |
| `alpha_chat_page_context` | Modify the current-page URL/title/content injected into the prompt. | `array{url:string,title:string,content:string,post_id:int} $page`, `string $origin_url` |
| `alpha_chat_faq_extracted` | Modify Q&A pairs extracted from an imported page. | `list<array{question:string,answer:string}> $pairs`, `array $page` |

### Settings

| Hook | Purpose | Args |
| --- | --- | --- |
| `alpha_chat_default_settings` | Modify the default settings array. | `array $defaults` |
| `alpha_chat_settings_sanitize` | Modify sanitized settings before save. | `array $output`, `array $input` |

### UI

| Hook | Purpose | Args |
| --- | --- | --- |
| `alpha_chat_display_widget` | Decide whether to render the floating widget on the current request. Default: the launcher is on and the page matches its placement (Settings → Launcher). | `bool $default` |

Any setting can also come from `wp-config.php`, which wins and is shown read-only:

```php
define( 'ALPHA_CHAT_CONFIG', [
    'openai_api_key'     => 'sk-...',
    'daily_token_budget' => 300000,
] );
```

## Example

```php
// Use a custom LLM for the chat pipeline.
add_filter(
    'alpha_chat_llm_provider',
    static function ( $default ) {
        return new \MyPlugin\Providers\LocalLLM();
    }
);

// Only show the widget on singular posts.
add_filter(
    'alpha_chat_display_widget',
    static fn ( bool $default ): bool => $default && is_singular( 'post' )
);
```
