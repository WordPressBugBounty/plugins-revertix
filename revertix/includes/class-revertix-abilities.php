<?php
/**
 * Revertix abilities for the WordPress Abilities API (WordPress 6.9+).
 *
 * Lets AI assistants (for example Claude, through the official MCP Adapter
 * plugin) and other automation read Revertix information and start new
 * backups, exports and staging sites.
 *
 * Safety model:
 *   - Nothing is registered unless the site owner switches it on in
 *     Revertix > Settings (two switches: read, and start operations). Both
 *     are off by default.
 *   - Only users with the Revertix capability (manage_options) may use them.
 *   - Abilities only read, or create something new. There is no ability that
 *     restores, imports, deletes, rolls back, pushes to live, changes
 *     settings or creates a public download link.
 *   - Starting work goes through Revertix_AI_Jobs: one job at a time, a daily
 *     limit, a free-disk-space check, never on a staging site.
 *   - Output never contains server paths, download links, tokens or secrets.
 *   - Every use is written to the Revertix log.
 *
 * On WordPress older than 6.9 none of this runs.
 *
 * @package Revertix
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and implements the Revertix abilities.
 */
class Revertix_Abilities {

	/**
	 * Ability category slug (shared with Revertix PRO).
	 */
	const CATEGORY = 'revertix';

	/**
	 * Hook into the Abilities API, when this WordPress has it.
	 */
	public static function init() {
		if ( ! self::api_available() ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * Whether this WordPress has the Abilities API (6.9+).
	 *
	 * @return bool
	 */
	public static function api_available() {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' );
	}

	/**
	 * Whether AI assistants may read Revertix information (setting, off by default).
	 *
	 * @return bool
	 */
	public static function read_enabled() {
		/**
		 * Filter whether the read-only Revertix abilities are registered.
		 *
		 * @param bool $enabled The "Let AI assistants read Revertix information" setting.
		 */
		return (bool) apply_filters( 'revertix_ai_read_enabled', (bool) Revertix_Settings::get( 'ai_read' ) );
	}

	/**
	 * Whether AI assistants may also start backups, exports and staging sites.
	 * Needs reading switched on too, and is always off on a staging site.
	 *
	 * @return bool
	 */
	public static function actions_enabled() {
		if ( ! self::read_enabled() ) {
			return false;
		}
		if ( class_exists( 'Revertix_Admin_Bar' ) && Revertix_Admin_Bar::is_staging() ) {
			return false;
		}
		/**
		 * Filter whether the Revertix abilities that start operations are registered.
		 *
		 * @param bool $enabled The "Let AI assistants start backups..." setting.
		 */
		return (bool) apply_filters( 'revertix_ai_actions_enabled', (bool) Revertix_Settings::get( 'ai_actions' ) );
	}

	/**
	 * Permission check shared by every Revertix ability.
	 *
	 * @return bool
	 */
	public static function can_use() {
		return current_user_can( revertix_capability() );
	}

	/**
	 * Register the "revertix" category.
	 */
	public static function register_category() {
		if ( ! self::read_enabled() ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Revertix', 'revertix' ),
				'description' => __( 'Backups, migration packages, staging sites and rollback information from the Revertix plugin.', 'revertix' ),
			)
		);
	}

	/**
	 * Register one Revertix ability with the shared safety settings. Also used
	 * by Revertix PRO for its own abilities.
	 *
	 * @param string $name Ability name ("namespace/ability-name").
	 * @param array  $args wp_register_ability() arguments: label, description,
	 *                     input_schema, output_schema, execute_callback, and
	 *                     optionally meta.annotations.
	 * @param string $kind 'read' (no side effects) or 'action' (starts or
	 *                     controls an operation).
	 * @return bool Whether it was registered.
	 */
	public static function add( $name, array $args, $kind = 'read' ) {
		if ( 'action' === $kind ? ! self::actions_enabled() : ! self::read_enabled() ) {
			return false;
		}

		$execute = $args['execute_callback'];
		$quiet   = ! empty( $args['quiet'] );
		unset( $args['quiet'] );

		$args['execute_callback'] = static function ( $input = array() ) use ( $name, $execute, $kind, $quiet ) {
			$input = is_array( $input ) ? $input : array();
			self::audit( $name, $input, $kind, $quiet );
			return call_user_func( $execute, $input );
		};

		$args['category']            = isset( $args['category'] ) ? $args['category'] : self::CATEGORY;
		$args['permission_callback'] = array( __CLASS__, 'can_use' );

		// WordPress 7.2+ also checks the capability itself, before the callback.
		if ( property_exists( 'WP_Ability', 'required_capabilities' ) ) {
			$args['required_capabilities'] = array( revertix_capability() );
		}

		$readonly    = ( 'read' === $kind );
		$meta        = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();
		$annotations = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();

		$meta['annotations']  = array_merge(
			array(
				'readonly'    => $readonly,
				'destructive' => false,
				'idempotent'  => $readonly,
			),
			$annotations
		);
		$meta['show_in_rest'] = true;
		// Read by the MCP Adapter (and by core's REST API from 7.1).
		$meta['public'] = true;
		$args['meta']   = $meta;

		return null !== wp_register_ability( $name, $args );
	}

	/**
	 * Record an ability use in the Revertix log.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Input.
	 * @param string $kind  'read' or 'action'.
	 * @param bool   $quiet Log at debug level (frequent status polls).
	 */
	protected static function audit( $name, array $input, $kind, $quiet ) {
		$user    = wp_get_current_user();
		$context = array(
			'ability' => $name,
			'user'    => ( $user && $user->exists() ) ? $user->user_login : '',
		);
		if ( ! empty( $input ) ) {
			$context['input'] = substr( (string) wp_json_encode( $input ), 0, 300 );
		}

		if ( $quiet ) {
			Revertix_Log::debug( 'AI assistant used a Revertix ability.', $context );
		} else {
			Revertix_Log::info( 'action' === $kind ? 'AI assistant started an action through a Revertix ability.' : 'AI assistant used a Revertix ability.', $context );
		}
	}

	/**
	 * Remove server paths and the site's private file token from text meant for
	 * an assistant.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function redact( $text ) {
		$text = Revertix_Storage::untokenize( (string) $text );

		// Most specific first: the storage folder sits inside wp-content, which
		// sits inside the site root.
		$map = array(
			Revertix_Storage::base_dir()       => '[revertix-storage]',
			Revertix_Filesystem::content_dir() => '[wp-content]',
			ABSPATH                            => '[site]',
			dirname( ABSPATH )                 => '[site-parent]',
		);

		foreach ( $map as $path => $label ) {
			$path = untrailingslashit( wp_normalize_path( (string) $path ) );
			// Too short to be told apart from ordinary text ("/", "/var").
			if ( strlen( $path ) < 8 ) {
				continue;
			}
			$text = str_replace( array_unique( array( $path, str_replace( '/', '\\', $path ) ) ), $label, $text );
		}

		return $text;
	}

	/**
	 * Redact text from the Revertix log for an assistant: server paths and the
	 * file token (see redact()), plus e-mail addresses and IP addresses, which
	 * the log may hold (a connected cloud account, share-link visitors).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function redact_private( $text ) {
		$text = self::redact( $text );
		$text = (string) preg_replace( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $text );
		$text = (string) preg_replace( '/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $text );
		$text = (string) preg_replace( '/\b(?:[0-9a-f]{1,4}:){2,7}[0-9a-f]{1,4}\b/i', '[ip]', $text );
		return $text;
	}

	/**
	 * A yes/no input. WordPress before 7.2 does not convert ability input to
	 * its schema type, so "false" or "0" may arrive as text: read them as no.
	 *
	 * @param array  $input   Input.
	 * @param string $key     Key.
	 * @param bool   $default Value when the key is missing.
	 * @return bool
	 */
	public static function flag( array $input, $key, $default ) {
		return isset( $input[ $key ] ) ? rest_sanitize_boolean( $input[ $key ] ) : (bool) $default;
	}

	/* ---------------------------------------------------------------------
	 * Registration
	 * ------------------------------------------------------------------- */

	/**
	 * Register every free Revertix ability the settings allow.
	 */
	public static function register_abilities() {
		if ( ! self::read_enabled() ) {
			return;
		}

		self::register_read_abilities();
		self::register_action_abilities();

		/**
		 * Fires after the free Revertix abilities are registered, so add-ons can
		 * register theirs with Revertix_Abilities::add().
		 */
		do_action( 'revertix_register_abilities' );
	}

	/**
	 * Read-only abilities.
	 */
	protected static function register_read_abilities() {
		$contents_schema = array(
			'type'       => 'object',
			'properties' => array(
				'database' => array( 'type' => 'boolean' ),
				'files'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
		);

		self::add(
			'revertix/list-backups',
			array(
				'label'            => __( 'List backups', 'revertix' ),
				'description'      => __( 'Lists the Revertix backups stored on this site, newest first: id, name, creation date, size, whether it is a manual or an automatic safety backup, and what it contains (database and which file areas).', 'revertix' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(
						'limit'          => array(
							'type'        => 'integer',
							'description' => __( 'Maximum number of backups to return (1-100).', 'revertix' ),
							'minimum'     => 1,
							'maximum'     => 100,
							'default'     => 20,
						),
						'include_safety' => array(
							'type'        => 'boolean',
							'description' => __( 'Include the automatic safety backups Revertix takes before a restore.', 'revertix' ),
							'default'     => true,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'total'   => array( 'type' => 'integer' ),
						'backups' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'         => array( 'type' => 'string' ),
									'name'       => array( 'type' => 'string' ),
									'created'    => array( 'type' => 'string' ),
									'size_bytes' => array( 'type' => 'integer' ),
									'size'       => array( 'type' => 'string' ),
									'type'       => array(
										'type' => 'string',
										'enum' => array( 'manual', 'safety' ),
									),
									'contents'   => $contents_schema,
								),
							),
						),
					),
				),
				'execute_callback' => array( __CLASS__, 'list_backups' ),
			)
		);

		self::add(
			'revertix/list-packages',
			array(
				'label'            => __( 'List migration packages', 'revertix' ),
				'description'      => __( 'Lists the Revertix export (migration) packages stored on this site, newest first: id, name, creation date, size and contents.', 'revertix' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(
						'limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'total'    => array( 'type' => 'integer' ),
						'packages' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'         => array( 'type' => 'string' ),
									'name'       => array( 'type' => 'string' ),
									'created'    => array( 'type' => 'string' ),
									'size_bytes' => array( 'type' => 'integer' ),
									'size'       => array( 'type' => 'string' ),
									'contents'   => $contents_schema,
								),
							),
						),
					),
				),
				'execute_callback' => array( __CLASS__, 'list_packages' ),
			)
		);

		self::add(
			'revertix/list-staging',
			array(
				'label'            => __( 'List staging sites', 'revertix' ),
				'description'      => __( 'Lists the Revertix staging sites made from this site: slug, name, address, creation date, who created it and whether it is ready.', 'revertix' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'total'         => array( 'type' => 'integer' ),
						'staging_sites' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'slug'       => array( 'type' => 'string' ),
									'name'       => array( 'type' => 'string' ),
									'url'        => array( 'type' => 'string' ),
									'created'    => array( 'type' => 'string' ),
									'created_by' => array( 'type' => 'string' ),
									'status'     => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'execute_callback' => array( __CLASS__, 'list_staging' ),
			)
		);

		self::add(
			'revertix/get-system-status',
			array(
				'label'            => __( 'Get Revertix system status', 'revertix' ),
				'description'      => __( 'Reports whether Revertix can run on this server and the facts that matter for backups: Revertix, WordPress and PHP versions, ZIP support, PHP memory and time limits, free disk space, WP-Cron, whether this is a staging site, counts of backups and staging sites, and any problem found.', 'revertix' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'ready'              => array( 'type' => 'boolean' ),
						'problems'           => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'revertix_version'   => array( 'type' => 'string' ),
						'pro_version'        => array( 'type' => 'string' ),
						'wordpress_version'  => array( 'type' => 'string' ),
						'php_version'        => array( 'type' => 'string' ),
						'zip_archive'        => array( 'type' => 'boolean' ),
						'memory_limit'       => array( 'type' => 'string' ),
						'max_execution_time' => array( 'type' => 'integer' ),
						'disk_free_bytes'    => array( 'type' => 'integer' ),
						'disk_free'          => array( 'type' => 'string' ),
						'wp_cron_disabled'   => array( 'type' => 'boolean' ),
						'is_staging_site'    => array( 'type' => 'boolean' ),
						'backups'            => array( 'type' => 'integer' ),
						'staging_sites'      => array( 'type' => 'integer' ),
						'ai_can_start_jobs'  => array( 'type' => 'boolean' ),
						'job_running'        => array( 'type' => 'boolean' ),
						'running_job_id'     => array(
							'type'        => 'string',
							'description' => 'Id of the running job when an AI assistant started it, else empty.',
						),
					),
				),
				'execute_callback' => array( __CLASS__, 'get_system_status' ),
			)
		);

		self::add(
			'revertix/get-log',
			array(
				'label'            => __( 'Read the Revertix log', 'revertix' ),
				'description'      => __( 'Returns the most recent entries of the Revertix diagnostic log, newest first. Use it to find out why a backup, staging or export failed. Server paths are masked.', 'revertix' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(
						'limit'           => array(
							'type'        => 'integer',
							'description' => __( 'Maximum number of entries (1-200).', 'revertix' ),
							'minimum'     => 1,
							'maximum'     => 200,
							'default'     => 50,
						),
						'min_level'       => array(
							'type'        => 'string',
							'description' => __( 'Lowest severity to include: error, warning, info or debug.', 'revertix' ),
							'enum'        => array( 'error', 'warning', 'info', 'debug' ),
							'default'     => 'info',
						),
						'include_context' => array(
							'type'        => 'boolean',
							'description' => __( 'Include the detail lines of each entry.', 'revertix' ),
							'default'     => false,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'entries' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'time'    => array( 'type' => 'string' ),
									'level'   => array( 'type' => 'string' ),
									'message' => array( 'type' => 'string' ),
									'context' => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
				'execute_callback' => array( __CLASS__, 'get_log' ),
			)
		);

		self::add(
			'revertix/list-rollback-candidates',
			array(
				'label'            => __( 'List plugins and themes', 'revertix' ),
				'description'      => __( 'Lists the installed plugins and themes with their current version, whether they are active and whether WordPress knows of an update. These are what Revertix can roll back from its Rollback screen (rolling back is not available to AI assistants).', 'revertix' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(
						'type' => array(
							'type'    => 'string',
							'enum'    => array( 'all', 'plugins', 'themes' ),
							'default' => 'all',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'items' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'type'             => array( 'type' => 'string' ),
									'id'               => array( 'type' => 'string' ),
									'slug'             => array( 'type' => 'string' ),
									'name'             => array( 'type' => 'string' ),
									'version'          => array( 'type' => 'string' ),
									'active'           => array( 'type' => 'boolean' ),
									'update_available' => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'execute_callback' => array( __CLASS__, 'list_rollback_candidates' ),
			)
		);

		self::add(
			'revertix/get-job-status',
			array(
				'label'            => __( 'Get the status of an operation', 'revertix' ),
				'description'      => __( 'Returns the progress of a backup, export or staging site started through a Revertix ability: status (running, complete, error or cancelled), percent, current stage, message and, once finished, the result. The operation runs in the background; call this about every 10 seconds until the status is no longer "running".', 'revertix' ),
				'input_schema'     => self::job_id_schema(),
				'output_schema'    => self::job_schema(),
				'execute_callback' => static function ( $input ) {
					return Revertix_AI_Jobs::status( $input['job_id'] );
				},
				'quiet'            => true,
			)
		);
	}

	/**
	 * Abilities that start or control an operation.
	 */
	protected static function register_action_abilities() {
		if ( ! self::actions_enabled() ) {
			return;
		}

		$areas = array_keys( Revertix_Filesystem::file_areas( 'backup' ) );

		self::add(
			'revertix/start-backup',
			array(
				'label'            => __( 'Start a backup', 'revertix' ),
				'description'      => sprintf(
					/* translators: %s: comma-separated list of file area keys. */
					__( 'Starts a new Revertix backup of this site. It runs in the background: the answer contains a job_id to follow with revertix/get-job-status. By default the backup is complete (database and all files). File areas: %s. Nothing on the site is changed. Refused when another Revertix operation is running, when there is not enough free disk space, after the daily limit, or on a staging site.', 'revertix' ),
					implode( ', ', $areas )
				),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(
						'name'             => array(
							'type'        => 'string',
							'description' => __( 'Optional name for the backup.', 'revertix' ),
							'maxLength'   => 100,
							'default'     => '',
						),
						'include_database' => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'file_areas'       => array(
							'type'        => 'array',
							'description' => __( 'File areas to include. Leave out for all of them; an empty list backs up the database only.', 'revertix' ),
							'items'       => array(
								'type' => 'string',
								'enum' => $areas,
							),
							'uniqueItems' => true,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'    => self::job_schema(),
				'execute_callback' => array( __CLASS__, 'start_backup' ),
			),
			'action'
		);

		self::add(
			'revertix/start-export',
			array(
				'label'            => __( 'Start a migration package (export)', 'revertix' ),
				'description'      => __( 'Starts building a Revertix migration package of this site (database and files, including WordPress itself), for moving the site to another server. It runs in the background: follow the returned job_id with revertix/get-job-status. Nothing on the site is changed and no download link is created. Same limits as revertix/start-backup.', 'revertix' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(
						'include_database' => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'include_files'    => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'    => self::job_schema(),
				'execute_callback' => array( __CLASS__, 'start_export' ),
			),
			'action'
		);

		self::add(
			'revertix/start-staging',
			array(
				'label'            => __( 'Create a staging site', 'revertix' ),
				'description'      => __( 'Starts creating a new Revertix staging site: a private copy of this site, in its own folder and database tables, to test changes safely. The live site is not changed. It runs in the background: follow the returned job_id with revertix/get-job-status; the result contains the staging address. Same limits as revertix/start-backup.', 'revertix' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(
						'name' => array(
							'type'        => 'string',
							'description' => __( 'Optional name; it also becomes the folder and address of the staging site (letters, numbers and dashes).', 'revertix' ),
							'maxLength'   => 40,
							'default'     => '',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'    => self::job_schema(),
				'execute_callback' => array( __CLASS__, 'start_staging' ),
			),
			'action'
		);

		self::add(
			'revertix/continue-job',
			array(
				'label'            => __( 'Continue an operation now', 'revertix' ),
				'description'      => __( 'Works on a running operation started through a Revertix ability for up to about 15 seconds and returns its status. Normally not needed: operations run on their own in the background. Use it only when revertix/get-job-status shows no progress for a minute or more (on sites where WP-Cron does not run).', 'revertix' ),
				'input_schema'     => self::job_id_schema(),
				'output_schema'    => self::job_schema(),
				'execute_callback' => array( __CLASS__, 'continue_job' ),
				'meta'             => array(
					'annotations' => array( 'idempotent' => true ),
				),
			),
			'action'
		);

		self::add(
			'revertix/cancel-job',
			array(
				'label'            => __( 'Cancel an operation', 'revertix' ),
				'description'      => __( 'Cancels a running backup, export or staging site that was started through a Revertix ability. Operations started from the Revertix screen cannot be cancelled here. The live site is not touched; the unfinished work is discarded.', 'revertix' ),
				'input_schema'     => self::job_id_schema(),
				'output_schema'    => self::job_schema(),
				'execute_callback' => static function ( $input ) {
					return Revertix_AI_Jobs::cancel( $input['job_id'] );
				},
				'meta'             => array(
					'annotations' => array(
						'destructive' => true,
						'idempotent'  => true,
					),
				),
			),
			'action'
		);
	}

	/**
	 * Input schema: a single required job id.
	 *
	 * @return array
	 */
	protected static function job_id_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'job_id' => array(
					'type'        => 'string',
					'description' => __( 'The job_id returned when the operation was started.', 'revertix' ),
					'pattern'     => '^[A-Za-z0-9-]+$',
					'minLength'   => 1,
					'maxLength'   => 64,
				),
			),
			'required'             => array( 'job_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Output schema of an operation's status. Shared with Revertix PRO.
	 *
	 * @return array
	 */
	public static function job_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'job_id'    => array( 'type' => 'string' ),
				'kind'      => array( 'type' => 'string' ),
				'status'    => array(
					'type' => 'string',
					'enum' => array( 'running', 'complete', 'error', 'cancelled' ),
				),
				'stage'     => array( 'type' => 'string' ),
				'percent'   => array( 'type' => 'integer' ),
				'message'   => array( 'type' => 'string' ),
				'started'   => array( 'type' => 'string' ),
				'finished'  => array( 'type' => 'string' ),
				'result'    => array( 'type' => 'object' ),
				'next_step' => array( 'type' => 'string' ),
			),
		);
	}

	/* ---------------------------------------------------------------------
	 * Read callbacks
	 * ------------------------------------------------------------------- */

	/**
	 * What a backup or package contains, from its registry entry.
	 *
	 * @param array $entry Registry entry.
	 * @return array{database:bool,files:string[]}
	 */
	protected static function contents( array $entry ) {
		$parts = isset( $entry['parts'] ) && is_array( $entry['parts'] ) ? $entry['parts'] : array();
		$files = array();
		if ( ! empty( $parts['files'] ) ) {
			$files = isset( $parts['areas'] ) && is_array( $parts['areas'] ) ? array_values( array_map( 'strval', $parts['areas'] ) ) : array( 'all' );
		}
		return array(
			'database' => ! empty( $parts['database'] ),
			'files'    => $files,
		);
	}

	/**
	 * Revertix/list-backups.
	 *
	 * @param array $input Input.
	 * @return array
	 */
	public static function list_backups( array $input ) {
		$limit          = isset( $input['limit'] ) ? max( 1, min( 100, (int) $input['limit'] ) ) : 20;
		$include_safety = self::flag( $input, 'include_safety', true );

		$out = array();
		foreach ( Revertix_Backup::all() as $entry ) {
			if ( ! $include_safety && ! empty( $entry['safety'] ) ) {
				continue;
			}
			$size  = isset( $entry['size'] ) ? (int) $entry['size'] : 0;
			$out[] = array(
				'id'         => (string) $entry['id'],
				'name'       => self::redact( isset( $entry['name'] ) ? (string) $entry['name'] : '' ),
				'created'    => gmdate( 'c', isset( $entry['created'] ) ? (int) $entry['created'] : 0 ),
				'size_bytes' => $size,
				'size'       => revertix_size( $size, 1 ),
				'type'       => ! empty( $entry['safety'] ) ? 'safety' : 'manual',
				'contents'   => self::contents( $entry ),
			);
		}

		return array(
			'total'   => count( $out ),
			'backups' => array_slice( $out, 0, $limit ),
		);
	}

	/**
	 * Revertix/list-packages.
	 *
	 * @param array $input Input.
	 * @return array
	 */
	public static function list_packages( array $input ) {
		$limit = isset( $input['limit'] ) ? max( 1, min( 100, (int) $input['limit'] ) ) : 20;

		$out = array();
		foreach ( Revertix_Package_Registry::all() as $entry ) {
			$size  = isset( $entry['size'] ) ? (int) $entry['size'] : 0;
			$out[] = array(
				'id'         => isset( $entry['id'] ) ? (string) $entry['id'] : '',
				'name'       => self::redact( isset( $entry['name'] ) ? (string) $entry['name'] : '' ),
				'created'    => gmdate( 'c', isset( $entry['created'] ) ? (int) $entry['created'] : 0 ),
				'size_bytes' => $size,
				'size'       => revertix_size( $size, 1 ),
				'contents'   => self::contents( $entry ),
			);
		}

		return array(
			'total'    => count( $out ),
			'packages' => array_slice( $out, 0, $limit ),
		);
	}

	/**
	 * Revertix/list-staging.
	 *
	 * @return array
	 */
	public static function list_staging() {
		$out = array();
		foreach ( Revertix_Staging::all() as $site ) {
			$out[] = array(
				'slug'       => isset( $site['slug'] ) ? (string) $site['slug'] : '',
				'name'       => isset( $site['name'] ) ? (string) $site['name'] : '',
				'url'        => isset( $site['url'] ) ? esc_url_raw( (string) $site['url'] ) : '',
				'created'    => gmdate( 'c', isset( $site['created'] ) ? (int) $site['created'] : 0 ),
				'created_by' => isset( $site['created_by'] ) ? (string) $site['created_by'] : '',
				'status'     => isset( $site['status'] ) ? (string) $site['status'] : 'ready',
			);
		}

		return array(
			'total'         => count( $out ),
			'staging_sites' => $out,
		);
	}

	/**
	 * Revertix/get-system-status.
	 *
	 * @return array
	 */
	public static function get_system_status() {
		$problems = array();
		foreach ( Revertix_Requirements::check() as $problem ) {
			$problems[] = self::redact( $problem['message'] );
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( Revertix_Storage::base_dir() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors

		// The id of a job started in the admin is not the assistant's business
		// (and the job's working folder is named after it).
		$running    = Revertix_AI_Jobs::running_job();
		$running_ai = ( null !== $running && null !== Revertix_AI_Jobs::get( $running ) ) ? $running : '';

		return array(
			'ready'              => empty( $problems ),
			'problems'           => $problems,
			'revertix_version'   => REVERTIX_VERSION,
			'pro_version'        => defined( 'REVERTIX_PRO_VERSION' ) ? (string) REVERTIX_PRO_VERSION : '',
			'wordpress_version'  => (string) get_bloginfo( 'version' ),
			'php_version'        => PHP_VERSION,
			'zip_archive'        => Revertix_Requirements::has_zip_archive(),
			'memory_limit'       => (string) ini_get( 'memory_limit' ),
			'max_execution_time' => (int) ini_get( 'max_execution_time' ),
			'disk_free_bytes'    => false === $free ? -1 : (int) $free,
			'disk_free'          => false === $free ? __( 'unknown', 'revertix' ) : revertix_size( (int) $free, 1 ),
			'wp_cron_disabled'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'is_staging_site'    => class_exists( 'Revertix_Admin_Bar' ) && Revertix_Admin_Bar::is_staging(),
			'backups'            => count( Revertix_Backup::all() ),
			'staging_sites'      => count( Revertix_Staging::all() ),
			'ai_can_start_jobs'  => self::actions_enabled(),
			'job_running'        => null !== $running,
			'running_job_id'     => $running_ai,
		);
	}

	/**
	 * Revertix/get-log.
	 *
	 * @param array $input Input.
	 * @return array
	 */
	public static function get_log( array $input ) {
		$limit   = isset( $input['limit'] ) ? max( 1, min( 200, (int) $input['limit'] ) ) : 50;
		$min     = isset( $input['min_level'] ) ? (string) $input['min_level'] : 'info';
		$context = self::flag( $input, 'include_context', false );

		$rank = array(
			'ERROR'   => 0,
			'WARNING' => 1,
			'INFO'    => 2,
			'DEBUG'   => 3,
		);
		$max_rank = isset( $rank[ strtoupper( $min ) ] ) ? $rank[ strtoupper( $min ) ] : 2;

		$entries = array_reverse( Revertix_Log::parse( Revertix_Log::read( 262144 ) ) );

		$out = array();
		foreach ( $entries as $entry ) {
			$level = (string) $entry['level'];
			if ( '' === $level || ! isset( $rank[ $level ] ) || $rank[ $level ] > $max_rank ) {
				continue;
			}
			$out[] = array(
				'time'    => (string) $entry['time'],
				'level'   => strtolower( $level ),
				'message' => self::redact_private( (string) $entry['message'] ),
				'context' => $context ? self::log_context( (array) $entry['context'] ) : array(),
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return array( 'entries' => $out );
	}

	/**
	 * A log entry's context as an assistant may see it: redacted, and without
	 * raw database statements (a failed import can log part of a row, such as
	 * a user's e-mail address or password hash).
	 *
	 * @param array $context Context.
	 * @return array<string,string>
	 */
	protected static function log_context( array $context ) {
		$out = array();
		foreach ( $context as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), array( 'statement', 'sql', 'query' ), true ) ) {
				$out[ $key ] = '[not shown]';
				continue;
			}
			$out[ $key ] = self::redact_private( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
		}
		return $out;
	}

	/**
	 * Revertix/list-rollback-candidates.
	 *
	 * @param array $input Input.
	 * @return array
	 */
	public static function list_rollback_candidates( array $input ) {
		$type  = isset( $input['type'] ) ? (string) $input['type'] : 'all';
		$items = array();

		if ( 'themes' !== $type ) {
			$updates = get_site_transient( 'update_plugins' );
			foreach ( Revertix_Rollback::plugins() as $item ) {
				$new     = ( is_object( $updates ) && isset( $updates->response[ $item['id'] ]->new_version ) ) ? (string) $updates->response[ $item['id'] ]->new_version : '';
				$items[] = self::rollback_item( $item, $new );
			}
		}

		if ( 'plugins' !== $type ) {
			$updates = get_site_transient( 'update_themes' );
			foreach ( Revertix_Rollback::themes() as $item ) {
				$new     = ( is_object( $updates ) && isset( $updates->response[ $item['id'] ]['new_version'] ) ) ? (string) $updates->response[ $item['id'] ]['new_version'] : '';
				$items[] = self::rollback_item( $item, $new );
			}
		}

		return array( 'items' => $items );
	}

	/**
	 * One plugin/theme for list-rollback-candidates.
	 *
	 * @param array  $item Revertix_Rollback item.
	 * @param string $new  Newer version WordPress knows of, or ''.
	 * @return array
	 */
	protected static function rollback_item( array $item, $new ) {
		return array(
			'type'             => (string) $item['type'],
			'id'               => (string) $item['id'],
			'slug'             => (string) $item['slug'],
			'name'             => wp_strip_all_tags( (string) $item['name'] ),
			'version'          => (string) $item['version'],
			'active'           => ! empty( $item['active'] ),
			'update_available' => $new,
		);
	}

	/* ---------------------------------------------------------------------
	 * Action callbacks
	 * ------------------------------------------------------------------- */

	/**
	 * Revertix/start-backup.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function start_backup( array $input ) {
		$name     = isset( $input['name'] ) ? sanitize_text_field( (string) $input['name'] ) : '';
		$valid    = array_keys( Revertix_Filesystem::file_areas( 'backup' ) );
		$areas    = isset( $input['file_areas'] ) ? array_values( array_intersect( $valid, array_map( 'strval', (array) $input['file_areas'] ) ) ) : $valid;
		$database = self::flag( $input, 'include_database', true );

		if ( ! $database && empty( $areas ) ) {
			return new WP_Error( 'revertix_nothing_selected', __( 'Choose the database, some file areas, or both.', 'revertix' ), array( 'status' => 400 ) );
		}

		$parts = array(
			'include_db' => $database,
			'file_areas' => $areas,
		);

		return Revertix_AI_Jobs::start(
			'backup',
			'' !== $name ? $name : __( 'Backup', 'revertix' ),
			static function () use ( $name, $parts ) {
				return Revertix_Backup::start( $name, $parts, false, true );
			}
		);
	}

	/**
	 * Revertix/start-export.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function start_export( array $input ) {
		$args = Revertix_Export_Job::full_args();

		$args['include_db'] = self::flag( $input, 'include_database', true );
		if ( ! self::flag( $input, 'include_files', true ) ) {
			$args['include_files'] = false;
			$args['file_areas']    = array();
		}

		if ( empty( $args['include_db'] ) && empty( $args['include_files'] ) ) {
			return new WP_Error( 'revertix_nothing_selected', __( 'Choose the database, the files, or both.', 'revertix' ), array( 'status' => 400 ) );
		}

		return Revertix_AI_Jobs::start(
			'export',
			__( 'Migration package', 'revertix' ),
			static function () use ( $args ) {
				return Revertix_Export_Job::create( $args );
			}
		);
	}

	/**
	 * Revertix/start-staging.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function start_staging( array $input ) {
		$name = isset( $input['name'] ) ? sanitize_text_field( (string) $input['name'] ) : '';
		$user = wp_get_current_user();
		$by   = ( $user && $user->exists() ) ? $user->user_login : '';

		return Revertix_AI_Jobs::start(
			'staging',
			'' !== $name ? $name : __( 'Staging site', 'revertix' ),
			static function () use ( $name, $by ) {
				return Revertix_Staging::start( $name, $by );
			}
		);
	}

	/**
	 * Revertix/continue-job.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function continue_job( array $input ) {
		$id     = Revertix_Job::sanitize_id( $input['job_id'] );
		$record = Revertix_AI_Jobs::get( $id );
		if ( null === $record ) {
			return Revertix_AI_Jobs::status( $id ); // Returns the "not found" error.
		}
		if ( Revertix_Job::STATUS_RUNNING !== $record['status'] ) {
			return Revertix_AI_Jobs::public_record( $record );
		}

		$result = Revertix_AI_Jobs::work( $id, 15.0 );
		return null === $result ? Revertix_AI_Jobs::status( $id ) : $result;
	}
}
