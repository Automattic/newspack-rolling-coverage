# Admin screens: development notes

The plugin's admin screens live in `src/admin/`: the coverages list, each coverage's entries list, Quick Edit, the Slack Connection page and the Settings page. The entries list is a DataViews table; its fields are defined in `src/admin/fields/entries.tsx`. What the plugin adds to the entry editor lives in `src/entry-editor/`, and what it adds to a breakout post's editor in `src/breakout-editor/`.

## Screens and routes

`Admin` (`includes/class-admin.php`) adds the Rolling Coverage menu with three pages: All Liveblogs (`edit_posts`), Slack Connection (`manage_options`) and Settings (`rolling-coverage-settings`). Settings needs `Admin::get_settings_capability()`: `edit_others_posts` when the user has it, else `manage_options`, so anyone who can open one of its tabs sees it. Each page renders the same root element and loads the `admin` bundle, a React app with a hash router (`src/admin/app.tsx`). The page sets the route the app starts on.

| Route | Screen |
| --- | --- |
| `#/coverages` | All Liveblogs (`coverage-view.tsx`) |
| `#/coverages/<id>` | A coverage's entries (`entry-view.tsx`) |
| `#/connection/<tab>` | Slack Connection (`slack-settings-page.tsx`): the connect flow, then the Channel Mappings and Monitor tabs in `src/admin/utils/slack-tabs.ts`. Each tab sets a header subtitle; the setup screen has none. |
| `#/settings/<tab>` | Settings (`settings-page.tsx`), with the General, Slack and AI tabs in `src/admin/utils/settings-tabs.ts`. See [Settings](#settings). |

Old addresses still work. `admin.php?page=rolling-coverage-ai`, no longer registered, reaches `admin_page_access_denied`, where `Admin::redirect_legacy_ai_page()` sends it to `#/settings/ai` on the Settings page. The `#/ai` route goes to the same tab in the app, and `#/connection/settings` loads the Settings page's Slack tab (`slack-settings-page.tsx`), since a hash never reaches the server. The block's Edit the prompt link uses `Admin::get_settings_url( 'ai' )`.

When key takeaways can't run (`AI_Service::is_available()` is false), the AI tab shows an empty state in place of the prompt, with what to set up next and a button to the screen for it. In order: Connector Approvals when approval is pending (`needs_connector_approval()`, which doesn't check credentials, so approving can lead on to the next state); Settings > AI when that screen is registered (`get_settings_url()`); no button when the AI plugin is active but hasn't booted; and otherwise the plugin installer, or Plugins for users who can only activate plugins (`adminUrls.aiPlugin`). Settings > AI links on to Settings > Connectors, where a provider is connected.

On these screens, wp-admin notices printed above the app sit flush with no margin, so they line up with the page header. Inline notices, such as core's update nag, keep theirs.

The app reads its config from `window.newspackRollingCoverageAdmin` (`Admin::get_script_data()`): REST URLs, labels, editor settings and a `capabilities` object. The capabilities only decide what the app shows; every route checks permissions again.

| Capability | Check | Gates |
| --- | --- | --- |
| `canEditPosts` | `edit_posts` | Add Entry |
| `canEditEntries` | `edit_others_posts` | Most entry actions, on any entry |
| `canChangeAuthors` | `Post_Type::can_change_authors()` | Reassign's Author field |
| `canAssignCategories`, `canAssignTags` | `Post_Type::can_assign_terms()` | Reassign's Categories and Tags fields |
| `canCreateCategories`, `canCreateTags` | `Post_Type::can_create_terms()` | Typing a new category or tag in Reassign |
| `canManageTerms` | `manage_categories` | Add Liveblog, and editing and trashing coverages |
| `canManageOptions` | `manage_options` | Slack Connection, Slack connections, and the Settings page's Slack and AI tabs |
| `canManageSettings` | `edit_others_posts` | The Settings page's General tab |

The admin pages load the block editor's assets so Quick Edit can run a block editor. `Newspack\Blocks::enqueue_block_editor_assets` is unhooked while they load, since newspack-plugin's editor UI crashes inside Quick Edit's `EditorProvider`.

Those assets also bring other plugins' copies of the newspack-components stylesheet, Page header included, and some are older than the plugin's. An older one sets the header logo's box to 24px and gives the breadcrumbs a `min-height` that the current header doesn't have, which pushes the logo above the breadcrumb text. `_screen.scss` sets both back to the current header's values under `.newspack-rolling-coverage-admin`, the page region, whose extra class outweighs the older rules whatever order the stylesheets load in.

## DataViews styles

The admin lists run DataViews 22, and `_base.scss` loads its stylesheet (`@wordpress/dataviews/build-style/style.css`) nested under `body.newspack-rolling-coverage-admin-screen`. `Admin::add_body_class()` puts that class on the same screens where `Admin::enqueue_assets()` loads the stylesheet, so keep the two on one list of screens: a screen with the stylesheet and no class gets no DataViews styles at all. The stylesheet's right-to-left version, `admin-rtl.css`, is registered with `wp_style_add_data()`. The block editor's assets bring older copies of the same stylesheet onto these screens: newspack-blocks, newspack-listings, newspack-popups and newspack-manager each bundle one in their editor styles, and WordPress's editor stylesheet carries its own. Their rules use the same selectors, and some load after the plugin's, so without the scope the lists show the older chips, headings and rows. The scope adds a class and an element to every DataViews 22 selector, which also outweighs an older rule that adds one state to the same selector, such as `tr.is-selected:hover`.

A scope can't undo a property that DataViews 22 never sets. Where an older copy sets one and it changes what the lists look like, `_dataviews.scss` sets it back to what DataViews 22 shows without the older copies, as it does for the filter chip's gray background, the uppercase selection count in the bulk actions bar, and the first column heading's negative margin. That reset uses `margin-inline`, since the older copies arrive in both directions on right-to-left sites. Older properties that change nothing in these layouts are left alone, and an `!important` one can't be undone this way. The wrapper's `overflow: auto` and the title column's `width: 1%` come from the same copies; see "Bulk actions" and "List toolbar".

The plugin's own adjustments to DataViews sit one class deeper, under `body.newspack-rolling-coverage-admin-screen .newspack-rolling-coverage-admin`, so they still win over the DataViews 22 rules they change. They include the 48px list gutter the other Newspack lists use: from a 431px wide list up, the toolbar, bulk actions bar, footer, loading and empty states, and first and last columns take 48px of padding instead of DataViews 22's 24px. A first or last heading with a sort button takes 40px, since the button adds 8px of its own, so its label lines up with the cells below. Narrower lists keep DataViews 22's 24px throughout. It's set as padding because the stylelint config doesn't allow setting the `--wpds-dimension-padding-2xl` token.

## List toolbar

Every list goes through `DataViewsWrapper` (`src/admin/components/data-views-wrapper.tsx`), which lays out the toolbar the Newspack admin lists share: filter chips beside the search, the view options and any `header` content on the right, and no funnel toggle. A field with a `filterBy` object shows as a chip, unless it sets `isPrimary: false`. Keep the chips to the filters people reach for first; the entries list shows Status alone. Every other filter is offered under **Add filter**: a `filterBy` with `isPrimary: false`, and any field DataViews makes filterable by default, such as a `datetime` or `text` field with no `filterBy`. A filter added from there becomes a chip with a Remove button, and narrows nothing until a value is picked (`hasFilterValue()` in `src/admin/utils/fields.ts`, for the server query and the list alike). **Add filter** only shows beside a chip, so a list needs at least one chip or its other filters can't be reached. DataViews makes the list inert while it loads, which drops focus to the page whenever a save or a row action refreshes it, so once loading ends the wrapper gives focus back to the element in the list that last had it (a row's actions button, say), unless focus has moved somewhere else meanwhile.

Tables get even column widths (`evenColumns()` and `titleColumnWidth()` in `src/admin/utils/even-columns.ts`): the title column takes an equal share but never less than 30%, and the other visible columns split the rest equally, or all of it when the title, media and description are all hidden. DataViews never sizes the title column, so the wrapper passes its share down as `--newspack-rolling-coverage-title-width` and `_dataviews.scss` applies it to `col.dataviews-view-table__col-first-data`; the older DataViews stylesheet other plugins load gives that column `width: 1%`, which the `!important` there overrides. The shares are percentages of a table that also holds the select and actions columns, so they are scaled down to the space left, and a column never goes below its content (the Author column's avatar and name don't wrap), so the columns come out close to even, not exact. The widths follow whichever columns are shown, so they're worked out on every render and stripped from the view the wrapper hands back. A `width` in a list's `layout.styles` is replaced, while other keys such as `align` are kept. Columns passed in the wrapper's `fitColumns` shrink to their content and take no share, as Channel Mappings does for Disconnect and the entries list does for its date columns (Created and Modified), so a date never wraps. Tags is off by default in the entries list so the default columns fit. DataViews gives every cell a 15ch minimum width, which would stop a table with this many columns from sharing its width, so `_dataviews.scss` drops it for every cell that carries a width. The title's own minimum is 240px, and 160px when the list is 1200px wide or less, so the entries list doesn't scroll sideways at 1280. The list's view is kept in component state only, so a new default applies to everyone on their next visit.

## Bulk actions

Selecting rows in All Liveblogs or a coverage's entries replaces the table's column headings with DataViews' bulk actions: the selection count, a button for each action, and Cancel. At 782px and below, the actions are listed under an **Actions** menu instead. The list's footer, with the item count and the pages, stays at the bottom of the window while the list scrolls. Other plugins (newspack-blocks, newspack-listings, newspack-popups, newspack-manager) load an older DataViews stylesheet on these screens that gives `.dataviews-wrapper` `overflow: auto`. That makes the wrapper the footer's scroll container, and since the wrapper is as tall as its rows, the footer would sit after the last row. `_dataviews.scss` sets `overflow: visible` back on the plugin's screens.

## All Liveblogs

The header holds Settings and Add Liveblog, with a subtitle that depends on whether the user can manage liveblogs. Add Liveblog and the Edit action open `CoverageDrawer` (`coverage-drawer.tsx`), a DataForm with Name, Description, Main page (the `rolling_coverage_canonical_url` meta, see [The main page](#the-main-page)), Status and Advertising. Status options are named after the site's status labels. Description is an internal note, which the core terms route returns only in the `edit` context; the coverages list asks for that context when the user has `canManageTerms`, as everyone who can open the drawer does. In Edit, Save stays disabled until a field changes. A successful save closes the drawer with a snackbar, "Changes saved." for an edit or "Liveblog added." for a new coverage; a failed one keeps it open with the error. The drawer saves through the core terms route, served by `Coverage_REST_Controller`: core lets anyone who can assign coverages to entries (`edit_posts`) create one, since the taxonomy isn't hierarchical, so the controller also requires `manage_categories` to create. The drawer sends every field each time, so each meta key it sends must be writable by anyone who can edit a coverage. A stricter `auth_callback` on one of them fails those users' saves after the other fields are already written.

Each liveblog's entry count shows under its name ("21 entries", from the `entry_count` field as the view's `descriptionField`). Entries (`count`) is also a column, hidden by default and sortable. While it's shown, the line under the name goes, so the count appears once (`withEntryCount()` in `src/admin/fields/coverages.tsx`).

The list opens without trashed coverages (Status is not Trash). While some are in the trash, the toolbar shows "Trash (N)", which switches the status filter to them; "All Liveblogs" switches it back. Both replace any other status filter and keep the rest of the view. Add Liveblog also leaves the Trash view, so the new coverage shows, including from the empty state after the last trashed coverage is deleted.

Row actions live in `src/admin/actions/coverage-actions.ts`:

| Action | Shown | Does |
| --- | --- | --- |
| Edit | `canManageTerms`, coverage not trashed | Opens the coverage drawer. |
| Entries | Always | Opens the coverage's entries. |
| Placements | Always | See [Placements](#placements). |
| Slack Connection | `canManageOptions`, once Slack is configured | Opens `SlackConnectionDrawer`. |
| Trash | `canManageTerms`, coverage not trashed | Confirms, noting when a Slack channel is linked that messages posted while the coverage is in the trash won't become entries, then `POST rolling-coverage/v1/coverages/<id>/trash`. The coverage's status becomes `trash`, keeping the one it had in `rolling_coverage_status_before_trash`, and its entries are hidden on the site until it is restored. The "Liveblog trashed." snackbar ("Liveblogs trashed." for several) offers Undo, which restores what was just trashed as Restore does. |
| Restore | `canManageTerms`, coverage trashed | `POST rolling-coverage/v1/coverages/<id>/restore`, which puts back the status the coverage had, so an ended coverage stays ended and keeps its end time. One with no status kept comes back Live. |
| Delete Permanently | `canManageTerms`, coverage trashed | Confirms, then `DELETE rolling-coverage/v1/coverages/<id>`. Its entries are deleted too, apart from any already in the trash, by a cleanup cron event a minute later, in batches of 50. |

The routes live in `Taxonomy` (`includes/class-taxonomy.php`).

## Settings

All Rolling Coverage settings are on one page, Rolling Coverage > Settings (`settings-page.tsx`), with General, Slack and AI tabs. `getSettingsTabs()` (`src/admin/utils/settings-tabs.ts`) shows each tab only to users with its capability, matching its REST routes: General needs `edit_others_posts` (`canManageSettings`), Slack and AI need `manage_options` (`canManageOptions`). A tab the user can't open, or `#/settings` on its own, goes to their first tab. The breadcrumbs read Rolling Coverage / Settings / the active tab's title, as in newspack-plugin's Settings wizard; Settings is plain text and the trail updates on tab change.

Each tab is made of two-column sections (`Grid`, `SectionHeader`, a `Stack` of fields, `Divider` between sections), sets the page header's subtitle, and puts its own Save in the header, which stays disabled until something on that tab changes and reads the latest save handler from a ref. A tab reports whether it has unsaved changes (`useReportDirty()`), and the page mounts one guard for all of them, `useUnsavedChangesGuard()`. It wraps newspack-components' `useUnsavedChangesDialog`, which asks before links out of the page, reloads and closing the tab. That hook leaves `#/` links to a react-router v5 `history.block`, and this app's router is react-router 7's `HashRouter`, so the guard also sends clicks on `#/` links (the tabs, breadcrumbs) through the hook's `requestConfirm`. It catches the browser's back and forward between hash routes too: a `popstate` listener that the hook's module adds when it loads, before the router adds its own, runs first and stops it, puts the screen's route back with `replaceState`, and asks. Discard Changes swaps in the route the user went to with `replaceState` and a fresh `popstate` for the router, so history ends where Back or Forward would have left it; Cancel stays. A navigation the user approved is let through once, so a click and the `popstate` it causes ask only once. The guard is off while a tab is clean or saving, since tabs report themselves clean while a save is in flight.

### General

`general-settings.tsx`. Each section saves one option through its own route:

| Section | Fields | Route |
| --- | --- | --- |
| Entry Name | Singular, Plural | `rolling-coverage/v1/settings/entry-name` |
| Jump to Latest | Button label | `rolling-coverage/v1/settings/latest-label` |
| Full Story | Full story label | `rolling-coverage/v1/settings/breakout-label` |
| Coverage Status | Live label, Paused label, Ended label | `rolling-coverage/v1/settings/status-labels` |
| Reader Analytics | Send reader events to analytics | `rolling-coverage/v1/settings/reader-analytics` |

The tab loads all five, then shows the form, and Save sends only the ones that changed. The two single-label sections share `fetchLabelSetting()` and `saveLabelSetting()` (`src/admin/utils/label-setting-api.ts`). It refuses an entry name with one word and not the other before sending anything. A failed save shows the first error above the sections and keeps the edits; the sections that saved are no longer marked as changed. A save that succeeds shows a "Settings saved." snackbar.

The options, their limits and what reads them are documented with the blocks: the entry name, the Jump to Latest label and the Full story label in `src/blocks/rolling-coverage/DEVELOPMENT.md`, the status labels in `src/blocks/coverage-status/DEVELOPMENT.md`.

### Slack

`slack-settings.tsx`, with its state in `useSlackIngestionSettings()`. Until Slack is connected, the tab shows the setup screen from Slack Connection instead of the form: `SlackSetup` (`src/admin/components/slack/settings/connect-slack.tsx`), with its own `useSlackSettings()` state. On Slack Connection, a successful Verify & Connect reloads the page; here, `onConnected` marks the page's admin config as connected and switches the tab to the form without a reload, so it loads the settings in place and stays connected when you come back from another tab. Once connected, it loads `GET <slack namespace>/slack/settings` and renders `IngestionSettingsTab` (`src/admin/components/slack/settings/ingestion-settings-tab.tsx`): Ingestion (Ignore prefix, Publish emoji, Draft emoji), Formatting (Highest heading) and Bot User, the WordPress user ingested entries are credited to, with an Edit User link that hands off to the user's profile with a banner back here when newspack-plugin is active. Save sends all four settings to `POST <slack namespace>/slack/settings`. See [Emoji trigger](#emoji-trigger) and [Slack message titles and headings](#slack-message-titles-and-headings).

### AI

`ai-settings.tsx`: the Key Takeaways prompt, saved to `rolling-coverage/v1/ai/settings`, with Reset to Defaults in the header's More actions menu. The over-limit warning and the empty state for a site where key takeaways can't run are described under [Screens and routes](#screens-and-routes).

## A coverage's entries

`EntryView` (`entry-view.tsx`) lists one coverage's entries. Its header holds a subtitle, the Slack channel button ("Connect Slack", or the connected channel's name), Placements, Add Entry, and a More actions menu (`DropdownMenu` with `moreVertical`) holding Add Summary while the coverage has no Summary (see [Summary](#summary)) and Add Score while it has no score (see [Score](#score)). The menu shows only while it holds one of them. Each item opens its modal, and closing the modal returns focus to the menu toggle; when adding the last item through the menu takes the menu away, focus moves to Add Entry. A menu emptied any other way, such as by a poll bringing in a colleague's Summary, leaves focus alone. While the coverage has no entries, the empty state holds Add Entry, and Add Summary for Editors and above (except on an ended or trashed coverage), and the header keeps the Slack button only when a channel is linked; with no channel linked, Connect Slack moves into the empty state as a secondary button before Add Entry. Both Slack buttons open the same Slack Connection drawer, and when connecting or disconnecting swaps one for the other, focus moves to the new one. Add Entry opens [Quick Edit](#quick-edit) on a new entry in the coverage, without leaving the list. On an ended coverage, Add Entry stays disabled, with a tooltip saying which status allows new entries; on a trashed coverage it is hidden.

### Data and live sync

The list reads `GET rolling-coverage/v1/coverages/<id>/entries-view` (`Post_Type::get_entries_view()`, `edit_posts`), which pages, sorts, searches and filters on the server. Below Editor, users who can publish (Authors) see their own entries and everyone's published and scheduled ones, and others (Contributors) see only their own (`Post_Type::entry_visibility_scope()`, applied by `author_scope_where()`). Each row carries the current user's `can_edit` (`edit_post`), `can_publish` (`publish_post`) and `is_own`, so the list can offer exactly what WordPress allows. The list opens without trashed entries (Status is not Trashed).

The Author column shows a row's `authors`: everyone credited for the entry, in byline order (`Post_Type::map_authors()`). That is the entry's WordPress author, or, with Co-Authors Plus active and on for entries, its co-authors from `get_coauthors()`, guest authors included. Each has a `slug`, the nicename, which is what tells people apart: a guest author's `id` is its profile's and can match a user's. The row's `author` stays the WordPress author.

The Author filter is one person ("Author is"), never text. Clicking a name in the column sets it, as the author link on the Posts screen does, and the filter's own list offers the coverage's authors: page replies carry `authors` (`Post_Type::coverage_authors()`), everyone credited for one of the coverage's entries outside the trash, read from its newest 2,000 entries (`Post_Type::AUTHOR_LIST_ENTRIES`). The list is bounded by the coverage's bylines, so it never loads the site's users. The list page sends the person's nicename as `author`, and the route passes it to `WP_Query` as `author_name`. Without Co-Authors Plus that matches the entry's author. With it, Co-Authors Plus rewrites the query itself to match everyone credited, guest authors and linked accounts included, so the plugin keeps no SQL of its own for this. A nicename nobody has lists nothing; WordPress alone would read it as "no author" and list the entries without one. The list checks each row against the filter by `slug`, so an entry that arrives by sync shows only when it credits the person picked.

A row's `title`, and the `summary` an untitled entry is listed by, are plain text, which the list and its snackbars show as text: `Post_Type::plain_title()` removes a title's tags and decodes its entities. A title is stored with `&`, `<`, `>` and square brackets encoded or as typed, depending on where it was written: the editor's visual title field encodes `&` and `<`, kses encodes `&`, `<` and `>` for users who may not post unfiltered HTML, and a title from a Slack message has its square brackets encoded too. So the Title filter (`Post_Type::title_filter_where()`) compares the stored title with those characters decoded, and decodes the filter text as well, since `sanitize_text_field()` encodes a `<` in it. Tags stay in the comparison, so filter text that runs across a formatting tag in a title finds nothing: removing tags in SQL needs `REGEXP_REPLACE()`, which older MySQL versions that WordPress supports lack. Untitled entries are matched by their content, as typed and HTML-escaped.

`useEntries` (`src/admin/hooks/useEntries.ts`) then polls the same route with a `since` cursor every 10 seconds (`SYNC_INTERVAL_MS`), and pauses while the tab is hidden. The route finds changes by modified date, which moves when cron publishes a scheduled entry too (`Post_Type::stamp_publish_modified_gmt()`). It merges the changed rows and shows a snackbar for each change, or one "N updates in the last 10s" snackbar for more than five. A poll that changed anything also recounts the list for the count beside the coverage's name and the "N items" footer (`refreshTotals()` in `entries-api.ts`), with a one-entry page of the same view: the poll returns every changed entry in the coverage whatever the filters, so only the server knows how many the view holds now. An entry moved to another coverage or deleted permanently never reaches this coverage's poll, so its row stays until the list fetches its page again, and the count until then or the next poll that changes something. When too many entries changed for one response (`overflow`), it reloads the page.

The empty state replaces the table and its filters, so it shows only when the coverage has no entries at all, trashed ones included: the Trashed filter is the only way back to them.

### Row actions

Row actions live in `src/admin/actions/entry-actions.ts`. Editors and above (`canEditEntries`) can act on any entry. Below that, the row's own capabilities decide: Authors act on their own entries, Contributors on their own drafts.

An entry is locked when it is archived or its coverage has ended (`isEntryLocked()` in `entries-api.ts`). A locked entry offers no status, Reassign, pin or breakout actions.

| Action | Bulk | Shown | Does |
| --- | --- | --- | --- |
| Quick Edit | No | The user can edit the entry | Opens [Quick Edit](#quick-edit). |
| Edit | No | The user can edit the entry | Opens the entry in the block editor in a new tab. |
| Publish | Yes | Draft or pending, not locked, the user can publish it | Confirms, then publishes. See below. |
| Move to Draft | Yes | Published, pending or private, not locked, the user can edit it | Moves it to draft at once. See below. |
| Create Breakout Post | No | Editors, not locked, not the Summary, no breakout post yet | `POST rolling-coverage/v1/entries/<id>/breakout` (`Breakout`). |
| Restore Breakout Post, Permanently Delete Breakout Post | No | Editors, not locked, not the Summary, the breakout post is in the trash | Through the core posts route. |
| Reassign | Yes | The user can edit the entry, not trashed, not locked, and Co-Authors Plus isn't on for entries | Opens the [Reassign](#reassign) drawer. |
| Archive, Unarchive | Yes | Editors, not the Summary; Archive on a published entry; the coverage hasn't ended | `POST rolling-coverage/v1/entries/<id>/archive` (`Archive_Mode`). |
| Pin, Unpin | No | Editors, not locked, not the Summary | `POST rolling-coverage/v1/entries/<id>/pin`. |
| Trash | Yes | Not trashed, not locked; Editors, or the author of an entry they can publish | Confirms, then `DELETE` on the core entries route. |
| Restore | Yes | Trashed, the user can edit it | `POST rolling-coverage/v1/entries/restore`, in one request for all of them. An entry whose coverage no longer exists comes back in a recovery coverage, shared by entries from the same coverage; creating or reusing it needs `manage_categories`, so without it the entry stays in the trash with an error. An entry in a trashed coverage brings the coverage back in the status it had (`Taxonomy::restore_coverage()`, which needs `manage_categories`), unless it had ended. Archived entries, and entries locked because their coverage ended, trashed or not, can't be restored. |
| Delete Permanently | Yes | Editors, trashed | Confirms, then `DELETE` on the core entries route with `force`. |

Quick Edit and Edit ask for confirmation first on an archived entry, or one whose coverage is paused or ended, naming the coverage's status as the site labels it.

An entry's title opens Quick Edit too, the Summary's in the Summary layout. It goes through DataViews' own clickable title (`onClickItem`, with `isItemClickable` passed down by `DataViewsWrapper`), so the title is a button that Enter or Space opens and that shows the list's focus ring, as a liveblog's name does in All Liveblogs. Only rows the user can edit (`canEditEntryRow()`) and that aren't trashed get it; on the rest the title stays plain text. On an archived entry, or one whose coverage is paused or ended, the title asks first in the view's confirmation dialog, with the same message as the row action. The Edit action still opens the full editor. Since the title opens Quick Edit, no entry action is primary: Quick Edit is the first item in the row's actions menu, so a row shows no actions beside the menu.

Confirmations go through `useConfirmDialog()` (`confirm-dialog.tsx`), an `AlertDialog` from `@wordpress/ui`. When every item of a bulk action fails, `onConfirm` returns `{ error }` and the dialog stays open with the error. When only some fail, the dialog closes, the list refreshes and the first error shows as a snackbar, so a retry doesn't resend the items that went through.

### Publish and Move to Draft

`setEntryStatus()` (`entries-api.ts`) saves `status` through the core entries route, one request per entry, rather than a route of its own. WordPress then checks the user's publish and edit capabilities, and the status hooks run as they do for a save in the editor: open feeds pick up the change on their next poll, and an entry opted in to notify followers sends its push notification on the next cron run, as REST publishes do (see "How notifications are sent" in `src/blocks/coverage-follow/DEVELOPMENT.md`).

- **Publish** confirms first, since readers can't unsee an entry published by mistake. When OneSignal is configured, the confirmation says that entries set to notify followers send a push notification: the list doesn't show which entries are, and Slack entries opt in on their own.
- **Move to Draft** runs at once, since publishing again undoes it.
- **Scheduled entries** get neither action. Publishing one now would also need its date moved to now, so they are left to the editor.

Each saved entry is written to core-data's cache (`receiveEntityRecords()`), which the request bypasses, so Quick Edit opens it with its new status.

### Reassign

`EntryDetailsDrawer` (`entry-details-drawer.tsx`) is a Newspack `Drawer` that edits the author, categories and tags of the selected entries, and the slug and date of a single entry. Reassign is offered, as a row action and in the bulk-actions bar, on every entry the user can edit that isn't trashed or locked, like the other entry actions. With Co-Authors Plus active and on for entries (`hasCoauthorsPlus` in the admin config) it isn't offered at all, since it would replace an entry's co-authors with one person; authors are then set in Quick Edit's or the editor's Authors panel, and categories and tags in their panels there. Each field shows only to users allowed to change it, and the server checks every field again. When several entries are selected and the user may change none of Author, Categories and Tags (possible only with custom roles), the drawer says so instead of showing an empty form.

| Field | Shown | One entry | Several entries |
| --- | --- | --- | --- |
| Author | `canChangeAuthors` | Starts on the entry's author. | Starts on the author they share, or empty. |
| Categories | `canAssignCategories` | Starts with the entry's categories; the save sets exactly what the field shows. | Starts empty; what is picked is added to every entry and nothing is removed. |
| Tags | `canAssignTags` | As Categories. | As Categories. |
| Slug | One entry only | Starts on the entry's slug, decoded for display. | Not shown. |
| Date | One entry only | Starts on the entry's publish date, in the site's time zone. | Not shown. |

- **Author** is a combobox of users who can be authors (`who: 'authors'`, 100 at a time, searched by name as the user types). The person picked replaces the entry's author. Co-Authors Plus sites don't get this field, since Reassign isn't offered there, but the route still takes `author_id` and then replaces all the entry's co-authors.
- **Categories** and **Tags** are `TermTokenField`s (`term-token-field.tsx`), a `FormTokenField` suggesting the site's terms, most used first, and searching as the user types. Terms are told apart by ID. A category with a parent is labeled with the parent's name, such as "Local (Sport)", or with its whole path, such as "Local (News › Sport)", when that label is shared, so two categories with the same name under different parents stay distinct. A category whose label can't yet be told apart from another's (its ancestors haven't loaded, or even its path is shared) isn't suggested until it can be, and tokens already in the field always map back to the terms they show. A label that matches no term becomes a new term, created on save, when the user can create terms there (`canCreateCategories`, `canCreateTags`); otherwise only existing terms are accepted. Creating follows core's REST rule: categories need `edit_terms` (`manage_categories`), tags only `assign_terms` (`edit_posts`).
- **Slug** is a text field. The server sanitizes it, and WordPress makes it unique when the entry is published or scheduled. When the saved slug of a published or scheduled entry differs from the one typed, the success notice names it; for a draft it doesn't, since the slug isn't final yet.
- **Date** is a button showing the entry's date in the site's date and time format (`formatSiteDateTime()`). It opens core's `__experimentalPublishDateTimePicker` in a popover beside the drawer, as the post editor does for a post's date, with a 12-hour clock when the site's time format shows AM/PM. The row's date carries the site's offset, so the drawer formats it in the site's time zone (`getEntryDate()`). The picker works in the site's time zone and gives back the date with no offset, which is sent as it is; a value with an offset would be formatted in the site's time zone first (`toSiteDateTime()`). The picker's Now sets the current time in the site's time zone, following the post editor's Now. The help text says a published entry can't be dated in the future.

Save stays disabled until a field changes, and only changed fields are sent. Closing with unsaved changes asks first. The drawer stays open with an error when nothing was saved; otherwise it closes with one snackbar for the entries that changed and another for those that didn't, invalidates core-data's cached records of the changed entries so Quick Edit shows them as saved, invalidates every list core-data has cached (`getEntityRecords`), the editor's term panels included, when terms were created, and refreshes the list.

It sends `POST rolling-coverage/v1/entries/details` with `entry_ids` (1 to 100) and any of `author_id`, `categories` and `tags` (each `{ ids, names }`), `slug`, `date` (the site's local time, `YYYY-MM-DDTHH:mm:ss`) and `append`, which the drawer sends for several entries. `Post_Type::handle_bulk_edit_details()` works in three passes:

1. **The request.** The permission callback (`can_edit_details()`) needs `edit_posts`, plus `can_change_authors()` (`edit_others_posts`, and Co-Authors Plus's `current_user_can_set_authors()` when it is on for entries) when `author_id` is sent, and the taxonomy's `assign_terms` for each of `categories` and `tags` sent. The request is then refused, before anything is written, when it changes nothing, sets a slug or date on more than one entry, names an author who can't `edit_posts`, has a date that can't be read, sends a term ID from another taxonomy, includes a term the user can't `assign_term`, or names new terms the user can't create. Names are matched to terms by name, ignoring case, never by slug, as `wp_insert_term()` matches them (`find_term_by_name()`); the database's collation also ignores accents, so candidates are compared again and "Cafe" doesn't match "Café". In a hierarchical taxonomy only top-level terms match, since a typed name is a new top-level term; a category under a parent is picked by ID.
2. **Each entry** (`check_entry_details()`), without writing anything. It must exist and not be trashed, and the user must be able to `edit_post` it. An archived entry, or one locked because its coverage ended (with Archive Mode's "coverage ended" message), is refused. Dates follow `wp_insert_post()`'s one-minute rule, which it applies on every save: a published entry given a date a minute or more ahead is refused, since WordPress would quietly schedule it, and saving a scheduled entry dated less than a minute ahead publishes it, so that needs `publish_post`. This covers a scheduled entry whose time passed without cron publishing it, even when the request sends no date.
3. **The writes**, only when at least one entry passed. Terms named but not found are created then, so a request where every entry is refused creates none, and a term the request created that no entry ended up with (because every save failed, or a later term couldn't be created) is deleted again. Each entry that passed gets its co-author and terms written first, because the save's hooks need them (Co-Authors Plus reads `post_author` back from its author terms on every save, and the save re-applies categories and tags), and is then saved through `Post_Type::touch_entry()` with any new author, slug and date. That save keeps the content as stored, re-applies the entry's tags by ID rather than by name (names are looked up by slug first and can land on a different tag), and bumps the modified date so open feeds re-render the entry. If a later step fails, what was written before it stays, and the entry is reported as failed. A scheduled entry this publishes has its push notification settled at once (`Push_Notifications::settle_rest_publish()`), as the core entries route does.

With Co-Authors Plus, the new author's nicename is looked up first (`get_coauthor_by()`), and nothing is written unless it leads to that user, so a guest author holding the same nicename is never credited. The writes run with term counting deferred (left deferred if it already was). The coverages' newest-entry times aren't refreshed on each save: `Newest_Entry::on_status_change` is unhooked for the loop, and each coverage of an entry that was or is published or scheduled is refreshed once afterwards.

It answers 200 with `{ results: [ { entryId, updated, error, slug } ] }`, whether or not some entries failed; `slug` is the saved slug, present only when one was sent.

Tests: `tests/test-entry-details.php` and `tests/test-entry-author.php`. The Author column, the Author filter and the list of authors it offers are covered by `tests/test-entry-coauthors.php`; which entries a co-author's name finds is Co-Authors Plus's own query rewrite. The entries-view route is covered by `tests/test-entries-view.php`, restoring entries by `tests/test-entry-restore.php`, and Archive Mode's locks by `tests/test-archive-mode.php`.

### Score

A coverage can have a score, which the [Scoreboard block](../blocks/scoreboard/DEVELOPMENT.md) shows. `useScorePanel()` (`score-panel.tsx`) gives `EntryView` two things: the Add Score item for the header's More actions menu (`addControl`, a `DropdownMenu` control), and `ScorePanel`, the row above the list with its modals. `ScorePanel` is keyed by the coverage ID, so moving to another liveblog's entries (Back and Forward keep `EntryView` mounted) starts it afresh: an open modal closes, and a save still out finishes against the liveblog it started on and never touches the next one's row or context.

- **Add Score**, in the header's More actions menu, shows while the coverage has no score, to users with `canManageTerms`, except on a trashed coverage. It opens a modal with First team and Second team, both required, and saves both teams at 0 with an empty status and the `active` badge style.
- **The row** shows once the coverage has a score: a `NumberControl` for each team, labeled with the team's name, with + and − buttons (`spinControls="custom"`) from 0 to 999, a Status field (`InputControl`, since `TextControl` has no compact size), a Badge menu (`SelectControl`) for the score's `badge`, and a menu with Edit Teams (the same modal) and Remove Score (a confirmation, then `null`). The + and − buttons, the arrow keys and the Badge menu save at once; a typed number, like Status, saves on Enter or blur, and an empty or non-numeric one goes back to the saved score, so readers never see the digits typed on the way. The Badge menu lists `SCORE_BADGES` (`active`, `paused`, `archived`) by the site's status labels (`useStatusLabels()`, so a renamed "Live" shows renamed here too); it picks the Coverage Status badge style a Scoreboard with "Show status as a badge" gives the status line. The two scores, Status and Badge sit directly in a wrapper (`.newspack-rolling-coverage-score__fields`) laid out with CSS grid: three equal columns for the scores and Status, and a fourth as wide as the Badge menu needs, filling the row up to 628px wide so a short score isn't stretched, and one column below the small breakpoint (600px), the same breakpoint as the band's padding. The menu sits after the fields, bottom-aligned with them. The layout is in the stylesheet rather than the `Grid` component, whose responsive columns paint one column on mount and reflow after an effect. The controls use the components' compact size (`size="compact"`, and `toggleProps` for the menu), so the fields are 32px high. The row sits in a band directly under the page header, on the design system's lightest grey surface (`--wpds-color-background-surface-neutral-weak`), with a full-width bottom border in the header's own border color and width (`--wpds-color-stroke-surface-neutral-weak`, `--wpds-border-width-xs`) that separates it from the list's search and filters.
- Users without `canManageTerms`, and everyone on a trashed coverage, get the score as text and no controls.

Every change shows at once and saves the whole score as `meta.rolling_coverage_score` through the core coverages route, which checks `manage_categories` again. Saves go out one at a time: steps taken while one is out go in the next request, which carries the newest score, so a slow request never lands after a newer one. When the last save fails, the row goes back to the last saved score and an error snackbar gives the reason. Each saved score is written to the coverage in the admin context, so moving away and back shows it. The score's meta and route are in `src/blocks/scoreboard/DEVELOPMENT.md`.

## Summary

A coverage's Summary is the entry its feed shows once, above every other entry, in the layout's summary card; publishers use it for a short "What we know" list kept up to date where the entries are. `Summary` (`includes/class-summary.php`) holds it.

- **Storage.** The Summary is an entry with the protected `_rolling_coverage_summary` meta (`Summary::META_KEY`), assigned to its coverage like any entry. A coverage holds at most one outside the trash. The flag lives on the entry, so a trashed Summary is still one, and comes back as one.
- **Starting one.** `POST rolling-coverage/v1/coverages/<id>/entries` with `summary` (`Post_Type::handle_create_entry()`, through `insert_auto_draft()`, which plain entries share) starts an empty auto-draft flagged as the Summary, credited to the user, for Editors and above (`edit_others_posts`, as pinning). Every start is a fresh auto-draft, since Quick Edit's Cancel deletes the one it opened, and two people starting a Summary at once must not share a post. While the coverage has a saved Summary outside the trash (`Summary::get_current()`, which leaves auto-drafts out), the route answers 409 (`rolling_coverage_summary_exists`). The core entries route refuses any save that would leave two outside the trash, such as publishing the second of two auto-drafts started at once, or moving a Summary into a coverage that has one (`Summary::check_rest_save()` on `rest_pre_insert_rolling_cov_entry`), and Restore refuses a trashed Summary while the coverage has another.
- **Left out everywhere else.** `Summary::filter_query()` (`pre_get_posts`, so `get_posts()` too) adds a `NOT EXISTS` clause on the flag to every entry query that doesn't set `rolling_coverage_summary` to `include` or `only`, and to every main query except the one for a single entry. So the feed, its polls, load more, the jump to the latest entries, Lite Site pages, the newest entry the Coverage Status block reads (`Newest_Entry`), the structured data (`Schema`), key takeaways (`AI_Service`), placements and share links never see it, and none of them count it as a new entry. The coverage's entry count leaves it out too (`Summary::update_term_count()`, the taxonomy's `update_count_callback`). Push notifications skip it (`Push_Notifications::maybe_notify()`), and the entry editor offers no Push Notifications opt-in for it. Slack never touches it: only this route flags an entry, and Slack only creates entries from messages and edits those. Its permalink redirects to its coverage page, with no entry to jump to (`Social_Sharing::redirect_entry_to_canonical()`).
- **REST.** The core entries route lists it and flags it with `isSummary`. The entries list's route asks for it (`include`) and lists it ahead of everything (`rolling_coverage_summary_first`, in `Post_Type::orderby_pinned_first()`), with `is_summary` on its row; each page reply carries `summaryId`, the coverage's saved Summary outside the trash whatever the filters, or 0.
- **The Summary refuses** to be pinned, archived or given a breakout post (`rolling_coverage_summary_unsupported`), and the list doesn't offer those actions on it.

In the list, the Summary's row comes first, with the pin as its marker (labelled "Summary, from WordPress" for screen readers and on hover) and a "Summary" badge after the title (`Badge` from `@wordpress/ui`). `mergeSyncDelta()` keeps it first when a poll brings new entries. While `summaryId` is 0, **Add Summary** shows to Editors and above, on a coverage that hasn't ended or been trashed: in the header's More actions menu, or as a secondary button among the empty state's actions while the coverage has no entries. It opens Quick Edit on a new Summary (`QuickEditModal` with `isSummary`), titled "Add Summary", which starts it through the route above and otherwise works as [Adding an entry](#adding-an-entry), in Quick Edit's Summary layout. Once saved, the Summary is edited like any entry, in Quick Edit or the entry editor. Trashing it takes the card off the feed and brings Add Summary back; a poll's recount (`refreshTotals()`) keeps `summaryId` current when someone else adds or trashes one.

## Dates and times

Every date in the admin lists (Created and Modified, the archived tooltip, Slack Last Sync and the Slack monitor's Time) and the entry drawer's Date is formatted with `formatSiteDateTime()` in `utils/site-date.ts`. It follows Settings > General: the site's date format and time format, joined by a translatable pattern, in the site's time zone. A string with no offset is read as site time. The Created and Modified fields set it as their `getValueFormatted`, so an active filter's chip shows the same format as the cells. The Slack monitor's Time, in the list and the event drawer, passes `{ seconds: true }`, which adds seconds to the site's time format right after its minutes, so events a few seconds apart can be told apart (`withSeconds()`). Don't use `getSettings().formats.datetime`, which DataViews' `datetime` type uses by default: it is the locale's default format, not the site's setting.

## Quick Edit

Quick Edit (`src/admin/components/quick-edit-modal.tsx`) opens an entry in the block editor in a modal over the entries list. It has two layouts, which share the modal itself: loading or starting the entry, the editor and its data registry, the unsaved-changes guard and the notices.

- **Entries** open in a layout like the post editor's (`quick-edit-editor-layout.tsx`), full screen: a header, the canvas with the block toolbar floating over the selected block, and a settings sidebar. Adding an entry uses it too.
- **The Summary** keeps a layout like P2's comment editor (`quick-edit-comment-layout.tsx`): a centered dialog with one toolbar row on top, the canvas, and Cancel and Save at the bottom. Adding a Summary uses it too. On screens narrower than 600px it is a bottom sheet as tall as core's Modal allows (the screen less a 40px strip of the page above it), so the canvas has room to write in however short the Summary is.

The modal picks the layout when it opens, from the list row's `isSummary` or the `isSummary` prop of a new Summary. Both share the canvas (`quick-edit-canvas.tsx`). With a block theme it keeps the title and blocks to the theme's content width, as the post editor does: `Admin::get_script_data()` sets `supportsLayout` from `wp_theme_has_theme_json()`, as the post editor's screen does, and since the theme's global styles don't carry the constrained layout's rules, the blocks get them from `BlockList`'s `layout` (the theme's `layout` setting) and the title from a rule added to the canvas styles. A classic theme's editor styles size the canvas instead. Once the editor is ready (the entry has loaded and the editor's own setup requests have finished) the WordPress `Modal` header is hidden, so every control in it is the layout's. Until then the Modal keeps its own header, close button and a "Fetching entry…" loading state, so an entry that never loads can still be closed and the frame is never blank. The layout then fades in; the fade is a keyframe animation, not a transition, because the editor mounts already ready and a transition would have no frame to start from.

### The entry layout

- **Header** (`quick-edit-editor-header.tsx`). The document tools on the left (`quick-edit-document-tools.tsx`: the block inserter, Undo and Redo, the document overview), and on the right, in this order, a Settings toggle for the sidebar, the editor's own save buttons and a close button, so the primary button sits beside the close button and the focus order follows. The save buttons are `PostSavedState` and `PostPublishButton` from `@wordpress/editor`, with the editor's labels and states: Save draft and Publish on a draft, Save on a published entry, Submit for Review for contributors. Publish goes straight through, since the pre-publish panel doesn't fit in the modal. An entry locked by Archive Mode, or one saved while another entity has unsaved edits, gets a plain Save that keeps its status instead: core's Publish button then reads "Save" but still publishes a draft. That Save also saves the other entities' edits (site settings, patterns, navigation), which the post editor leaves to its save panel, but never another entry's, since edits on another entry can come from the page's shared undo history rather than from this Quick Edit. Like core's buttons it waits while saving is locked. Saving keeps Quick Edit open, as the post editor stays open: each successful save refreshes the list and the entry's row, and the editor's save snackbar shows in the modal. A failed save shows its error there too, including one an `editor.preSavePost` filter or an `editor.savePost` action stops, which the editor reports only through its `editor-save` notice (`useQuickEditSaveResult()`). The editor's save shortcut, `core/editor/save` (Cmd+S or Ctrl+S), saves with the entry's current status and never acts as Publish. A status picked in the Status row is part of that status, so a draft set to Published there publishes on the shortcut, as in the post editor. `EditorProvider` handles the shortcut (not while saving is locked, and not when there is nothing to save) but leaves registering it to the post editor's layout, so `QuickEditModal` registers it while Quick Edit is open, in either layout, and keeps it from reaching the browser's Save Page dialog while the entry loads. In the Summary layout the shortcut saves with the current status, and a new Summary's first save closes Quick Edit, as the footer's buttons do. Status and Publish date changes in the sidebar apply on the next save. The close button is the way out: it closes without saving, asking first when there are unsaved changes, with newspack-components' `useConfirmDialog` set up as its unsaved-changes dialog is elsewhere in Newspack: no title bar, "You have unsaved changes that will be lost. Discard changes?", Cancel and Discard Changes.
- **Sidebar** (`quick-edit-sidebar.tsx`). Entry and Block tabs (`Tabs` from `@wordpress/ui`), switching between them as blocks are selected and deselected, as the post editor's sidebar does. The Block tab is `BlockInspector`. From the medium breakpoint (782px) up the sidebar starts open beside the canvas; below it, it starts closed and opens over the canvas, as the post editor's does on a phone.
- **Entry tab** (`quick-edit-entry-panel.tsx`). The entry's title and a ⋮ actions menu, then Status, Publish and Author rows (the Publish row is labeled Date from WordPress 7.2) laid out like the post editor's summary. Core's `PostStatus` isn't exported, so the Status row is a trimmed copy: Draft, Pending, Private and Published, with Scheduled listed only while the entry is scheduled (the Publish row schedules), no password or sticky, and Private not offered while the entry has a password. A locked entry's status and date are read-only, and so is a contributor's status. A contributor gets no Publish row, as in the post editor, since `PostSchedulePanel` needs the publish action. The Publish row is core's `PostSchedulePanel` and the Author row core's `PostAuthorPanel`. From WordPress 7.2, whose post editor summary shows its rows as DataForm panel fields, the rows follow that look instead (`usesSummaryFields` in the admin config, set when `wp_register_entity_fields()` exists): each is a `QuickEditSummaryField` (`quick-edit-summary-field.tsx`) with core's DataForm panel markup and classes, so the post editor's styles apply: a grey label, a bold value, and a pencil that shows on hover or focus and opens the row's popover from anywhere on the row. The rows read Status (the status's icon and label), Date and Author (the author's avatar and name), as in the post editor. Their popovers keep the same content as before 7.2: the Status options, core's `PostSchedule`, and core's `PostAuthor`. A read-only row is greyed out and has no pencil.
- **Actions menu** (`quick-edit-entry-actions.tsx`). Core's `PostActions` is private, so the menu offers the list's own row actions for the entry, minus Quick Edit, Publish and Move to Draft (the header and the Status row do those) and Reassign (its drawer opens on the list behind the modal). Edit, Create Breakout Post, Archive and Unarchive work from the saved entry, so they are disabled with "Save your changes first." while there are unsaved edits. `EntryView` refetches the entry's row by ID (`entries-view?post_id=`) after each menu action and each save, since the list's current page may not hold it, and closes Quick Edit once the entry is trashed or no longer in the coverage. A new entry has no row until its first save, so its menu shows from then on.
- **Push Notifications.** While the entry isn't published and OneSignal is set up, the Entry tab shows the entry editor's `PushNotificationsControl` (`src/entry-editor/push-notifications-control.tsx`) in a Push Notifications panel. Quick Edit saves through the core entries route, so the opt-in is sent with the save and settles as it does in the entry editor; see `src/blocks/coverage-follow/DEVELOPMENT.md`.
- **Categories and Tags.** Below the plugin panels, the Entry tab shows core's `PostTaxonomiesPanel`: a panel for each taxonomy entries support that has `show_ui` on and that the user can assign terms in, so the coverage taxonomy stays out. The panels always start collapsed: their open state lives in Quick Edit's in-memory preferences (see "Block toolbar preference"), so it ignores the post editor's and lasts only while the modal is open. A collapsed panel renders nothing, so a taxonomy's terms are only fetched once its panel is opened. The coverages page preloads `/wp/v2/taxonomies?context=edit`, which the panels need before they show, so opening an entry doesn't wait on it. Reassign edits the same terms from the list, for one entry or several, except with Co-Authors Plus on for entries.
- **Co-Authors Plus.** Co-Authors Plus removes `wp:action-assign-author` from entries, which hides `PostAuthorPanel`, and shows its own Authors panel through `PluginDocumentSettingPanel`. The admin page fires `enqueue_block_editor_assets` for third-party blocks, so every plugin's editor panels load there; Quick Edit renders an allowlist (`plugin-coauthors-document-setting`, in `quick-edit-settings-panels.tsx`) into `PluginDocumentSettingPanel.Slot`, each inside an error boundary. Co-Authors Plus only loads its sidebar script on the edit screens of the post types it supports, so `Admin::enqueue_coauthors_panel()` loads it on the coverages page when Co-Authors Plus is active for entries and the user can set authors. The panel renders outside a plugin context, so its open state isn't shared with the full editor's.
- **Phones.** Below 600px the modal fills the screen (`isFullScreen`, with the content's bottom margin removed), so there is no strip of the page above it and no gap below it.

### The Summary layout

- **The block toolbar is pinned to the toolbar row** (`quick-edit-block-toolbar.tsx`), the way the post editor's Top Toolbar mode pins it.
- **The block inspector is a popover under the gear** (`quick-edit-inspector.tsx`), not a sidebar. The gear is disabled until a block is selected. The popover closes when the selection goes away or focus leaves it, except when focus lands on the gear or in another popover: the color and font-size controls inside the inspector open their pickers that way. The gear cancels its own `mousedown` so a click never moves focus; Safari would otherwise close and reopen the popover in one click.
- **Cancel and Save** (`quick-edit-save-bar.tsx`) sit in the footer. Save calls the editor's `savePost()`, keeps the modal open and refreshes the list.

### Adding an entry

Add Entry opens the same modal with no entry yet, titled "Add Entry". The editor needs a post to work on before anything is saved, so the modal first asks `POST rolling-coverage/v1/coverages/<id>/entries` (`Post_Type::handle_create_entry()`, the entry post type's `create_posts`, which contributors have) for an empty auto-draft credited to the user and assigned to the coverage, as `post-new.php` does for a post, showing "Preparing entry…" meanwhile; an error shows in the modal in its place. The route's response also carries the auto-draft as the core entries route returns it in the `edit` context (`rest_preload_api_request()`), which `createEntry()` hands to api-fetch's preloading middleware, so the editor then loads it like any entry without a second request and opens with the caret in the title, as the post editor opens a new post: `PostTitle` focuses itself only while nothing has focus, and the Modal has focused its frame by then, so the modal calls the title's own focus method as it mounts.

A new entry opens in the entry layout, whose header shows the editor's Save draft and Publish, or Submit for Review for users the REST API gives no `wp:action-publish` link (contributors), both disabled until the entry has a title or some content. They save through the editor's `savePost()`, so the core entries route applies the user's capabilities and the status hooks run as for a save in the editor (feeds, push notifications). Each save refreshes the list and, like an existing entry's, keeps Quick Edit open on the saved entry, which gets its row's actions menu in the sidebar from the first save on. A new Summary opens in the Summary layout, whose footer offers Save Draft and Publish (or Submit for Review), each setting the status it saves right before saving, so a status left behind by a failed save never rides along. Its first successful save closes the modal, since the Summary is in the list now, and refreshes the list; the editor's own save snackbar ("Draft saved." with View Preview, or "Entry published." with View Entry) arrives a tick later and shows on the page, so this close leaves the notices alone, unlike Cancel. Closing with nothing typed closes at once; with edits it asks to discard them, as for an existing entry. Either way, closing before the first save deletes the auto-draft, which is still empty on the server, so an abandoned entry leaves nothing behind; a delete the server refuses (the coverage ended meanwhile) leaves it to core's cleanup.

An auto-draft is not an entry yet, on either side:

- The list never shows one: the entries-view route only ever queries the statuses in `Post_Type::ALLOWED_STATUSES`, and the coverage's count leaves it out.
- It is not coverage activity: `update_coverage_last_modified()`, which every hook that marks activity in a coverage funnels through, leaves the coverage's last-modified time alone for it.
- Its dates float until it is first saved. `normalize_entry_gmt_dates()` leaves an auto-draft's zero GMT dates in place, so core's `$clear_date` rule dates the entry at its first save, as a draft or published, rather than at the moment the modal opened; from then on the entry keeps its date across publish like any other.
- One that is neither saved nor cancelled (the tab was closed, say) is deleted after a week by core's daily `wp_scheduled_auto_draft_delete` event, which the route schedules as `post-new.php` does.

The route refuses an ended coverage with Archive Mode's "can't be added" error, a trashed coverage with `rolling_coverage_coverage_trashed`, and an unknown one with a 404. The first save is gated the same way: `Archive_Mode::block_rest_writes()` counts an auto-draft's coverage as new, so a coverage that ended while the modal was open refuses the save with the same error, shown in the modal.

Tests: `tests/test-new-entry.php`.

### Both layouts

- **Block toolbar preference.** `EditorProvider` ignores `hasFixedToolbar` in its settings and reads the `core.fixedToolbar` preference, so the modal wraps the editor in a child data registry with its own `core/preferences` store, where the flag is `true` for the Summary layout and `false` for the entry layout. The entry layout has nowhere to pin the toolbar, so without this a user who turned on Top Toolbar in the post editor would get no block toolbar at all. The page's own preferences store is off limits: WordPress core attaches the user's persistence layer to it on every page that loads `wp-preferences`, so a write there would change the toolbar in the user's real post editor at once. A second instance of core's store would leak too: every instance saves through one shared persistence layer, and each save writes that instance's whole state over the user's saved preferences. So the child registry's `core/preferences` is an in-memory stand-in (`utils/quick-edit-preferences.ts`) that never saves. The trade-off is that the user's saved post-editor preferences (hidden block types, icon labels, focus mode, caret behavior) do not apply inside Quick Edit, and editor controls that write preferences, such as the link control's Advanced drawer or a sidebar panel's open state, write to this throwaway store instead.
- **The inserter is a popover under "+"** (`quick-edit-document-tools.tsx`) in both layouts, and inserts after the selected block, or at the end.
- **Unsaved edits.** Closing with unsaved edits asks to discard them, in newspack-components' unsaved-changes dialog (`useConfirmDialog` with its title hidden). Once the editor is ready, Escape, a click outside and the modal's close button are off, so every close goes through that check.
- **Everything renders inside `EditorProvider`.** The provider runs `core/editor` and `core/block-editor` together in one sub-registry beneath the child registry above; core-data and notices resolve to the page registry. That sub-registry copies the two editor stores' private selectors and actions from its direct parent only, so the child registry registers both stores as well; without them the editor throws on mount. That layering is why the unsaved-changes guard, `useEntityRecord().hasEdits`, can read from outside the provider while undo, redo and the block toolbar have to sit inside it.
- `EditorProvider` stays inside the `Modal` so the block editor's own modals (media editor, pattern rename and duplicate) nest in it instead of closing Quick Edit. A `Popover.Slot` inside the provider keeps every popover (block library, document overview, inspector and the pickers inside it, block toolbar and its dropdowns, the sidebar's dropdowns, the in-canvas quick inserter) within the modal frame and its focus trap, so the stylesheet has no rules for the body-level fallback container.
- Save results come through the notices store: `SnackbarNotices` from `@wordpress/notices` renders them inside the modal, above the Summary layout's footer. Both layouts report how a save ended through `useQuickEditSaveResult()`, which works whichever button started the save, the editor's own included. `wp.editor.EditorSnackbars`, which did the same, is deprecated in WordPress 7.0 and removed in 7.2. A failed save's error notice carries a fixed ID, so the next save removes it: a new Summary's first successful save closes the modal without clearing the page's snackbars (the editor's own success notice is on its way), and an error left from an earlier attempt would otherwise show on the page beside it.
- **Setup.** The admin page isn't a post editor screen, so core blocks are registered on first open (`ensureEditorInitialized()`), and the editor settings come from `get_block_editor_settings()` in the script data, with template mode off.
- **Preloading.** `EditorProvider` renders nothing until core-data has the entry type and the active theme, and it asks for those, the site's settings and permissions, the block pattern categories and the global styles only once it mounts, after the entry has loaded, in chained requests that each boot WordPress again, which on a site with many plugins adds seconds before the editor shows. So the coverages page preloads them, as the post editor's screen does in `wp-admin/edit-form-blocks.php` (`Admin::preload_editor_data()`, through `block_editor_rest_api_preload()`). Opening an entry then waits on the entry's own request alone. Preloaded responses are used once and core-data keeps them, so later opens don't ask again. The site's base data is requested with a fixed `_fields` list, and the preloaded path has to match it field for field, or core-data fetches it again.

## Entry sources

Every entry records where it came from in the `rolling_coverage_entry_source` meta (`Post_Type::META_ENTRY_SOURCE`): `slack` for entries ingested from Slack, `wordpress` for entries written in the editor. Entries with no meta count as `wordpress`. `getEntrySource()` (`src/admin/utils/fields.ts`) applies that default, so any slug it doesn't recognize also reads as `wordpress`.

The entries list has no Source column. The source shows as a marker before the title, rendered by the `title` field:

- An unpinned entry shows its source's logo, a 10px glyph centered in the marker box (`.newspack-rolling-coverage-entry-title__source`). The box is 24px wide and one line of the title tall (`1lh`), so the marker centers on the title's first line whether the title wraps or not.
- A pinned entry, and the Summary, show only the pin, never a pin and a logo. The pin's color carries the source instead: the regular text color for WordPress, the source's brand color for anything else (`#e3066a` for Slack, from `.newspack-rolling-coverage-entry-title__pin--slack`).
- The marker's text ("From Slack", "Pinned, from WordPress", "Summary, from WordPress") is hidden text for screen readers and the tooltip on hover, so color is never the only cue.

The `source` field stays defined, with no `render` and `enableHiding: false`. DataViews builds filters from fields whether or not they're shown, and Source declares `filterBy`, so it shows as a filter chip but never as a column.

## Slack authors

An entry ingested from Slack is credited to the WordPress user whose Slack member ID or handle matches the message's author, and to the Slack bot user (`Slack_Config::get_or_create_bot_user_id()`) when nobody's does. The value is set in the **Slack handle** field of the **Rolling Coverage** section on the profile and user edit screens, and stored in the `rolling_coverage_slack_handle` user meta (`Slack_Author_Resolver::META_SLACK_HANDLE`). The section shows only for users who can `edit_posts`, since nobody else can be credited.

- A value that starts with `U` or `W` and is uppercase letters with at least one digit (`Slack_Author_Resolver::is_member_id()`) is a member ID; anything else is a handle. Values are stored trimmed and without a leading `@`.
- Saving a value that another user who can `edit_posts` already has is refused with an error on the profile screen, so a message has one person it could be credited to. Users without `edit_posts` are ignored, so a value left on a demoted user's profile can come back alongside someone else's when that user regains `edit_posts`; the lower user ID is then credited.
- A member ID typed in lowercase is a handle, so it never matches its owner's messages. Slack's **Copy member ID** gives it in uppercase.
- At ingest, `Slack_Author_Resolver::resolve_author()` compares the message's member ID with stored member IDs, exactly. It then compares the author's Slack display name, full name and username, in that order, with stored handles only, ignoring case as the database collation does. Names are free text their owner can change, so a name shaped like a member ID never reaches a member-ID mapping. Only users who can `edit_posts` are credited.
- Names need Slack's `users.info` lookup (1s budget on the webhook). When it fails, only a member ID can match.
- Images uploaded with the message are owned by the same user as the entry.
- The ingest log's `author` field records what matched (`member_id`, `display_name`, `real_name`, `name` or `bot`), so entries credited through a name can be found if one turns out to be wrong.

Trust model:

- Anyone in the Slack workspace can change their name to match someone's handle. A handle therefore tells who posted only as far as the channel's members can be trusted to use their own names. Slack never lets anyone change a member ID, which is why the field recommends one.
- The field is self-service: anyone who can `edit_posts` can enter any value on their own profile, including a colleague's member ID, and nothing checks it against Slack. A value is first come, first served, and an administrator settles a dispute by clearing it on the other profile.
- On multisite, the meta is shared across the network, but the duplicate check only sees users of the current site.

Tests: `tests/test-slack-author-resolver.php`, and the end-to-end cases in `tests/test-slack-webhook.php`.

## Adding a source

The taxonomy already anticipates other chat platforms (Beeper, WhatsApp, Telegram). A new source needs each of these:

1. A `SOURCE_*` constant in `src/admin/utils/fields.ts`, recognized by `getEntrySource()`.
2. An option in the `source` field's `elements`, so the filter offers it.
3. A logo for the unpinned marker. Draw it to fill its frame edge to edge, like `SlackIcon` (`src/admin/shared/icons/`), so it renders at 10px like the others. The WordPress icon from `@wordpress/icons` fills 20 of its 24 units, so it renders at `size={ 12 }`.
4. A pin color: a `.newspack-rolling-coverage-entry-title__pin--<source>` modifier in `src/admin/styles/components/_dataviews.scss` set to the source's brand color, applied in the `title` field's `render`. Without one, a pinned entry from the new source looks like a pinned WordPress entry.
5. Marker labels for both states ("From …" and "Pinned, from …").

Until a source has them, its entries show the WordPress marker, yet "Source is WordPress" leaves them out, because the filter matches the stored slug.

The server needs no change beyond the ingest path writing the slug to the meta. The entries endpoint's `source` and `source_exclude` filters accept any slug, with `wordpress` special-cased to include entries that have no meta.

## Slack messages that become entries

Only messages a person writes become entries. `Slack_Ingestion_Service::should_filter_message()` decides, for message events and for a message read again after a trigger emoji. It keeps four subtypes (`Slack_Ingestion_Service::INGESTED_SUBTYPES`):

- no subtype, an ordinary message;
- `file_share`, a message that shares files (only its images are imported);
- `thread_broadcast`, a thread reply also sent to the channel;
- `me_message`, a `/me` message.

Every other subtype is skipped: bots' posts, edits, deletions, and the notices Slack posts in the channel, such as someone joining, setting the channel's description, or pinning a message. Slack adds notices over time, so a subtype missing from the list is skipped rather than published. A message with a `bot_id` is skipped whatever its subtype. The Monitor tab's line for a message this filter skips records its subtype.

`SlackAdapter::shouldIngest()` in `src/admin/utils/slack-adapter.ts` keeps its own copy of the list. Change both together.

A message for a coverage that has ended or is in the trash isn't saved (`Entry_Ingestion_Service::SKIP_ARCHIVED_COVERAGE` and `SKIP_TRASHED_COVERAGE`), and the Monitor tab logs which.

Tests: `tests/test-slack-webhook.php` and `tests/test-entry-ingestion-service.php`.

## Slack publish modes

Each linked channel has a publish mode, set from the **Publish Mode** dropdown in the Slack connection drawer and the Channels table, and stored as `publish_mode` in the channel's entry in the channel map (`Slack_Config::OPTION_CHANNEL_MAP`):

| Publish Mode | `publish_mode` | A message posted in the channel |
| --- | --- | --- |
| Auto-publish | `publish` | Is published right away. |
| Draft | `draft` | Is saved as a draft. Channels connected with `/rolling-coverage-connect` start here. |
| Emoji trigger | `reaction` | Waits for a reaction: the publish emoji publishes it, the draft emoji saves it as a draft. |

Channels linked before publish modes stored only an `autopublish` flag. `Slack_Config::resolve_publish_mode()` reads it as Auto-publish or Draft, so nothing is migrated. Saving a mode writes the flag in step (`Slack_Config::publish_mode_fields()`), so a rollback to a release that reads only the flag doesn't publish every message in a Draft or Emoji trigger channel.

### Emoji trigger

- The two emoji are site-wide: **Publish emoji** and **Draft emoji** on the Settings page's Slack tab, `mega` and `memo` by default. They are stored lowercase without colons and must differ. A skin-tone variant of either counts.
- Slack sends every reaction in the bot's channels to the events route as `reaction_added`. `Slack_Webhook_Controller::handle_reaction()` drops the bot's own reactions, channels in other modes and other emoji before calling Slack. It then reads the message with `conversations.replies` (`Slack_API_Client::get_message_or_reply()`), since a reaction doesn't say which thread its message is in and `conversations.history` lists top-level messages only.
- The entry is the message as it reads when the reaction arrives. The ignore prefix doesn't apply, since the reaction is the opt-in. A message event in an Emoji trigger channel returns before any Slack call.
- When the message already has an entry, the publish emoji publishes it only if it is a draft that never went out. A draft an editor took down (`Post_Type::META_UNPUBLISHED_GMT`), an archived one or one in a coverage that has ended (`Archive_Mode::is_entry_locked()`), one in a coverage that is in the trash, and one dated a minute or more ahead stay as they are.
- Publishing uses `wp_publish_post()`, which doesn't save the content again: a `wp_update_post()` save would run it through kses, as the webhook has no user. Because `wp_publish_post()` doesn't name the post, the draft gets the slug core gives a post saved as published (its ID, for an untitled entry) first, so its share and notification links work. The entry keeps the date the draft was created, as when it is published from the editor. When the entry is opted in to notify followers, the send goes out on the next cron run (`Push_Notifications::settle_rest_publish()`), not a minute later.
- A trashed entry counts as the message's entry, so a later reaction, such as a colleague adding the same emoji, doesn't bring it back. A message that carries the bot's own reaction but still has no entry in this coverage when looked up again had one before, deleted for good or made for a coverage the channel was linked to earlier, so it isn't added again; when the draft emoji's entry turns up in that second lookup, the publish emoji publishes it. Any other reaction on a message with an entry changes nothing, and removing a reaction does nothing (the app doesn't subscribe to `reaction_removed`).
- The publish emoji can arrive while the draft emoji's entry is still being saved. The handler then answers 503, so Slack sends the reaction again and it publishes the draft once it exists; when the draft was saved after its lookup, it publishes it straight away.

### The bot's reaction

When the bot creates an entry, in any mode, it reacts to the message with `large_green_circle` (published) or `large_yellow_circle` (draft). Publishing a draft with the publish emoji adds the green one and removes the bot's yellow one. The reaction is set at that moment only: changes made later in WordPress don't update it. A reaction Slack refuses is logged in the Monitor tab and doesn't stop the entry.

### Permissions

Reactions need the `reactions:read` and `reactions:write` scopes and the `reaction_added` event, all in the manifest that Copy Manifest produces. `GET slack/settings` reports `can_use_reactions: false` when Slack's `x-oauth-scopes` header lacks either scope, and the Slack page then shows a warning asking for the manifest to be updated and the app reinstalled. Until then, choosing Emoji trigger is refused with that instruction (`reactions_not_granted`), so a channel isn't set to Emoji trigger while Slack reports the scopes missing; Auto-publish and Draft channels keep working without the bot's reaction. When Slack can't report the scopes, nothing is refused, and the `reaction_added` subscription itself isn't checked.

Tests: `tests/test-slack-webhook.php`, `tests/test-slack-config.php`.

## Slack message titles and headings

Reporters can mark a title and headings in a Slack message the way Markdown does, with `#`, and `Slack_Content_Processor` turns them into an entry title and heading blocks. It does so once a site picks a level in **Highest heading** on the Settings page's Slack tab, stored as `top_heading_level` in `Slack_Config::OPTION_SETTINGS`. The default, **Off** (`Slack_Config::HEADINGS_OFF`), leaves `#` lines as typed, so reporters who already write "# of precincts" don't see live entries change until a site opts in. Heading 1 isn't offered, since it would compete with the page title.

- A first line that starts with `#`, `##` or `###` and a space becomes the entry's title when no other heading in the message is at its level or higher, and is removed from the content, so the feed layout shows it as the entry's title. With a competing heading it stays a heading, since the message has sections rather than one headline. That depends on headings further down, so `place_headings()` decides it once the whole message is rendered. Ingestion marks it with `Post_Type::META_TITLE_FROM_SOURCE`, so Stream and Minute, which show no titles, show it above the content, and Flash shows it when the entry has no words of its own (see "Excerpts, untitled and media-only entries" in `src/blocks/rolling-coverage/DEVELOPMENT.md`). The processor returns it from `get_title()`, and ingestion stores it from `Source_Event_Payload::$title`. A message that is only that line becomes a titled entry with no content. The title is plain text with `<`, `>` and `&` encoded, so the title filter WordPress runs on the webhook's save keeps text that looks like a tag, such as "Results <live>", instead of dropping it. Square brackets are encoded too, as in the content, so a shortcode typed in the title shows as text. A title-only message keeps the rich-text title rather than Slack's mrkdwn copy, which spells emoji as names.
- Any other line that starts with `#`, `##` or `###` and a space becomes a heading block. The message's shallowest heading, the one with the fewest `#`, gets the chosen level, and the others follow it, one level lower per extra `#`, down to Heading 6. So no level is skipped whichever marker its headings start with, or after a title: a paragraph, then `## Results` and `### Ward 1`, gives the chosen level and the next, and so does `# Title`, then `## Ward 1` and `### Precinct A`. A heading's level depends on the headings after it, so `place_headings()` sets the levels once the whole message is rendered. Most feed layouts show entry titles as Heading 4, and Bulletin and Lite Site as Heading 3, so a level below that keeps a message's headings under its title.
- The setting applies when a message becomes an entry, like the rest of its formatting. Changing it leaves existing entries as they are.
- Only top-level text gets a title or headings. In rich text, a marked line stays as text in a quote, a list item or a code block. It also stays as text when the marker is in inline code, has no space after it (as in a channel mention such as `#newsroom`), or has no visible text after it.
- Bold, italic or strikethrough covering the whole line carries over to a heading; the title is plain text. A style that covers only the marker leaves the line as text.
- Slack's composer can turn a `#`, `##` or `###` line into a `header` block of its own, with a `level` of 1 to 3, instead of sending the marker as text. Header blocks follow the same rules, and compete with marked lines as with each other: an opening header with no competing heading is the title, and the others are headings. With headings Off, a header's text becomes a paragraph, so the line isn't lost.
- The mrkdwn fallback, used when a message's rich text renders nothing, makes titles and headings the same way. It has no code blocks, so a `#` line between ``` fences becomes a heading there.

Tests: `tests/test-slack-content-processor.php`, `tests/test-entry-ingestion-service.php`, `tests/test-slack-config.php`, `tests/test-slack-webhook.php`.

## Slack slash commands

The manifest that Copy Manifest produces gives the app three commands, all sent to `/slack/commands` (`Slack_Webhook_Controller::handle_command()`): `/rolling-coverage-connect` opens a picker of the site's coverages and links the channel in Draft mode, `/rolling-coverage-status` says which coverage the channel is linked to and what happens to its messages, and `/rolling-coverage-unlink` removes the link.

Each site sets up its own app, and Slack doesn't keep command names apart by app: when apps in one workspace share a command, Slack sends it to the one installed most recently. So:

- A command is recognized by the end of its name, `-connect`, `-unlink` or `-status`, so a site can rename its commands in its Slack app and keep them working. Any other name gets "Unknown command."
- Every reply, and every message the bot posts in a channel, has a line under it naming the site it came from, such as "From Example News (yourgroovydomain.com)" (`Slack_Webhook_Controller::site_blocks()`). The connect picker's label names the site too. The address tells apart two sites with the same name.

Ingesting the channel's messages and reactions isn't affected, since Slack sends events to every app in the channel.

Tests: `tests/test-slack-webhook.php`.

## Slack webhooks on a password-protected site

Slack sends events, slash commands and interactions to three REST routes, `rolling-coverage/v1/slack/events`, `/slack/commands` and `/slack/interactions` (`Slack_Webhook_Controller::WEBHOOK_ROUTES`), registered once Slack is configured. Each checks Slack's signature in its permission callback and answers an unsigned request with a 401.

The [Password Protected](https://wordpress.org/plugins/password-protected/) plugin refuses REST requests from visitors who haven't entered the site password, unless its "Allow REST API" setting is on. Slack can't enter the password, so `Slack_Webhook_Controller::filter_password_protected_is_active()` turns that protection off for the webhook routes alone, on the plugin's `password_protected_is_active` filter at priority 100. Everything else stays protected, the Slack admin routes included. The route is the one WordPress parsed from the request URL (the `rest_route` query var, whether the URL uses `/wp-json/` or `?rest_route=`), compared without regard to case or a trailing slash, as the REST API matches routes.

Tests: `tests/test-slack-webhook.php`, against a stand-in for the plugin's REST gate in `tests/mocks/class-password-protected.php`.

## Placements

A coverage's placements are every published place where the plugin's blocks show it. The coverage header and the All Liveblogs row actions use them to send editors to those places.

### What counts

`Placements` (`includes/class-placements.php`) looks for three blocks:

- **Rolling Coverage**, by its `coverageId`. It is listed with its layout in brackets: the shared layout's title when `layoutId` points at a published pattern (Ticker, Flash, or a custom layout's title), or "Detached" when the block has inner blocks of its own. A capped feed (`latestOnly`) adds how many entries it shows, as in "Rolling Coverage (Ticker, latest 5)". A block with no layout of either kind, or whose layout has nothing the site can render (unpublished, gone, or without a Rolling Coverage block holding inner blocks), renders the built-in Bulletin template, so it reads "Rolling Coverage (Bulletin)", whatever the Bulletin pattern is now called. A layout without a title reads "Untitled layout". Layout titles are looked up once per layout and request. Blocks that read the same on one place, such as two Ticker feeds, are listed once.
- **Coverage Status** and **Follow Coverage**, listed by their block names. Custom (`coverageId > 0`) counts for the chosen coverage while it exists and isn't trashed; otherwise the block is Automatic, as it is on the site.

Blocks inside a Rolling Coverage block are part of its layout and show its coverage, so they are not listed on their own. The Check for Updates and Load More blocks only live there.

The map stores each block as a tag (`feed:<layout>:<count>`, `status` or `follow`), in the order rows list them: feeds that show every entry first, then capped feeds, Coverage Status and Follow Coverage. The REST field turns the tags into the labels above.

The places it looks in, all published and for the active theme:

| Place | Row | View | Edit |
| --- | --- | --- | --- |
| Posts and pages of any viewable post type, except entries and attachments. Password-protected ones are skipped. | The post's title | Its permalink | The block editor |
| Templates (`wp_template`), customized or from the theme's files, through `get_block_templates()`. Only when the theme uses block templates. | The template's title | Front Page: the home page. Blog Home: the posts page. Others: none. | The Site Editor |
| Template parts (`wp_template_part`), when the theme uses them | The part's title | None | The Site Editor |
| Synced patterns (`wp_block`) that published content uses, directly or through other patterns | The pattern's title | None | On block themes, the Site Editor for users who can edit the theme; otherwise the block editor |
| Widget areas with block widgets, for registered areas only | The area's name | None | The Widgets screen |

The title links to the Edit destination only for users who can edit that place; otherwise it is plain text.

### Automatic Status and Follow Coverage blocks

An Automatic block shows the coverage of the page being viewed (see `src/blocks/coverage-status/DEVELOPMENT.md`), so where it counts depends on where it sits:

- **In a post's own content**, or in a synced pattern the post uses, it shows the post's first uncapped feed, else a breakout post's coverage, else its first capped feed. It joins that post's row, so a page with a feed and an Automatic Status block is one row listing "Rolling Coverage (Stream)" and "Coverage Status".
- **In a template, template part or widget area**, it shows the coverage on single posts. The rows only cover breakout posts: the single post template (the first of `single-post`, `single`, `singular` and `index` the theme has), the template parts it holds, and every widget area with an Automatic block are each listed once, with their type reading "Template · Breakout posts" (screen readers hear "Template, on this liveblog’s breakout posts"), for coverages with at least one published breakout post. View opens the newest one. Each breakout post isn't listed on its own. The check looks at the `MAX_BREAKOUT_POSTS` (500) newest entries that have a published breakout post, so a coverage whose only breakout posts are older than that gets no breakout rows.
- **In a synced pattern's row**, it doesn't count, since it shows whichever page uses the pattern.

An Automatic block in other templates, such as the page template, isn't listed.

### Order and the main page

Posts come first, newest first, then templates, template parts, widget areas and synced patterns, then the breakout rows. The row whose View link has the same path (compared decoded and in lowercase) and query as the coverage's page (`Taxonomy::get_coverage_page_url()`) is marked as the main page and moves to the top. A main page that matches no place gets a row of its own at the top, with only a View link.

### The main page

A coverage's main page is its `rolling_coverage_canonical_url` meta, labeled "Main page" in the coverage drawer, the only place an editor changes it. Notifications, entry permalinks, share links from capped feeds, and "All updates" links all read it through `Taxonomy::get_coverage_page_url()`. Once saved, nothing replaces it automatically, so it only moves when an editor changes it or when the post it points to gets a new address. An editor who clears it gets it filled in again by the next save of a published post with an uncapped feed.

`Main_Page` (`includes/class-main-page.php`) fills it in:

- **On publish.** `claim_on_publish()` runs on `wp_after_insert_post`, which also fires when a scheduled post goes live. For each coverage the post shows every entry of (`Placements::full_feed_coverages()`, the same rule the map uses for `page_id()`; it parses only content that holds the block or a theme pattern), `claim()` saves the post's permalink, unless the coverage already has a main page or is trashed. It reads the meta past the object cache first, so it doesn't replace one just saved in another request. It runs inside the block editor's save request, so the block can tell the editor afterwards (see "Main page" in `src/blocks/rolling-coverage/DEVELOPMENT.md`).
- **Once, for coverages that predate saved main pages.** `maybe_schedule_fill()` schedules `newspack_rolling_coverage_fill_main_pages` on `init` until the `rolling_coverage_main_pages_filled` option is set. `fill()` gives each coverage without a main page the newest post with an uncapped feed (`Placements::fresh_pages()`), and sets the option. Until the fill has run, `get_coverage_page_url()` returns that same post (`Placements::page_id()`) while it's published with no password, so share links and "All updates" links, which already led there, keep working until the fill. Entry permalinks redirect to whatever `get_coverage_page_url()` returns, and notifications send when it returns a page, so this applies to them too. While the map is missing or another rebuild holds its lock, `fresh_pages()` returns null and the event tries again after `Placements::LOCK_TTL`. Each run counts in the `rolling_coverage_main_pages_fill_attempts` option before it reads the map, so a run that dies building the map counts too. After `MAX_FILL_ATTEMPTS` (5) the fill stops without setting the filled option, which leaves those coverages on the `Placements::page_id()` fallback instead of scanning again on every cron run. Deactivating the plugin clears both options, so the fill runs again on reactivation.
- **When a main page's post gets a new address.** `follow_permalink()` runs on `post_updated`. When a published post's permalink changes, such as a new slug or parent, every coverage whose saved main page equals the old permalink is given the new one. A main page typed for another address is left alone. A page whose address changes only because an ancestor was renamed isn't followed, since `post_updated` fires for the ancestor alone.

A main page that is later trashed, unpublished or deleted stays saved, and the editor warnings don't show for it.

### The stored map

Scanning every post on each request would be too slow, so the map is built once and kept in the `rolling_coverage_placements` option: the places of each coverage, the template and widget rows for breakout posts, every synced pattern that leads to one of the blocks (directly or by wrapping another pattern), the theme it was built for, and the newest post with an uncapped feed for each coverage (`page_id()`, which `get_coverage_page_url()` falls back to until the one-time main page fill has run, and which the fill reads through `fresh_pages()`). Titles, links and labels are filled in when the REST field is read, so renaming a post or layout, or a permalink changing, needs no rebuild. Whether a coverage has a published breakout post is checked then too, with one query for all coverages.

A build lists the IDs of every matching published post, newest first, and reads their content `SCAN_BATCH` (100) at a time straight from the database, so memory stays bounded and the object cache isn't filled.

#### When it is rebuilt

A change never rebuilds the map in the request that made it. `Placements::flush()` writes a new token to the `rolling_coverage_placements_stale` option, straight to the database with an upsert so a long request whose cached copy is out of date still marks it. As the request ends, `schedule_rebuild()` reloads the scheduled events (dropping the request's cached copy, which a long request may hold after the event already ran) and, unless a `newspack_rolling_coverage_rebuild_placements` event is already due, schedules one through core's cron functions, so cron replacements such as Cron Control keep working. A change made from a `shutdown` callback, or while switched to another site, schedules at once. WP-Cron runs the event on a following request.

Until it runs:

- **The front end** (`page_id()`, and so `get_coverage_page_url()` before the one-time main page fill) keeps reading the stored map. It never builds one: when there is none, it has the request schedule a build (once per request, whatever the out-of-date mark says, in case an earlier build died before storing a map) and returns no page until the event runs.
- **Admin reads** of the `placements` field call `ensure_fresh()`, which rebuilds at once when the map is marked out of date, missing, or was built for another theme or theme version, so an editor who has just saved a page sees it in the list. It checks once per request until the next change. The `pageUrl` field doesn't, so the block editor never waits on a rebuild.

A rebuild holds a lock: the `rolling_coverage_placements_lock` row, inserted only if absent and holding when it expires (`LOCK_TTL`, five minutes), after which another rebuild takes it over. A build that outlives its lock checks it still holds it before storing anything, and releases only its own lock. While it is held, an admin read uses the stored map and the event tries again after `LOCK_TTL`. Inside the lock, the rebuild reads the token, builds, stores the map, and deletes the token only if it is still the one it read, so a change saved while it ran keeps the map marked for the next read or event.

#### What marks it out of date

- **Posts and patterns:** a save that changes what a published post or synced pattern contributes: the coverages its blocks show, and each block's layout and cap, its Automatic blocks, its uncapped feeds, the patterns and template parts it uses, its post type, password or date (which orders the rows and picks `page_id()`). A new title, or an edit to the text around a capped feed, keeps the map. Publishing, unpublishing or permanently deleting a post that holds one of the blocks, or uses a pattern in the stored set, marks it too.
- **Templates and template parts:** any save, status change or deletion, whatever they hold. They are saved rarely, and which of them a breakout post renders with depends on their slugs and the parts they hold; deleting a customization hands the slug back to the theme's file.
- **Widgets:** any change to `widget_block` or `sidebars_widgets`.
- **Themes and plugins:** `after_switch_theme`, and `upgrader_process_complete` for theme and plugin updates (not translations).
- **Coverages:** a coverage moving into or out of the trash, or being deleted, since a Custom block whose coverage is trashed falls back to Automatic. Pausing, ending or resuming one doesn't.
- **Breakout entries:** an entry with a breakout post moving to another coverage, since an Automatic block in the breakout post's own content follows it.

On multisite, a change made while switched to another site marks that site's map and schedules its rebuild at once, in that site's own cron, so the scan runs on that site with its own post types, widget areas and patterns.

Activating the plugin schedules the first build; deactivating it deletes the map, the token, the lock and any pending event.

Not tracked: theme files edited without an update, and a breakout post's entry being unpublished. Both are picked up by the next rebuild.

### REST field

`placements` on the coverage term, for users who can `edit_posts` (others get an empty list), in both the `view` and `edit` contexts. It is only worked out when the request names it in `_fields`; otherwise it is an empty list, so the block editor's coverage lookups stay cheap. The coverages list (`useCoverages.ts`) and the single coverage fetch (`getCoverage()` in `src/admin/utils/coverage-api.ts`) both name it. Each row has `id`, `title`, `type` (what the place is, such as "Page" or "Template part"), `blocks` (the labels above), `viewUrl`, `editUrl`, `isMain` and `breakout`.

The older `pageUrl` field stays, holding the coverage's main page (`Taxonomy::get_coverage_page_url()`).

### The button

Every coverage gets a "Placements" button in its header and a "Placements" row action, however many places there are, and the drawer says so when there are none. Both open `PlacementsDrawer` (`src/admin/components/placements-drawer.tsx`), a Newspack `Drawer` listing every row as a description list. The list's "Main page" column links straight to the main page, or says "No page yet". Each entry is a WP UI `Field.VisualLabel` over its value in a `Stack` with an 8px gap, as form fields lay out: the place's type over its title, with View beside the title, then "Blocks" over one block per line. The title links to the place's editor when the user can edit it, with an "Open in the editor" tooltip, and screen readers hear the title followed by "(opens in the editor)"; otherwise it is plain text. Labels show in capitals. The main page's type reads "Page · Main" (screen readers hear "Page, Main page"), or "Main page" on the row a main page that matches no place gets. A post whose post type is no longer registered shows the post type's name as stored. Rows are a WP UI `Stack` with a 16px gap, separated by a Newspack `Divider`.

The header button lives in `entry-view.tsx`; the row action (`placements`) in `src/admin/actions/coverage-actions.ts`.

Tests: `tests/test-placements.php`, plus the page lookup and its rebuild in `tests/test-taxonomy.php`.

## Leaving the entry editor

Entries are managed in the coverages screen, not in core's entries list, which stays registered but hidden (`show_in_menu` is false). Two exits from the editor point at that list, so both are redirected:

- The back button. Core hardcodes its link to `edit.php?post_type=rolling_cov_entry` and shows it only when nothing else fills the slot. `src/entry-editor/back-to-coverage.tsx` fills it with `__experimentalMainDashboardButton` from `@wordpress/edit-post`, the one API for replacing it. It links to `#/coverages/<id>` for the entry's first coverage as currently edited (the first ID in the taxonomy's REST attribute), or `#/coverages` when it has none. Its label, read by screen readers and shown as a tooltip, is "Back to Liveblog", or "Back to All Liveblogs" when the entry has no coverage. It renders only where core's own button does: fullscreen mode at a medium viewport or wider. `coveragesUrl` already ends in `#/coverages`, so the entry's route is that URL plus `/<id>`; `Admin::get_coverages_url()` builds the same URLs server side, so change both together. The two editor registrations (back button, Push Notifications panel) are separate plugins so one failing can't unmount the other.
- The redirect after trashing. Core sends the editor to `edit.php?trashed=1&post_type=…&ids=<id>`. `Admin::redirect_entry_list()` (on `load-edit.php`) sends any plain GET for the entries list to the screen above, using `ids` to find the trashed entry's coverage. Requests carrying an `action` are left alone. After a trash it adds `rolling_coverage_trashed=1` to the page URL (not `trashed`, which core strips from admin URLs before the script runs); the admin app (`announceTrashedEntry()`) shows the "Entry trashed." snackbar for it and removes the arg with `history.replaceState`. There is no Undo: restoring would need the already-loaded list to refresh.

Tests: `tests/test-entry-editor-navigation.php`.

`Admin::enqueue_entry_editor()` loads the `entry-editor` bundle on the entry editor and passes it `window.newspackRollingCoverageEntryEditor` (the coverages URL, the taxonomy's REST base, and whether the Push Notifications panel applies).

The bundle's other registration, the Push Notifications panel, is described in `src/blocks/coverage-follow/DEVELOPMENT.md`.

The entry post type registers core's `item_*` labels (`Post_Type::register()`), so the editor's notices name an entry, as in "Entry published." and "Entry updated.", rather than a post.

## The breakout post editor

`Admin::enqueue_breakout_editor()`, on `enqueue_block_editor_assets`, loads the `breakout-editor` bundle (`src/breakout-editor/index.tsx`) when the screen and the post being edited are a `post` that links back to the entry it was broken out from (`Breakout::BREAKOUT_SOURCE_ENTRY_META`), and only once the bundle is built. It passes `window.newspackRollingCoverageBreakoutEditor`: the post meta key (`Breakout_Label::POST_META_KEY`), the label every other card shows (`Breakout_Label::get()`) and the length cap (`Breakout_Label::MAX_LENGTH`), and sets the script's translations.

The bundle registers a "Rolling Coverage" panel in the post's settings sidebar holding a "Full story label" field, the post's own label for its card. The field's placeholder is the site's label, and its help text says "Shown above this story in the liveblog feed. Leave empty to use “%s”." with that label. The meta, its precedence over the site's label and how a change reaches open pages are documented under "Full story label" in `src/blocks/rolling-coverage/DEVELOPMENT.md`.
