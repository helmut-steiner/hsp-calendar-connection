<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('HSPCC_QUEUE_LIBRARY_ONLY', true);
require __DIR__ . '/hspcc-sync-queue-test.php';
reset_fixture();
HSP_Calendar_Connection::$writers = [1, 7];

if (($argv[1] ?? '') === 'enqueue') {
    // Simulate a request that ends immediately after its first failed save.
    $updateHook = static function ($name) {
        if ($name === 'hspcc_queue_dirty_11_employee_7') { return false; }
        if ($name === 'hspcc_queue_dirty_12_employee_7') { throw new RuntimeException('private write error'); }
        return true;
    };
    same(false, HSPCC_Sync_Queue::enqueue(11, false, 7), 'failed primary write remains observable');
    same(false, HSPCC_Sync_Queue::enqueue(12, false, 7), 'primary option hook exception reported');
    same(0, HSPCC_Amelia_Sync::$reads, 'no canonical reads in originating request');
    same([], HSPCC_Calendar_Storage::$jobs, 'no calendar writes in originating request');
    echo json_encode($options, JSON_THROW_ON_ERROR);
    exit;
}

$pipes = [];
$process = proc_open([PHP_BINARY, __FILE__, 'enqueue'], [1 => ['pipe', 'w']], $pipes);
ok(is_resource($process), 'fresh enqueue process started');
$persisted = stream_get_contents($pipes[1]);
fclose($pipes[1]);
same(0, proc_close($process), 'enqueue process exited');
same(false, str_contains($persisted, 'private write error'), 'no exception payload persisted');
$options = json_decode($persisted, true, 16, JSON_THROW_ON_ERROR);
same(false, marker(11, 7), 'first marker did not reach storage');
same(2, HSPCC_Sync_Queue::summary(7)['rechecks'], 'both failures visible after process exit');
same(0, HSPCC_Sync_Queue::summary(1)['rechecks'], 'recovery belongs to the original employee');
same(false, HSPCC_Sync_Queue::can_reconfigure(7), 'migration blocked before recovery');
same(true, HSPCC_Sync_Queue::can_reconfigure(1), 'unaffected employee remains configurable');
HSP_Calendar_Connection::$writers = [1];
run_worker();
same(2, HSPCC_Sync_Queue::summary(7)['rechecks'], 'disabled owner is never processed');
HSP_Calendar_Connection::$writers = [1, 7];
$updateHook = static fn($name) => !str_starts_with($name, 'hspcc_queue_dirty_');
run_worker();
same(2, HSPCC_Sync_Queue::summary(7)['rechecks'], 'persistent failure leaves recovery markers intact');
same([], HSPCC_Calendar_Storage::$jobs, 'no remote action until tracking is durable');
$updateHook = null;
// One appointment was rescheduled, the other canceled before the new request.
HSPCC_Amelia_Sync::$native[11] = array_replace(native(11, 3600), ['providerId' => 7]);
run_worker();
same(0, HSPCC_Sync_Queue::summary(7)['rechecks'], 'fallback removed after primary marker verified');
same(0, HSPCC_Sync_Queue::summary(7)['pending'], 'both jobs acknowledged');
same(1, count(HSPCC_Calendar_Storage::$jobs), 'cancellation with no mapping makes no write');
same(1800003600, HSPCC_Calendar_Storage::$jobs[0]['startUtc'], 'fresh canonical appointment supersedes original time');
same(false, marker(11, 1), 'no work leaked to employee one');
run_worker();
same(1, count(HSPCC_Calendar_Storage::$jobs), 'no duplicate write after recovery');
$options['hspcc_queue_recheck_77_employee_7'] = ['token' => wp_generate_uuid4(), 'employeeId' => 1, 'queuedUtc' => time()];
run_worker();
same(false, marker(77, 7), 'damaged cross-employee record is never promoted');
same(false, HSPCC_Sync_Queue::can_reconfigure(1), 'damaged recovery record blocks migration');
$wpdb->scanFailurePrefix = 'hspcc_queue_recheck_';
same('scan_unavailable', HSPCC_Sync_Queue::recovery_status(7)['workerError'], 'unavailable recovery scan is visible');
same(false, HSPCC_Sync_Queue::can_reconfigure(1), 'unavailable recovery scan blocks migration');
echo "PASS: queue recovers in another PHP process.\n";
