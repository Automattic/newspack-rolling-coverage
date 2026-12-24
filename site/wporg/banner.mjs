import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

export const DEFAULT_FONT_PATH = fileURLToPath(
	new URL(
		'../node_modules/@fontsource-variable/inter/files/inter-latin-opsz-normal.woff2',
		import.meta.url
	)
);

const escapeHtml = ( text ) =>
	text.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );

/**
 * The 772x250 banner page (Inter with the optical-size axis, matching the approved design) for a plugin config.
 *
 * Config: name, markPath, headline { before, accent, after }, headlineSize,
 * description, leftWidth, colors { ground, ink, muted, accent, mark }, frame { x, y }
 * (the top left corner of the card holding the screenshot, which runs off the bottom).
 * `cropDataUri` is the cropped capture; `cropDrawHeight` its drawn height.
 */
export function bannerHtml( config, { cropDataUri, cropDrawHeight } ) {
	const font = readFileSync( config.fontPath ?? DEFAULT_FONT_PATH ).toString( 'base64' );
	const { before, accent, after } = config.headline;
	const { colors, frame } = config;
	return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
@font-face { font-family: "Inter"; font-weight: 100 900; font-style: normal; src: url(data:font/woff2;base64,${ font }) format("woff2"); }
* { box-sizing: border-box; }
html, body { margin: 0; background: ${ colors.ground }; }
.banner { width: 772px; height: 250px; position: relative; overflow: hidden; background: ${ colors.ground }; font-family: "Inter", sans-serif; color: ${ colors.ink }; -webkit-font-smoothing: antialiased; }
.left { position: absolute; left: 32px; top: 0; bottom: 0; width: ${ config.leftWidth }px; display: flex; flex-direction: column; justify-content: center; z-index: 2; }
.wordmark { display: flex; align-items: center; gap: 4px; font-weight: 650; font-size: 20px; letter-spacing: -0.015em; margin-bottom: 8px; }
.mark { width: 48px; height: 48px; margin-left: -6px; fill: ${ colors.mark }; flex: none; }
.headline { font-size: ${ config.headlineSize }px; line-height: 1.08; font-weight: 750; letter-spacing: -0.035em; margin: 0 0 12px; text-wrap: balance; }
.headline em { font-style: normal; color: ${ colors.accent }; }
.line { margin: 0; font-size: 14px; line-height: 1.45; font-weight: 400; color: ${ colors.muted }; max-width: 32ch; }
.shot { position: absolute; left: ${ frame.x }px; top: ${ frame.y }px; width: ${ config.crop.drawWidth }px; height: ${ cropDrawHeight }px; display: block; border-radius: 8px 8px 0 0; box-shadow: 0 8px 32px rgba(0, 10, 28, 0.4); }
</style>
</head>
<body>
<div class="banner">
	<div class="left">
		<div class="wordmark"><svg class="mark" viewBox="0 0 24 24" aria-hidden="true"><path d="${ config.markPath }"/></svg>${ escapeHtml( config.name ) }</div>
		<p class="headline">${ escapeHtml( before ) }<em>${ escapeHtml( accent ) }</em>${ escapeHtml( after ) }</p>
		<p class="line">${ escapeHtml( config.description ) }</p>
	</div>
	<img class="shot" alt="" src="${ cropDataUri }">
</div>
</body>
</html>
`;
}
