/**
 * The button blocks get the controls the site has for core's Button alone,
 * and other blocks don't.
 */
import './editor-config';

import { store as blockEditorStore } from '@wordpress/block-editor';
import { dispatch } from '@wordpress/data';
import { applyFilters } from '@wordpress/hooks';

import { addButtonSettings } from '../../src/blocks/shared/button-block-settings';

const settingsOf = ( name: string, paths: string[], value?: unknown ) =>
	paths.map( ( path ) =>
		applyFilters( 'blockEditor.useSetting.before', value, path, 'id', name )
	);

test( "a button block takes Button's own settings, unless another filter set one", () => {
	addButtonSettings( 'test/button' );
	dispatch( blockEditorStore ).updateSettings( {
		__experimentalFeatures: {
			border: { radius: false },
			spacing: { padding: true },
			blocks: {
				'core/button': {
					border: { radius: true },
					color: { palette: { theme: [ { slug: 'ours' } ] } },
				},
			},
		},
	} );

	const paths = [ 'border.radius', 'spacing.padding', 'color.palette' ];

	expect( settingsOf( 'test/button', paths ) ).toEqual( [
		true,
		undefined,
		[ { slug: 'ours' } ],
	] );
	expect( settingsOf( 'test/other', paths ) ).toEqual( [
		undefined,
		undefined,
		undefined,
	] );
	expect( settingsOf( 'test/button', [ 'border.radius' ], false ) ).toEqual( [
		false,
	] );
} );
