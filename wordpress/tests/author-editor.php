<?php

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work, read_operation, request_hash};

verify(wp_get_current_user()->user_login === $run . '-owner', 'new_editor_fixture_actor');
$checks = [];
if (in_array($argv[1] ?? '', ['author-refusal', 'author-editor'], true)) {
    $target = $posts['concurrent'];
    $request = $request_for($target, 'refused');
    $original_title = get_post($target)->post_title;
    verify($wpdb->update($wpdb->posts, ['post_title' => 'TESTONLY later native title'], ['ID' => $target]) === 1,
        'owned_native_change_after_preparation');
    clean_post_cache($target);
    $before = \NotePress\Storage\encode(read_work($site, $target));
    refusal(save_work($request, true), 'base_conflict');
    verify(\NotePress\Storage\encode(read_work($site, $target)) === $before, 'refusal_changes_no_target_state');
    $proof = read_operation($site, $target, $request['operation_id'], request_hash($request));
    verify(!is_wp_error($proof) && $proof['schema'] === 'np-operation-refusal-v1' &&
        $proof['outcome'] === 'not-committed' && $proof['request_hash'] === request_hash($request),
        'terminal_noncommit_proof');
    $checks[] = 'rolled_back_original_request_has_durable_noncommit_result';
    verify($wpdb->update($wpdb->posts, ['post_title' => $original_title], ['ID' => $target]) === 1, 'restore_owned_base');
    clean_post_cache($target);
    $stable = $state();
    refusal(save_work($request, true), 'base_conflict');
    $altered = $request;
    $altered['content']['title'] .= ' altered';
    refusal(save_work($altered, true), 'operation_payload_conflict');
    verify(read_operation($site, $target, $request['operation_id'], request_hash($request)) === $proof &&
        $state() === $stable, 'terminal_refusal_cannot_be_retried_after_base_restoration_or_changed');
    $checks[] = 'original_refusal_remains_terminal_after_base_restoration_and_payload_change';

    $operations = \NotePress\Storage\table();
    $pending = $request;
    $pending['operation_id'] = $run . '-existing-pending';
    $pending['base'] = 'np-native-state-v1:sha256:' . str_repeat('0', 64);
    verify($wpdb->insert($operations, ['actor_id' => $actors['owner'], 'operation_id' => $pending['operation_id'],
        'site_binding' => $site, 'post_id' => $target, 'request_hash' => request_hash($pending), 'state' => 'pending']) === 1,
        'owned_existing_pending_fixture');
    $stable = $state();
    refusal(save_work($pending, true), 'base_conflict');
    refusal(read_operation($site, $target, $pending['operation_id'], request_hash($pending)), 'pending', 503);
    verify($state() === $stable, 'existing_pending_is_not_a_negative_certificate');
    $checks[] = 'existing_pending_is_not_converted_to_noncommit_proof';

    foreach (['disconnect', 'lost-refusal-commit', 'cleanup'] as $fault) {
        $failed = $pending;
        $failed['operation_id'] = $run . '-' . $fault;
        $stable = \NotePress\Storage\encode(read_work($site, $target));
        $fired = false;
        $original_database = $wpdb;
        $inject = static function ($query) use ($fault, &$fired, $original_database) {
            global $wpdb;
            if (!$fired && (($fault === 'disconnect' && $query === 'ROLLBACK TO SAVEPOINT notepress_original_operation') ||
                ($fault === 'lost-refusal-commit' && $query === 'COMMIT'))) {
                $fired = true;
                if ($fault === 'disconnect') {
                    $id = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
                    verify($id > 0 && $original_database->query('KILL ' . $id) !== false, 'kill_selected_refusal_connection');
                } else {
                    verify($wpdb->query('COMMIT') !== false, 'actual_refusal_commit_before_lost_ack');
                    throw new \NotePress\Storage\Failure('TESTONLY lost refusal commit acknowledgement', 503);
                }
            }
            return $query;
        };
        $cache_fault = static function ($id) use ($fault, $target, &$fired) {
            if ($fault === 'cleanup' && (int) $id === $target) {
                $fired = true;
                throw new \RuntimeException('TESTONLY cache cleanup refusal');
            }
        };
        add_filter('query', $inject);
        add_action('clean_post_cache', $cache_fault);
        try {
            $failed_result = save_work($failed, true);
        } finally {
            remove_filter('query', $inject);
            remove_action('clean_post_cache', $cache_fault);
        }
        verify($fired && is_wp_error($failed_result) &&
            \NotePress\Storage\encode(read_work($site, $target)) === $stable, 'fault_cannot_change_target_' . $fault);
        $recovered = read_operation($site, $target, $failed['operation_id'], request_hash($failed));
        if ($fault === 'lost-refusal-commit') {
            verify($failed_result->get_error_data()['outcome'] === 'unknown' &&
                !is_wp_error($recovered) && $recovered['schema'] === 'np-operation-refusal-v1',
                'only_durable_original_refusal_resolves_lost_commit');
        } else {
            refusal($recovered, 'pending', 503);
        }
    }
    $checks[] = 'refusal_disconnect_cleanup_and_lost_commit_retain_honest_original_outcomes';
    $fresh = $request;
    $fresh['operation_id'] = $run . '-fresh-confirmed-intent';
    verify(!is_wp_error(save_work($fresh, true)), 'new_explicit_intent_can_commit_after_terminal_refusal');
    $checks[] = 'new_confirmed_intent_can_commit_without_replaying_refused_operation';
    if (($argv[1] ?? '') === 'author-refusal') {
        echo wp_json_encode(['TESTONLY' => true, 'status' => 'passed', 'run' => $run,
            'actor' => $actors['owner'], 'post' => $target, 'checks' => $checks]) . "\n";
        return;
    }
}
$assigned = wp_set_post_terms($post_id, [$term_id], 'post_tag');
verify(is_array($assigned) && count($assigned) === 1, 'selected_fixture_terms');
$input = $request_for($post_id, 'editor-input')['content'];
if (($argv[1] ?? '') === 'author-editor-fixture') {
    echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed',
        'run' => $run, 'site' => $site, 'actor' => $actors['owner'], 'posts' => $posts, 'images' => $images,
        'input' => $input, 'checks' => [], 'fixture_only' => true]) . "\n";
    return;
}
$before = $state();
$_GET['post'] = (string) $post_id;
ob_start();
\NotePress\HttpPreview\page();
$html = ob_get_clean();
foreach (['notepress-author-markdown', 'notepress-author-save', 'notepress-author-confirm',
    'notepress-author-publish', 'notepress-author-recover', 'notepress-local-recovery'] as $id) {
    verify(str_contains($html, 'id="' . $id . '"'), 'owned_editor_control_' . $id);
}
verify(str_contains($html, 'sandbox=""') && str_contains($html, 'aria-live="polite"'), 'editor_inert_preview_and_status');
$_GET['post'] = (string) $posts['foreign'];
ob_start();
\NotePress\HttpPreview\page();
$foreign = ob_get_clean();
verify(!str_contains($foreign, 'id="notepress-editor"'), 'foreign_editor_refused');
verify($state() === $before, 'rendering_editor_does_not_write_business_data');
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed',
    'run' => $run, 'site' => $site, 'actor' => $actors['owner'], 'posts' => $posts, 'images' => $images,
    'input' => $input, 'checks' => array_merge($checks,
        ['selected_author_page_controls_foreign_refusal_and_read_only_rendering'])]) . "\n";
