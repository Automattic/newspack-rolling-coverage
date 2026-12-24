=== Newspack Rolling Coverage ===
Contributors: automattic, leogermani, thomasguillot, laurelfulford, miguelpeixe, tiffehr, rtcamp
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: trunk
License: GPL-3.0
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Tags: liveblog, rolling coverage, breaking news, newspack, live updates

Liveblog and rolling coverage of ongoing news events, with real-time updates, Slack ingestion, archive mode, and AI summaries.

== Description ==

Rolling Coverage publishes a continuous feed of short, timestamped entries for each developing story. Entries are authored from a few well-known tools and delivered to readers in real time without a page reload. Rolling Coverage Blocks can be placed in multiple spots across a site — a post, a sidebar, a homepage marquee — with each placement configurable to show readers a tailored view of the same liveblog. Ending a liveblog locks its entries once an event concludes, and optional AI-generated summaries help readers stay oriented as the story grows.

For guides and screenshots, see the [Rolling Coverage documentation](https://rolling-coverage.space.fast/).

= About Newspack =

The Newspack Rolling Coverage plugin is part of Newspack, a suite of tools to help small to mid-sized news organizations publish and generate revenue with WordPress. Newspack is a collaborative project by WordPress.com and the Google News Initiative. You can learn more about Newspack by [visiting our website](https://newspack.com/).

== Installation ==

1. In WP Admin, go to Plugins > Add Plugin, search for "Newspack Rolling Coverage", install it, and activate it.
2. Visit the Rolling Coverage menu in WP Admin and create your first liveblog.
3. Add the Rolling Coverage block to a post or page and select the liveblog to display.
4. Start adding entries, and optionally connect a Slack channel under Rolling Coverage > Slack Connection.

== Frequently Asked Questions ==

= What is the difference between a liveblog and an entry? =

A liveblog represents one ongoing news event. Entries are the individual updates posted to that liveblog.

= Can I publish entries from Slack? =

Yes. Connect a Slack channel to a liveblog under Rolling Coverage > Slack Connection, or use the `/rolling-coverage-connect` slash command from Slack. Each channel's Publish Mode decides what happens to new messages: they're published right away, saved as drafts, or wait for someone to react with an emoji.

= What happens when a liveblog ends? =

Setting a liveblog's status to Ended stops the feed from checking for new entries and locks its entries: they can't be trashed, pinned, reassigned, or turned into breakout posts, and no new entries can be added. Their text can still be edited. By default, a notice tells readers the liveblog has ended, and the follow button is hidden. You can set the status back to Live at any time.

= Do readers need to reload the page to see new entries? =

No. The feed checks for new entries and adds them as they arrive. On a feed that shows all entries, readers who have scrolled down keep their place and see a button with the number of new entries instead, and a Check for Updates block in the layout makes the feed check only when a reader presses it. A paused or ended liveblog doesn't check on its own.

= Can I summarize a liveblog automatically? =

Yes, when the WordPress AI plugin and an AI provider are configured. Use the AI panel in the Rolling Coverage block to generate key takeaways, or use the AI settings screen to customize the prompt.

= Which push notification provider is supported? =

OneSignal. The feed's follow button and the per-entry notification option require the OneSignal plugin to be installed and configured.

== External services ==

Rolling Coverage works on its own. It connects to these services only when you set them up:

= Slack =

When you connect Slack under Rolling Coverage > Slack Connection, the plugin uses the [Slack Web API](https://docs.slack.dev/apis/web-api/), at slack.com, to turn messages from your linked channels into entries. It sends your Slack bot token with every request, and it requests the channels, messages, user profiles and images it needs to build each entry. It also adds and removes emoji reactions and posts short replies in the channel to confirm what it did. Slack sends the plugin new messages, reactions and slash commands as they happen, and the plugin downloads images attached to those messages into your Media Library. Nothing is sent to Slack until you connect it, and disconnecting stops all requests.

Slack's [terms of service](https://slack.com/terms-of-service) and [privacy policy](https://slack.com/trust/privacy/privacy-policy) apply.

= Google Analytics, through Site Kit =

When you turn on Rolling Coverage > Settings > General > Reader Analytics, and Site Kit by Google places a Google Analytics tag on your site, the feed reports two events to Google Analytics through that tag: which entries a reader sees (the entry and liveblog IDs) and when the feed can't check for new entries. Reader Analytics is off by default, the plugin never loads Google's script itself, and signed-in users who can write posts are never counted. The same events go to the page's `dataLayer`, which a tag manager on your site may read.

Google's [terms of service](https://marketingplatform.google.com/about/analytics/terms/us/) and [privacy policy](https://policies.google.com/privacy) apply.

= AI provider =

When the WordPress AI plugin is active with a provider you have connected and approved, and someone generates key takeaways, the plugin sends the text of the liveblog's latest entries and the prompt from Rolling Coverage > Settings > AI to that provider through WordPress's AI client. Nothing is sent until someone asks for a result. The terms and privacy policy of the provider you connect apply.

= OneSignal =

When the OneSignal plugin is installed and configured, and an entry is published with its notification option on, the plugin asks OneSignal's plugin to send a push notification with the entry's title, an excerpt and its link to the readers who follow that liveblog. OneSignal's [terms of service](https://onesignal.com/tos) and [privacy policy](https://onesignal.com/privacy_policy) apply.

== Screenshots ==

1. A liveblog on a page in the Stream layout, with a new entry at the top and a Full story card below it.
2. The "Choose a layout" window, with a preview of each layout.
3. Writing a new entry in the "Add Entry" editor.
4. The "Slack Connection" panel for a liveblog, with the Channel field and the Publish Mode setting.
5. The AI panel in the block settings, with key takeaways generated from the latest entries under "Generated Output".
6. The "Edit Liveblog" panel with Status set to "Ended".

== Credits ==

The sample entries that preview each layout in the editor use these photos, both released under [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/):

* `assets/sample-images/corner.webp`: soccer field corner, by Robert Katzki, https://stocksnap.io/photo/soccer-field-FS8QBX48GP
* `assets/sample-images/stadium.webp`: soccer stadium, by Michal Jarmoluk, https://stocksnap.io/photo/soccer-ball-FN9W4V6TK5

The sample author avatars in `assets/sample-avatars/` were made for this plugin and are licensed under GPL-3.0, like the rest of the plugin.

== Changelog ==

See the [release notes on GitHub](https://github.com/Automattic/newspack-rolling-coverage/releases).
