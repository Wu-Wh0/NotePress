<?php
declare(strict_types=1);

namespace NotePress\Tests\Guards;

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY: explicit isolated WordPress CLI environment required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || !in_array(parse_url(home_url('/'), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    throw new \RuntimeException('TESTONLY: independent loopback test database required');
}
if (!function_exists('NotePress\\site_binding')) {
    require dirname(__DIR__) . '/notepress/notepress.php';
}
foreach (['Storage\\authorize' => 'storage.php', 'Snapshot\\owner' => 'snapshot.php', 'Guards\\register_hooks' => 'guards.php'] as $function => $file) {
    $candidate = dirname(__DIR__) . '/notepress/' . $file;
    if (!function_exists('NotePress\\' . $function)) {
        require_once $candidate;
    } elseif (hash_file('sha256', (new \ReflectionFunction('NotePress\\' . $function))->getFileName()) !== hash_file('sha256', $candidate)) {
        throw new \RuntimeException('TESTONLY: loaded implementation differs from guard candidate');
    }
}
\NotePress\Storage\register_type();

use function NotePress\Guards\can_edit_post;

function verify($condition, $reason) {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function testonly_raw_meta($post_id, $key, $value, $run, $posts) {
    global $wpdb;
    verify(in_array($post_id, $posts, true) && get_post_meta($post_id, '_notepress_test_run', true) === $run, 'raw_fixture_is_new_testonly_post');
    verify($wpdb->insert($wpdb->postmeta, ['post_id' => $post_id, 'meta_key' => $key, 'meta_value' => $value]) === 1, 'testonly_simulated_internal_ownership');
    wp_cache_delete($post_id, 'post_meta');
    return (int) $wpdb->insert_id;
}

function protected_state($post_id) {
    global $wpdb;
    return [
        $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A),
        $wpdb->get_results($wpdb->prepare("SELECT meta_id,meta_key,meta_value FROM {$wpdb->postmeta}
            WHERE post_id=%d AND meta_key IN ('_notepress_owner','_notepress_public_source','_thumbnail_id') ORDER BY meta_id", $post_id), ARRAY_A),
    ];
}

global $wpdb, $wp_version;
$run = 'np-guard-' . bin2hex(random_bytes(5));
$checks = [];
$accounts = [];
foreach (['author' => 'author', 'other' => 'author', 'contributor' => 'contributor'] as $suffix => $role) {
    $id = wp_insert_user(['user_login' => $run . '-' . $suffix, 'user_pass' => bin2hex(random_bytes(24)), 'role' => $role]);
    verify(!is_wp_error($id) && $id > 0, 'new_synthetic_account');
    $accounts[$suffix] = (int) $id;
}
wp_set_current_user($accounts['author']);
$posts = [];
foreach (['managed', 'frozen', 'broken', 'empty-owner', 'duplicate', 'unknown-owner', 'trashed', 'plain', 'delete', 'contributor-published', 'page', 'work'] as $name) {
    $id = wp_insert_post([
        'post_type' => $name === 'page' ? 'page' : ($name === 'work' ? 'notepress_work' : 'post'),
        'post_status' => $name === 'trashed' ? 'trash' : ($name === 'contributor-published' ? 'publish' : ($name === 'work' ? 'private' : 'draft')),
        'post_author' => $name === 'contributor-published' ? $accounts['contributor'] : $accounts['author'],
        'post_title' => 'TESTONLY ' . $run . ' ' . $name, 'post_content' => 'TESTONLY preserved native content',
    ], true);
    verify(!is_wp_error($id) && $id > 0, 'new_synthetic_post');
    $posts[$name] = (int) $id;
    verify(add_post_meta($id, '_notepress_test_run', $run, true) !== false, 'new_fixture_marker');
}
$owner = wp_json_encode(['schema' => 'np-owner-v1', 'writer' => 'notepress', 'epoch' => 1, 'state' => 'active']);
$mid = [];
foreach (['managed', 'frozen', 'broken', 'empty-owner', 'duplicate', 'unknown-owner', 'trashed', 'contributor-published'] as $name) {
    $value = match ($name) {
        'frozen' => wp_json_encode(['schema' => 'np-owner-v1', 'writer' => 'notepress', 'epoch' => 2, 'state' => 'frozen']),
        'broken' => '{',
        'empty-owner' => '',
        'unknown-owner' => wp_json_encode(['schema' => 'np-owner-v1', 'writer' => 'other', 'epoch' => 1, 'state' => 'active']),
        default => $owner,
    };
    $mid[$name] = testonly_raw_meta($posts[$name], '_notepress_owner', $value, $run, $posts);
}
testonly_raw_meta($posts['duplicate'], '_notepress_owner', $owner, $run, $posts);
$mid['source'] = testonly_raw_meta($posts['managed'], '_notepress_public_source', 'TESTONLY ' . $run, $run, $posts);
$mid['featured'] = testonly_raw_meta($posts['managed'], '_thumbnail_id', (string) (1000000 + $posts['managed']), $run, $posts);
$safe_mid = (int) add_post_meta($posts['managed'], '_notepress_guard_unrelated', 'TESTONLY safe');
verify($safe_mid > 0, 'unrelated_metadata_fixture_created');
\NotePress\Guards\register_hooks();
$before = protected_state($posts['managed']);

foreach (['managed', 'frozen', 'broken', 'empty-owner', 'duplicate', 'unknown-owner'] as $name) {
    $id = $posts[$name];
    verify(!current_user_can('edit_post', $id) && !current_user_can('delete_post', $id), 'classic_permission_denied_' . $name);
    verify(wp_update_post(['ID' => $id, 'post_content' => 'TESTONLY forbidden'], false) === 0, 'native_update_returns_zero_' . $name);
    $error = wp_update_post(['ID' => $id, 'post_title' => 'TESTONLY forbidden'], true);
    verify(is_wp_error($error) && $error->get_error_code() === 'empty_content', 'native_update_returns_core_error_' . $name);
    verify(add_post_meta($id, '_thumbnail_id', 'TESTONLY forbidden') === false, 'featured_write_denied_' . $name);
    verify(wp_trash_post($id) === false && wp_delete_post($id, true) === false, 'lifecycle_denied_' . $name);
}
verify(wp_untrash_post($posts['trashed']) === false && get_post_status($posts['trashed']) === 'trash', 'managed_untrash_denied');
verify(get_post($posts['broken'])->post_content === 'TESTONLY preserved native content' &&
    metadata_exists('post', $posts['empty-owner'], '_notepress_owner') &&
    !metadata_exists('post', $posts['plain'], '_notepress_owner') &&
    current_user_can('edit_post', $posts['plain']), 'missing_owner_distinct_from_present_invalid');
$checks['native_permissions_updates_lifecycle_and_invalid_owner_fail_closed'] = true;

$request = new \WP_REST_Request('POST', '/wp/v2/posts/' . $posts['managed']);
$request->set_param('title', 'TESTONLY forbidden REST');
$response = rest_get_server()->dispatch($request);
verify($response->get_status() === 403 && $response->get_data()['code'] === 'rest_cannot_edit', 'core_rest_dispatch_permission_denied_403');
$request->set_param('id', $posts['managed']);
$controller = new \WP_REST_Posts_Controller('post');
$error = $controller->update_item($request);
verify(is_wp_error($error) && $error->get_error_code() === 'notepress_managed_post' &&
    $error->get_error_data()['status'] === 409, 'core_rest_pre_insert_fallback_409');
$checks['rest_dispatch_403_and_pre_insert_409_are_separate_gates'] = true;

$native_read = new \WP_REST_Request('GET', '/wp/v2/posts/' . $posts['managed']);
$native_read->set_param('context', 'edit');
verify(rest_get_server()->dispatch($native_read)->get_status() === 403, 'native_edit_context_read_remains_denied');
$paired_read = new \WP_REST_Request('GET', '/notepress/v1/posts/' . $posts['managed']);
$paired_response = rest_get_server()->dispatch($paired_read);
$paired = $paired_response->get_data();
verify($paired_response->get_status() === 200 && $paired['mode'] === 'paired-read-only' &&
    $paired['management'] === 'unavailable' && $paired['public']['id'] === $posts['managed'] &&
    $paired['public']['html'] === 'TESTONLY preserved native content' &&
    $paired['public']['fingerprint'] === null && $paired['public']['fingerprint_status'] === 'unavailable' &&
    $paired['work'] === null && $paired['work_status'] === 'unavailable', 'paired_owned_managed_read_is_available_without_adoption_claim');
$paired_list = new \WP_REST_Request('GET', '/notepress/v1/posts');
$paired_list->set_param('per_page', 100);
$list_response = rest_get_server()->dispatch($paired_list);
verify($list_response->get_status() === 200 &&
    in_array($posts['managed'], array_column($list_response->get_data()['items'], 'id'), true), 'paired_owned_managed_article_remains_listed');
wp_set_current_user($accounts['other']);
verify(rest_get_server()->dispatch($paired_read)->get_status() === 403, 'paired_foreign_article_read_remains_forbidden');
$other_list = rest_get_server()->dispatch($paired_list);
verify($other_list->get_status() === 200 && $other_list->get_data()['items'] === [] &&
    $other_list->get_data()['total'] === 0, 'paired_other_actor_cannot_list_foreign_managed_articles');
wp_set_current_user($accounts['author']);
$checks['paired_managed_reads_preserve_original_permissions_and_unavailable_fields'] = true;

$snapshot_site = \NotePress\site_binding()['id'];
$source_rejected = \NotePress\Snapshot\read($snapshot_site, $posts['managed']);
verify(is_wp_error($source_rejected) && $source_rejected->get_error_code() === 'notepress_source_version_unavailable', 'guarded_snapshot_rejects_present_public_source');
$frozen_snapshot = \NotePress\Snapshot\read($snapshot_site, $posts['frozen']);
verify(!is_wp_error($frozen_snapshot) && $frozen_snapshot['schema'] === 'np-public-v1' &&
    $frozen_snapshot['snapshot']->owner->managed && $frozen_snapshot['snapshot']->owner->writer === 'notepress' &&
    $frozen_snapshot['snapshot']->owner->epoch === 2 && $frozen_snapshot['snapshot']->owner->state === 'frozen' &&
    !$frozen_snapshot['snapshot']->source->exists, 'guarded_snapshot_accepts_strict_frozen_owner_without_source');
foreach (['broken' => 'snapshot_owner_unavailable', 'duplicate' => 'snapshot_duplicate_meta'] as $name => $code) {
    $invalid_snapshot = \NotePress\Snapshot\read($snapshot_site, $posts[$name]);
    verify(is_wp_error($invalid_snapshot) && $invalid_snapshot->get_error_code() === 'notepress_' . $code, 'guarded_snapshot_preserves_strict_owner_error_' . $name);
}
$checks['guarded_snapshot_reads_preserve_source_and_strict_owner_contracts'] = true;

verify(can_edit_post($posts['managed']) && can_edit_post($posts['plain']) &&
    current_user_can('edit_posts') && !current_user_can('edit_post', $posts['managed']), 'read_permission_context_restored');
$read = \NotePress\Storage\read_work(\NotePress\site_binding()['id'], $posts['managed']);
verify(!is_wp_error($read) && $read['work'] === null, 'internal_storage_read_keeps_native_actor_permissions');
$inside = false;
$inspect_context = static function ($allcaps, $caps, $args) use (&$inside, $posts, $accounts) {
    if (!$inside && $args[0] === 'edit_post' && (int) ($args[2] ?? 0) === $posts['managed']) {
        $inside = true;
        verify(wp_update_post(['ID' => $posts['managed'], 'post_title' => 'TESTONLY context write'], false) === 0, 'permission_context_is_not_post_write_bypass');
        verify(update_post_meta($posts['managed'], '_thumbnail_id', 'TESTONLY context write') === false, 'permission_context_is_not_meta_write_bypass');
        verify(!current_user_can('delete_post', $posts['managed']) &&
            !current_user_can('edit_post_meta', $posts['managed'], '_notepress_guard_unrelated') &&
            !current_user_can('edit_post', $posts['frozen']) &&
            !user_can($accounts['other'], 'edit_post', $posts['managed']), 'permission_context_is_actor_post_capability_scoped');
        $inside = false;
    }
    return $allcaps;
};
add_filter('user_has_cap', $inspect_context, 10, 3);
try {
    verify(can_edit_post($posts['managed']), 'internal_permission_inspection_succeeds');
} finally {
    remove_filter('user_has_cap', $inspect_context, 10);
}
$throw = static function () { throw new \RuntimeException('TESTONLY permission hook failure'); };
add_filter('user_has_cap', $throw);
try {
    can_edit_post($posts['managed']);
    verify(false, 'permission_hook_exception_expected');
} catch (\RuntimeException $error) {
    verify($error->getMessage() === 'TESTONLY permission hook failure', 'permission_hook_exception_preserved');
} finally {
    remove_filter('user_has_cap', $throw);
}
verify(!current_user_can('edit_post', $posts['managed']), 'permission_context_cleared_after_exception');
wp_set_current_user($accounts['contributor']);
verify(!can_edit_post($posts['contributor-published']) && !can_edit_post($posts['managed']), 'internal_permission_does_not_grant_missing_core_caps');
wp_set_current_user($accounts['author']);
$checks['internal_read_permission_scope_preserves_core_caps_and_never_bypasses_writes'] = true;

foreach (['_notepress_owner' => $mid['managed'], '_notepress_public_source' => $mid['source'], '_thumbnail_id' => $mid['featured']] as $key => $meta_id) {
    verify(add_post_meta($posts['managed'], $key, 'TESTONLY forbidden') === false &&
        update_post_meta($posts['managed'], $key, 'TESTONLY forbidden') === false &&
        delete_post_meta($posts['managed'], $key) === false, 'normal_metadata_mutations_denied_' . $key);
    verify(update_metadata_by_mid('post', $meta_id, 'TESTONLY forbidden') === false &&
        update_metadata_by_mid('post', $meta_id, 'TESTONLY forbidden', '_notepress_guard_renamed') === false &&
        delete_metadata_by_mid('post', $meta_id) === false &&
        update_metadata_by_mid('post', $safe_mid, 'TESTONLY forbidden', $key) === false, 'metadata_mid_old_and_new_key_denied_' . $key);
}
verify(protected_state($posts['managed']) === $before &&
    get_metadata_by_mid('post', $safe_mid)->meta_key === '_notepress_guard_unrelated', 'protected_native_and_meta_state_exactly_preserved');
$checks['normal_mid_rename_and_featured_metadata_writes_are_rejected'] = true;

foreach (['_NOTEPRESS_OWNER', '_notepress_ównér', '_notepress_owner '] as $alias) {
    verify((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s", $posts['managed'], $alias)) === 1, 'database_alias_matches_reserved_owner_' . $alias);
    verify(update_post_meta($posts['managed'], $alias, 'TESTONLY forbidden alias') === false &&
        add_post_meta($posts['plain'], $alias, $owner) === false, 'reserved_owner_alias_rejected_' . $alias);
}
verify(add_post_meta($posts['plain'], '_notepress_owner', $owner) === false &&
    add_post_meta($posts['plain'], '_notepress_public_source', 'TESTONLY forbidden source') === false &&
    !metadata_exists('post', $posts['plain'], '_notepress_owner') &&
    !metadata_exists('post', $posts['plain'], '_notepress_public_source'), 'unmanaged_cannot_claim_ownership_or_public_source');
$checks['reserved_keys_cannot_be_created_or_aliased_on_unmanaged_posts'] = true;

$plain_featured_value = (string) (2000000 + $posts['plain']);
$plain_featured = add_post_meta($posts['plain'], '_thumbnail_id', $plain_featured_value);
verify($plain_featured !== false, 'unmanaged_featured_add_allowed');
$delete_queries = 0;
$limit_deletes_to_new_fixtures = static function ($query) use (&$delete_queries, $wpdb, $posts) {
    if (preg_match('/^\\s*DELETE\\s+FROM\\s+`?' . preg_quote($wpdb->postmeta, '/') . '`?\\s+WHERE\\b/i', $query)) {
        ++$delete_queries;
        return $query . ' AND post_id IN (' . implode(',', $posts) . ')';
    }
    return $query;
};
add_filter('query', $limit_deletes_to_new_fixtures, PHP_INT_MAX);
try {
    foreach (['_notepress_owner', '_notepress_public_source', '_thumbnail_id'] as $key) {
        foreach (['', null, false] as $value) {
            verify(delete_metadata('post', 0, $key, $value, true) === false && $delete_queries === 0, 'delete_all_protected_rejected_before_delete_sql_' . $key);
        }
    }
    verify(delete_metadata('post', 0, '_thumbnail_id', $plain_featured_value, true) === true &&
        $delete_queries === 1, 'delete_all_exact_unmanaged_value_is_allowed_and_testonly_scoped');
} finally {
    remove_filter('query', $limit_deletes_to_new_fixtures, PHP_INT_MAX);
}
verify(!metadata_exists('post', $posts['plain'], '_thumbnail_id') && protected_state($posts['managed']) === $before, 'delete_all_preserves_all_protected_state');
$checks['delete_all_matches_core_value_selection_and_never_reaches_unbounded_delete'] = true;

$fail_key_lookup = static function ($query) {
    if (str_contains($query, "THEN 'owner'") && str_contains($query, "ELSE 'unprotected'")) {
        throw new \RuntimeException('TESTONLY metadata key lookup unavailable');
    }
    return $query;
};
add_filter('query', $fail_key_lookup);
add_filter('query', $limit_deletes_to_new_fixtures, PHP_INT_MAX);
try {
    verify(add_post_meta($posts['plain'], '_notepress_guard_lookup_failure', 'TESTONLY forbidden') === false &&
        !metadata_exists('post', $posts['plain'], '_notepress_guard_lookup_failure'), 'metadata_lookup_failure_returns_false_without_write_or_exception');
    verify(update_metadata_by_mid('post', $safe_mid, 'TESTONLY forbidden') === false &&
        delete_metadata_by_mid('post', $safe_mid) === false &&
        delete_metadata('post', 0, '_notepress_owner', '', true) === false && $delete_queries === 1 &&
        get_metadata_by_mid('post', $safe_mid)->meta_value === 'TESTONLY safe', 'metadata_mid_and_delete_all_lookup_failure_returns_false_without_write_or_exception');
} finally {
    remove_filter('query', $fail_key_lookup);
    remove_filter('query', $limit_deletes_to_new_fixtures, PHP_INT_MAX);
}
$checks['metadata_lookup_failure_short_circuits_without_throwing_or_writing'] = true;

verify(update_post_meta($posts['managed'], '_notepress_guard_unrelated', 'TESTONLY allowed') === true &&
    update_metadata_by_mid('post', $safe_mid, 'TESTONLY renamed', '_notepress_guard_renamed') === true &&
    delete_metadata_by_mid('post', $safe_mid) === true, 'unrelated_managed_metadata_remains_native');
$plain_featured = add_post_meta($posts['plain'], '_thumbnail_id', 'TESTONLY featured');
verify(update_post_meta($posts['plain'], '_thumbnail_id', 'TESTONLY updated featured') === true &&
    update_metadata_by_mid('post', $plain_featured, 'TESTONLY mid featured') === true &&
    delete_post_meta($posts['plain'], '_thumbnail_id') === true, 'unmanaged_featured_update_mid_delete_allowed');
verify(wp_update_post(['ID' => $posts['plain'], 'post_title' => 'TESTONLY normal update'], true) === $posts['plain'] &&
    get_post($posts['plain'])->post_title === 'TESTONLY normal update', 'unmanaged_native_post_update_allowed');
verify(add_post_meta($posts['work'], '_notepress_internal_work', ['TESTONLY' => $run]) !== false &&
    update_post_meta($posts['work'], '_notepress_internal_work', ['TESTONLY' => $run, 'revision' => 2]) === true, 'internal_work_snapshot_meta_unaffected');
verify(update_post_meta($posts['page'], '_notepress_public_source', 'TESTONLY page source') !== false &&
    wp_update_post(['ID' => $posts['page'], 'post_title' => 'TESTONLY page update'], true) === $posts['page'], 'non_post_type_unaffected');
$checks['unmanaged_posts_featured_unrelated_meta_and_internal_work_remain_editable'] = true;

verify(wp_trash_post($posts['delete']) instanceof \WP_Post && get_post_status($posts['delete']) === 'trash' &&
    wp_untrash_post($posts['delete']) instanceof \WP_Post && get_post_status($posts['delete']) === 'draft' &&
    wp_delete_post($posts['delete'], true) instanceof \WP_Post && get_post($posts['delete']) === null, 'unmanaged_lifecycle_remains_native');
$checks['unmanaged_trash_untrash_delete_remain_native'] = true;
echo wp_json_encode([
    'TESTONLY' => true, 'status' => 'passed', 'run' => $run, 'wordpress' => $wp_version, 'php' => PHP_VERSION,
    'accounts' => $accounts, 'posts' => $posts, 'deleted_fixture' => $posts['delete'], 'checks' => $checks,
    'limits' => 'Article-level native gates only; raw SQL ownership fixtures simulate a future internal writer, not adoption. Core REST dispatch is not HTTP authentication. No media/terms/resource locking, adoption race protection, public writes or author UI acceptance. New synthetic fixtures retained except the dedicated lifecycle-delete fixture.',
]) . "\n";
