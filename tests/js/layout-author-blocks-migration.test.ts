/**
 * A Rolling Coverage block's layout takes the author blocks the site renders
 * as the block is parsed, so the editor opens a story or layout pattern with
 * them already in place and nothing to mark as changed.
 */
import './editor-config';

import { registerCoreBlocks } from '@wordpress/block-library';
import { parse, registerBlockType } from '@wordpress/blocks';

import metadata from '../../src/blocks/rolling-coverage/block.json';
import deprecated from '../../src/blocks/rolling-coverage/deprecated';
import Save from '../../src/blocks/rolling-coverage/save';
import {
	registerNewspackAuthorBlocks,
	unregisterNewspackAuthorBlocks,
} from './newspack-author-block-stubs';

const LAYOUT = ( inner: string ) =>
	`<!-- wp:${ metadata.name } -->\n<!-- wp:group --><div class="wp-block-group">${ inner }</div><!-- /wp:group -->\n<!-- /wp:${ metadata.name } -->`;

function authorBlockNames( markup: string ): string[] {
	const [ layout ] = parse( markup );

	return layout.innerBlocks[ 0 ].innerBlocks.map( ( { name } ) => name );
}

beforeAll( () => {
	registerCoreBlocks();
	registerBlockType(
		{ ...metadata, category: 'text' } as Parameters<
			typeof registerBlockType
		>[ 0 ],
		{ edit: () => null, save: Save, deprecated }
	);
} );

afterEach( unregisterNewspackAuthorBlocks );

test( "a saved layout's core author blocks load as Newspack's where the site uses them", () => {
	registerNewspackAuthorBlocks();

	expect(
		authorBlockNames(
			LAYOUT(
				'<!-- wp:avatar {"size":24} /--><!-- wp:post-author-name /-->'
			)
		)
	).toEqual( [ 'newspack/avatar', 'newspack/byline' ] );
} );

test( "a saved layout's Newspack author blocks load as core's where the site can't render them", () => {
	expect(
		authorBlockNames(
			LAYOUT(
				'<!-- wp:newspack/avatar {"size":24} /--><!-- wp:newspack/byline {"prefix":""} /-->'
			)
		)
	).toEqual( [ 'core/avatar', 'core/post-author-name' ] );
} );

test( 'a saved Rolling Coverage block parses valid, with its core author blocks converted', () => {
	registerNewspackAuthorBlocks();

	const [ layout ] = parse(
		LAYOUT(
			'<!-- wp:avatar {"size":24} /--><!-- wp:post-author-name {"isLink":true} /-->'
		)
	);
	const [ avatar, byline ] = layout.innerBlocks[ 0 ].innerBlocks;

	expect( layout.name ).toBe( metadata.name );
	expect( layout.isValid ).toBe( true );
	expect( layout.validationIssues ?? [] ).toEqual( [] );
	expect( avatar.name ).toBe( 'newspack/avatar' );
	expect( avatar.attributes ).toMatchObject( {
		size: 24,
		className: 'is-style-overlapped',
	} );
	expect( byline.name ).toBe( 'newspack/byline' );
	expect( byline.attributes ).toMatchObject( {
		prefix: '',
		linkToAuthorArchive: true,
	} );
} );
