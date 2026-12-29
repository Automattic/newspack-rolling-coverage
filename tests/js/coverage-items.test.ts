/**
 * Which blocks in a layout belong to the liveblog rather than to each entry,
 * as Entry_Bindings::is_coverage_item() decides it on the server.
 */
import './editor-config';
import { ALL_ALLOWED_BLOCKS } from '../../src/blocks/rolling-coverage/layout';
import {
	isCoverageItem,
	layoutParts,
} from '../../src/blocks/rolling-coverage/template';

const block = (
	name: string,
	attributes = {},
	innerBlocks: unknown[] = []
) => ( { name, attributes, innerBlocks } );
const MARQUEE = 'newspack-rolling-coverage/coverage-marquee';
const STATUS = 'newspack-rolling-coverage/coverage-status';

it( 'counts the Coverage Marquee block, alone or in a group', () => {
	expect( isCoverageItem( block( MARQUEE ) ) ).toBe( true );
	expect(
		isCoverageItem( block( 'core/group', {}, [ block( MARQUEE ) ] ) )
	).toBe( true );
	expect( isCoverageItem( block( 'core/paragraph' ) ) ).toBe( false );
} );

it( 'keeps what follows the marquee above the entries', () => {
	const { header, template } = layoutParts( [
		block( MARQUEE ),
		block( STATUS ),
		block( 'core/post-title' ),
	] );

	expect( header.map( ( { name } ) => name ) ).toEqual( [ MARQUEE, STATUS ] );
	expect( template ).toHaveLength( 1 );
} );

it( 'lets the marquee into the Feed', () => {
	expect( ALL_ALLOWED_BLOCKS ).toContain( MARQUEE );
} );
