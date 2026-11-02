<?php
declare(strict_types=1);

namespace NotePress\Tests\Terms;

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || !in_array(parse_url(home_url('/'), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    throw new \RuntimeException('TESTONLY loopback database required');
}
if (!function_exists('NotePress\\site_binding')) {
    require dirname(__DIR__) . '/notepress/notepress.php';
}
if (!function_exists('NotePress\\Guards\\protected_term') ||
    hash_file('sha256', (new \ReflectionFunction('NotePress\\Guards\\protected_term'))->getFileName()) !==
    hash_file('sha256', dirname(__DIR__) . '/notepress/guards.php')) {
    throw new \RuntimeException('TESTONLY installed term guard differs');
}

function verify($condition, $reason) {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function dispatch($method, $route, $params = []) {
    $request = new \WP_REST_Request($method, $route);
    foreach ($params as $key => $value) {
        $request->set_param($key, $value);
    }
    return rest_get_server()->dispatch($request);
}

function term_state($ids) {
    global $wpdb;
    $list = implode(',', $ids);
    return [
        $wpdb->get_results("SELECT * FROM {$wpdb->terms} WHERE term_id IN ($list) ORDER BY term_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_taxonomy} WHERE term_id IN ($list) ORDER BY term_taxonomy_id", ARRAY_A),
        $wpdb->get_results("SELECT tr.* FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt
            ON tt.term_taxonomy_id=tr.term_taxonomy_id WHERE tt.term_id IN ($list) ORDER BY tr.object_id,tr.term_taxonomy_id", ARRAY_A),
    ];
}

global $wpdb, $wp_version;
$run = 'np-terms-' . bin2hex(random_bytes(5));
$role = $run . '-editor';
verify(add_role($role, 'TESTONLY term editor', ['read' => true, 'edit_posts' => true, 'manage_categories' => true]) instanceof \WP_Role, 'new_minimal_term_editor_role');
$actor = wp_insert_user(['user_login' => $run, 'user_pass' => bin2hex(random_bytes(24)), 'role' => $role]);
verify(!is_wp_error($actor) && $actor > 0, 'new_term_editor');
wp_set_current_user($actor);
verify(current_user_can('manage_categories') && current_user_can('edit_posts') &&
    !current_user_can('manage_options') && !current_user_can('unfiltered_html'), 'positive_core_permissions_without_administration');
$checks = [];
$terms = [];
$taxonomies = [];
foreach ([
    'ancestor' => 'category', 'parent' => 'category', 'managed-category' => 'category',
    'invalid-category' => 'category', 'plain-category' => 'category',
    'unused-category' => 'category', 'bulk-category' => 'category',
    'cycle-a' => 'category', 'cycle-b' => 'category', 'unknown-parent' => 'category', 'shared' => 'category',
    'managed-tag' => 'post_tag', 'invalid-tag' => 'post_tag', 'plain-tag' => 'post_tag', 'unused-tag' => 'post_tag',
] as $name => $taxonomy) {
    $parent = match ($name) {
        'parent' => $terms['ancestor'],
        'managed-category' => $terms['parent'],
        'cycle-b' => $terms['cycle-a'],
        default => 0,
    };
    $created = wp_insert_term('TESTONLY ' . $run . ' ' . $name, $taxonomy, ['slug' => $run . '-' . $name, 'parent' => $parent]);
    verify(!is_wp_error($created) && $created['term_id'] > 0, 'new_term_' . $name);
    $terms[$name] = (int) $created['term_id'];
    $taxonomies[$name] = $taxonomy;
    verify(add_term_meta($terms[$name], '_notepress_test_run', $run, true) !== false, 'new_term_marker');
}
$posts = [];
foreach (['managed', 'invalid', 'plain'] as $name) {
    $created = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_author' => (int) $actor,
        'post_title' => 'TESTONLY ' . $run . ' ' . $name, 'post_content' => 'TESTONLY retained article',
        'post_category' => [$terms[$name === 'managed' ? 'managed-category' : $name . '-category']]], true);
    verify(!is_wp_error($created) && $created > 0, 'new_post_' . $name);
    $posts[$name] = (int) $created;
    verify(add_post_meta($created, '_notepress_test_run', $run, true) !== false, 'new_post_marker');
    verify(!is_wp_error(wp_set_object_terms($created, [$terms[$name . '-tag']], 'post_tag')), 'new_post_tag_relationship');
}
foreach (['managed' => wp_json_encode(['schema' => 'np-owner-v1', 'writer' => 'notepress', 'epoch' => 1, 'state' => 'active']), 'invalid' => '{'] as $name => $owner) {
    $id = $posts[$name];
    verify(get_post($id)->ID === $id && get_post_meta($id, '_notepress_test_run', true) === $run, 'testonly_owner_fixture_scope');
    verify($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_notepress_owner', 'meta_value' => $owner]) === 1, 'testonly_simulated_internal_ownership');
    wp_cache_delete($id, 'post_meta');
}

$protected = ['managed-category', 'managed-tag', 'invalid-category', 'invalid-tag', 'parent', 'ancestor'];
$before = term_state(array_map(static fn($name) => $terms[$name], $protected));
foreach ($protected as $name) {
    $id = $terms[$name];
    verify(!current_user_can('edit_term', $id) && !current_user_can('delete_term', $id), 'object_capabilities_reject_' . $name);
}
$checks['managed_invalid_direct_terms_and_category_ancestors_reject_object_capabilities'] = true;

$delete_reached = 0;
$stop_unexpected_delete = static function ($id) use (&$delete_reached, $terms, $protected) {
    if (in_array((int) $id, array_map(static fn($name) => $terms[$name], $protected), true)) {
        ++$delete_reached;
        throw new \RuntimeException('TESTONLY protected deletion reached core writer');
    }
};
add_action('pre_delete_term', $stop_unexpected_delete);
try {
    foreach ($protected as $name) {
        $route = '/wp/v2/' . ($taxonomies[$name] === 'category' ? 'categories/' : 'tags/') . $terms[$name];
        $updated = dispatch('POST', $route, ['name' => 'TESTONLY forbidden rename', 'description' => 'TESTONLY forbidden description']);
        verify($updated->get_status() === 403 && $updated->get_data()['code'] === 'rest_cannot_update', 'rest_term_update_rejected_' . $name);
        $deleted = dispatch('DELETE', $route, ['force' => true]);
        verify($deleted->get_status() === 403 && $deleted->get_data()['code'] === 'rest_cannot_delete', 'rest_term_delete_rejected_' . $name);
    }
} finally {
    remove_action('pre_delete_term', $stop_unexpected_delete);
}
verify($delete_reached === 0 && term_state(array_map(static fn($name) => $terms[$name], $protected)) === $before, 'denied_rest_writes_preserve_terms_hierarchy_and_relationships');
$checks['core_rest_term_update_delete_reject_before_any_native_mutation'] = true;

foreach (['plain-category', 'plain-tag', 'unused-category', 'unused-tag'] as $name) {
    verify(current_user_can('edit_term', $terms[$name]) && current_user_can('delete_term', $terms[$name]), 'unmanaged_term_core_permission_positive_' . $name);
    $route = '/wp/v2/' . ($taxonomies[$name] === 'category' ? 'categories/' : 'tags/') . $terms[$name];
    $response = dispatch('POST', $route, ['description' => 'TESTONLY allowed ' . $run]);
    verify($response->get_status() === 200 && get_term($terms[$name], $taxonomies[$name])->description === 'TESTONLY allowed ' . $run, 'unmanaged_term_actual_update_allowed_' . $name);
}
$removed = dispatch('DELETE', '/wp/v2/tags/' . $terms['plain-tag'], ['force' => true]);
verify($removed->get_status() === 200 && $removed->get_data()['deleted'] === true &&
    get_term($terms['plain-tag'], 'post_tag') === null, 'unmanaged_referenced_tag_actual_delete_allowed');
$checks['unrelated_and_unmanaged_referenced_resources_have_working_positive_controls'] = true;

verify(current_user_can('assign_term', $terms['managed-category']) && current_user_can('assign_term', $terms['managed-tag']), 'protected_terms_do_not_block_assign_capability');
$assigned = dispatch('POST', '/wp/v2/posts/' . $posts['plain'], [
    'categories' => [$terms['managed-category']], 'tags' => [$terms['managed-tag']],
]);
verify($assigned->get_status() === 200 &&
    wp_get_object_terms($posts['plain'], 'category', ['fields' => 'ids']) === [$terms['managed-category']] &&
    wp_get_object_terms($posts['plain'], 'post_tag', ['fields' => 'ids']) === [$terms['managed-tag']] &&
    !metadata_exists('post', $posts['plain'], '_notepress_owner'), 'unmanaged_article_can_share_protected_terms_through_core_rest');
verify(!current_user_can('edit_term', $terms['managed-tag']), 'shared_assignment_does_not_release_existing_protection');
$checks['assign_term_and_unmanaged_article_sharing_remain_native'] = true;

foreach (['cycle-a', 'cycle-b', 'unknown-parent', 'shared'] as $name) {
    verify(get_term_meta($terms[$name], '_notepress_test_run', true) === $run, 'raw_term_fixture_scope_' . $name);
}
verify($wpdb->update($wpdb->term_taxonomy, ['parent' => $terms['cycle-b']], ['term_id' => $terms['cycle-a'], 'taxonomy' => 'category']) === 1, 'new_category_cycle_fixture');
verify((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->terms} WHERE term_id=%d", PHP_INT_MAX)) === 0 &&
    $wpdb->update($wpdb->term_taxonomy, ['parent' => PHP_INT_MAX], ['term_id' => $terms['unknown-parent'], 'taxonomy' => 'category']) === 1, 'new_unknown_parent_fixture');
get_term($terms['shared'], 'category');
verify($wpdb->insert($wpdb->term_taxonomy, ['term_id' => $terms['shared'], 'taxonomy' => 'post_tag', 'description' => 'TESTONLY shared ' . $run, 'parent' => 0, 'count' => 0]) === 1, 'new_ambiguous_term_taxonomy_fixture');
foreach (['cycle-a', 'cycle-b', 'unknown-parent', 'shared'] as $name) {
    verify(\NotePress\Guards\protected_term($terms[$name]) &&
        !current_user_can('edit_term', $terms[$name]) && !current_user_can('delete_term', $terms[$name]), 'fresh_invalid_hierarchy_or_ambiguous_identity_rejected_' . $name);
}
$checks['cycles_unknown_parents_and_shared_term_identity_fail_closed'] = true;

require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
require_once ABSPATH . 'wp-admin/includes/list-table.php';
final class BulkBlocked extends \RuntimeException {}
$die_handler = static function () {
    return static function ($message, $title, $args) {
        throw new BulkBlocked((string) $message, (int) ($args['response'] ?? 0));
    };
};
$previous_request = $_REQUEST;
$previous_screen = get_current_screen();
$previous_hook = $GLOBALS['hook_suffix'] ?? null;
add_filter('wp_die_handler', $die_handler);
$bulk = static function ($taxonomy, $ids, $actions = ['action' => 'delete']) {
    $_REQUEST = $actions + ['taxonomy' => $taxonomy, 'delete_tags' => $ids];
    $GLOBALS['hook_suffix'] = 'edit-tags.php';
    set_current_screen('edit-' . $taxonomy);
    try {
        do_action('load-edit-tags.php');
        return false;
    } catch (BulkBlocked $failure) {
        verify($failure->getCode() === 403 && str_contains($failure->getMessage(), 'NotePress'), 'bulk_dies_with_protection_403');
        return true;
    }
};
try {
    $bulk_before = term_state([$terms['bulk-category'], $terms['managed-category']]);
    verify($bulk('category', [$terms['bulk-category'], $terms['managed-category']]), 'bulk_mixed_selection_rejected_before_first_delete');
    verify($bulk('post_tag', [$terms['unused-tag'], $terms['managed-tag']], ['action' => 'bulk-delete']), 'bulk_explicit_action_rejects_mixed_tag_selection');
    verify(term_state([$terms['bulk-category'], $terms['managed-category']]) === $bulk_before, 'bulk_rejection_preserves_unprotected_first_selection_and_managed_child');
    verify($bulk('category', [$terms['managed-tag']]) && $bulk('category', ['invalid-id']), 'bulk_taxonomy_mismatch_and_invalid_id_rejected');
    verify(!$bulk('category', [$terms['managed-category']], ['action' => 'editedtag']), 'non_bulk_action_not_intercepted');
    verify(!$bulk('category', [$terms['bulk-category'], $terms['unused-category']]), 'all_unrelated_bulk_selection_allowed');
    foreach (['bulk-category', 'unused-category'] as $name) {
        verify(get_term_meta($terms[$name], '_notepress_test_run', true) === $run &&
            wp_delete_term($terms[$name], 'category') === true, 'allowed_bulk_deletes_only_new_unused_terms_' . $name);
    }
} finally {
    remove_filter('wp_die_handler', $die_handler);
    $_REQUEST = $previous_request;
    $GLOBALS['hook_suffix'] = $previous_hook;
    if ($previous_screen) {
        set_current_screen($previous_screen);
    } else {
        unset($GLOBALS['current_screen'], $GLOBALS['taxnow'], $GLOBALS['typenow']);
    }
}
$checks['core_list_table_bulk_preflight_checks_entire_selection_before_deletion'] = true;

$simulate_absence = static function ($query) use ($wpdb) {
    if (str_contains($query, "SELECT 1 FROM {$wpdb->postmeta} m JOIN {$wpdb->posts}") &&
        str_contains($query, "m.meta_key='_notepress_owner'")) {
        return 'SELECT 1 WHERE 1=0';
    }
    return $query;
};
add_filter('query', $simulate_absence);
try {
    verify(current_user_can('edit_term', $terms['managed-category']) &&
        current_user_can('delete_term', $terms['cycle-a']), 'simulated_marker_absence_preserves_core_without_hierarchy_rejection');
} finally {
    remove_filter('query', $simulate_absence);
}
verify(!current_user_can('edit_term', $terms['managed-category']), 'marker_absence_is_not_cached_after_records_become_visible');
$checks['simulated_no_owner_marker_early_exit_is_not_cached'] = true;

$fail_lookup = static function ($query) {
    if (str_contains($query, 'SELECT DISTINCT p.ID') && str_contains($query, 'term_taxonomy_id IN')) {
        throw new \RuntimeException('TESTONLY relationship lookup unavailable');
    }
    return $query;
};
add_filter('query', $fail_lookup);
try {
    verify(!current_user_can('edit_term', $terms['plain-category']), 'relationship_lookup_failure_returns_denied_capability_without_throwing');
} finally {
    remove_filter('query', $fail_lookup);
}
verify(current_user_can('edit_term', $terms['plain-category']), 'unrelated_term_remains_editable_after_lookup_recovers');
$checks['relationship_lookup_failure_fails_closed_without_changing_core_permissions'] = true;

echo wp_json_encode([
    'TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run, 'wordpress' => $wp_version, 'php' => PHP_VERSION,
    'actor' => (int) $actor, 'role' => $role, 'posts' => $posts, 'terms' => $terms, 'checks' => $checks,
    'limits' => 'Real core object capabilities/REST dispatch and synthetic admin screen/list-table preflight only; no HTTP authentication, nonce or GUI acceptance. Marker absence and query failure are explicit query-filter simulations. No trusted-PHP taxonomy write veto, media protection, ownership writer or adoption race lock. New TESTONLY fixtures retained except explicitly deleted new terms.',
]) . "\n";
