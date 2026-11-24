<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || !in_array(parse_url(home_url('/'), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('TESTONLY loopback database required');
}
if (!function_exists('NotePress\\Storage\\authorize')) {
    require dirname(__DIR__) . '/notepress/notepress.php';
} elseif (!function_exists('NotePress\\Snapshot\\read')) {
    require dirname(__DIR__) . '/notepress/snapshot.php';
}
if (hash_file('sha256', (new ReflectionFunction('NotePress\\Snapshot\\read'))->getFileName()) !==
    hash_file('sha256', dirname(__DIR__) . '/notepress/snapshot.php')) {
    throw new RuntimeException('TESTONLY installed snapshot differs');
}

use function NotePress\Snapshot\{read, canonical};

function check($condition, $reason) {
    if (!$condition) {
        throw new RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function rejected($result, $code) {
    check(is_wp_error($result) && $result->get_error_code() === 'notepress_' . $code, $code);
}

function throws_snapshot($callback, $reason) {
    try {
        $callback();
        throw new RuntimeException('TESTONLY accepted ' . $reason);
    } catch (\NotePress\Snapshot\Failure $failure) {
        check($failure->getMessage() === $reason, $reason);
    }
}

function png($width, $height, $red) {
    $chunk = static fn($name, $bytes) => pack('N', strlen($bytes)) . $name . $bytes . pack('N', crc32($name . $bytes));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)) .
        $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat(chr($red) . "\0\0", $width), $height))) . $chunk('IEND', '');
}

$checks = [];
check(canonical((object) ['z' => 1, 'a' => 2]) === '{"a":"2","z":"1"}', 'canonical_sorted_decimal_strings');
check(canonical((object) ['2' => 'second', '10' => 'first']) === '{"10":"first","2":"second"}', 'canonical_ascii_numeric_map_keys');
$control_expected = <<<'JSON'
"\u0000\u0009\u000a\u000a\"\\/中"
JSON;
check(canonical("\0\t\n\r\"\\/中") === $control_expected, 'canonical_control_bytes_unicode_and_slash');
check(canonical((object) []) === '{}' && canonical([]) === '[]' && canonical(null) === 'null' && canonical('') === '""' &&
    canonical((object) []) !== canonical((object) ['value' => null]) &&
    canonical([1, true, null]) !== canonical([true, 1, null]) &&
    canonical("e\u{301}") !== canonical("\u{e9}") && canonical(' x ') !== canonical('x'), 'canonical_presence_lists_no_trim_or_nfkc');
foreach ([1.5, new DateTimeImmutable(), ['map' => 'implicit']] as $invalid) {
    throws_snapshot(static fn() => canonical($invalid), 'snapshot_type');
}
throws_snapshot(static fn() => canonical("\xff"), 'snapshot_utf8');
throws_snapshot(static fn() => canonical((object) ['中文' => true]), 'snapshot_key');
$cycle = new stdClass();
$cycle->cycle = $cycle;
throws_snapshot(static fn() => canonical($cycle), 'snapshot_depth');
$checks['canonical_golden_types_presence_controls_and_order'] = true;

global $wpdb;
$run = 'np-snapshot-' . bin2hex(random_bytes(5));
$actors = [];
foreach (['owner', 'other'] as $label) {
    $actor = wp_insert_user(['user_login' => $run . '-' . $label, 'user_pass' => bin2hex(random_bytes(24)), 'role' => 'author']);
    check(!is_wp_error($actor), 'new_synthetic_actor');
    $actors[$label] = (int) $actor;
}
wp_set_current_user($actors['owner']);
$post_id = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_author' => get_current_user_id(),
    'post_title' => 'TESTONLY ' . $run, 'post_content' => 'TESTONLY source'], true);
check(!is_wp_error($post_id) && $post_id > 0, 'new_synthetic_post');
update_post_meta($post_id, '_notepress_test_run', $run);
$owned = static function () use ($post_id, $run) {
    check(get_post_meta($post_id, '_notepress_test_run', true) === $run, 'owned_fixture_only');
};
$testonly_reserved_meta = static function ($key, $value, $append = false) use ($owned, $post_id) {
    global $wpdb;
    $owned();
    $post = get_post($post_id);
    check($post && $post->ID === $post_id && in_array($key, ['_notepress_owner', '_notepress_public_source'], true) &&
        ($value === null || is_string($value)), 'testonly_reserved_meta_scope');
    $select = $wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND BINARY meta_key=%s ORDER BY meta_id", $post_id, $key);
    $before = $wpdb->get_col($select);
    check($wpdb->last_error === '', 'testonly_reserved_meta_read');
    if (!$append) {
        check($wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id=%d AND BINARY meta_key=%s", $post_id, $key)) === count($before), 'testonly_reserved_meta_remove');
    }
    if ($value !== null) {
        check($wpdb->insert($wpdb->postmeta, ['post_id' => $post_id, 'meta_key' => $key, 'meta_value' => $value]) === 1, 'testonly_reserved_meta_insert');
    }
    wp_cache_delete($post_id, 'post_meta');
    $expected = $append ? $before : [];
    if ($value !== null) {
        $expected[] = $value;
    }
    check($wpdb->get_col($select) === $expected && $wpdb->last_error === '', 'testonly_reserved_meta_readback');
};
$site = \NotePress\site_binding()['id'];
$uploads = wp_upload_dir();
check(!$uploads['error'], 'uploads_available');
$directory = 'notepress-testonly-' . $run;
$folder = $uploads['basedir'] . '/' . $directory;
check(wp_mkdir_p($folder), 'new_fixture_directory');
$source_bytes = png(3, 2, 20);
$variant_bytes = png(1, 1, 30);
file_put_contents($folder . '/source.png', $source_bytes);
file_put_contents($folder . '/tiny.png', $variant_bytes);
file_put_contents($folder . '/unreferenced.bin', 'TESTONLY invalid unrelated image');
$relative = $directory . '/source.png';
$source_url = rtrim($uploads['baseurl'], '/') . '/' . $relative;
$variant_url = rtrim($uploads['baseurl'], '/') . '/' . $directory . '/tiny.png';
$attachment = wp_insert_attachment(['post_author' => get_current_user_id(), 'post_status' => 'inherit', 'post_mime_type' => 'image/png',
    'post_title' => 'TESTONLY image ' . $run], $folder . '/source.png', $post_id, true);
check(!is_wp_error($attachment) && $attachment > 0, 'new_attachment');
$metadata = ['file' => $relative, 'width' => 3, 'height' => 2, 'sizes' => [
    'thumbnail' => ['file' => 'tiny.png', 'width' => 1, 'height' => 1, 'mime-type' => 'image/png'],
    'unused' => ['file' => 'missing-unused.png', 'width' => 99, 'height' => 99, 'mime-type' => 'image/png'],
]];
update_post_meta($attachment, '_wp_attachment_metadata', $metadata);
update_post_meta($attachment, '_wp_attachment_image_alt', 'TESTONLY alt');
update_post_meta($post_id, '_thumbnail_id', $attachment);
$html = '<picture><source srcset="' . $variant_url . ' 1x"><img class="wp-image-' . $attachment .
    '" src="' . $source_url . '" srcset="' . $variant_url . ' 1w, ' . $source_url . ' 3w"></picture>';
$wpdb->update($wpdb->posts, ['post_content' => $html, 'post_content_filtered' => 'TESTONLY untrusted legacy Markdown'], ['ID' => $post_id]);
$category = wp_insert_term('TESTONLY category ' . $run, 'category', ['slug' => $run . '-category']);
$tag = wp_insert_term('TESTONLY tag ' . $run, 'post_tag', ['slug' => $run . '-tag']);
check(!is_wp_error($category) && !is_wp_error($tag), 'new_terms');
wp_set_object_terms($post_id, [(int) $category['term_id']], 'category');
wp_set_object_terms($post_id, [(int) $tag['term_id']], 'post_tag');
$http_calls = 0;
$no_network = static function () use (&$http_calls) {
    $http_calls++;
    throw new RuntimeException('TESTONLY unexpected network');
};
add_filter('pre_http_request', $no_network);
$baseline = read($site, $post_id);
check(!is_wp_error($baseline) && $baseline['schema'] === 'np-public-v1' &&
    $baseline['fingerprint'] === 'np-public-v1:sha256:' . hash('sha256', canonical($baseline['snapshot'])), 'exact_snapshot_digest');
$snapshot = $baseline['snapshot'];
check($snapshot->source->exists === false && $snapshot->source->markdown === null &&
    $snapshot->native->post_content_filtered === 'TESTONLY untrusted legacy Markdown' && !$snapshot->owner->managed, 'missing_source_not_inferred');
check(count($snapshot->media) === 1 && $snapshot->media[0]->id === $attachment &&
    count($snapshot->media[0]->variants) === 1 && $snapshot->media[0]->variants[0]->name === 'thumbnail' &&
    $snapshot->media[0]->source->width === 3 && $snapshot->media[0]->variants[0]->width === 1 &&
    !str_contains(canonical($snapshot), $folder), 'actual_image_picture_srcset_featured_without_paths');
check(read($site, $post_id)['fingerprint'] === $baseline['fingerprint'], 'stable_repeated_read');
$checks['complete_native_terms_media_and_missing_source_snapshot'] = true;
$native_before = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A);
foreach ([
    'post_title' => 'TESTONLY changed title', 'post_excerpt' => 'changed excerpt', 'post_content' => $html . "\n ",
    'post_content_filtered' => 'changed untrusted source', 'post_name' => $run . '-slug',
    'guid' => home_url('/?testonly=' . $run), 'post_date' => '2026-01-02 03:04:05', 'post_date_gmt' => '2026-01-02 03:04:05',
    'post_modified' => '2026-02-03 04:05:06', 'post_modified_gmt' => '2026-02-03 04:05:06',
    'post_parent' => $post_id + 1000, 'menu_order' => -2, 'comment_status' => 'closed', 'ping_status' => 'closed', 'post_status' => 'publish',
] as $field => $changed) {
    $owned();
    if ((string) $changed === $native_before[$field]) {
        $changed = in_array($field, ['ping_status', 'comment_status'], true) ? 'open' : $changed;
    }
    $wpdb->update($wpdb->posts, [$field => $changed], ['ID' => $post_id]);
    $result = read($site, $post_id);
    check(!is_wp_error($result) && $result['fingerprint'] !== $baseline['fingerprint'], 'protected_native_' . $field);
    $wpdb->update($wpdb->posts, [$field => $native_before[$field]], ['ID' => $post_id]);
}
$checks['protected_native_fields_change_fingerprint'] = true;
foreach (['comment_count' => 7, 'pinged' => 'TESTONLY ignored', 'to_ping' => 'TESTONLY ignored'] as $field => $changed) {
    $wpdb->update($wpdb->posts, [$field => $changed], ['ID' => $post_id]);
}
update_post_meta($post_id, '_testonly_unrelated', 'not part of fingerprint');
$work_id = wp_insert_post(['post_type' => 'notepress_work', 'post_status' => 'private', 'post_parent' => $post_id,
    'post_author' => get_current_user_id(), 'post_title' => 'TESTONLY unrelated work ' . $run], true);
check(!is_wp_error($work_id), 'new_unrelated_work');
update_post_meta($work_id, '_notepress_internal_work', ['revision' => 999]);
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->term_taxonomy} SET count=count+1 WHERE term_taxonomy_id=%d", $category['term_taxonomy_id']));
file_put_contents($folder . '/unreferenced.bin', 'TESTONLY changed unrelated bytes');
check(read($site, $post_id)['fingerprint'] === $baseline['fingerprint'], 'ignored_fields_and_no_directory_scan');
$checks['unrelated_meta_counts_work_and_files_stay_stable'] = true;
$term_name = $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->terms} WHERE term_id=%d", $category['term_id']));
$wpdb->update($wpdb->terms, ['name' => 'TESTONLY renamed category'], ['term_id' => $category['term_id']]);
check(read($site, $post_id)['fingerprint'] !== $baseline['fingerprint'], 'fresh_term_rename');
$wpdb->update($wpdb->terms, ['name' => $term_name], ['term_id' => $category['term_id']]);
$wpdb->update($wpdb->term_relationships, ['term_order' => 2], ['object_id' => $post_id, 'term_taxonomy_id' => $tag['term_taxonomy_id']]);
check(read($site, $post_id)['fingerprint'] !== $baseline['fingerprint'], 'relationship_order');
$wpdb->update($wpdb->term_relationships, ['term_order' => 0], ['object_id' => $post_id, 'term_taxonomy_id' => $tag['term_taxonomy_id']]);
update_post_meta($attachment, '_wp_attachment_image_alt', '');
check(read($site, $post_id)['fingerprint'] !== $baseline['fingerprint'], 'fresh_alt');
update_post_meta($attachment, '_wp_attachment_image_alt', 'TESTONLY alt');
file_put_contents($folder . '/tiny.png', png(1, 1, 80));
check(read($site, $post_id)['fingerprint'] !== $baseline['fingerprint'], 'variant_bytes');
file_put_contents($folder . '/tiny.png', $variant_bytes);
file_put_contents($folder . '/source.png', png(3, 2, 90));
check(read($site, $post_id)['fingerprint'] !== $baseline['fingerprint'], 'canonical_source_bytes');
file_put_contents($folder . '/source.png', $source_bytes);
$checks['fresh_term_relationship_alt_source_and_variant_bytes_change'] = true;
$testonly_reserved_meta('_notepress_public_source', '{"schema":"future"}');
rejected(read($site, $post_id), 'source_version_unavailable');
$testonly_reserved_meta('_notepress_public_source', null);
$record = ['schema' => 'np-owner-v1', 'writer' => 'notepress', 'epoch' => 1, 'state' => 'active'];
$testonly_reserved_meta('_notepress_owner', wp_json_encode($record));
$managed = read($site, $post_id);
check(!is_wp_error($managed) && $managed['snapshot']->owner->managed && $managed['snapshot']->owner->epoch === 1, 'explicit_owner_record');
$record['epoch'] = 2;
$record['state'] = 'frozen';
$testonly_reserved_meta('_notepress_owner', wp_json_encode($record));
check(read($site, $post_id)['fingerprint'] !== $managed['fingerprint'], 'owner_epoch_state');
$record['writer'] = 'unknown';
$testonly_reserved_meta('_notepress_owner', wp_json_encode($record));
rejected(read($site, $post_id), 'snapshot_owner_unavailable');
$testonly_reserved_meta('_notepress_owner', null);
$testonly_reserved_meta('_notepress_owner', wp_json_encode(['schema' => 'np-owner-v1', 'writer' => 'notepress', 'epoch' => 1, 'state' => 'active']), true);
$testonly_reserved_meta('_notepress_owner', '{}', true);
rejected(read($site, $post_id), 'snapshot_duplicate_meta');
$testonly_reserved_meta('_notepress_owner', null);
$checks['owner_epoch_unknown_duplicate_and_source_marker_boundaries'] = true;
$wpdb->update($wpdb->posts, ['post_password' => 'TESTONLY not a real password'], ['ID' => $post_id]);
check(is_wp_error(read($site, $post_id)), 'password_rejected');
$wpdb->update($wpdb->posts, ['post_password' => ''], ['ID' => $post_id]);
wp_set_current_user($actors['other']);
check(is_wp_error(read($site, $post_id)), 'other_actor_rejected');
wp_set_current_user($actors['owner']);
check(is_wp_error(read('wrong-site', $post_id)), 'other_site_rejected');
$checks['password_actor_and_site_rejected'] = true;
throws_snapshot(static fn() => \NotePress\Snapshot\srcset($source_url . ',' . $variant_url . ' 1x'), 'snapshot_srcset');
foreach ([
    '<video poster="' . $source_url . '"></video>',
    '<svg><image href="' . $source_url . '"></image></svg>',
    '<p style="background-image:url(' . $source_url . ')">text</p>',
    '<table background="' . $source_url . '"><tr><td>x</td></tr></table>',
] as $unsupported) {
    $wpdb->update($wpdb->posts, ['post_content' => $unsupported], ['ID' => $post_id]);
    rejected(read($site, $post_id), 'snapshot_unsupported_resource');
}
foreach (['[gallery]', '<code>[gallery]</code>', '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->'] as $dynamic) {
    $wpdb->update($wpdb->posts, ['post_content' => $dynamic], ['ID' => $post_id]);
    rejected(read($site, $post_id), 'snapshot_dynamic_content');
}
$wpdb->update($wpdb->posts, ['post_content' => '<p><a href="https://example.invalid/">link</a></p><code>&#91;gallery&#93;</code><p>[[gallery]]</p><pre>&lt;!-- wp:paragraph --&gt;</pre>'], ['ID' => $post_id]);
check(!is_wp_error(read($site, $post_id)), 'ordinary_link_and_core_escaped_literal_content');
$wpdb->update($wpdb->posts, ['post_content' => '<img src="' . $source_url . '" srcset="' . $source_url . ' 3w">'], ['ID' => $post_id]);
$url_only = read($site, $post_id);
check(!is_wp_error($url_only) && $url_only['snapshot']->media[0]->id === $attachment &&
    $url_only['snapshot']->media[0]->variants === [], 'exact_url_identity_without_scanning_size_files');
foreach (['<img src="', str_repeat('<div>', 512) . $html . str_repeat('</div>', 512)] as $malformed) {
    $wpdb->update($wpdb->posts, ['post_content' => $malformed], ['ID' => $post_id]);
    rejected(read($site, $post_id), 'snapshot_html_state');
}
$wpdb->update($wpdb->posts, ['post_content' => '<img class="wp-image-' . $attachment . '" src="' . $source_url . '">'], ['ID' => $post_id]);
rejected(read($site, $post_id), 'snapshot_dynamic_srcset_unavailable');
$canonical_image = '<img src="' . $source_url . '" alt="TESTONLY">';
$wpdb->update($wpdb->posts, ['post_content' => $canonical_image . $canonical_image], ['ID' => $post_id]);
$canonical_only = read($site, $post_id);
check(!is_wp_error($canonical_only) && count($canonical_only['snapshot']->media) === 1 &&
    $canonical_only['snapshot']->media[0]->id === $attachment &&
    !str_contains(wp_filter_content_tags($canonical_image), ' srcset='), 'canonical_images_with_sizes_do_not_activate_core_srcset');
$wpdb->update($wpdb->posts, ['post_content' => '<img src="' . $source_url . '" alt="WP-IMAGE-' . $attachment . '">'], ['ID' => $post_id]);
rejected(read($site, $post_id), 'snapshot_dynamic_srcset_unavailable');
$checks['unsupported_resources_dynamic_content_and_implicit_srcset_rejected'] = true;
$wpdb->update($wpdb->posts, ['post_content' => '<img src="https://example.invalid/never-fetch.png">'], ['ID' => $post_id]);
rejected(read($site, $post_id), 'snapshot_external_or_dynamic_media');
$wpdb->update($wpdb->posts, ['post_content' => '<img class="wp-image-' . $attachment . '" src="' . $variant_url .
    '.unknown" srcset="' . $variant_url . '.unknown 1w">'], ['ID' => $post_id]);
rejected(read($site, $post_id), 'snapshot_media_variant_ambiguous');
$wpdb->update($wpdb->posts, ['post_content' => $html], ['ID' => $post_id]);
rename($folder . '/tiny.png', $folder . '/tiny.png.missing');
try {
    rejected(read($site, $post_id), 'snapshot_media_missing_or_outside');
} finally {
    rename($folder . '/tiny.png.missing', $folder . '/tiny.png');
}
update_post_meta($attachment, '_wp_attached_file', '../not-allowed.png');
rejected(read($site, $post_id), 'snapshot_media_path');
update_post_meta($attachment, '_wp_attached_file', $relative);
$outside = tempnam(sys_get_temp_dir(), 'np-snapshot-testonly-');
check($outside !== false && file_put_contents($outside, $source_bytes) !== false &&
    symlink($outside, $folder . '/outside.png'), 'new_symlink_escape_fixture');
$escaping_metadata = $metadata;
$escaping_metadata['file'] = $directory . '/outside.png';
update_post_meta($attachment, '_wp_attached_file', $escaping_metadata['file']);
update_post_meta($attachment, '_wp_attachment_metadata', $escaping_metadata);
try {
    rejected(read($site, $post_id), 'snapshot_media_missing_or_outside');
} finally {
    update_post_meta($attachment, '_wp_attached_file', $relative);
    update_post_meta($attachment, '_wp_attachment_metadata', $metadata);
}
file_put_contents($folder . '/source.png', 'TESTONLY not an image');
rejected(read($site, $post_id), 'snapshot_media_mime');
file_put_contents($folder . '/source.png', $source_bytes);
$checks['external_unknown_missing_traversal_and_mime_rejected_without_network'] = true;
$handle = fopen($folder . '/source.png', 'r+b');
ftruncate($handle, 5 * 1024 * 1024);
fclose($handle);
check(!is_wp_error(read($site, $post_id)), 'exact_per_file_budget_accepted');
$handle = fopen($folder . '/source.png', 'r+b');
ftruncate($handle, 5 * 1024 * 1024 + 1);
fclose($handle);
rejected(read($site, $post_id), 'snapshot_media_budget');
file_put_contents($folder . '/source.png', $source_bytes);
throws_snapshot(static function () use ($uploads) {
    \NotePress\Snapshot\media(array_fill_keys(range(1, 33), []), 0, $uploads);
}, 'snapshot_image_count');
$large_ids = [];
$large_html = '';
for ($index = 0; $index < 5; $index++) {
    $filename = 'budget-' . $index . '.png';
    $bytes = $source_bytes . str_repeat("\0", 4 * 1024 * 1024 - strlen($source_bytes));
    file_put_contents($folder . '/' . $filename, $bytes);
    $id = wp_insert_attachment(['post_author' => get_current_user_id(), 'post_status' => 'inherit', 'post_mime_type' => 'image/png',
        'post_title' => 'TESTONLY budget ' . $run . ' ' . $index], $folder . '/' . $filename, $post_id, true);
    check(!is_wp_error($id), 'new_budget_attachment');
    $large_ids[] = $id;
    $large_html .= '<img class="wp-image-' . $id . '" src="' . rtrim($uploads['baseurl'], '/') . '/' . $directory . '/' . $filename . '">';
}
$wpdb->update($wpdb->posts, ['post_content' => $large_html], ['ID' => $post_id]);
delete_post_meta($post_id, '_thumbnail_id');
check(!is_wp_error(read($site, $post_id)), 'exact_total_file_budget_accepted');
file_put_contents($folder . '/budget-4.png', "\0", FILE_APPEND);
rejected(read($site, $post_id), 'snapshot_media_budget');
update_post_meta($post_id, '_thumbnail_id', $attachment);
$wpdb->update($wpdb->posts, ['post_content' => $html], ['ID' => $post_id]);
$checks['per_file_total_bytes_and_image_count_budgets'] = true;
$calls = 0;
$unstable = static function ($link, $post) use (&$calls, $post_id, $folder) {
    if ($post->ID === $post_id && ++$calls === 2) {
        file_put_contents($folder . '/tiny.png', png(1, 1, 100));
    }
    return $link;
};
add_filter('post_link', $unstable, 10, 2);
rejected(read($site, $post_id), 'snapshot_unstable');
remove_filter('post_link', $unstable, 10);
file_put_contents($folder . '/tiny.png', $variant_bytes);
check(read($site, $post_id)['fingerprint'] === $baseline['fingerprint'], 'restored_snapshot_stable');
check($http_calls === 0, 'no_http_requests');
remove_filter('pre_http_request', $no_network);
$checks['double_collection_detects_changed_file_and_restores_stability'] = true;
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run, 'wordpress' => $wp_version, 'php' => PHP_VERSION,
    'actors' => $actors, 'post_id' => $post_id, 'attachment' => $attachment, 'budget_attachments' => $large_ids,
    'terms' => ['category' => $category['term_id'], 'tag' => $tag['term_id']], 'work_id' => $work_id, 'checks' => $checks,
    'limits' => 'Internal accepted raw-post snapshot; no public API flags, publisher, trusted source marker, native write protection, cross-table/file CAS or actual HTTP. New TESTONLY fixtures retained.']) . "\n";
