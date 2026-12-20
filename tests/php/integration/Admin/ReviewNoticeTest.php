<?php
/**
 * Integration tests for the review request shown after real use.
 *
 * @package Sit_Cwm\Tests
 * @since   1.3.0
 */

namespace Sit_Cwm\Tests\Integration\Admin;

use RuntimeException;
use Sit_Cwm\Admin\AdminShell;
use Sit_Cwm\Admin\Dashboard;
use Sit_Cwm\Admin\ReviewNotice;
use Sit_Cwm\Core\Plugin;
use Sit_Cwm\Core\Settings;
use Sit_Cwm\Tests\TestCase;
use Sit_Cwm\Tests\Traits\CreatesWorkflowPosts;
use Sit_Cwm\Workflow\PermissionManager;
use WP_REST_Request;
use WPDieException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The notice waits for real use, shows to managers on plugin screens only, and
 * respects the answer.
 *
 * @since 1.3.0
 *
 * @covers \Sit_Cwm\Admin\ReviewNotice
 */
final class ReviewNoticeTest extends TestCase {

	use CreatesWorkflowPosts;

	/**
	 * A fixed "now" for the pure checks.
	 *
	 * @var int
	 */
	const NOW = 1800000000;

	/**
	 * Service under test.
	 *
	 * @var ReviewNotice
	 */
	private $notice;

	/**
	 * Where `handle_choice()` tried to send the user.
	 *
	 * @var string|null
	 */
	private $redirect;

	/**
	 * Builds the service.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		delete_option( ReviewNotice::OPTION );

		$this->redirect = null;
		$this->notice   = new ReviewNotice( new PermissionManager( $this->posts, new Settings() ) );
	}

	/**
	 * Clears the request and the admin globals.
	 *
	 * @return void
	 */
	public function tear_down() {
		unset( $_GET['choice'], $_REQUEST['_wpnonce'], $GLOBALS['plugin_page'], $GLOBALS['current_screen'] );

		parent::tear_down();
	}

	/**
	 * One second short of fourteen days is too early.
	 *
	 * @return void
	 */
	public function test_not_due_before_fourteen_days() {
		$this->store( array( 'first_seen' => self::NOW - 14 * DAY_IN_SECONDS + 1 ) );
		$this->assertFalse( $this->notice->is_due( self::NOW ) );

		$this->store( array( 'first_seen' => 0 ) );
		$this->assertFalse( $this->notice->is_due( self::NOW ) );
	}

	/**
	 * Two approved posts are too few.
	 *
	 * @return void
	 */
	public function test_not_due_with_two_approved_posts() {
		$this->store( array( 'approved_posts' => array( 1, 2 ) ) );

		$this->assertFalse( $this->notice->is_due( self::NOW ) );
	}

	/**
	 * Both conditions met: due, from exactly fourteen days on.
	 *
	 * @return void
	 */
	public function test_due_after_fourteen_days_and_three_approved_posts() {
		$this->store();

		$this->assertTrue( $this->notice->is_due( self::NOW ) );
	}

	/**
	 * A malformed option reads as "not used yet" and raises nothing.
	 *
	 * @return void
	 */
	public function test_malformed_option_is_not_due() {
		foreach ( array( 'text', array( 'approved_posts' => 'x' ), array( 'first_seen' => array( 1 ) ), array( 'approved_posts' => array( 'a', null, 7, 7 ) ) ) as $value ) {
			update_option( ReviewNotice::OPTION, $value, false );

			$this->assertFalse( $this->notice->is_due( self::NOW ) );
		}
	}

	/**
	 * Approving one post three times counts once; other moves count for nothing.
	 *
	 * @return void
	 */
	public function test_same_post_approved_again_counts_once() {
		$this->notice->record_status( 5, 'review', 'approved' );
		$this->notice->record_status( 5, 'review', 'approved' );
		$this->notice->record_status( 6, 'writing', 'review' );

		$this->assertSame( array( 5 ), $this->stored( 'approved_posts' ) );
	}

	/**
	 * The list, and so the number of writes, stops at three.
	 *
	 * @return void
	 */
	public function test_recording_stops_after_three_posts() {
		foreach ( array( 1, 2, 3, 4, 5 ) as $post_id ) {
			$this->notice->record_status( $post_id, 'review', 'approved' );
		}

		$this->assertSame( array( 1, 2, 3 ), $this->stored( 'approved_posts' ) );
	}

	/**
	 * Nothing is recorded once somebody answered for good.
	 *
	 * @return void
	 */
	public function test_nothing_is_recorded_after_a_final_answer() {
		$this->notice->record_choice( 'never' );
		$this->notice->record_status( 1, 'review', 'approved' );

		$this->assertSame( array(), $this->stored( 'approved_posts' ) );
	}

	/**
	 * A real approval through the REST route reaches the booted service, where
	 * `is_admin()` is false.
	 *
	 * @return void
	 */
	public function test_approval_over_rest_is_recorded() {
		$this->assertContains( 'admin.review_notice', Plugin::BOOT_PHASES['core'] );
		$this->assertFalse( is_admin() );

		$post_id = $this->create_managed_post(
			array(
				'post_author'     => self::fixture_user( 'author' ),
				'workflow_status' => 'review',
				'reviewer_id'     => self::fixture_user( 'reviewer' ),
			)
		);
		wp_set_current_user( self::fixture_user( 'reviewer' ) );

		$request = new WP_REST_Request( 'POST', '/sit-cwm/v1/posts/' . $post_id . '/workflow' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'from'   => 'review',
					'status' => 'approved',
				)
			)
		);

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( array( $post_id ), $this->stored( 'approved_posts' ) );
	}

	/**
	 * Only Free's own screens start the clock, and only once.
	 *
	 * @return void
	 */
	public function test_clock_starts_only_on_plugin_screens() {
		foreach ( array( null, 'some-other-page', 'sit-cwm-pro-workflows' ) as $page ) {
			$this->on_screen( $page );
			$this->notice->start_clock();

			$this->assertFalse( get_option( ReviewNotice::OPTION ) );
		}

		$this->on_screen( Dashboard::MENU_SLUG );
		$this->notice->start_clock();
		$this->assertEqualsWithDelta( time(), $this->stored( 'first_seen' ), 5 );

		$this->store( array( 'first_seen' => 1000 ) );
		$this->notice->start_clock();
		$this->assertSame( 1000, $this->stored( 'first_seen' ) );
	}

	/**
	 * "Maybe later" hides the notice for fourteen days, then it returns.
	 *
	 * @return void
	 */
	public function test_later_snoozes_fourteen_days() {
		$this->store();

		$state = $this->notice->record_choice( 'later', self::NOW );

		$this->assertSame( self::NOW + 14 * DAY_IN_SECONDS, $state['snooze_until'] );
		$this->assertFalse( $state['done'] );
		$this->assertFalse( $this->notice->is_due( self::NOW + 14 * DAY_IN_SECONDS - 1 ) );
		$this->assertTrue( $this->notice->is_due( self::NOW + 14 * DAY_IN_SECONDS ) );
	}

	/**
	 * The other two answers are final.
	 *
	 * @return void
	 */
	public function test_review_and_never_stop_for_good() {
		foreach ( array( 'review', 'never' ) as $choice ) {
			$this->store();

			$this->assertTrue( $this->notice->record_choice( $choice, self::NOW )['done'] );
			$this->assertFalse( $this->notice->is_due( self::NOW + 10 * YEAR_IN_SECONDS ) );
		}
	}

	/**
	 * An answer outside the allow-list changes nothing.
	 *
	 * @return void
	 */
	public function test_unknown_choice_changes_nothing() {
		$this->store();
		$before = get_option( ReviewNotice::OPTION );

		$this->notice->record_choice( 'always', self::NOW );
		$this->notice->record_choice( '', self::NOW );

		$this->assertSame( $before, get_option( ReviewNotice::OPTION ) );
	}

	/**
	 * No nonce, or another action's, dies with 403 and records nothing.
	 *
	 * @return void
	 */
	public function test_handle_choice_rejects_bad_nonce() {
		wp_set_current_user( self::fixture_user( 'admin' ) );
		$_GET['choice'] = 'never';

		$this->assert_choice_dies_with_403();

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sit_cwm_something_else' );
		$this->assert_choice_dies_with_403();
	}

	/**
	 * A valid nonce is not authorization.
	 *
	 * @return void
	 */
	public function test_handle_choice_rejects_non_manager() {
		wp_set_current_user( self::fixture_user( 'editor' ) );
		$_GET['choice']       = 'never';
		$_REQUEST['_wpnonce'] = wp_create_nonce( ReviewNotice::ACTION );

		$this->assert_choice_dies_with_403();
	}

	/**
	 * "Leave a review" is recorded and leaves for the review form, not for the
	 * admin fallback of `wp_safe_redirect()`.
	 *
	 * @return void
	 */
	public function test_review_choice_redirects_to_wordpress_org() {
		$this->choose( 'review' );

		$this->assertSame( ReviewNotice::REVIEW_URL, $this->redirect );
		$this->assertTrue( $this->stored( 'done' ) );
	}

	/**
	 * The other answers go back into the admin and never open the extra host.
	 *
	 * @return void
	 */
	public function test_other_choices_return_to_the_dashboard() {
		foreach ( array( 'later', 'never', 'bogus' ) as $choice ) {
			$this->choose( $choice );

			$this->assertSame( admin_url( 'admin.php?page=' . Dashboard::MENU_SLUG ), $this->redirect );
			$this->assertFalse( has_filter( 'allowed_redirect_hosts', array( $this->notice, 'allow_review_host' ) ) );
		}
	}

	/**
	 * Managers see the notice, with three nonce'd links, on every plugin screen.
	 *
	 * @return void
	 */
	public function test_render_prints_three_links_for_managers() {
		$this->store( array( 'first_seen' => time() - 15 * DAY_IN_SECONDS ) );
		wp_set_current_user( self::fixture_user( 'admin' ) );

		foreach ( AdminShell::SCREEN_SLUGS as $slug ) {
			$this->on_screen( $slug );
			$html = $this->render();

			$this->assertTrue( $this->notice->is_showing() );
			$this->assertStringContainsString( 'class="notice notice-info sit-cwm-review-notice"', $html );
			$this->assertSame( 3, substr_count( $html, '_wpnonce=' . wp_create_nonce( ReviewNotice::ACTION ) ) );
			$this->assertSame( 1, substr_count( $html, 'target="_blank"' ) );

			foreach ( ReviewNotice::CHOICES as $choice ) {
				$this->assertStringContainsString( 'choice=' . $choice, $html );
			}
		}
	}

	/**
	 * Users who cannot manage the plugin never see it.
	 *
	 * @return void
	 */
	public function test_render_prints_nothing_for_editors_without_manage_cap() {
		$this->store( array( 'first_seen' => time() - 15 * DAY_IN_SECONDS ) );
		$this->on_screen( Dashboard::MENU_SLUG );
		wp_set_current_user( self::fixture_user( 'editor' ) );

		$this->assertSame( '', $this->render() );
		$this->assertFalse( $this->notice->is_showing() );
	}

	/**
	 * Core screens, other plugins' pages and add-on tabs never carry it.
	 *
	 * @return void
	 */
	public function test_render_prints_nothing_off_plugin_screens() {
		$this->store( array( 'first_seen' => time() - 15 * DAY_IN_SECONDS ) );
		wp_set_current_user( self::fixture_user( 'admin' ) );

		foreach ( array( null, 'some-other-page', 'sit-cwm-pro-workflows' ) as $page ) {
			$this->on_screen( $page );

			$this->assertSame( '', $this->render() );
			$this->assertFalse( $this->notice->is_showing() );
		}
	}

	/**
	 * The screen hooks are added in the admin only; the recorder always, and the
	 * handler for logged-in users only.
	 *
	 * @return void
	 */
	public function test_register_adds_screen_hooks_in_the_admin_only() {
		$this->notice->register();

		$this->assertSame( 10, has_action( 'sit_cwm_status_changed', array( $this->notice, 'record_status' ) ) );
		$this->assertSame( 10, has_action( 'admin_post_' . ReviewNotice::ACTION, array( $this->notice, 'handle_choice' ) ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_' . ReviewNotice::ACTION ) );
		$this->assertFalse( has_action( 'admin_notices', array( $this->notice, 'render' ) ) );

		set_current_screen( 'dashboard' );
		$this->notice->register();

		$this->assertSame( 10, has_action( 'current_screen', array( $this->notice, 'start_clock' ) ) );
		$this->assertSame( 10, has_action( 'admin_notices', array( $this->notice, 'render' ) ) );
	}

	/**
	 * The option stays out of the autoloaded set.
	 *
	 * @return void
	 */
	public function test_option_is_not_autoloaded() {
		$this->notice->record_status( 1, 'review', 'approved' );
		wp_cache_delete( 'alloptions', 'options' );

		$this->assertNotFalse( get_option( ReviewNotice::OPTION ) );
		$this->assertArrayNotHasKey( ReviewNotice::OPTION, wp_load_alloptions( true ) );
	}

	/**
	 * Stores a state that is due at `NOW`, with overrides.
	 *
	 * @param array $overrides Values to replace.
	 * @return void
	 */
	private function store( array $overrides = array() ): void {
		$due = array(
			'first_seen'     => self::NOW - 14 * DAY_IN_SECONDS,
			'approved_posts' => array( 1, 2, 3 ),
			'snooze_until'   => 0,
			'done'           => false,
		);

		update_option( ReviewNotice::OPTION, array_merge( $due, $overrides ), false );
	}

	/**
	 * One stored value.
	 *
	 * @param string $key State key.
	 * @return mixed
	 */
	private function stored( string $key ) {
		return get_option( ReviewNotice::OPTION )[ $key ];
	}

	/**
	 * Simulates a request for an admin page.
	 *
	 * @param string|null $slug Page slug, or null for a core screen.
	 * @return void
	 */
	private function on_screen( ?string $slug ): void {
		$GLOBALS['plugin_page'] = $slug; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the requested page.
	}

	/**
	 * Buffers the notice.
	 *
	 * @return string
	 */
	private function render(): string {
		ob_start();
		$this->notice->render();

		return (string) ob_get_clean();
	}

	/**
	 * Answers as a manager with a valid nonce; stops at the redirect, which
	 * would otherwise end the process.
	 *
	 * @param string $choice Answer.
	 * @return void
	 */
	private function choose( string $choice ): void {
		wp_set_current_user( self::fixture_user( 'admin' ) );
		$_GET['choice']       = $choice;
		$_REQUEST['_wpnonce'] = wp_create_nonce( ReviewNotice::ACTION );

		$stop = function ( $location ) {
			$this->redirect = $location;
			throw new RuntimeException( 'redirected' );
		};

		add_filter( 'wp_redirect', $stop );

		try {
			$this->notice->handle_choice();
			$this->fail( 'handle_choice() did not redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
	}

	/**
	 * Asserts `handle_choice()` dies with 403 and stores nothing.
	 *
	 * @return void
	 */
	private function assert_choice_dies_with_403(): void {
		try {
			$this->notice->handle_choice();
			$this->fail( 'handle_choice() did not die.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}

		$this->assertFalse( get_option( ReviewNotice::OPTION ) );
	}
}
