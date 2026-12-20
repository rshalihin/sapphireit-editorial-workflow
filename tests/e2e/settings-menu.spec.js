/**
 * End-to-end: the Settings section menu never covers the open section.
 *
 * The menu is sticky next to the section. Where the two stack, it has to scroll away.
 */

/**
 * WordPress dependencies
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

const SETTINGS = '/wp-admin/admin.php?page=sit-cwm-settings';

// Both sides of the stacking width, with core's admin menu folded (to 960) and open.
const WIDTHS = [ 783, 860, 900, 961, 1024, 1100, 1120, 1121, 1280 ];

test.describe( 'Settings: section menu', () => {
	for ( const width of WIDTHS ) {
		test( `does not cover a section at ${ width }px`, async ( {
			page,
		} ) => {
			await page.setViewportSize( { width, height: 500 } );
			await page.goto( SETTINGS );

			const tabs = page.getByRole( 'tab' );

			await expect( tabs.first() ).toBeVisible( { timeout: 20000 } );

			const covered = [];
			let scrolled = false;

			for ( const tab of await tabs.all() ) {
				await tab.click();

				const result = await page.evaluate( () => {
					window.scrollTo( 0, document.body.scrollHeight );

					const menu = document
						.querySelector( '.sit-cwm-settings__tabs' )
						.getBoundingClientRect();
					const section = document
						.querySelector( '.sit-cwm-settings__panels' )
						.getBoundingClientRect();

					return {
						scrolled: window.scrollY > 0,
						covers:
							menu.right > section.left + 1 &&
							menu.left < section.right - 1 &&
							menu.bottom > section.top + 1 &&
							menu.top < section.bottom - 1,
					};
				} );

				scrolled = scrolled || result.scrolled;

				if ( result.covers ) {
					covered.push( ( await tab.innerText() ).trim() );
				}
			}

			expect( scrolled ).toBe( true );
			expect( covered ).toEqual( [] );
		} );
	}
} );
