<?php
/**
 * The review request shown after real use.
 *
 * @package Sit_Cwm
 * @since   1.3.0
 */

namespace Sit_Cwm\Admin;

use Sit_Cwm\Core\Interfaces\Bootable;
use Sit_Cwm\Workflow\PermissionManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks managers for a WordPress.org review once the plugin has been useful.
 *
 * The notice shows only on the plugin's own screens, only to users who can
 * manage the plugin, and only when the site has used it for `FIRST_DELAY` and
 * approved `MIN_APPROVED` different posts. The answer counts for the whole
 * site: "Maybe later" hides it for `SNOOZE`, the other two hide it for good.
 *
 * Approvals arrive over REST, where `is_admin()` is false, so the service boots
 * in the `core` phase and adds its screen hooks only in the admin.
 *
 * @since 1.3.0
 * @internal
 */
class ReviewNotice implements Bootable {

	/**
	 * Option holding the notice's state. Not autoloaded.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const OPTION = 'sit_cwm_review_notice';

	/**
	 * Seconds between the first visit to a plugin screen and the first request.
	 *
	 * @since 1.3.0
	 * @var int
	 */
	const FIRST_DELAY = 14 * DAY_IN_SECONDS;

	/**
	 * How many different posts must have been approved.
	 *
	 * @since 1.3.0
	 * @var int
	 */
	const MIN_APPROVED = 3;

	/**
	 * Seconds "Maybe later" hides the notice for.
	 *
	 * @since 1.3.0
	 * @var int
	 */
	const SNOOZE = 14 * DAY_IN_SECONDS;

	/**
	 * `admin-post.php` action and nonce action of the three links.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const ACTION = 'sit_cwm_review_choice';

	/**
	 * Accepted answers.
	 *
	 * @since 1.3.0
	 * @var string[]
	 */
	const CHOICES = array( 'review', 'later', 'never' );

	/**
	 * The plugin's WordPress.org review form.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	const REVIEW_URL = AdminFooter::REVIEW_URL;

	/**
	 * Workflow authorization.
	 *
	 * @since 1.3.0
	 * @var PermissionManager
	 */
	private $permissions;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 *
	 * @param PermissionManager $permissions Workflow authorization.
	 */
	public function __construct( PermissionManager $permissions ) {
		$this->permissions = $permissions;
	}

	/**
	 * Attaches the approval recorder everywhere, and the rest in the admin.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'sit_cwm_status_changed', array( $this, 'record_status' ), 10, 3 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_choice' ) );

		if ( is_admin() ) {
			add_action( 'current_screen', array( $this, 'start_clock' ) );
			add_action( 'admin_notices', array( $this, 'render' ) );
		}
	}

	/**
	 * Remembers an approved post, up to `MIN_APPROVED` different ones.
	 *
	 * The option is therefore written at most `MIN_APPROVED` times, even in a
	 * bulk approval, and approving one post again counts once.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $post_id Post id.
	 * @param string $from    Previous workflow status.
	 * @param string $to      New workflow status.
	 * @return void
	 */
	public function record_status( $post_id, $from, $to ): void {
		if ( 'approved' !== $to ) {
			return;
		}

		$state   = $this->state();
		$post_id = (int) $post_id;

		if ( $state['done'] || count( $state['approved_posts'] ) >= self::MIN_APPROVED || in_array( $post_id, $state['approved_posts'], true ) ) {
			return;
		}

		$state['approved_posts'][] = $post_id;

		$this->save( $state );
	}

	/**
	 * Starts the clock on the first visit to one of the plugin's screens.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function start_clock(): void {
		if ( ! $this->is_plugin_screen() ) {
			return;
		}

		$state = $this->state();

		if ( 0 !== $state['first_seen'] ) {
			return;
		}

		$state['first_seen'] = time();

		$this->save( $state );
	}

	/**
	 * Whether the site has used the plugin enough and nobody has answered.
	 *
	 * @since 1.3.0
	 *
	 * @param int|null $now Unix timestamp; null for the current time.
	 * @return bool
	 */
	public function is_due( ?int $now = null ): bool {
		$now   = $now ?? time();
		$state = $this->state();

		return ! $state['done']
			&& $state['first_seen'] > 0
			&& $now - $state['first_seen'] >= self::FIRST_DELAY
			&& count( $state['approved_posts'] ) >= self::MIN_APPROVED
			&& $state['snooze_until'] <= $now;
	}

	/**
	 * Whether this request shows the notice to the current user.
	 *
	 * Other notices of the plugin ask this first, so a page never carries two.
	 *
	 * @since 1.3.0
	 *
	 * @return bool
	 */
	public function is_showing(): bool {
		return $this->is_plugin_screen() && $this->permissions->can_manage() && $this->is_due();
	}

	/**
	 * Prints the notice, or nothing.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! $this->is_showing() ) {
			return;
		}

		printf(
			'<div class="notice notice-info sit-cwm-review-notice"><p>%1$s</p><p><a class="button button-primary" href="%2$s" target="_blank" rel="noopener noreferrer">%3$s<span class="screen-reader-text"> %4$s</span></a> <a class="button" href="%5$s">%6$s</a> <a class="button" href="%7$s">%8$s</a></p></div>',
			esc_html__( 'Your team has approved its first posts with Editorial Workflow. If it has helped, a short review on WordPress.org helps other editors find it.', 'sapphireit-editorial-workflow' ),
			esc_url( $this->choice_url( 'review' ) ),
			esc_html__( 'Leave a review', 'sapphireit-editorial-workflow' ),
			esc_html__( '(opens in a new tab)', 'sapphireit-editorial-workflow' ),
			esc_url( $this->choice_url( 'later' ) ),
			esc_html__( 'Maybe later', 'sapphireit-editorial-workflow' ),
			esc_url( $this->choice_url( 'never' ) ),
			esc_html__( 'Never ask again', 'sapphireit-editorial-workflow' )
		);
	}

	/**
	 * Handles the three links: nonce, then capability, then the write, then the
	 * redirect to the review form or back to the screen the link was on.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function handle_choice(): void {
		// Dies with 403 on a missing or invalid nonce.
		check_admin_referer( self::ACTION );

		if ( ! $this->permissions->can_manage() ) {
			wp_die(
				esc_html__( 'Sorry, you are not allowed to do that.', 'sapphireit-editorial-workflow' ),
				'',
				array( 'response' => 403 )
			);
		}

		$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';

		$this->record_choice( $choice );

		if ( 'review' === $choice ) {
			add_filter( 'allowed_redirect_hosts', array( $this, 'allow_review_host' ) );
			wp_safe_redirect( self::REVIEW_URL );
			exit;
		}

		$back = wp_get_referer();

		wp_safe_redirect( false !== $back ? $back : admin_url( 'admin.php?page=' . Dashboard::MENU_SLUG ) );
		exit;
	}

	/**
	 * Lets the one redirect to the review form leave the site.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public function allow_review_host( $hosts ): array {
		$hosts   = (array) $hosts;
		$hosts[] = 'wordpress.org';

		return $hosts;
	}

	/**
	 * Applies an answer to the stored state. An unknown answer changes nothing.
	 *
	 * @since 1.3.0
	 *
	 * @param string   $choice One of `CHOICES`.
	 * @param int|null $now    Unix timestamp; null for the current time.
	 * @return array{first_seen: int, approved_posts: int[], snooze_until: int, done: bool} The state afterwards.
	 */
	public function record_choice( string $choice, ?int $now = null ): array {
		$state = $this->state();

		if ( ! in_array( $choice, self::CHOICES, true ) ) {
			return $state;
		}

		if ( 'later' === $choice ) {
			$state['snooze_until'] = ( $now ?? time() ) + self::SNOOZE;
		} else {
			$state['done'] = true;
		}

		$this->save( $state );

		return $state;
	}

	/**
	 * The nonce'd link that records an answer.
	 *
	 * @since 1.3.0
	 *
	 * @param string $choice One of `CHOICES`.
	 * @return string URL, not yet escaped for output.
	 */
	private function choice_url( string $choice ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'choice' => $choice,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * Whether the current page is one of Free's own screens. Add-on tabs do
	 * not count.
	 *
	 * @since 1.3.0
	 *
	 * @return bool
	 */
	private function is_plugin_screen(): bool {
		global $plugin_page;

		return is_string( $plugin_page ) && in_array( $plugin_page, AdminShell::SCREEN_SLUGS, true );
	}

	/**
	 * The stored state, with missing or malformed values replaced by defaults.
	 *
	 * @since 1.3.0
	 *
	 * @return array{first_seen: int, approved_posts: int[], snooze_until: int, done: bool}
	 */
	private function state(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$posts  = $stored['approved_posts'] ?? array();

		return array(
			'first_seen'     => $this->timestamp( $stored['first_seen'] ?? 0 ),
			'approved_posts' => is_array( $posts ) ? array_values( array_unique( array_filter( $posts, 'is_int' ) ) ) : array(),
			'snooze_until'   => $this->timestamp( $stored['snooze_until'] ?? 0 ),
			'done'           => true === ( $stored['done'] ?? false ),
		);
	}

	/**
	 * A stored timestamp, or 0 when it is not a positive integer.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $value Stored value.
	 * @return int
	 */
	private function timestamp( $value ): int {
		return is_int( $value ) && $value > 0 ? $value : 0;
	}

	/**
	 * Stores the state without autoloading it.
	 *
	 * @since 1.3.0
	 *
	 * @param array{first_seen: int, approved_posts: int[], snooze_until: int, done: bool} $state New state.
	 * @return void
	 */
	private function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}
}
