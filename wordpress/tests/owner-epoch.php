<?php
declare(strict_types=1);

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work, read_operation, request_hash, tables, version};

if (!isset($request_for, $state, $run, $actors, $posts) || ($argv[1] ?? '') !== 'owner-epoch') {
    throw new \RuntimeException('TESTONLY paired-work owner-epoch fixtures required');
}
$checks = [];
$release_for = static function ($post, $suffix) use ($site, $actors, $run) {
    $current = read_work($site, $post);
    verify(!is_wp_error($current) && $current['authority']['state'] === 'active', 'active_release_observation');
    return ['schema' => 'np-work-request-v1', 'action' => 'release-work', 'site' => $site, 'actor' => $actors['owner'],
        'post' => $post, 'operation_id' => $run . '-' . $suffix,
        'expected_epoch' => $current['authority']['writer_epoch'], 'expected_revision' => $current['authority']['revision'],
        'expected_content_digest' => $current['work']['content_digest'], 'base' => $current['current']['fingerprint'], 'content' => null];
};
$adopt = $request_for($post_id, 'initial');
$initial = save_work($adopt);
verify(!is_wp_error($initial) && $initial['writer_epoch'] === 1, 'initial_adoption');
$retained = version($site, $post_id, $actors['owner'], $adopt['operation_id']);
$retained_bytes = \NotePress\Storage\encode($retained);
$old_references = $wpdb->get_results('SELECT * FROM ' . tables()['references'] .
    ' WHERE post_id=' . $post_id . ' AND writer_epoch=1 ORDER BY attachment_id', ARRAY_A);
verify(count($retained['content']->formulas) === 1 && count($old_references) === 2, 'rich_original_work');
$release = $release_for($post_id, 'release-first');
verify(str_contains($paths[1], $run) && rename($paths[1], $paths[1] . '.held'), 'hold_only_new_work_image');
try {
    $released = save_work($release);
    verify(!is_wp_error($released) && $released['schema'] === 'np-owner-result-v1' &&
        $released['writer_epoch'] === 2 && $released['work_epoch'] === 1 && $released['state'] === 'released',
        'release_without_replacement_or_rerendering_unavailable_work_image');
} finally {
    verify(rename($paths[1] . '.held', $paths[1]), 'restore_same_new_work_image');
}
$observed = read_work($site, $post_id);
verify(!is_wp_error($observed) && $observed['authority'] === ['state' => 'released', 'writer_epoch' => 2, 'revision' => 1] &&
    \NotePress\Storage\encode($observed['work']) === $retained_bytes && !metadata_exists('post', $post_id, '_notepress_owner') &&
    !$observed['write_authorized'] && $observed['public_source'] === null &&
    $wpdb->get_results('SELECT * FROM ' . tables()['references'] .
        ' WHERE post_id=' . $post_id . ' AND writer_epoch=1 ORDER BY attachment_id', ARRAY_A) === $old_references,
    'released_tombstone_retains_complete_work_and_reference_history');
$before_replay = $state();
verify(save_work($release) === $released && save_work($adopt) === $initial && $state() === $before_replay,
    'exact_historical_replay_cannot_reacquire_ownership');
$legacy_context = \NotePress\Storage\read_work($site, $post_id);
$legacy = ['action' => 'save-internal-work', 'site' => $site, 'actor' => $actors['owner'], 'post' => $post_id,
    'operation_id' => $run . '-old-writer', 'expected_revision' => 0, 'base' => $legacy_context['base'],
    'snapshot' => ['markdown' => 'TESTONLY old writer', 'title' => '', 'excerpt' => '', 'terms' => [], 'media' => []]];
refusal(\NotePress\Storage\save_work($legacy), 'paired_writer_required');
verify($state() === $before_replay, 'released_authority_never_enables_parallel_text_writer');
$checks['release_retains_complete_work_index_tombstone_and_historical_results'] = true;

$native = wp_update_post(['ID' => $post_id, 'post_title' => 'TESTONLY native after release',
    'post_content' => $public_html . '<p>TESTONLY native after release</p>'], true);
verify($native === $post_id, 'ordinary_native_edit_after_release');
$observed = read_work($site, $post_id);
verify($observed['comparison'] === 'changed' && $observed['work']['base'] === $retained['base'], 'release_does_not_rebase_retained_work');
$new_adopt = $request_for($post_id, 'readopt-three');
$new_adopt['expected_epoch'] = 2;
$new_adopt['expected_revision'] = 1;
$new_adopt['content']['markdown'] = 'TESTONLY explicitly confirmed new work';
$new_adopt['expected_content_digest'] = \NotePress\Content\prepare($site, $post_id, $new_adopt['content'])['content_digest'];
$unused_old_intent = $new_adopt;
$unused_old_intent['operation_id'] = $run . '-unused-readopt-intent';
$new = save_work($new_adopt);
verify(!is_wp_error($new) && $new['writer_epoch'] === 3 && $new['revision'] === 1, 'explicit_readoption_advances_epoch');
$release_again = $release_for($post_id, 'release-again');
$again = save_work($release_again);
verify(!is_wp_error($again) && $again['writer_epoch'] === 4, 'second_release_advances_high_water');
$before_stale = $state();
refusal(save_work($unused_old_intent), 'epoch_conflict');
verify($state() === $before_stale, 'identical_native_content_and_revision_cannot_bypass_epoch');
$fresh = $new_adopt;
$fresh['operation_id'] = $run . '-readopt-five';
$fresh['expected_epoch'] = 4;
$fifth = save_work($fresh);
verify(!is_wp_error($fifth) && $fifth['writer_epoch'] === 5 && $fifth['revision'] === 1, 'new_epoch_never_resets_to_zero');
$update = $fresh;
$update['action'] = 'save-work';
$update['operation_id'] = $run . '-ordinary-save';
$update['expected_epoch'] = 5;
$update['content']['markdown'] .= ' second revision';
$update['expected_content_digest'] = \NotePress\Content\prepare($site, $post_id, $update['content'])['content_digest'];
$updated = save_work($update);
verify(!is_wp_error($updated) && $updated['writer_epoch'] === 5 && $updated['revision'] === 2 &&
    \NotePress\Storage\encode(version($site, $post_id, $actors['owner'], $adopt['operation_id'])) === $retained_bytes &&
    read_work($site, $post_id)['authority'] === ['state' => 'active', 'writer_epoch' => 5, 'revision' => 2],
    'ordinary_save_keeps_epoch_and_all_old_complete_versions');
$before_old = $state();
verify(read_operation($site, $post_id, $release['operation_id'], request_hash($release)) === $released &&
    save_work($release) === $released && save_work($adopt) === $initial && $state() === $before_old,
    'old_release_and_adoption_results_never_rewind_epoch_or_work');
$checks['native_edit_explicit_readoption_monotonic_epochs_and_ABA_refusal'] = true;

foreach (['expected_epoch' => 4, 'expected_revision' => 1,
    'expected_content_digest' => 'np-content-v2:sha256:' . str_repeat('0', 64),
    'base' => 'np-native-state-v1:sha256:' . str_repeat('0', 64)] as $key => $value) {
    $invalid = $release_for($post_id, 'invalid-' . $key);
    $invalid[$key] = $value;
    refusal(save_work($invalid), match ($key) {
        'expected_epoch' => 'epoch_conflict', 'expected_revision' => 'revision_conflict',
        'expected_content_digest' => 'content_conflict', default => 'base_conflict',
    });
    verify($state() === $before_old, 'release_binding_refusal_has_no_writes');
}
$invalid = $release_for($post_id, 'invalid-content');
$invalid['content'] = $fresh['content'];
refusal(save_work($invalid), 'invalid_request', 422);
$operation_table = \NotePress\Storage\table();
$entry = \NotePress\Storage\row($wpdb->prepare("SELECT * FROM $operation_table WHERE actor_id=%d AND operation_id=%s",
    $actors['owner'], $release['operation_id']));
$forged = $released;
$forged['base'] = 'np-native-state-v1:sha256:' . str_repeat('0', 64);
verify($wpdb->update($operation_table, ['result_json' => \NotePress\Storage\encode($forged)],
    ['actor_id' => $actors['owner'], 'operation_id' => $release['operation_id']]) === 1, 'alter_only_new_release_result_fixture');
try {
    refusal(read_operation($site, $post_id, $release['operation_id'], request_hash($release)), 'operation_result_unavailable');
} finally {
    verify($wpdb->update($operation_table, ['result_json' => $entry['result_json']],
        ['actor_id' => $actors['owner'], 'operation_id' => $release['operation_id']]) === 1, 'restore_exact_new_release_result');
}
verify($state() === $before_old, 'forged_result_refuses_and_fixture_restores_exactly');
$checks['release_request_and_reconstructed_historical_result_remain_bound'] = true;

$rollback_adopt = $request_for($posts['rollback'], 'rollback-adopt');
verify(!is_wp_error(save_work($rollback_adopt)), 'rollback_fixture_adopted');
verify(get_post_meta($posts['rollback'], '_notepress_test_run', true) === $run &&
    $wpdb->update($wpdb->posts, ['post_title' => 'TESTONLY late native before release'], ['ID' => $posts['rollback']]) === 1,
    'own_late_native_fixture');
clean_post_cache($posts['rollback']);
$rollback = $release_for($posts['rollback'], 'release-rollback');
$rollback_before = $state();
$fault = static fn($query) => str_starts_with($query, "UPDATE " . tables()['articles'] . " SET state='released'") ?
    'TESTONLY invalid release authority write' : $query;
add_filter('query', $fault);
try {
    refusal(save_work($rollback), 'database_failed', 500);
} finally {
    remove_filter('query', $fault);
}
verify($state() === $rollback_before, 'release_rollback_restores_marker_authority_version_index_and_operation');
$original_database = $wpdb;
$original_connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
$killed = 0;
$kill = static function ($query) use ($original_database, $original_connection, &$killed) {
    global $wpdb;
    if (!$killed && str_starts_with($query, "UPDATE " . tables()['articles'] . " SET state='released'")) {
        verify($wpdb instanceof \NotePress\Storage\TransactionDatabase, 'kill_dedicated_connection_only');
        $killed = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        verify($killed > 0 && $killed !== $original_connection &&
            $original_database->query('KILL CONNECTION ' . $killed) !== false, 'selected_release_connection_killed');
    }
    return $query;
};
add_filter('query', $kill);
try {
    refusal(save_work($rollback), 'pending', 503);
} finally {
    remove_filter('query', $kill);
}
verify($killed > 0 && $state() === $rollback_before && $wpdb === $original_database &&
    (int) $wpdb->get_var('SELECT CONNECTION_ID()') === $original_connection, 'no_reconnect_or_partial_release');
$after_commit = false;
$lost = static function ($query) use (&$after_commit, $operation_table) {
    if ($query === 'COMMIT') {
        $after_commit = true;
    } elseif ($after_commit && str_starts_with($query, 'SELECT * FROM ' . $operation_table)) {
        throw new \RuntimeException('TESTONLY lost release confirmation');
    }
    return $query;
};
add_filter('query', $lost);
try {
    refusal(save_work($rollback), 'pending', 503);
} finally {
    remove_filter('query', $lost);
}
$recovered = read_operation($site, $posts['rollback'], $rollback['operation_id'], request_hash($rollback));
verify(!is_wp_error($recovered) && $recovered['writer_epoch'] === 2 &&
    $recovered['base'] !== version($site, $posts['rollback'], $actors['owner'], $rollback_adopt['operation_id'])['base'] &&
    read_work($site, $posts['rollback'])['comparison'] === 'changed', 'unknown_release_preserves_diverged_work_and_exact_result');
$after_unknown = $state();
verify(save_work($rollback) === $recovered && $state() === $after_unknown, 'unknown_release_has_no_replacement_operation');
$checks['release_failure_disconnect_and_unknown_commit_preserve_atomicity'] = true;

$parallel = $request_for($posts['concurrent'], 'parallel-adopt');
verify(!is_wp_error(save_work($parallel)), 'parallel_adopt');
$parallel_save = $parallel;
$parallel_save['action'] = 'save-work';
$parallel_save['operation_id'] = $run . '-parallel-save';
$parallel_save['expected_epoch'] = 1;
$parallel_save['expected_revision'] = 1;
$parallel_release = $release_for($posts['concurrent'], 'parallel-release');
$children = [];
foreach ([[$parallel_release, true], [$parallel_save, false]] as [$job, $hold]) {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __DIR__ . '/paired-work.php', 'worker'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'controlled_parallel_process');
    fwrite($pipes[0], wp_json_encode(['run' => $run, 'request' => $job, 'hold' => $hold]));
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], 15);
    if ($hold) {
        verify(trim(fgets($pipes[1])) === 'READY', 'release_holds_parent_row_before_competing_save');
    }
    $children[] = [$process, $pipes];
}
$results = [];
foreach ($children as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0 && $stderr === '', 'parallel_release_clean_exit');
    $results[] = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
}
verify($results[1]['started'] < $results[0]['finished'] && $results[0]['started'] < $results[1]['finished'] &&
    ($results[0]['result']['writer_epoch'] ?? null) === 2 &&
    ($results[1]['result']['error'] ?? null) === 'notepress_internal_adoption_required' &&
    read_work($site, $posts['concurrent'])['authority']['state'] === 'released' &&
    (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . tables()['versions'] . ' WHERE post_id=' . $posts['concurrent']) === 1,
    'controlled_release_serializes_and_stale_save_cannot_reacquire');
$checks['controlled_release_and_save_contend_without_dual_ownership'] = true;
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'actor' => $actors['owner'], 'actors' => $actors,
    'posts' => $posts, 'images' => $images, 'term' => $term_id, 'original' => $released, 'checks' => $checks,
    'limits' => 'Internal owner/epoch operations and controlled contention; no external writer, publication, lifecycle or paired UI.']) . "\n";
