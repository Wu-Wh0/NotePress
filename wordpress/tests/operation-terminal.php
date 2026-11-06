<?php
declare(strict_types=1);

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{end_operation, read_terminal, request_hash, save_work, tables};

if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1') {
    throw new \RuntimeException('TESTONLY use the paired-work.php operation-terminal runner');
}

$child_cleanup = [];
$pump_child = static function ($child, $ready) {
    do {
        verify(hrtime(true) / 1e9 < $child->deadline, 'child_io_deadline');
        if (is_resource($child->pipes[0])) {
            $written = fwrite($child->pipes[0], substr($child->input, $child->input_offset, 65536));
            verify($written !== false, 'child_input_write');
            $child->input_offset += $written;
            if ($child->input_offset === strlen($child->input)) {
                fclose($child->pipes[0]);
            }
        }
        $received = false;
        foreach ([1 => 'stdout', 2 => 'stderr'] as $descriptor => $field) {
            $bytes = stream_get_contents($child->pipes[$descriptor], 65536);
            verify($bytes !== false, 'child_output_read');
            $received = $received || $bytes !== '';
            $child->$field .= $bytes;
            verify(strlen($child->stdout) + strlen($child->stderr) <= 1048576, 'child_output_limit');
        }
        $status = proc_get_status($child->process);
        verify(is_array($status) && $status['pid'] > 0, 'child_owned_status');
        if ($child->pid === 0) {
            $child->pid = $status['pid'];
        }
        verify($status['pid'] === $child->pid, 'child_exact_process_identity');
        if (!$status['running']) {
            $child->exit_confirmed = true;
            if ($status['exitcode'] >= 0) {
                $child->exit_code = $status['exitcode'];
            }
        }
        if ($ready && ($newline = strpos($child->stdout, "\n")) !== false) {
            verify(rtrim(substr($child->stdout, 0, $newline), "\r") === 'READY', 'child_ready_invalid');
            $child->stdout = substr($child->stdout, $newline + 1);
            return;
        }
        if (!$status['running'] && !$received) {
            verify(!$ready, 'child_exited_before_ready');
            return;
        }
        usleep(10000);
    } while (true);
};
$cleanup_child = static function ($child) use (&$child_cleanup) {
    if ($child->closed) {
        return;
    }
    try {
        $status = proc_get_status($child->process);
        verify(is_array($status), 'child_cleanup_status');
        if ($child->pid === 0) {
            $child->pid = $status['pid'];
        }
        verify($status['pid'] === $child->pid && $child->pid > 0, 'cleanup_only_exact_created_child');
        if ($status['running']) {
            $child->terminated = proc_terminate($child->process, 9);
            $stop_deadline = hrtime(true) / 1e9 + 2;
            do {
                usleep(10000);
                $status = proc_get_status($child->process);
                verify(is_array($status) && $status['pid'] === $child->pid, 'child_termination_status');
            } while ($status['running'] && hrtime(true) / 1e9 < $stop_deadline);
        }
        $child->exit_confirmed = !$status['running'];
        verify($child->exit_confirmed, 'child_exit_unconfirmed_no_proc_close');
        if ($status['exitcode'] >= 0) {
            $child->exit_code = $status['exitcode'];
        }
        foreach ($child->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $child->close_code = proc_close($child->process);
        $child->closed = true;
    } finally {
        foreach ($child->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $child_cleanup[] = ['operation_id' => $child->operation_id, 'pid' => $child->pid,
            'exit_confirmed' => $child->exit_confirmed, 'proc_closed' => $child->closed,
            'terminated' => $child->terminated, 'exit_code' => $child->exit_code,
            'proc_close_code' => $child->close_code, 'pipes_closed' =>
                !array_filter($child->pipes, 'is_resource'), 'elapsed' => hrtime(true) / 1e9 - $child->started];
    }
};
$start_child = static function ($job, $seconds = 12) use ($pump_child, $cleanup_child) {
    $input = json_encode($job, JSON_THROW_ON_ERROR);
    $started = hrtime(true) / 1e9;
    $pipes = [];
    $process = proc_open([PHP_BINARY, __DIR__ . '/paired-work.php', 'operation-terminal-worker'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'real_terminal_competitor_process');
    $child = (object) ['process' => $process, 'pipes' => $pipes, 'pid' => 0, 'input' => $input, 'input_offset' => 0,
        'stdout' => '', 'stderr' => '', 'started' => $started, 'deadline' => $started + $seconds,
        'exit_confirmed' => false, 'closed' => false, 'terminated' => false, 'exit_code' => null,
        'close_code' => null, 'operation_id' => $job['request']['operation_id']];
    $ready = false;
    try {
        foreach ($pipes as $pipe) {
            verify(stream_set_blocking($pipe, false), 'child_nonblocking_pipe');
        }
        $pump_child($child, true);
        $ready = true;
        return $child;
    } finally {
        if (!$ready) {
            $cleanup_child($child);
        }
    }
};

if (($argv[1] ?? '') === 'operation-terminal-worker') {
    $job = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    wp_set_current_user($job['request']['actor']);
    verify(wp_get_current_user()->user_login === $job['run'] . '-owner' &&
        get_post_meta($job['request']['post'], '_notepress_test_run', true) === $job['run'],
        'terminal_child_owned_synthetic_fixture');
    $held = false;
    $overlap_observed = false;
    $overlap_failure = null;
    $observer = $wpdb;
    $hold = static function ($query) use ($job, &$held, &$overlap_observed, &$overlap_failure, $observer) {
        $needle = $job['mode'] === 'end' ?
            'UPDATE ' . \NotePress\Storage\table() . " SET state='complete'" :
            'INSERT INTO ' . tables()['versions'];
        if (!$held && str_starts_with($query, $needle)) {
            $held = true;
            echo ($job['process_check'] ?? '') === 'ready-failure' ? "NOT_READY\n" : "READY\n";
            flush();
            if (in_array($job['process_check'] ?? '', ['ready-failure', 'hang', 'parent-exception', 'parent-lock-wait'], true)) {
                sleep(60);
                throw new \RuntimeException('TESTONLY child was not reclaimed within the deadline');
            }
            if ($job['observe_wait'] ?? false) {
                try {
                    $deadline = microtime(true) + 2;
                    do {
                        $waiting = $observer->get_results($observer->prepare(
                            "SELECT INFO FROM information_schema.PROCESSLIST
                            WHERE ID<>CONNECTION_ID() AND COMMAND='Query' AND INFO LIKE %s",
                            '%' . $observer->esc_like($job['request']['operation_id']) . '%'), ARRAY_A);
                        verify(is_array($waiting) && $observer->last_error === '', 'overlap_observer_query_succeeded');
                        foreach ($waiting as $contender) {
                            if (str_starts_with($contender['INFO'], 'INSERT IGNORE INTO ' . \NotePress\Storage\table())) {
                                $overlap_observed = true;
                                break;
                            }
                        }
                        if (!$overlap_observed) {
                            usleep(10000);
                        }
                    } while (!$overlap_observed && microtime(true) < $deadline);
                    verify($overlap_observed, 'actual_original_contender_query_reached_held_row');
                    usleep(100000);
                } catch (\Throwable $failure) {
                    $overlap_failure = $failure;
                    throw $failure;
                }
            } else {
                usleep($job['hold_us']);
            }
            if ($job['rollback'] ?? false) {
                throw new \RuntimeException('TESTONLY original writer rollback');
            }
        }
        return $query;
    };
    add_filter('query', $hold);
    $result = $job['mode'] === 'end' ? end_operation($job['request']) :
        save_work($job['request'], !($job['rollback'] ?? false));
    remove_filter('query', $hold);
    verify($overlap_failure === null, 'overlap_setup_failure_cannot_be_swallowed_by_product_catch');
    verify(!($job['observe_wait'] ?? false) || ($held && $overlap_observed),
        'overlap_required_before_child_can_pass');
    echo wp_json_encode(['result' => is_wp_error($result) ?
        ['error' => $result->get_error_code()] : $result,
        'operation_id' => $job['request']['operation_id'], 'mode' => $job['mode'],
        'overlap_required' => $job['observe_wait'] ?? false, 'overlap_observed' => $overlap_observed]) . "\n";
    exit;
}

$parent_wait_proofs = [];
$run_parent = static function ($child, $parent, $maximum_wait = 3) use (&$parent_wait_proofs) {
    global $wpdb;
    $original = $wpdb;
    $original_connection = (int) $original->get_var('SELECT CONNECTION_ID()');
    verify($original_connection > 0 && $original->last_error === '', 'parent_original_connection_observed');
    $setup_failure = null;
    $configuring = false;
    $attempted_at = null;
    $proof = ['operation_id' => $child->operation_id, 'connection_id' => null,
        'original_connection_id' => $original_connection, 'lock_wait_seconds' => null,
        'remaining_io_budget' => null, 'original_insert_attempted' => false,
        'lock_timeout_code' => null, 'lock_elapsed' => null];
    $budget = static function ($query) use ($child, $maximum_wait, $original_connection,
        &$setup_failure, &$configuring, &$attempted_at, &$proof) {
        global $wpdb;
        if ($configuring) {
            return $query;
        }
        $original_insert = str_starts_with($query, 'INSERT IGNORE INTO ' . \NotePress\Storage\table()) &&
            str_contains($query, $wpdb->prepare('%s', $child->operation_id));
        $failed_wait = $query === 'ROLLBACK' && $proof['original_insert_attempted'] && $wpdb->last_error !== '';
        if (!$original_insert && !$failed_wait) {
            return $query;
        }
        $configuring = true;
        try {
            verify($wpdb instanceof \NotePress\Storage\TransactionDatabase, 'parent_budget_actual_dedicated_connection');
            $warnings = null;
            if ($failed_wait) {
                $warnings = $wpdb->get_results('SHOW WARNINGS', ARRAY_A);
                verify(is_array($warnings) && $wpdb->last_error === '', 'parent_lock_diagnostics_observed');
            }
            $connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
            verify($connection > 0 && $connection !== $original_connection &&
                ($proof['connection_id'] === null || $proof['connection_id'] === $connection),
                'parent_budget_same_owned_connection');
            if ($original_insert) {
                $remaining = $child->deadline - hrtime(true) / 1e9;
                $seconds = min($maximum_wait, (int) floor($remaining - 1));
                verify($seconds >= 1 && $seconds < $remaining, 'parent_lock_budget_remains_before_io_deadline');
                verify($wpdb->query('SET SESSION innodb_lock_wait_timeout=' . $seconds) !== false,
                    'parent_session_lock_limit_set');
                $observed = $wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout');
                verify($wpdb->last_error === '' && (int) $observed === $seconds &&
                    $seconds < $child->deadline - hrtime(true) / 1e9, 'parent_session_lock_limit_read_back');
                $proof['connection_id'] = $connection;
                $proof['lock_wait_seconds'] = $seconds;
                $proof['remaining_io_budget'] = $child->deadline - hrtime(true) / 1e9;
                $proof['original_insert_attempted'] = true;
                $attempted_at = hrtime(true) / 1e9;
            } else {
                foreach ($warnings as $warning) {
                    if ((int) $warning['Code'] === 1205) {
                        $proof['lock_timeout_code'] = 1205;
                    }
                }
                $proof['lock_elapsed'] = hrtime(true) / 1e9 - $attempted_at;
            }
        } catch (\Throwable $failure) {
            $setup_failure = $failure;
            throw $failure;
        } finally {
            $configuring = false;
        }
        return $query;
    };
    add_filter('query', $budget);
    try {
        $result = $parent();
    } finally {
        remove_filter('query', $budget);
        $parent_wait_proofs[] = $proof;
    }
    verify($setup_failure === null, 'parent_budget_setup_failure_outside_product_catch');
    verify($proof['original_insert_attempted'] && $proof['connection_id'] !== null &&
        $wpdb === $original, 'parent_original_insert_used_verified_session_limit');
    return $result;
};

$overlap_proofs = [];
$with_child = static function ($request, $mode, $hold_us, $parent, $rollback = false, $observe_wait = false)
    use ($run, $start_child, $pump_child, $cleanup_child, $run_parent, &$overlap_proofs) {
    $child = null;
    try {
        $child = $start_child(['run' => $run, 'request' => $request, 'mode' => $mode,
            'hold_us' => $hold_us, 'rollback' => $rollback, 'observe_wait' => $observe_wait]);
        $started = microtime(true);
        $result = $run_parent($child, $parent);
        $elapsed = microtime(true) - $started;
        $pump_child($child, false);
        verify($child->exit_code === 0 && $child->stderr === '', 'terminal_competitor_clean_exit');
        $decoded = json_decode($child->stdout, true, 32, JSON_THROW_ON_ERROR);
        if ($decoded['overlap_required']) {
            verify($decoded['overlap_observed'] === true, 'child_independently_observed_actual_contender');
            $overlap_proofs[] = ['operation_id' => $decoded['operation_id'], 'mode' => $decoded['mode'],
                'overlap_required' => true, 'overlap_observed' => true];
        }
        return [$result, $decoded['result'], $elapsed];
    } finally {
        if ($child !== null) {
            $cleanup_child($child);
        }
    }
};
$process_check = getenv('NOTEPRESS_TERMINAL_CHILD_CHECK');
if ($process_check !== false && $process_check !== '') {
    verify(in_array($process_check, ['all', 'success', 'ready-failure', 'hang', 'parent-exception', 'parent-lock-wait'], true),
        'known_child_collection_check');
    $process_cases = $process_check === 'all' ?
        ['success', 'ready-failure', 'hang', 'parent-exception', 'parent-lock-wait'] : [$process_check];
    $process_results = [];
    foreach ($process_cases as $case) {
        $control = ['schema' => 'np-operation-end-request-v1', 'site' => \NotePress\site_binding()['id'],
            'actor' => $actors['owner'], 'post' => $posts['legacy'], 'action' => 'adopt-work',
            'operation_id' => $run . '-child-' . $case, 'request_hash' => hash('sha256', $run . $case)];
        $child = null;
        $caught = null;
        $parent_request = null;
        $work_before = null;
        if ($case === 'parent-lock-wait') {
            $parent_request = $request_for($control['post'], 'child-parent-lock-wait');
            $parent_request['operation_id'] = $control['operation_id'];
            $control['request_hash'] = request_hash($parent_request);
            $work_before = \NotePress\PairedWork\read_work($control['site'], $control['post']);
            verify(!is_wp_error($work_before), 'parent_wait_fixture_readable');
        }
        try {
            try {
                $child = $start_child(['run' => $run, 'request' => $control, 'mode' => 'end', 'hold_us' => 0,
                    'process_check' => $case], 5);
                if ($case === 'parent-exception') {
                    throw new \RuntimeException('TESTONLY parent probe exception');
                }
                if ($case === 'parent-lock-wait') {
                    $parent_result = $run_parent($child, static fn() => save_work($parent_request, true), 1);
                    $wait = end($parent_wait_proofs);
                    verify(is_wp_error($parent_result) && $wait['operation_id'] === $control['operation_id'] &&
                        $wait['original_insert_attempted'] && $wait['lock_wait_seconds'] === 1 &&
                        $wait['lock_timeout_code'] === 1205 && $wait['lock_elapsed'] >= 0.75 &&
                        $wait['lock_elapsed'] < 2.5, 'actual_parent_original_lock_wait_timed_out');
                    throw new \RuntimeException('TESTONLY parent database lock timeout observed');
                }
                $pump_child($child, false);
                verify($child->exit_code === 0 && $child->stderr === '', 'process_check_clean_success');
            } finally {
                if ($child !== null) {
                    $cleanup_child($child);
                }
            }
        } catch (\Throwable $failure) {
            $caught = $failure->getMessage();
        }
        $expected = match ($case) {
            'success' => null, 'ready-failure' => 'TESTONLY assertion: child_ready_invalid',
            'hang' => 'TESTONLY assertion: child_io_deadline',
            'parent-lock-wait' => 'TESTONLY parent database lock timeout observed',
            default => 'TESTONLY parent probe exception',
        };
        verify($caught === $expected, 'process_check_exact_expected_failure_' . $case);
        $proof = end($child_cleanup);
        verify($proof && $proof['operation_id'] === $control['operation_id'] && $proof['exit_confirmed'] &&
            $proof['proc_closed'] && $proof['pipes_closed'] && $proof['elapsed'] < 7.5 &&
            ($case === 'success' ? !$proof['terminated'] : $proof['terminated']), 'process_check_exact_child_reclaimed');
        if ($case !== 'success') {
            global $wpdb;
            verify($wpdb->get_var($wpdb->prepare('SELECT operation_id FROM ' . \NotePress\Storage\table() .
                ' WHERE actor_id=%d AND operation_id=%s', $control['actor'], $control['operation_id'])) === null,
                'terminated_child_uncommitted_fence_absent');
        }
        $terminal = end_operation($control);
        verify(!is_wp_error($terminal) && $terminal['outcome'] === 'not-committed',
            'reclaimed_child_original_key_is_available');
        if ($case === 'parent-lock-wait') {
            verify(\NotePress\Storage\encode(\NotePress\PairedWork\read_work($control['site'], $control['post'])) ===
                \NotePress\Storage\encode($work_before), 'timed_out_parent_did_not_change_work');
        }
        $process_results[] = ['case' => $case, 'expected_failure' => $caught, 'cleanup' => $proof];
    }
    echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed',
        'process_cases' => $process_results, 'parent_wait_proofs' => $parent_wait_proofs]) . "\n";
    exit;
}

global $wpdb;
$checks = [];
$table = \NotePress\Storage\table();
$owner = $actors['owner'];
$fixture_state = $state;
$state = static function () use ($fixture_state, $wpdb, $actors) {
    return hash('sha256', serialize([$fixture_state(),
        $wpdb->get_results('SELECT * FROM ' . \NotePress\Preview\tickets_table() . ' ORDER BY ticket_id', ARRAY_A),
        $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->options} WHERE option_name=%s", $wpdb->prefix . 'user_roles'), ARRAY_A),
        $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->usermeta} WHERE user_id IN (%d,%d) ORDER BY umeta_id",
            $actors['owner'], $actors['other']), ARRAY_A)]));
};
$tuple = static function ($request) {
    return ['schema' => 'np-operation-end-request-v1', 'site' => $request['site'], 'actor' => $request['actor'],
        'post' => $request['post'], 'action' => $request['action'], 'operation_id' => $request['operation_id'],
        'request_hash' => request_hash($request)];
};
$entry = static function ($request) use ($wpdb, $table) {
    return \NotePress\Storage\row($wpdb->prepare(
        "SELECT * FROM $table WHERE actor_id=%d AND operation_id=%s", $request['actor'], $request['operation_id']));
};
$exact = static function ($result, $request, $schema, $outcome) {
    verify($result === ['schema' => 'np-operation-terminal-v1', 'site' => $request['site'],
        'actor' => $request['actor'], 'post' => $request['post'], 'action' => $request['action'],
        'operation_id' => $request['operation_id'], 'request_hash' => $request['request_hash'],
        'outcome' => $outcome, 'result_schema' => $schema], 'exact_nine_field_terminal_' . $schema);
};
$unchanged = static function ($request) use ($state) {
    $before = $state();
    verify(is_wp_error(end_operation($request)), 'invalid_end_refused');
    verify(is_wp_error(read_terminal($request)), 'invalid_status_refused');
    verify($state() === $before, 'invalid_control_preserves_all_fixture_state');
};
$request = $request_for($post_id, 'terminal-unsent');
$control = $tuple($request);
$before = $state();
verify($entry($control) === null, 'original_slot_absent');
verify(is_wp_error(read_terminal($control)) && $state() === $before, 'missing_status_is_read_only_unresolved');
$ended = end_operation($control);
$exact($ended, $control, 'np-operation-refusal-v1', 'not-committed');
$fenced = $state();
$stored = $entry($control);
verify(json_decode($stored['result_json'], true)['reason'] === 'author_ended_operation',
    'newly_inserted_unique_slot_contains_author_fence');
verify(read_terminal($control) === $ended && end_operation($control) === $ended && $state() === $fenced,
    'original_refusal_is_immutable');
verify(is_wp_error(save_work($request, true)) && $state() === $fenced,
    'late_original_writer_has_no_target_effect');
$wrong_action = $control;
$wrong_action['action'] = 'save-work';
$unchanged($wrong_action);
$checks[] = 'absent_slot_fence_delayed_writer_and_immutable_original_refusal';

$accepted_request = $request_for($post_id, 'terminal-adopt');
$accepted = save_work($accepted_request, true);
verify(!is_wp_error($accepted), 'real_original_adoption');
$accepted_control = $tuple($accepted_request);
$before = $state();
$exact(end_operation($accepted_control), $accepted_control, 'np-work-result-v1', 'committed');
$exact(read_terminal($accepted_control), $accepted_control, 'np-work-result-v1', 'committed');
verify($state() === $before, 'complete_original_success_is_not_changed');
foreach ([
    ['site', 'np-home-sha256:' . str_repeat('0', 64)], ['post', $posts['rollback']],
    ['actor', $actors['other']], ['request_hash', str_repeat('0', 64)],
    ['action', 'save-work'], ['action', ['adopt-work']], ['action', 'create-draft'],
    ['action', 'upload-image'], ['post', 0], ['post', 9007199254740992],
    ['actor', (string) $owner], ['post', (string) $post_id], ['operation_id', 1],
] as [$field, $value]) {
    $invalid = $accepted_control;
    $invalid[$field] = $value;
    $unchanged($invalid);
}
$unchanged($accepted_control + ['extra' => true]);
wp_set_current_user($actors['other']);
$foreign = $accepted_control;
$foreign['actor'] = $actors['other'];
$foreign_before = $state();
verify(is_wp_error(read_terminal($foreign)) && $state() === $foreign_before,
    'other_actor_cannot_read_original_actor_slot');
wp_set_current_user($owner);
$checks[] = 'complete_success_wrong_tuple_types_action_and_actor_namespace';

foreach (['pending', 'media-complete', 'creation-complete', 'legacy-complete'] as $kind) {
    $collision = $tuple($request_for($posts['rollback'], 'terminal-' . $kind));
    $payload = match ($kind) {
        'media-complete' => ['schema' => 'np-media-upload-result-v1', 'action' => 'upload-image'],
        'creation-complete' => ['schema' => 'np-draft-result-v1', 'action' => 'create-draft'],
        default => ['schema' => 'np-internal-work-v1'],
    };
    verify($wpdb->insert($table, ['actor_id' => $owner, 'operation_id' => $collision['operation_id'],
        'site_binding' => $site, 'post_id' => $kind === 'creation-complete' ? 0 : $collision['post'],
        'request_hash' => $collision['request_hash'], 'state' => $kind === 'pending' ? 'pending' : 'complete',
        'result_json' => $kind === 'pending' ? null : wp_json_encode($payload)]) === 1,
        'synthetic_existing_collision');
    if ($kind === 'pending') {
        $persistent_pending = $collision;
    }
    $unchanged($collision);
}
$checks[] = 'preexisting_pending_media_creation_and_legacy_collisions_never_change';

$media_control = $tuple($request_for($posts['rollback'], 'terminal-real-media-end'));
$media_result = \NotePress\MediaUpload\execute([
    'schema' => 'np-media-abandon-request-v1', 'site' => $site, 'actor' => $owner,
    'post' => $media_control['post'], 'operation_id' => $media_control['operation_id'],
    'request_hash' => $media_control['request_hash'],
], true);
verify(!is_wp_error($media_result) && $media_result['schema'] === 'np-media-abandoned-result-v1' &&
    \NotePress\PairedWork\read_operation($site, $media_control['post'], $media_control['operation_id'],
        $media_control['request_hash']) === $media_result, 'valid_original_dedicated_media_terminal');
$unchanged($media_control);
$creation = ['schema' => 'np-draft-request-v1', 'action' => 'create-draft', 'site' => $site,
    'actor' => $owner, 'post' => 0, 'operation_id' => $run . '-terminal-real-create',
    'title' => 'TESTONLY terminal schema collision'];
$created = \NotePress\Drafts\create($creation);
verify(!is_wp_error($created) && $created['schema'] === 'np-draft-result-v1',
    'valid_original_dedicated_creation_terminal');
$create_control = ['schema' => 'np-operation-end-request-v1', 'site' => $site, 'actor' => $owner,
    'post' => $created['post'], 'action' => 'adopt-work', 'operation_id' => $creation['operation_id'],
    'request_hash' => \NotePress\Drafts\request_hash($creation)];
$created_native = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $created['post']), ARRAY_A);
$unchanged($create_control);
verify($wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $created['post']), ARRAY_A) ===
    $created_native, 'creation_collision_never_changes_created_article');
$checks[] = 'valid_dedicated_media_and_creation_results_cannot_become_work_terminal';

$versions = tables()['versions'];
$version_row = $wpdb->get_row($wpdb->prepare(
    "SELECT * FROM $versions WHERE actor_id=%d AND operation_id=%s",
    $owner, $accepted_request['operation_id']), ARRAY_A);
verify($version_row !== null, 'accepted_immutable_history');
verify($wpdb->update($versions, ['content_json' => '{}'],
    ['actor_id' => $owner, 'operation_id' => $accepted_request['operation_id']]) === 1, 'damage_only_fixture_history');
$unchanged($accepted_control);
verify($wpdb->update($versions, ['content_json' => $version_row['content_json']],
    ['actor_id' => $owner, 'operation_id' => $accepted_request['operation_id']]) === 1, 'restore_exact_fixture_history');
$original_entry = $entry($accepted_control);
verify($wpdb->update($table, ['result_json' => '{'],
    ['actor_id' => $owner, 'operation_id' => $accepted_request['operation_id']]) === 1, 'damage_only_fixture_result');
$unchanged($accepted_control);
verify($wpdb->update($table, ['result_json' => $original_entry['result_json']],
    ['actor_id' => $owner, 'operation_id' => $accepted_request['operation_id']]) === 1, 'restore_exact_fixture_result');
$checks[] = 'corrupt_history_and_result_are_not_projected';

$current = \NotePress\PairedWork\read_work($site, $post_id);
$save = $accepted_request;
$save['action'] = 'save-work';
$save['operation_id'] = $run . '-terminal-save';
$save['expected_epoch'] = $current['authority']['writer_epoch'];
$save['expected_revision'] = $current['work']['revision'];
verify(!is_wp_error(save_work($save)), 'real_original_save');
$exact(end_operation($tuple($save)), $tuple($save), 'np-work-result-v1', 'committed');
verify($wpdb->update($wpdb->posts, ['post_excerpt' => 'TESTONLY native change for reconciliation'],
    ['ID' => $post_id]) === 1, 'new_fixture_native_change');
clean_post_cache($post_id);
$current = \NotePress\PairedWork\read_work($site, $post_id);
$reconcile = $request_for($post_id, 'terminal-reconcile');
$reconcile['action'] = 'reconcile-work';
$reconcile['expected_epoch'] = $current['authority']['writer_epoch'];
$reconcile['expected_revision'] = $current['work']['revision'];
verify(!is_wp_error(save_work($reconcile)), 'real_original_reconciliation');
$exact(end_operation($tuple($reconcile)), $tuple($reconcile), 'np-reconciliation-result-v1', 'committed');
$current = \NotePress\PairedWork\read_work($site, $post_id);
$release = ['schema' => 'np-work-request-v1', 'action' => 'release-work', 'site' => $site,
    'actor' => $owner, 'post' => $post_id, 'operation_id' => $run . '-terminal-release',
    'expected_epoch' => $current['authority']['writer_epoch'], 'expected_revision' => $current['work']['revision'],
    'expected_content_digest' => $current['work']['content_digest'], 'base' => $current['current']['fingerprint'],
    'content' => null];
verify(!is_wp_error(save_work($release)), 'real_original_release');
$exact(end_operation($tuple($release)), $tuple($release), 'np-owner-result-v1', 'committed');
$checks[] = 'real_save_reconcile_and_release_results_have_action_specific_terminal_proofs';

$original_post = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A);
foreach ([['post_status' => 'trash'], ['post_password' => 'TESTONLY'],
    ['post_author' => $actors['other']], ['delete' => true]] as $change) {
    if (isset($change['delete'])) {
        verify($wpdb->delete($wpdb->posts, ['ID' => $post_id]) === 1, 'delete_only_fixture_native_row');
    } else {
        verify($wpdb->update($wpdb->posts, $change, ['ID' => $post_id]) === 1, 'change_only_fixture_native_row');
    }
    clean_post_cache($post_id);
    $before = $state();
    $exact(read_terminal($accepted_control), $accepted_control, 'np-work-result-v1', 'committed');
    $exact(end_operation($accepted_control), $accepted_control, 'np-work-result-v1', 'committed');
    verify(is_wp_error(\NotePress\PairedWork\read_operation($site, $post_id,
        $accepted_request['operation_id'], $accepted_control['request_hash'])), 'full_result_access_stays_forbidden');
    verify($state() === $before, 'metadata_only_after_native_object_loss');
    $absent = $control;
    $absent['operation_id'] = $run . '-object-loss-' . count($checks);
    $exact(end_operation($absent), $absent, 'np-operation-refusal-v1', 'not-committed');
    if (isset($change['delete'])) {
        verify($wpdb->insert($wpdb->posts, $original_post) === 1, 'restore_fixture_same_native_id');
    } else {
        verify($wpdb->update($wpdb->posts, $original_post, ['ID' => $post_id]) === 1, 'restore_fixture_native_bytes');
    }
    clean_post_cache($post_id);
    $checks[] = 'own_metadata_without_current_article_' . implode('_', array_keys($change));
}

$refresh = static function () use ($owner) {
    clean_user_cache($owner);
    wp_set_current_user(0);
    wp_set_current_user($owner);
};
$permission_control = $tuple($request_for($posts['rollback'], 'terminal-permission'));
(new \WP_User($owner))->set_role('subscriber');
try {
    $before = $state();
    verify(is_wp_error(end_operation($permission_control)) && $state() === $before,
        'stale_cached_authority_refuses_without_refresh_and_continue');
    $refresh();
    verify(is_wp_error(read_terminal($accepted_control)) && is_wp_error(end_operation($permission_control)) &&
        $state() === $before, 'revoked_edit_posts_refuses_status_and_end');
} finally {
    (new \WP_User($owner))->set_role('author');
    $refresh();
}
$user = wp_get_current_user();
$caps = $user->allcaps;
$user->allcaps['TESTONLY_unpersisted'] = true;
try {
    $unchanged($permission_control);
} finally {
    $user->allcaps = $caps;
}
$changed = false;
$revoke = static function ($query) use (&$changed, $table, $owner) {
    if (!$changed && str_starts_with($query, "UPDATE $table SET state='complete'")) {
        $changed = true;
        (new \WP_User($owner))->set_role('subscriber');
    }
    return $query;
};
$before = $state();
add_filter('query', $revoke);
try {
    verify(is_wp_error(end_operation($permission_control)), 'late_permission_change_refuses_commit');
} finally {
    remove_filter('query', $revoke);
    $refresh();
}
verify($changed && current_user_can('edit_posts') && $state() === $before,
    'permission_and_new_fence_rollback_together');
$changed = false;
$observe_update = static function ($query) use (&$changed, $table) {
    if (str_starts_with($query, "UPDATE $table SET state='complete'")) {
        $changed = true;
    }
    return $query;
};
$deny_late = static function ($allcaps) use (&$changed) {
    if ($changed) {
        $allcaps['edit_posts'] = false;
    }
    return $allcaps;
};
add_filter('query', $observe_update);
add_filter('user_has_cap', $deny_late);
try {
    verify(is_wp_error(end_operation($permission_control)), 'explicit_edit_posts_rechecked_before_commit');
} finally {
    remove_filter('query', $observe_update);
    remove_filter('user_has_cap', $deny_late);
}
verify($changed && $state() === $before, 'late_capability_filter_cannot_commit_fence');
$checks[] = 'revoked_cached_and_changed_before_commit_authority_refuse';

$fault_injections = [];
foreach (['sql', 'rollback-failure', 'disconnect', 'commit-confirmation', 'readback'] as $fault_kind) {
    $fault_control = $tuple($request_for($posts['rollback'], 'terminal-fault-' . $fault_kind));
    $triggered = false;
    $committed = false;
    $injection_failure = null;
    $owned_connection_verified = false;
    $kill_succeeded = false;
    $rollback_fault_reached = false;
    $commit_succeeded = false;
    $original_db = $wpdb;
    $connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    verify(get_class($original_db) === 'wpdb' && $connection > 0, 'original_test_connection_identified_before_injection');
    $fault = static function ($query) use ($table, $fault_kind, &$triggered, &$committed, $original_db, $connection,
        &$injection_failure, &$owned_connection_verified, &$kill_succeeded, &$rollback_fault_reached, &$commit_succeeded) {
        global $wpdb;
        if (!$triggered && str_starts_with($query, "UPDATE $table SET state='complete'") &&
            in_array($fault_kind, ['sql', 'rollback-failure', 'disconnect'], true)) {
            $triggered = true;
            if ($fault_kind === 'sql') {
                return 'TESTONLY INVALID SQL';
            }
            if ($fault_kind === 'disconnect') {
                try {
                    $owned = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
                    verify($wpdb instanceof \NotePress\Storage\TransactionDatabase && $owned > 0 && $owned !== $connection,
                        'kill_only_dedicated_test_connection');
                    $owned_connection_verified = true;
                    verify($original_db->query('KILL CONNECTION ' . $owned) !== false, 'dedicated_connection_killed');
                    $kill_succeeded = true;
                } catch (\Throwable $failure) {
                    $injection_failure = $failure;
                    throw $failure;
                }
                return $query;
            }
            throw new \RuntimeException('TESTONLY rollback path');
        }
        if ($fault_kind === 'rollback-failure' && $query === 'ROLLBACK') {
            $rollback_fault_reached = true;
            throw new \RuntimeException('TESTONLY rollback confirmation lost');
        }
        if ($query === 'COMMIT' && !$triggered && $fault_kind === 'commit-confirmation') {
            $triggered = true;
            try {
                verify($wpdb->query('COMMIT') !== false, 'actual_commit_before_confirmation_loss');
                $commit_succeeded = true;
            } catch (\Throwable $failure) {
                $injection_failure = $failure;
                throw $failure;
            }
            throw new \RuntimeException('TESTONLY commit confirmation lost');
        }
        if ($query === 'COMMIT' && $fault_kind === 'readback') {
            $committed = true;
        } elseif ($committed && !$triggered && str_starts_with($query, "SELECT * FROM $table")) {
            $triggered = true;
            throw new \RuntimeException('TESTONLY postcommit readback lost');
        }
        return $query;
    };
    $before = $state();
    add_filter('query', $fault);
    try {
        $failed = end_operation($fault_control);
    } finally {
        remove_filter('query', $fault);
    }
    verify($injection_failure === null, 'fault_injection_setup_must_succeed_' . $fault_kind);
    if ($fault_kind === 'disconnect') {
        verify($owned_connection_verified && $kill_succeeded, 'disconnect_requires_verified_owned_connection_and_successful_kill');
    }
    if ($fault_kind === 'rollback-failure') {
        verify($rollback_fault_reached, 'rollback_fault_branch_must_be_reached');
    }
    if ($fault_kind === 'commit-confirmation') {
        verify($commit_succeeded, 'confirmation_loss_requires_actual_commit');
    }
    $fault_injections[] = ['fault' => $fault_kind, 'owned_connection_verified' => $owned_connection_verified,
        'kill_succeeded' => $kill_succeeded, 'rollback_fault_reached' => $rollback_fault_reached,
        'commit_succeeded' => $commit_succeeded];
    verify($triggered && is_wp_error($failed) && !isset($failed->get_error_data()['outcome']),
        'fault_never_returns_negative_terminal_proof');
    if (in_array($fault_kind, ['commit-confirmation', 'readback'], true)) {
        $exact(read_terminal($fault_control), $fault_control, 'np-operation-refusal-v1', 'not-committed');
    } else {
        verify($state() === $before && $entry($fault_control) === null &&
            is_wp_error(read_terminal($fault_control)), 'rollback_or_disconnect_does_not_invent_fence');
    }
    verify($wpdb === $original_db && (int) $wpdb->get_var('SELECT CONNECTION_ID()') === $connection,
        'original_connection_remains_usable');
    $checks[] = 'fault_' . $fault_kind . '_recovers_only_by_original_status';
}

$parallel = $request_for($posts['concurrent'], 'terminal-writer-wins');
[$observed, $winner, $elapsed] = $with_child($parallel, 'write', 800000,
    static fn() => end_operation($tuple($parallel)));
$exact($observed, $tuple($parallel), 'np-work-result-v1', 'committed');
verify(($winner['schema'] ?? null) === 'np-work-result-v1' && $elapsed >= 0.5 && $elapsed < 3.5,
    'end_waits_for_real_writer_commit');
$checks[] = 'real_writer_commit_wins_over_overlapping_end';

$parallel = $request_for($posts['legacy'], 'terminal-end-wins');
$work_before = \NotePress\PairedWork\read_work($site, $posts['legacy']);
verify(!is_wp_error($work_before) && $work_before['work'] === null, 'end_first_fixture_has_no_work_before_overlap');
[$loser, $winner, $elapsed] = $with_child($tuple($parallel), 'end', 0,
    static fn() => save_work($parallel, true), false, true);
$exact($winner, $tuple($parallel), 'np-operation-refusal-v1', 'not-committed');
verify(is_wp_error($loser) && $elapsed >= 0.05 && $elapsed < 3.5 &&
    \NotePress\Storage\encode(\NotePress\PairedWork\read_work($site, $posts['legacy'])) ===
        \NotePress\Storage\encode($work_before),
    'overlapping_writer_observes_original_fence_without_work');
$checks[] = 'real_end_wins_over_overlapping_original_writer';

$parallel = $request_for($posts['rollback'], 'terminal-writer-rollback');
$work_before = \NotePress\PairedWork\read_work($site, $posts['rollback']);
verify(!is_wp_error($work_before) && $work_before['work'] === null, 'rollback_fixture_has_no_work_before_overlap');
[$observed, $loser, $elapsed] = $with_child($parallel, 'write', 0,
    static fn() => end_operation($tuple($parallel)), true, true);
$exact($observed, $tuple($parallel), 'np-operation-refusal-v1', 'not-committed');
verify(isset($loser['error']) && $elapsed >= 0.05 && $elapsed < 3.5 &&
    \NotePress\Storage\encode(\NotePress\PairedWork\read_work($site, $posts['rollback'])) ===
        \NotePress\Storage\encode($work_before),
    'original_writer_rolled_back_before_fence');
$checks[] = 'real_writer_rollback_then_original_refusal_remains_terminal';

$parallel = $request_for($posts['rollback'], 'terminal-lock-timeout');
[$unknown, $winner, $elapsed] = $with_child($tuple($parallel), 'end', 4500000,
    static fn() => end_operation($tuple($parallel)));
verify(is_wp_error($unknown) && $elapsed >= 2.5 && $elapsed < 4.4,
    'three_second_row_wait_is_bounded_and_not_negative_proof');
$exact($winner, $tuple($parallel), 'np-operation-refusal-v1', 'not-committed');
$exact(read_terminal($tuple($parallel)), $tuple($parallel), 'np-operation-refusal-v1', 'not-committed');
$checks[] = 'real_unique_row_lock_timeout_then_original_status_recovery';

$publication_post = $posts['concurrent'];
$current = \NotePress\PairedWork\read_work($site, $publication_post);
$align = $request_for($publication_post, 'terminal-publication-align');
$align['action'] = 'save-work';
$align['expected_epoch'] = $current['authority']['writer_epoch'];
$align['expected_revision'] = $current['work']['revision'];
$align['content']['terms']['category'] = array_values(array_map(static fn($term) => $term->term_id,
    array_filter($current['current']['snapshot']->terms, static fn($term) => $term->taxonomy === 'category')));
$align['expected_content_digest'] = \NotePress\Content\prepare($site, $publication_post, $align['content'])['content_digest'];
verify(!is_wp_error(save_work($align)), 'publication_fixture_terms_preserved');
$publication_request = static function ($operation) use ($site, $owner, $publication_post) {
    $current = \NotePress\PairedWork\read_work($site, $publication_post);
    return ['schema' => 'np-work-request-v1', 'action' => 'publish-work', 'site' => $site, 'actor' => $owner,
        'post' => $publication_post, 'operation_id' => $operation,
        'expected_epoch' => $current['authority']['writer_epoch'], 'expected_revision' => $current['work']['revision'],
        'expected_content_digest' => $current['work']['content_digest'], 'base' => $current['current']['fingerprint'],
        'content' => null];
};
$publish = $publication_request($run . '-terminal-publication');
verify(!is_wp_error(save_work($publish)), 'SIMULATED_real_internal_publication');
$before = $state();
$exact(end_operation($tuple($publish)), $tuple($publish), 'np-publication-result-v1', 'committed');
verify($state() === $before, 'historical_publication_is_not_repeated');
$qualified = $publication_request($run . '-terminal-qualified');
$current = \NotePress\PairedWork\read_work($site, $publication_post);
$preview = \NotePress\Preview\issue(['schema' => 'np-preview-request-v1', 'site' => $site, 'actor' => $owner,
    'post' => $publication_post, 'writer_epoch' => $qualified['expected_epoch'],
    'revision' => $qualified['expected_revision'], 'work_operation' => $current['work']['operation_id'],
    'base' => $qualified['base'], 'content_digest' => $qualified['expected_content_digest']]);
verify(!is_wp_error($preview), 'qualified_publication_original_ticket');
$qualified['schema'] = 'np-qualified-publication-request-v1';
$qualified['preview_receipt'] = $preview['receipt'];
verify(!is_wp_error(save_work($qualified)), 'SIMULATED_real_qualified_publication');
$exact(end_operation($tuple($qualified)), $tuple($qualified), 'np-qualified-publication-result-v1', 'committed');
$tickets = \NotePress\Preview\tickets_table();
$ticket = $wpdb->get_row($wpdb->prepare("SELECT * FROM $tickets WHERE ticket_id=%s",
    $preview['claims']['ticket_id']), ARRAY_A);
verify($ticket !== null && $wpdb->delete($tickets, ['ticket_id' => $ticket['ticket_id']]) === 1,
    'remove_only_owned_historical_ticket');
$unchanged($tuple($qualified));
verify($wpdb->insert($tickets, $ticket) === 1, 'restore_exact_original_ticket');
$exact(read_terminal($tuple($qualified)), $tuple($qualified), 'np-qualified-publication-result-v1', 'committed');
$checks[] = 'both_historical_publish_schemas_validate_original_history_and_ticket';

echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'actors' => $actors, 'posts' => $posts, 'checks' => $checks,
    'fault_injections' => $fault_injections, 'overlap_proofs' => $overlap_proofs, 'child_cleanup' => $child_cleanup,
    'parent_wait_proofs' => $parent_wait_proofs,
    'terminal_cases' => ['accepted' => $accepted_control, 'fenced' => $control,
        'pending' => $persistent_pending, 'qualified' => $tuple($qualified)],
    'limits' => 'Focused internal WordPress/real database transactions; HTTP authentication and host UI are separate. Synthetic fixtures retained.']) . "\n";
