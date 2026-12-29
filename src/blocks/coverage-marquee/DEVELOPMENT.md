# Coverage Marquee block: development notes

The Coverage Marquee block (`newspack-rolling-coverage/coverage-marquee`) rolls a coverage's latest entries past in a strip. Editor code lives in `src/blocks/coverage-marquee/`. Server rendering and the REST route live in `includes/blocks/class-coverage-marquee-block.php`.

For how publishers use the block, see `README.md` in this directory.

## Attributes

- `coverageId`: 0 for Automatic, or a chosen coverage (Custom). Resolved by `Page_Coverages::coverage_for_block()`, as for [Coverage Status](../coverage-status/DEVELOPMENT.md).
- `latestCount`: entries to show, 1 to 20 (`COUNT_MIN`, `COUNT_MAX`).
- `entryText`: `title`, `excerpt` or `title-excerpt`.
- `excerptLength`: words an excerpt keeps, 5 to 40 (`WORDS_MIN`, `WORDS_MAX`).
- `showTime`, `separator` (`none`, `dot`, `slash`, `line`).
- `allUpdatesLink`, `allUpdatesLinkText`: as on the Rolling Coverage block. The default text is `Layout_Templates::all_updates_text()`.
- `speed`: 1 to 10, in em a second. `direction`: `forward` or `reverse`, relative to the reading direction, so one value works on both left-to-right and right-to-left sites. The editor labels them Left and Right.

`Coverage_Marquee_Block::settings()` holds numbers to their range and replaces anything else with the default. It leaves the excerpt length at its default when no excerpt shows, so blocks that look the same share a cached reply.

Everything about the look comes from block supports. Block spacing has no inner blocks to act on, so `render_block()` and `edit.tsx` print it as `--newspack-rolling-coverage-marquee-gap`.

## What an entry shows

`render_item()` builds each item from the same helpers the layouts use, so nothing shows here that a feed withholds:

- **Entries**: `Rolling_Coverage_Block::latest_entries()`, the published entries newest first, without the Summary and with pinned entries at their date, as in a capped feed.
- **Title**: the published breakout post's (`Breakout_Card::for_entry()`), else the entry's own.
- **Excerpt**: the breakout post's summary, else the entry's excerpt, else `Entry_Bindings::public_summary()`. A restricted entry (`Entry_Bindings::is_restricted()`: a password, a content gate or a membership rule) has none.
- **Neither**: `Entry_Bindings::get_fallback_title()`, as Ticker shows an untitled entry. An entry left with nothing is skipped, and one of the `SPARE_ENTRIES` read past the count takes its place.
- **Link**: the breakout post, else `Entry_Bindings::entry_link_url()`.

The markup is the same for every reader, since page caches keep it.

## Markup and the strip

The server prints one list, a pause button and the link to all updates. Without a script, the list is a still strip that scrolls. In syndication feeds and on Lite Site pages, which run no script, the button is left out.

`createMarquee()` in `marquee.ts` rolls the strip, on the site and in the editor:

- **Rolls or stands still.** It rolls only when the entries are wider than the strip, so a short list, or a single short entry, stays still with everything in view. Repeating entries to fill the strip would move text that is already readable. It also stands still for `prefers-reduced-motion: reduce`.
- **The loop.** The list and one copy of it sit side by side, and a Web Animation moves both by exactly the list's width. Entries that roll are always wider than the strip, so one copy is enough. The copy is `aria-hidden`, its links are out of the tab order, and a press on one doesn't move focus into it.
- **Speed.** The duration is the list's width over the speed, so more text takes longer.
- **New entries.** `setItems()` lets the loop end, then fills whichever list comes into view next: the copy when the strip moves forward, the list in reverse. The other one follows a loop later. The text in view is never replaced, so nothing jumps. The strip holds its last frame between loops, which looks the same as the first.
- **Pausing.** The button, the mouse, keyboard focus and a selected block each hold the strip, and it moves only when none does. A focused link that is out of view is brought in by moving the animation to it (`positionShowing()`).
- **State** is on the wrapper as `data-rolling`, `data-still`, `data-paused`, `data-focused` and `data-at-start`. They aren't classes because React writes the wrapper's whole `class` in the editor.

The edge fades are a mask on the part that moves, so they never cover the button or the link. The strip and the link wrap onto two lines when the strip would get narrower than 14em.

## Live updates

`GET rolling-coverage/v1/coverages/{id}/marquee` returns the items as the block renders them, with a `version` (a hash of the items), the coverage's change `marker`, `status` and `minPollInterval`. Its parameters are `latest`, `text`, `words` and `time`. The reply is cached like a poll reply (`Rolling_Coverage_Block::poll_max_age()`), and every page with the same settings asks the same URL without credentials.

`view.ts` keeps the entries current, for a coverage that was live when the page rendered:

- **With a feed of the coverage on the page**, it sends no requests on a timer. The feed's `newspack-rolling-coverage:poll` event carries the marker, and the marquee asks its route only when that changes.
- **Without one**, it asks every 30 seconds, or at the site's minimum poll interval when that is longer, and backs off while requests fail (`pollWait()`). It waits while the tab is hidden. The first request goes out as the page starts, since a page cache can serve an old copy.

Marquees with the same settings share a request (`shareRequests()`). The route's address comes with the script (`newspackCoverageMarquee.restUrl`) rather than from the markup, because the script prints the reply as HTML and an author can write markup of their own.

A reply that says the coverage ended removes the block. A reply without entries hides it until some arrive. Marquees are looked up once, as the page loads, so one inside an entry that arrives later stays still.

## The bar

A group with the class `newspack-rolling-coverage-marquee-bar` (`BAR_CLASS`) goes away with the marquee inside it: `drop_empty_bar()` leaves it out when the marquee renders nothing, and `view.ts` removes it when the coverage ends. The Marquee bar pattern (`includes/patterns/marquee-bar.php`) uses it, so no empty colored bar stays behind. It takes everything else in the group along.

## Editor

Outside a template, a block with no coverage to show gets a Placeholder with the coverage picker. In a template, on Automatic, it shows sample entries (`samples.ts`), as it does in the inserter's preview. Otherwise the preview is the route's reply, in core's `Disabled`, so a click selects the block and never follows a link. The link's text is a `RichText` on the canvas and a field in the sidebar.

The icon (`icon.tsx`) is drawn for this block, as neither `@wordpress/icons` nor `newspack-icons` has one for moving text. It uses their grid: a 24px box with 1.5px strokes.

## Tests

- `tests/test-coverage-marquee-block.php`: the entries and their count, text choices and word cutting, restricted, hidden and unpublished entries, links, escaping, attribute sanitizing, the time, the link to all updates, the route, the pattern's bar and placements.
- `tests/js/marquee.test.ts`: when the strip rolls, its speed, how entries arrive in each direction, pausing, focus, the request URL and the sample entries.
