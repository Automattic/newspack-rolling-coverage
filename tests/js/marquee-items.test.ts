/**
 * The entries the Coverage Marquee block previews in the editor, and what it
 * does while the site can't answer.
 */
import apiFetch from '@wordpress/api-fetch';
import { createElement, createRoot } from '@wordpress/element';
import { act } from 'react';

import { useItems } from '../../src/blocks/coverage-marquee/use-items';

jest.mock( '@wordpress/api-fetch' );

const request = apiFetch as unknown as jest.Mock;
const reply = ( html: string ) => ( {
	html,
	version: 'a',
	rendered: 1,
	marker: '',
	status: 'active',
} );

it( 'keeps the last entries while requests fail, then recovers', async () => {
	( globalThis as Record< string, unknown > ).IS_REACT_ACT_ENVIRONMENT = true;
	jest.useFakeTimers();

	let shown: ReturnType< typeof useItems > | undefined;
	const Preview = ( { latestCount }: { latestCount: number } ) => {
		shown = useItems( 'https://example.com/coverages/', 7, {
			latestCount,
			entryText: 'title',
			excerptLength: 15,
			showTime: false,
		} );
		return null;
	};
	const root = createRoot( document.createElement( 'div' ) );
	const show = ( latestCount: number ) =>
		act( async () => {
			root.render( createElement( Preview, { latestCount } ) );
		} );
	const wait = ( ms: number ) =>
		act( async () => {
			await jest.advanceTimersByTimeAsync( ms );
		} );

	request.mockRejectedValue( new Error( 'offline' ) );
	await show( 5 );
	await wait( 300 );
	expect( shown ).toEqual( { items: null, hasFailed: true } );

	request.mockResolvedValue( reply( '<li>First</li>' ) );
	await wait( 5000 );
	expect( shown ).toEqual( { items: '<li>First</li>', hasFailed: false } );

	request.mockRejectedValue( new Error( 'offline' ) );
	await show( 6 );
	await wait( 300 );
	expect( shown ).toEqual( { items: '<li>First</li>', hasFailed: true } );

	request.mockResolvedValue( reply( '' ) );
	await wait( 5000 );
	expect( shown ).toEqual( { items: '', hasFailed: false } );

	jest.useRealTimers();
} );
