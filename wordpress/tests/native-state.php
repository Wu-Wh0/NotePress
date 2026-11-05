<?php
declare(strict_types=1);

namespace NotePress\Tests\NativeState;

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || home_url('/') !== 'http://127.0.0.1:18086/' ||
    !function_exists('NotePress\\Snapshot\\read_native_state') ||
    hash_file('sha256', (new \ReflectionFunction('NotePress\\Snapshot\\read_native_state'))->getFileName()) !==
        hash_file('sha256', dirname(__DIR__) . '/notepress/snapshot.php')) {
    throw new \RuntimeException('TESTONLY installed native-state candidate required');
}

function verify($condition, $reason) {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function refused($result, $code, $status = 422) {
    verify(is_wp_error($result) && $result->get_error_code() === 'notepress_' . $code &&
        $result->get_error_data()['status'] === $status, 'typed_refusal_' . $code);
}

global $wpdb, $wp_version;
$run = 'np-native-' . bin2hex(random_bytes(5));
$actors = [];
foreach (['owner', 'other'] as $label) {
    $actor = wp_insert_user(['user_login' => $run . '-' . $label,
        'user_pass' => bin2hex(random_bytes(24)), 'role' => 'author']);
    verify(!is_wp_error($actor), 'new_synthetic_actor');
    $actors[$label] = (int) $actor;
}
wp_set_current_user($actors['owner']);
$posts = [];
foreach (['own', 'foreign'] as $label) {
    $post = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft',
        'post_author' => $actors[$label === 'own' ? 'owner' : 'other'],
        'post_title' => 'TESTONLY ' . $run, 'post_content' => 'TESTONLY body'], true);
    verify(!is_wp_error($post) && $post > 0, 'new_synthetic_post');
    $posts[$label] = (int) $post;
    verify(add_post_meta($post, '_notepress_test_run', $run, true) !== false, 'new_fixture_marker');
}
$post_id = $posts['own'];
$site = \NotePress\site_binding()['id'];
$term = wp_insert_term('TESTONLY ' . $run, 'post_tag', ['description' => 'TESTONLY term']);
verify(!is_wp_error($term), 'new_term');
$term_id = (int) $term['term_id'];
verify(!is_wp_error(wp_set_object_terms($post_id, [$term_id], 'post_tag')), 'new_term_relationship');
$uploads = wp_upload_dir();
verify(empty($uploads['error']) && wp_mkdir_p($uploads['basedir'] . '/' . $run), 'new_media_directory');
$relative = $run . '/synthetic.png';
$path = $uploads['basedir'] . '/' . $relative;
$image_bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jE9sAAAAASUVORK5CYII=', true);
verify(file_put_contents($path, $image_bytes) === strlen($image_bytes), 'new_image');
$attachment = wp_insert_attachment(['post_title' => 'TESTONLY ' . $run,
    'post_author' => $actors['owner'], 'post_status' => 'inherit', 'post_mime_type' => 'image/png'], $path, $post_id, true);
verify(!is_wp_error($attachment) && $attachment > 0, 'new_attachment');
$attachment = (int) $attachment;
wp_update_attachment_metadata($attachment, ['file' => $relative, 'width' => 1, 'height' => 1, 'sizes' => []]);
$html = '<p>TESTONLY body</p><img class="wp-image-' . $attachment . '" src="' .
    rtrim($uploads['baseurl'], '/') . '/' . $relative . '">';
verify($wpdb->update($wpdb->posts, ['post_content' => $html], ['ID' => $post_id]) === 1, 'owned_native_body');
clean_post_cache($post_id);
$work_base = \NotePress\Storage\read_work($site, $post_id);
verify(!is_wp_error($work_base), 'old_work_base');
$work = \NotePress\Storage\save_work([
    'action' => 'save-internal-work', 'site' => $site, 'actor' => $actors['owner'], 'post' => $post_id,
    'operation_id' => $run . '-retained', 'expected_revision' => 0, 'base' => $work_base['base'],
    'snapshot' => ['markdown' => 'TESTONLY retained private work', 'title' => 'TESTONLY work',
        'excerpt' => '', 'media' => [], 'terms' => []],
]);
verify(!is_wp_error($work), 'retained_work');
$state = static function () use ($wpdb, $posts, $attachment, $term_id, $path) {
    $parents = implode(',', array_values($posts));
    $rows = $wpdb->get_results("SELECT * FROM {$wpdb->posts} WHERE ID IN ($parents,$attachment) OR post_parent IN ($parents) ORDER BY ID", ARRAY_A);
    $ids = implode(',', array_column($rows, 'ID'));
    return hash('sha256', serialize([
        $rows,
        $wpdb->get_results("SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ($ids) ORDER BY meta_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN ($ids) ORDER BY object_id,term_taxonomy_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->terms} WHERE term_id=$term_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_taxonomy} WHERE term_id=$term_id", ARRAY_A),
        $wpdb->get_results('SELECT * FROM ' . \NotePress\Storage\table() . ' ORDER BY actor_id,operation_id', ARRAY_A),
        hash_file('sha256', $path),
    ]));
};
$observe = static function ($binding_site = null, $id = null) use ($state, $site, $post_id) {
    $before = $state();
    $result = \NotePress\Snapshot\read_native_state($binding_site ?? $site, $id ?? $post_id);
    verify($state() === $before, 'native_read_preserves_article_work_terms_media_and_operations');
    return $result;
};
$accepted = static function () use ($observe, $site, $post_id) {
    $result = $observe();
    verify(!is_wp_error($result) && $result['schema'] === 'np-native-state-v1' &&
        $result['write_authorized'] === false && $result['snapshot']->site === $site &&
        $result['snapshot']->post_id === $post_id, 'native_response_binding');
    return $result;
};
$checks = [];
$public = \NotePress\Snapshot\read($site, $post_id);
verify(!is_wp_error($public), 'legacy_public_available');
$first = $accepted();
verify($first['snapshot']->domain === 'notepress-native-state' &&
    $first['snapshot']->schema === 'np-native-state-v1' &&
    $first['snapshot']->content_rules === $public['snapshot']->content_rules &&
    \NotePress\Snapshot\canonical($first['snapshot']->native) === \NotePress\Snapshot\canonical($public['snapshot']->native) &&
    \NotePress\Snapshot\canonical($first['snapshot']->terms) === \NotePress\Snapshot\canonical($public['snapshot']->terms) &&
    \NotePress\Snapshot\canonical($first['snapshot']->media) === \NotePress\Snapshot\canonical($public['snapshot']->media) &&
    !property_exists($first['snapshot'], 'owner') && !property_exists($first['snapshot'], 'source') &&
    $first['snapshot']->native->ID === $post_id &&
    $first['snapshot']->media[0]->id === $attachment &&
    $first['fingerprint'] === 'np-native-state-v1:sha256:' .
        hash('sha256', \NotePress\Snapshot\canonical($first['snapshot'])), 'complete_distinct_native_domain');
$after_native = \NotePress\Snapshot\read($site, $post_id);
verify(!is_wp_error($after_native) && $after_native['fingerprint'] === $public['fingerprint'] &&
    \NotePress\Snapshot\canonical($after_native['snapshot']) === \NotePress\Snapshot\canonical($public['snapshot']) &&
    str_starts_with($public['fingerprint'], 'np-public-v1:sha256:') &&
    $first['fingerprint'] !== $public['fingerprint'], 'old_public_bytes_unchanged');
$checks['native_domain_preserves_all_supported_state_and_old_public_bytes'] = true;

$original = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A);
foreach (['post_title', 'post_content', 'post_excerpt', 'post_content_filtered', 'post_name'] as $field) {
    verify($wpdb->update($wpdb->posts, [$field => $original[$field] . ' TESTONLY changed'], ['ID' => $post_id]) === 1, 'owned_field_change');
    clean_post_cache($post_id);
    verify($accepted()['fingerprint'] !== $first['fingerprint'] &&
        get_post($post_id)->post_modified === $original['post_modified'], 'native_change_without_time_change_' . $field);
    verify($wpdb->update($wpdb->posts, [$field => $original[$field]], ['ID' => $post_id]) === 1, 'restore_owned_field');
    clean_post_cache($post_id);
}
verify($wpdb->update($wpdb->term_taxonomy, ['description' => 'TESTONLY changed term'], ['term_id' => $term_id]) === 1, 'owned_term_change');
verify($accepted()['fingerprint'] !== $first['fingerprint'], 'native_digest_binds_term_state');
verify($wpdb->update($wpdb->term_taxonomy, ['description' => 'TESTONLY term'], ['term_id' => $term_id]) === 1, 'restore_owned_term');
verify(file_put_contents($path, $image_bytes . 'TESTONLY') === strlen($image_bytes) + 8, 'owned_image_change');
verify($accepted()['fingerprint'] !== $first['fingerprint'], 'native_digest_binds_media_bytes');
verify(file_put_contents($path, $image_bytes) === strlen($image_bytes), 'restore_owned_image');
verify($accepted()['fingerprint'] === $first['fingerprint'], 'restored_native_state');
$checks['native_post_terms_and_media_changes_invalidate_digest'] = true;

$reserved = static function ($key, $value) use ($wpdb, $post_id, $run) {
    verify(get_post_meta($post_id, '_notepress_test_run', true) === $run &&
        in_array($key, ['_notepress_owner', '_notepress_public_source'], true), 'reserved_owned_fixture');
    verify($wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id=%d AND BINARY meta_key=%s", $post_id, $key)) !== false, 'owned_control_remove');
    if ($value !== null) {
        verify($wpdb->insert($wpdb->postmeta, ['post_id' => $post_id, 'meta_key' => $key, 'meta_value' => $value]) === 1, 'owned_control_insert');
    }
    wp_cache_delete($post_id, 'post_meta');
};
foreach ([1, 2] as $epoch) {
    $reserved('_notepress_owner', wp_json_encode(['schema' => 'np-owner-v1', 'writer' => 'notepress',
        'epoch' => $epoch, 'state' => 'active']));
    verify($accepted()['fingerprint'] === $first['fingerprint'], 'owner_epoch_not_in_native_digest');
    $managed = \NotePress\Snapshot\read($site, $post_id);
    verify(!is_wp_error($managed) && $managed['snapshot']->owner->epoch === $epoch &&
        $managed['fingerprint'] !== $public['fingerprint'], 'legacy_owner_binding_remains');
}
$checks['owner_epoch_changes_leave_native_digest_and_old_public_meaning_distinct'] = true;
$reserved('_notepress_owner', '{}');
refused($observe(), 'snapshot_owner_unavailable');
$reserved('_notepress_owner', null);
$reserved('_notepress_public_source', 'TESTONLY retained unknown Markdown');
refused($observe(), 'source_version_unavailable');
$reserved('_notepress_public_source', null);
refused($observe($site, (string) $post_id), 'snapshot_binding');
refused($observe($site, $posts['foreign']), 'internal_binding_forbidden', 403);
refused($observe('np-home-sha256:' . str_repeat('0', 64)), 'internal_binding_forbidden', 403);
wp_set_current_user(0);
refused($observe(), 'internal_binding_forbidden', 403);
wp_set_current_user($actors['owner']);
$checks['invalid_binding_permissions_and_unsupported_source_refuse'] = true;

$calls = 0;
$during = static function ($link, $post) use (&$calls, $post_id, $path, $image_bytes) {
    if ($post->ID === $post_id && ++$calls === 2) {
        verify(file_put_contents($path, $image_bytes . 'TESTONLY') === strlen($image_bytes) + 8, 'simulated_concurrent_owned_image_change');
    }
    return $link;
};
$before_race = $state();
add_filter('post_link', $during, 10, 2);
try {
    refused(\NotePress\Snapshot\read_native_state($site, $post_id), 'snapshot_unstable');
} finally {
    remove_filter('post_link', $during, 10);
    verify(file_put_contents($path, $image_bytes) === strlen($image_bytes), 'restore_after_owned_race');
}
verify($state() === $before_race && $accepted()['fingerprint'] === $first['fingerprint'], 'restored_after_unstable_observation');
$checks['unstable_collection_returns_no_native_success'] = true;
$features = \NotePress\capabilities()['features'];
foreach (['trusted_markdown', 'work_read', 'save_work', 'import', 'preview', 'preview_receipt', 'publish', 'media_write'] as $feature) {
    verify($features[$feature] === false, 'capability_unchanged_' . $feature);
}
$checks['native_observation_never_authorizes_source_preview_or_writes'] = true;
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'actors' => $actors, 'posts' => $posts,
    'work_id' => $work['work_id'], 'attachment' => $attachment, 'term_id' => $term_id,
    'checks' => $checks, 'limits' => 'Internal native observation only; no source association, persistence, lifecycle, HTTP/UI, preview or CAS qualification. Synthetic fixtures retained.']) . "\n";
