<?php
/**
 * Jobs started by AI assistants (through the WordPress Abilities API).
 *
 * A backup or a staging site takes many short work slices. The browser drives
 * those slices for jobs started in the admin; an AI assistant cannot be relied
 * on to keep asking until the end. So a job started through an ability is run
 * here, in the background, through WP-Cron: each run works for a bounded time
 * and schedules the next one until the job ends. The assistant only asks for
 * the status.
 *
 * This class also holds every safety rule for AI-started work:
 *   - never on a staging site,
 *   - one Revertix job at a time (also counting the ones started in the admin),
 *   - a daily limit,
 *   - enough free disk space before starting,
 * and a small registry (option revertix_ai_jobs) of the jobs it started, so
 * their result stays readable after the job's working folder is gone and only
 * those jobs can be cancelled by an assistant.
 *
 * @package Revertix
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registry, background runner and safety rules for AI-started jobs.
 */
class Revertix_AI_Jobs {

	/**
	 * Option holding the registry of AI-started jobs.
	 */
	const OPTION = 'revertix_ai_jobs';

	/**
	 * Cron hook that runs one background slice of a job (arg: job id).
	 */
	const CRON_HOOK = 'revertix_ai_run_job';

	/**
	 * A job whose state has not changed for this long is treated as abandoned
	 * (e.g. its browser tab was closed) and no longer blocks a new one.
	 */
	const STALE_SECONDS = 900;

	/**
	 * Registry entries kept (the newest), and for how long.
	 */
	const KEEP_RECORDS = 100;
	const KEEP_SECONDS = 604800;

	/**
	 * Hook the background runner.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_run' ), 10, 1 );
	}

	/* ---------------------------------------------------------------------
	 * Starting
	 * ------------------------------------------------------------------- */

	/**
	 * Check every safety rule, then create the job and hand it to the
	 * background runner.
	 *
	 * @param string   $kind   'backup', 'export', 'staging', 'compare', ...
	 * @param string   $label  Short human description (for the log/registry).
	 * @param callable $create Returns the new Revertix_Job (or a WP_Error).
	 * @return array|WP_Error The job's public record.
	 */
	public static function start( $kind, $label, callable $create ) {
		// Check and start under one lock: an assistant may send several requests
		// at once, and two of them must not both pass the "one at a time" and
		// daily-limit checks.
		if ( ! self::lock( 10 ) ) {
			return new WP_Error(
				'revertix_busy',
				__( 'Another request is starting a Revertix operation right now. Wait a moment, then check with revertix/get-system-status.', 'revertix' ),
				array( 'status' => 409 )
			);
		}

		try {
			return self::start_locked( $kind, $label, $create );
		} finally {
			self::unlock();
		}
	}

	/**
	 * The body of start(), run while holding the lock.
	 *
	 * @param string   $kind   Job kind.
	 * @param string   $label  Short human description.
	 * @param callable $create Returns the new Revertix_Job (or a WP_Error).
	 * @return array|WP_Error
	 */
	protected static function start_locked( $kind, $label, callable $create ) {
		$allowed = self::can_start( $kind );
		if ( is_wp_error( $allowed ) ) {
			Revertix_Log::warning(
				'AI assistant: request to start a job was refused.',
				array(
					'kind'   => $kind,
					'reason' => $allowed->get_error_code(),
					'user'   => self::user_login(),
				)
			);
			return $allowed;
		}

		$job = call_user_func( $create );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( ! $job instanceof Revertix_Job ) {
			return new WP_Error( 'revertix_start_failed', __( 'The operation could not be started.', 'revertix' ), array( 'status' => 500 ) );
		}

		$now    = time();
		$record = array(
			'id'       => $job->id(),
			'kind'     => (string) $kind,
			'label'    => (string) $label,
			'user'     => self::user_login(),
			'status'   => Revertix_Job::STATUS_RUNNING,
			'stage'    => '',
			'percent'  => 0,
			'message'  => '',
			'result'   => array(),
			'started'  => $now,
			'updated'  => $now,
			'finished' => 0,
		);
		self::put( $record );

		Revertix_Log::info(
			'AI assistant started a job; it runs in the background.',
			array(
				'job'   => $job->id(),
				'kind'  => $kind,
				'label' => $label,
				'user'  => $record['user'],
			)
		);

		self::schedule( $job->id(), 0 );

		return self::public_record( $record );
	}

	/**
	 * Whether an AI assistant may start a new job of this kind right now.
	 *
	 * @param string $kind Job kind.
	 * @return true|WP_Error
	 */
	public static function can_start( $kind ) {
		if ( class_exists( 'Revertix_Admin_Bar' ) && Revertix_Admin_Bar::is_staging() ) {
			return new WP_Error(
				'revertix_staging_site',
				__( 'This is a Revertix staging site. AI assistants can only read information here; start backups and staging sites from the live site.', 'revertix' ),
				array( 'status' => 403 )
			);
		}

		$problem = Revertix_Requirements::first_problem();
		if ( '' !== $problem ) {
			return new WP_Error( 'revertix_environment', Revertix_Abilities::redact( $problem ), array( 'status' => 500 ) );
		}

		$running = self::running_job();
		if ( null !== $running ) {
			// Name the job only when an assistant started it: the id of a job
			// started in the admin is not the assistant's business.
			if ( null !== self::get( $running ) ) {
				return new WP_Error(
					'revertix_busy',
					sprintf(
						/* translators: %s: job id. */
						__( 'Another Revertix operation is already running (job %s). Only one runs at a time - wait until it has finished, then try again.', 'revertix' ),
						$running
					),
					array(
						'status' => 409,
						'job_id' => $running,
					)
				);
			}
			return new WP_Error(
				'revertix_busy',
				__( 'Another Revertix operation, started from the Revertix screen, is running. Only one runs at a time - wait until it has finished, then try again.', 'revertix' ),
				array( 'status' => 409 )
			);
		}

		/**
		 * Filter how many jobs AI assistants may start in 24 hours.
		 *
		 * @param int    $limit Default 10.
		 * @param string $kind  Job kind being started.
		 */
		$limit = (int) apply_filters( 'revertix_ai_daily_job_limit', 10, $kind );
		if ( $limit > 0 && self::started_in_last_day() >= $limit ) {
			return new WP_Error(
				'revertix_daily_limit',
				sprintf(
					/* translators: %d: number of jobs. */
					__( 'AI assistants have already started %d Revertix operations in the last 24 hours, the daily limit. Start more from the Revertix screen, or try again later.', 'revertix' ),
					$limit
				),
				array( 'status' => 429 )
			);
		}

		$space = self::check_disk_space( $kind );
		if ( is_wp_error( $space ) ) {
			return $space;
		}

		return true;
	}

	/**
	 * Refuse to start when the disk could fill up (see needed_space()). When
	 * the server does not report its free space, an assistant may not start
	 * anything: a full disk can take the whole site down, and there is nothing
	 * to judge by. People can still start operations from the Revertix screen.
	 *
	 * @param string $kind Job kind.
	 * @return true|WP_Error
	 */
	public static function check_disk_space( $kind ) {
		$dir  = ( 'staging' === $kind ) ? untrailingslashit( Revertix_Filesystem::root() ) : untrailingslashit( Revertix_Storage::base_dir() );
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors

		if ( false === $free ) {
			/**
			 * Filter whether AI assistants may start operations on a server that
			 * does not report its free disk space.
			 *
			 * @param bool   $allow Default false.
			 * @param string $kind  Job kind.
			 */
			if ( apply_filters( 'revertix_ai_allow_unknown_disk_space', false, $kind ) ) {
				return true;
			}
			return new WP_Error(
				'revertix_disk_space_unknown',
				__( 'This server does not report its free disk space, so an AI assistant cannot safely start operations here. Start them from the Revertix screen instead.', 'revertix' ),
				array( 'status' => 507 )
			);
		}

		$need = self::needed_space( $kind );
		if ( (float) $free >= (float) $need ) {
			return true;
		}

		return new WP_Error(
			'revertix_disk_space',
			sprintf(
				/* translators: 1: free space, 2: space needed. */
				__( 'Not enough free disk space to start safely: %1$s free, at least %2$s needed. Free up space (for example delete old backups from the Revertix screen), then try again.', 'revertix' ),
				revertix_size( (int) $free, 1 ),
				revertix_size( (int) $need, 1 )
			),
			array( 'status' => 507 )
		);
	}

	/**
	 * Bytes that must be free before an AI assistant may start a job.
	 *
	 * The size of the largest recent backup is the best guide to what one more
	 * copy of the site needs: twice that for a backup or an export, and four
	 * times for a staging site, whose files are copied unpacked. With no backup
	 * to judge by, at least 2 GB. Never less than the filtered minimum (500 MB).
	 *
	 * @param string $kind Job kind.
	 * @return int
	 */
	public static function needed_space( $kind ) {
		$reference = 0;
		foreach ( array_slice( Revertix_Backup::all(), 0, 5 ) as $backup ) {
			if ( ! empty( $backup['size'] ) ) {
				$reference = max( $reference, (int) $backup['size'] );
			}
		}

		/**
		 * Filter the minimum free disk space (bytes) required before an AI
		 * assistant may start a job.
		 *
		 * @param int    $minimum Default 500 MB.
		 * @param string $kind    Job kind.
		 */
		$minimum = (int) apply_filters( 'revertix_ai_min_free_bytes', 500 * MB_IN_BYTES, $kind );

		if ( 0 === $reference ) {
			return max( $minimum, 2 * GB_IN_BYTES );
		}

		$factor = ( 'staging' === $kind ) ? 4 : 2;
		return max( $minimum, $factor * $reference );
	}

	/**
	 * The id of a Revertix job that is running right now (started anywhere),
	 * or null. Jobs untouched for STALE_SECONDS are ignored as abandoned.
	 *
	 * @return string|null
	 */
	public static function running_job() {
		$tmp = Revertix_Storage::sub_dir( 'tmp' );
		if ( ! is_dir( $tmp ) ) {
			return null;
		}

		$cutoff = time() - self::STALE_SECONDS;
		foreach ( (array) glob( $tmp . '*/state.json' ) as $file ) {
			if ( ! is_file( $file ) || (int) filemtime( $file ) < $cutoff ) {
				continue;
			}
			$state = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( is_array( $state ) && isset( $state['status'] ) && Revertix_Job::STATUS_RUNNING === $state['status'] && ! empty( $state['id'] ) ) {
				return (string) $state['id'];
			}
		}

		return null;
	}

	/* ---------------------------------------------------------------------
	 * Background runner
	 * ------------------------------------------------------------------- */

	/**
	 * Plugin deactivated: stop the background runs of AI-started jobs.
	 */
	public static function deactivate() {
		wp_unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Schedule the next background slice and nudge WP-Cron to run it.
	 *
	 * @param string $id    Job id.
	 * @param int    $delay Seconds from now.
	 */
	public static function schedule( $id, $delay ) {
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time() + max( 0, (int) $delay ), self::CRON_HOOK, array( $id ) );
		}
		if ( ! wp_doing_cron() && function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * WP-Cron callback: work on an AI-started job for a bounded time, then
	 * schedule the next run if it is not finished.
	 *
	 * @param string $id Job id.
	 */
	public static function cron_run( $id ) {
		$id     = Revertix_Job::sanitize_id( $id );
		$record = self::get( $id );
		if ( null === $record || Revertix_Job::STATUS_RUNNING !== $record['status'] ) {
			return; // Not ours, or already finished.
		}

		// Switching the option off also stops what assistants already started.
		if ( ! Revertix_Abilities::actions_enabled() ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
			self::finish( $record, 'cancelled', __( 'Stopped: AI assistants may no longer start operations on this site (Revertix > Settings).', 'revertix' ) );
			Revertix_Job::cancel( $id );
			Revertix_Log::info(
				'AI-started job stopped: AI assistant actions were switched off.',
				array(
					'job'  => $id,
					'kind' => $record['kind'],
				)
			);
			return;
		}

		self::work( $id, self::runner_seconds() );
	}

	/**
	 * Work on an AI-started job for up to $seconds, record its progress, and
	 * schedule another background run when it is not finished.
	 *
	 * @param string $id      Job id.
	 * @param float  $seconds Wall-clock budget.
	 * @return array|null The job's public record, or null when unknown.
	 */
	public static function work( $id, $seconds ) {
		$record = self::get( $id );
		if ( null === $record ) {
			return null;
		}

		$job = Revertix_Job::load( $id );
		if ( ! $job ) {
			if ( Revertix_Job::STATUS_RUNNING === $record['status'] ) {
				$record = self::finish( $record, Revertix_Job::STATUS_ERROR, __( 'The operation stopped: its working files are gone (it was cancelled or cleaned up).', 'revertix' ) );
			}
			return self::public_record( $record );
		}

		$start  = microtime( true );
		$status = $job->public_status();
		do {
			$status = $job->run();
			if ( ! empty( $status['busy'] ) ) {
				break; // Someone else is working on it right now.
			}
		} while ( Revertix_Job::STATUS_RUNNING === $status['status'] && ( microtime( true ) - $start ) < $seconds );

		$record = self::absorb( $record, $status );

		if ( Revertix_Job::STATUS_RUNNING === $record['status'] ) {
			self::schedule( $id, 5 );
		}

		return self::public_record( $record );
	}

	/**
	 * Seconds one background run may work, kept well inside the PHP time limit
	 * (a fatal timeout would otherwise mark the job as failed).
	 *
	 * @return float
	 */
	protected static function runner_seconds() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$max   = (float) apply_filters( 'revertix_ai_runner_seconds', 40.0 );
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit > 0 ) {
			$max = min( $max, max( 5.0, $limit * 0.5 ) );
		}
		return $max;
	}

	/* ---------------------------------------------------------------------
	 * Status / cancel
	 * ------------------------------------------------------------------- */

	/**
	 * Current status of an AI-started job (refreshed from the job itself while
	 * its files exist). Only reads: it never moves the job on - the background
	 * runner does that, and revertix/continue-job when WP-Cron does not run.
	 *
	 * @param string $id Job id.
	 * @return array|WP_Error
	 */
	public static function status( $id ) {
		$id     = Revertix_Job::sanitize_id( $id );
		$record = self::get( $id );
		if ( null === $record ) {
			return self::unknown_job( $id );
		}

		if ( Revertix_Job::STATUS_RUNNING === $record['status'] ) {
			$job = Revertix_Job::load( $id );
			if ( $job ) {
				$record = self::absorb( $record, $job->public_status() );
			} else {
				$record = self::finish( $record, Revertix_Job::STATUS_ERROR, __( 'The operation stopped: its working files are gone (it was cancelled or cleaned up).', 'revertix' ) );
			}
		}

		$out = self::public_record( $record );
		if ( Revertix_Job::STATUS_RUNNING === $record['status'] && ! wp_next_scheduled( self::CRON_HOOK, array( $id ) ) && time() - (int) $record['updated'] > 60 ) {
			$out['next_step'] = __( 'The background run seems stuck (WP-Cron may not be running on this site). Call revertix/continue-job to keep it going.', 'revertix' );
		}
		return $out;
	}

	/**
	 * Cancel a job an AI assistant started. Jobs started in the admin are not
	 * the assistant's to cancel.
	 *
	 * @param string $id Job id.
	 * @return array|WP_Error
	 */
	public static function cancel( $id ) {
		$id     = Revertix_Job::sanitize_id( $id );
		$record = self::get( $id );
		if ( null === $record ) {
			return self::unknown_job( $id );
		}

		if ( Revertix_Job::STATUS_RUNNING !== $record['status'] ) {
			return self::public_record( $record ); // Nothing left to cancel.
		}

		// Record the outcome first: a background run that is finishing its slice
		// right now then sees the job closed and does not overwrite it.
		wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
		$record = self::finish( $record, 'cancelled', __( 'Cancelled by the AI assistant.', 'revertix' ) );
		Revertix_Job::cancel( $id );

		Revertix_Log::info(
			'AI assistant cancelled a job.',
			array(
				'job'  => $id,
				'kind' => $record['kind'],
				'user' => self::user_login(),
			)
		);

		return self::public_record( $record );
	}

	/**
	 * Error for an id that is not an AI-started job.
	 *
	 * @param string $id Job id.
	 * @return WP_Error
	 */
	protected static function unknown_job( $id ) {
		return new WP_Error(
			'revertix_not_found',
			sprintf(
				/* translators: %s: job id. */
				__( 'No operation started by an AI assistant has the id "%s". Only operations started through the Revertix abilities can be followed or cancelled here.', 'revertix' ),
				$id
			),
			array( 'status' => 404 )
		);
	}

	/* ---------------------------------------------------------------------
	 * Registry
	 * ------------------------------------------------------------------- */

	/**
	 * All registry records, keyed by job id.
	 *
	 * @return array<string,array>
	 */
	protected static function records() {
		// Always read the stored registry, not this request's cached copy: a
		// background run lasts a while, and a cancel or a new job may have been
		// recorded by another request in the meantime.
		wp_cache_delete( self::OPTION, 'options' );
		$records = get_option( self::OPTION, array() );
		return is_array( $records ) ? $records : array();
	}

	/**
	 * One registry record, or null.
	 *
	 * @param string $id Job id.
	 * @return array|null
	 */
	public static function get( $id ) {
		$records = self::records();
		return ( '' !== $id && isset( $records[ $id ] ) && is_array( $records[ $id ] ) ) ? $records[ $id ] : null;
	}

	/**
	 * Store a record (and drop old ones).
	 *
	 * @param array $record Record.
	 */
	protected static function put( array $record ) {
		// Read, change and write the registry under the lock, so two requests
		// (the background run, a status check, a cancel) never undo each other.
		self::with_lock(
			static function () use ( $record ) {
				self::put_locked( $record );
			}
		);
	}

	/**
	 * The body of put(), run while holding the lock.
	 *
	 * @param array $record Record.
	 */
	protected static function put_locked( array $record ) {
		$records                  = self::records();
		$records[ $record['id'] ] = $record;

		$cutoff  = time() - self::KEEP_SECONDS;
		$records = array_filter(
			$records,
			static function ( $r ) use ( $cutoff ) {
				return is_array( $r ) && (int) $r['started'] >= $cutoff;
			}
		);
		uasort(
			$records,
			static function ( $a, $b ) {
				return (int) $b['started'] <=> (int) $a['started'];
			}
		);
		$records = array_slice( $records, 0, self::KEEP_RECORDS, true );

		update_option( self::OPTION, $records, false );
	}

	/**
	 * How many jobs AI assistants started in the last 24 hours.
	 *
	 * @return int
	 */
	public static function started_in_last_day() {
		$cutoff = time() - DAY_IN_SECONDS;
		$count  = 0;
		foreach ( self::records() as $record ) {
			if ( (int) $record['started'] >= $cutoff ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Copy a job's public status into its record (and close it when it ended).
	 *
	 * @param array $record Record.
	 * @param array $status Revertix_Job::public_status().
	 * @return array Updated record.
	 */
	protected static function absorb( array $record, array $status ) {
		return self::with_lock(
			static function () use ( $record, $status ) {
				return self::absorb_locked( $record, $status );
			}
		);
	}

	/**
	 * The body of absorb(), run while holding the lock.
	 *
	 * @param array $record Record.
	 * @param array $status Revertix_Job::public_status().
	 * @return array Updated record.
	 */
	protected static function absorb_locked( array $record, array $status ) {
		$stored = self::get( $record['id'] );
		if ( null !== $stored && Revertix_Job::STATUS_RUNNING !== $stored['status'] ) {
			return $stored; // Already closed (e.g. cancelled) by another request.
		}

		$record['stage']   = isset( $status['stage'] ) ? (string) $status['stage'] : $record['stage'];
		$record['percent'] = isset( $status['percent'] ) ? (int) $status['percent'] : $record['percent'];
		$record['message'] = isset( $status['message'] ) ? (string) $status['message'] : $record['message'];
		$record['updated'] = time();

		$new = isset( $status['status'] ) ? (string) $status['status'] : $record['status'];

		if ( Revertix_Job::STATUS_RUNNING !== $new ) {
			$record['result'] = self::safe_result( $record['kind'], isset( $status['result'] ) ? (array) $status['result'] : array(), $record['id'] );
			return self::finish( $record, $new, $record['message'] );
		}

		self::put( $record );
		return $record;
	}

	/**
	 * Close a record with a final status.
	 *
	 * @param array  $record  Record.
	 * @param string $status  'complete', 'error' or 'cancelled'.
	 * @param string $message Final message.
	 * @return array
	 */
	protected static function finish( array $record, $status, $message ) {
		return self::with_lock(
			static function () use ( $record, $status, $message ) {
				return self::finish_locked( $record, $status, $message );
			}
		);
	}

	/**
	 * The body of finish(), run while holding the lock.
	 *
	 * @param array  $record  Record.
	 * @param string $status  Final status.
	 * @param string $message Final message.
	 * @return array
	 */
	protected static function finish_locked( array $record, $status, $message ) {
		$stored = self::get( $record['id'] );
		if ( null !== $stored && Revertix_Job::STATUS_RUNNING !== $stored['status'] ) {
			return $stored; // Closed once already: the first outcome stands.
		}

		$record['status']   = (string) $status;
		$record['message']  = (string) $message;
		$record['finished'] = time();
		$record['updated']  = time();
		if ( Revertix_Job::STATUS_COMPLETE === $status ) {
			$record['percent'] = 100;
		}
		self::put( $record );

		if ( 'cancelled' !== $status ) {
			$log = Revertix_Job::STATUS_COMPLETE === $status ? 'info' : 'warning';
			Revertix_Log::$log(
				Revertix_Job::STATUS_COMPLETE === $status ? 'AI-started job finished.' : 'AI-started job ended with an error.',
				array(
					'job'     => $record['id'],
					'kind'    => $record['kind'],
					'message' => $record['message'],
				)
			);
		}

		return $record;
	}

	/**
	 * Keep only what is safe to hand to an assistant from a job's result: never
	 * a download link, a path or a token.
	 *
	 * @param string $kind   Job kind.
	 * @param array  $result Job result.
	 * @param string $id     Job id.
	 * @return array<string,string|int>
	 */
	protected static function safe_result( $kind, array $result, $id ) {
		$out = array();

		if ( 'backup' === $kind || 'export' === $kind ) {
			$entry = ( 'backup' === $kind ) ? Revertix_Backup::get( $id ) : Revertix_Package_Registry::get( $id );
			if ( is_array( $entry ) ) {
				$out[ 'backup' === $kind ? 'backup_id' : 'package_id' ] = (string) $id;
				$out['name']       = isset( $entry['name'] ) ? (string) $entry['name'] : '';
				$out['size_bytes'] = isset( $entry['size'] ) ? (int) $entry['size'] : 0;
				$out['size']       = revertix_size( $out['size_bytes'], 1 );
			}
		} elseif ( 'staging' === $kind ) {
			foreach ( array( 'slug', 'name', 'url' ) as $key ) {
				if ( isset( $result[ $key ] ) ) {
					$out[ $key ] = (string) $result[ $key ];
				}
			}
		}

		/**
		 * Filter the result an AI assistant sees for a finished job. Add-ons use
		 * it for their own job kinds. Never add paths, links or secrets.
		 *
		 * @param array  $out    Safe result.
		 * @param string $kind   Job kind.
		 * @param array  $result The job's own result.
		 * @param string $id     Job id.
		 */
		$out = apply_filters( 'revertix_ai_job_result', $out, $kind, $result, $id );

		return is_array( $out ) ? $out : array();
	}

	/**
	 * The record as an assistant sees it.
	 *
	 * @param array $record Record.
	 * @return array
	 */
	public static function public_record( array $record ) {
		$running = Revertix_Job::STATUS_RUNNING === $record['status'];

		if ( $running ) {
			$next = __( 'Still running in the background. Call revertix/get-job-status again in about 10 seconds to follow it; there is no need to keep the connection open.', 'revertix' );
		} elseif ( Revertix_Job::STATUS_COMPLETE === $record['status'] ) {
			$next = __( 'Finished successfully.', 'revertix' );
		} else {
			$next = __( 'Not finished. See the message and the Revertix log (revertix/get-log) for details.', 'revertix' );
		}

		return array(
			'job_id'    => (string) $record['id'],
			'kind'      => (string) $record['kind'],
			'status'    => (string) $record['status'],
			'stage'     => (string) $record['stage'],
			'percent'   => (int) $record['percent'],
			'message'   => Revertix_Abilities::redact( (string) $record['message'] ),
			'started'   => gmdate( 'c', (int) $record['started'] ),
			'finished'  => $record['finished'] ? gmdate( 'c', (int) $record['finished'] ) : '',
			'result'    => (object) ( is_array( $record['result'] ) ? $record['result'] : array() ),
			'next_step' => $next,
		);
	}

	/* ---------------------------------------------------------------------
	 * Lock
	 * ------------------------------------------------------------------- */

	/**
	 * How many times this request holds the lock (it is re-entrant).
	 *
	 * @var int
	 */
	protected static $lock_depth = 0;

	/**
	 * Whether this request holds a real database lock (false where the
	 * database does not offer GET_LOCK: then it runs unlocked, as before).
	 *
	 * @var bool
	 */
	protected static $lock_real = false;

	/**
	 * Take the AI job lock: a MySQL named lock, which the database releases by
	 * itself if this request dies, so it can never be left behind.
	 *
	 * @param int $wait Seconds to wait for another request to release it.
	 * @return bool False when another request kept it for $wait seconds.
	 */
	protected static function lock( $wait ) {
		global $wpdb;

		if ( self::$lock_depth > 0 ) {
			++self::$lock_depth;
			return true;
		}

		$prev = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), max( 0, (int) $wait ) ) );
		$wpdb->suppress_errors( $prev );

		if ( null !== $got && '1' !== (string) $got ) {
			return false; // Timed out: someone else holds it.
		}

		self::$lock_real  = ( '1' === (string) $got );
		self::$lock_depth = 1;
		return true;
	}

	/**
	 * Run $fn holding the lock. If another request keeps the lock for more than
	 * five seconds, run it anyway: progress must not be lost to a slow request.
	 *
	 * @param callable $fn Work.
	 * @return mixed What $fn returns.
	 */
	protected static function with_lock( callable $fn ) {
		$locked = self::lock( 5 );
		try {
			return $fn();
		} finally {
			if ( $locked ) {
				self::unlock();
			}
		}
	}

	/**
	 * Release the AI job lock.
	 */
	protected static function unlock() {
		global $wpdb;

		if ( self::$lock_depth <= 0 ) {
			return;
		}
		--self::$lock_depth;
		if ( 0 === self::$lock_depth && self::$lock_real ) {
			$prev = $wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
			$wpdb->suppress_errors( $prev );
			self::$lock_real = false;
		}
	}

	/**
	 * Name of the lock, unique to this site's database and table prefix (MySQL
	 * allows 64 characters).
	 *
	 * @return string
	 */
	protected static function lock_name() {
		global $wpdb;
		return 'revertix_ai_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix );
	}

	/**
	 * Login of the current user ('' in cron).
	 *
	 * @return string
	 */
	protected static function user_login() {
		$user = wp_get_current_user();
		return ( $user && $user->exists() ) ? (string) $user->user_login : '';
	}
}
