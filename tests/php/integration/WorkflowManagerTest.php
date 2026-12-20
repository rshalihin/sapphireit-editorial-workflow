<?php
/**
 * Integration tests for the workflow manager.
 *
 * @package Sit_Cwm\Tests
 * @since   1.0.0
 */

namespace Sit_Cwm\Tests\Integration;

use Sit_Cwm\Activity\ActivityLogger;
use Sit_Cwm\Content\PostRepository;
use Sit_Cwm\Core\Container;
use Sit_Cwm\Core\Database;
use Sit_Cwm\Core\Plugin;
use Sit_Cwm\Core\Settings;
use Sit_Cwm\Governance\Attestation;
use Sit_Cwm\Tests\Traits\PerPostWorkflow;
use Sit_Cwm\Tests\Traits\RestoresPluginInstance;
use Sit_Cwm\Workflow\Capabilities;
use Sit_Cwm\Workflow\PermissionManager;
use Sit_Cwm\Workflow\StatusManager;
use Sit_Cwm\Workflow\TransitionManager;
use Sit_Cwm\Workflow\WorkflowManager;
use WP_Error;
use WP_UnitTestCase;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The transition pipeline, mutators, disclosure rules and read model.
 *
 * @since 1.0.0
 *
 * @covers \Sit_Cwm\Workflow\WorkflowManager
 */
final class WorkflowManagerTest extends WP_UnitTestCase {

	use PerPostWorkflow;
	use RestoresPluginInstance;

	/**
	 * Actions a mutation may fire.
	 *
	 * @var string[]
	 */
	const ACTIONS = array(
		'sit_cwm_status_changed',
		'sit_cwm_reviewer_assigned',
		'sit_cwm_due_date_changed',
		'sit_cwm_comment_added',
		'sit_cwm_activity_logged',
	);

	/**
	 * Service under test.
	 *
	 * @var WorkflowManager
	 */
	private $workflow;

	/**
	 * Workflow meta persistence.
	 *
	 * @var PostRepository
	 */
	private $posts;

	/**
	 * Activity history.
	 *
	 * @var ActivityLogger
	 */
	private $activity;

	/**
	 * Fired plugin actions: list of [ hook, args ].
	 *
	 * @var array
	 */
	private $fired = array();

	/**
	 * Ensures the real activity table exists.
	 *
	 * @return void
	 */
	public static function set_up_before_class() {
		( new Database() )->install();

		parent::set_up_before_class();
	}

	/**
	 * Grants default capabilities, builds the services and records actions.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->remember_plugin_instance();

		delete_option( Settings::OPTION );
		Capabilities::add_caps();

		$settings       = new Settings();
		$statuses       = new StatusManager();
		$this->activity = new ActivityLogger( new Database() );
		$this->posts    = new PostRepository( $statuses, $settings );
		$this->workflow = new WorkflowManager(
			$statuses,
			new TransitionManager( $statuses ),
			new PermissionManager( $this->posts, $settings ),
			$this->posts,
			$this->activity,
			new Attestation( $settings )
		);

		$this->fired = array();

		foreach ( self::ACTIONS as $hook ) {
			add_action(
				$hook,
				function ( ...$args ) use ( $hook ) {
					$this->fired[] = array( $hook, $args );
				},
				10,
				5
			);
		}
	}

	/**
	 * Removes the per-post workflow filters.
	 *
	 * @return void
	 */
	public function tear_down() {
		$this->remove_per_post_workflow();

		$this->restore_plugin_instance();

		parent::tear_down();
	}

	/**
	 * A status registered for one post is offered, reachable and labelled on
	 * that post, and refused on another post (F2).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_post_specific_status_is_reachable_only_on_that_post() {
		$author = $this->make_user( 'author' );
		$editor = $this->make_user( 'editor' );
		$legal  = $this->make_post( $author );
		$plain  = $this->make_post( $author );

		$this->enable_legal_review_for( $legal );

		foreach ( array( $legal, $plain ) as $id ) {
			$this->posts->set_status( $id, 'review' );
		}

		$this->assertSame( array( 'legal_review' ), wp_list_pluck( $this->workflow->get_available_transitions( $legal, $editor ), 'slug' ) );
		$this->assertSame( array( 'approved', 'needs_changes' ), wp_list_pluck( $this->workflow->get_available_transitions( $plain, $editor ), 'slug' ) );

		$this->assertTrue( $this->workflow->transition( $legal, 'review', 'legal_review', $editor ) );
		$this->assertSame( 'legal_review', $this->workflow->get_status( $legal ) );

		$state = $this->workflow->get_workflow( $legal, $editor );
		$this->assertSame( 'Legal Review', $state['status_label'] );
		$this->assertFalse( $state['status_is_unknown'] );

		$this->assert_error( $this->workflow->transition( $plain, 'review', 'legal_review', $editor ), 'sit_cwm_invalid_status', 400 );
	}

	/**
	 * A `WP_Error` veto is returned as is, and nothing is written (F3).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_transition_returns_the_veto_error_verbatim() {
		$this->veto_approval_with_error();

		$post   = $this->make_post( $this->make_user( 'author' ), 'review' );
		$result = $this->workflow->transition( $post, 'review', 'approved', $this->make_user( 'editor' ) );

		$this->assert_error( $result, 'checklist_incomplete', 403 );
		$this->assertSame( 'The checklist is not complete.', $result->get_error_message() );
		$this->assertSame( 'review', $this->posts->get_status( $post ) );
		$this->assertSame( 0, $this->activity->count_for_post( $post ) );
		$this->assertSame( array(), $this->fired );
	}

	/**
	 * `blocked_transitions` lists the vetoed legal targets with their reason,
	 * and they are not also offered (F3).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_blocked_transitions_list_vetoed_targets_only() {
		$this->veto_approval_with_error();

		$post  = $this->make_post( $this->make_user( 'author' ), 'review' );
		$state = $this->workflow->get_workflow( $post, $this->make_user( 'editor' ) );

		$this->assertSame( array( 'needs_changes' ), wp_list_pluck( $state['available_transitions'], 'slug' ) );
		$this->assertSame(
			array(
				array(
					'slug'    => 'approved',
					'label'   => 'Approved',
					'code'    => 'checklist_incomplete',
					'message' => 'The checklist is not complete.',
				),
			),
			$state['blocked_transitions']
		);
	}

	/**
	 * Ordinary capability denials are not reported as blocked (F3).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_blocked_transitions_empty_for_plain_capability_denials() {
		$author = $this->make_user( 'author' );
		$post   = $this->make_post( $author, 'review' );

		$this->veto_approval_with_error();

		$this->assertSame( array(), $this->workflow->get_workflow( $post, $author )['blocked_transitions'] );
	}

	/**
	 * The generic refusal still maps to `sit_cwm_self_approval` (E16, F3).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_self_approval_mapping_still_applies() {
		( new Settings() )->update( array( 'prevent_self_approval' => true ) );

		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $editor, 'review' );

		$this->assert_error( $this->workflow->transition( $post, 'review', 'approved', $editor ), 'sit_cwm_self_approval', 403 );
	}

	/**
	 * `draft → writing → review` by the author, `→ approved` by an editor.
	 *
	 * @return void
	 */
	public function test_happy_path() {
		$author = $this->make_user( 'author' );
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $author );

		$this->assertTrue( $this->workflow->transition( $post, 'draft', 'writing', $author ) );
		$this->assertTrue( $this->workflow->transition( $post, 'writing', 'review', $author ) );
		$this->assertTrue( $this->workflow->transition( $post, 'review', 'approved', $editor ) );

		$this->assertSame( 'approved', $this->workflow->get_status( $post ) );

		$entries = $this->activity->get_for_post( $post, array( 'order' => 'ASC' ) );
		$this->assertCount( 3, $entries );
		$this->assertSame(
			array(
				array( 'draft', 'writing', $author ),
				array( 'writing', 'review', $author ),
				array( 'review', 'approved', $editor ),
			),
			array_map(
				static function ( $entry ) {
					return array( $entry->get_old_value(), $entry->get_new_value(), $entry->get_user_id() );
				},
				$entries
			)
		);
	}

	/**
	 * Structure is checked independently of capability: even an administrator
	 * cannot skip `approved`.
	 *
	 * @return void
	 */
	public function test_illegal_edge_rejected_even_for_admin() {
		$admin = $this->make_user( 'administrator' );
		$post  = $this->make_post( $admin, 'review' );

		$this->assert_error( $this->workflow->transition( $post, 'review', 'published', $admin ), 'sit_cwm_invalid_transition', 400 );
		$this->assert_error( $this->workflow->transition( $post, 'review', 'bogus', $admin ), 'sit_cwm_invalid_status', 400 );
		$this->assertSame( 'review', $this->workflow->get_status( $post ) );
	}

	/**
	 * Capability is checked independently of structure: a legal edge is still
	 * refused to an author.
	 *
	 * @return void
	 */
	public function test_author_cannot_approve() {
		$author = $this->make_user( 'author' );
		$post   = $this->make_post( $author, 'review' );

		$this->assert_error( $this->workflow->transition( $post, 'review', 'approved', $author ), 'sit_cwm_forbidden', 403 );
		$this->assertSame( 'review', $this->workflow->get_status( $post ) );
	}

	/**
	 * A stale `from` is a 409 and leaves the database untouched.
	 *
	 * @return void
	 */
	public function test_stale_from_is_conflict() {
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $this->make_user( 'author' ), 'review' );

		$this->assert_error( $this->workflow->transition( $post, 'writing', 'review', $editor ), 'sit_cwm_status_conflict', 409 );
		$this->assertFalse( $this->workflow->can_transition( $post, 'writing', 'review', $editor ) );
		$this->assertSame( 'review', $this->workflow->get_status( $post ) );
		$this->assertSame( 0, $this->activity->count_for_post( $post ) );
	}

	/**
	 * Each successful mutation writes exactly one row with the right action;
	 * repeating a reviewer or due date is a silent no-op.
	 *
	 * @return void
	 */
	public function test_each_successful_mutation_writes_one_row() {
		$editor   = $this->make_user( 'editor' );
		$reviewer = $this->make_user( 'editor' );
		$post     = $this->make_post( $this->make_user( 'author' ) );

		$steps = array(
			'status_changed'    => function () use ( $post, $editor ) {
				return $this->workflow->transition( $post, 'draft', 'writing', $editor );
			},
			'reviewer_assigned' => function () use ( $post, $reviewer, $editor ) {
				return $this->workflow->assign_reviewer( $post, $reviewer, $editor );
			},
			'reviewer_cleared'  => function () use ( $post, $editor ) {
				return $this->workflow->assign_reviewer( $post, 0, $editor );
			},
			'due_date_set'      => function () use ( $post, $editor ) {
				return $this->workflow->set_due_date( $post, '2026-09-20', $editor );
			},
			'due_date_cleared'  => function () use ( $post, $editor ) {
				return $this->workflow->set_due_date( $post, '', $editor );
			},
			'comment_added'     => function () use ( $post, $editor ) {
				return $this->workflow->add_comment( $post, '<strong>Looks good</strong>', $editor );
			},
		);

		foreach ( $steps as $action => $step ) {
			$before = $this->activity->count_for_post( $post );
			$result = $step();

			$this->assertNotWPError( $result, $action );
			$this->assertSame( $before + 1, $this->activity->count_for_post( $post ), $action );
			$this->assertSame( $action, $this->activity->get_for_post( $post )[0]->get_action(), $action );
		}

		$this->assertSame( 0, $this->posts->get_reviewer_id( $post ) );
		$this->assertSame( '', $this->posts->get_due_date( $post ) );

		// No-ops: same reviewer, same date, clearing what is already clear.
		$this->workflow->assign_reviewer( $post, $reviewer, $editor );
		$this->workflow->set_due_date( $post, '2026-09-20', $editor );
		$before = $this->activity->count_for_post( $post );

		$this->assertTrue( $this->workflow->assign_reviewer( $post, $reviewer, $editor ) );
		$this->assertTrue( $this->workflow->set_due_date( $post, ' 2026-09-20 ', $editor ) );
		$this->assertSame( $before, $this->activity->count_for_post( $post ) );
	}

	/**
	 * Every failing mutation writes no meta, no rows and fires no action.
	 *
	 * @return void
	 */
	public function test_failing_mutations_write_nothing_and_fire_nothing() {
		$author     = $this->make_user( 'author' );
		$editor     = $this->make_user( 'editor' );
		$subscriber = $this->make_user( 'subscriber' );
		$post       = $this->make_post( $author, 'review' );

		$failures = array(
			array( 'sit_cwm_invalid_transition', $this->workflow->transition( $post, 'review', 'published', $editor ) ),
			array( 'sit_cwm_invalid_status', $this->workflow->transition( $post, 'review', 'bogus', $editor ) ),
			array( 'sit_cwm_forbidden', $this->workflow->transition( $post, 'review', 'approved', $author ) ),
			array( 'sit_cwm_status_conflict', $this->workflow->transition( $post, 'approved', 'published', $editor ) ),
			array( 'sit_cwm_not_managed', $this->workflow->transition( $post, 'review', 'approved', $subscriber ) ),
			array( 'sit_cwm_forbidden', $this->workflow->assign_reviewer( $post, $editor, $author ) ),
			array( 'sit_cwm_invalid_user', $this->workflow->assign_reviewer( $post, 999999, $editor ) ),
			array( 'sit_cwm_invalid_user', $this->workflow->assign_reviewer( $post, -1 * $editor, $editor ) ),
			array( 'sit_cwm_forbidden', $this->workflow->set_due_date( $post, '2026-09-20', $author ) ),
			array( 'sit_cwm_invalid_date', $this->workflow->set_due_date( $post, '20-09-2026', $editor ) ),
			array( 'sit_cwm_invalid_date', $this->workflow->set_due_date( $post, '2026-02-31', $editor ) ),
			array( 'sit_cwm_empty_comment', $this->workflow->add_comment( $post, '', $editor ) ),
			array( 'sit_cwm_not_managed', $this->workflow->add_comment( $post, 'Hi', 0 ) ),
		);

		foreach ( $failures as $index => $failure ) {
			$this->assertWPError( $failure[1], (string) $index );
			$this->assertSame( $failure[0], $failure[1]->get_error_code(), (string) $index );
		}

		$this->assertSame( 'review', $this->posts->get_status( $post ) );
		$this->assertSame( 0, $this->posts->get_reviewer_id( $post ) );
		$this->assertSame( '', $this->posts->get_due_date( $post ) );
		$this->assertSame( 0, $this->activity->count_for_post( $post ) );
		$this->assertSame( array(), $this->fired );
	}

	/**
	 * A write the database refuses is reported as a 500, never as success:
	 * nothing is logged and no action fires for a change that did not stick.
	 *
	 * @return void
	 */
	public function test_storage_failure_is_reported_and_leaves_no_trace() {
		$author = $this->make_user( 'author' );
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $author, 'review' );

		$refuse = static function ( $check, $object_id, $meta_key ) {
			return 0 === strpos( $meta_key, '_sit_cwm_' ) ? false : $check;
		};
		add_filter( 'update_post_metadata', $refuse, 10, 3 );
		add_filter( 'add_post_metadata', $refuse, 10, 3 );

		$results = array(
			'transition'      => $this->workflow->transition( $post, 'review', 'approved', $editor ),
			'assign_reviewer' => $this->workflow->assign_reviewer( $post, $editor, $editor ),
			'set_due_date'    => $this->workflow->set_due_date( $post, '2026-10-01', $editor ),
		);

		remove_filter( 'update_post_metadata', $refuse, 10 );
		remove_filter( 'add_post_metadata', $refuse, 10 );

		foreach ( $results as $method => $result ) {
			$this->assertWPError( $result, $method );
			$this->assertSame( 'sit_cwm_update_failed', $result->get_error_code(), $method );
			$this->assertSame( 500, $result->get_error_data()['status'], $method );
		}

		$this->assertSame( 'review', $this->posts->get_status( $post ) );
		$this->assertSame( 0, $this->activity->count_for_post( $post ) );
		$this->assertSame( array(), $this->fired );
	}

	/**
	 * An existing user without the review capability cannot be assigned.
	 *
	 * @return void
	 */
	public function test_reviewer_must_hold_the_review_capability() {
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $this->make_user( 'author' ), 'review' );

		$result = $this->workflow->assign_reviewer( $post, $this->make_user( 'author' ), $editor );

		$this->assertWPError( $result );
		$this->assertSame( 'sit_cwm_invalid_user', $result->get_error_code() );
		$this->assertSame( 0, $this->posts->get_reviewer_id( $post ) );
	}

	/**
	 * Authorization precedes reviewer validation, so an unauthorized user
	 * cannot tell existing user ids from missing ones.
	 *
	 * @return void
	 */
	public function test_unauthorized_user_cannot_probe_user_ids() {
		$author = $this->make_user( 'author' );
		$post   = $this->make_post( $author );

		$this->assert_error( $this->workflow->assign_reviewer( $post, $this->make_user( 'editor' ), $author ), 'sit_cwm_forbidden', 403 );
		$this->assert_error( $this->workflow->assign_reviewer( $post, 999999, $author ), 'sit_cwm_forbidden', 403 );
	}

	/**
	 * `sit_cwm_status_changed` fires once with `( $post_id, $from, $to, $user_id )`,
	 * resolving a null user to the current user.
	 *
	 * @return void
	 */
	public function test_status_changed_action_fires_once_with_context() {
		$author = $this->make_user( 'author' );
		$post   = $this->make_post( $author );

		wp_set_current_user( $author );

		$this->assertTrue( $this->workflow->transition( $post, 'draft', 'writing' ) );

		$status_changes = array_values(
			array_filter(
				$this->fired,
				static function ( $call ) {
					return 'sit_cwm_status_changed' === $call[0];
				}
			)
		);

		$this->assertSame( array( array( 'sit_cwm_status_changed', array( $post, 'draft', 'writing', $author ) ) ), $status_changes );
	}

	/**
	 * The other D10 actions fire with their documented arguments.
	 *
	 * @return void
	 */
	public function test_mutator_actions_carry_context() {
		$editor   = $this->make_user( 'editor' );
		$reviewer = $this->make_user( 'editor' );
		$post     = $this->make_post( $this->make_user( 'author' ) );

		$this->workflow->assign_reviewer( $post, $reviewer, $editor );
		$this->workflow->set_due_date( $post, '2026-09-20', $editor );
		$comment = $this->workflow->add_comment( $post, 'Ship it<script>x</script>', $editor );

		// WordPress 7.2's kses drops the script's text too; older versions keep it.
		$message = wp_kses_post( 'Ship it<script>x</script>' );
		$this->assertStringNotContainsString( '<script', $message );

		$plugin_actions = array_values(
			array_filter(
				$this->fired,
				static function ( $call ) {
					return 'sit_cwm_activity_logged' !== $call[0];
				}
			)
		);

		$this->assertSame(
			array(
				array( 'sit_cwm_reviewer_assigned', array( $post, $reviewer, 0, $editor ) ),
				array( 'sit_cwm_due_date_changed', array( $post, '2026-09-20', '', $editor ) ),
				array( 'sit_cwm_comment_added', array( $post, $comment, $message, $editor ) ),
			),
			$plugin_actions
		);
	}

	/**
	 * Unmanaged post types and missing posts are 404 (or empty) for every
	 * method, even for an administrator.
	 *
	 * @return void
	 */
	public function test_unmanaged_post_is_not_found_everywhere() {
		update_option( Settings::OPTION, array( 'post_types' => array( 'post' ) ) );

		$admin = $this->make_user( 'administrator' );
		$page  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_author' => $admin,
				'post_status' => 'draft',
			)
		);

		foreach ( array( $page, 999999, 0 ) as $post ) {
			$this->assert_error( $this->workflow->transition( $post, 'draft', 'writing', $admin ), 'sit_cwm_not_managed', 404 );
			$this->assert_error( $this->workflow->assign_reviewer( $post, $admin, $admin ), 'sit_cwm_not_managed', 404 );
			$this->assert_error( $this->workflow->set_due_date( $post, '2026-09-20', $admin ), 'sit_cwm_not_managed', 404 );
			$this->assert_error( $this->workflow->add_comment( $post, 'Hi', $admin ), 'sit_cwm_not_managed', 404 );
			$this->assertFalse( $this->workflow->can_transition( $post, 'draft', 'writing', $admin ) );
			$this->assertSame( array(), $this->workflow->get_available_transitions( $post, $admin ) );
			$this->assertSame( array(), $this->workflow->get_workflow( $post, $admin ) );
		}

		$this->assertSame( array(), $this->fired );
	}

	/**
	 * A post the user cannot read is indistinguishable from a missing one:
	 * 404, never 403.
	 *
	 * @return void
	 */
	public function test_unreadable_post_is_not_found_not_forbidden() {
		$author = $this->make_user( 'author' );
		$post   = $this->make_post( $this->make_user( 'author' ), 'review' );

		$this->assert_error( $this->workflow->transition( $post, 'review', 'approved', $author ), 'sit_cwm_not_managed', 404 );
		$this->assert_error( $this->workflow->transition( $post, 'writing', 'review', $author ), 'sit_cwm_not_managed', 404, 'No 409 either: the status must not leak.' );
		$this->assert_error( $this->workflow->add_comment( $post, 'Hi', $author ), 'sit_cwm_not_managed', 404 );
		$this->assertSame( array(), $this->workflow->get_workflow( $post, $author ) );
	}

	/**
	 * `add_comment()` rejects empty, whitespace-only and markup-only bodies.
	 *
	 * @return void
	 */
	public function test_empty_comments_are_rejected() {
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $editor );

		foreach ( array( '', '   ', "\n\t", '<p> </p>', '<script></script>' ) as $message ) {
			$this->assert_error( $this->workflow->add_comment( $post, $message, $editor ), 'sit_cwm_empty_comment', 400 );
		}

		$this->assertSame( 0, $this->activity->count_for_post( $post ) );
	}

	/**
	 * `can_transition()` agrees with `transition()` and writes nothing.
	 *
	 * @return void
	 */
	public function test_can_transition_is_side_effect_free() {
		$author = $this->make_user( 'author' );
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $author, 'review' );

		$this->assertTrue( $this->workflow->can_transition( $post, 'review', 'approved', $editor ) );
		$this->assertFalse( $this->workflow->can_transition( $post, 'review', 'approved', $author ) );
		$this->assertFalse( $this->workflow->can_transition( $post, 'review', 'published', $editor ) );

		$this->assertSame( 'review', $this->posts->get_status( $post ) );
		$this->assertSame( 0, $this->activity->count_for_post( $post ) );
		$this->assertSame( array(), $this->fired );
	}

	/**
	 * `get_workflow()` returns the D9 shape with per-user transitions and
	 * capabilities.
	 *
	 * @return void
	 */
	public function test_get_workflow_shape() {
		$author   = $this->make_user( 'author' );
		$editor   = $this->make_user( 'editor' );
		$reviewer = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'John',
			)
		);
		$post     = $this->make_post( $author, 'review' );

		$this->posts->set_reviewer_id( $post, $reviewer );
		$this->posts->set_due_date( $post, '2026-09-20' );

		wp_set_current_user( $editor );
		$state = $this->workflow->get_workflow( $post );

		$this->assertSame(
			array( 'post_id', 'post_title', 'post_type', 'post_status', 'edit_link', 'status', 'status_label', 'status_is_unknown', 'reviewer', 'due_date', 'ai_origin', 'available_transitions', 'blocked_transitions', 'capabilities', 'self_approval_blocked', 'attestation' ),
			array_keys( $state )
		);
		$this->assertSame( $post, $state['post_id'] );
		$this->assertSame( 'draft', $state['post_status'], 'Native post status stays separate.' );
		$this->assertSame( 'review', $state['status'] );
		$this->assertSame( 'Review', $state['status_label'] );
		$this->assertSame( '2026-09-20', $state['due_date'] );
		$this->assertStringContainsString( 'post=' . $post, $state['edit_link'] );
		$this->assertSame( $reviewer, $state['reviewer']['id'] );
		$this->assertSame( 'John', $state['reviewer']['name'] );
		$this->assertArrayNotHasKey( 'email', $state['reviewer'] );
		$this->assertSame( array( 'approved', 'needs_changes' ), array_column( $state['available_transitions'], 'slug' ) );
		$this->assertSame( array( false, true ), array_column( $state['available_transitions'], 'is_rollback' ) );
		$this->assertSame( array(), $state['blocked_transitions'] );
		$this->assertSame(
			array(
				'can_change_status'   => true,
				'can_assign_reviewer' => true,
				'can_set_due_date'    => true,
				'can_comment'         => true,
				'can_view_activity'   => true,
			),
			$state['capabilities']
		);

		$as_author = $this->workflow->get_workflow( $post, $author );
		$this->assertSame( array(), $as_author['available_transitions'] );
		$this->assertFalse( $as_author['capabilities']['can_change_status'] );
		$this->assertFalse( $as_author['capabilities']['can_assign_reviewer'] );
		$this->assertTrue( $as_author['capabilities']['can_comment'] );

		$this->posts->set_reviewer_id( $post, 0 );
		$this->assertNull( $this->workflow->get_workflow( $post, $editor )['reviewer'] );
	}

	/**
	 * The available-transitions filter can relabel and remove but not widen.
	 *
	 * @return void
	 */
	public function test_available_transitions_filter_cannot_widen() {
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $editor, 'review' );

		add_filter(
			'sit_cwm_available_transitions',
			static function ( $transitions ) {
				$transitions[0]['label'] = 'Approve';
				unset( $transitions[1] );
				$transitions[] = array(
					'slug'  => 'published',
					'label' => 'Publish',
				);
				return $transitions;
			}
		);

		$available = $this->workflow->get_available_transitions( $post, $editor );

		$this->assertSame( array( 'approved' ), array_column( $available, 'slug' ) );
		$this->assertSame( 'Approve', $available[0]['label'] );
		$this->assertFalse( $this->workflow->can_transition( $post, 'review', 'published', $editor ) );
	}

	/**
	 * The container builds the manager.
	 *
	 * @return void
	 */
	public function test_container_wires_workflow_manager() {
		$plugin = new Plugin( new Container() );
		$plugin->boot();

		$this->assertInstanceOf( WorkflowManager::class, $plugin->container()->get( 'workflow_manager' ) );
	}

	/**
	 * A refused self-approval returns its own 403 and changes nothing (E16).
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function test_self_approval_returns_its_own_error() {
		( new Settings() )->update( array( 'prevent_self_approval' => true ) );

		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $editor, 'review' );

		$result = $this->workflow->transition( $post, 'review', 'approved', $editor );

		$this->assert_error( $result, 'sit_cwm_self_approval', 403 );
		$this->assertSame( 'review', $this->posts->get_status( $post ) );
		$this->assertSame( array(), $this->fired );

		// A user lacking the approve capability still gets the generic error.
		$author = $this->make_user( 'author' );
		$own    = $this->make_post( $author, 'review' );

		$this->assert_error( $this->workflow->transition( $own, 'review', 'approved', $author ), 'sit_cwm_forbidden', 403 );
	}

	/**
	 * While the rule is on, the author cannot be assigned as reviewer of their
	 * own post; someone else still can.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function test_author_cannot_be_assigned_as_reviewer_of_own_post_when_prevented() {
		( new Settings() )->update( array( 'prevent_self_approval' => true ) );

		$admin  = $this->make_user( 'administrator' );
		$editor = $this->make_user( 'editor' );
		$other  = $this->make_user( 'editor' );
		$post   = $this->make_post( $editor );

		$result = $this->workflow->assign_reviewer( $post, $editor, $admin );

		$this->assert_error( $result, 'sit_cwm_invalid_user', 400 );
		$this->assertSame( 'The author can\'t review their own content while self-approval is prevented.', $result->get_error_message() );
		$this->assertSame( 0, $this->posts->get_reviewer_id( $post ) );
		$this->assertTrue( $this->workflow->assign_reviewer( $post, $other, $admin ) );
	}

	/**
	 * Turning the rule on keeps an existing self-assignment; that reviewer
	 * just cannot approve.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function test_existing_self_assignment_is_kept_when_setting_turns_on() {
		$admin  = $this->make_user( 'administrator' );
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $editor, 'review' );

		$this->assertTrue( $this->workflow->assign_reviewer( $post, $editor, $admin ) );

		( new Settings() )->update( array( 'prevent_self_approval' => true ) );

		$this->assertSame( $editor, $this->posts->get_reviewer_id( $post ) );
		$this->assertTrue( $this->workflow->assign_reviewer( $post, $editor, $admin ), 'Re-assigning the same reviewer stays a no-op.' );
		$this->assertFalse( $this->workflow->can_transition( $post, 'review', 'approved', $editor ) );
	}

	/**
	 * `self_approval_blocked` is true only when the rule is the reason
	 * Approve is not offered.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function test_self_approval_blocked_hint_only_when_rule_is_the_reason() {
		( new Settings() )->update( array( 'prevent_self_approval' => true ) );

		$editor   = $this->make_user( 'editor' );
		$reviewer = $this->make_user( 'editor' );
		$author   = $this->make_user( 'author' );
		$post     = $this->make_post( $editor, 'review' );
		$draft    = $this->make_post( $editor );
		$authored = $this->make_post( $author, 'review' );

		$this->assertTrue( $this->workflow->get_workflow( $post, $editor )['self_approval_blocked'] );
		$this->assertNotContains( 'approved', array_column( $this->workflow->get_workflow( $post, $editor )['available_transitions'], 'slug' ) );
		$this->assertFalse( $this->workflow->get_workflow( $draft, $editor )['self_approval_blocked'], 'Approved is not a legal next step.' );
		$this->assertFalse( $this->workflow->get_workflow( $authored, $author )['self_approval_blocked'], 'Lacks the approve capability anyway.' );
		$this->assertFalse( $this->workflow->get_workflow( $post, $reviewer )['self_approval_blocked'], 'Not the author.' );

		( new Settings() )->update( array( 'prevent_self_approval' => false ) );

		$this->assertFalse( $this->workflow->get_workflow( $post, $editor )['self_approval_blocked'], 'Setting off.' );
	}

	/**
	 * Vetoes `approved` with a reason; leaves other targets alone.
	 *
	 * @return void
	 */
	private function veto_approval_with_error() {
		add_filter(
			'sit_cwm_can_transition',
			static function ( $allowed, $post_id, $from, $to ) {
				return 'approved' === $to ? new WP_Error( 'checklist_incomplete', 'The checklist is not complete.' ) : $allowed;
			},
			10,
			4
		);
	}

	/**
	 * Asserts a WP_Error with a code and HTTP status.
	 *
	 * @param mixed  $result  Result to check.
	 * @param string $code    Expected error code.
	 * @param int    $status  Expected HTTP status.
	 * @param string $message Optional failure message.
	 * @return void
	 */
	private function assert_error( $result, string $code, int $status, string $message = '' ) {
		$this->assertInstanceOf( WP_Error::class, $result, $message );
		$this->assertSame( $code, $result->get_error_code(), $message );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data(), $message );
	}

	/**
	 * Declaring an AI origin writes it, logs one entry and fires the action
	 * once; declaring the same value again is a no-op (F9).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_set_ai_origin_writes_logs_and_fires() {
		$post   = $this->make_post( $this->make_user( 'author' ) );
		$editor = $this->make_user( 'editor' );
		$fired  = array();
		add_action(
			'sit_cwm_ai_origin_changed',
			static function () use ( &$fired ) {
				$fired[] = func_get_args();
			},
			10,
			5
		);

		$this->assertTrue( $this->workflow->set_ai_origin( $post, 'ai_assisted', $editor ) );
		$this->assertSame( 'ai_assisted', $this->posts->get_ai_origin( $post ) );
		$this->assertSame( array( array( $post, 'ai_assisted', '', $editor, 'workflow' ) ), $fired );
		$this->assertSame( 1, $this->activity->count_for_post( $post ) );

		$entry = $this->activity->get_for_post( $post )[0];
		$this->assertSame( array( 'ai_origin_changed', null, 'ai_assisted', $editor ), array( $entry->get_action(), $entry->get_old_value(), $entry->get_new_value(), $entry->get_user_id() ) );

		$this->assertTrue( $this->workflow->set_ai_origin( $post, 'ai_assisted', $editor ), 'Same value: no-op.' );
		$this->assertSame( 1, $this->activity->count_for_post( $post ) );
		$this->assertCount( 1, $fired );

		$this->assertTrue( $this->workflow->set_ai_origin( $post, 'human', $editor ) );
		$this->assertSame( array( $post, 'human', 'ai_assisted', $editor, 'workflow' ), $fired[1] );
		$this->assertSame( 2, $this->activity->count_for_post( $post ) );
	}

	/**
	 * Invalid values, "Not declared", unauthorized users and unmanaged posts
	 * are refused, and nothing is written, logged or fired.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_set_ai_origin_errors() {
		// Published, so the subscriber can read it and is refused for lack of capability.
		$post        = self::factory()->post->create( array( 'post_author' => $this->make_user( 'author' ) ) );
		$editor      = $this->make_user( 'editor' );
		$this->fired = array();

		$this->assert_error( $this->workflow->set_ai_origin( $post, '', $editor ), 'sit_cwm_invalid_ai_origin', 400, 'A declaration cannot be withdrawn.' );
		$this->assert_error( $this->workflow->set_ai_origin( $post, 'robot', $editor ), 'sit_cwm_invalid_ai_origin', 400 );
		$this->assert_error( $this->workflow->set_ai_origin( $post, 'Human', $editor ), 'sit_cwm_invalid_ai_origin', 400 );
		$this->assert_error( $this->workflow->set_ai_origin( $post, 'human', $this->make_user( 'subscriber' ) ), 'sit_cwm_forbidden', 403 );
		$this->assert_error( $this->workflow->set_ai_origin( PHP_INT_MAX, 'human', $this->make_user( 'administrator' ) ), 'sit_cwm_not_managed', 404 );
		$this->assert_error( $this->workflow->set_ai_origin( $post, 'human', 0 ), 'sit_cwm_not_managed', 404, 'Logged out.' );

		$this->assertSame( '', $this->posts->get_ai_origin( $post ) );
		$this->assertSame( 0, $this->activity->count_for_post( $post, array( 'action' => 'ai_origin_changed' ) ) );
		$this->assertSame( array(), $this->fired );
	}

	/**
	 * An unknown route is recorded as `workflow`; a known one is kept.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_invalid_via_falls_back_to_workflow() {
		$post   = $this->make_post( $this->make_user( 'author' ) );
		$editor = $this->make_user( 'editor' );

		$this->workflow->set_ai_origin( $post, 'human', $editor, 'hacker' );
		$this->assertSame( array( 'via' => 'workflow' ), $this->activity->get_for_post( $post )[0]->get_context() );

		$this->workflow->set_ai_origin( $post, 'ai_generated', $editor, 'post_api' );
		$this->assertSame( array( 'via' => 'post_api' ), $this->activity->get_for_post( $post )[0]->get_context() );
	}

	/**
	 * An approval row names the content that was approved.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_approval_records_content_hash_and_revision() {
		$editor   = $this->make_user( 'editor' );
		$post     = $this->make_post( $this->make_user( 'author' ), 'review' );
		$revision = _wp_put_post_revision( get_post( $post ) );
		$hash     = $this->posts->content_fingerprint( $post );

		$this->assertTrue( $this->workflow->transition( $post, 'review', 'approved', $editor ) );

		$context = $this->activity->latest_for_post( $post, 'status_changed', 'approved' )->get_context();

		$this->assertSame( $hash, $context['content_hash'] );
		$this->assertSame( $revision, $context['revision_id'] );
	}

	/**
	 * With revisions off, the approval still records the hash.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_approval_without_a_revision_omits_revision_id() {
		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $this->make_user( 'author' ), 'review' );

		$this->assertTrue( $this->workflow->transition( $post, 'review', 'approved', $editor ) );

		$context = $this->activity->latest_for_post( $post, 'status_changed', 'approved' )->get_context();

		$this->assertArrayHasKey( 'content_hash', $context );
		$this->assertArrayNotHasKey( 'revision_id', $context );
	}

	/**
	 * Only an approval records a hash.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_other_transitions_record_no_hash() {
		$author = $this->make_user( 'author' );
		$post   = $this->make_post( $author, 'writing' );

		$this->assertTrue( $this->workflow->transition( $post, 'writing', 'review', $author ) );

		$this->assertArrayNotHasKey( 'content_hash', $this->activity->latest_for_post( $post, 'status_changed', 'review' )->get_context() );
	}

	/**
	 * With attestation required, approving needs boolean `attested` true, and
	 * the attested approval stores the statement in its activity row (F10).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_approval_requires_attestation_when_on() {
		( new Settings() )->update( array( 'require_attestation' => true ) );

		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $this->make_user( 'author' ), 'review' );

		$this->assert_error( $this->workflow->transition( $post, 'review', 'approved', $editor ), 'sit_cwm_attestation_required', 422 );
		$this->assert_error( $this->workflow->transition( $post, 'review', 'approved', $editor, array( 'attested' => 'true' ) ), 'sit_cwm_attestation_required', 422 );
		$this->assertFalse( $this->workflow->can_transition( $post, 'review', 'approved', $editor ) );
		$this->assertTrue( $this->workflow->can_transition( $post, 'review', 'approved', $editor, array( 'attested' => true ) ) );
		$this->assertSame( 0, $this->activity->count_for_post( $post ) );

		$this->assertTrue( $this->workflow->transition( $post, 'review', 'approved', $editor, array( 'attested' => true ) ) );

		$context = $this->activity->get_for_post( $post )[0]->get_context();
		$this->assertSame( '1', $context['attested'] );
		$this->assertSame( 'I confirm I have reviewed this content and approve it for publication.', $context['attestation'] );
	}

	/**
	 * Other targets need no attestation, and a user who may not approve gets
	 * 403, not 422 (F10).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_other_targets_and_unauthorised_users_are_not_asked_to_attest() {
		( new Settings() )->update( array( 'require_attestation' => true ) );

		$author = $this->make_user( 'author' );
		$post   = $this->make_post( $author, 'review' );

		$this->assertTrue( $this->workflow->transition( $post, 'review', 'needs_changes', $this->make_user( 'editor' ) ) );
		$this->assertSame( array(), $this->activity->get_for_post( $post )[0]->get_context() );

		$this->posts->set_status( $post, 'review' );

		$this->assert_error( $this->workflow->transition( $post, 'review', 'approved', $author ), 'sit_cwm_forbidden', 403 );
	}

	/**
	 * An attestation given when none is required is still recorded (F10).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_voluntary_attestation_is_recorded_when_not_required() {
		$post = $this->make_post( $this->make_user( 'author' ), 'review' );

		$this->assertTrue( $this->workflow->transition( $post, 'review', 'approved', $this->make_user( 'editor' ), array( 'attested' => true ) ) );
		$this->assertSame( '1', $this->activity->get_for_post( $post )[0]->get_context()['attested'] );
	}

	/**
	 * The workflow payload carries the attestation hint (F10), and a manager
	 * built without the service never asks for it.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function test_payload_exposes_attestation_hint() {
		( new Settings() )->update( array( 'require_attestation' => true ) );

		$editor = $this->make_user( 'editor' );
		$post   = $this->make_post( $this->make_user( 'author' ), 'review' );

		$this->assertSame(
			array(
				'required'  => true,
				'statement' => 'I confirm I have reviewed this content and approve it for publication.',
			),
			$this->workflow->get_workflow( $post, $editor )['attestation']
		);

		$settings = new Settings();
		$statuses = new StatusManager();
		$bare     = new WorkflowManager( $statuses, new TransitionManager( $statuses ), new PermissionManager( $this->posts, $settings ), $this->posts, $this->activity );

		$this->assertSame(
			array(
				'required'  => false,
				'statement' => '',
			),
			$bare->get_workflow( $post, $editor )['attestation']
		);
		$this->assertTrue( $bare->transition( $post, 'review', 'approved', $editor ) );
	}

	/**
	 * Creates a user with a role.
	 *
	 * @param string $role Role slug.
	 * @return int User id.
	 */
	private function make_user( string $role ): int {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * Creates a draft post, optionally at a workflow status.
	 *
	 * @param int    $author_id Author user id.
	 * @param string $status    Workflow status; empty leaves the default.
	 * @return int Post id.
	 */
	private function make_post( int $author_id, string $status = '' ): int {
		$post = self::factory()->post->create(
			array(
				'post_author' => $author_id,
				'post_status' => 'draft',
			)
		);

		if ( '' !== $status ) {
			$this->posts->set_status( $post, $status );
		}

		return $post;
	}
}
