<?php

namespace NotePress\Tests\PairedWork;

use function NotePress\Preview\{issue, verify as verify_preview, key, sign, rotate_key, install_key};
use function NotePress\PairedWork\{save_work, read_work, tables};

if (($argv[1] ?? '') === 'preview-key-cas') {
    global $wpdb;
    $original = key();
    $variant = str_replace('np-preview-key-v1', 'NP-preview-key-v1', $original['stored']);
    $changed = false;
    $race = static function ($query) use ($wpdb, $variant, &$changed) {
        if (str_starts_with($query, "UPDATE {$wpdb->options} SET option_value=")) {
            remove_filter('query', $GLOBALS['np_preview_race']);
            verify($wpdb->update($wpdb->options, ['option_value' => $variant],
                ['option_name' => \NotePress\Preview\KEY_OPTION]) === 1, 'actual_case_distinct_key_change');
            $changed = true;
        }
        return $query;
    };
    $GLOBALS['np_preview_race'] = $race;
    add_filter('query', $race);
    try {
        refusal(install_key(), 'preview_key_changed');
        verify($changed && $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",
            \NotePress\Preview\KEY_OPTION)) === $variant, 'competing_changed_key_not_overwritten');
    } finally {
        remove_filter('query', $race);
        unset($GLOBALS['np_preview_race']);
        $wpdb->update($wpdb->options, ['option_value' => $original['stored']],
            ['option_name' => \NotePress\Preview\KEY_OPTION]);
    }
    verify(key() === $original && !is_wp_error(install_key()) && key() !== $original,
        'restored_key_can_rotate_normally');
    echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed',
        'run' => 'np-preview-key-cas-' . bin2hex(random_bytes(5)), 'posts' => [], 'images' => [],
        'checks' => ['rotation_compares_exact_stored_bytes_and_refuses_competing_key_without_overwriting' => true],
        'signing_secret_returned_or_saved' => false]) . "\n";
    return;
}

$checks = [];
$request = $request_for($post_id, 'preview-adopt');
$adopted = save_work($request);
verify(!is_wp_error($adopted), 'complete_work_for_preview');
$work = read_work($site, $post_id);
$preview = ['schema' => 'np-preview-request-v1', 'site' => $site, 'actor' => get_current_user_id(),
    'post' => $post_id, 'writer_epoch' => $work['authority']['writer_epoch'],
    'revision' => $work['work']['revision'], 'work_operation' => $work['work']['operation_id'],
    'base' => $work['current']['fingerprint'], 'content_digest' => $work['work']['content_digest']];
$before = $state();
$issued = issue($preview);
verify(!is_wp_error($issued), 'preview_issue_succeeds');
$verified = verify_preview($preview, $issued['receipt']);
verify(!is_wp_error($verified) && $verified['claims'] === $issued['claims'] &&
    $verified['write_authorized'] === false && $issued['write_authorized'] === false, 'exact_receipt_verified');
verify($issued['html'] === $work['work']['content']->html &&
    \NotePress\Storage\encode($issued['formulas']) === \NotePress\Storage\encode($work['work']['content']->formulas) &&
    str_contains($issued['html'], '<math') && count($issued['formulas']) === 1 &&
    $issued['configuration'] === ['schema' => 'np-preview-display-v1', 'scripts' => 'none',
        'navigation' => 'disabled', 'frames' => 'none', 'connections' => 'none',
        'image_urls' => [$work['work']['content']->media[0]->source->url], 'math' => 'mathml', 'assets' => []],
    'filtered_content_formula_and_explicit_image_network_policy');
verify($issued['claims']['expires_at'] - $issued['claims']['issued_at'] === 300 &&
    $issued['claims']['route'] === "/notepress/v1/posts/$post_id/publish" &&
    strlen($issued['claims']['ticket_id']) === 64 && $state() === $before, 'qualified_preview_is_read_only');
$record = key();
verify(key() === $record && !str_contains(\NotePress\Storage\encode($issued), $record['value']['secret']) &&
    !str_contains(\NotePress\Storage\encode($verified), $record['value']['secret']), 'persistent_key_never_returned');
$autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name=%s",
    \NotePress\Preview\KEY_OPTION));
verify(in_array($autoload, ['no', 'off', 'auto-off'], true), 'private_signing_key_not_autoloaded');
$checks['issued_and_verified_exact_filtered_content_with_private_persistent_key_without_business_writes'] = true;

foreach (['site' => 'np-home-sha256:' . str_repeat('0', 64), 'post' => $posts['rollback'],
        'writer_epoch' => 9, 'revision' => 8, 'work_operation' => 'other-operation',
        'base' => 'np-native-state-v1:sha256:' . str_repeat('0', 64),
        'content_digest' => 'np-content-v2:sha256:' . str_repeat('0', 64)] as $field => $value) {
    $wrong = $preview;
    $wrong[$field] = $value;
    verify(is_wp_error(issue($wrong)) && is_wp_error(verify_preview($wrong, $issued['receipt'])),
        'request_binding_' . $field);
}
$wrong = $preview;
$wrong['actor'] = $actors['other'];
refusal(issue($wrong), 'preview_invalid', 422);
$wrong = $preview;
$wrong['revision'] = (string) $wrong['revision'];
refusal(issue($wrong), 'preview_invalid', 422);
$wrong = $preview + ['unexpected' => true];
refusal(issue($wrong), 'preview_invalid', 422);
wp_set_current_user($actors['other']);
refusal(verify_preview($preview, $issued['receipt']), 'preview_invalid', 422);
wp_set_current_user($actors['owner']);
$deny = static function ($caps) {
    $caps['publish_posts'] = false;
    return $caps;
};
add_filter('user_has_cap', $deny);
refusal(issue($preview), 'preview_forbidden', 403);
refusal(verify_preview($preview, $issued['receipt']), 'preview_forbidden', 403);
remove_filter('user_has_cap', $deny);
verify($state() === $before, 'all_identity_permission_request_refusals_read_only');
$checks['identity_object_saved_version_base_content_and_current_publish_permission_are_bound'] = true;

foreach (['garbage', str_repeat('a', 8193), $issued['receipt'] . "\n",
        substr($issued['receipt'], 0, -64) . str_repeat('0', 64),
        str_replace('np-preview-v1.', 'np-preview-v2.', $issued['receipt'])] as $invalid) {
    refusal(verify_preview($preview, $invalid), 'preview_invalid', 422);
}
foreach (['ticket_id' => '', 'schema' => 'unknown', 'key_id' => str_repeat('0', 32),
        'issued_at' => time() + 3600, 'expires_at' => time() - 1] as $field => $value) {
    $claims = $issued['claims'];
    $claims[$field] = $value;
    refusal(verify_preview($preview, sign($claims, $record['value'])), 'preview_invalid', 422);
}
$claims = $issued['claims'];
$claims['issued_at'] = time() - 301;
$claims['expires_at'] = $claims['issued_at'] + 300;
refusal(verify_preview($preview, sign($claims, $record['value'])), 'preview_invalid', 422);
foreach (['html_hash', 'formulas_hash', 'configuration_hash', 'configuration_version', 'render_version', 'route'] as $field) {
    $claims = $issued['claims'];
    $claims[$field] = 'changed';
    refusal(verify_preview($preview, sign($claims, $record['value'])), 'preview_stale');
}
$claims = $issued['claims'] + ['extra' => true];
refusal(verify_preview($preview, sign($claims, $record['value'])), 'preview_invalid', 422);
$payload = explode('.', $issued['receipt'])[1] . '=';
$message = 'np-preview-v1.' . $payload;
refusal(verify_preview($preview, $message . '.' . hash_hmac('sha256', $message,
    hex2bin($record['value']['secret']))), 'preview_invalid', 422);
verify($state() === $before, 'all_encoding_signature_time_configuration_refusals_read_only');
$checks['signature_strict_encoding_claims_expiry_future_and_display_route_bindings_refuse'] = true;

$raw_post = $wpdb->get_row($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A);
$wpdb->update($wpdb->posts, ['post_content' => 'TESTONLY late native preview drift'], ['ID' => $post_id]);
clean_post_cache($post_id);
refusal(issue($preview), 'preview_stale');
refusal(verify_preview($preview, $issued['receipt']), 'preview_stale');
$wpdb->update($wpdb->posts, $raw_post, ['ID' => $post_id]);
clean_post_cache($post_id);
$bytes = file_get_contents($paths[1]);
try {
    file_put_contents($paths[1], $bytes . 'TESTONLY preview media drift');
    verify(is_wp_error(issue($preview)) && is_wp_error(verify_preview($preview, $issued['receipt'])),
        'work_only_media_byte_drift_refuses');
} finally {
    file_put_contents($paths[1], $bytes);
}
$term_name = $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->terms} WHERE term_id=%d", $term_id));
$wpdb->update($wpdb->terms, ['name' => 'TESTONLY changed preview term'], ['term_id' => $term_id]);
verify(is_wp_error(issue($preview)) && is_wp_error(verify_preview($preview, $issued['receipt'])),
    'work_only_term_state_drift_refuses');
$wpdb->update($wpdb->terms, ['name' => $term_name], ['term_id' => $term_id]);
verify(!is_wp_error(verify_preview($preview, $issued['receipt'])) && $state() === $before,
    'restored_fixture_current_state_and_no_preview_writes');
$checks['native_work_media_and_term_drift_invalidate_qualification_without_rebasing'] = true;

refusal(rotate_key(), 'preview_forbidden', 403);
$original_user = get_current_user_id();
$admin = wp_insert_user(['user_login' => $run . '-admin', 'user_pass' => bin2hex(random_bytes(24)),
    'role' => 'administrator']);
verify(!is_wp_error($admin), 'synthetic_rotation_administrator');
wp_set_current_user((int) $admin);
$rotated = rotate_key();
verify(!is_wp_error($rotated) && key()['value']['key_id'] !== $record['value']['key_id'] &&
    !array_key_exists('secret', $rotated), 'explicit_admin_rotation_replaces_key_without_disclosing_secret');
wp_set_current_user($original_user);
refusal(verify_preview($preview, $issued['receipt']), 'preview_invalid', 422);
$fresh = issue($preview);
verify(!is_wp_error($fresh) && !is_wp_error(verify_preview($preview, $fresh['receipt'])), 'fresh_after_rotation');
$old_key = key();
$wpdb->delete($wpdb->options, ['option_name' => \NotePress\Preview\KEY_OPTION]);
refusal(issue($preview), 'preview_key_unavailable', 503);
refusal(verify_preview($preview, $fresh['receipt']), 'preview_key_unavailable', 503);
verify(!$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",
    \NotePress\Preview\KEY_OPTION)), 'missing_key_not_silently_recreated');
verify($wpdb->insert($wpdb->options, ['option_name' => \NotePress\Preview\KEY_OPTION,
    'option_value' => 'TESTONLY corrupted private key', 'autoload' => 'off']) === 1, 'actual_corrupt_key_fixture');
verify(is_wp_error(issue($preview)) && is_wp_error(verify_preview($preview, $fresh['receipt'])),
    'corrupt_key_refuses_without_repair');
$wpdb->update($wpdb->options, ['option_value' => $old_key['stored']], ['option_name' => \NotePress\Preview\KEY_OPTION]);
$activated = install_key();
verify(!is_wp_error($activated), 'normal_activation_rotates_existing_valid_key');
refusal(verify_preview($preview, $fresh['receipt']), 'preview_invalid', 422);
verify($state() === $before, 'rotations_only_change_private_signing_option');
$checks['rotation_revokes_old_receipts_missing_corrupt_keys_never_silently_rebuild'] = true;

$count = 0;
$changed = false;
$race = static function ($query) use (&$count, &$changed, $wpdb) {
    if (str_contains($query, 'SELECT option_value FROM ' . $wpdb->options) &&
        str_contains($query, \NotePress\Preview\KEY_OPTION) && ++$count === 2) {
        $changed = true;
        remove_filter('query', $GLOBALS['np_preview_race']);
        verify(!is_wp_error(install_key()), 'actual_key_rotation_inside_issue_observation');
    }
    return $query;
};
$GLOBALS['np_preview_race'] = $race;
add_filter('query', $race);
refusal(issue($preview), 'preview_key_changed');
remove_filter('query', $race);
unset($GLOBALS['np_preview_race']);
verify($changed && !is_wp_error(issue($preview)) && $state() === $before,
    'key_race_refuses_and_later_fresh_issue_recovers');
$checks['key_change_between_fresh_observations_refuses_without_business_effects'] = true;
$count = 0;
$changed_state = null;
$race = static function ($query) use (&$count, &$changed_state, $request, $run, $state) {
    if (str_starts_with($query, 'SELECT * FROM ' . tables()['articles'] . ' WHERE post_id=') &&
        ++$count === 3) {
        remove_filter('query', $GLOBALS['np_preview_race']);
        $save = $request;
        $current = read_work($request['site'], $request['post']);
        $save['action'] = 'save-work';
        $save['expected_epoch'] = $current['authority']['writer_epoch'];
        $save['expected_revision'] = $current['work']['revision'];
        $save['operation_id'] = $run . '-during-preview';
        verify(!is_wp_error(save_work($save)), 'actual_controlled_work_change_during_issue');
        $changed_state = $state();
    }
    return $query;
};
$GLOBALS['np_preview_race'] = $race;
add_filter('query', $race);
refusal(issue($preview), 'preview_stale');
remove_filter('query', $race);
unset($GLOBALS['np_preview_race']);
verify($changed_state !== null && $state() === $changed_state, 'stale_preview_added_no_effects_after_other_save');
refusal(verify_preview($preview, $issued['receipt']), 'preview_invalid', 422);
$checks['accepted_work_change_during_issue_invalidates_qualification_without_extra_writes'] = true;
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed',
    'run' => $run, 'checks' => $checks, 'posts' => $posts, 'images' => $images,
    'signing_secret_returned_or_saved' => false], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
