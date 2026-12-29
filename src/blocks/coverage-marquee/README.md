# Coverage Marquee

Rolls the latest entries of a liveblog past in a strip, like a news channel does. Use it on big news days, when many short updates come in.

For one latest entry in a bar, use a Rolling Coverage block with the Flash layout. For a row of entries that stays in place, use the Ticker layout.

## Where to put it

- **In the site's header.** The strip shows on every page until the liveblog ends.
- **On the homepage, or at the top of a story.** It works at any width, on its own or beside other blocks in a Row.

The **Marquee bar** pattern, under **Rolling Coverage - Pages** in the inserter's Patterns tab, is a full-width bar in the site's accent color with the Live badge and the marquee. In a header, set both of its blocks to **Custom** and pick the liveblog in each.

The block is in the inserter's Newspack category, or Rolling Coverage on sites without Newspack.

## Which liveblog it shows

Add the block to a page without a liveblog, and it asks which one to show. After that, the Liveblog panel at the top of the block's settings changes it. The panel doesn't show inside a Rolling Coverage block, where the marquee shows that block's liveblog.

| Setting | What it does |
| --- | --- |
| Automatic | "Shows the liveblog on this page, or a breakout post’s liveblog." It picks the liveblog as [Coverage Status](../coverage-status/README.md) does. |
| Custom | "Always shows this liveblog." Pick the liveblog from the list. |

Automatic works on single posts and pages only. In a header that shows on every page, choose Custom. With Automatic in a template, the editor shows sample entries, because the page isn't known there.

## Settings

| Setting | Options | What it does |
| --- | --- | --- |
| Number of entries | 1 to 20 | How many of the latest entries roll past. 5 is the default. |
| Text | Title only, Excerpt, Title and excerpt | What each entry shows. Title only is the default. An entry without a title shows the start of its text. |
| Excerpt length | 5 to 40 | How many words an excerpt keeps. It ends with "…" when cut. 15 is the default. Shows when Text includes the excerpt. |
| Time | Show, Hide | Starts each entry with the time it was published, in the site's time format. Hide is the default. |
| Separator | None, Dot, Slash, Line | What sits between entries. Dot is the default. |
| Link to all updates | Show, Hide | "Links to the liveblog page. Hidden on that page." It stays in place at the end of the strip. The editor shows a notice while the liveblog has no main page, since the link doesn't show then. Show is the default. |
| Link text | Any text | Leave it empty to use "See all entries", with the site's own word for entries when it sets one. You can also type it on the link in the editor. |

The Motion panel sets how the text moves:

| Setting | Options | What it does |
| --- | --- | --- |
| Speed | 1 to 10 | How fast the text travels. More text takes longer to come around, it never moves faster. 4 is the default. |
| Direction | Left, Right | Which way the text moves. The default is the way the site's language reads: left, or right on a right-to-left site. |
| Show pause button | On, Off | "Some people find it hard to read while something moves. The button lets them stop the text. Without it, readers on touch screens can’t." Off is the default. |

Turn on Show pause button when the strip stays on a page people read, such as a story or a site-wide header. The accessibility guidelines most newsrooms follow (WCAG 2.2.2) ask for a way to stop text that keeps moving, and on a phone the button is the only one.

The strip stands still while the block is selected, and rolls for a few seconds after you change its speed or direction.

## Styling

The block has no look of its own: it takes the text color and font around it. Everything else is in the Styles tab: text, background and link colors, typography, padding, margin, borders on any side, and Block spacing, which sets the gap between entries. The link color applies to the entries and to the link to all updates. Wide and full width are in the block's toolbar.

## What readers see

- The entries roll past without a break. Each links to its entry on the liveblog's page, or to its full story once that is published.
- The text pauses under the mouse, and when a reader reaches one of its links with the keyboard. With Show pause button on, everyone gets a button that stops it. With it off, the button appears only when a reader reaches it with the Tab key, and stays while the text is stopped.
- New entries join as the strip starts over, so the text a reader is on never changes. Edited and unpublished entries update the same way. While a reader has paused the strip, changes wait until they resume it.
- When all the entries fit, the strip stands still, and there is no pause button. A single entry stands still too, unless it's longer than the strip.
- Readers who ask their device for less motion get a still strip they can scroll. So does everyone without JavaScript.
- On a phone, the link to all updates moves under the text.

The block shows nothing when the liveblog has ended or has no entries. In the Marquee bar pattern, the whole bar goes with it.

## Limits

- Password-protected entries, and entries behind a paywall or membership, show their title only. Without a title, they are left out.
- A page opened while the liveblog is paused doesn't check for new entries until it reloads.
