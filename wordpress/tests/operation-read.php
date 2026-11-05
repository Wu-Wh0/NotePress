<?php
declare(strict_types=1);

namespace NotePress\Tests\OperationRead;

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || home_url('/') !== 'http://127.0.0.1:18086/') {
    throw new \RuntimeException('TESTONLY loopback database required');
}
function verify($condition, $reason) {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}
$sources = [];
foreach (['notepress.php' => 'NotePress\\read_operation', 'paired-work.php' => 'NotePress\\PairedWork\\read_operation'] as $file => $function) {
    $sources[$file] = hash_file('sha256', dirname(__DIR__) . '/notepress/' . $file);
    verify(hash_file('sha256', (new \ReflectionFunction($function))->getFileName()) === $sources[$file], 'installed_source_' . $file);
}
global $wpdb, $wp_version;
$run = 'np-op-read-' . bin2hex(random_bytes(5));
$owner = (int) getenv('NOTEPRESS_HTTP_ACTOR');
if (!$owner) {
    $owner = wp_insert_user(['user_login' => $run . '-owner', 'user_pass' => bin2hex(random_bytes(24)), 'role' => 'author']);
}
verify(is_int($owner) && $owner > 0 && user_can($owner, 'edit_posts') && !user_can($owner, 'manage_options'), 'ordinary_synthetic_owner');
$other = wp_insert_user(['user_login' => $run . '-other', 'user_pass' => bin2hex(random_bytes(24)), 'role' => 'author']);
verify(is_int($other) && $other > 0, 'new_other_author');
wp_set_current_user($owner);
$site = \NotePress\site_binding()['id'];
$posts = [];
foreach (['primary', 'other', 'foreign', 'legacy'] as $label) {
    $post = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft',
        'post_author' => $label === 'foreign' ? $other : $owner,
        'post_title' => 'TESTONLY ' . $run . '-' . $label, 'post_content' => 'TESTONLY native body'], true);
    verify(is_int($post) && $post > 0, 'new_selected_post');
    verify(add_post_meta($post, '_notepress_test_run', $run, true) !== false, 'new_fixture_marker');
    $posts[$label] = $post;
}
$post_id = $posts['primary'];
$current = \NotePress\Snapshot\read_native_state($site, $post_id);
verify(!is_wp_error($current), 'native_baseline');
$content = ['markdown' => 'TESTONLY private original ' . $run, 'title' => 'TESTONLY work title',
    'excerpt' => '', 'terms' => ['category' => [], 'post_tag' => []]];
$prepared = \NotePress\Content\prepare($site, $post_id, $content);
verify(!is_wp_error($prepared), 'prepared_complete_content');
$request = ['schema' => 'np-work-request-v1', 'action' => 'adopt-work', 'site' => $site, 'actor' => $owner,
    'post' => $post_id, 'operation_id' => $run . ':original', 'expected_epoch' => 0, 'expected_revision' => 0,
    'expected_content_digest' => $prepared['content_digest'], 'base' => $current['fingerprint'], 'content' => $content];
$original = \NotePress\PairedWork\save_work($request);
verify(!is_wp_error($original) && $original['revision'] === 1, 'accepted_original_operation');
$hash = \NotePress\PairedWork\request_hash($request);
$state = static function () use ($posts, $wpdb) {
    $ids = implode(',', $posts);
    $rows = [
        'posts' => \NotePress\Snapshot\rows("SELECT * FROM {$wpdb->posts} WHERE ID IN ($ids) OR post_parent IN ($ids) ORDER BY ID"),
        'meta' => \NotePress\Snapshot\rows("SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ($ids) ORDER BY meta_id"),
        'terms' => \NotePress\Snapshot\rows("SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN ($ids) ORDER BY object_id,term_taxonomy_id"),
        'operations' => \NotePress\Snapshot\rows('SELECT * FROM ' . \NotePress\Storage\table() . ' ORDER BY actor_id,operation_id'),
    ];
    foreach (\NotePress\PairedWork\tables() as $kind => $table) {
        $order = match ($kind) {
            'versions' => 'post_id,writer_epoch,revision', 'references' => 'post_id,writer_epoch,attachment_id', default => 'post_id',
        };
        $rows[$kind] = \NotePress\Snapshot\rows("SELECT * FROM $table WHERE post_id IN ($ids) ORDER BY $order");
    }
    return hash('sha256', serialize($rows));
};
$observe = static function ($post, $operation, $query) use ($state) {
    $before = $state();
    $request = new \WP_REST_Request('GET', '/notepress/v1/posts/' . $post . '/operations/' . $operation);
    $request->set_query_params($query);
    $response = rest_do_request($request);
    verify($before === $state(), 'every_read_preserves_article_work_authority_index_and_operations');
    return $response;
};
$refusal = static function ($response, $status, $code) {
    $data = $response->get_data();
    verify($response->get_status() === $status && $data['code'] === $code &&
        !array_key_exists('revision', $data) && !array_key_exists('request_hash', $data), 'typed_refusal_' . $code);
};
$exact = static function ($response) use ($original, $content) {
    verify($response->get_status() === 200 && $response->get_data() === $original, 'exact_original_result');
    verify(!str_contains(wp_json_encode($response->get_data()), $content['markdown']), 'result_does_not_expose_complete_work');
};
$checks = [];
$capabilities = rest_do_request(new \WP_REST_Request('GET', '/notepress/v1/capabilities'))->get_data();
verify($capabilities['features']['operation_read'] === true &&
    $capabilities['versions']['operation_result'] === 'np-work-result-v1', 'operation_discovery');
foreach (['trusted_markdown', 'work_read', 'save_work', 'import', 'preview', 'preview_receipt', 'publish', 'media_write'] as $feature) {
    verify($capabilities['features'][$feature] === false, 'closed_gate_' . $feature);
}
$exact($observe($post_id, $request['operation_id'], ['request_hash' => $hash]));
$exact($observe($post_id, $request['operation_id'], ['request_hash' => $hash,
    'id' => $posts['foreign'], 'operation_id' => 'query-must-not-rebind']));
$checks['exact_original_result_and_route_identity_without_work_or_write_capability'] = true;

foreach ([[], ['request_hash' => null], ['request_hash' => ''], ['request_hash' => []],
    ['request_hash' => [$hash]], ['request_hash' => strtoupper($hash)], ['request_hash' => $hash . "\n"],
    ['request_hash' => substr($hash, 1)]] as $invalid) {
    $refusal($observe($post_id, $request['operation_id'], $invalid), 400, 'notepress_invalid_request_hash');
}
$refusal($observe($post_id, $request['operation_id'], ['request_hash' => str_repeat('0', 64)]),
    409, 'notepress_internal_operation_payload_conflict');
$refusal($observe($posts['other'], $request['operation_id'], ['request_hash' => $hash]),
    409, 'notepress_internal_operation_binding_conflict');
$refusal($observe($post_id, $run . '-missing', ['request_hash' => $hash]), 503, 'notepress_internal_pending');
foreach ([(string) PHP_INT_MAX . '0', str_repeat('9', 64)] as $oversized) {
    $refusal($observe($oversized, $request['operation_id'], ['request_hash' => $hash]), 400, 'notepress_invalid_post');
}
$checks['strict_request_hash_binding_and_missing_result_remain_unresolved'] = true;

wp_set_current_user(0);
$refusal($observe($post_id, $request['operation_id'], ['request_hash' => $hash]), 401, 'notepress_authentication_required');
wp_set_current_user($other);
$refusal($observe($post_id, $request['operation_id'], ['request_hash' => $hash]), 403, 'notepress_internal_binding_forbidden');
$refusal($observe($posts['foreign'], $request['operation_id'], ['request_hash' => $hash]), 503, 'notepress_internal_pending');
wp_set_current_user($owner);
$deny = static function ($allcaps) {
    $allcaps['edit_posts'] = false;
    return $allcaps;
};
add_filter('user_has_cap', $deny);
try {
    $refusal($observe($post_id, $request['operation_id'], ['request_hash' => $hash]), 403, 'notepress_forbidden');
} finally {
    remove_filter('user_has_cap', $deny);
}
$checks['current_authentication_permissions_and_actor_namespace_are_required'] = true;

$legacy = \NotePress\Storage\read_work($site, $posts['legacy']);
verify(!is_wp_error($legacy), 'legacy_baseline');
$legacy_request = ['action' => 'save-internal-work', 'site' => $site, 'actor' => $owner, 'post' => $posts['legacy'],
    'operation_id' => $run . '-legacy', 'expected_revision' => 0, 'base' => $legacy['base'],
    'snapshot' => ['markdown' => 'TESTONLY legacy', 'title' => '', 'excerpt' => '', 'terms' => [], 'media' => []]];
verify(!is_wp_error(\NotePress\Storage\save_work($legacy_request)), 'legacy_operation_fixture');
$entry = \NotePress\Storage\row($wpdb->prepare('SELECT * FROM ' . \NotePress\Storage\table() .
    ' WHERE actor_id=%d AND operation_id=%s', $owner, $legacy_request['operation_id']));
$refusal($observe($posts['legacy'], $legacy_request['operation_id'], ['request_hash' => $entry['request_hash']]),
    409, 'notepress_internal_operation_schema_unsupported');
$checks['legacy_schema_is_not_exposed_or_silently_replayed'] = true;

$next = $request;
$next['action'] = 'save-work';
$next['operation_id'] = $run . '-next';
$next['expected_epoch'] = 1;
$next['expected_revision'] = 1;
$next['content']['markdown'] = 'TESTONLY newer private work ' . $run;
$prepared = \NotePress\Content\prepare($site, $post_id, $next['content']);
verify(!is_wp_error($prepared), 'newer_content_prepared');
$next['expected_content_digest'] = $prepared['content_digest'];
$newer = \NotePress\PairedWork\save_work($next);
verify(!is_wp_error($newer) && $newer['revision'] === 2, 'newer_work_accepted');
$exact($observe($post_id, $request['operation_id'], ['request_hash' => $hash]));
verify(get_post_meta($post_id, '_notepress_test_run', true) === $run, 'own_late_native_fixture');
verify($wpdb->update($wpdb->posts, ['post_content' => 'TESTONLY late native content ' . $run], ['ID' => $post_id]) === 1,
    'late_native_change');
clean_post_cache($post_id);
$exact($observe($post_id, $request['operation_id'], ['request_hash' => $hash]));
$current = \NotePress\PairedWork\read_work($site, $post_id);
verify(!is_wp_error($current) && $current['comparison'] === 'changed' &&
    $current['work']['revision'] === 2 && $current['write_authorized'] === false, 'old_result_does_not_rewind_or_renew_current_work');
$checks['historical_recovery_survives_new_work_and_native_divergence_without_renewing_intent'] = true;
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'checks' => $checks, 'source_sha256' => $sources,
    'actor' => $owner, 'posts' => $posts, 'original' => $original,
    'limits' => 'CLI/internal REST; historical result only, no external writes, HTTPS, lifecycle or paired UI.']) . "\n";
