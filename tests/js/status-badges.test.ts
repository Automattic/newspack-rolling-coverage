/**
 * Internal dependencies
 */
import { badgeStyleText } from '../../src/blocks/shared/status-badges';

test( 'a theme color badge takes the text color the theme pairs with it, as the site prints it', () => {
	expect( badgeStyleText( 'accent', { accent: '#cfcabe' } ) ).toContain(
		';color:var(--wp--preset--color--accent-contrast, #000000);'
	);
} );
