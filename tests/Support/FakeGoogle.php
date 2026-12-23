<?php
/**
 * In-memory fake for the Google Sheets, Drive list, and OAuth token endpoints.
 *
 * Intercepts WordPress HTTP through the "pre_http_request" filter. Every test
 * gets its own rows and request log. Failure injection can fail a request
 * before or after the write, to test lost replies and retries.
 *
 * @package WP_Sheets_Universal_Sync
 */

namespace WPSUS\Tests\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FakeGoogle {

	const SPREADSHEET_ID = 'TEST_Sheet_ID_1234567890';

	/**
	 * Active flag.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Spreadsheet ID => [ tab name => [ 'id' => int, 'rows' => array ] ].
	 *
	 * @var array
	 */
	private static $sheets = array();

	/**
	 * Spreadsheet ID => next tab ID.
	 *
	 * @var array
	 */
	private static $next_tab_id = array();

	/**
	 * Recorded HTTP requests.
	 *
	 * @var array<int,array{op:string,method:string,url:string,body:mixed,auth:string}>
	 */
	public static $requests = array();

	/**
	 * Planned failures: op => [ [ 'status' => int, 'body' => string, 'after_write' => bool, 'times' => int ] ].
	 *
	 * @var array<string,array>
	 */
	public static $fails = array();

	/**
	 * Spreadsheet files returned by the fake Drive list endpoint.
	 *
	 * @var array
	 */
	public static $drive_files = array();

	/**
	 * Token endpoint reply body. Empty array means a default success reply.
	 *
	 * @var array
	 */
	public static $token_reply = array();

	/**
	 * Last request body sent to the token endpoint.
	 *
	 * @var array
	 */
	public static $token_request = array();

	/**
	 * Hook the HTTP filter once.
	 *
	 * @return void
	 */
	public static function install() {
		static $installed = false;
		if ( $installed ) {
			return;
		}
		$installed = true;
		add_filter( 'pre_http_request', array( __CLASS__, 'intercept' ), 10, 3 );
	}

	/**
	 * Start a fresh fake with the given tabs and rows.
	 *
	 * @param array  $tabs           Tab name => list of rows. Empty array keeps one empty Sheet1.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @return void
	 */
	public static function reset( array $tabs = array(), $spreadsheet_id = self::SPREADSHEET_ID ) {
		self::$active       = true;
		self::$sheets       = array();
		self::$next_tab_id  = array();
		self::$requests     = array();
		self::$fails        = array();
		self::$drive_files  = array();
		self::$token_reply  = array();
		self::$token_request = array();

		if ( empty( $tabs ) ) {
			$tabs = array( 'Sheet1' => array() );
		}

		$id = 0;
		foreach ( $tabs as $tab => $rows ) {
			$rows = array_values( array_map( 'array_values', $rows ) );
			self::$sheets[ $spreadsheet_id ][ $tab ] = array(
				'id'   => $id,
				'rows' => $rows,
			);
			$id++;
		}
		self::$next_tab_id[ $spreadsheet_id ] = $id;

		if ( '' !== $spreadsheet_id ) {
			// Always make the default ID available so two-spreadsheet tests can reset with SID 2 too.
			if ( empty( self::$sheets[ self::SPREADSHEET_ID ] ) ) {
				self::$sheets[ self::SPREADSHEET_ID ] = array();
				self::$next_tab_id[ self::SPREADSHEET_ID ] = 0;
			}
		}
	}

	/**
	 * Stop intercepting anything (the filter stays, but returns the input unchanged).
	 *
	 * @return void
	 */
	public static function deactivate() {
		self::$active = false;
		self::$sheets = array();
		self::$fails  = array();
	}

	/**
	 * Add a tab to the fake, optionally with rows.
	 *
	 * @param string $tab           Tab name.
	 * @param array  $rows          Rows.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @return void
	 */
	public static function add_tab( $tab, array $rows = array(), $spreadsheet_id = self::SPREADSHEET_ID ) {
		if ( ! isset( self::$sheets[ $spreadsheet_id ] ) ) {
			self::$sheets[ $spreadsheet_id ] = array();
			self::$next_tab_id[ $spreadsheet_id ] = 0;
		}
		$id = self::$next_tab_id[ $spreadsheet_id ]++;
		self::$sheets[ $spreadsheet_id ][ $tab ] = array(
			'id'   => $id,
			'rows' => array_values( array_map( 'array_values', $rows ) ),
		);
	}

	/**
	 * Rows of one tab.
	 *
	 * @param string $tab           Tab name.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @return array
	 */
	public static function rows( $tab = 'Sheet1', $spreadsheet_id = self::SPREADSHEET_ID ) {
		if ( ! isset( self::$sheets[ $spreadsheet_id ][ $tab ] ) ) {
			return array();
		}
		return self::$sheets[ $spreadsheet_id ][ $tab ]['rows'];
	}

	/**
	 * Data rows of one tab, without row 1.
	 *
	 * @param string $tab           Tab name.
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @return array
	 */
	public static function data_rows( $tab = 'Sheet1', $spreadsheet_id = self::SPREADSHEET_ID ) {
		$rows = self::rows( $tab, $spreadsheet_id );
		return array_values( array_slice( $rows, 1 ) );
	}

	/**
	 * Make the next matching operation fail.
	 *
	 * @param string $op          Operation: append, update, header, read, metadata, delete, add_sheet, clear, create, token.
	 * @param int    $status      HTTP status.
	 * @param string $body        Response body text.
	 * @param bool   $after_write Perform the write first, then return the error (lost reply).
	 * @param int    $times       How many times this failure applies.
	 * @return void
	 */
	public static function fail( $op, $status = 500, $body = '{"error":{"message":"Backend failure"}}', $after_write = false, $times = 1 ) {
		self::$fails[ $op ][] = array(
			'status'      => (int) $status,
			'body'        => (string) $body,
			'after_write' => (bool) $after_write,
			'times'       => max( 1, (int) $times ),
		);
	}

	/**
	 * Count recorded requests for one operation.
	 *
	 * @param string $op Operation.
	 * @return int
	 */
	public static function count( $op ) {
		$count = 0;
		foreach ( self::$requests as $request ) {
			if ( $op === $request['op'] ) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * Recorded requests for one operation.
	 *
	 * @param string $op Operation.
	 * @return array
	 */
	public static function requests_for( $op ) {
		return array_values(
			array_filter(
				self::$requests,
				static function ( $request ) use ( $op ) {
					return $op === $request['op'];
				}
			)
		);
	}

	/**
	 * File rows for the HTTP filter.
	 *
	 * @param mixed  $pre  Existing short-circuit value.
	 * @param array  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public static function intercept( $pre, $args, $url ) {
		if ( false !== $pre || ! self::$active ) {
			return $pre;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$raw_query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$query    = array();
		parse_str( $raw_query, $query );

		if ( 'oauth2.googleapis.com' === $host && '/token' === $path ) {
			return self::handle_token( $args, $url );
		}

		if ( 'www.googleapis.com' === $host && 0 === strpos( $path, '/drive/v3/files' ) ) {
			self::$requests[] = self::request_record( 'drive_list', $args, $url );
			$failure          = self::consume_failure( 'drive_list' );
			if ( $failure ) {
				return self::respond( $failure['status'], $failure['body'] );
			}
			return self::respond( 200, array( 'files' => self::$drive_files ) );
		}

		if ( 'sheets.googleapis.com' !== $host ) {
			return $pre;
		}

		$method = strtoupper( isset( $args['method'] ) ? (string) $args['method'] : 'GET' );
		$body   = isset( $args['body'] ) ? $args['body'] : null;
		$data   = is_string( $body ) ? json_decode( $body, true ) : $body;
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		$decoded_path = rawurldecode( $path );

		// Create spreadsheet.
		if ( 'POST' === $method && preg_match( '#^/v4/spreadsheets$#', $decoded_path ) ) {
			return self::handle_create( $args, $url, $data );
		}

		// Batch update: sid:batchUpdate.
		if ( 'POST' === $method && preg_match( '#^/v4/spreadsheets/([^/]+):batchUpdate$#', $decoded_path, $m ) ) {
			return self::handle_batch( $m[1], $args, $url, $data );
		}

		// Values endpoint: /v4/spreadsheets/{sid}/values/{range}[:append|:clear].
		if ( preg_match( '#^/v4/spreadsheets/([^/]+)/values/(.+)$#', $decoded_path, $m ) ) {
			$sid   = $m[1];
			$range = $m[2];
			if ( 'POST' === $method && ':append' === substr( $range, -7 ) ) {
				return self::handle_append( $sid, substr( $range, 0, -7 ), $args, $url, $data );
			}
			if ( 'POST' === $method && ':clear' === substr( $range, -6 ) ) {
				return self::handle_clear( $sid, substr( $range, 0, -6 ), $args, $url );
			}
			if ( 'GET' === $method ) {
				return self::handle_read( $sid, $range, $args, $url );
			}
			if ( 'PUT' === $method ) {
				return self::handle_put( $sid, $range, $args, $url, $data );
			}
		}

		// Spreadsheet metadata.
		if ( 'GET' === $method && preg_match( '#^/v4/spreadsheets/([^/]+)$#', $decoded_path, $m ) ) {
			return self::handle_metadata( $m[1], $args, $url );
		}

		return self::respond( 404, array( 'error' => array( 'message' => 'FakeGoogle has no handler for ' . $method . ' ' . $decoded_path ) ) );
	}

	private static function request_record( $op, $args, $url ) {
		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		$auth    = '';
		foreach ( $headers as $key => $value ) {
			if ( 'authorization' === strtolower( (string) $key ) ) {
				$auth = (string) $value;
			}
		}
		$body = isset( $args['body'] ) ? $args['body'] : null;
		return array(
			'op'     => $op,
			'method' => strtoupper( isset( $args['method'] ) ? (string) $args['method'] : 'GET' ),
			'url'    => (string) $url,
			'body'   => is_string( $body ) ? json_decode( $body, true ) : $body,
			'auth'   => $auth,
		);
	}

	private static function respond( $code, $data ) {
		return array(
			'headers'  => array(),
			'body'     => is_string( $data ) ? $data : wp_json_encode( $data ),
			'response' => array(
				'code'    => (int) $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private static function consume_failure( $op ) {
		if ( empty( self::$fails[ $op ] ) ) {
			return null;
		}
		$failure =& self::$fails[ $op ][0];
		$failure['times']--;
		$copy = $failure;
		if ( $failure['times'] <= 0 ) {
			array_shift( self::$fails[ $op ] );
		}
		return $copy;
	}

	private static function handle_token( $args, $url ) {
		self::$requests[] = self::request_record( 'token', $args, $url );
		$body = isset( $args['body'] ) ? $args['body'] : array();
		self::$token_request = is_array( $body ) ? $body : array();

		$failure = self::consume_failure( 'token' );
		if ( $failure ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		if ( ! empty( self::$token_reply ) ) {
			return self::respond( 200, self::$token_reply );
		}
		return self::respond(
			200,
			array(
				'access_token' => 'fake-access-token',
				'expires_in'   => 3600,
				'token_type'   => 'Bearer',
			)
		);
	}

	private static function handle_create( $args, $url, $data ) {
		self::$requests[] = self::request_record( 'create', $args, $url );
		$failure          = self::consume_failure( 'create' );
		$new_id           = 'NEW_Sheet_ID_1234567890';
		$title            = isset( $data['properties']['title'] ) ? (string) $data['properties']['title'] : 'New Sheet';
		$tab_title        = isset( $data['sheets'][0]['properties']['title'] ) ? (string) $data['sheets'][0]['properties']['title'] : 'Sheet1';
		self::$sheets[ $new_id ] = array(
			$tab_title => array(
				'id'   => 0,
				'rows' => array(),
			),
		);
		self::$next_tab_id[ $new_id ] = 1;
		if ( $failure && ! $failure['after_write'] ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		$response = array(
			'spreadsheetId'  => $new_id,
			'spreadsheetUrl' => 'https://docs.google.com/spreadsheets/d/' . $new_id . '/edit',
		);
		if ( $failure ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		unset( $title );
		return self::respond( 200, $response );
	}

	private static function sheet_title_from_range( $range, &$cell = '' ) {
		if ( ! preg_match( "/^'((?:[^']|'')*)'!(.+)$/", $range, $m ) ) {
			return '';
		}
		$cell = $m[2];
		return str_replace( "''", "'", $m[1] );
	}

	private static function handle_append( $sid, $range, $args, $url, $data ) {
		self::$requests[] = self::request_record( 'append', $args, $url );
		$tab              = self::sheet_title_from_range( $range, $cell );
		if ( '' === $tab || ! isset( self::$sheets[ $sid ][ $tab ] ) ) {
			return self::respond( 400, array( 'error' => array( 'message' => 'Unable to parse range: ' . $sid . '!' . $tab ) ) );
		}
		$failure = self::consume_failure( 'append' );
		if ( $failure && ! $failure['after_write'] ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		$row = isset( $data['values'][0] ) && is_array( $data['values'][0] ) ? array_map( 'strval', $data['values'][0] ) : array();
		self::$sheets[ $sid ][ $tab ]['rows'][] = $row;
		if ( $failure ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		return self::respond(
			200,
			array(
				'spreadsheetId' => $sid,
				'updates'       => array( 'updatedRows' => 1 ),
			)
		);
	}

	private static function handle_read( $sid, $range, $args, $url ) {
		self::$requests[] = self::request_record( 'read', $args, $url );
		$tab              = self::sheet_title_from_range( $range, $cell );
		if ( '' === $tab || ! isset( self::$sheets[ $sid ][ $tab ] ) ) {
			return self::respond( 400, array( 'error' => array( 'message' => 'Unable to parse range: ' . $sid . '!' . $tab ) ) );
		}
		$failure = self::consume_failure( 'read' );
		if ( $failure ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		$rows = self::$sheets[ $sid ][ $tab ]['rows'];
		if ( preg_match( '/^A1:ZZ1$/', $cell ) ) {
			$values = empty( $rows ) ? array() : array( $rows[0] );
			return self::respond( 200, array( 'values' => $values ) );
		}
		if ( preg_match( '/^A1:ZZ(\d+)$/', $cell, $m ) ) {
			$limit  = max( 1, (int) $m[1] );
			$values = array_slice( $rows, 0, $limit );
			return self::respond( 200, array( 'values' => $values ) );
		}
		return self::respond( 200, array( 'values' => $rows ) );
	}

	private static function handle_put( $sid, $range, $args, $url, $data ) {
		$tab = self::sheet_title_from_range( $range, $cell );
		if ( '' === $tab || ! isset( self::$sheets[ $sid ][ $tab ] ) ) {
			return self::respond( 400, array( 'error' => array( 'message' => 'Unable to parse range: ' . $sid . '!' . $tab ) ) );
		}
		if ( preg_match( '/^([A-Z]+)(\d+)$/', $cell, $m ) ) {
			$col    = self::column_index( $m[1] );
			$row_no = (int) $m[2];
			$op     = ( 1 === $row_no && 0 === $col ) ? 'header' : ( 1 === $row_no ? 'cell' : 'update' );
		} else {
			$op     = 'update';
			$col    = 0;
			$row_no = 0;
		}
		self::$requests[] = self::request_record( $op, $args, $url );
		$failure          = self::consume_failure( $op );
		if ( $failure && ! $failure['after_write'] ) {
			return self::respond( $failure['status'], $failure['body'] );
		}

		$values = isset( $data['values'][0] ) && is_array( $data['values'][0] ) ? array_map( 'strval', $data['values'][0] ) : array();
		if ( 'cell' === $op ) {
			$rows =& self::$sheets[ $sid ][ $tab ]['rows'];
			if ( empty( $rows ) ) {
				$rows[] = array();
			}
			while ( count( $rows[0] ) <= $col ) {
				$rows[0][] = '';
			}
			$rows[0][ $col ] = isset( $values[0] ) ? (string) $values[0] : '';
		} elseif ( 1 === $row_no ) {
			self::$sheets[ $sid ][ $tab ]['rows'][0] = $values;
		} else {
			self::$sheets[ $sid ][ $tab ]['rows'][ $row_no - 1 ] = $values;
		}

		if ( $failure ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		return self::respond(
			200,
			array(
				'updatedCells' => count( $values ),
			)
		);
	}

	private static function handle_clear( $sid, $range, $args, $url ) {
		self::$requests[] = self::request_record( 'clear', $args, $url );
		$tab              = self::sheet_title_from_range( $range, $cell );
		if ( '' === $tab || ! isset( self::$sheets[ $sid ][ $tab ] ) ) {
			return self::respond( 400, array( 'error' => array( 'message' => 'Unable to parse range: ' . $sid . '!' . $tab ) ) );
		}
		$failure = self::consume_failure( 'clear' );
		if ( $failure ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		if ( 0 === strpos( $cell, 'A2' ) ) {
			self::$sheets[ $sid ][ $tab ]['rows'] = array_slice( self::$sheets[ $sid ][ $tab ]['rows'], 0, 1 );
		} else {
			self::$sheets[ $sid ][ $tab ]['rows'] = array();
		}
		return self::respond( 200, array( 'clearedRange' => $range ) );
	}

	private static function handle_metadata( $sid, $args, $url ) {
		self::$requests[] = self::request_record( 'metadata', $args, $url );
		$failure          = self::consume_failure( 'metadata' );
		if ( $failure ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		if ( ! isset( self::$sheets[ $sid ] ) ) {
			return self::respond( 404, array( 'error' => array( 'message' => 'Requested entity was not found.' ) ) );
		}
		$list = array();
		foreach ( self::$sheets[ $sid ] as $tab => $info ) {
			$list[] = array(
				'properties' => array(
					'sheetId' => (int) $info['id'],
					'title'   => (string) $tab,
				),
			);
		}
		return self::respond(
			200,
			array(
				'spreadsheetId'  => $sid,
				'spreadsheetUrl' => 'https://docs.google.com/spreadsheets/d/' . $sid . '/edit',
				'sheets'         => $list,
			)
		);
	}

	private static function handle_batch( $sid, $args, $url, $data ) {
		$requests = isset( $data['requests'] ) && is_array( $data['requests'] ) ? $data['requests'] : array();
		$op       = 'batch';
		foreach ( $requests as $request ) {
			if ( isset( $request['deleteDimension'] ) ) {
				$op = 'delete';
			} elseif ( isset( $request['addSheet'] ) ) {
				$op = 'add_sheet';
			} elseif ( isset( $request['moveDimension'] ) ) {
				$op = 'move';
			}
		}
		self::$requests[] = self::request_record( $op, $args, $url );
		$failure          = self::consume_failure( $op );
		if ( $failure && ! $failure['after_write'] ) {
			return self::respond( $failure['status'], $failure['body'] );
		}

		if ( ! isset( self::$sheets[ $sid ] ) ) {
			return self::respond( 404, array( 'error' => array( 'message' => 'Requested entity was not found.' ) ) );
		}

		foreach ( $requests as $request ) {
			if ( isset( $request['addSheet']['properties']['title'] ) ) {
				$title = (string) $request['addSheet']['properties']['title'];
				$exists = false;
				foreach ( self::$sheets[ $sid ] as $tab => $info ) {
					if ( strtolower( $tab ) === strtolower( $title ) ) {
						$exists = true;
					}
				}
				if ( $exists ) {
					return self::respond( 400, array( 'error' => array( 'message' => 'A sheet with the name "' . $title . '" already exists.' ) ) );
				}
				self::add_tab( $title, array(), $sid );
			} elseif ( isset( $request['deleteDimension']['range'] ) ) {
				$range   = $request['deleteDimension']['range'];
				$sheet_id = isset( $range['sheetId'] ) ? (int) $range['sheetId'] : 0;
				$tab     = self::tab_by_id( $sid, $sheet_id );
				if ( null === $tab ) {
					return self::respond( 400, array( 'error' => array( 'message' => 'Sheet ID not found.' ) ) );
				}
				$start = (int) $range['startIndex'];
				$end   = (int) $range['endIndex'];
				if ( 'ROWS' === $range['dimension'] ) {
					array_splice( self::$sheets[ $sid ][ $tab ]['rows'], $start, max( 0, $end - $start ) );
				} else {
					foreach ( self::$sheets[ $sid ][ $tab ]['rows'] as &$row ) {
						array_splice( $row, $start, max( 0, $end - $start ) );
					}
					unset( $row );
				}
			} elseif ( isset( $request['moveDimension'] ) ) {
				$move   = $request['moveDimension'];
				$source = isset( $move['source'] ) && is_array( $move['source'] ) ? $move['source'] : null;
				if ( null === $source || ! isset( $source['sheetId'], $source['dimension'], $source['startIndex'], $source['endIndex'] ) ) {
					return self::respond( 400, array( 'error' => array( 'message' => 'Invalid value at MoveDimensionRequest.source: the sheet ID, dimension, start index and end index are required.' ) ) );
				}
				$tab = self::tab_by_id( $sid, (int) $source['sheetId'] );
				if ( null === $tab ) {
					return self::respond( 400, array( 'error' => array( 'message' => 'Sheet ID not found.' ) ) );
				}
				$start = (int) $source['startIndex'];
				$end   = max( $start + 1, (int) $source['endIndex'] );
				$dest  = isset( $move['destinationIndex'] ) ? (int) $move['destinationIndex'] : $start;
				$move  = $dest > $start ? $dest - ( $end - $start ) : $dest;
				if ( 'ROWS' === $source['dimension'] ) {
					$rows  =& self::$sheets[ $sid ][ $tab ]['rows'];
					$moved = array_splice( $rows, $start, $end - $start );
					array_splice( $rows, $move, 0, $moved );
				} else {
					$rows =& self::$sheets[ $sid ][ $tab ]['rows'];
					$width = 0;
					foreach ( $rows as $row ) {
						$width = max( $width, count( $row ) );
					}
					foreach ( $rows as &$row ) {
						while ( count( $row ) < $width ) {
							$row[] = '';
						}
						$moved = array_splice( $row, $start, $end - $start );
						array_splice( $row, $move, 0, $moved );
					}
					unset( $row );
				}
				unset( $rows );
			}
		}

		if ( $failure ) {
			return self::respond( $failure['status'], $failure['body'] );
		}
		return self::respond( 200, array( 'spreadsheetId' => $sid ) );
	}

	private static function tab_by_id( $sid, $sheet_id ) {
		foreach ( self::$sheets[ $sid ] as $tab => $info ) {
			if ( (int) $info['id'] === (int) $sheet_id ) {
				return $tab;
			}
		}
		return null;
	}

	private static function column_index( $letters ) {
		$index = 0;
		foreach ( str_split( strtoupper( (string) $letters ) ) as $char ) {
			$index = $index * 26 + ( ord( $char ) - 64 );
		}
		return $index - 1;
	}
}
