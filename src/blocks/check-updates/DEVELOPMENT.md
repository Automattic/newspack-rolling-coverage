# Check for Updates block: development notes

The Check for Updates block (`newspack-rolling-coverage/check-updates`) switches a Rolling Coverage feed to checking for new entries only when a reader presses its button. Editor code lives in `src/blocks/check-updates/`, with the button's editor in `src/blocks/shared/button-block-edit.tsx`. Server rendering lives in `includes/blocks/class-check-updates-block.php`; the feed's side lives in `includes/blocks/class-rolling-coverage-block.php` and `src/blocks/rolling-coverage/view.ts`.

For how publishers use the block, see `README.md` in this directory.

## Attributes and supports

The block's attributes are its button's text and style. `reusable` is off. `ancestor` limits it to a Rolling Coverage block, which also wraps a layout in the layout pattern editor. `render_block()` adds `newspack-rolling-coverage-check-updates` (`CONTROL_CLASS`) to the wrapper, and the view script finds the block by that class, whatever classes its supports add. `usesContext` lives in `block.json` only; tests that register the block without the build read it from there.

## The button

The block is a single button that saves only its attributes. It shares its editor, its attributes and its server rendering with the Follow Coverage and Load More blocks: see "Button blocks" in [`src/blocks/load-more/DEVELOPMENT.md`](../load-more/DEVELOPMENT.md#button-blocks).

## The block is the switch

- **`Rolling_Coverage_Block::checks_on_request()`** is true when the feed is uncapped, the coverage isn't archived, and the layout's header or footer holds the block at any depth (`holds_block()` over `layout_parts()`). The wrapper then carries `data-new-entries="button"`.
- **`Entry_Bindings::is_coverage_item()`** counts the block as coverage-level, so `layout_parts()` places it in the header or footer and it renders once, not in each entry.
- **`render_coverage_blocks()`** drops the block when the feed checks on its own (capped, archived), as it drops a Follow Coverage block that can't render.
- **`Check_Updates_Block::render_block()`** wraps the inner button in the block's wrapper, rendered `hidden` for the view script to show, so a page without the script never shows a button that does nothing. Without the coverage ID in its context, that is outside a Rolling Coverage block, and in syndication feeds, it renders nothing.

## Editor

- `ALL_ALLOWED_BLOCKS` (`layout.ts`) lets the block into the Feed group. `feed-insertion.ts` keeps it, like Follow Coverage, out of entries and the pinned card.
- `isCoverageItem()` (`template.ts`) matches it, as the server does.
- `edit.tsx` hides the block in previews where the site drops it (`isCheckUpdatesHidden`: capped or archived), and hides Poll interval when the layout's header or footer holds it (`holdsBlockType()` over `layoutParts()`), as the server decides.

## View script

In `src/blocks/rolling-coverage/view.ts`, a feed with `data-new-entries="button"` (`checksOnRequest`):

- Never schedules a poll (`schedulePoll()` returns early), nor polls when the tab shows.
- Inserts polled entries at once, rather than queueing them behind the "N new entries" control.
- Reveals every copy of the block in the feed and runs one `poll()` per press, whichever copy is pressed; the copies share the busy state and messages, each keeping its own label. `poll()` returns a `PollOutcome`: `ok`, `failed`, `reloading` or `skipped`.
- Reads `insertedCount` before and after: the buttons read "N entries added" or "No new entries" for a few seconds; not "N new entries", which is the auto-mode control's call to action. An overflow always reloads in this mode, bypassing the 60-second guard, and the button stays busy until the page goes. A `staleTemplate` reply keeps its once-per-session guard here too, and when it doesn't reload, the press reads as a failed check.
- Waits out `minPollInterval` between presses, and for a hidden tab to show.
- Hides the blocks once a poll reports the coverage `archived`, not `paused`, which can resume, even when that reply also counts as a failed check. If a button had focus, it moves to the ended notice, or to the entries when the feed shows none.
- Leaves the block hidden in a shared-entry view. After Jump to latest swaps in the live feed, `initBlock()` runs again and reveals it.

With no polls, Coverage Status blocks (`POLL_EVENT`), the ended notice and `hideWhenEnded` update only on a press, and a shared view's newer count stays as rendered.

## Tests

`tests/test-check-updates.php` covers the switch: a feed without the block, a feed with it (attribute, hidden wrapper before the entries), a paused coverage (kept), a capped feed and an ended coverage (no attribute, block dropped), a copy in a footer group alongside one in the header, a synced layout, and the block outside a feed. What the button blocks share is covered by `tests/test-button-block.php` and `tests/js/button-block-migration.test.ts`.
