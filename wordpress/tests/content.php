<?php
declare(strict_types=1);

namespace NotePress\Tests\Content;

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || home_url('/') !== 'http://127.0.0.1:18086/' ||
    !function_exists('NotePress\\Content\\prepare') ||
    hash_file('sha256', (new \ReflectionFunction('NotePress\\Content\\prepare'))->getFileName()) !==
        hash_file('sha256', dirname(__DIR__) . '/notepress/content.php')) {
    throw new \RuntimeException('TESTONLY installed content candidate required');
}

function verify($condition, $reason) {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

global $wpdb, $wp_version;
$run = 'np-content-' . bin2hex(random_bytes(5));
$actors = [];
foreach (['owner', 'other'] as $name) {
    $actor = wp_insert_user(['user_login' => $run . '-' . $name,
        'user_pass' => bin2hex(random_bytes(24)), 'role' => 'author']);
    verify(!is_wp_error($actor), 'new_synthetic_author');
    $actors[$name] = (int) $actor;
}
wp_set_current_user($actors['owner']);
$posts = [];
foreach (['own', 'foreign'] as $name) {
    $post = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft',
        'post_author' => $actors[$name === 'own' ? 'owner' : 'other'],
        'post_title' => 'TESTONLY ' . $run . ' ' . $name, 'post_content' => 'TESTONLY unchanged public'], true);
    verify(!is_wp_error($post) && $post > 0, 'new_synthetic_post');
    $posts[$name] = (int) $post;
    verify(add_post_meta($post, '_notepress_test_run', $run, true) !== false, 'fixture_marker');
}
$term_ids = [];
foreach (['category', 'post_tag'] as $taxonomy) {
    foreach ([1, 2] as $index) {
        $term = wp_insert_term('TESTONLY ' . $run . '-' . $taxonomy . '-' . $index, $taxonomy,
            ['description' => 'TESTONLY retained term']);
        verify(!is_wp_error($term), 'new_synthetic_term');
        $term_ids[$taxonomy][] = (int) $term['term_id'];
    }
}
verify(!is_wp_error(wp_set_object_terms($posts['own'], [$term_ids['category'][0]], 'category')), 'fixture_relation');
$site = \NotePress\site_binding()['id'];
$before_work = \NotePress\Storage\read_work($site, $posts['own']);
$work = \NotePress\Storage\save_work([
    'action' => 'save-internal-work', 'site' => $site, 'actor' => $actors['owner'], 'post' => $posts['own'],
    'operation_id' => $run . '-retained', 'expected_revision' => 0, 'base' => $before_work['base'],
    'snapshot' => ['markdown' => 'TESTONLY old private work', 'title' => 'TESTONLY old title',
        'excerpt' => '', 'media' => [], 'terms' => []],
]);
verify(!is_wp_error($work), 'retained_work_fixture');
$uploads = wp_upload_dir();
verify(empty($uploads['error']) && wp_mkdir_p($uploads['basedir'] . '/' . $run), 'new_media_directory');
$relative = $run . '/synthetic.png';
$path = $uploads['basedir'] . '/' . $relative;
$image_bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jE9sAAAAASUVORK5CYII=', true);
verify(file_put_contents($path, $image_bytes) === strlen($image_bytes), 'new_media_file');
$attachment = wp_insert_attachment(['post_title' => 'TESTONLY ' . $run, 'post_author' => $actors['owner'],
    'post_status' => 'inherit', 'post_mime_type' => 'image/png'], $path, 0, true);
verify(!is_wp_error($attachment), 'new_media_attachment');
$attachment = (int) $attachment;
wp_update_attachment_metadata($attachment, ['width' => 1, 'height' => 1, 'file' => $relative, 'sizes' => []]);
$state = static function () use ($wpdb, $posts, &$term_ids, $attachment, $path) {
    $parents = implode(',', array_values($posts));
    $rows = $wpdb->get_results("SELECT * FROM {$wpdb->posts} WHERE ID IN ($parents,$attachment) OR post_parent IN ($parents) ORDER BY ID", ARRAY_A);
    $ids = implode(',', array_column($rows, 'ID'));
    $terms = implode(',', array_merge(...array_values($term_ids)));
    return hash('sha256', serialize([
        $rows,
        $wpdb->get_results("SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ($ids) ORDER BY meta_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN ($ids) ORDER BY object_id,term_taxonomy_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->terms} WHERE term_id IN ($terms) ORDER BY term_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_taxonomy} WHERE term_id IN ($terms) ORDER BY term_taxonomy_id", ARRAY_A),
        $wpdb->get_results('SELECT * FROM ' . \NotePress\Storage\table() . ' ORDER BY actor_id,operation_id', ARRAY_A),
        hash_file('sha256', $path),
    ]));
};
$observe = static function ($value, $binding_site = null, $post = null) use ($state, $site, $posts) {
    $before = $state();
    $result = \NotePress\Content\prepare($binding_site ?? $site, $post ?? $posts['own'], $value);
    verify($state() === $before, 'preparation_preserves_article_work_terms_media_and_operations');
    return $result;
};
$prepared = static function ($value) use ($observe, $actors, $posts, $site) {
    $result = $observe($value);
    verify(!is_wp_error($result), 'content_prepared');
    verify($result['schema'] === 'np-prepared-content-v1' && $result['site'] === $site &&
        $result['actor'] === $actors['owner'] && $result['post'] === $posts['own'] &&
        $result['write_authorized'] === false &&
        preg_match('/\Anp-content-v2:sha256:[a-f0-9]{64}\z/', $result['content_digest']), 'prepared_binding_and_domain');
    return $result;
};
$refused = static function ($value, $code, $status = 422) use ($observe) {
    $result = $observe($value);
    verify(is_wp_error($result) && $result->get_error_code() === $code &&
        $result->get_error_data()['status'] === $status, 'typed_content_refusal_' . $code);
};
$value = ['markdown' => "TESTONLY **Markdown**\r\n\n公式 \$x^2\$",
    'title' => "独立标题\r\n第二行", 'excerpt' => 'TESTONLY excerpt',
    'terms' => ['category' => $term_ids['category'], 'post_tag' => $term_ids['post_tag']]];
$checks = [];
$first = $prepared($value);
verify($first['content']->title === "独立标题\n第二行" && count($first['content']->terms) === 4 &&
    count($first['content']->formulas) === 1 && str_contains($first['content']->html, '<math '), 'complete_manifest');
foreach (['markdown', 'title', 'excerpt'] as $field) {
    $changed = $value;
    $changed[$field] .= ' changed';
    verify($prepared($changed)['content_digest'] !== $first['content_digest'], 'complete_digest_binds_' . $field);
}
$changed = $value;
$changed['terms']['post_tag'] = [];
verify($prepared($changed)['content_digest'] !== $first['content_digest'], 'complete_digest_binds_term_selection');
$permuted = $value;
$permuted['terms'] = ['post_tag' => array_reverse($term_ids['post_tag']), 'category' => array_reverse($term_ids['category'])];
$permuted['markdown'] = str_replace("\r\n", "\n", $permuted['markdown']);
$permuted['title'] = str_replace("\r\n", "\n", $permuted['title']);
verify($prepared($permuted)['content_digest'] === $first['content_digest'], 'deterministic_lf_and_term_order');
$render_only = \NotePress\Render\render($value['markdown']);
verify(str_starts_with($render_only['content_digest'], 'np-content-v1:sha256:') &&
    $render_only['content_digest'] !== $first['content_digest'], 'render_digest_remains_distinct');
$checks['complete_digest_binds_all_text_and_term_selection_with_canonical_order'] = true;

$changed = wp_update_term($term_ids['post_tag'][0], 'post_tag', ['description' => 'TESTONLY changed description']);
verify(!is_wp_error($changed) && $prepared($value)['content_digest'] !== $first['content_digest'], 'complete_digest_binds_term_state');
$checks['resolved_term_metadata_participates_in_complete_digest'] = true;

foreach ([null, [], array_diff_key($value, ['excerpt' => true]), $value + ['html' => '<p>client</p>']] as $invalid) {
    $refused($invalid, 'notepress_content_input');
}
foreach ([
    ['category' => [], 'post_tag' => [], 'unknown' => []],
    ['category' => '1', 'post_tag' => []],
    ['category' => [(string) $term_ids['category'][0]], 'post_tag' => []],
    ['category' => [0], 'post_tag' => []],
    ['category' => [$term_ids['category'][0], $term_ids['category'][0]], 'post_tag' => []],
] as $invalid) {
    $changed = $value;
    $changed['terms'] = $invalid;
    $refused($changed, 'notepress_content_terms');
}
$changed = $value;
$changed['terms']['category'] = [PHP_INT_MAX];
$refused($changed, 'notepress_content_term_unavailable');
$changed['terms']['category'] = [$term_ids['post_tag'][0]];
$refused($changed, 'notepress_content_term_unavailable');
$changed = $value;
$changed['markdown'] = "\xff";
$refused($changed, 'notepress_internal_invalid_text');
$changed['markdown'] = "\0";
$refused($changed, 'notepress_internal_invalid_text');
$changed['markdown'] = str_repeat('x', 262144);
$refused($changed, 'notepress_internal_text_limit', 413);
$changed['markdown'] = '$\input{TESTONLY}$';
$refused($changed, 'notepress_tex_command');
$checks['incomplete_invalid_terms_text_and_render_errors_return_no_success'] = true;

$denied_term = $term_ids['category'][0];
$deny = static function ($caps, $cap, $actor, $args) use ($denied_term) {
    return $cap === 'assign_term' && ($args[0] ?? null) === $denied_term ? ['do_not_allow'] : $caps;
};
add_filter('map_meta_cap', $deny, 99, 4);
try {
    $refused($value, 'notepress_content_term_forbidden', 403);
} finally {
    remove_filter('map_meta_cap', $deny, 99);
}
foreach ([[$site, $posts['foreign']], ['np-home-sha256:' . str_repeat('0', 64), $posts['own']]] as [$bound_site, $post]) {
    $result = $observe($value, $bound_site, $post);
    verify(is_wp_error($result) && $result->get_error_code() === 'notepress_internal_binding_forbidden', 'foreign_binding_refused');
}
wp_set_current_user(0);
$refused($value, 'notepress_internal_binding_forbidden', 403);
wp_set_current_user($actors['owner']);
$checks['current_actor_site_object_and_individual_term_permissions_are_required'] = true;

$image_value = $value;
$image_value['markdown'] = '![TESTONLY](notepress-media:' . $attachment . ')';
$image = $prepared($image_value);
verify($image['content']->media[0]->id === $attachment &&
    $image['content']->media[0]->source->sha256 === hash('sha256', $image_bytes), 'validated_media_manifest');
verify(file_put_contents($path, $image_bytes . 'TESTONLY') === strlen($image_bytes) + 8, 'change_only_new_fixture_bytes');
verify($prepared($image_value)['content_digest'] !== $image['content_digest'], 'complete_digest_binds_media_bytes');
verify(file_put_contents($path, $image_bytes) === strlen($image_bytes), 'restore_owned_fixture_image_bytes');
$image_value['markdown'] = '![TESTONLY](https://example.invalid/not-fetched.png)';
$refused($image_value, 'notepress_unsupported_media');
$checks['canonical_media_bytes_are_bound_and_external_media_refuses'] = true;

$empty = ['markdown' => '', 'title' => '', 'excerpt' => '', 'terms' => ['category' => [], 'post_tag' => []]];
$zero = $prepared($empty);
verify($zero['content']->markdown === '' && $zero['content']->terms === [] && $zero['content']->media === [], 'explicit_empty_is_complete');
foreach (range(3, 128) as $index) {
    $term = wp_insert_term('TESTONLY ' . $run . '-boundary-' . $index, 'category');
    verify(!is_wp_error($term), 'new_boundary_term');
    $term_ids['category'][] = (int) $term['term_id'];
}
$boundary = $empty;
$boundary['terms']['category'] = $term_ids['category'];
verify(count($prepared($boundary)['content']->terms) === 128, 'exact_term_count_supported');
$boundary['terms']['category'][] = $term_ids['category'][0];
$refused($boundary, 'notepress_content_term_limit', 413);
verify(!is_wp_error(wp_update_term($term_ids['post_tag'][0], 'post_tag', ['description' => str_repeat('x', 2097152)])), 'owned_metadata_budget_fixture');
$refused($value, 'notepress_content_manifest_limit', 413);
verify(!is_wp_error(wp_update_term($term_ids['post_tag'][0], 'post_tag', ['description' => 'TESTONLY changed description'])), 'restore_owned_term_description');
$checks['explicit_empty_and_exact_or_excess_term_and_manifest_budgets'] = true;

verify(get_post_meta($posts['own'], '_notepress_test_run', true) === $run &&
    $wpdb->insert($wpdb->postmeta, ['post_id' => $posts['own'], 'meta_key' => '_notepress_public_source',
        'meta_value' => 'TESTONLY arbitrary retained Markdown']) === 1, 'owned_untrusted_source_fixture');
$prepared($value);
$features = \NotePress\capabilities()['features'];
foreach (['trusted_markdown', 'work_read', 'save_work', 'import', 'preview', 'preview_receipt', 'publish', 'media_write'] as $feature) {
    verify($features[$feature] === false, 'capability_remains_disabled_' . $feature);
}
$checks['arbitrary_source_and_preparation_never_authorize_source_or_writes'] = true;
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'actors' => $actors, 'posts' => $posts,
    'work_id' => $work['work_id'], 'attachment' => $attachment, 'term_ids' => $term_ids,
    'checks' => $checks, 'limits' => 'Internal complete-content preparation only. No source publication association, write, preview qualification, HTTP, lifecycle or CAS claim. Synthetic fixtures retained.']) . "\n";
