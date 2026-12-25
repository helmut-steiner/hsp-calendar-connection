<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/hspcc-connection-settings-test.php';
function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
function wp_cache_delete($name, $group = '') { return true; }

// Failed saves must not open booking slots or turn off a working writer.
settings_reset();
unset($GLOBALS['hspcc_options'][HSP_Calendar_Connection::WRITE_HEALTH]);
$GLOBALS['hspcc_options'][HSP_Calendar_Connection::WRITING] = false;
settings_error(HSP_Calendar_Connection::configure_runtime(true, true), 'write_test', 'missing proof reported');
settings_same(true, HSP_Calendar_Connection::blocking_enabled(1), 'existing busy guard stays active without proof');
settings_same(false, HSP_Calendar_Connection::writing_enabled(1), 'invalid writer remains disabled');
settings_reset();
$checked = 0;
$GLOBALS['hspcc_request_observer'] = function () use (&$checked) {
    ++$checked;
    settings_same(true, HSP_Calendar_Connection::blocking_enabled(1), 'busy guard stays active during REPORT');
    settings_same(true, HSP_Calendar_Connection::writing_enabled(1), 'writer stays active during REPORT');
};
$GLOBALS['hspcc_responses'] = [['status' => 503, 'body' => '']];
settings_error(HSP_Calendar_Connection::configure_runtime(true, true), 'busy_error', 'unavailable calendar reported');
settings_same(true, HSP_Calendar_Connection::blocking_enabled(1), 'guard retained through outage');
settings_same(true, HSP_Calendar_Connection::writing_enabled(1), 'writer retained through outage');
$GLOBALS['hspcc_responses'] = [['status' => 200, 'headers' => ['content-type' => 'text/calendar'],
    'body' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:Test\r\nBEGIN:VFREEBUSY\r\nDTSTAMP:20261001T120000Z\r\nEND:VFREEBUSY\r\nEND:VCALENDAR\r\n"]];
settings_same(true, HSP_Calendar_Connection::configure_runtime(true, true), 'successful REPORT preserves both gates');
unset($GLOBALS['hspcc_request_observer']);
settings_same(2, $checked, 'both network checks observed');
$GLOBALS['hspcc_failed_write'] = HSP_Calendar_Connection::BLOCKING;
settings_error(HSP_Calendar_Connection::configure_runtime(false, false), 'runtime', 'gate persistence failure reported');
settings_same(false, HSP_Calendar_Connection::writing_enabled(1), 'other emergency opt-out still applied');
unset($GLOBALS['hspcc_failed_write']);
settings_same(true, HSP_Calendar_Connection::configure_runtime(false, false), 'emergency opt-out can be retried');

// The choice of calendars must survive partial and empty inventories.
[$credentials, $source, $destination, $other] = settings_reset(7);
$key = HSP_Calendar_Connection::option_name(HSP_Calendar_Connection::DISCOVERY);
$inventory = $GLOBALS['hspcc_options'][$key]['calendars'];
$GLOBALS['hspcc_options'][$key]['busySelected'] = [$source, $other];
foreach ([[$source => $inventory[$source]], []] as $partial) {
    settings_same('incomplete', invoke_private('refresh_discovery', $credentials, $partial), 'missing calendar reported');
    settings_same([$source, $other], $GLOBALS['hspcc_options'][$key]['busySelected'], 'both intended sources preserved');
    settings_same($destination, $GLOBALS['hspcc_options'][$key]['writeSelected'], 'intended destination preserved');
    settings_same([], HSP_Calendar_Connection::source_keys(), 'partial busy union refused');
    settings_same(true, HSP_Calendar_Connection::blocking_enabled(7), 'guard remains registered');
    settings_error(HSPCC_Busy_Time::intervals(time(), time() + 3600, true), 'hspcc_unavailable', 'unverified availability refused');
    settings_same(false, HSP_Calendar_Connection::write_configuration()['ready'], 'missing write calendar suspended');
}
settings_same('discovered', invoke_private('refresh_discovery', $credentials, $inventory), 'same destination can return');
settings_same(2, count(HSP_Calendar_Connection::source_keys()), 'both original sources automatically restored');
settings_same(true, HSP_Calendar_Connection::write_configuration()['ready'], 'write target restored without migration');
settings_same(true, invoke_private('write_verified'), 'identity-bound proof retained');

// All of employee one's old cleanup jobs are acknowledged, without remote resources.
settings_reset();
$state = (new ReflectionMethod(HSPCC_Sync_Queue::class, 'defaults'))->invoke(null);
$state['attemptToken'] = $state['ackToken'] = wp_generate_uuid4();
$state['desiredHash'] = $state['successHash'] = $state['attemptHash'] = str_repeat('a', 64);
$state['sequence'] = 1;
$state['lastSuccessUtc'] = $state['dtstampUtc'] = time();
for ($id = 1001; $id <= 2001; ++$id) {
    $GLOBALS['hspcc_options']['hspcc_queue_dirty_' . $id] = ['employeeId' => 1, 'token' => $state['ackToken'], 'queuedUtc' => time()];
    $GLOBALS['hspcc_options']['hspcc_queue_state_' . $id] = $state;
}
settings_same(true, HSPCC_Sync_Queue::summary(2)['limited'], 'UI counts remain bounded');
HSPCC_Employee_Context::select(2);
$input = ['providerId' => 2, 'username' => 'new-user', 'endpoint' => HSPCC_TEST_ENDPOINT, 'password' => 'synthetic-password'];
settings_same(2, settings_save($input)['providerId'], 'first save for another employee succeeds beyond 1,000 markers');
$GLOBALS['hspcc_options']['hspcc_queue_dirty_9999_employee_2'] = ['employeeId' => 2, 'token' => wp_generate_uuid4(), 'queuedUtc' => time()];
settings_same(false, invoke_private('can_reconfigure'), 'own pending job on page two blocks migration');
unset($GLOBALS['hspcc_options']['hspcc_queue_dirty_9999_employee_2']);
$GLOBALS['hspcc_options']['hspcc_queue_state_9999'] = $state;
settings_same(false, invoke_private('can_reconfigure'), 'orphan state on page two blocks every migration');
unset($GLOBALS['hspcc_options']['hspcc_queue_state_9999']);
$GLOBALS['hspcc_options']['hspcc_queue_dirty_2001']['employeeId'] = 3;
settings_same(false, invoke_private('can_reconfigure'), 'ambiguous ownership on page two blocks every migration');

foreach ([false, true] as $completed) {
    [$credentials, $source, $destination] = settings_reset();
    $GLOBALS['hspcc_responses'] = $completed
        ? [['status' => 201, 'headers' => ['etag' => '"one"']], ['status' => 204, 'headers' => ['etag' => '"two"']]]
        : [['status' => 401]];
    $result = HSP_Calendar_Connection::probe_write_target();
    settings_same(!$completed, is_wp_error($result), 'create and update result');
    $probe = HSP_Calendar_Connection::private_option(HSP_Calendar_Connection::PROBE);
    settings_same($destination, $probe['intent']['calendarKey'], 'probe retained for reconciliation');
    settings_same(false, HSP_Calendar_Connection::write_configuration()['ready'], 'pending probe pauses background writes');
    $GLOBALS['hspcc_responses'] = [['status' => 401], ['status' => 401]];
    settings_ok(is_wp_error(HSP_Calendar_Connection::cleanup_write_probe()), 'expired password prevents cleanup');
    if ($completed) {
        $inventory = invoke_private('discovery')['calendars'];
        settings_same('incomplete', invoke_private('refresh_discovery', $credentials, []), 'missing target while probe pending');
    }
    $new = settings_input(['password' => 'new-test-password']);
    settings_same($credentials, settings_save($new), 'failed authentication preserves original credentials');
    settings_same('authentication', $GLOBALS['hspcc_settings_error'], 'authentication failure reported');
    $GLOBALS['hspcc_responses'] = [['status' => 207, 'body' => response_xml(
        '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype>', '/caldav/another/')]];
    settings_same($credentials, settings_save($new), 'verification for a different calendar cannot replace the password');
    settings_same($probe, HSP_Calendar_Connection::private_option(HSP_Calendar_Connection::PROBE), 'failed verification leaves cleanup unchanged');
    $GLOBALS['hspcc_responses'] = [['status' => 207, 'body' => response_xml(
        '<d:resourcetype><d:collection/><c:calendar/></d:resourcetype>', '/caldav/destination/')]];
    $GLOBALS['hspcc_request_observer'] = function ($url, $args) use ($credentials) {
        settings_same('PROPFIND', $args['method'], 'password check is read-only');
        settings_same(HSPCC_TEST_ENDPOINT . 'destination/', $url, 'same selected calendar verified');
        settings_same('Basic ' . base64_encode($credentials['username'] . ':new-test-password'), $args['headers']['Authorization'], 'uses replacement credentials');
    };
    $saved = settings_save($new);
    unset($GLOBALS['hspcc_request_observer']);
    settings_same('new-test-password', invoke_private('decrypt', $saved['secret']), 'verified password accepted');
    settings_same(false, HSP_Calendar_Connection::writing_enabled(1), 'password replacement suspends writing');
    settings_same($probe, HSP_Calendar_Connection::private_option(HSP_Calendar_Connection::PROBE), 'original probe retained');
    if ($completed) {
        settings_same(false, HSP_Calendar_Connection::write_configuration()['selected'], 'old target remains unavailable for writes');
        settings_same('discovered', invoke_private('refresh_discovery', $saved, $inventory), 'same destination restored after password recovery');
    }
    $GLOBALS['hspcc_responses'] = [['status' => 404]];
    $result = HSP_Calendar_Connection::cleanup_write_probe();
    settings_same(true, $result['cleanupComplete'], 'absence confirmed on new credentials');
    settings_same(false, $result['createAndUpdateVerified'], 'old test never certifies new credentials');
    settings_error(HSP_Calendar_Connection::configure_runtime(false, true), 'write_test', 'new write test required');
}

echo "PASS: runtime switches, inventory recovery, paginated ownership checks and probe recovery.\n";
