# Update Timer

Shows readers when a liveblog next checks for new entries, and what each check found. "Next check in 7s" counts down to the check, with a small ring beside it that fills as the check nears. With more than two minutes left, it counts in minutes: "Next check in 5m". While the check runs, it reads "Checking…" and the ring spins. When the check brings new entries, it reads "2 new entries" for a few seconds, or "Couldn’t check" if it fails. Otherwise the countdown starts again straight away.

## Where to put it

- **Next to the Live badge.** Add it to a page or template, beside a Coverage Status block, so readers can see the page keeps itself up to date.
- **Inside a Rolling Coverage block.** Add it to the Feed or to a group at the liveblog level, such as the layout's header. It follows that block's liveblog, and the Liveblog panel is hidden. It can't go inside an entry or the pinned card.

The block is in the inserter's Newspack category, or Rolling Coverage on sites without Newspack.

## Which liveblog it follows

The Liveblog panel appears only outside a Rolling Coverage block.

| Setting | What it does |
| --- | --- |
| Automatic | "Counts down to the next check of the liveblog on this page." Uses the first Rolling Coverage block in this post or page's content that shows every entry, else, on a breakout post, the liveblog the post came from, else the first one that shows only the latest entries. |
| Custom | "Always counts down for this liveblog." Pick the liveblog from the list. |

The timer counts down a Rolling Coverage block's own checks, so it appears only when a Rolling Coverage block for the same liveblog is on the page. If a liveblog you chose is deleted, the block falls back to the page's liveblog, or stays hidden if the page has none. The editor shows a notice.

## Settings

The Settings panel holds one setting.

| Setting | Options | What it does |
| --- | --- | --- |
| Ring | Show, Hide | "Fills beside the countdown until the next check, then spins while the check runs. It doesn’t spin for readers who ask their device for reduced motion." Hide leaves the text on its own. Show is the default. |
| Ring position | Before, After | Shown while the ring is on. "After keeps the ring in place when the timer sits at the end of a row, as the countdown changes length." Before is the default. |

## When it doesn't appear

It stays hidden while there is nothing to count down to:

- The liveblog is paused or has ended. If it pauses while the page is open and goes live again, the timer comes back.
- The Rolling Coverage block holds a [Check for Updates](../check-updates/README.md) button, so it checks only when readers ask.
- The reader has switched to another tab. When they come back, the page checks at once and the timer shows it, unless a failed check left a wait that is still running: then the timer counts down the rest of it.
- There is no Rolling Coverage block for its liveblog on the page.

It doesn't appear on Lite Site's text-only pages.

## Styling

The ring and the text take the block's text color, with the ring's track at 30% of it. Typography settings change the text size, and the ring scales with it. The space between them follows the theme's small spacing step. The Dimensions settings control margin.

## What readers see

- The seconds count down once a second, and the ring fills steadily over the same wait. Readers who ask their device for reduced motion see the ring fill but never spin: while the check runs it shows full and still.
- "Entries" follows the entry name set in Rolling Coverage > Settings, on the General tab, for example "2 new updates".
- Inside an Alert layout, or beside any feed that shows no entries, the timer never shows a count, since it can't tell what arrived.
- Screen readers don't hear the countdown or the ring. The Rolling Coverage block already announces new entries.
- If the site sets a minimum poll interval longer than the block's Poll interval, the timer counts down the longer one, as the page does.
- After a failed check, the page waits longer before it tries again, up to 5 minutes, and the timer counts down that longer wait. A check made while the reader's device has no network connection doesn't add to the wait.
