<?php
/**
 * Dependency-free indexer regressions using the real indexer and WordPress stubs.
 * Run: php tests/indexer.php
 * Database ownership/disconnect behavior is modeled here, not a live MySQL test.
 */
error_reporting( E_ALL );
set_error_handler( static function ( $severity, $message, $file, $line ) {
	if ( error_reporting() & $severity ) {
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
	return false;
} );
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );
define( 'DB_NAME', 'kml_test' );
class WP_Error {
	public function get_error_message() { return 'Injected save failure'; }
}
class KML_Post_Types {
	const POST_TYPE = 'kml_midi';
	const TAX_FOLDER = 'kml_folder';
	const META_VIEW_COUNT = 'kml_views';
	const META_DOWNLOAD_COUNT = 'kml_downloads';
}
class WP_CLI {
	public static $commands = array();
	public static $logs = array();
	public static $on_log;
	public static function add_command( $name, $callback, $options = array() ) { self::$commands[ $name ] = $callback; }
	public static function log( $message ) {
		self::$logs[] = $message;
		if ( self::$on_log ) { ( self::$on_log )( $message ); }
	}
	public static function success( $message ) { self::$logs[] = $message; }
	public static function warning( $message ) { self::$logs[] = $message; }
	public static function error( $message ) { throw new RuntimeException( $message ); }
}
class Indexer_Test_DB {
	public $options = 'wp_options';
	public $connection = 1;
	public $owner;
	public $lock_name;
	public $unavailable = false;
	public $acquisitions = 0;
	public $releases = 0;
	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) { $query = preg_replace( '/%s/', "'" . addslashes( (string) $arg ) . "'", $query, 1 ); }
		return $query;
	}
	public function get_var( $sql ) {
		preg_match( "/'([^']+)'/", $sql, $match );
		if ( false !== strpos( $sql, 'GET_LOCK(' ) ) {
			check( false !== strpos( $sql, ', 0)' ), 'Contending workers must not block or spin.' );
			check( strlen( $match[1] ) <= 64, 'The database lock name must fit the MySQL limit.' );
			if ( $this->unavailable ) { return null; }
			if ( null !== $this->owner ) { return '0'; }
			$this->lock_name = $match[1];
			$this->owner = $this->connection;
			$this->acquisitions++;
			return '1';
		}
		if ( false !== strpos( $sql, 'IS_USED_LOCK(' ) ) {
			return $this->owner === $this->connection && $match[1] === $this->lock_name ? '1' : '0';
		}
		if ( false !== strpos( $sql, 'RELEASE_LOCK(' ) ) {
			if ( $this->owner !== $this->connection ) { return '0'; }
			check( $match[1] === $this->lock_name, 'Release must address the acquired lock.' );
			$this->owner = null;
			$this->releases++;
			return '1';
		}
		throw new RuntimeException( 'Unexpected SQL: ' . $sql );
	}
	public function disconnect_owner() { $this->owner = null; }
}
$checks = 0;
function check( $condition, $message ) {
	$GLOBALS['checks']++;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $value, $domain = '' ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_check_invalid_utf8( $value, $strip = false ) { return $value; }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function sanitize_title( $value ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $value ) ), '-' ); }
function _truncate_post_slug( $slug, $length = 200 ) { return substr( $slug, 0, $length ); }
function wp_slash( $value ) {
	return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value );
}
function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}
function size_format( $size ) { return $size . ' B'; }
function date_i18n( $format, $time ) { return gmdate( $format, $time ); }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function esc_url_raw( $value ) { return $value; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function get_option( $key, $default = false ) {
	if ( array_key_exists( $key, $GLOBALS['option_cache'] ) ) { return $GLOBALS['option_cache'][ $key ]; }
	return $GLOBALS['options'][ $key ] ?? $default;
}
function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['calls']['options']++;
	if ( 'kml_scan_state' === $key && $GLOBALS['fail_checkpoint'] ) { return false; }
	if ( isset( $GLOBALS['options'][ $key ] ) && $GLOBALS['options'][ $key ] === $value ) { return false; }
	$GLOBALS['options'][ $key ] = $value;
	unset( $GLOBALS['option_cache'][ $key ] );
	return true;
}
function wp_cache_delete( $key, $group ) { unset( $GLOBALS['option_cache'][ $key ] ); }
function wp_next_scheduled( $hook ) { return $GLOBALS['scheduled'][ $hook ] ?? false; }
function wp_schedule_event( $time, $schedule, $hook ) { $GLOBALS['scheduled'][ $hook ] = $time; return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['scheduled'][ $hook ] ); }
function get_posts( $args ) {
	if ( $GLOBALS['on_find'] ) { ( $GLOBALS['on_find'] )(); }
	foreach ( $GLOBALS['posts'] as $id => $post ) {
		if ( $post->post_type === $args['post_type'] && in_array( $post->post_status, $args['post_status'], true )
			&& ( $GLOBALS['meta'][ $id ][ $args['meta_key'] ] ?? null ) === $args['meta_value'] ) { return array( $id ); }
	}
	return array();
}
function get_post( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? clone $GLOBALS['posts'][ $id ] : null; }
function wp_unique_post_slug( $slug, $id, $status, $type, $parent ) {
	$base = $slug;
	$suffix = 2;
	while ( true ) {
		$collision = false;
		foreach ( $GLOBALS['posts'] as $post ) {
			if ( $post->ID !== $id && $post->post_name === $slug ) { $collision = true; break; }
		}
		if ( ! $collision ) { return $slug; }
		$slug = _truncate_post_slug( $base, 200 - strlen( (string) $suffix ) - 1 ) . '-' . $suffix++;
	}
}
function wp_insert_post( $data, $wp_error = false ) {
	$GLOBALS['calls']['insert']++;
	if ( $GLOBALS['fail_save'] ) { return new WP_Error(); }
	$data = wp_unslash( $data );
	$id = count( $GLOBALS['posts'] ) + 1;
	$data['post_name'] = wp_unique_post_slug( $data['post_name'], $id, $data['post_status'], $data['post_type'], 0 );
	$metadata = $data['meta_input'] ?? array();
	unset( $data['meta_input'] );
	$GLOBALS['posts'][ $id ] = (object) array_merge( array(
		'ID' => $id, 'post_author' => '0', 'post_excerpt' => '', 'post_content' => '',
		'post_modified' => '2020-01-01 00:00:00', 'post_modified_gmt' => '2020-01-01 05:00:00',
	), $data );
	foreach ( $metadata as $key => $value ) { update_post_meta( $id, $key, wp_slash( $value ) ); }
	return $id;
}
function wp_update_post( $data, $wp_error = false ) {
	$GLOBALS['calls']['update']++;
	if ( $GLOBALS['fail_save'] ) { return new WP_Error(); }
	$data = wp_unslash( $data );
	$id = $data['ID'];
	foreach ( $data as $key => $value ) { $GLOBALS['posts'][ $id ]->$key = $value; }
	$GLOBALS['posts'][ $id ]->post_modified = '2026-11-27 10:00:00';
	$GLOBALS['posts'][ $id ]->post_modified_gmt = '2026-11-27 15:00:00';
	return $id;
}
function metadata_exists( $type, $id, $key ) { return array_key_exists( $key, $GLOBALS['meta'][ $id ] ?? array() ); }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function add_post_meta( $id, $key, $value, $unique = false ) {
	if ( $unique && metadata_exists( 'post', $id, $key ) ) { $GLOBALS['calls']['meta']++; return false; }
	return update_post_meta( $id, $key, $value );
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['calls']['meta']++;
	$value = (string) wp_unslash( $value );
	if ( metadata_exists( 'post', $id, $key ) && get_post_meta( $id, $key, true ) === $value ) { return false; }
	$GLOBALS['meta'][ $id ][ $key ] = $value;
	return true;
}
function delete_post_meta( $id, $key ) {
	$GLOBALS['calls']['meta']++;
	$exists = metadata_exists( 'post', $id, $key );
	unset( $GLOBALS['meta'][ $id ][ $key ] );
	return $exists;
}
function apply_filters( $tag, $default ) {
	$GLOBALS['calls']['author_filter']++;
	return $GLOBALS['author_filter'];
}
function get_userdata( $id ) { $GLOBALS['calls']['user']++; return $id === $GLOBALS['author'] ? (object) array( 'ID' => $id ) : false; }
function get_user_by( $key, $value ) { $GLOBALS['calls']['user']++; return $GLOBALS['author'] && 'peppe' === $value ? (object) array( 'ID' => $GLOBALS['author'] ) : false; }
function get_users( $args ) { $GLOBALS['calls']['user']++; return array(); }
function term_exists( $slug, $taxonomy, $parent ) {
	$GLOBALS['calls']['term_lookup']++;
	foreach ( $GLOBALS['terms'] as $id => $term ) {
		if ( $term['slug'] === $slug && $term['parent'] === $parent ) { return array( 'term_id' => (string) $id ); }
	}
	return null;
}
function wp_insert_term( $name, $taxonomy, $args ) {
	$GLOBALS['calls']['term_insert']++;
	if ( $GLOBALS['fail_term'] ) { return new WP_Error(); }
	$id = count( $GLOBALS['terms'] ) + 1;
	$GLOBALS['terms'][ $id ] = $args;
	return array( 'term_id' => $id );
}
function wp_get_object_terms( $id, $taxonomy, $args ) { return array_map( 'strval', $GLOBALS['relationships'][ $id ] ?? array() ); }
function wp_set_object_terms( $id, $terms, $taxonomy, $append ) {
	$GLOBALS['calls']['taxonomy']++;
	$GLOBALS['relationships'][ $id ] = $terms;
	return $terms;
}
function reset_calls() {
	$GLOBALS['calls'] = array_fill_keys( array( 'insert', 'update', 'meta', 'taxonomy', 'term_lookup', 'term_insert', 'user', 'author_filter', 'options' ), 0 );
}
function reset_fixture( $root ) {
	$GLOBALS['options'] = array( 'kml_root_path' => $root, 'kml_url_base' => 'https://example.test/midi', 'kml_batch_size' => 10, 'date_format' => 'Y-m-d' );
	foreach ( array( 'posts', 'meta', 'terms', 'relationships', 'scheduled', 'option_cache' ) as $key ) { $GLOBALS[ $key ] = array(); }
	$GLOBALS['wpdb'] = new Indexer_Test_DB();
	$GLOBALS['author'] = 7;
	$GLOBALS['author_filter'] = 0;
	$GLOBALS['fail_save'] = false;
	$GLOBALS['fail_term'] = false;
	$GLOBALS['fail_checkpoint'] = false;
	$GLOBALS['on_find'] = null;
	WP_CLI::$on_log = null;
	reset_calls();
}
function finish_scan() {
	$ticks = 0;
	while ( KML_Indexer::is_indexing() ) {
		check( ++$ticks < 100, 'Traversal must terminate without cycling.' );
		$before = KML_Indexer::get_status()['stats']['files'];
		check( KML_Indexer::index_tick(), 'An uncontended tick should run.' );
		check( KML_Indexer::get_status()['stats']['files'] - $before <= KML_Indexer::get_batch_size(), 'A tick must respect its file budget.' );
	}
	return KML_Indexer::get_status()['stats'];
}
function scan() { check( KML_Indexer::start_index(), 'A readable idle library must start.' ); return finish_scan(); }
function expect_exception( $callback, $message ) {
	try { $callback(); } catch ( RuntimeException $error ) { check( false !== strpos( $error->getMessage(), $message ), 'Unexpected error: ' . $error->getMessage() ); return; }
	throw new RuntimeException( 'Expected failure: ' . $message );
}
function put_midi( $root, $relative ) {
	$path = $root . '/' . $relative;
	if ( ! is_dir( dirname( $path ) ) ) { mkdir( dirname( $path ), 0777, true ); }
	file_put_contents( $path, 'MThd-test-midi' );
}
$fixture_dir = sys_get_temp_dir() . '/kml-indexer-' . bin2hex( random_bytes( 6 ) );
mkdir( $fixture_dir );
register_shutdown_function( static function () use ( $fixture_dir ) {
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fixture_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $items as $item ) {
		if ( $item->isDir() && ! $item->isLink() ) { rmdir( $item->getPathname() ); } else { unlink( $item->getPathname() ); }
	}
	rmdir( $fixture_dir );
} );
$root = $fixture_dir . '/library';
mkdir( $root );
$expected_paths = array();
for ( $i = 0; $i < 25; $i++ ) { $expected_paths[] = sprintf( 'a%02d.mid', $i ); }
for ( $i = 0; $i < 23; $i++ ) { $expected_paths[] = sprintf( 'z-after-boundary/shared/deep/b%02d.MIDI', $i ); }
foreach ( array( 'z-after-boundary/shared/other/song.mid', '0/zero.mid', ' spaced /song.mid', "z-last/O'Brien.mid" ) as $path ) { $expected_paths[] = $path; }
foreach ( $expected_paths as $path ) { put_midi( $root, $path ); }
for ( $i = 0; $i < 57; $i++ ) { mkdir( $root . '/empty-' . $i ); }
file_put_contents( $root . '/z-ignored.txt', 'ignore' );
put_midi( $fixture_dir, 'outside/outside.mid' );
symlink( $root, $root . '/cycle' );
symlink( $fixture_dir . '/outside', $root . '/outside-link' );
reset_fixture( $root );
require dirname( __DIR__ ) . '/includes/class-kml-indexer.php';

// Acceptance: nested and sibling directories survive both file and directory limits.
$stats = scan();
$indexed_paths = array_column( $GLOBALS['meta'], 'kml_relpath' );
sort( $indexed_paths, SORT_STRING );
sort( $expected_paths, SORT_STRING );
check( $expected_paths === $indexed_paths, 'Every MIDI file must be indexed exactly once across boundaries, including spaces and quotes.' );
check( 65 === $stats['directories'], 'Every real directory, including empty ones, must be completed once.' );
check( count( $expected_paths ) === $stats['inserted'] && 0 === $stats['updated'] && 0 === $stats['errors'], 'First-run statistics must reflect inserts without updates/errors.' );
check( $GLOBALS['calls']['meta'] === $stats['metadata_writes'] && $GLOBALS['calls']['taxonomy'] === $stats['taxonomy_writes'], 'Statistics must count actual metadata and relationship writes.' );
check( $stats['ticks'] > 5 && null !== $stats['finished_at'], 'The scan must span batches and record completion.' );
check( ! wp_next_scheduled( 'kml_index_tick' ), 'Completed scans must clear the burst schedule.' );
wp_schedule_event( time(), 'kml_minutely', 'kml_index_tick' );
KML_Indexer::index_tick();
check( ! wp_next_scheduled( 'kml_index_tick' ), 'An idle tick must clean up scheduling left behind by an interrupted completion.' );
$dates = array_map( static function ( $post ) { return array( $post->post_modified, $post->post_modified_gmt ); }, $GLOBALS['posts'] );
$run_id = KML_Indexer::get_status()['run_id'];
reset_calls();
$stats = scan();
check( 0 === $GLOBALS['calls']['insert'] && 0 === $GLOBALS['calls']['update'], 'An unchanged second scan must perform zero post inserts or updates.' );
check( 0 === $GLOBALS['calls']['meta'] && 0 === $GLOBALS['calls']['taxonomy'] && 0 === $GLOBALS['calls']['term_insert'], 'An unchanged scan must perform no metadata or taxonomy writes.' );
check( $dates === array_map( static function ( $post ) { return array( $post->post_modified, $post->post_modified_gmt ); }, $GLOBALS['posts'] ), 'Both modification dates must remain intact.' );
check( count( $expected_paths ) === $stats['unchanged'] && count( $expected_paths ) === $stats['files'] && 65 === $stats['directories'], 'The unchanged run must still traverse the entire library.' );
check( KML_Indexer::get_status()['run_id'] > $run_id, 'New runs need distinct IDs even when started in the same second.' );

// Partial progress is resumed, including through a stale request-local option cache.
KML_Indexer::start_index();
$initial_state = $GLOBALS['options']['kml_scan_state'];
KML_Indexer::index_tick();
$checkpoint = $GLOBALS['options']['kml_scan_state'];
$GLOBALS['option_cache']['kml_scan_state'] = $initial_state;
check( KML_Indexer::start_index() && $GLOBALS['options']['kml_scan_state'] === $checkpoint, 'Start/resume must refresh state and preserve the checkpoint.' );
KML_Indexer::maybe_start_daily_scan();
check( $checkpoint === $GLOBALS['options']['kml_scan_state'], 'The daily trigger must not restart an active scan.' );
finish_scan();

// Files created before a lexical cursor are found on the next full run; removing
// an earlier entry must not shift an integer offset and skip the next entry.
$moving = $fixture_dir . '/moving';
mkdir( $moving );
for ( $i = 0; $i < 12; $i++ ) { put_midi( $moving, sprintf( 'f%02d.mid', $i ) ); }
reset_fixture( $moving );
KML_Indexer::start_index();
KML_Indexer::index_tick();
unlink( $moving . '/f00.mid' );
put_midi( $moving, 'a-new.mid' );
finish_scan();
check( 12 === count( $GLOBALS['posts'] ), 'Removing an earlier entry must not skip files after the cursor.' );
scan();
check( 13 === count( $GLOBALS['posts'] ), 'A file added before the cursor must be found by the next scan.' );

// Shared prefix/author lookups happen once per batch, including negative users.
$small = $fixture_dir . '/small';
mkdir( $small );
foreach ( array( 'parent/a/one.mid', 'parent/a/two.mid', 'parent/b/three.mid', '0/zero.mid', 'root.mid' ) as $path ) { put_midi( $small, $path ); }
reset_fixture( $small );
$stats = scan();
check( 1 === $GLOBALS['calls']['author_filter'] && 1 === $GLOBALS['calls']['user'], 'Author lookups should be cached within a batch.' );
check( 4 === $GLOBALS['calls']['term_lookup'], 'Folder caches must reuse shared parents while distinguishing sibling paths and the name 0.' );
$GLOBALS['author'] = 0;
reset_calls();
scan();
check( 1 === $GLOBALS['calls']['author_filter'] && 6 === $GLOBALS['calls']['user'], 'A missing author must also be cached.' );
$GLOBALS['author'] = 7;
foreach ( $GLOBALS['meta'] as $id => $metadata ) { if ( 'root.mid' === $metadata['kml_relpath'] ) { $root_id = $id; } }
$first_id = 1;
$GLOBALS['posts'][ $first_id ]->post_excerpt = 'An editorial excerpt';
$GLOBALS['posts'][ $first_id ]->post_content = 'Editorial content';
$GLOBALS['meta'][ $first_id ][ KML_Post_Types::META_VIEW_COUNT ] = '42';
$GLOBALS['meta'][ $first_id ][ KML_Post_Types::META_DOWNLOAD_COUNT ] = '9';
$GLOBALS['posts'][ $first_id ]->post_title = 'Wrong title';
reset_calls();
$stats = scan();
check( 1 === $GLOBALS['calls']['update'] && 1 === $stats['updated'] && 0 === $GLOBALS['calls']['meta'], 'Only the post with a changed managed field should be saved.' );
check( 'An editorial excerpt' === $GLOBALS['posts'][ $first_id ]->post_excerpt && 'Editorial content' === $GLOBALS['posts'][ $first_id ]->post_content, 'Editorial text must be preserved.' );
check( '42' === get_post_meta( $first_id, KML_Post_Types::META_VIEW_COUNT, true ) && '9' === get_post_meta( $first_id, KML_Post_Types::META_DOWNLOAD_COUNT, true ), 'Reindexing must preserve counters.' );
file_put_contents( $small . '/root.mid', 'MThd-changed-longer-midi' );
$old_mtime = (int) get_post_meta( $root_id, 'kml_mtime', true );
touch( $small . '/root.mid', $old_mtime + 123 );
reset_calls();
$stats = scan();
check( 0 === $GLOBALS['calls']['update'] && 2 === $GLOBALS['calls']['meta'] && 2 === $stats['metadata_writes'], 'A size/mtime change should write just those metadata fields.' );
$GLOBALS['options']['kml_url_base'] = '';
reset_calls();
scan();
check( 5 === $GLOBALS['calls']['meta'] && 0 === $GLOBALS['calls']['update'], 'Removing the URL base should delete only existing URL metadata.' );
reset_calls();
scan();
check( 0 === $GLOBALS['calls']['meta'], 'Absent URLs and numeric string metadata must not be rewritten.' );
$GLOBALS['relationships'][ $root_id ] = array( 99 );
reset_calls();
scan();
check( 1 === $GLOBALS['calls']['taxonomy'] && array() === $GLOBALS['relationships'][ $root_id ], 'Root files must shed stale folder relationships exactly once.' );
unset( $GLOBALS['meta'][ $first_id ][ KML_Post_Types::META_DOWNLOAD_COUNT ] );
reset_calls();
scan();
check( 1 === $GLOBALS['calls']['meta'] && '0' === get_post_meta( $first_id, KML_Post_Types::META_DOWNLOAD_COUNT, true ), 'Missing counters should be initialized without resetting existing ones.' );
$GLOBALS['posts'][ $first_id ]->post_excerpt = 'This is a downloadable file resource with related instructions or context available on the site.';
reset_calls();
scan();
check( 1 === $GLOBALS['calls']['update'], 'Legacy excerpts should be upgraded once.' );
reset_calls();
scan();
check( 0 === $GLOBALS['calls']['update'], 'The upgraded excerpt should remain unchanged on subsequent scans.' );
$GLOBALS['author'] = 8;
$GLOBALS['author_filter'] = 8;
reset_calls();
scan();
check( 5 === $GLOBALS['calls']['update'] && 1 === $GLOBALS['calls']['user'], 'A changed author setting must be resolved anew in a subsequent batch/run.' );
reset_calls();
scan();
check( 0 === $GLOBALS['calls']['update'], 'An unchanged filtered author must not trigger repeated post saves.' );

// Cron, start, and CLI all fail closed before mutating shared state/settings.
KML_Indexer::start_index();
$checkpoint = $GLOBALS['options'];
$GLOBALS['wpdb']->owner = 999;
reset_calls();
check( ! KML_Indexer::index_tick() && ! KML_Indexer::start_index(), 'A busy worker must exclude cron and start requests.' );
expect_exception( static function () { ( WP_CLI::$commands['kml index'] )( array(), array( 'batch' => 77 ) ); }, 'worker' );
check( $checkpoint === $GLOBALS['options'] && 0 === $GLOBALS['calls']['options'], 'A losing CLI/cron worker must not reset state or change the batch size.' );
$GLOBALS['wpdb']->disconnect_owner();
check( KML_Indexer::index_tick(), 'A disconnected/crashed owner must allow recovery without waiting for a lease timeout.' );
finish_scan();
$GLOBALS['wpdb']->unavailable = true;
check( ! KML_Indexer::start_index(), 'Database locking errors must fail closed.' );
$GLOBALS['wpdb']->unavailable = false;

// CLI keeps ownership across all batches, including callbacks between ticks.
$cli_probes = 0;
WP_CLI::$on_log = static function ( $message ) use ( &$cli_probes ) {
	if ( 0 === strpos( $message, 'Queue:' ) ) {
		$cli_probes++;
		check( ! KML_Indexer::index_tick() && ! KML_Indexer::start_index(), 'Cron/reentrant callbacks must be excluded for the whole CLI run.' );
	}
};
$GLOBALS['options']['kml_root_path'] = $root;
KML_Indexer::start_index();
KML_Indexer::index_tick();
$resumed_run_id = KML_Indexer::get_status()['run_id'];
$acquisitions = $GLOBALS['wpdb']->acquisitions;
( WP_CLI::$commands['kml index'] )( array(), array( 'batch' => 10 ) );
check( $cli_probes > 1 && $GLOBALS['wpdb']->acquisitions === $acquisitions + 1, 'CLI must acquire one worker lock for its entire multi-batch run.' );
check( $resumed_run_id === KML_Indexer::get_status()['run_id'] && 52 === KML_Indexer::get_status()['stats']['files'], 'CLI must resume an active cron checkpoint without resetting its run or counters.' );
check( null === $GLOBALS['wpdb']->owner, 'CLI must release its lock after completing.' );
WP_CLI::$on_log = null;

// Exceptions and failed checkpoint writes leave the last durable cursor intact.
reset_fixture( $small );
KML_Indexer::start_index();
$checkpoint = $GLOBALS['options']['kml_scan_state'];
$GLOBALS['on_find'] = static function () { throw new RuntimeException( 'Injected crash' ); };
expect_exception( static function () { KML_Indexer::index_tick(); }, 'Injected crash' );
check( null === $GLOBALS['wpdb']->owner && $checkpoint === $GLOBALS['options']['kml_scan_state'], 'Exceptions must release ownership and retain the durable checkpoint.' );
$GLOBALS['on_find'] = null;
$GLOBALS['fail_checkpoint'] = true;
expect_exception( static function () { KML_Indexer::index_tick(); }, 'checkpoint' );
check( null === $GLOBALS['wpdb']->owner && $checkpoint === $GLOBALS['options']['kml_scan_state'] && wp_next_scheduled( 'kml_index_tick' ), 'Failed checkpoint writes must retain a retryable scheduled run.' );
$GLOBALS['fail_checkpoint'] = false;
reset_calls();
$stats = finish_scan();
check( 5 === count( $GLOBALS['posts'] ) && 5 === $stats['unchanged'] && 0 === $GLOBALS['calls']['update'], 'Replaying an interrupted batch must not duplicate or resave already-written entries.' );

// A dropped/replaced DB connection cannot commit progress or release a successor.
KML_Indexer::start_index();
$checkpoint = $GLOBALS['options']['kml_scan_state'];
$GLOBALS['on_find'] = static function () { $GLOBALS['wpdb']->owner = 999; };
$GLOBALS['posts'][1]->post_title = 'Must not update without ownership';
reset_calls();
expect_exception( static function () { KML_Indexer::index_tick(); }, 'lost its database worker lock' );
check( 999 === $GLOBALS['wpdb']->owner && $checkpoint === $GLOBALS['options']['kml_scan_state'], 'Lost ownership must not release the successor or advance stale progress.' );
check( 0 === $GLOBALS['calls']['update'], 'Ownership lost during a lookup must be detected before the next post write.' );
$GLOBALS['on_find'] = null;
$GLOBALS['wpdb']->disconnect_owner();
finish_scan();

// Upgrade from the legacy queue representation and failures in individual files.
reset_fixture( $small );
$GLOBALS['options']['kml_scan_queue'] = array( '' );
$GLOBALS['options']['kml_indexing'] = true;
$GLOBALS['options']['kml_scan_run_id'] = 123;
$stats = finish_scan();
check( 5 === $stats['inserted'] && 123 === KML_Indexer::get_status()['run_id'], 'Legacy queues must resume from their pending directories.' );
$GLOBALS['posts'][1]->post_title = 'Needs update';
$GLOBALS['fail_save'] = true;
$stats = scan();
check( 1 === $stats['errors'] && 0 === $stats['updated'] && 4 === $stats['unchanged'], 'Save errors must not count as updates or unchanged files.' );
$GLOBALS['fail_save'] = false;
scan();
reset_fixture( $small );
$GLOBALS['fail_term'] = true;
$stats = scan();
check( 4 === $stats['errors'] && 0 === $stats['taxonomy_writes'], 'Failed folder creation must be reported without assigning incorrect terms.' );
$GLOBALS['fail_term'] = false;
$stats = scan();
check( 0 === $stats['errors'] && 4 === $stats['taxonomy_writes'], 'Failed folder lookups must not poison later batches/runs.' );
check( $GLOBALS['wpdb']->acquisitions === $GLOBALS['wpdb']->releases, 'Every successful worker acquisition must be balanced by a release.' );

// Long filenames retain stable bounded slugs, including collisions with posts
// that are not part of this library; an empty library must also complete.
$long_root = $fixture_dir . '/long';
mkdir( $long_root );
$long_name = str_repeat( 'x', 230 ) . '.mid';
put_midi( $long_root, $long_name );
reset_fixture( $long_root );
$slug = str_repeat( 'x', 191 ) . '-' . substr( md5( $long_name ), 0, 8 );
wp_insert_post( array( 'post_name' => $slug, 'post_type' => 'kml_midi', 'post_title' => 'Existing collision', 'post_status' => 'publish' ) );
scan();
check( $GLOBALS['posts'][2]->post_name === substr( $slug, 0, 198 ) . '-2', 'Indexing should honor WordPress slug collision suffixes.' );
reset_calls();
scan();
check( 0 === $GLOBALS['calls']['update'], 'A collision suffix must not cause a post update on every scan.' );
$empty_root = $fixture_dir . '/empty';
mkdir( $empty_root );
reset_fixture( $empty_root );
$stats = scan();
check( 0 === $stats['files'] && 1 === $stats['directories'] && 0 === $stats['errors'], 'An empty readable root must complete successfully.' );
KML_Indexer::start_index();
$GLOBALS['options']['kml_root_path'] = '';
$stats = finish_scan();
check( 1 === $stats['errors'] && 0 === $stats['files'], 'Clearing the configured root during a run must stop safely, never scan the working directory.' );
fwrite( STDOUT, "Indexer regression checks passed: $checks\n" );
