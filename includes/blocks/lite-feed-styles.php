<?php
/**
 * The Rolling Coverage feed's one style on a Lite Site page, printed by
 * Lite_Feed::print_styles(). A lite page prints no block styles, so this
 * applies whatever the block's layout, after Stream.
 *
 * Each entry opens with a small row holding its time, and a Full story
 * entry's label at the far end. Pinned and Full story entries are cards,
 * and a rule separates two other entries. A Full story card links to the
 * post as a whole, as Stream's does. Pinned is for screen readers only, as
 * the card sets a pinned entry apart. The selectors stay flat, without
 * :is() or :not(), so older browsers, common among lite readers, keep the
 * cards. The status region is for screen readers only, the new-posts
 * control floats at the top of the screen, the buttons match Lite Site's
 * own, and the Coverage Status badge matches its liveblog badge. The
 * accent is Lite Site's primary color. The title rules match the heading
 * an entry opens with: its title or, without one, its body's first heading.
 *
 * The CSS is written out in this file rather than echoed, since escaping
 * would break it: inside a style element, `&gt;` is not read as `>`.
 *
 * @package Newspack_Rolling_Coverage
 */

defined( 'ABSPATH' ) || exit;
?>
.newspack-rolling-coverage-status,
.newspack-rolling-coverage-entry-pinned {
	position: absolute;
	width: 1px;
	height: 1px;
	margin: -1px;
	padding: 0;
	overflow: hidden;
	border: 0;
	clip: rect(0 0 0 0);
	clip-path: inset(50%);
	white-space: nowrap;
}
.newspack-rolling-coverage-new-entries {
	position: fixed;
	z-index: 1;
	top: var(--newspack-rolling-coverage-control-top, 1rem);
	left: 50%;
	margin: 0;
	transform: translateX(-50%);
}
.newspack-rolling-coverage-new-entries[hidden] {
	display: none;
}
.newspack-rolling-coverage-new-entries a {
	display: block;
	padding: 0.5em 1em;
	border-radius: 2em;
	background: #000;
	color: #fff;
	text-decoration: none;
	white-space: nowrap;
}
.newspack-rolling-coverage-entry {
	padding: 1rem 0;
}
.newspack-rolling-coverage-entry:first-child {
	padding-top: 0;
}
.newspack-rolling-coverage-entry:last-child {
	padding-bottom: 0;
}
.newspack-rolling-coverage-entry + .newspack-rolling-coverage-entry {
	border-top: 1px solid #ddd;
}
.newspack-rolling-coverage-entry[data-pinned],
.newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story {
	padding: 1rem;
	border: 1px solid;
	border-radius: 0.375rem;
}
.newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story {
	position: relative;
	border-color: var(--newspack-rolling-coverage-lite-accent, currentcolor);
	background: var(--newspack-rolling-coverage-lite-tint, #f0f0f0);
}
.newspack-rolling-coverage-entry[data-pinned] + .newspack-rolling-coverage-entry,
.newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story + .newspack-rolling-coverage-entry {
	border-top-width: 0;
}
.newspack-rolling-coverage-entry[data-pinned] + .newspack-rolling-coverage-entry[data-pinned],
.newspack-rolling-coverage-entry[data-pinned] + .newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story,
.newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story + .newspack-rolling-coverage-entry[data-pinned],
.newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story + .newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story {
	margin-top: 1rem;
	border-top-width: 1px;
}
.newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story .newspack-rolling-coverage-entry-content > h3:first-child a::after {
	content: "";
	position: absolute;
	top: 0;
	right: 0;
	bottom: 0;
	left: 0;
}
.newspack-rolling-coverage-entry-meta {
	display: flex;
	flex-wrap: wrap;
	align-items: baseline;
	gap: 0 0.5rem;
	margin: 0 0 0.25rem;
	font-size: 0.875em;
	overflow-wrap: anywhere;
}
.newspack-rolling-coverage-entry-meta p {
	margin: 0;
}
.newspack-rolling-coverage-entry-meta time {
	opacity: 0.7;
}
.newspack-rolling-coverage-entry-meta .newspack-rolling-coverage-breakout-label {
	margin-left: auto;
	margin-inline-start: auto;
	color: var(--newspack-rolling-coverage-lite-accent, inherit);
	font-weight: 700;
}
.newspack-rolling-coverage-breakout-label::after {
	content: " \2192";
	content: " \2192" / "";
}
.newspack-rolling-coverage-entry-content > :first-child {
	margin-top: 0;
}
.newspack-rolling-coverage-entry-content > :last-child {
	margin-bottom: 0;
}
.newspack-rolling-coverage-entry-content > h3:first-child {
	margin: 0 0 0.5rem;
	font-size: 1.125em;
	line-height: 1.3;
}
.newspack-rolling-coverage-entry.newspack-rolling-coverage-entry--full-story .newspack-rolling-coverage-entry-content > h3:first-child {
	font-size: 1.25em;
}
.newspack-rolling-coverage-entry-content > h3:first-child + * {
	margin-top: 0;
}
.newspack-rolling-coverage-entry-content > h3:first-child a {
	color: inherit;
}
.newspack-rolling-coverage-load-more,
.newspack-rolling-coverage-check-updates {
	margin: 1rem 0;
}
.newspack-rolling-coverage-load-more button,
.newspack-rolling-coverage-check-updates button {
	padding: 0.375rem 0.75rem;
	border: 1px solid currentcolor;
	background: transparent;
	color: inherit;
	font-family: inherit;
	cursor: pointer;
}
.wp-block-newspack-rolling-coverage-coverage-status {
	display: inline-block;
	padding: 0.25rem 0.5rem;
	background: #767676;
	color: #fff;
	font-size: 0.75rem;
	font-weight: 700;
	text-transform: uppercase;
}
.wp-block-newspack-rolling-coverage-coverage-status[data-status="active"] {
	background: var(--newspack-rolling-coverage-lite-badge, #000);
	color: var(--newspack-rolling-coverage-lite-badge-text, #fff);
}
