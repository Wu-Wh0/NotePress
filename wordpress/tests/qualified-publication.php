<?php

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work, read_operation, request_hash, tables};
use function NotePress\Preview\{issue, key, sign, tickets_table};

$checks = [];
$adopt_for = static function ($selected, $suffix) use ($request_for, $site) {
    $request = $request_for($selected, $suffix);
    $native = \NotePress\Snapshot\read_native_state($site, $selected);
    $request['content']['terms']['category'] = array_values(array_map(static fn($term) => $term->term_id,
        array_filter($native['snapshot']->terms, static fn($term) => $term->taxonomy === 'category')));
    $request['expected_content_digest'] = \NotePress\Content\prepare($site, $selected, $request['content'])['content_digest'];
    verify(!is_wp_error(save_work($request)), 'adopt_qualified_publication_fixture');
};
$qualified_for = static function ($selected, $suffix) use ($site, $run) {
    $current = read_work($site, $selected);
    verify(!is_wp_error($current), 'qualified_current_work');
    $binding = ['schema' => 'np-preview-request-v1', 'site' => $site, 'actor' => get_current_user_id(),
        'post' => $selected, 'writer_epoch' => $current['authority']['writer_epoch'],
        'revision' => $current['work']['revision'], 'work_operation' => $current['work']['operation_id'],
        'base' => $current['current']['fingerprint'], 'content_digest' => $current['work']['content_digest']];
    $preview = issue($binding);
    verify(!is_wp_error($preview), 'fresh_qualified_preview');
    return [['schema' => 'np-qualified-publication-request-v1', 'action' => 'publish-work',
        'site' => $site, 'actor' => get_current_user_id(), 'post' => $selected,
        'operation_id' => $run . '-' . $suffix, 'expected_epoch' => $binding['writer_epoch'],
        'expected_revision' => $binding['revision'], 'expected_content_digest' => $binding['content_digest'],
        'base' => $binding['base'], 'content' => null, 'preview_receipt' => $preview['receipt']], $preview];
};
$base_state = $state;
$publication_state = static function () use ($base_state, $posts, $wpdb) {
    $ids = implode(',', array_values($posts));
    return hash('sha256', serialize([$base_state(),
        $wpdb->get_results('SELECT * FROM ' . tickets_table() . " WHERE post_id IN ($ids) ORDER BY ticket_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->options} WHERE option_name IN ('cron','fresh_site') ORDER BY option_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_taxonomy} ORDER BY term_taxonomy_id", ARRAY_A)]));
};
foreach (['primary', 'rollback', 'concurrent', 'legacy'] as $label) {
    $adopt_for($posts[$label], 'qualified-adopt-' . $label);
}
[$first, $first_preview] = $qualified_for($post_id, 'qualified-first');
$published = save_work($first);
verify(!is_wp_error($published) && $published['schema'] === 'np-qualified-publication-result-v1' &&
    $published['post'] === $post_id && $published['status'] === 'publish' &&
    $published['preview_ticket'] === $first_preview['claims']['ticket_id'] &&
    $published['preview_receipt_hash'] === hash('sha256', $first['preview_receipt']) &&
    get_post($post_id)->post_content === $first_preview['html'], 'real_first_qualified_publication_exact_body');
$current = read_work($site, $post_id);
verify($current['public_source']['current'] && $current['public_source']['operation'] === $published,
    'qualified_publication_establishes_current_source');
[$second] = $qualified_for($post_id, 'qualified-update');
$updated = save_work($second);
verify(!is_wp_error($updated) && $updated['post'] === $post_id &&
    $updated['revision'] === $published['revision'] + 1 &&
    read_operation($site, $post_id, $first['operation_id'], request_hash($first)) === $published &&
    save_work($first) === $published &&
    (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . tickets_table() . ' WHERE post_id=' . $post_id) === 2,
    'same_id_update_and_exact_historical_replay_do_not_consume_again');
$checks['real_first_update_source_and_exact_original_operation_ticket_binding'] = true;

[$pending, $pending_preview] = $qualified_for($post_id, 'qualified-refusals');
$before = $publication_state();
$bad = $pending;
$bad['preview_receipt'] = 'np-preview-v1.e30.' . str_repeat('0', 64);
refusal(save_work($bad), 'preview_invalid', 422);
$bad = $pending;
$bad['unexpected'] = true;
refusal(save_work($bad), 'invalid_request', 422);
$bad = $second;
$bad['preview_receipt'] = $pending['preview_receipt'];
verify(is_wp_error(save_work($bad)), 'same_operation_cannot_replace_original_receipt');
$claims = $pending_preview['claims'];
$claims['ticket_id'] = $published['preview_ticket'];
$bad = $pending;
$bad['preview_receipt'] = sign(array_reverse($claims, true), key()['value']);
refusal(save_work($bad), 'preview_ticket_used');
$deny = static function ($caps) {
    $caps['publish_posts'] = false;
    return $caps;
};
add_filter('user_has_cap', $deny);
verify(is_wp_error(save_work($pending)), 'current_publication_permission_required');
remove_filter('user_has_cap', $deny);
verify($publication_state() === $before, 'invalid_used_and_changed_intents_leave_no_effects');
$checks['invalid_stale_permission_and_same_ticket_with_different_signed_representation_refuse_before_writes'] = true;

[$rollback] = $qualified_for($posts['rollback'], 'qualified-rollback');
$before = $publication_state();
$veto = static fn($empty, $postarr) => (int) ($postarr['ID'] ?? 0) === $posts['rollback'] ? true : $empty;
add_filter('wp_insert_post_empty_content', $veto, 5, 2);
try {
    verify(is_wp_error(save_work($rollback)), 'core_veto_after_consumption_refuses');
} finally {
    remove_filter('wp_insert_post_empty_content', $veto, 5);
}
verify($publication_state() === $before &&
    get_post($posts['rollback'])->post_status === 'draft', 'veto_rolls_back_ticket_and_every_sql_participant');
$retried = save_work($rollback);
verify(!is_wp_error($retried) && $retried['schema'] === 'np-qualified-publication-result-v1',
    'known_rollback_retries_same_original_request_once');
$checks['core_veto_rolls_back_ticket_article_versions_index_pointer_and_result_then_original_retry_succeeds'] = true;

[$expiring, $expiring_preview] = $qualified_for($posts['rollback'], 'qualified-expiry');
$claims = $expiring_preview['claims'];
$claims['issued_at'] = time() - 297;
$claims['expires_at'] = $claims['issued_at'] + 300;
$expiring['preview_receipt'] = sign($claims, key()['value']);
$before = $publication_state();
$delay = static function ($selected) use ($posts) {
    if ($selected === $posts['rollback']) {
        usleep(3100000);
    }
};
add_action('wp_after_insert_post', $delay, 20, 1);
try {
    refusal(save_work($expiring), 'preview_expired');
} finally {
    remove_action('wp_after_insert_post', $delay, 20);
}
verify($publication_state() === $before, 'expiry_before_application_commit_check_rolls_back_consumption');
$checks['expiry_at_final_application_check_before_commit_refuses_and_rolls_back'] = true;

[$unknown, $unknown_preview] = $qualified_for($posts['rollback'], 'qualified-unknown');
$claims = $unknown_preview['claims'];
$claims['issued_at'] = time() - 295;
$claims['expires_at'] = $claims['issued_at'] + 300;
$unknown['preview_receipt'] = sign($claims, key()['value']);
$committed = false;
$lost = static function ($query) use (&$committed) {
    if ($query === 'COMMIT') {
        $committed = true;
    } elseif ($committed && str_starts_with($query, 'SELECT * FROM ' . \NotePress\Storage\table())) {
        return 'TESTONLY invalid postcommit confirmation';
    }
    return $query;
};
add_filter('query', $lost);
$uncertain = save_work($unknown);
remove_filter('query', $lost);
verify($committed && is_wp_error($uncertain) && $uncertain->get_error_data()['outcome'] === 'unknown',
    'real_commit_with_lost_result_confirmation_is_unknown');
verify(!is_wp_error(\NotePress\Preview\install_key()), 'key_rotation_after_unknown_commit');
usleep(5100000);
$recovered = read_operation($site, $posts['rollback'], $unknown['operation_id'], request_hash($unknown));
verify(!is_wp_error($recovered) && $recovered['schema'] === 'np-qualified-publication-result-v1' &&
    time() >= $claims['expires_at'], 'exact_original_result_after_rotation_and_expiry');
$before = $publication_state();
verify(save_work($unknown) === $recovered && $publication_state() === $before,
    'completed_replay_never_reauthorizes_or_consumes_again_after_expiry');
$checks['lost_commit_confirmation_recovers_exact_result_after_key_rotation_and_expiry_without_replay'] = true;

[$killed] = $qualified_for($posts['rollback'], 'qualified-disconnect');
$before = $publication_state();
$kill = static function ($query) use ($wpdb) {
    if (str_starts_with($query, 'INSERT INTO ' . tickets_table())) {
        $connection = $GLOBALS['wpdb']->get_var('SELECT CONNECTION_ID()');
        verify($wpdb->query('KILL CONNECTION ' . (int) $connection) !== false, 'kill_only_dedicated_qualified_connection');
    }
    return $query;
};
add_filter('query', $kill);
try {
    verify(is_wp_error(save_work($killed)), 'dedicated_connection_loss_refuses_qualified_write');
} finally {
    remove_filter('query', $kill);
}
verify($publication_state() === $before, 'connection_cannot_reconnect_and_commit_partial_ticket_or_article');
$checks['killed_dedicated_connection_cannot_commit_partial_ticket_or_publication'] = true;

[$legacy] = $qualified_for($posts['rollback'], 'qualified-legacy-compatible');
unset($legacy['preview_receipt']);
$legacy['schema'] = 'np-work-request-v1';
$ticket_count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . tickets_table());
$legacy_result = save_work($legacy);
verify(!is_wp_error($legacy_result) && $legacy_result['schema'] === 'np-publication-result-v1' &&
    read_work($site, $posts['rollback'])['public_source']['operation'] === $legacy_result &&
    read_operation($site, $posts['rollback'], $unknown['operation_id'], request_hash($unknown)) === $recovered &&
    (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . tickets_table()) === $ticket_count,
    'unqualified_internal_publication_preserves_old_schema_without_consuming_ticket');
$checks['legacy_internal_publication_and_qualified_history_remain_compatible'] = true;

[$race_request] = $qualified_for($posts['concurrent'], 'qualified-race-one');
$other_request = $race_request;
$other_request['operation_id'] = $run . '-qualified-race-two';
$jobs = [];
foreach ([[$race_request, true], [$other_request, false]] as [$request, $hold]) {
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/paired-work.php', 'worker'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'qualified_worker_started');
    fwrite($pipes[0], wp_json_encode(['run' => $run, 'request' => $request, 'hold' => $hold]));
    fclose($pipes[0]);
    if ($hold) {
        verify(trim(fgets($pipes[1])) === 'READY', 'qualified_transaction_holds_parent_key_and_ticket_before_overlap');
    }
    $jobs[] = [$process, $pipes];
}
$results = [];
foreach ($jobs as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0 && $stderr === '', 'qualified_worker_clean_exit');
    $results[] = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
}
verify($results[1]['started'] < $results[0]['finished'] &&
    ($results[0]['result']['schema'] ?? null) === 'np-qualified-publication-result-v1' &&
    ($results[1]['result']['error'] ?? null) === 'notepress_internal_revision_conflict' &&
    (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . tickets_table() . ' WHERE post_id=' . $posts['concurrent']) === 1,
    'overlapping_same_ticket_intents_accept_only_original_publication');
$checks['real_competing_same_ticket_publications_serialize_and_accept_only_one'] = true;

[$locked] = $qualified_for($posts['legacy'], 'qualified-key-lock');
$admin = wp_insert_user(['user_login' => $run . '-keyadmin', 'user_pass' => bin2hex(random_bytes(24)),
    'role' => 'administrator']);
verify(!is_wp_error($admin), 'synthetic_key_rotation_administrator');
$publisher = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/paired-work.php', 'worker'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $publish_pipes);
verify(is_resource($publisher), 'key_lock_publisher_started');
fwrite($publish_pipes[0], wp_json_encode(['run' => $run, 'request' => $locked, 'hold' => true, 'key_wait' => true]));
fclose($publish_pipes[0]);
verify(trim(fgets($publish_pipes[1])) === 'READY', 'publisher_already_holds_real_key_row_lock');
$rotator = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/paired-work.php', 'preview-rotation-worker'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rotate_pipes);
verify(is_resource($rotator), 'key_rotator_started');
fwrite($rotate_pipes[0], wp_json_encode(['run' => $run, 'actor' => (int) $admin]));
fclose($rotate_pipes[0]);
$publisher_output = stream_get_contents($publish_pipes[1]);
$publisher_error = stream_get_contents($publish_pipes[2]);
$rotation_output = stream_get_contents($rotate_pipes[1]);
$rotation_error = stream_get_contents($rotate_pipes[2]);
foreach ([$publish_pipes, $rotate_pipes] as $pipes) {
    fclose($pipes[1]);
    fclose($pipes[2]);
}
verify(proc_close($publisher) === 0 && proc_close($rotator) === 0 &&
    $publisher_error === '' && $rotation_error === '', 'real_key_lock_children_clean_exit');
$publish_observed = json_decode($publisher_output, true, 32, JSON_THROW_ON_ERROR);
$rotate_observed = json_decode($rotation_output, true, 8, JSON_THROW_ON_ERROR);
verify(($publish_observed['result']['schema'] ?? null) === 'np-qualified-publication-result-v1' &&
    $rotate_observed['rotated'] && $rotate_observed['started'] < $publish_observed['finished'] &&
    $rotate_observed['finished'] - $rotate_observed['started'] > 0.5 &&
    read_operation($site, $posts['legacy'], $locked['operation_id'], request_hash($locked)) === $publish_observed['result'],
    'rotation_waits_for_publication_commit_then_historical_result_survives');
$checks['actual_key_rotation_waits_on_same_transaction_key_row_until_publication_completes'] = true;

$before = $publication_state();
$ticket_table = tickets_table();
$saved_receipt = $wpdb->get_var($wpdb->prepare("SELECT receipt FROM $ticket_table WHERE ticket_id=%s", $published['preview_ticket']));
try {
    $wpdb->update($ticket_table, ['receipt' => $saved_receipt . 'x'], ['ticket_id' => $published['preview_ticket']]);
    verify(is_wp_error(read_operation($site, $post_id, $first['operation_id'], request_hash($first))),
        'corrupted_historical_receipt_not_accepted_as_proof');
} finally {
    $wpdb->update($ticket_table, ['receipt' => $saved_receipt], ['ticket_id' => $published['preview_ticket']]);
}
verify($publication_state() === $before, 'historical_corruption_fixture_restored_without_reader_writes');
$checks['committed_ticket_receipt_and_immutable_input_output_chain_are_required_for_historical_recovery'] = true;
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'actor' => $actors['owner'], 'posts' => $posts, 'images' => $images, 'original' => $published,
    'checks' => $checks, 'secret_values_returned_or_saved' => false,
    'limits' => 'Internal qualified publication only; no HTTP writer, viewer enforcement, author UI, HTTPS/nonce or lifecycle acceptance.']) . "\n";
