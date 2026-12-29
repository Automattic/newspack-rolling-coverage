# Follow Coverage block: development notes

The Follow Coverage block (`newspack-rolling-coverage/coverage-follow`) lets readers follow a coverage and get a push notification for each new entry, through OneSignal. Editor code lives in `src/blocks/coverage-follow/`, with the button's editor in `src/blocks/shared/button-block-edit.tsx`. Server rendering lives in `includes/blocks/class-coverage-follow-block.php`, and sending in `includes/class-push-notifications.php`.

For how publishers use the block, see `README.md` in this directory.

## Attributes

- `coverageId`: 0 for Automatic, or a chosen coverage (Custom).
- The button's text and style. See "The button" below.

The block adds no markup of its own, so it has no class name of its own (`className` is off, as is `reusable`). Additional CSS classes go on the button.

## The button

The block is a single button that saves only its attributes. It shares its editor, its attributes and its server rendering with the Check for Updates and Load More blocks: see "Button blocks" in [`src/blocks/load-more/DEVELOPMENT.md`](../load-more/DEVELOPMENT.md#button-blocks).

On the server, the core Button it renders has its `url` bound to the `newspack-rolling-coverage/entry` source with the key `followTag`. It is a `<button>`, so the bound value never shows as a link; it only carries the follow tag to the view script.

## Server rendering

`Button_Block::expand()` gives the block its core Buttons > Button, and `Coverage_Follow_Block::render_block()` returns it only when there is a coverage to follow and `should_render()` passes:

- **Which coverage.** `coverage_context()` asks `Page_Coverages::coverage_for_block()`, the same rules as the Coverage Status block: the surrounding Rolling Coverage block's coverage; else a chosen coverage that exists and isn't trashed; else, on single views, the first full feed on the page, else a breakout post's source entry's coverage, else the first capped feed.
- **`should_render( $status )`.** The request isn't a feed, OneSignal is configured (`Push_Notifications::is_onesignal_configured()`) and the coverage is not archived.
- **Context for the button.** `add_coverage_context()` runs on `render_block_context` and hands the coverage ID and status to the blocks inside a Follow Coverage block, and to no other block.

On a Lite Site page (`Lite_Feed::is_lite_render()`), `render_block()` returns nothing, since a lite page has neither the follow script nor a push provider.

The button's markup comes from `Entry_Bindings`:

- `get_value()` resolves `followTag` to `coverage_{id}` (`Push_Notifications::follow_tag()`), or to nothing when `should_render()` fails.
- `filter_button()` drops a bound button whose value is empty. Otherwise it adds `data-rc-follow`, `data-tag`, `data-on-notice`, `data-off-notice`, `data-on-message`, `data-off-message`, `data-blocked-message`, `data-error-message` and `aria-pressed="false"` to the `<button>`. The messages are translated on the server, and the on and off messages name the coverage; the view script reads them from these attributes.
- `show_follow_labels()` wraps the button's text in three labels stacked in one grid cell, so the button keeps the width of the longest: the publisher's text (`data-rc-label="off"`), "Alerts on" with core's `core/check` icon (`on`), and "Stop alerts" (`stop`, `aria-hidden`), plus the spinner. `style.scss` (the block's `style`, built as `view.css`) shows the one for the button's `aria-pressed` and `aria-busy`. "Stop alerts" covers "Alerts on" on hover and `:focus-visible`; "Alerts on" stays in the accessibility tree at zero opacity, so the accessible name stays "Alerts on" with the pressed state. The `on` and `stop` labels and the spinner carry `hidden`, so a page without the stylesheet reads only the publisher's text. The stylesheet overrides it with `!important`, scoped to those elements, so a theme reset such as `[hidden] { display: none !important }` can't keep them hidden.

Inside a Rolling Coverage layout, the block counts as coverage-level (`Entry_Bindings::is_coverage_item()`) and renders once with the feed's coverage. `Rolling_Coverage_Block::render_coverage_blocks()` drops it when `should_render()` fails. None of the built-in layouts include it. In the editor, `src/blocks/rolling-coverage/feed-insertion.ts` keeps it out of a layout's pinned card and entry group.

## View script

`view.ts` wires every `button[data-rc-follow]` through `window.OneSignalDeferred`. OneSignal's synced tags (`coverage_{id}` set to `'1'`) are the source of truth for whether a reader follows; nothing is cached locally.

- **Pending.** A click marks every button sharing the tag busy (`aria-busy` and `aria-disabled`, not `disabled`, so focus stays on the button), which shows the spinner and ignores further clicks. The buttons show the outcome no sooner than `MIN_PENDING_MS` after the click, so a quick answer doesn't flicker. Buttons for the tag that arrived while the toggle was pending get the outcome too.
- **Permission.** When the browser has already denied permission, it doesn't prompt, since the browser would not show the prompt again. A prompt the reader closes or dismisses never fires `permissionChange`, so the permission (OneSignal's, or the browser's own `Notification.permission`) is also read `PERMISSION_SETTLE_MS` after `requestPermission()` resolves; a closed prompt returns the button to its old state with no message.
- **Success.** `confirmToggle()` opens Newspack UI's snackbar (`getSnackbar()` in `src/blocks/shared/snackbar.ts`, which the Share block uses too) with `data-on-message` or `data-off-message`, the sentence that names the coverage, so that is what screen readers hear. On a page whose follow buttons all share one tag, it then swaps the visible text for `data-on-notice` or `data-off-notice` ("Alerts on" / "Alerts off") and keeps the sentence as `screen-reader-text`; with buttons for several coverages, the sentence stays visible, since the short text wouldn't say which. Without Newspack UI, the sentence goes to a visually hidden live region, which the toggle adds as it starts, since screen readers only announce changes to a region already on the page. A button switched on while under the pointer or with visible focus carries `data-rc-fresh` until the pointer or focus leaves, so it doesn't turn into "Stop alerts" at once.
- **Failure.** The blocked message (permission denied, or push not supported) and the error message (the SDK didn't answer within `SDK_WAIT_TIMEOUT_MS`, or threw) go to Newspack UI's error snackbar, which announces them and stays until the reader closes it. Without Newspack UI, `setStatusMessage()` writes them to a polite live region after the button.

The plugin does not load the OneSignal SDK. It relies on the OneSignal plugin's front-end SDK and its `OneSignalDeferred` queue.

## How notifications are sent

`Push_Notifications` sends one notification per entry, only to readers who follow that entry's coverage.

- **Opt-in.** The `_rolling_coverage_notify_on_publish` post meta, registered for the REST API (`register_meta()`). The "Push Notifications" panel sets it on an unpublished entry: `PushNotificationsControl` (`src/entry-editor/push-notifications-control.tsx`), shown in the block editor's sidebar by the `entry-editor` script (`Admin::enqueue_entry_editor()`, which loads it on every entry editor; the panel renders only when OneSignal is configured, per the `pushNotifications` flag it passes). The panel is the only opt-in UI: there is no classic meta box, since Newspack sites use the block editor. The meta key is protected (underscore prefix) so the Custom Fields box can't write it back; REST writes pass through the explicit `auth_callback`. It warns when no coverage of the entry has a page, since the notification links there, reading the read-only `rolling_coverage_has_notifiable_coverage` REST field.
- **Chat-sourced entries.** `Entry_Ingestion_Service::ingest()` fires `newspack_rolling_coverage_entry_ingested` for entries created from a chat source (Slack is the only one). `opt_in_ingested_entry()` opts them in, unless the entry has no title and no words (an image alone), and schedules the send at once when the entry is already published.
- **Trigger.** `maybe_notify()` runs on `transition_post_status` to `publish`. It skips entries that already have `os_notification_id` meta, which OneSignal sets after a send, so a re-publish never notifies twice. During a REST request (the block editor, Slack), it schedules the send on the `newspack_rolling_coverage_send_notification` cron hook after 60 seconds (`REST_SEND_DELAY`) instead of sending, since OneSignal never sends during a REST request. REST requests always defer, so the opt-in the request carries decides. That includes the Publish action in the admin's entries list and Quick Edit, which save through the core entries route (see `src/admin/DEVELOPMENT.md`). The `newspack_rolling_coverage_defer_notification` filter can force deferral for other publishes. A scheduled entry going live from cron is not a REST request, so `maybe_notify()` sends synchronously then, as it does for CLI and core Quick Edit publishes. The entries REST route writes the opt-in after the status change, so `maybe_notify()` can read a stale one: `settle_rest_publish()` (`rest_after_insert_rolling_cov_entry`) then reschedules the send for the next cron run (delay 0, with `spawn_cron()` unless WP-Cron is disabled) when the saved opt-in is ticked, and cancels it when it isn't. A Slack draft published with the publish emoji is settled the same way right after `wp_publish_post()`, since ingestion wrote its opt-in already.
- **Send.** `send()` takes a per-entry lock (`SEND_LOCK_PREFIX`, 60-second TTL), re-reads the meta uncached, and calls `onesignal_create_notification()` once per coverage with a main page (`Taxonomy::get_coverage_page_url()`). It clears the opt-in after a send. A coverage without a main page sends nothing and keeps the opt-in.
- **Text.** The entry's title, else the coverage name or the site's, decoded to plain text, then the hand-written excerpt or the entry's opening words outside its media (`Entry_Bindings::public_summary()`), cut to 15 words, with members-only text left out. A restricted entry (`Entry_Bindings::is_restricted()`: password protected, gated, or restricted by a WooCommerce Memberships rule) gets "Read the latest update." in place of its words. A titled entry with no words to show, such as a title-only Slack message, goes out under the coverage name with its title as the text, so no notification is sent with an empty body. An untitled entry with no hand-written excerpt and no words of its own isn't sent, and an untitled Slack entry with neither isn't opted in, restricted or not (`has_words()`). See "Excerpts, untitled and media-only entries" in `src/blocks/rolling-coverage/DEVELOPMENT.md`.
- **Audience and link.** `override_notification_fields()` filters `onesignal_send_notification` for that send. It replaces `included_segments` with a tag filter (`coverage_{id}` equals `'1'`), so only followers are notified, and sets `web_push_topic` to the same tag, so a newer update replaces an older one in the browser. The URL deep-links to the entry on the coverage's page (`Social_Sharing::get_entry_deep_link()`).

## Testing locally without OneSignal

`Push_Notifications::is_onesignal_configured()` gates both the block and sending. It requires:

1. OneSignal's v3 code to be loaded, detected by `function_exists( 'onesignal_create_notification' )` (`is_onesignal_v3_active()`).
2. The `OneSignalWPSetting` option with non-empty `app_id` and `app_rest_api_key`.

When either is missing, the block renders nothing, the Push Notifications panel is hidden and nothing is sent. The editor shows a notice instead (`onesignalConfigured` from `localize_editor_config()`). With both met but no OneSignal Web SDK on the page, the button renders, and clicks revert after 10 seconds with the error message.

The PHPUnit suite meets both conditions with `tests/mocks/onesignal.php`, which records notifications instead of sending them, and `configure_onesignal()` in `tests/class-rolling-coverage-testcase.php`.

## Tests

- `tests/test-coverage-follow-block.php`: coverage resolution, rendering inside a feed (once, above the entries, with its script enqueued), archived coverages, rendering nothing without OneSignal or in a syndication feed, no markup of its own, context not leaking to later bound buttons, and the button's labels and messages.
- `tests/test-button-block.php` and `tests/js/button-block-migration.test.ts`: what the button blocks share.
- `tests/js/follow-button.test.ts`: the spinner's minimum time, buttons sharing a tag, the snackbar and live-region confirmations, `data-rc-fresh`, a closed permission prompt, and failures.
- `tests/test-push-notifications.php`: opt-in, follower-only audience, notification text, duplicate guards, REST and cron scheduling, the send lock, and Slack-sourced entries.

From this plugin's directory, run `../../../n test-php` (add `--filter <name>` for one test). The tests register the blocks from `dist/`, so build first if it is stale.
