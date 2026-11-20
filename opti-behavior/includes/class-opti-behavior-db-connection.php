<?php
/**
 * Second database connection, safe for a visitor page.
 *
 * `new wpdb( ... )` connects inside its constructor and, when the server does
 * not answer, calls `bail()` -> `wp_die()`: the whole site shows a database
 * error page. This subclass never connects in the constructor; the caller asks
 * for the connection explicitly with `opti_behavior_connect()`, which returns
 * false instead of dying.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'wpdb' ) ) {
	require_once ABSPATH . WPINC . '/class-wpdb.php';
}

class Opti_Behavior_DB_Connection extends wpdb {

	/** Has a connection attempt already been made in this request? */
	private $opti_behavior_tried = false;

	/** Did that attempt succeed? */
	private $opti_behavior_ok = false;

	/** PHP warning raised by the failed attempt, MySQL's own words (OPT-3719). */
	private $opti_behavior_php_error = '';

	/** Did the server answer but refuse the database itself? (OPT-3746) */
	private $opti_behavior_select_failed = false;

	/** Is this the connection the plugin really reads and writes on? (OPT-3746) */
	private $opti_behavior_live = false;

	/**
	 * Store the credentials. No connection, no error display, no wp_die().
	 *
	 * @param string $dbuser     User.
	 * @param string $dbpassword Password.
	 * @param string $dbname     Database name.
	 * @param string $dbhost     Host (host, host:port or host:/path/to/socket).
	 */
	public function __construct( $dbuser, $dbpassword, $dbname, $dbhost ) {
		$this->dbuser     = $dbuser;
		$this->dbpassword = $dbpassword;
		$this->dbname     = $dbname;
		$this->dbhost     = $dbhost;

		// Errors are collected in $this->last_error, never printed, never fatal.
		$this->show_errors    = false;
		$this->suppress_errors = true;
	}

	/**
	 * Say that this object is the connection the plugin runs on (OPT-3746).
	 *
	 * Only that one may open the circuit breaker when it fails. A probe ("Test
	 * the connection", the migration reader) must never mark the database the
	 * site is using as down: a test that changes nothing is the whole promise
	 * of the button.
	 *
	 * @param bool $live True for the plugin's own connection.
	 * @return void
	 */
	public function opti_behavior_set_live( $live = true ) {
		$this->opti_behavior_live = (bool) $live;
	}

	/**
	 * Did the server answer, but refuse the database itself? (OPT-3746)
	 *
	 * `db_connect()` returns true in that case (the server is there) and only
	 * `bail( ..., 'db_select_fail' )` tells the difference: a wrong database
	 * name is not a missing CREATE right.
	 *
	 * @return bool
	 */
	public function opti_behavior_select_failed() {
		return $this->opti_behavior_select_failed;
	}

	/**
	 * Connect once per request.
	 *
	 * @return bool
	 */
	public function opti_behavior_connect() {
		if ( $this->opti_behavior_tried ) {
			return $this->opti_behavior_ok;
		}

		$this->opti_behavior_tried        = true;
		$this->opti_behavior_select_failed = false;

		// $allow_bail = false: a failure returns false instead of wp_die().
		$before_error           = error_get_last();
		$this->opti_behavior_ok = (bool) $this->db_connect( false );

		if ( ! $this->opti_behavior_ok ) {
			$this->opti_behavior_php_error = $this->opti_behavior_new_php_error( $before_error );
		}

		// No set_prefix(): table names come from Opti_Behavior_DB::table(),
		// this connection never maps WordPress table properties.
		return $this->opti_behavior_ok;
	}

	/**
	 * Why the connection failed, in the words of MySQL (OPT-3704).
	 *
	 * `db_connect( false )` returns false without calling bail(), so
	 * `last_error` stays empty and the screen used to say "the server did not
	 * answer" for a wrong password as well as for a dead host. The real
	 * message tells them apart (Access denied / Unknown database / timeout).
	 *
	 * @return string Empty when MySQL said nothing.
	 */
	public function opti_behavior_connect_error() {
		$error = '';
		$errno = 0;

		// Object properties only: mysqli_*() are restricted functions on wordpress.org
		// (WordPress.DB.RestrictedFunctions) and this class is the only place that
		// talks to a second server, so there is no $wpdb method to ask instead.
		if ( $this->dbh instanceof mysqli ) {
			$connect_error = $this->dbh->connect_error;
			if ( null !== $connect_error && '' !== $connect_error ) {
				$error = (string) $connect_error;
				$errno = (int) $this->dbh->connect_errno;
			}

			// ->error is only readable on a connected handle (PHP raises
			// "Property access is not allowed yet" on a bare mysqli_init()).
			if ( '' === $error && $this->opti_behavior_ok ) {
				$last_error = $this->dbh->error;
				if ( null !== $last_error && '' !== $last_error ) {
					$error = (string) $last_error;
					$errno = (int) $this->dbh->errno;
				}
			}
		}

		// wpdb drops the handle ($this->dbh = null) as soon as the connection
		// failed, so the properties above are gone on the very path that needs
		// them: fall back on the warning the attempt raised.
		if ( '' === $error && '' !== $this->opti_behavior_php_error ) {
			list( $error, $errno ) = $this->opti_behavior_split_php_error( $this->opti_behavior_php_error );
		}

		if ( '' === $error ) {
			return '';
		}

		if ( $errno > 0 ) {
			/* translators: 1: MySQL error message, 2: MySQL error number. */
			return sprintf( __( '%1$s (MySQL error %2$d)', 'opti-behavior' ), $error, $errno );
		}

		return $error;
	}

	/**
	 * What PHP said during the failed connection attempt (OPT-3719).
	 *
	 * wpdb hides the connection error twice: it calls `@mysqli_real_connect()`
	 * and then drops the handle. The suppressed warning still lands in
	 * `error_get_last()`, which is the only way left to read MySQL's own words
	 * without the mysqli_*() functions or the mysqli class (both restricted on
	 * wordpress.org).
	 *
	 * @param array|null $before The last PHP error before the attempt.
	 * @return string Empty when the attempt raised nothing new.
	 */
	private function opti_behavior_new_php_error( $before ) {
		$after = error_get_last();
		if ( empty( $after['message'] ) ) {
			return '';
		}

		$message = (string) $after['message'];

		// A connection warning is always about the attempt that just ran, even
		// when a previous attempt in the same request raised the very same text
		// (Test the connection, then Save: both must say the same thing).
		if ( preg_match( '#^mysqli(_|::)real_connect\(\)#', $message ) ) {
			return $message;
		}

		if ( is_array( $before )
			&& isset( $before['message'], $before['file'], $before['line'] )
			&& $before['message'] === $after['message']
			&& $before['file'] === $after['file']
			&& (int) $before['line'] === (int) ( $after['line'] ?? 0 ) ) {
			return '';
		}

		return $message;
	}

	/**
	 * Split "mysqli_real_connect(): (28000/1045): Access denied ..." (OPT-3719).
	 *
	 * @param string $message Raw PHP warning text.
	 * @return array Message without the PHP prefix, then the MySQL error number.
	 */
	private function opti_behavior_split_php_error( $message ) {
		$message = trim( (string) $message );
		if ( '' === $message ) {
			return array( '', 0 );
		}

		$errno = 0;

		// Drop the "function():" prefix and read the "(SQLSTATE/errno):" part.
		if ( preg_match( '#^[A-Za-z0-9_:\\\\]+\(\):\s*(.+)$#s', $message, $matches ) ) {
			$message = trim( $matches[1] );
		} else {
			// Not a mysqli warning: nothing to report rather than PHP noise.
			return array( '', 0 );
		}

		if ( preg_match( '#^\(([A-Za-z0-9]+)/(\d+)\):\s*(.+)$#s', $message, $matches ) ) {
			$errno   = (int) $matches[2];
			$message = trim( $matches[3] );
		}

		return array( $message, $errno );
	}

	/**
	 * Close this connection for good (OPT-3591).
	 *
	 * A long-running process (migration round after round, WP-CLI, a loop in a
	 * single request) used to leave one sleeping connection behind per opened
	 * endpoint until the MySQL server answered "Too many connections" and the
	 * whole site went down. Callers now close what they opened; after this the
	 * object can be connected again with opti_behavior_connect().
	 *
	 * @return bool True when something was really closed.
	 */
	public function opti_behavior_close() {
		$was_open = $this->opti_behavior_ok && ! empty( $this->dbh );

		if ( $was_open ) {
			parent::close();
		}

		$this->dbh                 = null;
		$this->ready               = false;
		$this->opti_behavior_tried     = false;
		$this->opti_behavior_ok        = false;
		$this->opti_behavior_php_error = '';
		$this->opti_behavior_select_failed = false;

		return (bool) $was_open;
	}

	/**
	 * Keep a lost connection from killing the page.
	 *
	 * @param bool $allow_bail Ignored: never bail on this connection.
	 * @return bool
	 */
	public function check_connection( $allow_bail = true ) {
		return (bool) parent::check_connection( false );
	}

	/**
	 * Never stop the request: record the message and carry on.
	 *
	 * @param string $message    Message.
	 * @param string $error_code Code.
	 * @return false
	 */
	public function bail( $message, $error_code = '500' ) {
		$this->last_error = $message;

		// OPT-3746: wpdb::select() bails with an HTML page when the database
		// name is unknown. Remembered here so the caller can say "this database
		// does not exist" instead of blaming a missing CREATE right.
		if ( 'db_select_fail' === $error_code ) {
			$this->opti_behavior_select_failed = true;
		}

		// OPT-3746: a probe must leave the site exactly as it was. Only the
		// plugin's own connection may open the circuit breaker; a "Test the
		// connection" on a wrong name used to mark the live database down, so
		// every screen showed zero until the next save.
		if ( $this->opti_behavior_live && class_exists( 'Opti_Behavior_DB' ) ) {
			Opti_Behavior_DB::note_failure( $message );
		}

		return false;
	}
}
