import { useEffect, useRef, useState, type ComponentProps } from 'react';

const DOT = 'M12 10.5A1.5 1.5 0 1 1 12 13.5A1.5 1.5 0 1 1 12 10.5Z';
const INNER_ARCS =
	'M15.7123 8.2877A5.25 5.25 0 0 1 15.7123 15.7123L14.6517 14.6517A3.75 3.75 0 0 0 14.6517 9.3483ZM8.2877 15.7123A5.25 5.25 0 0 1 8.2877 8.2877L9.3483 9.3483A3.75 3.75 0 0 0 9.3483 14.6517Z';
const OUTER_ARCS =
	'M18.364 5.636A9 9 0 0 1 18.364 18.364L17.3033 17.3033A7.5 7.5 0 0 0 17.3033 6.6967ZM5.636 18.364A9 9 0 0 1 5.636 5.636L6.6967 6.6967A7.5 7.5 0 0 0 6.6967 17.3033Z';

/**
 * The live-streaming icon from newspack-icons, used as the Rolling Coverage mark.
 *
 * With `onAir`, the icon lights from the center out: once on the first page of a visit
 * (the `rc-intro` class the layout sets, removed once the intro finishes so it can't
 * outrank a hover), and again when the pointer enters the link around it. A replay
 * ignores further hovers until it has finished, so moving in and out quickly doesn't
 * restart it.
 */
export function LiveIcon( {
	onAir = false,
	className = '',
	...props
}: ComponentProps< 'svg' > & { onAir?: boolean } ) {
	const ref = useRef< SVGSVGElement >( null );
	const [ replaying, setReplaying ] = useState( false );

	useEffect( () => {
		const icon = ref.current;
		const link = icon?.closest( 'a' );
		if ( ! onAir || ! icon || ! link ) {
			return;
		}
		if ( document.documentElement.classList.contains( 'rc-intro' ) ) {
			Promise.all( icon.getAnimations( { subtree: true } ).map( ( animation ) => animation.finished ) )
				.then( () => document.documentElement.classList.remove( 'rc-intro' ) )
				.catch( () => {} );
		}
		const canHover = window.matchMedia( '(hover: hover) and (pointer: fine)' );
		const reduce = window.matchMedia( '(prefers-reduced-motion: reduce)' );
		const replay = () => {
			if ( document.documentElement.classList.contains( 'rc-intro' ) ) {
				return;
			}
			if ( canHover.matches && ! reduce.matches ) {
				setReplaying( true );
			}
		};
		link.addEventListener( 'mouseenter', replay );
		return () => link.removeEventListener( 'mouseenter', replay );
	}, [ onAir ] );

	return (
		<svg
			ref={ ref }
			aria-hidden="true"
			viewBox="0 0 24 24"
			fill="currentColor"
			className={ `${ onAir ? 'rc-live-icon--on-air' : '' } ${ replaying ? 'rc-live-icon--replay' : '' } ${ className }` }
			onAnimationEnd={ ( event ) => {
				if (
					event.animationName === 'rc-on-air-replay' &&
					( event.target as Element ).getAttribute( 'data-part' ) === 'outer'
				) {
					setReplaying( false );
				}
			} }
			{ ...props }
		>
			<path d={ DOT } />
			<path d={ INNER_ARCS } />
			<path data-part="outer" d={ OUTER_ARCS } />
		</svg>
	);
}
