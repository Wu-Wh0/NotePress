<?php
declare(strict_types=1);

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work, read_operation, request_hash, tables, version};

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || home_url('/') !== 'http://127.0.0.1:18086/' ||
    !function_exists('NotePress\\PairedWork\\save_work') ||
    hash_file('sha256', (new \ReflectionFunction('NotePress\\PairedWork\\save_work'))->getFileName()) !==
        hash_file('sha256', dirname(__DIR__) . '/notepress/paired-work.php')) {
    throw new \RuntimeException('TESTONLY installed paired-work candidate required');
}

function verify($condition, $reason) {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function refusal($value, $code, $status = 409) {
    verify(is_wp_error($value) && $value->get_error_code() === 'notepress_internal_' . $code &&
        $value->get_error_data()['status'] === $status, 'typed_refusal_' . $code);
}

if (($argv[1] ?? '') === 'preview-rotation-worker') {
    $job = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    wp_set_current_user($job['actor']);
    verify(wp_get_current_user()->user_login === $job['run'] . '-keyadmin' &&
        current_user_can('manage_options'), 'owned_synthetic_rotation_administrator');
    $started = microtime(true);
    $result = \NotePress\Preview\rotate_key();
    echo wp_json_encode(['started' => $started, 'finished' => microtime(true),
        'rotated' => !is_wp_error($result)]) . "\n";
    exit;
}
if (($argv[1] ?? '') === 'worker') {
    $job = json_decode(fgets(STDIN), true, 32, JSON_THROW_ON_ERROR);
    wp_set_current_user($job['request']['actor']);
    verify(get_post_meta($job['request']['post'], '_notepress_test_run', true) === $job['run'], 'child_owned_fixture');
    if ($job['hold']) {
        $hold = static function ($query) use ($job) {
            if (str_starts_with($query, 'INSERT INTO ' . tables()['versions']) ||
                str_starts_with($query, "UPDATE " . tables()['articles'] . " SET state='released'")) {
                echo "READY\n";
                flush();
                if ($job['permission_barrier'] ?? false) {
                    verify(trim(fgets(STDIN) ?: '') === 'CONTINUE', 'writer_permission_barrier_released');
                } else {
                    usleep(($job['key_wait'] ?? false) ? 2000000 : 800000);
                }
            }
            return $query;
        };
        add_filter('query', $hold);
    }
    $started = microtime(true);
    $result = save_work($job['request'], $job['permission_barrier'] ?? false);
    echo wp_json_encode(['started' => $started, 'finished' => microtime(true),
        'result' => is_wp_error($result) ? ['error' => $result->get_error_code()] : $result]) . "\n";
    exit;
}

if (($argv[1] ?? '') === 'permission-worker') {
    $job = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $user = new \WP_User($job['actor']);
    verify($user->user_login === $job['run'] . '-owner', 'permission_worker_owned_synthetic_actor');
    verify($wpdb->query('SET SESSION innodb_lock_wait_timeout=5') !== false, 'permission_worker_wait_budget');
    echo 'READY ' . (int) $wpdb->get_var('SELECT CONNECTION_ID()') . "\n";
    flush();
    $started = microtime(true);
    $capability_update = false;
    $capability_errno = null;
    $observe = static function ($query) use ($wpdb, $user, &$capability_update, &$capability_errno) {
        if ($capability_update) {
            $capability_errno = $wpdb->dbh->errno;
        }
        $capability_update = str_starts_with($query, "UPDATE `{$wpdb->usermeta}` SET") &&
            str_contains($query, $wpdb->prepare('`meta_key` = %s', $user->cap_key));
        return $query;
    };
    add_filter('query', $observe);
    $user->set_role('subscriber');
    remove_filter('query', $observe);
    if ($capability_update) {
        $capability_errno = $wpdb->dbh->errno;
    }
    clean_user_cache($user->ID);
    $fresh = new \WP_User($user->ID);
    echo wp_json_encode(['started' => $started, 'finished' => microtime(true),
        'roles' => $fresh->roles, 'can_edit' => $fresh->has_cap('edit_posts'),
        'capability_errno' => $capability_errno]) . "\n";
    exit;
}

if (($argv[1] ?? '') === 'preview-key-cas') {
    require __DIR__ . '/preview.php';
    exit;
}

if (($argv[1] ?? '') === 'operation-terminal-worker') {
    require __DIR__ . '/operation-terminal.php';
    exit;
}

if (in_array($argv[1] ?? '', ['operation-terminal', 'permissions', 'permissions-context', 'permission-meta-key', 'http-writer',
    'author-editor', 'author-refusal', 'author-editor-fixture'], true) && getenv('NOTEPRESS_HTTP_ACTOR')) {
    throw new \RuntimeException('TESTONLY permission cases require newly generated actors');
}

global $wpdb, $wp_version;
$run = 'np-paired-' . bin2hex(random_bytes(5));
$actors = [];
foreach (['owner', 'other'] as $label) {
    $configured = $label === 'owner' ? getenv('NOTEPRESS_HTTP_ACTOR') : false;
    if ($configured !== false && $configured !== '') {
        $actor = filter_var($configured, FILTER_VALIDATE_INT);
        verify(is_int($actor) && $actor > 0 && user_can($actor, 'edit_posts') && !user_can($actor, 'manage_options'),
            'explicit_synthetic_http_author');
    } else {
        $actor = wp_insert_user(['user_login' => $run . '-' . $label,
            'user_pass' => bin2hex(random_bytes(24)), 'role' => 'author']);
    }
    verify(!is_wp_error($actor), 'new_synthetic_actor');
    $actors[$label] = (int) $actor;
}
wp_set_current_user($actors['owner']);
$posts = [];
foreach (['primary', 'rollback', 'legacy', 'concurrent', 'foreign'] as $label) {
    $post = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft',
        'post_author' => $actors[$label === 'foreign' ? 'other' : 'owner'],
        'post_title' => 'TESTONLY ' . $run . '-' . $label, 'post_content' => 'TESTONLY native body'], true);
    verify(!is_wp_error($post) && $post > 0, 'new_synthetic_post');
    verify(add_post_meta($post, '_notepress_test_run', $run, true) !== false, 'new_fixture_marker');
    $posts[$label] = (int) $post;
}
$post_id = $posts['primary'];
$site = \NotePress\site_binding()['id'];
$term = wp_insert_term('TESTONLY ' . $run, 'post_tag', ['description' => 'TESTONLY work-only term']);
verify(!is_wp_error($term), 'new_term');
$term_id = (int) $term['term_id'];
$uploads = wp_upload_dir();
verify(empty($uploads['error']) && wp_mkdir_p($uploads['basedir'] . '/' . $run), 'new_image_directory');
$images = [];
$paths = [];
$image_labels = ($argv[1] ?? '') === 'media-guards' ? ['public', 'work', 'unrelated'] : ['public', 'work'];
foreach ($image_labels as $label) {
    $relative = $run . '/' . $label . '.png';
    $path = $uploads['basedir'] . '/' . $relative;
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jE9sAAAAASUVORK5CYII=', true);
    verify(file_put_contents($path, $bytes) === strlen($bytes), 'new_image_bytes');
    $image = wp_insert_attachment(['post_title' => 'TESTONLY ' . $run . '-' . $label,
        'post_author' => $actors['owner'], 'post_status' => 'inherit', 'post_mime_type' => 'image/png'], $path, $post_id, true);
    verify(!is_wp_error($image) && $image > 0, 'new_attachment');
    $images[$label] = (int) $image;
    $paths[] = $path;
    wp_update_attachment_metadata($image, ['file' => $relative, 'width' => 1, 'height' => 1, 'sizes' => []]);
}
$public_html = '<p>TESTONLY native body</p><img class="wp-image-' . $images['public'] . '" src="' .
    rtrim($uploads['baseurl'], '/') . '/' . $run . '/public.png">';
verify($wpdb->update($wpdb->posts, ['post_content' => $public_html], ['ID' => $post_id]) === 1, 'own_public_image');
clean_post_cache($post_id);
$native_before = \NotePress\Storage\row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id));
$request_for = static function ($post, $suffix) use ($run, $site, $actors, $term_id, $images) {
    $current = \NotePress\Snapshot\read_native_state($site, $post);
    verify(!is_wp_error($current), 'new_native_baseline');
    $request = [
        'schema' => 'np-work-request-v1', 'action' => 'adopt-work', 'site' => $site,
        'actor' => $actors['owner'], 'post' => $post, 'operation_id' => $run . '-' . $suffix,
        'expected_epoch' => 0, 'expected_revision' => 0, 'base' => $current['fingerprint'],
        'content' => ['markdown' => "TESTONLY **full source**\r\n\n\$x^2\$\n\n![work](notepress-media:" . $images['work'] . ')',
            'title' => "完整标题\r\n第二行", 'excerpt' => 'TESTONLY excerpt',
            'terms' => ['category' => [], 'post_tag' => [$term_id]]],
    ];
    $prepared = \NotePress\Content\prepare($site, $post, $request['content']);
    verify(!is_wp_error($prepared), 'new_prepared_content_binding');
    $request['expected_content_digest'] = $prepared['content_digest'];
    return $request;
};
$state = static function () use ($wpdb, $posts, $images, $actors, $paths, $term_id) {
    $parents = implode(',', array_values($posts));
    $ids = $parents . ',' . implode(',', $images);
    $data = [
        $wpdb->get_results("SELECT * FROM {$wpdb->posts} WHERE ID IN ($ids) OR post_parent IN ($parents) ORDER BY ID", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ($ids) ORDER BY meta_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN ($ids) ORDER BY object_id,term_taxonomy_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->terms} WHERE term_id=$term_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_taxonomy} WHERE term_id=$term_id", ARRAY_A),
    ];
    foreach (tables() as $kind => $name) {
        $order = match ($kind) {
            'versions' => 'post_id,writer_epoch,revision',
            'references' => 'post_id,writer_epoch,attachment_id',
            default => 'post_id',
        };
        $data[] = $wpdb->get_results("SELECT * FROM $name WHERE post_id IN ($parents) ORDER BY $order", ARRAY_A);
    }
    $data[] = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . \NotePress\Storage\table() .
        ' WHERE actor_id IN (%d,%d) ORDER BY actor_id,operation_id', $actors['owner'], $actors['other']), ARRAY_A);
    $data[] = array_map(static fn($path) => is_file($path) ? hash_file('sha256', $path) : null, $paths);
    verify($wpdb->last_error === '', 'fixture_state_read');
    return hash('sha256', serialize($data));
};
if (($argv[1] ?? '') === 'operation-terminal') {
    require __DIR__ . '/operation-terminal.php';
    exit;
}
if (in_array($argv[1] ?? '', ['media-guards', 'media-reentry'], true)) {
    require __DIR__ . '/media-guards.php';
    exit;
}
if (($argv[1] ?? '') === 'reconciliation') {
    require __DIR__ . '/reconciliation.php';
    exit;
}
if (($argv[1] ?? '') === 'preview') {
    require __DIR__ . '/preview.php';
    exit;
}
if (($argv[1] ?? '') === 'qualified-publication') {
    require __DIR__ . '/qualified-publication.php';
    exit;
}
if (($argv[1] ?? '') === 'http-preview') {
    require __DIR__ . '/http-preview.php';
    exit;
}
if (($argv[1] ?? '') === 'theme-preview') {
    require __DIR__ . '/theme-preview.php';
    exit;
}
if (($argv[1] ?? '') === 'http-writer') {
    require __DIR__ . '/http-writer.php';
    exit;
}
if (in_array($argv[1] ?? '', ['author-editor', 'author-refusal', 'author-editor-fixture'], true)) {
    require __DIR__ . '/author-editor.php';
    exit;
}
if (in_array($argv[1] ?? '', ['permissions', 'permissions-context', 'permission-meta-key'], true)) {
    require __DIR__ . '/permissions.php';
    exit;
}
if (($argv[1] ?? '') === 'owner-epoch') {
    require __DIR__ . '/owner-epoch.php';
    exit;
}
if (($argv[1] ?? '') === 'publication') {
    require __DIR__ . '/publication.php';
    exit;
}
if (($argv[1] ?? '') === 'authority-gap') {
    $adopt = $request_for($post_id, 'gap-adopt');
    $adopted = save_work($adopt);
    verify(!is_wp_error($adopted), 'gap_owned_complete_work');
    $legacy_context = \NotePress\Storage\read_work($site, $posts['legacy']);
    $legacy = ['action' => 'save-internal-work', 'actor' => $actors['owner'], 'site' => $site,
        'post' => $posts['legacy'], 'operation_id' => $run . '-gap-legacy', 'expected_revision' => 0,
        'base' => $legacy_context['base'], 'snapshot' => ['markdown' => 'TESTONLY historical text',
            'title' => 'TESTONLY historical title', 'excerpt' => '', 'media' => [], 'terms' => []]];
    $historical = \NotePress\Storage\save_work($legacy);
    verify(!is_wp_error($historical), 'legacy_unmanaged_writer_still_works');
    $new_legacy = $legacy;
    $new_legacy['post'] = $post_id;
    $new_legacy['operation_id'] = $run . '-gap-old-writer';
    $new_legacy['base'] = \NotePress\Storage\read_work($site, $post_id)['base'];
    $owner_row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_notepress_owner'", $post_id), ARRAY_A);
    verify($owner_row && $wpdb->delete($wpdb->postmeta, ['meta_id' => (int) $owner_row['meta_id']]) === 1,
        'remove_only_new_fixture_owner_marker');
    clean_post_cache($post_id);
    $missing_marker = $state();
    $next = $adopt;
    $next['action'] = 'save-work';
    $next['expected_epoch'] = 1;
    $next['expected_revision'] = 1;
    $next['operation_id'] = $run . '-gap-new-writer';
    refusal(save_work($next), 'owner_authority_unavailable');
    refusal(read_work($site, $post_id), 'owner_authority_unavailable');
    refusal(\NotePress\Storage\save_work($new_legacy), 'paired_writer_required');
    verify($state() === $missing_marker, 'both_writers_refuse_without_changing_any_record');
    verify($wpdb->insert($wpdb->postmeta, $owner_row) === 1, 'restore_same_fixture_marker_row');
    clean_post_cache($post_id);
    $legacy_marker = $owner_row;
    unset($legacy_marker['meta_id']);
    $legacy_marker['post_id'] = $posts['legacy'];
    verify($wpdb->insert($wpdb->postmeta, $legacy_marker) === 1, 'mark_only_new_legacy_fixture');
    clean_post_cache($posts['legacy']);
    $before_replay = $state();
    verify(\NotePress\Storage\save_work($legacy) === $historical && $state() === $before_replay,
        'historical_operation_replay_precedes_new_writer_rejection');
    echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
        'wordpress' => $wp_version, 'php' => PHP_VERSION, 'actors' => $actors, 'posts' => $posts,
        'images' => $images, 'term' => $term_id,
        'checks' => ['missing_marker_keeps_persistent_authority_and_both_writers_closed' => true,
            'unmanaged_legacy_save_and_exact_historical_replay_remain_compatible' => true],
        'limits' => 'Focused authority-gap regression only; unchanged complete-work transaction evidence reused. No external writer/lifecycle/publication acceptance. Synthetic fixtures retained.']) . "\n";
    exit;
}
$checks = [];
$request = $request_for($post_id, 'adopt');
$created = save_work($request);
verify(!is_wp_error($created) && $created['writer_epoch'] === 1 && $created['revision'] === 1, 'adopt_complete_work');
$first = version($site, $post_id, $actors['owner'], $request['operation_id']);
$first_bytes = \NotePress\Storage\encode($first);
verify($first['content']->title === "完整标题\n第二行" && count($first['content']->formulas) === 1 &&
    str_contains($first['content']->html, '<math ') && $first['content']->terms[0]->term_id === $term_id &&
    $first['native']->native->post_content === $public_html, 'complete_source_and_native_retained');
$references = $wpdb->get_results('SELECT * FROM ' . tables()['references'] . ' WHERE post_id=' . $post_id . ' ORDER BY attachment_id', ARRAY_A);
verify(count($references) === 2 && (int) $references[0]['attachment_id'] === $images['public'] &&
    $references[0]['public_reference'] === '1' && $references[0]['work_reference'] === '0' &&
    (int) $references[1]['attachment_id'] === $images['work'] && $references[1]['public_reference'] === '0' &&
    $references[1]['work_reference'] === '1', 'public_work_union');
verify(read_work($site, $post_id)['comparison'] === 'matches' &&
    read_work($site, $post_id)['public_source'] === null &&
    \NotePress\Storage\row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)) === $native_before,
    'work_does_not_publish_or_manufacture_provenance');
$updated_request = $request;
$updated_request['action'] = 'save-work';
$updated_request['expected_epoch'] = 1;
$updated_request['expected_revision'] = 1;
$updated_request['operation_id'] = $run . '-update';
$updated_request['content']['markdown'] = 'TESTONLY second complete work without a work image';
$updated_request['expected_content_digest'] =
    \NotePress\Content\prepare($site, $post_id, $updated_request['content'])['content_digest'];
$updated = save_work($updated_request);
verify(!is_wp_error($updated) && $updated['revision'] === 2 &&
    \NotePress\Storage\encode(version($site, $post_id, $actors['owner'], $request['operation_id'])) === $first_bytes &&
    count($wpdb->get_results('SELECT * FROM ' . tables()['references'] . ' WHERE post_id=' . $post_id, ARRAY_A)) === 1,
    'immutable_first_version_and_current_union');
$saved = $state();
verify(save_work($request) === $created && read_operation($site, $post_id, $request['operation_id'], request_hash($request)) === $created &&
    read_work($site, $post_id)['work']['revision'] === 2 && $state() === $saved, 'old_exact_result_does_not_rewind');
$lf_request = $request;
$lf_request['content']['title'] = str_replace("\r\n", "\n", $lf_request['content']['title']);
verify(request_hash($lf_request) === request_hash($request), 'request_uses_existing_canonical_lf_rules');
$checks['complete_immutable_history_union_and_exact_historical_results'] = true;

$next = $updated_request;
$next['operation_id'] = $run . '-next';
$next['expected_revision'] = 2;
foreach (['expected_epoch' => 0, 'expected_revision' => 1,
    'expected_content_digest' => 'np-content-v2:sha256:' . str_repeat('a', 64),
    'base' => 'np-native-state-v1:sha256:' . str_repeat('a', 64)] as $key => $value) {
    $invalid = $next;
    $invalid[$key] = $value;
    refusal(save_work($invalid), match ($key) {
        'expected_epoch' => 'epoch_conflict', 'expected_revision' => 'revision_conflict',
        'expected_content_digest' => 'content_conflict', default => 'base_conflict',
    });
    verify($state() === $saved, 'conflict_preserves_every_record');
}
$invalid = $request;
$invalid['content']['excerpt'] = 'TESTONLY changed original payload';
refusal(save_work($invalid), 'operation_payload_conflict');
refusal(read_operation($site, $post_id, $request['operation_id'], str_repeat('0', 64)), 'operation_payload_conflict');
refusal(read_operation($site, $posts['rollback'], $request['operation_id'], request_hash($request)), 'operation_binding_conflict');
refusal(read_operation($site, $post_id, $run . '-absent', request_hash($request)), 'pending', 503);
refusal(read_operation($site, $post_id, $request['operation_id'], null), 'invalid_request', 422);
$invalid = $next;
$invalid['actor'] = $actors['other'];
refusal(save_work($invalid), 'binding_forbidden', 403);
$invalid = $next;
$invalid['post'] = $posts['foreign'];
refusal(save_work($invalid), 'binding_forbidden', 403);
$invalid = $next;
$invalid['unexpected'] = true;
refusal(save_work($invalid), 'invalid_request', 422);
$invalid = $next;
$invalid['content']['markdown'] = '$\input{TESTONLY}$';
$invalid_result = save_work($invalid);
verify(is_wp_error($invalid_result) && $invalid_result->get_error_code() === 'notepress_tex_command' &&
    $state() === $saved, 'invalid_content_never_persists');
$checks['binding_epoch_revision_base_payload_and_validation_refuse_without_writes'] = true;

$rollback = $request_for($posts['rollback'], 'rollback');
$image_title = $wpdb->get_var($wpdb->prepare("SELECT post_title FROM {$wpdb->posts} WHERE ID=%d", $images['work']));
verify($wpdb->update($wpdb->posts, ['post_title' => 'TESTONLY changed selected work image'], ['ID' => $images['work']]) === 1,
    'change_work_only_resource');
$changed_resource = $state();
refusal(save_work($rollback), 'content_conflict');
verify($state() === $changed_resource, 'changed_work_resource_cannot_reuse_intent');
verify($wpdb->update($wpdb->posts, ['post_title' => $image_title], ['ID' => $images['work']]) === 1,
    'restore_work_only_resource');
$checks['complete_content_intent_binds_work_only_media_state'] = true;
$rollback_before = $state();
$fault = static function ($query) {
    return str_starts_with($query, 'INSERT INTO ' . tables()['articles']) ? 'TESTONLY invalid article write' : $query;
};
add_filter('query', $fault);
try {
    refusal(save_work($rollback), 'database_failed', 500);
} finally {
    remove_filter('query', $fault);
}
verify($state() === $rollback_before && read_work($site, $posts['rollback'])['work'] === null, 'version_owner_refs_result_rollback');
$checks['injected_failure_rolls_back_owner_full_version_references_pointer_and_result'] = true;

$after_commit = false;
$lost = static function ($query) use (&$after_commit) {
    if ($query === 'COMMIT') {
        $after_commit = true;
    } elseif ($after_commit && str_starts_with($query, 'SELECT * FROM ' . \NotePress\Storage\table())) {
        throw new \RuntimeException('TESTONLY lost post-commit readback');
    }
    return $query;
};
add_filter('query', $lost);
try {
    refusal(save_work($next), 'pending', 503);
} finally {
    remove_filter('query', $lost);
}
$recovered = read_operation($site, $post_id, $next['operation_id'], request_hash($next));
verify(!is_wp_error($recovered) && $recovered['revision'] === 3, 'exact_unknown_result_recovered');
$recovered_state = $state();
verify(save_work($next) === $recovered && $state() === $recovered_state, 'same_operation_does_not_duplicate');
$checks['unknown_commit_recovers_original_complete_result_without_replacement'] = true;

$original = $wpdb;
$original_connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
$killed = 0;
$disconnect = static function ($query) use ($original, $original_connection, &$killed) {
    global $wpdb;
    if (!$killed && str_starts_with($query, 'INSERT INTO ' . tables()['versions'])) {
        verify($wpdb instanceof \NotePress\Storage\TransactionDatabase, 'kill_scoped_connection_only');
        $killed = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        verify($killed !== $original_connection && $killed > 0, 'separate_connection');
        verify($original->query('KILL CONNECTION ' . $killed) !== false, 'kill_owned_test_connection');
    }
    return $query;
};
add_filter('query', $disconnect);
try {
    refusal(save_work($rollback), 'pending', 503);
} finally {
    remove_filter('query', $disconnect);
}
verify($killed > 0 && $wpdb === $original && $state() === $recovered_state &&
    (int) $wpdb->get_var('SELECT CONNECTION_ID()') === $original_connection, 'no_reconnect_or_partial_dml');
$checks['killed_dedicated_connection_cannot_reconnect_and_commit_partial_work'] = true;

$legacy_context = \NotePress\Storage\read_work($site, $posts['legacy']);
$legacy = ['action' => 'save-internal-work', 'actor' => $actors['owner'], 'site' => $site, 'post' => $posts['legacy'],
    'operation_id' => $run . '-legacy', 'expected_revision' => 0, 'base' => $legacy_context['base'],
    'snapshot' => ['markdown' => 'TESTONLY retained legacy text', 'title' => 'TESTONLY old work',
        'excerpt' => '', 'media' => [], 'terms' => []]];
verify(!is_wp_error(\NotePress\Storage\save_work($legacy)), 'new_legacy_fixture');
$legacy_before = $state();
refusal(save_work($request_for($posts['legacy'], 'no-backfill')), 'legacy_work_requires_reconciliation');
verify($state() === $legacy_before, 'no_legacy_backfill');
$old_writer = $legacy;
$old_writer['post'] = $post_id;
$old_writer['operation_id'] = $run . '-old-writer';
$old_writer['base'] = \NotePress\Storage\read_work($site, $post_id)['base'];
refusal(\NotePress\Storage\save_work($old_writer), 'paired_writer_required');
$reference_row = $wpdb->get_row('SELECT * FROM ' . tables()['references'] . ' WHERE post_id=' . $post_id, ARRAY_A);
verify($wpdb->delete(tables()['references'], ['post_id' => $post_id]) === 1, 'corrupt_own_reference_fixture');
refusal(read_work($site, $post_id), 'reference_index_unavailable');
verify($wpdb->insert(tables()['references'], $reference_row) === 1 && $state() === $legacy_before, 'restore_own_reference_fixture');
$checks['legacy_work_is_not_backfilled_and_incomplete_authority_or_index_refuses'] = true;

$late_title = 'TESTONLY late native request that never loaded NotePress';
verify($wpdb->update($wpdb->posts, ['post_title' => $late_title], ['ID' => $post_id]) === 1, 'simulate_late_native_commit');
clean_post_cache($post_id);
$diverged_before = $state();
$observed = read_work($site, $post_id);
verify(!is_wp_error($observed) && $observed['comparison'] === 'changed' && !$observed['write_authorized'] &&
    $observed['public_source'] === null && $observed['work']['revision'] === 3 && $state() === $diverged_before,
    'retain_work_and_classify_native_divergence_without_rebase');
$stale = $next;
$stale['operation_id'] = $run . '-stale-native';
$stale['expected_revision'] = 3;
$stale['base'] = $observed['current']['fingerprint'];
refusal(save_work($stale), 'base_conflict');
verify(save_work($request) === $created && $state() === $diverged_before &&
    \NotePress\Storage\encode(version($site, $post_id, $actors['owner'], $request['operation_id'])) === $first_bytes,
    'divergence_cannot_renew_old_base_or_destroy_history');
$checks['late_native_changes_invalidate_current_alignment_and_require_explicit_reconciliation'] = true;

$parallel = $request_for($posts['concurrent'], 'parallel-adopt');
verify(!is_wp_error(save_work($parallel)), 'parallel_initial_adoption');
$parallel['action'] = 'save-work';
$parallel['expected_epoch'] = 1;
$parallel['expected_revision'] = 1;
$children = [];
foreach ([true, false] as $hold) {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, 'worker'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'parallel_process');
    $job = $parallel;
    $job['operation_id'] = $run . ($hold ? '-parallel-first' : '-parallel-second');
    fwrite($pipes[0], wp_json_encode(['run' => $run, 'request' => $job, 'hold' => $hold]) . "\n");
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], 15);
    if ($hold) {
        verify(trim(fgets($pipes[1])) === 'READY', 'parallel_row_lock_barrier');
    }
    $children[] = [$process, $pipes];
}
$results = [];
foreach ($children as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0 && $stderr === '', 'parallel_clean_exit');
    $results[] = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
}
verify($results[1]['started'] < $results[0]['finished'] && $results[0]['started'] < $results[1]['finished'] &&
    ($results[0]['result']['revision'] ?? null) === 2 &&
    ($results[1]['result']['error'] ?? null) === 'notepress_internal_revision_conflict' &&
    read_work($site, $posts['concurrent'])['work']['revision'] === 2 &&
    (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . tables()['versions'] . ' WHERE post_id=' . $posts['concurrent']) === 2,
    'controlled_writers_serialize_without_duplicate_versions');
$checks['overlapping_controlled_writers_serialize_and_reject_stale_revision'] = true;
$features = \NotePress\capabilities()['features'];
verify($features['save_work'] === true && $features['publish'] === true && $features['media_write'] === true &&
    $features['import'] === false && $features['trusted_markdown'] === false, 'current_capability_contract');
$before = $state();
try {
    foreach ([0 => 401, $actors['other'] => 403] as $actor => $status) {
        wp_set_current_user($actor);
        $selected = new \WP_REST_Request('GET', '/notepress/v1/posts/' . $post_id . '/work');
        $selected->set_url_params(['id' => (string) $post_id]);
        $denial = \NotePress\readable_post($selected);
        verify(is_wp_error($denial) && $denial->get_error_data()['status'] === $status, 'selected_route_refuses_actor');
    }
    wp_set_current_user($actors['other']);
    wp_get_current_user()->add_cap('edit_posts', false);
    $denial = \NotePress\authenticate();
    verify(is_wp_error($denial) && $denial->get_error_data()['status'] === 403, 'missing_edit_capability_refused');
} finally {
    (new \WP_User($actors['other']))->remove_cap('edit_posts');
    wp_set_current_user($actors['owner']);
}
verify($state() === $before, 'capability_advertising_grants_no_selected_access_or_writes');
$checks['current_capability_contract_keeps_authentication_object_and_edit_capability_checks'] = true;
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'actors' => $actors, 'posts' => $posts,
    'images' => $images, 'term' => $term_id, 'checks' => $checks,
    'limits' => 'Internal full-work transactions only. No publication provenance, external HTTP/HTTPS, media mutation guard, release/epoch handoff, preview, lifecycle or paired UI acceptance. Synthetic fixtures retained.']) . "\n";
