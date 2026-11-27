<?php
/**
 * Optional live MySQL/MariaDB lock regressions. No tables/data are created.
 * Run against an isolated test server:
 * KML_TEST_MYSQL_SOCKET=/path/to/mysql.sock php tests/indexer-lock.php
 * Optional KML_TEST_MYSQL_USER / KML_TEST_MYSQL_PASSWORD (defaults: root / empty).
 */
$socket = getenv( 'KML_TEST_MYSQL_SOCKET' );
if ( ! $socket || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "Set KML_TEST_MYSQL_SOCKET and enable mysqli to run live worker-lock tests.\n" );
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
define( 'DB_NAME', 'kml_lock_test' );
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function wp_cache_delete( ...$args ) {}
class Lock_Test_DB {
	public $options;
	public $db;
	public function __construct( $socket, $options ) {
		$this->options = $options;
		$this->db = new mysqli( 'localhost', getenv( 'KML_TEST_MYSQL_USER' ) ?: 'root', getenv( 'KML_TEST_MYSQL_PASSWORD' ) ?: '', '', 0, $socket );
	}
	public function prepare( $sql, $value ) { return str_replace( '%s', "'" . $this->db->real_escape_string( $value ) . "'", $sql ); }
	public function get_var( $sql ) { return $this->db->query( $sql )->fetch_row()[0]; }
}
require dirname( __DIR__ ) . '/includes/class-kml-indexer.php';
function lock_method( $name ) {
	$method = new ReflectionMethod( 'KML_Indexer', $name );
	if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
	return $method->invoke( null );
}
function lock_check( $value, $message ) { if ( ! $value ) { throw new RuntimeException( $message ); } }
$options_table = $argv[2] ?? 'wp_kml_lock_' . bin2hex( random_bytes( 8 ) ) . '_options';
$GLOBALS['wpdb'] = new Lock_Test_DB( $socket, $options_table );
if ( ( $argv[1] ?? '' ) === 'hold' ) {
	lock_check( lock_method( 'acquire_worker_lock' ), 'Child could not acquire ownership.' );
	echo "locked\n";
	flush();
	// Parent SIGKILLs this process: no finally/shutdown cleanup can release it.
	fgets( STDIN );
	exit( 0 );
}
$process = null;
$pipes = array();
try {
	$process = proc_open( array( PHP_BINARY, __FILE__, 'hold', $options_table ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	lock_check( is_resource( $process ), 'Could not spawn the lock owner.' );
	stream_set_timeout( $pipes[1], 10 );
	lock_check( "locked\n" === fgets( $pipes[1] ), 'Child failed to acquire the database lock.' );
	lock_check( ! lock_method( 'acquire_worker_lock' ), 'A second database connection must be excluded.' );
	// Sites sharing a database must not unnecessarily block one another.
	$GLOBALS['wpdb']->options = $options_table . '_other_site';
	lock_check( lock_method( 'acquire_worker_lock' ), 'Different options tables must have independent locks.' );
	lock_method( 'release_worker_lock' );
	$GLOBALS['wpdb']->options = $options_table;
	proc_terminate( $process, 9 );
	foreach ( $pipes as $pipe ) { fclose( $pipe ); }
	$pipes = array();
	proc_close( $process );
	$process = null;
	$deadline = microtime( true ) + 5;
	$recovered = false;
	do {
		$recovered = lock_method( 'acquire_worker_lock' );
		if ( ! $recovered ) { usleep( 10000 ); }
	} while ( ! $recovered && microtime( true ) < $deadline );
	lock_check( $recovered, 'A SIGKILLed worker must release database ownership automatically.' );
	lock_method( 'assert_worker_lock' );
	lock_check( ! lock_method( 'acquire_worker_lock' ), 'Reentrant callbacks must not acquire the same connection lock.' );
	lock_method( 'release_worker_lock' );
	lock_check( lock_method( 'acquire_worker_lock' ), 'Normal release must permit another acquisition.' );
	// A reconnect gets a new session and must fail the ownership assertion.
	$GLOBALS['wpdb']->db->close();
	$GLOBALS['wpdb'] = new Lock_Test_DB( $socket, $options_table );
	$lost = false;
	try { lock_method( 'assert_worker_lock' ); } catch ( RuntimeException $exception ) { $lost = true; }
	lock_check( $lost, 'Reconnecting must not silently retain worker ownership.' );
	lock_method( 'release_worker_lock' );
	lock_check( lock_method( 'acquire_worker_lock' ), 'A reconnect must be able to explicitly reacquire a released lock.' );
	lock_method( 'release_worker_lock' );
	echo "Live indexer lock checks passed (contention, site isolation, SIGKILL recovery, reconnect).\n";
} finally {
	if ( is_resource( $process ) ) { proc_terminate( $process, 9 ); }
	foreach ( $pipes as $pipe ) { fclose( $pipe ); }
	if ( is_resource( $process ) ) { proc_close( $process ); }
	lock_method( 'release_worker_lock' );
}
