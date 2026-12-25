<?php
/** Isolated WordPress PHPUnit tests with the calendar plugin already loaded. */
use HSP_Calendar_Connection as CalendarConnection;

final class CalendarIntegrationTest extends WP_UnitTestCase {
	private $previous;
	private $admin;

	public function set_up(): void {
		parent::set_up();
		$this->previous = array( get_current_user_id(), CalendarConnection::employee_id(), $_GET, $_POST, $_REQUEST, $_SERVER );
		add_filter( 'pre_http_request', array( $this, 'block_http' ), PHP_INT_MAX );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		HSPCC_Employee_Context::select( 7 );
		$credentials = CalendarConnection::sanitize( array(
			'providerId' => 7,
			'endpoint'   => 'https://calendar.example.test/dav/',
			'username'   => 'test-only',
			'password'   => wp_generate_password(),
		) );
		$this->assertSame( 7, $credentials['providerId'] );
		CalendarConnection::set_private_option( CalendarConnection::OPTION, $credentials );
		CalendarConnection::set_private_option( CalendarConnection::BLOCKING, true );
		$this->assertTrue( CalendarConnection::blocking_enabled( 7 ) );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'block_http' ), PHP_INT_MAX );
		list( $user, $employee, $_GET, $_POST, $_REQUEST, $_SERVER ) = $this->previous;
		wp_set_current_user( $user );
		HSPCC_Employee_Context::select( $employee );
		parent::tear_down();
	}

	public function block_http() {
		return new WP_Error( 'offline_test' );
	}

	public function test_failed_runtime_save_preserves_persisted_busy_guard(): void {
		$url = 'https://calendar.example.test/dav/busy/';
		$key = hash( 'sha256', $url );
		$credentials = CalendarConnection::private_option( CalendarConnection::OPTION );
		$fingerprint = ( new ReflectionMethod( CalendarConnection::class, 'fingerprint' ) )->invoke( null, $credentials );
		CalendarConnection::set_private_option( CalendarConnection::DISCOVERY, array(
			'fingerprint'   => $fingerprint,
			'busySelected'  => array( $key ),
			'writeSelected' => '',
			'calendars'     => array( $key => array( 'url' => $url, 'freeBusy' => true ) ),
		) );
		$error = CalendarConnection::configure_runtime( true, true );
		$this->assertWPError( $error );
		$this->assertSame( 'write_test', $error->get_error_code() );
		$error = CalendarConnection::configure_runtime( true, false );
		$this->assertWPError( $error );
		$this->assertSame( 'busy_error', $error->get_error_code() );
		wp_cache_delete( CalendarConnection::option_name( CalendarConnection::BLOCKING ), 'options' );
		$this->assertTrue( CalendarConnection::blocking_enabled( 7 ) );
		$this->assertFalse( CalendarConnection::writing_enabled( 7 ) );
	}

	public function test_one_registry_query_per_display(): void {
		$rows = array();
		for ( $i = 0; $i < 100; ++$i ) {
			$rows[ sprintf( '%02d:%02d', intdiv( $i, 6 ), 10 * ( $i % 6 ) ) ] = array( array( 8, 1 ), array( 9, 1 ) );
		}
		$slots = array( 'slots' => array( '2027-01-02' => $rows ) );
		$reads = 0;
		$count = static function ( $sql ) use ( &$reads ) {
			if ( str_contains( $sql, 'SELECT option_name FROM' ) && str_contains( stripslashes( stripslashes( $sql ) ), 'hsp_calendar_employee_connection_' ) ) {
				++$reads;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		try {
			foreach ( array( 1, 2 ) as $expected ) {
				$this->assertSame( $slots, HSPCC_Amelia::filter_slots( $slots, array() ) );
				$this->assertSame( $expected, $reads );
			}
		} finally {
			remove_filter( 'query', $count );
		}
	}

	public function test_runtime_action_requires_post_manage_options_and_matching_nonce(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		// Intercept only termination. Capability checks and nonce validation run in core.
		$die = static fn() => static function ( $message, $title, $args ) {
			throw new RuntimeException( 'denied', (int) $args['response'] );
		};
		$redirect = static function ( $url ) {
			throw new RuntimeException( (string) $url, 302 );
		};
		add_filter( 'wp_die_handler', $die, PHP_INT_MAX );
		add_filter( 'wp_redirect', $redirect, -1000 );
		try {
			foreach ( array(
				array( $subscriber, 'POST', 'hspcc_runtime', 403 ),
				array( $this->admin, 'GET', 'hspcc_runtime', 405 ),
				array( $this->admin, 'POST', 'hspcc_select', 403 ),
				array( $this->admin, 'POST', 'hspcc_runtime', 302 ),
			) as list( $user, $method, $action, $expected ) ) {
				wp_set_current_user( $user );
				$_SERVER['REQUEST_METHOD'] = $method;
				$_REQUEST = array( 'action' => 'hspcc_runtime', 'hspcc_employee' => '7', '_wpnonce' => wp_create_nonce( $action ) );
				$_POST = 'POST' === $method ? $_REQUEST : array();
				$_GET  = 'GET' === $method ? $_REQUEST : array();
				try {
					CalendarConnection::save_runtime();
					$this->fail( 'Expected a rejection or redirect.' );
				} catch ( RuntimeException $result ) {
					$this->assertSame( $expected, $result->getCode() );
					if ( 302 === $expected ) {
						$this->assertStringContainsString( 'hspcc_status=runtime_saved', $result->getMessage() );
					}
				}
				$this->assertSame( 302 !== $expected, CalendarConnection::blocking_enabled( 7 ) );
			}
		} finally {
			remove_filter( 'wp_die_handler', $die, PHP_INT_MAX );
			remove_filter( 'wp_redirect', $redirect, -1000 );
		}
	}
}
