<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || !in_array(parse_url(home_url('/'), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('TESTONLY loopback database required');
}
if (!function_exists('NotePress\\check_post_changes')) {
    throw new RuntimeException('TESTONLY installed change-check candidate required');
}
$source_hashes = [];
foreach (['notepress.php' => 'NotePress\\check_post_changes', 'snapshot.php' => 'NotePress\\Snapshot\\read',
    'storage.php' => 'NotePress\\Storage\\save_work', 'guards.php' => 'NotePress\\Guards\\can_edit_post'] as $file => $function) {
    $source_hashes[$file] = hash_file('sha256', dirname(__DIR__) . '/notepress/' . $file);
    if (hash_file('sha256', (new ReflectionFunction($function))->getFileName()) !== $source_hashes[$file]) {
        throw new RuntimeException('TESTONLY installed source differs: ' . $file);
    }
}

function check_changes($condition, $reason) {
    if (!$condition) {
        throw new RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

global $wpdb, $wp_version;
$checks = [];
$run = 'np-changes-' . bin2hex(random_bytes(5));
$actors = [];
foreach (['owner', 'other'] as $name) {
    $actor = wp_insert_user(['user_login' => $run . '-' . $name, 'user_pass' => bin2hex(random_bytes(24)), 'role' => 'author']);
    check_changes(!is_wp_error($actor) && $actor > 0, 'new_synthetic_author');
    $actors[$name] = (int) $actor;
}
wp_set_current_user($actors['owner']);
$posts = [];
foreach (['plain', 'other', 'foreign', 'page', 'password', 'managed', 'broken', 'source'] as $name) {
    $id = wp_insert_post([
        'post_type' => $name === 'page' ? 'page' : 'post', 'post_status' => 'draft',
        'post_author' => $name === 'foreign' ? $actors['other'] : $actors['owner'],
        'post_password' => $name === 'password' ? 'TESTONLY' : '',
        'post_title' => 'TESTONLY ' . $run . ' ' . $name, 'post_content' => 'TESTONLY original body ' . $name,
    ], true);
    check_changes(!is_wp_error($id) && $id > 0, 'new_synthetic_article');
    $posts[$name] = (int) $id;
    check_changes(add_post_meta($id, '_notepress_test_run', $run, true) !== false, 'new_fixture_marker');
}
$raw_fixture_meta = static function ($post_id, $key, $value) use ($posts, $run, $wpdb) {
    check_changes(in_array($post_id, $posts, true) && get_post_meta($post_id, '_notepress_test_run', true) === $run &&
        in_array($key, ['_notepress_owner', '_notepress_public_source'], true), 'raw_meta_is_scoped_to_new_fixture');
    check_changes($wpdb->insert($wpdb->postmeta, ['post_id' => $post_id, 'meta_key' => $key, 'meta_value' => $value]) === 1,
        'synthetic_internal_marker_inserted');
    wp_cache_delete($post_id, 'post_meta');
};
$raw_fixture_meta($posts['managed'], '_notepress_owner',
    wp_json_encode(['schema' => 'np-owner-v1', 'writer' => 'notepress', 'epoch' => 1, 'state' => 'active']));
$raw_fixture_meta($posts['broken'], '_notepress_owner', '{');
$raw_fixture_meta($posts['source'], '_notepress_public_source', 'TESTONLY unavailable source version');
$site = \NotePress\site_binding()['id'];
$initial = \NotePress\Storage\read_work($site, $posts['plain']);
check_changes(!is_wp_error($initial) && $initial['work'] === null, 'new_article_has_no_work');
$private_text = 'TESTONLY PRIVATE WORK ' . $run;
$saved = \NotePress\Storage\save_work([
    'action' => 'save-internal-work', 'site' => $site, 'actor' => $actors['owner'], 'post' => $posts['plain'],
    'operation_id' => $run, 'expected_revision' => 0, 'base' => $initial['base'],
    'snapshot' => ['title' => 'TESTONLY private title', 'markdown' => $private_text, 'excerpt' => '', 'terms' => [], 'media' => []],
]);
check_changes(!is_wp_error($saved) && $saved['revision'] === 1, 'retained_work_and_operation_fixture_created');
$fixture_state = static function () use ($posts, $wpdb) {
    $parents = implode(',', array_values($posts));
    $rows = \NotePress\Snapshot\rows("SELECT * FROM {$wpdb->posts} WHERE ID IN ($parents) OR post_parent IN ($parents) ORDER BY ID");
    $ids = implode(',', array_column($rows, 'ID'));
    return hash('sha256', wp_json_encode([
        'posts' => $rows,
        'meta' => \NotePress\Snapshot\rows("SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ($ids) ORDER BY meta_id"),
        'terms' => \NotePress\Snapshot\rows("SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN ($ids) ORDER BY object_id,term_taxonomy_id"),
        'operations' => \NotePress\Snapshot\rows('SELECT * FROM ' . \NotePress\Storage\table() . ' ORDER BY actor_id,operation_id'),
    ]));
};
$observe = static function ($post_id, $parameters = []) use ($fixture_state) {
    $before = $fixture_state();
    $request = new WP_REST_Request('GET', '/notepress/v1/posts/' . $post_id . '/changes');
    $request->set_query_params($parameters);
    $response = rest_do_request($request);
    check_changes($fixture_state() === $before, 'change_check_preserves_posts_meta_terms_work_and_operations');
    return $response;
};
$success = static function ($response, $comparison, $post_id) use ($site, $actors, $private_text) {
    $data = $response->get_data();
    check_changes($response->get_status() === 200 && $data['schema'] === 'np-change-check-v1' &&
        $data['site']['id'] === $site && $data['actor'] === $actors['owner'] && $data['post'] === $post_id &&
        $data['mode'] === 'paired-read-only' && $data['comparison'] === $comparison && $data['write_authorized'] === false,
        'bound_observation_without_write_authorization_' . $comparison);
    check_changes($data['current']['schema'] === 'np-public-v1' && $data['current']['snapshot']->site === $site &&
        $data['current']['snapshot']->post_id === $post_id &&
        $data['current']['snapshot']->source->exists === false &&
        $data['current']['snapshot']->source->markdown === null &&
        !array_key_exists('work', $data) && !array_key_exists('preview_receipt', $data) &&
        !str_contains(wp_json_encode($data), $private_text), 'complete_snapshot_without_work_source_or_preview_claim');
    return $data;
};
$failure = static function ($response, $status, $code) {
    $data = $response->get_data();
    check_changes($response->get_status() === $status && $data['code'] === $code &&
        !array_key_exists('current', $data) && !array_key_exists('comparison', $data), 'refused_without_partial_comparison_' . $code);
};

$discovery = rest_do_request(new WP_REST_Request('GET', '/notepress/v1/capabilities'));
$capabilities = $discovery->get_data();
check_changes($discovery->get_status() === 200 && $capabilities['features']['check_post_changes'] === true &&
    $capabilities['versions']['change_check'] === 'np-change-check-v1' &&
    $capabilities['versions']['change_check_fingerprint'] === 'np-public-v1' &&
    $capabilities['versions']['fingerprint'] === null, 'check_versions_are_separate_from_basic_reader');
foreach (['trusted_markdown', 'work_read', 'save_work', 'import', 'preview', 'preview_receipt', 'publish', 'media_write'] as $feature) {
    check_changes($capabilities['features'][$feature] === false, 'write_and_source_feature_remains_disabled_' . $feature);
}
$baseline = $success($observe($posts['plain']), 'baseline-required', $posts['plain'])['current']['fingerprint'];
$success($observe($posts['plain'], ['base' => $baseline]), 'matches', $posts['plain']);
$other_base = $success($observe($posts['other']), 'baseline-required', $posts['other'])['current']['fingerprint'];
$success($observe($posts['plain'], ['base' => $other_base]), 'changed', $posts['plain']);
$checks['missing_matching_and_cross_object_baselines_are_distinct_observations'] = true;

foreach (['', null, false, [], ['nested' => $baseline], 'np-public-v2:sha256:' . str_repeat('0', 64),
    'np-public-v1:sha256:' . str_repeat('A', 64), substr($baseline, 0, -1), $baseline . "\n"] as $invalid) {
    $failure($observe($posts['plain'], ['base' => $invalid]), 400, 'notepress_invalid_base');
}
$checks['explicit_null_empty_array_unknown_schema_and_noncanonical_baselines_refuse'] = true;

$revision_ids = array_keys(wp_get_post_revisions($posts['plain']));
$no_revisions = static fn($keep, $post) => $post->ID === $posts['plain'] ? 0 : $keep;
add_filter('wp_revisions_to_keep', $no_revisions, 10, 2);
try {
    check_changes(wp_update_post(['ID' => $posts['plain'], 'post_title' => 'TESTONLY changed title ' . $run,
        'post_content' => 'TESTONLY changed native body'], true) === $posts['plain'], 'native_update_without_new_revision');
    check_changes(array_keys(wp_get_post_revisions($posts['plain'])) === $revision_ids, 'no_revision_created_while_disabled');
} finally {
    remove_filter('wp_revisions_to_keep', $no_revisions, 10);
}
$changed = $success($observe($posts['plain'], ['base' => $baseline]), 'changed', $posts['plain']);
check_changes($changed['current']['snapshot']->native->post_title === 'TESTONLY changed title ' . $run &&
    $changed['current']['snapshot']->native->post_content === 'TESTONLY changed native body', 'changed_current_content_is_returned');
$baseline = $changed['current']['fingerprint'];
$checks['native_content_change_detected_without_new_revision'] = true;

$modified = get_post_field('post_modified_gmt', $posts['plain']);
check_changes(update_post_meta($posts['plain'], '_thumbnail_id', '0') !== false, 'native_featured_presence_changed');
check_changes(get_post_field('post_modified_gmt', $posts['plain']) === $modified, 'parent_timestamp_did_not_change');
$changed = $success($observe($posts['plain'], ['base' => $baseline]), 'changed', $posts['plain']);
check_changes($changed['current']['snapshot']->native->featured_media->exists === true &&
    $changed['current']['snapshot']->native->featured_media->id === 0, 'featured_presence_is_not_missing');
$checks['protected_meta_change_detected_with_unchanged_parent_timestamp'] = true;

check_changes(!current_user_can('edit_post', $posts['managed']), 'native_edit_capability_stays_denied');
$success($observe($posts['managed']), 'baseline-required', $posts['managed']);
check_changes(!current_user_can('edit_post', $posts['managed']), 'paired_read_does_not_leave_write_exception');
$failure($observe($posts['foreign']), 403, 'notepress_forbidden');
foreach ([$posts['page'], $posts['password'], max($posts) + 1000000] as $unsupported) {
    $failure($observe($unsupported), 404, 'notepress_not_found');
}
$failure($observe($posts['broken']), 422, 'notepress_snapshot_owner_unavailable');
$failure($observe($posts['source']), 422, 'notepress_source_version_unavailable');
wp_set_current_user($actors['other']);
$failure($observe($posts['plain']), 403, 'notepress_forbidden');
wp_set_current_user(0);
$failure($observe($posts['plain']), 401, 'notepress_authentication_required');
wp_set_current_user($actors['owner']);
$checks['managed_read_scoped_permissions_and_snapshot_errors_fail_closed'] = true;
$checks['every_check_preserves_target_work_operation_and_article_state'] = true;

echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'source_hashes' => $source_hashes,
    'actors' => $actors, 'posts' => $posts, 'work_id' => $saved['work_id'], 'operation_id' => $run,
    'fixture_state' => $fixture_state(), 'checks' => $checks,
    'limits' => 'Real registered REST dispatch inside isolated CLI, not HTTP authentication, plugin lifecycle, publication or atomic CAS. New TESTONLY fixtures retained.']) . "\n";
