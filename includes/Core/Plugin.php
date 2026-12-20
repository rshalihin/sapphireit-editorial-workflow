<?php
/**
 * Plugin composition root.
 *
 * @package Sit_Cwm
 * @since   1.0.0
 */

namespace Sit_Cwm\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Sit_Cwm\Activity\ActivityLogger;
use Sit_Cwm\Admin\ActivityExport;
use Sit_Cwm\Admin\AdminFooter;
use Sit_Cwm\Admin\AdminShell;
use Sit_Cwm\Admin\Dashboard;
use Sit_Cwm\Admin\GettingStartedPage;
use Sit_Cwm\Admin\GovernanceReportPage;
use Sit_Cwm\Admin\PluginActionLinks;
use Sit_Cwm\Admin\Promotions;
use Sit_Cwm\Admin\ReviewNotice;
use Sit_Cwm\Admin\Settings as SettingsPage;
use Sit_Cwm\Audit\ActivityExporter;
use Sit_Cwm\Content\PostMeta;
use Sit_Cwm\Content\PostRepository;
use Sit_Cwm\Core\Interfaces\Bootable;
use Sit_Cwm\Disclosure\DisclosureBlock;
use Sit_Cwm\Disclosure\DisclosureShortcode;
use Sit_Cwm\Disclosure\ReviewDisclosure;
use Sit_Cwm\Editor\ClassicMetaBox;
use Sit_Cwm\Editor\SidebarAssets;
use Sit_Cwm\Governance\AiOriginStamper;
use Sit_Cwm\Governance\Attestation;
use Sit_Cwm\Governance\GovernanceReport;
use Sit_Cwm\Notifications\Deduplicator;
use Sit_Cwm\Notifications\MessageBuilder;
use Sit_Cwm\Notifications\Notifier;
use Sit_Cwm\Notifications\RecipientResolver;
use Sit_Cwm\Publishing\GateLedger;
use Sit_Cwm\Publishing\GateRecorder;
use Sit_Cwm\Publishing\Layers\RestLayer;
use Sit_Cwm\Publishing\Layers\SaveLayer;
use Sit_Cwm\Publishing\Layers\ScheduleLayer;
use Sit_Cwm\Content\ContentChangeLogger;
use Sit_Cwm\Publishing\PublicationLogger;
use Sit_Cwm\Publishing\PublishGate;
use Sit_Cwm\Publishing\RefusalNotices;
use Sit_Cwm\REST\ActivityController;
use Sit_Cwm\REST\AiOriginField;
use Sit_Cwm\REST\ActivityFormatter;
use Sit_Cwm\REST\BatchController;
use Sit_Cwm\REST\PostsController;
use Sit_Cwm\REST\ReportsController;
use Sit_Cwm\REST\UserController;
use Sit_Cwm\REST\UserSummaries;
use Sit_Cwm\REST\WorkflowController;
use Sit_Cwm\Workflow\BulkProcessor;
use Sit_Cwm\Workflow\Capabilities;
use Sit_Cwm\Workflow\PermissionManager;
use Sit_Cwm\Workflow\StatusManager;
use Sit_Cwm\Workflow\TransitionManager;
use Sit_Cwm\Workflow\WorkflowManager;

/**
 * Wires services into the container and registers them at the right time.
 *
 * @since 1.0.0
 * @api
 */
final class Plugin {

	/**
	 * Service ids grouped by the phase at which `Bootable::register()` runs.
	 *
	 * - `core`:  at boot (`plugins_loaded`) on every request. Services hook
	 *            `init` themselves for meta, capability and status registration.
	 * - `admin`: at boot, only when `is_admin()`. Services hook `admin_menu`,
	 *            `admin_enqueue_scripts` and `enqueue_block_editor_assets`.
	 * - `rest`:  on `rest_api_init` (priority 5), so controllers are never built
	 *            on non-REST requests.
	 *
	 * Ids without a registered factory are skipped, so an id may be listed here
	 * before its class lands. Services that are not `Bootable` are skipped too.
	 *
	 * @since 1.0.0
	 * @internal
	 * @var array<string, string[]>
	 */
	const BOOT_PHASES = array(
		'core'  => array(
			'status_manager',
			'transition_manager',
			'permission_manager',
			'post_meta',
			'post_repository',
			'activity_logger',
			'workflow_manager',
			'publish_gate.recorder',
			'publish_gate.notices',
			'publication_logger',
			'content_change_logger',
			'publish_gate.layer.save',
			'publish_gate.layer.rest',
			'publish_gate.layer.schedule',
			'notifications',
			'governance.ai_stamper',
			'disclosure.shortcode',
			'disclosure.block',
			'admin.review_notice',
		),
		'admin' => array(
			'admin.shell',
			'admin.dashboard',
			'admin.settings',
			'admin.footer',
			'admin.action_links',
			'editor.sidebar',
			'editor.classic',
			'admin.export',
			'admin.getting_started',
			'admin.report',
			'admin.promotions',
		),
		'rest'  => array(
			'rest.workflow',
			'rest.activity',
			'rest.users',
			'rest.posts',
			'rest.batch',
			'rest.ai_origin_field',
			'rest.reports',
		),
	);

	/**
	 * The booted plugin, or null before `boot()` runs.
	 *
	 * @since 1.2.0
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Service container.
	 *
	 * @since 1.0.0
	 * @var Container
	 */
	private $container;

	/**
	 * Whether `boot()` has already run.
	 *
	 * @since 1.0.0
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Constructor. Does not touch WordPress.
	 *
	 * @since 1.0.0
	 * @internal
	 *
	 * @param Container $container Service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Registers services and attaches plugin-level hooks. Runs once.
	 *
	 * @since 1.0.0
	 * @internal
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted   = true;
		self::$instance = $this;

		$this->register_services();

		// No load_plugin_textdomain(): WordPress.org translations load just in time (WP 4.6+).
		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade_database' ), 20 );
		add_action( 'plugins_loaded', array( Capabilities::class, 'maybe_upgrade' ), 20 );
		add_action( 'rest_api_init', array( $this, 'register_rest_services' ), 5 );

		// Priority 11: after core creates the new site's tables at 10.
		add_action( 'wp_initialize_site', array( Activator::class, 'initialize_site' ), 11 );

		$this->register_phase( 'core' );

		if ( is_admin() ) {
			$this->register_phase( 'admin' );
		}

		/**
		 * Fires once Free has registered its services and booted its core
		 * (and, in wp-admin, admin) components. Add-ons fetch services from
		 * `$plugin->container()` here instead of instantiating their own.
		 *
		 * @since 1.2.0
		 *
		 * @param Plugin $plugin The booted plugin.
		 */
		do_action( 'sit_cwm_loaded', $this );
	}

	/**
	 * Returns the booted plugin.
	 *
	 * @since 1.2.0
	 * @api
	 *
	 * @return Plugin|null Null before the plugin has booted (plugins_loaded, priority 10).
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Returns the service container.
	 *
	 * @since 1.0.0
	 * @api
	 *
	 * @return Container
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Runs the database schema upgrade check, once the `database` service
	 * exists (step 04).
	 *
	 * @since 1.0.0
	 * @internal
	 *
	 * @return void
	 */
	public function maybe_upgrade_database(): void {
		if ( $this->container->has( 'database' ) ) {
			$this->container->get( 'database' )->maybe_upgrade();
		}
	}

	/**
	 * Registers the REST controllers.
	 *
	 * @since 1.0.0
	 * @internal
	 *
	 * @return void
	 */
	public function register_rest_services(): void {
		$this->register_phase( 'rest' );
	}

	/**
	 * Registers service factories in the container.
	 *
	 * Each later build step adds its entry here, keyed by the ids in
	 * `BOOT_PHASES` (plus non-bootable helpers such as `database` and
	 * `settings`), as a closure receiving the container:
	 *
	 *     $this->container->set(
	 *         'status_manager',
	 *         static function ( Container $c ) {
	 *             return new StatusManager();
	 *         }
	 *     );
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function register_services(): void {
		$this->container->set(
			'database',
			static function () {
				return new Database();
			}
		);

		$this->container->set(
			'settings',
			static function () {
				return new Settings();
			}
		);

		$this->container->set(
			'status_manager',
			static function () {
				return new StatusManager();
			}
		);

		$this->container->set(
			'transition_manager',
			static function ( Container $c ) {
				return new TransitionManager( $c->get( 'status_manager' ) );
			}
		);

		$this->container->set(
			'permission_manager',
			static function ( Container $c ) {
				return new PermissionManager( $c->get( 'post_repository' ), $c->get( 'settings' ) );
			}
		);

		$this->container->set(
			'post_repository',
			static function ( Container $c ) {
				return new PostRepository( $c->get( 'status_manager' ), $c->get( 'settings' ), $c->get( 'activity_logger' ) );
			}
		);

		$this->container->set(
			'activity_logger',
			static function ( Container $c ) {
				return new ActivityLogger( $c->get( 'database' ) );
			}
		);

		$this->container->set(
			'workflow_manager',
			static function ( Container $c ) {
				return new WorkflowManager(
					$c->get( 'status_manager' ),
					$c->get( 'transition_manager' ),
					$c->get( 'permission_manager' ),
					$c->get( 'post_repository' ),
					$c->get( 'activity_logger' ),
					$c->get( 'attestation' )
				);
			}
		);

		$this->container->set(
			'attestation',
			static function ( Container $c ) {
				return new Attestation( $c->get( 'settings' ) );
			}
		);

		$this->container->set(
			'publication_logger',
			static function ( Container $c ) {
				return new PublicationLogger( $c->get( 'activity_logger' ), $c->get( 'post_repository' ), $c->get( 'settings' ), $c->get( 'publish_gate' ) );
			}
		);

		$this->container->set(
			'content_change_logger',
			static function ( Container $c ) {
				return new ContentChangeLogger( $c->get( 'post_repository' ), $c->get( 'activity_logger' ) );
			}
		);

		$this->container->set(
			'publish_gate',
			static function ( Container $c ) {
				return new PublishGate( $c->get( 'settings' ), $c->get( 'post_repository' ), $c->get( 'permission_manager' ) );
			}
		);

		$this->container->set(
			'publish_gate.ledger',
			static function () {
				return new GateLedger();
			}
		);

		$this->container->set(
			'publish_gate.notices',
			static function () {
				return new RefusalNotices();
			}
		);

		$this->container->set(
			'publish_gate.recorder',
			static function ( Container $c ) {
				return new GateRecorder( $c->get( 'activity_logger' ), $c->get( 'publish_gate.ledger' ), $c->get( 'publish_gate.notices' ) );
			}
		);

		$this->container->set(
			'publish_gate.layer.save',
			static function ( Container $c ) {
				return new SaveLayer( $c->get( 'publish_gate' ), $c->get( 'publish_gate.ledger' ), $c->get( 'publish_gate.recorder' ) );
			}
		);

		$this->container->set(
			'publish_gate.layer.rest',
			static function ( Container $c ) {
				return new RestLayer( $c->get( 'publish_gate' ), $c->get( 'publish_gate.ledger' ), $c->get( 'publish_gate.recorder' ), $c->get( 'settings' ) );
			}
		);

		$this->container->set(
			'publish_gate.layer.schedule',
			static function ( Container $c ) {
				return new ScheduleLayer( $c->get( 'publish_gate' ), $c->get( 'publish_gate.ledger' ), $c->get( 'publish_gate.recorder' ), $c->get( 'permission_manager' ), $c->get( 'settings' ) );
			}
		);

		$this->container->set(
			'notifications.recipients',
			static function ( Container $c ) {
				return new RecipientResolver( $c->get( 'post_repository' ), $c->get( 'permission_manager' ) );
			}
		);

		$this->container->set(
			'notifications.messages',
			static function ( Container $c ) {
				return new MessageBuilder( $c->get( 'permission_manager' ) );
			}
		);

		$this->container->set(
			'notifications.dedup',
			static function () {
				return new Deduplicator();
			}
		);

		$this->container->set(
			'notifications',
			static function ( Container $c ) {
				return new Notifier( $c->get( 'settings' ), $c->get( 'notifications.recipients' ), $c->get( 'notifications.messages' ), $c->get( 'notifications.dedup' ) );
			}
		);

		$this->container->set(
			'governance.ai_stamper',
			static function ( Container $c ) {
				return new AiOriginStamper( $c->get( 'post_repository' ), $c->get( 'settings' ), $c->get( 'activity_logger' ) );
			}
		);

		$this->container->set(
			'disclosure',
			static function ( Container $c ) {
				return new ReviewDisclosure( $c->get( 'settings' ), $c->get( 'post_repository' ), $c->get( 'activity_logger' ) );
			}
		);

		$this->container->set(
			'disclosure.shortcode',
			static function ( Container $c ) {
				return new DisclosureShortcode( $c->get( 'disclosure' ) );
			}
		);

		$this->container->set(
			'disclosure.block',
			static function ( Container $c ) {
				return new DisclosureBlock( $c->get( 'disclosure' ), $c->get( 'assets' ), $c->get( 'settings' ) );
			}
		);

		$this->container->set(
			'bulk_processor',
			static function ( Container $c ) {
				return new BulkProcessor( $c->get( 'workflow_manager' ) );
			}
		);

		$this->container->set(
			'rest.workflow',
			static function ( Container $c ) {
				return new WorkflowController(
					$c->get( 'workflow_manager' ),
					$c->get( 'permission_manager' ),
					$c->get( 'status_manager' ),
					$c->get( 'transition_manager' ),
					$c->get( 'post_repository' ),
					$c->get( 'publish_gate' )
				);
			}
		);

		$this->container->set(
			'user_summaries',
			static function () {
				return new UserSummaries();
			}
		);

		$this->container->set(
			'activity_formatter',
			static function ( Container $c ) {
				return new ActivityFormatter( $c->get( 'status_manager' ) );
			}
		);

		$this->container->set(
			'rest.activity',
			static function ( Container $c ) {
				return new ActivityController(
					$c->get( 'workflow_manager' ),
					$c->get( 'permission_manager' ),
					$c->get( 'post_repository' ),
					$c->get( 'activity_logger' ),
					$c->get( 'activity_formatter' ),
					$c->get( 'user_summaries' )
				);
			}
		);

		$this->container->set(
			'rest.users',
			static function ( Container $c ) {
				return new UserController(
					$c->get( 'permission_manager' ),
					$c->get( 'post_repository' ),
					$c->get( 'user_summaries' )
				);
			}
		);

		$this->container->set(
			'rest.posts',
			static function ( Container $c ) {
				return new PostsController(
					$c->get( 'workflow_manager' ),
					$c->get( 'permission_manager' ),
					$c->get( 'status_manager' ),
					$c->get( 'post_repository' ),
					$c->get( 'activity_logger' ),
					$c->get( 'activity_formatter' ),
					$c->get( 'user_summaries' ),
					$c->get( 'settings' )
				);
			}
		);

		$this->container->set(
			'rest.batch',
			static function ( Container $c ) {
				return new BatchController(
					$c->get( 'bulk_processor' ),
					$c->get( 'permission_manager' ),
					$c->get( 'status_manager' ),
					$c->get( 'post_repository' )
				);
			}
		);

		$this->container->set(
			'rest.ai_origin_field',
			static function ( Container $c ) {
				return new AiOriginField( $c->get( 'workflow_manager' ), $c->get( 'post_repository' ), $c->get( 'settings' ) );
			}
		);

		$this->container->set(
			'governance_report',
			static function ( Container $c ) {
				return new GovernanceReport( $c->get( 'activity_logger' ), $c->get( 'post_repository' ), $c->get( 'settings' ) );
			}
		);

		$this->container->set(
			'rest.reports',
			static function ( Container $c ) {
				return new ReportsController( $c->get( 'permission_manager' ), $c->get( 'post_repository' ), $c->get( 'governance_report' ) );
			}
		);

		$this->container->set(
			'assets',
			static function ( Container $c ) {
				return new Assets(
					$c->get( 'status_manager' ),
					$c->get( 'permission_manager' ),
					SIT_CWM_PLUGIN_DIR . 'assets/build/',
					SIT_CWM_PLUGIN_URL . 'assets/build/',
					SIT_CWM_PLUGIN_DIR . 'languages',
					$c->get( 'settings' ),
					$c->get( 'attestation' )
				);
			}
		);

		$this->container->set(
			'editor.sidebar',
			static function ( Container $c ) {
				return new SidebarAssets( $c->get( 'assets' ), $c->get( 'permission_manager' ) );
			}
		);

		$this->container->set(
			'editor.classic',
			static function ( Container $c ) {
				return new ClassicMetaBox( $c->get( 'assets' ), $c->get( 'permission_manager' ), $c->get( 'settings' ) );
			}
		);

		$this->container->set(
			'admin.dashboard',
			static function ( Container $c ) {
				return new Dashboard( $c->get( 'assets' ), $c->get( 'permission_manager' ), $c->get( 'admin.export' ), $c->get( 'admin.shell' ), $c->get( 'admin.promotions' ) );
			}
		);

		$this->container->set(
			'activity_exporter',
			static function ( Container $c ) {
				return new ActivityExporter( $c->get( 'activity_logger' ), $c->get( 'activity_formatter' ), $c->get( 'user_summaries' ) );
			}
		);

		$this->container->set(
			'admin.export',
			static function ( Container $c ) {
				return new ActivityExport( $c->get( 'permission_manager' ), $c->get( 'activity_exporter' ) );
			}
		);

		$this->container->set(
			'admin.settings',
			static function ( Container $c ) {
				return new SettingsPage( $c->get( 'settings' ), $c->get( 'permission_manager' ), $c->get( 'admin.shell' ), $c->get( 'admin.promotions' ) );
			}
		);

		$this->container->set(
			'admin.footer',
			static function ( Container $c ) {
				return new AdminFooter( $c->get( 'admin.shell' ) );
			}
		);

		$this->container->set(
			'admin.shell',
			static function ( Container $c ) {
				return new AdminShell( $c->get( 'assets' ), $c->get( 'admin.promotions' ) );
			}
		);

		// The only promotion code (roadmap §4.5). Its offer notice gives way to the review request.
		$this->container->set(
			'admin.promotions',
			static function ( Container $c ) {
				return new Promotions( $c->get( 'permission_manager' ), $c->get( 'admin.review_notice' ) );
			}
		);

		// Boots in `core`, not `admin`: it counts approvals, which arrive over REST.
		$this->container->set(
			'admin.review_notice',
			static function ( Container $c ) {
				return new ReviewNotice( $c->get( 'permission_manager' ) );
			}
		);

		// The frozen name add-ons use; `admin.shell` stays the internal one.
		$this->container->set(
			'admin_shell',
			static function ( Container $c ) {
				return $c->get( 'admin.shell' );
			}
		);

		$this->container->set(
			'admin.getting_started',
			static function ( Container $c ) {
				return new GettingStartedPage( $c->get( 'admin.shell' ), $c->get( 'permission_manager' ), $c->get( 'settings' ), $c->get( 'status_manager' ) );
			}
		);

		$this->container->set(
			'admin.report',
			static function ( Container $c ) {
				return new GovernanceReportPage( $c->get( 'assets' ), $c->get( 'permission_manager' ), $c->get( 'admin.export' ), $c->get( 'admin.shell' ), $c->get( 'admin.promotions' ) );
			}
		);

		$this->container->set(
			'admin.action_links',
			static function ( Container $c ) {
				return new PluginActionLinks( $c->get( 'permission_manager' ), $c->get( 'admin.promotions' ) );
			}
		);

		$this->container->set(
			'post_meta',
			static function ( Container $c ) {
				return new PostMeta(
					$c->get( 'status_manager' ),
					$c->get( 'permission_manager' ),
					$c->get( 'post_repository' ),
					$c->get( 'settings' )
				);
			}
		);
	}

	/**
	 * Calls `register()` on every bootable service in a phase.
	 *
	 * @since 1.0.0
	 *
	 * @param string $phase Key of `BOOT_PHASES`.
	 * @return void
	 */
	private function register_phase( string $phase ): void {
		foreach ( self::BOOT_PHASES[ $phase ] as $id ) {
			if ( ! $this->container->has( $id ) ) {
				continue;
			}

			$service = $this->container->get( $id );

			if ( $service instanceof Bootable ) {
				$service->register();
			}
		}
	}
}
