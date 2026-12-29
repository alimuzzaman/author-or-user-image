<?php
/**
 * WP-CLI commands for batch competitor avatar import and exact-token lock recovery.
 *
 * @package AuthorOrUserImage
 */

namespace AuthorOrUserImage;

defined( 'ABSPATH' ) || exit;

/**
 * Manage competitor avatar imports and inspect or release lifecycle locks via WP-CLI.
 */
final class CLI {
	/**
	 * Shared singleton instance.
	 *
	 * @var CLI|null
	 */
	private static $instance = null;

	/**
	 * Image storage service.
	 *
	 * @var Image_Store
	 */
	private $store;

	/**
	 * Migration and competitor import coordinator.
	 *
	 * @var Migration
	 */
	private $migration;

	/**
	 * Construct the CLI command handler.
	 *
	 * @param Image_Store $store     Image storage service.
	 * @param Migration   $migration Migration coordinator.
	 */
	private function __construct( Image_Store $store, Migration $migration ) {
		$this->store     = $store;
		$this->migration = $migration;
	}

	/**
	 * Register WP-CLI subcommands when running under WP-CLI.
	 *
	 * @param Image_Store $store     Image storage service.
	 * @param Migration   $migration Migration coordinator.
	 * @return void
	 */
	public static function register( Image_Store $store, Migration $migration ) {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return;
		}

		self::$instance = new self( $store, $migration );

		\WP_CLI::add_command( 'zmai import sources', array( self::$instance, 'import_sources' ) );
		\WP_CLI::add_command( 'zmai import status', array( self::$instance, 'import_status' ) );
		\WP_CLI::add_command( 'zmai import run', array( self::$instance, 'import_run' ) );
		\WP_CLI::add_command( 'zmai import pause', array( self::$instance, 'import_pause' ) );
		\WP_CLI::add_command( 'zmai import resume', array( self::$instance, 'import_resume' ) );
		\WP_CLI::add_command( 'zmai import retry', array( self::$instance, 'import_retry' ) );
		\WP_CLI::add_command( 'zmai import finish', array( self::$instance, 'import_finish' ) );
		\WP_CLI::add_command( 'zmai locks list', array( self::$instance, 'locks_list' ) );
		\WP_CLI::add_command( 'zmai locks unlock', array( self::$instance, 'locks_unlock' ) );
		\WP_CLI::add_command( 'zmai regenerate', array( self::$instance, 'regenerate' ) );
		\WP_CLI::add_command( 'zmai upgrade', array( self::$instance, 'upgrade' ) );
		\WP_CLI::add_command( 'zmai avatar set', array( self::$instance, 'avatar_set' ) );
		\WP_CLI::add_command( 'zmai avatar remove', array( self::$instance, 'avatar_remove' ) );
		\WP_CLI::add_command( 'zmai avatar list', array( self::$instance, 'avatar_list' ) );
		\WP_CLI::add_command( 'zmai avatar block', array( self::$instance, 'avatar_block' ) );
		\WP_CLI::add_command( 'zmai avatar unblock', array( self::$instance, 'avatar_unblock' ) );
		\WP_CLI::add_command( 'zmai avatar blocked', array( self::$instance, 'avatar_blocked' ) );
		\WP_CLI::add_command( 'zmai avatar import-csv', array( self::$instance, 'avatar_import_csv' ) );
		\WP_CLI::add_command( 'zmai avatar export', array( self::$instance, 'avatar_export' ) );
		\WP_CLI::add_command( 'zmai avatar verify', array( self::$instance, 'avatar_verify' ) );
		\WP_CLI::add_command( 'zmai settings list', array( self::$instance, 'settings_list' ) );
		\WP_CLI::add_command( 'zmai settings set', array( self::$instance, 'settings_set' ) );
		\WP_CLI::add_command( 'zmai status', array( self::$instance, 'status' ) );
		\WP_CLI::add_command( 'zmai gravatar import', array( self::$instance, 'gravatar_import' ) );
	}

	/**
	 * List detected or supported competitor avatar import sources.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Include all supported sources, even when none are detected on this site.
	 *
	 * [--format=<format>]
	 * : Output format (table, json, csv, yaml). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function import_sources( $args, $assoc_args ) {
		$show_all = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$format   = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( ! in_array( $format, array( 'table', 'json', 'csv', 'yaml' ), true ) ) {
			\WP_CLI::error( 'Format must be table, json, csv, or yaml.' );
		}

		$detected = ( new Import_Sources( $this->store ) )->detected_sources();
		if ( is_wp_error( $detected ) ) {
			\WP_CLI::error( $detected->get_error_message() );
		}

		$registry = Import_Sources::registry();
		$items    = array();
		if ( $show_all ) {
			foreach ( $registry as $source => $name ) {
				$items[] = array(
					'source'   => $source,
					'name'     => $name,
					'detected' => isset( $detected[ $source ] ) ? 'yes' : 'no',
				);
			}
		} else {
			foreach ( $detected as $source => $name ) {
				$items[] = array(
					'source'   => $source,
					'name'     => $name,
					'detected' => 'yes',
				);
			}
		}

		\WP_CLI\Utils\format_items( $format, $items, array( 'source', 'name', 'detected' ) );
	}

	/**
	 * Show the current competitor avatar import job status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json, yaml). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function import_status( $args, $assoc_args ) {
		$format = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( ! in_array( $format, array( 'table', 'json', 'yaml' ), true ) ) {
			\WP_CLI::error( 'Format must be table, json, or yaml.' );
		}
		$job = $this->migration->import_status();
		if ( is_wp_error( $job ) ) {
			\WP_CLI::error( $job->get_error_message() );
		}

		if ( null === $job ) {
			if ( 'json' === $format ) {
				\WP_CLI::line( (string) wp_json_encode( array( 'state' => 'idle' ) ) );
			} elseif ( 'yaml' === $format ) {
				\WP_CLI\Utils\format_items( 'yaml', array( array( 'state' => 'idle' ) ), array( 'state' ) );
			} else {
				\WP_CLI::log( 'No import job recorded on this site.' );
			}
			return;
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $job ) );
			return;
		}

		$row = array(
			'id'        => $job['id'],
			'source'    => $job['source'],
			'state'     => $job['state'],
			'sweep'     => $job['sweep'],
			'revision'  => $job['revision'],
			'inspected' => $job['counts']['inspected'],
			'imported'  => $job['counts']['imported'],
			'failed'    => $job['counts']['failed'],
			'skipped'   => $job['counts']['skipped'],
		);
		\WP_CLI\Utils\format_items( $format, array( $row ), array_keys( $row ) );
	}

	/**
	 * Start or continue a competitor avatar import in bounded batches.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Source plugin key (e.g. simple-local-avatars, one-user-avatar, wp-user-avatars, metronet-profile-picture).
	 *
	 * [--max-batches=<n>]
	 * : Maximum batches to execute in this invocation (0 = run until non-running). Default: 0.
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function import_run( $args, $assoc_args ) {
		$source = isset( $args[0] ) ? (string) $args[0] : '';
		if ( ! isset( Import_Sources::registry()[ $source ] ) ) {
			\WP_CLI::error( 'Unknown import source. Run "wp zmai import sources --all" to list supported sources.' );
		}

		$max_batches = 0;
		if ( isset( $assoc_args['max-batches'] ) ) {
			if ( is_bool( $assoc_args['max-batches'] ) || ! is_scalar( $assoc_args['max-batches'] ) ) {
				\WP_CLI::error( 'Invalid --max-batches value. Provide a non-negative integer.' );
			}
			$raw_max = (string) $assoc_args['max-batches'];
			if ( ! preg_match( '/^(0|[1-9][0-9]*)$/D', $raw_max ) ) {
				\WP_CLI::error( 'Invalid --max-batches value. Provide a non-negative integer.' );
			}
			$max_batches = (int) $raw_max;
		}

		$format = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			\WP_CLI::error( 'Format must be table or json.' );
		}

		$job = $this->migration->import_status();
		if ( is_wp_error( $job ) ) {
			\WP_CLI::error( $job->get_error_message() );
		}

		if ( ! $job || 'complete' === $job['state'] ) {
			$job = $this->migration->start_import( $source, wp_generate_uuid4(), $job ? (int) $job['revision'] : 0 );
		} elseif ( 'running' !== $job['state'] || $source !== $job['source'] ) {
			\WP_CLI::error(
				sprintf(
					'Cannot run "%1$s" while job %2$s (%3$s) is in state "%4$s". Use resume, retry, finish, or recovery first.',
					$source,
					$job['id'],
					$job['source'],
					$job['state']
				)
			);
		}

		if ( is_wp_error( $job ) ) {
			\WP_CLI::error( $job->get_error_message() );
		}

		$batches = 0;
		$limit   = $max_batches > 0 ? $max_batches : 10000;
		while ( is_array( $job ) && 'running' === $job['state'] && $batches < $limit ) {
			$next = $this->migration->run_import_batch( $job['id'], $job['revision'] );
			if ( is_wp_error( $next ) ) {
				$job = $next;
				break;
			}
			$job = $next;
			++$batches;
			if ( function_exists( '\WP_CLI\Utils\wp_clear_object_cache' ) ) {
				\WP_CLI\Utils\wp_clear_object_cache();
			}
		}

		if ( is_wp_error( $job ) ) {
			\WP_CLI::error( $job->get_error_message() );
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $job ) );
			if ( 'recovery_required' === $job['state'] ) {
				\WP_CLI::error( 'Import entered recovery_required state.' );
			}
			return;
		}

		\WP_CLI::log(
			sprintf(
				'Job %1$s (%2$s): state=%3$s inspected=%4$d imported=%5$d failed=%6$d skipped=%7$d',
				$job['id'],
				$job['source'],
				$job['state'],
				$job['counts']['inspected'],
				$job['counts']['imported'],
				$job['counts']['failed'],
				$job['counts']['skipped']
			)
		);

		if ( 'complete' === $job['state'] ) {
			\WP_CLI::success( 'Import completed.' );
		} elseif ( 'recovery_required' === $job['state'] ) {
			\WP_CLI::error( 'Import stopped in recovery_required state. Reconcile retained locks before continuing.' );
		} elseif ( 'paused_with_failures' === $job['state'] ) {
			\WP_CLI::warning( 'Import paused with temporary failures. Run "wp zmai import retry" or "wp zmai import finish".' );
		} elseif ( 'paused' === $job['state'] ) {
			\WP_CLI::warning( 'Import was paused. Run "wp zmai import resume" or "wp zmai import finish".' );
		} elseif ( $max_batches > 0 ) {
			\WP_CLI::warning( 'Stopped after reaching --max-batches limit; job remains running.' );
		} else {
			\WP_CLI::warning( 'Stopped after reaching the 10000-batch safety cap; re-run "wp zmai import run" to continue.' );
		}
	}

	/**
	 * Pause the current running import job.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function import_pause( $args, $assoc_args ) {
		$this->run_job_transition( 'pause', $assoc_args );
	}

	/**
	 * Resume the current paused import job.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function import_resume( $args, $assoc_args ) {
		$this->run_job_transition( 'resume', $assoc_args );
	}

	/**
	 * Retry a paused_with_failures import job from the start of a new sweep.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function import_retry( $args, $assoc_args ) {
		$this->run_job_transition( 'retry', $assoc_args );
	}

	/**
	 * Finish a paused or paused_with_failures import job without retrying.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function import_finish( $args, $assoc_args ) {
		$this->run_job_transition( 'finish', $assoc_args );
	}

	/**
	 * List active or retained lifecycle locks on the current site.
	 *
	 * ## OPTIONS
	 *
	 * [--show-tokens]
	 * : Include exact lock ownership tokens in the output.
	 *
	 * [--format=<format>]
	 * : Output format (table, json, csv, yaml). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function locks_list( $args, $assoc_args ) {
		$show_tokens = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'show-tokens', false );
		$format      = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( ! in_array( $format, array( 'table', 'json', 'csv', 'yaml' ), true ) ) {
			\WP_CLI::error( 'Format must be table, json, csv, or yaml.' );
		}

		$locks = $this->store->get_lock()->inspect_locks();
		if ( is_wp_error( $locks ) ) {
			\WP_CLI::error( $locks->get_error_message() );
		}

		try {
			$release_failed = (bool) $this->store->read_value( 0, '', Migration::RELEASE_FAILED_OPTION );
		} catch ( \Throwable $error ) {
			\WP_CLI::error( $this->store->storage_error()->get_error_message() );
		}

		if ( $release_failed ) {
			\WP_CLI::warning( 'Option zmai_migration_release_failed is set on this site.' );
		}

		$rows = array();
		foreach ( $locks as $lock ) {
			$row = array(
				'name'     => $lock['name'],
				'scope'    => $lock['scope'],
				'owner_id' => $lock['owner_id'],
				'table'    => $lock['table'],
			);
			if ( $show_tokens ) {
				$row['token'] = $lock['token'];
			}
			$rows[] = $row;
		}

		$fields = $show_tokens ? array( 'name', 'scope', 'owner_id', 'token', 'table' ) : array( 'name', 'scope', 'owner_id', 'table' );
		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Conditionally release a retained lifecycle lock using its exact ownership token.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Lock option name (must begin with zmai_avatar_lock_).
	 *
	 * --token=<token>
	 * : Exact byte-for-byte ownership token from the lock row.
	 *
	 * [--yes]
	 * : Confirm that all PHP writers are quiescent and incomplete media files were reconciled.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function locks_unlock( $args, $assoc_args ) {
		global $wpdb;

		$name  = isset( $args[0] ) ? (string) $args[0] : '';
		$token = isset( $assoc_args['token'] ) && is_string( $assoc_args['token'] ) ? $assoc_args['token'] : '';
		$yes   = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'yes', false );

		if ( '' === $name || 0 !== strpos( $name, 'zmai_avatar_lock_' ) ) {
			\WP_CLI::error( 'Provide a valid zmai_avatar_lock_* option name.' );
		}
		if ( '' === $token ) {
			\WP_CLI::error( 'Provide the exact lock token via --token=<token>.' );
		}
		if ( ! $yes ) {
			\WP_CLI::error( 'Pass --yes after confirming all writers are quiescent and incomplete files are reconciled.' );
		}

		$released = $this->store->get_lock()->release_lock(
			array(
				'table' => (string) $wpdb->options,
				'name'  => $name,
				'token' => $token,
			)
		);
		if ( is_wp_error( $released ) ) {
			\WP_CLI::error( 'Lock was not released. Confirm the lock name and exact token.' );
		}

		if ( 'zmai_avatar_lock_migration' === $name ) {
			delete_option( Migration::RELEASE_FAILED_OPTION );
		}

		\WP_CLI::success( sprintf( 'Released lock %s.', $name ) );
	}

	/**
	 * Finish the data upgrade for the installed plugin version on the current site.
	 *
	 * Makes avatar attachments from before 3.3.1 private and moves legacy avatar files into
	 * the Media Library. The same upgrade runs through WP-Cron and when an administrator
	 * opens wp-admin; this command finishes it in one go.
	 *
	 * ## OPTIONS
	 *
	 * [--passes=<number>]
	 * : Most upgrade passes to run. Each pass is bounded. Default: 50.
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function upgrade( $args, $assoc_args ) {
		unset( $args );
		$format = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$passes = \WP_CLI\Utils\get_flag_value( $assoc_args, 'passes', '50' );
		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			\WP_CLI::error( 'Format must be table or json.' );
		}
		if ( ! is_scalar( $passes ) || 1 !== preg_match( '/^[1-9][0-9]{0,3}$/D', (string) $passes ) ) {
			\WP_CLI::error( 'Provide a positive integer for --passes.' );
		}
		$passes = (int) $passes;
		if ( $this->migration->has_release_failure() ) {
			\WP_CLI::error( 'An earlier upgrade left its lock behind. Run "wp zmai locks list", confirm no upgrade is running, and release it with "wp zmai locks unlock" first.' );
		}

		$is_current = function () {
			$this->store->clear_option_cache( Image_Store::VERSION_OPTION );
			return version_compare( (string) get_option( Image_Store::VERSION_OPTION, '0' ), ZMAI_VERSION, '>=' );
		};
		$ran        = 0;
		while ( $ran < $passes && ! $is_current() ) {
			$this->migration->maybe_migrate();
			++$ran;
		}

		$public = $this->store->count_public_owned_attachments();
		$report = array(
			'plugin_version'     => ZMAI_VERSION,
			'data_version'       => (string) get_option( Image_Store::VERSION_OPTION, '0' ),
			'passes'             => $ran,
			'public_attachments' => is_wp_error( $public ) ? 'unknown' : $public,
			'complete'           => $is_current(),
		);
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $report ) );
		} else {
			\WP_CLI\Utils\format_items( 'table', array( $report ), array_keys( $report ) );
		}
		if ( ! $report['complete'] ) {
			\WP_CLI::error( 'The upgrade did not finish. Another process may hold a lock, or a legacy file keeps failing. Run the command again, and check "wp zmai locks list" if it still stops here.' );
		}
		$this->avatar_success( $format, $ran > 0 ? 'Avatar data is upgraded.' : 'Avatar data was already up to date.' );
	}

	/**
	 * Regenerate square 1x and 2x avatar renditions to match the current configured avatar size.
	 *
	 * Preserves each avatar's saved focal-point crop and protects any shared file referenced by
	 * another attachment size. Note: use --user-ids rather than WP-CLI's global --user flag.
	 *
	 * ## OPTIONS
	 *
	 * [--user-ids=<ids>]
	 * : Comma-separated positive user IDs to regenerate.
	 *
	 * [--default-only]
	 * : Regenerate only the site default avatar.
	 *
	 * [--role=<slug>]
	 * : Regenerate only the default avatar for one role slug.
	 *
	 * [--force]
	 * : Rebuild squares even when they already match the configured avatar size.
	 *
	 * [--dry-run]
	 * : Inspect avatars and report what would be regenerated without changing files or metadata.
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function regenerate( $args, $assoc_args ) {
		unset( $args );
		$has_user_ids = isset( $assoc_args['user-ids'] );
		$default_only = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'default-only', false );
		$has_role     = isset( $assoc_args['role'] );
		$force        = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
		$dry_run      = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$format       = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			\WP_CLI::error( 'Format must be table or json.' );
		}

		$scope_flags = ( $has_user_ids ? 1 : 0 ) + ( $default_only ? 1 : 0 ) + ( $has_role ? 1 : 0 );
		if ( $scope_flags > 1 ) {
			\WP_CLI::error( 'Specify at most one of --user-ids, --default-only, or --role.' );
		}

		$explicit_user_ids = array();
		if ( $has_user_ids ) {
			if ( ! is_string( $assoc_args['user-ids'] ) || '' === trim( $assoc_args['user-ids'] ) ) {
				\WP_CLI::error( 'Provide one or more comma-separated positive integer IDs for --user-ids.' );
			}
			foreach ( explode( ',', $assoc_args['user-ids'] ) as $piece ) {
				$piece = trim( $piece );
				if ( 1 !== preg_match( '/^[1-9][0-9]*$/D', $piece ) ) {
					\WP_CLI::error( 'Invalid --user-ids value. Provide comma-separated positive integer user IDs.' );
				}
				$explicit_user_ids[] = (int) $piece;
			}
			$explicit_user_ids = array_values( array_unique( $explicit_user_ids ) );
		}

		$target_role = '';
		if ( $has_role ) {
			$target_role = is_string( $assoc_args['role'] ) ? trim( $assoc_args['role'] ) : '';
			if ( ! $this->store->is_valid_role_slug( $target_role ) ) {
				\WP_CLI::error( 'Invalid --role slug.' );
			}
		}

		$counts = array(
			'size'              => $this->store->get_size(),
			'dry_run'           => $dry_run,
			'inspected'         => 0,
			'regenerated'       => 0,
			'would_regenerate'  => 0,
			'skipped'           => 0,
			'missing_file'      => 0,
			'busy'              => 0,
			'failed'            => 0,
			'recovery_required' => 0,
		);

		$record = static function ( $outcome ) use ( &$counts ) {
			++$counts['inspected'];
			if ( is_wp_error( $outcome ) ) {
				$code = $outcome->get_error_code();
				$data = $outcome->get_error_data();
				if ( 'zmai_busy' === $code ) {
					++$counts['busy'];
				} elseif ( is_array( $data ) && ! empty( $data['recovery'] ) ) {
					++$counts['recovery_required'];
				} else {
					++$counts['failed'];
				}
				return;
			}
			$status = is_array( $outcome ) && isset( $outcome['status'] ) ? (string) $outcome['status'] : 'failed';
			if ( 'regenerated' === $status ) {
				++$counts['regenerated'];
			} elseif ( 'would_regenerate' === $status ) {
				++$counts['would_regenerate'];
			} elseif ( 'missing_file' === $status ) {
				++$counts['missing_file'];
			} elseif ( in_array( $status, array( 'skipped', 'none' ), true ) ) {
				++$counts['skipped'];
			} else {
				++$counts['failed'];
			}
		};

		if ( $default_only ) {
			$record( $this->store->regenerate_avatar( 0, $force, $dry_run ) );
		} elseif ( $has_role ) {
			$record( $this->store->regenerate_role_default( $target_role, $force, $dry_run ) );
		} elseif ( $has_user_ids ) {
			foreach ( $explicit_user_ids as $uid ) {
				$record( $this->store->regenerate_avatar( $uid, $force, $dry_run ) );
			}
		} else {
			if ( $this->store->get_default_attachment_id() > 0 ) {
				$record( $this->store->regenerate_avatar( 0, $force, $dry_run ) );
			}
			foreach ( array_keys( $this->store->get_role_defaults() ) as $role_slug ) {
				$record( $this->store->regenerate_role_default( $role_slug, $force, $dry_run ) );
			}
			$last_id = 0;
			while ( true ) {
				$batch = $this->avatar_user_ids_batch( $last_id, 50 );
				if ( ! $batch ) {
					break;
				}
				foreach ( $batch as $uid ) {
					$record( $this->store->regenerate_avatar( (int) $uid, $force, $dry_run ) );
					$last_id = (int) $uid;
				}
				Image_Store::reset_request_cache();
				if ( function_exists( '\WP_CLI\Utils\wp_clear_object_cache' ) ) {
					\WP_CLI\Utils\wp_clear_object_cache();
				}
				if ( count( $batch ) < 50 ) {
					break;
				}
			}
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $counts ) );
			if ( $counts['recovery_required'] > 0 || $counts['failed'] > 0 ) {
				\WP_CLI::error( 'One or more avatars failed regeneration.' );
			}
			return;
		}

		\WP_CLI\Utils\format_items( 'table', array( $counts ), array_keys( $counts ) );

		if ( $counts['recovery_required'] > 0 ) {
			\WP_CLI::error( 'Regeneration stopped with recovery_required errors. Reconcile retained locks before retrying.' );
		}
		if ( $counts['failed'] > 0 ) {
			\WP_CLI::error( sprintf( 'Regeneration finished with %d failed avatar(s).', $counts['failed'] ) );
		}
		if ( $counts['busy'] > 0 || $counts['missing_file'] > 0 ) {
			\WP_CLI::warning( sprintf( 'Completed with %1$d busy owner(s) and %2$d missing local file(s).', $counts['busy'], $counts['missing_file'] ) );
			return;
		}
		\WP_CLI::success( $dry_run ? 'Dry run completed.' : 'Avatar regeneration completed.' );
	}

	/**
	 * Set a user's avatar from an image file on this server.
	 *
	 * The file is only read. A copy is checked, stripped of metadata, cropped to the centred
	 * square and stored as a private attachment, the same as an upload from the profile screen.
	 * It replaces any avatar the user already has. Accounts with uploads disabled are refused.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, login or email address.
	 *
	 * <file>
	 * : Path to a JPEG, PNG or static WebP image, up to 4096 by 4096 pixels and 8 MB, or the
	 * upload size limit of the command-line PHP when that is lower.
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar set maya /srv/photos/maya.jpg
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_set( $args, $assoc_args ) {
		$format = $this->avatar_format( $assoc_args, array( 'table', 'json' ) );
		$user   = $this->avatar_user( $args[0] ?? '' );
		$file   = isset( $args[1] ) && is_string( $args[1] ) ? $args[1] : '';
		if ( '' === $file ) {
			\WP_CLI::error( 'Provide the path of an image file.' );
		}
		$result = $this->store->save_local_file( $file, $user->ID );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		Image_Store::reset_request_cache();
		$this->avatar_report( $format, $this->avatar_row( $user ) );
		$this->avatar_success( $format, sprintf( 'Avatar set for %s.', $user->user_login ) );
	}

	/**
	 * Remove a user's avatar and its files.
	 *
	 * The user goes back to the role or site default avatar, or to Gravatar when neither is set.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, login or email address.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar remove 42 --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_remove( $args, $assoc_args ) {
		$user = $this->avatar_user( $args[0] ?? '' );
		Image_Store::reset_request_cache();
		$has = $this->store->has_avatar( $user->ID );
		// An earlier removal may have stopped before its files were deleted.
		$left = ! $has && $this->store->has_avatar_leftovers( $user->ID );
		if ( ! $has && ! $left ) {
			\WP_CLI::success( sprintf( '%s has no avatar to remove.', $user->user_login ) );
			return;
		}
		\WP_CLI::confirm( sprintf( $left ? 'An earlier removal of the avatar of %s did not finish. Delete the files that are left?' : 'Remove the avatar of %s and delete its files?', $user->user_login ), $assoc_args );
		$result = $this->store->delete_user_avatar( $user->ID );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success( sprintf( 'Avatar removed for %s.', $user->user_login ) );
	}

	/**
	 * List the users of this site who have an avatar stored by the plugin.
	 *
	 * An avatar from before version 3.0 that the data upgrade has not copied yet is still shown
	 * on the site but is not listed. "wp zmai upgrade" finishes that upgrade.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json, csv, ids, count). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar list --format=count
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_list( $args, $assoc_args ) {
		unset( $args );
		$format = $this->avatar_format( $assoc_args, array( 'table', 'json', 'csv', 'ids', 'count' ) );
		$rows   = $this->avatar_rows();

		if ( 'count' === $format ) {
			\WP_CLI::line( (string) count( $rows ) );
			return;
		}
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'user_id' ) ) );
			return;
		}
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'user_id', 'user_login', 'attachment_id', 'url' ) );
	}

	/**
	 * Print the closing "Success" line, except with a machine-readable format.
	 *
	 * WP-CLI writes that line to standard output, where it would follow the JSON or CSV and
	 * break a script that parses it.
	 *
	 * @param string $format  Output format.
	 * @param string $message Message.
	 * @return void
	 */
	private function avatar_success( $format, $message ) {
		if ( 'table' === $format ) {
			\WP_CLI::success( $message );
		}
	}

	/**
	 * Disable avatar uploads for a user and delete the avatar they have.
	 *
	 * The same as "Block" on Users > Avatar Management. The user then shows the role or site
	 * default avatar, or Gravatar when neither is set, and cannot upload a new image.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, login or email address.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar block maya --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_block( $args, $assoc_args ) {
		$user = $this->avatar_user( $args[0] ?? '' );
		Image_Store::reset_request_cache();
		// An earlier block that failed half-way can leave the avatar in place; finish it then.
		$left = $this->store->has_avatar( $user->ID ) || (int) $this->store->read_value( $user->ID, Image_Store::USER_META, '' ) > 0 || $this->store->has_avatar_leftovers( $user->ID );
		if ( $this->store->is_blocked( $user->ID ) && ! $left ) {
			\WP_CLI::success( sprintf( 'Avatar uploads are already disabled for %s.', $user->user_login ) );
			return;
		}
		\WP_CLI::confirm( sprintf( 'Disable avatar uploads for %s and delete the avatar they have?', $user->user_login ), $assoc_args );
		$result = $this->store->set_blocked( $user->ID, true );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success( sprintf( 'Avatar uploads disabled for %s.', $user->user_login ) );
	}

	/**
	 * Allow a user to upload an avatar again.
	 *
	 * The avatar that was deleted when the user was blocked is not restored.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, login or email address.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar unblock maya
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_unblock( $args, $assoc_args ) {
		unset( $assoc_args );
		$user = $this->avatar_user( $args[0] ?? '' );
		Image_Store::reset_request_cache();
		if ( ! $this->store->is_blocked( $user->ID ) ) {
			\WP_CLI::success( sprintf( 'Avatar uploads are not disabled for %s.', $user->user_login ) );
			return;
		}
		$result = $this->store->set_blocked( $user->ID, false );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::success( sprintf( 'Avatar uploads allowed again for %s.', $user->user_login ) );
	}

	/**
	 * List the users of this site who have avatar uploads disabled.
	 *
	 * A user blocked in a version before 3.0 whose block has not been upgraded yet is treated
	 * as blocked by the site but is not in this list. `wp zmai upgrade` brings them in.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json, csv, ids, count). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar blocked --format=ids
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_blocked( $args, $assoc_args ) {
		unset( $args );
		$format = $this->avatar_format( $assoc_args, array( 'table', 'json', 'csv', 'ids', 'count' ) );
		$rows   = $this->blocked_rows();

		if ( 'count' === $format ) {
			\WP_CLI::line( (string) count( $rows ) );
			return;
		}
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'user_id' ) ) );
			return;
		}
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'user_id', 'user_login' ) );
	}

	/**
	 * Show the plugin settings of this site.
	 *
	 * The same settings as Users > Avatar Management > Settings.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json, csv). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai settings list --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function settings_list( $args, $assoc_args ) {
		unset( $args );
		$format = $this->avatar_format( $assoc_args, array( 'table', 'json', 'csv' ) );
		$rows   = array();
		foreach ( $this->settings_values() as $name => $value ) {
			$rows[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'name', 'value' ) );
	}

	/**
	 * Change one plugin setting of this site.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : avatar_size, upload_policy, upload_roles, local_only_mode or delete_data_on_uninstall.
	 *
	 * <value>
	 * : avatar_size: 32 to 1024 (pixels). upload_policy: all or roles. upload_roles: role slugs
	 * separated by commas, or an empty value for none. local_only_mode: off, default or initials.
	 * delete_data_on_uninstall: yes or no.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai settings set avatar_size 200
	 *     wp zmai settings set upload_roles author,editor
	 *     wp zmai settings set upload_policy roles
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function settings_set( $args, $assoc_args ) {
		unset( $assoc_args );
		$name    = isset( $args[0] ) && is_string( $args[0] ) ? $args[0] : '';
		$value   = isset( $args[1] ) && is_scalar( $args[1] ) ? trim( (string) $args[1] ) : null;
		$current = $this->settings_values();
		if ( ! isset( $current[ $name ] ) ) {
			\WP_CLI::error( sprintf( 'Setting must be one of: %s.', implode( ', ', array_keys( $current ) ) ) );
		}
		if ( null === $value ) {
			\WP_CLI::error( 'Provide a value.' );
		}

		$policy = new Upload_Policy( $this->store );
		$result = true;
		if ( 'avatar_size' === $name ) {
			if ( 1 !== preg_match( '/^[1-9][0-9]{1,3}$/D', $value ) || (int) $value < 32 || (int) $value > 1024 ) {
				\WP_CLI::error( 'avatar_size must be a whole number from 32 to 1024.' );
			}
			$this->store->update_size( (int) $value );
		} elseif ( 'delete_data_on_uninstall' === $name ) {
			if ( ! in_array( $value, array( 'yes', 'no' ), true ) ) {
				\WP_CLI::error( 'delete_data_on_uninstall must be yes or no.' );
			}
			update_option( Image_Store::DELETE_DATA_OPTION, 'yes' === $value ? 1 : 0, false );
		} elseif ( 'local_only_mode' === $name ) {
			if ( ! in_array( $value, Local_Fallback::MODES, true ) ) {
				\WP_CLI::error( sprintf( 'local_only_mode must be one of: %s.', implode( ', ', Local_Fallback::MODES ) ) );
			}
			$result = ( new Local_Fallback( $this->store ) )->save_mode( $value );
		} else {
			$saved = $policy->get_policy();
			$roles = 'invalid' === $saved['mode'] ? array() : $saved['roles'];
			$mode  = 'roles' === $saved['mode'] ? 'roles' : 'legacy';
			// A role that was deleted after the list was saved would make the save fail.
			$roles = array_values(
				array_filter(
					$roles,
					function ( $role ) {
						return $this->store->is_valid_role_slug( $role ) && wp_roles()->is_role( $role );
					}
				)
			);
			if ( 'upload_policy' === $name ) {
				if ( ! in_array( $value, array( 'all', 'roles' ), true ) ) {
					\WP_CLI::error( 'upload_policy must be all or roles.' );
				}
				$mode = 'all' === $value ? 'legacy' : 'roles';
			} else {
				$roles = '' === $value ? array() : array_map( 'trim', explode( ',', $value ) );
				foreach ( $roles as $role ) {
					if ( ! $this->store->is_valid_role_slug( $role ) || ! wp_roles()->is_role( $role ) ) {
						\WP_CLI::error( sprintf( 'No role on this site has the slug "%s".', $role ) );
					}
				}
				$roles = array_values( array_unique( $roles ) );
			}
			$result = $policy->save_policy(
				array(
					'mode'  => $mode,
					'roles' => $roles,
				)
			);
		}
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		Image_Store::reset_request_cache();
		$updated = $this->settings_values();
		$wanted  = 'avatar_size' === $name ? (string) (int) $value : $value;
		if ( in_array( $name, array( 'avatar_size', 'delete_data_on_uninstall' ), true ) && $wanted !== $updated[ $name ] ) {
			\WP_CLI::error( sprintf( '%s could not be saved. Check the database and try again.', $name ) );
		}
		\WP_CLI::success( sprintf( '%1$s is now %2$s.', $name, '' === $updated[ $name ] ? '(empty)' : $updated[ $name ] ) );
		if ( 'avatar_size' === $name && $current[ $name ] !== $updated[ $name ] ) {
			\WP_CLI::line( 'Existing avatars keep their size until you run "wp zmai regenerate".' );
		}
		if ( 'upload_roles' === $name && 'all' === $updated['upload_policy'] ) {
			\WP_CLI::line( 'The role list is not used while upload_policy is all.' );
		}
	}

	/**
	 * Read the plugin settings of this site as printable strings.
	 *
	 * @return array<string,string>
	 */
	private function settings_values() {
		$this->store->clear_option_cache( Upload_Policy::OPTION );
		$this->store->clear_option_cache( Local_Fallback::OPTION );
		$policy = ( new Upload_Policy( $this->store ) )->get_policy();
		$modes  = array(
			'legacy'  => 'all',
			'roles'   => 'roles',
			'invalid' => 'invalid',
		);
		return array(
			'avatar_size'              => (string) $this->store->get_size(),
			'upload_policy'            => $modes[ $policy['mode'] ] ?? 'invalid',
			'upload_roles'             => implode( ',', $policy['roles'] ),
			'local_only_mode'          => ( new Local_Fallback( $this->store ) )->get_mode(),
			'delete_data_on_uninstall' => get_option( Image_Store::DELETE_DATA_OPTION, false ) ? 'yes' : 'no',
		);
	}

	/**
	 * Show a summary of the plugin on this site.
	 *
	 * Versions, whether the data upgrade has finished, how many users have an avatar or are
	 * blocked, the defaults, the main settings, the image formats this server can process, and
	 * avatar locks left by a stopped operation. Reads only; contains no personal data.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai status
	 *     wp zmai status --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		unset( $args );
		$format = $this->avatar_format( $assoc_args, array( 'table', 'json' ) );
		Image_Store::reset_request_cache();
		$this->store->clear_option_cache( Image_Store::VERSION_OPTION );
		$settings = $this->settings_values();
		$data     = (string) get_option( Image_Store::VERSION_OPTION, '0' );
		$public   = $this->store->count_public_owned_attachments();
		$locks    = $this->store->get_lock()->inspect_locks();
		$formats  = array_keys( array_filter( ( new Site_Health( $this->store, $this->migration ) )->supported_formats() ) );
		$report   = array(
			'plugin_version'     => ZMAI_VERSION,
			'data_version'       => $data,
			'upgrade_complete'   => version_compare( $data, ZMAI_VERSION, '>=' ) ? 'yes' : 'no',
			'users_with_avatar'  => count( $this->avatar_rows() ),
			'blocked_users'      => count( $this->blocked_rows() ),
			'site_default'       => $this->store->get_default_attachment_id() ? 'yes' : 'no',
			'role_defaults'      => count( array_filter( (array) $this->store->get_role_defaults() ) ),
			'avatar_size'        => (int) $settings['avatar_size'],
			'upload_policy'      => $settings['upload_policy'],
			'upload_roles'       => $settings['upload_roles'],
			'local_only_mode'    => $settings['local_only_mode'],
			'image_formats'      => implode( ',', $formats ),
			'public_attachments' => is_wp_error( $public ) ? 'unknown' : (int) $public,
			'locks'              => is_wp_error( $locks ) ? 'unknown' : count( $locks ),
			'interrupted_lock'   => $this->migration->has_release_failure() ? 'yes' : 'no',
		);
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $report ) );
			return;
		}
		$rows = array();
		foreach ( $report as $name => $value ) {
			$rows[] = array(
				'name'  => $name,
				'value' => (string) $value,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'value' ) );
	}

	/**
	 * Set the avatars of many users from a CSV file of users and image files.
	 *
	 * Each line holds a user (ID, login or email address) and the path of an image file on this
	 * server, separated by a comma. Write "login:" before a login that could be read as
	 * something else, such as one made of digits only: "login:12345" is the user with the login
	 * 12345, not the user with that ID. A first line of "user,file" is skipped. Every image goes
	 * through the same checks as "wp zmai avatar set" and replaces the avatar the user has.
	 * A line that cannot be used is reported and the run goes on with the next one.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path of the CSV file, up to 2 MB.
	 *
	 * [--base-dir=<dir>]
	 * : Folder that relative image paths start from. Default: the folder of the CSV file.
	 *
	 * [--skip-existing]
	 * : Leave users alone who already have an avatar, including one from before version 3.0.
	 *
	 * [--dry-run]
	 * : Check users and files and report what would happen. Stores nothing. The check covers
	 * the file type, size and dimensions; an image can still be refused when it is stored,
	 * for example a CMYK JPEG on a server that cannot convert it.
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar import-csv /srv/photos/staff.csv --dry-run
	 *     wp zmai avatar import-csv /srv/photos/staff.csv --skip-existing
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_import_csv( $args, $assoc_args ) {
		$format   = $this->avatar_format( $assoc_args, array( 'table', 'json' ) );
		$dry_run  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$skip_set = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'skip-existing', false );
		$csv      = isset( $args[0] ) && is_string( $args[0] ) ? $args[0] : '';
		if ( '' === $csv || false !== strpos( $csv, '://' ) || ! is_file( $csv ) || ! is_readable( $csv ) ) {
			\WP_CLI::error( 'Provide the path of a readable CSV file.' );
		}
		if ( filesize( $csv ) > 2 * MB_IN_BYTES ) {
			\WP_CLI::error( 'The CSV file is larger than 2 MB. Split it into smaller files.' );
		}
		$base = \WP_CLI\Utils\get_flag_value( $assoc_args, 'base-dir', dirname( (string) realpath( $csv ) ) );
		if ( ! is_string( $base ) || '' === $base || false !== strpos( $base, '://' ) || ! is_dir( $base ) ) {
			\WP_CLI::error( 'Provide an existing folder for --base-dir.' );
		}
		$base = untrailingslashit( $base );

		$handle = fopen( $csv, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams an operator-supplied local file line by line.
		if ( ! $handle ) {
			\WP_CLI::error( 'The CSV file could not be opened.' );
		}
		$report = array(
			'dry_run'  => $dry_run,
			'lines'    => 0,
			'set'      => 0,
			'skipped'  => 0,
			'failed'   => 0,
			'failures' => array(),
		);
		$seen   = array();
		$number = 0;
		// A byte order mark in front of a quoted first field would hide the quote from the parser.
		if ( "\xEF\xBB\xBF" !== fread( $handle, 3 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads the first three bytes of the stream opened above.
			rewind( $handle );
		}
		$fail = static function ( $line, $user, $reason ) use ( &$report ) {
			++$report['failed'];
			if ( count( $report['failures'] ) < 200 ) {
				$report['failures'][] = array(
					'line'   => $line,
					'user'   => $user,
					'reason' => $reason,
				);
			}
		};
		while ( true ) {
			$row = fgetcsv( $handle, 0, ',', '"', '\\' );
			if ( false === $row ) {
				break;
			}
			++$number;
			$typed = array_map( 'strval', (array) $row );
			$row   = array_map( 'trim', $typed );
			if ( 0 === $number % 100 && function_exists( 'wp_cache_flush_runtime' ) ) {
				// Keep memory flat on a long file.
				wp_cache_flush_runtime();
			}
			if ( array( '' ) === $row || array() === $row ) {
				continue;
			}
			if ( 1 === $number && isset( $row[1] ) && 'user' === strtolower( $row[0] ) && 'file' === strtolower( $row[1] ) ) {
				continue;
			}
			++$report['lines'];
			$wanted = $row[0];
			$path   = isset( $row[1] ) ? $row[1] : '';
			if ( '' === $wanted || '' === $path ) {
				$fail( $number, $wanted, 'The line needs a user and a file.' );
				continue;
			}
			$user = $this->find_user( $wanted );
			if ( ! $user ) {
				$fail( $number, $wanted, 'No user of this site matches.' );
				continue;
			}
			if ( isset( $seen[ $user->ID ] ) ) {
				$fail( $number, $wanted, sprintf( 'The same user is on line %d.', $seen[ $user->ID ] ) );
				continue;
			}
			$seen[ $user->ID ] = $number;
			if ( false !== strpos( $path, '://' ) ) {
				$fail( $number, $wanted, 'The file must be a path on this server.' );
				continue;
			}
			// Spaces around a path are dropped, unless a file has exactly the name that was written.
			$exact = isset( $typed[1] ) && $typed[1] !== $path ? ( path_is_absolute( $typed[1] ) ? $typed[1] : $base . '/' . $typed[1] ) : '';
			if ( ! path_is_absolute( $path ) ) {
				$path = $base . '/' . $path;
			}
			if ( '' !== $exact && is_file( $exact ) ) {
				$path = $exact;
			}
			Image_Store::reset_request_cache();
			if ( $this->store->is_blocked( $user->ID ) ) {
				$fail( $number, $wanted, 'Avatar uploads are disabled for this account.' );
				continue;
			}
			if ( $skip_set && $this->store->has_avatar( $user->ID ) ) {
				++$report['skipped'];
				continue;
			}
			if ( $dry_run ) {
				$checked = Image_Processor::validate_local_image( $path, wp_basename( $path ) );
				if ( is_wp_error( $checked ) ) {
					$fail( $number, $wanted, $checked->get_error_message() );
				} elseif ( 'image/jpeg' === $checked['type'] && ! function_exists( 'exif_read_data' ) ) {
					// The real run refuses a JPEG on a server without EXIF support.
					$fail( $number, $wanted, __( 'JPEG processing requires server EXIF support.', 'author-or-user-image' ) );
				} else {
					++$report['set'];
				}
				continue;
			}
			$result = $this->store->save_local_file( $path, $user->ID );
			if ( is_wp_error( $result ) ) {
				$fail( $number, $wanted, $result->get_error_message() );
				continue;
			}
			++$report['set'];
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stream opened above.
		Image_Store::reset_request_cache();

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $report ) );
		} else {
			$summary = $report;
			unset( $summary['failures'] );
			$summary['dry_run'] = $dry_run ? 'yes' : 'no';
			\WP_CLI\Utils\format_items( 'table', array( $summary ), array_keys( $summary ) );
			if ( $report['failures'] ) {
				\WP_CLI\Utils\format_items( 'table', $report['failures'], array( 'line', 'user', 'reason' ) );
			}
		}
		if ( 0 === $report['lines'] ) {
			\WP_CLI::error( 'The CSV file holds no lines with a user and a file.' );
		}
		if ( $report['failed'] ) {
			\WP_CLI::error( sprintf( '%d of %d lines could not be used.', $report['failed'], $report['lines'] ) );
		}
		$this->avatar_success( $format, $dry_run ? 'Dry run completed. Nothing was stored.' : sprintf( 'Avatars set for %d users.', $report['set'] ) );
	}

	/**
	 * Copy the avatar images of this site into a folder, with a CSV file that lists them.
	 *
	 * Writes one image per user who has an avatar, named after the user ID and login, and
	 * "avatars.csv" with a line per user. "wp zmai avatar import-csv" reads that file, so the
	 * folder can be used as a backup or to move avatars to another site. Users are listed by
	 * login, so the other site needs the same logins. The images are the stored originals,
	 * before cropping, and the crop each user chose is not exported: an import crops every
	 * image around its centre again. Nothing on the site is changed.
	 *
	 * Keep the folder where the web server does not serve files. The command refuses a folder
	 * inside the WordPress folder, the content folder, the uploads folder or the folder of the
	 * site address, but it cannot know about any other folder the web server publishes.
	 *
	 * The files are created so that only the account running the command can read them, and a
	 * folder that does not allow that (some network shares) is refused. On Windows the files
	 * take the permissions of the folder instead: choose a folder only your account can open.
	 *
	 * ## OPTIONS
	 *
	 * <dir>
	 * : An existing, writable folder outside the WordPress and uploads folders.
	 *
	 * [--force]
	 * : Replace files of the same name that are already in the folder.
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar export /srv/backup/avatars
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_export( $args, $assoc_args ) {
		$format = $this->avatar_format( $assoc_args, array( 'table', 'json' ) );
		$force  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
		$dir    = isset( $args[0] ) && is_string( $args[0] ) ? $args[0] : '';
		if ( '' === $dir || false !== strpos( $dir, '://' ) || ! is_dir( $dir ) || Image_Processor::is_symlink_path( untrailingslashit( $dir ) ) ) {
			\WP_CLI::error( 'Provide an existing folder.' );
		}
		$dir = (string) realpath( $dir );
		if ( '' === $dir || ! wp_is_writable( $dir ) ) {
			\WP_CLI::error( 'The folder is not writable.' );
		}
		$inside = trailingslashit( wp_normalize_path( $dir ) );
		foreach ( $this->export_public_roots() as $public ) {
			$public = trailingslashit( $public );
			// Windows paths differ in case and in the direction of the slashes.
			if ( 0 === ( '\\' === DIRECTORY_SEPARATOR ? stripos( $inside, $public ) : strpos( $inside, $public ) ) ) {
				\WP_CLI::error( 'Choose a folder outside the WordPress folder and the uploads folder. The exported files are the images before cropping.' );
			}
		}
		$manifest = $dir . '/avatars.csv';
		if ( Image_Processor::is_symlink_path( $manifest ) || ( ! $force && file_exists( $manifest ) ) ) {
			\WP_CLI::error( 'The folder already holds avatars.csv. Choose an empty folder or pass --force.' );
		}

		$report       = array(
			'directory' => $dir,
			'exported'  => 0,
			'missing'   => 0,
			'failed'    => 0,
			'kept'      => 0,
		);
		$lines        = array();
		$unsafe       = array();
		$uploads_root = wp_get_upload_dir();
		$uploads_root = isset( $uploads_root['basedir'] ) ? realpath( (string) $uploads_root['basedir'] ) : false;
		$uploads_root = $uploads_root ? untrailingslashit( wp_normalize_path( $uploads_root ) ) : '';
		foreach ( $this->avatar_rows() as $row ) {
			// WordPress may have attached a scaled-down copy of a very large photo; the photo
			// as it was stored is the one to keep.
			$source = function_exists( 'wp_get_original_image_path' ) ? wp_get_original_image_path( $row['attachment_id'], true ) : false;
			// The name of that photo comes from the attachment's metadata, so it is used only
			// when it resolves to a file inside the uploads folder.
			$inside = false;
			if ( is_string( $source ) && '' !== $source && is_file( $source ) && '' !== $uploads_root ) {
				$real   = realpath( $source );
				$inside = $real && 0 === strpos( wp_normalize_path( $real ), $uploads_root . '/' );
			}
			$source = $inside ? $source : get_attached_file( $row['attachment_id'], true );
			$source = is_string( $source ) && '' !== $source ? realpath( $source ) : false;
			if ( ! $source || ! is_file( $source ) || ! is_readable( $source ) ) {
				++$report['missing'];
				$unsafe[ 'login:' . $row['user_login'] ] = true;
				continue;
			}
			$extension = strtolower( (string) pathinfo( $source, PATHINFO_EXTENSION ) );
			$login     = substr( (string) preg_replace( '/[^A-Za-z0-9._-]/', '_', $row['user_login'] ), 0, 60 );
			$name      = $row['user_id'] . '-' . trim( $login, '.' ) . '.' . $extension;
			$target    = $dir . '/' . $name;
			// Copied under a name nobody can guess and then renamed: a rename replaces a link that
			// sits at the target name, where a copy would write through it to another file.
			$staged = ! Image_Processor::is_symlink_path( $target ) && ( $force || ! file_exists( $target ) ) && ! is_dir( $target ) ? $this->export_private_file( $dir ) : false;
			$copied = $staged && copy( $source, $staged );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Both names are in the operator's folder, outside the WordPress filesystem API's reach.
			if ( ! $copied || ! rename( $staged, $target ) ) {
				if ( $staged && file_exists( $staged ) ) {
					wp_delete_file( $staged );
				}
				++$report['failed'];
				$unsafe[ 'login:' . $row['user_login'] ] = true;
				continue;
			}
			++$report['exported'];
			// "login:" makes the import match the login and nothing else: a login made of digits is
			// not read as a user ID on the other site, and no cell starts with a character that a
			// spreadsheet would read as a formula.
			$lines[] = array( 'login:' . $row['user_login'], $name );
		}

		// A user whose photo is missing on the site or could not be written keeps the row and
		// the file of an earlier export into this folder, so that copy can still be restored.
		// Every other row is new: users who joined, changed or removed their avatar since.
		if ( $unsafe && is_file( $manifest ) && ! Image_Processor::is_symlink_path( $manifest ) && filesize( $manifest ) <= 16 * MB_IN_BYTES ) {
			$earlier = fopen( $manifest, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reads the list this command wrote into the operator's folder.
			while ( $earlier ) {
				$old = fgetcsv( $earlier, 0, ',', '"', '\\' );
				if ( false === $old ) {
					break;
				}
				$who  = isset( $old[0] ) ? (string) $old[0] : '';
				$file = isset( $old[1] ) ? (string) $old[1] : '';
				if ( ! isset( $unsafe[ $who ] ) || '' === $file || wp_basename( $file ) !== $file || '.' === $file[0] ) {
					continue;
				}
				if ( is_file( $dir . '/' . $file ) && ! Image_Processor::is_symlink_path( $dir . '/' . $file ) ) {
					$lines[] = array( $who, $file );
					++$report['kept'];
					unset( $unsafe[ $who ] );
				}
			}
			if ( $earlier ) {
				fclose( $earlier ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stream opened above.
			}
		}
		// Written under another name first, so a failure never leaves half a list behind.
		$partial = $this->export_private_file( $dir );
		$handle  = $partial ? fopen( $partial, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Writes an operator-requested file outside the web root.
		$written = (bool) $handle;
		if ( $handle ) {
			array_unshift( $lines, array( 'user', 'file' ) );
			foreach ( $lines as $line ) {
				$written = $written && false !== fputcsv( $handle, $line, ',', '"', '\\' );
			}
			$written = fclose( $handle ) && $written; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stream opened above.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Both names are in the operator's folder, outside the WordPress filesystem API's reach.
			$written = $written && ! Image_Processor::is_symlink_path( $manifest ) && rename( $partial, $manifest );
			if ( ! $written ) {
				wp_delete_file( $partial );
			}
		}
		if ( ! $written ) {
			\WP_CLI::error( 'avatars.csv could not be written. The folder may not allow private files, as some network shares do not. The images copied so far are in the folder.' );
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $report ) );
		} else {
			\WP_CLI\Utils\format_items( 'table', array( $report ), array_keys( $report ) );
		}
		if ( $report['failed'] ) {
			\WP_CLI::error( sprintf( '%1$d images could not be written. Files of the same name may already be in the folder, or the folder does not allow private files. %2$d users keep the image and the row of an earlier export.', $report['failed'], $report['kept'] ) );
		}
		if ( $report['missing'] ) {
			\WP_CLI::warning( sprintf( '%1$d avatars have no image file on the site and were not exported. %2$d users keep the image and the row of an earlier export. "wp zmai avatar list" shows who has an avatar.', $report['missing'], $report['kept'] ) );
		}
		\WP_CLI::warning( 'The folder holds the photos before cropping. Keep it where the web server does not serve files.' );
		$this->avatar_success( $format, sprintf( '%d avatars exported. Import them elsewhere with "wp zmai avatar import-csv %s".', $report['exported'], $manifest ) );
	}

	/**
	 * Folders a browser can reach, in which an export must not be written.
	 *
	 * @return array<int,string> Normalised paths without a trailing slash.
	 */
	private function export_public_roots() {
		$uploads = wp_get_upload_dir();
		$roots   = array( ABSPATH, WP_CONTENT_DIR, isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '' );
		// WordPress in a subfolder of the site: the folder of the site address is public too.
		$home = untrailingslashit( (string) set_url_scheme( (string) get_option( 'home' ), 'http' ) );
		$site = untrailingslashit( (string) set_url_scheme( (string) get_option( 'siteurl' ), 'http' ) );
		$core = untrailingslashit( wp_normalize_path( ABSPATH ) );
		if ( '' !== $home && 0 === stripos( $site, $home . '/' ) ) {
			$below = substr( $site, strlen( $home ) );
			if ( strlen( $core ) > strlen( $below ) && 0 === strcasecmp( substr( $core, -strlen( $below ) ), $below ) ) {
				$roots[] = substr( $core, 0, -strlen( $below ) );
			}
		}
		$public = array();
		foreach ( $roots as $root ) {
			$real = '' !== $root ? realpath( $root ) : false;
			if ( $real ) {
				$public[] = untrailingslashit( wp_normalize_path( $real ) );
			}
		}
		return array_values( array_unique( $public ) );
	}

	/**
	 * Check that every stored avatar still has its image file and its square copies.
	 *
	 * Looks at the site default, the role defaults and the avatar of every user of this site,
	 * and lists the ones with a problem. Nothing is changed unless --fix is given.
	 *
	 * The states are: "ok"; "needs_rebuild", the square copies are missing or do not match the
	 * configured size; "missing_file", the stored image is gone from the uploads folder;
	 * "damaged", the stored image can no longer be read as an image; "missing_attachment", the
	 * avatar points to a media item that no longer exists; "not_avatar", the media item exists
	 * but is not an image this plugin stored for that owner; "blocked_leftover", uploads are
	 * disabled for the user but an avatar is still stored, which "wp zmai avatar block"
	 * removes; "busy", another request was changing
	 * the avatar; "unchecked", the image is larger than the upload limit of the command-line
	 * PHP; and with --fix "fixed" or "fix_failed".
	 *
	 * The command ends with exit code 1 when an avatar has a problem and with 2 when the only
	 * trouble is avatars that were busy or could not be checked.
	 *
	 * ## OPTIONS
	 *
	 * [--fix]
	 * : Rebuild the square copies of avatars in the "needs_rebuild" state. A missing or damaged
	 * image cannot be rebuilt; set the avatar again or remove it.
	 *
	 * [--all]
	 * : List avatars that are fine as well.
	 *
	 * [--format=<format>]
	 * : Output format (table, json, csv, count). "count" prints the number of avatars with a
	 * problem. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai avatar verify
	 *     wp zmai avatar verify --fix
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function avatar_verify( $args, $assoc_args ) {
		unset( $args );
		$format = $this->avatar_format( $assoc_args, array( 'table', 'json', 'csv', 'count' ) );
		$fix    = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'fix', false );
		$all    = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$store  = $this->store;
		$rows   = array();
		$counts = array(
			'checked'   => 0,
			'problems'  => 0,
			'busy'      => 0,
			'unchecked' => 0,
			'fixed'     => 0,
		);
		// Avatars a --fix run could repair; decides whether the closing message suggests it.
		$rebuildable = 0;
		$state       = static function ( $outcome ) {
			if ( is_wp_error( $outcome ) ) {
				$codes = array(
					'zmai_busy'        => 'busy',
					// The command-line PHP may allow smaller uploads than the web server does.
					'zmai_upload_size' => 'unchecked',
				);
				return isset( $codes[ $outcome->get_error_code() ] ) ? $codes[ $outcome->get_error_code() ] : 'damaged';
			}
			$status = is_array( $outcome ) && isset( $outcome['status'] ) ? (string) $outcome['status'] : '';
			$known  = array(
				'skipped'          => 'ok',
				'would_regenerate' => 'needs_rebuild',
				'regenerated'      => 'fixed',
				'missing_file'     => 'missing_file',
				'none'             => 'none',
			);
			return isset( $known[ $status ] ) ? $known[ $status ] : 'damaged';
		};
		$record      = static function ( $owner, $user_id, $login, $attachment_id, $found ) use ( &$rows, &$counts, $all ) {
			++$counts['checked'];
			if ( in_array( $found, array( 'busy', 'unchecked', 'fixed' ), true ) ) {
				++$counts[ $found ];
			} elseif ( 'ok' !== $found ) {
				++$counts['problems'];
			}
			if ( $all || 'ok' !== $found ) {
				$rows[] = array(
					'owner'         => $owner,
					'user_id'       => (int) $user_id,
					'user_login'    => (string) $login,
					'attachment_id' => (int) $attachment_id,
					'state'         => $found,
				);
			}
		};
		$check       = static function ( $owner, $user_id, $login, $attachment_id, $run, $current ) use ( $record, $state, $fix, &$rebuildable ) {
			$found = $state( $run( true ) );
			if ( 'none' === $found ) {
				Image_Store::reset_request_cache();
				if ( $user_id ) {
					wp_cache_delete( (int) $user_id, 'user_meta' );
				}
				if ( (int) $current() !== (int) $attachment_id ) {
					// The avatar was removed or replaced while the command ran.
					return;
				}
				// Still the stored avatar, but it is not an image this plugin stored for this owner.
				$found = 'not_avatar';
			}
			if ( 'unchecked' === $found ) {
				$file = get_attached_file( (int) $attachment_id, true );
				// An empty file fails the same size check and is damaged, not too large. So is a
				// file above the plugin's own limit: no PHP setting would let it be checked.
				$bytes = is_string( $file ) && is_file( $file ) ? (int) filesize( $file ) : 0;
				$found = $bytes > 0 && $bytes <= Image_Processor::MAX_FILE_SIZE ? $found : 'damaged';
			}
			if ( 'needs_rebuild' === $found ) {
				++$rebuildable;
			}
			if ( $fix && 'needs_rebuild' === $found ) {
				$found = $state( $run( false ) );
				// "ok" here means another request rebuilt the copies in the meantime.
				$found = in_array( $found, array( 'fixed', 'busy', 'ok' ), true ) ? $found : 'fix_failed';
			}
			$record( $owner, $user_id, $login, $attachment_id, $found );
		};
		// A stored reference to an attachment that is gone, or is not this owner's avatar.
		$dangling = static function ( $explicit, $migrated ) {
			$raw = null !== $explicit ? $explicit : $migrated;
			return is_scalar( $raw ) && (int) $raw > 0 ? (int) $raw : 0;
		};
		// The media item may exist and be something else, a PDF for example.
		$lost_state = static function ( $attachment_id ) {
			return get_post( (int) $attachment_id ) ? 'not_avatar' : 'missing_attachment';
		};

		$default_id = (int) $store->get_default_attachment_id();
		if ( $default_id > 0 ) {
			$check(
				'site_default',
				0,
				'',
				$default_id,
				static function ( $dry_run ) use ( $store ) {
					return $store->regenerate_avatar( 0, false, $dry_run );
				},
				static function () use ( $store ) {
					$store->clear_option_cache( Image_Store::DEFAULT_OPTION );
					return $store->get_default_attachment_id();
				}
			);
		} else {
			$lost = $dangling( $store->read_value( 0, '', Image_Store::DEFAULT_OPTION ), $store->read_value( 0, '', Image_Store::MIGRATED_DEFAULT_OPTION ) );
			if ( $lost ) {
				$record( 'site_default', 0, '', $lost, $lost_state( $lost ) );
			}
		}
		$role_defaults = $store->get_role_defaults();
		foreach ( $role_defaults as $role => $role_id ) {
			$check(
				'role:' . $role,
				0,
				'',
				(int) $role_id,
				static function ( $dry_run ) use ( $store, $role ) {
					return $store->regenerate_role_default( (string) $role, false, $dry_run );
				},
				static function () use ( $store, $role ) {
					$store->clear_option_cache( Image_Store::ROLE_DEFAULTS_OPTION );
					$now = $store->get_role_defaults();
					return isset( $now[ $role ] ) ? $now[ $role ] : 0;
				}
			);
		}
		$stored_roles = $store->read_value( 0, '', Image_Store::ROLE_DEFAULTS_OPTION );
		foreach ( is_array( $stored_roles ) ? $stored_roles : array() as $role => $role_id ) {
			if ( ! isset( $role_defaults[ $role ] ) && $store->is_valid_role_slug( $role ) && $dangling( $role_id, null ) ) {
				$record( 'role:' . $role, 0, '', $dangling( $role_id, null ), $lost_state( $dangling( $role_id, null ) ) );
			}
		}
		$last_id = 0;
		$seen    = 0;
		do {
			$ids = $this->avatar_user_ids_batch( $last_id, 200 );
			if ( is_wp_error( $ids ) ) {
				\WP_CLI::error( $ids->get_error_message() );
			}
			$more = 200 === count( $ids );
			foreach ( $ids as $id ) {
				$last_id = (int) $id;
				$user_id = $last_id;
				$user    = get_userdata( $user_id );
				if ( ! $user ) {
					continue;
				}
				$row = $this->avatar_row( $user );
				if ( $row['attachment_id'] && $store->is_blocked( $user_id ) ) {
					// The store does not look at the avatar of a blocked user, so it is not "ok".
					$record( 'user', $user_id, $row['user_login'], $row['attachment_id'], 'blocked_leftover' );
				} elseif ( $row['attachment_id'] ) {
					$check(
						'user',
						$user_id,
						$row['user_login'],
						$row['attachment_id'],
						static function ( $dry_run ) use ( $store, $user_id ) {
							return $store->regenerate_avatar( $user_id, false, $dry_run );
						},
						static function () use ( $store, $user_id ) {
							return $store->get_user_attachment_id( $user_id );
						}
					);
				} elseif ( ! $store->is_blocked( $user_id ) ) {
					$lost = $dangling( $store->read_value( $user_id, Image_Store::USER_META, '' ), $store->read_value( $user_id, Image_Store::MIGRATED_USER_META, '' ) );
					if ( $lost ) {
						$record( 'user', $user_id, $row['user_login'], $lost, $lost_state( $lost ) );
					}
				}
				++$seen;
				if ( 0 === $seen % 50 ) {
					Image_Store::reset_request_cache();
					if ( function_exists( '\WP_CLI\Utils\wp_clear_object_cache' ) ) {
						\WP_CLI\Utils\wp_clear_object_cache();
					}
				}
			}
		} while ( $more );

		if ( 'count' === $format ) {
			\WP_CLI::line( (string) $counts['problems'] );
		} elseif ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( array_merge( $counts, array( 'avatars' => $rows ) ) ) );
		} elseif ( $rows ) {
			\WP_CLI\Utils\format_items( $format, $rows, array( 'owner', 'user_id', 'user_login', 'attachment_id', 'state' ) );
		}
		// Warnings and errors go to the error stream, so they do not mix with JSON, CSV or the count.
		if ( $counts['unchecked'] ) {
			\WP_CLI::warning( sprintf( '%d avatars are larger than the upload limit of the command-line PHP and could not be checked. Raise upload_max_filesize and post_max_size for the command line and run the command again.', $counts['unchecked'] ) );
		}
		if ( $counts['busy'] ) {
			\WP_CLI::warning( sprintf( '%d avatars were being changed and could not be checked. Run the command again.', $counts['busy'] ) );
		}
		if ( $counts['problems'] ) {
			\WP_CLI::error( sprintf( '%1$d of %2$d avatars have a problem.%3$s', $counts['problems'], $counts['checked'], ! $fix && $rebuildable ? ' Run again with --fix to rebuild the square copies.' : '' ) );
		}
		if ( $counts['busy'] || $counts['unchecked'] ) {
			// Not a clean result: a script must not read it as "everything is fine".
			\WP_CLI::halt( 2 );
		}
		$this->avatar_success( $format, $counts['fixed'] ? sprintf( '%1$d avatars checked, %2$d rebuilt.', $counts['checked'], $counts['fixed'] ) : sprintf( '%d avatars checked. No problems found.', $counts['checked'] ) );
	}

	/**
	 * Copy Gravatar images into this site as local avatars.
	 *
	 * This is the only command that contacts an external service. For every selected user who
	 * has no avatar here, this server asks gravatar.com for the image that belongs to a SHA-256
	 * hash of the user's email address. Gravatar receives that hash and this server's IP address.
	 * An image that comes back is checked, stripped of metadata and stored as a private
	 * attachment. Users who uploaded or removed an avatar, and accounts with uploads disabled,
	 * are left alone and are not asked about.
	 *
	 * ## OPTIONS
	 *
	 * [--user-ids=<ids>]
	 * : Comma-separated user IDs. Default: every user of this site.
	 *
	 * [--role=<slug>]
	 * : Only users with this role.
	 *
	 * [--limit=<number>]
	 * : Most users to ask Gravatar about in this run. Default: 500. A redirect inside
	 * gravatar.com is followed, up to two per user, and is not counted.
	 *
	 * [--start-after=<user-id>]
	 * : Begin with the first user whose ID is higher than this. A run that stops at the limit
	 * reports the last user ID it handled; pass that number to carry on from there. Users who
	 * have no Gravatar image are asked about again otherwise. Users counted as failed in an
	 * earlier run can lie before that number: a run without this option asks about them again.
	 *
	 * [--rating=<rating>]
	 * : Highest Gravatar rating to accept (g, pg, r, x). Default: g.
	 *
	 * [--dry-run]
	 * : Count the users who would be asked about. Sends nothing.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * [--format=<format>]
	 * : Output format (table, json). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp zmai gravatar import --dry-run
	 *     wp zmai gravatar import --role=author --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative options.
	 * @return void
	 */
	public function gravatar_import( $args, $assoc_args ) {
		unset( $args );
		$format  = $this->avatar_format( $assoc_args, array( 'table', 'json' ) );
		$dry_run = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$rating  = \WP_CLI\Utils\get_flag_value( $assoc_args, 'rating', 'g' );
		$limit   = \WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', '500' );
		$role    = \WP_CLI\Utils\get_flag_value( $assoc_args, 'role', '' );
		if ( ! is_string( $rating ) || ! in_array( $rating, Gravatar_Import::RATINGS, true ) ) {
			\WP_CLI::error( 'Rating must be g, pg, r or x.' );
		}
		if ( ! is_scalar( $limit ) || 1 !== preg_match( '/^[1-9][0-9]{0,5}$/D', (string) $limit ) ) {
			\WP_CLI::error( 'Provide a positive integer for --limit.' );
		}
		$limit = (int) $limit;
		$after = \WP_CLI\Utils\get_flag_value( $assoc_args, 'start-after', '0' );
		if ( ! is_scalar( $after ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,17})$/D', (string) $after ) ) {
			\WP_CLI::error( 'Provide a user ID for --start-after.' );
		}
		$after = (int) $after;
		if ( isset( $assoc_args['role'] ) && ( ! is_string( $role ) || ! $this->store->is_valid_role_slug( $role ) || ! wp_roles()->is_role( $role ) ) ) {
			\WP_CLI::error( 'No role on this site has that slug.' );
		}
		if ( isset( $assoc_args['role'], $assoc_args['user-ids'] ) ) {
			\WP_CLI::error( 'Specify at most one of --user-ids and --role.' );
		}
		$query = array(
			'fields'  => 'ID',
			'orderby' => 'ID',
			'order'   => 'ASC',
			'number'  => 200,
		);
		if ( isset( $assoc_args['user-ids'] ) ) {
			$ids = is_string( $assoc_args['user-ids'] ) ? array_map( 'trim', explode( ',', $assoc_args['user-ids'] ) ) : array();
			foreach ( $ids as $id ) {
				if ( 1 !== preg_match( '/^[1-9][0-9]*$/D', $id ) ) {
					\WP_CLI::error( 'Invalid --user-ids value. Provide comma-separated positive integer user IDs.' );
				}
			}
			if ( ! $ids ) {
				\WP_CLI::error( 'Invalid --user-ids value. Provide comma-separated positive integer user IDs.' );
			}
			$query['include'] = array_values( array_unique( array_map( 'intval', $ids ) ) );
		}
		if ( '' !== $role && is_string( $role ) ) {
			$query['role'] = $role;
		}
		if ( ! $dry_run ) {
			\WP_CLI::confirm( 'This server will send a SHA-256 hash of each selected user\'s email address to gravatar.com and store the images that come back as their avatars. Continue?', $assoc_args );
		}

		$importer = new Gravatar_Import( $this->store );
		$report   = array(
			'dry_run'      => $dry_run,
			'users'        => 0,
			'requests'     => 0,
			'imported'     => 0,
			'no_gravatar'  => 0,
			'skipped'      => 0,
			'failed'       => 0,
			'stopped'      => '',
			'last_user_id' => $after,
		);
		$failures = 0;
		// Pages are cut by user ID, so a run can carry on where an earlier one stopped.
		$cursor = static function ( $user_query ) use ( &$after ) {
			global $wpdb;
			$user_query->query_where .= $wpdb->prepare( " AND {$wpdb->users}.ID > %d", $after );
		};
		do {
			add_action( 'pre_user_query', $cursor );
			$ids = get_users( $query );
			remove_action( 'pre_user_query', $cursor );
			$more = 200 === count( $ids );
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				// Keep memory flat on a site with many users.
				wp_cache_flush_runtime();
			}
			foreach ( $ids as $id ) {
				$id    = (int) $id;
				$after = $id;
				++$report['users'];
				Image_Store::reset_request_cache();
				if ( ! $importer->is_candidate( $id ) ) {
					++$report['skipped'];
					// Not while lookups are failing: the next run must start with the first of them.
					if ( 0 === $failures ) {
						$report['last_user_id'] = $id;
					}
					continue;
				}
				if ( $report['requests'] >= $limit ) {
					$report['stopped'] = 'limit';
					break 2;
				}
				++$report['requests'];
				if ( $dry_run ) {
					$report['last_user_id'] = $id;
					continue;
				}
				$result = $importer->import_user( $id, $rating );
				if ( is_wp_error( $result ) ) {
					++$report['failed'];
					$code     = $result->get_error_code();
					$failures = 'zmai_gravatar_unreachable' === $code ? $failures + 1 : 0;
					if ( 'zmai_gravatar_rate_limited' === $code || $failures >= 3 ) {
						// This user was not looked up, so the next run starts with them.
						$report['stopped'] = 'zmai_gravatar_rate_limited' === $code ? 'rate_limited' : 'unreachable';
						break 2;
					}
					if ( 0 === $failures ) {
						$report['last_user_id'] = $id;
					}
					// A user Gravatar could not be reached for is not counted as handled until a
					// later lookup works, so a run that stops on the third one starts with the first.
					continue;
				}
				$failures               = 0;
				$report['last_user_id'] = $id;
				if ( 'imported' === $result['status'] ) {
					++$report['imported'];
				} elseif ( 'none' === $result['status'] ) {
					++$report['no_gravatar'];
				} else {
					++$report['skipped'];
				}
				// Stay well under Gravatar's request limits.
				usleep( 100000 );
			}
		} while ( $more );

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $report ) );
		} else {
			\WP_CLI\Utils\format_items( 'table', array( $report ), array_keys( $report ) );
		}
		$resume = sprintf( '--start-after=%d', $report['last_user_id'] );
		if ( in_array( $report['stopped'], array( 'rate_limited', 'unreachable' ), true ) ) {
			\WP_CLI::error( sprintf( 'rate_limited' === $report['stopped'] ? 'Gravatar is limiting requests from this server. Run the command again later with %s to carry on.' : 'Gravatar could not be reached three times in a row. Check the server\'s outbound HTTPS access, then run the command again with %s to carry on.', $resume ) );
		}
		$hint = 'limit' === $report['stopped'] ? sprintf( ' The run stopped at the limit of %1$d users. Run it again with %2$s to carry on.', $limit, $resume ) : '';
		if ( $dry_run ) {
			$this->avatar_success( $format, sprintf( '%d users would be asked about at Gravatar. Nothing was sent.', $report['requests'] ) . $hint );
			return;
		}
		$this->avatar_success( $format, sprintf( 'Imported %1$d Gravatar images. %2$d users have none.', $report['imported'], $report['no_gravatar'] ) . $hint );
	}

	/**
	 * Read and check the --format flag of an avatar command.
	 *
	 * @param array             $assoc_args Associative options.
	 * @param array<int,string> $allowed    Accepted formats.
	 * @return string
	 */
	private function avatar_format( $assoc_args, array $allowed ) {
		$format = \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( ! is_string( $format ) || ! in_array( $format, $allowed, true ) ) {
			\WP_CLI::error( sprintf( 'Format must be one of: %s.', implode( ', ', $allowed ) ) );
		}
		return $format;
	}

	/**
	 * Resolve a user of the current site from an ID, login or email address.
	 *
	 * @param mixed $value Positional argument.
	 * @return \WP_User
	 */
	private function avatar_user( $value ) {
		$user = $this->find_user( $value );
		if ( ! $user ) {
			\WP_CLI::error( 'No user of this site matches that ID, login or email address.' );
		}
		return $user;
	}

	/**
	 * Find a user of the current site by ID, login or email address.
	 *
	 * "login:" in front forces a login match, for a login made of digits only or one that looks
	 * like an email address of somebody else.
	 *
	 * @param mixed $value ID, login or email address.
	 * @return \WP_User|false
	 */
	private function find_user( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		$user  = false;
		if ( 0 === strpos( $value, 'login:' ) && strlen( $value ) > 6 ) {
			$user = get_user_by( 'login', substr( $value, 6 ) );
		}
		if ( $user ) {
			return ! is_multisite() || is_user_member_of_blog( $user->ID ) ? $user : false;
		}
		if ( 1 === preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
			$user = get_user_by( 'id', (int) $value );
		} elseif ( '' !== $value ) {
			$user = is_email( $value ) ? get_user_by( 'email', $value ) : false;
			$user = $user ? $user : get_user_by( 'login', $value );
		}
		return $user && ( ! is_multisite() || is_user_member_of_blog( $user->ID ) ) ? $user : false;
	}

	/**
	 * Describe the stored avatar of one user.
	 *
	 * @param \WP_User $user User.
	 * @return array{user_id:int,user_login:string,attachment_id:int,url:string}
	 */
	private function avatar_row( $user ) {
		$id = (int) $this->store->get_user_attachment_id( $user->ID );
		return array(
			'user_id'       => (int) $user->ID,
			'user_login'    => (string) $user->user_login,
			'attachment_id' => $id,
			'url'           => $id ? (string) $this->store->get_url( $user->ID, $this->store->get_size(), false ) : '',
		);
	}

	/**
	 * Create an empty file in the export folder that only the account running the command can
	 * read, under a name nobody can guess.
	 *
	 * The file is made first and filled afterwards. PHP's tempnam() asks the system for a file
	 * that is private from the moment it exists, whatever the process mask or the folder's own
	 * rules allow, so the photos and the list of logins are never readable by other accounts.
	 * The mode is read back, and a file others could open is not used.
	 *
	 * @param string $dir Export folder.
	 * @return string|false Path of the new file, or false.
	 */
	private function export_private_file( $dir ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam,WordPress.PHP.NoSilencedErrors.Discouraged -- A private file in the operator's folder; wp_tempnam() creates an ordinary one. PHP reports a folder it cannot write to with a notice, which the check below turns into a failure.
		$path = @tempnam( $dir, 'zmai' );
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}
		clearstatcache( true, $path );
		// PHP falls back to the system's temporary folder when it cannot create the file here.
		$here    = realpath( dirname( $path ) ) === realpath( $dir );
		$private = '\\' === DIRECTORY_SEPARATOR || 0 === ( (int) fileperms( $path ) & 0077 );
		if ( ! $here || ! $private ) {
			wp_delete_file( $path );
			return false;
		}
		return $path;
	}

	/**
	 * Print one avatar row in the requested format.
	 *
	 * @param string $format Output format.
	 * @param array  $row    Row from avatar_row().
	 * @return void
	 */
	private function avatar_report( $format, array $row ) {
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $row ) );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', array( $row ), array_keys( $row ) );
	}

	/**
	 * Every user of this site who has a stored avatar, in user ID order.
	 *
	 * @return array<int,array{user_id:int,user_login:string,attachment_id:int,url:string}>
	 */
	private function avatar_rows() {
		$rows    = array();
		$last_id = 0;
		do {
			$ids = $this->avatar_user_ids_batch( $last_id, 200 );
			if ( is_wp_error( $ids ) ) {
				\WP_CLI::error( $ids->get_error_message() );
			}
			$more = 200 === count( $ids );
			foreach ( $ids as $id ) {
				$last_id = (int) $id;
				$user    = get_userdata( $last_id );
				if ( ! $user ) {
					continue;
				}
				$row = $this->avatar_row( $user );
				if ( $row['attachment_id'] ) {
					$rows[] = $row;
				}
			}
		} while ( $more );
		return $rows;
	}

	/**
	 * Every user of this site who has avatar uploads disabled, in user ID order.
	 *
	 * @return array<int,array{user_id:int,user_login:string}>
	 */
	private function blocked_rows() {
		$rows  = array();
		$paged = 1;
		do {
			$users = get_users(
				array(
					'blog_id'     => get_current_blog_id(),
					'meta_key'    => Image_Store::user_meta_key( Image_Store::BLOCKED_META ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Operator-run listing, paged.
					'meta_value'  => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Operator-run listing, paged.
					'orderby'     => 'ID',
					'order'       => 'ASC',
					'number'      => 200,
					'paged'       => $paged,
					'count_total' => false,
					'fields'      => array( 'ID', 'user_login' ),
				)
			);
			foreach ( $users as $user ) {
				$rows[] = array(
					'user_id'    => (int) $user->ID,
					'user_login' => (string) $user->user_login,
				);
			}
			++$paged;
			$more = 200 === count( $users );
		} while ( $more );
		return $rows;
	}

	/**
	 * Fetch one bounded keyset page of current-site user IDs with managed avatar metadata.
	 *
	 * @param int $last_id Exclusive lower user ID bound.
	 * @param int $limit   Maximum rows to return.
	 * @return array<int,string>
	 */
	private function avatar_user_ids_batch( $last_id, $limit ) {
		global $wpdb;
		$user_key     = Image_Store::user_meta_key( Image_Store::USER_META );
		$migrated_key = Image_Store::user_meta_key( Image_Store::MIGRATED_USER_META );
		if ( is_multisite() ) {
			return $this->store->database_values(
				$wpdb->prepare(
					"SELECT DISTINCT u.ID FROM %i u INNER JOIN %i m ON u.ID = m.user_id WHERE u.ID > %d AND m.meta_key IN (%s, %s) AND m.meta_value NOT IN ('', '0') AND EXISTS (SELECT 1 FROM %i c WHERE c.user_id = u.ID AND c.meta_key = %s) ORDER BY u.ID ASC LIMIT %d",
					$wpdb->users,
					$wpdb->usermeta,
					$last_id,
					$user_key,
					$migrated_key,
					$wpdb->usermeta,
					$wpdb->get_blog_prefix() . 'capabilities',
					$limit
				)
			);
		}
		return $this->store->database_values(
			$wpdb->prepare(
				"SELECT DISTINCT u.ID FROM %i u INNER JOIN %i m ON u.ID = m.user_id WHERE u.ID > %d AND m.meta_key IN (%s, %s) AND m.meta_value NOT IN ('', '0') ORDER BY u.ID ASC LIMIT %d",
				$wpdb->users,
				$wpdb->usermeta,
				$last_id,
				$user_key,
				$migrated_key,
				$limit
			)
		);
	}

	/**
	 * Dispatch one import job transition and emit formatted output.
	 *
	 * @param string $operation  Transition name (pause, resume, retry, finish).
	 * @param array  $assoc_args Associative CLI flags.
	 * @return void
	 */
	private function run_job_transition( $operation, $assoc_args ) {
		$format = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			\WP_CLI::error( 'Format must be table or json.' );
		}

		$job = $this->migration->import_status();
		if ( is_wp_error( $job ) ) {
			\WP_CLI::error( $job->get_error_message() );
		}
		if ( ! $job ) {
			\WP_CLI::error( 'No import job exists on this site.' );
		}

		$allowed_states = array(
			'pause'  => array( 'running' ),
			'resume' => array( 'paused' ),
			'retry'  => array( 'paused_with_failures' ),
			'finish' => array( 'paused', 'paused_with_failures' ),
		);
		$expected_state = array(
			'pause'  => 'paused',
			'resume' => 'running',
			'retry'  => 'running',
			'finish' => 'complete',
		);

		if ( ! isset( $allowed_states[ $operation ], $expected_state[ $operation ] ) || ! in_array( $job['state'], $allowed_states[ $operation ], true ) ) {
			\WP_CLI::error(
				sprintf(
					'Cannot %1$s job %2$s while it is in state "%3$s".',
					$operation,
					$job['id'],
					$job['state']
				)
			);
		}

		$method = $operation . '_import';
		$result = $this->migration->$method( $job['id'], $job['revision'] );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		if ( ! is_array( $result ) || (int) $result['revision'] !== (int) $job['revision'] + 1 || $result['state'] !== $expected_state[ $operation ] ) {
			\WP_CLI::error(
				sprintf(
					'Could not %1$s job %2$s; current state is "%3$s" (revision %4$d).',
					$operation,
					$job['id'],
					is_array( $result ) && isset( $result['state'] ) ? (string) $result['state'] : 'unknown',
					is_array( $result ) && isset( $result['revision'] ) ? (int) $result['revision'] : 0
				)
			);
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $result ) );
			return;
		}

		\WP_CLI::success(
			sprintf(
				'Job %1$s is now in state "%2$s" (revision %3$d).',
				$result['id'],
				$result['state'],
				$result['revision']
			)
		);
	}
}
