<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class KML_Indexer {

	// Option keys.
	private const OPT_ROOT_PATH   = 'kml_root_path';
	private const OPT_URL_BASE    = 'kml_url_base';
	private const OPT_BATCH_SIZE  = 'kml_batch_size';
	private const OPT_SCAN_QUEUE  = 'kml_scan_queue';
	private const OPT_INDEXING    = 'kml_indexing';
	private const OPT_SCAN_RUN_ID = 'kml_scan_run_id';
	private const OPT_SCAN_STATE  = 'kml_scan_state';

	/** @var string|null Connection-owned advisory lock; never an expiring lease. */
	private static $worker_lock = null;
	private static $author_id = null;
	private static $folder_terms = array();

	/** Allowed extensions (lowercase). */
	private const EXTENSIONS = array( 'mid', 'midi' );

	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );

		add_action( 'kml_daily_scan', array( __CLASS__, 'maybe_start_daily_scan' ) );
		add_action( 'kml_index_tick', array( __CLASS__, 'index_tick' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			self::register_wp_cli();
		}
	}
	private static function force_valid_utf8( string $s ): string {
		// Remove invalid UTF-8 sequences and non-printing control characters.
		$s = wp_check_invalid_utf8( $s, true );
		$s = preg_replace( '/[\x00-\x1F\x7F]/u', '', (string) $s );
		return trim( (string) $s );
	}
	public static function cron_schedules( array $schedules ): array {
		// A short-interval schedule for initial indexing bursts.
		if ( ! isset( $schedules['kml_minutely'] ) ) {
			$schedules['kml_minutely'] = array(
				'interval' => 60,
				'display'  => __( 'Every Minute (KML)', 'kuhmann-midi-library' ),
			);
		}
		return $schedules;
	}

	public static function get_root_path(): string {
		$val = (string) get_option( self::OPT_ROOT_PATH, '' );
		return rtrim( $val, "/\\ \t\n\r\0\x0B" );
	}

	public static function get_url_base(): string {
		$val = (string) get_option( self::OPT_URL_BASE, '' );
		return rtrim( $val, "/\\ \t\n\r\0\x0B" );
	}

	public static function get_batch_size(): int {
		$val = (int) get_option( self::OPT_BATCH_SIZE, 300 );
		if ( $val < 10 ) {
			$val = 10;
		}
		if ( $val > 2000 ) {
			$val = 2000;
		}
		return $val;
	}

	private static function empty_stats(): array {
		return array(
			'started_at' => time(), 'finished_at' => null, 'ticks' => 0,
			'directories' => 0, 'files' => 0, 'inserted' => 0, 'updated' => 0,
			'unchanged' => 0, 'metadata_writes' => 0, 'taxonomy_writes' => 0,
			'skipped' => 0, 'errors' => 0,
		);
	}

	/** Queue and counters share one checkpoint so they cannot advance separately. */
	private static function scan_state(): array {
		$state = get_option( self::OPT_SCAN_STATE, null );
		if ( is_array( $state ) ) {
			return $state;
		}
		// Resume queues saved by earlier plugin versions.
		$queue = get_option( self::OPT_SCAN_QUEUE, array() );
		$run_id = (int) get_option( self::OPT_SCAN_RUN_ID, 0 );
		$stats = self::empty_stats();
		$stats['started_at'] = $run_id ?: null;
		return array(
			'indexing' => (bool) get_option( self::OPT_INDEXING, false ),
			'queue' => is_array( $queue ) ? $queue : array(),
			'run_id' => $run_id, 'stats' => $stats,
		);
	}

	public static function is_indexing(): bool {
		return (bool) self::scan_state()['indexing'];
	}

	public static function get_status(): array {
		$state = self::scan_state();
		return array(
			'indexing'   => (bool) $state['indexing'],
			'queue_len'  => count( $state['queue'] ),
			'root_path'  => self::get_root_path(),
			'url_base'   => self::get_url_base(),
			'batch_size' => self::get_batch_size(),
			'run_id'     => $state['run_id'],
			'stats'      => $state['stats'],
		);
	}

	/**
	 * MySQL/MariaDB releases this lock when the connection dies, including crashes.
	 * A time-based lease could expire while a slow worker is still writing posts.
	 */
	private static function acquire_worker_lock(): bool {
		global $wpdb;
		// Prevent reentrant callbacks from acquiring the same connection's lock.
		if ( null !== self::$worker_lock ) {
			return false;
		}
		$name = 'kml_index_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . ':' . $wpdb->options );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) {
			return false;
		}
		self::$worker_lock = $name;
		// A request may have cached options before another worker checkpointed.
		foreach ( array( self::OPT_SCAN_STATE, self::OPT_SCAN_QUEUE, self::OPT_INDEXING, self::OPT_SCAN_RUN_ID, self::OPT_ROOT_PATH, self::OPT_URL_BASE, self::OPT_BATCH_SIZE, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		return true;
	}

	private static function assert_worker_lock(): void {
		global $wpdb;
		if ( null === self::$worker_lock || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::$worker_lock ) ) ) {
			throw new RuntimeException( 'KML indexing lost its database worker lock; progress was not advanced.' );
		}
	}

	private static function release_worker_lock(): void {
		global $wpdb;
		$name = self::$worker_lock;
		self::$worker_lock = null;
		if ( null !== $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/** Start an idle scan or resume its existing checkpoint without resetting it. */
	public static function start_index(): bool {
		if ( ! self::acquire_worker_lock() ) {
			return false;
		}
		try {
			return self::start_index_locked();
		} finally {
			self::release_worker_lock();
		}
	}

	private static function start_index_locked(): bool {
		self::assert_worker_lock();
		$root = self::get_root_path();
		if ( '' === $root || ! is_dir( $root ) || ! is_readable( $root ) ) {
			return false;
		}
		// Schedule before initializing state so a crash cannot leave an unscheduled run.
		if ( ! wp_next_scheduled( 'kml_index_tick' ) && ! wp_schedule_event( time() + 10, 'kml_minutely', 'kml_index_tick' ) ) {
			throw new RuntimeException( 'KML could not schedule its recovery ticks.' );
		}
		$state = self::scan_state();
		if ( ! $state['indexing'] ) {
			$state = array(
				'indexing' => true,
				'queue' => array( array( 'dir' => '', 'after' => null ) ),
				'run_id' => max( time(), (int) $state['run_id'] + 1 ),
				'stats' => self::empty_stats(),
			);
			self::save_scan_state( $state );
		}
		return true;
	}

	public static function maybe_start_daily_scan(): void {
		self::start_index();
	}

	/** Return false if another worker owns the queue. */
	public static function index_tick(): bool {
		if ( ! self::acquire_worker_lock() ) {
			return false;
		}
		try {
			self::process_index_tick();
			return true;
		} finally {
			self::release_worker_lock();
		}
	}

	private static function process_index_tick(): void {
		self::assert_worker_lock();
		$state = self::scan_state();
		if ( ! $state['indexing'] ) {
			// A worker may have died after its final checkpoint but before cleanup.
			wp_clear_scheduled_hook( 'kml_index_tick' );
			return;
		}
		self::reset_lookup_caches();
		clearstatcache();
		$configured_root = self::get_root_path();
		$root = '' !== $configured_root ? realpath( $configured_root ) : false;
		$stats = $state['stats'];
		$stats['ticks']++;
		$queue = $state['queue'];
		$files_processed = 0;
		$dirs_opened = 0;
		$max_files = self::get_batch_size();
		$max_dirs = max( 50, (int) ceil( $max_files / 2 ) );
		if ( ! $root || ! is_dir( $root ) || ! is_readable( $root ) ) {
			$stats['errors']++;
			$queue = array();
		}

		while ( $queue && $files_processed < $max_files && $dirs_opened < $max_dirs ) {
			self::assert_worker_lock();
			$frame = array_shift( $queue );
			if ( is_string( $frame ) ) {
				$frame = array( 'dir' => $frame, 'after' => null );
			}
			$abs_dir = self::join_paths( $root, $frame['dir'] );
			$real_dir = realpath( $abs_dir );
			$dirs_opened++;
			if ( ! $real_dir || ! is_dir( $real_dir ) || ! is_readable( $real_dir ) || is_link( $abs_dir )
				|| ( $real_dir !== $root && 0 !== strpos( $real_dir, rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) ) {
				$stats['errors']++;
				continue;
			}
			$entries = @scandir( $abs_dir );
			if ( ! is_array( $entries ) ) {
				$stats['errors']++;
				continue;
			}
			// Byte ordering must match strcmp when resuming the saved cursor.
			sort( $entries, SORT_STRING );
			$complete = true;
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry || ( null !== $frame['after'] && strcmp( $entry, $frame['after'] ) <= 0 ) ) {
					continue;
				}
				if ( $files_processed >= $max_files ) {
					$complete = false;
					break;
				}
				$frame['after'] = $entry;
				$abs_path = self::join_paths( $abs_dir, $entry );
				$rel_path = ltrim( self::join_paths( $frame['dir'], $entry ), '/\\' );
				if ( is_dir( $abs_path ) ) {
					// Directory links can create cycles or escape the library.
					if ( ! is_link( $abs_path ) ) {
						$queue[] = array( 'dir' => $rel_path, 'after' => null );
					}
					continue;
				}
				if ( ! in_array( strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true ) ) {
					continue;
				}
				self::assert_worker_lock();
				$result = self::index_file( $abs_path, $rel_path );
				foreach ( $result as $key => $count ) {
					$stats[ $key ] += $count;
				}
				$files_processed++;
				$stats['files']++;
			}
			if ( $complete ) {
				$stats['directories']++;
			} else {
				array_unshift( $queue, $frame );
			}
		}
		self::assert_worker_lock();
		$state['queue'] = array_values( $queue );
		$state['indexing'] = ! empty( $queue );
		if ( ! $state['indexing'] ) {
			$stats['finished_at'] = time();
		}
		$state['stats'] = $stats;
		self::save_scan_state( $state );
		if ( ! $state['indexing'] ) {
			wp_clear_scheduled_hook( 'kml_index_tick' );
		}
	}

	private static function save_scan_state( array $state ): void {
		self::assert_worker_lock();
		if ( ! update_option( self::OPT_SCAN_STATE, $state, false ) ) {
			throw new RuntimeException( 'KML could not save its scan checkpoint; the next worker will retry this batch.' );
		}
	}

	private static function reset_lookup_caches(): void {
		self::$author_id = null;
		self::$folder_terms = array();
	}

	/** Index one file, returning actual post, metadata and relationship writes. */
	private static function index_file( string $abs_file, string $rel_file ): array {
		$root = self::get_root_path();
		if ( '' === $root ) {
			return array( 'skipped' => 1 );
		}
		$real_root = realpath( $root );
		$real_file = realpath( $abs_file );
		if ( ! $real_root || ! is_dir( $real_root ) || ! $real_file
			|| ! is_file( $real_file ) || ! is_readable( $real_file )
			|| ! in_array( strtolower( pathinfo( $real_file, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true )
			|| 0 !== strpos( $real_file, rtrim( $real_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
			return array( 'skipped' => 1 );
		}
		$filesize = @filesize( $real_file );
		$mtime = @filemtime( $real_file );
		if ( false === $filesize || false === $mtime ) {
			return array( 'errors' => 1 );
		}
		$folder_rel = trim( str_replace( '\\', '/', dirname( $rel_file ) ), '/' );
		if ( '.' === $folder_rel ) {
			$folder_rel = '';
		}
		$existing = get_posts(
			array(
				'post_type' => KML_Post_Types::POST_TYPE,
				'post_status' => array( 'publish', 'draft', 'pending', 'private' ),
				'fields' => 'ids', 'meta_key' => 'kml_relpath', 'meta_value' => $rel_file,
				'posts_per_page' => 1, 'no_found_rows' => true,
			)
		);
		$post_id = $existing ? (int) $existing[0] : 0;
		$current = $post_id ? get_post( $post_id ) : null;
		if ( $post_id && ! $current ) {
			return array( 'errors' => 1 );
		}
		$title = self::force_valid_utf8( self::nice_title_from_filename( basename( $rel_file ) ) );
		$post_data = array(
			'post_type' => KML_Post_Types::POST_TYPE,
			'post_title' => $title,
			'post_name' => self::unique_slug_for_relpath( $title, $rel_file ),
			'post_status' => 'publish',
		);
		// A collision may have added a suffix. Avoid its lookup for the common match.
		if ( $current && $current->post_name !== $post_data['post_name'] ) {
			$post_data['post_name'] = wp_unique_post_slug( $post_data['post_name'], $post_id, 'publish', KML_Post_Types::POST_TYPE, 0 );
		}
		$author_id = self::default_author_id();
		if ( $author_id > 0 ) {
			$post_data['post_author'] = $author_id;
		}
		$current_excerpt = $current ? trim( (string) $current->post_excerpt ) : '';
		if ( ! $current || '' === $current_excerpt || self::is_legacy_summary( $current_excerpt ) ) {
			$post_data['post_excerpt'] = self::summary_from_file( $title, $rel_file, $folder_rel, $filesize, $mtime );
		}
		$result = array( 'inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'metadata_writes' => 0, 'taxonomy_writes' => 0, 'errors' => 0 );
		if ( $current ) {
			$changes = array();
			foreach ( $post_data as $key => $value ) {
				if ( (string) $current->$key !== (string) $value ) {
					$changes[ $key ] = $value;
				}
			}
			if ( $changes ) {
				$changes['ID'] = $post_id;
				self::assert_worker_lock();
				$saved = wp_update_post( wp_slash( $changes ), true );
				if ( is_wp_error( $saved ) || ! $saved ) {
					self::log_save_error( $rel_file, $saved );
					return array( 'errors' => 1 );
				}
				$result['updated']++;
			}
		} else {
			// Store the lookup key as part of creation, before processing other metadata.
			$post_data['meta_input'] = array( 'kml_relpath' => $rel_file );
			self::assert_worker_lock();
			$saved = wp_insert_post( wp_slash( $post_data ), true );
			if ( is_wp_error( $saved ) || ! $saved ) {
				self::log_save_error( $rel_file, $saved );
				return array( 'errors' => 1 );
			}
			$post_id = (int) $saved;
			$result['inserted']++;
			if ( metadata_exists( 'post', $post_id, 'kml_relpath' ) && get_post_meta( $post_id, 'kml_relpath', true ) === $rel_file ) {
				$result['metadata_writes']++; // The relpath inserted with the post.
			}
		}

		$metadata = array(
			'kml_relpath' => $rel_file, 'kml_abspath' => $real_file,
			'kml_filesize' => $filesize, 'kml_mtime' => $mtime,
			'kml_filename' => basename( $rel_file ), 'kml_folder_rel' => $folder_rel,
		);
		foreach ( array( KML_Post_Types::META_VIEW_COUNT, KML_Post_Types::META_DOWNLOAD_COUNT ) as $key ) {
			if ( ! metadata_exists( 'post', $post_id, $key ) ) {
				self::assert_worker_lock();
				// Do not overwrite a counter initialized by a simultaneous visitor.
				if ( add_post_meta( $post_id, $key, 0, true ) ) {
					$result['metadata_writes']++;
				} elseif ( ! metadata_exists( 'post', $post_id, $key ) ) {
					$result['errors']++;
				}
			}
		}
		$url = self::file_url_from_relpath( $rel_file );
		if ( '' !== $url ) {
			$metadata['kml_file_url'] = $url;
		} elseif ( metadata_exists( 'post', $post_id, 'kml_file_url' ) ) {
			self::assert_worker_lock();
			if ( delete_post_meta( $post_id, 'kml_file_url' ) ) {
				$result['metadata_writes']++;
			} else {
				$result['errors']++;
			}
		}
		foreach ( $metadata as $key => $value ) {
			if ( metadata_exists( 'post', $post_id, $key ) && (string) get_post_meta( $post_id, $key, true ) === (string) $value ) {
				continue;
			}
			self::assert_worker_lock();
			if ( false !== update_post_meta( $post_id, $key, wp_slash( $value ) ) ) {
				$result['metadata_writes']++;
			} else {
				$result['errors']++;
			}
		}
		$folder_term_id = self::ensure_folder_terms( $folder_rel );
		$terms = wp_get_object_terms( $post_id, KML_Post_Types::TAX_FOLDER, array( 'fields' => 'ids' ) );
		if ( $folder_term_id < 0 || is_wp_error( $terms ) ) {
			$result['errors']++;
		} else {
			$desired = $folder_term_id ? array( $folder_term_id ) : array();
			$terms = array_map( 'intval', $terms );
			sort( $terms, SORT_NUMERIC );
			if ( $terms !== $desired ) {
				self::assert_worker_lock();
				if ( is_wp_error( wp_set_object_terms( $post_id, $desired, KML_Post_Types::TAX_FOLDER, false ) ) ) {
					$result['errors']++;
				} else {
					$result['taxonomy_writes']++;
				}
			}
		}
		if ( 0 === array_sum( $result ) ) {
			$result['unchanged'] = 1;
		}
		return $result;
	}

	private static function log_save_error( string $rel_file, $error ): void {
		$message = sprintf( '[KML] Save failed for %s: %s', $rel_file, is_wp_error( $error ) ? $error->get_error_message() : 'No post ID returned.' );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::warning( $message );
		} else {
			error_log( $message );
		}
	}

	/**
	 * Ensures that a relative folder path exists as hierarchical taxonomy terms.
	 * Returns the deepest term ID, zero for no folder, or -1 on failure.
	 */
	private static function ensure_folder_terms( string $folder_rel ): int {
		$folder_rel = trim( str_replace( '\\', '/', $folder_rel ), '/' );
		$parts = array_filter( array_map( 'sanitize_title', explode( '/', $folder_rel ) ), static function ( $part ) { return '' !== $part; } );
		$parent = 0;
		$built = array();
		foreach ( $parts as $slug ) {
			$built[] = $slug;
			$path_key = implode( '/', $built );
			if ( isset( self::$folder_terms[ $path_key ] ) ) {
				$parent = self::$folder_terms[ $path_key ];
				continue;
			}
			$term = term_exists( $slug, KML_Post_Types::TAX_FOLDER, $parent );
			if ( ! $term ) {
				self::assert_worker_lock();
				$term = wp_insert_term(
					ucwords( str_replace( array( '-', '_' ), ' ', $slug ) ),
					KML_Post_Types::TAX_FOLDER,
					array( 'slug' => $slug, 'parent' => $parent )
				);
			}
			if ( is_wp_error( $term ) || ! $term ) {
				return -1;
			}
			$parent = (int) ( is_array( $term ) ? $term['term_id'] : $term );
			self::$folder_terms[ $path_key ] = $parent;
		}
		return $parent;
	}

	private static function nice_title_from_filename( string $filename ): string {
		$name = preg_replace( '/\.(mid|midi)$/i', '', $filename );
		$name = str_replace( array( '_', '-' ), ' ', $name );
		$name = preg_replace( '/\s+/', ' ', (string) $name );
		$name = trim( (string) $name );
		if ( '' === $name ) {
			$name = $filename;
		}
		return $name;
	}

	private static function summary_from_file( string $title, string $rel_file, string $folder_rel, int $filesize, int $mtime ): string {
		$summary = sprintf(
			/* translators: %s: MIDI file title. */
			__( 'Download the %s MIDI file from the Kuhmann / Disklavier World mirror.', 'kuhmann-midi-library' ),
			$title
		);

		$folder_label = trim( str_replace( '/', ' / ', str_replace( '\\', '/', $folder_rel ) ) );
		if ( '' !== $folder_label ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: folder path. */
				__( 'This Yamaha Disklavier-ready MIDI download is filed under %s.', 'kuhmann-midi-library' ),
				$folder_label
			);
		}

		$filename = basename( $rel_file );
		if ( '' !== $filename ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: filename. */
				__( 'Filename: %s.', 'kuhmann-midi-library' ),
				$filename
			);
		}

		if ( $filesize > 0 ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: formatted file size. */
				__( 'File size: %s.', 'kuhmann-midi-library' ),
				size_format( $filesize )
			);
		}

		if ( $mtime > 0 ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: localized modified date. */
				__( 'Last updated: %s.', 'kuhmann-midi-library' ),
				date_i18n( get_option( 'date_format' ), $mtime )
			);
		}

		return self::force_valid_utf8( $summary );
	}

	private static function default_author_id(): int {
		if ( null === self::$author_id ) {
			self::$author_id = self::lookup_default_author_id();
		}
		return self::$author_id;
	}

	private static function lookup_default_author_id(): int {
		$author_id = (int) apply_filters( 'kml_default_author_user_id', 0 );
		if ( $author_id > 0 && get_userdata( $author_id ) ) {
			return $author_id;
		}

		foreach ( array( 'peppe', 'alexanderpeppe', 'alexander-peppe', 'alexander_peppe' ) as $login ) {
			$user = get_user_by( 'login', $login );
			if ( $user ) {
				return (int) $user->ID;
			}
		}

		$user = get_user_by( 'slug', 'peppe' );
		if ( $user ) {
			return (int) $user->ID;
		}

		$users = get_users(
			array(
				'search'         => 'Alexander Peppe',
				'search_columns' => array( 'display_name', 'user_login', 'user_nicename' ),
				'number'         => 5,
			)
		);

		foreach ( $users as $user ) {
			if ( isset( $user->display_name ) && 0 === strcasecmp( 'Alexander Peppe', (string) $user->display_name ) ) {
				return (int) $user->ID;
			}
		}

		return 0;
	}

	private static function is_legacy_summary( string $summary ): bool {
		$summary = strtolower( wp_strip_all_tags( $summary ) );
		return false !== strpos( $summary, 'is a downloadable file resource' )
			&& false !== strpos( $summary, 'related instructions or context available on the site' );
	}

	/**
	 * Build a stable, unique slug: {title}-{short-hash}
	 */
	private static function unique_slug_for_relpath( string $title, string $rel_file ): string {
		$base = sanitize_title( $title );
		if ( '' === $base ) {
			$base = 'midi';
		}
		$hash = substr( md5( $rel_file ), 0, 8 );
		return _truncate_post_slug( $base, 191 ) . '-' . $hash;
	}

	public static function file_url_from_relpath( string $rel_file ): string {
		$base = self::get_url_base();
		if ( empty( $base ) ) {
			return '';
		}

		$rel_file = str_replace( '\\', '/', $rel_file );
		$rel_file = ltrim( $rel_file, '/' );
		$rel_file = implode( '/', array_map( 'rawurlencode', explode( '/', $rel_file ) ) );

		// Note: if files are not directly web-accessible, leave URL base empty and use the download endpoint.
		return esc_url_raw( trailingslashit( $base ) . $rel_file );
	}

	private static function join_paths( string $a, string $b ): string {
		if ( '' === $b ) {
			return rtrim( $a, "/\\" );
		}
		return rtrim( $a, "/\\" ) . '/' . ltrim( $b, "/\\" );
	}

	private static function register_wp_cli(): void {
		WP_CLI::add_command(
			'kml index',
			function ( $args, $assoc_args ) {
				if ( ! self::acquire_worker_lock() ) {
					WP_CLI::error( 'Another KML index worker is running, or the database worker lock is unavailable.' );
					return;
				}
				$error = '';
				try {
					$batch = isset( $assoc_args['batch'] ) ? (int) $assoc_args['batch'] : 500;
					update_option( self::OPT_BATCH_SIZE, $batch, false );
					if ( ! self::start_index_locked() ) {
						throw new RuntimeException( 'The configured MIDI root is not a readable directory.' );
					}
					WP_CLI::log( 'Indexing started/resumed. Running ticks until done...' );
					while ( self::is_indexing() ) {
						self::process_index_tick();
						$status = self::get_status();
						WP_CLI::log( sprintf( 'Queue: %d dirs remaining; files: %d; inserted: %d; updated: %d; unchanged: %d; errors: %d', $status['queue_len'], $status['stats']['files'], $status['stats']['inserted'], $status['stats']['updated'], $status['stats']['unchanged'], $status['stats']['errors'] ) );
					}
				} catch ( Throwable $exception ) {
					$error = $exception->getMessage();
				} finally {
					self::release_worker_lock();
				}
				// WP_CLI::error exits; call it after finally releases the worker lock.
				if ( '' !== $error ) {
					WP_CLI::error( $error );
					return;
				}
				WP_CLI::log( wp_json_encode( self::get_status()['stats'], JSON_PRETTY_PRINT ) );
				if ( self::get_status()['stats']['errors'] > 0 ) {
					WP_CLI::error( 'Indexing finished with errors; inspect the run statistics and retry.' );
					return;
				}
				WP_CLI::success( 'Indexing complete.' );
			},
			array(
				'shortdesc' => 'Index the configured Kuhmann MIDI directory into WordPress.',
				'synopsis'  => array(
					array(
						'type'        => 'assoc',
						'name'        => 'batch',
						'description' => 'Max MIDI files processed per tick.',
						'optional'    => true,
					),
				),
			)
		);

		WP_CLI::add_command(
			'kml status',
			function () {
				$status = self::get_status();
				WP_CLI::log( wp_json_encode( $status, JSON_PRETTY_PRINT ) );
			},
			array(
				'shortdesc' => 'Show Kuhmann MIDI indexer status.',
			)
		);
	}
}

KML_Indexer::init();
