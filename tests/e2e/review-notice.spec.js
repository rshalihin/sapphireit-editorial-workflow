/**
 * End-to-end: the request for a WordPress.org review (1.3.0 phase 02).
 *
 * The fixture route arranges a site that has used the plugin long enough; the
 * choices then go through the real links. "Leave a review" is only checked for
 * its target, so the suite never opens WordPress.org.
 */

/**
 * WordPress dependencies
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import {
	ADMIN,
	createWorkflowUser,
	freemiusOptin,
	loginAs,
	setNotices,
} from './utils';

const EDITOR = 'e2e_review_editor';
const DASHBOARD = '/wp-admin/admin.php?page=sit-cwm-dashboard';
const SETTINGS = '/wp-admin/admin.php?page=sit-cwm-settings';

const notice = ( page ) => page.locator( '.sit-cwm-review-notice' );

test.describe( 'Review request (1.3.0)', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.deleteAllUsers();
		await freemiusOptin( requestUtils, 'skip' );
		await createWorkflowUser( requestUtils, EDITOR, 'editor' );
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		await setNotices( requestUtils, { review: 'due', offer: false } );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await setNotices( requestUtils, { review: 'reset', offer: false } );
		await requestUtils.deleteAllUsers();
	} );

	test( 'is silent on a site that has just started', async ( {
		page,
		requestUtils,
	} ) => {
		await setNotices( requestUtils, { review: 'reset' } );
		await page.goto( DASHBOARD );
		await page.reload();

		await expect( page.locator( '.sit-cwm-shell' ) ).toBeVisible();
		await expect( notice( page ) ).toHaveCount( 0 );
	} );

	test( 'shows when due, on the plugin screens only', async ( { page } ) => {
		for ( const url of [ DASHBOARD, SETTINGS ] ) {
			await page.goto( url );
			await expect( notice( page ), url ).toBeVisible();
		}

		await expect(
			notice( page ).getByRole( 'link', { name: /Leave a review/ } )
		).toHaveAttribute( 'target', '_blank' );

		for ( const path of [ 'index.php', 'edit.php', 'plugins.php' ] ) {
			await page.goto( `/wp-admin/${ path }` );
			await expect( notice( page ), path ).toHaveCount( 0 );
		}
	} );

	test( '"Maybe later" hides it, returns to the screen and snoozes', async ( {
		page,
		requestUtils,
	} ) => {
		await page.goto( SETTINGS );
		await notice( page )
			.getByRole( 'link', { name: 'Maybe later' } )
			.click();

		await expect( page ).toHaveURL( /page=sit-cwm-settings/ );
		await expect( notice( page ) ).toHaveCount( 0 );
		await page.goto( DASHBOARD );
		await expect( notice( page ) ).toHaveCount( 0 );

		const { review } = await setNotices( requestUtils, {} );
		expect( review.done ).toBe( false );
		expect( review.snooze_until ).toBeGreaterThan( Date.now() / 1000 );
	} );

	test( '"Never ask again" hides it for good', async ( {
		page,
		requestUtils,
	} ) => {
		await page.goto( DASHBOARD );
		await notice( page )
			.getByRole( 'link', { name: 'Never ask again' } )
			.click();

		await expect( page ).toHaveURL( /page=sit-cwm-dashboard/ );
		await expect( notice( page ) ).toHaveCount( 0 );

		const { review } = await setNotices( requestUtils, {} );
		expect( review.done ).toBe( true );
	} );

	test( 'people who cannot manage the plugin never see it', async ( {
		page,
	} ) => {
		await loginAs( page, EDITOR );
		await page.goto( DASHBOARD );

		await expect( page.locator( '.sit-cwm-shell' ) ).toBeVisible();
		await expect( notice( page ) ).toHaveCount( 0 );
	} );

	test( 'a link with a bad nonce changes nothing', async ( { page } ) => {
		await loginAs( page, ADMIN.username, ADMIN.password );

		const response = await page.goto(
			'/wp-admin/admin-post.php?action=sit_cwm_review_choice&choice=never&_wpnonce=bad'
		);

		expect( response.status() ).toBe( 403 );
		await page.goto( DASHBOARD );
		await expect( notice( page ) ).toBeVisible();
	} );
} );
