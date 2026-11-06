<?php
declare(strict_types=1);

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work, read_operation, request_hash, tables, version};

if (!isset($request_for, $state, $run, $actors, $posts) || ($argv[1] ?? '') !== 'reconciliation') {
    throw new \RuntimeException('TESTONLY paired reconciliation fixtures required');
}
$checks = [];
$adopt_for = static function ($selected, $suffix) use ($request_for, $site) {
    $request = $request_for($selected, $suffix);
    $native = \NotePress\Snapshot\read_native_state($site, $selected);
    $request['content']['terms']['category'] = array_values(array_map(static fn($term) => $term->term_id,
        array_filter($native['snapshot']->terms, static fn($term) => $term->taxonomy === 'category')));
    $request['expected_content_digest'] = \NotePress\Content\prepare($site, $selected, $request['content'])['content_digest'];
    return $request;
};
$retained_request = static function ($selected, $suffix, $action) use ($site, $run) {
    $current = read_work($site, $selected);
    verify(!is_wp_error($current), 'complete_retained_work_read');
    return ['schema' => 'np-work-request-v1', 'action' => $action, 'site' => $site,
        'actor' => get_current_user_id(), 'post' => $selected, 'operation_id' => $run . '-' . $suffix,
        'expected_epoch' => $current['authority']['writer_epoch'], 'expected_revision' => $current['work']['revision'],
        'expected_content_digest' => $current['work']['content_digest'], 'base' => $current['current']['fingerprint'],
        'content' => null];
};
$reconcile_for = static function ($selected, $suffix) use ($retained_request, $site) {
    $request = $retained_request($selected, $suffix, 'reconcile-work');
    $request['content'] = \NotePress\Publication\input(read_work($site, $selected)['work']['content']);
    $request['content']['markdown'] = "TESTONLY 手动选择的新完整内容\n\nNo inferred HTML conversion.";
    $request['expected_content_digest'] = \NotePress\Content\prepare($site, $selected, $request['content'])['content_digest'];
    return $request;
};
$late_native = static function ($selected, $label) use ($wpdb) {
    verify($wpdb->update($wpdb->posts, ['post_content' => get_post($selected)->post_content .
        '<p>TESTONLY skipped-plugin native ' . $label . '</p>'], ['ID' => $selected]) === 1,
        'actual_late_native_fixture_change');
    clean_post_cache($selected);
};
$public_state = static function ($selected) use ($wpdb) {
    return hash('sha256', serialize([
        $wpdb->get_results("SELECT * FROM {$wpdb->posts} WHERE ID=$selected OR post_parent=$selected ORDER BY ID", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->postmeta} WHERE post_id=$selected AND meta_key<>'_notepress_owner' ORDER BY meta_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_relationships} WHERE object_id=$selected ORDER BY term_taxonomy_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->options} WHERE option_name IN ('cron','fresh_site') ORDER BY option_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_taxonomy} ORDER BY term_taxonomy_id", ARRAY_A),
    ]));
};
$adopt = $adopt_for($post_id, 'align-adopt');
verify(!is_wp_error(save_work($adopt)), 'initial_complete_work_adopted');
$publish = $retained_request($post_id, 'align-initial-publish', 'publish-work');
$published = save_work($publish);
verify(!is_wp_error($published), 'real_initial_publication_before_divergence');
$old_version = version($site, $post_id, $actors['owner'], $published['operation_id']);
$late_native($post_id, 'first');
$reconcile = $reconcile_for($post_id, 'align-selected');
$before = $state();
$ordinary = $reconcile;
$ordinary['action'] = 'save-work';
refusal(save_work($ordinary), 'base_conflict');
refusal(save_work($retained_request($post_id, 'align-publish-refused', 'publish-work')), 'base_conflict');
verify($state() === $before && read_work($site, $post_id)['comparison'] === 'changed',
    'ordinary_save_publish_cannot_rebase_old_work');
$public_before = $public_state($post_id);
$aligned = save_work($reconcile);
$current = read_work($site, $post_id);
verify(!is_wp_error($aligned) && $aligned['schema'] === 'np-reconciliation-result-v1' &&
    $aligned['input_operation'] === $published['operation_id'] && $aligned['input_base'] === $published['base'] &&
    $aligned['writer_epoch'] === 1 && $aligned['revision'] === 3 &&
    $current['comparison'] === 'matches' && $current['work']['operation_id'] === $aligned['operation_id'] &&
    $current['work']['content_digest'] === $reconcile['expected_content_digest'] &&
    $current['public_source']['operation'] === $published && !$current['public_source']['current'] &&
    $public_state($post_id) === $public_before &&
    \NotePress\Storage\encode(version($site, $post_id, $actors['owner'], $published['operation_id'])) ===
        \NotePress\Storage\encode($old_version),
    'explicit_new_complete_work_and_native_base_preserve_public_state_and_old_source');
$references = $wpdb->get_results('SELECT * FROM ' . tables()['references'] . " WHERE post_id=$post_id ORDER BY attachment_id", ARRAY_A);
verify(count($references) === 1 && (int) $references[0]['attachment_id'] === $images['work'] &&
    $references[0]['public_reference'] === '1' && $references[0]['work_reference'] === '0',
    'current_reference_union_uses_new_work_and_unchanged_actual_public_state');
$before = $state();
verify(save_work($reconcile) === $aligned &&
    read_operation($site, $post_id, $reconcile['operation_id'], request_hash($reconcile)) === $aligned &&
    !is_wp_error(save_work($adopt)) && $state() === $before,
    'new_and_old_exact_replay_do_not_move_current_work_or_source');
$checks['explicit_complete_reconciliation_preserves_public_source_history_and_reference_union'] = true;

$operation_table = \NotePress\Storage\table();
$entry = $wpdb->get_row($wpdb->prepare("SELECT * FROM $operation_table WHERE actor_id=%d AND operation_id=%s",
    $actors['owner'], $aligned['operation_id']), ARRAY_A);
foreach (['input_base' => 'np-native-state-v1:sha256:' . str_repeat('0', 64),
    'input_operation' => $adopt['operation_id'], 'revision' => $aligned['revision'] + 1] as $field => $value) {
    $damaged = $aligned;
    $damaged[$field] = $value;
    verify($wpdb->update($operation_table, ['result_json' => \NotePress\Storage\encode($damaged)],
        ['actor_id' => $actors['owner'], 'operation_id' => $aligned['operation_id']]) === 1, 'new_fixture_result_fault');
    try {
        verify(is_wp_error(read_operation($site, $post_id, $aligned['operation_id'], request_hash($reconcile))),
            'invalid_input_link_or_version_cannot_qualify_as_exact_result');
    } finally {
        verify($wpdb->update($operation_table, ['result_json' => $entry['result_json']],
            ['actor_id' => $actors['owner'], 'operation_id' => $aligned['operation_id']]) === 1, 'restore_exact_new_fixture_result');
    }
}
$pointer = $wpdb->get_row("SELECT * FROM {$wpdb->postmeta} WHERE post_id=$post_id AND meta_key='_notepress_published_operation'", ARRAY_A);
verify($wpdb->update($wpdb->postmeta, ['meta_value' => \NotePress\Storage\encode([
    'schema' => 'np-public-source-v1', 'actor' => $actors['owner'], 'operation_id' => $aligned['operation_id']])],
    ['meta_id' => $pointer['meta_id']]) === 1, 'point_only_new_fixture_source_at_reconciliation');
try {
    $damaged_state = $state();
    verify(is_wp_error(read_work($site, $post_id)) && $state() === $damaged_state,
        'complete_reconciliation_result_cannot_masquerade_as_publication');
} finally {
    verify($wpdb->update($wpdb->postmeta, ['meta_value' => $pointer['meta_value']],
        ['meta_id' => $pointer['meta_id']]) === 1, 'restore_original_publication_pointer');
}
verify($state() === $before, 'all_new_fixture_proof_faults_restored_without_history_changes');
$checks['input_version_result_schema_and_public_source_proofs_remain_distinct'] = true;

$unnecessary = $reconcile_for($post_id, 'align-not-required');
refusal(save_work($unnecessary), 'reconciliation_not_required');
$late_native($post_id, 'second');
$pending = $reconcile_for($post_id, 'align-next');
$before = $state();
foreach (['expected_epoch' => 'epoch_conflict', 'expected_revision' => 'revision_conflict',
    'base' => 'base_conflict', 'expected_content_digest' => 'content_conflict'] as $field => $code) {
    $invalid = $pending;
    $invalid[$field] = match ($field) {
        'base' => 'np-native-state-v1:sha256:' . str_repeat('0', 64),
        'expected_content_digest' => 'np-content-v2:sha256:' . str_repeat('0', 64),
        default => $invalid[$field] + 1,
    };
    refusal(save_work($invalid), $code);
}
$invalid = $pending;
$invalid['content'] = null;
refusal(save_work($invalid), 'invalid_request', 422);
$invalid = $pending;
$invalid['actor'] = $actors['other'];
verify(is_wp_error(save_work($invalid)) && $state() === $before, 'all_stale_or_unbound_intents_have_no_effects');
verify(!is_wp_error(save_work($pending)), 'second_explicit_alignment');
$save = $reconcile_for($post_id, 'align-ordinary-save');
$save['action'] = 'save-work';
$save['content']['markdown'] .= "\n\nTESTONLY later ordinary private save";
$save['expected_content_digest'] = \NotePress\Content\prepare($site, $post_id, $save['content'])['content_digest'];
verify(!is_wp_error(save_work($save)), 'ordinary_save_after_explicit_alignment');
$republished = save_work($retained_request($post_id, 'align-republish', 'publish-work'));
verify(!is_wp_error($republished) && $republished['post'] === $post_id &&
    read_work($site, $post_id)['public_source']['operation'] === $republished &&
    read_work($site, $post_id)['public_source']['current'] &&
    read_operation($site, $post_id, $reconcile['operation_id'], request_hash($reconcile)) === $aligned,
    'later_real_publication_advances_source_but_original_alignment_stays_exact');
$checks['stale_unnecessary_and_invalid_intents_refuse_then_normal_save_and_same_id_publish_work'] = true;

$rollback_adopt = $adopt_for($posts['rollback'], 'align-rollback-adopt');
verify(!is_wp_error(save_work($rollback_adopt)), 'rollback_fixture_adopted');
$late_native($posts['rollback'], 'rollback');
$rollback = $reconcile_for($posts['rollback'], 'align-rollback');
$rollback['content'] = $rollback_adopt['content'];
$rollback['expected_content_digest'] = \NotePress\Content\prepare($site, $posts['rollback'], $rollback['content'])['content_digest'];
$before = $state();
$fault = static fn($query) => str_starts_with($query, 'INSERT INTO ' . tables()['references']) ?
    'TESTONLY invalid reconciliation reference SQL' : $query;
add_filter('query', $fault);
try {
    verify(is_wp_error(save_work($rollback)), 'reference_failure_refuses');
} finally {
    remove_filter('query', $fault);
}
verify($state() === $before, 'authority_version_index_and_result_roll_back_together');
$marker = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_notepress_owner'",
    $posts['rollback']), ARRAY_A);
verify($wpdb->delete($wpdb->postmeta, ['meta_id' => $marker['meta_id']]) === 1, 'remove_only_new_fixture_marker');
$missing = $state();
try {
    verify(is_wp_error(save_work($rollback)) && $state() === $missing, 'durable_authority_without_marker_cannot_reconcile');
} finally {
    verify($wpdb->insert($wpdb->postmeta, $marker) === 1, 'restore_exact_new_fixture_marker');
}
verify($state() === $before, 'marker_probe_fully_restored');
$committed = false;
$lost = static function ($query) use (&$committed) {
    if ($query === 'COMMIT') {
        $committed = true;
    } elseif ($committed && str_starts_with($query, 'SELECT * FROM ' . \NotePress\Storage\table())) {
        throw new \RuntimeException('TESTONLY lost reconciliation confirmation');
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
$before = $state();
verify(!is_wp_error($recovered) && save_work($rollback) === $recovered && $state() === $before,
    'unknown_commit_recovers_original_alignment_without_replacement_or_replay');
$checks['rollback_missing_marker_and_unknown_commit_preserve_atomic_exact_alignment'] = true;

verify(!is_wp_error(save_work($adopt_for($posts['legacy'], 'align-kill-adopt'))), 'disconnect_fixture_adopted');
$late_native($posts['legacy'], 'disconnect');
$disconnect = $reconcile_for($posts['legacy'], 'align-disconnect');
$original = $wpdb;
$connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
$killed = 0;
$kill = static function ($query) use ($original, $connection, &$killed) {
    global $wpdb;
    if (!$killed && str_starts_with($query, 'INSERT INTO ' . tables()['versions'])) {
        $killed = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        verify($killed > 0 && $killed !== $connection && $original->query('KILL CONNECTION ' . $killed) !== false,
            'kill_only_dedicated_reconciliation_connection');
    }
    return $query;
};
$before = $state();
add_filter('query', $kill);
try {
    verify(is_wp_error(save_work($disconnect)), 'disconnected_reconciliation_refuses');
} finally {
    remove_filter('query', $kill);
}
verify($killed > 0 && $state() === $before, 'disconnect_cannot_commit_partial_alignment');
$checks['real_dedicated_connection_loss_leaves_no_partial_alignment'] = true;

$request = $reconcile_for($posts['legacy'], 'align-late');
$committed = false;
$changed = false;
$late = static function ($query) use (&$committed, &$changed, $original, $posts) {
    if ($query === 'COMMIT') {
        $committed = true;
    } elseif ($committed && !$changed && str_starts_with($query, 'SELECT * FROM ' . \NotePress\Storage\table())) {
        $changed = true;
        verify($original->update($original->posts, ['post_content' => 'TESTONLY later native state after alignment'],
            ['ID' => $posts['legacy']]) === 1, 'actual_native_change_after_alignment_commit');
        clean_post_cache($posts['legacy']);
    }
    return $query;
};
add_filter('query', $late);
try {
    $late_result = save_work($request);
} finally {
    remove_filter('query', $late);
}
verify($changed && is_wp_error($late_result) && $late_result->get_error_code() === 'notepress_reconciliation_current_changed' &&
    $late_result->get_error_data()['outcome'] === 'committed' &&
    read_operation($site, $posts['legacy'], $request['operation_id'], request_hash($request)) ===
        $late_result->get_error_data()['operation'] &&
    read_work($site, $posts['legacy'])['comparison'] === 'changed',
    'late_native_change_preserves_committed_history_without_current_alignment_claim');
$checks['post_commit_divergence_is_known_committed_and_requires_fresh_reconciliation'] = true;

verify(!is_wp_error(save_work($adopt_for($posts['concurrent'], 'align-parallel-adopt'))), 'parallel_fixture_adopted');
$late_native($posts['concurrent'], 'parallel');
$parallel = $reconcile_for($posts['concurrent'], 'align-parallel-first');
$stale = $parallel;
$stale['operation_id'] = $run . '-align-parallel-stale';
$children = [];
foreach ([[$parallel, true], [$stale, false]] as [$job, $hold]) {
    $process = proc_open([PHP_BINARY, __DIR__ . '/paired-work.php', 'worker'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'parallel_alignment_worker_started');
    fwrite($pipes[0], wp_json_encode(['run' => $run, 'request' => $job, 'hold' => $hold]));
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], 15);
    if ($hold) {
        verify(trim(fgets($pipes[1])) === 'READY', 'first_alignment_holds_parent_and_authority_lock');
    }
    $children[] = [$process, $pipes];
}
$results = [];
foreach ($children as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0 && $stderr === '', 'alignment_worker_clean_exit');
    $results[] = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
}
verify($results[1]['started'] < $results[0]['finished'] && $results[0]['started'] < $results[1]['finished'] &&
    ($results[0]['result']['schema'] ?? null) === 'np-reconciliation-result-v1' &&
    ($results[1]['result']['error'] ?? null) === 'notepress_internal_revision_conflict' &&
    (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . tables()['versions'] . ' WHERE post_id=' . $posts['concurrent']) === 2,
    'overlapping_alignment_intents_accept_only_one_existing_revision');
$checks['real_competing_reconciliations_serialize_and_reject_stale_revision'] = true;

echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'actor' => $actors['owner'], 'actors' => $actors, 'posts' => $posts, 'images' => $images, 'term' => $term_id,
    'original' => $aligned, 'checks' => $checks,
    'limits' => 'Internal explicit complete-work reconciliation and historical result reads only; no author UI confirmation, external writer/preview, HTTPS/nonce or lifecycle acceptance.']) . "\n";
