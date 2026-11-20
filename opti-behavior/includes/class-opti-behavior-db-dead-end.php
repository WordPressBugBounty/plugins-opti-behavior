<?php
/**
 * Stand-in connection used while the separate database is unreachable.
 *
 * It answers every `$wpdb` call the plugin makes with "nothing" (empty array,
 * null, false) so no screen and no tracking endpoint can throw a fatal error
 * on a site whose second database is down. Reads look empty, writes fail
 * quietly and the caller buffers to disk; an admin notice explains the state.
 *
 * It deliberately does NOT fall back to the WordPress database: that would
 * split the data between two places.
 *
 * @package Opti_Behavior
 * @since   1.11.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opti_Behavior_DB_Dead_End {

	/** Site table prefix, so callers that read ->prefix keep working. */
	public $prefix = '';

	/** Last error, always set: callers log it. */
	public $last_error = '';

	/** Rows affected by the last write. */
	public $rows_affected = 0;

	/** Id of the last insert. */
	public $insert_id = 0;

	/** Number of queries, kept for parity with wpdb. */
	public $num_queries = 0;

	/** Last query string. */
	public $last_query = '';

	/** Last result set. */
	public $last_result = array();

	/** Re-entrancy guard while a failed write is handed to the file journal. */
	private $buffering = false;

	public function __construct() {
		global $wpdb;
		if ( isset( $wpdb->prefix ) ) {
			$this->prefix = $wpdb->prefix;
		}
		$this->last_error = __( 'The separate Opti-Behavior database is not reachable.', 'opti-behavior' );
	}

	/**
	 * Same contract as wpdb::prepare(), so callers can keep building SQL.
	 *
	 * @param string $query Query with placeholders.
	 * @param mixed  ...$args Values.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		global $wpdb;

		// The global connection formats the string; it is never executed here.
		return $wpdb->prepare( $query, ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function get_results( $query = null, $output = OBJECT ) {
		$this->last_query = (string) $query;

		return array();
	}

	public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
		$this->last_query = (string) $query;

		return null;
	}

	public function get_col( $query = null, $x = 0 ) {
		$this->last_query = (string) $query;

		return array();
	}

	public function get_var( $query = null, $x = 0, $y = 0 ) {
		$this->last_query = (string) $query;

		return null;
	}

	public function query( $query ) {
		$this->last_query    = (string) $query;
		$this->rows_affected = 0;

		// A statement that changes rows is kept in the file journal and replayed
		// when the database answers again (OPT-3199, point 4). Reads and schema
		// changes are not replayable and are simply answered "nothing".
		$this->buffer( 'record_query', array( (string) $query ) );

		return false;
	}

	public function insert( $table, $data, $format = null ) {
		$this->buffer( 'record', array( 'insert', $table, $data, array( 'format' => $format ) ) );

		return false;
	}

	public function replace( $table, $data, $format = null ) {
		$this->buffer( 'record', array( 'replace', $table, $data, array( 'format' => $format ) ) );

		return false;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->buffer(
			'record',
			array(
				'update',
				$table,
				$data,
				array(
					'format'       => $format,
					'where'        => $where,
					'where_format' => $where_format,
				),
			)
		);

		return false;
	}

	public function delete( $table, $where, $where_format = null ) {
		$this->buffer(
			'record',
			array(
				'delete',
				$table,
				$where,
				array(
					'where'        => $where,
					'where_format' => $where_format,
				),
			)
		);

		return false;
	}

	/**
	 * Hand a failed write to the file journal, never letting it raise anything:
	 * a visitor hit must not notice the outage at all.
	 *
	 * @param string $method Buffer method (record / record_query).
	 * @param array  $args   Arguments.
	 */
	private function buffer( $method, $args ) {
		if ( $this->buffering || ! class_exists( 'Opti_Behavior_DB_Buffer' ) ) {
			return;
		}

		// Guard: the buffer itself writes an option, which cannot come back here.
		$this->buffering = true;

		try {
			call_user_func_array( array( 'Opti_Behavior_DB_Buffer', $method ), $args );
		} catch ( Throwable $e ) { // The outage is already reported; a journal problem must not break the page.
			$this->last_error = $e->getMessage();
		}

		$this->buffering = false;
	}

	public function get_charset_collate() {
		global $wpdb;

		return $wpdb->get_charset_collate();
	}

	public function esc_like( $text ) {
		global $wpdb;

		return $wpdb->esc_like( $text );
	}

	public function _real_escape( $text ) {
		global $wpdb;

		return $wpdb->_real_escape( $text );
	}

	public function flush() {
		$this->last_result = array();
		$this->last_query  = '';
	}

	public function check_connection( $allow_bail = true ) {
		return false;
	}

	public function get_blog_prefix( $blog_id = null ) {
		global $wpdb;

		return $wpdb->get_blog_prefix( $blog_id );
	}

	/**
	 * Anything else the plugin may call: answer false, never fatal.
	 *
	 * @param string $name Method name.
	 * @param array  $args Arguments.
	 * @return false
	 */
	public function __call( $name, $args ) {
		return false;
	}

	/**
	 * Unknown properties (table names, charset...) read as empty.
	 *
	 * @param string $name Property.
	 * @return string
	 */
	public function __get( $name ) {
		global $wpdb;

		return isset( $wpdb->$name ) ? $wpdb->$name : '';
	}
}
