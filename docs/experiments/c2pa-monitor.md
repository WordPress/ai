# Content Verification

## Summary

Read-only experiment that detects [C2PA Content Credentials](https://c2pa.org/) in freshly uploaded images and captures the raw manifest store before WordPress's image processing pipeline destroys it. It writes a structured `_wpai_monitor_record` postmeta entry and persists the raw manifest bytes to a sidecar file for downstream consumers.

## At a Glance

- **Type:** Experiment (may change or be removed in any release; try it on a staging site first)
- **Runs without a user action:** Yes, once enabled, but it doesn't call your AI provider
- **When it runs:** Automatically, on each new JPEG, PNG, or WebP upload
- **Sent to your AI provider:** Nothing
- **Requests and data:** Stores Content Credentials data with each image

## Status

Experimental. The active manifest's claim generator, digital source type and action history are decoded from the JUMBF/CBOR store; cryptographic verification is deferred. The feature was assembled in reviewable layers (register → record → detection → reader/sidecar → hook → UI).

## What it does

On every successful image upload (`add_attachment` priority 20):

1. Resolve the original on-disk file via `wp_get_original_image_path()`.
2. Sniff magic bytes for JPEG, PNG, or WebP. Other MIME types are skipped.
3. Walk the container looking for the C2PA storage segment:
   - JPEG: contiguous `APP11` (0xFFEB) markers. The first segment (packet sequence number `Z = 1`) must contain a valid JUMBF superbox (`jumb`) with a type UUID box (`jumd`) carrying the C2PA type UUID `6332706100110010800000AA00389B71`. Continuation segments (`Z > 1`) repeat the `LBox`/`TBox` header and are stripped before reassembly.
   - PNG: a `caBX` chunk.
   - WebP: a top-level RIFF chunk of type `C2PA`.
4. If found, stream the raw manifest bytes once, computing SHA-256 in flight, and persist the bytes to a sidecar file under `wp-content/uploads/ai-c2pa/`.
5. Decode the active manifest (claim generator, digital source type, action history) into `c2pa.decoded`. Decoding never verifies signatures or hashes.
6. Write a structured `_wpai_monitor_record` postmeta entry pointing at the sidecar.

The handler is wrapped in a `try / catch ( Throwable )` boundary and writes a record on every supported MIME type even if every stage fails. The upload itself never blocks.

## Key Hooks & Entry Points

**Capture pipeline**

- `WordPress\AI\Experiments\C2pa_Monitor\C2pa_Monitor::register()`: wires all hooks below.
- `add_attachment` (priority 20) → `capture_for_attachment()`: fail-open capture boundary, gated by MIME on `image/jpeg`, `image/png`, and `image/webp`.
- `Format_Detector`: walks containers and returns a location descriptor (segments + total length) without reading payload bytes.
- `Manifest_Reader`: streams the located bytes into a hash context and buffer, producing an immutable `Raw_Manifest` value object.
- `Sidecar_Writer`: persists the bytes and ensures the sidecar directory + hardening files exist.
- `Claim_Labels`: plain-language labels for IPTC digital source types and standard C2PA actions, used by the Edit Media display.
- `Manifest_Decoder`: builds `c2pa.decoded` from the active manifest using `Jumbf_Reader` (walks the `LBox`/`TBox` superbox tree) and `Cbor_Decoder` (minimal, bounded RFC 8949 decoder for claims and assertions). Failures are appended to the record's `errors` array; it never throws.
- `Record`: normalizes the structured payload and persists it as JSON-encoded postmeta at `_wpai_monitor_record`.

**Media Library UI**

- `manage_media_columns` / `manage_upload_columns` → `add_media_column()`: registers the "Content Verification" list table column.
- `manage_media_custom_column` → `render_media_column()`: renders the three-state status badge with a CSS hover tooltip.
- `manage_upload_sortable_columns` → `register_sortable_column()`: marks the column as sortable (descending by default).
- `pre_get_posts` → `sort_by_c2pa_column()`: injects `meta_key` / `orderby` when sorting by the column.
- `admin_head-upload.php` / `admin_head-post.php` → `print_admin_styles()`: prints inline CSS for the hover tooltip and the label-alignment fix for the compat field.
- `wpai_c2pa_public_verify_url`: optionally supplies a public original-image URL to pre-fill the external CAI Verify tool. The filter receives the attachment ID and `wp_get_original_image_url()` result. Return an empty string unless the URL works without authentication and serves the original, unmodified bytes; scaled images, optimization/CDN transforms, and hotlink protection can remove the manifest or block the verifier. The plugin checks only the URL scheme, host, and absence of user information; it does not resolve the host or reject private network addresses, so the filter operator is responsible for returning only URLs they intend to share publicly. The filter does not run for private attachments or for media attached to a post that isn't publicly readable (draft, pending, scheduled, private, password-protected, or a non-viewable post type).

**Attachment Details / Edit Media UI**

- `attachment_fields_to_edit` → `add_attachment_fields()`: adds a read-only "Content Verification" field to the media modal and `upload.php?item=<id>` panel. `show_in_edit => false` suppresses it on the classic Edit Media screen where the meta box is used instead.
- `add_meta_boxes_attachment` → `add_attachment_meta_box()` / `render_attachment_meta_box()`: registers and renders a "Content Verification" side meta box on `post.php?post=<id>&action=edit`.

**Media Library grid view**

- `wp_prepare_attachment_for_js` → `add_attachment_js_data()`: adds `wpaiC2pa: { present: bool }` to image attachment models that have a scan record.
- `wp_enqueue_media` → `enqueue_media_assets()`: loads `src/experiments/c2pa-monitor/grid.ts` (and its `grid.scss`), which wraps `wp.media.view.Attachment#render` to badge thumbnails with `wpaiC2pa.present === true`.

## Postmeta record

Stored at `_wpai_monitor_record` as a JSON-encoded string.

**Canonical contract:** the subject-only JSON Schema in the DIF [credential-schemas](https://github.com/decentralized-identity/credential-schemas) repository ([`wpai-monitor-record/schema.json`](https://raw.githubusercontent.com/decentralized-identity/credential-schemas/feat/wordpress-c2pa-monitor-schemas/community-schemas/WordPress/schemas/wpai-monitor-record/schema.json)), extending [`media-provenance-capture`](https://raw.githubusercontent.com/decentralized-identity/credential-schemas/feat/wordpress-c2pa-monitor-schemas/community-schemas/OpenVerifiable/schemas/media-provenance-capture/schema.json) (CMS-agnostic base). Cross-link the DIF pull request ([#85](https://github.com/decentralized-identity/credential-schemas/pull/85)) in PR descriptions.

```jsonc
{
	"@context": [
		"https://schema.org/",
		"https://w3id.org/openverifiable/v1"
	],
	"schema_version": 1,
	"captured_at": "2026-04-22T19:30:00Z",
	"duration_ms": 47,
	"source": {
		"attachment_id": 1234,
		"original_path_relative": "2026/04/photo.jpg",
		"size_bytes": 2841093,
		"mime": "image/jpeg"
	},
	"traditional": {
		"exif": {},
		"iptc": {},
		"xmp": {}
	},
	"c2pa": {
		"present": true,
		"format": "jpeg",
		"container": "APP11/JUMBF",
		"manifest_sha256": "ab12...",
		"manifest_length": 184213,
		"sidecar_path_relative": "ai-c2pa/1234.jpeg.c2pa",
		"decoded": {
			"manifest_label": "urn:c2pa:3fa6c8f2-…",
			"claim_generator": { "name": "Example Generator", "version": "2.1" },
			"digital_source_type": "http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia",
			"actions": [
				{
					"action": "c2pa.created",
					"when": "2026-04-22T19:29:58Z",
					"softwareAgent": { "name": "Example Model", "version": "3" },
					"digitalSourceType": "http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia"
				}
			],
			"identity": [
				{
					"label": "cawg.identity",
					"sig_type": "cawg.identity_claims_aggregation",
					"role": [ "cawg.creator" ],
					"referenced_assertions": [ "self#jumbf=c2pa.assertions/c2pa.hash.data" ],
					"credential_issuer": { "id": "did:web:…", "name": "Example Aggregator" },
					"verified_identities": [
						{
							"type": "cawg.social_media",
							"name": "Jane Photographer",
							"username": "janephoto",
							"uri": "https://social.example/janephoto",
							"provider": { "id": "https://social.example", "name": "Example Social" },
							"verified_at": "2026-05-27T08:40:39Z"
						}
					],
					"certificate": null
				}
			]
		}
	},
	"errors": []
}
```

The `@context` entry `https://w3id.org/openverifiable/v1` is a permanent [w3id.org](https://w3id.org/) identifier that 302-redirects to the OpenVerifiable JSON-LD context in the DIF credential-schemas repo. Using the w3id identifier keeps the value baked into every stored record stable even if the underlying document moves (registration: [perma-id/w3id.org#6376](https://github.com/perma-id/w3id.org/pull/6376)).

When no manifest is found, `c2pa` collapses to `{ "present": false, "format": <detected or null> }` and no sidecar is written.

`c2pa.decoded` is read from the active manifest (the last one in the store). It is `null` when the store cannot be parsed or contains no manifest, and on records captured before decoding was added (existing attachments are not re-scanned). A decode failure always adds a `decode_*` entry to `errors`, which tells the two apart.

- `manifest_label` — label of the active manifest superbox.
- `claim_generator` — `{ name, version }`, normalized from `claim_generator_info` (v2 claims, and v1 claims that carry it) or the v1 `claim_generator` string (as `name`, with `version: null`).
- `actions` — every entry of the `c2pa.actions` / `c2pa.actions.v2` assertions (including `__N` instances), reduced to `action`, `when`, `softwareAgent` (normalized like `claim_generator`, and resolved from the assertion's `softwareAgents` list when the action uses `softwareAgentIndex`) and `digitalSourceType`. Other keys are dropped; missing or non-string values are `null`. Capped at 100 entries, and strings at 256 characters. Actions from created and gathered assertions are not distinguished, although only created assertions are attributed to the signer (C2PA §10.2.2); v1 claims have no such split.
- `digital_source_type` — the `digitalSourceType` of the `c2pa.created` action. Source types on other actions describe those actions, not the asset's origin, so they are not used here. `null` means the origin is not recorded in the active manifest, **not** that the asset is not AI-generated. This is common: edited assets start with `c2pa.opened` and keep their origin in the parent manifest, and update manifests cannot contain `c2pa.created` (C2PA §18.15.2, §11.2.3).

- `identity` — one entry per [CAWG identity assertion](https://cawg.io/identity/) (`cawg.identity`, including `__N` instances) in the active manifest, capped at 10. Each entry has:
  - `label`, `sig_type` and `role` (the named actor's roles, e.g. `cawg.creator`)
  - `referenced_assertions`: the URLs only
  - for `cawg.identity_claims_aggregation`: `credential_issuer` (`{ id, name }`) and `verified_identities`. Each verified identity keeps only `type`, `name`, `username`, `uri`, `provider` (`{ id, name }`) and `verified_at`, read from the COSE_Sign1 payload, a JSON verifiable credential of at most 64 KB.
  - for `cawg.x509.cose`: `certificate`, the subject and issuer common name and organization of the end-entity certificate in the COSE `x5chain` header. Reading it needs PHP's OpenSSL extension; without it, `certificate` stays `null`.

  Only these named fields are copied, so nothing else a credential carries (location, wallet addresses, other claims) reaches the record. Identity is kept in postmeta only and never written to the public sidecar beyond the raw manifest bytes already there. Neither signature is checked.

These are **unverified claims read from the file** — no signature, certificate, or hash checks are made ([#954](https://github.com/WordPress/ai/issues/954), [#1071](https://github.com/WordPress/ai/issues/1071)). Per the [C2PA specification 2.4](https://spec.c2pa.org/specifications/specifications/2.4/specs/C2PA_Specification.html) §15.3, data from a manifest that has not been validated should not be displayed; if it is, the display must include both:

1. A warning that the data has not been validated.
2. A warning that the data must not be attributed to the manifest's signer.

The plugin cannot validate manifests yet, so this applies to everything in `c2pa.decoded`.

Decode problems are reported in `errors` with stage `decode_jumbf`, `decode_claim`, `decode_assertion`, or `decode_identity` (including an actions assertion with no `actions` list), and partial results are kept (e.g. actions still decode when the claim does not).

`traditional.*` are reserved for a future pass that promotes WordPress's existing EXIF / IPTC / XMP extraction into the same record.

## Sidecar layout

```
wp-content/uploads/ai-c2pa/
├── .htaccess        ← Apache deny-all (auto-written)
├── index.php        ← silence-is-golden placeholder (auto-written)
└── <attachment_id>.<format>.c2pa
```

**Operators on nginx must add a deny rule manually**, e.g.:

```nginx
location ^~ /wp-content/uploads/ai-c2pa/ {
	deny all;
}
```

The `.htaccess` and `index.php` files are written on first use and are not managed afterwards. Operators may replace them.

### Access considerations

The sidecar contains the raw C2PA manifest bytes extracted verbatim from the uploaded image. Those same bytes are already embedded in the original attachment, which WordPress serves publicly at its uploads URL — the pipeline only strips C2PA from generated subsizes, never from the original. The sidecar therefore does not expose anything that is not already publicly reachable through the original image, so it is stored alongside the uploads tree for lifecycle parity (backups, migrations, and deletion all follow the attachment).

The `.htaccess` / `index.php` hardening is defense-in-depth (directory-listing suppression and Apache deny), not a confidentiality boundary. Because the underlying data is not sensitive, the Apache-only nature of `.htaccess` is acceptable; the nginx snippet above is provided for operators who prefer to block direct access anyway. If a future pass captures data that is *not* already present in the public original (for example decoded PII), storage should move to a non-public location at that time.

## Original file vs. generated sub-sizes

WordPress's GD and Imagick image editors strip C2PA container segments (JPEG `APP11`/JUMBF, PNG `caBX`, and WebP `C2PA`) when generating intermediate image sub-sizes and `-scaled` copies.

Copying the original manifest bytes onto a resized sub-size is intentionally not done: a C2PA manifest's cryptographic hard binding hashes the exact bytes of the original image, so re-embedding that manifest on resized bytes would produce an **invalid** credential.

As a result:

- **The original uploaded file** (resolved via `wp_get_original_image_path()` / `wp_get_original_image_url()`) and the captured sidecar under `wp-content/uploads/ai-c2pa/` are the canonical sources of Content Credentials for an attachment.
- **Generated image sub-sizes intentionally carry no embedded C2PA credentials.** Always download or reference the original uploaded file when verifying credentials externally.
- Fresh cryptographic signing of generated sub-sizes (producing a valid derived manifest chain) is tracked separately in [#1058](https://github.com/WordPress/ai/issues/1058).

## Why a sidecar instead of postmeta?

C2PA manifests in the wild can run into the hundreds of kilobytes. Persisting that as serialized postmeta would balloon `wp_postmeta`, slow list-table queries, and bloat REST responses for every consumer that fetches attachment meta. Sidecars are reversible, cheap, and mirror how core treats `wp_get_original_image_path()` (data lives next to the image, the database holds a reference).

## Constraints

- **Read-only** — never mutates images, manifests, or core attachment fields.
- **Fail-open** — every error path writes a record and returns; the upload always succeeds.
- **No external dependencies** — no Composer additions, no outbound HTTP, no shell-outs. Pure PHP byte parsing.
- **Bounded scan** — files larger than `C2pa_Monitor::MAX_SCAN_BYTES` (64 MiB) are skipped; individual manifest payloads are capped at `Manifest_Reader::MAX_MANIFEST_BYTES` (16 MiB).

## Test fixtures

Synthetic fixtures are generated at runtime by `tests/Integration/Includes/Experiments/C2pa_Monitor/Fixtures.php`. They are just well-formed enough at the container level to drive the detector and are **not** valid signed C2PA assets.

Two real signed assets from the [`c2pa-node`](https://github.com/contentauth/c2pa-node) test suite are vendored under `tests/fixtures/c2pa/` for byte-exact assertions against the JPEG APP11 reader:

- `XCA.jpg` — two APP11 segments; `LBox` declares 126 523 bytes. Used for LBox arithmetic, seam checks, and a pinned SHA-256 assertion.
- `A.jpg` — no APP11 segments; clean negative case.

Both files are MIT-licensed (© Adobe, 2023). The `/tests` directory is excluded from plugin distribution by `.distignore` and `export-ignore` in `.gitattributes`, so the binary assets never reach users. Attribution: [`CREDITS.md`](../../CREDITS.md).

## Media Library column

When the experiment is enabled a **Content Verification** column appears in the Media Library list view for each attachment:

| Value | Tooltip / Meaning |
|---|---|
| ✓ Credentials found | *Unverified* — C2PA Content Credentials were detected in this file but have not been validated. Links to the [CAI Verify tool](https://verify.contentauthenticity.org/). |
| No credentials | No C2PA Content Credentials were detected in this file. |
| Unchecked | No scan record exists (uploaded before the experiment was enabled, or a non-image MIME type). |

The column is sortable: clicking the header sorts credentials-first (descending). Attachments with no scan record appear at the bottom.

**Verification note:** By default, no attachment URL is sent to the CAI Verify tool. To verify a credential, download the original image from your media library and drag it into the tool manually. Sites with publicly reachable original uploads can opt in to pre-filling the tool through the `wpai_c2pa_public_verify_url` filter (see Key Hooks & Entry Points for its requirements). In-browser verification via the C2PA JS SDK (`@contentauth/sdk`) is planned as a follow-up.

## Attachment Details and Edit Media screens

The same three-state **Content Verification** status is surfaced on two additional admin screens, using visible help text rather than a CSS tooltip (the tooltip's `position: absolute` positioning is clipped by the media modal's overflow container):

- **Attachment details** (`upload.php?item=<id>` and the media modal) — rendered via the `attachment_fields_to_edit` filter as a read-only HTML field. `show_in_edit => false` suppresses it on the Edit Media screen to avoid duplicating the meta box.
- **Edit Media** (`post.php?post=<id>&action=edit`) — rendered in a "Content Verification" side meta box via `add_meta_boxes_attachment`, with a `<p class="description">` paragraph below the badge for each scannable state.

### Edit Media: decoded claims

When `c2pa.decoded` has something to show, the Edit Media meta box adds a "What the file's credentials claim" section below the status. It lists:
- the claim generator
- the digital source type
- the recorded actions, each with its software agent and `when`

Recognised values get a short plain-language label from `Claim_Labels`, with the raw value kept beside it. This covers IPTC digital source types (the `http` and `https` forms) and the standard `c2pa.*` actions. For example, `compositeWithTrainedAlgorithmicMedia` is shown as "Edited with generative AI" and `algorithmicallyEnhanced` as "Algorithmically enhanced". The labels describe what the file claims, never a verdict, and contain no publication-specific rules. Custom actions and unknown values are shown raw. Everything read from the file is escaped. The section is omitted for older records, where `decoded` is `null`, and when nothing was decoded.

These are unvalidated claims, so C2PA §15.3 applies (see [Postmeta record](#postmeta-record)). The section always opens with both required warnings: the details have not been validated, and they must not be attributed to whoever signed the credentials. The media modal field is unchanged, since it has little room.

Decoded CAWG identities follow in a separate "Claimed creator (not validated)" group. It shows:
- the named actor's roles
- each verified identity, with its type, name or username, and the provider the credential names
- the credential issuer, or the certificate holder and issuer

This is plain text only: no links, logos or trust styling. The CAWG identity specification advises against showing a named actor's logo unless the credential is trusted, and nothing here is validated. Location data is never stored or shown. When an assertion's details can't be read, its `sig_type` is shown instead.

## Media Library grid view

In the Media Library grid (and every media modal, such as the block editor's image picker), thumbnails of attachments where C2PA data was detected show a small neutral badge (Dashicon `id`) in the top-left corner. Hovering it shows "C2PA Content Credentials detected (not verified)"; the same text is exposed to screen readers via `aria-describedby`, because core uses the item's `aria-label` as its visible caption in media modals.

No badge is shown for "No credentials" or "Unchecked" attachments, nor on the small thumbnails in a media modal's selection strip. The detection state comes from the same postmeta record as the list column, so all surfaces agree.

The badge intentionally does not use the Content Credentials "CR" trustmark or wordmark. That mark is reserved for products on the C2PA conforming products list and denotes *validated* credentials, whereas this experiment only detects their presence. Adopting it would require both C2PA conformance and cryptographic verification ([#954](https://github.com/WordPress/ai/issues/954)).

## Out of scope (this release)

- [#954](https://github.com/WordPress/ai/issues/954) — Cryptographic verification in-browser via `@contentauth/sdk` (targeting 1.4.0); the verify link currently delegates to the CAI Verify tool.
- Using the Content Credentials "CR" trustmark for the grid badge, pending C2PA conformance and [#954](https://github.com/WordPress/ai/issues/954) (see [#955](https://github.com/WordPress/ai/issues/955)).
- [#1058](https://github.com/WordPress/ai/issues/1058) — Fresh cryptographic signing of WordPress-generated image sub-sizes.
- [#957](https://github.com/WordPress/ai/issues/957) — Pre-filling the CAI Verify tool with a publicly reachable attachment URL (`?source=`).
