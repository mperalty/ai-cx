<?php

namespace AICX;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin orchestrator.
 *
 * Instantiates core components and wires them into WordPress hooks.
 */
class Plugin {

	private static ?Plugin $instance = null;

	private Schema $schema;
	private Migrator $migrator;
	private Repository $repository;
	private Retriever $retriever;
	private Usage_Logger $usage_logger;
	private Review_Engine $review_engine;
	private REST_Controller $rest_controller;
	private Admin $admin;

	/**
	 * Get the singleton plugin instance.
	 *
	 * Returns null if the plugin has not finished initializing.
	 * This method is intended for internal use by the public PHP API
	 * functions in functions.php.
	 *
	 * @internal
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Initialize the plugin.
	 */
	public function init(): void {
		$this->load_textdomain();
		$this->load_functions();
		$this->run_migrations();
		$this->instantiate_components();
		$this->register_hooks();
		$this->maybe_load_abilities();
		$this->maybe_load_cli();

		self::$instance = $this;
	}

	/**
	 * Load the public PHP API functions.
	 */
	private function load_functions(): void {
		require_once AICX_PLUGIN_DIR . 'includes/functions.php';
	}

	/**
	 * Load the plugin text domain for translations.
	 */
	private function load_textdomain(): void {
		load_plugin_textdomain(
			'ai-context-registry',
			false,
			dirname( plugin_basename( AICX_PLUGIN_FILE ) ) . '/languages'
		);
	}

	/**
	 * Run schema migrations if the database version has changed.
	 */
	private function run_migrations(): void {
		Migrator::maybe_upgrade();
	}

	/**
	 * Instantiate all core components.
	 */
	private function instantiate_components(): void {
		global $wpdb;

		$this->schema          = new Schema();
		$this->migrator        = new Migrator();
		$this->repository      = new Repository( $wpdb );
		$this->retriever       = new Retriever( $wpdb, $this->repository );
		$this->usage_logger    = new Usage_Logger( $wpdb, $this->repository );
		$this->review_engine   = new Review_Engine( $this->repository, $wpdb );
		$this->rest_controller = new REST_Controller( $this->repository, $this->retriever, $this->usage_logger );
		$this->admin           = new Admin( $this->repository );
	}

	/**
	 * Register WordPress hooks for all components.
	 */
	private function register_hooks(): void {
		$this->rest_controller->register_hooks();
		$this->admin->register_hooks();
		$this->register_cron_hooks();
	}

	/**
	 * Register cron action handlers for hygiene scans.
	 */
	private function register_cron_hooks(): void {
		add_action( 'aicx_nightly_stale_scan', [ $this->review_engine, 'scan_stale_items' ] );
		add_action( 'aicx_nightly_unused_scan', [ $this->review_engine, 'scan_unused_items' ] );
		add_action( 'aicx_weekly_duplicate_scan', [ $this->review_engine, 'scan_duplicates' ] );
	}

	/**
	 * Conditionally load the Abilities API integration.
	 */
	private function maybe_load_abilities(): void {
		if ( ! class_exists( 'WP_Ability' ) ) {
			return;
		}

		if ( file_exists( AICX_PLUGIN_DIR . 'includes/class-abilities.php' ) ) {
			require_once AICX_PLUGIN_DIR . 'includes/class-abilities.php';
			$abilities = new Abilities();
			$abilities->register();
		}
	}

	/**
	 * Optionally register WP-CLI commands.
	 */
	private function maybe_load_cli(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		if ( file_exists( AICX_PLUGIN_DIR . 'includes/class-cli.php' ) ) {
			require_once AICX_PLUGIN_DIR . 'includes/class-cli.php';
		}
	}

	/**
	 * Get a component by name for internal use.
	 */
	public function get_repository(): Repository {
		return $this->repository;
	}

	public function get_retriever(): Retriever {
		return $this->retriever;
	}

	public function get_usage_logger(): Usage_Logger {
		return $this->usage_logger;
	}

	public function get_review_engine(): Review_Engine {
		return $this->review_engine;
	}
}
