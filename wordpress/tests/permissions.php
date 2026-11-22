<?php

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work, read_operation, request_hash, tables};

if (($argv[1] ?? '') === 'permission-meta-key') {
    $key = wp_get_current_user()->cap_key;
    $meta_id = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id=%d AND meta_key=%s", $actors['owner'], $key));
    verify($meta_id > 0, 'owned_original_capability_key');
    $request = $request_for($posts['rollback'], 'exact-capability-key');
    $before = $state();
    foreach ([strtoupper($key), $key . ' '] as $variant) {
        verify($variant !== $key &&
            $wpdb->update($wpdb->usermeta, ['meta_key' => $variant], ['umeta_id' => $meta_id]) === 1,
            'only_new_owned_key_renamed');
        try {
            clean_user_cache($actors['owner']);
            verify(!user_can($actors['owner'], 'edit_posts') && current_user_can('edit_posts'),
                'fresh_core_exact_key_lookup_disagrees_with_old_cached_author');
            refusal(save_work($request), 'permission_authority_unavailable');
            verify($state() === $before, 'variant_key_cannot_create_any_business_record');
        } finally {
            verify($wpdb->update($wpdb->usermeta, ['meta_key' => $key], ['umeta_id' => $meta_id]) === 1,
                'same_owned_capability_row_key_restored');
            clean_user_cache($actors['owner']);
            verify(user_can($actors['owner'], 'edit_posts'), 'canonical_authority_restored');
        }
    }
    $request['operation_id'] .= '-valid';
    verify(!is_wp_error(save_work($request)), 'new_explicit_operation_with_canonical_key_succeeds');
    echo wp_json_encode(['TESTONLY' => true, 'status' => 'passed', 'run' => $run,
        'site' => $site, 'actor' => $actors['owner'], 'posts' => $posts, 'images' => $images,
        'checks' => ['case_and_trailing_space_capability_key_variants_refuse_and_canonical_key_succeeds']]) . "\n";
    return;
}

if (($argv[1] ?? '') === 'permissions-context') {
    $user = wp_get_current_user();
    $roles = wp_roles();
    $name = 'TESTONLY_unpersisted_role';
    verify(!isset($roles->roles[$name]), 'no_persisted_test_role');
    $user->add_cap($name);
    $roles->role_names[$name] = 'TESTONLY runtime role';
    $roles->role_objects[$name] = new \WP_Role($name, []);
    $user->get_role_caps();
    $request = $request_for($posts['rollback'], 'unpersisted-role');
    $before = $state();
    try {
        refusal(save_work($request), 'permission_authority_changed');
        verify($state() === $before, 'used_unpersisted_role_never_writes');
    } finally {
        unset($roles->role_names[$name], $roles->role_objects[$name]);
        $user->remove_cap($name);
    }
    verify(!is_wp_error(save_work($request)), 'explicit_new_call_with_valid_core_context_succeeds');
    echo wp_json_encode(['TESTONLY' => true, 'status' => 'passed', 'run' => $run,
        'site' => $site, 'actor' => $actors['owner'], 'posts' => $posts, 'images' => $images,
        'checks' => ['used_runtime_role_without_persisted_definition_refuses_and_valid_context_still_works']]) . "\n";
    return;
}

$checks = [];
$refresh = static function () use ($actors) {
    clean_user_cache($actors['owner']);
    wp_set_current_user(0);
    wp_set_current_user($actors['owner']);
};
$restore = static function () use ($actors, $refresh) {
    $user = new \WP_User($actors['owner']);
    $user->remove_cap('edit_posts');
    $user->set_role('author');
    $refresh();
};
$request = $request_for($posts['rollback'], 'permission-adopt');
$before = $state();
$revoker = new \WP_User($actors['owner']);
$revoker->set_role('subscriber');
verify(!user_can($actors['owner'], 'edit_posts') && current_user_can('edit_posts'), 'actual_stale_user_role');
try {
    refusal(save_work($request), 'permission_authority_changed');
    verify($state() === $before, 'revoked_role_no_business_write');
} finally {
    $restore();
}
$checks[] = 'core_role_revocation_refuses_stale_request_without_business_writes';

$revoker = new \WP_User($actors['owner']);
$revoker->add_cap('edit_posts', false);
verify(!user_can($actors['owner'], 'edit_posts') && current_user_can('edit_posts'), 'actual_stale_direct_false');
try {
    refusal(save_work($request), 'permission_authority_changed');
    $refresh();
    refusal(save_work($request), 'binding_forbidden', 403);
    verify($state() === $before, 'direct_false_does_not_regain_role_capability');
} finally {
    $restore();
}
$checks[] = 'personal_false_override_remains_denied_before_and_after_fresh_identity';

$role_name = $run . '-role';
verify(add_role($role_name, 'TESTONLY ' . $run, get_role('author')->capabilities) !== null, 'new_private_synthetic_role');
$switch_role = static function ($callback) {
    global $wp_roles;
    $previous = $wp_roles;
    try {
        $wp_roles = new \WP_Roles();
        $callback();
    } finally {
        $wp_roles = $previous;
    }
};
$user = new \WP_User($actors['owner']);
$user->set_role($role_name);
$refresh();
try {
    $switch_role(static function () use ($role_name) {
        get_role($role_name)->remove_cap('edit_posts');
    });
    verify(current_user_can('edit_posts'), 'old_role_definition_cached');
    refusal(save_work($request), 'permission_authority_changed');
    $switch_role(static function () use ($role_name) {
        get_role($role_name)->add_cap('edit_posts');
    });
    get_role($role_name)->remove_cap('edit_posts');
    verify(current_user_can('edit_posts') && !user_can($actors['owner'], 'edit_posts'),
        'core_role_object_updated_but_current_allcaps_stale');
    refusal(save_work($request), 'permission_authority_changed');
    verify($state() === $before, 'both_role_definition_paths_do_not_write');
} finally {
    $switch_role(static function () use ($role_name) {
        get_role($role_name)->add_cap('edit_posts');
    });
    $GLOBALS['wp_roles'] = new \WP_Roles();
    $restore();
}
$checks[] = 'persisted_role_drift_and_core_allcaps_drift_both_refuse';

$user = wp_get_current_user();
$original_key = $user->cap_key;
$user->cap_key .= '-TESTONLY-wrong';
try {
    refusal(save_work($request), 'permission_context_unsupported', 503);
} finally {
    $user->cap_key = $original_key;
}
$GLOBALS['wp_user_roles'] = wp_roles()->roles;
try {
    refusal(save_work($request), 'permission_context_unsupported', 503);
} finally {
    $GLOBALS['wp_user_roles'] = null;
}
$role = get_role('author');
$original_caps = $role->capabilities;
$role->capabilities['TESTONLY_unpersisted'] = true;
try {
    refusal(save_work($request), 'permission_authority_changed');
} finally {
    $role->capabilities = $original_caps;
}
$duplicate = add_user_meta($actors['owner'], $original_key, $user->caps);
verify(is_int($duplicate) && $duplicate > 0, 'owned_duplicate_capability_row');
try {
    refusal(save_work($request), 'permission_authority_unavailable');
} finally {
    verify(delete_metadata_by_mid('user', $duplicate), 'only_owned_duplicate_removed');
    $refresh();
}
verify($state() === $before, 'unsupported_and_ambiguous_authority_do_not_write');
$checks[] = 'wrong_key_runtime_roles_object_drift_and_duplicate_authority_refuse';

$accepted = save_work($request);
verify(!is_wp_error($accepted), 'fresh_authority_adoption_succeeds');
$after = $state();
verify(save_work($request) === $accepted && $state() === $after, 'exact_historical_replay_has_no_new_write');
$revoker = new \WP_User($actors['owner']);
$revoker->set_role('subscriber');
try {
    refusal(save_work($request), 'permission_authority_changed');
    verify($state() === $after, 'stale_authority_cannot_replay_completed_operation');
} finally {
    $restore();
}
$checks[] = 'fresh_authority_succeeds_and_historical_replay_still_requires_current_authority';

$triggered = false;
$table = \NotePress\Storage\table();
$late = static function ($query) use (&$triggered, $table, $actors) {
    if (!$triggered && str_starts_with($query, "UPDATE $table SET state='complete'")) {
        $triggered = true;
        (new \WP_User($actors['owner']))->set_role('subscriber');
    }
    return $query;
};
$late_request = $request_for($posts['legacy'], 'permission-late');
$before = $state();
$raw_caps = get_user_meta($actors['owner'], wp_get_current_user()->cap_key, true);
add_filter('query', $late);
try {
    refusal(save_work($late_request), 'permission_authority_changed');
} finally {
    remove_filter('query', $late);
    $refresh();
}
verify($triggered && get_user_meta($actors['owner'], wp_get_current_user()->cap_key, true) === $raw_caps &&
    current_user_can('edit_posts') && $state() === $before, 'late_permission_and_business_rollback');
$checks[] = 'same_transaction_permission_change_before_commit_rolls_back_complete_work';

$legacy = \NotePress\Storage\read_work($site, $posts['legacy']);
verify(!is_wp_error($legacy), 'legacy_current_observation');
$legacy_request = ['action' => 'save-internal-work', 'site' => $site, 'actor' => $actors['owner'],
    'post' => $posts['legacy'], 'operation_id' => $run . '-permission-legacy',
    'expected_revision' => 0, 'base' => $legacy['base'],
    'snapshot' => ['markdown' => 'TESTONLY legacy', 'title' => 'TESTONLY', 'excerpt' => '', 'media' => [], 'terms' => []]];
$before = $state();
(new \WP_User($actors['owner']))->set_role('subscriber');
try {
    refusal(\NotePress\Storage\save_work($legacy_request), 'permission_authority_changed');
    verify($state() === $before, 'legacy_stale_authority_no_write');
} finally {
    $restore();
}
$legacy_result = \NotePress\Storage\save_work($legacy_request);
verify(!is_wp_error($legacy_result), 'legacy_fresh_authority_succeeds');
$checks[] = 'legacy_writer_uses_shared_current_authority_without_losing_valid_compatibility';

$publication_adopt = $request_for($post_id, 'permission-publication-adopt');
$native = \NotePress\Snapshot\read_native_state($site, $post_id);
$publication_adopt['content']['terms']['category'] = array_values(array_map(
    static fn($term) => $term->term_id,
    array_filter($native['snapshot']->terms, static fn($term) => $term->taxonomy === 'category')));
$publication_adopt['expected_content_digest'] =
    \NotePress\Content\prepare($site, $post_id, $publication_adopt['content'])['content_digest'];
verify(!is_wp_error(save_work($publication_adopt)), 'publication_permission_fixture_adopted');
$publish_for = static function ($suffix, $qualified) use ($site, $post_id, $run) {
    $current = read_work($site, $post_id);
    verify(!is_wp_error($current), 'publication_current_permission_input');
    $request = ['schema' => 'np-work-request-v1', 'action' => 'publish-work', 'site' => $site,
        'actor' => get_current_user_id(), 'post' => $post_id, 'operation_id' => $run . '-' . $suffix,
        'expected_epoch' => $current['authority']['writer_epoch'], 'expected_revision' => $current['work']['revision'],
        'expected_content_digest' => $current['work']['content_digest'], 'base' => $current['current']['fingerprint'],
        'content' => null];
    if ($qualified) {
        $preview = \NotePress\Preview\issue(['schema' => 'np-preview-request-v1', 'site' => $site,
            'actor' => get_current_user_id(), 'post' => $post_id, 'writer_epoch' => $request['expected_epoch'],
            'revision' => $request['expected_revision'], 'work_operation' => $current['work']['operation_id'],
            'base' => $request['base'], 'content_digest' => $request['expected_content_digest']]);
        verify(!is_wp_error($preview), 'permission_qualified_preview');
        $request['schema'] = 'np-qualified-publication-request-v1';
        $request['preview_receipt'] = $preview['receipt'];
    }
    return $request;
};
$publish = $publish_for('permission-publish', false);
$before = $state();
(new \WP_User($actors['owner']))->add_cap('publish_posts', false);
try {
    refusal(save_work($publish), 'permission_authority_changed');
    $refresh();
    refusal(save_work($publish), 'publication_forbidden', 403);
    verify($state() === $before, 'publication_capability_remains_required');
} finally {
    (new \WP_User($actors['owner']))->remove_cap('publish_posts');
    $restore();
}
$published = save_work($publish);
verify(!is_wp_error($published) && $published['schema'] === 'np-publication-result-v1' &&
    read_work($site, $post_id)['public_source']['current'], 'fresh_internal_publication_succeeds');
$qualified = $publish_for('permission-qualified', true);
$publication_state = static function () use ($state, $wpdb, $post_id) {
    return hash('sha256', serialize([$state(), $wpdb->get_results(
        'SELECT * FROM ' . \NotePress\Preview\tickets_table() . ' WHERE post_id=' . $post_id . ' ORDER BY ticket_id', ARRAY_A)]));
};
$before = $publication_state();
$triggered = false;
$late_publish = static function ($query) use (&$triggered, $table, $actors) {
    if (!$triggered && str_starts_with($query, "UPDATE $table SET state='complete'")) {
        $triggered = true;
        (new \WP_User($actors['owner']))->add_cap('publish_posts', false);
    }
    return $query;
};
add_filter('query', $late_publish);
try {
    refusal(save_work($qualified), 'permission_authority_changed');
} finally {
    remove_filter('query', $late_publish);
    $refresh();
}
verify($triggered && current_user_can('publish_posts') && $publication_state() === $before,
    'qualified_article_version_ticket_and_permission_change_all_rollback');
$qualified_result = save_work($qualified);
verify(!is_wp_error($qualified_result) && $qualified_result['schema'] === 'np-qualified-publication-result-v1' &&
    read_operation($site, $post_id, $qualified['operation_id'], request_hash($qualified)) === $qualified_result,
    'fresh_qualified_publication_and_exact_result');
$checks[] = 'both_real_publishers_require_current_permissions_and_qualified_late_change_rolls_back_ticket';

$parallel = $request_for($posts['concurrent'], 'permission-parallel');
$target = $parallel['post'];
$public_row = static fn() => $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $target), ARRAY_A);
$native_before = $public_row();
$work_rows = static function () use ($wpdb, $target, $public_row) {
    $rows = [$public_row(), $wpdb->get_results("SELECT * FROM {$wpdb->postmeta} WHERE post_id=$target ORDER BY meta_id", ARRAY_A)];
    foreach (tables() + ['tickets' => \NotePress\Preview\tickets_table()] as $table) {
        $rows[] = $wpdb->get_results("SELECT * FROM $table WHERE post_id=$target", ARRAY_A);
        verify($wpdb->last_error === '', 'read_concurrent_business_rows');
    }
    return $rows;
};
$work_before = $work_rows();
$current_user = wp_get_current_user();
$authority_rows = static fn() => $wpdb->get_results($wpdb->prepare(
    "SELECT umeta_id,meta_key,meta_value FROM {$wpdb->usermeta} WHERE user_id=%d AND meta_key IN (%s,%s)
        ORDER BY umeta_id", $current_user->ID, $current_user->cap_key, $wpdb->prefix . 'user_level'), ARRAY_A);
$role_before = $authority_rows();
$writer_pipes = [];
$writer = proc_open([PHP_BINARY, __DIR__ . '/paired-work.php', 'worker'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $writer_pipes);
verify(is_resource($writer), 'real_permission_writer_process');
fwrite($writer_pipes[0], wp_json_encode(['run' => $run, 'request' => $parallel, 'hold' => true,
    'permission_barrier' => true]) . "\n");
stream_set_timeout($writer_pipes[1], 15);
verify(trim(fgets($writer_pipes[1])) === 'READY', 'writer_holds_current_authority_before_target_version');
$revoker_pipes = [];
$revoker_process = proc_open([PHP_BINARY, __DIR__ . '/paired-work.php', 'permission-worker'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $revoker_pipes);
verify(is_resource($revoker_process), 'real_core_permission_revoker_process');
fwrite($revoker_pipes[0], wp_json_encode(['actor' => $actors['owner'], 'run' => $run]));
fclose($revoker_pipes[0]);
stream_set_timeout($revoker_pipes[1], 15);
$ready = trim(fgets($revoker_pipes[1]));
verify(preg_match('/^READY ([1-9][0-9]*)$/D', $ready, $matches) === 1, 'revoker_own_connection_identity');
$readable = [$revoker_pipes[1]];
$writable = null;
$exceptional = null;
verify(stream_select($readable, $writable, $exceptional, 0, 200000) === 0, 'revoker_still_waiting_while_writer_holds_authority');
$waiting = $wpdb->get_row($wpdb->prepare(
    'SELECT COMMAND,STATE FROM information_schema.PROCESSLIST WHERE ID=%d', (int) $matches[1]), ARRAY_A);
verify($waiting && $waiting['COMMAND'] === 'Query' && strcasecmp((string) $waiting['STATE'], 'updating') === 0 &&
    $authority_rows() === $role_before,
    'actual_database_update_wait_and_old_persisted_authority_observed');
fwrite($writer_pipes[0], "CONTINUE\n");
fclose($writer_pipes[0]);
$outputs = [];
foreach ([[$writer, $writer_pipes], [$revoker_process, $revoker_pipes]] as $index => [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0, 'permission_parallel_worker_exit');
    $outputs[] = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    if ($stderr !== '') {
        fwrite(STDERR, $stderr);
    }
    verify($stderr === '', 'unexpected_permission_worker_error_' . $index);
}
$role_after = $authority_rows();
$result = $outputs[0]['result'];
$revocation = $outputs[1];
verify($revocation['capability_errno'] === 0 && $revocation['roles'] === ['subscriber'] && !$revocation['can_edit'] &&
    array_column($role_after, 'meta_value', 'meta_key') === [
        $current_user->cap_key => maybe_serialize(['subscriber' => true]), $wpdb->prefix . 'user_level' => '0',
    ], 'core_revocation_persisted_both_capabilities_and_user_level');
verify($public_row() === $native_before, 'parallel_work_preserves_public_post');
$refused = ($result['error'] ?? null) === 'notepress_internal_permission_authority_busy';
if ($refused) {
    verify($work_rows() === $work_before, 'contention_rolled_back_version_owner_references_ticket_and_native_row');
} else {
    verify(($result['schema'] ?? null) === 'np-work-result-v1' && $result['post'] === $target && $result['revision'] === 1,
        'parallel_work_committed_on_same_post_before_core_revocation');
}
$committed = $state();
try {
    $refresh();
    verify(wp_get_current_user()->roles === ['subscriber'] && !current_user_can('edit_posts') &&
        get_user_meta($actors['owner'], wp_get_current_user()->cap_key, true) === ['subscriber' => true],
        'revoked_authority_observed_in_fresh_core_role');
    refusal(save_work($parallel), 'binding_forbidden', 403);
    refusal(read_operation($site, $target, $parallel['operation_id'], request_hash($parallel)), 'binding_forbidden', 403);
    verify($state() === $committed && $public_row() === $native_before, 'revoked_original_request_preserves_committed_state');
} finally {
    $restore();
}
$work = read_work($site, $target);
$receipt = read_operation($site, $target, $parallel['operation_id'], request_hash($parallel));
if ($refused) {
    verify(!is_wp_error($work) && $work['authority']['state'] === 'unmanaged' && $work['work'] === null &&
        !is_wp_error($receipt) && $receipt['schema'] === 'np-operation-refusal-v1' &&
        $receipt['outcome'] === 'not-committed' && $receipt['reason'] === 'permission_authority_busy' &&
        $receipt['request_hash'] === request_hash($parallel), 'stored_refusal_and_no_work_after_contention');
} else {
    verify(!is_wp_error($work) && $work['authority']['state'] === 'active' &&
        $work['work']['revision'] === $result['revision'] && $work['work']['operation_id'] === $parallel['operation_id'] &&
        $work['work']['content_digest'] === $result['content_digest'] && $receipt === $result,
        'original_receipt_matches_durable_work_and_operation');
}
verify($state() === $committed, 'original_result_readback_has_no_writes');
$checks[] = 'core_revocation_waits_for_locked_authority_and_persisted_revocation_refuses_original_request_and_lookup';

echo wp_json_encode(['TESTONLY' => true, 'status' => 'passed', 'run' => $run,
    'site' => $site, 'actor' => $actors['owner'], 'posts' => $posts, 'images' => $images,
    'synthetic_role' => $role_name, 'checks' => $checks, 'concurrent_revocation' => [
        'core' => $revocation, 'authority_before' => $role_before, 'authority_after' => $role_after,
        'writer' => ['post' => $target, 'operation' => $parallel['operation_id'],
            'revision' => $result['revision'] ?? null, 'error' => $result['error'] ?? null, 'receipt_schema' => $receipt['schema']],
        'revoked_request_and_lookup_status' => 403, 'public_unchanged' => true,
    ]]) . "\n";
